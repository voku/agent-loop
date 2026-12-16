<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

use RuntimeException;
use voku\AgentLoop\Init\InitReviewPolicySettings;
use voku\AgentLoop\Workflow\TaskContract;

/**
 * The review chain a task's execution plan will run (#1511 slice 3), resolved in one place for plan preparation,
 * profile selection and the pre-plan manifest.
 *
 * Precedence: the profile preset, then the project policy committed at the Contract base commit (`review.reviewers`,
 * `review.required_reviewers`, the budget), then the authorized task override recorded with the profile selection
 * (`workflow execution-profile --reviewers`). The execution plan freezes the result.
 *
 * Required reviewers are a floor no lower layer can remove: manual is refused while any is configured, an explicit
 * reviewer sequence that omits one is refused, and a profile without one reviewing its final candidate gets it
 * appended before verify, where the close gate binds its PASS to the final candidate.
 */
final readonly class EffectiveReviewPolicy
{
    public const string SOURCE_PRESET = 'preset';
    public const string SOURCE_COMMITTED = 'committed_config';
    public const string SOURCE_TASK = 'task_override';

    /**
     * @param non-empty-list<string>|null $reviewers the reviewer sequence the profile was compiled with; null keeps the preset's
     * @param non-empty-list<string>|null $requiredReviewers
     * @param bool $configured whether the project or the task set any review policy (budget, reviewers, required reviewers)
     */
    private function __construct(
        public ExecutionProfile $profile,
        public ?int $reviewAttentionInterval,
        public ?array $reviewers,
        public string $reviewersSource,
        public ?array $requiredReviewers,
        public bool $configured,
    ) {
    }

    /** @throws RuntimeException `REVIEW_POLICY_INVALID` or `REVIEW_POLICY_REQUIRED`, before any plan is written */
    public static function resolve(string $rootPath, TaskContract $contract): self
    {
        $selections = new ExecutionProfileSelectionStore($rootPath);

        return self::forSelection($rootPath, $contract, $selections->resolve($contract), $selections->resolveReviewers($contract));
    }

    /**
     * The policy a selection would produce, so a selection is refused before it is written rather than at enter.
     *
     * @param non-empty-list<string>|null $taskReviewers
     *
     * @throws RuntimeException `REVIEW_POLICY_INVALID` or `REVIEW_POLICY_REQUIRED`
     */
    public static function forSelection(string $rootPath, TaskContract $contract, ExecutionProfileName $name, ?array $taskReviewers): self
    {
        $settings = new InitReviewPolicySettings($rootPath);
        // Read for manual too: a mandatory reviewer forbids manual, and unreadable config may hide one.
        $required = $settings->committedRequiredReviewers($contract->baseCommit);
        if ($name === ExecutionProfileName::MANUAL) {
            // A documentation-only Contract needs no review (#1868, decision 9): the committed
            // review.documentation_paths list is as much committed policy as the required reviewers.
            if (!$settings->documentationOnly($contract->baseCommit, $contract->scope)) {
                self::assertSatisfiable($contract->taskId, $name, null, $required);
            }

            return new self(ExecutionProfile::firstParty($name), null, null, self::SOURCE_PRESET, null, $required !== null);
        }

        $policy = $settings->committedPolicy($contract->baseCommit);
        $applies = in_array($name->value, InitReviewPolicySettings::REVIEWERS_APPLY_TO_PROFILES, true);
        if ($taskReviewers !== null && !$applies) {
            throw new RuntimeException('REVIEW_POLICY_INVALID: the task reviewer selection applies only to surgical and standard, not ' . $name->value . '. No execution plan was written.');
        }
        $reviewers = $applies ? ($taskReviewers ?? $policy['reviewers']) : null;
        $source = $taskReviewers !== null ? self::SOURCE_TASK : ($reviewers !== null ? self::SOURCE_COMMITTED : self::SOURCE_PRESET);
        self::assertSatisfiable($contract->taskId, $name, $reviewers, $required);

        $profile = ExecutionProfile::firstParty($name);
        if ($reviewers !== null) {
            $profile = $profile->withReviewers($reviewers);
        }
        if ($required !== null) {
            $profile = $profile->withRequiredReviewers($required);
        }

        return new self(
            $profile,
            $policy['attention_every_changes_required'],
            $reviewers,
            $source,
            $required,
            $taskReviewers !== null || array_filter($policy, static fn (mixed $value): bool => $value !== null) !== [],
        );
    }

    /**
     * Refuses a profile or explicit reviewer sequence that cannot run every required reviewer.
     *
     * @param non-empty-list<string>|null $reviewers an explicit sequence (committed or task override)
     * @param non-empty-list<string>|null $required
     *
     * @throws RuntimeException `REVIEW_POLICY_REQUIRED`
     */
    public static function assertSatisfiable(string $taskId, ExecutionProfileName $profile, ?array $reviewers, ?array $required): void
    {
        if ($required === null) {
            return;
        }
        if ($profile === ExecutionProfileName::MANUAL) {
            throw new RuntimeException(sprintf(
                'REVIEW_POLICY_REQUIRED: %s requires reviewer %s for every Run, and the manual profile has no review stages. Select surgical, standard or hardened (agent-loop workflow execution-profile %s --profile standard --by <actor>), or remove the requirement in a new commit and plan the task again. No execution plan was written.',
                InitReviewPolicySettings::REQUIRED_REVIEWERS_KEY,
                implode(', ', $required),
                $taskId,
            ));
        }
        $missing = $reviewers === null ? [] : array_values(array_diff($required, $reviewers));
        if ($missing !== []) {
            throw new RuntimeException(sprintf(
                'REVIEW_POLICY_REQUIRED: the reviewer sequence %s omits required reviewer %s from %s. Add it where it should run, for example --reviewers %s, or omit --reviewers to keep the committed sequence. No execution plan was written.',
                implode(', ', $reviewers),
                implode(', ', $missing),
                InitReviewPolicySettings::REQUIRED_REVIEWERS_KEY,
                implode(',', [...$reviewers, ...$missing]),
            ));
        }
    }

    /** @return list<string> the review stages the plan will run, in order (hardened's independent verification is no review) */
    public function reviewStageIds(): array
    {
        return self::reviewStages($this->profile->roles, $this->profile->stages);
    }

    /**
     * @param list<ExecutionRole>  $roles
     * @param list<ExecutionStage> $stages
     *
     * @return list<string> the stages of $stages whose role reviews, in order
     */
    public static function reviewStages(array $roles, array $stages): array
    {
        $reviewing = [];
        foreach ($roles as $role) {
            if (in_array('review', $role->requiredCapabilities, true) || in_array('architecture-review', $role->requiredCapabilities, true)) {
                $reviewing[$role->id] = true;
            }
        }
        $ids = [];
        foreach ($stages as $stage) {
            if ($stage->kind === ExecutionStageKind::AGENT && !$stage->mayMutate && isset($reviewing[$stage->roleId ?? ''])) {
                $ids[] = $stage->id;
            }
        }

        return $ids;
    }
}
