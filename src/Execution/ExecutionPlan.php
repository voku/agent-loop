<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

use InvalidArgumentException;
use RuntimeException;
use voku\AgentLoop\Init\InitReviewPolicySettings;
use voku\AgentLoop\Run\CanonicalJson;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentLoop\Workflow\TaskContract;

final readonly class ExecutionPlan
{
    /**
     * @param array{path: non-empty-string, sha256: non-empty-string} $contractSource
     * @param list<ExecutionRole> $roles
     * @param list<ExecutionStage> $stages
     * @param int|null $reviewAttentionInterval the project's review budget frozen when the plan was prepared; null when the
     *                                          project configured none (and for every plan written before #1511), which
     *                                          means ExecutionStateStore::MAX_REVIEW_ROUNDS and keeps the payload unchanged
     * @param non-empty-list<string>|null $reviewers the project's reviewer selection the review stages were compiled from;
     *                                               null when the profile's own reviewers apply (payload unchanged)
     * @param array{pre_review: non-empty-list<string>, acceptance: non-empty-list<string>}|null $validationCommands
     *        the approved pre-review and acceptance command lists frozen when the plan was prepared (#1518); null when the
     *        Contract declared no pre-review list (and for every plan written before #1518), which means every stage runs
     *        the Contract's validation list and keeps the payload unchanged
     */
    public function __construct(
        public string $taskId,
        public string $runId,
        public int $contractRevision,
        public array $contractSource,
        public ?string $baseCommit,
        public ExecutionProfileName $profile,
        public array $roles,
        public array $stages,
        public string $preparedAt,
        public ?int $reviewAttentionInterval = null,
        public ?array $reviewers = null,
        public ?array $validationCommands = null,
    ) {
        if ($this->reviewAttentionInterval !== null
            && ($this->reviewAttentionInterval < InitReviewPolicySettings::MIN || $this->reviewAttentionInterval > InitReviewPolicySettings::MAX)) {
            throw new InvalidArgumentException(sprintf(
                'Execution plan review budget must be from %d to %d.',
                InitReviewPolicySettings::MIN,
                InitReviewPolicySettings::MAX,
            ));
        }
        if ($this->reviewers !== null
            && !in_array($this->profile->value, InitReviewPolicySettings::REVIEWERS_APPLY_TO_PROFILES, true)) {
            throw new InvalidArgumentException('Only surgical and standard execution plans take a reviewer selection.');
        }
        if ($this->reviewers !== null && $this->reviewers !== $this->reviewerStageOrder()) {
            // The frozen selection is provenance for the stages; it must name exactly the catalog review stages, in order.
            throw new InvalidArgumentException('Execution plan reviewers must match its review stages in order.');
        }
        if ($this->taskId === '' || $this->runId === '' || $this->contractRevision < 1) {
            throw new InvalidArgumentException('Execution plan requires task, Run, and positive Contract revision.');
        }
        if (preg_match('/^sha256:[a-f0-9]{64}$/', $this->contractSource['sha256']) !== 1) {
            throw new InvalidArgumentException('Execution plan requires a sha256 Contract source binding.');
        }

        $roles = [];
        foreach ($this->roles as $role) {
            if (isset($roles[$role->id])) {
                throw new InvalidArgumentException('Duplicate execution role id: ' . $role->id);
            }
            $roles[$role->id] = $role;
        }

        $stages = [];
        foreach ($this->stages as $stage) {
            if (isset($stages[$stage->id])) {
                throw new InvalidArgumentException('Duplicate execution stage id: ' . $stage->id);
            }
            if ($stage->roleId !== null && !isset($roles[$stage->roleId])) {
                throw new InvalidArgumentException('Execution stage references unknown role: ' . $stage->roleId);
            }
            $stages[$stage->id] = $stage;
        }
        foreach ($this->stages as $stage) {
            foreach ($stage->requires as $required) {
                if (!isset($stages[$required])) {
                    throw new InvalidArgumentException(sprintf('Execution stage %s requires unknown stage %s.', $stage->id, $required));
                }
            }
            foreach ($stage->transitions as $next) {
                if ($next !== null && !isset($stages[$next])) {
                    throw new InvalidArgumentException(sprintf('Execution stage %s transitions to unknown stage %s.', $stage->id, $next));
                }
            }
        }
    }

    /**
     * @param array{path: non-empty-string, sha256: non-empty-string} $contractSource
     * @param non-empty-list<string>|null $reviewers the selection $profile was compiled with, if any
     * @param array{pre_review: non-empty-list<string>, acceptance: non-empty-list<string>}|null $validationCommands
     */
    public static function resolve(
        ExecutionProfile $profile,
        string $taskId,
        string $runId,
        int $contractRevision,
        array $contractSource,
        ?string $baseCommit,
        string $preparedAt,
        ?int $reviewAttentionInterval = null,
        ?array $reviewers = null,
        ?array $validationCommands = null,
    ): self {
        return new self(
            $taskId,
            $runId,
            $contractRevision,
            $contractSource,
            $baseCommit,
            $profile->name,
            $profile->roles,
            $validationCommands === null ? $profile->stages : self::withFinalValidationRepair($profile->stages),
            $preparedAt,
            $reviewAttentionInterval,
            $reviewers,
            $validationCommands,
        );
    }

    /**
     * The commands `$stageId` runs: a plan with frozen validation commands gives candidate-validation stages the
     * approved pre-review list and every other stage the acceptance list; a plan without them (no pre-review list, or
     * prepared before #1518) gives every stage the Contract's validation list, as before.
     *
     * @return list<string>
     */
    public function validationCommandsFor(string $stageId, TaskContract $contract): array
    {
        if ($this->validationCommands === null) {
            return $contract->validation;
        }

        return ExecutionProfile::isCandidateValidationStage($stageId)
            ? $this->validationCommands['pre_review']
            : $this->validationCommands['acceptance'];
    }

    /** Whether a failed acceptance command at verify may route to repair (#1518); only plans that froze the lists. */
    public function routesFinalValidationFailure(): bool
    {
        return $this->validationCommands !== null;
    }

    /**
     * The profile's stages with a `failed` transition from verify to the mutating stage the last candidate-validation
     * stage before it repairs in (build, or hardening in the hardened profile). Whether a given verify failure takes it
     * is decided when the result is accepted: only a failed acceptance command does.
     *
     * @param list<ExecutionStage> $stages
     * @return list<ExecutionStage>
     */
    private static function withFinalValidationRepair(array $stages): array
    {
        $repairStageId = null;
        foreach ($stages as $stage) {
            if (ExecutionProfile::isCandidateValidationStage($stage->id)) {
                $repairStageId = $stage->transitions[StageOutcome::FAILED->value] ?? $repairStageId;
            }
        }
        if ($repairStageId === null) {
            return $stages;
        }

        return array_map(
            static fn (ExecutionStage $stage): ExecutionStage => $stage->id !== 'verify' || $stage->kind !== ExecutionStageKind::DETERMINISTIC
                ? $stage
                : new ExecutionStage(
                    $stage->id,
                    $stage->kind,
                    $stage->roleId,
                    $stage->mayMutate,
                    $stage->requires,
                    $stage->transitions + [StageOutcome::FAILED->value => $repairStageId],
                    $stage->contextPolicy,
                ),
            $stages,
        );
    }

    /** Every this-many-th `changes_required` of the Run opens human Attention; never unbounded. */
    public function reviewAttentionEvery(): int
    {
        return $this->reviewAttentionInterval ?? ExecutionStateStore::MAX_REVIEW_ROUNDS;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->payload() + ['digest' => $this->digest()];
    }

    /**
     * Whether this plan belongs to `$run` at the Contract revision and source its execution is anchored to:
     * the Run's own, or, once the Run continued under a carried approval (#1263), the revision this plan was
     * prepared for. The plan is never rewritten for a continuation.
     */
    public function isBoundToRun(GovernedRun $run): bool
    {
        return $this->taskId === $run->taskId
            && $this->runId === $run->runId
            && $this->contractRevision === $run->executionAnchorRevision()
            && $this->contractSource === $run->executionAnchorSource();
    }

    public function digest(): string
    {
        return 'sha256:' . hash('sha256', CanonicalJson::pretty($this->payload()));
    }

    public function firstStageId(): ?string
    {
        return $this->stages[0]->id ?? null;
    }

    public function stage(string $stageId): ExecutionStage
    {
        foreach ($this->stages as $stage) {
            if ($stage->id === $stageId) {
                return $stage;
            }
        }

        throw new RuntimeException('Execution plan has no stage ' . $stageId . '.');
    }

    public function canReachStage(string $fromStageId, string $targetStageId): bool
    {
        $pending = [$fromStageId];
        $visited = [];
        while ($pending !== []) {
            $stageId = array_pop($pending);
            if (isset($visited[$stageId])) {
                continue;
            }
            if ($stageId === $targetStageId) {
                return true;
            }
            $visited[$stageId] = true;
            foreach ($this->stage($stageId)->transitions as $nextStageId) {
                if ($nextStageId !== null && !isset($visited[$nextStageId])) {
                    $pending[] = $nextStageId;
                }
            }
        }

        return false;
    }

    public function requiresContextId(string $stageId): bool
    {
        $stage = $this->stage($stageId);
        if ($stage->kind !== ExecutionStageKind::AGENT) {
            return false;
        }
        if ($stage->contextPolicy === ExecutionContextPolicy::FRESH_REQUIRED) {
            return true;
        }

        foreach ($this->stages as $candidateStage) {
            if ($candidateStage->contextPolicy === ExecutionContextPolicy::FRESH_REQUIRED
                && in_array($stage->id, $candidateStage->requires, true)) {
                return true;
            }
        }

        return false;
    }

    public function role(string $roleId): ExecutionRole
    {
        foreach ($this->roles as $role) {
            if ($role->id === $roleId) {
                return $role;
            }
        }

        throw new RuntimeException('Execution plan has no role ' . $roleId . '.');
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return [
            'schema_version' => '1.0',
            'kind' => 'governed_execution_plan',
            'task_id' => $this->taskId,
            'run_id' => $this->runId,
            'contract_revision' => $this->contractRevision,
            'contract_source' => $this->contractSource,
            'base_commit' => $this->baseCommit,
            'profile' => $this->profile->value,
            'roles' => array_map(static fn (ExecutionRole $role): array => $role->toArray(), $this->roles),
            'stages' => array_map(static fn (ExecutionStage $stage): array => $stage->toArray(), $this->stages),
            'prepared_at' => $this->preparedAt,
        ] + ($this->reviewPolicy() === [] ? [] : [
            // Written only when the project configured a policy, so a plan without one keeps its pre-#1511 bytes and digest.
            'review_policy' => $this->reviewPolicy(),
        ]) + ($this->validationCommands === null ? [] : [
            // Written only when the Contract declared a pre-review list, so a plan without one keeps its pre-#1518 digest.
            'validation_commands' => $this->validationCommands,
        ]);
    }

    /** @return array{attention_every_changes_required?: int, reviewers?: non-empty-list<string>} */
    private function reviewPolicy(): array
    {
        return ($this->reviewAttentionInterval === null ? [] : ['attention_every_changes_required' => $this->reviewAttentionInterval])
            + ($this->reviewers === null ? [] : ['reviewers' => $this->reviewers]);
    }

    /** @return list<string> the catalog reviewers of this plan's agent stages, in stage order */
    private function reviewerStageOrder(): array
    {
        $reviewers = [];
        foreach ($this->stages as $stage) {
            $reviewer = $stage->roleId === null ? null : ReviewerCatalog::idForRole($stage->roleId);
            if ($reviewer !== null) {
                $reviewers[] = $reviewer;
            }
        }

        return $reviewers;
    }
}
