<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow\Explanation;

/**
 * Read access to one already-validated block (or block item) for the views.
 *
 * ExplanationReader has checked every field; the accessors only return the
 * checked values with their types, so a view never re-validates or casts.
 *
 * @internal
 */
final readonly class ExplanationBlock
{
    /** @param array<string, mixed> $fields */
    public function __construct(private array $fields)
    {
    }

    public function kind(): string
    {
        return $this->text('kind');
    }

    public function text(string $field): string
    {
        $value = $this->fields[$field] ?? '';

        return is_string($value) ? $value : '';
    }

    public function optional(string $field): ?string
    {
        $value = $this->fields[$field] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function flag(string $field): bool
    {
        return ($this->fields[$field] ?? false) === true;
    }

    /** @return list<string> */
    public function strings(string $field): array
    {
        $values = $this->fields[$field] ?? [];

        return is_array($values) ? array_values(array_filter($values, is_string(...))) : [];
    }

    /** @return list<self> */
    public function items(string $field = 'items'): array
    {
        $items = $this->fields[$field] ?? [];
        if (!is_array($items)) {
            return [];
        }

        return array_values(array_map(
            static fn (array $item): self => new self($item),
            array_filter($items, is_array(...)),
        ));
    }

    /** @return list<list<string>> */
    public function rows(): array
    {
        $rows = $this->fields['rows'] ?? [];
        if (!is_array($rows)) {
            return [];
        }

        return array_values(array_map(
            static fn (array $row): array => array_values(array_filter($row, is_string(...))),
            array_filter($rows, is_array(...)),
        ));
    }
}
