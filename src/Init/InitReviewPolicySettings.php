<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use RuntimeException;
use stdClass;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\ProjectLayout;

/**
 * The `review` section of init config: the project's review budget.
 *
 * `attention_every_changes_required` is the number of `changes_required` review results after which a Run stops for
 * human Attention (every Nth, counted across the Run's review stages). It is a finite integer from MIN to MAX; the
 * default is `ExecutionStateStore::MAX_REVIEW_ROUNDS` (3). Exhausting it always opens Attention: no value disables the
 * stop or turns it into an automatic pass.
 *
 * The value is read only from the config as committed at the approved Contract's base commit, never from the working
 * tree, so a Run cannot change its own budget. The execution plan freezes it when the plan is prepared; a later change
 * to the config affects new plans only. An invalid section is refused, never clamped or ignored.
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

    public function __construct(private string $rootPath)
    {
    }

    /**
     * The budget the project configured in `.agent-loop/init.json` as committed at $commit: null when the commit is
     * unknown, the file is not committed there, or it declares no `review` section.
     *
     * @throws RuntimeException `REVIEW_POLICY_INVALID` when the committed section is not exactly
     *                          `{"attention_every_changes_required": <integer MIN..MAX>}`, or the file is not a JSON object
     */
    public function committedAttentionInterval(?string $commit): ?int
    {
        if ($commit === null) {
            return null;
        }
        // null: the file is not committed there (no configuration). '': it is committed but empty or whitespace-only,
        // because fileAt() trims; that is a malformed config, not a missing one.
        $content = GitWorkTree::fileAt($this->rootPath, $commit, ProjectLayout::CONFIG_RELATIVE);
        if ($content === null) {
            return null;
        }
        $shape = $content === '' ? null : json_decode($content);
        if (!$shape instanceof stdClass) {
            // An unreadable config may hide a stricter budget; do not guess the default.
            throw self::invalid($content === '' ? 'init config is empty' : 'init config is not a JSON object');
        }
        if (!property_exists($shape, 'review')) {
            return null;
        }

        return self::interval($shape->review);
    }

    /**
     * The budget in effect for a plan prepared from $commit, with its source, for setup and approval presentation.
     *
     * @return array{attention_every_changes_required: int|null, source: string, allowed: array{min: int, max: int}, default: int, applies_to_profiles: list<string>, error: string|null}
     */
    public function effective(?string $commit): array
    {
        $allowed = ['min' => self::MIN, 'max' => self::MAX];
        try {
            $configured = $this->committedAttentionInterval($commit);
        } catch (RuntimeException $exception) {
            return [
                'attention_every_changes_required' => null,
                'source' => self::SOURCE_COMMITTED,
                'allowed' => $allowed,
                'default' => ExecutionStateStore::MAX_REVIEW_ROUNDS,
                'applies_to_profiles' => self::APPLIES_TO_PROFILES,
                'error' => $exception->getMessage(),
            ];
        }

        return [
            'attention_every_changes_required' => $configured ?? ExecutionStateStore::MAX_REVIEW_ROUNDS,
            'source' => $configured === null ? self::SOURCE_DEFAULT : self::SOURCE_COMMITTED,
            'allowed' => $allowed,
            'default' => ExecutionStateStore::MAX_REVIEW_ROUNDS,
            'applies_to_profiles' => self::APPLIES_TO_PROFILES,
            'error' => null,
        ];
    }

    private static function interval(mixed $review): int
    {
        if (!$review instanceof stdClass) {
            throw self::invalid('review must be an object with only attention_every_changes_required');
        }
        $keys = array_keys(get_object_vars($review));
        if ($keys !== ['attention_every_changes_required']) {
            $unknown = array_values(array_diff($keys, ['attention_every_changes_required']));
            throw self::invalid($unknown === []
                ? 'review must declare attention_every_changes_required'
                : 'review.' . InitConfigLoader::untrustedValue(implode(', review.', array_map('strval', $unknown))) . ' is not supported (attention_every_changes_required)');
        }
        $value = $review->attention_every_changes_required;
        if (!is_int($value) || $value < self::MIN || $value > self::MAX) {
            throw self::invalid(sprintf('%s must be an integer from %d to %d', self::KEY, self::MIN, self::MAX));
        }

        return $value;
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
