<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

use InvalidArgumentException;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Workflow\TaskContractStore;

/**
 * Derives the ExecutionFlow of a Run from its frozen plan and its execution state.
 *
 * A review round keeps the transitions of a chain in the plan, although its reviews are independent and the Run moves
 * by all their verdicts (ExecutionStateStore::accept()). A consumer that draws ExecutionStage::$transitions therefore
 * shows parallel reviews as a sequence. This projector resolves the round: the stage before it leads to every review
 * of the round, and each review leads to the rework and to the stage after the round.
 */
final readonly class ExecutionFlowProjector
{
    /**
     * The flow of the task's current Run; null without a plan, for a plan without stages (the manual profile), and when
     * plan or state belong to the Run of an earlier Contract revision. A plan without a state has not started.
     */
    public function forTask(string $rootPath, string $taskId): ?ExecutionFlow
    {
        $plan = (new ExecutionPlanStore($rootPath))->find($taskId);
        $run = (new GovernedRunStore($rootPath))->find($taskId);
        $contract = (new TaskContractStore($rootPath))->find($taskId);
        if ($plan === null || $plan->stages === [] || $run === null || $contract === null
            || $run->contractRevision !== $contract->revision || !$plan->isBoundToRun($run)) {
            return null;
        }
        $state = (new ExecutionStateStore($rootPath))->find($taskId);

        return $state !== null && $state->executionPlanDigest !== $plan->digest() ? null : $this->project($plan, $state);
    }

    public function project(ExecutionPlan $plan, ?ExecutionState $state): ExecutionFlow
    {
        if ($state !== null && $state->executionPlanDigest !== $plan->digest()) {
            throw new InvalidArgumentException('Execution state belongs to another execution plan.');
        }
        $routes = $this->routes($plan);

        return new ExecutionFlow(
            $plan->taskId,
            $plan->runId,
            $plan->profile,
            $plan->digest(),
            $this->stages($plan, $state),
            $routes,
            $state === null ? [] : $this->transitions($plan, $state, $routes),
            $state?->attention?->kind,
            $state !== null && $state->currentStageId === null && $state->attention === null,
        );
    }

    /** @return list<ExecutionFlowRoute> */
    private function routes(ExecutionPlan $plan): array
    {
        $round = $plan->reviewRound();
        $last = $round === [] ? null : $plan->stage($round[array_key_last($round)]);
        $routes = [];
        foreach ($plan->stages as $stage) {
            foreach ($stage->transitions as $value => $next) {
                $outcome = StageOutcome::from($value);
                if ($stage->reviewRound && $outcome === StageOutcome::PASS && $last !== null) {
                    // Where the complete round leads, not the next review of the chain.
                    $next = $last->next(StageOutcome::PASS);
                }
                foreach (!$stage->reviewRound && $next !== null && in_array($next, $round, true) ? $round : [$next] as $to) {
                    $routes[] = new ExecutionFlowRoute(
                        $stage->id,
                        $to,
                        $outcome,
                        // ExecutionStateStore::accept() never takes it: a failed verify stops at Attention (#1528).
                        $stage->id === 'verify' && $outcome === StageOutcome::FAILED,
                    );
                }
            }
        }

        return $routes;
    }

    /** @return list<ExecutionFlowStage> */
    private function stages(ExecutionPlan $plan, ?ExecutionState $state): array
    {
        $round = $plan->reviewRound();
        $currentStageId = $state === null ? $plan->firstStageId() : $state->currentStageId;
        $inRound = in_array($currentStageId, $round, true);
        $open = $state === null ? [] : ExecutionStateStore::openReviewStages($plan, $state);
        $verdicts = $state === null || !$inRound ? [] : $plan->roundVerdicts($state->history);

        $stages = [];
        $passed = true;
        foreach ($plan->stages as $stage) {
            $isCurrent = $stage->id === $currentStageId;
            $status = match (true) {
                $isCurrent && $state?->attention !== null => ExecutionFlowStageStatus::WAITING,
                $isCurrent, isset($open[$stage->id]) => ExecutionFlowStageStatus::CURRENT,
                $inRound && $stage->reviewRound => isset($verdicts[$stage->id]) ? ExecutionFlowStageStatus::DONE : ExecutionFlowStageStatus::PENDING,
                $passed => ExecutionFlowStageStatus::DONE,
                default => ExecutionFlowStageStatus::PENDING,
            };
            // Plan order is the order of the way forward, so what follows the current stage is still to come (again).
            $passed = $passed && !$isCurrent && !($inRound && $stage->reviewRound);
            $stages[] = new ExecutionFlowStage(
                $stage->id,
                $stage->kind,
                $stage->roleId,
                $stage->reviewRound,
                $status,
                $status !== ExecutionFlowStageStatus::CURRENT ? null : ($open[$stage->id] ?? $state->currentAttempt ?? 1),
            );
        }

        return $stages;
    }

    /**
     * @param list<ExecutionFlowRoute> $routes
     *
     * @return list<ExecutionFlowTransition>
     */
    private function transitions(ExecutionPlan $plan, ExecutionState $state, array $routes): array
    {
        $transitions = [];
        $lastIndex = array_key_last($state->history);
        foreach ($state->history as $index => $accepted) {
            $result = $accepted->result;
            $transitions[] = new ExecutionFlowTransition(
                $result->stageId,
                $result->attempt,
                $result->outcome,
                $accepted->acceptedAt,
                // A Run that waits for a human has not left the stage of its last result.
                $index === $lastIndex && $state->attention !== null ? [] : $this->taken($plan, $state, $routes, $index),
            );
        }

        return $transitions;
    }

    /**
     * @param list<ExecutionFlowRoute> $routes
     *
     * @return list<int>
     */
    private function taken(ExecutionPlan $plan, ExecutionState $state, array $routes, int $index): array
    {
        $accepted = $state->history[$index];
        $result = $accepted->result;
        $deciding = [$result->stageId => $result->outcome];
        if ($plan->stage($result->stageId)->reviewRound) {
            $verdicts = $plan->roundVerdicts(array_slice($state->history, 0, $index + 1));
            if (count($verdicts) < count($plan->reviewRound())) {
                return [];
            }
            $outcomes = array_map(static fn (StageResult $verdict): StageOutcome => $verdict->outcome, $verdicts);
            $rejected = array_filter($outcomes, static fn (StageOutcome $outcome): bool => $outcome === StageOutcome::CHANGES_REQUIRED);
            $deciding = $rejected === [] ? $outcomes : $rejected;
        }

        $taken = [];
        foreach ($routes as $number => $route) {
            if (($deciding[$route->from] ?? null) !== $route->outcome) {
                continue;
            }
            // Without a handoff the Run stopped here. A human moved it on, and only the next stage says whether by this route.
            if ($accepted->handoff === null && $route->to !== $this->stageAfter($state, $index)) {
                continue;
            }
            $taken[] = $number;
        }

        return $taken;
    }

    private function stageAfter(ExecutionState $state, int $index): ?string
    {
        return isset($state->history[$index + 1]) ? $state->history[$index + 1]->result->stageId : $state->currentStageId;
    }
}
