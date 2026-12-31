<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Closure;
use LogicException;
use Throwable;
use voku\AgentKanban\Domain\ArchiveDisposition;
use voku\AgentKanban\Domain\CardId;
use voku\AgentKanban\Domain\CardMove;
use voku\AgentLoop\Execution\AttentionKind;
use voku\AgentLoop\Execution\AttentionRequest;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionStageKind;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\HumanExplanationPolicy;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\PathResolver;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunManifest;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunPolicyEvaluation;
use voku\AgentLoop\Run\RunPolicyEvaluator;
use voku\AgentLoop\Workflow\Explanation\DecisionExplanationStore;

/**
 * Non-authoritative host projection of the exact subject behind a human gate.
 *
 * Authority remains in TaskContractStore, WorkflowHumanDecisionService, the
 * exact review identity, Learning, and accepted-risk owners. This class only
 * makes those already-owned facts difficult for a host to hide from a human.
 */
final readonly class WorkflowHumanDecisionProjector
{
    /**
     * @param (Closure(): ?string)|null $headCommitReader reads the checkout's HEAD for a Contract approval's subject.
     *        Without one, every approval asks git. A workspace-wide view passes one reader that asks git once for
     *        all its tasks (voku/agent-ui#256).
     * @param BoardRootSnapshot|null $board the board root a workspace-wide view resolved once for all its tasks
     *        (voku/agent-ui#256). Without one, every task-validity check resolves the board root itself. This
     *        projector only reads, so the snapshot never reaches a writer.
     */
    public function __construct(
        private string $rootPath,
        private ?Closure $headCommitReader = null,
        private ?BoardRootSnapshot $board = null,
    ) {
    }

    /** @return array<string, mixed>|null */
    public function projectManifest(RunManifest $manifest): ?array
    {
        $policy = (new RunPolicyEvaluator())->evaluateManifest($manifest);

        return $this->project(
            $manifest->taskId,
            $policy->nextAction,
            $policy->nextActionKind,
            $policy->blockers,
        );
    }

    /**
     * @param list<array{code: string, owner: string, message: string}> $blockers
     * @return array<string, mixed>|null
     */
    public function project(
        string $taskId,
        string $nextAction,
        string $nextActionKind,
        array $blockers = [],
    ): ?array {
        if ($nextActionKind !== RunPolicyEvaluation::KIND_DECISION_REQUIRED) {
            return null;
        }

        // #1478: whether the board still wants the task outranks every later gate (review, Learning):
        // a judgment recorded for abandoned work would decide nothing.
        if (TaskValidity::blocks($blockers)) {
            return $this->genericDecision($taskId, $nextAction, $blockers);
        }

        $contractApproval = $this->projectContractApprovalPresentation(
            $taskId,
            $nextAction,
            $nextActionKind,
        );
        if ($contractApproval !== null) {
            return $this->decision(
                'contract_approval',
                $taskId,
                $nextAction,
                $contractApproval->subject(PathResolver::relativeTo($this->rootPath, $contractApproval->contract->path)),
                WorkflowDecisionCardFactory::forRoot($this->rootPath)->contractApproval($contractApproval),
            );
        }

        if (preg_match('/\bworkflow interview \S+ --answer /', $nextAction) === 1) {
            $interview = $this->contractInterview($taskId, $nextAction);
            if ($interview !== null) {
                return $interview;
            }
        }

        $rejection = $this->contractRejection($taskId, $nextAction);
        if ($rejection !== null) {
            return $rejection;
        }

        // A stopped pipeline is the current gate even when a review acknowledgement or a
        // Learning disposition is also pending: present the Attention itself, never a later decision.
        if (preg_match('/\bworkflow attention \S+ --resolve /', $nextAction) === 1) {
            ['attention' => $attention, 'unreadable' => $unreadable] = $this->pendingAttention($taskId);
            if ($attention !== null && str_contains($nextAction, ' --resolve ' . $attention->id . ' ')) {
                return $this->executionAttention($taskId, $nextAction, $attention);
            }

            // Unreadable or different Attention state: show the gate as reported, not a guessed subject.
            return $this->genericDecision($taskId, $nextAction, $unreadable === null ? $blockers : [
                ...$blockers,
                ['code' => 'execution_state_unreadable', 'owner' => 'agent-loop', 'message' => $unreadable],
            ]);
        }

        // ContractApprovalPolicy::unapprovedConfigChange(): undoing or keeping that change is a question of its own.
        if (in_array('verification.approval_authority', array_column($blockers, 'code'), true)) {
            $contract = (new TaskContractStore($this->rootPath))->load($taskId);

            return $this->decision('human_authority', $taskId, $nextAction, [
                'blockers' => $blockers,
                'completed_without_governance_evidence' => false,
                'project_config_changed' => true,
                'project_config_change' => (new ContractApprovalPolicy($this->rootPath))->configChange($contract)?->toArray(),
                'fast_path' => in_array('fast_path', $contract->tags, true),
            ]);
        }

        $available = (new WorkflowHumanDecisionService($this->rootPath))->availableActions($taskId, $this->board);
        if ($available->allows(WorkflowHumanDecisionProjection::ACKNOWLEDGE_REVIEW)) {
            return $this->reviewAcknowledgement($taskId, $nextAction);
        }
        if ($available->allows(WorkflowHumanDecisionProjection::RECORD_LEARNING)) {
            return $this->learningDisposition($taskId, $nextAction);
        }
        if (str_contains($nextAction, '--accept-risk')) {
            return $this->riskAcceptance($taskId, $nextAction, $blockers);
        }
        if (str_contains($nextAction, 'workflow plan --supersede')) {
            return $this->contractSupersession($taskId, $nextAction, $blockers);
        }

        return $this->genericDecision($taskId, $nextAction, $blockers);
    }

    public function projectContractApprovalPresentation(
        string $taskId,
        string $nextAction,
        string $nextActionKind,
    ): ?WorkflowContractApprovalPresentation {
        if (
            $nextActionKind !== RunPolicyEvaluation::KIND_DECISION_REQUIRED
            || !(new WorkflowHumanDecisionService($this->rootPath))
                ->availableActions($taskId, $this->board)
                ->allows(WorkflowHumanDecisionProjection::APPROVE_CONTRACT)
        ) {
            return null;
        }

        $contracts = new TaskContractStore($this->rootPath);
        $contract = $contracts->load($taskId);
        $history = $contracts->supersededRevisions($taskId);
        $previous = ContractRevisionContext::baseline($history);
        $last = $history === [] ? null : $history[count($history) - 1];

        $headCommit = $this->headCommitReader === null
            ? \voku\AgentLoop\GitWorkTree::headCommit($this->rootPath)
            : ($this->headCommitReader)();

        $policy = new ContractApprovalPolicy($this->rootPath);

        return new WorkflowContractApprovalPresentation(
            $contract,
            $previous,
            $nextAction,
            $headCommit,
            $contract->status === TaskContract::CANDIDATE ? ContractApprovalPolicy::fields($policy->evaluate($contract)) : [],
            $previous === null ? null : $policy->configChange($previous),
            $last !== $previous && $last?->rejectionKind === TaskContract::CHANGE_REQUEST ? $last : null,
        );
    }

    /** @return array<string, mixed> */
    private function reviewAcknowledgement(string $taskId, string $nextAction): array
    {
        $detail = (new WorkflowReviewReportReader($this->rootPath))->detail($taskId);
        $html = new WorkflowHumanReviewCommand($this->rootPath);
        $severity = [];
        foreach ($detail->findings as $finding) {
            $severity[$finding->severity] = ($severity[$finding->severity] ?? 0) + 1;
        }
        ksort($severity, SORT_STRING);

        return $this->decision(
            'review_acknowledgement',
            $taskId,
            $nextAction,
            [
                'review_sha256' => $detail->sha256,
                'report_status' => $detail->reportStatus,
                'contract_revision' => $detail->contractRevision,
                'implementation_snapshot' => $detail->implementationSnapshot,
                'findings_summary' => [
                    'total' => count($detail->findings),
                    'by_severity' => $severity,
                ],
                'findings' => array_map(static fn ($finding): array => $finding->toArray(), $detail->findings),
                'review_path' => $detail->path,
                'presentation' => [
                    'kind' => 'html',
                    'path' => PathResolver::relativeTo($this->rootPath, $html->path($taskId)),
                    'exists' => is_file($html->path($taskId)),
                    'command' => 'agent-loop workflow review ' . $taskId,
                ],
            ],
        );
    }

    /** @return array<string, mixed> */
    private function learningDisposition(string $taskId, string $nextAction): array
    {
        $run = (new GovernedRunStore($this->rootPath))->find($taskId);
        $review = (new WorkflowReviewReportReader($this->rootPath))->detail($taskId);
        // Recorded review observations make no_durable_learning need a reason (D2).
        $observations = $run === null ? [] : (new WorkflowLearningRecorder($this->rootPath))->reviewObservations($run);

        return $this->decision(
            'learning_disposition',
            $taskId,
            $nextAction,
            [
                'run_id' => $run?->runId,
                'contract_revision' => $review->contractRevision,
                'implementation_snapshot' => $review->implementationSnapshot,
                'review_sha256' => $review->sha256,
                'review_status' => $review->reportStatus,
                // The card's own catalog, in its order; gate_action is the card's fallback, not a disposition.
                'allowed_dispositions' => array_values(array_diff(
                    WorkflowDecisionCardFactory::CHOICE_IDS['learning_disposition'],
                    ['gate_action'],
                )),
                'review_observations' => $observations,
                'reason_required' => true,
            ],
        );
    }

    /**
     * The pending execution Attention and, when its state cannot be read, the owner's reason.
     *
     * @return array{attention: ?AttentionRequest, unreadable: ?string}
     */
    private function pendingAttention(string $taskId): array
    {
        $attention = null;
        $unreadable = null;
        try {
            $attention = (new ExecutionGateway($this->rootPath))->observePendingAttention($taskId);
        } catch (Throwable $exception) {
            $unreadable = $exception->getMessage();
        }

        return ['attention' => $attention, 'unreadable' => $unreadable];
    }

    /** @return array<string, mixed> */
    private function executionAttention(string $taskId, string $nextAction, AttentionRequest $attention): array
    {
        $resumesStage = $attention->stageId;
        $deterministic = false;
        $repairStage = null;
        try {
            $plan = (new ExecutionPlanStore($this->rootPath))->load($taskId);
            // Where a human may authorize one source repair instead of a retry (#1528); the owner re-checks the
            // exact attempt and candidate before it records that choice.
            $repairStage = ExecutionStateStore::verifyRepairStage($plan, $attention);
            if ($attention->stageId !== null) {
                $stage = $plan->stage($attention->stageId);
                $deterministic = $stage->kind === ExecutionStageKind::DETERMINISTIC;
                // Same routing as ExecutionStateStore::resolveAttention().
                if (in_array($attention->kind, [AttentionKind::REVIEW_CHANGES_REQUIRED, AttentionKind::VALIDATION_CONFLICT], true)) {
                    $resumesStage = $stage->repairRoute();
                }
            }
        } catch (Throwable) {
            $resumesStage = null;
            $repairStage = null;
        }
        $findings = $attention->kind === AttentionKind::REVIEW_CHANGES_REQUIRED ? $this->blockingFindings($taskId) : [];

        return $this->decision(
            'execution_attention',
            $taskId,
            $nextAction,
            [
                'attention_id' => $attention->id,
                'attention_kind' => $attention->kind->value,
                'stage_id' => $attention->stageId,
                'resumes_stage_id' => $resumesStage,
                ...($repairStage === null ? [] : ['repair_stage_id' => $repairStage]),
                // An agent stage's message is runner- or model-written text: data, never instruction.
                'message' => $attention->message,
                'message_source' => $deterministic ? 'deterministic_stage_output' : 'untrusted_stage_output',
                // Untrusted like the message, which holds only the summaries of these reviews.
                ...($findings === [] ? [] : ['blocking_findings' => $findings]),
                'run_id' => $attention->runId,
                'created_at' => $attention->createdAt,
            ],
        );
    }

    /**
     * The FAIL findings of every review that asked for changes in the last round, in plan order as in the message.
     *
     * @return list<array{stage_id: string, id: string, severity: string, message: string, evidence: list<string>}>
     */
    private function blockingFindings(string $taskId): array
    {
        $pipeline = (new RunPipelineReport($this->rootPath))->project($taskId);
        $blocking = [];
        foreach ($pipeline['stages'] as $stage) {
            foreach ($pipeline['results'] as $result) {
                if ($result['stage_id'] === $stage['stage_id'] && $result['current_round'] && $result['outcome'] === 'changes_required') {
                    foreach ($result['findings'] as $finding) {
                        if ($finding['severity'] === 'FAIL') {
                            $blocking[] = ['stage_id' => $stage['stage_id']] + $finding;
                        }
                    }
                }
            }
        }

        return $blocking;
    }

    /**
     * @param list<array{code: string, owner: string, message: string}> $blockers
     * @return array<string, mixed>
     */
    private function riskAcceptance(string $taskId, string $nextAction, array $blockers): array
    {
        $contract = (new TaskContractStore($this->rootPath))->find($taskId);

        return $this->decision(
            'risk_acceptance',
            $taskId,
            $nextAction,
            [
                'contract_revision' => $contract?->revision,
                'goal' => $contract?->goal,
                'blockers' => $blockers,
            ],
        );
    }

    /**
     * The open developer interview question the next action answers: its text, why the agent asked and the
     * evidence it named, with the other open question ids and the settled questions (agent responses to the
     * developer's own questions included). Null when the question is no longer open.
     *
     * @return array<string, mixed>|null
     */
    private function contractInterview(string $taskId, string $nextAction): ?array
    {
        if (preg_match('/ --answer (q[1-9][0-9]*) /', $nextAction, $match) !== 1) {
            return null;
        }
        $interview = (new ContractInterviewStore($this->rootPath))->find($taskId);
        $question = $interview?->question($match[1]);
        if ($interview === null || $question === null || !$question->isOpen() || $question->isAskedByDeveloper()) {
            return null;
        }

        return $this->decision('contract_interview', $taskId, $nextAction, [
            'question_id' => $question->id,
            'question' => $question->question,
            'why' => $question->why,
            'evidence' => $question->evidence,
            'asked_by' => $question->askedBy,
            'asked_on_revision' => $question->askedOnRevision,
            'open_question_ids' => array_map(static fn (ContractInterviewQuestion $open): string => $open->id, $interview->openAgentQuestions()),
            'answered' => array_values(array_map(
                static fn (ContractInterviewQuestion $done): array => $done->toArray(),
                array_filter($interview->questions, static fn (ContractInterviewQuestion $done): bool => !$done->isOpen()),
            )),
        ]);
    }

    /**
     * A human rejected the current Contract revision (not a change request): the
     * decision subject is that exact revision, who rejected it and why (GH-1241).
     *
     * @return array<string, mixed>|null
     */
    private function contractRejection(string $taskId, string $nextAction): ?array
    {
        $contract = (new TaskContractStore($this->rootPath))->find($taskId);
        if ($contract === null || !$contract->isRejection()) {
            return null;
        }
        // Retiring the rejected revision is always a real choice until it is recorded; it also
        // retires a Run the owner would still retire: one that exists and was neither retired nor closed.
        $runRetirable = (new GovernedRunStore($this->rootPath))->find($taskId) !== null
            && (new TaskContractStore($this->rootPath))->runStillOpenFor($contract);

        return $this->decision(
            'contract_rejection',
            $taskId,
            $nextAction,
            [
                'rejected_revision' => $contract->revision,
                'rejection_kind' => $contract->rejectionKind ?? TaskContract::REJECTION,
                'rejected_by' => $contract->rejectedBy,
                'rejected_at' => $contract->rejectedAt,
                'rejection_reason' => $contract->rejectionReason,
                'goal' => $contract->goal,
                'scope' => $contract->scope,
                'governed_run_retirable' => $runRetirable,
                'contract_retirable' => $contract->isRetirableRejection(),
            ],
        );
    }

    /**
     * @param list<array{code: string, owner: string, message: string}> $blockers
     * @return array<string, mixed>
     */
    private function contractSupersession(string $taskId, string $nextAction, array $blockers): array
    {
        $contract = (new TaskContractStore($this->rootPath))->find($taskId);
        $execution = (new ExecutionContractStore($this->rootPath))->inspect($taskId);

        return $this->decision(
            'contract_supersession',
            $taskId,
            $nextAction,
            [
                'current_contract_revision' => $contract?->revision,
                'goal' => $contract?->goal,
                'scope' => $contract === null ? [] : $contract->scope,
                'execution_contract_state' => $execution['state'] ?? null,
                'minimum_contract_change' => $execution['minimum_contract_change'] ?? null,
                'reason' => $execution['reason'] ?? null,
                'blockers' => $blockers,
            ],
        );
    }

    /**
     * @param list<array{code: string, owner: string, message: string}> $blockers
     * @return array<string, mixed>
     */
    private function genericDecision(string $taskId, string $nextAction, array $blockers): array
    {
        $subject = [
            'blockers' => $blockers,
            // The card offers keep and reopen for this gate (GH-1325).
            'completed_without_governance_evidence' => in_array(
                RunManifestProjector::COMPLETED_WITHOUT_GOVERNANCE_EVIDENCE,
                array_column($blockers, 'code'),
                true,
            ),
        ];
        // Only where the board no longer wants the task (#1478); other subjects keep their shape.
        $validity = $this->taskValidity($taskId, $blockers);
        if ($validity !== null) {
            $subject['task_validity'] = $validity;
        }

        return $this->decision('human_authority', $taskId, $nextAction, $subject);
    }

    /**
     * Why the board no longer wants the task (#1478), from the Loop-owned disagreement code; null when it does.
     * governed_run, contract_revision and contract_status select the give-up commands the card offers.
     *
     * @param list<array{code: string, owner: string, message: string}> $blockers
     * @return array{code: string, card_id: string, reason: string, archive_disposition: string|null, board_selector: string, governed_run: bool, governed_run_id: string|null, contract_revision: int|null, contract_status: string|null, resume_command: string|null, resume: array{lane: string, card_revision: string, board: string|null}|null, moved: array{by: string, from: string, to: string}|null}|null
     */
    private function taskValidity(string $taskId, array $blockers): ?array
    {
        foreach ($blockers as $blocker) {
            $reason = match ($blocker['code']) {
                TaskValidity::CARD_DROPPED => 'card_dropped',
                TaskValidity::CARD_MISSING => 'card_missing',
                TaskValidity::CARD_ARCHIVED_UNATTRIBUTED => 'card_archived_unattributed',
                TaskValidity::CARD_PAUSED => 'card_paused',
                TaskValidity::ISSUE_INACTIVE_REMOTELY => 'issue_inactive_remotely',
                TaskValidity::ISSUE_PROVIDER_FAILED => 'issue_provider_failed',
                default => null,
            };
            if ($reason !== null) {
                $contract = (new TaskContractStore($this->rootPath))->find($taskId);

                return [
                    'code' => $blocker['code'],
                    // Only a task id that is a card id is checked, so it parses; the card id is in canonical case.
                    'card_id' => CardId::fromString($taskId)->toString(),
                    'reason' => $reason,
                    'archive_disposition' => match ($reason) {
                        'card_dropped' => ArchiveDisposition::DROPPED->value,
                        'card_archived_unattributed' => (BoardArchiveSettlement::archive($this->rootPath, $taskId, $this->board)['disposition'] ?? null)?->value,
                        default => null,
                    },
                    'board_selector' => TaskValidity::boardSelector($this->rootPath, $taskId, $this->board),
                    'governed_run' => ($openRunId = TaskValidity::openRunId($this->rootPath, $taskId)) !== null,
                    'governed_run_id' => $openRunId,
                    'contract_revision' => $contract?->revision,
                    'contract_status' => $contract?->status,
                    // #1406: the move that continues a card a named human paused, in a named human's name.
                    'resume_command' => $reason === 'card_paused' ? $this->resumeCommand($taskId) : null,
                    'resume' => $reason === 'card_paused' ? $this->resume($taskId) : null,
                    'moved' => $reason === 'card_paused' ? $this->moved($taskId) : null,
                ];
            }
        }

        return null;
    }

    /**
     * Who moved the card out of work, and between which lanes; null when the card does not say it.
     *
     * @return array{by: string, from: string, to: string}|null
     */
    private function moved(string $taskId): ?array
    {
        $card = BoardRunSync::listedCard($this->rootPath, $taskId, $this->board)['card'] ?? null;
        $by = $card === null ? null : BoardRunSync::pausedBy($card);
        $from = $card === null ? null : CardMove::movedFrom($card);

        return $card === null || $by === null || $from === null ? null : [
            'by' => InitConfigLoader::untrustedValue($by),
            'from' => $from->toString(),
            'to' => $card->lane->toString(),
        ];
    }

    /**
     * The same move as facts, for a user interface that binds it to the card it showed.
     *
     * @return array{lane: string, card_revision: string, board: string|null}|null
     */
    private function resume(string $taskId): ?array
    {
        $listed = BoardRunSync::listedCard($this->rootPath, $taskId, $this->board);
        $lane = $listed === null ? null : KanbanLaneSynchronizer::resumeLane($listed['context']->config, $listed['card']);

        return $listed === null || $lane === null ? null : [
            'lane' => $lane->toString(),
            'card_revision' => $listed['card']->revision->toString(),
            'board' => TaskValidity::boardKey($this->rootPath, $taskId, $this->board),
        ];
    }

    private function resumeCommand(string $taskId): ?string
    {
        $listed = BoardRunSync::listedCard($this->rootPath, $taskId, $this->board);

        return $listed === null
            ? null
            : TaskValidity::resumeCommand($listed['card'], $listed['context']->config, TaskValidity::boardSelector($this->rootPath, $taskId, $this->board));
    }

    /**
     * @param array<string, mixed> $subject
     * @return array<string, mixed>
     */
    private function decision(string $type, string $taskId, string $nextAction, array $subject, ?WorkflowDecisionCard $card = null): array
    {
        try {
            $card ??= WorkflowDecisionCardFactory::forRoot($this->rootPath)->forDecision($type, $taskId, $nextAction, $subject);
        } catch (LogicException $exception) {
            // A choice the catalog does not declare is a programming error, not an unreadable state.
            throw $exception;
        } catch (Throwable) {
            // The card is presentation; failing to build it must not hide the gate itself.
            $card = null;
        }

        $decision = [
            'schema_version' => '1.0',
            'type' => $type,
            'authority' => 'human_required',
            'task_id' => $taskId,
            'action' => $nextAction,
            'subject' => $subject,
            // The complete card: presentation, never authority.
            'card' => $card?->toArray(),
        ];
        if ($card === null) {
            return $decision + ['brief' => WorkflowDecisionBrief::withoutCard($taskId, $nextAction)];
        }
        // The owner's short form of the card, built once here so that every command carries the same lines. What a
        // person reads before a Contract approval opens with the agent's saved explanation of exactly this decision.
        $approval = $type === 'contract_approval';
        $explanation = $approval ? (new DecisionExplanationStore($this->rootPath))->findCurrent($taskId, $decision) : null;

        return $decision + ['brief' => WorkflowDecisionBrief::forCard($card, $subject, $explanation, $approval && $this->asksForExplanation(), $this->settingsChanged($subject))];
    }

    /**
     * Whether the committed project configuration is not the one of the revision that a Contract approval compares with.
     *
     * @param array<string, mixed> $subject
     */
    private function settingsChanged(array $subject): bool
    {
        $delta = is_array($subject['revision_delta'] ?? null) ? $subject['revision_delta'] : [];
        $commits = is_array($delta['base_commit_change'] ?? null) ? $delta['base_commit_change'] : [];
        [$from, $to] = array_map(fn (mixed $commit): ?string => is_string($commit) ? GitWorkTree::fileAt($this->rootPath, $commit, ProjectLayout::CONFIG_RELATIVE) : null, [$commits['from'] ?? null, $commits['to'] ?? null]);

        return $from !== $to;
    }

    /** Whether the project wants the agent to explain a Contract approval; an unreadable configuration asks for nothing. */
    private function asksForExplanation(): bool
    {
        try {
            $config = (new InitConfigLoader($this->rootPath))->load((new ProjectLayout($this->rootPath))->configPath());
            $asks = HumanExplanationPolicy::from($config['interaction']['human_explanations']) !== HumanExplanationPolicy::NEVER;
        } catch (Throwable) {
            // The card reports an unusable configuration.
            $asks = false;
        }

        return $asks;
    }
}
