<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use Throwable;
use voku\AgentLearning\RunLearningDecisionStore;
use voku\AgentLoop\Execution\AttentionResolutionStore;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunVerificationReceiptStore;
use voku\AgentLoop\Workflow\Explanation\DecisionExplanationStore;

/** Read-only projection. A recorded association cannot establish who read the explanation. */
final readonly class DecisionHistory
{
    public function __construct(private string $rootPath)
    {
    }

    /** @return list<array<string, mixed>> */
    public function revisions(string $taskId): array
    {
        $contracts = new TaskContractStore($this->rootPath);
        $current = $contracts->load($taskId);
        $runs = $this->runsByRevision($taskId);
        $rows = [];
        $previous = null;
        foreach ([...$contracts->supersededRevisions($taskId), $current] as $contract) {
            $basis = null;
            $digest = $contract->explanationDigest;
            if ($digest !== null) {
                try {
                    $basis = (new DecisionExplanationStore($this->rootPath))->version($taskId, $digest);
                } catch (Throwable) {
                    // Damaged optional evidence must not hide the owner outcome.
                }
            }
            $rows[] = [
                'revision' => $contract->revision,
                'goal' => $contract->goal,
                'base_commit' => $contract->baseCommit,
                'status' => $contract->status,
                'outcome' => $contract->rejectionKind ?? match (true) {
                    $contract->approvedBy === null => 'unrecorded',
                    $contract->hasCarriedApproval() => 'carried',
                    // An agent approval under the committed policy, never counted as an approval a human recorded.
                    $contract->isDelegatedApproval() => TaskContract::APPROVAL_POLICY_DELEGATED,
                    default => 'approved',
                },
                'carried_from' => $contract->approvalCarriedFromRevision,
                ...($contract->isDelegatedApproval() ? ['approval_policy' => TaskContract::APPROVAL_POLICY_DELEGATED] : []),
                'actor' => $contract->approvedBy ?? $contract->rejectedBy,
                'recorded_by' => $contract->recordedBy,
                'at' => $contract->approvedAt ?? $contract->rejectedAt,
                'reason' => $contract->rejectionReason,
                'scope' => $contract->scope,
                'validation' => $contract->validation,
                'acceptance' => $contract->acceptanceCriteria,
                'delta' => self::delta($previous, $contract),
                'association' => $digest === null ? 'unverified' : ($basis === null ? 'unavailable' : 'associated'),
                'explanation_digest' => $digest,
                'explanation' => $basis?->toArray(),
                'human_read' => 'unknown',
                'execution' => $contract === $current ? $this->currentExecution($contract) : $this->replacedExecution($contract, $runs),
            ];
            $previous = $contract;
        }

        return $rows;
    }

    /** @return array<int, GovernedRun|null> */
    private function runsByRevision(string $taskId): array
    {
        try {
            return (new GovernedRunStore($this->rootPath))->runsByRevision($taskId);
        } catch (Throwable) {
            // A damaged archive must not hide the Contract revisions.
            return [];
        }
    }

    /** @return array<string, mixed>|null */
    private function currentExecution(TaskContract $contract): ?array
    {
        try {
            $run = (new GovernedRunStore($this->rootPath))->findForContract($contract);
        } catch (Throwable) {
            return ['status' => 'unavailable'];
        }

        return $run === null ? null : $this->execution($run);
    }

    /**
     * @param array<int, GovernedRun|null> $runs
     * @return array<string, mixed>|null null when no Run is recorded for the revision
     */
    private function replacedExecution(TaskContract $contract, array $runs): ?array
    {
        if (!array_key_exists($contract->revision, $runs)) {
            return null;
        }
        $run = $runs[$contract->revision];

        return $run === null ? ['status' => 'unavailable'] : $this->execution($run);
    }

    /** @return array<string, mixed> */
    private function execution(GovernedRun $run): array
    {
        try {
            $receipt = (new RunVerificationReceiptStore($this->rootPath))->findAt($this->runPath($run, 'verification.json'), $run->taskId);
            $review = (new ReviewAcknowledgementStore($this->rootPath))->findAt($this->runPath($run, 'review-acknowledgement.json'), $run->taskId);
            if ($receipt?->runId !== $run->runId || $receipt->contractRevision !== $run->contractRevision) {
                $receipt = null;
            }

            $state = (new ExecutionStateStore($this->rootPath))->findAt($this->runPath($run, 'execution-state.json'), $run->taskId);
            $stages = [];
            $candidate = null;
            // A Run that continued under a carried revision keeps its state bound to the revision its plan was made for.
            if ($state?->runId === $run->runId && $state->contractRevision === $run->executionAnchorRevision()) {
                $candidate = $state->candidateRevision;
                foreach ($state->history as $accepted) {
                    $result = $accepted->result;
                    $stages[] = [
                        'stage' => $result->stageId,
                        'outcome' => $result->outcome->value,
                        'accepted_at' => $accepted->acceptedAt,
                        'candidate' => $result->candidateRevision,
                    ];
                }
            }
            $learning = (new RunLearningDecisionStore(WorkflowLearningRoot::forRun($this->rootPath, $run)))->find($run->runId);
            if ($learning?->contractRevision !== $run->contractRevision || $learning->implementationSnapshot !== $receipt?->implementationSnapshot) {
                $learning = null;
            }

            return [
                'candidate' => $candidate,
                'stages' => $stages,
                'changes_requested' => count(array_keys(array_column($stages, 'outcome'), 'changes_required', true)),
                'attention_resolutions' => $this->attentionResolutions($run),
                'learning' => $learning?->decision->value,
                'future_effect' => 'unknown',
                'run' => $run->runId,
                'recorded_verdict' => $receipt?->verdict,
                'snapshot' => $receipt?->implementationSnapshot,
                'review' => $review?->runId === $run->runId && $review->contractRevision === $run->contractRevision
                    && $review->implementationSnapshot === $receipt?->implementationSnapshot ? $review->reportSha256 : null,
            ];
        } catch (Throwable) {
            return ['status' => 'unavailable'];
        }
    }

    /**
     * Who resolved a stop of the Run, and when. The response itself stays in the Run's record.
     *
     * @return list<array{stage: string, attempt: int, kind: string|null, route: string|null, resolved_by: string, resolved_at: string}>|null
     *     null when the records cannot be read
     */
    private function attentionResolutions(GovernedRun $run): ?array
    {
        try {
            $rows = [];
            foreach ((new AttentionResolutionStore($this->rootPath))->listIn($this->runPath($run, 'attention-resolutions'), $run->taskId) as $resolution) {
                if ($resolution->runId !== $run->runId) {
                    continue;
                }
                $rows[] = [
                    'stage' => $resolution->stageId,
                    'attempt' => $resolution->attempt,
                    'kind' => $resolution->attentionKind?->value,
                    'route' => $resolution->route,
                    'resolved_by' => $resolution->actor,
                    'resolved_at' => $resolution->resolvedAt,
                ];
            }

            return $rows;
        } catch (Throwable) {
            return null;
        }
    }

    /** A record beside the Run's run.json, which is in the archive once a newer revision has been entered. */
    private function runPath(GovernedRun $run, string $name): string
    {
        $path = dirname($run->path) . '/' . $name;
        if (file_exists($path) && !(new ProjectLayout($this->rootPath))->isRunPathWithinRunsRoot($path)) {
            throw new RuntimeException('Run record is outside the runs directory: ' . $path);
        }

        return $path;
    }

    /** @return array<string, array<string, list<string>>>|null */
    private static function delta(?TaskContract $previous, TaskContract $current): ?array
    {
        if ($previous === null || $previous->revision + 1 !== $current->revision) {
            return null;
        }
        return ContractRevisionContext::changes($previous, $current);
    }
}
