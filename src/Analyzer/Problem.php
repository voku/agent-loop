<?php

declare(strict_types=1);

namespace voku\AgentLoop\Analyzer;

/** One thing an analyzer says about a file, as it printed it. */
final readonly class Problem
{
    public const string ERROR = 'error';
    public const string WARNING = 'warning';

    /**
     * @param string $file the path as printed
     * @param int|null $line from 1; null when it is about the whole file
     * @param string|null $rule the analyzer's own name for this kind of problem
     */
    public function __construct(
        public string $file,
        public ?int $line,
        public string $text,
        public string $severity = self::ERROR,
        public ?string $rule = null,
        public ?string $tip = null,
    ) {
    }
}
