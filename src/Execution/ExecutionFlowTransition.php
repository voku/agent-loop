<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

/** One accepted stage result and the routes the Run took because of it. */
final readonly class ExecutionFlowTransition
{
    /**
     * @param list<int> $routes the taken routes, as indexes into ExecutionFlow::$routes. Empty when the Run did not
     *                          move by a route of the plan: its review round is still open, or it stopped for a human.
     *                          The verdict that completes a review round takes the routes of every verdict that decided it.
     */
    public function __construct(
        public string $stageId,
        public int $attempt,
        public StageOutcome $outcome,
        public string $acceptedAt,
        public array $routes,
    ) {
    }
}
