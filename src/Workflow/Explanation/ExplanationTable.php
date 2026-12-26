<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow\Explanation;

use voku\AgentLoop\Init\InitConfigLoader;

/**
 * A table of an explanation as rows of text, for places that are too narrow for columns.
 *
 * @internal
 */
final readonly class ExplanationTable
{
    /** What a decision shows of a table; a larger one stays on the explanation page. */
    private const int CARD_COLUMNS = 3;
    private const int CARD_ROWS = 8;

    /** The first column of the before/after table (WorkflowExplainCommand::template()), the same word in German. */
    private const string SITUATION = 'Situation';

    /**
     * @param list<string> $columns
     * @param list<list<string>> $rows one cell per column
     */
    public function __construct(public array $columns, public array $rows)
    {
    }

    public static function of(ExplanationBlock $block): self
    {
        return new self($block->strings('columns'), $block->rows());
    }

    public function fitsCard(): bool
    {
        return count($this->columns) <= self::CARD_COLUMNS && count($this->rows) <= self::CARD_ROWS;
    }

    /**
     * Each row as its first cell, followed by its other cells with the name of their column. Cells that say the same
     * are named once ("Before = After: ..."), so a reader sees what stays as it is without comparing them. The first
     * cell has its column's name too, except the situation that a row of the before/after table is about.
     *
     * @return list<non-empty-list<string>>
     */
    public function stacked(): array
    {
        $lead = ($this->columns[0] ?? '') === self::SITUATION && count($this->columns) > 1 ? '' : ($this->columns[0] ?? '') . ': ';

        return array_map(function (array $row) use ($lead): array {
            $names = array_slice($this->columns, 1);
            $cells = array_slice($row, 1);
            $first = $lead . ($row[0] ?? '');
            if (count($cells) > 1 && count(array_unique($cells)) === 1) {
                return [$first, implode(' = ', $names) . ': ' . $cells[0]];
            }

            return [$first, ...array_map(static fn (string $name, string $cell): string => $name . ': ' . $cell, $names, $cells)];
        }, $this->rows);
    }

    /**
     * The stacked rows that an entry of a decision brief carries, each cell as one line whose control characters
     * are escaped; nothing for an entry without a table.
     *
     * @param array<array-key, mixed> $entry
     * @return array{table?: non-empty-list<non-empty-list<string>>}
     */
    public static function projected(array $entry): array
    {
        $table = [];
        foreach ((new ExplanationBlock(['rows' => $entry['table'] ?? []]))->rows() as $row) {
            if ($row !== []) {
                $table[] = array_map(InitConfigLoader::oneLine(...), $row);
            }
        }

        return $table === [] ? [] : ['table' => $table];
    }
}
