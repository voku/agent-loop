<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\Init\InitContractSettings;
use voku\AgentLoop\Init\InitWizardCommand;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Workflow\ContractApprovalPolicy;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\Transparency\WorkflowTransparencyService;
use voku\AgentLoop\Workflow\WorkflowCli;

/**
 * `contract.approval: delegated`: committed at the Contract base and at HEAD, the acting agent may record a task's
 * first Contract approval under its own name. The record says `approval_policy: delegated`, never a human approval;
 * everything else stays a named human's decision, and without the setting nothing changes.
 */
final class ContractApprovalPolicyTest extends TestCase
{
    private const string TASK = 'T-1';
    private const string DELEGATED = '{"contract":{"approval":"delegated"}}';
    private const string HUMAN = '{"contract":{"approval":"human"}}';

    /**
     * sha256 of the normalized default-path artifacts of {@see goldenArtifacts()}, taken by running this test against
     * the source of origin/main 766023cf, before delegated approval existed. A later change to the default output
     * updates these on purpose: `enter` changed when the Git actions legend began naming a permitted commit as standing
     * commit permission (#1868). `plan`, `plan_text`, `enter`, `approve` and `approval_reference` changed when the
     * approval command gained `--contract-sha256` and the approval its `content_binding`; `contract` did not change.
     * `plan` and `plan_text` changed when the decision brief gained sections, real Markdown and `blocks` (#1868).
     * `plan_text` changed when the text output began to ask for the agent's explanation of the change (#1868).
     * `plan_text` changed when the brief began to say how to ask for a diagram of the change.
     */
    private const array GOLDEN = [
        'plan' => 'd77a65b9d8c9002faec4cdbbd2f1dd41a91004f3ce27356e8c1ad047105ba710',
        'plan_text' => 'e8c9284b5866013c254019d804592feb88fcf64cf10ecdedb04121b27ba279be',
        'enter' => 'c5ba67d43cceac1865338fe408fdda65e27c644f6930b984389b3943b3c6dcdc',
        'approve' => 'afbb4e7dfa63929aa9d635afb699085729298a907f1fc7041cd47ca5f360abd1',
        'contract' => 'd513355927a626b384811eda698d78bf0f67f5f838141cb5e39e371358923d3d',
        'approval_reference' => '761f8c0723149b732e5cffde8ec81c7ee153d0cff58bd5ca0716ecfa04bdb7a2',
    ];

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-delegated-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/*\n!/.agent-loop/init.json\n");
        $this->git('init', '-q');
        $this->git('config', 'user.email', 'f@e.invalid');
        $this->git('config', 'user.name', 'f');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testTheReaderDelegatesOnlyForTheExactCommittedString(): void
    {
        $settings = new InitContractSettings($this->root);
        $human = ['mode' => 'human', 'warnings' => []];
        self::assertSame($human, $settings->committedApproval(null), 'no commit');
        self::assertSame($human, (new InitContractSettings(sys_get_temp_dir()))->committedApproval(GitWorkTree::headCommit(sys_get_temp_dir())), 'no Git repository');

        $readings = [];
        foreach ([null, '{}', '{"contract":{}}', self::HUMAN, self::DELEGATED, '{"contract":{"approval":"Delegated"}}', '{"contract":{"approval":true}}', '{"contract":'] as $content) {
            $content === null ? @unlink($this->configPath()) : file_put_contents($this->configPath(), $content);
            $this->git('add', '-A');
            $this->git('commit', '-qm', 'config', '--allow-empty');
            $readings[] = $settings->committedApproval($this->head());
        }

        $unknown = ['mode' => 'human', 'warnings' => ['[WARN] init config: contract.approval must be "human" or "delegated"; a named human approves the Contract until it is fixed']];
        self::assertSame([
            $human,
            $human,
            $human,
            $human,
            ['mode' => 'delegated', 'warnings' => []],
            $unknown,
            $unknown,
            ['mode' => 'human', 'warnings' => ['[WARN] init config: invalid JSON; contract.approval cannot be read, so a named human approves the Contract']],
        ], $readings);
    }

    public function testAWorkingTreeEditEnablesNothing(): void
    {
        $this->commitConfig(null);
        file_put_contents($this->configPath(), self::DELEGATED);

        $plan = $this->plan();
        self::assertSame('decision_required', $plan['next_action_kind']);
        self::assertArrayNotHasKey('delegated_approval', $plan['human_decision']['subject']);
        self::assertSame('decision_required', $this->enter()['next_action_kind']);
        self::assertArrayNotHasKey('delegated_approval', $this->approvalReference());
        $this->assertDelegatedRefused(ContractApprovalPolicy::NOT_DELEGATED);
    }

    public function testTheBaseAndHeadMustBothSayDelegated(): void
    {
        $this->commitConfig(self::DELEGATED);
        $delegatedBase = $this->head();
        $this->commitConfig(self::HUMAN);

        $plan = $this->plan('--base-commit', $delegatedBase);
        self::assertSame('decision_required', $plan['next_action_kind']);
        self::assertSame(ContractApprovalPolicy::NOT_COMMITTED_AT_HEAD, $plan['human_decision']['subject']['delegated_approval_reason']);
        self::assertContains('Delegated approval does not apply here (not_committed_at_head): a named human approves.', $plan['human_decision']['brief']['lines']);
        self::assertSame(['delegated_approval' => 'needs_human', 'delegated_approval_reason' => 'not_committed_at_head'], array_intersect_key($this->approvalReference(), ['delegated_approval' => 1, 'delegated_approval_reason' => 1]));
        $this->assertDelegatedRefused(ContractApprovalPolicy::NOT_COMMITTED_AT_HEAD);

        // A human base stays human whatever HEAD says, and shows nothing new.
        $humanBase = $this->head();
        $this->commitConfig(self::DELEGATED);
        $plan = $this->plan('--supersede', '--base-commit', $humanBase);
        self::assertSame('decision_required', $plan['next_action_kind']);
        self::assertArrayNotHasKey('delegated_approval', $plan['human_decision']['subject']);
        self::assertArrayNotHasKey('delegated_approval', $this->approvalReference());
        $this->assertDelegatedRefused(ContractApprovalPolicy::NOT_DELEGATED, 2);
    }

    public function testEnterAndPlanReturnTheSameDelegatedStepWithoutAHumanDecision(): void
    {
        $this->commitConfig(self::DELEGATED);
        $this->writeLearningNote();

        // Chained validation is the warning `workflow plan` keeps printing.
        $plan = $this->plan('--validation', 'php -l src/Foo.php && php -l src/Foo.php');
        self::assertSame('command_template', $plan['next_action_kind']);
        self::assertSame($this->delegateCommand(), $plan['next_action']);
        self::assertSame('available', $plan['delegated_approval']);
        self::assertArrayNotHasKey('human_decision', $plan);
        self::assertStringContainsString('chains several commands', implode("\n", $plan['warnings']));
        self::assertSame('candidate_contract', $plan['learning_precedents']['source']);

        $enter = $this->enter();
        self::assertSame('command_template', $enter['next_action_kind']);
        self::assertSame($this->delegateCommand(), $enter['next_action']);
        self::assertFalse($enter['mutation_ready']);
        self::assertArrayNotHasKey('human_decision', $enter);
        self::assertSame('available', $this->approvalReference()['delegated_approval']);

        [$exit, $text] = $this->workflow('plan', 'T-2', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Edit Foo.', '--validation', 'php -l src/Foo.php');
        self::assertSame(0, $exit, $text);
        self::assertStringContainsString('agent-loop workflow approve T-2 --revision 1 --delegated --by <actor>' . ApprovalCommandDigest::suffix($this->root, 'T-2'), $text);
        self::assertStringContainsString('Learning precedent (candidate contract):', $text);
    }

    public function testADelegatedApprovalIsRecordedAsDelegatedNeverAsHuman(): void
    {
        $this->commitConfig(self::DELEGATED);
        $this->plan();

        [$exit, $output] = $this->workflow('approve', self::TASK, '--revision', '1', '--delegated', '--by', 'claude', '--format=json');
        self::assertSame(0, $exit, $output);
        $approve = $this->decode($output);
        self::assertSame('approved', $approve['status']);
        self::assertSame('delegated', $approve['approval_policy']);

        $record = $this->decode((string) file_get_contents($this->contractPath()));
        self::assertSame('claude', $record['approved_by']);
        self::assertSame('delegated', $record['approval_policy']);
        self::assertArrayNotHasKey('recorded_by', $record);
        self::assertSame('1.0', $record['schema_version']);
        self::assertTrue((new TaskContractStore($this->root))->load(self::TASK)->isDelegatedApproval());
        self::assertSame('delegated', $this->approvalReference()['approval_policy']);

        $enter = $this->enter();
        self::assertTrue($enter['mutation_ready'], json_encode($enter, JSON_THROW_ON_ERROR));
    }

    public function testTheDefaultPathIsByteIdenticalToOriginMain(): void
    {
        self::assertSame(self::GOLDEN, array_map(static fn (string $artifact): string => hash('sha256', $artifact), $this->goldenArtifacts()));
    }

    public function testAnEarlierHumanApprovalNeedsAHumanForTheNextRevision(): void
    {
        $this->commitConfig(self::DELEGATED);
        $this->plan();
        $this->approve('lars');
        $this->assertNeedsHuman(ContractApprovalPolicy::EARLIER_DECISION, $this->plan('--supersede', '--goal', 'Edit Foo again.'), 2);
    }

    public function testAnEarlierDelegatedApprovalNeedsAHumanForTheNextRevision(): void
    {
        $this->commitConfig(self::DELEGATED);
        $this->plan();
        $this->approve('claude', '--delegated');
        $plan = $this->plan('--supersede', '--goal', 'Edit Foo again.');
        $this->assertNeedsHuman(ContractApprovalPolicy::EARLIER_DECISION, $plan, 2);
        self::assertSame('delegated', $plan['human_decision']['subject']['revision_delta']['previous_approval_policy']);
    }

    /** @return iterable<string, array{0: string, 1: list<string>}> */
    public static function rejections(): iterable
    {
        yield 'change request' => ['request-changes', ['--supersede']];
        yield 'rejection re-planned by a human' => ['reject', ['--replan-rejected', '1']];
    }

