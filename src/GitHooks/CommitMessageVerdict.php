<?php

declare(strict_types=1);

namespace voku\AgentLoop\GitHooks;

/**
 * Typed result of validating one commit message.
 *
 * `violations` are the exact lines {@see CommitMessageValidator::validate()} returns and the hook
 * prints. They are human-facing evidence: a consumer branches on `kind`, never on their wording.
 */
final readonly class CommitMessageVerdict
{
    /**
     * @param list<string> $violations empty exactly when the message is accepted
     */
    private function __construct(
        public CommitMessageVerdictKind $kind,
        public array $violations,
        public ?string $requiredSection,
    ) {
    }

    public static function accepted(?string $requiredSection): self
    {
        return new self(CommitMessageVerdictKind::ACCEPTED, [], $requiredSection);
    }

    /**
     * @param non-empty-list<string> $violations
     */
    public static function reasonMissing(string $requiredSection, array $violations): self
    {
        return new self(CommitMessageVerdictKind::REASON_MISSING, $violations, $requiredSection);
    }

    /**
     * @param non-empty-list<string> $violations
     */
    public static function otherRejection(?string $requiredSection, array $violations): self
    {
        return new self(CommitMessageVerdictKind::OTHER_REJECTION, $violations, $requiredSection);
    }

    public function isAccepted(): bool
    {
        return $this->kind === CommitMessageVerdictKind::ACCEPTED;
    }
}
