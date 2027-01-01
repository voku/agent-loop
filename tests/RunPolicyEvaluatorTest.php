<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunPolicyEvaluation;
use voku\AgentLoop\Run\RunPolicyEvaluator;
use voku\AgentLoop\Workflow\TaskValidity;

final class RunPolicyEvaluatorTest extends TestCase
{
    /**
     * GH-1241: a rejection declines the work. The next step is a human decision with
     * no agent-fillable invocation; legacy records without rejection_kind decode to
     * a rejection and route the same way.
     */
    public function testRejectedContractRoutesToAHumanDecisionWithoutAnInvocation(): void
    {
        foreach (['rejection', null] as $kind) {
            $references = $this->references(
                contract: 'rejected',
                approval: 'missing',
                session: 'missing',
                recall: 'missing',
                executionContract: 'not_required',
                verification: 'pending_close',
                review: 'missing',
                learning: 'unavailable',
            );
            $references['contract'] += ['revision' => 3, 'rejected_by' => 'lars', 'rejection_kind' => $kind];
            $policy = (new RunPolicyEvaluator())->evaluate('ABC-123', 'planned', $references, []);

            self::assertFalse($policy->mutationAllowed);
            self::assertSame('decision_required', $policy->nextActionKind);
            self::assertNull($policy->nextActionInvocation);
            self::assertStringContainsString('lars', $policy->nextAction);
            self::assertStringContainsString('--replan-rejected 3', $policy->nextAction);
        }
    }

    /**
     * GH-1241: a Contract-level retirement of the current revision is terminal with or without a
     * Run, and whatever revision an older Run was bound to; one for another revision is not.
     */
    public function testContractRetirementOfTheCurrentRevisionIsTerminal(): void
    {
        foreach (['planned' => null, 'governed' => 1] as $mode => $runRevision) {
            $references = $this->references(
                contract: 'rejected',
                approval: 'missing',
                session: 'missing',
                recall: 'missing',
                executionContract: 'not_required',
                verification: 'pending_close',
                review: 'missing',
                learning: 'unavailable',
            );
            $references['contract'] += ['revision' => 2, 'run_revision' => $runRevision, 'rejected_by' => 'lars', 'rejection_kind' => 'rejection'];
            $references['retirement'] = ['owner' => 'agent-loop', 'state' => 'retired', 'scope' => 'contract', 'contract_revision' => 2];
            $disagreements = $runRevision === null ? [] : [['code' => 'run.contract_revision_mismatch', 'owner' => 'agent-loop', 'message' => 'Run is on revision 1.']];
            $policy = (new RunPolicyEvaluator())->evaluate('ABC-123', $mode, $references, $disagreements);

            self::assertSame('retired', $policy->state, $mode);
            self::assertSame('none', $policy->nextAction, $mode);
            self::assertSame('none', $policy->nextActionKind, $mode);
            self::assertSame([], $policy->blockers, $mode);
            self::assertFalse($policy->mutationAllowed, $mode);

            $references['retirement']['contract_revision'] = 1;
            $policy = (new RunPolicyEvaluator())->evaluate('ABC-123', $mode, $references, $disagreements);
            self::assertNotSame('retired', $policy->state, 'A retirement of another revision does not end the task (' . $mode . ').');
        }
    }

    public function testChangeRequestStillRoutesToAnAgentFillableRevision(): void
    {
        $references = $this->references(
            contract: 'rejected',
            approval: 'missing',
            session: 'missing',
            recall: 'missing',
            executionContract: 'not_required',
            verification: 'pending_close',
            review: 'missing',
            learning: 'unavailable',
        );
        $references['contract'] += ['revision' => 1, 'rejection_kind' => 'change_request'];
        $policy = (new RunPolicyEvaluator())->evaluate('ABC-123', 'planned', $references, []);

        self::assertFalse($policy->mutationAllowed);
        self::assertStringContainsString('workflow plan ABC-123 --supersede', $policy->nextAction);
        self::assertStringNotContainsString('--replan-rejected', $policy->nextAction);
        self::assertSame('command_template', $policy->nextActionKind);
    }