    /** @param list<string> $replan */
    #[DataProvider('rejections')]
    public function testAnEarlierRejectionNeedsAHumanForTheNextRevision(string $command, array $replan): void
    {
        $this->commitConfig(self::DELEGATED);
        $this->plan();
        [$exit, $output] = $this->workflow($command, self::TASK, '--revision', '1', '--by', 'lars', '--reason', 'Wrong file.');
        self::assertSame(0, $exit, $output);

        $this->assertNeedsHuman(ContractApprovalPolicy::EARLIER_DECISION, $this->plan(...$replan), 2);
    }

    public function testAQuickTaskEscalatedToAPlanNeedsAHuman(): void
    {
        $this->commitConfig(self::DELEGATED);
        $this->frontDoor('quick', self::TASK, 'Edit Foo', '--file=src/Foo.php', '--format=json');

        $this->assertNeedsHuman(ContractApprovalPolicy::EARLIER_DECISION, $this->plan('--supersede'), 2);
    }

    public function testAnOpenQuestionNeedsAHumanEvenWithTheInterviewOff(): void
    {
        $this->commitConfig(self::DELEGATED);
        $this->plan();
        $questions = $this->root . '/.agent-loop/questions.json';
        file_put_contents($questions, json_encode(['questions' => [['question' => 'Round half-up?', 'why' => 'Rounding is unspecified.', 'evidence' => ['src/Foo.php']]]], JSON_THROW_ON_ERROR));
        [$exit, $output] = $this->workflow('interview', self::TASK, '--questions-file', $questions, '--by', 'claude');
        self::assertSame(0, $exit, $output);

        $this->assertNeedsHuman(ContractApprovalPolicy::OPEN_QUESTION, $this->plan('--supersede'), 2);
    }

