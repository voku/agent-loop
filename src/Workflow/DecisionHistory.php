<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Throwable;
use voku\AgentLearning\RunLearningDecisionStore;
use voku\AgentLoop\Execution\ExecutionStateStore;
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
                'execution' => $contract === $current ? $this->execution($contract) : null,
            ];
            $previous = $contract;
        }

        return $rows;
    }

    /** @return array<string, mixed>|null */
    private function execution(TaskContract $contract): ?array
    {
        try {
            $run = (new GovernedRunStore($this->rootPath))->findForContract($contract);
            if ($run === null) {
                return null;
            }
            $receipt = (new RunVerificationReceiptStore($this->rootPath))->find($contract->taskId);
            $review = (new ReviewAcknowledgementStore($this->rootPath))->find($contract->taskId);
            if ($receipt?->runId !== $run->runId || $receipt->contractRevision !== $contract->revision) {
                $receipt = null;
            }

            $state = (new ExecutionStateStore($this->rootPath))->find($contract->taskId);
            $stages = [];
            $candidate = null;
            if ($state?->runId === $run->runId && $state->contractRevision === $contract->revision) {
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
            if ($learning?->contractRevision !== $contract->revision || $learning->implementationSnapshot !== $receipt?->implementationSnapshot) {
                $learning = null;
            }

            return [
                'candidate' => $candidate,
                'stages' => $stages,
                'changes_requested' => count(array_keys(array_column($stages, 'outcome'), 'changes_required', true)),
                'learning' => $learning?->decision->value,
                'future_effect' => 'unknown',
                'run' => $run->runId,
                'recorded_verdict' => $receipt?->verdict,
                'snapshot' => $receipt?->implementationSnapshot,
                'review' => $review?->runId === $run->runId && $review->contractRevision === $contract->revision
                    && $review->implementationSnapshot === $receipt?->implementationSnapshot ? $review->reportSha256 : null,
            ];
        } catch (Throwable) {
            return ['status' => 'unavailable'];
        }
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
