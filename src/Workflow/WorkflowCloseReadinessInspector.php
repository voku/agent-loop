<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Closure;
use RuntimeException;
use voku\AgentLoop\Execution\ExecutionContextPolicy;
use voku\AgentLoop\Execution\ExecutionEvidenceKind;
use voku\AgentLoop\Execution\ExecutionEvidenceStore;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionStageKind;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\ValidationRepairFeedback;
use voku\AgentLoop\Execution\StageResult;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLearning\GuidanceOutcomeEventRepository;
use voku\AgentLearning\RecallSelectionEventRepository;
use voku\AgentLearning\RunLearningDecision;
use voku\AgentLearning\RunLearningDecisionStore;
use voku\AgentLoop\AgentLoopVerifier;
use voku\AgentLoop\Edit\Verify\MapRefresher;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\RecallOutputRoot;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentMap\Index\IndexReader;
use voku\AgentRecallCompiler\Output\CompiledRecallOutputReader;
use voku\AgentSession\Session;
use voku\AgentSession\ValidationStatus;

/**
 * Single read-only owner for the gates that decide whether normal workflow
 * close can succeed. Mutations remain in WorkflowCloseCommand.
 */
final readonly class WorkflowCloseReadinessInspector
{
    public function __construct(private string $rootPath)
    {
    }

    /**
     * @param (Closure(): ?RunLearningDecision)|null $learningDecisionReader reads the Run's Learning decision;
     *        a caller that also projects the decision passes its own reader so
     *        both use one read (#1340). Without one the decision is read here.
     */
    public function inspect(
        TaskContract $contract,
        GovernedRun $run,
        Session $session,
        ?Closure $learningDecisionReader = null,
    ): WorkflowCloseReadiness {
        $nonWaivable = [];

        $bindingFailure = $this->runContractBindingFailure($run, $contract);
        if ($bindingFailure !== null) {
            $nonWaivable[] = ['gate' => 'contract_binding', 'detail' => $bindingFailure];

            return new WorkflowCloseReadiness(null, $nonWaivable, [], [], []);
        }

        $configChange = (new ContractApprovalPolicy($this->rootPath))->unapprovedConfigChange($contract);
        if ($configChange !== null) {
            $nonWaivable[] = ['gate' => 'approval_authority', 'detail' => $configChange];

            return new WorkflowCloseReadiness(null, $nonWaivable, [], [], []);
        }

        $executionContract = (new ExecutionContractStore($this->rootPath))->inspect($contract->taskId);
        $executionContractState = is_string($executionContract['state'] ?? null) ? $executionContract['state'] : 'invalid';
        if (!in_array($executionContractState, ['ready', 'not_required'], true)) {
            $nonWaivable[] = [
                'gate' => 'execution_contract',
                'detail' => 'successful close requires a current execution contract when L2 policy is selected; current state is ' . $executionContractState,
            ];

            return new WorkflowCloseReadiness(null, $nonWaivable, [], [], []);
        }

        if ((new ExecutionPlanStore($this->rootPath))->find($contract->taskId) === null) {
            $nonWaivable[] = ['gate' => 'execution_plan', 'detail' => self::missingPlan($contract->taskId)];

            return new WorkflowCloseReadiness(null, $nonWaivable, [], [], []);
        }

        $pendingExecution = $this->pendingExecution($contract, $run);
        $recoveredExecutionPending = $pendingExecution === 'recovered';
        $executionStageInProgress = $pendingExecution !== null;
        $executionReviewFailure = $this->independentReviewPipelineFailure($contract, $run);
        if ($recoveredExecutionPending && $executionReviewFailure !== null) {
            $executionReviewFailure = 'recovered execution pipeline: ' . $executionReviewFailure;
        }
        $learningRoot = WorkflowLearningRoot::forRun($this->rootPath, $run);
        try {
            $boundary = PostExecutionEvidenceBoundary::inspect($this->rootPath, $contract, $session);
        } catch (ImplementationSnapshotUnavailable $exception) {
            return new WorkflowCloseReadiness(
                null,
                $executionStageInProgress && $executionReviewFailure !== null
                    ? [['gate' => 'execution_review', 'detail' => $executionReviewFailure]]
                    : [],
                [['gate' => 'implementation', 'detail' => $exception->getMessage()]],
                [],
                [],
            );
        }
        foreach ($boundary->integrityFailures() as $detail) {
            $nonWaivable[] = ['gate' => 'integrity', 'detail' => $detail];
        }
        $learningDecision = $learningDecisionReader !== null
            ? $learningDecisionReader()
            : (new RunLearningDecisionStore($learningRoot))->find($run->runId);
        $learningAuthorityFailure = self::learningAuthorityFailure($learningDecision);
        if ($learningAuthorityFailure !== null) {
            // An authority violation, not stale evidence: no refresh can make
            // this decision current. It keeps the position the integrity entry
            // had, so the pipeline-stage and failed-validation ordering below
            // is unchanged.
            $nonWaivable[] = ['gate' => 'learning_authority', 'detail' => $learningAuthorityFailure];
        }
        $learningBindingFailure = self::bindingFailure($learningDecision, $boundary);
        // The stale binding is identified by its position, never by its text
        // (#1340); every array_unshift() below moves it one place back.
        $staleLearningBindingPosition = null;
        if ($learningBindingFailure !== null) {
            $staleLearningBindingPosition = count($nonWaivable);
            $nonWaivable[] = ['gate' => 'integrity', 'detail' => $learningBindingFailure];
        }
        if ($executionReviewFailure !== null && $executionStageInProgress) {
            // Resume the current execution stage (or its pending Attention),
            // recovered or not, before acting on older close-out evidence. The
            // integrity failures stay listed but do not hide the actionable
            // stage: the pipeline records its own ExecutionEvidenceStore
            // evidence, and finish refreshes session validation and the
            // blind-spot report once the pipeline is complete.
            array_unshift($nonWaivable, ['gate' => 'execution_review', 'detail' => $executionReviewFailure]);
            $staleLearningBindingPosition = $staleLearningBindingPosition === null ? null : $staleLearningBindingPosition + 1;
        } elseif ($executionReviewFailure !== null) {
            // A pipeline that has not started or has no pending stage keeps
            // the established close ordering behind integrity failures.
            $nonWaivable[] = ['gate' => 'execution_review', 'detail' => $executionReviewFailure];
        }

        $validation = $this->validationSnapshot($contract, $boundary);
        if ($nonWaivable !== []) {
            foreach ($validation['obligations'] as $obligation) {
                if ($obligation['status'] === 'failed' && !$recoveredExecutionPending) {
                    array_unshift($nonWaivable, [
                        'gate' => 'validation',
                        'detail' => $validation['detail'] ?? 'current validation failed',
                    ]);
                    $staleLearningBindingPosition = $staleLearningBindingPosition === null ? null : $staleLearningBindingPosition + 1;
                    break;
                }
            }

            return new WorkflowCloseReadiness($boundary, $nonWaivable, [], $validation['obligations'], $validation['passed_messages'], $staleLearningBindingPosition);
        }

        $failures = [];
        $passedMessages = $validation['passed_messages'];

        foreach ([
            'recall' => $this->checkRecallGate($contract->taskId),
            'validation' => ['detail' => $validation['detail'], 'message' => null],
            'review' => $this->checkReviewGate($contract->taskId),
            'recall_outcomes' => $this->checkRecallOutcomeGate($contract, $learningRoot),
            'learning_decision' => $this->checkLearningDecisionGate($learningDecision),
            'edit_verification' => $this->checkEditVerificationGate($contract->taskId),
            'verify' => $this->checkVerifyGate($contract->taskId),
        ] as $gate => $result) {
            if ($result['detail'] !== null) {
                $failures[] = ['gate' => $gate, 'detail' => $result['detail']];
                continue;
            }
            if ($result['message'] !== null) {
                $passedMessages[] = $result['message'];
            }
        }

        return new WorkflowCloseReadiness(
            $boundary,
            [],
            $failures,
            $validation['obligations'],
            $passedMessages,
        );
    }

    /**
     * @param (Closure(): ?RunLearningDecision)|null $learningDecisionReader reads the Run's Learning decision;
     *        a projection passes its own so it reads the decision once (#1350)
     */
    public function pendingRecoveredExecutionFailure(
        TaskContract $contract,
        GovernedRun $run,
        ?Closure $learningDecisionReader = null,
    ): ?string {
        if (!$this->recoveredExecutionPending($contract, $run)) {
            // A completed pipeline whose workspace candidate changed afterwards
            // has no fresh reviews of the content that would be closed.
            return $this->completedCandidateDriftFailure($contract, $run, $learningDecisionReader);
        }
        $failure = $this->independentReviewPipelineFailure($contract, $run);

        return $failure === null ? null : 'recovered execution pipeline: ' . $failure;
    }

    private function recoveredExecutionPending(TaskContract $contract, GovernedRun $run): bool
    {
        return $this->pendingExecution($contract, $run) === 'recovered';
    }

    /**
     * Whether a non-manual pipeline bound to this Run, Contract revision and
     * plan still has a current stage or pending Attention to act on:
     * 'recovered' after a pipeline recovery, 'ordinary' otherwise, null when
     * nothing is pending. Plan and state are loaded once.
     *
     * @return 'ordinary'|'recovered'|null
     */
    private function pendingExecution(TaskContract $contract, GovernedRun $run): ?string
    {
        $plan = (new ExecutionPlanStore($this->rootPath))->find($contract->taskId);
        if ($plan === null
            || $plan->profile === ExecutionProfileName::MANUAL
            || !$plan->isBoundToRun($run)) {
            return null;
        }

        $state = (new ExecutionStateStore($this->rootPath))->find($contract->taskId);
        if ($state === null
            || $state->taskId !== $contract->taskId
            || $state->runId !== $run->runId
            || $state->contractRevision !== $plan->contractRevision
            || !hash_equals($state->executionPlanDigest, $plan->digest())
            || ($state->currentStageId === null && $state->attention === null)) {
            return null;
        }

        return $state->recoveryHistory !== [] ? 'recovered' : 'ordinary';
    }

    /** @param (Closure(): ?RunLearningDecision)|null $learningDecisionReader */
    private function completedCandidateDriftFailure(
        TaskContract $contract,
        GovernedRun $run,
        ?Closure $learningDecisionReader,
    ): ?string {
        $plan = (new ExecutionPlanStore($this->rootPath))->find($contract->taskId);
        if ($plan === null
            || $plan->profile === ExecutionProfileName::MANUAL
            || !$plan->isBoundToRun($run)) {
            return null;
        }
        $state = (new ExecutionStateStore($this->rootPath))->find($contract->taskId);
        if ($state === null
            || $state->runId !== $run->runId
            || $state->contractRevision !== $plan->contractRevision
            || !hash_equals($state->executionPlanDigest, $plan->digest())
            || $state->currentStageId !== null
            || $state->attention !== null) {
            return null;
        }

        // This path is reached when the verification receipt still matches the
        // content snapshot, so only a mode-only change remains. After the Learning
        // decision such a change must not retract the Run's recorded completion;
        // content changes are superseded through the receipt check instead.
        $learningDecision = $learningDecisionReader !== null
            ? $learningDecisionReader()
            : (new RunLearningDecisionStore(WorkflowLearningRoot::forRun($this->rootPath, $run)))->find($run->runId);
        if ($learningDecision !== null) {
            return null;
        }

        return $this->candidateDriftFailure($contract->taskId, $state->candidateRevision);
    }

    /**
     * The accepted reviews describe the execution's candidate; close must not
     * carry them over to different workspace content, and neither must finish when it
     * writes the review report again. Null when the observed workspace holds that candidate.
     */
    public function candidateDriftFailure(string $taskId, string $reviewedCandidate): ?string
    {
        try {
            // finish --workspace compares the registered worktree it observes (#1487); otherwise the owner checkout.
            $observation = (new ExecutionGateway($this->rootPath))->observeCandidateDrift($taskId, ObservedWorkspace::bound($this->rootPath));
            [$kind, $observed] = $observation;
        } catch (RuntimeException $exception) {
            // Close stays blocked; only the reason names the missing base when that is why.
            return 'the current workspace candidate cannot be compared with the reviewed candidate ' . $reviewedCandidate . ': ' . $exception->getMessage()
                . $this->missingBaseHint($taskId);
        }
        return self::driftGuidance($kind, $observed, $taskId, $reviewedCandidate, outsideScopePaths: $observation[2] ?? []);
    }

    /** How to restore the governed base commit when this repository no longer holds it; empty otherwise. */
    private function missingBaseHint(string $taskId): string
    {
        $base = (new ExecutionPlanStore($this->rootPath))->find($taskId)?->baseCommit;
        if ($base === null || GitWorkTree::resolveCommit($this->rootPath, $base) !== null) {
            return '';
        }

        return '; the governed base commit ' . $base . ' is not in this repository, so the reviewed candidate cannot be compared: fetch it (git fetch origin ' . $base
            . ') and run agent-loop finish ' . $taskId . ' again';
    }

    /**
     * The close-gate reason for an observed candidate drift (see
     * ExecutionGateway::observeCandidateDrift()); null when nothing drifted. Shared
     * with pipeline status/run so both name the same next step. $candidateWorkspace is
     * the explicitly compared worktree, named in a recovery command for an intended revert.
     * $outsideScopePaths are the paths of a 'changed_outside_scope' drift one by one, each
     * named in its own --add-scope; $observed only displays them (#1237).
     *
     * @param list<string> $outsideScopePaths
     */
    public static function driftGuidance(string $kind, ?string $observed, string $taskId, string $reviewedCandidate, ?string $candidateWorkspace = null, array $outsideScopePaths = []): ?string
    {
        if ($kind === 'awaiting_adoption') {
            return 'the workspace still holds the base, not the reviewed candidate ' . $reviewedCandidate
                . '; adopt the reviewed candidate from its worktree before finish';
        }
        if ($kind === 'changed_after_learning') {
            return 'the workspace changed after the reviewed candidate ' . $reviewedCandidate
                . ' and the Run already recorded its Learning decision; start a new Contract revision (agent-loop workflow plan ' . $taskId . ' ... --supersede) to change the implementation';
        }
        if ($kind === 'reverts_reviewed_paths') {
            $guidance = 'the workspace changed after the reviewed candidate ' . $reviewedCandidate
                . ' and holds base content again on a path that candidate changed; adopt the reviewed candidate from its worktree (or restore those paths) before agent-loop pipeline recover ' . $taskId . ' or finish';

            return $observed === null ? $guidance : $guidance . '; if the revert is intended, run agent-loop pipeline recover ' . $taskId . ' --candidate ' . $observed
                . ($candidateWorkspace === null ? '' : ' --workspace ' . escapeshellarg($candidateWorkspace))
                . ' to reopen build for fresh reviews of the reverted content';
        }
        if ($kind === 'changed_outside_scope' && $observed !== null) {
            $addScope = $outsideScopePaths === []
                ? '--add-scope <path>'
                : implode(' ', array_map(static fn (string $path): string => '--add-scope ' . escapeshellarg($path), $outsideScopePaths));

            return 'the candidate worktree changed paths outside the approved scope after the reviewed candidate ' . $reviewedCandidate . ': ' . $observed
                . '; recovery would refuse them, so revert those paths in that worktree, or supersede the Contract with agent-loop workflow plan ' . $taskId . ' --by <actor> --supersede ' . $addScope;
        }
        if ($kind === 'merged_with_other_work' && $observed !== null) {
            return 'the owner checkout\'s HEAD holds the reviewed candidate ' . $reviewedCandidate
                . ' merged with other committed work on the approved scope, so it is no new candidate and needs no recovery; finish against the reviewed content in a separate worktree, without switching this checkout: git worktree add --detach <dir> ' . $observed
                . ' && agent-loop finish ' . $taskId . ' --workspace <dir>, then git worktree remove <dir> (commit ' . $observed . ' has exactly the reviewed tree; a fresh worktree has no installed dependencies, so validation that runs there needs them installed first; finish at the reviewed head before merging avoids this)';
        }
        if ($kind === 'changed_with_foreign_files') {
            return 'the owner checkout changed the approved scope after the reviewed candidate ' . $reviewedCandidate
                . ' and also holds unrelated changes outside the scope; set those aside, or move the changed candidate into a clean worktree and run agent-loop pipeline recover ' . $taskId . ' --candidate <its candidate> --workspace <that worktree>';
        }
        if ($observed === null) {
            return null;
        }

        return sprintf(
            'the workspace holds candidate %s, not the reviewed candidate %s; reopen the pipeline for fresh reviews with agent-loop pipeline recover %s --candidate %s',
            $observed,
            $reviewedCandidate,
            $taskId,
            $observed,
        );
    }

    /** Without the plan nothing says which reviews the Run requires, so it never closes as if it required none. */
    private static function missingPlan(string $taskId): string
    {
        return 'the execution plan of the current governed Run is missing, so its required reviews are unknown; restore it with agent-loop enter ' . $taskId;
    }

    private function independentReviewPipelineFailure(TaskContract $contract, GovernedRun $run): ?string
    {
        $plan = (new ExecutionPlanStore($this->rootPath))->find($contract->taskId);
        if ($plan === null) {
            return self::missingPlan($contract->taskId);
        }
        if (!$plan->isBoundToRun($run)) {
            return 'execution plan is stale for the current Run and Contract';
        }
        if ($plan->profile === ExecutionProfileName::MANUAL) {
            return null;
        }

        $state = (new ExecutionStateStore($this->rootPath))->find($contract->taskId);
        if ($state === null) {
            return 'independent review pipeline has not started';
        }
        if (
            $state->taskId !== $contract->taskId
            || $state->runId !== $run->runId
            || $state->contractRevision !== $plan->contractRevision
            || !hash_equals($state->executionPlanDigest, $plan->digest())
        ) {
            return 'execution state is stale for the current Run and execution plan';
        }
        if ($state->attention !== null) {
            return 'independent review pipeline is waiting for Attention';
        }
        if ($state->currentStageId !== null) {
            // A candidate sent back to repair after a failed validation says why, so a developer reading the Run
            // (agent-ui, run manifest) sees the failure the host is repairing, not only the stage it is at.
            $failure = ValidationRepairFeedback::forRepairStage($plan, $state, $state->currentStageId);

            return 'independent review pipeline is incomplete at stage ' . $state->currentStageId
                . ($failure === null ? '' : '; the last validation failed: ' . self::oneLine($failure));
        }
        $drift = $this->candidateDriftFailure($contract->taskId, $state->candidateRevision);
        if ($drift !== null) {
            return $drift;
        }

        $lastMutatingStageIndex = -1;
        foreach ($plan->stages as $index => $stage) {
            if ($stage->kind === ExecutionStageKind::AGENT && $stage->mayMutate) {
                $lastMutatingStageIndex = $index;
            }
        }

        // Earlier reviews guide later implementation and hardening. The close
        // gate needs the semantic reviews performed after the final mutator,
        // bound to the candidate that is actually being closed.
        $reviewStages = [];
        foreach ($plan->stages as $index => $stage) {
            if ($index <= $lastMutatingStageIndex
                || $stage->kind !== ExecutionStageKind::AGENT
                || $stage->roleId === null) {
                continue;
            }
            $capabilities = $plan->role($stage->roleId)->requiredCapabilities;
            if (in_array('review', $capabilities, true) || in_array('architecture-review', $capabilities, true)) {
                $reviewStages[] = $stage;
            }
        }
        if ($reviewStages === []) {
            return 'selected non-manual profile has no semantic review stage after its final mutating stage';
        }

        foreach ($reviewStages as $stage) {
            $result = null;
            foreach (array_reverse($state->history) as $accepted) {
                if ($accepted->result->stageId === $stage->id) {
                    $result = $accepted->result;
                    break;
                }
            }
            if (!$result instanceof StageResult || $result->outcome !== StageOutcome::PASS) {
                return 'semantic review stage ' . $stage->id . ' has no accepted PASS result';
            }
            if (!hash_equals($result->candidateRevision, $state->candidateRevision)) {
                return 'semantic review stage ' . $stage->id . ' is stale for the final candidate';
            }
            if ($stage->contextPolicy !== ExecutionContextPolicy::FRESH_REQUIRED || $result->contextId === null) {
                return 'semantic review stage ' . $stage->id . ' has no fresh observed context identity';
            }
            foreach ($stage->requires as $requiredStageId) {
                $requiredStage = $plan->stage($requiredStageId);
                if ($requiredStage->kind !== ExecutionStageKind::AGENT) {
                    continue;
                }
                $predecessor = null;
                foreach (array_reverse($state->history) as $accepted) {
                    if ($accepted->result->stageId === $requiredStageId) {
                        $predecessor = $accepted->result;
                        break;
                    }
                }
                if (
                    $predecessor === null
                    || $predecessor->contextId === null
                    || hash_equals($predecessor->contextId, $result->contextId)
                ) {
                    return 'semantic review stage ' . $stage->id . ' cannot prove isolation from predecessor ' . $requiredStageId;
                }
            }

            // The reviews of one round do not require each other, so their independence is checked here (#1868).
            foreach ($stage->reviewRound ? $reviewStages : [] as $sibling) {
                if ($sibling->id === $stage->id || !$sibling->reviewRound) {
                    continue;
                }
                foreach (array_reverse($state->history) as $accepted) {
                    if ($accepted->result->stageId !== $sibling->id) {
                        continue;
                    }
                    if ($accepted->result->contextId !== null && hash_equals($accepted->result->contextId, $result->contextId)) {
                        return 'semantic review stage ' . $stage->id . ' shares its context with ' . $sibling->id . ' of the same review round';
                    }

                    break;
                }
            }

            $evidence = new ExecutionEvidenceStore($this->rootPath);
            foreach ($result->artifactReferences as $reference) {
                try {
                    $evidence->assertCurrent(
                        $reference,
                        ExecutionEvidenceKind::ARTIFACT,
                        $plan,
                        $result->stageId,
                        $result->attempt,
                        $result->candidateRevision,
                    );
                } catch (RuntimeException $exception) {
                    return 'semantic review stage ' . $stage->id
                        . ' has stale review evidence: ' . $exception->getMessage();
                }
            }
        }

        return null;
    }

    /**
     * @return array{
     *   detail: string|null,
     *   obligations: list<array{command: string, status: string, exit_code: int|null, executed_at: string|null, recorded_by: string|null, duration_ms: int|null}>,
     *   passed_messages: list<string>
     * }
     */
    private function validationSnapshot(TaskContract $contract, PostExecutionEvidenceBoundary $boundary): array
    {
        $missing = [];
        $obligations = [];
        $passedMessages = [];
        foreach ($contract->validation as $index => $command) {
            $latest = $boundary->validationEvidence[$index] ?? null;
            if ($latest?->status !== ValidationStatus::PASSED) {
                $note = $latest?->note === null ? '' : ': ' . $latest->note;
                $missing[] = $command . ' (' . ($latest === null ? 'no current evidence' : $latest->status->value) . $note . ')';
            } else {
                $passedMessages[] = sprintf(
                    '[OK] validation: %s (%sexit %d, Contract revision %d, implementation %s)',
                    $command,
                    WorkflowValidationRunner::isReused($latest->recordedBy) ? 'reused, not executed; ' : '',
                    $latest->exitCode,
                    $contract->revision,
                    $boundary->implementation->digest,
                );
            }
            $obligations[] = [
                'command' => $command,
                'status' => $latest === null ? 'missing' : $latest->status->value,
                'exit_code' => $latest?->exitCode,
                'executed_at' => $latest?->executedAt,
                'recorded_by' => $latest?->recordedBy,
                'duration_ms' => $latest?->durationMs,
            ];
        }

        return [
            'detail' => $missing === [] ? null : 'validation evidence missing or not passed for current implementation: ' . implode(', ', $missing),
            'obligations' => $obligations,
            'passed_messages' => $passedMessages,
        ];
    }

    /** @return array{detail: string|null, message: string|null} */
    private function checkRecallGate(string $taskId): array
    {
        try {
            $directory = (new ProjectLayout($this->rootPath))->recallTaskDirectory($taskId);
        } catch (RuntimeException $exception) {
            return ['detail' => 'invalid recall output path for task ' . $taskId . ': ' . $exception->getMessage(), 'message' => null];
        }
        $reader = new CompiledRecallOutputReader();
        $relative = RecallOutputRoot::relativeTo($this->rootPath, $reader->identityPath($directory));
        try {
            // This gate asks only whether compiled output exists. Metadata that
            // exists but cannot be parsed is still present, and is reported by
            // the outcome gate below rather than as an absence here.
            $found = $reader->read($directory) !== null;
        } catch (RuntimeException) {
            $found = true;
        }
        if ($found) {
            return ['detail' => null, 'message' => '[OK] recall: found ' . $relative];
        }

        return ['detail' => 'missing ' . $relative, 'message' => null];
    }

    /** @return array{detail: string|null, message: string|null} */
    private function checkReviewGate(string $taskId): array
    {
        $reader = new WorkflowReviewReportReader($this->rootPath);
        $report = $reader->detail($taskId);
        if (!$report->exists) {
            return ['detail' => 'missing blind-spot report ' . $report->path, 'message' => null];
        }
        if ($report->invalid) {
            return ['detail' => 'invalid blind-spot report ' . $report->path, 'message' => null];
        }
        if ($report->lifecycleStatus === 'stale') {
            return ['detail' => 'blind-spot report is stale for the current implementation', 'message' => null];
        }
        if ($report->lifecycleStatus === 'unacknowledged') {
            return ['detail' => 'blind-spot report has not been acknowledged by exact current report identity', 'message' => null];
        }
        if ($report->lifecycleStatus === 'fail') {
            return ['detail' => 'blind-spot report status is fail', 'message' => null];
        }
        if (!in_array($report->lifecycleStatus, ['ok', 'warn'], true)) {
            return ['detail' => 'blind-spot report has unsupported lifecycle status', 'message' => null];
        }

        return ['detail' => null, 'message' => '[OK] review: found ' . $report->path . ' with status ' . $report->lifecycleStatus];
    }

    /** @return array{detail: string|null, message: string|null} */
    private function checkLearningDecisionGate(?RunLearningDecision $decision): array
    {
        if ($decision === null) {
            return ['detail' => 'missing durable Run learning conclusion', 'message' => null];
        }

        return [
            'detail' => null,
            'message' => '[OK] learning decision: ' . $decision->decision->value . ' by ' . $decision->decidedBy,
        ];
    }

    /**
     * A persisted Learning decision signed by the reserved standing: actor was
     * never authorized; the owner refuses to record one, so it can only be a
     * legacy or hand-written artifact. A named actor records the decision again
     * (the owner archives the reserved one at the same evidence boundary).
     */
    private static function learningAuthorityFailure(?RunLearningDecision $decision): ?string
    {
        if ($decision === null || !str_starts_with($decision->decidedBy, 'standing:')) {
            return null;
        }

        return 'Persisted Learning decision uses an unverified reserved standing: actor.';
    }

    /**
     * A Learning decision is authority for the exact evidence it was taken on.
     *
     * The Run manifest projects the same currentness so a decision bound to a
     * previous implementation is never projected as a current one; keeping a
     * single implementation keeps close readiness and the projection from
     * drifting apart. The caller passes the decision it already read, so one
     * projection reads it once.
     */
    public static function learningBindingFailure(
        RunLearningDecision $decision,
        PostExecutionEvidenceBoundary $boundary,
    ): ?string {
        return self::bindingFailure($decision, $boundary);
    }

    private static function bindingFailure(?RunLearningDecision $decision, PostExecutionEvidenceBoundary $boundary): ?string
    {
        if ($decision === null) {
            return null;
        }
        if (str_starts_with($decision->decidedBy, 'standing:')) {
            // Reported as learning_authority (learningAuthorityFailure()), not
            // as a stale binding.
            return null;
        }
        if (
            $decision->contractRevision !== $boundary->implementation->contractRevision
            || $decision->implementationSnapshot !== $boundary->implementation->digest
            || $decision->validationEvidenceSha256 !== $boundary->validationEvidenceSha256()
            || $decision->reviewEvidenceSha256 !== $boundary->reviewEvidenceSha256()
        ) {
            return sprintf(
                'stale Learning decision: current Contract revision %d / implementation %s no longer matches the decision evidence boundary',
                $boundary->implementation->contractRevision,
                $boundary->implementation->digest,
            );
        }

        return null;
    }

    /** @return array{detail: string|null, message: string|null} */
    private function checkRecallOutcomeGate(TaskContract $contract, string $learningRoot): array
    {
        if (in_array('fast_path', $contract->tags, true)) {
            return ['detail' => null, 'message' => '[OK] recall outcomes: waived for fast-path micro-task'];
        }

        $taskId = $contract->taskId;
        try {
            $directory = (new ProjectLayout($this->rootPath))->recallTaskDirectory($taskId);
        } catch (RuntimeException $exception) {
            return ['detail' => 'invalid recall output path for task ' . $taskId . ': ' . $exception->getMessage(), 'message' => null];
        }
        try {
            $output = (new CompiledRecallOutputReader())->read($directory);
        } catch (RuntimeException) {
            return ['detail' => 'invalid recall metadata for task ' . $taskId, 'message' => null];
        }
        if ($output === null) {
            return ['detail' => 'missing recall metadata for task ' . $taskId, 'message' => null];
        }

        $selected = array_values(array_filter(
            $output->selectedGuidance(),
            static fn (string $id): bool => trim($id) !== '',
        ));
        if ($selected === []) {
            return ['detail' => null, 'message' => '[OK] recall outcomes: no selected guidance requires evaluation'];
        }

        // The owner treats only the empty string as absent. A whitespace-only
        // id would otherwise be compared against outcome records as if it
        // identified a compilation.
        $compilationId = $output->compilationId();
        if ($compilationId === null || trim($compilationId) === '') {
            return ['detail' => 'selected guidance without a compilation id', 'message' => null];
        }

        try {
            $selected = array_values(array_unique($selected));
            $selectedSet = array_fill_keys($selected, true);

            $judged = [];
            foreach ((new GuidanceOutcomeEventRepository())->load($learningRoot) as $outcome) {
                if (
                    $outcome->taskId === $taskId
                    && $outcome->compilationId === $compilationId
                    && isset($selectedSet[$outcome->guidanceId])
                ) {
                    $judged[$outcome->guidanceId] = true;
                }
            }

            $loggedSelections = [];
            foreach ((new RecallSelectionEventRepository())->load($learningRoot) as $event) {
                if (
                    $event->taskId === $taskId
                    && $event->compilationId === $compilationId
                    && $event->selected
                    && isset($selectedSet[$event->guidanceId])
                ) {
                    $loggedSelections[$event->guidanceId] = true;
                }
            }
        } catch (RuntimeException $exception) {
            return ['detail' => 'invalid Learning recall history: ' . $exception->getMessage(), 'message' => null];
        }

        $missingSelections = array_values(array_filter(
            $selected,
            static fn (string $id): bool => !isset($loggedSelections[$id]),
        ));
        if ($missingSelections !== []) {
            return ['detail' => 'recall selection event not logged for: ' . implode(', ', $missingSelections), 'message' => null];
        }

        return [
            'detail' => null,
            'message' => sprintf(
                '[OK] recall outcomes: %d of %d selected guidance item(s) judged; unjudged selections are neutral',
                count($judged),
                count($selected),
            ),
        ];
    }

    /** @return array{detail: string|null, message: string|null} */
    private function checkEditVerificationGate(string $taskId): array
    {
        $bundles = (new ProjectLayout($this->rootPath))->editBundles($taskId);
        if ($bundles === []) {
            return ['detail' => null, 'message' => '[OK] edit verification: no edit bundle for ' . $taskId];
        }

        $passedNames = [];
        foreach ($bundles as $bundle) {
            $bundleName = basename($bundle);
            $resultFile = $bundle . '/verification-result.json';
            if (!is_file($resultFile)) {
                return ['detail' => 'missing verification-result.json for edit bundle ' . $bundleName, 'message' => null];
            }
            try {
                $result = json_decode((string) file_get_contents($resultFile), true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return ['detail' => 'unreadable verification-result.json for edit bundle ' . $bundleName, 'message' => null];
            }
            if (!is_array($result) || !is_string($result['status'] ?? null)) {
                return ['detail' => 'verification-result.json without a status for edit bundle ' . $bundleName, 'message' => null];
            }
            if ($result['status'] !== 'passed') {
                $residue = is_array($result['residue'] ?? null) ? $result['residue'] : [];
                if (($residue['status'] ?? null) === 'open') {
                    // agent-edit proved the PHP edit, but Markdown/template text still mentions the old symbol.
                    return ['detail' => sprintf(
                        'edit verification status %s for edit bundle %s: %d non-historical Markdown/template mention(s) of the old symbol remain (see residue.references in verification-result.json); fix them and re-run `agent-loop edit refactor verify`, or accept them with --accept-residue=REASON',
                        $result['status'],
                        $bundleName,
                        is_int($residue['open'] ?? null) ? $residue['open'] : 0,
                    ), 'message' => null];
                }

                return ['detail' => 'edit verification status ' . $result['status'] . ' for edit bundle ' . $bundleName, 'message' => null];
            }
            $changed = $this->changedSinceEditVerification($bundle);
            if ($changed !== null) {
                return ['detail' => sprintf(
                    '%s changed after the edit verification of bundle %s; run `agent-loop edit verify --bundle=.agent-loop/edit/%s --run-commands` again',
                    $changed,
                    $bundleName,
                    $bundleName,
                ), 'message' => null];
            }
            $passedNames[] = $bundleName;
        }

        $label = count($passedNames) === 1 && $passedNames[0] === $taskId
            ? '.agent-loop/edit/' . $taskId
            : count($passedNames) . ' bundle(s) (' . implode(', ', $passedNames) . ')';

        return ['detail' => null, 'message' => '[OK] edit verification: passed for ' . $label];
    }

    /** `edit verify` keeps the map of the sources that it checked. `edit refactor verify` keeps none. */
    private function changedSinceEditVerification(string $bundle): ?string
    {
        $map = $bundle . '/' . MapRefresher::FILE_NAME;
        if (!is_file($map)) {
            return null;
        }

        try {
            return (new IndexReader())->read($map, false)->withRoot($this->rootPath)->staleEntries()[0]['path'] ?? null;
        } catch (RuntimeException) {
            return MapRefresher::FILE_NAME;
        }
    }

    /** @return array{detail: string|null, message: string|null} */
    private function checkVerifyGate(string $taskId): array
    {
        ob_start();
        try {
            $exit = (new AgentLoopVerifier($this->rootPath))->run(['--task-id=' . $taskId]);
        } finally {
            ob_end_clean();
        }
        if ($exit === 0) {
            return ['detail' => null, 'message' => '[OK] verify: final consistency check passed'];
        }

        return ['detail' => 'agent-loop verify failed', 'message' => null];
    }

    private function runContractBindingFailure(GovernedRun $run, TaskContract $contract): ?string
    {
        if ($run->taskId !== $contract->taskId || $run->contractRevision !== $contract->revision) {
            return 'Governed Run is not bound to the current Task Contract revision.';
        }
        $hash = hash_file('sha256', $contract->path);
        if ($hash === false || !hash_equals($run->contractSource['sha256'], 'sha256:' . $hash)) {
            return 'Governed Run Contract digest is stale.';
        }

        return null;
    }

    private static function oneLine(string $text): string
    {
        $line = trim((string) preg_replace('/(*BSR_ANYCRLF)\s*\R\s*/', ' | ', trim($text)));

        return mb_strlen($line) > 500 ? mb_substr($line, 0, 497) . '...' : $line;
    }
}
