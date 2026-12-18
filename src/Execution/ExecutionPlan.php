<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

use InvalidArgumentException;
use RuntimeException;
use voku\AgentLoop\Init\InitReviewPolicySettings;
use voku\AgentLoop\Run\CanonicalJson;
use voku\AgentLoop\Run\GovernedRun;

/**
 * @phpstan-type RemoteAcceptance array{provider: string, workflow: string, events: non-empty-list<string>, covers: non-empty-array<string, non-empty-array<string, non-empty-list<string>>>}
 * @phpstan-type Workspace array{path: non-empty-string, prepare: list<non-empty-string>}
 * @phpstan-type ValidationPolicy array{pre_review: non-empty-list<string>, acceptance: non-empty-list<string>, remote_acceptance?: RemoteAcceptance}
 */
final readonly class ExecutionPlan
{
    /** The only CI provider remote acceptance reads (#1724). */
    public const string REMOTE_ACCEPTANCE_PROVIDER = 'github_actions';

    /**
     * @param array{path: non-empty-string, sha256: non-empty-string} $contractSource
     * @param list<ExecutionRole> $roles
     * @param list<ExecutionStage> $stages
     * @param int|null $reviewAttentionInterval the project's review budget frozen when the plan was prepared; null when the
     *                                          project configured none (and for every plan written before #1511), which
     *                                          means ExecutionStateStore::MAX_REVIEW_ROUNDS and keeps the payload unchanged
     * @param non-empty-list<string>|null $reviewers the project's reviewer selection the review stages were compiled from;
     *                                               null when the profile's own reviewers apply (payload unchanged)
     * @param non-empty-list<string>|null $requiredReviewers the project's mandatory reviewers; each must review the final
     *                                                       candidate in this plan; null when none (payload unchanged)
     * @param ValidationPolicy|null $validationPolicy the Contract's pre-review and acceptance command lists frozen when
     *        the plan was prepared (#1518); null when the Contract declared no pre-review list (and for every plan written
     *        before #1518): candidate validation and verify then run the current Contract's `validation` and the payload
     *        stays unchanged. `remote_acceptance` appears only in plans written by 0.21.35 and earlier, kept for their bytes
     *        and digest; remote acceptance is read from `.agent-loop/init.json` at the base commit instead
     *        (ExecutionPlanStore::remoteAcceptance(), #1724).
     * @param Workspace|null $workspace the Run's own worktree and the prepare commands `enter` runs there, frozen when
     *        the project's committed `contract.workspace` is `isolated` (#1724); null for a Run in the owner checkout,
     *        which keeps the payload unchanged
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
        public ?array $requiredReviewers = null,
        public ?array $validationPolicy = null,
        public ?array $workspace = null,
    ) {
        if ($this->workspace !== null) {
            self::workspace($this->workspace);
        }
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
        if ($this->requiredReviewers !== null) {
            $missing = $this->profile === ExecutionProfileName::MANUAL
                ? $this->requiredReviewers
                : array_diff($this->requiredReviewers, (new ExecutionProfile($this->profile, $this->roles, $this->stages))->finalCandidateReviewers());
            if ($missing !== []) {
                throw new InvalidArgumentException('Execution plan does not review its final candidate with required reviewer ' . implode(', ', $missing) . '.');
            }
        }
        if ($this->reviewers !== null && $this->reviewers !== $this->reviewerStageOrder()) {
            // The frozen selection is provenance for the stages; it must name exactly the catalog review stages, in order.
            throw new InvalidArgumentException('Execution plan reviewers must match its review stages in order.');
        }
        $this->assertValidationPolicy();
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
     * @param non-empty-list<string>|null $requiredReviewers the mandatory reviewers $profile was completed with, if any
     * @param ValidationPolicy|null $validationPolicy the lists
     *        to freeze; when given, verify also declares its FAILED route back to build (ExecutionProfile::withVerifyRepair()), which only a
     *        human-authorized repair takes (#1528)
     * @param Workspace|null $workspace the isolated Run's worktree and prepare commands to freeze, if any (#1724)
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
        ?array $requiredReviewers = null,
        ?array $validationPolicy = null,
        ?array $workspace = null,
    ): self {
        if ($validationPolicy !== null) {
            $profile = $profile->withVerifyRepair();
        }
        // A new plan reviews in one round (#1868); a plan persisted before that is loaded with the stages it has.
        $profile = $profile->withReviewRound($reviewers);

        return new self(
            $taskId,
            $runId,
            $contractRevision,
            $contractSource,
            $baseCommit,
            $profile->name,
            $profile->roles,
            $profile->stages,
            $preparedAt,
            $reviewAttentionInterval,
            $reviewers,
            $requiredReviewers,
            $validationPolicy,
            $workspace,
        );
    }

    /** The Run's own worktree when the plan froze an isolated workspace, or null for a Run in the owner checkout. */
    public function boundWorkspace(): ?string
    {
        return $this->workspace['path'] ?? null;
    }

    /**
     * A frozen workspace: an absolute worktree path and the one-line prepare commands `enter` runs there once.
     *
     * @param array<array-key, mixed> $value
     * @return Workspace
     */
    public static function workspace(array $value): array
    {
        $invalid = new InvalidArgumentException('Execution plan workspace must be {"path": <absolute path>, "prepare": <list of one-line commands>}.');
        if (array_keys($value) !== ['path', 'prepare']) {
            throw $invalid;
        }
        $path = $value['path'];
        $prepare = $value['prepare'];
        if (!is_string($path) || !str_starts_with($path, '/') || preg_match('/[\x00-\x1F\x7F]/', $path) === 1
            || !is_array($prepare) || !array_is_list($prepare)) {
            throw $invalid;
        }
        $commands = [];
        foreach ($prepare as $command) {
            if (!is_string($command) || trim($command) === '' || preg_match('/[\x00-\x1F\x7F]/', $command) === 1) {
                throw $invalid;
            }
            $commands[] = $command;
        }

        return ['path' => $path, 'prepare' => $commands];
    }

    /**
     * The commands deterministic stage `$stageId` runs and its PASS must report, in order: with a frozen validation
     * policy the pre-review list for candidate validation and the acceptance list otherwise; without one, the current
     * Contract's `$contractValidation`, as before #1518.
     *
     * @param list<string> $contractValidation
     * @return list<string>
     */
    public function requiredValidation(string $stageId, array $contractValidation): array
    {
        if ($this->validationPolicy === null) {
            return $contractValidation;
        }

        return ExecutionProfile::isCandidateValidationStage($stageId)
            ? $this->validationPolicy['pre_review']
            : $this->validationPolicy['acceptance'];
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

    /** @return list<string> the stages of this plan's review round, in plan order; empty for a plan without one */
    public function reviewRound(): array
    {
        $round = [];
        foreach ($this->stages as $stage) {
            if ($stage->reviewRound) {
                $round[] = $stage->id;
            }
        }

        return $round;
    }

    /**
     * The verdicts of the review round at the end of `$history`, by stage id: the pass and changes_required results of
     * round stages accepted after the latest result of any other stage. Before a round that other result is always the
     * candidate validation, so a verdict from before it never counts, also when the candidate is the same again.
     *
     * @param list<AcceptedStageResult> $history
     *
     * @return array<string, StageResult>
     */
    public function roundVerdicts(array $history): array
    {
        $round = $this->reviewRound();
        $verdicts = [];
        foreach (array_reverse($history) as $accepted) {
            $result = $accepted->result;
            if (!in_array($result->stageId, $round, true)) {
                break;
            }
            if (in_array($result->outcome, [StageOutcome::PASS, StageOutcome::CHANGES_REQUIRED], true)) {
                $verdicts[$result->stageId] ??= $result;
            }
        }

        return $verdicts;
    }

    /**
     * For each changes_required result of `$results`, in order, the number of the review round it belongs to. Every
     * changes_required of a stage outside the plan's review round is a round of its own; inside it, the round's
     * results share one number.
     *
     * @param list<StageResult> $results in the order they were accepted
     *
     * @return list<int>
     */
    public function changesRequiredRoundNumbers(array $results): array
    {
        $round = $this->reviewRound();
        $numbers = [];
        $count = 0;
        $roundCounted = false;
        foreach ($results as $result) {
            $inRound = in_array($result->stageId, $round, true);
            if (!$inRound) {
                $roundCounted = false;
            }
            if ($result->outcome !== StageOutcome::CHANGES_REQUIRED) {
                continue;
            }
            if (!$inRound || !$roundCounted) {
                ++$count;
            }
            $roundCounted = $inRound;
            $numbers[] = $count;
        }

        return $numbers;
    }

    /**
     * How often review asked for changes in `$results`: the count the review budget uses, in which a review round
     * with one or more changes_required counts once.
     *
     * @param list<StageResult> $results in the order they were accepted
     */
    public function changesRequiredRounds(array $results): int
    {
        return max([0, ...$this->changesRequiredRoundNumbers($results)]);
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
        ]) + ($this->validationPolicy === null ? [] : [
            // Written only for a Contract with a pre-review list, so every other plan keeps its pre-#1518 bytes and digest.
            'validation_policy' => $this->validationPolicy,
        ]) + ($this->workspace === null ? [] : [
            // Written only for an isolated Run (#1724), so every other plan keeps its bytes and digest.
            'workspace' => $this->workspace,
        ]);
    }

    /**
     * A frozen validation policy holds two non-empty command lists, and only such a plan declares a failed-verify route
     * back to build, taken only by a human-authorized repair (#1528); a plan without one keeps its PASS-only verify (#1518).
     */
    private function assertValidationPolicy(): void
    {
        $verifyRepair = null;
        foreach ($this->stages as $stage) {
            if ($stage->id === 'verify') {
                $verifyRepair = $stage->transitions[StageOutcome::FAILED->value] ?? null;
            }
        }
        if ($this->validationPolicy === null) {
            if ($verifyRepair !== null) {
                throw new InvalidArgumentException('Only an execution plan with a frozen validation policy routes a failed verify.');
            }

            return;
        }
        foreach (['pre_review', 'acceptance'] as $key) {
            $commands = $this->validationPolicy[$key];
            if (count(array_unique($commands)) !== count($commands)) {
                throw new InvalidArgumentException('Execution plan validation_policy.' . $key . ' must be a non-empty list of distinct commands.');
            }
            foreach ($commands as $command) {
                if (trim($command) === '' || trim($command) !== $command) {
                    throw new InvalidArgumentException('Execution plan validation_policy.' . $key . ' must hold trimmed, non-empty commands.');
                }
            }
        }
        if ($this->stages !== [] && $verifyRepair !== 'build') {
            throw new InvalidArgumentException('An execution plan with a frozen validation policy must route a failed verify to build.');
        }
        if (array_key_exists('remote_acceptance', $this->validationPolicy)) {
            self::remoteAcceptance($this->validationPolicy['remote_acceptance'], $this->validationPolicy['acceptance']);
        }
    }

    /**
     * The remote acceptance coverage `$value` declares for `$acceptance` (#1724), or an InvalidArgumentException naming
     * what is wrong: provider `github_actions`, the trusted workflow file under `.github/workflows/`, a non-empty list
     * of distinct events, and `covers`, which maps each acceptance command, and only those, to the CI jobs and the
     * names of the steps in them that run it. Lists keep their order; covers follows the acceptance order.
     *
     * @param list<string>|null $acceptance the acceptance list `covers` must name exactly; null checks only its shape
     *
     * @return RemoteAcceptance
     */
    public static function remoteAcceptance(mixed $value, ?array $acceptance): array
    {
        if (!is_array($value) || array_is_list($value)) {
            throw new InvalidArgumentException('must be an object with provider, workflow, events and covers');
        }
        $keys = array_map(strval(...), array_keys($value));
        sort($keys);
        if ($keys !== ['covers', 'events', 'provider', 'workflow']) {
            throw new InvalidArgumentException('must hold exactly provider, workflow, events and covers');
        }
        if ($value['provider'] !== self::REMOTE_ACCEPTANCE_PROVIDER) {
            throw new InvalidArgumentException('provider must be ' . self::REMOTE_ACCEPTANCE_PROVIDER);
        }
        $workflow = $value['workflow'];
        if (!is_string($workflow) || preg_match('#^\.github/workflows/[A-Za-z0-9_.-]+\.ya?ml$#D', $workflow) !== 1) {
            throw new InvalidArgumentException('workflow must name a file .github/workflows/<name>.yml or .yaml');
        }
        $events = self::distinctNames($value['events'], 'events');
        foreach ($events as $event) {
            if (preg_match('/^[a-z_]+$/D', $event) !== 1) {
                throw new InvalidArgumentException('events must be GitHub event names such as pull_request or push');
            }
        }
        $covers = $value['covers'];
        if (!is_array($covers) || array_is_list($covers)) {
            throw new InvalidArgumentException('covers must be an object keyed by the acceptance commands');
        }
        $declared = array_map(strval(...), array_keys($covers));
        $acceptance ??= $declared;
        $expected = $acceptance;
        sort($declared);
        sort($expected);
        if ($declared !== $expected) {
            throw new InvalidArgumentException(sprintf(
                'covers must name exactly the acceptance commands (%s), not %s',
                implode(', ', $acceptance),
                implode(', ', $declared),
            ));
        }
        $normalized = [];
        foreach ($acceptance as $command) {
            $jobs = $covers[$command];
            if (!is_array($jobs) || $jobs === [] || array_is_list($jobs)) {
                throw new InvalidArgumentException('covers.' . $command . ' must map each CI job name to the step names that run the command');
            }
            $normalized[$command] = [];
            foreach (array_map(strval(...), array_keys($jobs)) as $job) {
                if (trim($job) === '' || trim($job) !== $job || preg_match('/[\x00-\x1F\x7F]/', $job) === 1) {
                    throw new InvalidArgumentException('covers.' . $command . ' must name its jobs as non-empty one-line names');
                }
                $normalized[$command][$job] = self::distinctNames($jobs[$job], 'covers.' . $command . '.' . $job);
            }
        }
        if ($normalized === []) {
            throw new InvalidArgumentException('covers must name the acceptance commands');
        }

        return ['provider' => self::REMOTE_ACCEPTANCE_PROVIDER, 'workflow' => $workflow, 'events' => $events, 'covers' => $normalized];
    }

    /** @return non-empty-list<string> */
    private static function distinctNames(mixed $value, string $key): array
    {
        if (!is_array($value) || $value === [] || !array_is_list($value)) {
            throw new InvalidArgumentException($key . ' must be a non-empty list of names');
        }
        $names = [];
        foreach ($value as $name) {
            if (!is_string($name) || trim($name) === '' || trim($name) !== $name || preg_match('/[\x00-\x1F\x7F]/', $name) === 1 || in_array($name, $names, true)) {
                throw new InvalidArgumentException($key . ' must list distinct, non-empty one-line names');
            }
            $names[] = $name;
        }

        return $names;
    }

    /** @return array{attention_every_changes_required?: int, reviewers?: non-empty-list<string>, required_reviewers?: non-empty-list<string>} */
    private function reviewPolicy(): array
    {
        return ($this->reviewAttentionInterval === null ? [] : ['attention_every_changes_required' => $this->reviewAttentionInterval])
            + ($this->reviewers === null ? [] : ['reviewers' => $this->reviewers])
            + ($this->requiredReviewers === null ? [] : ['required_reviewers' => $this->requiredReviewers]);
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
