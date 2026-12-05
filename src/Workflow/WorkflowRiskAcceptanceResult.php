<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use voku\AgentLoop\Run\RunVerificationReceipt;

/**
 * A risk acceptance that closed the governed Run, with what the board did on that close.
 *
 * The board result is reported, never routed: a card the board refused leaves the Run closed,
 * and its repair action (if any) is a step for the caller to show or run.
 */
final readonly class WorkflowRiskAcceptanceResult
{
    public function __construct(
        public RunVerificationReceipt $receipt,
        public ?KanbanLaneSyncResult $board,
    ) {
    }
}
