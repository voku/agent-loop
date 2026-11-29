<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

enum ExecutionEvidenceKind: string
{
    case ARTIFACT = 'artifact';
    case CANDIDATE = 'candidate';
    case VALIDATION = 'validation';
    /**
     * A declared validation command that was not executed again because an earlier passing VALIDATION claim of the
     * same Run proved every identity equal; the claim names that source claim. It is accepted wherever VALIDATION is.
     */
    case VALIDATION_REUSED = 'validation_reused';
    case CONSISTENCY = 'consistency';
}
