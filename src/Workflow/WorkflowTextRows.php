<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Closure;
use voku\AgentLoop\Init\InitConfigLoader;

/**
 * The rows of a text block agent-loop wraps itself, so that a host relays them without wrapping them again: the
 * decision brief (WorkflowDecisionBrief) and the review result block (ReviewResultSummary).
 */
final class WorkflowTextRows
{
    /** The most terminal columns a wrapped row takes; a wide character counts as two. */
    public const int WIDTH = 92;

    /** Stands for a space that must not end a row. clean() escapes it, so no cleaned value holds it. */
    public const string NO_BREAK = "\x1F";

    /**
     * Owner, planner and stage text as one line: runs of whitespace become one space, a code point that only looks
     * blank counts as whitespace, and control and format characters are escaped visibly.
     */
    public static function clean(string $value): string
    {
        $value = mb_scrub($value, 'UTF-8');

        return InitConfigLoader::oneLine(trim(preg_replace('/[\s\x{115F}\x{1160}\x{2800}\x{3164}\x{FFA0}]+/u', ' ', $value) ?? $value));
    }

    /**
     * One cleaned line as rows of at most WIDTH columns; the rows after the first are indented two more spaces than
     * the line. A row ends at a space, never at a NO_BREAK.
     *
     * @param bool $splitLongWords what happens to a word wider than a row: split across rows (model-written text,
     *        which must not push later lines out of place), or kept whole on a row of its own that exceeds the width
     *        (a path, a glob or a command must stay copyable, and a split looks like a space)
     * @param int|null $limit the most rows the line may take; the rest is cut
     * @param (Closure(int): string)|null $more the mark of a cut, given the number of characters left out. The last
     *        row drops whole words, then characters, until the mark fits on it.
     * @return list<string>
     */
    public static function wrap(string $line, bool $splitLongWords = false, ?int $limit = null, ?Closure $more = null): array
    {
        $text = ltrim($line, ' ');
        $indent = substr($line, 0, strlen($line) - strlen($text));
        $width = static fn (string $row): int => mb_strwidth(str_replace(self::NO_BREAK, ' ', $row), 'UTF-8');

        // $ends[$i] is the number of characters of $text that rows 0..$i show, the spaces between them included.
        $rows = [];
        $ends = [];
        $row = $indent;
        $shown = 0;
        $close = static function () use (&$rows, &$ends, &$row, &$shown, $indent): void {
            $rows[] = $row;
            $ends[] = $shown;
            $row = $indent . '  ';
        };
        foreach (explode(' ', $text) as $index => $word) {
            // The space before every word but the first is a character of the text.
            $shown += $index === 0 ? 0 : 1;
            $fresh = trim($row) === '';
            // A word that fits on no row is split where it stands; any other word that does not fit starts a row.
            $split = $splitLongWords && $width($indent . '  ' . $word) > self::WIDTH;
            if (!$fresh && !$split && $width($row . ' ' . $word) > self::WIDTH) {
                --$shown;
                $close();
                ++$shown;
            } elseif (!$fresh) {
                $row .= ' ';
            }
            while ($split && $width($row . $word) > self::WIDTH) {
                $head = mb_strimwidth($word, 0, max(0, self::WIDTH - $width($row)), '', 'UTF-8');
                if ($head === '' && trim($row) !== '') {
                    // Nothing of the word fits behind the text of this row: the row ends before the space.
                    $row = rtrim($row, ' ');
                    --$shown;
                    $close();
                    ++$shown;

                    continue;
                }
                // A row too narrow for one character still takes it: every pass must shorten the word.
                $head = $head === '' ? mb_substr($word, 0, 1) : $head;
                $row .= $head;
                $shown += mb_strlen($head);
                $word = mb_substr($word, mb_strlen($head));
                $close();
            }
            $row .= $word;
            $shown += mb_strlen($word);
        }
        if (trim($row) !== '' || $rows === []) {
            $close();
        }

        if ($limit !== null && count($rows) > $limit) {
            $total = mb_strlen($text);
            $rows = array_slice($rows, 0, $limit);
            $last = $rows[$limit - 1];
            $end = $ends[$limit - 1];
            $mark = static fn (int $end): string => $more === null ? '' : $more($total - $end);
            while ($width($last . $mark($end)) > self::WIDTH && mb_strlen(ltrim($last)) > 1) {
                $space = strrpos(ltrim($last), ' ');
                // Without a space left on the row, the mark takes the place of its last characters.
                $kept = $space === false ? mb_substr($last, 0, -1) : substr($last, 0, strlen($last) - strlen(ltrim($last)) + $space);
                $end -= mb_strlen($last) - mb_strlen($kept);
                $last = $kept;
            }
            $rows[$limit - 1] = $last . $mark($end);
        }

        return array_values(str_replace(self::NO_BREAK, ' ', $rows));
    }
}
