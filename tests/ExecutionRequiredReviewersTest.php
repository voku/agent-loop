<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionPlan;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionProfile;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionProfileSelectionStore;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowExecutionProfileCommand;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowPipelineCommand;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;
use voku\AgentSession\SessionStatus;
use voku\AgentSession\SessionStore;

/**
 * `review.required_reviewers` (#1511 slice 3): reviewers no profile choice, task override or malformed config can
 * remove, each run on the final candidate before verify.
 *
 * @internal
 */
final class ExecutionRequiredReviewersTest extends TestCase
{
    private string $root;

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        foreach (['AGENT_LOOP_INTERACTION_DIR', 'AGENT_LOOP_HOST_SESSION_ID'] as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
        $this->root = sys_get_temp_dir() . '/agent-loop-required-reviewers-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/*\n!/.agent-loop/init.json\n");
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        exec('rm -rf ' . escapeshellarg($this->root) . ' ' . escapeshellarg($this->root . '-ws'));
    }

    public function testManualIsAllowedWithoutRequiredReviewers(): void
    {
        $this->approve('{"review":{"reviewers":["correctness"]}}');
        $this->select(ExecutionProfileName::MANUAL);

        self::assertSame(ExecutionProfileName::MANUAL, $this->enter()->profile);
    }

    public function testManualIsRefusedWhileARequiredReviewerIsConfigured(): void
    {
        $this->approve('{"review":{"required_reviewers":["security"]}}');

        $message = $this->selectionRefusal(ExecutionProfileName::MANUAL);
        self::assertStringContainsString('REVIEW_POLICY_REQUIRED', $message);
        self::assertStringContainsString('requires reviewer security', $message);
        self::assertStringContainsString('agent-loop workflow execution-profile DEMO-1 --profile standard --by <actor>', $message);
        self::assertNull((new ExecutionProfileSelectionStore($this->root))->find('DEMO-1'), 'A refused selection is not written.');
    }

    public function testAManualSelectionWrittenAroundTheStoreIsRefusedAtEnter(): void
    {
        $this->approve('{"review":{"required_reviewers":["security"]}}');
        $this->select(ExecutionProfileName::STANDARD);
        $path = (new ExecutionProfileSelectionStore($this->root))->path('DEMO-1');
        file_put_contents($path, str_replace('"standard"', '"manual"', (string) file_get_contents($path)));

        $output = $this->enterOutput();
        self::assertStringContainsString('REVIEW_POLICY_REQUIRED', $output);
        self::assertNull((new ExecutionPlanStore($this->root))->find('DEMO-1'), 'No execution plan is written.');
    }

    public function testAReviewerSelectionThatKeepsTheRequiredReviewerIsAllowed(): void
    {
        $this->approve('{"review":{"required_reviewers":["security"]}}');
        $this->select(ExecutionProfileName::STANDARD, ['correctness', 'security']);

        $plan = $this->enter();
        self::assertSame(['investigate', 'build', 'pre-review-validation', 'correctness-review', 'security-review', 'verify'], $this->stageIds($plan));
        self::assertSame(['correctness', 'security'], $plan->reviewers);
        self::assertSame(['security'], $plan->requiredReviewers);
    }

    public function testAReviewerSelectionThatOmitsTheRequiredReviewerIsRefused(): void
    {
        $this->approve('{"review":{"required_reviewers":["security"]}}');

        $message = $this->selectionRefusal(ExecutionProfileName::STANDARD, ['correctness']);
        self::assertStringContainsString('REVIEW_POLICY_REQUIRED', $message);
        self::assertStringContainsString('omits required reviewer security', $message);
        self::assertStringContainsString('--reviewers correctness,security', $message);
    }

    public function testACommittedSequenceThatOmitsTheRequiredReviewerIsInvalid(): void
    {
        // No selection: the default standard profile meets the invalid policy at enter.
        $this->approve('{"review":{"reviewers":["correctness"],"required_reviewers":["security"]}}');

        $output = $this->enterOutput();
        self::assertStringContainsString('review.reviewers omits required reviewer security', $output);
        self::assertNull((new ExecutionPlanStore($this->root))->find('DEMO-1'));
    }

    public function testDefaultProfilesGetTheMissingRequiredReviewerOnTheFinalCandidate(): void
    {
        $this->approve('{"review":{"required_reviewers":["security"]}}');
        $plan = $this->enter();
        self::assertSame(ExecutionProfileName::STANDARD, $plan->profile);
        self::assertSame(['investigate', 'build', 'pre-review-validation', 'correctness-review', 'blindspot-review', 'security-review', 'verify'], $this->stageIds($plan));
        self::assertSame(['security'], $plan->requiredReviewers);
    }

