<?php

declare(strict_types=1);

namespace voku\AgentLoop\ExternalIssue;

use DateTimeImmutable;
use JsonException;

/**
 * Typed reads from a tracker's JSON answer; a missing or mistyped field reads as empty.
 *
 * @internal
 */
final readonly class TrackerFields
{
    /** @param array<array-key, mixed> $values */
    private function __construct(private array $values)
    {
    }

    public static function fromJson(string $json, string $source): self
    {
        try {
            $decoded = json_decode($json, true, 128, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new TrackerRequestFailed($source . ' returned no JSON.', previous: $exception);
        }
        if (!is_array($decoded)) {
            throw new TrackerRequestFailed($source . ' returned no JSON object or list.');
        }

        return new self($decoded);
    }

    public function isList(): bool
    {
        return array_is_list($this->values);
    }

    public function has(string $name): bool
    {
        return isset($this->values[$name]);
    }

    public function text(string $name): string
    {
        $value = $this->values[$name] ?? null;

        return is_string($value) || is_int($value) ? trim((string) $value) : '';
    }

    /** Like {@see self::text()} with the surrounding white space, which separates the parts of a rich text. */
    public function verbatim(string $name): string
    {
        $value = $this->values[$name] ?? null;

        return is_string($value) ? $value : '';
    }

    public function integer(string $name): ?int
    {
        $value = $this->values[$name] ?? null;

        return is_int($value) ? $value : null;
    }

    public function flag(string $name): bool
    {
        return ($this->values[$name] ?? null) === true;
    }

    public function time(string $name): ?DateTimeImmutable
    {
        $text = $this->text($name);
        $time = $text === '' ? false : date_create_immutable($text);

        return $time === false ? null : $time;
    }

    public function object(string $name): self
    {
        $value = $this->values[$name] ?? null;

        return new self(is_array($value) ? $value : []);
    }

    /** @return list<self> the objects of a list field, or of this answer itself when `$name` is null */
    public function objects(?string $name = null): array
    {
        $value = $name === null ? $this->values : ($this->values[$name] ?? null);
        $objects = [];
        foreach (is_array($value) ? $value : [] as $entry) {
            if (is_array($entry)) {
                $objects[] = new self($entry);
            }
        }

        return $objects;
    }

    /** @return list<string> */
    public function texts(string $name): array
    {
        $value = $this->values[$name] ?? null;

        return is_array($value) ? array_values(array_filter($value, static fn (mixed $entry): bool => is_string($entry) && $entry !== '')) : [];
    }
}
