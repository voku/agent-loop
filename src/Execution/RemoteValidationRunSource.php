<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

/** Reads a finished remote CI run by the URL a human names (#1602). */
interface RemoteValidationRunSource
{
    /** @throws \RuntimeException when the run cannot be read or the URL names no run of a supported provider */
    public function find(string $runUrl): RemoteValidationRun;
}
