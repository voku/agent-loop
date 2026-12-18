<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

final readonly class ExecutionProjection
{
    /**
     * @param list<HandoffEnvelope> $handoffs
     * @param array<string, int> $openReviewStages the review-round stages that have no verdict in the open round yet,
     *                                             in plan order, each with the attempt its result must carry; the
     *                                             current stage is the first of them, and the list is empty when no
     *                                             round is open or the Run waits for Attention
     */
    public function __construct(
        public string $taskId,
        public string $runId,
        public int $contractRevision,
        public ExecutionProfileName $profile,
        public string $executionPlanDigest,
        public ?string $currentStageId,
        public int $currentAttempt,
        public ?AttentionRequest $attention,
        public array $handoffs,
        public string $candidateRevision,
        public array $openReviewStages = [],
    ) {
    }

    /** The attempt a result for `$stageId` must carry now, or null when that stage cannot take a result. */
    public function attemptOf(string $stageId): ?int
    {
        return $stageId === $this->currentStageId ? $this->currentAttempt : ($this->openReviewStages[$stageId] ?? null);
    }

    public function complete(): bool
    {
        return $this->currentStageId === null && $this->attention === null;
    }
}
