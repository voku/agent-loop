<?php

declare(strict_types=1);

namespace voku\AgentLoop\GitHooks;

/**
 * The last commit-msg refusal in this worktree, as {@see CommitMessageRejectionStore} recorded it.
 *
 * `kind` is the typed classification to branch on. `head` and `stagedTree` identify what was being
 * committed: the commit HEAD pointed at, and `git write-tree` of the index the hook was handed
 * (`GIT_INDEX_FILE`), either of which is null when Git could not report it. `violations` are the
 * printed hook lines, kept as evidence only; they are never a classification and never authority.
 */
final readonly class CommitMessageRejection
{
    /**
     * @param list<string> $violations
     */
    public function __construct(
        public int $schemaVersion,
        public CommitMessageVerdictKind $kind,
        public ?string $requiredSection,
        public ?string $head,
        public ?string $stagedTree,
        public array $violations,
        public string $recordedAt,
        public string $path,
    ) {
    }

    public function isReasonMissing(): bool
    {
        return $this->kind === CommitMessageVerdictKind::REASON_MISSING;
    }
}
