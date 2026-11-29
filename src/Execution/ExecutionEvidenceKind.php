<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

enum ExecutionEvidenceKind: string
{
    case ARTIFACT = 'artifact';
    case CANDIDATE = 'candidate';
    case VALIDATION = 'validation';
    case CONSISTENCY = 'consistency';
    /** A candidate-validation command passed in place; its digest binds the whole tree and the environment after it. */
    case VALIDATION_IDENTITY = 'validation_identity';
    /** verify did not execute a command; its source names the validation_identity receipt it reused. */
    case REUSED_VALIDATION = 'reused_validation';
}
