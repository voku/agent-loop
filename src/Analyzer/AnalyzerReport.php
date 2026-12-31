<?php

declare(strict_types=1);

namespace voku\AgentLoop\Analyzer;

/** What the output of one run says. */
final readonly class AnalyzerReport
{
    /**
     * @param list<Problem> $problems
     * @param list<string> $general problems that belong to no file
     * @param string|null $incomplete why the analyzer did not look at everything, when it says so
     */
    public function __construct(
        public array $problems,
        public array $general = [],
        public ?string $incomplete = null,
    ) {
    }
}
