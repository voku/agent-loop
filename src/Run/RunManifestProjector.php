<?php

declare(strict_types=1);

namespace voku\AgentLoop\Run;

use Closure;
use DateTimeImmutable;
use RuntimeException;
use Throwable;
use voku\AgentKanban\Config\BoardConfig;
use voku\AgentKanban\Domain\ArchiveDisposition;
use voku\AgentKanban\Domain\CardId;
use voku\AgentKanban\Domain\CardMove;
use voku\AgentKanban\Domain\Lane;
use voku\AgentKanban\Repository\BoardConfigurationMode;
use voku\AgentKanban\Repository\BoardContextResolution;
use voku\AgentKanban\Repository\BoardContextResolver;
use voku\AgentLearning\RunLearningDecision;
use voku\AgentLearning\RunLearningDecisionStore;
use voku\AgentLoop\Execution\EffectiveReviewPolicy;
use voku\AgentLoop\Execution\ExecutionPlan;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionStage;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\PathResolver;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\RecallOutputRoot;
use voku\AgentLoop\Workflow\BoardRunSync;
use voku\AgentLoop\Workflow\ContractApprovalPolicy;
use voku\AgentLoop\Workflow\ContractInterviewGate;
use voku\AgentLoop\Workflow\ContractInterviewQuestion;
use voku\AgentLoop\Workflow\ContractInterviewStore;
use voku\AgentLoop\Workflow\ExecutionContractStore;
use voku\AgentLoop\Workflow\ImplementationSnapshot;
use voku\AgentLoop\Workflow\KanbanLaneSynchronizer;
use voku\AgentLoop\Workflow\PostExecutionEvidenceBoundary;
use voku\AgentLoop\Workflow\ReviewAcknowledgementStore;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskValidity;
use voku\AgentLoop\Workflow\WorkflowActorAttribution;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\ValidationDiagnostic;
use voku\AgentLoop\Workflow\ValidationDiagnosticStore;
use voku\AgentLoop\Workflow\EditResidueWork;
use voku\AgentLoop\Workflow\WorkflowCloseReadiness;
use voku\AgentLoop\Workflow\WorkflowCloseReadinessInspector;
use voku\AgentLoop\Workflow\WorkflowLearningRoot;
use voku\AgentLoop\Workflow\Transparency\ReviewDetail;
use voku\AgentLoop\Workflow\WorkflowReviewReportReader;
use voku\AgentMap\Inspect\MapReadiness;
use voku\AgentRecallCompiler\Output\CompiledRecallOutput;
use voku\AgentRecallCompiler\Output\CompiledRecallOutputPaths;
use voku\AgentRecallCompiler\Output\CompiledRecallOutputReader;
use voku\AgentRecallCompiler\Review\ReviewReportReader;
use voku\AgentSession\AmbiguousActiveSession;
use voku\AgentSession\Session;
use voku\AgentSession\SessionStore;

/**
 * Read-only projection of one governed task across package-owned artifacts.
 * Session state may disappear after close; durable run state must not.
 */
final class RunManifestProjector
{
    /** The `execution_plan` state of an open Run whose execution plan file is gone. */
    public const string PLAN_MISSING = 'missing_plan';

    /** Disagreement code for a card past DOING that has no Contract, governed Run or receipt (GH-1156). */
    public const string COMPLETED_WITHOUT_GOVERNANCE_EVIDENCE = 'board.completed_without_governance_evidence';
    /** Board reference state of a card a human archived with the `completed` disposition. */
    public const string ARCHIVED_COMPLETED = 'archived_completed';

    private bool $batchProjectionActive = false;

    /** @var array<string, array{path: string, sha256: string}>|null */
    private ?array $batchArtifactCache = null;

    /** @var array<string, list<Session>>|null */
    private ?array $batchSessionsByTask = null;

    private ?MapReadiness $batchMapReadiness = null;

    /** @var array<'sessions'|'board', string>|null layout roots (and their symlink checks) resolved once per batch */
    private ?array $batchLayoutRoots = null;

    /**
     * @param (Closure(GovernedRun): ?RunLearningDecision)|null $learningDecisionFinder reads the Run's
     *        Learning decision from its store; a test passes its own to count the reads (#1350)
     */
    public function __construct(
        private readonly string $rootPath,
        private readonly ?Closure $learningDecisionFinder = null,
    ) {
    }

    /**
     * Project several tasks against one bounded read snapshot.
     *
     * The shared observations live only for this call. Single-task project()
     * calls remain fresh, and a later batch re-reads every owner.
     *
     * @param list<string> $taskIds
     * @return list<RunManifest>
     */
    public function projectMany(array $taskIds): array
    {
        if ($this->batchProjectionActive) {
            throw new RuntimeException('Nested Run manifest batch projections are not supported.');
        }

        $this->batchProjectionActive = true;
        $this->batchArtifactCache = [];
        $this->batchSessionsByTask = null;
        $this->batchMapReadiness = null;
        $this->batchLayoutRoots = [];

        try {
            $manifests = [];
            foreach ($taskIds as $taskId) {
                $manifests[] = $this->project($taskId);
            }

            return $manifests;
        } finally {
            $this->batchProjectionActive = false;
            $this->batchArtifactCache = null;
            $this->batchSessionsByTask = null;
            $this->batchMapReadiness = null;
            $this->batchLayoutRoots = null;
        }
    }

    /** @param 'sessions'|'board' $kind */
    private function layoutRoot(string $kind): string
    {
        if ($this->batchProjectionActive && isset($this->batchLayoutRoots[$kind])) {
            return $this->batchLayoutRoots[$kind];
        }

        $layout = new ProjectLayout($this->rootPath);
        $root = $kind === 'sessions' ? $layout->sessionsRoot() : $layout->boardRoot();
        if ($this->batchProjectionActive) {
            $this->batchLayoutRoots[$kind] = $root;
        }

        return $root;
    }

    public function project(string $taskId): RunManifest
    {
        /** @var list<array{code: string, owner: string, message: string, repair_action?: string, repair_invocation?: array{executable: non-empty-string, arguments: list<string>, template: bool}}> $disagreements */
        $disagreements = [];
        $contract = (new TaskContractStore($this->rootPath))->find($taskId);
        $run = (new GovernedRunStore($this->rootPath))->find($taskId);
        $session = $this->sessionForTask($taskId, $run, $disagreements);

        if ($run !== null && $contract !== null) {
            if ($run->contractRevision !== $contract->revision) {
                if (!$this->approvedContractSupersedesRun($run, $contract)) {
                    $disagreements[] = [
                        'code' => 'run.contract_revision_mismatch',
                        'owner' => 'agent-loop',
                        'message' => sprintf(
                            'Run %s references Contract revision %d while current revision is %d.',
                            $run->runId,
                            $run->contractRevision,
                            $contract->revision,
                        ),
                    ];
                }
            } else {
                $hash = hash_file('sha256', $contract->path);
                if ($hash === false || !hash_equals($run->contractSource['sha256'], 'sha256:' . $hash)) {
                    $disagreements[] = [
                        'code' => 'run.contract_digest_mismatch',
                        'owner' => 'agent-loop',
                        'message' => 'Governed Run Contract digest does not match the current Contract artifact.',
                    ];
                }
            }
        }

        // One shared read of the Run's Learning decision for this projection's
        // own checks (#1340, #1350): the closed-Run check, the completed-candidate
        // drift check, close readiness and the Learning reference share it, and a
        // read failure is rethrown to each so each reports it as before. One
        // method still reads it outside this reader: when a drift check compares
        // a pipeline's reviewed candidate with the workspace,
        // ExecutionGateway::observeCandidateDrift() reads the decision itself, up
        // to twice (ClosedRunRecord::find() and its own store).
        $learningDecisionReader = $this->learningDecisionReader($run);
        // A closed Run is frozen (#1237): its references come from the persisted
        // close records, never from the workspace. Only a Run whose Contract
        // binding and Session were read without disagreement can be closed.
        $closedRun = null;
        if ($run !== null && $disagreements === []) {
            try {
                $closedRun = ClosedRunRecord::forRun($this->rootPath, $run, $contract, $session, $learningDecisionReader);
            } catch (Throwable) {
                // An unreadable close record (for example a corrupt Learning decision) leaves the Run unfrozen;
                // learningReference() re-reads the cached failure and reports learning.unreadable (#1237).
            }
        }

        $mapReadiness = $this->mapReadiness();
        // One read of the blind-spot report per projection: the review
        // reference and the verification alignment guard must agree.
        $reviewDetail = (new WorkflowReviewReportReader($this->rootPath))->detail($taskId);
        $references = [
            'board' => $this->boardReference($taskId, $contract, $run, $session, $disagreements, $closedRun),
            'session' => $this->sessionReference($session, $run),
            'contract' => $this->contractReference($contract, $run),
            'approval' => $this->approvalReference($contract),
            'map' => $this->mapReference($mapReadiness),
            'search_index' => $this->searchIndexReference($mapReadiness),
            'recall' => $this->recallReference($taskId, $run, $contract, $disagreements),
            'execution_contract' => $this->executionContractReference($taskId),
            'execution_plan' => $this->executionPlanReference($taskId, $contract, $run),
            'edit' => $this->editReference($taskId),
            'verification' => $closedRun !== null
                ? $this->closedVerificationReference($closedRun)
                : $this->verificationReference($taskId, $run, $contract, $session, $reviewDetail, $learningDecisionReader, $disagreements),
            'review' => $closedRun !== null
                ? $this->closedReviewReference($closedRun, $disagreements)
                : $this->reviewReference($taskId, $reviewDetail, $disagreements),
            'learning' => $closedRun !== null
                ? $this->closedLearningReference($closedRun)
                : $this->learningReference($run, $contract, $session, $learningDecisionReader, $disagreements),
            'outcome_lineage' => [
                'owner' => 'agent-learning',
                'state' => $run === null ? 'run_missing' : 'run_bound',
                'observation_mode' => 'checked',
                'run_id' => $run?->runId,
            ],
        ];

        $interview = $this->interviewReference($contract);
        if ($interview !== null) {
            $references['interview'] = $interview;
        }

        $continuation = $run?->currentContinuation();
        if ($run !== null && $continuation !== null) {
            $references['run_continuation'] = $this->runContinuationReference($run, $continuation);
        }

        if ($closedRun !== null) {
            $references['closure'] = [
                'owner' => 'agent-loop',
                'state' => 'closed',
                'observation_mode' => 'checked',
                'run_id' => $closedRun->run->runId,
                'contract_revision' => $closedRun->receipt->contractRevision,
                'implementation_snapshot' => $closedRun->implementationSnapshot,
                'amendment_action' => ClosedRunRecord::amendmentAction($taskId),
                'source' => $this->artifact($closedRun->receipt->path),
            ];
        }

        $retirement = $run === null ? null : (new RunRetirementStore($this->rootPath))->findForRun($run);
        if ($contract !== null && $contract->isRetired()) {
            // A human retired the current rejected revision: that Contract-level decision is the
            // task's terminal state, with or without a Run, and outranks a Run-level retirement.
            $references['retirement'] = [
                'owner' => 'agent-loop',
                'state' => 'retired',
                'observation_mode' => 'checked',
                'scope' => 'contract',
                'contract_revision' => $contract->revision,
                'status' => 'abandoned',
                'reason' => $contract->retirementReason,
                'retired_by' => $contract->retiredBy,
                'retired_at' => $contract->retiredAt,
                'recorded_by' => $contract->retirementRecordedBy,
                'run_id' => $retirement?->runId,
            ];
        } elseif ($retirement !== null) {
            $references['retirement'] = [
                'owner' => 'agent-loop',
                'state' => 'retired',
                'observation_mode' => 'checked',
                'status' => $retirement->status,
                'reason' => $retirement->reason,
                'retired_by' => $retirement->retiredBy,
                'retired_at' => $retirement->retiredAt,
            ];
        }

        usort(
            $disagreements,
            static fn (array $left, array $right): int => strcmp($left['code'], $right['code']),
        );

        $ephemeral = $session !== null && $session->ephemeral;
        $mode = $ephemeral ? 'ephemeral' : ($run !== null ? 'governed' : ($contract !== null ? 'planned' : 'unplanned'));
        $runId = $ephemeral
            ? 'session:' . $session->id
            : ($run !== null ? $run->runId : ($contract !== null ? 'task:' . $taskId . ':planned' : 'task:' . $taskId . ':unplanned'));
        $policy = (new RunPolicyEvaluator())->evaluate($taskId, $mode, $references, $disagreements);

        return new RunManifest(
            $taskId,
            $runId,
            $mode,
            $policy->state,
            $references,
            $disagreements,
            $policy->nextAction,
            $policy->nextActionKind,
            $policy->nextActionInvocation,
        );
    }

