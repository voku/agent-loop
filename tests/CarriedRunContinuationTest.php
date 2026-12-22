<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLearning\RunLearningDecisionStatus;
use voku\AgentLearning\RunLearningDecisionStore;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Execution\AttentionResolutionStore;
use voku\AgentLoop\Execution\ExecutionPlan;
use voku\AgentLoop\Execution\ExecutionProfileSelectionStore;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\StageArtifactObservation;
use voku\AgentLoop\Execution\StageCandidateObservation;
use voku\AgentLoop\Execution\StageExecutionBundle;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Execution\StageResult;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\CanonicalJson;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunRetentionInventory;
use voku\AgentLoop\Run\RunVerificationReceiptStore;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\HumanReviewDiffCollector;
use voku\AgentLoop\Workflow\ImplementationSnapshot;
use voku\AgentLoop\Workflow\ReviewAcknowledgementStore;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionService;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowExecutionProfileCommand;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionProjector;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;
use voku\AgentLoop\Workflow\WorkflowRunPreparationResult;
use voku\AgentLoop\Workflow\WorkflowRunPreparer;
use voku\AgentLoop\Workflow\WorkflowStatusCommand;
use voku\AgentLoop\Run\RunPolicyEvaluation;
use voku\AgentMap\Inspect\MapReadiness;
use voku\AgentSession\SessionStatus;
use voku\AgentSession\SessionStore;

/**
 * #1263 item 10: a revision that only carries the human approval of an open Run (a focused-test scope
 * extension) continues that Run at its execution stage instead of replacing it.
 */
final class CarriedRunContinuationTest extends TestCase
{
    private const string TASK = 'CARRY-1';

    private string $root;
    private string $base = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-carried-run-' . bin2hex(random_bytes(5));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    /** The plan a continued Run lost is not resolved again; the way out that enter names has to work. */
    public function testAContinuedRunWithoutItsPlanIsRefusedUntilTheTaskIsPlannedAgain(): void
    {
        $lost = $this->enteredAtBuild();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $this->enterJson();
        unlink($this->runFile('execution-plan.json'));

        $refused = $this->enterJson(1);
        self::assertFalse($refused['mutation_ready']);
        self::assertStringContainsString(
            'Execution plan of the continued governed Run ' . $lost->runId . ' is missing. Restore .agent-loop/runs/CARRY-1/execution-plan.json from a copy, or plan the task again with agent-loop workflow plan CARRY-1 --supersede.',
            implode("\n", array_column($refused['blockers'], 'message')),
        );
        self::assertFileDoesNotExist($this->runFile('execution-plan.json'));

        $this->planJson('--file', 'src/Foo.php', '--goal', 'Plan the task again.', '--validation', 'php -l src/Foo.php');
        $this->approve(3);
        $this->enterJson();
        self::assertNotSame($lost->runId, $this->governedRun()->runId);
        self::assertSame('investigate', $this->state()->currentStageId);
    }

    public function testACarriedSuccessorContinuesTheOpenRunAtItsExecutionStage(): void
    {
        $before = $this->enteredAtBuild();
        $planDigest = (new ExecutionPlanStore($this->root))->load(self::TASK)->digest();
        $stateBefore = $this->state();
        $snapshotBefore = (string) file_get_contents($this->runFile('contract.json'));

        $plan = $this->planJson('--add-scope', 'tests/FooTest.php');
        self::assertSame('command', $plan['next_action_kind']);
        $session = (new SessionStore())->activeForTask($this->sessionsRoot(), self::TASK);
        self::assertSame($before->sessionId, $session?->id, 'the carry keeps the Session the Run continues in');

        $enter = $this->enterJson();

        self::assertSame('continued', $enter['run_transition']);
        $after = $this->governedRun();
        self::assertSame($before->runId, $after->runId);
        self::assertSame($before->sessionId, $after->sessionId);
        self::assertSame($before->preparedAt, $after->preparedAt);
        self::assertSame(SessionStatus::ACTIVE, (new SessionStore())->load($this->sessionsRoot(), $after->sessionId)->status);
        self::assertSame($planDigest, (new ExecutionPlanStore($this->root))->load(self::TASK)->digest());

        $state = $this->state();
        self::assertSame('build', $state->currentStageId);
        self::assertSame(1, $state->currentAttempt);
        self::assertSame(1, $state->contractRevision);
        self::assertSame($stateBefore->toArray()['history'], $state->toArray()['history']);
        self::assertSame(['investigate'], array_map(static fn ($accepted): string => $accepted->result->stageId, $state->history));

        $document = $this->runDocument();
        self::assertSame(2, $document['contract_revision']);
        self::assertNotSame($before->contractSource['sha256'], $document['contract_source']['sha256']);
        self::assertSame(['contract_revision' => 1, 'contract_source' => $before->contractSource], $document['execution_anchor']);
        self::assertCount(1, $document['carried_revisions']);
        $entry = $document['carried_revisions'][0];
        $approved = (new TaskContractStore($this->root))->supersededRevisions(self::TASK)[0];
        self::assertSame(1, $entry['from_contract_revision']);
        self::assertSame($before->contractSource, $entry['from_contract_source']);
        self::assertSame(2, $entry['to_contract_revision']);
        self::assertSame($document['contract_source'], $entry['to_contract_source']);
        self::assertSame(['approved_at' => $approved->approvedAt, 'approved_by' => 'lars', 'recorded_by' => null, 'revision' => 1], $entry['approval']);
        self::assertSame(['tests/FooTest.php'], $entry['scope_added']);
        self::assertSame(['tests/**/*Test.php'], $entry['patterns']);
        self::assertSame('claude', $entry['added_by']);
        self::assertSame($before->sessionId, $entry['session_id']);
        self::assertIsString($entry['continued_at']);
        self::assertFalse($entry['new_human_approval']);
        self::assertDirectoryDoesNotExist((new ProjectLayout($this->root))->runHistoryRoot(self::TASK));

        // The snapshot of the revision the Run left is kept; the Run directory now holds the carried revision.
        self::assertSame($snapshotBefore, file_get_contents($this->runFile('carried/rev-001/contract.json')));
        self::assertSame(file_get_contents((new TaskContractStore($this->root))->path(self::TASK)), file_get_contents($this->runFile('contract.json')));

        $continuation = $enter['manifest']['references']['run_continuation'];
        self::assertSame('continued', $continuation['state']);
        self::assertSame($before->runId, $continuation['run_id']);
        self::assertSame(1, $continuation['from_revision']);
        self::assertSame(2, $continuation['to_revision']);
        self::assertSame(1, $continuation['execution_anchor_revision']);
        self::assertSame([
            'state' => 'carried',
            'carried_from_revision' => 1,
            'approved_by' => 'lars',
            'approved_at' => $approved->approvedAt,
            'new_human_approval' => false,
        ], $continuation['approval']);
        self::assertSame(['tests/FooTest.php'], $continuation['scope_added']);
        self::assertSame(['implementation_snapshot', 'validation', 'review_acknowledgement'], $continuation['invalidated']);
        self::assertSame(1, $enter['manifest']['references']['approval']['approval_carried_from_revision']);
        self::assertSame('prepared', $enter['manifest']['references']['execution_plan']['state']);
        self::assertSame(['state' => 'in_progress', 'current_stage' => 'build'], $enter['manifest']['references']['execution_plan']['pipeline']);
    }

    public function testTheContinuedRunExecutesTheExtendedScopeUnderItsPlanRevision(): void
    {
        $this->enteredAtBuild();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $this->enterJson();
        $gateway = new ExecutionGateway($this->root);

        $binding = $gateway->observeCurrentExecutionBinding(self::TASK);
        self::assertNotNull($binding);
        self::assertSame(1, $binding->contractRevision);
        self::assertSame(2, $binding->currentContractRevision);
        self::assertNull($gateway->observePendingAttention(self::TASK));

        $build = $gateway->prepareStage(self::TASK, 'build');
        self::assertSame(1, $build->contractRevision);
        self::assertSame(1, $build->attempt);
        self::assertContains('tests/FooTest.php', $build->allowedScope);
        // The prompt names the revision result claims must match, and the carried one separately (#1358).
        self::assertStringContainsString("\nContract revision: 1\nCurrent Contract revision (carried): 2\n", $build->prompt);

        // The build writes the focused test file the carried revision added.
        mkdir($this->root . '/tests');
        file_put_contents($this->root . '/tests/FooTest.php', "<?php\n");
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        $candidate = $this->candidate();
        $gateway->recordStageCandidate(new StageCandidateObservation(
            $build->taskId,
            $build->runId,
            $build->contractRevision,
            $build->executionPlanDigest,
            $build->stageId,
            $build->attempt,
            $build->candidateRevision,
            $candidate,
        ));
        $this->submit($gateway, $build, StageOutcome::COMPLETED, $candidate);

        $projection = $gateway->projection(self::TASK);
        self::assertSame('pre-review-validation', $projection->currentStageId);
        self::assertSame(1, $projection->contractRevision);
        self::assertSame($candidate, $projection->candidateRevision);

        // A human action on this execution is bound to its anchor revision, not to a later Contract.
        $contracts = new TaskContractStore($this->root);
        self::assertSame(1, $contracts->withApprovedRevision(self::TASK, 1, static fn (): \voku\AgentLoop\Execution\ExecutionProjection => $projection)->contractRevision);
        $this->expectExceptionMessage('ATTENTION_RESOLUTION_STALE');
        $contracts->withApprovedRevision(self::TASK, 3, static fn (): \voku\AgentLoop\Execution\ExecutionProjection => $projection);
    }

    /** The public host API reads pending Attention of a continued Run against its anchored plan revision. */
    public function testPendingAttentionOfAContinuedRunIsReadAgainstItsPlanRevision(): void
    {
        $this->enteredAtBuild();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $this->enterJson();
        $gateway = new ExecutionGateway($this->root);
        $build = $gateway->prepareStage(self::TASK, 'build');
        $this->submit($gateway, $build, StageOutcome::NEEDS_CLARIFICATION, $build->candidateRevision);

        $pending = (new WorkflowHumanDecisionService($this->root))->pendingAttention(self::TASK);

        self::assertNotNull($pending);
        self::assertSame(1, $pending->contractRevision);
        self::assertSame($build->executionPlanDigest, $pending->executionPlanDigest);
        self::assertContains('tests/FooTest.php', $pending->scope);
    }

    public function testPendingAttentionForbidsSuccessfulReceiptsEvenThroughTheWriter(): void
    {
        $run = $this->enteredAtBuild();
        $this->pendingBuildAttention();
        $contract = (new TaskContractStore($this->root))->load(self::TASK);
        $receipts = new RunVerificationReceiptStore($this->root);
        $sessions = new SessionStore();
        $session = $sessions->load($this->sessionsRoot(), $run->sessionId);
        $snapshot = ImplementationSnapshot::capture($this->root, $contract)->digest;
        $passed = [['command' => 'php -l src/Foo.php', 'status' => 'passed', 'exit_code' => 0, 'executed_at' => '2026-11-29T09:00:00+00:00', 'recorded_by' => 'fixture', 'duration_ms' => 10]];
        foreach (['satisfied', 'accepted_risk'] as $verdict) {
            try {
                $receipts->record($run, $contract, $session, $snapshot, $verdict, $passed);
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('pending Attention', $exception->getMessage());
                self::assertNull($receipts->find(self::TASK));

                continue;
            }
            self::fail('Wrote ' . $verdict . ' with unresolved Attention.');
        }
        self::assertSame(SessionStatus::ACTIVE, $sessions->load($this->sessionsRoot(), $run->sessionId)->status);
    }

