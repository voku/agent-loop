<?php

declare(strict_types=1);

namespace voku\AgentLoop\Analyzer;

/** One tool of the project that finds problems in code: how it is called and how its output reads. */
final readonly class Analyzer
{
    /** Named in init.json, or found by the files the project already has. */
    public const string CONFIGURED = 'configured';
    public const string DETECTED = 'detected';

    /**
     * @param non-empty-list<string> $command arguments, never a shell line
     * @param string $directory where it runs, below the checkout; `.` is the checkout itself
     * @param string|null $problem why it cannot be run as found; the person has to name the command
     */
    public function __construct(
        public string $name,
        public array $command,
        public string $directory,
        public AnalyzerFormat $format,
        public string $source,
        public ?string $problem = null,
        /** Ends with 0 whatever it finds, so as a check of a task it would always pass. */
        public bool $onlyAdvises = false,
    ) {
    }

    /** The directory inside $workspace, without a trailing `/.`. */
    public function directoryIn(string $workspace): string
    {
        return $this->directory === '.' ? $workspace : $workspace . '/' . $this->directory;
    }
}
