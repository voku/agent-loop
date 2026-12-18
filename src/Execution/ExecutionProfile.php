<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

use InvalidArgumentException;

final readonly class ExecutionProfile
{
    public static function isCandidateValidationStage(string $stageId): bool
    {
        return in_array($stageId, ['pre-review-validation', 'pre-independent-validation'], true);
    }

    /**
     * @param list<ExecutionRole> $roles
     * @param list<ExecutionStage> $stages
     */
    public function __construct(
        public ExecutionProfileName $name,
        public array $roles,
        public array $stages,
    ) {
    }

    public static function firstParty(ExecutionProfileName $name): self
    {
        $investigator = new ExecutionRole('investigator', false, ['inspect', 'report']);
        $builder = new ExecutionRole('builder', true, ['inspect', 'mutate', 'validate']);
        $reviewer = new ExecutionRole('reviewer', false, ['inspect', 'review']);
        $correctness = new ExecutionRole('correctness-review', false, ['inspect', 'review']);
        $architecture = new ExecutionRole('architecture-review', false, ['inspect', 'architecture-review']);
        $hardening = new ExecutionRole('hardening', true, ['inspect', 'mutate', 'validate', 'hardening']);
        $independentVerification = new ExecutionRole('independent-verification', false, ['inspect', 'verify']);
        $blindspots = new ExecutionRole('blindspot-review', false, ['inspect', 'review']);

        return match ($name) {
            ExecutionProfileName::MANUAL => new self($name, [], []),
            ExecutionProfileName::SURGICAL => new self(
                $name,
                [$investigator, $builder, $reviewer],
                [
                    self::agent('investigate', 'investigator', false, [], [StageOutcome::COMPLETED->value => 'build']),
                    self::agent('build', 'builder', true, ['investigate'], [StageOutcome::COMPLETED->value => 'pre-review-validation']),
                    self::deterministic('pre-review-validation', ['build'], [StageOutcome::PASS->value => 'review', StageOutcome::FAILED->value => 'build']),
                    self::agent('review', 'reviewer', false, ['build', 'pre-review-validation'], [
                        StageOutcome::PASS->value => 'verify',
                        StageOutcome::CHANGES_REQUIRED->value => 'build',
                    ], ExecutionContextPolicy::FRESH_REQUIRED),
                    self::deterministic('verify', ['review'], [StageOutcome::PASS->value => null]),
                ],
            ),
            ExecutionProfileName::STANDARD => new self(
                $name,
                [$investigator, $builder, $correctness, $blindspots],
                [
                    self::agent('investigate', 'investigator', false, [], [StageOutcome::COMPLETED->value => 'build']),
                    self::agent('build', 'builder', true, ['investigate'], [StageOutcome::COMPLETED->value => 'pre-review-validation']),
                    self::deterministic('pre-review-validation', ['build'], [StageOutcome::PASS->value => 'correctness-review', StageOutcome::FAILED->value => 'build']),
                    self::agent('correctness-review', 'correctness-review', false, ['build', 'pre-review-validation'], [
                        StageOutcome::PASS->value => 'blindspot-review',
                        StageOutcome::CHANGES_REQUIRED->value => 'build',
                    ], ExecutionContextPolicy::FRESH_REQUIRED),
                    self::agent('blindspot-review', 'blindspot-review', false, ['correctness-review'], [
                        StageOutcome::PASS->value => 'verify',
                        StageOutcome::CHANGES_REQUIRED->value => 'build',
                    ], ExecutionContextPolicy::FRESH_REQUIRED),
                    self::deterministic('verify', ['blindspot-review'], [StageOutcome::PASS->value => null]),
                ],
            ),
            ExecutionProfileName::HARDENED => new self(
                $name,
                [$investigator, $builder, $correctness, $architecture, $hardening, $independentVerification, $blindspots],
                [
                    self::agent('investigate', 'investigator', false, [], [StageOutcome::COMPLETED->value => 'build']),
                    self::agent('build', 'builder', true, ['investigate'], [StageOutcome::COMPLETED->value => 'pre-review-validation']),
                    self::deterministic('pre-review-validation', ['build'], [StageOutcome::PASS->value => 'correctness-review', StageOutcome::FAILED->value => 'build']),
                    self::agent('correctness-review', 'correctness-review', false, ['build', 'pre-review-validation'], [
                        StageOutcome::PASS->value => 'architecture-review',
                        StageOutcome::CHANGES_REQUIRED->value => 'build',
                    ], ExecutionContextPolicy::FRESH_REQUIRED),
                    self::agent('architecture-review', 'architecture-review', false, ['correctness-review'], [
                        StageOutcome::PASS->value => 'hardening',
                        StageOutcome::CHANGES_REQUIRED->value => 'build',
                    ], ExecutionContextPolicy::FRESH_REQUIRED),
                    self::agent('hardening', 'hardening', true, ['architecture-review'], [StageOutcome::COMPLETED->value => 'pre-independent-validation']),
                    self::deterministic('pre-independent-validation', ['hardening'], [
                        StageOutcome::PASS->value => 'independent-verification',
                        StageOutcome::FAILED->value => 'hardening',
                    ]),
                    self::agent('independent-verification', 'independent-verification', false, ['hardening', 'pre-independent-validation'], [
                        StageOutcome::PASS->value => 'blindspot-review',
                        StageOutcome::CHANGES_REQUIRED->value => 'hardening',
                    ], ExecutionContextPolicy::FRESH_REQUIRED),
                    self::agent('blindspot-review', 'blindspot-review', false, ['independent-verification'], [
                        StageOutcome::PASS->value => 'verify',
                        StageOutcome::CHANGES_REQUIRED->value => 'build',
                    ], ExecutionContextPolicy::FRESH_REQUIRED),
                    self::deterministic('verify', ['blindspot-review'], [StageOutcome::PASS->value => null]),
                ],
            ),
        };
    }

    /**
     * This profile with its review chain replaced by $reviewers (#1511 slice 2): after pre-review validation, one
     * read-only, fresh-context stage per reviewer in the given order; a reviewer's `changes_required` returns to build,
     * its pass goes to the next reviewer and the last one's to verify. Only surgical and standard have a plain review
     * chain to replace; the caller decides whether the project's selection applies.
     *
     * @param non-empty-list<string> $reviewers available ReviewerCatalog ids, without duplicates
     */
    public function withReviewers(array $reviewers): self
    {
        if (!in_array($this->name, [ExecutionProfileName::SURGICAL, ExecutionProfileName::STANDARD], true)) {
            throw new InvalidArgumentException('Only the surgical and standard profiles take a reviewer selection.');
        }
        if (count(array_unique($reviewers)) !== count($reviewers)) {
            throw new InvalidArgumentException('A reviewer selection must be a non-empty list without duplicates.');
        }
        $roles = [
            new ExecutionRole('investigator', false, ['inspect', 'report']),
            new ExecutionRole('builder', true, ['inspect', 'mutate', 'validate']),
        ];
        foreach ($reviewers as $reviewer) {
            if (!ReviewerCatalog::isAvailable($reviewer)) {
                throw new InvalidArgumentException('Reviewer is unknown or not executable: ' . $reviewer);
            }
            $roles[] = ReviewerCatalog::role($reviewer);
        }
        $reviewStageIds = array_map(ReviewerCatalog::roleId(...), $reviewers);

        $stages = [
            self::agent('investigate', 'investigator', false, [], [StageOutcome::COMPLETED->value => 'build']),
            self::agent('build', 'builder', true, ['investigate'], [StageOutcome::COMPLETED->value => 'pre-review-validation']),
            self::deterministic('pre-review-validation', ['build'], [StageOutcome::PASS->value => $reviewStageIds[0], StageOutcome::FAILED->value => 'build']),
        ];
        foreach ($reviewStageIds as $index => $stageId) {
            $stages[] = self::agent($stageId, $stageId, false, $index === 0 ? ['build', 'pre-review-validation'] : [$reviewStageIds[$index - 1]], [
                StageOutcome::PASS->value => $reviewStageIds[$index + 1] ?? 'verify',
                StageOutcome::CHANGES_REQUIRED->value => 'build',
            ], ExecutionContextPolicy::FRESH_REQUIRED);
        }
        $stages[] = self::deterministic('verify', [$reviewStageIds[array_key_last($reviewStageIds)]], [StageOutcome::PASS->value => null]);

        return new self($this->name, $roles, $stages);
    }

    /**
     * The catalog reviewers whose review stages run after this profile's final mutating stage, in stage order: the
     * reviews the close gate binds to the final candidate. A review before a later mutator (hardened's correctness
     * review before hardening) or a stage without review capability does not count.
     *
     * @return list<string>
     */
    public function finalCandidateReviewers(): array
    {
        $lastMutating = -1;
        foreach ($this->stages as $index => $stage) {
            if ($stage->kind === ExecutionStageKind::AGENT && $stage->mayMutate) {
                $lastMutating = $index;
            }
        }
        $roles = [];
        foreach ($this->roles as $role) {
            $roles[$role->id] = $role;
        }
        $reviewers = [];
        foreach (array_slice($this->stages, $lastMutating + 1) as $stage) {
            $reviewer = $stage->roleId === null ? null : ReviewerCatalog::idForRole($stage->roleId);
            $role = $stage->roleId === null ? null : ($roles[$stage->roleId] ?? null);
            if ($reviewer !== null && $role !== null && $stage->kind === ExecutionStageKind::AGENT && !$stage->mayMutate
                && (in_array('review', $role->requiredCapabilities, true) || in_array('architecture-review', $role->requiredCapabilities, true))) {
                $reviewers[] = $reviewer;
            }
        }

        return $reviewers;
    }

    /**
     * This profile with a read-only, fresh-context review stage appended before verify for each $required reviewer that
     * does not already review the final candidate (#1511 slice 3). Every other stage and transition is kept; only the
     * stage that passed to verify now passes to the first appended review. Unchanged when nothing is missing.
     *
     * @param non-empty-list<string> $required requirable ReviewerCatalog ids, without duplicates
     */
    public function withRequiredReviewers(array $required): self
    {
        if ($this->name === ExecutionProfileName::MANUAL) {
            throw new InvalidArgumentException('A manual profile has no review stages and cannot satisfy required reviewers.');
        }
        foreach ($required as $reviewer) {
            // An advisory reviewer can run but never gates a Run, so it cannot be required (#1531).
            if (!ReviewerCatalog::isRequirable($reviewer)) {
                throw new InvalidArgumentException('Reviewer is unknown, not executable or advisory, so it cannot be required: ' . $reviewer);
            }
        }
        $missing = array_values(array_diff($required, $this->finalCandidateReviewers()));
        if ($missing === []) {
            return $this;
        }

        $stageIds = array_map(static fn (ExecutionStage $stage): string => $stage->id, $this->stages);
        $roleIds = array_map(static fn (ExecutionRole $role): string => $role->id, $this->roles);
        $roles = $this->roles;
        $appended = [];
        foreach ($missing as $reviewer) {
            $roleId = ReviewerCatalog::roleId($reviewer);
            if (!in_array($roleId, $roleIds, true)) {
                $roles[] = ReviewerCatalog::role($reviewer);
                $roleIds[] = $roleId;
            }
            // Hardened already has a correctness-review stage before hardening; the final-candidate review needs its own id.
            $stageId = in_array($roleId, $stageIds, true) ? $roleId . '-final' : $roleId;
            $stageIds[] = $stageId;
            $appended[] = ['id' => $stageId, 'role' => $roleId];
        }

        $stages = [];
        $tail = null;
        foreach ($this->stages as $stage) {
            if ($stage->id === 'verify') {
                continue;
            }
            if (($stage->transitions[StageOutcome::PASS->value] ?? null) !== 'verify') {
                $stages[] = $stage;
                continue;
            }
            $tail = $stage->id;
            $stages[] = new ExecutionStage(
                $stage->id,
                $stage->kind,
                $stage->roleId,
                $stage->mayMutate,
                $stage->requires,
                array_replace($stage->transitions, [StageOutcome::PASS->value => $appended[0]['id']]),
                $stage->contextPolicy,
                $stage->reviewRound,
            );
        }
        if ($tail === null || $tail === '') {
            throw new InvalidArgumentException('Execution profile ' . $this->name->value . ' has no stage that passes to verify.');
        }
        foreach ($appended as $index => $stage) {
            $stages[] = self::agent($stage['id'], $stage['role'], false, [$tail], [
                StageOutcome::PASS->value => $appended[$index + 1]['id'] ?? 'verify',
                StageOutcome::CHANGES_REQUIRED->value => 'build',
            ], ExecutionContextPolicy::FRESH_REQUIRED);
            $tail = $stage['id'];
        }
        $stages[] = self::deterministic('verify', [$tail], [StageOutcome::PASS->value => null]);

        return new self($this->name, $roles, $stages);
    }

    /**
     * This profile with its review chain as one review round, for a new plan: the chain is the given selection, or the
     * preset's own reviews without one. Each round stage then takes one verdict on the validated candidate, in any
     * order: it requires what the first review required, and verify, when it follows the round, requires every round stage.
     * The transitions stay those of the chain, so the plan still reads as one path; which stage is current while the
     * round is open, and where the complete round leads, is decided from the verdicts (ExecutionStateStore::accept()).
     * A chain of one review, the hardened profile and reviews appended for required reviewers are returned as they
     * are; so is the preset, which plans persisted before the round are compared with.
     *
     * @param non-empty-list<string>|null $reviewers the selection this profile was compiled with, if any
     */
    public function withReviewRound(?array $reviewers = null): self
    {
        if (!in_array($this->name, [ExecutionProfileName::SURGICAL, ExecutionProfileName::STANDARD], true)) {
            return $this;
        }
        $round = $reviewers !== null
            ? array_map(ReviewerCatalog::roleId(...), $reviewers)
            : array_map(
                static fn (ExecutionStage $stage): string => $stage->id,
                array_filter(self::firstParty($this->name)->stages, static fn (ExecutionStage $stage): bool => $stage->contextPolicy === ExecutionContextPolicy::FRESH_REQUIRED),
            );
        $round = array_values(array_filter($round, static fn (string $id): bool => $id !== ''));
        $byId = [];
        foreach ($this->stages as $stage) {
            $byId[$stage->id] = $stage;
        }
        if (count($round) < 2 || array_diff($round, array_keys($byId)) !== []) {
            return $this;
        }
        $first = $byId[$round[0]];
        $last = $round[array_key_last($round)];

        $stages = [];
        foreach ($this->stages as $stage) {
            if (in_array($stage->id, $round, true)) {
                $stages[] = new ExecutionStage($stage->id, $stage->kind, $stage->roleId, $stage->mayMutate, $first->requires, $stage->transitions, $stage->contextPolicy, true);
            } elseif ($stage->requires === [$last] && $stage->kind !== ExecutionStageKind::AGENT) {
                // The deterministic stage after the round waits for the whole round. A review stage appended for a
                // required reviewer is built as before: it follows the round's last stage.
                $stages[] = new ExecutionStage($stage->id, $stage->kind, $stage->roleId, $stage->mayMutate, $round, $stage->transitions, $stage->contextPolicy);
            } else {
                $stages[] = $stage;
            }
        }

        return new self($this->name, $this->roles, $stages);
    }

    /**
     * This profile with a FAILED route from verify back to build (#1518), for a plan that freezes a separate pre-review
     * validation list. The route is never taken automatically: a failed verify stops at Attention, and only a human
     * resolution with the repair route resumes build (#1528); the repaired candidate then passes the whole review chain
     * again. Every other stage and transition is kept; the presets and plans without that policy keep their PASS-only
     * verify. A profile without a deterministic verify stage (manual) is returned unchanged.
     */
    public function withVerifyRepair(): self
    {
        $stages = [];
        $changed = false;
        foreach ($this->stages as $stage) {
            if ($stage->id !== 'verify' || $stage->kind !== ExecutionStageKind::DETERMINISTIC) {
                $stages[] = $stage;
                continue;
            }
            $stages[] = new ExecutionStage(
                $stage->id,
                $stage->kind,
                $stage->roleId,
                $stage->mayMutate,
                $stage->requires,
                $stage->transitions + [StageOutcome::FAILED->value => 'build'],
                $stage->contextPolicy,
                $stage->reviewRound,
            );
            $changed = true;
        }

        return $changed ? new self($this->name, $this->roles, $stages) : $this;
    }

    /**
     * @param list<non-empty-string> $requires
     * @param array<string, non-empty-string|null> $transitions
     */
    private static function agent(
        string $id,
        string $role,
        bool $mayMutate,
        array $requires,
        array $transitions,
        ExecutionContextPolicy $contextPolicy = ExecutionContextPolicy::REUSE_ALLOWED,
    ): ExecutionStage {
        return new ExecutionStage(
            $id,
            ExecutionStageKind::AGENT,
            $role,
            $mayMutate,
            $requires,
            $transitions,
            $contextPolicy,
        );
    }

    /**
     * @param list<non-empty-string> $requires
     * @param array<string, non-empty-string|null> $transitions
     */
    private static function deterministic(string $id, array $requires, array $transitions): ExecutionStage
    {
        return new ExecutionStage($id, ExecutionStageKind::DETERMINISTIC, null, false, $requires, $transitions);
    }
}
