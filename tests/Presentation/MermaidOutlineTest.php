<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Presentation;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Presentation\Mermaid\MermaidSubsetValidator;

/** The text version must say what the drawing says, so a reader never depends on a picture or on Node.js. */
final class MermaidOutlineTest extends TestCase
{
    public function testFlowchartOutlineNamesEveryEdgeLabelAndGroup(): void
    {
        $diagram = (new MermaidSubsetValidator())->validate("flowchart LR\n  subgraph g [Storage]\n    b[(Store)]\n  end\n  a[Writer] -->|writes| b\n  b -.-> c[Reader]\n  d[Alone]");

        self::assertSame([
            'Writer -- writes --> Store',
            'Store -.-> Reader',
            'Alone (no connections)',
            'Group "Storage": Store',
        ], $diagram->outline);
    }

    public function testGroupWithoutOwnNodesIsRejectedBecauseTheRendererWouldDropIt(): void
    {
        $diagram = (new MermaidSubsetValidator())->validate("flowchart LR\n  a --> b\n  subgraph g [Storage]\n    b\n  end");

        self::assertFalse($diagram->isValid());
        self::assertStringContainsString('group "Storage" has no node of its own', implode(' ', $diagram->errorMessages()));
    }

    public function testStateOutlineResolvesNamesAndMarksStartAndEnd(): void
    {
        $diagram = (new MermaidSubsetValidator())->validate("stateDiagram-v2\n  [*] --> D\n  D --> R: submit\n  state \"In review\" as R\n  R --> [*]");

        self::assertContains('(start) -> D', $diagram->outline);
        self::assertContains('D -> In review: submit', $diagram->outline);
        self::assertContains('In review -> (end)', $diagram->outline);
    }

    public function testSequenceOutlineNumbersMessagesAndMarksReplies(): void
    {
        $diagram = (new MermaidSubsetValidator())->validate("sequenceDiagram\n  participant A as Alpha\n  participant B as Beta\n  A->>B: ask\n  B-->>A: answer\n  Note over A,B: done");

        self::assertSame('Participants: Alpha (A), Beta (B)', $diagram->outline[0]);
        self::assertSame('1. Alpha -> Beta: ask', $diagram->outline[1]);
        self::assertSame('2. Beta --> Alpha: answer (reply)', $diagram->outline[2]);
        self::assertStringContainsString('Note over Alpha, Beta: done', $diagram->outline[3]);
    }

    public function testChartOutlineListsTheValuesPerCategory(): void
    {
        $diagram = (new MermaidSubsetValidator())->validate("xychart-beta\n  title \"Findings\"\n  x-axis [s1, s2]\n  y-axis \"n\" 0 --> 10\n  bar [2, 5]");
        $text = implode("\n", $diagram->outline);

        self::assertStringContainsString('Findings', $text);
        self::assertStringContainsString('y-axis "n": 0 to 10', $text);
        self::assertStringContainsString('bar: s1 = 2, s2 = 5', $text);
    }
}
