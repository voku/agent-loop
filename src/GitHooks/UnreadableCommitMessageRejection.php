<?php

declare(strict_types=1);

namespace voku\AgentLoop\GitHooks;

/**
 * A commit-msg rejection record exists but cannot be trusted.
 *
 * {@see CommitMessageRejectionStore::latest()} returns this instead of guessing: a consumer must
 * treat the refusal as unclassified, exactly as if the hook had failed for an unknown reason.
 */
final readonly class UnreadableCommitMessageRejection
{
    /** The path exists but is not a readable regular file. */
    public const string UNREADABLE_FILE = 'unreadable_file';

    /** The file is not a JSON object. */
    public const string MALFORMED_JSON = 'malformed_json';

    /** The record names a schema or schema version this Loop does not know. */
    public const string UNSUPPORTED_SCHEMA = 'unsupported_schema';

    /** The schema is known, but a field is missing or has the wrong shape. */
    public const string INVALID_RECORD = 'invalid_record';

    /**
     * @param self::UNREADABLE_FILE|self::MALFORMED_JSON|self::UNSUPPORTED_SCHEMA|self::INVALID_RECORD $reason
     */
    public function __construct(
        public string $reason,
        public string $detail,
        public string $path,
    ) {
    }
}
