<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

/** One way the frozen plan lets a Run move: the outcome of a stage and the stage it leads to. */
final readonly class ExecutionFlowRoute
{
    /**
     * @param string|null $to null for the end of the plan
     * @param bool $humanOnly whether only a human decision takes this route (the repair after a failed verify)
     */
    public function __construct(
        public string $from,
        public ?string $to,
        public StageOutcome $outcome,
        public bool $humanOnly = false,
    ) {
    }
}
