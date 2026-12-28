<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

final readonly class HumanReviewDiff
{
    /**
     * @param list<string> $changedFiles
     * @param list<string> $untrackedFiles
     * @param array<string, int|null> $lineCounts the added and removed lines of each file in the patch as Git counts
     *                                            them; null where it has no count: a binary file, or one marked `-diff`
     * @param list<string> $changedBeforeTask the changed files outside the scope that a fast-path task found changed at
     *                                        its start and that have the same content since, also in the index and HEAD
     */
    public function __construct(
        public bool $available,
        public ?string $baseCommit,
        public array $changedFiles,
        public array $untrackedFiles,
        public string $patch,
        public ?string $unavailableReason = null,
        public array $lineCounts = [],
        public array $changedBeforeTask = [],
    ) {
    }

    /** @return \Generator<int, array{string, 'add'|'remove'|'context'}> */
    public function lines(): \Generator
    {
        $inHunk = false;
        $length = strlen($this->patch);
        for ($offset = 0; $offset < $length; $offset = $end) {
            $newline = strpos($this->patch, "\n", $offset);
            $end = $newline === false ? $length : $newline + 1;
            $line = substr($this->patch, $offset, $end - $offset);
            if (str_starts_with($line, 'diff --git ')) {
                $inHunk = false;
            } elseif (str_starts_with($line, '@@ ')) {
                $inHunk = true;
            }
            yield [$line, match ($inHunk ? $line[0] : '') {
                '+' => 'add',
                '-' => 'remove',
                default => 'context',
            }];
        }
    }

    public function summary(): string
    {
        if (!$this->available) {
            return $this->unavailableReason ?? 'Git diff unavailable.';
        }
        if ($this->patch === '') {
            return 'No scoped Git diff.';
        }

        $added = 0;
        $removed = 0;
        foreach ($this->lines() as [, $kind]) {
            if ($kind === 'add') {
                ++$added;
            } elseif ($kind === 'remove') {
                ++$removed;
            }
        }
        if ($added + $removed === 0) {
            return 'Patch contains no added or removed text lines.';
        }

        $width = min(24, $added + $removed);
        $plus = (int) round($width * $added / ($added + $removed));
        if ($added > 0 && $removed > 0) {
            $plus = max(1, min($width - 1, $plus));
        }

        return sprintf('Scoped lines: +%d -%d [%s%s]', $added, $removed, str_repeat('+', $plus), str_repeat('-', $width - $plus));
    }

    public static function unavailable(?string $baseCommit, string $reason): self
    {
        return new self(false, $baseCommit, [], [], '', $reason);
    }
}
