<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use Throwable;
use voku\AgentLearning\RunLearningDecision;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionProjection;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\AttentionResolution;
use voku\AgentLoop\Execution\AttentionResolutionStore;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunManifest;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunManifestTransitionWriter;
use voku\AgentLoop\Run\RunRetirement;
use voku\AgentLoop\Run\RunRetirementStore;
use voku\AgentLoop\Run\RunVerificationReceipt;
use voku\AgentSession\Session;
use voku\AgentSession\SessionStore;

/**
 * Typed human-authority boundary shared by non-CLI adapters.
 *
 * This service projects currently recordable human decisions and records them
 * through the same owning stores used by the workflow CLI. It never runs
 * deterministic lifecycle work or invents a next action.
 */
final readonly class WorkflowHumanDecisionService
{
    public function __construct(private string $rootPath)
    {
    }

    public function availableActions(string $taskId): WorkflowHumanDecisionProjection
    {
        $task = new WorkflowTaskId($taskId);
        $contract = (new TaskContractStore($this->rootPath))->find($task->value);
        if ($contract === null) {
            return new WorkflowHumanDecisionProjection($task->value, [], null);
        }
        if ($contract->status === TaskContract::CANDIDATE) {
            return new WorkflowHumanDecisionProjection(
                $task->value,
                [WorkflowHumanDecisionProjection::APPROVE_CONTRACT, WorkflowHumanDecisionProjection::REJECT_CONTRACT],
                null,
            );
        }
        if ($contract->isRetirableRejection()) {
            // TaskContractStore::retireRejected() still decides.
            return new WorkflowHumanDecisionProjection($task->value, [WorkflowHumanDecisionProjection::RETIRE_REJECTED_CONTRACT], null);
        }
        if (!$contract->hasNonReservedApproval()) {
            return new WorkflowHumanDecisionProjection($task->value, [], null);
        }

        // While the board no longer wants the task (#1478), no review or Learning judgment is recordable:
        // the task-validity decision comes first, for every caller of this owner.
        $manifest = $this->manifestWithoutTaskValidityBlocker($task->value);
        if ($manifest === null) {
            return new WorkflowHumanDecisionProjection($task->value, [], null);
        }
        $reviewState = $manifest->references['review']['state'] ?? null;
        if ($reviewState === 'unacknowledged') {
            $review = (new WorkflowReviewReportReader($this->rootPath))->read($task->value);
            $sha256 = $review['sha256'];

            return new WorkflowHumanDecisionProjection(
                $task->value,
                is_string($sha256) ? [WorkflowHumanDecisionProjection::ACKNOWLEDGE_REVIEW] : [],
                is_string($sha256) ? $sha256 : null,
            );
        }
        if (
            in_array($reviewState, ['ok', 'warn'], true)
            && ($manifest->references['learning']['state'] ?? null) !== 'decided'
        ) {
            return new WorkflowHumanDecisionProjection(
                $task->value,
                [WorkflowHumanDecisionProjection::RECORD_LEARNING],
                null,
            );
        }

        return new WorkflowHumanDecisionProjection($task->value, [], null);
    }

    /**
     * Approve the exact candidate revision.
     *
     * Approving a revision that is already approved repeats a recorded decision:
     * the store returns that approval unchanged, and still refuses a stale
     * revision or HEAD and a different recorder. `workflow approve` is a thin
     * adapter over this method.
     */
    public function approveContract(string $taskId, string $approvedBy, int $expectedRevision, ?string $expectedHead = null, ?string $recordedBy = null): TaskContract
    {
        $task = new WorkflowTaskId($taskId);
        $contracts = new TaskContractStore($this->rootPath);
        $current = $contracts->find($task->value);
        if (
            $current?->status !== TaskContract::APPROVED
            && !$this->availableActions($task->value)->allows(WorkflowHumanDecisionProjection::APPROVE_CONTRACT)
        ) {
            throw new RuntimeException($current === null
                ? 'Contract approval is not a currently available human action.'
                : sprintf('Contract approval is not a currently available human action: revision %d is %s, not awaiting approval.', $current->revision, $current->status));
        }

        return $contracts->approve($task->value, $approvedBy, $expectedRevision, $expectedHead, $recordedBy);
    }

    public function rejectContract(string $taskId, string $rejectedBy, int $expectedRevision, string $reason, ?string $expectedHead = null, ?string $recordedBy = null): TaskContract
    {
        return $this->endCandidateRevision(TaskContract::REJECTION, $taskId, $rejectedBy, $expectedRevision, $reason, $expectedHead, $recordedBy);
    }

    /**
     * Record a human change request on the exact candidate revision.
     *
     * It is the same transition as a rejection (the revision is never approved
     * and a new revision is required) with `rejection_kind` = `change_request`,
     * so it is available exactly when {@see WorkflowHumanDecisionProjection::REJECT_CONTRACT} is.
     */
    public function requestContractChanges(string $taskId, string $requestedBy, int $expectedRevision, string $reason, ?string $expectedHead = null, ?string $recordedBy = null): TaskContract
    {
        return $this->endCandidateRevision(TaskContract::CHANGE_REQUEST, $taskId, $requestedBy, $expectedRevision, $reason, $expectedHead, $recordedBy);
    }

    private function endCandidateRevision(string $kind, string $taskId, string $actor, int $expectedRevision, string $reason, ?string $expectedHead, ?string $recordedBy): TaskContract
    {
        $task = new WorkflowTaskId($taskId);
        if (!$this->availableActions($task->value)->allows(WorkflowHumanDecisionProjection::REJECT_CONTRACT)) {
            throw new RuntimeException($kind === TaskContract::CHANGE_REQUEST
                ? 'A change request is not a currently available human action.'
                : 'Contract rejection is not a currently available human action.');
        }

        return (new TaskContractStore($this->rootPath))->reject($task->value, $actor, $expectedRevision, $reason, $expectedHead, $kind, $recordedBy);
    }

    /**
     * Retire the current, rejected Contract revision: the task ends here and cannot be
     * re-planned (GH-1241). TaskContractStore::retireRejected() decides under its mutation
     * lock and writes nothing on a refusal; an open Run for an older revision is retired with
     * it. The Run manifest is projected again afterwards, as `workflow retire --revision`,
     * a thin adapter over this method, always did.
     *
     * @return array{contract: TaskContract, run_retirement: ?RunRetirement}
     */
    public function retireRejectedContract(
        string $taskId,
        int $expectedRevision,
        string $status,
        string $reason,
        string $retiredBy,
        ?string $recordedBy = null,
    ): array {
        $task = new WorkflowTaskId($taskId);
        $result = (new TaskContractStore($this->rootPath))->retireRejected($task->value, $expectedRevision, $status, $reason, $retiredBy, $recordedBy);
        try {
            (new RunManifestTransitionWriter($this->rootPath))->writeRecoveryProjection($task->value);
        } catch (Throwable $exception) {
            throw new RuntimeException('Retirement recorded, but manifest refresh failed: ' . $exception->getMessage(), 0, $exception);
        }

        return $result;
    }

    /**
     * Give the task's governed Run up on the record instead of faking a successful close: the Run
     * retirement only, never the Contract, the code or the board. `workflow retire` without --revision
     * is a thin adapter over this method, and the task-validity card offers it (#1478).
     */
    public function retireRun(string $taskId, string $status, string $reason, string $retiredBy): RunRetirement
    {
        $task = new WorkflowTaskId($taskId);
        $run = (new GovernedRunStore($this->rootPath))->find($task->value)
            ?? throw new RuntimeException('Only a governed Run can be retired; ' . $task->value . ' has none. A rejected Contract revision is retired with --revision <rejected-revision>.');
        $retirement = (new RunRetirementStore($this->rootPath))->record($run, $status, $reason, $retiredBy);
        try {
            (new RunManifestTransitionWriter($this->rootPath))->writeRecoveryProjection($task->value);
        } catch (Throwable $exception) {
            throw new RuntimeException('Retirement recorded, but manifest refresh failed: ' . $exception->getMessage(), 0, $exception);
        }

        return $retirement;
    }

    public function pendingAttention(string $taskId): ?WorkflowAttentionProjection
    {
        $task = new WorkflowTaskId($taskId);
        $execution = (new ExecutionGateway($this->rootPath))->projection($task->value);
        if ($execution->attention === null) {
            return null;
        }
        $contract = (new TaskContractStore($this->rootPath))->load($task->value);
        // A Run continued under a carried revision keeps its execution bound to the plan's (anchor) revision.
        $run = (new GovernedRunStore($this->rootPath))->find($task->value);
        $anchorRevision = $run !== null && $run->contractRevision === $contract->revision
            ? $run->executionAnchorRevision()
            : $contract->revision;
        if ($anchorRevision !== $execution->contractRevision) {
            throw new RuntimeException('Attention Contract revision is no longer current.');
        }

        return new WorkflowAttentionProjection(
            $execution->attention,
            $execution->contractRevision,
            $contract->scope,
            $execution->executionPlanDigest,
            $execution->currentAttempt,
            $execution->candidateRevision,
            GitWorkTree::headCommit($this->rootPath),
        );
    }

    /** @return list<AttentionResolution> */
    public function attentionResolutions(string $taskId): array
    {
        $task = new WorkflowTaskId($taskId);

        return (new AttentionResolutionStore($this->rootPath))->listForTask($task->value);
    }

    public function resolveAttention(string $taskId, string $attentionId, string $actor, ?string $response = null, ?WorkflowAttentionProjection $reviewed = null): ExecutionProjection
    {
        $task = new WorkflowTaskId($taskId);
        if (trim($actor) === '' || trim($attentionId) === '') {
            throw new RuntimeException('Attention resolution requires an attention ID and human actor.');
        }
        if (str_starts_with(trim($actor), 'standing:')) {
            throw new RuntimeException('The standing: actor prefix is reserved and cannot resolve human Attention.');
        }

        // Validate the current approved Run through the public execution boundary
        // before recording the human action under the execution state lock.
        $execution = (new ExecutionGateway($this->rootPath))->projection($task->value);
        $revision = $reviewed !== null ? $reviewed->contractRevision : $execution->contractRevision;

        return (new TaskContractStore($this->rootPath))->withApprovedRevision(
            $task->value,
            $revision,
            function () use ($task, $attentionId, $actor, $response, $reviewed): ExecutionProjection {
                (new ExecutionGateway($this->rootPath))->projection($task->value);
                // A continued Run keeps its execution (anchor) revision while the carried Contract revision adds
                // scope, so the revision alone no longer pins what the human reviewed: compare the scope too.
                if ($reviewed !== null && !self::sameScope($reviewed->scope, (new TaskContractStore($this->rootPath))->load($task->value)->scope)) {
                    throw new RuntimeException('ATTENTION_RESOLUTION_STALE: the reviewed Attention scope is no longer the current Contract scope.');
                }
                $plan = (new ExecutionPlanStore($this->rootPath))->load($task->value);

                return (new ExecutionStateStore($this->rootPath))->resolveAttention($plan, $attentionId, $actor, $response, $reviewed);
            },
        );
    }

    /**
     * Acknowledge the exact current blind-spot report. `finish --reviewed-report-sha256` and the fast-path
     * auto-review record through this method.
     *
     * Acknowledging a report that is already acknowledged repeats a recorded decision: the store returns that
     * acknowledgement unchanged for the same actor and recorder and refuses another one. Nothing is recorded
     * while a task-validity condition holds.
     */
    public function acknowledgeReview(
        string $taskId,
        string $reportSha256,
        string $acknowledgedBy,
        ?string $recordedBy = null,
    ): ReviewAcknowledgement {
        $task = new WorkflowTaskId($taskId);
        if (preg_match('/^sha256:[a-f0-9]{64}$/', $reportSha256) !== 1) {
            throw new RuntimeException('Review acknowledgement requires a sha256:<64 lowercase hex> report identity.');
        }

        $available = $this->availableActions($task->value);
        if (
            (
                !$available->allows(WorkflowHumanDecisionProjection::ACKNOWLEDGE_REVIEW)
                || $available->reviewReportSha256 === null
                || !hash_equals($available->reviewReportSha256, $reportSha256)
            )
            && !$this->repeatsRecordedJudgment($task->value, false)
        ) {
            throw new RuntimeException('Review acknowledgement is not available for that exact current report.');
        }

        [$contract, $run, $session] = $this->currentRunContext($task->value);
        $boundary = PostExecutionEvidenceBoundary::inspect($this->rootPath, $contract, $session);
        $currentSha256 = $boundary->reviewEvidenceSha256();
        $review = (new WorkflowReviewReportReader($this->rootPath))->read($task->value);

        if (
            $currentSha256 === null
            || $review['invalid']
            || !in_array($review['report_status'], ['ok', 'warn'], true)
        ) {
            throw new RuntimeException('Review acknowledgement requires a current non-failing blind-spot report.');
        }
        if (!hash_equals($currentSha256, $reportSha256)) {
            throw new RuntimeException('Provided review report identity does not match the exact current blind-spot report.');
        }

        return (new ReviewAcknowledgementStore($this->rootPath))->record(
            $run,
            $contract,
            $boundary->implementation,
            $currentSha256,
            $acknowledgedBy,
            $recordedBy,
        );
    }

    /**
     * Record the Run's Learning disposition. `finish --learning`, `finish --finding` and the fast-path auto-close
     * record through this method.
     *
     * Recording a decision that is already recorded repeats it: the Learning store returns the identical decision
     * unchanged and refuses a different one. Nothing is recorded while a task-validity condition holds.
     *
     * @param ?string $reason optional context, as `finish --learning-reason` is
     * @param list<FinishFindingInput> $findingInputs
     * @param list<string> $findingIds existing Finding ids, as `finish --finding` records them
     */
    public function recordLearning(
        string $taskId,
        string $decision,
        string $decidedBy,
        ?string $reason,
        array $findingInputs = [],
        ?string $followUpRef = null,
        array $findingIds = [],
    ): RunLearningDecision {
        $task = new WorkflowTaskId($taskId);
        if (
            !$this->availableActions($task->value)->allows(WorkflowHumanDecisionProjection::RECORD_LEARNING)
            && !$this->repeatsRecordedJudgment($task->value, true)
        ) {
            throw new RuntimeException('Learning disposition is not a currently available human action.');
        }

        [$contract, $run, $session] = $this->currentRunContext($task->value);

        return (new WorkflowLearningRecorder($this->rootPath))->record(
            $run,
            $contract,
            $session,
            $decision,
            $decidedBy,
            $reason,
            $findingInputs,
            $followUpRef,
            $findingIds,
        );
    }

    /**
     * Record a named human's accepted risk and close the governed Run, as
     * `workflow close --status done --accept-risk <reason> --accept-risk-by <actor>` does.
     *
     * Both run {@see WorkflowCloseCommand::close()}, so the same gates apply: a non-waivable failure
     * (such as a stale Contract binding) or an implementation changed since its evidence is refused,
     * and nothing is written. For a Run that is already closed this returns its existing receipt
     * without recording a risk, as the CLI answers `already_closed` with exit 0; the receipt's
     * verdict says whether a risk was accepted when it closed.
     */
    public function acceptRiskAndClose(string $taskId, string $reason, string $acceptedBy): RunVerificationReceipt
    {
        return $this->acceptRiskAndCloseWithBoard($taskId, $reason, $acceptedBy)->receipt;
    }

    /**
     * {@see acceptRiskAndClose()}, also returning what the board did on that close.
     *
     * A board warning never changes the closed Run; the caller shows it, and its repair action, as
     * `workflow close` prints them.
     */
    public function acceptRiskAndCloseWithBoard(string $taskId, string $reason, string $acceptedBy): WorkflowRiskAcceptanceResult
    {
        $task = new WorkflowTaskId($taskId);
        $reason = trim($reason);
        $acceptedBy = trim($acceptedBy);
        if ($reason === '' || $acceptedBy === '') {
            throw new RuntimeException('Risk acceptance requires a non-empty reason and a named actor.');
        }

        $result = (new WorkflowCloseCommand($this->rootPath))->close($task->value, $reason, $acceptedBy);

        return match ($result['outcome']) {
            'already_closed', 'closed' => new WorkflowRiskAcceptanceResult($result['receipt'], $result['board']),
            'non_waivable' => throw new RuntimeException($result['message']),
            'implementation_changed' => throw new RuntimeException('implementation changed after post-execution evidence was evaluated; session was not closed.'),
            default => throw new RuntimeException('Close refused risk acceptance: ' . $result['outcome'] . '.'),
        };
    }

    /** The projected manifest of the task, or null while it carries a task-validity blocker (#1478). */
    private function manifestWithoutTaskValidityBlocker(string $taskId): ?RunManifest
    {
        $manifest = (new RunManifestProjector($this->rootPath))->project($taskId);

        return TaskValidity::blocks($manifest->disagreements) ? null : $manifest;
    }

    /**
     * Whether the judgment is no longer pending because it is already recorded for the current evidence: the
     * review is acknowledged and, for Learning, the decision is current. The owning store then answers a repeat.
     */
    private function repeatsRecordedJudgment(string $taskId, bool $learning): bool
    {
        if ((new TaskContractStore($this->rootPath))->find($taskId)?->hasNonReservedApproval() !== true) {
            return false;
        }
        $manifest = $this->manifestWithoutTaskValidityBlocker($taskId);
        if ($manifest === null || !in_array($manifest->references['review']['state'] ?? null, ['ok', 'warn'], true)) {
            return false;
        }

        return !$learning || ($manifest->references['learning']['state'] ?? null) === 'decided';
    }

    /** @return array{0: TaskContract, 1: GovernedRun, 2: Session} */
    private function currentRunContext(string $taskId): array
    {
        $contract = (new TaskContractStore($this->rootPath))->load($taskId);
        $run = (new GovernedRunStore($this->rootPath))->find($taskId)
            ?? throw new RuntimeException('Human decision requires a governed Run.');
        $session = $this->sessionForRun($run)
            ?? throw new RuntimeException('Human decision requires the active Session bound to the governed Run.');

        if (!$contract->hasNonReservedApproval() || $contract->revision !== $run->contractRevision) {
            throw new RuntimeException('Human decision requires the governed Run to match the current approved Contract.');
        }

        return [$contract, $run, $session];
    }

    private function sessionForRun(GovernedRun $run): ?Session
    {
        $root = (new ProjectLayout($this->rootPath))->sessionsRoot();
        if (!is_dir($root)) {
            return null;
        }

        $store = new SessionStore();
        if (!$store->exists($root, $run->sessionId)) {
            return null;
        }

        $session = $store->load($root, $run->sessionId);
        if ($session->taskId !== $run->taskId) {
            throw new RuntimeException('Governed Run Session belongs to another task.');
        }

        return $session;
    }

    /**
     * @param list<string> $reviewed
     * @param list<string> $current
     */
    private static function sameScope(array $reviewed, array $current): bool
    {
        sort($reviewed);
        sort($current);

        return $reviewed === $current;
    }
}
