<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow\Explanation;

/**
 * Field-level validation of decision explanation documents.
 *
 * Unknown fields are refused (except "_"-prefixed guide fields that
 * "--template" prints), so a typo cannot silently drop content. Strings may
 * not carry control or bidirectional-override characters.
 *
 * @internal
 */
final class ExplanationReader
{
    private const string ID = '/\A[a-z][a-z0-9_-]{0,39}\z/';
    private const int MAX_STATEMENT = 1000;
    private const int MAX_LABEL = 120;

    /** @var list<string> */
    private array $errors;

    /** @param list<string> $errors */
    public function __construct(array &$errors)
    {
        $this->errors = &$errors;
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>|null
     */
    public function block(string $kind, array $raw, string $path): ?array
    {
        $before = count($this->errors);
        $block = match ($kind) {
            'text' => $this->shape($raw, $path, ['title'], ['body' => fn () => $this->string($raw, 'body', $path, DecisionExplanation::MAX_TEXT, true, true)]),
            'facts' => $this->shape($raw, $path, ['title'], ['items' => fn () => $this->items($raw, $path, 1, DecisionExplanation::MAX_ITEMS, fn (array $item, string $at): array => [
                'statement' => $this->string($item, 'statement', $at, self::MAX_STATEMENT, true),
                'basis' => $this->choice($item, 'basis', $at, DecisionExplanation::FACT_BASES),
                'evidence' => $this->evidence($item, $at, 1),
            ], ['statement', 'basis', 'evidence'])]),
            'assumptions' => $this->shape($raw, $path, ['title'], ['items' => fn () => $this->items($raw, $path, 1, DecisionExplanation::MAX_ITEMS, fn (array $item, string $at): array => [
                'statement' => $this->string($item, 'statement', $at, self::MAX_STATEMENT, true),
                'evidence' => $this->evidence($item, $at, 0),
            ], ['statement', 'evidence'])]),
            'unknowns' => $this->shape($raw, $path, ['title'], ['items' => fn () => $this->items($raw, $path, 1, DecisionExplanation::MAX_ITEMS, fn (array $item, string $at): array => [
                'statement' => $this->string($item, 'statement', $at, self::MAX_STATEMENT, true),
                'blocking' => $this->boolean($item, 'blocking', $at),
            ], ['statement', 'blocking'])]),
            'diagram' => $this->shape($raw, $path, ['caption'], [
                'title' => fn () => $this->string($raw, 'title', $path, 200, true),
                'mermaid' => fn () => $this->string($raw, 'mermaid', $path, 8192, true, true),
                'evidence' => fn () => $this->evidence($raw, $path, 0),
            ]),
            'alternatives' => $this->shape($raw, $path, ['title'], ['items' => fn () => $this->alternatives($raw, $path)]),
            'table' => $this->shape($raw, $path, [], [
                'title' => fn () => $this->string($raw, 'title', $path, 200, true),
                'columns' => fn () => $this->stringList($raw, 'columns', $path, 1, 8, self::MAX_LABEL),
                'rows' => fn () => $this->rows($raw, $path),
            ]),
            'preference' => $this->shape($raw, $path, [], [
                'alternative' => fn () => $this->id($raw, 'alternative', $path),
                'reason' => fn () => $this->string($raw, 'reason', $path, self::MAX_STATEMENT, true, true),
                'evidence' => fn () => $this->evidence($raw, $path, 1),
            ]),
            default => null,
        };

        return count($this->errors) === $before ? $block : null;
    }

    /**
     * @param array<array-key, mixed> $data decoded JSON: a numeric name such as "7" arrives as an int key
     * @param list<string> $allowed
     */
    public function onlyKeys(array $data, array $allowed, string $path): void
    {
        foreach (array_keys($data) as $key) {
            $name = is_int($key) ? strval($key) : $key;
            if (!in_array($name, $allowed, true) && !str_starts_with($name, '_')) {
                // The name is untrusted: quote it with every non-ASCII and control character escaped, so hidden characters are visible.
                $this->errors[] = ($path === '' ? '' : $path . '.') . json_encode($name, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . ': unknown field';
            }
        }
    }

    /** @param array<string, mixed> $data */
    public function string(array $data, string $key, string $path, int $max, bool $required, bool $multiline = false): ?string
    {
        return $this->value($data[$key] ?? null, ($path === '' ? '' : $path . '.') . $key, $max, $required, $multiline);
    }

    /** Validates one string value reported at the exact path $at. */
    private function value(mixed $value, string $at, int $max, bool $required, bool $multiline = false): ?string
    {
        if ($value === null) {
            if ($required) {
                $this->errors[] = $at . ': is required';
            }

            return null;
        }
        if (!is_string($value) || trim($value) === '') {
            $this->errors[] = $at . ': must be a non-empty string';

            return null;
        }
        if (mb_strlen($value, 'UTF-8') > $max) {
            $this->errors[] = $at . ': is longer than ' . $max . ' characters';

            return null;
        }
        $controls = $multiline
            ? '/[\x{0000}-\x{0008}\x{000B}-\x{001F}\x{007F}-\x{009F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u'
            : '/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';
        if (!mb_check_encoding($value, 'UTF-8') || preg_match($controls, $value) === 1) {
            $this->errors[] = $at . ': contains control characters' . ($multiline ? '' : ' or line breaks');

            return null;
        }

        return $multiline ? str_replace(["\r\n", "\r"], "\n", $value) : trim($value);
    }

    /**
     * @param array<string, mixed> $raw
     * @param list<string> $optional optional short-text fields
     * @param array<string, callable(): mixed> $required
     * @return array<string, mixed>
     */
    private function shape(array $raw, string $path, array $optional, array $required): array
    {
        $this->onlyKeys($raw, array_merge(['kind'], $optional, array_keys($required)), $path);
        $block = ['kind' => $raw['kind']];
        foreach ($optional as $key) {
            $block[$key] = $this->string($raw, $key, $path, $key === 'caption' ? 600 : 200, false);
        }
        foreach ($required as $key => $read) {
            $block[$key] = $read();
        }

        return $block;
    }

    /**
     * @param array<string, mixed> $raw
     * @param callable(array<string, mixed>, string): array<string, mixed> $read
     * @param list<string> $keys
     * @return list<array<string, mixed>>
     */
    private function items(array $raw, string $path, int $min, int $max, callable $read, array $keys): array
    {
        $items = $raw['items'] ?? null;
        if (!is_array($items) || !array_is_list($items) || count($items) < $min || count($items) > $max) {
            $this->errors[] = $path . '.items: must be a list of ' . $min . ' to ' . $max . ' entries';

            return [];
        }
        $result = [];
        foreach ($items as $index => $item) {
            $at = $path . '.items[' . $index . ']';
            if (!is_array($item) || array_is_list($item)) {
                $this->errors[] = $at . ': must be an object';
                continue;
            }
            /** @var array<string, mixed> $item */
            $this->onlyKeys($item, $keys, $at);
            $result[] = $read($item, $at);
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $raw
     * @return list<array<string, mixed>>
     */
    private function alternatives(array $raw, string $path): array
    {
        $items = $this->items($raw, $path, 2, 8, fn (array $item, string $at): array => [
            'id' => $this->id($item, 'id', $at),
            'label' => $this->string($item, 'label', $at, self::MAX_LABEL, true),
            'summary' => $this->string($item, 'summary', $at, self::MAX_STATEMENT, true, true),
            'consequences' => $this->stringList($item, 'consequences', $at, 0, 10, DecisionExplanation::MAX_SHORT),
            'evidence' => $this->evidence($item, $at, 0),
        ], ['id', 'label', 'summary', 'consequences', 'evidence']);
        $ids = array_column($items, 'id');
        if (count($ids) !== count(array_unique($ids))) {
            $this->errors[] = $path . '.items: alternative ids must be unique';
        }

        return $items;
    }

    /**
     * @param array<string, mixed> $raw
     * @return list<list<string>>
     */
    private function rows(array $raw, string $path): array
    {
        $rows = $raw['rows'] ?? null;
        $columns = $raw['columns'] ?? null;
        $width = is_array($columns) ? count($columns) : 0;
        if (!is_array($rows) || !array_is_list($rows) || $rows === [] || count($rows) > 50) {
            $this->errors[] = $path . '.rows: must be a list of 1 to 50 rows';

            return [];
        }
        $result = [];
        foreach ($rows as $index => $row) {
            $at = $path . '.rows[' . $index . ']';
            if (!is_array($row) || !array_is_list($row) || count($row) !== $width) {
                $this->errors[] = $at . ': must be a list with one cell per column';
                continue;
            }
            $cells = [];
            foreach ($row as $cellIndex => $cell) {
                $cells[] = $this->value($cell, $at . '[' . $cellIndex . ']', DecisionExplanation::MAX_SHORT, true) ?? '';
            }
            $result[] = $cells;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private function evidence(array $data, string $path, int $min): array
    {
        return $this->stringList($data, 'evidence', $path, $min, DecisionExplanation::MAX_EVIDENCE, DecisionExplanation::MAX_SHORT);
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private function stringList(array $data, string $key, string $path, int $min, int $max, int $length): array
    {
        $at = $path . '.' . $key;
        $values = $data[$key] ?? ($min === 0 ? [] : null);
        if (!is_array($values) || !array_is_list($values) || count($values) < $min || count($values) > $max) {
            $this->errors[] = $at . ': must be a list of ' . $min . ' to ' . $max . ' strings';

            return [];
        }
        $result = [];
        foreach ($values as $index => $value) {
            $string = $this->value($value, $at . '[' . $index . ']', $length, true);
            if ($string !== null) {
                $result[] = $string;
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $choices
     */
    private function choice(array $data, string $key, string $path, array $choices): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value) || !in_array($value, $choices, true)) {
            $this->errors[] = $path . '.' . $key . ': must be one of ' . implode(', ', $choices);

            return '';
        }

        return $value;
    }

    /** @param array<string, mixed> $data */
    private function id(array $data, string $key, string $path): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value) || preg_match(self::ID, $value) !== 1) {
            $this->errors[] = $path . '.' . $key . ': must be a lower-case id such as "copy-per-project"';

            return '';
        }

        return $value;
    }

    /** @param array<string, mixed> $data */
    private function boolean(array $data, string $key, string $path): bool
    {
        $value = $data[$key] ?? false;
        if (!is_bool($value)) {
            $this->errors[] = $path . '.' . $key . ': must be true or false';

            return false;
        }

        return $value;
    }
}