    /** The same projection with the map as it is now, after a step that may have rebuilt it. */
    public function withCurrentMap(RunManifest $manifest): RunManifest
    {
        $readiness = $this->mapReadiness();

        return new RunManifest(
            $manifest->taskId,
            $manifest->runId,
            $manifest->mode,
            $manifest->state,
            [
                ...$manifest->references,
                'map' => $this->mapReference($readiness),
                'search_index' => $this->searchIndexReference($readiness),
            ],
            $manifest->disagreements,
            $manifest->nextAction,
            $manifest->nextActionKind,
            $manifest->nextActionInvocation,
        );
    }

    private function mapReadiness(): MapReadiness
    {
        if ($this->batchProjectionActive && $this->batchMapReadiness !== null) {
            return $this->batchMapReadiness;
        }

        $readiness = MapReadinessObservation::current($this->rootPath);
        if ($this->batchProjectionActive) {
            $this->batchMapReadiness = $readiness;
        }

        return $readiness;
    }

    /**
     * @param list<array{code: string, owner: string, message: string, repair_action?: string, repair_invocation?: array{executable: non-empty-string, arguments: list<string>, template: bool}}> $disagreements
     */
    private function sessionForTask(string $taskId, ?GovernedRun $run, array &$disagreements): ?Session
    {
        $root = $this->layoutRoot('sessions');
        if (!is_dir($root)) {
            return null;
        }
        $store = new SessionStore();
        if ($run !== null) {
            if (!$store->exists($root, $run->sessionId)) {
                return null;
            }

            $session = null;
            try {
                $session = $store->load($root, $run->sessionId);
            } catch (Throwable $exception) {
                $disagreements[] = [
                    'code' => 'session.unreadable',
                    'owner' => 'agent-session',
                    'message' => $exception->getMessage(),
                ];
            }
            if ($session === null) {
                return null;
            }
            if ($session->taskId !== $taskId) {
                $disagreements[] = [
                    'code' => 'session.task_mismatch',
                    'owner' => 'agent-session',
                    'message' => 'Run-bound Session belongs to another task.',
                ];

                return null;
            }

            return $session;
        }

        if ($this->batchProjectionActive) {
            return $this->sessionForTaskFromBatch($root, $taskId, $disagreements);
        }

        $ambiguous = false;
        try {
            $active = $store->activeForTask($root, $taskId);
        } catch (AmbiguousActiveSession $exception) {
            $disagreements[] = [
                'code' => 'session.multiple_active',
                'owner' => 'agent-session',
                'message' => $exception->getMessage(),
            ];
            $ambiguous = true;
        }
        if ($ambiguous) {
            return null;
        }
        if ($active !== null) {
            return $active;
        }

        $ephemeral = array_values(array_filter(
            $store->openForTask($root, $taskId),
            static fn (Session $session): bool => $session->ephemeral,
        ));

        return count($ephemeral) === 1 ? $ephemeral[0] : null;
    }

    /**
     * @param list<array{code: string, owner: string, message: string, repair_action?: string, repair_invocation?: array{executable: non-empty-string, arguments: list<string>, template: bool}}> $disagreements
     */
    private function sessionForTaskFromBatch(string $root, string $taskId, array &$disagreements): ?Session
    {
        if ($this->batchSessionsByTask === null) {
            $sessionsByTask = [];
            foreach ((new SessionStore())->all($root) as $session) {
                $sessionsByTask[$session->taskId][] = $session;
            }
            $this->batchSessionsByTask = $sessionsByTask;
        }

        $open = array_values(array_filter(
            $this->batchSessionsByTask[$taskId] ?? [],
            static fn (Session $session): bool => !$session->status->isClosed(),
        ));
        $governed = array_values(array_filter(
            $open,
            static fn (Session $session): bool => !$session->ephemeral,
        ));
        if (count($governed) > 1) {
            $exception = new AmbiguousActiveSession(
                trim($taskId),
                array_map(static fn (Session $session): string => $session->id, $governed),
            );
            $disagreements[] = [
                'code' => 'session.multiple_active',
                'owner' => 'agent-session',
                'message' => $exception->getMessage(),
            ];

            return null;
        }
        if ($governed !== []) {
            return $governed[0];
        }

        $ephemeral = array_values(array_filter(
            $open,
            static fn (Session $session): bool => $session->ephemeral,
        ));

        return count($ephemeral) === 1 ? $ephemeral[0] : null;
    }

