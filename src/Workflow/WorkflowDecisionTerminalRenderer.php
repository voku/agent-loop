<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\Presentation\MessageCatalog;

/**
 * A pending decision as a person reads it at a terminal: the entries of the brief (brief.blocks) laid out for the
 * terminal's own width, then each choice with its command.
 *
 * Presentation only. It states what the brief states and records nothing. A host or a pipe never gets it
 * (detect()): the rows a host relays stay the brief's own lines.
 */
final readonly class WorkflowDecisionTerminalRenderer
{
    /** From this width on a label stands beside its value; below it the label takes a row of its own. */
    private const int TWO_COLUMNS_FROM = 72;

    /** The widest label that still shares a row with its value. */
    private const int LABEL_COLUMNS = 28;

    /** A narrower terminal is laid out as if it had this many columns. */
    private const int MIN_COLUMNS = 20;

    private const int DEFAULT_ROWS = 24;

    private const string BOLD = '1';
    private const string DIM = '2';
    private const string YELLOW = '33';
    private const string CYAN = '36';

    public int $width;

    public function __construct(int $width, public int $height, public bool $colour)
    {
        $this->width = max(self::MIN_COLUMNS, $width);
    }

    /**
     * The terminal this process writes its text to, or null when the text goes anywhere else: to a pipe, to a file,
     * or into a buffer a caller reads.
     */
    public static function detect(): ?self
    {
        if (ob_get_level() > 0 || !defined('STDOUT') || !stream_isatty(\STDOUT)) {
            return null;
        }
        $size = PHP_OS_FAMILY !== 'Windows' && function_exists('exec') ? @exec('stty size 2>/dev/null') : false;

        return self::forEnvironment(getenv(), is_string($size) ? $size : null);
    }

    /**
     * @param array<array-key, mixed> $environment the process environment: COLUMNS and LINES win over the measured
     *        size, and a non-empty NO_COLOR or TERM=dumb turns colour off
     * @param string|null $sttySize what `stty size` printed: rows, then columns
     */
    public static function forEnvironment(array $environment, ?string $sttySize): self
    {
        $measured = preg_match('/^(\d+) (\d+)$/', trim($sttySize ?? ''), $match) === 1 ? [(int) $match[1], (int) $match[2]] : [0, 0];
        $size = static function (string $name, int $measured, int $default) use ($environment): int {
            $stated = is_string($environment[$name] ?? null) ? filter_var($environment[$name], FILTER_VALIDATE_INT) : false;

            return is_int($stated) && $stated > 0 ? $stated : ($measured > 0 ? $measured : $default);
        };

        return new self(
            $size('COLUMNS', $measured[1], WorkflowTextRows::WIDTH),
            $size('LINES', $measured[0], self::DEFAULT_ROWS),
            (!is_string($environment['NO_COLOR'] ?? null) || $environment['NO_COLOR'] === '') && ($environment['TERM'] ?? null) !== 'dumb',
        );
    }

    /**
     * @param array<array-key, mixed> $decision a projected human_decision
     * @param bool $commands false when the full card follows, which states each command itself
     * @return list<string>|null null when the brief carries no entries (a decision whose card could not be built)
     */
    public function rows(array $decision, bool $commands = true): ?array
    {
        $brief = is_array($decision['brief'] ?? null) ? $decision['brief'] : [];
        $sections = self::sections(is_array($brief['blocks'] ?? null) ? $brief['blocks'] : []);
        if ($sections === []) {
            return null;
        }
        $catalog = MessageCatalog::forLanguage(is_string($brief['language'] ?? null) ? $brief['language'] : MessageCatalog::SOURCE_LANGUAGE);
        $label = static fn (string $english): string => rtrim($catalog->text($english), ': ');
        $choices = $commands && is_array($brief['choices'] ?? null) ? self::choices($brief['choices']) : [];
        // An effect the brief states under a choice's own label prints once, with that choice.
        $stated = [];
        foreach ($sections as $index => $section) {
            $stated = [...$stated, ...array_intersect(array_column($section, 'label'), array_column($choices, 'label'))];
            $sections[$index] = array_values(array_filter($section, static fn (array $entry): bool => !in_array($entry['label'], array_column($choices, 'label'), true)));
        }
        $sections = array_values(array_filter($sections, static fn (array $section): bool => $section !== []));

        // Every label that fits shares one column, as wide as the widest of them.
        $column = 0;
        if ($this->width >= self::TWO_COLUMNS_FROM) {
            foreach (array_merge(...$sections) as $entry) {
                $width = mb_strwidth(self::title($entry), 'UTF-8');
                $column = $width <= self::LABEL_COLUMNS ? max($column, $width) : $column;
            }
            foreach ($choices as $choice) {
                $width = mb_strwidth($choice['label'], 'UTF-8');
                $column = $width <= self::LABEL_COLUMNS ? max($column, $width) : $column;
            }
        }

        $question = [];
        $goal = null;
        $rows = [];
        $choicesAt = null;
        foreach ($sections as $index => $section) {
            if ($index > 0) {
                $rows[] = '';
            }
            foreach ($section as $position => $entry) {
                if ($index === 0 && $position === 0 && $entry['label'] === $label('Decision: ')) {
                    $question = $this->styled(WorkflowTextRows::wrap('? ' . $entry['values'][0], true, null, null, $this->width, '  '), self::BOLD);
                    array_push($rows, ...$question, ...(count($section) > 1 ? [''] : []));

                    continue;
                }
                if ($entry['label'] === $label('Choices:') && $choices !== []) {
                    $choicesAt = count($rows);
                    // The brief lists a choice as "label: effect" exactly when the effects differ from decision to decision.
                    $effects = count($entry['values']) === count($choices);
                    foreach ($choices as $at => $choice) {
                        $effects = $effects && str_starts_with($entry['values'][$at] ?? '', $choice['label'] . ': ');
                    }
                    $rows[] = $this->style('› ' . $entry['label'], self::BOLD);
                    foreach ($choices as $choice) {
                        array_push($rows, ...$this->choice($choice, $effects || in_array($choice['label'], $stated, true), $column));
                    }
                    if ($position < count($section) - 1) {
                        $rows[] = '';
                    }

                    continue;
                }
                $goal ??= $entry['label'] === $label('Goal') ? $entry : null;
                array_push($rows, ...$this->entry($entry, $column, $catalog));
            }
        }

        // A card taller than the terminal has scrolled its question away by the time the choices show.
        if ($choicesAt !== null && count($rows) > $this->height) {
            array_splice($rows, $choicesAt, 0, [
                $this->style(str_repeat('─', $this->width), self::DIM),
                ...$question,
                ...WorkflowTextRows::wrap(($column === 0 ? '' : '  ') . $this->summary($decision, $catalog), true, null, null, $this->width),
                ...($goal === null ? [] : $this->field($goal['label'], WorkflowTextRows::wrap($goal['values'][0], true, 2, static fn (): string => ' …', $this->available($column), ''), $column)),
                '',
            ]);
        }

        return $rows;
    }

    /**
     * One entry of the brief: its label, then its values. A warning is a row after a warning sign, a literal value
     * (a path, a glob, a command) stays whole on one row so it can be copied, and other text wraps.
     *
     * @param array{kind: string, label: string|null, values: list<string>, literal: bool} $entry
     * @return list<string>
     */
    private function entry(array $entry, int $column, MessageCatalog $catalog): array
    {
        if ($entry['label'] === null) {
            // A sentence of its own: it takes the whole width.
            $indent = $column === 0 ? '' : '  ';

            return $entry['literal']
                ? [$indent . $this->style($entry['values'][0], self::CYAN)]
                : WorkflowTextRows::wrap($indent . $entry['values'][0], true, null, null, $this->width, '');
        }
        $warning = $entry['label'] === rtrim($catalog->text('Warning: '), ': ');
        $values = $entry['values'];
        if ($entry['kind'] === 'proof' && count($values) === 2) {
            // The brief's own sentence, without the label this layout prints beside it.
            $proof = sprintf($catalog->text('Proof: validation %s · review %s'), ...$values);
            $values = [explode(': ', $proof, 2)[1] ?? $proof];
        }
        $rows = [];
        foreach ($values as $value) {
            if ($entry['literal']) {
                $rows[] = $this->style($value, self::CYAN);

                continue;
            }
            $lead = $warning ? '⚠ ' : (count($values) > 1 ? '• ' : '');
            $wrapped = WorkflowTextRows::wrap($lead . $value, true, null, null, $this->available($column), $lead === '' ? '' : '  ');
            array_push($rows, ...($warning ? $this->styled($wrapped, self::YELLOW) : $wrapped));
        }

        return $this->field($warning ? null : self::title($entry), $rows, $column);
    }

    /**
     * One choice: its label, its command when it has one, and its effect when the brief states it or the choice has
     * no command to run.
     *
     * The command starts beside the label and continues near the left edge, so that an argument as long as a
     * Contract digest still fits an 80-column terminal.
     *
     * @param array{label: string, effect: string, command: string|null} $choice
     * @return list<string>
     */
    private function choice(array $choice, bool $effect, int $column): array
    {
        $beside = $column > 0 && mb_strwidth($choice['label'], 'UTF-8') <= $column;
        $indent = $column === 0 ? '  ' : '    ';
        $values = [];
        if ($choice['command'] !== null) {
            $columns = max(self::MIN_COLUMNS - 2, $this->width - strlen($indent)) - 2;
            // A row ends where the shell continues the command: after " \", at a space outside quotes and, when
            // both fit on one row, not between an option and its value.
            $bind = static fn (array $match): string => str_replace(' ', WorkflowTextRows::NO_BREAK, $match[0]);
            $whole = preg_replace_callback('/"[^"]*"|\'[^\']*\'/', $bind, $choice['command']) ?? $choice['command'];
            $whole = preg_replace_callback(
                '/(?<=\s)--?[\w-]+ [^-\s]\S*/',
                static fn (array $match): string => mb_strwidth($match[0], 'UTF-8') <= $columns - 2 ? $bind($match) : $match[0],
                $whole,
            ) ?? $whole;
            // The first row has the label column in front of it: unbreakable filler keeps that room free.
            $lead = $beside ? $column : 0;
            $command = WorkflowTextRows::wrap(str_repeat(WorkflowTextRows::NO_BREAK, $lead) . $whole, false, null, null, $columns, '  ');
            foreach ($command as $index => $row) {
                $row = $this->style(substr($row, $index === 0 ? $lead : 0) . ($index < count($command) - 1 ? ' \\' : ''), self::CYAN);
                $values[] = ($index === 0 && $beside ? '' : $indent) . $row;
            }
        }
        if ($choice['effect'] !== '' && ($effect || $choice['command'] === null)) {
            $prefix = $beside ? str_repeat(' ', $column + 4) : $indent;
            foreach (WorkflowTextRows::wrap($choice['effect'], true, null, null, max(self::MIN_COLUMNS - 2, $this->width - strlen($prefix)), '') as $row) {
                $values[] = ($values === [] && $beside ? '' : $prefix) . $row;
            }
        }
        if (!$beside || $values === []) {
            return [...$this->field($choice['label'], [], $column, self::BOLD), ...$values];
        }
        $first = array_shift($values);

        return ['  ' . $this->style($choice['label'], self::BOLD) . str_repeat(' ', $column - mb_strwidth($choice['label'], 'UTF-8') + 2) . $first, ...$values];
    }

    /**
     * A label and the rows of its value: side by side in the label column, or the label on a row of its own when
     * the terminal is narrow or the label is wider than the column.
     *
     * @param list<string> $rows
     * @return list<string>
     */
    private function field(?string $label, array $rows, int $column, string $style = self::DIM): array
    {
        $beside = str_repeat(' ', $column + 4);
        $width = $label === null ? 0 : mb_strwidth($label, 'UTF-8');
        if ($label !== null && $column > 0 && $width <= $column && $rows !== []) {
            $first = array_shift($rows);

            return ['  ' . $this->style($label, $style) . str_repeat(' ', $column - $width + 2) . $first, ...self::indented($rows, $beside)];
        }
        // The label on rows of its own: it wraps like any text, so a long one fits a narrow terminal.
        $indent = $column === 0 ? '' : '  ';
        $labels = $label === null ? [] : $this->styled(WorkflowTextRows::wrap($label, true, null, null, $this->width - strlen($indent), ''), $style);

        return [...self::indented($labels, $indent), ...self::indented($rows, $column === 0 ? '  ' : $beside)];
    }

    /**
     * @param list<string> $rows
     * @return list<string>
     */
    private static function indented(array $rows, string $indent): array
    {
        return array_map(static fn (string $row): string => $indent . $row, $rows);
    }

    /** The columns a value has beside the label column, or below a label on a narrow terminal. */
    private function available(int $column): int
    {
        return max(self::MIN_COLUMNS - 2, $this->width - ($column === 0 ? 2 : $column + 4));
    }

    /**
     * What is being decided, in one line: the task, the Contract revision and, for a Contract approval, how many
     * files and acceptance criteria it covers.
     *
     * @param array<array-key, mixed> $decision
     */
    private function summary(array $decision, MessageCatalog $catalog): string
    {
        $subject = is_array($decision['subject'] ?? null) ? $decision['subject'] : [];
        $card = is_array($decision['card'] ?? null) ? $decision['card'] : [];
        $parts = [$catalog->text('Task: ') . InitConfigLoader::oneLine(is_string($decision['task_id'] ?? null) ? $decision['task_id'] : '?')];
        // The card names the revision for every decision; the subject does so only for some.
        $revision = (is_array($card['subject'] ?? null) ? $card['subject']['contract_revision'] ?? null : null) ?? $subject['contract_revision'] ?? null;
        if (is_int($revision)) {
            $parts[] = sprintf($catalog->text('revision %d'), $revision);
        }
        if (($decision['type'] ?? null) === 'contract_approval') {
            $outcomes = is_array($card['proposed_outcomes'] ?? null) ? $card['proposed_outcomes'] : [];
            $parts[] = $catalog->text('May change') . ': ' . count(is_array($card['may_change'] ?? null) ? $card['may_change'] : []);
            $parts[] = $catalog->text('Acceptance criteria') . ': ' . count(is_array($outcomes['acceptance_criteria'] ?? null) ? $outcomes['acceptance_criteria'] : []);
        }

        return implode(' · ', $parts);
    }

    /** @param array{kind: string, label: string|null, values: list<string>, literal: bool} $entry */
    private static function title(array $entry): string
    {
        return ($entry['label'] ?? '') . ($entry['kind'] !== 'proof' && count($entry['values']) > 1 ? sprintf(' (%d)', count($entry['values'])) : '');
    }

    /**
     * The brief's entries with every text as one line whose control characters are escaped: no value can write a
     * terminal escape sequence, whoever built the brief.
     *
     * @param array<array-key, mixed> $blocks
     * @return list<non-empty-list<array{kind: string, label: string|null, values: non-empty-list<string>, literal: bool}>>
     */
    private static function sections(array $blocks): array
    {
        $sections = [];
        foreach ($blocks as $block) {
            $section = [];
            foreach (is_array($block) ? $block : [] as $entry) {
                $values = is_array($entry) && is_array($entry['values'] ?? null) ? array_values(array_map(InitConfigLoader::oneLine(...), array_filter($entry['values'], is_string(...)))) : [];
                if (!is_array($entry) || $values === []) {
                    continue;
                }
                $section[] = [
                    'kind' => is_string($entry['kind'] ?? null) ? $entry['kind'] : 'field',
                    'label' => is_string($entry['label'] ?? null) ? InitConfigLoader::oneLine($entry['label']) : null,
                    'values' => $values,
                    'literal' => ($entry['literal'] ?? null) === true,
                ];
            }
            if ($section !== []) {
                $sections[] = $section;
            }
        }

        return $sections;
    }

    /**
     * @param array<array-key, mixed> $choices
     * @return list<array{label: string, effect: string, command: string|null}>
     */
    private static function choices(array $choices): array
    {
        $list = [];
        foreach ($choices as $choice) {
            if (is_array($choice) && is_string($choice['label'] ?? null)) {
                $list[] = [
                    'label' => InitConfigLoader::oneLine($choice['label']),
                    'effect' => WorkflowTextRows::clean(is_string($choice['effect'] ?? null) ? $choice['effect'] : ''),
                    'command' => is_string($choice['command'] ?? null) ? InitConfigLoader::oneLine($choice['command']) : null,
                ];
            }
        }

        return $list;
    }

    /**
     * @param list<string> $rows
     * @return list<string>
     */
    private function styled(array $rows, string $code): array
    {
        return array_map(fn (string $row): string => $this->style($row, $code), $rows);
    }

    private function style(string $text, string $code): string
    {
        return $this->colour && $text !== '' ? "\033[" . $code . 'm' . $text . "\033[0m" : $text;
    }
}
