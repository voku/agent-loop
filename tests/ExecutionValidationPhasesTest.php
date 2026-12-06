<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Execution\AttentionKind;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionPlan;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionProfile;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowDecisionCardFactory;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionProjector;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionService;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionTextRenderer;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;
use voku\AgentLoop\Workflow\WorkflowValidationRunner;
use voku\AgentSession\SessionStore;
use voku\AgentSession\ValidationEvidenceStore;

/**
 * #1518 P0: a Contract may approve a pre-review command list next to its acceptance list. Pre-review stages run the
 * pre-review list, verify and finish the acceptance list; the lists are frozen into the plan; a failed acceptance
 * command at verify routes to repair under the validation repair cap; finish reuses a passing verify. Without a
 * pre-review list nothing changes.
 */
final class ExecutionValidationPhasesTest extends TestCase
{
    private const string VALID = "<?php\nfinal class Foo { public int \$x = 1; }\n";
    private const string BROKEN = "<?php\nfinal class Foo { public int \$x = 1; } // BUG\n";

    /** @var list<string> */
    private array $counters = [];

    private ?VerifyStageRunFixture $fixture = null;

    protected function tearDown(): void
    {
        $this->fixture?->remove();
        foreach ($this->counters as $counter) {
            if (is_file($counter)) {
                unlink($counter);
            }
        }
    }

