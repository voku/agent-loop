<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

/**
 * Draws a RunHistory as a static inline SVG: one column per stage with a dashed lifeline, one row per accepted result
 * with an arrow from its stage to the stage the plan routes it to (a loop back into the same column for an outcome
 * the plan routes nowhere), and the note at the bottom of its column.
 *
 * The drawing is built from the structured history, never by parsing Mermaid, and needs no script and no inline
 * style: shapes carry classes the review stylesheet colours, with currentColor attributes as the fallback. Every text
 * is escaped. The same history and title give the same bytes.
 */
final readonly class RunHistorySvg
{
    private const int CHAR_WIDTH = 7;
    private const int HEADER_TOP = 8;
    private const int HEADER_HEIGHT = 28;
    private const int ROW_HEIGHT = 34;
    private const int NOTE_HEIGHT = 26;

    public function draw(RunHistory $history, string $title): string
    {
        $columnWidth = 120;
        foreach ($history->columns as $label) {
            $columnWidth = max($columnWidth, self::textWidth($label) + 28);
        }
        foreach ($history->arrows as $arrow) {
            $columnWidth = max($columnWidth, self::textWidth($arrow['label']) + 24);
        }
        $center = static fn (int $column): int => intdiv($columnWidth, 2) + $column * $columnWidth;

        $firstRow = self::HEADER_TOP + self::HEADER_HEIGHT + self::ROW_HEIGHT;
        $noteTop = $firstRow + (count($history->arrows) - 1) * self::ROW_HEIGHT + 22;
        $noteWidth = max($columnWidth - 16, self::textWidth($history->note) + 20);
        $noteLeft = $center($history->noteColumn) - intdiv($noteWidth, 2);
        // The note stays centred under its column: a note wider than the space left of it shifts the whole drawing.
        $shift = max(0, 4 - $noteLeft);
        $width = $shift + max(count($history->columns) * $columnWidth, $noteLeft + $noteWidth + 4);
        $height = $noteTop + self::NOTE_HEIGHT + 12;

        $svg = sprintf(
            '<svg class="run-history" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 %1$d %2$d" width="%1$d" height="%2$d" font-size="12" role="img" aria-labelledby="run-history-title">'
            . '<title id="run-history-title">%3$s</title>%4$s',
            $width,
            $height,
            self::escape($title),
            $shift === 0 ? '' : sprintf('<g transform="translate(%d 0)">', $shift),
        );

        foreach ($history->columns as $column => $label) {
            $x = $center($column);
            $svg .= sprintf(
                '<line class="lifeline" x1="%1$d" y1="%2$d" x2="%1$d" y2="%3$d" stroke="currentColor" stroke-dasharray="4 4"/>'
                . '<rect class="column" x="%4$d" y="%5$d" width="%6$d" height="%7$d" rx="6" fill="none" stroke="currentColor"/>'
                . '<text class="column-label" x="%1$d" y="%8$d" text-anchor="middle" fill="currentColor">%9$s</text>',
                $x,
                self::HEADER_TOP + self::HEADER_HEIGHT,
                $height - 4,
                $x - intdiv($columnWidth - 16, 2),
                self::HEADER_TOP,
                $columnWidth - 16,
                self::HEADER_HEIGHT,
                self::HEADER_TOP + 18,
                self::escape($label),
            );
        }

        foreach ($history->arrows as $row => $arrow) {
            $y = $firstRow + $row * self::ROW_HEIGHT;
            $from = $center($arrow['from']);
            if ($arrow['from'] === $arrow['to']) {
                // An outcome the plan routes nowhere: out of the column and back into it.
                $svg .= sprintf(
                    '<path class="arrow" d="M %1$d %2$d h 24 v 12 h -22" fill="none" stroke="currentColor"/>'
                    . '<polygon class="arrow-head" points="%1$d,%3$d %4$d,%5$d %4$d,%6$d" fill="currentColor"/>'
                    . '<text class="arrow-label" x="%7$d" y="%8$d" text-anchor="middle" fill="currentColor">%9$s</text>',
                    $from,
                    $y,
                    $y + 12,
                    $from + 8,
                    $y + 8,
                    $y + 16,
                    $from + 12,
                    $y - 6,
                    self::escape($arrow['label']),
                );

                continue;
            }

            $to = $center($arrow['to']);
            $back = $to < $from ? -1 : 1;
            $svg .= sprintf(
                '<path class="arrow" d="M %1$d %2$d H %3$d" fill="none" stroke="currentColor"/>'
                . '<polygon class="arrow-head" points="%4$d,%2$d %5$d,%6$d %5$d,%7$d" fill="currentColor"/>'
                . '<text class="arrow-label" x="%8$d" y="%9$d" text-anchor="middle" fill="currentColor">%10$s</text>',
                $from,
                $y,
                $to - 2 * $back,
                $to,
                $to - 9 * $back,
                $y - 4,
                $y + 4,
                intdiv($from + $to, 2),
                $y - 6,
                self::escape($arrow['label']),
            );
        }

        return $svg . sprintf(
            '<rect class="note" x="%1$d" y="%2$d" width="%3$d" height="%4$d" rx="4" fill="none" stroke="currentColor"/>'
            . '<text class="note-label" x="%5$d" y="%6$d" text-anchor="middle" fill="currentColor">%7$s</text>%8$s</svg>',
            $noteLeft,
            $noteTop,
            $noteWidth,
            self::NOTE_HEIGHT,
            $noteLeft + intdiv($noteWidth, 2),
            $noteTop + 17,
            self::escape($history->note),
            $shift === 0 ? '' : '</g>',
        );
    }

    /** An estimate in pixels: display width counts a wide East Asian character as two. */
    private static function textWidth(string $text): int
    {
        return mb_strwidth($text, 'UTF-8') * self::CHAR_WIDTH;
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