    public function testHardenedGetsTheRequiredReviewerAfterHardening(): void
    {
        // Hardened reviews correctness before hardening mutates the candidate; a required correctness review must
        // therefore run again on the final candidate, under its own stage id.
        $this->approve('{"review":{"required_reviewers":["security","correctness"]}}');
        $this->select(ExecutionProfileName::HARDENED);

        $stages = $this->stageIds($this->enter());
        $verify = array_search('verify', $stages, true);
        self::assertSame(['security-review', 'correctness-review-final'], array_slice($stages, (int) $verify - 2, 2));
        self::assertContains('correctness-review', $stages);
    }

    public function testAPlanWhoseRequiredReviewerOnlyPrecedesAMutationIsRejected(): void
    {
        // Hardened's own correctness-review runs before hardening rewrites the candidate, so it cannot satisfy the requirement.
        $this->expectExceptionMessage('does not review its final candidate with required reviewer correctness');
        ExecutionPlan::resolve(
            ExecutionProfile::firstParty(ExecutionProfileName::HARDENED),
            'DEMO-1',
            'run-1',
            1,
            ['path' => '.agent-loop/contracts/DEMO-1.json', 'sha256' => 'sha256:' . str_repeat('a', 64)],
            null,
            '2026-01-01T00:00:00+00:00',
            3,
            null,
            ['correctness'],
        );
    }

    public function testATaskReviewerSelectionIsRefusedOnHardened(): void
    {
        $this->approve(null);

        self::assertStringContainsString('applies only to the surgical and standard profiles, not hardened', $this->selectionRefusal(ExecutionProfileName::HARDENED, ['security']));
    }

    /** @return iterable<string, array{string}> */
    public static function unusableRequiredReviewers(): iterable
    {
        yield 'unknown reviewer' => ['{"review":{"required_reviewers":["fuzzing"]}}'];
        yield 'advisory reviewer' => ['{"review":{"required_reviewers":["simulated-user"]}}'];
        yield 'not a list' => ['{"review":{"required_reviewers":"security"}}'];
        yield 'review section not an object' => ['{"review":["security"]}'];
        yield 'misspelled required key' => ['{"review":{"required_reviewer":["security"]}}'];
    }

    #[DataProvider('unusableRequiredReviewers')]
    public function testUnusableRequiredReviewersRefuseEveryProfile(string $initJson): void
    {
        $this->approve($initJson);

        foreach (ExecutionProfileName::cases() as $profile) {
            self::assertStringContainsString('REVIEW_POLICY_INVALID', $this->selectionRefusal($profile), $profile->value . ' must not run on unreadable mandatory policy');
        }
        self::assertStringContainsString('REVIEW_POLICY_INVALID', $this->enterOutput());
        self::assertNull((new ExecutionPlanStore($this->root))->find('DEMO-1'));
    }