    public function testMissingWorkflowPointsToPlanWithoutMutationAuthority(): void
    {
        $policy = (new RunPolicyEvaluator())->evaluate(
            'ABC-123',
            'unplanned',
            $this->references(
                contract: 'missing',
                approval: 'unavailable',
                session: 'missing',
                recall: 'missing',
                executionContract: 'not_required',
                verification: 'pending_close',
                review: 'missing',
                learning: 'unavailable',
            ),
            [],
        );

        self::assertSame('incomplete', $policy->state);
        self::assertFalse($policy->mutationAllowed);
        self::assertFalse($policy->ordinaryCloseAllowed);
        self::assertSame([], $policy->blockers);
        self::assertStringContainsString('workflow plan ABC-123', $policy->nextAction);
        self::assertSame([
            'executable' => 'agent-loop',
            'arguments' => [
                'workflow',
                'plan',
                'ABC-123',
                '--by',
                '<actor>',
                '--file',
                '<path>',
                '--goal',
                '<goal>',
                '--validation',
                '<validation>',
            ],
            'template' => true,
        ], $policy->nextActionInvocation?->toArray());
    }

    public function testApprovedPlannedWorkPointsToEnterWithoutMutationAuthority(): void
    {
        $policy = (new RunPolicyEvaluator())->evaluate(
            'ABC-123',
            'planned',
            $this->references(
                contract: 'approved',
                approval: 'current',
                session: 'missing',
                recall: 'missing',
                executionContract: 'not_required',
                verification: 'pending_close',
                review: 'missing',
                learning: 'unavailable',
            ),
            [],
        );

        self::assertSame('incomplete', $policy->state);
        self::assertFalse($policy->mutationAllowed);
        self::assertFalse($policy->ordinaryCloseAllowed);
        self::assertSame('agent-loop enter ABC-123', $policy->nextAction);
        self::assertSame(['enter', 'ABC-123'], $policy->nextActionInvocation?->arguments);
    }

    public function testApprovedContractWithoutCurrentApprovalDoesNotRouteToEnter(): void
    {
        $policy = (new RunPolicyEvaluator())->evaluate(
            'ABC-123',
            'planned',
            $this->references(
                contract: 'approved',
                approval: 'missing',
                session: 'missing',
                recall: 'missing',
                executionContract: 'not_required',
                verification: 'pending_close',
                review: 'missing',
                learning: 'unavailable',
            ),
            [],
        );

        self::assertSame('incomplete', $policy->state);
        self::assertFalse($policy->mutationAllowed);
        // `workflow status` would print this same evaluation again, so the host gets the repair instead (#1868).
        self::assertSame('host_work', $policy->nextActionKind);
        self::assertNull($policy->nextActionInvocation);
        self::assertStringContainsString('contract=approved, approval=missing', $policy->nextAction);
        self::assertStringNotContainsString('agent-loop enter', $policy->nextAction);
    }

    public function testInactiveGovernedSessionRoutesToEnterBeforeExecutionContract(): void
    {
        $policy = (new RunPolicyEvaluator())->evaluate(
            'ABC-123',
            'governed',
            $this->references(
                contract: 'approved',
                approval: 'current',
                session: 'missing',
                recall: 'compiled',
                executionContract: 'missing',
                verification: 'pending_close',
                review: 'missing',
                learning: 'missing',
            ),
            [],
        );

        self::assertSame('incomplete', $policy->state);
        self::assertFalse($policy->mutationAllowed);
        self::assertSame('agent-loop enter ABC-123', $policy->nextAction);
    }

    public function testGovernedRunAuthorizesHostWorkBeforeValidationAndReview(): void
    {
        $references = $this->references(
            contract: 'approved',
            approval: 'current',
            session: 'active',
            recall: 'compiled',
            executionContract: 'not_required',
            verification: 'blocked',
            review: 'missing',
            learning: 'missing',
        );
        $references['verification']['gate'] = 'validation';
        $references['verification']['action'] = 'composer test';

        $policy = (new RunPolicyEvaluator())->evaluate('ABC-123', 'governed', $references, []);

        self::assertSame('incomplete', $policy->state);
        self::assertTrue($policy->mutationAllowed);
        self::assertFalse($policy->ordinaryCloseAllowed);
        self::assertSame('host_work', $policy->nextActionKind);
        self::assertStringContainsString('approved host-native implementation', $policy->nextAction);
    }

