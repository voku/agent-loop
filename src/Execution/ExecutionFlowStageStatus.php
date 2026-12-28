<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

enum ExecutionFlowStageStatus: string
{
    /** Its latest result still counts: the Run has passed it, or it has its verdict in the open review round. */
    case DONE = 'done';
    /** It can take a result now. Several stages of an open review round are current at once. */
    case CURRENT = 'current';
    /** The Run stopped at it and waits for a human. */
    case WAITING = 'waiting';
    /** The Run has not reached it, or has to reach it again after a rework. */
    case PENDING = 'pending';
}