    public function testTheEffectiveChainIsShownBeforeTheRunIsFixed(): void
    {
        $this->approve('{"review":{"attention_every_changes_required":5,"required_reviewers":["security"]}}');

        ob_start();
        $exit = (new WorkflowExecutionProfileCommand($this->root))->run(['DEMO-1', '--profile', 'surgical', '--by', 'lars']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('Review stages: review -> security-review (reviewers from preset)', $output);
        self::assertStringContainsString('Required reviewers: security', $output);
        self::assertStringContainsString('Review budget: human Attention after every 5 CHANGES_REQUIRED', $output);

        $reference = (new RunManifestProjector($this->root))->project('DEMO-1')->references['execution_plan'] ?? null;
        self::assertIsArray($reference);
        self::assertSame('selected', $reference['state']);
        self::assertSame(['investigate', 'build', 'pre-review-validation', 'review', 'security-review', 'verify'], $reference['stages']);
        self::assertSame(['reviewers' => null, 'reviewers_source' => 'preset', 'required_reviewers' => ['security']], $reference['review_policy']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function policiesASelectionCannotHonour(): iterable
    {
        yield 'invalid budget' => ['{"review":{"attention_every_changes_required":42}}', 'REVIEW_POLICY_INVALID'];
        yield 'committed reviewers omit a required one' => ['{"review":{"reviewers":["correctness"],"required_reviewers":["security"]}}', 'omits required reviewer security'];
    }

    #[DataProvider('policiesASelectionCannotHonour')]
    public function testASelectionThePolicyCannotHonourIsRefusedBeforeItIsWritten(string $initJson, string $expected): void
    {
        $this->approve($initJson);

        self::assertStringContainsString($expected, $this->selectionRefusal(ExecutionProfileName::STANDARD));
        self::assertNull((new ExecutionProfileSelectionStore($this->root))->find('DEMO-1'));
    }

    public function testSurgicalRunsARequiredCorrectnessReviewAfterItsGenericReview(): void
    {
        // Surgical's generic reviewer is no catalog reviewer, so it does not satisfy a required correctness review.
        $this->approve('{"review":{"required_reviewers":["correctness"]}}');
        $this->select(ExecutionProfileName::SURGICAL);

        self::assertSame(['investigate', 'build', 'pre-review-validation', 'review', 'correctness-review', 'verify'], $this->stageIds($this->enter()));
    }

    public function testTheQueryFormShowsAConfiguredChainAndKeepsThePresetOutputBare(): void
    {
        $this->approve('{"review":{"required_reviewers":["security"]}}');
        $output = $this->query();
        self::assertStringStartsWith("standard\nReview stages: correctness-review + blindspot-review -> security-review (reviewers from preset)\nRequired reviewers: security\n", $output);

        exec('rm -rf ' . escapeshellarg($this->root . '/.git') . ' ' . escapeshellarg($this->root . '/.agent-loop/init.json') . ' ' . escapeshellarg($this->root . '/.agent-loop/contracts'));
        $this->approve(null);
        self::assertSame("standard\n", $this->query());
    }

    private function query(): string
    {
        ob_start();
        $exit = (new WorkflowExecutionProfileCommand($this->root))->run(['DEMO-1']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);

        return $output;
    }

    public function testTheApprovalCardNamesTheRequiredReviewersInsteadOfThePresetChain(): void
    {
        $this->commit('{"review":{"required_reviewers":["security"]}}');
        $this->plan();

        ob_start();
        (new HostFrontDoorApplication($this->root))->run('enter', ['DEMO-1', '--details', '--format=json']);
        $card = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR)['human_decision']['card'];
        self::assertSame(['security'], $card['subject']['review_budget']['required_reviewers']);
        self::assertSame('committed_config', $card['subject']['review_budget']['required_reviewers_source']);
        $approve = json_encode($card['choices'], JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('independent correctness and blindspot reviews', $approve);
        self::assertStringContainsString('committed review policy', $approve);

        ob_start();
        (new HostFrontDoorCommand($this->root))->run('enter', ['DEMO-1', '--details']);
        self::assertStringContainsString('Required reviewers: security (review.required_reviewers committed at the Contract base commit;', (string) ob_get_clean());
    }

    public function testARequiredReviewerStageCarriesItsLensWithoutAReviewerSelection(): void
    {
        $this->approve('{"review":{"required_reviewers":["security"]}}');
        $this->select(ExecutionProfileName::SURGICAL);
        $this->enter();
        $workspace = $this->root . '-ws';
        exec('git -C ' . escapeshellarg($this->root) . ' worktree add -q --detach ' . escapeshellarg($workspace) . ' HEAD', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));

        $this->submitStage($workspace, '--outcome', 'completed');
        file_put_contents($workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$x = 1; }\n");
        $this->submitStage($workspace, '--outcome', 'completed', '--context-id', 'ctx:build', '--auto-verify');
        $gateway = new ExecutionGateway($this->root);
        // The preset review of the same plan keeps its prompt.
        self::assertStringNotContainsString('Reviewer: ', $gateway->prepareStage('DEMO-1', 'review')->prompt);
        $this->submitStage($workspace, '--outcome', 'pass', '--artifact', 'src/Foo.php', '--context-id', 'ctx:review');

        $prompt = $gateway->prepareStage('DEMO-1', 'security-review')->prompt;
        self::assertStringContainsString('Reviewer: security. ', $prompt);
        self::assertStringContainsString('Use the `code-review-security` skill for this lens', $prompt);
    }

    private function submitStage(string $workspace, string ...$arguments): void
    {
        ob_start();
        $exit = (new WorkflowPipelineCommand($this->root))->run(['submit', 'DEMO-1', ...array_values($arguments), '--workspace', $workspace, '--format=json']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);
    }

    public function testTheQueryFormReportsTheFrozenPlanOnceTheRunExists(): void
    {
        $this->approve('{"review":{"required_reviewers":["security"]}}');
        $this->select(ExecutionProfileName::STANDARD, ['correctness', 'security']);
        $run = $this->enter()->runId;

        self::assertSame(
            "standard\nReview stages: correctness-review + security-review (the execution plan of {$run})\nRequired reviewers: security\nReview budget: default (3)\n",
            $this->query(),
        );
    }

    public function testTheQueryFormIgnoresThePlanOfARunFromAnEarlierRevision(): void
    {
        file_put_contents($this->root . '/src/Bar.php', "<?php\nfinal class Bar {}\n");
        $this->approve(null);
        $this->enter();

        // A superseding revision a human approves gets a new selection; the old Run's plan is replaced at the next enter.
        $this->supersede('--add-scope', 'src/Bar.php');
        ob_start();
        $exit = (new WorkflowApproveCommand($this->root))->run(['DEMO-1', '--revision', '2', '--by', 'lars']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);
        $this->select(ExecutionProfileName::SURGICAL);

        self::assertSame("surgical\n", $this->query());
    }

    public function testQuickRefusesWhenAReviewerIsRequired(): void
    {
        $this->commit('{"review":{"required_reviewers":["security"]}}');

        ob_start();
        $exit = (new HostFrontDoorCommand($this->root))->run('quick', ['QUICK-1', 'Fix Foo', '--file=src/Foo.php', '--format=json']);
        $output = (string) ob_get_clean();
        self::assertNotSame(0, $exit, $output);
        self::assertStringContainsString('REVIEW_POLICY_REQUIRED', $output);
        self::assertStringContainsString('requires reviewer security', $output);
        self::assertNull((new TaskContractStore($this->root))->find('QUICK-1'));
    }

    public function testQuickRefusesBeforeItCreatesAContractWhenManualIsForbidden(): void
    {
        $this->commit('{"review":{"required_reviewer":["security"]}}');

        foreach ([1, 2] as $attempt) {
            ob_start();
            $exit = (new HostFrontDoorCommand($this->root))->run('quick', ['QUICK-1', 'Fix Foo', '--file=src/Foo.php', '--format=json']);
            $output = (string) ob_get_clean();
            self::assertNotSame(0, $exit, $output);
            self::assertStringContainsString('REVIEW_POLICY_INVALID', $output, 'attempt ' . $attempt);
            self::assertNull((new TaskContractStore($this->root))->find('QUICK-1'), 'A refused quick leaves no Contract to block a retry.');
        }
    }

    public function testATaskReviewerOverrideIsNotCarriedToASupersedingRevision(): void
    {
        $this->commit('{"contract":{"focused_test_paths":["tests/**/*Test.php"]}}');
        $this->plan();
        ob_start();
        (new WorkflowApproveCommand($this->root))->run(['DEMO-1', '--revision', '1', '--by', 'lars']);
        ob_end_clean();
        $this->select(ExecutionProfileName::STANDARD, ['correctness', 'security']);
        $this->enter();

        $this->supersede('--add-scope', 'tests/FooTest.php');
        self::assertNotSame(TaskContract::APPROVED, (new TaskContractStore($this->root))->load('DEMO-1')->status, 'The override bound to revision 1 needs a human approval of revision 2.');
    }

    public function testAReviewerOverrideForACarriedRevisionRefusesTheContinuation(): void
    {
        $this->carriedRevisionWithAReviewerOverride();

        $output = $this->enterOutput();
        self::assertStringContainsString('revision 2 would run the stages investigate -> build -> pre-review-validation -> correctness-review -> security-review -> verify', $output);
        self::assertStringContainsString('correctness-review -> blindspot-review -> verify', $output);
    }

    /** #1531: the kept-plan stage check also guards a Run whose Session was closed as done, and leaves it done. */
    public function testAReviewerOverrideForACarriedRevisionRefusesTheContinuationAfterTheSessionIsDone(): void
    {
        $before = $this->carriedRevisionWithAReviewerOverride();
        $sessions = new SessionStore();
        $sessions->setStatus($sessions->load($this->sessionsRoot(), $before->sessionId), SessionStatus::DONE);
        $runBytes = file_get_contents((new GovernedRunStore($this->root))->path('DEMO-1'));

        $output = $this->enterOutput();

        self::assertStringContainsString('revision 2 would run the stages investigate -> build -> pre-review-validation -> correctness-review -> security-review -> verify', $output);
        self::assertSame($runBytes, file_get_contents((new GovernedRunStore($this->root))->path('DEMO-1')), 'a refused continuation leaves run.json unchanged');
        self::assertSame(SessionStatus::DONE, $sessions->load($this->sessionsRoot(), $before->sessionId)->status, 'a refused continuation does not reopen the Session');
    }

    /** #1531: a dropped Session replaces the Run, so the reviewer override compiles a new plan instead of being refused. */
    public function testAReviewerOverrideForACarriedRevisionAfterADroppedSessionReplacesTheRun(): void
    {
        $before = $this->carriedRevisionWithAReviewerOverride();
        $sessions = new SessionStore();
        $sessions->setStatus($sessions->load($this->sessionsRoot(), $before->sessionId), SessionStatus::DROPPED);

        $output = $this->enterOutput();
        $entered = json_decode($output, true);
        self::assertIsArray($entered, $output);
        self::assertSame('replaced', $entered['run_transition'] ?? null, $output);

        $after = (new GovernedRunStore($this->root))->find('DEMO-1') ?? self::fail('No governed Run after enter: ' . $output);
        self::assertNotSame($before->runId, $after->runId);
        $plan = (new ExecutionPlanStore($this->root))->find('DEMO-1') ?? self::fail('No execution plan: ' . $output);
        self::assertSame($after->runId, $plan->runId);
        self::assertSame(['investigate', 'build', 'pre-review-validation', 'correctness-review', 'security-review', 'verify'], $this->stageIds($plan));
    }

    /** Enter revision 1 under the default reviewers, carry a focused test into revision 2 and select other reviewers for it. */
    private function carriedRevisionWithAReviewerOverride(): GovernedRun
    {
        $this->commit('{"contract":{"focused_test_paths":["tests/**/*Test.php"]}}');
        $this->plan();
        ob_start();
        (new WorkflowApproveCommand($this->root))->run(['DEMO-1', '--revision', '1', '--by', 'lars']);
        ob_end_clean();
        $this->enter();
        $run = (new GovernedRunStore($this->root))->find('DEMO-1') ?? self::fail('No governed Run after enter.');

        $this->supersede('--add-scope', 'tests/FooTest.php');
        self::assertSame(TaskContract::APPROVED, (new TaskContractStore($this->root))->load('DEMO-1')->status, 'A focused-test revision carries the approval.');
        $this->select(ExecutionProfileName::STANDARD, ['correctness', 'security']);

        return $run;
    }

    private function sessionsRoot(): string
    {
        return (new ProjectLayout($this->root))->sessionsRoot();
    }

    private function supersede(string ...$arguments): void
    {
        ob_start();
        $exit = (new WorkflowPlanCommand($this->root))->run(['DEMO-1', '--by', 'lars', '--supersede', ...array_values($arguments)]);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);
    }

    /** @param list<string>|null $reviewers */
    private function select(ExecutionProfileName $profile, ?array $reviewers = null): void
    {
        (new ExecutionProfileSelectionStore($this->root))->select('DEMO-1', $profile, 'lars', $reviewers);
    }

    /** @param list<string>|null $reviewers */
    private function selectionRefusal(ExecutionProfileName $profile, ?array $reviewers = null): string
    {
        $refusal = null;
        try {
            $this->select($profile, $reviewers);
        } catch (RuntimeException $exception) {
            $refusal = $exception;
        }
        self::assertInstanceOf(RuntimeException::class, $refusal, $profile->value . ' selection was not refused.');

        return $refusal->getMessage();
    }

    private function enter(): ExecutionPlan
    {
        $output = $this->enterOutput();

        return (new ExecutionPlanStore($this->root))->find('DEMO-1') ?? self::fail('No execution plan: ' . $output);
    }

    private function enterOutput(): string
    {
        ob_start();
        (new HostFrontDoorCommand($this->root))->run('enter', ['DEMO-1', '--details', '--format=json']);

        return (string) ob_get_clean();
    }

    /** @return list<string> */
    private function stageIds(ExecutionPlan $plan): array
    {
        return array_map(static fn ($stage): string => $stage->id, $plan->stages);
    }

    private function approve(?string $initJson): void
    {
        $this->commit($initJson);
        $this->plan();
        ob_start();
        $exit = (new WorkflowApproveCommand($this->root))->run(['DEMO-1', '--revision', '1', '--by', 'lars']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);
    }

    private function commit(?string $initJson): void
    {
        if ($initJson !== null) {
            file_put_contents($this->root . '/.agent-loop/init.json', $initJson);
        }
        $git = 'git -C ' . escapeshellarg($this->root);
        exec("$git init -q && $git config user.email tests@example.test && $git config user.name Tests && $git add -A && $git commit -qm base", $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
    }

    private function plan(): void
    {
        ob_start();
        $exit = (new WorkflowPlanCommand($this->root))->run([
            'DEMO-1', '--by', 'lars', '--file', 'src/Foo.php',
            '--goal', 'Add a bar() method to Foo.',
            '--validation', 'php -l src/Foo.php',
        ]);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);
    }
}
