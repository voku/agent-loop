<?php

declare(strict_types=1);

namespace voku\AgentLoop\Analyzer;

/** Reads one output format. Many tools share a format, so a new tool rarely needs a new reader. */
interface AnalyzerOutput
{
    /** @return AnalyzerReport|null null when this is no result in this format; that is never the same as "no problems" */
    public function read(string $stdout, string $stderr, int $exitCode): ?AnalyzerReport;
}
