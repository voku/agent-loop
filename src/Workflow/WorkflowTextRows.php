<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Closure;
use voku\AgentLoop\Cli\CommandId;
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
     * The line with every space inside a command in running text replaced by NO_BREAK, so that wrap() keeps the
     * command on one row. A command is one of $named, or is `quoted`, or starts at agent-loop and one of its
     * commands and ends with the clause it stands in ("agent-loop records ..." is prose).
     *
     * @param list<string> $named commands the line names without quoting them, such as the one a warning is about
     */
    public static function bound(string $line, array $named = []): string
    {
        // One pass over the line, the longest name first: a name may start with another name or hold a quoted span.
        usort($named, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $names = implode('', array_map(static fn (string $command): string => $command === '' ? '' : preg_quote($command, '/') . '|', $named));
        $commands = implode('|', array_map(static fn (CommandId $command): string => preg_quote($command->value, '/'), CommandId::cases()));

        return preg_replace_callback(
            '/' . $names . '`[^`]*`|\bagent-loop (?:' . $commands . ')(?![^ ,;:.)])(?: [^ ]*[^ ,;:.)])*(?: [^ ]+)?/u',
            static fn (array $match): string => str_replace(' ', self::NO_BREAK, $match[0]),
            $line,
        ) ?? $line;
    }

    /**
     * One cleaned line as rows of at most $columns columns; the rows after the first are indented by $hang more than
     * the line. A row ends at a space, never at a NO_BREAK.
     *
     * @param bool $splitLongWords what happens to a word wider than a row: split across rows (model-written text,
     *        which must not push later lines out of place), or kept whole on a row of its own that exceeds the width
     *        (a path, a glob or a command must stay copyable, and a split looks like a space). A word that holds a
     *        NO_BREAK is a command and is never split.
     * @param int|null $limit the most rows the line may take; the rest is cut
     * @param (Closure(int): string)|null $more the mark of a cut, given the number of characters left out. The last
     *        row drops whole words, then characters, until the mark fits on it.
     * @param int $columns the most columns a row takes: WIDTH for every row a host relays, the terminal's width for
     *        the rows a person reads at a terminal (WorkflowDecisionTerminalRenderer)
     * @param string $hang what the rows after the first are indented by, more than the line
     * @return list<string>
     */
    public static function wrap(string $line, bool $splitLongWords = false, ?int $limit = null, ?Closure $more = null, int $columns = self::WIDTH, string $hang = '  '): array
    {
        $text = ltrim($line, ' ');
        $indent = substr($line, 0, strlen($line) - strlen($text));
        $width = static fn (string $row): int => mb_strwidth(str_replace(self::NO_BREAK, ' ', $row), 'UTF-8');

        // $ends[$i] is the number of characters of $text that rows 0..$i show, the spaces between them included.
        $rows = [];
        $ends = [];
        $row = $indent;
        $shown = 0;
        $close = static function () use (&$rows, &$ends, &$row, &$shown, $indent, $hang): void {
            $rows[] = $row;
            $ends[] = $shown;
            $row = $indent . $hang;
        };
        foreach (explode(' ', $text) as $index => $word) {
            // The space before every word but the first is a character of the text.
            $shown += $index === 0 ? 0 : 1;
            $fresh = trim($row) === '';
            // A word that fits on no row is split where it stands; any other word that does not fit starts a row.
            $split = $splitLongWords && !str_contains($word, self::NO_BREAK) && $width($indent . $hang . $word) > $columns;
            if (!$fresh && !$split && $width($row . ' ' . $word) > $columns) {
                --$shown;
                $close();
                ++$shown;
            } elseif (!$fresh) {
                $row .= ' ';
            }
            while ($split && $width($row . $word) > $columns) {
                $head = mb_strimwidth($word, 0, max(0, $columns - $width($row)), '', 'UTF-8');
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
            while ($width($last . $mark($end)) > $columns && mb_strlen(ltrim($last)) > 1) {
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

    /**
     * A line that ends in an entry, as one row of at most WIDTH columns; a longer line ends with $mark. The entry
     * starts behind the first $sign of the line (a list sign such as "+ "). The row ends at a word, as in wrap(),
     * while a word of the entry stays on it. When none would stay, for example because the entry starts with a path
     * that does not fit behind what stands before it, the row is cut inside that word instead, so it shows how the
     * entry starts.
     */
    public static function oneRow(string $line, string $sign, string $mark = ' …'): string
    {
        $row = self::wrap($line, true, 1, static fn (): string => $mark)[0];
        $at = strpos($line, $sign);
        $lead = $at === false ? '' : rtrim(substr($line, 0, $at + strlen($sign)));
        if (mb_strwidth($line, 'UTF-8') <= self::WIDTH || mb_strlen($row) > mb_strlen($lead . $mark)) {
            return $row;
        }

        return rtrim(mb_strimwidth($line, 0, self::WIDTH - mb_strwidth($mark, 'UTF-8'), '', 'UTF-8')) . $mark;
    }
}
