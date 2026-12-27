<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

/**
 * Selects the most recent failed validation for the unchanged candidate's ordinary repair stage: a failed candidate
 * validation stage, or a failed verify whose Attention a human resolved with a source repair (#1528). A FAILED verify
 * that an earlier release routed to build automatically still delivers its evidence.
 *
 * It skips history entries recorded for another candidate and keeps looking. Review-finding feedback
 * ({@see ExecutionGateway}) skips only the stops of the repair stage itself (#1868): any other newer result, such as a
 * failed validation or a completed build, hides an older review finding unless a human response rules on it.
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
                // A failed candidate validation stage routes to repair itself. A stopped verify (#1528) reaches repair
                // only through a human-authorized Attention, so its BLOCKED result is the failure the repair receives;
                // a verify without a frozen validation policy has no failed route at all.
                $failed = $result->outcome === StageOutcome::FAILED
                    || ($result->stageId === 'verify' && $result->outcome === StageOutcome::BLOCKED);
                if ($failed
                    && ($plan->stage($result->stageId)->transitions[StageOutcome::FAILED->value] ?? null) === $currentStage) {
                    return $result->summary;
                }

                return null;
            }
        }

        return null;
    }
}
