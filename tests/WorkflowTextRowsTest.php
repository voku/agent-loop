<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Workflow\WorkflowTextRows;

/**
 * The rows of the decision brief and the review result block: one wrap for both, so a host relays either
 * without wrapping it again.
 *
 * @internal
 */
final class WorkflowTextRowsTest extends TestCase
{
    public function testARowEndsAtASpaceAndTheRowsAfterTheFirstAreIndentedTwoMoreSpaces(): void
    {
        $rows = WorkflowTextRows::wrap('  ' . trim(str_repeat('word ', 40)));

        self::assertCount(3, $rows);
        self::assertStringStartsWith('  word', $rows[0]);
        self::assertStringStartsWith('    word', $rows[1]);
        self::assertSame(trim(str_repeat('word ', 40)), implode(' ', array_map(ltrim(...), $rows)));
        foreach ($rows as $row) {
            self::assertLessThanOrEqual(WorkflowTextRows::WIDTH, mb_strwidth($row));
            self::assertSame(rtrim($row), $row);
        }
        self::assertSame([''], WorkflowTextRows::wrap(''));
        self::assertSame(['  '], WorkflowTextRows::wrap('  '));
    }

    public function testAWordWiderThanARowStaysWholeUnlessTheCallerLetsItBeSplit(): void
    {
        $path = 'src/' . str_repeat('Directory/', 12) . 'File.php';
        self::assertSame(['Scope: +', '  ' . $path], WorkflowTextRows::wrap('Scope: + ' . $path), 'a path stays copyable');
        // A space that must not end a row keeps a command whole, and prints as a space.
        $command = 'agent-loop workflow approve DEMO-1 --revision 2 --by <named-actor> --recorded-by <agent> --explanation <ref>';
        self::assertSame(['Then run', '  ' . $command], WorkflowTextRows::wrap('Then run ' . str_replace(' ', WorkflowTextRows::NO_BREAK, $command)));

        $rows = WorkflowTextRows::wrap('  Summary: see ' . $path . ' and the rest', true);
        self::assertSame('  Summary: see ' . mb_substr($path, 0, WorkflowTextRows::WIDTH - 15), $rows[0], 'the split starts on the row the word stands on');
        self::assertSame('Summary: see ' . $path . ' and the rest', implode('', array_map(ltrim(...), array_slice($rows, 0, -1))) . ltrim($rows[array_key_last($rows)]));
        foreach ($rows as $row) {
            self::assertLessThanOrEqual(WorkflowTextRows::WIDTH, mb_strwidth($row));
        }
    }

    public function testAWideCharacterCountsAsTwoColumns(): void
    {
        $text = str_repeat('検証結果は問題ありません。', 20);

        $rows = WorkflowTextRows::wrap('  - ' . $text, true);

        self::assertSame('- ' . $text, implode('', array_map(ltrim(...), $rows)));
        self::assertGreaterThan(5, count($rows));
        foreach ($rows as $row) {
            self::assertLessThanOrEqual(WorkflowTextRows::WIDTH, mb_strwidth($row), $row);
        }
        // Without the split the text takes one row, as wide as it is: the caller chose to keep a word whole.
        self::assertCount(2, WorkflowTextRows::wrap('  - ' . $text));
    }

    public function testACutKeepsTheRowLimitAndItsMarkCountsTheCharactersLeftOut(): void
    {
        $mark = static fn (int $hidden): string => ' … (+' . $hidden . ' characters)';
        foreach ([
            'words' => trim(str_repeat('The reviewer wrote a long sentence about the candidate. ', 12)),
            'no space' => str_repeat('0123456789', 300),
            'wide' => str_repeat('検証', 700),
            'a long word last' => 'short words first and then ' . str_repeat('x', 400),
        ] as $name => $text) {
            $rows = WorkflowTextRows::wrap('  ' . $text, true, 3, $mark);

            self::assertCount(3, $rows, $name);
            foreach ($rows as $row) {
                self::assertLessThanOrEqual(WorkflowTextRows::WIDTH, mb_strwidth($row), $name . ': ' . $row);
            }
            if (preg_match('/ … \(\+(\d+) characters\)$/', $rows[2], $match) !== 1) {
                self::fail($name . ': ' . $rows[2]);
            }
            // Without its spaces the shown text is the start of the text, and the mark counts the rest.
            $shown = str_replace(' ', '', mb_substr(implode('', array_map(ltrim(...), $rows)), 0, -mb_strlen($match[0])));
            for ($length = 0, $seen = 0; $seen < mb_strlen($shown); ++$length) {
                $seen += mb_substr($text, $length, 1) === ' ' ? 0 : 1;
            }
            self::assertSame(str_replace(' ', '', mb_substr($text, 0, $length)), $shown, $name);
            self::assertSame(mb_strlen($text) - $length, (int) $match[1], $name);
        }

        self::assertSame(['short enough'], WorkflowTextRows::wrap('short enough', true, 3, $mark), 'text within the limit carries no mark');
    }

    public function testOneRowReturnsALineThatFitsUnchanged(): void
    {
        self::assertSame('    + a short entry', WorkflowTextRows::oneRow('    + a short entry', '+ '));

        $full = '    + ' . str_repeat('x', WorkflowTextRows::WIDTH - 6);
        self::assertSame($full, WorkflowTextRows::oneRow($full, '+ '), 'a line as wide as the row fits');
    }

    public function testOneRowEndsALongerLineAtAWordFollowedByTheMark(): void
    {
        $line = '    + ' . trim(str_repeat('word ', 30));

        $row = WorkflowTextRows::oneRow($line, '+ ');

        self::assertSame('    + ' . trim(str_repeat('word ', 17)) . ' …', $row);
        self::assertSame(WorkflowTextRows::WIDTH, mb_strwidth($row), 'an eighteenth word would not fit before the mark');
        self::assertSame('    + ' . trim(str_repeat('word ', 16)) . ' (more)', WorkflowTextRows::oneRow($line, '+ ', ' (more)'));
        // One word of the entry fits, so the row ends at it and the word behind it is not cut.
        self::assertSame('    + see …', WorkflowTextRows::oneRow('    + see src/' . str_repeat('Folder/', 20) . 'File.php', '+ '));
    }

    public function testOneRowCutsInsideAFirstWordThatDoesNotFitAndMarksIt(): void
    {
        $path = 'src/' . str_repeat('Folder/', 20) . 'File.php';

        $row = WorkflowTextRows::oneRow('    + ' . $path . ' and the rest', '+ ');

        // Not "    + …": the row shows how the entry starts.
        self::assertSame('    + ' . substr($path, 0, WorkflowTextRows::WIDTH - 8) . ' …', $row);
        self::assertStringEndsWith('/Fol …', $row);
        self::assertSame(WorkflowTextRows::WIDTH, mb_strwidth($row));
    }

    public function testCleanedTextIsOneLineWithoutACharacterThatOnlyLooksBlank(): void
    {
        // U+2800 and the Hangul fillers are no whitespace to a terminal's line wrap, but look like it.
        self::assertSame('a b c d e f', WorkflowTextRows::clean("  a\n\nb\t c\u{2800}\u{2800}d\u{3164}e\u{115F}\u{1160}\u{FFA0}f "));
        self::assertSame('red\u001b[31m and \u202e reversed', WorkflowTextRows::clean("red\e[31m and \u{202E} reversed"));
        self::assertSame('kept \u001f whole', WorkflowTextRows::clean('kept ' . WorkflowTextRows::NO_BREAK . ' whole'), 'no cleaned value holds the no-break mark');
    }
}
