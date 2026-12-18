<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Presentation\Mermaid\MermaidSubsetValidator;
use voku\AgentLoop\Workflow\RunHistory;
use voku\AgentLoop\Workflow\RunHistorySvg;

final class RunHistorySvgTest extends TestCase
{
    public function testEveryColumnArrowAndTheNoteAreDrawnEscapedWithoutScriptOrInlineStyle(): void
    {
        $history = self::history(
            ['build', 'verify<x>', 'end of the plan'],
            [
                ['from' => 0, 'to' => 1, 'label' => 'completed'],
                ['from' => 1, 'to' => 1, 'label' => 'failed"&'],
                ['from' => 1, 'to' => 0, 'label' => 'changes_required'],
                ['from' => 0, 'to' => 2, 'label' => 'pass'],
            ],
            2,
            'Run is here: <the plan> is complete',
        );

        $svg = (new RunHistorySvg())->draw($history, 'Run <history>');

        self::assertStringStartsWith('<svg class="run-history" xmlns="http://www.w3.org/2000/svg" ', $svg);
        self::assertStringEndsWith('</svg>', $svg);
        self::assertStringContainsString('role="img" aria-labelledby="run-history-title"><title id="run-history-title">Run &lt;history&gt;</title>', $svg);
        foreach (['build', 'verify&lt;x&gt;', 'end of the plan', 'completed', 'failed&quot;&amp;', 'changes_required', 'pass', 'Run is here: &lt;the plan&gt; is complete'] as $text) {
            self::assertStringContainsString('>' . $text . '</text>', $svg);
        }
        self::assertSame(3, substr_count($svg, '<rect class="column"'));
        self::assertSame(3, substr_count($svg, '<line class="lifeline"'));
        self::assertSame(4, substr_count($svg, '<path class="arrow"'));
        self::assertSame(4, substr_count($svg, '<polygon class="arrow-head"'));
        // An outcome the plan routes nowhere loops out of its column and back into it.
        self::assertSame(1, substr_count($svg, ' h 24 v 12 h -22"'));
        self::assertSame(1, substr_count($svg, '<rect class="note"'));
        self::assertStringNotContainsString('<script', $svg);
        self::assertStringNotContainsString('<style', $svg);
        self::assertStringNotContainsString(' style=', $svg);
        self::assertStringNotContainsString('<x>', $svg);

        self::assertSame($svg, (new RunHistorySvg())->draw($history, 'Run <history>'));
    }

    public function testColumnsWidenForALongStageIdOrOutcomeAndTheNoteStaysInside(): void
    {
        $short = (new RunHistorySvg())->draw(self::history(['a', 'b'], [['from' => 0, 'to' => 1, 'label' => 'ok']], 0, 'n'), 'Run history');
        $long = (new RunHistorySvg())->draw(self::history([str_repeat('s', 40), 'b'], [['from' => 0, 'to' => 1, 'label' => 'ok']], 0, 'n'), 'Run history');
        $note = (new RunHistorySvg())->draw(self::history(['a', 'b'], [['from' => 0, 'to' => 1, 'label' => 'ok']], 0, str_repeat('n', 80)), 'Run history');

        self::assertSame(240, self::width($short));
        self::assertSame(2 * (40 * 7 + 28), self::width($long));
        self::assertSame(80 * 7 + 20 + 8, self::width($note));
        self::assertMatchesRegularExpression('/<rect class="note" x="4" /', $note);
    }

    /**
     * @param list<string> $columns
     * @param list<array{from: int, to: int, label: string}> $arrows
     */
    private static function history(array $columns, array $arrows, int $noteColumn, string $note): RunHistory
    {
        $diagram = (new MermaidSubsetValidator())->validate("sequenceDiagram\n    participant s1 as a\n    s1 ->> s1: x\n    Note over s1: n\n");
        self::assertTrue($diagram->isValid());

        return new RunHistory($diagram, $columns, $arrows, $noteColumn, $note);
    }

    private static function width(string $svg): int
    {
        if (preg_match('/ width="(\d+)"/', $svg, $match) !== 1) {
            self::fail('The drawing has no width.');
        }

        return (int) $match[1];
    }
}
