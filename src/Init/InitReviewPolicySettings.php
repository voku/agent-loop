<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use InvalidArgumentException;
use RuntimeException;
use stdClass;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\ReviewerCatalog;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Workflow\DocumentationPathPattern;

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
    public const string REQUIRED_REVIEWERS_KEY = 'review.required_reviewers';

    /**
     * Profiles whose plans must review their final candidate with every required reviewer. Manual cannot satisfy a
     * requirement and is refused while one is configured.
     *
     * @var list<string>
     */
    public const array REQUIRED_REVIEWERS_APPLY_TO_PROFILES = ['surgical', 'standard', 'hardened'];

    /**
     * Profiles whose review chain `review.reviewers` replaces. Hardened keeps its fixed chain (its hardening and
     * independent-verification stages are not a reviewer list); manual has no review stages.
     *
     * @var list<string>
     */
    public const array REVIEWERS_APPLY_TO_PROFILES = ['surgical', 'standard'];

    /** @var list<string> */
    public const array REVIEW_KEYS = ['attention_every_changes_required', 'reviewers', 'required_reviewers', 'documentation_paths'];

    /**
     * Repository-relative globs for documentation files (#1868, decision 9). A Contract whose whole scope matches them
     * defaults to the manual profile, and `review.required_reviewers` does not apply to it. Agent instruction files
     * ({@see DocumentationPathPattern::INSTRUCTION_FILE_NAMES}) never count as documentation.
     */
    public const string DOCUMENTATION_PATHS_KEY = 'review.documentation_paths';

    /** Stable project planning recommendation keys; absent values leave current behavior unchanged. */
    public const array PLANNING_KEYS = ['prose_review_profile', 'blindspot_policy'];

    /** Every value a planning key can hold; planningProseProfiles() withholds manual while a reviewer is required. */
    public const array PLANNING_VALUES = [
        'prose_review_profile' => ['project_default', 'manual', 'surgical', 'standard'],
        'blindspot_policy' => ['project_default', 'when_evidence'],
    ];

    /** Where an invalid policy was read, for its diagnostic. */
    private const string COMMITTED = 'committed';
    private const string WORKING_TREE = 'working_tree';
    private const string PROPOSED = 'proposed';

    private const array NONE = ['attention_every_changes_required' => null, 'reviewers' => null, 'required_reviewers' => null];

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
     * @return array{attention_every_changes_required: int|null, reviewers: non-empty-list<string>|null, required_reviewers: non-empty-list<string>|null}
     *
     * @throws RuntimeException `REVIEW_POLICY_INVALID`
     */
    public function committedPolicy(?string $commit): array
    {
        $review = $this->committedSection($commit);

        return $review === null ? self::NONE : self::policy($review, self::COMMITTED);
    }

    /**
     * The reviewers every surgical, standard and hardened plan must run on its final candidate, from
     * `review.required_reviewers` as committed at $commit; null when none are required.
     *
     * Unlike the rest of the section this is read for manual plans too, because a mandatory reviewer forbids manual.
     * Only this key, and the readability of the file and section, decide: an invalid budget does not affect manual.
     * Config that cannot be read may hide a requirement, so it refuses rather than permits.
     *
     * @return non-empty-list<string>|null
     *
     * @throws RuntimeException `REVIEW_POLICY_INVALID`
     */
    public function committedRequiredReviewers(?string $commit): ?array
    {
        $review = $this->committedSection($commit);

        return $review !== null && property_exists($review, 'required_reviewers') ? self::reviewerList($review, 'required_reviewers', self::COMMITTED) : null;
    }

    /**
     * Profiles the new planning recommendation may offer for a confirmed prose task.
     * A missing commit cannot prove that mandatory project reviewers are absent.
     *
     * @return list<'manual'|'surgical'|'standard'>
     */
    public function planningProseProfiles(?string $commit): array
    {
        return $commit !== null && $this->committedRequiredReviewers($commit) === null
            ? ['manual', 'surgical', 'standard']
            : ['surgical', 'standard'];
    }

    /** Whether a config recommends a prose review by the developer alone although reviewers are required. */
    public static function planningConflicts(string $content): bool
    {
        $config = json_decode($content);

        return ($config->planning->prose_review_profile ?? null) === 'manual' && !empty($config->review->required_reviewers);
    }

    /**
     * Read advisory planning choices from the committed project configuration, never the local override.
     *
     * @return array{prose_review_profile?: string, blindspot_policy?: string}
     */
    public function committedPlanningRecommendations(?string $commit): array
    {
        if ($commit === null) {
            return [];
        }
        $content = GitWorkTree::fileAt($this->rootPath, $commit, ProjectLayout::CONFIG_RELATIVE);
        if ($content === null) {
            return [];
        }
        $root = json_decode($content, false, 512, JSON_THROW_ON_ERROR);
        if (!$root instanceof stdClass) {
            throw new RuntimeException('PLANNING_CONFIG_INVALID: committed project config must be an object.');
        }
        if (!property_exists($root, 'planning')) {
            return [];
        }
        if (!$root->planning instanceof stdClass) {
            throw new RuntimeException('PLANNING_CONFIG_INVALID: planning must be an object.');
        }
        $choices = (array) $root->planning;
        if (array_diff(array_keys($choices), self::PLANNING_KEYS) !== []) {
            throw new RuntimeException('PLANNING_CONFIG_INVALID: unknown planning recommendation.');
        }
        foreach ($choices as $key => $value) {
            $allowed = $key === 'prose_review_profile'
                ? ['project_default', ...$this->planningProseProfiles($commit)]
                : self::PLANNING_VALUES[$key];
            if ($key === 'prose_review_profile' && $value === 'manual' && !in_array($value, $allowed, true)) {
                throw new RuntimeException('PLANNING_CONFIG_INVALID: planning.prose_review_profile manual is unavailable because review.required_reviewers is configured.');
            }
            if (!is_string($value) || !in_array($value, $allowed, true)) {
                throw new RuntimeException('PLANNING_CONFIG_INVALID: invalid or unavailable planning choice ' . $key . '.');
            }
        }

        return $choices;
    }

    /**
     * The documentation globs `review.documentation_paths` declares as committed at $commit; empty when none.
     *
     * @return list<DocumentationPathPattern>
     *
     * @throws RuntimeException `REVIEW_POLICY_INVALID`
     */
    public function committedDocumentationPaths(?string $commit): array
    {
        $review = $this->committedSection($commit);

        return $review !== null && property_exists($review, 'documentation_paths') ? self::documentationPaths($review, self::COMMITTED) : [];
    }

    /**
     * Whether every scope path of a Contract planned from $commit is documentation by the committed list. Config that
     * cannot be read is not documentation-only: the full review applies and plan preparation reports the error.
     *
     * @param list<string> $scope
     */
    public function documentationOnly(?string $commit, array $scope): bool
    {
        try {
            $patterns = $this->committedDocumentationPaths($commit);
        } catch (RuntimeException) {
            // No readable list means no documentation exemption; plan preparation reports the invalid config.
            $patterns = [];
        }

        return DocumentationPathPattern::coversOnlyDocumentation($patterns, $scope);
    }

    /**
     * The committed `review` section. A section that is not an object or has an unknown key is refused here, for
     * every reader: a misspelled key may be the requirement itself, so it must not let manual through.
     *
     * @throws RuntimeException `REVIEW_POLICY_INVALID` when the file is not a JSON object or the section is malformed
     */
    private function committedSection(?string $commit): ?stdClass
    {
        if ($commit === null) {
            return null;
        }
        // null: the file is not committed there (no configuration). '': it is committed but empty or whitespace-only,
        // because fileAt() trims; that is a malformed config, not a missing one.
        $content = GitWorkTree::fileAt($this->rootPath, $commit, ProjectLayout::CONFIG_RELATIVE);

        return $content === null ? null : self::section($content, self::COMMITTED);
    }

    /**
     * The review policy `.agent-loop/init.json` declares in the working tree, validated by the same rules as the
     * committed one, for setup to show what the file says now (#1511 slice 4). Plans never read it: they read the
     * file as committed at the Contract base commit.
     *
     * @return array{attention_every_changes_required: int|null, reviewers: non-empty-list<string>|null, required_reviewers: non-empty-list<string>|null}
     *
     * @throws RuntimeException `REVIEW_POLICY_INVALID` when the file or its `review` section is invalid
     */
    public function workingTreePolicy(): array
    {
        $path = (new ProjectLayout($this->rootPath))->configPath();
        $content = is_file($path) ? file_get_contents($path) : null;
        if ($content === false) {
            throw self::invalid('init config is not readable', self::WORKING_TREE);
        }
        return $content === null ? self::NONE : self::workingTreePolicyFromContent($content);
    }

    /**
     * Validate the exact config bytes being reviewed or written, without rereading the file.
     *
     * @return array{attention_every_changes_required: int|null, reviewers: non-empty-list<string>|null, required_reviewers: non-empty-list<string>|null}
     */
    public static function workingTreePolicyFromContent(string $content): array
    {
        $review = self::section(trim($content), self::WORKING_TREE);

        return $review === null ? self::NONE : self::policy($review, self::WORKING_TREE);
    }

    /**
     * Validates a complete proposed `review` section by the rules plans apply, so setup never proposes one that plan
     * preparation would refuse. A null value means the key is absent.
     *
     * @param array{attention_every_changes_required?: mixed, reviewers?: mixed, required_reviewers?: mixed, documentation_paths?: mixed} $policy
     *
     * @return array<string, int|non-empty-list<string>> the section to write, keys in REVIEW_KEYS order; empty when no key is set
     *
     * @throws RuntimeException `REVIEW_POLICY_INVALID`
     */
    public static function proposal(array $policy): array
    {
        $section = [];
        foreach (self::REVIEW_KEYS as $key) {
            if (($policy[$key] ?? null) !== null) {
                $section[$key] = $policy[$key];
            }
        }
        if ($section !== []) {
            self::policy((object) $section, self::PROPOSED);
        }

        return $section;
    }

    /**
     * Decodes init config and returns its `review` section, or null when it declares none.
     *
     * @throws RuntimeException `REVIEW_POLICY_INVALID` when the file is not a JSON object or the section is malformed
     */
    private static function section(string $content, string $where): ?stdClass
    {
        $shape = $content === '' ? null : json_decode($content);
        if (!$shape instanceof stdClass) {
            // An unreadable config may hide a stricter policy; do not guess the default.
            throw self::invalid($content === '' ? 'init config is empty' : 'init config is not a JSON object', $where);
        }

        if (!property_exists($shape, 'review')) {
            return null;
        }
        $review = $shape->review;
        $supported = implode(', ', self::REVIEW_KEYS);
        if (!$review instanceof stdClass) {
            throw self::invalid('review must be an object with ' . $supported, $where);
        }
        $unknown = array_values(array_diff(array_keys(get_object_vars($review)), self::REVIEW_KEYS));
        if ($unknown !== []) {
            throw self::invalid('review.' . InitConfigLoader::untrustedValue(implode(', review.', array_map('strval', $unknown))) . ' is not supported (' . $supported . ')', $where);
        }

        return $review;
    }

    /**
     * The policy in effect for a plan prepared from $commit, with its source, for setup and approval presentation.
     *
     * @return array{attention_every_changes_required: int|null, source: string, allowed: array{min: int, max: int}, default: int, applies_to_profiles: list<string>, reviewers: non-empty-list<string>|null, reviewers_source: string, reviewers_apply_to_profiles: list<string>, required_reviewers: non-empty-list<string>|null, required_reviewers_source: string, required_reviewers_apply_to_profiles: list<string>, available_reviewers: list<string>, error: string|null}
     */
    public function effective(?string $commit): array
    {
        try {
            $policy = $this->committedPolicy($commit);
        } catch (RuntimeException $exception) {
            // An invalid section is committed config whose values are unknown: no value is shown for any key.
            return self::view(self::NONE, true, $exception->getMessage());
        }

        return self::view($policy, false, null);
    }

    /**
     * @param array{attention_every_changes_required: int|null, reviewers: non-empty-list<string>|null, required_reviewers: non-empty-list<string>|null} $policy
     *
     * @return array{attention_every_changes_required: int|null, source: string, allowed: array{min: int, max: int}, default: int, applies_to_profiles: list<string>, reviewers: non-empty-list<string>|null, reviewers_source: string, reviewers_apply_to_profiles: list<string>, required_reviewers: non-empty-list<string>|null, required_reviewers_source: string, required_reviewers_apply_to_profiles: list<string>, available_reviewers: list<string>, error: string|null}
     */
    private static function view(array $policy, bool $invalid, ?string $error): array
    {
        $every = $policy['attention_every_changes_required'];
        $source = static fn (bool $configured): string => $invalid || $configured ? self::SOURCE_COMMITTED : self::SOURCE_DEFAULT;

        return [
            'attention_every_changes_required' => $invalid ? null : ($every ?? ExecutionStateStore::MAX_REVIEW_ROUNDS),
            'source' => $source($every !== null),
            'allowed' => ['min' => self::MIN, 'max' => self::MAX],
            'default' => ExecutionStateStore::MAX_REVIEW_ROUNDS,
            'applies_to_profiles' => self::APPLIES_TO_PROFILES,
            // null: each profile keeps its own reviewers.
            'reviewers' => $policy['reviewers'],
            'reviewers_source' => $source($policy['reviewers'] !== null),
            'reviewers_apply_to_profiles' => self::REVIEWERS_APPLY_TO_PROFILES,
            'required_reviewers' => $policy['required_reviewers'],
            'required_reviewers_source' => $source($policy['required_reviewers'] !== null),
            'required_reviewers_apply_to_profiles' => self::REQUIRED_REVIEWERS_APPLY_TO_PROFILES,
            'available_reviewers' => ReviewerCatalog::availableIds(),
            'error' => $error,
        ];
    }

    /** @return array{attention_every_changes_required: int|null, reviewers: non-empty-list<string>|null, required_reviewers: non-empty-list<string>|null} */
    private static function policy(stdClass $review, string $where): array
    {
        $keys = array_keys(get_object_vars($review));
        if ($keys === []) {
            throw self::invalid('review must declare ' . implode(' or ', self::REVIEW_KEYS), $where);
        }

        $reviewers = property_exists($review, 'reviewers') ? self::reviewerList($review, 'reviewers', $where) : null;
        $required = property_exists($review, 'required_reviewers') ? self::reviewerList($review, 'required_reviewers', $where) : null;
        $missing = $reviewers === null || $required === null ? [] : array_values(array_diff($required, $reviewers));
        if ($missing !== []) {
            throw self::invalid(sprintf(
                '%s omits required reviewer %s from %s; add it to %s in the order it should run, or remove it from %s',
                self::REVIEWERS_KEY,
                implode(', ', $missing),
                self::REQUIRED_REVIEWERS_KEY,
                self::REVIEWERS_KEY,
                self::REQUIRED_REVIEWERS_KEY,
            ), $where);
        }

        if (property_exists($review, 'documentation_paths')) {
            self::documentationPaths($review, $where);
        }

        return [
            'attention_every_changes_required' => property_exists($review, 'attention_every_changes_required')
                ? self::interval($review, $where)
                : null,
            'reviewers' => $reviewers,
            'required_reviewers' => $required,
        ];
    }

    private static function interval(stdClass $review, string $where): int
    {
        $value = $review->attention_every_changes_required;
        if (!is_int($value) || $value < self::MIN || $value > self::MAX) {
            throw self::invalid(sprintf('%s must be an integer from %d to %d', self::KEY, self::MIN, self::MAX), $where);
        }

        return $value;
    }

    /** @return non-empty-list<string> */
    private static function reviewerList(stdClass $review, string $property, string $where): array
    {
        $key = 'review.' . $property;
        $value = $review->{$property};
        $available = implode(', ', ReviewerCatalog::availableIds());
        if (!is_array($value) || !array_is_list($value)) {
            throw self::invalid($key . ' must be a list of reviewer ids (' . $available . ')', $where);
        }
        if ($value === []) {
            throw self::invalid($key === self::REVIEWERS_KEY
                ? $key . ' is empty; remove it to keep the profile\'s reviewers, or select the manual profile for a Run without review stages'
                : $key . ' is empty; remove it when no reviewer is mandatory', $where);
        }
        $reviewers = [];
        foreach ($value as $index => $id) {
            if (!is_string($id)) {
                throw self::invalid(sprintf('%s[%d] must be a reviewer id string (%s)', $key, $index, $available), $where);
            }
            $shown = InitConfigLoader::untrustedValue($id);
            if (!ReviewerCatalog::isKnown($id)) {
                throw self::invalid(sprintf('%s names unknown reviewer %s (available: %s)', $key, $shown, $available), $where);
            }
            if (!ReviewerCatalog::isAvailable($id)) {
                throw self::invalid(sprintf('%s names reviewer %s, which agent-loop cannot execute yet (available: %s)', $key, $shown, $available), $where);
            }
            if ($property === 'required_reviewers' && !ReviewerCatalog::isRequirable($id)) {
                throw self::invalid(sprintf('%s names reviewer %s, which is advisory and cannot be required; select it in %s instead (requirable: %s)', $key, $shown, self::REVIEWERS_KEY, implode(', ', ReviewerCatalog::requirableIds())), $where);
            }
            if (in_array($id, $reviewers, true)) {
                throw self::invalid(sprintf('%s names reviewer %s more than once', $key, $shown), $where);
            }
            $reviewers[] = $id;
        }

        return $reviewers;
    }

    /** @return list<DocumentationPathPattern> */
    private static function documentationPaths(stdClass $review, string $where): array
    {
        $value = $review->documentation_paths;
        if (!is_array($value) || !array_is_list($value) || $value === []) {
            throw self::invalid(self::DOCUMENTATION_PATHS_KEY . ' must be a non-empty list of repository-relative globs, for example ["README.md", "docs/**"]', $where);
        }
        $patterns = [];
        foreach ($value as $index => $entry) {
            if (!is_string($entry)) {
                throw self::invalid(sprintf('%s[%d] must be a glob string', self::DOCUMENTATION_PATHS_KEY, $index), $where);
            }
            try {
                $pattern = DocumentationPathPattern::fromString($entry);
            } catch (InvalidArgumentException $exception) {
                throw self::invalid(self::DOCUMENTATION_PATHS_KEY . ': ' . InitConfigLoader::untrustedValue($exception->getMessage()), $where);
            }
            $patterns[$pattern->pattern] = $pattern;
        }

        return array_values($patterns);
    }

    private static function invalid(string $reason, string $where): RuntimeException
    {
        return new RuntimeException(match ($where) {
            self::COMMITTED => sprintf(
                'REVIEW_POLICY_INVALID: %s in %s as committed at the Contract base commit; fix and commit it, then plan the task again. No execution plan was written.',
                $reason,
                ProjectLayout::CONFIG_RELATIVE,
            ),
            self::WORKING_TREE => sprintf('REVIEW_POLICY_INVALID: %s in %s in the working tree.', $reason, ProjectLayout::CONFIG_RELATIVE),
            default => sprintf('REVIEW_POLICY_INVALID: %s in the proposed review section.', $reason),
        });
    }
}
