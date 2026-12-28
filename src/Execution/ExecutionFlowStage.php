<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

final readonly class ExecutionFlowStage
{
    /**
     * @param int|null $attempt the attempt a result of this stage must carry now; null when it cannot take one
     */
    public function __construct(
        public string $id,
        public ExecutionStageKind $kind,
        public ?string $roleId,
        public bool $reviewRound,
        public ExecutionFlowStageStatus $status,
        public ?int $attempt,
    ) {
    }
}
