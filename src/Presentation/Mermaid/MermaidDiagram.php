<?php

declare(strict_types=1);

namespace voku\AgentLoop\Presentation\Mermaid;

/**
 * Result of checking one Mermaid source against the rendered subset.
 *
 * A diagram is rendered only when it is valid; otherwise callers show its
 * source and the reasons. The outline is a deterministic text rendering of
 * the same parse, so a reader never depends on a picture (or on Node.js).
 */
final readonly class MermaidDiagram
{
    public const string FLOWCHART = 'flowchart';
    public const string STATE = 'state';
    public const string SEQUENCE = 'sequence';
    public const string XYCHART = 'xychart';

    /**
     * @param list<array{line: int, reason: string}> $errors
     * @param list<string> $outline
     * @param string|null $terminalCaveat why a Unicode terminal drawing would misrepresent this diagram, if it would
     */
    public function __construct(
        public ?string $type,
        public string $source,
        public array $errors,
        public array $outline,
        public int $nodeCount,
        public ?string $terminalCaveat = null,
    ) {
    }

    public function isValid(): bool
    {
        return $this->errors === [];
    }

    /** @return list<string> one "line N: reason" string per error */
    public function errorMessages(): array
    {
        return array_map(
            static fn (array $error): string => ($error['line'] > 0 ? 'line ' . $error['line'] . ': ' : '') . $error['reason'],
            $this->errors,
        );
    }
}
