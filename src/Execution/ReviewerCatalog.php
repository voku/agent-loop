<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

use InvalidArgumentException;

/**
 * The reviewers a project may select in `review.reviewers` (#1511 slice 2), each compiled into one read-only,
 * fresh-context review stage.
 *
 * A reviewer is executable only when the guidance it names ships with agent-loop's own required dependencies:
 * `agent-loop-code-review` and `agent-loop-blindspot-review` with agent-loop, the `code-review-*` lenses and
 * `simulated-user-testing` with voku/agent-skills. A known reviewer without such guidance would be refused, never
 * replaced by a generic review.
 *
 * An advisory reviewer (simulated-user) may be selected in `review.reviewers` but never required: its guidance is
 * not a gate, so `review.required_reviewers` refuses it.
 *
 * Capabilities describe the lens and identify review roles; they grant no execution authority. Every reviewer is
 * read-only, so `verify` (independent-verification, simulated-user) adds no permission a host does not already give
 * a read-only stage.
 */
final class ReviewerCatalog
{
    /**
     * @var array<string, array{role: non-empty-string, capabilities: list<non-empty-string>, skill: string|null, available: bool, focus: string}>
     */
    private const array REVIEWERS = [
        'correctness' => [
            'role' => 'correctness-review',
            'capabilities' => ['inspect', 'review'],
            'skill' => 'agent-loop-code-review',
            'available' => true,
            'focus' => 'Judge whether the candidate does what the Contract requires and breaks no existing behaviour, with exact evidence.',
        ],
        'blindspot' => [
            'role' => 'blindspot-review',
            'capabilities' => ['inspect', 'review'],
            'skill' => 'agent-loop-blindspot-review',
            'available' => true,
            'focus' => 'Stress-test the candidate for failure modes, missed cases and wrong assumptions.',
        ],
        'architecture' => [
            'role' => 'architecture-review',
            'capabilities' => ['inspect', 'architecture-review'],
            'skill' => 'code-review-architecture',
            'available' => true,
            'focus' => 'Review coupling, ownership, boundaries and rollback safety.',
        ],
        'security' => [
            'role' => 'security-review',
            'capabilities' => ['inspect', 'review'],
            'skill' => 'code-review-security',
            'available' => true,
            'focus' => 'Review trust boundaries, authorization, injection, secrets and fail-closed behaviour; name the violated invariant and its evidence.',
        ],
        'performance' => [
            'role' => 'performance-review',
            'capabilities' => ['inspect', 'review'],
            'skill' => 'code-review-performance',
            'available' => true,
            'focus' => 'Review work, query and resource growth with input size; prefer measured operation counts over guesses.',
        ],
        'error-handling' => [
            'role' => 'error-handling-review',
            'capabilities' => ['inspect', 'review'],
            'skill' => 'code-review-error-handling',
            'available' => true,
            'focus' => 'Review failure paths: propagation, timeouts, retries and idempotency, partial failure and cleanup. '
                . 'changes_required only for a Contract defect; record other points as non-blocking.',
        ],
        'simplicity' => [
            'role' => 'simplicity-review',
            'capabilities' => ['inspect', 'review'],
            'skill' => 'code-review-simplicity',
            'available' => true,
            'focus' => 'Review YAGNI, needless indirection, dead or duplicated logic. '
                . 'changes_required only for a Contract defect; record preference points as non-blocking.',
        ],
        'type-safety' => [
            'role' => 'type-safety-review',
            'capabilities' => ['inspect', 'review'],
            'skill' => 'code-review-type-safety',
            'available' => true,
            'focus' => 'Review type and shape contracts: unsafe coercion, nullability, unvalidated input shapes. '
                . 'changes_required only for a Contract defect; record other points as non-blocking.',
        ],
        'independent-verification' => [
            'role' => 'independent-verification-review',
            'capabilities' => ['inspect', 'review', 'verify'],
            'skill' => null,
            'available' => true,
            'focus' => 'Independently reproduce the claimed behaviour with executable evidence; do not trust the builder\'s account.',
        ],
        'simulated-user' => [
            'role' => 'simulated-user-review',
            'capabilities' => ['inspect', 'review', 'verify'],
            'skill' => 'simulated-user-testing',
            'available' => true,
            'focus' => 'Pursue the user goal from a goal-only brief through the running software\'s public interfaces (CLI, API or browser), '
                . 'in an isolated environment with synthetic data, changing nothing in the candidate. Submit `blocked` when this host '
                . 'cannot run or reach the software or the simulation is inconclusive, never `pass`; submit `changes_required` only for '
                . 'a Contract defect; record advisory usability notes as observations of a `pass`. The general note that the verify stage runs the '
                . 'acceptance validation, and that being unable to run it here is no reason to block, does not apply to this '
                . 'lens: a simulation that exercised nothing is `blocked`. Label every finding as '
                . 'LLM-simulated: it does not replace acceptance validation or establish real human usability.',
        ],
    ];