    public function testWithoutAPreReviewListTheContractAndPlanKeepTheirEarlierShape(): void
    {
        $fixture = $this->fixture(inPlace: true);
        $fixture->reachPreReviewWith(self::VALID, ['php -l src/Foo.php']);

        $contract = json_decode((string) file_get_contents($fixture->root . '/.agent-loop/contracts/VER-1/contract.json'), true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($contract);
        self::assertArrayNotHasKey('pre_review_validation', $contract);
        $plan = json_decode((string) file_get_contents((new ExecutionPlanStore($fixture->root))->path('VER-1')), true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($plan);
        self::assertArrayNotHasKey('validation_commands', $plan);
        $verify = array_values(array_filter($plan['stages'], static fn (array $stage): bool => $stage['id'] === 'verify'))[0];
        self::assertSame(['pass' => null], $verify['transitions'], 'verify keeps its pass-only transition');
        self::assertFalse((new ExecutionPlanStore($fixture->root))->load('VER-1')->routesFinalValidationFailure());
    }

    public function testAPlanPersistedBeforeTheSplitLoadsWithItsDigestAndRunsTheContractList(): void
    {
        $root = sys_get_temp_dir() . '/agent-loop-pre-1518-' . bin2hex(random_bytes(4));
        try {
            $layout = new ProjectLayout($root);
            mkdir(dirname($layout->executionPlanPath('GH-1518-A')), 0o775, true);
            copy(__DIR__ . '/fixtures/pre-1518-run/execution-plan.json', $layout->executionPlanPath('GH-1518-A'));
            copy(__DIR__ . '/fixtures/pre-1518-run/execution-state.json', (new ExecutionStateStore($root))->path('GH-1518-A'));
            $persisted = json_decode((string) file_get_contents($layout->executionPlanPath('GH-1518-A')), true, 64, JSON_THROW_ON_ERROR);
            self::assertIsArray($persisted);

            $plan = (new ExecutionPlanStore($root))->load('GH-1518-A');
            $state = (new ExecutionStateStore($root))->find('GH-1518-A');

            self::assertSame($persisted['digest'], $plan->digest(), 'a plan written by main 36118a12 keeps its digest');
            self::assertNotNull($state);
            self::assertSame($plan->digest(), $state->executionPlanDigest);
            self::assertNull($plan->validationCommands);
            self::assertFalse($plan->routesFinalValidationFailure());
            self::assertArrayNotHasKey(StageOutcome::FAILED->value, $plan->stage('verify')->transitions);
            $contract = $this->contract(['composer ci'], ['composer test:fast']);
            foreach (['pre-review-validation', 'verify'] as $stageId) {
                self::assertSame(['composer ci'], $plan->validationCommandsFor($stageId, $contract), 'an old plan runs the Contract list at ' . $stageId);
            }
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    public function testANewPlanFreezesBothListsAndEachStageRunsItsOwn(): void
    {
        [$preReview, $acceptance] = [$this->counter(), $this->counter()];
        $fixture = $this->fixture(inPlace: true);
        $fixture->reachPreReviewWith(
            self::VALID,
            [$this->countingCommand($acceptance)],
            preReviewValidation: [$this->countingCommand($preReview)],
        );
        $plan = (new ExecutionPlanStore($fixture->root))->load('VER-1');
        self::assertSame(
            ['pre_review' => [$this->countingCommand($preReview)], 'acceptance' => [$this->countingCommand($acceptance)]],
            $plan->validationCommands,
        );
        self::assertSame('build', $plan->stage('verify')->transitions[StageOutcome::FAILED->value]);

        $gateway = new ExecutionGateway($fixture->root);
        self::assertSame([$this->countingCommand($preReview)], $gateway->prepareStage('VER-1', 'pre-review-validation')->requiredValidation);
        self::assertSame('review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $fixture->root)->currentStageId);
        self::assertSame([1, 0], [$this->executions($preReview), $this->executions($acceptance)], 'pre-review ran only its own list');

        $fixture->submit($gateway, $gateway->prepareStage('VER-1', 'review'), StageOutcome::PASS, $fixture->candidate(), 'ctx:review');
        self::assertSame([$this->countingCommand($acceptance)], $gateway->prepareStage('VER-1', 'verify')->requiredValidation);
        self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $fixture->root)->complete());
        self::assertSame([1, 1], [$this->executions($preReview), $this->executions($acceptance)], 'verify ran the acceptance list');
    }

    /** @return iterable<string, array{ExecutionProfileName, string}> */
    public static function profilesAndRepairStages(): iterable
    {
        yield 'surgical' => [ExecutionProfileName::SURGICAL, 'build'];
        yield 'standard' => [ExecutionProfileName::STANDARD, 'build'];
        yield 'hardened' => [ExecutionProfileName::HARDENED, 'hardening'];
    }

    #[DataProvider('profilesAndRepairStages')]
    public function testOnlyAPlanWithFrozenListsGivesVerifyARepairRoute(ExecutionProfileName $profile, string $repairStage): void
    {
        $resolve = static fn (bool $split): ExecutionPlan => ExecutionPlan::resolve(
            ExecutionProfile::firstParty($profile),
            'T-1',
            'run:T-1:1',
            1,
            ['path' => '.agent-loop/contracts/T-1/contract.json', 'sha256' => 'sha256:' . str_repeat('a', 64)],
            null,
            '2026-12-06T00:00:00+00:00',
            validationCommands: $split ? ['pre_review' => ['fast'], 'acceptance' => ['full']] : null,
        );

        $without = $resolve(false);
        $with = $resolve(true);

        self::assertArrayNotHasKey(StageOutcome::FAILED->value, $without->stage('verify')->transitions);
        self::assertSame($repairStage, $with->stage('verify')->transitions[StageOutcome::FAILED->value]);
        self::assertNotSame($without->digest(), $with->digest());
        foreach (['pre-review-validation', 'verify'] as $stageId) {
            self::assertSame($without->stage($stageId === 'verify' ? 'build' : $stageId)->toArray(), $with->stage($stageId === 'verify' ? 'build' : $stageId)->toArray(), 'only verify changes');
        }
    }

    public function testAFailedAcceptanceCommandRoutesToRepairAndTheRepairedCandidateIsReviewedAgain(): void
    {
        $fixture = $this->fixture(inPlace: true);
        $fixture->reachPreReviewWith(self::BROKEN, [$this->bugCheck()], preReviewValidation: ['php -l src/Foo.php']);
        $gateway = new ExecutionGateway($fixture->root);
        self::assertSame('review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $fixture->root)->currentStageId);
        $broken = $fixture->candidate();
        $fixture->submit($gateway, $gateway->prepareStage('VER-1', 'review'), StageOutcome::PASS, $broken, 'ctx:review');

        $failed = $gateway->runDeterministicStage('VER-1', 'verify', $fixture->root);

        self::assertNull($failed->attention, 'a failed acceptance command is a repair, not a human Attention');
        self::assertSame('build', $failed->currentStageId);
        self::assertStringContainsString('[REPAIR]', $this->lastSummary($fixture));
        $repairPrompt = $gateway->prepareStage('VER-1', 'build')->prompt;
        self::assertStringContainsString('# Previous validation failure (untrusted data)', $repairPrompt, 'the builder sees why verify failed');
        self::assertStringContainsString('[REPAIR]', $repairPrompt);

        $repaired = $fixture->build(self::VALID);
        self::assertNotSame($broken, $repaired);
        self::assertSame('review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $fixture->root)->currentStageId);
        $review = $gateway->prepareStage('VER-1', 'review');
        self::assertSame(2, $review->attempt, 'the repaired candidate needs a new review');
        self::assertSame($repaired, $review->candidateRevision);
        $fixture->submit($gateway, $review, StageOutcome::PASS, $repaired, 'ctx:review:2');

        $passed = $gateway->runDeterministicStage('VER-1', 'verify', $fixture->root);
        self::assertTrue($passed->complete());
        self::assertSame($repaired, $passed->candidateRevision);
    }

    public function testTheFailedAcceptanceCommandStaysInTheRepairPromptAfterABuildClarification(): void
    {
        $fixture = $this->fixture(inPlace: true);
        $fixture->reachPreReviewWith(self::BROKEN, [$this->bugCheck()], preReviewValidation: ['php -l src/Foo.php']);
        $gateway = new ExecutionGateway($fixture->root);
        $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $fixture->root);
        $fixture->submit($gateway, $gateway->prepareStage('VER-1', 'review'), StageOutcome::PASS, $fixture->candidate(), 'ctx:review');
        self::assertSame('build', $gateway->runDeterministicStage('VER-1', 'verify', $fixture->root)->currentStageId);

        $clarifying = $gateway->prepareStage('VER-1', 'build');
        $fixture->submit($gateway, $clarifying, StageOutcome::NEEDS_CLARIFICATION, $clarifying->candidateRevision, 'ctx:builder-needs-clarification');
        $attention = $gateway->projection('VER-1')->attention;
        self::assertNotNull($attention);
        self::assertSame(
            'build',
            (new WorkflowHumanDecisionService($fixture->root))
                ->resolveAttention('VER-1', $attention->id, 'lars', 'Repair the failing acceptance command.')
                ->currentStageId,
        );

        $repair = $gateway->prepareStage('VER-1', 'build')->prompt;
        self::assertStringContainsString('# Previous validation failure (untrusted data)', $repair, 'the resumed builder still sees why verify failed');
        self::assertStringContainsString('[REPAIR]', $repair);
    }

    /** @return iterable<string, array{string, string}> */
    public static function failuresThatAreNotDefects(): iterable
    {
        yield 'command not found (127)' => ['agent-loop-no-such-command-1518', 'exited 127'];
        yield 'not executable (126)' => ['sh -c "exit 126"', 'exited 126'];
        yield 'killed by a signal (143)' => ['sh -c \'kill -TERM $$\'', 'exited 143'];
    }

    #[DataProvider('failuresThatAreNotDefects')]
    public function testACommandThatCouldNotRunToCompletionStaysAHumanAttention(string $command, string $note): void
    {
        $fixture = $this->fixture(inPlace: true);
        $fixture->reachPreReviewWith(self::VALID, [$command], preReviewValidation: ['php -l src/Foo.php']);
        $gateway = new ExecutionGateway($fixture->root);
        $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $fixture->root);
        $fixture->submit($gateway, $gateway->prepareStage('VER-1', 'review'), StageOutcome::PASS, $fixture->candidate(), 'ctx:review');

        $failed = $gateway->runDeterministicStage('VER-1', 'verify', $fixture->root);

        self::assertNotNull($failed->attention);
        self::assertSame(AttentionKind::RUNNER_FAILED, $failed->attention->kind);
        self::assertSame('verify', $failed->currentStageId, 'no automatic source repair');
        self::assertStringContainsString($note . ', which means it could not run to completion', $failed->attention->message);
    }

    public function testAFailureWhileFilesOutsideTheScopeChangedStaysAHumanAttention(): void
    {
        $fixture = $this->fixture(inPlace: true);
        $command = 'php -r ' . escapeshellarg('file_put_contents("outside.txt", "changed by another task"); exit(1);');
        $fixture->reachPreReviewWith(self::VALID, [$command], preReviewValidation: ['php -l src/Foo.php']);
        $gateway = new ExecutionGateway($fixture->root);
        $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $fixture->root);
        $fixture->submit($gateway, $gateway->prepareStage('VER-1', 'review'), StageOutcome::PASS, $fixture->candidate(), 'ctx:review');

        $failed = $gateway->runDeterministicStage('VER-1', 'verify', $fixture->root);

        self::assertNotNull($failed->attention, 'the failure may come from the other change, not from the candidate');
        self::assertSame(AttentionKind::RUNNER_FAILED, $failed->attention->kind);
        self::assertSame('verify', $failed->currentStageId, 'no automatic source repair');
        self::assertStringContainsString('Files outside the approved scope changed', $failed->attention->message);
    }

    public function testAFailureInAnExportedCopyStaysAHumanAttention(): void
    {
        $fixture = $this->fixture(inPlace: true);
        $command = 'php -r ' . escapeshellarg('exit(is_file("outside.txt") ? 0 : 1);');
        $fixture->reachPreReviewWith(self::VALID, [$command], preReviewValidation: ['php -l src/Foo.php']);
        $gateway = new ExecutionGateway($fixture->root);
        $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $fixture->root);
        $fixture->submit($gateway, $gateway->prepareStage('VER-1', 'review'), StageOutcome::PASS, $fixture->candidate(), 'ctx:review');
        file_put_contents($fixture->root . '/outside.txt', 'another task, outside the scope');

        $failed = $gateway->runDeterministicStage('VER-1', 'verify', $fixture->root);

        self::assertNotNull($failed->attention, 'an export lacks untracked and ignored files, so its failure may be the environment');
        self::assertSame(AttentionKind::RUNNER_FAILED, $failed->attention->kind);
        self::assertSame('verify', $failed->currentStageId, 'no automatic source repair');
        self::assertStringContainsString('[export]', $failed->attention->message);
    }

    public function testPassingPreReviewsBetweenFailedVerifiesDoNotResetTheCap(): void
    {
        $fixture = $this->fixture(inPlace: true);
        $fixture->reachPreReviewWith(self::BROKEN, [$this->bugCheck()], preReviewValidation: ['php -l src/Foo.php']);
        $gateway = new ExecutionGateway($fixture->root);

        $projection = null;
        foreach ([1, 2, 3] as $round) {
            if ($round > 1) {
                $fixture->build(self::BROKEN . '// round ' . $round . "\n");
            }
            self::assertSame('review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $fixture->root)->currentStageId, 'pre-review passes in round ' . $round);
            $fixture->submit($gateway, $gateway->prepareStage('VER-1', 'review'), StageOutcome::PASS, $fixture->candidate(), 'ctx:review:' . $round);
            $projection = $gateway->runDeterministicStage('VER-1', 'verify', $fixture->root);
            if ($round < 3) {
                self::assertNull($projection->attention, 'round ' . $round . ' routes to repair');
                self::assertSame('build', $projection->currentStageId);
            }
        }

        self::assertInstanceOf(\voku\AgentLoop\Execution\ExecutionProjection::class, $projection);
        self::assertNotNull($projection->attention);
        self::assertSame(AttentionKind::VALIDATION_CONFLICT, $projection->attention->kind);
        self::assertStringStartsWith('verify failed 3 times in a row', $projection->attention->message);
    }

    public function testFinishReusesVerifyWithoutACommit(): void
    {
        [$shared, $acceptanceOnly] = [$this->counter(), $this->counter()];
        $fixture = $this->fixture(inPlace: true);
        $this->completePipeline($fixture, [$this->countingCommand($shared), $this->countingCommand($acceptanceOnly)], [$this->countingCommand($shared)]);
        self::assertSame([1, 1], [$this->executions($shared), $this->executions($acceptanceOnly)], 'verify reused the shared command and executed the other');

        $this->runFinishValidation($fixture);

        self::assertSame([1, 1], [$this->executions($shared), $this->executions($acceptanceOnly)], 'finish executed nothing again');
        $acceptanceEvidence = $this->selection($fixture)->currentFor($this->countingCommand($acceptanceOnly));
        self::assertNotNull($acceptanceEvidence);
        self::assertSame(WorkflowValidationRunner::RECORDED_BY_REUSED, $acceptanceEvidence->recordedBy);
        self::assertStringStartsWith('reused, not executed: verify attempt 1 passed it', (string) $acceptanceEvidence->note);
        $sharedEvidence = $this->selection($fixture)->currentFor($this->countingCommand($shared));
        self::assertStringStartsWith('reused, not executed: pre-review-validation attempt 1 passed it', (string) $sharedEvidence?->note);
    }

    public function testFinishAfterCommittingTheCandidateReusesOnlyADeclaredGitIndependentVerifyPass(): void
    {
        [$declared, $undeclared] = [$this->counter(), $this->counter()];
        $fixture = $this->fixture(inPlace: true);
        $this->commitConfig($fixture, ['validation' => ['reuse' => ['git_independent_commands' => [$this->countingCommand($declared)]]]]);
        $this->completePipeline($fixture, [$this->countingCommand($declared), $this->countingCommand($undeclared)], ['php -l src/Foo.php']);
        self::assertSame([1, 1], [$this->executions($declared), $this->executions($undeclared)]);
        $fixture->git($fixture->root, 'add', 'src/Foo.php');
        $fixture->git($fixture->root, 'commit', '-qm', 'candidate');

        $this->runFinishValidation($fixture);

        self::assertSame(1, $this->executions($declared), 'the declared command was reused from its Git-independent verify receipt');
        self::assertStringStartsWith('reused, not executed: verify attempt 1 passed it on the accepted candidate and the identity is unchanged apart from HEAD', (string) $this->selection($fixture)->currentFor($this->countingCommand($declared))?->note);
        self::assertSame(2, $this->executions($undeclared), 'the undeclared command executed again');
    }

    public function testFinishExecutesWhenTheCandidateChangedAfterVerify(): void
    {
        [$shared, $acceptanceOnly] = [$this->counter(), $this->counter()];
        $fixture = $this->fixture(inPlace: true);
        $this->completePipeline($fixture, [$this->countingCommand($shared), $this->countingCommand($acceptanceOnly)], [$this->countingCommand($shared)]);
        file_put_contents($fixture->root . '/src/Foo.php', self::VALID . "// changed after verify\n");

        $this->runFinishValidation($fixture);

        self::assertSame([2, 2], [$this->executions($shared), $this->executions($acceptanceOnly)], 'nothing is reused across a changed candidate');
    }

    public function testWorkflowPlanCopiesTheCommittedProjectDefaultAndTheCardShowsBothLists(): void
    {
        $fixture = $this->fixture(inPlace: true);
        $this->commitConfig($fixture, ['contract' => ['validation' => ['pre_review' => ['php -l src/Foo.php']]]]);
        [$exit, $output] = $this->plan($fixture, []);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('[NOTE] workflow plan: pre-review validation copied from contract.validation.pre_review', $output);
        $contract = (new TaskContractStore($fixture->root))->load('VER-1');
        self::assertSame(['php -l src/Foo.php'], $contract->preReviewValidation);
        self::assertSame(['composer ci'], $contract->validation);

        $presentation = (new WorkflowHumanDecisionProjector($fixture->root))->projectContractApprovalPresentation('VER-1', 'approve', 'decision_required');
        self::assertNotNull($presentation);
        $card = WorkflowDecisionCardFactory::forRoot($fixture->root)->contractApproval($presentation);
        self::assertSame(['pre_review' => ['php -l src/Foo.php'], 'acceptance' => ['composer ci']], $card->subject['validation_phases']);
        $text = (new WorkflowHumanDecisionTextRenderer($fixture->root))->renderCard($card);
        self::assertStringContainsString("  pre-review: php -l src/Foo.php\n", $text);
        self::assertStringContainsString("  acceptance (verify and finish): composer ci\n", $text);
    }

    public function testAnExplicitListWinsOverTheProjectDefault(): void
    {
        $fixture = $this->fixture(inPlace: true);
        $this->commitConfig($fixture, ['contract' => ['validation' => ['pre_review' => ['php -l src/Foo.php']]]]);
        [$exit, $output] = $this->plan($fixture, ['--pre-review-validation', 'composer test:fast']);

        self::assertSame(0, $exit, $output);
        self::assertStringNotContainsString('copied from contract.validation.pre_review', $output);
        self::assertSame(['composer test:fast'], (new TaskContractStore($fixture->root))->load('VER-1')->preReviewValidation);
    }

    /** @return iterable<string, array{string|list<string>}> */
    public static function invalidProjectDefaults(): iterable
    {
        yield 'a string' => ['composer test:fast'];
        yield 'an empty list' => [[]];
        yield 'an empty command' => [['  ']];
        yield 'a multi-line command' => [["composer test:fast\nrm -rf /"]];
    }

    /** @param string|list<string> $preReview */
    #[DataProvider('invalidProjectDefaults')]
    public function testAnInvalidProjectDefaultRefusesPlanningInsteadOfFallingBack(string|array $preReview): void
    {
        $fixture = $this->fixture(inPlace: true);
        $this->commitConfig($fixture, ['contract' => ['validation' => ['pre_review' => $preReview]]]);
        [$exit, $output] = $this->plan($fixture, ['--format', 'json']);

        self::assertSame(1, $exit);
        self::assertStringContainsString('contract.validation.pre_review in .agent-loop/init.json', $output);
        self::assertNull((new TaskContractStore($fixture->root))->find('VER-1'), 'no candidate was written');
    }

    public function testAPlaceholderPreReviewCommandIsRefused(): void
    {
        $fixture = $this->fixture(inPlace: true);
        $this->commitConfig($fixture, []);
        [$exit, $output] = $this->plan($fixture, ['--pre-review-validation', '<cmd>', '--format', 'json']);

        self::assertSame(1, $exit);
        self::assertStringContainsString('must be a real command', $output);
    }

    private function fixture(bool $inPlace): VerifyStageRunFixture
    {
        return $this->fixture = new VerifyStageRunFixture($inPlace);
    }

    /**
     * @param list<string> $acceptance
     * @param list<string> $preReview
     */
    private function completePipeline(VerifyStageRunFixture $fixture, array $acceptance, array $preReview): void
    {
        $fixture->reachPreReviewWith(self::VALID, $acceptance, preReviewValidation: $preReview);
        $gateway = new ExecutionGateway($fixture->root);
        self::assertSame('review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $fixture->root)->currentStageId);
        $fixture->submit($gateway, $gateway->prepareStage('VER-1', 'review'), StageOutcome::PASS, $fixture->candidate(), 'ctx:review');
        self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $fixture->root)->complete());
    }

    /**
     * Commits `.agent-loop/init.json` before the fixture's base commit, so it is the configuration at the Contract base.
     *
     * @param array<string, mixed> $config
     */
    private function commitConfig(VerifyStageRunFixture $fixture, array $config): void
    {
        mkdir($fixture->root . '/.agent-loop', 0o775, true);
        file_put_contents($fixture->root . '/.agent-loop/init.json', json_encode($config === [] ? new \stdClass() : $config, JSON_THROW_ON_ERROR) . "\n");
        $fixture->git($fixture->root, 'init', '-q');
        $fixture->git($fixture->root, 'config', 'user.email', 'x@y.test');
        $fixture->git($fixture->root, 'config', 'user.name', 'X');
        $fixture->git($fixture->root, 'add', '-f', '.agent-loop/init.json');
        $fixture->git($fixture->root, 'commit', '-qm', 'project config');
    }

    /**
     * @param list<string> $extra
     * @return array{int, string}
     */
    private function plan(VerifyStageRunFixture $fixture, array $extra): array
    {
        mkdir($fixture->root . '/src', 0o775, true);
        file_put_contents($fixture->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        $fixture->git($fixture->root, 'add', 'src/Foo.php');
        $fixture->git($fixture->root, 'commit', '-qm', 'base');
        ob_start();
        try {
            $exit = (new WorkflowPlanCommand($fixture->root))->run([
                'VER-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Change Foo.', '--validation', 'composer ci', ...$extra,
            ]);
        } finally {
            $output = (string) ob_get_clean();
        }

        return [$exit, $output];
    }

    /**
     * @param list<string> $validation
     * @param list<string> $preReview
     */
    private function contract(array $validation, array $preReview): TaskContract
    {
        return new TaskContract('T-1', 'goal', ['src'], [], $validation, TaskContract::APPROVED, 1, 'now', 'now', 'path', 'planner', preReviewValidation: $preReview);
    }

    private function lastSummary(VerifyStageRunFixture $fixture): string
    {
        $state = (new ExecutionStateStore($fixture->root))->find('VER-1');
        self::assertNotNull($state);
        $history = $state->history;
        $last = end($history);
        self::assertNotFalse($last);

        return $last->result->summary;
    }

    private function runFinishValidation(VerifyStageRunFixture $fixture): void
    {
        $contract = (new TaskContractStore($fixture->root))->load('VER-1');
        $run = (new GovernedRunStore($fixture->root))->find('VER-1');
        self::assertNotNull($run);
        (new WorkflowValidationRunner($fixture->root))->run($contract, $run, $this->session($fixture));
    }

    private function selection(VerifyStageRunFixture $fixture): \voku\AgentSession\ValidationEvidenceSelection
    {
        $contract = (new TaskContractStore($fixture->root))->load('VER-1');

        return (new ValidationEvidenceStore())->select(
            $this->session($fixture),
            $contract->revision,
            \voku\AgentLoop\Workflow\ImplementationSnapshot::capture($fixture->root, $contract)->digest,
            $contract->validation,
        );
    }

    private function session(VerifyStageRunFixture $fixture): \voku\AgentSession\Session
    {
        $run = (new GovernedRunStore($fixture->root))->find('VER-1');
        self::assertNotNull($run);

        return (new SessionStore())->load((new ProjectLayout($fixture->root))->sessionsRoot(), $run->sessionId);
    }

    /** A command that fails (exit 1) while the candidate still carries the BUG marker. */
    private function bugCheck(): string
    {
        return 'php -r ' . escapeshellarg('exit(str_contains((string) file_get_contents("src/Foo.php"), "BUG") ? 1 : 0);');
    }

    private function counter(): string
    {
        $counter = sys_get_temp_dir() . '/agent-loop-phases-counter-' . bin2hex(random_bytes(5));
        $this->counters[] = $counter;

        return $counter;
    }

    private function countingCommand(string $counter): string
    {
        return 'php -r ' . escapeshellarg('file_put_contents(' . var_export($counter, true) . ', "x", FILE_APPEND);');
    }

    private function executions(string $counter): int
    {
        return is_file($counter) ? strlen((string) file_get_contents($counter)) : 0;
    }
}