    /**
     * @param list<array{code: string, owner: string, message: string, repair_action?: string, repair_invocation?: array{executable: non-empty-string, arguments: list<string>, template: bool}}> $disagreements
     * @return array<string, mixed>
     */
    private function boardReference(
        string $taskId,
        ?TaskContract $contract,
        ?GovernedRun $run,
        ?Session $session,
        array &$disagreements,
        ?ClosedRunRecord $closedRecord = null,
    ): array {
        $closedRun = $closedRecord !== null;
        $boardRoot = $this->layoutRoot('board');
        try {
            $resolver = new BoardContextResolver();
            $resolution = $resolver->resolveOptionalWithProvenance($boardRoot);
            if ($resolution === null) {
                $this->assertNoLinkedBoardGone($taskId, $contract, $run);

                return ['owner' => 'agent-kanban', 'state' => 'not_configured', 'observation_mode' => 'checked'];
            }

            $context = $resolution->context;
            $configuration = $this->boardConfigurationReference($resolution);
            $cardId = CardId::tryFromString($taskId);
            if ($cardId === null) {
                return [
                    'owner' => 'agent-kanban',
                    'state' => 'ad_hoc_task',
                    'observation_mode' => 'checked',
                    'configuration' => $configuration,
                ];
            }
            // A card on a second board needs that board named in any command printed for it (#1408).
            $boardSelector = '';
            if ($context->config->projectPrefix !== $cardId->prefix) {
                $context = null;
                foreach ($resolver->resolveAll($boardRoot) as $boardKey => $candidateContext) {
                    if ($candidateContext->config->projectPrefix === $cardId->prefix) {
                        $context = $candidateContext;
                        $boardSelector = ' --board=' . escapeshellarg((string) $boardKey);
                        break;
                    }
                }
            }
            if (
                $context !== null
                && $contract === null
                && $run === null
                && !$context->repository->exists($cardId)
                && $context->repository->archivedDisposition($cardId) === ArchiveDisposition::COMPLETED
            ) {
                // A human archived the card as completed work (GH-1325). Loop still holds no
                // Contract, Run or receipt for it and reconstructs none; the task is simply
                // not asked about again. A disposition the owner cannot read throws and lands
                // in board.unreadable below; no disposition or `dropped` stays not_linked.
                return [
                    'owner' => 'agent-kanban',
                    'state' => self::ARCHIVED_COMPLETED,
                    'observation_mode' => 'checked',
                    'card_id' => $taskId,
                    'archive_disposition' => ArchiveDisposition::COMPLETED->value,
                    'configuration' => $configuration,
                ];
            }
            if ($context === null) {
                $this->assertNoLinkedBoardGone($taskId, $contract, $run);
            }
            $askedWithOpenRun = $contract === null ? null : TaskValidity::askedWithOpenRun($this->rootPath, $contract, $run);
            if (
                $context !== null
                && $contract !== null
                // TaskValidity owns when the question stands: a Run retired or closed under this revision ends it;
                // an ended Run of an earlier revision counts as no Run.
                && $askedWithOpenRun !== null
                && !$context->repository->exists($cardId)
            ) {
                // #1478: the board no longer holds the card an approved, unfinished Contract (or a step of giving
                // it up) names. TaskValidity says which archive is a human decision, which one a named human already
                // made (#1406), and which one raises no question.
                $invalid = TaskValidity::unlistedCard($context, $cardId, $boardSelector, $askedWithOpenRun ? $run?->runId : null, $contract);
                if ($invalid !== null && $invalid['code'] === TaskValidity::CARD_MISSING && TaskValidity::startedWithoutBoard($this->rootPath, $taskId)) {
                    // The task began before the project had this board, so nobody took its card away.
                    $invalid = null;
                }
                if ($invalid !== null) {
                    $disagreements[] = $invalid;
                    $archived = $invalid['code'] !== TaskValidity::CARD_MISSING;

                    return [
                        'owner' => 'agent-kanban',
                        'state' => match ($invalid['code']) {
                            TaskValidity::CARD_DROPPED => 'archived_dropped',
                            TaskValidity::CARD_ARCHIVED_BY_HUMAN => 'archived_by_human',
                            TaskValidity::CARD_ARCHIVED_UNATTRIBUTED => 'archived_unattributed',
                            default => 'missing',
                        },
                        'observation_mode' => 'checked',
                        'card_id' => $taskId,
                        'archive_disposition' => $archived ? $context->repository->archivedDisposition($cardId)?->value : null,
                        'archived_by' => $archived ? $context->repository->archivedBy($cardId) : null,
                        'configuration' => $configuration,
                    ];
                }
            }
            if ($context === null || !$context->repository->exists($cardId)) {
                return [
                    'owner' => 'agent-kanban',
                    'state' => 'not_linked',
                    'observation_mode' => 'checked',
                    'card_id' => $taskId,
                    'configuration' => $configuration,
                ];
            }
            $card = $context->repository->load($cardId);
            $pausedBy = $askedWithOpenRun === true && $run !== null ? BoardRunSync::pausedBy($card) : null;
            if ($pausedBy !== null) {
                // #1406: a named human moved the card out of work while the Run is open; the board wins.
                $disagreements[] = TaskValidity::pausedCard($card, $context->config, $pausedBy, $boardSelector, $run->runId, $contract);

                return [
                    'owner' => 'agent-kanban',
                    'state' => 'paused',
                    'observation_mode' => 'checked',
                    'card_id' => $taskId,
                    'revision' => $card->revision->toString(),
                    'lane' => $card->lane->toString(),
                    'status' => $card->status->toString(),
                    'paused_by' => $pausedBy,
                    'moved_from' => CardMove::movedFrom($card)?->toString(),
                    'source' => $this->artifact(rtrim($context->rootPath, '/') . '/' . $card->sourceFile),
                    'configuration' => $configuration,
                ];
            }
            $usesDefaultTopology = $this->usesDefaultBoardTopology($context->config);
            // A named human brought the card back after this Run closed (#1406, decision (A)): no drift to reconcile.
            $restored = $closedRecord === null ? null : KanbanLaneSynchronizer::restoredAfterClose($card, $closedRecord->receipt->verifiedAt);
            if (
                $contract === null
                && $run === null
                && $usesDefaultTopology
                && $card->lane->toString() === 'DOING'
            ) {
                $disagreements[] = [
                    'code' => 'board.active_without_governed_lifecycle',
                    'owner' => 'agent-loop',
                    'message' => sprintf(
                        'Default Kanban card %s is in DOING while agent-loop has no Contract or governed Run. '
                        . 'Create and approve a Contract and enter a governed Run before keeping the card in DOING, '
                        . 'or move the card to a non-active lane.',
                        $taskId,
                    ),
                ];
            } elseif (
                $contract === null
                && $run === null
                && $usesDefaultTopology
                && $card->lane->toString() === 'VERIFY'
            ) {
                // A VERIFY card names work that was done before, not new work (GH-1156).
                // Loop holds no Contract, Run or verification receipt for it, and none
                // is reconstructed: the gap is reported, and whether the work stays
                // finished or is reopened is a human decision, never a fresh PLAN.
                $disagreements[] = [
                    'code' => self::COMPLETED_WITHOUT_GOVERNANCE_EVIDENCE,
                    'owner' => 'agent-loop',
                    'message' => sprintf(
                        'Default Kanban card %s is in VERIFY (status: %s), but agent-loop has no Contract, governed Run '
                        . 'or verification receipt for it. That historical governance evidence is unavailable and is '
                        . 'not reconstructed. A human decides: keep the card as completed work by archiving it '
                        . '(agent-loop board card archive %s --disposition=completed; no Contract, Run or receipt is '
                        . 'created), or reopen it explicitly by moving the card back to DOING (agent-loop board card '
                        . 'move %s --to=DOING) and planning a new Contract with agent-loop workflow plan %s, which needs '
                        . 'its own approval.',
                        $taskId,
                        $card->status->toString(),
                        $taskId,
                        $taskId,
                        $taskId,
                    ),
                ];
            } elseif (
                $restored === null
                && $usesDefaultTopology
                // A completed Run's card belongs in VERIFY, and in the archive where the board has one
                // (#1406). A READY card of a Run that ran from approval to close went unreported before.
                && in_array($card->lane->toString(), $context->config->archiveDirectory === null
                    ? ['BACKLOG', 'READY', 'DOING', 'BLOCKED']
                    : ['BACKLOG', 'READY', 'DOING', 'VERIFY', 'BLOCKED'], true)
                && $this->isRunComplete($taskId, $contract, $run, $session)
            ) {
                $message = sprintf(
                    'Default Kanban card %s is still in %s while governed Run is complete. '
                    . 'Reconcile cross-owner task state through agent-kanban by moving or archiving the card',
                    $taskId,
                    $card->lane->toString(),
                );
                $claim = $card->claim;
                $held = $claim !== null && !$claim->isExpired(new \DateTimeImmutable());
                $duplicate = $closedRun
                    && $context->config->archiveDirectory !== null
                    && !$context->config->supportsLane(Lane::fromString('DONE'))
                    && file_exists($context->rootPath . '/' . $context->config->archiveDirectory . '/' . $cardId->toString() . '.md');
                if ($duplicate) {
                    // Close would archive the card, and the archive already holds a card with this id: the archive
                    // refuses every time (KanbanLaneSynchronizer), so close is no repair here (#1408),
                    // whoever holds the card: the synchronizer checks the duplicate before the claim.
                    $disagreements[] = [
                        'code' => 'board.active_after_run_complete',
                        'owner' => 'agent-kanban',
                        'message' => $message . sprintf(
                            ': an archived card with this id already exists in %s, so archiving this card would fail; '
                            . 'a human decides which card file is the real one.',
                            $context->config->archiveDirectory,
                        ),
                    ];
                } elseif ($held) {
                    // workflow close never moves a card someone holds (#1406): the holder's step comes first.
                    // Close only reconciles a closed Run (#1408): it is named only then.
                    $disagreements[] = [
                        'code' => 'board.active_after_run_complete',
                        'owner' => 'agent-kanban',
                        'message' => $message . sprintf(
                            ': the card is claimed by %s, who releases it (agent-loop board card release %s%s --by=%s)%s.',
                            json_encode($claim->actor, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
                            $taskId,
                            $boardSelector,
                            escapeshellarg($claim->actor),
                            $closedRun ? sprintf(' before agent-loop workflow close %s --status done moves it on', $taskId) : '',
                        ),
                    ];
                } elseif ($closedRun && ($refusal = KanbanLaneSynchronizer::completionRefusal($context->config, $card)) !== null) {
                    // agent-kanban's verifier refuses the card on a lane of the way, beyond the task brief close fills,
                    // so close would refuse the same way every time: no command (#1408).
                    $disagreements[] = [
                        'code' => 'board.active_after_run_complete',
                        'owner' => 'agent-kanban',
                        'message' => $message . sprintf(
                            ': the board refuses the move on the way (%s); once the card meets it, agent-loop workflow '
                            . 'close %s --status done moves it on, otherwise a human completes it through agent-kanban.',
                            rtrim($refusal, '.'),
                            $taskId,
                        ),
                    ];
                } elseif ($closedRun) {
                    // workflow close reconciles the card of exactly such a closed Run (WorkflowCloseCommand).
                    $repair = new RunCommandInvocation('agent-loop', ['workflow', 'close', $taskId, '--status', 'done']);
                    $disagreements[] = [
                        'code' => 'board.active_after_run_complete',
                        'owner' => 'agent-kanban',
                        'message' => $message . sprintf(
                            ': agent-loop workflow close %s --status done moves it to its completed state.',
                            $taskId,
                        ),
                        'repair_action' => 'agent-loop workflow close ' . $taskId . ' --status done',
                        'repair_invocation' => $repair->toArray(),
                    ];
                } else {
                    $disagreements[] = [
                        'code' => 'board.active_after_run_complete',
                        'owner' => 'agent-kanban',
                        'message' => $message . '.',
                    ];
                }
            } elseif (
                BoardRunSync::waits($card)
                && $contract !== null
                && $contract->status === TaskContract::APPROVED
                && $run !== null
                && !$this->isRunComplete($taskId, $contract, $run, $session)
            ) {
                // #1406: enter and finish move such a card to the active lane (BoardRunSync); a read-only
                // projection only reports it. enter is named only where it would move the card.
                $lane = $card->lane->toString();
                $claim = $card->claim;
                $held = $claim !== null && !$claim->isExpired(new DateTimeImmutable()) && $claim->actor !== KanbanLaneSynchronizer::ACTOR;
                $movable = !$held && KanbanLaneSynchronizer::resumeLane($context->config, $card) !== null;
                $disagreements[] = [
                    'code' => strtoupper($lane) === 'BACKLOG' ? 'board.backlog_with_governed_run' : 'board.ready_with_governed_run',
                    'owner' => 'agent-kanban',
                    'message' => sprintf(
                        'Kanban card %s is in %s while an approved governed Run is in progress. %s',
                        $taskId,
                        $lane,
                        $movable
                            ? 'The next agent-loop enter or finish moves it to the active lane.'
                            : ($held
                                ? sprintf('agent-loop does not move it while "%s" holds it; the holder moves it to the active lane.', $claim->actor)
                                : 'The board permits no move to its active lane; a human moves it through agent-kanban.'),
                    ),
                    ...($movable ? [
                        'repair_action' => 'agent-loop enter ' . $taskId,
                        'repair_invocation' => (new RunCommandInvocation('agent-loop', ['enter', $taskId]))->toArray(),
                    ] : []),
                ];
            }

            return [
                'owner' => 'agent-kanban',
                'state' => 'linked',
                'observation_mode' => 'checked',
                'card_id' => $taskId,
                'revision' => $card->revision->toString(),
                'lane' => $card->lane->toString(),
                'status' => $card->status->toString(),
                ...($restored === null ? [] : ['restored_by' => $restored['by'], 'restored_at' => $restored['at']]),
                'source' => $this->artifact(rtrim($context->rootPath, '/') . '/' . $card->sourceFile),
                'configuration' => $configuration,
            ];
        } catch (Throwable $exception) {
            $disagreements[] = [
                'code' => 'board.unreadable',
                'owner' => 'agent-kanban',
                'message' => $exception->getMessage(),
            ];

            return ['owner' => 'agent-kanban', 'state' => 'invalid', 'observation_mode' => 'checked'];
        }
    }

    /** Throws, which reports the board as unreadable, when the board that held the card of an unfinished task is gone. */
    private function assertNoLinkedBoardGone(string $taskId, ?TaskContract $contract, ?GovernedRun $run): void
    {
        if ($contract === null) {
            return;
        }
        try {
            $gone = TaskValidity::linkedBoardGone($this->rootPath, $taskId);
        } catch (RuntimeException $exception) {
            $gone = $exception->getMessage();
        }
        // The task's Run and history are read only when there is something to report, and a closed task reports nothing.
        if ($gone !== null && TaskValidity::askedWithOpenRun($this->rootPath, $contract, $run) !== null) {
            throw new RuntimeException($gone);
        }
    }

    /** @return array{mode: 'json'|'metadata'|'inferred', source?: array{path: string, sha256: string}} */
    private function boardConfigurationReference(BoardContextResolution $resolution): array
    {
        $mode = match ($resolution->configurationMode) {
            BoardConfigurationMode::JSON => 'json',
            BoardConfigurationMode::METADATA => 'metadata',
            BoardConfigurationMode::INFERRED => 'inferred',
        };
        if ($resolution->configurationSourcePath === null) {
            return ['mode' => $mode];
        }

        return [
            'mode' => $mode,
            'source' => $this->artifact($resolution->configurationSourcePath),
        ];
    }

    private function usesDefaultBoardTopology(BoardConfig $config): bool
    {
        return $config->lanes === BoardConfig::DEFAULT_LANES
            && $config->transitions === BoardConfig::DEFAULT_TRANSITIONS;
    }

    private function isRunComplete(string $taskId, ?TaskContract $contract, ?GovernedRun $run, ?Session $session): bool
    {
        if ($run === null) {
            return false;
        }

        if ($contract !== null && $this->approvedContractSupersedesRun($run, $contract)) {
            return false;
        }

        if ($session !== null && !$session->status->isClosed()) {
            return false;
        }

        $receipt = (new RunVerificationReceiptStore($this->rootPath))->find($taskId);
        if ($receipt === null || $receipt->runId !== $run->runId) {
            return false;
        }

        return in_array($receipt->verdict, ['satisfied', 'accepted_risk'], true);
    }

    /** @return array<string, mixed> */
    private function sessionReference(?Session $session, ?GovernedRun $run): array
    {
        if ($session === null) {
            return [
                'owner' => 'agent-session',
                'state' => 'missing',
                'observation_mode' => 'checked',
                'expected_session_id' => $run?->sessionId,
            ];
        }

        return [
            'owner' => 'agent-session',
            'state' => $session->status->value,
            'observation_mode' => 'checked',
            'session_id' => $session->id,
            'task_id' => $session->taskId,
            'ephemeral' => $session->ephemeral,
            'base_commit' => $session->baseCommit,
            'source' => $this->artifact($session->path . '/session.json'),
        ];
    }

    /** @return array<string, mixed> */
    private function contractReference(?TaskContract $contract, ?GovernedRun $run): array
    {
        if ($contract === null) {
            return ['owner' => 'agent-loop', 'state' => 'missing', 'observation_mode' => 'checked'];
        }
        if ($contract->approvedBy !== null && str_starts_with(trim($contract->approvedBy), 'standing:')) {
            return [
                'owner' => 'agent-loop',
                'state' => 'invalid',
                'observation_mode' => 'checked',
                'revision' => $contract->revision,
                'run_revision' => $run?->contractRevision,
                'reason' => 'Persisted Contract approval uses an unverified reserved standing: actor.',
                'source' => $this->artifact($contract->path),
            ];
        }

        return [
            'owner' => 'agent-loop',
            'state' => $contract->status,
            'observation_mode' => 'checked',
            'revision' => $contract->revision,
            'run_revision' => $run?->contractRevision,
            'goal' => $contract->goal,
            'rejected_by' => $contract->rejectedBy,
            'rejected_at' => $contract->rejectedAt,
            'rejection_reason' => $contract->rejectionReason,
            'rejection_kind' => $contract->rejectionKind,
            'acceptance_criteria' => $contract->acceptanceCriteria,
            // What a generated approval command binds besides the revision number.
            'content_sha256' => $contract->contentSha256(),
            'source' => $this->artifact($contract->path),
        ];
    }

    /** @return array<string, mixed> */
    private function approvalReference(?TaskContract $contract): array
    {
        if ($contract === null) {
            return ['owner' => 'agent-loop', 'state' => 'unavailable', 'observation_mode' => 'checked'];
        }
        if ($contract->approvedBy !== null && str_starts_with(trim($contract->approvedBy), 'standing:')) {
            return [
                'owner' => 'agent-loop',
                'state' => 'invalid',
                'observation_mode' => 'checked',
                'contract_revision' => $contract->revision,
                'reason' => 'Persisted Contract approval uses an unverified reserved standing: actor.',
                'repair_action' => 'reconcile the invalid Contract approval for ' . $contract->taskId
                    . ': use agent-loop workflow plan ' . $contract->taskId
                    . ' --by <planner> --file <task-context-file> --scope <scope-entry-1> --scope <scope-entry-2> ...'
                    . ' --goal <goal> --validation <command> --supersede, preserving every current Contract scope entry,'
                    . ' then obtain explicit named-actor approval of the new revision',
                'source' => $this->artifact($contract->path),
            ];
        }
        if ($contract->status !== TaskContract::APPROVED || $contract->approvedBy === null || $contract->approvedAt === null) {
            // A candidate whose base commit says `delegated` also says whether the agent may approve it, or why not.
            return [
                'owner' => 'agent-loop',
                'state' => 'missing',
                'observation_mode' => 'checked',
                'contract_revision' => $contract->revision,
            ] + ($contract->status === TaskContract::CANDIDATE
                ? ContractApprovalPolicy::fields((new ContractApprovalPolicy($this->rootPath))->evaluate($contract))
                : []);
        }

        return [
            'owner' => 'agent-loop',
            'state' => 'current',
            'observation_mode' => 'checked',
            'contract_revision' => $contract->revision,
            'approved_by' => $contract->approvedBy,
            'approved_at' => $contract->approvedAt,
            // A carried approval repeats an earlier human decision; null means this revision was approved itself.
            'approval_carried_from_revision' => $contract->approvalCarriedFromRevision,
            'content_binding' => $contract->approvalContentBinding(),
            'source' => $this->artifact($contract->path),
        ] + WorkflowActorAttribution::recorderFields($contract->recordedBy)
            + ($contract->isDelegatedApproval() ? ['approval_policy' => TaskContract::APPROVAL_POLICY_DELEGATED] : []);
    }

    /**
     * The developer interview round (`workflow interview`), present only where it matters: the committed
     * `contract.interview` policy requires it, or a round was recorded. Questions and answers are human decisions
     * bound to the Contract for the agent, review and context to read; they are never proof.
     *
     * @return array<string, mixed>|null
     */
    private function interviewReference(?TaskContract $contract): ?array
    {
        if ($contract === null) {
            return null;
        }
        $source = (new ContractInterviewStore($this->rootPath))->path($contract->taskId);
        if ($contract->status !== TaskContract::CANDIDATE && !is_file($source)) {
            // Past approval the round only matters as a record; without one there is nothing to show.
            return null;
        }
        $gate = (new ContractInterviewGate($this->rootPath))->evaluate($contract);
        $interview = $gate['interview'];
        if ($gate['state'] === ContractInterviewGate::NOT_REQUIRED && ($interview === null || $interview->questions === [])) {
            return null;
        }

        return [
            'owner' => 'agent-loop',
            'state' => $gate['state'],
            'observation_mode' => 'checked',
            'policy' => $gate['policy'],
            'policy_warnings' => $gate['policy_warnings'],
            'open_question_ids' => $gate['open_question_ids'],
            'open_developer_question_ids' => $gate['open_developer_question_ids'],
            'questions' => $interview === null ? [] : array_map(
                static fn (ContractInterviewQuestion $question): array => $question->toArray(),
                $interview->questions,
            ),
            'round_waiver' => $interview?->toArray()['round_waiver'],
            'reason' => $gate['reason'],
            'evidence_command' => 'agent-loop workflow interview ' . $contract->taskId . ' --format=json',
            'source' => is_file($source) ? $this->artifact($source) : null,
        ];
    }

    /**
     * @param list<array{code: string, owner: string, message: string, repair_action?: string, repair_invocation?: array{executable: non-empty-string, arguments: list<string>, template: bool}}> $disagreements
     * @return array<string, mixed>
     */
    private function recallReference(
        string $taskId,
        ?GovernedRun $run,
        ?TaskContract $contract,
        array &$disagreements,
    ): array {
        $reader = new CompiledRecallOutputReader();
        try {
            $directory = (new ProjectLayout($this->rootPath))->recallTaskDirectory($taskId);
            $output = $reader->read($directory);
        } catch (RuntimeException $exception) {
            $disagreements[] = ['code' => 'recall.meta_invalid', 'owner' => 'agent-recall-compiler', 'message' => $exception->getMessage()];

            return ['owner' => 'agent-recall-compiler', 'state' => 'invalid', 'observation_mode' => 'checked'];
        }
        if ($output === null) {
            return [
                'owner' => 'agent-recall-compiler',
                'state' => 'missing',
                'observation_mode' => 'checked',
                'path' => RecallOutputRoot::relativeTo($this->rootPath, $reader->identityPath($directory)),
            ];
        }
        if (!$output->describesTask($taskId)) {
            $disagreements[] = [
                'code' => 'recall.task_mismatch',
                'owner' => 'agent-recall-compiler',
                'message' => 'Recall metadata belongs to another task.',
            ];
        }

        $bindingFailure = $this->recallBindingFailure($output, $run, $contract);
        if ($bindingFailure !== null) {
            return [
                'owner' => 'agent-recall-compiler',
                'state' => 'stale',
                'observation_mode' => 'checked',
                'reason' => $bindingFailure,
                'compilation_id' => $output->compilationId(),
                'source' => $this->artifact($output->identityPath()),
            ];
        }

        return [
            'owner' => 'agent-recall-compiler',
            'state' => $output->isBlocked() ? 'blocked' : 'compiled',
            'observation_mode' => 'checked',
            'compilation_id' => $output->compilationId(),
            'bundle_sha256' => $output->bundleSha256(),
            'snapshot_sha256' => $output->snapshotSha256(),
            'source' => $this->artifact($output->identityPath()),
        ];
    }

    private function recallBindingFailure(
        CompiledRecallOutput $output,
        ?GovernedRun $run,
        ?TaskContract $contract,
    ): ?string {
        if ($run === null || $contract === null) {
            return null;
        }

        if (!$output->hasBundle()) {
            return $output->isComplete()
                ? null
                : 'Recall output is incomplete for the current governed Run: the compiled bundle is missing.';
        }
        if (!$output->isBundleReadable()) {
            return 'Recall bundle is unreadable for the current governed Run.';
        }
        if (
            !$output->bindsTo($run->taskId, $run->contractRevision)
            || !$output->bindsTo($contract->taskId, $contract->revision)
        ) {
            return sprintf(
                'Recall bundle does not match the current governed Run/Contract binding (Run revision %d, Contract revision %d).',
                $run->contractRevision,
                $contract->revision,
            );
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function executionContractReference(string $taskId): array
    {
        try {
            return (new ExecutionContractStore($this->rootPath))->inspect($taskId);
        } catch (Throwable $exception) {
            return [
                'owner' => 'agent-loop',
                'state' => 'invalid',
                'observation_mode' => 'checked',
                'reason' => $exception->getMessage(),
            ];
        }
    }

    /**
     * The pipeline topology the approved Contract will be held to. A prepared
     * execution plan bound to the current Run is authoritative, with the
     * progress of its execution state; before a Run exists, the selected
     * profile's own first-party projection is reported.
     *
     * @return array<string, mixed>
     */
    private function executionPlanReference(string $taskId, ?TaskContract $contract, ?GovernedRun $run): array
    {
        try {
            $store = new ExecutionPlanStore($this->rootPath);
            $plan = $store->find($taskId);
            if ($plan instanceof ExecutionPlan) {
                $bound = $run !== null
                    && $contract !== null
                    && $run->contractRevision === $contract->revision
                    && $plan->isBoundToRun($run);

                return [
                    'owner' => 'agent-loop',
                    'state' => $bound ? 'prepared' : 'stale',
                    'observation_mode' => 'checked',
                    'source' => 'execution_plan',
                    'path' => PathResolver::relativeTo($this->rootPath, $store->path($taskId)),
                    'digest' => $plan->digest(),
                    'profile' => $plan->profile->value,
                    'stages' => self::stageIds($plan->stages),
                ] + ($bound ? ['pipeline' => $this->pipelineProgress($taskId, $plan)] : []);
            }
            if ($run !== null) {
                // Every Run is prepared with a plan, so a missing one hides which reviews this Run requires:
                // it cannot close, and enter restores the plan.
                return ['owner' => 'agent-loop', 'state' => self::PLAN_MISSING, 'observation_mode' => 'checked'];
            }
            if ($contract === null || $contract->status !== TaskContract::APPROVED) {
                return ['owner' => 'agent-loop', 'state' => 'none', 'observation_mode' => 'checked'];
            }
            // The same resolver plan preparation uses, so the stages shown are the stages that will be frozen.
            $policy = EffectiveReviewPolicy::resolve($this->rootPath, $contract);
            $review = $policy->reviewers === null && $policy->requiredReviewers === null ? [] : ['review_policy' => [
                'reviewers' => $policy->reviewers,
                'reviewers_source' => $policy->reviewersSource,
                'required_reviewers' => $policy->requiredReviewers,
            ]];

            return [
                'owner' => 'agent-loop',
                'state' => 'selected',
                'observation_mode' => 'checked',
                'source' => 'execution_profile',
                'profile' => $policy->profile->name->value,
                'stages' => self::stageIds($policy->profile->stages),
            ] + $review;
        } catch (Throwable $exception) {
            return [
                'owner' => 'agent-loop',
                'state' => 'invalid',
                'observation_mode' => 'checked',
                'reason' => $exception->getMessage(),
            ];
        }
    }

    /**
     * Progress of the execution state bound to this plan: not_started,
     * in_progress or waiting_for_attention (with current_stage; waiting also
     * names the pending attention_id), complete, or stale when the state
     * belongs to another Run, revision or plan digest.
     *
     * @return array{state: string, current_stage?: string, attention_id?: string}
     */
    private function pipelineProgress(string $taskId, ExecutionPlan $plan): array
    {
        $state = (new ExecutionStateStore($this->rootPath))->find($taskId);
        if ($state === null) {
            return ['state' => 'not_started'];
        }
        if ($state->taskId !== $plan->taskId
            || $state->runId !== $plan->runId
            || $state->contractRevision !== $plan->contractRevision
            || !hash_equals($state->executionPlanDigest, $plan->digest())) {
            return ['state' => 'stale'];
        }
        if ($state->attention !== null) {
            return ['state' => 'waiting_for_attention', 'attention_id' => $state->attention->id]
                + ($state->currentStageId !== null ? ['current_stage' => $state->currentStageId] : []);
        }
        if ($state->currentStageId !== null) {
            return ['state' => 'in_progress', 'current_stage' => $state->currentStageId];
        }

        return ['state' => 'complete'];
    }

    /**
     * @param list<ExecutionStage> $stages
     * @return list<string>
     */
    private static function stageIds(array $stages): array
    {
        return array_map(static fn (ExecutionStage $stage): string => $stage->id, $stages);
    }

    /** @return array<string, mixed> */
    private function editReference(string $taskId): array
    {
        $directory = (new ProjectLayout($this->rootPath))->editBundle($taskId);
        if (!is_dir($directory)) {
            return ['owner' => 'agent-loop', 'state' => 'none', 'observation_mode' => 'checked'];
        }
        $artifacts = [];
        foreach (['request.json', 'execution.json', 'agent-result.json'] as $file) {
            $path = $directory . '/' . $file;
            if (is_file($path)) {
                $artifacts[$file] = $this->artifact($path);
            }
        }

        return [
            'owner' => 'agent-loop',
            'state' => 'present',
            'observation_mode' => 'checked',
            'path' => PathResolver::relativeTo($this->rootPath, $directory),
            'artifacts' => $artifacts,
        ];
    }

    /**
     * Non-blocking findings that passing reviews of this Run recorded. They are
     * projected at the learning decision so a host or UI sees them before it
     * chooses a disposition, not only in a refusal afterwards.
     *
     * @return list<non-empty-string>
     */
    private function reviewObservations(string $taskId, ?GovernedRun $run): array
    {
        if ($run === null) {
            return [];
        }
        $state = (new ExecutionStateStore($this->rootPath))->find($taskId);

        return $state === null || $state->runId !== $run->runId ? [] : $state->reviewObservations();
    }

    /**
     * @param list<array{code: string, owner: string, message: string, repair_action?: string, repair_invocation?: array{executable: non-empty-string, arguments: list<string>, template: bool}}> $disagreements
     * @return array<string, mixed>
     */
    private function verificationReference(
        string $taskId,
        ?GovernedRun $run,
        ?TaskContract $contract,
        ?Session $session,
        ReviewDetail $reviewDetail,
        Closure $learningDecisionReader,
        array &$disagreements,
    ): array {
        $store = new RunVerificationReceiptStore($this->rootPath);
        if ($this->approvedContractSupersedesRun($run, $contract)) {
            return [
                'owner' => 'agent-loop',
                'state' => 'pending_close',
                'observation_mode' => 'checked',
                'path' => PathResolver::relativeTo($this->rootPath, $store->path($taskId)),
            ];
        }

        $receipt = $store->find($taskId);
        $superseded = null;
        if ($receipt !== null) {
            if ($run !== null && $receipt->runId !== $run->runId) {
                $disagreements[] = [
                    'code' => 'verification.run_mismatch',
                    'owner' => 'agent-loop',
                    'message' => 'Verification receipt belongs to another Run.',
                ];
            }

            if (
                $contract !== null
                && $run !== null
                && $run->contractRevision === $contract->revision
            ) {
                if ($receipt->implementationSnapshot === null) {
                    $superseded = $this->supersededReceipt(
                        $receipt,
                        'Verification receipt predates implementation-snapshot binding and cannot prove currentness.',
                        null,
                    );
                } else {
                    try {
                        $currentImplementation = ImplementationSnapshot::capture($this->rootPath, $contract);
                    } catch (Throwable $exception) {
                        $disagreements[] = [
                            'code' => 'verification.current_snapshot_unavailable',
                            'owner' => 'agent-loop',
                            'message' => $exception->getMessage(),
                        ];

                        return [
                            'owner' => 'agent-loop',
                            'state' => 'invalid',
                            'observation_mode' => 'checked',
                            'reason' => 'Current implementation snapshot could not be established.',
                            'source' => $this->artifact($receipt->path),
                        ];
                    }

                    if (!hash_equals($receipt->implementationSnapshot, $currentImplementation->digest)) {
                        $superseded = $this->supersededReceipt(
                            $receipt,
                            'Verification receipt describes a different implementation snapshot.',
                            $currentImplementation->digest,
                        );
                    }
                }
            }

            if ($superseded === null) {
                // Git candidate identity includes modes; the content snapshot does not.
                // A historical receipt cannot hide an active recovered execution.
                $recoveryFailure = $contract !== null && $run !== null
                    ? (new WorkflowCloseReadinessInspector($this->rootPath))->pendingRecoveredExecutionFailure($contract, $run, $learningDecisionReader)
                    : null;
                if ($recoveryFailure !== null) {
                    $invocation = new RunCommandInvocation('agent-loop', PipelineNextStep::arguments($taskId, $recoveryFailure));

                    return [
                        'owner' => 'agent-loop',
                        'state' => 'blocked',
                        'observation_mode' => 'checked',
                        'gate' => 'execution_review',
                        'reason' => $recoveryFailure,
                        'action' => PipelineNextStep::action($taskId, $recoveryFailure),
                        'action_invocation' => $invocation->toArray(),
                        'source' => $this->artifact($receipt->path),
                    ];
                }
                $state = match ($receipt->verdict) {
                    'satisfied' => 'passed',
                    'accepted_risk' => 'accepted_risk',
                    default => 'failed',
                };

                return [
                    'owner' => 'agent-loop',
                    'state' => $state,
                    'observation_mode' => 'checked',
                    'run_id' => $receipt->runId,
                    'contract_revision' => $receipt->contractRevision,
                    'implementation_snapshot' => $receipt->implementationSnapshot,
                    'source_session_id' => $receipt->sourceSessionId,
                    'source' => $this->artifact($receipt->path),
                ];
            }
        }

        if (
            $contract !== null
            && $contract->status === TaskContract::APPROVED
            && $run !== null
            && $session !== null
            && !$session->ephemeral
        ) {
            try {
                $readiness = (new WorkflowCloseReadinessInspector($this->rootPath))->inspect($contract, $run, $session, $learningDecisionReader);
            } catch (Throwable $exception) {
                $disagreements[] = [
                    'code' => 'verification.readiness_unreadable',
                    'owner' => 'agent-loop',
                    'message' => $exception->getMessage(),
                ];

                return ['owner' => 'agent-loop', 'state' => 'invalid', 'observation_mode' => 'checked'];
            }

            if ($readiness->isReady()) {
                return $this->withSupersededReceipt([
                    'owner' => 'agent-loop',
                    'state' => 'ready',
                    'observation_mode' => 'checked',
                    'implementation_snapshot' => $readiness->boundary?->implementation->digest,
                    'path' => PathResolver::relativeTo($this->rootPath, $store->path($taskId)),
                ], $superseded);
            }

            $failure = $readiness->firstFailure();
            $repairAction = null;
            $diagnosticStore = new ValidationDiagnosticStore($this->rootPath);
            $diagnostic = $diagnosticStore->find($taskId);
            if ($diagnostic !== null && !$this->explainsFailedValidation($diagnostic, $contract, $readiness)) {
                $diagnostic = null;
            }
            if ($diagnostic !== null && $diagnosticStore->canAttemptRepair($taskId)) {
                $repairAction = 'agent-loop repair ' . $taskId;
            }
            $recallOutcomeDraft = ($failure['gate'] ?? null) === 'recall_outcomes'
                ? $this->recallOutcomeDraftPath($taskId)
                : null;
            $action = $this->closeReadinessAction($taskId, $readiness, $recallOutcomeDraft);
            $actionInvocation = $this->closeReadinessInvocation($taskId, $readiness);
            if (
                (($failure['gate'] ?? null) === 'learning_authority' || $readiness->firstFailureIsStaleLearningBinding())
                && in_array($reviewDetail->lifecycleStatus, ['ok', 'warn'], true)
            ) {
                // A named actor records the Learning decision again: after a
                // reserved standing: actor (no authority) or for a decision
                // bound to an older evidence boundary (stale evidence, still
                // reported as integrity). finish --learning needs the exact
                // current review acknowledged first (ok/warn), which is also
                // when the policy reaches its Learning template; the Learning
                // reference carries the same observations, so both name one
                // command (#1252). Before that the review route leads.
                $template = RunLearningDispositionTemplate::invocation($taskId, $this->reviewObservations($taskId, $run) !== []);
                $action = RunLearningDispositionTemplate::action($template);
                $actionInvocation = $template->toArray();
            }

            $reference = [
                'owner' => 'agent-loop',
                'state' => 'blocked',
                'observation_mode' => 'checked',
                'gate' => $failure['gate'] ?? 'unknown',
                'reason' => $failure['detail'] ?? 'workflow close readiness failed without detail',
                'action' => $action,
                'action_invocation' => $actionInvocation,
                'recall_outcome_draft' => $recallOutcomeDraft,
                'repair_action' => $repairAction,
                'repair_invocation' => $repairAction !== null
                    ? (new RunCommandInvocation('agent-loop', ['repair', $taskId]))->toArray()
                    : null,
                'validation_failed' => $readiness->hasFailedValidationEvidence(),
                'failure_detail' => $diagnostic?->failureDetail(),
                'implementation_snapshot' => $readiness->boundary?->implementation->digest,
            ];
            if (($failure['gate'] ?? null) === 'edit_verification') {
                $work = EditResidueWork::forTask($this->rootPath, $taskId);
                if ($work !== null) {
                    $reference['host_work'] = $work;
                }
            }
            if (($failure['gate'] ?? null) === 'learning_decision' || $readiness->needsOnlyReviewAndLearning()) {
                $observations = $this->reviewObservations($taskId, $run);
                $reference['learning_disposition'] = [
                    'evaluate_reusable_learning' => true,
                    'reusable_lesson' => 'capture an evidence-backed Finding and reference its id',
                    'out_of_scope_work' => 'provide the concrete follow-up reference',
                    'no_durable_learning' => $observations === []
                        ? 'choose explicitly only after evaluating the run and finding no reusable lesson or follow-up'
                        : 'only with --learning-reason stating why the review_observations below carry no reusable lesson or follow-up; otherwise record them as Findings or link a follow-up',
                    'anti_shortcut' => 'Do not choose no_durable_learning merely to complete the Run.',
                    'review_observations' => $observations,
                ];
            }

            return $this->withSupersededReceipt($reference, $superseded);
        }

        // Without an active governed Session there is nothing that could record
        // a replacement receipt here, so the superseded evidence stays the
        // projected answer. Lifecycle policy routes such a task back through
        // `enter`, which is where a new Session — and therefore a new
        // verification receipt — can legally come from.
        if ($superseded !== null) {
            return [
                'owner' => 'agent-loop',
                'state' => 'stale',
                'observation_mode' => 'checked',
                'reason' => $superseded['reason'],
                'run_id' => $superseded['run_id'],
                'contract_revision' => $superseded['contract_revision'],
                'implementation_snapshot' => $superseded['implementation_snapshot'],
                'current_implementation_snapshot' => $superseded['current_implementation_snapshot'],
                'source_session_id' => $superseded['source_session_id'],
                'source' => $superseded['source'],
            ];
        }

        return [
            'owner' => 'agent-loop',
            'state' => 'pending_close',
            'observation_mode' => 'checked',
            'path' => PathResolver::relativeTo($this->rootPath, $store->path($taskId)),
        ];
    }

    /**
     * The diagnostic is stored per task and names no Run. finish writes it right after the evidence of the same
     * failure, so one that is older than the evidence comes from an earlier Run or failure.
     */
    private function explainsFailedValidation(ValidationDiagnostic $diagnostic, TaskContract $contract, WorkflowCloseReadiness $readiness): bool
    {
        foreach ($readiness->validationObligations as $obligation) {
            if ($obligation['status'] === 'failed' && $obligation['command'] === $diagnostic->command) {
                return $diagnostic->contractRevision === $contract->revision
                    && strtotime($diagnostic->recordedAt) >= strtotime((string) $obligation['executed_at']);
            }
        }

        return false;
    }

    /** @return array<string, mixed> */
    private function closedVerificationReference(ClosedRunRecord $closedRun): array
    {
        $receipt = $closedRun->receipt;

        return [
            'owner' => 'agent-loop',
            'state' => $receipt->verdict === 'satisfied' ? 'passed' : 'accepted_risk',
            'observation_mode' => 'checked',
            'run_id' => $receipt->runId,
            'contract_revision' => $receipt->contractRevision,
            'implementation_snapshot' => $receipt->implementationSnapshot,
            'source_session_id' => $receipt->sourceSessionId,
            'source' => $this->artifact($receipt->path),
        ];
    }

    /**
     * The blind-spot review measured against the implementation the closed Run
     * attested, not against the workspace, with the same lifecycle words as
     * WorkflowReviewReportReader.
     *
     * @param list<array{code: string, owner: string, message: string, repair_action?: string, repair_invocation?: array{executable: non-empty-string, arguments: list<string>, template: bool}}> $disagreements
     * @return array<string, mixed>
     */
    private function closedReviewReference(ClosedRunRecord $closedRun, array &$disagreements): array
    {
        $taskId = $closedRun->run->taskId;
        $receipt = $closedRun->receipt;
        try {
            $artifact = (new ReviewReportReader($this->rootPath))->read(
                $taskId,
                (new ProjectLayout($this->rootPath))->recallTaskDirectory($taskId),
            );
            $acknowledgement = (new ReviewAcknowledgementStore($this->rootPath))->find($taskId);
        } catch (Throwable $exception) {
            $disagreements[] = [
                'code' => 'review.report_invalid',
                'owner' => 'agent-recall-compiler',
                'message' => $exception->getMessage(),
            ];

            return ['owner' => 'agent-recall-compiler', 'state' => 'invalid', 'observation_mode' => 'checked'];
        }
        if ($artifact === null) {
            return [
                'owner' => 'agent-recall-compiler',
                'state' => 'missing',
                'observation_mode' => 'checked',
                'path' => (new WorkflowReviewReportReader($this->rootPath))->relativePath($taskId),
            ];
        }

        $attested = $closedRun->implementationSnapshot;
        $reportStatus = $artifact->report->status();
        $state = $reportStatus;
        if (
            $artifact->report->contractRevision !== $receipt->contractRevision
            || $artifact->report->implementationSnapshot === null
            || !hash_equals($artifact->report->implementationSnapshot, $attested)
        ) {
            $state = 'stale';
        } elseif (
            in_array($reportStatus, ['ok', 'warn'], true)
            && (
                $acknowledgement === null
                || $acknowledgement->runId !== $receipt->runId
                || $acknowledgement->contractRevision !== $receipt->contractRevision
                || !hash_equals($acknowledgement->implementationSnapshot, $attested)
                || !hash_equals($acknowledgement->reportSha256, $artifact->sha256)
            )
        ) {
            $state = 'unacknowledged';
        }

        return [
            'owner' => 'agent-recall-compiler',
            'state' => $state,
            'observation_mode' => 'checked',
            'source' => $this->artifact($artifact->jsonPath),
        ];
    }

    /** @return array<string, mixed> */
    private function closedLearningReference(ClosedRunRecord $closedRun): array
    {
        $decision = $closedRun->learningDecision;

        return [
            'owner' => 'agent-learning',
            'state' => 'decided',
            'decision' => $decision->decision->value,
            'observation_mode' => 'checked',
            'run_id' => $decision->runId,
            'decided_by' => $decision->decidedBy,
            'decided_at' => $decision->decidedAt,
            'source' => $this->artifact($decision->path),
        ];
    }

    /**
     * A receipt that cannot prove currentness for the exact current
     * implementation is history, not a lifecycle answer.
     *
     * @return array{
     *   reason: string,
     *   run_id: string,
     *   contract_revision: int,
     *   implementation_snapshot: string|null,
     *   current_implementation_snapshot: string|null,
     *   source_session_id: string,
     *   source: array{path: string, sha256: string}
     * }
     */
    private function supersededReceipt(
        RunVerificationReceipt $receipt,
        string $reason,
        ?string $currentImplementationSnapshot,
    ): array {
        return [
            'reason' => $reason,
            'run_id' => $receipt->runId,
            'contract_revision' => $receipt->contractRevision,
            'implementation_snapshot' => $receipt->implementationSnapshot,
            'current_implementation_snapshot' => $currentImplementationSnapshot,
            'source_session_id' => $receipt->sourceSessionId,
            'source' => $this->artifact($receipt->path),
        ];
    }

    /**
     * @param array<string, mixed> $reference
     * @param array<string, mixed>|null $superseded
     * @return array<string, mixed>
     */
    private function withSupersededReceipt(array $reference, ?array $superseded): array
    {
        if ($superseded === null) {
            return $reference;
        }

        $reference['superseded_receipt'] = $superseded;

        return $reference;
    }

    private function closeReadinessAction(
        string $taskId,
        WorkflowCloseReadiness $readiness,
        ?string $recallOutcomeDraft,
    ): string {
        $failure = $readiness->firstFailure();
        if (($failure['gate'] ?? null) === 'execution_plan') {
            return 'agent-loop enter ' . $taskId;
        }
        if ($failure !== null && self::isPendingExecutionReview($failure)) {
            return PipelineNextStep::action($taskId, $failure['detail']);
        }
        if (($failure['gate'] ?? null) === 'validation') {
            return $readiness->firstUnsatisfiedValidationCommand()
                ?? 'agent-loop workflow status ' . $taskId . ' --format=json';
        }
        if (($failure['gate'] ?? null) === 'verify') {
            return 'agent-loop verify --task-id=' . $taskId;
        }
        if (($failure['gate'] ?? null) === 'recall_outcomes') {
            if ($recallOutcomeDraft === null) {
                return 'agent-loop workflow status ' . $taskId . ' --format=json';
            }

            return 'agent-loop finish ' . $taskId
                . ' --recall-outcome-draft ' . $recallOutcomeDraft
                . ' --by <actor> --commit <commit>';
        }

        return 'agent-loop workflow status ' . $taskId . ' --format=json';
    }

    private function recallOutcomeDraftPath(string $taskId): ?string
    {
        try {
            return PathResolver::relativeTo(
                $this->rootPath,
                (new CompiledRecallOutputPaths((new ProjectLayout($this->rootPath))->recallTaskDirectory($taskId)))->outcomeDraft(),
            );
        } catch (RuntimeException) {
            // Unsafe Recall roots have no usable draft path; the readiness failure remains in the manifest.
            return null;
        }
    }

    /**
     * An execution_review blocker that the pipeline can still advance (not
     * started, a current stage, or pending Attention, recovered or not), as
     * opposed to a terminal review failure. The same reasons route the policy
     * next action through PipelineNextStep (RunPolicyEvaluator), so the
     * verification reference names that command too instead of an extra hop
     * through `workflow status` (#1252).
     *
     * @param array{gate: string, detail: string} $failure
     */
    private static function isPendingExecutionReview(array $failure): bool
    {
        if ($failure['gate'] !== 'execution_review') {
            return false;
        }
        $reason = $failure['detail'];
        if (str_starts_with($reason, 'recovered execution pipeline: ')) {
            $reason = substr($reason, strlen('recovered execution pipeline: '));
        }

        return $reason === 'independent review pipeline has not started'
            || $reason === 'independent review pipeline is waiting for Attention'
            || str_starts_with($reason, 'independent review pipeline is incomplete at stage ');
    }

    /** @return array{executable: non-empty-string, arguments: list<string>, template: bool}|null */
    private function closeReadinessInvocation(string $taskId, WorkflowCloseReadiness $readiness): ?array
    {
        $failure = $readiness->firstFailure();
        if (($failure['gate'] ?? null) === 'execution_plan') {
            return (new RunCommandInvocation('agent-loop', ['enter', $taskId]))->toArray();
        }
        if ($failure !== null && self::isPendingExecutionReview($failure)) {
            return (new RunCommandInvocation('agent-loop', PipelineNextStep::arguments($taskId, $failure['detail'])))->toArray();
        }
        if (($failure['gate'] ?? null) === 'verify') {
            return (new RunCommandInvocation('agent-loop', ['verify', '--task-id=' . $taskId]))->toArray();
        }
        if (($failure['gate'] ?? null) !== 'validation' && ($failure['gate'] ?? null) !== 'recall_outcomes') {
            return (new RunCommandInvocation('agent-loop', ['workflow', 'status', $taskId, '--format=json']))->toArray();
        }

        return null;
    }

    /**
     * @param list<array{code: string, owner: string, message: string, repair_action?: string, repair_invocation?: array{executable: non-empty-string, arguments: list<string>, template: bool}}> $disagreements
     * @return array<string, mixed>
     */
    private function reviewReference(string $taskId, ReviewDetail $report, array &$disagreements): array
    {
        if (!$report->exists) {
            return [
                'owner' => 'agent-recall-compiler',
                'state' => 'missing',
                'observation_mode' => 'checked',
                'path' => $report->path,
            ];
        }
        if ($report->invalid) {
            $disagreements[] = [
                'code' => 'review.report_invalid',
                'owner' => 'agent-recall-compiler',
                'message' => $report->path . ' is not a valid blind-spot report.',
                'repair_action' => 'agent-loop review blindspots ' . $taskId,
                'repair_invocation' => (new RunCommandInvocation('agent-loop', ['review', 'blindspots', $taskId]))->toArray(),
            ];

            return ['owner' => 'agent-recall-compiler', 'state' => 'invalid', 'observation_mode' => 'checked'];
        }

        return [
            'owner' => 'agent-recall-compiler',
            'state' => $report->lifecycleStatus,
            'observation_mode' => 'checked',
            'source' => $this->artifact(PathResolver::join($this->rootPath, $report->path)),
        ];
    }

    /**
     * @param list<array{code: string, owner: string, message: string, repair_action?: string, repair_invocation?: array{executable: non-empty-string, arguments: list<string>, template: bool}}> $disagreements
     * @return array<string, mixed>
     */
    private function learningReference(
        ?GovernedRun $run,
        ?TaskContract $contract,
        ?Session $session,
        Closure $learningDecisionReader,
        array &$disagreements,
    ): array {
        if ($run === null) {
            return ['owner' => 'agent-learning', 'state' => 'unavailable', 'observation_mode' => 'checked'];
        }
        try {
            $decision = $learningDecisionReader();
        } catch (Throwable $exception) {
            $disagreements[] = [
                'code' => 'learning.unreadable',
                'owner' => 'agent-learning',
                'message' => $exception->getMessage(),
            ];

            return ['owner' => 'agent-learning', 'state' => 'invalid', 'observation_mode' => 'checked'];
        }
        if ($decision === null) {
            // The pending decision carries the observations whatever gate blocks first,
            // so every template asks for the reason no_durable_learning then needs.
            return [
                'owner' => 'agent-learning',
                'state' => 'missing',
                'observation_mode' => 'checked',
                'run_id' => $run->runId,
                'review_observations' => $this->reviewObservations($run->taskId, $run),
            ];
        }
        if (str_starts_with($decision->decidedBy, 'standing:')) {
            return [
                'owner' => 'agent-learning',
                'state' => 'invalid',
                'observation_mode' => 'checked',
                'run_id' => $run->runId,
                'reason' => 'Persisted Learning decision uses an unverified reserved standing: actor.',
                'source' => $this->artifact($decision->path),
                'review_observations' => $this->reviewObservations($run->taskId, $run),
            ];
        }

        $reference = [
            'owner' => 'agent-learning',
            'state' => 'decided',
            'decision' => $decision->decision->value,
            'observation_mode' => 'checked',
            'run_id' => $decision->runId,
            'decided_by' => $decision->decidedBy,
            'decided_at' => $decision->decidedAt,
            'source' => $this->artifact($decision->path),
        ];

        // The decision is authority for the evidence boundary it was taken on.
        // Projecting it as current after the implementation changed is what
        // made close readiness and the canonical next action disagree. The
        // check reuses the decision read above instead of reading it again
        // (#1340).
        $bindingFailure = $this->learningBindingFailure($contract, $session, $decision);
        if ($bindingFailure !== null) {
            $reference['state'] = 'stale';
            $reference['reason'] = $bindingFailure;
            // A stale decision is re-taken, so the replacement must see the observations too.
            $reference['review_observations'] = $this->reviewObservations($run->taskId, $run);
        }

        return $reference;
    }

    /**
     * A reader that reads the Run's Learning decision at most once and returns
     * (or rethrows) the same result on every call.
     *
     * @return Closure(): ?RunLearningDecision
     */
    private function learningDecisionReader(?GovernedRun $run): Closure
    {
        $read = false;
        $decision = null;
        $failure = null;

        return function () use ($run, &$read, &$decision, &$failure): ?RunLearningDecision {
            if ($run === null) {
                return null;
            }
            if (!$read) {
                $read = true;
                try {
                    $decision = $this->learningDecisionFinder !== null
                        ? ($this->learningDecisionFinder)($run)
                        : (new RunLearningDecisionStore(WorkflowLearningRoot::forRun($this->rootPath, $run)))->find($run->runId);
                } catch (Throwable $exception) {
                    $failure = $exception;
                }
            }
            if ($failure !== null) {
                throw $failure;
            }

            return $decision;
        };
    }

    private function learningBindingFailure(
        ?TaskContract $contract,
        ?Session $session,
        RunLearningDecision $decision,
    ): ?string {
        if ($contract === null || $session === null || $session->ephemeral) {
            return null;
        }
        if ($decision->contractRevision === null && $decision->implementationSnapshot === null) {
            // A decision that never recorded its own evidence boundary cannot
            // be measured against one. Close readiness stays the authority that
            // refuses it; the projection does not invent currentness either way.
            return null;
        }

        $boundary = null;
        try {
            $boundary = PostExecutionEvidenceBoundary::inspect($this->rootPath, $contract, $session);
        } catch (Throwable) {
            // The same unreadable implementation is already reported by the
            // verification reference, which fails closed on it.
        }
        if ($boundary === null) {
            // Currentness needs a boundary to measure the decision against.
            // Without one the projection asserts nothing either way and close
            // readiness stays the authority that refuses.
            return null;
        }

        return WorkflowCloseReadinessInspector::learningBindingFailure($decision, $boundary);
    }

    /** @return array<string, mixed> */
    private function mapReference(MapReadiness $readiness): array
    {
        $reference = $this->agentMapArtifactReference(
            $readiness->mapState,
            $readiness->mapPath,
            $readiness->mapSnapshot,
            $readiness->mapFailure,
        );
        if (is_file($readiness->mapPath)) {
            $reference['source'] = $this->artifact($readiness->mapPath);
        }
        if ($readiness->staleEntries !== []) {
            $totalStale = count($readiness->staleEntries);
            $reference['stale_entries_count'] = $totalStale;
            $reference['stale_entries'] = array_slice($readiness->staleEntries, 0, 10);
            if ($totalStale > 10) {
                $reference['stale_entries_omitted'] = $totalStale - 10;
            }
        }

        return $reference;
    }

    /**
     * Without a file digest, unlike the map: a search index can be hundreds of megabytes, every workflow read would
     * hash it, and `state` and `snapshot` already say which map it belongs to (#2010).
     *
     * @return array<string, mixed>
     */
    private function searchIndexReference(MapReadiness $readiness): array
    {
        return $this->agentMapArtifactReference(
            $readiness->searchState,
            $readiness->searchPath,
            $readiness->searchSnapshot,
            $readiness->searchFailure,
        );
    }

    /** @return array<string, mixed> */
    private function agentMapArtifactReference(string $state, string $path, ?string $snapshot, ?string $failure): array
    {
        $reference = [
            'owner' => 'agent-map',
            'state' => $state,
            'observation_mode' => 'checked',
            'path' => PathResolver::relativeTo($this->rootPath, $path),
        ];
        if ($snapshot !== null) {
            $reference['snapshot'] = $snapshot;
        }
        if ($failure !== null) {
            $reference['reason'] = $failure;
        }

        return $reference;
    }

    /**
     * The Run continued under a revision that only carries an earlier human approval (#1263). Its execution
     * stays bound to the anchor revision; the evidence bound to the Contract revision and implementation
     * snapshot is gathered again for the grown scope.
     *
     * @param array{from_contract_revision: int, to_contract_revision: int, approval: array{revision: int, approved_by: string, approved_at: string, recorded_by: string|null, approval_policy?: 'delegated'}, scope_added: list<string>, session_id: string, continued_at: string} $continuation
     * @return array<string, mixed>
     */
    private function runContinuationReference(GovernedRun $run, array $continuation): array
    {
        return [
            'owner' => 'agent-loop',
            'state' => 'continued',
            'observation_mode' => 'checked',
            'run_id' => $run->runId,
            'from_revision' => $continuation['from_contract_revision'],
            'to_revision' => $continuation['to_contract_revision'],
            'execution_anchor_revision' => $run->executionAnchorRevision(),
            'approval' => [
                'state' => 'carried',
                'carried_from_revision' => $continuation['approval']['revision'],
                'approved_by' => $continuation['approval']['approved_by'],
                'approved_at' => $continuation['approval']['approved_at'],
                ...(isset($continuation['approval']['approval_policy']) ? ['approval_policy' => $continuation['approval']['approval_policy']] : []),
                'new_human_approval' => false,
            ],
            'scope_added' => $continuation['scope_added'],
            'session_id' => $continuation['session_id'],
            'continued_at' => $continuation['continued_at'],
            'invalidated' => ['implementation_snapshot', 'validation', 'review_acknowledgement'],
        ];
    }

    private function approvedContractSupersedesRun(?GovernedRun $run, ?TaskContract $contract): bool
    {
        return $run !== null
            && $contract !== null
            && $contract->status === TaskContract::APPROVED
            && $run->contractRevision < $contract->revision;
    }

    /** @return array{path: string, sha256: string} */
    private function artifact(string $path): array
    {
        if ($this->batchProjectionActive && isset($this->batchArtifactCache[$path])) {
            return $this->batchArtifactCache[$path];
        }
        if (!is_file($path)) {
            throw new RuntimeException('Referenced artifact does not exist: ' . $path);
        }

        $sha = hash_file('sha256', $path);
        if ($sha === false) {
            throw new RuntimeException('Unable to hash referenced artifact: ' . $path);
        }

        $artifact = ['path' => PathResolver::relativeTo($this->rootPath, $path), 'sha256' => 'sha256:' . $sha];
        if ($this->batchProjectionActive) {
            $this->batchArtifactCache ??= [];
            $this->batchArtifactCache[$path] = $artifact;
        }

        return $artifact;
    }

}