    public function testAlternateFinishOptionsCannotConcludeWithPendingAttention(): void
    {
        $run = $this->enteredAtBuild();
        $this->pendingBuildAttention();
        foreach ([['--finding', 'F-1483', '--by', 'lars'], ['--follow-up-ref', 'GH-1483', '--by', 'lars'], ['--revalidate']] as $options) {
            [$exit, $output] = $this->frontDoor('finish', [self::TASK, '--format=json', ...$options]);
            self::assertSame(2, $exit, $output);
            self::assertSame('decision_required', $this->decode($output)['next_action_kind'], $output);
            self::assertNotNull((new ExecutionGateway($this->root))->observePendingAttention(self::TASK));
            self::assertNull((new RunVerificationReceiptStore($this->root))->find(self::TASK));
            self::assertSame(SessionStatus::ACTIVE, (new SessionStore())->load($this->sessionsRoot(), $run->sessionId)->status);
        }
    }

    /**
     * #1482: a pending execution Attention leaves an open Run in policy state incomplete, yet it is a human decision,
     * so enter and finish exit 2 in JSON and text alike. A finish whose explicit option is refused while the decision
     * is pending fails in both formats with that same exit 2. On 51872dd every one of these exited 1.
     */
    public function testAPendingAttentionOnAnOpenRunExitsTwoFromEnterAndFinishInJsonAndText(): void
    {
        $this->enteredAtBuild();
        $this->pendingBuildAttention();

        foreach (['enter', 'finish'] as $command) {
            [$exit, $output] = $this->frontDoor($command, [self::TASK, '--format=json']);
            $payload = $this->decode($output);
            self::assertSame([2, 'decision_required', 'incomplete'], [$exit, $payload['next_action_kind'], $payload['manifest']['state']], $command . ' JSON');
            [$exit, $output] = $this->frontDoor($command, [self::TASK]);
            self::assertSame(2, $exit, $command . ' text: ' . $output);
            self::assertStringContainsString('State: incomplete', $output, $command . ' text');
        }

        $refused = [self::TASK, '--learning', 'no_durable_learning', '--by', 'lars'];
        [$exit, $output] = $this->frontDoor('finish', [...$refused, '--format=json']);
        $payload = $this->decode($output);
        self::assertSame(['finish.closeout_failed', 'decision_required'], [$payload['blockers'][0]['code'] ?? null, $payload['next_action_kind']], $output);
        self::assertSame(2, $exit, 'a refused finish while the decision is pending exits 2 in JSON');
        [$exit] = $this->frontDoor('finish', $refused);
        self::assertSame(2, $exit, 'and in text, where the refusal is re-thrown');
    }

