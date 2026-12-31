<?php

declare(strict_types=1);

namespace voku\AgentLoop\Checkout;

/**
 * A line of a file, remembered by its text and the lines around it, so that what was said about it stays there while
 * the file changes. Wrong code is worse than no line: whenever another line could be meant, the line counts as changed.
 */
final readonly class LineAnchor
{
    /** The line is where it was, stands on another line now, was changed or removed, or its file is not there. */
    public const string SAME = 'same';
    public const string MOVED = 'moved';
    public const string CHANGED = 'changed';
    public const string MISSING = 'missing';

    /** Lines remembered on each side. */
    private const int REACH = 3;

    /** How many of the remembered lines must still be there when the text stands, or stood, in the file more than once. */
    private const int NEEDED_AMONG_COPIES = 5;
    private const int NEEDED_ALONE = 2;
    private const int NEEDED_IN_PLACE = 1;

    /**
     * @param list<string|null> $before the lines above, the nearest first; null where the file had none
     * @param list<string|null> $after the lines below, the nearest first
     * @param int $copies how many lines of the file had this text
     * @param int $twin which one of the copies that also have the same lines around them it is, from 1
     * @param int $twins how many of these there were
     */
    public function __construct(
        public int $line,
        public string $quote,
        private array $before = [],
        private array $after = [],
        private int $copies = 1,
        private int $twin = 1,
        private int $twins = 1,
    ) {
    }

    /** @param list<string> $lines null when the file has no such line */
    public static function at(array $lines, int $line): ?self
    {
        if (!isset($lines[$line - 1])) {
            return null;
        }
        $before = $after = [];
        for ($distance = 1; $distance <= self::REACH; ++$distance) {
            $before[] = $lines[$line - 1 - $distance] ?? null;
            $after[] = $lines[$line - 1 + $distance] ?? null;
        }

        $copies = array_keys($lines, $lines[$line - 1], true);
        $twins = (new self($line, $lines[$line - 1], $before, $after))->unchanged($lines, $copies);

        return new self($line, $lines[$line - 1], $before, $after, count($copies), 1 + (int) array_search($line, $twins, true), count($twins));
    }

    /**
     * @param list<string>|null $lines null when the file cannot be read
     *
     * @return array{line: int|null, place: self::SAME|self::MOVED|self::CHANGED|self::MISSING}
     */
    public function locate(?array $lines): array
    {
        if ($lines === null) {
            return ['line' => null, 'place' => self::MISSING];
        }
        $candidates = array_keys($lines, $this->quote, true);
        $unchanged = $this->unchanged($lines, $candidates);
        if ($this->twins > 1 && count($unchanged) !== $this->twins) {
            // One of several equal blocks is gone or new, and nothing tells which.
            return ['line' => null, 'place' => self::CHANGED];
        }
        $best = $this->twins > 1 ? $unchanged[$this->twin - 1] : null;
        if ($best === null) {
            $best = in_array($this->line, $unchanged, true) ? $this->line : $this->best($lines, $candidates);
        }

        return ['line' => $best, 'place' => $best === null ? self::CHANGED : ($best === $this->line ? self::SAME : self::MOVED)];
    }

    /**
     * @param list<string> $lines
     * @param list<int> $candidates
     *
     * @return list<int> the lines with this text around which nothing changed
     */
    private function unchanged(array $lines, array $candidates): array
    {
        return array_values(array_map(
            static fn (int $index): int => $index + 1,
            array_filter($candidates, fn (int $index): bool => $this->kept($lines, $index)[0] === 2 * self::REACH),
        ));
    }

    /**
     * @param list<string> $lines
     * @param list<int> $candidates
     */
    private function best(array $lines, array $candidates): ?int
    {
        $alone = $this->copies === 1 && count($candidates) === 1;
        $telling = count(array_filter([...$this->before, ...$this->after], self::tells(...)));
        $best = null;
        $bestKept = 0;
        foreach ($candidates as $index) {
            [$kept, $told] = $this->kept($lines, $index);
            $needed = $alone ? ($index + 1 === $this->line ? self::NEEDED_IN_PLACE : self::NEEDED_ALONE) : self::NEEDED_AMONG_COPIES;
            if ($kept < $needed || $told === 0 || 2 * $told < $telling) {
                continue;
            }
            if ($kept > $bestKept) {
                [$best, $bestKept] = [$index + 1, $kept];
            } elseif ($kept === $bestKept) {
                $best = null;
            }
        }

        return $best;
    }

    /** Blank lines and lone brackets stand around any code, so they say nothing about the place. */
    private static function tells(?string $line): bool
    {
        return $line !== null && preg_match('/\w/', $line) === 1;
    }

    /**
     * @param list<string> $lines
     *
     * @return array{int, int} how many of the remembered lines are still there, and how many of these say something
     */
    private function kept(array $lines, int $index): array
    {
        $kept = $told = 0;
        for ($distance = 1; $distance <= self::REACH; ++$distance) {
            foreach ([[$index - $distance, $this->before], [$index + $distance, $this->after]] as [$at, $remembered]) {
                $was = $remembered[$distance - 1] ?? null;
                if (($lines[$at] ?? null) === $was) {
                    ++$kept;
                    $told += (int) self::tells($was);
                }
            }
        }

        return [$kept, $told];
    }

    /**
     * Whether $shown, the line as a user interface painted it, is this line. White space is ignored, because tabs are
     * painted as spaces, and a long line may be cut with `…`.
     */
    public function wasShownAs(string $shown): bool
    {
        $bare = static fn (string $text): string => (string) preg_replace('/\s+/u', '', mb_scrub($text, 'UTF-8'));
        $line = $bare($this->quote);
        $shown = $bare($shown);

        return $line === $shown || (str_ends_with($shown, '…') && str_starts_with($line, substr($shown, 0, -strlen('…'))));
    }

    /** @return array{line: int, quote: string, before: list<string|null>, after: list<string|null>, copies: int, twin: int, twins: int} */
    public function toArray(): array
    {
        return ['line' => $this->line, 'quote' => $this->quote, 'before' => $this->before, 'after' => $this->after, 'copies' => $this->copies, 'twin' => $this->twin, 'twins' => $this->twins];
    }

    /** @param array<array-key, mixed> $data what toArray() gave; null when it is something else */
    public static function fromArray(array $data): ?self
    {
        $line = $data['line'] ?? null;
        $quote = $data['quote'] ?? null;
        $copies = $data['copies'] ?? null;
        $twin = $data['twin'] ?? null;
        $twins = $data['twins'] ?? null;
        if (!is_int($line) || $line < 1 || !is_string($quote) || !is_int($copies) || !is_int($twin) || !is_int($twins) || $twin < 1 || $twin > $twins || !is_array($data['before'] ?? null) || !is_array($data['after'] ?? null)) {
            return null;
        }
        $texts = static fn (array $list): array => array_values(array_map(static fn (mixed $text): ?string => is_string($text) ? $text : null, $list));

        return new self($line, $quote, $texts($data['before']), $texts($data['after']), $copies, $twin, $twins);
    }
}
