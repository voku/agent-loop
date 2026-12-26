<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use Throwable;
use voku\AgentKanban\Domain\ArchiveDisposition;
use voku\AgentLoop\AgentGuidance\HostSessionBinding;
use voku\AgentLoop\AgentGuidance\InteractionPreferenceStore;
use voku\AgentLearning\RunLearningDecision;
use voku\AgentLearning\RunLearningDecisionStore;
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

    /**
     * @param BoardRootSnapshot|null $board the board root a read-only projection resolved once for all its tasks
     *        (voku/agent-ui#256); without one, the task-validity check resolves the board root itself
     */
    public function availableActions(string $taskId, ?BoardRootSnapshot $board = null): WorkflowHumanDecisionProjection
    {
        $task = new WorkflowTaskId($taskId);
        $contract = (new TaskContractStore($this->rootPath))->find($task->value);
        if ($contract === null) {
            return new WorkflowHumanDecisionProjection($task->value, [], null);
        }
        if ($contract->status === TaskContract::CANDIDATE) {
            // #1482: while task validity blocks, the candidate is a throwaway step of giving the task up (#1478).
            // Approving it would revive the work the board dropped; only plain rejection, the printed give-up
            // step, stays legal. Whether an action is legal now is checked here, apart from who may act.
            if ($this->taskValidityRefusal($task->value, $board) !== null) {
                return new WorkflowHumanDecisionProjection($task->value, [WorkflowHumanDecisionProjection::REJECT_CONTRACT], null);
            }
            // The developer interview round (contract.interview): approval waits for its answers, while
            // answering, a change request and rejection stay open.
            $gate = new ContractInterviewGate($this->rootPath);
            $interview = $gate->evaluate($contract);
            $actions = $gate->refusal($contract, $interview) === null
                ? [WorkflowHumanDecisionProjection::APPROVE_CONTRACT, WorkflowHumanDecisionProjection::REJECT_CONTRACT]
                : [WorkflowHumanDecisionProjection::REJECT_CONTRACT];
            // A developer may also withdraw (waive) a question they asked the agent.
            if ($interview['open_question_ids'] !== [] || $interview['open_developer_question_ids'] !== []) {
                $actions[] = WorkflowHumanDecisionProjection::ANSWER_INTERVIEW;
            }

            return new WorkflowHumanDecisionProjection($task->value, $actions, null);
        }
        if ($contract->isRetirableRejection()) {
            // TaskContractStore::retireRejected() still decides.
            return new WorkflowHumanDecisionProjection($task->value, [WorkflowHumanDecisionProjection::RETIRE_REJECTED_CONTRACT], null);
        }
        if (!$contract->hasNonReservedApproval()) {
            return new WorkflowHumanDecisionProjection($task->value, [], null);
        }
        // Review and Learning judge the current revision's own Run, which acknowledgeReview() and recordLearning()
        // require (currentRunContext()). A Run of an earlier revision, closed or not, takes neither: enter prepares
        // the Run for this revision first (#1482).
        if ((new GovernedRunStore($this->rootPath))->find($task->value)?->contractRevision !== $contract->revision) {
            return new WorkflowHumanDecisionProjection($task->value, [], null);
        }

        // While the board no longer wants the task (#1478), no review or Learning judgment is recordable:
        // the task-validity decision comes first, for every caller of this owner.
        $manifest = $this->manifestWithoutTaskValidityBlocker($task->value);
        if ($manifest === null) {
            return new WorkflowHumanDecisionProjection($task->value, [], null);
        }
        // The same while a human decides about the changed project config: neither judgment would let the Run close.
        if (ContractApprovalPolicy::waitsForConfigDecision($manifest->references)) {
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
            && !$this->learningRecordedForEvidence($task->value, $manifest)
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
     * adapter over this method. `$delegated` records the acting agent's approval
     * under the committed delegated policy, which the store checks under its lock. `$contractSha256` binds the
     * approval to the content that was shown (TaskContract::contentSha256()); without it the approval binds the
     * revision number only and its record says so.
     */
    public function approveContract(string $taskId, string $approvedBy, int $expectedRevision, ?string $expectedHead = null, ?string $recordedBy = null, ?string $explanation = null, bool $delegated = false, ?string $contractSha256 = null): TaskContract
    {
        $task = new WorkflowTaskId($taskId);
        $contracts = new TaskContractStore($this->rootPath);
        $current = $contracts->find($task->value);
        if (
            $current?->status !== TaskContract::APPROVED
            && !$this->availableActions($task->value)->allows(WorkflowHumanDecisionProjection::APPROVE_CONTRACT)
        ) {
            throw new RuntimeException(match ($current?->status) {
                null => 'Contract approval is not a currently available human action.',
                TaskContract::CANDIDATE => 'Contract approval is not a currently available human action: '
                    . ($this->taskValidityRefusal($task->value) === null
                        ? ((new ContractInterviewGate($this->rootPath))->refusal($current) ?? 'the candidate cannot be approved now.')
                        : $this->taskValidityRefusalReason($task->value, $current->revision, 'reject it as printed, or restore or recreate the card and plan again.')),
                default => sprintf('Contract approval is not a currently available human action: revision %d is %s, not awaiting approval.', $current->revision, $current->status),
            });
        }

        return $contracts->approve($task->value, $approvedBy, $expectedRevision, $expectedHead, $recordedBy, $explanation, $delegated, $contractSha256);
    }

    /**
     * Approve the exact candidate revision, then continue host session `$hostSession` autonomously (#1851): the
     * approval of approveContract() plus the session's existing interaction preference, which is behavioral only and
     * grants no authority. A preference that cannot be stored refuses the call before anything is approved; should
     * the save fail after the approval, the approval stands and the exception says so.
     * `workflow approve --continue-autonomously` is a thin adapter over this method.
     *
     * @return array{contract: TaskContract, interaction: array{host_session: string, mode: 'autonomous'}}
     */
    public function approveContractAndContinue(string $taskId, string $approvedBy, int $expectedRevision, string $hostSession, ?string $expectedHead = null, ?string $recordedBy = null, ?string $explanation = null, bool $delegated = false, ?string $contractSha256 = null): array
    {
        if (!HostSessionBinding::isValidSessionId($hostSession)) {
            throw new RuntimeException('Host session identity must match [A-Za-z0-9._-]+ and be at most 128 bytes. Nothing was approved.');
        }
        $preferences = new InteractionPreferenceStore(
            HostSessionBinding::preferenceDirectory()
                ?? throw new RuntimeException('Continuing autonomously needs a preference directory: set ' . HostSessionBinding::DIRECTORY_VARIABLE . ' (or HOME). Nothing was approved.'),
        );
        $contract = $this->approveContract($taskId, $approvedBy, $expectedRevision, $expectedHead, $recordedBy, $explanation, $delegated, $contractSha256);
        try {
            $preferences->update($hostSession, 'autonomous', null);
        } catch (Throwable $exception) {
            throw new RuntimeException(sprintf(
                'Contract revision %d of %s is approved, but the autonomous mode of host session %s was not saved: %s. Save it with agent-loop workflow interaction %s autonomous.',
                $contract->revision,
                $contract->taskId,
                $hostSession,
                $exception->getMessage(),
                $hostSession,
            ), 0, $exception);
        }

        return ['contract' => $contract, 'interaction' => ['host_session' => $hostSession, 'mode' => 'autonomous']];
    }

    /**
     * Record a named human's answer to an open question of the candidate's developer interview round. The answer
     * is bound to the Contract; it approves nothing. `workflow interview --answer` is a thin adapter over this method.
     */
    public function answerInterviewQuestion(string $taskId, string $questionId, string $answer, string $answeredBy, ?string $recordedBy = null): ContractInterview
    {
        $task = new WorkflowTaskId($taskId);
        $this->assertInterviewDecisionAvailable($task->value);

        return (new ContractInterviewStore($this->rootPath))->answer($task->value, $questionId, $answer, $answeredBy, $recordedBy);
    }

    /**
     * Record a named human's waiver, with its reason, of one open interview question, or of every open question
     * (`all`); with no question asked, `all` waives the round. `workflow interview --waive` is a thin adapter.
     */
    public function waiveInterviewQuestion(string $taskId, string $questionId, string $reason, string $waivedBy, ?string $recordedBy = null): ContractInterview
    {
        $task = new WorkflowTaskId($taskId);
        $contract = (new TaskContractStore($this->rootPath))->find($task->value);
        $roundWaiver = $questionId === ContractInterviewStore::WAIVE_ALL
            && $contract?->status === TaskContract::CANDIDATE
            && $this->taskValidityRefusal($task->value) === null;
        if (!$roundWaiver) {
            $this->assertInterviewDecisionAvailable($task->value);
        }

        return (new ContractInterviewStore($this->rootPath))->waive($task->value, $questionId, $reason, $waivedBy, $recordedBy);
    }

    /**
     * Record a question a named developer asks the agent on the candidate's interview round. Approval waits for the
     * agent's evidence-backed response, or for the developer to withdraw the question with a waiver.
     * `workflow interview --ask-agent` is a thin adapter over this method.
     */
    public function askAgentInterviewQuestion(string $taskId, string $question, string $askedBy, ?string $why = null): ContractInterview
    {
        $task = new WorkflowTaskId($taskId);
        $refusal = $this->taskValidityRefusal($task->value);
        if ($refusal !== null) {
            throw new RuntimeException(sprintf('Asking the agent about %s is not a currently available human action: %s', $task->value, $refusal));
        }

        return (new ContractInterviewStore($this->rootPath))->askAgent($task->value, $question, $why, $askedBy);
    }

    private function assertInterviewDecisionAvailable(string $taskId): void
    {
        if (!$this->availableActions($taskId)->allows(WorkflowHumanDecisionProjection::ANSWER_INTERVIEW)) {
            throw new RuntimeException(sprintf(
                'Answering the developer interview of %s is not a currently available human action: it needs a candidate Contract with an open interview question%s.',
                $taskId,
                $this->taskValidityRefusal($taskId) === null ? '' : ' while the board still wants the task',
            ));
        }
    }

    public function rejectContract(string $taskId, string $rejectedBy, int $expectedRevision, string $reason, ?string $expectedHead = null, ?string $recordedBy = null, ?string $explanation = null): TaskContract
    {
        return $this->endCandidateRevision(TaskContract::REJECTION, $taskId, $rejectedBy, $expectedRevision, $reason, $expectedHead, $recordedBy, $explanation);
    }

    /**
     * Record a human change request on the exact candidate revision.
     *
     * It is the same transition as a rejection (the revision is never approved
     * and a new revision is required) with `rejection_kind` = `change_request`,
     * so it needs {@see WorkflowHumanDecisionProjection::REJECT_CONTRACT}. It asks for a revised candidate
     * to approve, so it also needs {@see WorkflowHumanDecisionProjection::APPROVE_CONTRACT}: while task
     * validity blocks (#1482) only plain rejection, the printed give-up step, is legal.
     */
    public function requestContractChanges(string $taskId, string $requestedBy, int $expectedRevision, string $reason, ?string $expectedHead = null, ?string $recordedBy = null, ?string $explanation = null): TaskContract
    {
        return $this->endCandidateRevision(TaskContract::CHANGE_REQUEST, $taskId, $requestedBy, $expectedRevision, $reason, $expectedHead, $recordedBy, $explanation);
    }

    private function endCandidateRevision(string $kind, string $taskId, string $actor, int $expectedRevision, string $reason, ?string $expectedHead, ?string $recordedBy, ?string $explanation = null): TaskContract
    {
        $task = new WorkflowTaskId($taskId);
        $available = $this->availableActions($task->value);
        if (!$available->allows(WorkflowHumanDecisionProjection::REJECT_CONTRACT)) {
            throw new RuntimeException($kind === TaskContract::CHANGE_REQUEST
                ? 'A change request is not a currently available human action.'
                : 'Contract rejection is not a currently available human action.');
        }
        // A change request asks for a revised candidate; only task validity (#1482) makes that pointless. The
        // interview round does not: a developer may request changes before answering every question.
        if ($kind === TaskContract::CHANGE_REQUEST && $this->taskValidityRefusal($task->value) !== null) {
            // The printed command names the candidate as it is now, not the revision the caller may have read earlier.
            $revision = (new TaskContractStore($this->rootPath))->load($task->value)->revision;
            throw new RuntimeException('A change request is not a currently available human action: ' . $this->taskValidityRefusalReason(
                $task->value,
                $revision,
                sprintf('reject the candidate as printed (agent-loop workflow reject %s --revision %d ...) to give the task up, or restore or recreate the card.', $task->value, $revision),
                'no revised candidate can be approved',
            ));
        }

        return (new TaskContractStore($this->rootPath))->reject($task->value, $actor, $expectedRevision, $reason, $expectedHead, $kind, $recordedBy, $explanation);
    }

    /**
     * Retire the current, rejected Contract revision: the task ends here and cannot be
     * re-planned (GH-1241). TaskContractStore::retireRejected() decides under its mutation
     * lock and writes nothing on a refusal; an open Run for an older revision is retired with
     * it. The Run manifest is projected again afterwards, as `workflow retire --revision`,
     * a thin adapter over this method, always did.
     *
     * A candidate revision is abandoned in the same command (#1851): it is rejected with the same reason first,
     * through the ordinary rejection, then retired. Should the retirement then be refused, the rejection stays,
     * which is the state the two separate commands would have left.
     *
     * @return array{contract: TaskContract, run_retirement: ?RunRetirement, rejected: bool}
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
        $rejected = false;
        if ((new TaskContractStore($this->rootPath))->load($task->value)->status === TaskContract::CANDIDATE) {
            if ($status !== 'abandoned') {
                // Checked before the rejection, so a refused retirement records nothing.
                throw new RuntimeException('A Contract revision can only be retired as abandoned; superseded applies to a Run overtaken by later work.');
            }
            $this->rejectContract($task->value, $retiredBy, $expectedRevision, $reason, null, $recordedBy);
            $rejected = true;
        }
        $result = (new TaskContractStore($this->rootPath))->retireRejected($task->value, $expectedRevision, $status, $reason, $retiredBy, $recordedBy);
        try {
            (new RunManifestTransitionWriter($this->rootPath))->writeRecoveryProjection($task->value);
        } catch (Throwable $exception) {
            throw new RuntimeException('Retirement recorded, but manifest refresh failed: ' . $exception->getMessage(), 0, $exception);
        }

        return $result + ['rejected' => $rejected];
    }

    /**
     * Give the task's governed Run up on the record instead of faking a successful close: the Run
     * retirement only, never the Contract, the code or the board. `workflow retire` without --revision
     * is a thin adapter over this method, and the task-validity card offers it (#1478).
     *
     * $expectedRunId binds the retirement to the Run a human was shown (#1483): when it is given and the task's
     * current Run is another one, nothing is written and RUN_RETIREMENT_STALE names both Runs. Without it the
     * current Run is retired, which is the manual form.
     */
    public function retireRun(string $taskId, string $status, string $reason, string $retiredBy, ?string $expectedRunId = null): RunRetirement
    {
        $task = new WorkflowTaskId($taskId);
        $run = (new GovernedRunStore($this->rootPath))->find($task->value)
            ?? throw new RuntimeException('Only a governed Run can be retired; ' . $task->value . ' has none. A candidate or rejected Contract revision is retired with --revision <revision>.');
        if ($expectedRunId !== null && $expectedRunId !== $run->runId) {
            throw new RuntimeException(sprintf(
                'RUN_RETIREMENT_STALE: the command names Run %s, but the current Run of %s is %s; nothing was retired. Review the current Run and decide again.',
                $expectedRunId,
                $task->value,
                $run->runId,
            ));
        }
        if ($status === RunRetirementStore::BOARD_COMPLETED) {
            $this->assertCardArchivedAsCompleted($task->value);
            // The automatic settlement and a human's manual `workflow retire` record the same statement (#1406).
            // A missing reason stays missing, so the store still refuses it.
            $reason = trim($reason) === '' ? $reason : rtrim($reason) . ' ' . BoardArchiveSettlement::UNVERIFIED;
        }
        $retirement = (new RunRetirementStore($this->rootPath))->record($run, $status, $reason, $retiredBy);
        try {
            (new RunManifestTransitionWriter($this->rootPath))->writeRecoveryProjection($task->value);
        } catch (Throwable $exception) {
            throw new RuntimeException('Retirement recorded, but manifest refresh failed: ' . $exception->getMessage(), 0, $exception);
        }

        return $retirement;
    }

    /**
     * `board_completed` says the board closed the work (#1406), so it is refused unless the task's card is archived
     * as completed; the human who confirms it is named by the retirement itself.
     */
    private function assertCardArchivedAsCompleted(string $taskId): void
    {
        $archive = BoardArchiveSettlement::archive($this->rootPath, $taskId);
        if (($archive['disposition'] ?? null) !== ArchiveDisposition::COMPLETED) {
            throw new RuntimeException(sprintf(
                'A Run is retired as %s only when its board card is archived as completed; the card of %s is not. Nothing was retired.',
                RunRetirementStore::BOARD_COMPLETED,
                $taskId,
            ));
        }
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

    /**
     * `$route` is null to resume the stopped stage, or `repair` to authorize exactly one source-repair transition from
     * a stopped verify (#1528); the owner refuses a route the pending Attention does not allow before recording it, and
     * a repair whose workspace (`$candidateWorkspace`, default the owner checkout) no longer holds that candidate.
     */
    public function resolveAttention(string $taskId, string $attentionId, string $actor, ?string $response = null, ?WorkflowAttentionProjection $reviewed = null, ?string $route = null, ?string $candidateWorkspace = null): ExecutionProjection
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
            function () use ($task, $attentionId, $actor, $response, $reviewed, $route, $candidateWorkspace): ExecutionProjection {
                (new ExecutionGateway($this->rootPath))->projection($task->value);
                // A continued Run keeps its execution (anchor) revision while the carried Contract revision adds
                // scope, so the revision alone no longer pins what the human reviewed: compare the scope too.
                if ($reviewed !== null && !self::sameScope($reviewed->scope, (new TaskContractStore($this->rootPath))->load($task->value)->scope)) {
                    throw new RuntimeException('ATTENTION_RESOLUTION_STALE: the reviewed Attention scope is no longer the current Contract scope.');
                }
                $plan = (new ExecutionPlanStore($this->rootPath))->load($task->value);
                $pending = (new ExecutionStateStore($this->rootPath))->find($task->value)?->attention;
                if ($route !== null && $pending !== null && ExecutionStateStore::verifyRepairStage($plan, $pending) !== null) {
                    // The owner store refuses every other route before recording; a legal one also needs the workspace
                    // to hold the exact candidate whose verify stopped.
                    (new ExecutionGateway($this->rootPath))->assertRepairCandidateHolds($task->value, $candidateWorkspace);
                }

                return (new ExecutionStateStore($this->rootPath))->resolveAttention($plan, $attentionId, $actor, $response, $reviewed, $route);
            },
        );
    }

    /**
     * Acknowledge the exact current blind-spot report. `finish --reviewed-report-sha256` and the fast-path
     * auto-review record through this method.
     *
     * Only a pending acknowledgement is recorded: once the report is acknowledged, or while a task-validity
     * condition holds, the call is refused before anything is written. `finish` answers its own reruns.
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
            !$available->allows(WorkflowHumanDecisionProjection::ACKNOWLEDGE_REVIEW)
            || $available->reviewReportSha256 === null
            || !hash_equals($available->reviewReportSha256, $reportSha256)
        ) {
            throw $this->unavailable($task->value, 'Review acknowledgement is not available for that exact current report.');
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
     * Only a pending decision is recorded: once one is recorded for the current evidence, or while a task-validity
     * condition holds, the call is refused before anything is written, inline Finding inputs included. `finish`
     * answers its own reruns. A stale decision, or a legacy one recorded without its evidence binding, is pending
     * again, and the store archives it when the new decision replaces it.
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
        if (!$this->availableActions($task->value)->allows(WorkflowHumanDecisionProjection::RECORD_LEARNING)) {
            throw $this->unavailable($task->value, 'Learning disposition is not a currently available human action.');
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
     *
     * This returns only the receipt and drops what the board did on that close, such as a refused
     * archive and its repair (#1688). A host that records the decision card's `accept_risk` choice
     * presents the close to a human, so it uses {@see acceptRiskAndCloseWithBoard()}.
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

    /**
     * Whether the Run's Learning decision is recorded for an evidence boundary. A legacy decision recorded without
     * its binding (contract revision and implementation snapshot both null, before GH-1252) is projected as decided,
     * yet close readiness refuses it as stale and names `finish --learning`. On an open Run it counts as not yet
     * recorded, so the store archives it and replaces it with a decision bound to the current evidence. A Run with
     * its own verification receipt (closed) or retirement keeps the decision it concluded with, whatever its
     * projected state.
     */
    private function learningRecordedForEvidence(string $taskId, RunManifest $manifest): bool
    {
        if (($manifest->references['learning']['state'] ?? null) !== 'decided') {
            return false;
        }
        $run = (new GovernedRunStore($this->rootPath))->find($taskId);
        $recorded = $run === null
            ? null
            : (new RunLearningDecisionStore(WorkflowLearningRoot::forRun($this->rootPath, $run)))->find($run->runId);

        return $run === null
            || $recorded === null
            || $recorded->contractRevision !== null
            || $recorded->implementationSnapshot !== null
            || TaskValidity::runEnded($this->rootPath, $run);
    }

    /**
     * Why the candidate of `$taskId` takes no approval and no change request (#1478, #1482), or null. Only a linked
     * card that left its board can block here (the remote check needs a provider only enter and finish have), so the
     * manifest is projected only then: a candidate of any other task keeps today's behaviour, also over owner state
     * the projection cannot read. A card that cannot be read blocks with `board.unreadable: <read error>` while the
     * candidate follows an approved revision and no Run is open (fail closed, {@see TaskValidity::candidateGiveUpCode()}).
     */
    private function taskValidityRefusal(string $taskId, ?BoardRootSnapshot $board = null): ?string
    {
        $contract = (new TaskContractStore($this->rootPath))->find($taskId);
        $code = $contract === null ? null : TaskValidity::candidateGiveUpCode($this->rootPath, $contract, $board);
        if ($code === null || str_starts_with($code, TaskValidity::BOARD_UNREADABLE)) {
            return $code;
        }

        return $this->manifestWithoutTaskValidityBlocker($taskId) === null ? $code : null;
    }

    /** The refusal text for an approval or change request {@see self::taskValidityRefusal()} refuses. */
    private function taskValidityRefusalReason(string $taskId, int $revision, string $remedy, ?string $consequence = null): string
    {
        $refusal = $this->taskValidityRefusal($taskId);
        if ($refusal !== null && str_starts_with($refusal, TaskValidity::BOARD_UNREADABLE)) {
            return sprintf(
                'the board card of %s could not be read (%s), so whether candidate revision %d gives the task up is unknown; repair the board and decide again, or reject the candidate.',
                $taskId,
                $refusal,
                $revision,
            );
        }

        return sprintf(
            'the board no longer wants %s (task validity), so %s; %s',
            $taskId,
            $consequence ?? sprintf('candidate revision %d is only a step of giving the task up', $revision),
            $remedy,
        );
    }

    /** Why a judgment cannot be recorded now: the open question about the project config when that is the reason. */
    private function unavailable(string $taskId, string $otherwise): RuntimeException
    {
        $references = $this->manifestWithoutTaskValidityBlocker($taskId)->references ?? [];
        $reason = ContractApprovalPolicy::waitsForConfigDecision($references) ? $references['verification']['reason'] ?? null : null;

        return new RuntimeException(is_string($reason) ? 'Another decision comes first; nothing was written. ' . $reason : $otherwise);
    }

    /** The projected manifest of the task, or null while it carries a task-validity blocker (#1478). */
    private function manifestWithoutTaskValidityBlocker(string $taskId): ?RunManifest
    {
        $manifest = (new RunManifestProjector($this->rootPath))->project($taskId);

        return TaskValidity::blocks($manifest->disagreements) ? null : $manifest;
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
