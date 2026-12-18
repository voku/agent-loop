<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use voku\AgentLoop\Presentation\Mermaid\MermaidDiagram;

/**
 * The Run history RunHistoryDiagram derives, in two forms: its columns, arrows and note, which RunHistorySvg draws,
 * and the same content as a validated Mermaid source with its text outline. Presentation only.
 */
final readonly class RunHistory
{
    /**
     * @param list<string> $columns column labels: the plan's stages in plan order, then the end of the plan when an
     *                              arrow or the note points there
     * @param list<array{from: int, to: int, label: string}> $arrows indexes into $columns, in the order agent-loop
     *                                                               accepted the results
     */
    public function __construct(
        public MermaidDiagram $diagram,
        public array $columns,
        public array $arrows,
        public int $noteColumn,
        public string $note,
    ) {
    }
}