    /** @var list<string> reviewers whose guidance is advisory and therefore never a required reviewer */
    private const array ADVISORY = ['simulated-user'];

    /** @return list<string> every known reviewer id, available or not, in catalog order */
    public static function ids(): array
    {
        return array_keys(self::REVIEWERS);
    }

    /** @return list<string> the reviewer ids a project can select now */
    public static function availableIds(): array
    {
        return array_keys(array_filter(self::REVIEWERS, static fn (array $reviewer): bool => $reviewer['available']));
    }

    /** @return list<string> the available reviewer ids `review.required_reviewers` may name */
    public static function requirableIds(): array
    {
        return array_values(array_diff(self::availableIds(), self::ADVISORY));
    }

    public static function isRequirable(string $id): bool
    {
        return self::isAvailable($id) && !in_array($id, self::ADVISORY, true);
    }

    public static function isKnown(string $id): bool
    {
        return isset(self::REVIEWERS[$id]);
    }

    public static function isAvailable(string $id): bool
    {
        return self::REVIEWERS[$id]['available'] ?? false;
    }

    public static function role(string $id): ExecutionRole
    {
        $reviewer = self::reviewer($id);

        return new ExecutionRole(self::roleId($id), false, $reviewer['capabilities']);
    }

    /** @return non-empty-string the role, and stage, id the reviewer compiles into */
    public static function roleId(string $id): string
    {
        return self::reviewer($id)['role'];
    }

    /** The one-line lens a reviewer brings; a short trigger, not a restatement of the skill. */
    public static function focus(string $id): string
    {
        return self::reviewer($id)['focus'];
    }

    public static function skill(string $id): ?string
    {
        return self::reviewer($id)['skill'];
    }

    /** The catalog reviewer whose stage role is $roleId, or null for a role the catalog does not define. */
    public static function idForRole(string $roleId): ?string
    {
        foreach (self::REVIEWERS as $id => $reviewer) {
            if ($reviewer['role'] === $roleId) {
                return $id;
            }
        }

        return null;
    }

    /**
     * The stage-prompt lines that tell a reviewer its lens; empty for a role the catalog does not define.
     *
     * @return list<string>
     */
    public static function promptLines(string $roleId): array
    {
        $id = self::idForRole($roleId);
        if ($id === null) {
            return [];
        }
        $reviewer = self::REVIEWERS[$id];
        $lines = ['Reviewer: ' . $id . '. ' . $reviewer['focus']];
        if ($reviewer['skill'] !== null) {
            $lines[] = 'Use the `' . $reviewer['skill'] . '` skill for this lens when the host has it installed; the Contract and repository evidence still decide.';
        }

        return $lines;
    }

    /**
     * @return array{role: non-empty-string, capabilities: list<non-empty-string>, skill: string|null, available: bool, focus: string}
     */
    private static function reviewer(string $id): array
    {
        return self::REVIEWERS[$id] ?? throw new InvalidArgumentException('Unknown reviewer: ' . $id);
    }
}
