<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

use JsonException;
use RuntimeException;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\Init\InitContractSettings;
use voku\AgentLoop\Init\InitReviewPolicySettings;
use voku\AgentLoop\PathResolver;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\CanonicalJson;
use voku\AgentLoop\Run\ClosedRunRecord;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunRetirementStore;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;

/**
 * @phpstan-import-type RemoteAcceptance from ExecutionPlan
 * @phpstan-import-type ValidationPolicy from ExecutionPlan
 * @phpstan-import-type Workspace from ExecutionPlan
 */
final readonly class ExecutionPlanStore
{
    public function __construct(private string $rootPath)
    {
    }

    public function prepare(GovernedRun $run, TaskContract $contract): ExecutionPlan
    {
        if ($contract->status !== TaskContract::APPROVED) {
            throw new RuntimeException('Execution plan preparation requires an approved Contract.');
        }
        if ($run->taskId !== $contract->taskId
            || $run->contractRevision !== $contract->revision
            || $run->contractSource['sha256'] !== $this->contractSha($contract)) {
            throw new RuntimeException('Governed Run does not match the approved Contract for execution planning.');
        }

        // Fast path without the lock: an existing plan is immutable and only ever read back.
        $existing = $this->find($contract->taskId);
        if ($existing !== null) {
            return $this->existingFor($existing, $run);
        }

        return (new TaskContractStore($this->rootPath))->withExecutionPlanLock(
            $contract->taskId,
            fn (): ExecutionPlan => $this->prepareLocked($run, $contract),
        );
    }

    /**
     * Refuse, writing nothing, a Contract whose execution plan prepare() could not resolve: an invalid or unsatisfiable
     * review policy, or an external profile without an exact Git base commit (#1482). WorkflowRunPreparer asks before it
     * creates a Session or Run, so a refused `enter` leaves no partial durable state. A plan the Run keeps (one bound
     * to the Run of this revision, or the plan a carried continuation keeps) is not resolved again.
     *
     * @throws RuntimeException the refusal prepare() would raise after the Run was written
     */
    public function assertPreparable(TaskContract $contract): void
    {
        $runs = new GovernedRunStore($this->rootPath);
        $run = $runs->findForContract($contract);
        $existing = $this->find($contract->taskId);
        if (($run !== null && $existing !== null && $existing->isBoundToRun($run)) || $runs->continuesCarriedRun($contract)) {
            return;
        }

        $baseCommit = $this->effectiveBaseCommit($contract, EffectiveReviewPolicy::resolve($this->rootPath, $contract)->profile->name);
        // An invalid contract.validation.remote_acceptance at the base refuses here too, before a Run is written.
        $this->validationPolicy($contract, $baseCommit);
    }

    /**
     * Re-read the Contract, the Run and the plan under the Contract mutation lock, so a continuation committed
     * after the caller read `$run` cannot leave a plan bound to the revision the Run has left.
     */
    private function prepareLocked(GovernedRun $run, TaskContract $contract): ExecutionPlan
    {
        $current = (new TaskContractStore($this->rootPath))->find($contract->taskId);
        $currentRun = $current === null ? null : (new GovernedRunStore($this->rootPath))->findForContract($current);
        if ($current === null
            || $current->toArray() !== $contract->toArray()
            || $currentRun === null
            || $currentRun->toArray() !== $run->toArray()) {
            throw new RuntimeException(sprintf(
                'Governed Run %s or its Contract changed while its execution plan was prepared; run the command again.',
                $run->runId,
            ));
        }

        $existing = $this->find($contract->taskId);
        if ($existing !== null) {
            return $this->existingFor($existing, $run);
        }
        if ($run->executionAnchor !== null) {
            // The plan this Run continued with is gone; a new one would bind a revision nothing anchors to.
            throw $this->lostPlan($run, 'Execution plan of the continued governed Run %s is missing.');
        }

        // Preset, then the policy committed at the Contract base commit, then the authorized task override: frozen here.
        // An invalid or unsatisfiable policy refuses preparation before any plan is written.
        $policy = EffectiveReviewPolicy::resolve($this->rootPath, $contract);
        $baseCommit = $this->effectiveBaseCommit($contract, $policy->profile->name);
        $plan = ExecutionPlan::resolve(
            $policy->profile,
            $run->taskId,
            $run->runId,
            $run->contractRevision,
            $this->contractSource($run),
            $baseCommit,
            $run->preparedAt,
            $policy->reviewAttentionInterval,
            $policy->reviewers,
            $policy->requiredReviewers,
            $this->validationPolicy($contract, $baseCommit),
            $this->workspace($run, $baseCommit),
        );
        // The plan of this Run is gone but its stage results are not: only the plan they were recorded for continues them.
        $state = (new ExecutionStateStore($this->rootPath))->find($run->taskId);
        if ($state !== null && $state->runId === $run->runId && !hash_equals($state->executionPlanDigest, $plan->digest())) {
            throw $this->lostPlan($run, 'Execution plan of the governed Run %s is missing, and a new one does not match its recorded stage results.');
        }
        $this->write($plan);

        return $plan;
    }

    private function lostPlan(GovernedRun $run, string $problem): RuntimeException
    {
        return new RuntimeException(sprintf($problem, $run->runId) . sprintf(
            ' Restore %s from a copy, or plan the task again with agent-loop workflow plan %s --supersede.',
            PathResolver::relativeTo($this->rootPath, $this->path($run->taskId)),
            $run->taskId,
        ));
    }

    /**
     * Frozen only for a Contract with a pre-review list (#1518), so a later Contract edit cannot change what the plan
     * runs or requires. Without one the plan reads the Contract's validation as before and its payload is unchanged.
     * An invalid `contract.validation.remote_acceptance` at `$baseCommit` refuses the plan here, for every Contract; the
     * plan stores no copy of it, since remoteAcceptance() reads it from that commit (#1724).
     *
     * @return ValidationPolicy|null
     */
    private function validationPolicy(TaskContract $contract, ?string $baseCommit): ?array
    {
        $this->remoteAcceptanceAt($baseCommit, $contract->validation);
        $preReview = $contract->preReviewValidation;
        if ($preReview === []) {
            return null;
        }
        $acceptance = $contract->validation;
        if ($acceptance === []) {
            throw new RuntimeException('A Contract with pre-review validation requires acceptance validation commands; no execution plan was written.');
        }

        return ['pre_review' => $preReview, 'acceptance' => $acceptance];
    }

    /**
     * The CI coverage that may stand in for `$plan`'s verify (#1724), or null: verify then runs the acceptance list
     * locally. The single source is `contract.validation.remote_acceptance` in `.agent-loop/init.json` as committed at
     * the plan's base commit, which no later edit can change; a pre-review list is not needed. A plan written before
     * this read keeps its own copy in `validation_policy` only for its bytes and digest; it is the same declaration.
     *
     * @return RemoteAcceptance|null
     */
    public function remoteAcceptance(ExecutionPlan $plan): ?array
    {
        return $this->remoteAcceptanceAt($plan->baseCommit, $plan->requiredValidation('verify', (new TaskContractStore($this->rootPath))->load($plan->taskId)->validation));
    }

    /**
     * @param list<string> $acceptance
     *
     * @return RemoteAcceptance|null
     */
    private function remoteAcceptanceAt(?string $baseCommit, array $acceptance): ?array
    {
        return $acceptance === [] ? null : (new InitContractSettings($this->rootPath))->committedRemoteAcceptance($baseCommit, $acceptance);
    }

    /**
     * The Run's own worktree when the project's `contract.workspace`, as committed at `$baseCommit`, is `isolated`
     * (#1724): a fixed path next to the owner checkout, never inside it, plus the committed `contract.validation.prepare`
     * commands `enter` runs there once. Null keeps the Run in the owner checkout: a shared or unreadable policy, no Git
     * base, or a project root that is itself a linked worktree, which a host or Runner already isolated, so no nested
     * or competing worktree is created.
     *
     * @return Workspace|null
     */
    private function workspace(GovernedRun $run, ?string $baseCommit): ?array
    {
        $settings = new InitContractSettings($this->rootPath);
        if ($baseCommit === null || $settings->committedWorkspace($baseCommit) !== InitContractSettings::WORKSPACE_ISOLATED) {
            return null;
        }
        $root = realpath($this->rootPath);
        if (!is_string($root) || (new CandidateWorkspaceIdentity())->isLinkedWorktree($root)) {
            return null;
        }
        $path = dirname($root) . '/' . basename($root) . '.agent-loop-runs/'
            . preg_replace('/[^A-Za-z0-9._-]/', '-', $run->taskId) . '-' . substr(hash('sha256', $run->runId), 0, 12);

        return ExecutionPlan::workspace(['path' => $path, 'prepare' => $settings->committedValidation($baseCommit)['prepare']]);
    }

    private function existingFor(ExecutionPlan $existing, GovernedRun $run): ExecutionPlan
    {
        if (!$existing->isBoundToRun($run)) {
            throw new RuntimeException('Existing execution plan is not bound to the current governed Run.');
        }

        return $existing;
    }

    public function find(string $taskId): ?ExecutionPlan
    {
        return $this->findAt($this->path($taskId), $taskId);
    }

    /** The plan of a current or an archived Run, with the same checks. */
    public function findAt(string $path, string $taskId): ?ExecutionPlan
    {
        if (!is_file($path)) {
            return null;
        }
        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            throw new RuntimeException('Unable to read execution plan: ' . $path);
        }

        return $this->decode($contents, $path, $taskId);
    }

    /**
     * The worktree an isolated Run works in (#1724): the path the plan bound to the task's current, unclosed Run, or
     * null for a Run in the owner checkout. The front doors use it whenever `--workspace` is omitted, so every stage,
     * repair, verify and finish of that Run sees the same workspace.
     */
    public function boundWorkspace(string $taskId): ?string
    {
        // A plan without a bound worktree (every unconfigured or shared project) reads nothing else.
        $plan = $this->find($taskId);
        $bound = $plan?->boundWorkspace();
        if ($plan === null || $bound === null || ClosedRunRecord::find($this->rootPath, $taskId) !== null) {
            return null;
        }
        $run = (new GovernedRunStore($this->rootPath))->find($taskId);
        // A retired Run is terminal like a closed one: it no longer claims its worktree.
        if ($run === null || !$plan->isBoundToRun($run) || (new RunRetirementStore($this->rootPath))->findForRun($run) !== null) {
            return null;
        }

        return $bound;
    }

    /**
     * The worktrees that earlier isolated Runs of the task left with work in them, while the Run in $workspace has none
     * yet. A new revision starts in a new worktree at the Contract base, so nothing of that work is in it.
     *
     * @return list<string>
     */
    public function earlierWork(string $workspace, string $baseCommit): array
    {
        $identity = new CandidateWorkspaceIdentity();
        if (!is_dir($workspace) || $identity->holdsWork($workspace, $baseCommit)) {
            return [];
        }
        // The same task: only the Run at the end of the name differs.
        $name = '/^' . preg_quote(substr(basename($workspace), 0, -12), '/') . '[0-9a-f]{12}$/D';
        $found = [];
        foreach (scandir(dirname($workspace)) ?: [] as $entry) {
            $path = dirname($workspace) . '/' . $entry;
            if ($path === $workspace || preg_match($name, $entry) !== 1 || !is_dir($path)) {
                continue;
            }
            try {
                if ($identity->holdsWork($path, $baseCommit)) {
                    $found[] = $path;
                }
            } catch (RuntimeException) {
                // No readable worktree of this repository, so there is no work to name.
            }
        }

        return $found;
    }

    public function load(string $taskId): ExecutionPlan
    {
        return $this->find($taskId) ?? throw new RuntimeException('No execution plan exists for task ' . $taskId . '.');
    }

    public function path(string $taskId): string
    {
        return (new ProjectLayout($this->rootPath))->executionPlanPath($taskId);
    }

    private function write(ExecutionPlan $plan): void
    {
        $path = $this->path($plan->taskId);
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create execution plan directory: ' . $directory);
        }
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($tmp, CanonicalJson::pretty($plan->toArray())) === false || !rename($tmp, $path)) {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
            throw new RuntimeException('Unable to write execution plan: ' . $path);
        }
    }

    private function decode(string $json, string $path, string $expectedTaskId): ExecutionPlan
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Invalid execution plan JSON in ' . $path . ': ' . $exception->getMessage(), 0, $exception);
        }
        if (!is_array($data) || ($data['schema_version'] ?? null) !== '1.0' || ($data['kind'] ?? null) !== 'governed_execution_plan') {
            throw new RuntimeException('Unsupported execution plan schema in ' . $path . '.');
        }
        $taskId = $this->requiredString($data, 'task_id', $path);
        if ($taskId !== $expectedTaskId) {
            throw new RuntimeException('Execution plan task id does not match requested task.');
        }
        $revision = $data['contract_revision'] ?? null;
        if (!is_int($revision) || $revision < 1) {
            throw new RuntimeException('Execution plan contract_revision must be a positive integer.');
        }
        $source = $data['contract_source'] ?? null;
        if (!is_array($source)) {
            throw new RuntimeException('Execution plan contract_source must be an object.');
        }
        $sourcePath = $this->requiredString($source, 'path', $path . '#contract_source');
        $sourceSha = $this->requiredString($source, 'sha256', $path . '#contract_source');
        if (preg_match('/^sha256:[a-f0-9]{64}$/', $sourceSha) !== 1) {
            throw new RuntimeException('Execution plan contract_source.sha256 is invalid.');
        }
        $profile = ExecutionProfileName::tryFrom($this->requiredString($data, 'profile', $path));
        if (!$profile instanceof ExecutionProfileName) {
            throw new RuntimeException('Unsupported execution profile in ' . $path . '.');
        }

        $roles = $this->decodeRoles($data['roles'] ?? null, $path);
        $stages = $this->decodeStages($data['stages'] ?? null, $path);
        $baseCommit = $data['base_commit'] ?? null;
        if ($baseCommit !== null && (!is_string($baseCommit) || trim($baseCommit) === '')) {
            throw new RuntimeException('Execution plan base_commit must be a non-empty string or null.');
        }

        $plan = new ExecutionPlan(
            $taskId,
            $this->requiredString($data, 'run_id', $path),
            $revision,
            ['path' => $sourcePath, 'sha256' => $sourceSha],
            is_string($baseCommit) ? trim($baseCommit) : null,
            $profile,
            $roles,
            $stages,
            $this->requiredString($data, 'prepared_at', $path),
            ...$this->decodeReviewPolicy($data, $path),
            validationPolicy: $this->decodeValidationPolicy($data, $path),
            workspace: $this->decodeWorkspace($data, $path),
        );
        $digest = $this->requiredString($data, 'digest', $path);
        if (!hash_equals($plan->digest(), $digest)) {
            throw new RuntimeException('Execution plan digest does not match persisted content in ' . $path . '.');
        }

        return $plan;
    }

    /**
     * A plan without `review_policy` was prepared without a configured policy (or before #1511) and keeps the profile's
     * defaults; one with it names a budget, a reviewer selection, or both.
     *
     * @param array<mixed> $data
     *
     * @return array{reviewAttentionInterval: int|null, reviewers: non-empty-list<string>|null, requiredReviewers: non-empty-list<string>|null}
     */
    private function decodeReviewPolicy(array $data, string $path): array
    {
        if (!array_key_exists('review_policy', $data)) {
            return ['reviewAttentionInterval' => null, 'reviewers' => null, 'requiredReviewers' => null];
        }
        $policy = $data['review_policy'];
        $invalid = new RuntimeException(sprintf(
            'Execution plan review_policy must be {"attention_every_changes_required"?: <integer %d..%d>, "reviewers"?: <non-empty list of reviewer ids>, "required_reviewers"?: <non-empty list of reviewer ids>} with at least one key in %s.',
            InitReviewPolicySettings::MIN,
            InitReviewPolicySettings::MAX,
            $path,
        ));
        if (!is_array($policy) || $policy === [] || array_diff(array_keys($policy), ['attention_every_changes_required', 'reviewers', 'required_reviewers']) !== []) {
            throw $invalid;
        }
        $interval = null;
        if (array_key_exists('attention_every_changes_required', $policy)) {
            $interval = $policy['attention_every_changes_required'];
            if (!is_int($interval) || $interval < InitReviewPolicySettings::MIN || $interval > InitReviewPolicySettings::MAX) {
                throw $invalid;
            }
        }
        $lists = ['reviewers' => null, 'required_reviewers' => null];
        foreach (array_keys($lists) as $key) {
            if (!array_key_exists($key, $policy)) {
                continue;
            }
            $list = [];
            foreach (is_array($policy[$key]) && array_is_list($policy[$key]) ? $policy[$key] : [] as $reviewer) {
                // A required reviewer must also be requirable: an advisory reviewer can run but never gate (#1531).
                $accepted = is_string($reviewer) && ($key === 'required_reviewers' ? ReviewerCatalog::isRequirable($reviewer) : ReviewerCatalog::isAvailable($reviewer));
                if (!$accepted || in_array($reviewer, $list, true)) {
                    throw $invalid;
                }
                $list[] = $reviewer;
            }
            if ($list === []) {
                throw $invalid;
            }
            $lists[$key] = $list;
        }

        return ['reviewAttentionInterval' => $interval, 'reviewers' => $lists['reviewers'], 'requiredReviewers' => $lists['required_reviewers']];
    }

    /**
     * A plan without `workspace` keeps its Run in the owner checkout; one with it names the isolated Run's worktree.
     *
     * @param array<mixed> $data
     *
     * @return Workspace|null
     */
    private function decodeWorkspace(array $data, string $path): ?array
    {
        if (!array_key_exists('workspace', $data)) {
            return null;
        }
        try {
            if (!is_array($data['workspace'])) {
                throw new \InvalidArgumentException('Execution plan workspace must be {"path": <absolute path>, "prepare": <list of one-line commands>}.');
            }

            return ExecutionPlan::workspace($data['workspace']);
        } catch (\InvalidArgumentException $malformed) {
            throw new RuntimeException($malformed->getMessage() . ' in ' . $path, 0, $malformed);
        }
    }

    /**
     * A plan without `validation_policy` was prepared for a Contract without a pre-review list (or before #1518); one
     * with it holds exactly the two frozen, non-empty command lists, and the remote acceptance coverage when the project
     * declared one (#1724).
     *
     * @param array<mixed> $data
     *
     * @return ValidationPolicy|null
     */
    private function decodeValidationPolicy(array $data, string $path): ?array
    {
        if (!array_key_exists('validation_policy', $data)) {
            return null;
        }
        $policy = $data['validation_policy'];
        $invalid = new RuntimeException('Execution plan validation_policy must be {"pre_review": <non-empty list of commands>, "acceptance": <non-empty list of commands>, "remote_acceptance"?: <coverage>} in ' . $path . '.');
        if (!is_array($policy)) {
            throw $invalid;
        }
        $keys = array_keys($policy);
        sort($keys);
        if ($keys !== ['acceptance', 'pre_review'] && $keys !== ['acceptance', 'pre_review', 'remote_acceptance']) {
            throw $invalid;
        }
        $acceptance = $this->frozenCommands($policy, 'acceptance', $invalid);
        $decoded = [
            'pre_review' => $this->frozenCommands($policy, 'pre_review', $invalid),
            'acceptance' => $acceptance,
        ];
        if (!array_key_exists('remote_acceptance', $policy)) {
            return $decoded;
        }
        try {
            $decoded['remote_acceptance'] = ExecutionPlan::remoteAcceptance($policy['remote_acceptance'], $acceptance);
        } catch (\InvalidArgumentException $malformed) {
            throw new RuntimeException('Execution plan validation_policy.remote_acceptance ' . $malformed->getMessage() . ' in ' . $path . '.', 0, $malformed);
        }

        return $decoded;
    }

    /**
     * @param array<mixed> $policy
     *
     * @return non-empty-list<string> distinct, trimmed, non-empty commands in their frozen order
     */
    private function frozenCommands(array $policy, string $key, RuntimeException $invalid): array
    {
        $value = $policy[$key];
        if (!is_array($value) || !array_is_list($value)) {
            throw $invalid;
        }
        $commands = [];
        foreach ($value as $command) {
            if (!is_string($command) || trim($command) === '' || trim($command) !== $command || in_array($command, $commands, true)) {
                throw $invalid;
            }
            $commands[] = $command;
        }
        if ($commands === []) {
            throw $invalid;
        }

        return $commands;
    }

    /** @return list<ExecutionRole> */
    private function decodeRoles(mixed $value, string $path): array
    {
        if (!is_array($value)) {
            throw new RuntimeException('Execution plan roles must be an array in ' . $path . '.');
        }
        $roles = [];
        foreach ($value as $index => $entry) {
            if (!is_array($entry)) {
                throw new RuntimeException('Execution plan role entry must be an object in ' . $path . '.');
            }
            $mayMutate = $entry['may_mutate'] ?? null;
            $capabilities = $entry['required_capabilities'] ?? null;
            if (!is_bool($mayMutate)) {
                throw new RuntimeException('Execution plan role entry has invalid may_mutate in ' . $path . '.');
            }
            $roles[] = new ExecutionRole(
                $this->requiredString($entry, 'id', $path . '#roles[' . $index . ']'),
                $mayMutate,
                ExecutionArtifactValue::stringList($capabilities, $path . '#roles[' . $index . '].required_capabilities'),
            );
        }

        return $roles;
    }

    /** @return list<ExecutionStage> */
    private function decodeStages(mixed $value, string $path): array
    {
        if (!is_array($value)) {
            throw new RuntimeException('Execution plan stages must be an array in ' . $path . '.');
        }
        $stages = [];
        foreach ($value as $index => $entry) {
            if (!is_array($entry)) {
                throw new RuntimeException('Execution plan stage entry must be an object in ' . $path . '.');
            }
            $entryPath = $path . '#stages[' . $index . ']';
            $kind = ExecutionStageKind::tryFrom($this->requiredString($entry, 'kind', $entryPath));
            if (!$kind instanceof ExecutionStageKind) {
                throw new RuntimeException('Unsupported execution stage kind in ' . $path . '.');
            }
            $role = $entry['role'] ?? null;
            if ($role !== null && (!is_string($role) || trim($role) === '')) {
                throw new RuntimeException('Execution stage role must be a non-empty string or null in ' . $path . '.');
            }
            $mayMutate = $entry['may_mutate'] ?? null;
            if (!is_bool($mayMutate)) {
                throw new RuntimeException('Execution stage may_mutate must be boolean in ' . $path . '.');
            }
            $contextPolicyValue = $entry['context_policy'] ?? ExecutionContextPolicy::REUSE_ALLOWED->value;
            if (!is_string($contextPolicyValue)) {
                throw new RuntimeException('Execution stage context_policy must be a string in ' . $path . '.');
            }
            $contextPolicy = ExecutionContextPolicy::tryFrom($contextPolicyValue);
            if (!$contextPolicy instanceof ExecutionContextPolicy) {
                throw new RuntimeException('Unsupported execution stage context_policy in ' . $path . '.');
            }
            $reviewRound = $entry['review_round'] ?? false;
            if (!is_bool($reviewRound) || (array_key_exists('review_round', $entry) && !$reviewRound)) {
                // Only `true` is ever written; any other value would re-encode to different bytes.
                throw new RuntimeException('Execution stage review_round must be true when present in ' . $path . '.');
            }
            $transitionData = $entry['transitions'] ?? null;
            if (!is_array($transitionData)) {
                throw new RuntimeException('Execution stage transitions must be an object in ' . $path . '.');
            }
            $transitions = [];
            foreach ($transitionData as $outcome => $next) {
                if (!is_string($outcome) || StageOutcome::tryFrom($outcome) === null) {
                    throw new RuntimeException('Execution stage transition uses unsupported outcome in ' . $path . '.');
                }
                $transitions[$outcome] = $next === null
                    ? null
                    : ExecutionArtifactValue::string($next, $entryPath . '.transitions.' . $outcome);
            }

            $stages[] = new ExecutionStage(
                $this->requiredString($entry, 'id', $entryPath),
                $kind,
                is_string($role) ? trim($role) : null,
                $mayMutate,
                ExecutionArtifactValue::stringList($entry['requires'] ?? null, $entryPath . '.requires'),
                $transitions,
                $contextPolicy,
                $reviewRound,
            );
        }

        return $stages;
    }

    /** @return array{path: non-empty-string, sha256: non-empty-string} */
    private function contractSource(GovernedRun $run): array
    {
        return [
            'path' => ExecutionArtifactValue::string($run->contractSource['path'], 'Governed Run contract_source.path'),
            'sha256' => ExecutionArtifactValue::sha256($run->contractSource['sha256'], 'Governed Run contract_source.sha256'),
        ];
    }

    private function effectiveBaseCommit(TaskContract $contract, ExecutionProfileName $profile): ?string
    {
        if ($profile === ExecutionProfileName::MANUAL) {
            return $contract->baseCommit;
        }

        $baseCommit = $contract->baseCommit ?? GitWorkTree::headCommit($this->rootPath);
        if ($baseCommit === null || preg_match('/^[0-9a-f]{40,64}$/', $baseCommit) !== 1) {
            throw new RuntimeException(
                GitWorkTree::missingCommit($this->rootPath)
                ?? 'External execution profile ' . $profile->value . ' requires an exact Git base commit, and the Contract names ' . $baseCommit . '.',
            );
        }

        return $baseCommit;
    }

    private function contractSha(TaskContract $contract): string
    {
        $sha = hash_file('sha256', $contract->path);
        if ($sha === false) {
            throw new RuntimeException('Unable to hash approved Contract for execution planning.');
        }

        return 'sha256:' . $sha;
    }

    /**
     * @param array<string, mixed> $data
     * @return non-empty-string
     */
    private function requiredString(array $data, string $key, string $path): string
    {
        return ExecutionArtifactValue::string($data[$key] ?? null, $path . '#' . $key);
    }
}