    public function testTheFastPathTagNeedsAHuman(): void
    {
        $this->commitConfig(self::DELEGATED);
        $this->assertNeedsHuman(ContractApprovalPolicy::FAST_PATH_TAG, $this->plan('--tag', 'fast_path'), 1);
    }

    public function testAScopeThatCoversTheProjectConfigNeedsAHuman(): void
    {
        $this->commitConfig(self::DELEGATED);
        $this->assertNeedsHuman(ContractApprovalPolicy::CONFIG_IN_SCOPE, $this->plan('--scope', 'src/Foo.php', '--scope', ProjectLayout::CONFIG_RELATIVE), 1);

        // `workflow plan` refuses `.agent-loop` and `.` as scope; a record that names them anyway is still covered.
        foreach (['.agent-loop', '.'] as $entry) {
            $record = $this->decode((string) file_get_contents($this->contractPath()));
            $record['scope'] = ['src/Foo.php', $entry];
            file_put_contents($this->contractPath(), json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $evaluation = (new ContractApprovalPolicy($this->root))->evaluate((new TaskContractStore($this->root))->load(self::TASK));
            self::assertSame(['delegated' => false, 'reason' => 'config_in_scope', 'warnings' => []], $evaluation, $entry);
        }
    }

    public function testAnUnreadableHistoryNeedsAHuman(): void
    {
        $this->commitConfig(self::DELEGATED);
        $this->plan();
        $this->plan('--supersede');
        file_put_contents($this->root . '/.agent-loop/contracts/T-1/history/contract.001.json', '{');

        $this->assertNeedsHuman(ContractApprovalPolicy::STATE_UNREADABLE, null, 2);
    }

    public function testADraftSupersededBeforeAnyDecisionStaysDelegable(): void
    {
        $this->commitConfig(self::DELEGATED);
        $this->plan();
        $plan = $this->plan('--supersede', '--goal', 'Edit Foo differently.');

        self::assertSame('command_template', $plan['next_action_kind']);
        self::assertSame('agent-loop workflow approve T-1 --revision 2 --delegated --by <actor>' . ApprovalCommandDigest::suffix($this->root, self::TASK), $plan['next_action']);
        $this->approve('claude', '--delegated', '2');
    }

    public function testARequiredInterviewKeepsItsHumanAnswerStep(): void
    {
        $this->commitConfig('{"contract":{"approval":"delegated","interview":"required"}}');
        $plan = $this->plan();
        self::assertSame('agent-loop workflow interview T-1 --questions-file <questions-file> --by <actor>', $plan['next_action'], 'the interview round comes first');

        $questions = $this->root . '/.agent-loop/questions.json';
        file_put_contents($questions, json_encode(['questions' => [['question' => 'Round half-up?', 'why' => 'Rounding is unspecified.', 'evidence' => ['src/Foo.php']]]], JSON_THROW_ON_ERROR));
        self::assertSame(0, $this->workflow('interview', self::TASK, '--questions-file', $questions, '--by', 'claude')[0]);
        $enter = $this->enter();
        self::assertSame('decision_required', $enter['next_action_kind']);
        self::assertStringNotContainsString('--delegated', $enter['next_action']);

        [$exit, $output] = $this->workflow('interview', self::TASK, '--answer', 'q1', '--text', 'Yes, per line.', '--by', 'lars');
        self::assertSame(0, $exit, $output);
        $enter = $this->enter();
        self::assertSame('command_template', $enter['next_action_kind']);
        self::assertSame($this->delegateCommand(), $enter['next_action']);
    }

    public function testRecordedByAndAStandingActorAreRefusedWithDelegated(): void
    {
        $this->commitConfig(self::DELEGATED);
        $this->plan();
        $before = (string) file_get_contents($this->contractPath());

        foreach ([['--by', 'claude', '--recorded-by', 'lars'], ['--by', 'standing:claude']] as $actor) {
            [$exit, $output] = $this->workflow('approve', self::TASK, '--revision', '1', '--delegated', ...[...$actor, '--format=json']);
            self::assertSame(1, $exit, $output);
            self::assertSame($before, file_get_contents($this->contractPath()));
        }
        self::assertStringContainsString('--recorded-by is refused with --delegated', $this->workflow('approve', self::TASK, '--revision', '1', '--delegated', '--by', 'claude', '--recorded-by', 'lars', '--format=json')[1]);
    }

    public function testAHumanMayStillApproveAndReApprovalNeverRelabels(): void
    {
        $this->commitConfig(self::DELEGATED);
        $this->plan();
        $this->approve('lars');
        $human = (string) file_get_contents($this->contractPath());
        self::assertArrayNotHasKey('approval_policy', $this->decode($human));

        $again = $this->approve('claude', '--delegated');
        self::assertSame('already_approved', $again['status']);
        self::assertArrayNotHasKey('approval_policy', $again);
        self::assertContains('Contract revision 1 is already approved by lars; nothing was recorded.', $again['notes']);
        self::assertSame($human, file_get_contents($this->contractPath()));
    }

    public function testADelegatedRecordIsNeverRelabelledByAHuman(): void
    {
        $this->commitConfig(self::DELEGATED);
        $this->plan();
        $this->approve('claude', '--delegated');
        $delegated = (string) file_get_contents($this->contractPath());

        $again = $this->approve('lars');
        self::assertSame('already_approved', $again['status']);
        self::assertSame('delegated', $again['approval_policy']);
        self::assertContains('Contract revision 1 was approved by claude under the delegated policy; no human approval was recorded. Supersede the revision to record one.', $again['notes']);
        self::assertSame($delegated, file_get_contents($this->contractPath()));
        self::assertSame('already_approved', $this->approve('claude', '--delegated')['status']);
        self::assertSame($delegated, file_get_contents($this->contractPath()));
    }

    /** @return iterable<string, array{0: callable(array<string, mixed>): array<string, mixed>}> */
    public static function corruptRecords(): iterable
    {
        yield 'human is never written' => [static fn (array $record): array => ['approval_policy' => 'human'] + $record];
        yield 'unknown value' => [static fn (array $record): array => ['approval_policy' => 'agent'] + $record];
        yield 'on a candidate' => [static fn (array $record): array => ['approval_policy' => 'delegated', 'status' => 'candidate', 'approved_by' => null, 'approved_at' => null] + $record];
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $corrupt */
    #[DataProvider('corruptRecords')]
    public function testTheDecoderRefusesAnUnknownOrOrphanedPolicy(callable $corrupt): void
    {
        $this->commitConfig(self::DELEGATED);
        $this->plan();
        $this->approve('claude', '--delegated');
        $record = $this->decode((string) file_get_contents($this->contractPath()));
        unset($record['approval_policy']);
        file_put_contents($this->contractPath(), json_encode($corrupt($record), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unknown or orphaned approval_policy');
        (new TaskContractStore($this->root))->load(self::TASK);
    }

    public function testAnInterruptedFlowConvergesAndAReplayReturnsTheRecord(): void
    {
        $this->commitConfig(self::DELEGATED);
        $this->plan();
        // Stopped between plan and approve: enter names the same step again.
        self::assertSame([$this->delegateCommand(), $this->delegateCommand()], [$this->enter()['next_action'], $this->enter()['next_action']]);
        $this->approve('claude', '--delegated');
        $record = (string) file_get_contents($this->contractPath());

        // Stopped between approve and enter: a replayed approve returns the record unchanged, then enter converges.
        self::assertSame('already_approved', $this->approve('claude', '--delegated')['status']);
        self::assertSame($record, file_get_contents($this->contractPath()));
        self::assertTrue($this->enter()['mutation_ready']);
        self::assertTrue($this->enter()['mutation_ready']);
        self::assertSame($record, file_get_contents($this->contractPath()));
    }

    public function testEverySurfaceLabelsTheDelegatedApproval(): void
    {
        $this->commitConfig(self::DELEGATED);
        $this->plan();
        $this->approve('claude', '--delegated');

        self::assertStringContainsString('revision 1 by claude (delegated approval, not a human approval)', $this->workflow('status', self::TASK)[1]);
        $report = $this->decode($this->workflow('report', self::TASK, '--format', 'json')[1]);
        self::assertSame('delegated', $report['contract']['approval']['policy']);
        self::assertStringContainsString('(delegated approval, not a human approval)', $this->workflow('report', self::TASK)[1]);
        self::assertSame('delegated', (new WorkflowTransparencyService($this->root))->task(self::TASK)->toArray()['contract']['approval_policy']);
        self::assertStringContainsString('approved by claude (delegated approval, not a human approval)', $this->workflow('context', self::TASK)[1]);

        $history = $this->decode($this->workflow('history', self::TASK, '--format', 'json')[1]);
        self::assertSame('delegated', $history['revisions'][0]['outcome']);
        self::assertSame('delegated', $history['revisions'][0]['approval_policy']);
        $review = $this->decode($this->workflow('process-review', self::TASK, '--format', 'json')[1]);
        self::assertSame(0, $review['observations']['recorded_contract_decisions'], 'an agent approval is not a recorded human decision');

        $plan = $this->plan('--supersede', '--goal', 'Edit Foo again.');
        self::assertStringContainsString('under the delegated policy (an agent approval, not a human approval)', (string) json_encode($plan['human_decision']['card'], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    public function testQuickIsUnchangedUnderTheDelegatedPolicy(): void
    {
        $outputs = [];
        foreach ([self::HUMAN, self::DELEGATED] as $config) {
            $this->commitConfig($config);
            $task = 'Q-' . count($outputs);
            $outputs[] = str_replace([$task, strtolower($task), $this->head()], ['<task>', '<task>', '<head>'], $this->frontDoor('quick', $task, 'Edit Foo', '--file=src/Foo.php', '--format=json')[1]);
            self::assertArrayNotHasKey('approval_policy', $this->decode((string) file_get_contents($this->root . '/.agent-loop/contracts/' . $task . '/contract.json')));
        }
        $normalize = static fn (string $output): string => (string) preg_replace(['/\d{4}-\d\d-\d\d[T-][0-9:+-]+/', '/\b[0-9a-f]{8,64}\b/'], ['<time>', '<hex>'], $output);

        self::assertSame($normalize($outputs[0]), $normalize($outputs[1]));
    }

    public function testAQuickTaskCountsNoHumanDecisionUntilAHumanApprovesARevision(): void
    {
        $this->commitConfig(self::HUMAN);
        $this->frontDoor('quick', self::TASK, 'Edit Foo', '--file=src/Foo.php', '--format=json');
        $decisions = fn (): int => $this->decode($this->workflow('process-review', self::TASK, '--format', 'json')[1])['observations']['recorded_contract_decisions'];
        self::assertSame(0, $decisions());
        self::assertSame('approved', $this->decode($this->workflow('history', self::TASK, '--format', 'json')[1])['revisions'][0]['outcome'], 'the history stays as it is');
        self::assertStringContainsString('<td>Recorded decisions</td><td>0</td>', $this->workflow('report', self::TASK, '--format', 'html')[1]);

        $this->plan('--supersede', '--goal', 'Edit Foo again.');
        self::assertSame(0, $decisions());
        $this->approve('lars', revision: '2');
        self::assertSame(1, $decisions());
    }

    public function testTheWizardNeverRecommendsDelegation(): void
    {
        $this->commitConfig(self::HUMAN);
        file_put_contents($this->configPath(), self::DELEGATED);
        $wizard = new InitWizardCommand($this->root);

        $questions = array_column($wizard->inspect()['questions'], null, 'id');
        $question = $questions['contract.approval'];
        self::assertSame(count(InitWizardCommand::QUESTION_IDS), $question['order']);
        self::assertSame(['human', 'delegated'], $question['options']);
        self::assertSame('delegated', $question['current']);
        self::assertSame('human', $question['default'], 'a working tree that says delegated never becomes the recommendation');
        self::assertSame('human', $question['committed']);
        self::assertSame($this->head(), $question['committed_source']);

        $change = $wizard->inspect(['contract.approval' => ['action' => 'recommended']])['changes'][0];
        self::assertSame(['status' => 'manual_review', 'fragment' => ['contract' => ['approval' => 'human']]], $change['apply']);
        file_put_contents($this->configPath(), '{}');
        $change = $wizard->inspect(['contract.approval' => 'delegated'])['changes'][0];
        self::assertSame(['status' => 'manual_review', 'fragment' => ['contract' => ['approval' => 'delegated']]], $change['apply']);
    }

    /**
     * The default path as origin/main produced it: plan (JSON and text), enter, a human approval, the record and the
     * manifest approval reference, with paths, times and hex identities normalized.
     *
     * @return array<string, string>
     */
    private function goldenArtifacts(): array
    {
        file_put_contents($this->configPath(), '{"contract":{"interview":"off"}}');
        $this->git('add', '-A');
        $this->git('commit', '-qm', 'base');
        $artifacts = [
            'plan' => $this->workflow('plan', self::TASK, '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Edit Foo.', '--validation', 'php -l src/Foo.php', '--details', '--format=json')[1],
            'plan_text' => $this->workflow('plan', 'T-2', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Edit Foo.', '--validation', 'php -l src/Foo.php')[1],
            'enter' => $this->frontDoor('enter', self::TASK, '--details', '--format=json')[1],
            'approve' => $this->workflow('approve', self::TASK, '--revision', '1', '--by', 'lars', '--format=json')[1],
            'contract' => (string) file_get_contents($this->contractPath()),
            'approval_reference' => (string) json_encode((new RunManifestProjector($this->root))->project(self::TASK)->references['approval'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        ];

        // The text for the person and the request to explain it are the additions to the JSON since then.
        foreach (['plan', 'enter'] as $answer) {
            $decoded = json_decode($artifacts[$answer], true, 512, JSON_THROW_ON_ERROR);
            unset($decoded['human_decision']['brief']['human'], $decoded['human_decision']['brief']['rewrite']);
            $artifacts[$answer] = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        }

        return array_map(fn (string $artifact): string => (string) preg_replace(
            ['/\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d[+-]\d\d:\d\d/', '/\b[0-9a-f]{8,64}\b/'],
            ['<time>', '<hex>'],
            str_replace($this->root, '<root>', $artifact),
        ), $artifacts);
    }

    /**
     * The candidate gets today's human card with the reason, and `--delegated` writes nothing.
     *
     * @param array<string, mixed>|null $plan
     */
    private function assertNeedsHuman(string $reason, ?array $plan, int $revision): void
    {
        if ($plan !== null) {
            self::assertSame('decision_required', $plan['next_action_kind']);
            self::assertSame(['delegated_approval' => 'needs_human', 'delegated_approval_reason' => $reason], array_intersect_key($plan['human_decision']['subject'], ['delegated_approval' => 1, 'delegated_approval_reason' => 1]));
            self::assertSame('needs_human', $plan['human_decision']['card']['subject']['delegated_approval']);
        }
        $enter = $this->enter();
        self::assertSame('decision_required', $enter['next_action_kind']);
        self::assertSame('agent-loop workflow approve T-1 --revision ' . $revision . ' --by <named-actor>' . ApprovalCommandDigest::suffix($this->root, self::TASK), $enter['next_action']);
        self::assertSame($reason, $this->approvalReference()['delegated_approval_reason']);
        $this->assertDelegatedRefused($reason, $revision);
    }

    private function assertDelegatedRefused(string $reason, int $revision = 1): void
    {
        $contracts = $this->root . '/.agent-loop/contracts/T-1';
        $before = $this->tree($contracts);
        [$exit, $output] = $this->workflow('approve', self::TASK, '--revision', (string) $revision, '--delegated', '--by', 'claude', '--format=json');

        self::assertSame(1, $exit, $output);
        $refusal = $this->decode($output);
        self::assertSame('decision_required', $refusal['next_action_kind']);
        self::assertSame('agent-loop workflow approve T-1 --revision ' . $revision . ' --by <named-actor>' . ApprovalCommandDigest::suffix($this->root, self::TASK), $refusal['next_action']);
        self::assertSame($reason, $refusal['delegated_approval_reason']);
        self::assertStringStartsWith('DELEGATED_APPROVAL_REFUSED (' . $reason . '): ', $refusal['error']);
        self::assertSame($before, $this->tree($contracts), 'a refusal writes nothing');
    }

    /** @return array<string, string> every file below $directory with its bytes */
    private function tree(string $directory): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[(string) $file] = (string) file_get_contents((string) $file);
        }
        ksort($files);

        return $files;
    }

    private function delegateCommand(): string
    {
        return 'agent-loop workflow approve T-1 --revision 1 --delegated --by <actor>' . ApprovalCommandDigest::suffix($this->root, self::TASK);
    }

    /** @return array<string, mixed> */
    private function approve(string $by, string $delegated = '', string $revision = '1'): array
    {
        $arguments = ['approve', self::TASK, '--revision', $revision, '--by', $by, '--format=json'];
        if ($delegated !== '') {
            $arguments[] = $delegated;
        }
        [$exit, $output] = $this->workflow(...$arguments);
        self::assertSame(0, $exit, $output);

        return $this->decode($output);
    }

    /** @return array<string, mixed> */
    private function plan(string ...$extra): array
    {
        $defaults = ['--file' => 'src/Foo.php', '--goal' => 'Edit Foo.', '--validation' => 'php -l src/Foo.php'];
        $arguments = [];
        for ($i = 0; $i < count($extra); ++$i) {
            if (isset($defaults[$extra[$i]])) {
                unset($defaults[$extra[$i]]);
            }
            $arguments[] = $extra[$i];
        }
        foreach ($defaults as $option => $value) {
            $arguments[] = $option;
            $arguments[] = $value;
        }
        [$exit, $output] = $this->workflow('plan', self::TASK, '--by', 'planner', ...[...$arguments, '--details', '--format=json']);
        self::assertSame(0, $exit, $output);

        return $this->decode($output);
    }

    /** @return array<string, mixed> */
    private function enter(): array
    {
        return $this->decode($this->frontDoor('enter', self::TASK, '--details', '--format=json')[1]);
    }

    /** @return array<string, mixed> */
    private function approvalReference(): array
    {
        return (new RunManifestProjector($this->root))->project(self::TASK)->references['approval'];
    }

    /** @return array{0: int, 1: string} */
    private function workflow(string ...$arguments): array
    {
        return $this->capture(fn (): int => (new WorkflowCli($this->root))->run(array_values($arguments)));
    }

    /** @return array{0: int, 1: string} */
    private function frontDoor(string $command, string ...$arguments): array
    {
        return $this->capture(fn (): int => (new HostFrontDoorCommand($this->root))->run($command, array_values($arguments)));
    }

    /**
     * @param callable(): int $run
     *
     * @return array{0: int, 1: string}
     */
    private function capture(callable $run): array
    {
        $level = ob_get_level();
        ob_start();
        try {
            $exit = $run();
            $output = (string) ob_get_clean();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        return [$exit, $output];
    }

    /** @return array<string, mixed> */
    private function decode(string $json): array
    {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function commitConfig(?string $content): void
    {
        $content === null ? @unlink($this->configPath()) : file_put_contents($this->configPath(), $content);
        $this->git('add', '-A');
        $this->git('commit', '-qm', 'config', '--allow-empty');
    }

    /** A validated Finding and an active LearningNote whose scope matches src/Foo.php. */
    private function writeLearningNote(): void
    {
        $learning = $this->root . '/.agent-loop/learning';
        mkdir($learning . '/findings/validated', 0o775, true);
        mkdir($learning . '/notes/active', 0o775, true);
        file_put_contents($learning . '/findings/validated/F-1.json', json_encode([
            'id' => 'F-1', 'task_id' => 'T-0', 'session' => 't-0', 'created_at' => '2026-09-16T05:07:47+00:00', 'created_by' => 'tester',
            'scope' => [], 'observation' => 'Foo rounds the total.', 'hypothesis' => 'Rounding happens late.',
            'validated_conclusion' => 'Confirmed.', 'confidence' => 'high', 'validation_status' => 'validated', 'status' => 'validated',
            'sensitivity' => 'internal', 'evidence' => [['type' => 'runtime_observation', 'summary' => 'Totals were off by one cent.']],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($learning . '/notes/active/LN-1.json', json_encode([
            'schema_version' => '1.0', 'id' => 'LN-1', 'pattern_key' => 'foo.rounding', 'status' => 'active', 'scope' => ['src/Foo.php'], 'tags' => [],
            'source_findings' => ['F-1'], 'source_proposals' => [],
            'validation_case' => ['given' => 'an invoice', 'when' => 'Foo rounds', 'then' => 'each line rounds'],
            'repository_evidence' => [['source_ref' => 'src/Foo.php', 'sha256' => hash_file('sha256', $this->root . '/src/Foo.php')]],
            'content' => [
                'title' => 'Foo rounds per line', 'context' => 'Invoices.', 'guidance' => 'Round each line.', 'why_it_works' => 'Lines are exact.',
                'when_to_apply' => 'Changing Foo.', 'when_not_to_apply' => 'Never.', 'verification' => 'Tests.', 'symptoms' => 'Cent drift.',
                'failed_approaches' => [], 'root_cause' => 'Late rounding.', 'examples' => [],
            ],
            'created_at' => '2026-09-17T00:00:00+00:00', 'updated_at' => '2026-09-17T00:00:00+00:00', 'retired_reason' => null,
        ], JSON_THROW_ON_ERROR));
    }

    private function configPath(): string
    {
        return $this->root . '/' . ProjectLayout::CONFIG_RELATIVE;
    }

    private function contractPath(): string
    {
        return $this->root . '/.agent-loop/contracts/T-1/contract.json';
    }

    private function head(): string
    {
        return $this->git('rev-parse', 'HEAD');
    }

    private function git(string ...$arguments): string
    {
        exec('git -C ' . escapeshellarg($this->root) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));

        return trim(implode("\n", $output));
    }
}
