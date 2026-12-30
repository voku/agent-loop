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

    /**
     * @return array{
     *     run_id: string,
     *     profile: string,
     *     stages: list<array{id: string, kind: string, role: string|null, review_round: bool, status: string, attempt: int|null}>,
     *     routes: list<array{from: string, to: string|null, outcome: string, human_only: bool}>,
     *     transitions: list<array{stage: string, attempt: int, outcome: string, at: string, routes: list<int>}>,
     *     attention: string|null,
     *     complete: bool
     * }
     */
    public function toArray(): array
    {
        return [
            'run_id' => $this->runId,
            'profile' => $this->profile->value,
            'stages' => array_map(static fn (ExecutionFlowStage $stage): array => [
                'id' => $stage->id,
                'kind' => $stage->kind->value,
                'role' => $stage->roleId,
                'review_round' => $stage->reviewRound,
                'status' => $stage->status->value,
                'attempt' => $stage->attempt,
            ], $this->stages),
            'routes' => array_map(static fn (ExecutionFlowRoute $route): array => [
                'from' => $route->from,
                'to' => $route->to,
                'outcome' => $route->outcome->value,
                'human_only' => $route->humanOnly,
            ], $this->routes),
            'transitions' => array_map(static fn (ExecutionFlowTransition $transition): array => [
                'stage' => $transition->stageId,
                'attempt' => $transition->attempt,
                'outcome' => $transition->outcome->value,
                'at' => $transition->acceptedAt,
                'routes' => $transition->routes,
            ], $this->transitions),
            'attention' => $this->attention?->value,
            'complete' => $this->complete,
        ];
    }
}
