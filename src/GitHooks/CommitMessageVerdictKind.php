<?php

declare(strict_types=1);

namespace voku\AgentLoop\GitHooks;

/**
 * What a {@see CommitMessageValidator} result means, as a closed set a consumer can branch on.
 *
 * `reason_missing` covers only the required-section rules: no body, no section, an empty section,
 * a section that holds only references, or one that is brief and vague. Every other rejection
 * (the header pattern, a forbidden pattern) is `other_rejection`. The kind is structural: it says
 * which rule refused the message, never whether a stated reason is true.
 */
enum CommitMessageVerdictKind: string
{
    case ACCEPTED = 'accepted';
    case REASON_MISSING = 'reason_missing';
    case OTHER_REJECTION = 'other_rejection';
}