    /** @param array<string, mixed> $changed */
    #[DataProvider('whatTakesAwayThePermissionToChangeFiles')]
    public function testARunThatMissesOneConditionNeverAllowsChanges(string $reference, array $changed): void
    {
        $references = $this->hostWorkReferences();
        self::assertTrue((new RunPolicyEvaluator())->evaluate('KAN-1', 'governed', $references, [])->mutationAllowed);

        $references[$reference] = [...$references[$reference] ?? [], ...$changed];
        $policy = (new RunPolicyEvaluator())->evaluate('KAN-1', 'governed', $references, []);

        self::assertFalse($policy->mutationAllowed);
        self::assertStringNotContainsString('host-native implementation', $policy->nextAction);
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function whatTakesAwayThePermissionToChangeFiles(): iterable
    {
        yield 'the Contract is not approved' => ['contract', ['state' => 'candidate']];
        foreach (['invalid', 'missing', 'unavailable'] as $state) {
            yield 'the approval is ' . $state => ['approval', ['state' => $state]];
        }
        yield 'the Run belongs to an older revision' => ['contract', ['revision' => 2, 'run_revision' => 1]];
        yield 'the execution plan is missing' => ['execution_plan', ['state' => RunManifestProjector::PLAN_MISSING]];
        yield 'the Session is closed' => ['session', ['state' => 'done']];
        yield 'Recall is stale' => ['recall', ['state' => 'stale']];
        yield 'the execution contract is missing' => ['execution_contract', ['state' => 'missing']];
        yield 'the review failed' => ['review', ['state' => 'fail']];
    }

    public function testHostWorkNamesThePipelineStagesOfThePreparedExecutionPlan(): void
    {
        $references = $this->hostWorkReferences();
        $references['execution_plan'] = [
            'owner' => 'agent-loop',
            'state' => 'prepared',
            'observation_mode' => 'checked',
            'source' => 'execution_plan',
            'profile' => 'standard',
            'stages' => ['investigate', 'build', 'pre-review-validation', 'correctness-review', 'blindspot-review', 'verify'],
            'pipeline' => ['state' => 'in_progress', 'current_stage' => 'investigate'],
        ];

        $policy = (new RunPolicyEvaluator())->evaluate('ABC-123', 'governed', $references, []);

        self::assertSame('host_work', $policy->nextActionKind);
        self::assertSame(
            'perform the approved host-native implementation for ABC-123 through the standard execution pipeline, '
            . 'whose stages finish requires to complete: investigate, build, pre-review-validation, correctness-review, blindspot-review, verify '
            . '(agent-loop pipeline status ABC-123 --format=json names the current stage) before calling agent-loop finish ABC-123',
            $policy->nextAction,
        );
    }

    public function testHostWorkSaysAManualProfileRequiresNoPipelineStages(): void
    {
        $references = $this->hostWorkReferences();
        $references['execution_plan'] = [
            'owner' => 'agent-loop',
            'state' => 'prepared',
            'observation_mode' => 'checked',
            'profile' => 'manual',
            'stages' => [],
            // As the manifest projects it: without stages the pipeline is complete before any work is done.
            'pipeline' => ['state' => 'complete'],
        ];

        $policy = (new RunPolicyEvaluator())->evaluate('ABC-123', 'governed', $references, []);

        self::assertSame(
            'perform the approved host-native implementation for ABC-123 before calling agent-loop finish ABC-123; the approved manual execution profile requires no independent pipeline stages',
            $policy->nextAction,
        );
    }

    public function testACompletedPipelineIsFinishedWhileOnlyCurrentValidationEvidenceIsMissing(): void
    {
        foreach (['validation', 'integrity'] as $gate) {
            $references = $this->completedPipelineReferences($gate);

            $policy = (new RunPolicyEvaluator())->evaluate('ABC-123', 'governed', $references, []);

            self::assertSame('agent-loop finish ABC-123', $policy->nextAction, $gate);
            self::assertSame('command', $policy->nextActionKind, $gate);
            self::assertSame(
                ['executable' => 'agent-loop', 'arguments' => ['finish', 'ABC-123'], 'template' => false],
                $policy->nextActionInvocation?->toArray(),
                $gate,
            );
            self::assertTrue($policy->mutationAllowed, $gate . ': finish validates only while the Run is still open for changes.');
        }
    }

    public function testACompletedPipelineKeepsTheHostWorkOfAFailedValidationAndOfOtherGates(): void
    {
        $references = $this->completedPipelineReferences('validation');
        $references['verification']['validation_failed'] = true;
        $failed = (new RunPolicyEvaluator())->evaluate('ABC-123', 'governed', $references, []);
        self::assertSame('host_work', $failed->nextActionKind);
        self::assertStringStartsWith('change the implementation so the declared validation passes', $failed->nextAction);

        $other = (new RunPolicyEvaluator())->evaluate('ABC-123', 'governed', $this->completedPipelineReferences('implementation'), []);
        self::assertSame('host_work', $other->nextActionKind);
        self::assertSame(
            'perform the approved host-native implementation for ABC-123 before calling agent-loop finish ABC-123; the standard execution pipeline of this Run is already complete',
            $other->nextAction,
        );
    }

    /** @return array<string, array<string, mixed>> */
    private function completedPipelineReferences(string $gate): array
    {
        $references = $this->hostWorkReferences();
        $references['verification']['gate'] = $gate;
        $references['execution_plan'] = [
            'owner' => 'agent-loop',
            'state' => 'prepared',
            'profile' => 'standard',
            'stages' => ['investigate', 'build', 'verify'],
            'pipeline' => ['state' => 'complete'],
        ];

        return $references;
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function unusableExecutionPlanReferences(): iterable
    {
        yield 'stale plan' => [['owner' => 'agent-loop', 'state' => 'stale', 'profile' => 'standard', 'stages' => ['investigate']]];
        yield 'invalid plan' => [['owner' => 'agent-loop', 'state' => 'invalid', 'reason' => 'broken']];
        yield 'no plan' => [['owner' => 'agent-loop', 'state' => 'none']];
        yield 'malformed stages' => [['owner' => 'agent-loop', 'state' => 'prepared', 'profile' => 'standard', 'stages' => ['investigate', 7], 'pipeline' => ['state' => 'in_progress']]];
        yield 'stale execution state' => [['owner' => 'agent-loop', 'state' => 'prepared', 'profile' => 'standard', 'stages' => ['investigate'], 'pipeline' => ['state' => 'stale']]];
        yield 'no pipeline progress' => [['owner' => 'agent-loop', 'state' => 'prepared', 'profile' => 'standard', 'stages' => ['investigate']]];
        yield 'selected profile without a Run' => [['owner' => 'agent-loop', 'state' => 'selected', 'profile' => 'standard', 'stages' => ['investigate']]];
    }

    /** @param array<string, mixed> $plan */
    #[DataProvider('unusableExecutionPlanReferences')]
    public function testHostWorkInventsNoStagesWithoutAUsableExecutionPlanProjection(array $plan): void
    {
        $references = $this->hostWorkReferences();
        $references['execution_plan'] = $plan;

        $policy = (new RunPolicyEvaluator())->evaluate('ABC-123', 'governed', $references, []);

        self::assertSame(
            'perform the approved host-native implementation for ABC-123 before calling agent-loop finish ABC-123',
            $policy->nextAction,
        );
    }

    /** @return array<string, array<string, mixed>> */
    private function hostWorkReferences(): array
    {
        $references = $this->references(
            contract: 'approved',
            approval: 'current',
            session: 'active',
            recall: 'compiled',
            executionContract: 'not_required',
            verification: 'blocked',
            review: 'missing',
            learning: 'missing',
        );
        $references['verification']['gate'] = 'validation';
        $references['verification']['action'] = 'composer test';

        return $references;
    }

    public function testRecallOutcomesGateEmitsOutcomeTemplateBeforeLearningDecision(): void
    {
        $references = $this->references(
            contract: 'approved',
            approval: 'current',
            session: 'active',
            recall: 'compiled',
            executionContract: 'not_required',
            verification: 'blocked',
            review: 'ok',
            learning: 'missing',
        );
        $references['verification']['gate'] = 'recall_outcomes';
        $references['verification']['action'] = 'agent-loop finish ABC-123 --recall-outcome-draft .agent-loop/recall/ABC-123/recall-log.draft.json --by <actor> --commit <commit>';

        $policy = (new RunPolicyEvaluator())->evaluate('ABC-123', 'governed', $references, []);

        self::assertSame('incomplete', $policy->state);
        self::assertFalse($policy->mutationAllowed);
        self::assertFalse($policy->ordinaryCloseAllowed);
        self::assertSame('command_template', $policy->nextActionKind);
        self::assertSame(
            'agent-loop finish ABC-123 --recall-outcome-draft .agent-loop/recall/ABC-123/recall-log.draft.json --by <actor> --commit <commit>',
            $policy->nextAction,
        );
        self::assertStringNotContainsString('--learning', $policy->nextAction);
    }

    public function testLearningTemplateAsksForTheReasonWhileObservationsExistInAnyPendingState(): void
    {
        foreach (['missing', 'stale', 'invalid'] as $learningState) {
            $references = $this->references(
                contract: 'approved',
                approval: 'current',
                session: 'active',
                recall: 'compiled',
                executionContract: 'not_required',
                verification: 'ready',
                review: 'ok',
                learning: $learningState,
            );
            $references['learning']['review_observations'] = ['Budget 0 still admits one target.'];

            $policy = (new RunPolicyEvaluator())->evaluate('ABC-123', 'governed', $references, []);

            // D2 (#1484): no_durable_learning stays available, with a reason.
            self::assertStringContainsString('<no_durable_learning|findings_recorded|follow_up_required>', $policy->nextAction, $learningState);
            self::assertStringContainsString('[--learning-reason <required-for-no_durable_learning:why-the-review-observations-need-no-durable-learning>]', $policy->nextAction, $learningState);
        }
    }

    public function testReadyToCloseNeverReopensMutation(): void
    {
        $policy = (new RunPolicyEvaluator())->evaluate(
            'ABC-123',
            'governed',
            $this->references(
                contract: 'approved',
                approval: 'current',
                session: 'active',
                recall: 'compiled',
                executionContract: 'not_required',
                verification: 'passed',
                review: 'ok',
                learning: 'decided',
            ),
            [],
        );

        self::assertSame('ready_to_close', $policy->state);
        self::assertFalse($policy->mutationAllowed);
        self::assertTrue($policy->ordinaryCloseAllowed);
        self::assertSame('agent-loop finish ABC-123', $policy->nextAction);
    }

    public function testCompleteRunKeepsCloseIdempotentWithoutReopeningMutation(): void
    {
        $policy = (new RunPolicyEvaluator())->evaluate(
            'ABC-123',
            'governed',
            $this->references(
                contract: 'approved',
                approval: 'current',
                session: 'done',
                recall: 'compiled',
                executionContract: 'not_required',
                verification: 'passed',
                review: 'ok',
                learning: 'decided',
            ),
            [],
        );

        self::assertSame('complete', $policy->state);
        self::assertFalse($policy->mutationAllowed);
        self::assertTrue($policy->ordinaryCloseAllowed);
        self::assertSame('none', $policy->nextAction);
    }

    /**
     * #1237: a closed Run is frozen. Whatever the other references would say about
     * a later workspace, its policy is complete with nothing left to do.
     */
    public function testAClosedRunIsCompleteWithoutReopeningMutation(): void
    {
        $references = $this->references(
            contract: 'approved',
            approval: 'current',
            session: 'done',
            recall: 'stale',
            executionContract: 'not_required',
            verification: 'stale',
            review: 'stale',
            learning: 'stale',
        );
        $references['closure'] = ['owner' => 'agent-loop', 'state' => 'closed'];

        $policy = (new RunPolicyEvaluator())->evaluate('ABC-123', 'governed', $references, []);

        self::assertSame('complete', $policy->state);
        self::assertFalse($policy->mutationAllowed);
        self::assertSame('none', $policy->nextAction);
        self::assertSame('none', $policy->nextActionKind);
        self::assertSame([], $policy->blockers);
    }

    public function testAClosedRunStillNamesTheBoardReconciliationAndFailsClosedOnDisagreements(): void
    {
        $references = $this->references(
            contract: 'approved',
            approval: 'current',
            session: 'done',
            recall: 'compiled',
            executionContract: 'not_required',
            verification: 'passed',
            review: 'ok',
            learning: 'decided',
        );
        $references['closure'] = ['owner' => 'agent-loop', 'state' => 'closed'];
        $board = ['code' => 'board.active_after_run_complete', 'owner' => 'agent-kanban', 'message' => 'Card is still in DOING.'];

        $reconcile = (new RunPolicyEvaluator())->evaluate('ABC-123', 'governed', $references, [$board]);
        self::assertSame('complete', $reconcile->state);
        self::assertSame('host_work', $reconcile->nextActionKind);
        self::assertStringContainsString('board.active_after_run_complete', $reconcile->nextAction);

        $digest = ['code' => 'run.contract_digest_mismatch', 'owner' => 'agent-loop', 'message' => 'Digest drift.'];
        $blocked = (new RunPolicyEvaluator())->evaluate('ABC-123', 'governed', $references, [$digest]);
        self::assertSame('blocked', $blocked->state);
        self::assertSame([$digest], $blocked->blockers);
    }

    /** A closed Run's board disagreement that names its repair routes to that command, not to prose (#1406). */
    public function testAClosedRunsBoardRepairInvocationBecomesTheNextCommand(): void
    {
        $references = $this->references(
            contract: 'approved',
            approval: 'current',
            session: 'done',
            recall: 'compiled',
            executionContract: 'not_required',
            verification: 'passed',
            review: 'ok',
            learning: 'decided',
        );
        $references['closure'] = ['owner' => 'agent-loop', 'state' => 'closed'];
        $repair = ['executable' => 'agent-loop', 'arguments' => ['workflow', 'close', 'ABC-123', '--status', 'done'], 'template' => false];
        $board = [
            'code' => 'board.active_after_run_complete',
            'owner' => 'agent-kanban',
            'message' => 'Card is still in DOING.',
            'repair_action' => 'agent-loop workflow close ABC-123 --status done',
            'repair_invocation' => $repair,
        ];

        $evaluation = (new RunPolicyEvaluator())->evaluate('ABC-123', 'governed', $references, [$board]);

        self::assertSame('complete', $evaluation->state);
        self::assertSame('command', $evaluation->nextActionKind);
        self::assertSame('agent-loop workflow close ABC-123 --status done', $evaluation->nextAction);
        self::assertSame($repair, $evaluation->nextActionInvocation?->toArray());
    }

    public function testDisagreementFailsClosedWithTheSameObservableBlocker(): void
    {
        $disagreement = [
            'code' => 'run.contract_digest_mismatch',
            'owner' => 'agent-loop',
            'message' => 'Governed Run Contract digest does not match the current Contract artifact.',
        ];

        $policy = (new RunPolicyEvaluator())->evaluate(
            'ABC-123',
            'governed',
            $this->references(
                contract: 'approved',
                approval: 'current',
                session: 'active',
                recall: 'compiled',
                executionContract: 'not_required',
                verification: 'pending_close',
                review: 'missing',
                learning: 'missing',
            ),
            [$disagreement],
        );

        self::assertSame('blocked', $policy->state);
        self::assertFalse($policy->mutationAllowed);
        self::assertFalse($policy->ordinaryCloseAllowed);
        self::assertSame([$disagreement], $policy->blockers);
        // The fail-closed properties above are the point of this test. The
        // action itself must not be the read-only inspection command, which
        // cannot alter the state that produced the disagreement.
        self::assertSame('host_work', $policy->nextActionKind);
        self::assertStringNotContainsString('workflow manifest', $policy->nextAction);
        self::assertStringContainsString('run.contract_digest_mismatch', $policy->nextAction);
    }

    /**
     * #1480: a pending Attention is presented as its resolve gate, also for a recovered pipeline, while failing
     * validation and a task-validity decision still come first and nothing changes without an Attention.
     */
    public function testAPendingAttentionIsTheResolveGateAlsoForARecoveredPipeline(): void
    {
        $resolve = 'agent-loop workflow attention ABC-123 --resolve attention:abc --by <actor>';
        foreach ([
            'independent review pipeline is waiting for Attention',
            'recovered execution pipeline: independent review pipeline is waiting for Attention',
        ] as $reason) {
            $policy = (new RunPolicyEvaluator())->evaluate('ABC-123', 'governed', $this->attentionReferences($reason, 'attention:abc'), []);
            self::assertSame(RunPolicyEvaluation::KIND_DECISION_REQUIRED, $policy->nextActionKind, $reason);
            self::assertSame($resolve, $policy->nextAction, $reason);
        }

        $recovered = (new RunPolicyEvaluator())->evaluate('ABC-123', 'governed', $this->attentionReferences('recovered execution pipeline: independent review pipeline is incomplete at stage correctness-review', null), []);
        self::assertSame('agent-loop pipeline stage ABC-123', $recovered->nextAction, 'without an Attention the recovered route is unchanged');

        $failing = $this->attentionReferences('independent review pipeline is waiting for Attention', 'attention:abc');
        $failing['verification'] = ['owner' => 'agent-loop', 'state' => 'blocked', 'gate' => 'validation', 'validation_failed' => true, 'reason' => 'phpunit failed'];
        $policy = (new RunPolicyEvaluator())->evaluate('ABC-123', 'governed', $failing, []);
        self::assertSame(RunPolicyEvaluation::KIND_HOST_WORK, $policy->nextActionKind, 'failing validation stays first');

        $policy = (new RunPolicyEvaluator())->evaluate('ABC-123', 'governed', $this->attentionReferences('independent review pipeline is waiting for Attention', 'attention:abc'), [
            ['code' => TaskValidity::CARD_DROPPED, 'owner' => 'agent-kanban', 'message' => 'Board card ABC-123 is archived as dropped.'],
        ]);
        self::assertSame(RunPolicyEvaluation::KIND_DECISION_REQUIRED, $policy->nextActionKind);
        self::assertStringStartsWith('Board card ABC-123 is archived as dropped.', $policy->nextAction, 'the task-validity decision outranks the Attention');
    }

    /** @return array<string, array<string, mixed>> */
    private function attentionReferences(string $reason, ?string $attentionId): array
    {
        return [
            'session' => ['owner' => 'agent-session', 'state' => 'active'],
            'contract' => ['owner' => 'agent-loop', 'state' => 'approved', 'revision' => 1],
            'approval' => ['owner' => 'agent-loop', 'state' => 'current'],
            'recall' => ['owner' => 'agent-recall-compiler', 'state' => 'compiled'],
            'execution_contract' => ['owner' => 'agent-loop', 'state' => 'not_required'],
            'verification' => ['owner' => 'agent-loop', 'state' => 'blocked', 'gate' => 'execution_review', 'reason' => $reason],
            'review' => ['owner' => 'agent-recall-compiler', 'state' => 'unacknowledged', 'source' => ['sha256' => 'sha256:' . str_repeat('a', 64)]],
            'learning' => ['owner' => 'agent-learning', 'state' => 'missing'],
            'execution_plan' => ['owner' => 'agent-loop', 'state' => 'prepared', 'pipeline' => $attentionId === null
                ? ['state' => 'in_progress', 'current_stage' => 'correctness-review']
                : ['state' => 'waiting_for_attention', 'attention_id' => $attentionId, 'current_stage' => 'correctness-review']],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function references(
        string $contract,
        string $approval,
        string $session,
        string $recall,
        string $executionContract,
        string $verification,
        string $review,
        string $learning,
    ): array {
        return [
            'session' => ['owner' => 'agent-session', 'state' => $session],
            'contract' => ['owner' => 'agent-loop', 'state' => $contract],
            'approval' => ['owner' => 'agent-loop', 'state' => $approval],
            'recall' => ['owner' => 'agent-recall-compiler', 'state' => $recall],
            'execution_contract' => ['owner' => 'agent-loop', 'state' => $executionContract],
            'verification' => ['owner' => 'agent-loop', 'state' => $verification],
            'review' => ['owner' => 'agent-recall-compiler', 'state' => $review],
            'learning' => ['owner' => 'agent-learning', 'state' => $learning],
        ];
    }
}
