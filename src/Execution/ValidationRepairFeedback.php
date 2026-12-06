<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

/**
 * Selects the most recent failed validation for the unchanged candidate's ordinary repair stage: a failed candidate
 * validation stage, or a failed verify that a frozen validation policy routes back to build.
 */
final class ValidationRepairFeedback
{
    public static function forRepairStage(ExecutionPlan $plan, ?ExecutionState $state, ?string $currentStage): ?string
    {
        if ($state === null || $state->history === [] || $currentStage === null) {
            return null;
        }

        foreach (array_reverse($state->history) as $accepted) {
            $result = $accepted->result;
            if ($result->candidateRevision !== $state->candidateRevision) {
                continue;
            }
            if (ExecutionProfile::isCandidateValidationStage($result->stageId) || $result->stageId === 'verify') {
                if ($result->outcome === StageOutcome::FAILED
                    // A verify without a frozen validation policy has no failed route; its failure raised Attention.
                    && ($plan->stage($result->stageId)->transitions[StageOutcome::FAILED->value] ?? null) === $currentStage) {
                    return $result->summary;
                }

                return null;
            }
        }

        return null;
    }
}
