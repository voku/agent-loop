<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use voku\AgentLoop\Execution\EffectiveReviewPolicy;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentRecallCompiler\Review\ReviewCheckpoint;

/**
 * The governed pipeline's passed review, as Recall's blind-spot audit takes it (#1706).
 *
 * A governed Run records its independent review as accepted pipeline stage results, not as session
 * prose, so Recall's session-marker check warned `missing_review_checkpoint` on every task. This names
 * the review only when every review stage of the task's execution plan has, as its latest accepted
 * result, a pass on the accepted candidate; otherwise there is no checkpoint and the audit is unchanged.
 */
final readonly class PipelineReviewCheckpoint
{
    public function __construct(private string $rootPath)
    {
    }

    public function forTask(string $taskId): ?ReviewCheckpoint
    {
        $plan = (new ExecutionPlanStore($this->rootPath))->find($taskId);
        $state = (new ExecutionStateStore($this->rootPath))->find($taskId);
        if ($plan === null || $state === null || $state->executionPlanDigest !== $plan->digest()) {
            return null;
        }

        $reviewStageIds = EffectiveReviewPolicy::reviewStages($plan->roles, $plan->stages);
        if ($reviewStageIds === []) {
            return null;
        }

        $latest = [];
        foreach ($state->history as $accepted) {
            if (in_array($accepted->result->stageId, $reviewStageIds, true)) {
                $latest[$accepted->result->stageId] = $accepted->result;
            }
        }

        $passed = [];
        foreach ($reviewStageIds as $stageId) {
            $result = $latest[$stageId] ?? null;
            if ($result === null || $result->outcome !== StageOutcome::PASS || $result->candidateRevision !== $state->candidateRevision) {
                return null;
            }
            $passed[] = $stageId . ' (context ' . ($result->contextId ?? 'unrecorded') . ')';
        }

        $source = 'agent-loop pipeline review passed on the accepted candidate: ' . implode(', ', $passed);

        return strlen($source) <= ReviewCheckpoint::MAX_SOURCE_BYTES && preg_match('/[\x00-\x1F\x7F]/', $source) !== 1
            ? new ReviewCheckpoint($source)
            : new ReviewCheckpoint('agent-loop pipeline review passed on the accepted candidate: ' . implode(', ', $reviewStageIds));
    }
}
