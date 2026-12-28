<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

/**
 * The frozen execution plan of a Run as a graph, beside what the Run did with it. `$routes` is what the plan allows,
 * `$transitions` what agent-loop accepted; a route is executed only when a transition names it.
 *
 * For display. It records nothing and grants nothing.
 */
final readonly class ExecutionFlow
{
    /**
     * @param list<ExecutionFlowStage> $stages in plan order
     * @param list<ExecutionFlowRoute> $routes
     * @param list<ExecutionFlowTransition> $transitions in the order agent-loop accepted the results
     * @param bool $complete whether the Run is at the end of the plan
     */
    public function __construct(
        public string $taskId,
        public string $runId,
        public ExecutionProfileName $profile,
        public string $executionPlanDigest,
        public array $stages,
        public array $routes,
        public array $transitions,
        public ?AttentionKind $attention,
        public bool $complete,
    ) {
    }
}