    /**
     * The anchor revision no longer pins the Contract scope once a carried revision continues the Run, so an
     * Attention card a human reviewed before the carry is stale; the refreshed card resolves.
     */
    public function testAnAttentionCardReviewedBeforeTheCarryIsStaleAfterTheContinuation(): void
    {
        $this->enteredAtBuild();
        $gateway = new ExecutionGateway($this->root);
        $build = $gateway->prepareStage(self::TASK, 'build');
        $this->submit($gateway, $build, StageOutcome::NEEDS_CLARIFICATION, $build->candidateRevision);
        $service = new WorkflowHumanDecisionService($this->root);
        $reviewed = $service->pendingAttention(self::TASK);
        self::assertNotNull($reviewed);
        self::assertNotContains('tests/FooTest.php', $reviewed->scope);

        $this->planJson('--add-scope', 'tests/FooTest.php');
        // The continued Run still waits on the human (#1482): enter reports the decision, is not mutation-ready
        // and exits 2, the exit of every pending human decision; hosts route on next_action_kind.
        $entered = $this->enterJson(2);
        self::assertSame('continued', $entered['run_transition']);
        self::assertSame('decision_required', $entered['next_action_kind']);
        self::assertFalse($entered['mutation_ready']);

        try {
            $service->resolveAttention(self::TASK, $reviewed->attention->id, 'lars', 'Proceed.', $reviewed);
            self::fail('A card reviewed against the narrower scope must not resolve the continued Run.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('ATTENTION_RESOLUTION_STALE', $exception->getMessage());
        }
        self::assertNotNull($gateway->projection(self::TASK)->attention, 'the stale card resolved the Attention');

        $current = $service->pendingAttention(self::TASK);
        self::assertNotNull($current);
        self::assertContains('tests/FooTest.php', $current->scope);
        self::assertNull($service->resolveAttention(self::TASK, $current->attention->id, 'lars', 'Proceed.', $current)->attention);
    }

    /**
     * The carry copies the approved surfaces and ordered pre-review list unchanged, so an unchanged intent
     * continues the Run (#1492).
     */
    public function testACarryKeepsSurfacesAndThePreReviewListAndContinuesTheRun(): void
    {
        $before = $this->enteredAtBuildWithIntent();

        $this->planJson('--add-scope', 'tests/FooTest.php');
        $carried = (new TaskContractStore($this->root))->load(self::TASK);
        self::assertSame(1, $carried->approvalCarriedFromRevision);
        self::assertSame(['cli', 'docs'], $carried->surfaces);
        self::assertSame(['php -l src/Foo.php', 'php -r "exit(0);"'], $carried->preReviewValidation);

        self::assertSame('continued', $this->enterJson()['run_transition']);
        self::assertSame($before->runId, $this->governedRun()->runId);
    }

    /** @return iterable<string, array{0: string, 1: list<string>|null}> */
    public static function changedIntent(): iterable
    {
        yield 'surface added' => ['surfaces', ['ui', 'cli', 'docs']];
        yield 'surface removed' => ['surfaces', ['cli']];
        yield 'surfaces replaced' => ['surfaces', ['ui', 'auth']];
        yield 'all surfaces removed' => ['surfaces', null];
        yield 'pre-review command added' => ['pre_review_validation', ['php -l src/Foo.php', 'php -r "exit(0);"', 'php -v']];
        yield 'pre-review command replaced' => ['pre_review_validation', ['php -l src/Foo.php', 'php -v']];
        yield 'pre-review command removed' => ['pre_review_validation', ['php -l src/Foo.php']];
        yield 'pre-review commands reordered' => ['pre_review_validation', ['php -r "exit(0);"', 'php -l src/Foo.php']];
        yield 'pre-review policy removed' => ['pre_review_validation', null];
    }

    /**
     * A carried revision whose surfaces or ordered pre-review list differ from the Run's revision is changed
     * intent: the earlier approval never continues the Run under it (#1492).
     *
     * @param list<string>|null $value
     */
    #[DataProvider('changedIntent')]
    public function testACarriedRevisionWithChangedIntentRefusesTheContinuation(string $field, ?array $value): void
    {
        $this->enteredAtBuildWithIntent();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $this->rewriteJson((new TaskContractStore($this->root))->path(self::TASK), static function (array $contract) use ($field, $value): array {
            self::assertArrayHasKey($field, $contract);
            if ($value === null) {
                unset($contract[$field]);
            } else {
                $contract[$field] = $value;
            }

            return $contract;
        });

        $this->assertRefusedWithoutChangingTheRun('its intent differs from revision 1');
    }

    /** A human's execution-profile selection for the carried revision is never silently replaced by the kept plan. */
    public function testAProfileSelectedForTheCarriedRevisionRefusesTheContinuation(): void
    {
        $this->enteredAtBuild();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        (new ExecutionProfileSelectionStore($this->root))->select(self::TASK, ExecutionProfileName::HARDENED, 'lars');

        $this->assertRefusedWithoutChangingTheRun('execution profile hardened is selected for revision 2');
    }

    /** #1531: on a Run continued under a carried revision, the query form reports the kept plan's profile. */
    public function testTheQueryFormOfExecutionProfileReportsTheContinuedRunsPlan(): void
    {
        $this->enteredAtBuild();
        $profile = (new ExecutionPlanStore($this->root))->load(self::TASK)->profile->value;
        $this->planJson('--add-scope', 'tests/FooTest.php');
        self::assertSame('continued', $this->enterJson()['run_transition']);

        ob_start();
        try {
            $exit = (new WorkflowExecutionProfileCommand($this->root))->run([self::TASK]);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertSame(0, $exit, $output);
        self::assertSame($profile, strtok($output, "\n"));
    }

    /** #1531: the set form says that enter will refuse these stages instead of printing them as if they run. */
    public function testTheSetFormOfExecutionProfileWarnsWhenTheKeptPlanWillRefuseTheSelection(): void
    {
        $this->enteredAtBuild();
        $this->planJson('--add-scope', 'tests/FooTest.php');

        ob_start();
        try {
            $exit = (new WorkflowExecutionProfileCommand($this->root))->run([self::TASK, '--profile', 'hardened', '--by', 'lars']);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('[WARN] workflow execution-profile: revision 2 only carries an earlier approval', $output);
        self::assertStringContainsString('enter refuses to continue that Run with this selection', $output);
    }

    /** A kept plan that no longer binds to the Run is never adopted for the carried revision (#1358). */
    public function testAnExecutionPlanNotBoundToTheRunRefusesTheContinuation(): void
    {
        $this->enteredAtBuild();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $this->unbindExecutionPlan();

        $this->assertRefusedWithoutChangingTheRun('its execution plan is not bound to the Run');
    }

    /** A recorded human resolution the kept plan has not applied yet refuses the continuation at enter (#1358). */
    public function testAnUnappliedAttentionResolutionRefusesTheContinuation(): void
    {
        $this->enteredAtBuild();
        $this->pendingBuildAttention();
        $plan = $this->planJson('--add-scope', 'tests/FooTest.php');
        self::assertSame(1, (new TaskContractStore($this->root))->load(self::TASK)->approvalCarriedFromRevision, (string) json_encode($plan));
        $attentionId = $this->recordUnappliedResolution();

        $this->assertRefusedWithoutChangingTheRun(sprintf('a human resolution of Attention %s is recorded but not yet applied', $attentionId));
    }

    /** The same unapplied resolution at plan time yields an ordinary candidate that needs a human approval (#1358). */
    public function testAnUnappliedAttentionResolutionAtPlanTimeNeedsAHumanApproval(): void
    {
        $this->enteredAtBuild();
        $this->pendingBuildAttention();
        $attentionId = $this->recordUnappliedResolution();

        $plan = $this->planJson('--add-scope', 'tests/FooTest.php');

        self::assertSame(RunPolicyEvaluation::KIND_DECISION_REQUIRED, $plan['next_action_kind']);
        self::assertIsArray($plan['warnings']);
        self::assertStringContainsString(sprintf('a human resolution of Attention %s is recorded but not yet applied', $attentionId), implode("\n", $plan['warnings']));
        $contract = (new TaskContractStore($this->root))->load(self::TASK);
        self::assertSame(TaskContract::CANDIDATE, $contract->status);
        self::assertFalse($contract->hasCarriedApproval());
    }

    /** The kept-plan binding refusal never stops the replacement of a Run whose Session was dropped (#1358). */
    public function testADroppedSessionReplacesTheRunDespiteAnUnboundExecutionPlan(): void
    {
        $before = $this->enteredAtBuild();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $this->dropSession($before);
        $this->unbindExecutionPlan();

        self::assertSame('replaced', $this->enterJson()['run_transition']);
        self::assertNotSame($before->runId, $this->governedRun()->runId);
    }

    /** The unapplied-resolution refusal never stops the replacement of a Run whose Session was dropped (#1358). */
    public function testADroppedSessionReplacesTheRunDespiteAnUnappliedAttentionResolution(): void
    {
        $before = $this->enteredAtBuild();
        $this->pendingBuildAttention();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $this->recordUnappliedResolution();
        $this->dropSession($before);

        self::assertSame('replaced', $this->enterJson()['run_transition']);
        self::assertNotSame($before->runId, $this->governedRun()->runId);
    }

    /**
     * The motivating case: a completed pipeline whose candidate gained a test file outside the approved scope.
     * Carrying the approval for that file continues the Run, and recovery reopens build with its history kept.
     */
    public function testACompletedPipelineRecoversAfterTheCarryAddedTheTestFileItChanged(): void
    {
        $this->enteredAtBuild();
        $gateway = new ExecutionGateway($this->root);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        $candidate = $this->candidate();
        $build = $gateway->prepareStage(self::TASK, 'build');
        $gateway->recordStageCandidate(new StageCandidateObservation(
            $build->taskId,
            $build->runId,
            $build->contractRevision,
            $build->executionPlanDigest,
            $build->stageId,
            $build->attempt,
            $build->candidateRevision,
            $candidate,
        ));
        $this->submit($gateway, $build, StageOutcome::COMPLETED, $candidate);
        $gateway->runDeterministicStage(self::TASK, 'pre-review-validation', $this->root);
        foreach (['correctness-review', 'blindspot-review'] as $review) {
            $bundle = $gateway->prepareStage(self::TASK, $review);
            $artifact = $gateway->recordStageArtifact(new StageArtifactObservation(
                $bundle->taskId,
                $bundle->runId,
                $bundle->contractRevision,
                $bundle->executionPlanDigest,
                $bundle->stageId,
                $bundle->attempt,
                $candidate,
                'workspace-file:src/Foo.php',
                'sha256:' . hash_file('sha256', $this->root . '/src/Foo.php'),
            ));
            $this->submit($gateway, $bundle, StageOutcome::PASS, $candidate, [$artifact]);
        }
        self::assertTrue($gateway->runDeterministicStage(self::TASK, 'verify', $this->root)->complete());
        $history = $this->state()->toArray()['history'];

        mkdir($this->root . '/tests');
        file_put_contents($this->root . '/tests/FooTest.php', "<?php\n");
        $changed = $this->candidate();
        try {
            $gateway->recoverCompletedPipeline(self::TASK, $changed);
            self::fail('a candidate change outside the approved scope must not recover');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('RECOVERY_BLOCKED', $exception->getMessage());
        }

        $this->planJson('--add-scope', 'tests/FooTest.php');
        self::assertSame('continued', $this->enterJson()['run_transition']);
        $recovered = $gateway->recoverCompletedPipeline(self::TASK, $changed);

        self::assertSame('build', $recovered->currentStageId);
        self::assertSame(2, $recovered->currentAttempt);
        self::assertSame(1, $recovered->contractRevision);
        $state = $this->state();
        self::assertSame($history, $state->toArray()['history']);
        self::assertSame(['tests/FooTest.php'], $state->recoveryHistory[0]['changed_files']);
    }

    /** Owner choice (d): the continuation commits run.json only while it holds the Contract mutation lock. */
    public function testTheContinuationWaitsForTheContractMutationLock(): void
    {
        $this->enteredAtBuild();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $contractsRoot = (string) realpath((new ProjectLayout($this->root))->contractsRoot());
        $lock = fopen($contractsRoot . '/.contract-mutation-' . hash('sha256', self::TASK) . '.lock', 'c+b');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX));
        $runBytes = (string) file_get_contents($this->runPath());

        $script = sprintf(
            'require %s; (new %s(%s))->run("enter", [%s, "--format=json"]);',
            var_export(dirname(__DIR__) . '/vendor/autoload.php', true),
            HostFrontDoorCommand::class,
            var_export($this->root, true),
            var_export(self::TASK, true),
        );
        $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        try {
            usleep(1_500_000);
            self::assertTrue(proc_get_status($process)['running'], 'enter must wait for the Contract mutation lock');
            self::assertSame($runBytes, file_get_contents($this->runPath()));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $output = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $output);

        self::assertSame('continued', $this->decode($output)['run_transition']);
        self::assertSame(2, $this->governedRun()->contractRevision);
    }

    /**
     * CodeRabbit finding 2 on #1359: a plan prepared from a Run read before a continuation committed must not bind
     * the revision the Run has left. A child process reads the Run and Contract, then waits for the Contract
     * mutation lock this test holds while it commits the continuation; the child must refuse and leave no plan.
     */
    public function testAContinuationCommittedWhilePrepareWaitsLeavesNoStalePlan(): void
    {
        $this->fixture();
        $contracts = new TaskContractStore($this->root);
        $plans = new ExecutionPlanStore($this->root);
        $layout = new ProjectLayout($this->root);
        // No plan yet, so the continuation sets no execution anchor and a later plan binds the Run's own revision.
        unlink($plans->path(self::TASK));
        unlink($layout->executionStatePath(self::TASK));
        $marker = $this->root . '/prepare-read-done';
        $child = null;

        try {
            $contracts->withExecutionPlanLock(self::TASK, function () use (&$child, $marker, $contracts, $layout): never {
                // Started only once this process holds the lock, so the child cannot take it first.
                $child = $this->startChildPrepare($marker);
                $this->awaitChildWaitingForTheLock($child, $marker);

                $this->planJson('--add-scope', 'tests/FooTest.php');
                $session = (new SessionStore())->activeForTask($this->sessionsRoot(), self::TASK);
                self::assertNotNull($session);
                $continued = (new GovernedRunStore($this->root))->prepare($contracts->load(self::TASK), $session, $layout->learningRoot());
                self::assertSame(2, $continued->contractRevision);
                self::assertNull($continued->executionAnchor);

                throw new RuntimeException('continuation committed');
            });
        } catch (RuntimeException $exception) {
            self::assertSame('continuation committed', $exception->getMessage());
        }
        self::assertIsArray($child);
        [$exit, $output] = $this->finishChild($child);

        self::assertSame(3, $exit, $output);
        self::assertStringContainsString('changed while its execution plan was prepared', $output);
        self::assertFileDoesNotExist($plans->path(self::TASK));

        $plan = $plans->prepare($this->governedRun(), $contracts->load(self::TASK));
        self::assertTrue($plan->isBoundToRun($this->governedRun()));
        self::assertSame(2, $plan->contractRevision);
    }

    /** A plan written while prepare() waited for the lock is the one it returns; prepare() never rewrites it. */
    public function testAPlanWrittenWhilePrepareWaitsIsKeptUnchanged(): void
    {
        $this->fixture();
        $contracts = new TaskContractStore($this->root);
        $plans = new ExecutionPlanStore($this->root);
        unlink($plans->path(self::TASK));
        unlink((new ProjectLayout($this->root))->executionStatePath(self::TASK));
        $marker = $this->root . '/prepare-read-done';
        $child = null;

        $written = $contracts->withExecutionPlanLock(self::TASK, function () use (&$child, $marker, $plans, $contracts): \voku\AgentLoop\Execution\ExecutionPlan {
            $child = $this->startChildPrepare($marker);
            $this->awaitChildWaitingForTheLock($child, $marker);

            return $plans->prepare($this->governedRun(), $contracts->load(self::TASK));
        });
        clearstatcache();
        $inode = fileinode($plans->path(self::TASK));
        $bytes = file_get_contents($plans->path(self::TASK));
        self::assertIsString($bytes);
        self::assertIsArray($child);
        [$exit, $output] = $this->finishChild($child);
        self::assertSame(0, $exit, $output);
        self::assertSame('prepared', $output);
        clearstatcache();
        self::assertSame($inode, fileinode($plans->path(self::TASK)), 'the waiting prepare() must not replace the plan');
        self::assertSame($bytes, file_get_contents($plans->path(self::TASK)));
        self::assertSame($written->digest(), $plans->load(self::TASK)->digest());
    }

    /** Execution reads inside withApprovedRevision() prepare a missing plan under the lock they already hold. */
    public function testAPlanPreparedInsideTheApprovedRevisionLockDoesNotWaitForItself(): void
    {
        $this->fixture();
        $plans = new ExecutionPlanStore($this->root);
        unlink($plans->path(self::TASK));
        unlink((new ProjectLayout($this->root))->executionStatePath(self::TASK));

        $projection = (new TaskContractStore($this->root))->withApprovedRevision(
            self::TASK,
            1,
            function (): \voku\AgentLoop\Execution\ExecutionProjection {
                self::assertFalse($this->mutationLockIsFree(), 'the outer acquisition holds the flock');

                return (new ExecutionGateway($this->root))->projection(self::TASK);
            },
        );

        self::assertSame(1, $projection->contractRevision);
        self::assertTrue($plans->load(self::TASK)->isBoundToRun($this->governedRun()));
        self::assertTrue($this->mutationLockIsFree());
    }

    public function testAThrowingOperationReleasesTheReentrantContractMutationLock(): void
    {
        $this->fixture();
        $contracts = new TaskContractStore($this->root);
        $plan = (new ExecutionPlanStore($this->root))->load(self::TASK);

        try {
            $contracts->withExecutionPlanLock(
                self::TASK,
                static fn (): \voku\AgentLoop\Execution\ExecutionPlan => $contracts->withExecutionPlanLock(
                    self::TASK,
                    static fn (): never => throw new RuntimeException('inner failure'),
                ),
            );
            self::fail('The inner failure must propagate.');
        } catch (RuntimeException $exception) {
            self::assertSame('inner failure', $exception->getMessage());
        }
        self::assertTrue($this->mutationLockIsFree(), 'a failed nested operation must not keep the flock');

        // The depth restarted from zero: one acquisition holds the flock and its release frees it again.
        self::assertSame($plan, $contracts->withExecutionPlanLock(self::TASK, function () use ($plan): \voku\AgentLoop\Execution\ExecutionPlan {
            self::assertFalse($this->mutationLockIsFree());

            return $plan;
        }));
        self::assertTrue($this->mutationLockIsFree());
    }

    /**
     * CodeRabbit finding 7 on #1359: enter may continue the Run to the carried revision before workflow plan
     * decides whether to drop the Session; that Session is the Run's and stays open.
     */
    public function testAPlanKeepsTheSessionOfARunEnterAlreadyContinued(): void
    {
        $before = $this->enteredAtBuild();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        self::assertSame('continued', $this->enterJson()['run_transition']);
        $carried = (new TaskContractStore($this->root))->load(self::TASK);
        $session = (new SessionStore())->load($this->sessionsRoot(), $before->sessionId);

        self::assertTrue($this->continuesInSession($carried, $session));
        self::assertFalse($this->continuesInSession(null, $session));
        $other = (new SessionStore())->create($this->sessionsRoot(), 'OTHER-1', by: 'agent');
        self::assertFalse($this->continuesInSession($carried, $other));

        self::assertSame(SessionStatus::ACTIVE, (new SessionStore())->load($this->sessionsRoot(), $before->sessionId)->status);
        $enter = $this->enterJson();
        self::assertSame($before->runId, $enter['manifest']['references']['run_continuation']['run_id']);
        self::assertSame($before->runId, $this->governedRun()->runId);
        self::assertSame($before->sessionId, $this->governedRun()->sessionId);
    }

    /** The keep-the-Session decision is made on one run.json snapshot, before and after enter continues the Run. */
    public function testTheStoreDecidesWhetherTheRunContinuesInTheSessionFromOneSnapshot(): void
    {
        $before = $this->enteredAtBuild();
        $runs = new GovernedRunStore($this->root);
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $carried = (new TaskContractStore($this->root))->load(self::TASK);

        self::assertSame(1, $this->governedRun()->contractRevision);
        self::assertTrue($runs->continuesInSession($carried, $before->sessionId));
        self::assertFalse($runs->continuesInSession($carried, 'OTHER-SESSION'));

        self::assertSame('continued', $this->enterJson()['run_transition']);
        self::assertSame(2, $this->governedRun()->contractRevision);
        self::assertTrue($runs->continuesInSession($carried, $before->sessionId));
        self::assertFalse($runs->continuesInSession($carried, 'OTHER-SESSION'));

        // A Run at the carried revision number but from another Contract source is not bound to `$carried`.
        $this->rewriteJson($this->runPath(), static function (array $run): array {
            $run['contract_source']['sha256'] = 'sha256:' . str_repeat('0', 64);
            $run['carried_revisions'][0]['to_contract_source'] = $run['contract_source'];

            return $run;
        });
        self::assertSame(2, $this->governedRun()->contractRevision);
        self::assertFalse($runs->continuesInSession($carried, $before->sessionId));

        unlink($runs->path(self::TASK));
        self::assertFalse($runs->continuesInSession($carried, $before->sessionId));
    }

    /** A successor with its own human approval does not continue the Run, so the Session is not kept. */
    public function testTheStoreDoesNotKeepTheSessionForARevisionThatReplacesTheRun(): void
    {
        $before = $this->enteredAtBuild();
        $this->planJson('--add-scope', 'src/Bar.php');
        $this->approve(2);
        $successor = (new TaskContractStore($this->root))->load(self::TASK);

        self::assertFalse($successor->hasCarriedApproval());
        self::assertSame(1, $this->governedRun()->contractRevision);
        self::assertFalse((new GovernedRunStore($this->root))->continuesInSession($successor, $before->sessionId));
    }

    public function testScopeGrowthInvalidatesTheSnapshotAndTheReviewAcknowledgement(): void
    {
        $run = $this->enteredAtBuild();
        $contracts = new TaskContractStore($this->root);
        $approved = $contracts->load(self::TASK);
        $snapshot = ImplementationSnapshot::capture($this->root, $approved);
        (new ReviewAcknowledgementStore($this->root))->record($run, $approved, $snapshot, 'sha256:' . str_repeat('a', 64), 'lars');

        $this->planJson('--add-scope', 'tests/FooTest.php');
        $this->enterJson();
        mkdir($this->root . '/tests');
        file_put_contents($this->root . '/tests/FooTest.php', "<?php\n");

        $carried = $contracts->load(self::TASK);
        $current = ImplementationSnapshot::capture($this->root, $carried);
        self::assertSame(2, $current->contractRevision);
        self::assertNotSame($snapshot->digest, $current->digest);
        // The acknowledgement names the same Run but the earlier revision and snapshot, so it no longer binds.
        $acknowledgement = (new ReviewAcknowledgementStore($this->root))->find(self::TASK);
        self::assertNotNull($acknowledgement);
        self::assertSame($run->runId, $acknowledgement->runId);
        self::assertSame(1, $acknowledgement->contractRevision);
        self::assertSame(2, $this->governedRun()->contractRevision);
        // Recall is compiled again for the carried revision.
        self::assertStringContainsString('"revision": 2', (string) file_get_contents($this->runFile('recall-input.json')));
    }

    public function testAChainedCarryBeforeEnterContinuesOnceFromTheHumanApproval(): void
    {
        $before = $this->enteredAtBuild();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $this->planJson('--add-scope', 'tests/BarTest.php');

        self::assertSame('continued', $this->enterJson()['run_transition']);

        $after = $this->governedRun();
        self::assertSame($before->runId, $after->runId);
        self::assertSame(3, $after->contractRevision);
        self::assertCount(1, $after->carriedRevisions);
        self::assertSame(1, $after->carriedRevisions[0]['from_contract_revision']);
        self::assertSame(['tests/FooTest.php', 'tests/BarTest.php'], $after->carriedRevisions[0]['scope_added']);

        // A later carry continues from the carried revision under the same human approval.
        $this->planJson('--add-scope', 'tests/BazTest.php');
        self::assertSame('continued', $this->enterJson()['run_transition']);
        $later = $this->governedRun();
        self::assertCount(2, $later->carriedRevisions);
        self::assertSame(3, $later->carriedRevisions[1]['from_contract_revision']);
        self::assertSame(1, $later->carriedRevisions[1]['approval']['revision']);
        self::assertSame(1, $later->executionAnchorRevision());
        self::assertSame(['tests/BazTest.php'], $later->carriedRevisions[1]['scope_added']);
    }

    public function testTwoRealContinuationsLoadAndTheCurrentContinuationIsTheSecond(): void
    {
        $this->continuedTwice();

        $run = $this->governedRun();
        self::assertSame(3, $run->contractRevision);
        self::assertCount(2, $run->carriedRevisions);
        self::assertSame($run->carriedRevisions[0]['approval'], $run->carriedRevisions[1]['approval']);
        self::assertSame($run->carriedRevisions[0]['to_contract_source'], $run->carriedRevisions[1]['from_contract_source']);
        self::assertSame($run->carriedRevisions[1], $run->currentContinuation());
    }

    /** @return iterable<string, array{string, string}> */
    public static function divergingCarriedApprovals(): iterable
    {
        yield 'approved_by' => ['approved_by', 'mallory'];
        yield 'approved_at' => ['approved_at', '2020-01-01T00:00:00+00:00'];
        yield 'recorded_by' => ['recorded_by', 'mallory'];
    }

    #[DataProvider('divergingCarriedApprovals')]
    public function testACarriedEntryUnderAnotherApprovalTupleIsRefusedOnLoad(string $field, string $value): void
    {
        $this->continuedTwice();
        $this->rewriteJson($this->runPath(), static function (array $run) use ($field, $value): array {
            self::assertNotSame($value, $run['carried_revisions'][1]['approval'][$field]);
            $run['carried_revisions'][1]['approval'][$field] = $value;

            return $run;
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('carried_revisions is invalid (entry 1 does not continue the previous entry under the same approval)');
        (new GovernedRunStore($this->root))->find(self::TASK);
    }

    public function testACarriedEntryFromAnotherContractSourceIsRefusedOnLoad(): void
    {
        $this->continuedTwice();
        $this->rewriteJson($this->runPath(), static function (array $run): array {
            self::assertNotSame('sha256:' . str_repeat('0', 64), $run['carried_revisions'][1]['from_contract_source']['sha256']);
            $run['carried_revisions'][1]['from_contract_source']['sha256'] = 'sha256:' . str_repeat('0', 64);

            return $run;
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('carried_revisions is invalid (entry 1 does not continue from the Contract source the previous entry led to)');
        (new GovernedRunStore($this->root))->find(self::TASK);
    }

    /** Two real carries, 1->2 and 2->3, under the human approval of revision 1. */
    private function continuedTwice(): void
    {
        $this->enteredAtBuild();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $first = $this->enterJson();
        $this->planJson('--add-scope', 'tests/BarTest.php');
        $second = $this->enterJson();
        self::assertSame(['continued', 'continued'], [$first['run_transition'], $second['run_transition']]);
    }

    public function testAPrunedSessionIsRehydratedWithItsIdentity(): void
    {
        $before = $this->enteredAtBuild();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        exec('rm -rf ' . escapeshellarg($this->sessionsRoot()));

        self::assertSame('continued', $this->enterJson()['run_transition']);

        $after = $this->governedRun();
        self::assertSame($before->runId, $after->runId);
        self::assertSame($before->sessionId, (new SessionStore())->activeForTask($this->sessionsRoot(), self::TASK)?->id);
    }

    /**
     * #1358: a host that finished or switched closed the Session as done while the Run was mid-pipeline. A fresh
     * host entering the carried revision continues the same Run at its stage in the reopened Session.
     */
    public function testADoneSessionIsReopenedAndThePartiallyCompletedRunContinues(): void
    {
        $before = $this->enteredAtBuild();
        $planDigest = (new ExecutionPlanStore($this->root))->load(self::TASK)->digest();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $this->closeSessionAsDone($before);

        self::assertSame('continued', $this->enterJson()['run_transition']);

        $after = $this->governedRun();
        self::assertSame($before->runId, $after->runId);
        self::assertSame($before->sessionId, $after->sessionId);
        self::assertSame(2, $after->contractRevision);
        self::assertSame($before->sessionId, (new SessionStore())->activeForTask($this->sessionsRoot(), self::TASK)?->id);
        self::assertSame($planDigest, (new ExecutionPlanStore($this->root))->load(self::TASK)->digest());
        $state = $this->state();
        self::assertSame('build', $state->currentStageId);
        self::assertSame(['investigate'], array_map(static fn ($accepted): string => $accepted->result->stageId, $state->history));
    }

    /**
     * #1358 through the public CLI only: the Session closed with `session close`, the carried revision entered with
     * `enter`. Done continues the same Run at its stage; dropped, retired and a competing open Session do not.
     */
    #[DataProvider('publicCliSessionCloseCases')]
    public function testTheCarriedRevisionAfterAPublicSessionCloseThroughTheCli(string $case): void
    {
        $before = $this->enteredAtBuild();
        $this->cli(['workflow', 'plan', self::TASK, '--by', 'claude', '--supersede', '--add-scope', 'tests/FooTest.php', '--format=json']);
        $this->cli(['session', 'close', self::TASK, '--status', $case === 'dropped' ? 'dropped' : 'done', '--root', $this->sessionsRoot()]);
        if ($case === 'retired') {
            $this->cli(['workflow', 'retire', self::TASK, '--run', $before->runId, '--status', 'abandoned', '--reason', 'Stopped by a human.', '--by', 'lars']);
        }
        if ($case === 'competing') {
            $this->cli(['session', 'start', '--task', self::TASK, '--by', 'agent', '--root', $this->sessionsRoot()]);
        }
        $runBytes = (string) file_get_contents($this->runPath());

        [$exit, $output] = $this->cliResult(['enter', self::TASK, '--format=json']);
        $enter = json_decode($output, true);

        if ($case === 'done') {
            self::assertSame(0, $exit, $output);
            self::assertIsArray($enter);
            self::assertSame('continued', $enter['run_transition'] ?? null, $output);
            $after = $this->governedRun();
            self::assertSame($before->runId, $after->runId);
            self::assertSame($before->sessionId, $after->sessionId);
            self::assertSame(2, $after->contractRevision);
            self::assertSame('build', $this->state()->currentStageId);

            return;
        }
        if ($case === 'dropped') {
            self::assertSame(0, $exit, $output);
            self::assertIsArray($enter);
            self::assertSame('replaced', $enter['run_transition'] ?? null, $output);
            self::assertNotSame($before->runId, $this->governedRun()->runId);

            return;
        }
        // Retired Run, or another open Session: enter refuses and run.json stays as it was.
        self::assertSame(1, $exit, $output);
        self::assertIsArray($enter);
        self::assertStringContainsString('enter.preparation_failed', (string) ($enter['next_action'] ?? ''));
        self::assertSame($runBytes, file_get_contents($this->runPath()));
    }

    /** @return iterable<string, array{string}> */
    public static function publicCliSessionCloseCases(): iterable
    {
        yield 'done Session continues' => ['done'];
        yield 'dropped Session replaces' => ['dropped'];
        yield 'retired Run is not continued' => ['retired'];
        yield 'competing open Session refuses' => ['competing'];
    }

    /** #1358: a done Session keeps the Run's plan, so the kept-plan refusals apply to it as to an open one. */
    public function testADoneSessionKeepsTheKeptPlanRefusals(): void
    {
        $before = $this->enteredAtBuild();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $this->closeSessionAsDone($before);
        $this->unbindExecutionPlan();

        $this->assertRefusedWithoutChangingTheRun('its execution plan is not bound to the Run');
        self::assertSame(SessionStatus::DONE, (new SessionStore())->load($this->sessionsRoot(), $before->sessionId)->status);
    }

    /** #1358: a done Session never reopens a closed Run for a carried successor. */
    public function testAClosedRunWithADoneSessionStillRefusesTheCarriedSuccessor(): void
    {
        $run = $this->enteredAtBuild();
        $contracts = new TaskContractStore($this->root);
        $contract = $contracts->load(self::TASK);
        $receipts = new RunVerificationReceiptStore($this->root);
        $receipts->record(
            $run,
            $contract,
            (new SessionStore())->load($this->sessionsRoot(), $run->sessionId),
            ImplementationSnapshot::capture($this->root, $contract)->digest,
            'satisfied',
            [['command' => 'php -l src/Foo.php', 'status' => 'passed', 'exit_code' => 0, 'executed_at' => '2026-11-29T09:00:00+00:00', 'recorded_by' => 'fixture', 'duration_ms' => 10]],
        );
        // Hide the receipt while the carry is planned: a closed Run refuses the carry itself.
        $receipt = $receipts->path(self::TASK);
        rename($receipt, $receipt . '.hidden');
        $this->planJson('--add-scope', 'tests/FooTest.php');
        rename($receipt . '.hidden', $receipt);
        $this->closeSessionAsDone($run);

        $this->assertRefusedWithoutChangingTheRun('has been closed');
        self::assertSame(SessionStatus::DONE, (new SessionStore())->load($this->sessionsRoot(), $run->sessionId)->status);
    }

    /** Owner choice (a): a dropped Session, as the plan command left it before #1263, means a replacement Run. */
    public function testADroppedSessionReplacesTheRunAsBefore(): void
    {
        $before = $this->enteredAtBuild();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $sessions = new SessionStore();
        $sessions->setStatus($sessions->load($this->sessionsRoot(), $before->sessionId), SessionStatus::DROPPED);

        self::assertSame('replaced', $this->enterJson()['run_transition']);

        $after = $this->governedRun();
        self::assertNotSame($before->runId, $after->runId);
        self::assertSame([], $after->carriedRevisions);
        self::assertSame(1, $this->supersession($before)['approval_carried_from_revision']);
    }

    /** The kept-plan refusals only guard a continued Run: a dropped Session still means a replacement Run with a new plan. */
    public function testADroppedSessionReplacesTheRunDespiteAProfileSelectedForTheCarriedRevision(): void
    {
        $before = $this->enteredAtBuild();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $sessions = new SessionStore();
        $sessions->setStatus($sessions->load($this->sessionsRoot(), $before->sessionId), SessionStatus::DROPPED);
        (new ExecutionProfileSelectionStore($this->root))->select(self::TASK, ExecutionProfileName::HARDENED, 'lars');

        self::assertSame('replaced', $this->enterJson()['run_transition']);
        self::assertNotSame($before->runId, $this->governedRun()->runId);
    }

    public function testADifferentActiveSessionRefusesTheContinuation(): void
    {
        $before = $this->enteredAtBuild();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $sessions = new SessionStore();
        $sessions->setStatus($sessions->load($this->sessionsRoot(), $before->sessionId), SessionStatus::DONE);
        $other = $sessions->create($this->sessionsRoot(), self::TASK, by: 'agent');
        $runBytes = (string) file_get_contents($this->runPath());

        $this->assertPreparationRefused('a different active Session ' . $other->id);

        self::assertSame($runBytes, file_get_contents($this->runPath()));
    }

    public function testARetriedEnterAfterACrashBeforeRunJsonConverges(): void
    {
        $before = $this->enteredAtBuild();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        // The archive step ran, then the process stopped before run.json was written.
        mkdir($this->runFile('carried/rev-001'), 0o775, true);
        copy($this->runFile('contract.json'), $this->runFile('carried/rev-001/contract.json'));
        copy($this->runFile('recall-input.json'), $this->runFile('carried/rev-001/recall-input.json'));

        self::assertSame('continued', $this->enterJson()['run_transition']);
        self::assertSame($before->runId, $this->governedRun()->runId);
        self::assertSame(2, $this->governedRun()->contractRevision);
    }

    public function testARetriedEnterAfterACrashAfterRunJsonConverges(): void
    {
        $before = $this->enteredAtBuild();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $snapshot = (string) file_get_contents($this->runFile('contract.json'));
        $session = (new SessionStore())->load($this->sessionsRoot(), $before->sessionId);
        // run.json is committed, then the process stopped before the Contract snapshot and Recall were rewritten.
        (new GovernedRunStore($this->root))->prepare((new TaskContractStore($this->root))->load(self::TASK), $session, $this->root . '/.agent-loop/learning');
        self::assertSame($snapshot, file_get_contents($this->runFile('contract.json')));

        self::assertSame('reused', $this->enterJson()['run_transition']);

        self::assertSame($before->runId, $this->governedRun()->runId);
        self::assertSame(file_get_contents((new TaskContractStore($this->root))->path(self::TASK)), file_get_contents($this->runFile('contract.json')));
        self::assertSame($snapshot, file_get_contents($this->runFile('carried/rev-001/contract.json')));
    }

    /** An enter interrupted after run.json leaves the snapshot of revision 1; a further carry still converges. */
    public function testAFurtherCarryAfterAnEnterInterruptedAfterRunJsonRefreshesTheSnapshot(): void
    {
        $this->enteredAtBuild();
        $revisionOne = (string) file_get_contents($this->runFile('contract.json'));
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $this->continueWithoutEnter();
        self::assertSame($revisionOne, file_get_contents($this->runFile('contract.json')));

        $this->planJson('--add-scope', 'tests/BarTest.php');
        self::assertSame('continued', $this->enterJson()['run_transition']);

        $revisionThree = (string) file_get_contents((new TaskContractStore($this->root))->path(self::TASK));
        self::assertSame(3, $this->governedRun()->contractRevision);
        self::assertSame($revisionThree, file_get_contents($this->runFile('contract.json')));
        self::assertSame($revisionOne, file_get_contents($this->runFile('carried/rev-001/contract.json')));
        // The Run never held a snapshot of revision 2, so none is archived under it.
        self::assertFileDoesNotExist($this->runFile('carried/rev-002/contract.json'));
        self::assertFileDoesNotExist($this->runFile('carried/rev-002/recall-input.json'));

        // A retried preparation reuses the Run and leaves the snapshot and the archive as they are.
        $retried = (new WorkflowRunPreparer($this->root))->prepare((new TaskContractStore($this->root))->load(self::TASK), $this->missingMapReadiness());
        self::assertSame(WorkflowRunPreparationResult::REUSED, $retried->transition);
        self::assertSame($revisionThree, file_get_contents($this->runFile('contract.json')));
        self::assertSame($revisionOne, file_get_contents($this->runFile('carried/rev-001/contract.json')));
        self::assertFileDoesNotExist($this->runFile('carried/rev-002/contract.json'));
    }

    public function testASnapshotOfNoRevisionTheRunContinuedFromIsStillRefused(): void
    {
        $this->enteredAtBuild();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $this->continueWithoutEnter();
        file_put_contents($this->runFile('contract.json'), "{\"foreign\": true}\n");
        $this->planJson('--add-scope', 'tests/BarTest.php');

        $this->assertPreparationRefused('does not match the approved Contract source');
        self::assertSame("{\"foreign\": true}\n", file_get_contents($this->runFile('contract.json')));
        self::assertFileDoesNotExist($this->runFile('carried/rev-002/contract.json'));
    }

    /** A chain whose sources do not connect does not vouch for an earlier snapshot. */
    public function testASnapshotIsNotAcceptedAlongACarriedChainWhoseSourcesDoNotConnect(): void
    {
        $this->enteredAtBuild();
        $revisionOne = (string) file_get_contents($this->runFile('contract.json'));
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $this->continueWithoutEnter();
        $this->planJson('--add-scope', 'tests/BarTest.php');
        $this->continueWithoutEnter();
        $this->rewriteJson($this->runPath(), static function (array $run): array {
            $run['carried_revisions'][1]['from_contract_source']['sha256'] = 'sha256:' . str_repeat('0', 64);

            return $run;
        });

        // Refused either here or, where the Run store checks source continuity itself, when the Run is read.
        $this->assertPreparationRefused('Governed Run');
        self::assertSame($revisionOne, file_get_contents($this->runFile('contract.json')));
    }

    public function testALegacyRunDocumentContinuesAndTheRetentionInventoryAcceptsTheResult(): void
    {
        $this->enteredAtBuild();
        self::assertArrayNotHasKey('carried_revisions', $this->runDocument());
        self::assertArrayNotHasKey('execution_anchor', $this->runDocument());
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $this->enterJson();

        $records = array_values(array_filter(
            (new RunRetentionInventory($this->root))->inspect()['records'],
            static fn (array $record): bool => $record['task_id'] === self::TASK && $record['scope'] === 'current',
        ));
        self::assertCount(1, $records);
        self::assertSame('valid', $records[0]['run_document']);
    }

    public function testASuccessorWithItsOwnHumanApprovalStillReplacesTheRun(): void
    {
        $before = $this->enteredAtBuild();
        $this->planJson('--add-scope', 'src/Bar.php');
        self::assertNull((new SessionStore())->activeForTask($this->sessionsRoot(), self::TASK));
        $this->approve(2);

        self::assertSame('replaced', $this->enterJson()['run_transition']);

        $after = $this->governedRun();
        self::assertNotSame($before->runId, $after->runId);
        self::assertSame([], $after->carriedRevisions);
        self::assertArrayNotHasKey('approval_carried_from_revision', $this->supersession($before));
        self::assertArrayNotHasKey('run_continuation', $this->enterJson()['manifest']['references']);
    }

    /** A human approved a revision after the Run's: that decision replaces the Run, and the record names it. */
    public function testACarryFromANewerHumanApprovalReplacesTheRun(): void
    {
        $before = $this->enteredAtBuild();
        $this->planJson('--add-scope', 'src/Bar.php');
        $this->approve(2);
        $this->planJson('--add-scope', 'tests/FooTest.php');
        self::assertSame(2, (new TaskContractStore($this->root))->load(self::TASK)->approvalCarriedFromRevision);

        self::assertSame('replaced', $this->enterJson()['run_transition']);

        self::assertNotSame($before->runId, $this->governedRun()->runId);
        self::assertSame(3, $this->governedRun()->contractRevision);
        self::assertSame(2, $this->supersession($before)['approval_carried_from_revision']);
    }

    /** A delegated approval keeps its label through the carry, the archived revision, run.json and the manifest. */
    public function testADelegatedApprovalIsCarriedWithItsLabel(): void
    {
        $before = $this->enteredAtBuildDelegated();
        $plan = $this->planJson('--add-scope', 'tests/FooTest.php');
        self::assertSame('command', $plan['next_action_kind']);
        self::assertSame('delegated', $plan['approval']['approval_policy']);

        $contracts = new TaskContractStore($this->root);
        self::assertTrue($contracts->load(self::TASK)->isDelegatedApproval());
        self::assertSame(1, $contracts->load(self::TASK)->approvalCarriedFromRevision);
        $archived = $this->decode((string) file_get_contents(dirname($contracts->path(self::TASK)) . '/history/contract.001.json'));
        self::assertSame('delegated', $archived['approval_policy']);

        $enter = $this->enterJson();
        self::assertSame('continued', $enter['run_transition']);
        self::assertSame($before->runId, $this->governedRun()->runId);
        $approved = $contracts->supersededRevisions(self::TASK)[0];
        self::assertSame(
            ['approval_policy' => 'delegated', 'approved_at' => $approved->approvedAt, 'approved_by' => 'claude', 'recorded_by' => null, 'revision' => 1],
            $this->runDocument()['carried_revisions'][0]['approval'],
        );
        self::assertSame('delegated', $enter['manifest']['references']['run_continuation']['approval']['approval_policy']);
        self::assertSame('delegated', $this->decode($this->workflowHistory())['revisions'][1]['approval_policy']);
        self::assertSame('carried', $this->decode($this->workflowHistory())['revisions'][1]['outcome']);
        // One Run worked under both revisions; its results show once, under the revision it continued to.
        [$left, $current] = $this->decode($this->workflowHistory())['revisions'];
        self::assertNull($left['execution']);
        self::assertSame(['investigate'], array_column($current['execution']['stages'], 'stage'));
    }

    /** A Run replaced by a revision that carries a delegated approval names the label in its supersession record. */
    public function testTheSupersessionRecordNamesACarriedDelegatedApproval(): void
    {
        $before = $this->enteredAtBuildDelegated();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $sessions = new SessionStore();
        $sessions->setStatus($sessions->load($this->sessionsRoot(), $before->sessionId), SessionStatus::DROPPED);

        self::assertSame('replaced', $this->enterJson()['run_transition']);

        self::assertSame(1, $this->supersession($before)['approval_carried_from_revision']);
        self::assertSame('delegated', $this->supersession($before)['approval_policy']);
    }

    /** Switching the project back to human approval at HEAD stops the carry; the successor needs a named human. */
    public function testADelegatedApprovalIsNotCarriedOnceHeadSaysHuman(): void
    {
        $this->enteredAtBuildDelegated();
        $this->commitApprovalPolicy(false);

        $plan = $this->planJson('--add-scope', 'tests/FooTest.php');

        self::assertSame('decision_required', $plan['next_action_kind']);
        self::assertSame('agent-loop workflow approve CARRY-1 --revision 2 --by <named-actor>' . ApprovalCommandDigest::suffix($this->root, self::TASK), $plan['next_action']);
        self::assertStringContainsString('approval was not carried, so this revision needs a human approval: revision 1 was approved under the delegated policy', implode("\n", $plan['warnings']));
        $candidate = (new TaskContractStore($this->root))->load(self::TASK);
        self::assertSame(TaskContract::CANDIDATE, $candidate->status);
        self::assertNull($candidate->approvalPolicy);
    }

    /** A focused-test glob that admits the project config does not widen a delegated approval to it. */
    public function testAFocusedTestCarryDoesNotBringTheProjectConfigIntoADelegatedApproval(): void
    {
        $this->enteredAtBuildDelegated(['tests/**/*Test.php', '**/init.json']);

        $plan = $this->planJson('--add-scope', ProjectLayout::CONFIG_RELATIVE);

        self::assertSame('decision_required', $plan['next_action_kind']);
        self::assertSame('agent-loop workflow approve CARRY-1 --revision 2 --by <named-actor>' . ApprovalCommandDigest::suffix($this->root, self::TASK), $plan['next_action']);
        self::assertStringContainsString('the added focused-test paths bring .agent-loop/init.json into the scope', implode("\n", $plan['warnings']));
        $candidate = (new TaskContractStore($this->root))->load(self::TASK);
        self::assertSame(TaskContract::CANDIDATE, $candidate->status);
        self::assertNull($candidate->approvalPolicy);
    }

    /** A human-approved Run is untouched when the project later commits `delegated`; its successor still needs a human. */
    public function testCommittingDelegatedLaterChangesNoHumanApprovedRun(): void
    {
        $before = $this->enteredAtBuild();
        $document = (string) file_get_contents($this->runPath());
        $this->commitApprovalPolicy(true);

        $this->enterJson();
        self::assertSame($document, file_get_contents($this->runPath()));
        self::assertSame($before->runId, $this->governedRun()->runId);

        // The successor keeps the Run's base, which does not say delegated, and the task holds a human approval.
        $plan = $this->planJson('--add-scope', 'src/Bar.php');
        self::assertSame('agent-loop workflow approve CARRY-1 --revision 2 --by <named-actor>' . ApprovalCommandDigest::suffix($this->root, self::TASK), $plan['next_action']);
        self::assertArrayNotHasKey('delegated_approval', $plan['human_decision']['subject']);
        $plan = $this->planJson('--file', 'src/Foo.php', '--goal', 'Change Foo.', '--validation', 'php -l src/Foo.php', '--base-commit', $this->git('rev-parse', 'HEAD'));
        self::assertSame('earlier_decision', $plan['human_decision']['subject']['delegated_approval_reason']);
    }

    /** @return iterable<string, array{\Closure(array<string, mixed>): array<string, mixed>, string}> */
    public static function tamperedRevisions(): iterable
    {
        yield 'approved_by' => [static fn (array $c): array => ['approved_by' => 'mallory'] + $c, 'revision 2 does not carry the approval of revision 1 unchanged'];
        yield 'approved_at' => [static fn (array $c): array => ['approved_at' => '2020-01-01T00:00:00+00:00'] + $c, 'revision 2 does not carry the approval of revision 1 unchanged'];
        yield 'recorded_by' => [static fn (array $c): array => ['recorded_by' => 'mallory', 'authority_evidence' => ['status' => 'self_asserted']] + $c, 'does not carry the approval of revision 1 unchanged'];
        yield 'goal' => [static fn (array $c): array => ['goal' => 'Something else entirely.'] + $c, 'its intent differs from revision 1'];
        yield 'validation' => [static fn (array $c): array => ['validation' => ['true']] + $c, 'its intent differs from revision 1'];
        yield 'non-extension path' => [
            static function (array $c): array {
                $c['scope'][] = 'src/Evil.php';
                $c['scope_extension']['paths'][] = 'src/Evil.php';
                $c['scope_extension']['patterns'][] = 'src/*.php';

                return $c;
            },
            'it adds src/Evil.php, which no focused-test glob committed at its base commit admits',
        ];
    }

    /** @param \Closure(array<string, mixed>): array<string, mixed> $tamper */
    #[DataProvider('tamperedRevisions')]
    public function testATamperedCarriedRevisionIsRefusedWithoutChangingTheRun(\Closure $tamper, string $reason): void
    {
        $this->enteredAtBuild();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $path = (new TaskContractStore($this->root))->path(self::TASK);
        $this->rewriteJson($path, $tamper);

        $this->assertRefusedWithoutChangingTheRun($reason);
    }

    public function testACarriedFromRevisionBelowTheRunsHumanApprovalIsRefused(): void
    {
        $this->enteredAtBuild();
        $first = (new TaskContractStore($this->root))->load(self::TASK);
        $this->planJson('--add-scope', 'src/Bar.php');
        $this->approve(2);
        $this->enterJson();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $this->rewriteJson((new TaskContractStore($this->root))->path(self::TASK), static fn (array $c): array => [
            'approval_carried_from_revision' => 1,
            'approved_by' => $first->approvedBy,
            'approved_at' => $first->approvedAt,
        ] + $c);

        $this->assertRefusedWithoutChangingTheRun('the Run works under the approval of revision 2');
    }

    public function testAnIntermediateRevisionNotCarriedFromTheRunsApprovalIsRefused(): void
    {
        $this->enteredAtBuild();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $this->planJson('--add-scope', 'tests/BarTest.php');
        $intermediate = (new TaskContractStore($this->root))->supersededRevisions(self::TASK)[1];
        self::assertSame(2, $intermediate->revision);
        $this->rewriteJson($intermediate->path, static fn (array $c): array => ['approved_by' => 'mallory'] + $c);

        $this->assertRefusedWithoutChangingTheRun('revision 2 does not carry the approval of revision 1 unchanged');
    }

    /** Owner choice (b): a Learning decision stays bound to the Run's revision, so a successor needs a human approval. */
    public function testALearningDecisionRefusesTheCarry(): void
    {
        $run = $this->enteredAtBuild();
        $this->recordLearningDecision($run);

        $plan = $this->planJson('--add-scope', 'tests/FooTest.php');

        self::assertSame(RunPolicyEvaluation::KIND_DECISION_REQUIRED, $plan['next_action_kind']);
        self::assertStringContainsString('recorded its Learning decision', implode("\n", $plan['warnings']));
        self::assertSame(TaskContract::CANDIDATE, (new TaskContractStore($this->root))->load(self::TASK)->status);
    }

    public function testALearningDecisionRecordedAfterTheCarryRefusesTheContinuation(): void
    {
        $run = $this->enteredAtBuild();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $this->recordLearningDecision($run);

        $this->assertRefusedWithoutChangingTheRun('the Run recorded its Learning decision');
    }

    public function testAClosedRunWithAPrunedSessionStillRefusesTheCarriedSuccessor(): void
    {
        $run = $this->enteredAtBuild();
        $contracts = new TaskContractStore($this->root);
        $contract = $contracts->load(self::TASK);
        $receipts = new RunVerificationReceiptStore($this->root);
        $receipts->record(
            $run,
            $contract,
            (new SessionStore())->load($this->sessionsRoot(), $run->sessionId),
            ImplementationSnapshot::capture($this->root, $contract)->digest,
            'satisfied',
            [['command' => 'php -l src/Foo.php', 'status' => 'passed', 'exit_code' => 0, 'executed_at' => '2026-11-29T09:00:00+00:00', 'recorded_by' => 'fixture', 'duration_ms' => 10]],
        );
        // Hide the receipt while the carry is planned: a closed Run refuses the carry itself.
        $receipt = $receipts->path(self::TASK);
        rename($receipt, $receipt . '.hidden');
        $this->planJson('--add-scope', 'tests/FooTest.php');
        rename($receipt . '.hidden', $receipt);
        exec('rm -rf ' . escapeshellarg($this->sessionsRoot()));

        $this->assertRefusedWithoutChangingTheRun('has been closed');
    }

    public function testAfterTheContinuationTheCarriedApprovalStaysVisibleAndUnchanged(): void
    {
        $this->enteredAtBuild();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $this->enterJson();

        $status = $this->statusJson();
        self::assertSame(1, $status['manifest']['references']['approval']['approval_carried_from_revision']);
        self::assertSame('continued', $status['manifest']['references']['run_continuation']['state']);
        self::assertFalse($status['manifest']['references']['run_continuation']['approval']['new_human_approval']);

        $contract = (string) file_get_contents((new TaskContractStore($this->root))->path(self::TASK));
        $runBytes = (string) file_get_contents($this->runPath());
        [$exit, $output] = $this->approveOutput(2);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('carries the approval of revision 1', $output);
        self::assertSame($contract, file_get_contents((new TaskContractStore($this->root))->path(self::TASK)));
        self::assertSame($runBytes, file_get_contents($this->runPath()));

        // The next human decision is compared with the revision the human approved, not the carried one.
        $this->planJson('--add-scope', 'src/Helpers.php');
        $presentation = (new WorkflowHumanDecisionProjector($this->root))->projectContractApprovalPresentation(
            self::TASK,
            'agent-loop workflow approve ' . self::TASK . ' --revision 3 --by <named-actor>',
            RunPolicyEvaluation::KIND_DECISION_REQUIRED,
        );
        self::assertSame(1, $presentation?->previousRevision?->revision);
    }

    public function testEnterTextReportsTheContinuationAndTheCarriedApproval(): void
    {
        $run = $this->enteredAtBuild();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $approved = (new TaskContractStore($this->root))->supersededRevisions(self::TASK)[0];

        ob_start();
        try {
            (new HostFrontDoorCommand($this->root))->run('enter', [self::TASK]);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertStringContainsString(sprintf(
            'Governed Run %s continues under revision 2; approval carried from revision 1 (by lars at %s); no new human approval was recorded',
            $run->runId,
            (string) $approved->approvedAt,
        ), $output);
    }

    public function testAFastPathBaselineIsReboundNotCapturedAgain(): void
    {
        $this->fixture(['--tag', 'fast_path'], static function (string $root): void {
            file_put_contents($root . '/notes.txt', "outside scope before the Run\n");
        });
        $baselinePath = $this->runFile('fast-path-scope-baseline.json');
        $baseline = json_decode((string) file_get_contents($baselinePath), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $baseline['contract_revision']);
        file_put_contents($this->root . '/notes.txt', "edited outside scope during the Run\n");

        $this->planJson('--add-scope', 'tests/FooTest.php');
        self::assertSame('continued', $this->enterJson()['run_transition']);

        $rebound = json_decode((string) file_get_contents($baselinePath), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(2, $rebound['contract_revision']);
        self::assertSame($baseline['entries'], $rebound['entries']);
    }

    /** A path the carry added to the scope leaves the re-bound baseline, so editing it after the carry is no fast-path violation. */
    public function testTheReboundFastPathBaselineDropsThePathsTheCarryAddedToTheScope(): void
    {
        $this->fixture(['--tag', 'fast_path'], static function (string $root): void {
            mkdir($root . '/tests', 0o775, true);
            file_put_contents($root . '/tests/FooTest.php', "<?php // dirty before the Run\n");
            file_put_contents($root . '/notes.txt', "outside scope before the Run\n");
        });
        $baselinePath = $this->runFile('fast-path-scope-baseline.json');
        $baseline = json_decode((string) file_get_contents($baselinePath), true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('tests/FooTest.php', $baseline['entries']);
        self::assertArrayHasKey('notes.txt', $baseline['entries']);

        $this->planJson('--add-scope', 'tests/FooTest.php');
        self::assertSame('continued', $this->enterJson()['run_transition']);
        file_put_contents($this->root . '/tests/FooTest.php', "<?php // edited after the carry, now in scope\n");

        $rebound = json_decode((string) file_get_contents($baselinePath), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(2, $rebound['contract_revision']);
        self::assertArrayNotHasKey('tests/FooTest.php', $rebound['entries']);
        self::assertSame($baseline['entries']['notes.txt'], $rebound['entries']['notes.txt']);

        $contract = (new TaskContractStore($this->root))->load(self::TASK);
        $command = new HostFrontDoorCommand($this->root);
        $unexpected = (new \ReflectionMethod($command, 'unexpectedFastPathTouchedFiles'))
            ->invoke($command, $contract, (new HumanReviewDiffCollector($this->root))->collect($contract));
        self::assertSame([], $unexpected);
    }

    /** Baselines left at revision 1 by an enter interrupted after run.json are re-bound by a later continuation. */
    public function testAFastPathBaselineOfAnEarlierChainRevisionIsReboundAfterAFurtherCarry(): void
    {
        $this->fixture(['--tag', 'fast_path'], static function (string $root): void {
            mkdir($root . '/tests', 0o775, true);
            file_put_contents($root . '/tests/FooTest.php', "<?php // dirty before the Run\n");
            file_put_contents($root . '/notes.txt', "outside scope before the Run\n");
        });
        $baselinePath = $this->runFile('fast-path-scope-baseline.json');
        $baseline = json_decode((string) file_get_contents($baselinePath), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $baseline['contract_revision']);
        self::assertArrayHasKey('tests/FooTest.php', $baseline['entries']);

        $this->planJson('--add-scope', 'tests/FooTest.php');
        $this->continueWithoutEnter();
        $this->planJson('--add-scope', 'tests/BarTest.php');
        self::assertSame('continued', $this->enterJson()['run_transition']);

        $rebound = json_decode((string) file_get_contents($baselinePath), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(3, $rebound['contract_revision']);
        self::assertArrayNotHasKey('tests/FooTest.php', $rebound['entries']);
        self::assertSame($baseline['entries']['notes.txt'], $rebound['entries']['notes.txt']);
        self::assertSame([], $this->unexpectedFastPathTouchedFiles());
    }

    public function testAFastPathBaselineOfARevisionOutsideTheCarriedChainStaysUnusable(): void
    {
        $this->fixture(['--tag', 'fast_path'], static function (string $root): void {
            file_put_contents($root . '/notes.txt', "outside scope before the Run\n");
        });
        $baselinePath = $this->runFile('fast-path-scope-baseline.json');
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $this->continueWithoutEnter();
        $this->rewriteJson($baselinePath, static function (array $data): array {
            $data['contract_revision'] = 99;

            return $data;
        });
        $this->planJson('--add-scope', 'tests/BarTest.php');
        self::assertSame('continued', $this->enterJson()['run_transition']);

        self::assertSame(99, json_decode((string) file_get_contents($baselinePath), true, 512, JSON_THROW_ON_ERROR)['contract_revision']);
        self::assertSame(['notes.txt'], $this->unexpectedFastPathTouchedFiles());
    }

    /** @return list<string> */
    private function unexpectedFastPathTouchedFiles(): array
    {
        $contract = (new TaskContractStore($this->root))->load(self::TASK);
        $command = new HostFrontDoorCommand($this->root);

        return (new \ReflectionMethod($command, 'unexpectedFastPathTouchedFiles'))
            ->invoke($command, $contract, (new HumanReviewDiffCollector($this->root))->collect($contract));
    }

    /** The carried revision is committed to run.json, then enter stops before it rewrites the Run directory. */
    private function continueWithoutEnter(): void
    {
        $session = (new SessionStore())->load($this->sessionsRoot(), $this->governedRun()->sessionId);
        (new GovernedRunStore($this->root))->prepare((new TaskContractStore($this->root))->load(self::TASK), $session, $this->root . '/.agent-loop/learning');
    }

    private function assertRefusedWithoutChangingTheRun(string $reason): void
    {
        $runBytes = (string) file_get_contents($this->runPath());
        $sessions = glob($this->sessionsRoot() . '/*', GLOB_ONLYDIR) ?: [];

        $this->assertPreparationRefused($reason);

        self::assertSame($runBytes, file_get_contents($this->runPath()));
        self::assertSame($sessions, glob($this->sessionsRoot() . '/*', GLOB_ONLYDIR) ?: [], 'a refused enter created a Session');
        self::assertDirectoryDoesNotExist($this->runFile('carried'));
    }

    /** Rewrite the persisted execution plan, with a valid digest, for a Run other than the task's. */
    private function unbindExecutionPlan(): void
    {
        $store = new ExecutionPlanStore($this->root);
        $plan = $store->load(self::TASK);
        $foreign = new ExecutionPlan(
            $plan->taskId,
            'run:foreign',
            $plan->contractRevision,
            $plan->contractSource,
            $plan->baseCommit,
            $plan->profile,
            $plan->roles,
            $plan->stages,
            $plan->preparedAt,
        );
        file_put_contents($store->path(self::TASK), CanonicalJson::pretty($foreign->toArray()));
        self::assertNotNull($store->find(self::TASK));
    }

    private function pendingBuildAttention(): void
    {
        $gateway = new ExecutionGateway($this->root);
        $build = $gateway->prepareStage(self::TASK, 'build');
        $this->submit($gateway, $build, StageOutcome::NEEDS_CLARIFICATION, $build->candidateRevision);
        self::assertNotNull($this->state()->attention);
    }

    /** Record a human resolution of the pending Attention without letting execution apply it. */
    private function recordUnappliedResolution(): string
    {
        $state = $this->state();
        $attention = $state->attention;
        self::assertNotNull($attention);
        (new AttentionResolutionStore($this->root))->record(
            (new ExecutionPlanStore($this->root))->load(self::TASK),
            $attention,
            $state->currentAttempt,
            'lars',
            'Proceed.',
        );
        self::assertNotNull($this->state()->attention, 'recording the resolution applied it');

        return $attention->id;
    }

    /** @param list<string> $arguments */
    private function cli(array $arguments): void
    {
        [$exit, $output] = $this->cliResult($arguments);
        self::assertSame(0, $exit, implode(' ', $arguments) . ': ' . $output);
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string}
     */
    private function cliResult(array $arguments): array
    {
        ob_start();
        try {
            $exit = (new Dispatcher($this->root))->run(['agent-loop', ...$arguments]);
        } finally {
            $output = (string) ob_get_clean();
        }

        return [$exit, $output];
    }

    private function closeSessionAsDone(GovernedRun $run): void
    {
        $sessions = new SessionStore();
        $sessions->setStatus($sessions->load($this->sessionsRoot(), $run->sessionId), SessionStatus::DONE);
    }

    private function dropSession(GovernedRun $run): void
    {
        $sessions = new SessionStore();
        $sessions->setStatus($sessions->load($this->sessionsRoot(), $run->sessionId), SessionStatus::DROPPED);
    }

    private function assertPreparationRefused(string $reason): void
    {
        // self::fail() inside the try would be caught as the refusal and could match $reason (#1358).
        $refusal = null;
        try {
            (new WorkflowRunPreparer($this->root))->prepare((new TaskContractStore($this->root))->load(self::TASK), $this->missingMapReadiness());
        } catch (RuntimeException $exception) {
            $refusal = $exception->getMessage();
        }
        self::assertNotNull($refusal, 'the carried revision must not prepare: ' . $reason);
        self::assertStringContainsString($reason, $refusal);
    }

    /** A Run entered at build whose approved revision declares surfaces and an ordered pre-review list. */
    private function enteredAtBuildWithIntent(): GovernedRun
    {
        $this->fixture([
            '--surface', 'docs', '--surface', 'cli',
            '--pre-review-validation', 'php -l src/Foo.php', '--pre-review-validation', 'php -r "exit(0);"',
        ]);
        $gateway = new ExecutionGateway($this->root);
        $investigate = $gateway->prepareStage(self::TASK, 'investigate');
        $this->submit($gateway, $investigate, StageOutcome::COMPLETED, $investigate->candidateRevision);
        self::assertSame('build', $gateway->projection(self::TASK)->currentStageId);

        return $this->governedRun();
    }

    private function enteredAtBuild(): GovernedRun
    {
        $this->fixture();
        $gateway = new ExecutionGateway($this->root);
        $investigate = $gateway->prepareStage(self::TASK, 'investigate');
        $this->submit($gateway, $investigate, StageOutcome::COMPLETED, $investigate->candidateRevision);
        self::assertSame('build', $gateway->projection(self::TASK)->currentStageId);

        return $this->governedRun();
    }

    /** The first revision approved by the agent under a committed `contract.approval: delegated`. */
    /** @param list<string> $focused */
    private function enteredAtBuildDelegated(array $focused = ['tests/**/*Test.php']): GovernedRun
    {
        $this->fixture(delegated: true, focused: $focused);
        $gateway = new ExecutionGateway($this->root);
        $investigate = $gateway->prepareStage(self::TASK, 'investigate');
        $this->submit($gateway, $investigate, StageOutcome::COMPLETED, $investigate->candidateRevision);

        return $this->governedRun();
    }

    /** Commit the fixture config again, with or without `contract.approval: delegated`. */
    private function commitApprovalPolicy(bool $delegated): void
    {
        file_put_contents($this->root . '/' . ProjectLayout::CONFIG_RELATIVE, json_encode(['contract' => [
            'focused_test_paths' => ['tests/**/*Test.php'],
            ...($delegated ? ['approval' => 'delegated'] : []),
        ]], JSON_THROW_ON_ERROR));
        $this->git('add', '-A');
        $this->git('commit', '-qm', 'approval policy');
    }

    /**
     * @param list<string> $planArguments
     * @param (callable(string): void)|null $beforeEnter
     * @param list<string> $focused
     */
    private function fixture(array $planArguments = [], ?callable $beforeEnter = null, bool $delegated = false, array $focused = ['tests/**/*Test.php']): void
    {
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/*\n!/.agent-loop/init.json\n");
        file_put_contents(
            $this->root . '/' . ProjectLayout::CONFIG_RELATIVE,
            json_encode(['contract' => ['focused_test_paths' => $focused, ...($delegated ? ['approval' => 'delegated'] : [])]], JSON_THROW_ON_ERROR),
        );
        $this->git('init', '-q');
        $this->git('config', 'user.email', 'fixture@example.invalid');
        $this->git('config', 'user.name', 'fixture');
        $this->git('add', '-A');
        $this->git('commit', '-qm', 'base');
        $this->base = $this->git('rev-parse', 'HEAD');
        if ($beforeEnter !== null) {
            $beforeEnter($this->root);
        }

        ob_start();
        try {
            $exits = [
                (new WorkflowPlanCommand($this->root))->run([
                    self::TASK, '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Change Foo.',
                    '--validation', 'php -l src/Foo.php', '--base-commit', $this->base, ...$planArguments,
                ]),
                (new WorkflowApproveCommand($this->root))->run([self::TASK, '--revision', '1', ...($delegated ? ['--delegated', '--by', 'claude'] : ['--by', 'lars'])]),
            ];
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame([0, 0], $exits, $output);
        self::assertSame('prepared', $this->enterJson()['run_transition']);
    }

    /** @param list<non-empty-string> $artifacts */
    private function submit(ExecutionGateway $gateway, StageExecutionBundle $bundle, StageOutcome $outcome, string $candidate, array $artifacts = []): void
    {
        $gateway->submitStageResult(new StageResult(
            'submission:' . $bundle->stageId . ':' . $bundle->attempt,
            $bundle->taskId,
            $bundle->runId,
            $bundle->contractRevision,
            $bundle->executionPlanDigest,
            $bundle->stageId,
            $bundle->attempt,
            $outcome,
            $candidate,
            $artifacts,
            [],
            'fixture ' . $bundle->stageId,
            'ctx:' . $bundle->stageId,
        ));
    }

    private function candidate(): string
    {
        $index = sys_get_temp_dir() . '/agent-loop-carried-index-' . bin2hex(random_bytes(4));
        $env = 'GIT_INDEX_FILE=' . escapeshellarg($index) . ' ';
        exec('cd ' . escapeshellarg($this->root) . ' && ' . $env . 'git read-tree ' . escapeshellarg($this->base) . ' && ' . $env . 'git add -A -- . && ' . $env . 'git write-tree', $output, $exit);
        if (is_file($index)) {
            unlink($index);
        }
        self::assertSame(0, $exit);

        return 'git-tree-v1:' . $this->base . ':' . trim((string) end($output));
    }

    private function recordLearningDecision(GovernedRun $run): void
    {
        (new RunLearningDecisionStore($this->root . '/.agent-loop/learning'))->record(
            $run->runId,
            RunLearningDecisionStatus::NO_DURABLE_LEARNING,
            'lars',
            'Nothing durable to keep.',
        );
    }

    /** @return array<string, mixed> */
    private function planJson(string ...$arguments): array
    {
        ob_start();
        try {
            $exit = (new WorkflowPlanCommand($this->root))->run([self::TASK, '--by', 'claude', '--supersede', ...array_values($arguments), '--format=json']);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertSame(0, $exit, $output);

        return $this->decode($output);
    }

    /**
     * Runs a front-door command in-process; returns its exit code and standard output.
     *
     * @param list<string> $arguments
     * @return array{0: int, 1: string}
     */
    private function frontDoor(string $command, array $arguments): array
    {
        ob_start();
        try {
            $exit = (new HostFrontDoorCommand($this->root))->run($command, $arguments);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return [$exit, $output];
    }

    /** @return array<string, mixed> */
    private function enterJson(int $expectedExit = 0): array
    {
        ob_start();
        try {
            $exit = (new HostFrontDoorCommand($this->root))->run('enter', [self::TASK, '--format=json']);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertSame($expectedExit, $exit, $output);

        return $this->decode($output);
    }

    private function workflowHistory(): string
    {
        ob_start();
        try {
            (new \voku\AgentLoop\Workflow\WorkflowCli($this->root))->run(['history', self::TASK, '--format', 'json']);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return $output;
    }

    /** @return array<string, mixed> */
    private function statusJson(): array
    {
        ob_start();
        try {
            (new WorkflowStatusCommand($this->root))->run([self::TASK, '--details', '--format=json']);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return $this->decode($output);
    }

    private function approve(int $revision): void
    {
        [$exit, $output] = $this->approveOutput($revision);
        self::assertSame(0, $exit, $output);
    }

    /** @return array{int, string} */
    private function approveOutput(int $revision): array
    {
        ob_start();
        try {
            $exit = (new WorkflowApproveCommand($this->root))->run([self::TASK, '--revision', (string) $revision, '--by', 'lars']);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return [$exit, $output];
    }

    /** @return array<string, mixed> */
    private function decode(string $json): array
    {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /** @param \Closure(array<string, mixed>): array<string, mixed> $change */
    private function rewriteJson(string $path, \Closure $change): void
    {
        file_put_contents($path, CanonicalJson::pretty($change($this->decode((string) file_get_contents($path)))));
    }

    private function governedRun(): GovernedRun
    {
        $run = (new GovernedRunStore($this->root))->find(self::TASK);
        self::assertNotNull($run);

        return $run;
    }

    /** @return array<string, mixed> */
    private function runDocument(): array
    {
        return $this->decode((string) file_get_contents($this->runPath()));
    }

    /** @return array<string, mixed> */
    private function supersession(GovernedRun $superseded): array
    {
        $directory = (new ProjectLayout($this->root))->runHistoryRoot(self::TASK) . '/' . str_replace(':', '-', $superseded->runId);

        return $this->decode((string) file_get_contents($directory . '/supersession.json'));
    }

    private function state(): \voku\AgentLoop\Execution\ExecutionState
    {
        $state = (new ExecutionStateStore($this->root))->find(self::TASK);
        self::assertNotNull($state);

        return $state;
    }

    /**
     * Start a child process that reads the Run and Contract, touches `$marker`, then calls prepare(); it prints
     * "prepared" or the refusal and exits 3 on a refusal.
     *
     * @return array{resource, array<int, resource>}
     */
    private function startChildPrepare(string $marker): array
    {
        $script = sprintf(
            'require %1$s; $c = (new %2$s(%3$s))->load(%4$s); $r = (new %5$s(%3$s))->findForContract($c);'
            . ' touch(%6$s); try { (new %7$s(%3$s))->prepare($r, $c); echo "prepared"; }'
            . ' catch (Throwable $e) { echo $e->getMessage(); exit(3); }',
            var_export(dirname(__DIR__) . '/vendor/autoload.php', true),
            TaskContractStore::class,
            var_export($this->root, true),
            var_export(self::TASK, true),
            GovernedRunStore::class,
            var_export($marker, true),
            ExecutionPlanStore::class,
        );
        $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);

        return [$process, $pipes];
    }

    /** @param array{resource, array<int, resource>} $child */
    private function awaitChildWaitingForTheLock(array $child, string $marker): void
    {
        [$process] = $child;
        for ($wait = 0; !is_file($marker) && $wait < 200; ++$wait) {
            usleep(50_000);
        }
        self::assertFileExists($marker, 'the child must read the Run before the lock is released');
        usleep(500_000);
        self::assertTrue(proc_get_status($process)['running'], 'prepare() must wait for the Contract mutation lock');
    }

    /**
     * @param array{resource, array<int, resource>} $child
     *
     * @return array{int, string}
     */
    private function finishChild(array $child): array
    {
        [$process, $pipes] = $child;
        $output = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        self::assertIsString($output);

        return [$exit, $output];
    }

    private function continuesInSession(?TaskContract $carried, \voku\AgentSession\Session $session): bool
    {
        $command = new WorkflowPlanCommand($this->root);

        $continues = (new \ReflectionMethod($command, 'continuesInSession'))->invoke($command, $carried, $session);
        self::assertIsBool($continues);

        return $continues;
    }

    /** Whether another open file description can take the Contract mutation lock right now. */
    private function mutationLockIsFree(): bool
    {
        $contractsRoot = realpath((new ProjectLayout($this->root))->contractsRoot());
        self::assertIsString($contractsRoot);
        $lock = fopen($contractsRoot . '/.contract-mutation-' . hash('sha256', self::TASK) . '.lock', 'c+b');
        self::assertIsResource($lock);
        try {
            $free = flock($lock, LOCK_EX | LOCK_NB);
            if ($free) {
                flock($lock, LOCK_UN);
            }

            return $free;
        } finally {
            fclose($lock);
        }
    }

    private function runPath(): string
    {
        return (new GovernedRunStore($this->root))->path(self::TASK);
    }

    private function runFile(string $name): string
    {
        return dirname($this->runPath()) . '/' . $name;
    }

    private function sessionsRoot(): string
    {
        return (new ProjectLayout($this->root))->sessionsRoot();
    }

    private function missingMapReadiness(): MapReadiness
    {
        return new MapReadiness(
            mapState: 'missing',
            mapPath: $this->root . '/.agent-loop/map/php-symbols.json',
            mapSnapshot: null,
            staleEntries: [],
            searchState: 'unavailable',
            searchPath: $this->root . '/.agent-loop/map/search.sqlite',
            searchSnapshot: null,
        );
    }

    private function git(string ...$arguments): string
    {
        exec('git -C ' . escapeshellarg($this->root) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $output, $exit);
        if ($exit !== 0) {
            throw new RuntimeException('git ' . implode(' ', $arguments) . ' failed: ' . implode("\n", $output));
        }

        return trim(implode("\n", $output));
    }

    // #1358: the execution anchor must be the revision and Contract source one continuation left.

    public function testAnExecutionAnchorNamingNoRevisionTheRunContinuedFromIsRefusedOnLoad(): void
    {
        $this->enteredAtBuild();
        $this->planJson('--add-scope', 'tests/FooTest.php');
        $this->planJson('--add-scope', 'tests/BarTest.php');
        $this->enterJson();
        $this->planJson('--add-scope', 'tests/BazTest.php');
        $this->enterJson();
        self::assertSame([1, 3], array_column($this->governedRun()->carriedRevisions, 'from_contract_revision'));
        // Revision 2 lies inside the chain's range, but no continuation left it.
        $this->rewriteJson($this->runPath(), static function (array $run): array {
            $run['execution_anchor']['contract_revision'] = 2;

            return $run;
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Governed Run execution_anchor must name a revision the Run continued from in ');
        (new GovernedRunStore($this->root))->find(self::TASK);
    }

    public function testAnExecutionAnchorWithAnotherContractSourceIsRefusedOnLoad(): void
    {
        $this->continuedTwice();
        $this->rewriteJson($this->runPath(), static function (array $run): array {
            self::assertSame($run['carried_revisions'][0]['from_contract_source'], $run['execution_anchor']['contract_source']);
            $run['execution_anchor']['contract_source']['sha256'] = 'sha256:' . str_repeat('0', 64);

            return $run;
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('execution_anchor must name a revision the Run continued from with the Contract source it continued from');
        (new GovernedRunStore($this->root))->find(self::TASK);
    }

    /** The first continuation found no plan, so the anchor lands on the revision the second continuation left. */
    public function testAnExecutionAnchorAtALaterContinuationLoadsAndBindsItsPlan(): void
    {
        $this->fixture();
        $contracts = new TaskContractStore($this->root);
        $plans = new ExecutionPlanStore($this->root);
        $layout = new ProjectLayout($this->root);
        unlink($plans->path(self::TASK));
        unlink($layout->executionStatePath(self::TASK));

        $this->planJson('--add-scope', 'tests/FooTest.php');
        $this->continueWithoutEnter();
        self::assertNull($this->governedRun()->executionAnchor);
        $plan = $plans->prepare($this->governedRun(), $contracts->load(self::TASK));
        self::assertSame(2, $plan->contractRevision);

        $this->planJson('--add-scope', 'tests/BarTest.php');
        $this->continueWithoutEnter();

        $run = $this->governedRun();
        self::assertSame(3, $run->contractRevision);
        self::assertSame([1, 2], array_column($run->carriedRevisions, 'from_contract_revision'));
        self::assertSame([
            'contract_revision' => 2,
            'contract_source' => $run->carriedRevisions[1]['from_contract_source'],
        ], $run->executionAnchor);
        self::assertTrue($plans->load(self::TASK)->isBoundToRun($run));
    }
}
