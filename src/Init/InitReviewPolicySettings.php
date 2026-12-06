<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use RuntimeException;
use stdClass;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\ReviewerCatalog;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\ProjectLayout;

/**
 * The `review` section of init config: the project's review budget and, since #1511 slice 2, its reviewers.
 *
 * `attention_every_changes_required` is the number of `changes_required` review results after which a Run stops for
 * human Attention (every Nth, counted across the Run's review stages). It is a finite integer from MIN to MAX; the
 * default is `ExecutionStateStore::MAX_REVIEW_ROUNDS` (3). Exhausting it always opens Attention: no value disables the
 * stop or turns it into an automatic pass.
 *
 * The value is read only from the config as committed at the approved Contract's base commit, never from the working
 * tree, so a Run cannot change its own budget. The execution plan freezes it when the plan is prepared; a later change
 * to the config affects new plans only. An invalid section is refused, never clamped or ignored.
 *
 * `reviewers` is an ordered, non-empty list of ReviewerCatalog ids. For surgical and standard plans it replaces the
 * profile's review chain, one fresh-context read-only stage per reviewer in the listed order. Absent means each profile
 * keeps its own reviewers; an empty list is refused. Unknown, duplicate or not yet executable reviewers are refused.
 */
final readonly class InitReviewPolicySettings
{
    public const string KEY = 'review.attention_every_changes_required';
    public const int MIN = 1;
    public const int MAX = 10;
    public const string SOURCE_DEFAULT = 'default';
    public const string SOURCE_COMMITTED = 'committed_config';

    /**
     * Profiles whose plans have review stages and therefore read and freeze the budget. A manual plan has no review
     * stage: it neither reads the setting nor is refused for an invalid one.
     *
     * @var list<string>
     */
    public const array APPLIES_TO_PROFILES = ['surgical', 'standard', 'hardened'];

    public const string REVIEWERS_KEY = 'review.reviewers';

    /**
     * Profiles whose review chain `review.reviewers` replaces. Hardened keeps its fixed chain (its hardening and
     * independent-verification stages are not a reviewer list); manual has no review stages.
     *
     * @var list<string>
     */
    public const array REVIEWERS_APPLY_TO_PROFILES = ['surgical', 'standard'];

    /** @var list<string> */
    private const array REVIEW_KEYS = ['attention_every_changes_required', 'reviewers'];

    public function __construct(private string $rootPath)
    {
    }

    /**
     * The budget the project configured in `.agent-loop/init.json` as committed at $commit: null when the commit is
     * unknown, the file is not committed there, or its `review` section declares no budget.
     *
     * @throws RuntimeException `REVIEW_POLICY_INVALID` when the committed `review` section or the file is invalid
     */
    public function committedAttentionInterval(?string $commit): ?int
    {
        return $this->committedPolicy($commit)['attention_every_changes_required'];
    }

    /**
     * The ordered reviewers the project selected in `review.reviewers` as committed at $commit: null when it selected
     * none (absent key, section or file), which keeps each profile's own reviewers. An empty list is never returned: it
     * is refused, because a Run without review stages is the manual profile, not an empty reviewer list.
     *
     * @return non-empty-list<string>|null
     *
     * @throws RuntimeException `REVIEW_POLICY_INVALID` when the committed `review` section or the file is invalid
     */
    public function committedReviewers(?string $commit): ?array
    {
        return $this->committedPolicy($commit)['reviewers'];
    }

    /**
     * @return array{attention_every_changes_required: int|null, reviewers: non-empty-list<string>|null}
     *
     * @throws RuntimeException `REVIEW_POLICY_INVALID`
     */
    public function committedPolicy(?string $commit): array
    {
        $none = ['attention_every_changes_required' => null, 'reviewers' => null];
        if ($commit === null) {
            return $none;
        }
        // null: the file is not committed there (no configuration). '': it is committed but empty or whitespace-only,
        // because fileAt() trims; that is a malformed config, not a missing one.
        $content = GitWorkTree::fileAt($this->rootPath, $commit, ProjectLayout::CONFIG_RELATIVE);
        if ($content === null) {
            return $none;
        }
        $shape = $content === '' ? null : json_decode($content);
        if (!$shape instanceof stdClass) {
            // An unreadable config may hide a stricter policy; do not guess the default.
            throw self::invalid($content === '' ? 'init config is empty' : 'init config is not a JSON object');
        }
        if (!property_exists($shape, 'review')) {
            return $none;
        }

        return self::policy($shape->review);
    }

    /**
     * The policy in effect for a plan prepared from $commit, with its source, for setup and approval presentation.
     *
     * @return array{attention_every_changes_required: int|null, source: string, allowed: array{min: int, max: int}, default: int, applies_to_profiles: list<string>, reviewers: non-empty-list<string>|null, reviewers_source: string, reviewers_apply_to_profiles: list<string>, available_reviewers: list<string>, error: string|null}
     */
    public function effective(?string $commit): array
    {
        try {
            $policy = $this->committedPolicy($commit);
        } catch (RuntimeException $exception) {
            // An invalid section is committed config whose values are unknown: no value is shown for either key.
            return self::view(null, self::SOURCE_COMMITTED, null, self::SOURCE_COMMITTED, $exception->getMessage());
        }
        $configured = $policy['attention_every_changes_required'];
        $reviewers = $policy['reviewers'];

        return self::view(
            $configured ?? ExecutionStateStore::MAX_REVIEW_ROUNDS,
            $configured === null ? self::SOURCE_DEFAULT : self::SOURCE_COMMITTED,
            $reviewers,
            $reviewers === null ? self::SOURCE_DEFAULT : self::SOURCE_COMMITTED,
            null,
        );
    }

    /**
     * @param non-empty-list<string>|null $reviewers null: each profile keeps its own reviewers
     *
     * @return array{attention_every_changes_required: int|null, source: string, allowed: array{min: int, max: int}, default: int, applies_to_profiles: list<string>, reviewers: non-empty-list<string>|null, reviewers_source: string, reviewers_apply_to_profiles: list<string>, available_reviewers: list<string>, error: string|null}
     */
    private static function view(?int $every, string $source, ?array $reviewers, string $reviewersSource, ?string $error): array
    {
        return [
            'attention_every_changes_required' => $every,
            'source' => $source,
            'allowed' => ['min' => self::MIN, 'max' => self::MAX],
            'default' => ExecutionStateStore::MAX_REVIEW_ROUNDS,
            'applies_to_profiles' => self::APPLIES_TO_PROFILES,
            'reviewers' => $reviewers,
            'reviewers_source' => $reviewersSource,
            'reviewers_apply_to_profiles' => self::REVIEWERS_APPLY_TO_PROFILES,
            'available_reviewers' => ReviewerCatalog::availableIds(),
            'error' => $error,
        ];
    }

    /** @return array{attention_every_changes_required: int|null, reviewers: non-empty-list<string>|null} */
    private static function policy(mixed $review): array
    {
        $supported = implode(', ', self::REVIEW_KEYS);
        if (!$review instanceof stdClass) {
            throw self::invalid('review must be an object with ' . $supported);
        }
        $keys = array_keys(get_object_vars($review));
        $unknown = array_values(array_diff($keys, self::REVIEW_KEYS));
        if ($unknown !== []) {
            throw self::invalid('review.' . InitConfigLoader::untrustedValue(implode(', review.', array_map('strval', $unknown))) . ' is not supported (' . $supported . ')');
        }
        if ($keys === []) {
            throw self::invalid('review must declare ' . implode(' or ', self::REVIEW_KEYS));
        }

        return [
            'attention_every_changes_required' => property_exists($review, 'attention_every_changes_required')
                ? self::interval($review)
                : null,
            'reviewers' => property_exists($review, 'reviewers') ? self::reviewers($review) : null,
        ];
    }

    private static function interval(stdClass $review): int
    {
        $value = $review->attention_every_changes_required;
        if (!is_int($value) || $value < self::MIN || $value > self::MAX) {
            throw self::invalid(sprintf('%s must be an integer from %d to %d', self::KEY, self::MIN, self::MAX));
        }

        return $value;
    }

    /** @return non-empty-list<string> */
    private static function reviewers(stdClass $review): array
    {
        $value = $review->reviewers;
        $available = implode(', ', ReviewerCatalog::availableIds());
        if (!is_array($value) || !array_is_list($value)) {
            throw self::invalid(self::REVIEWERS_KEY . ' must be a list of reviewer ids (' . $available . ')');
        }
        if ($value === []) {
            throw self::invalid(self::REVIEWERS_KEY . ' is empty; remove it to keep the profile\'s reviewers, or select the manual profile for a Run without review stages');
        }
        $reviewers = [];
        foreach ($value as $index => $id) {
            if (!is_string($id)) {
                throw self::invalid(sprintf('%s[%d] must be a reviewer id string (%s)', self::REVIEWERS_KEY, $index, $available));
            }
            $shown = InitConfigLoader::untrustedValue($id);
            if (!ReviewerCatalog::isKnown($id)) {
                throw self::invalid(sprintf('%s names unknown reviewer %s (available: %s)', self::REVIEWERS_KEY, $shown, $available));
            }
            if (!ReviewerCatalog::isAvailable($id)) {
                throw self::invalid(sprintf('%s names reviewer %s, which agent-loop cannot execute yet (available: %s)', self::REVIEWERS_KEY, $shown, $available));
            }
            if (in_array($id, $reviewers, true)) {
                throw self::invalid(sprintf('%s names reviewer %s more than once', self::REVIEWERS_KEY, $shown));
            }
            $reviewers[] = $id;
        }

        return $reviewers;
    }

    private static function invalid(string $reason): RuntimeException
    {
        return new RuntimeException(sprintf(
            'REVIEW_POLICY_INVALID: %s in %s as committed at the Contract base commit; fix and commit it, then plan the task again. No execution plan was written.',
            $reason,
            ProjectLayout::CONFIG_RELATIVE,
        ));
    }
}
