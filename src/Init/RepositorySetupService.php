<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\PackageResources;
use voku\AgentLoop\ProjectLayout;

/**
 * Typed owner boundary for repository/host setup state and safe mutations.
 *
 * CLI adapters and human-facing hosts consume this service instead of
 * reconstructing init semantics from rendered command output or manifests.
 */
final readonly class RepositorySetupService
{
    /** Asked once with the setup commit, so one answer covers every later task's commits (#1868). */
    private const string COMMIT_POLICY_QUESTION = 'In the same question, ask how agents may commit in this project from now on (git_actions.commit: permitted = commit finished work without asking, ask = ask each time, denied = never) and store the answer in .agent-loop/init.json before the setup commit.';

    public function __construct(
        private string $rootPath,
        private ?HostRuntimeProbe $runtimeProbe = null,
    ) {
    }

    public function diagnostics(?AgentAssetSourcePaths $paths = null): RepositorySetupDiagnostics
    {
        return (new RepositorySetupDiagnosticsInspector($this->rootPath, $this->runtimeProbe))
            ->inspect($paths ?? $this->defaultSourcePaths());
    }

    /** @return list<ManagedAssetDriftProjection> */
    public function managedAssetDrift(?AgentAssetSourcePaths $paths = null): array
    {
        return (new ManagedAssetDriftProjector())->project(
            new ManagedAssetTargetCatalog($this->rootPath),
            $paths ?? $this->defaultSourcePaths(),
        );
    }

    /**
     * What this project would project now for an entry of a skills or subagents target, as its representation digest;
     * null for every other entry. The install plan compares an installed entry with it, and so do `setup status`,
     * `setup doctor` and `setup host-status`, so all four agree on which entry an install would replace.
     *
     * @return \Closure(ManagedAssetTarget, string): ?string
     */
    public function projectedDigests(?AgentAssetSourcePaths $paths = null): \Closure
    {
        $resolved = $paths ?? $this->defaultSourcePaths();
        $skills = $this->skillDigests($resolved, null);
        $subagents = [];

        return function (ManagedAssetTarget $target, string $entry) use ($resolved, $skills, &$subagents): ?string {
            return match ($target->kind) {
                ManagedAssetKind::SKILLS => $skills($entry),
                ManagedAssetKind::SUBAGENTS => ($subagents[$target->host] ??= $this->subagentDigests($resolved, $target->host, null))($entry),
                default => null,
            };
        };
    }

    /** Exactly what an install would change, before anything is written. */
    public function planInstall(string $agent, bool $withHooks = false, ?AgentAssetSourcePaths $paths = null): ManagedAssetChangePlan
    {
        $resolved = $paths ?? $this->defaultSourcePaths();
        $host = $this->requireSupportedHost($agent);
        if ($withHooks && !in_array($host, ['codex', 'claude'], true)) {
            throw new InvalidArgumentException('Executable host hooks are only supported for codex or claude.');
        }

        return $this->installPlanFor($host, $withHooks, $resolved, $this->managedAssetDrift($resolved));
    }

    /**
     * @param non-empty-string                  $host
     * @param list<ManagedAssetDriftProjection> $drift
     */
    private function installPlanFor(string $host, bool $withHooks, AgentAssetSourcePaths $resolved, array $drift): ManagedAssetChangePlan
    {
        $desiredDigest = $this->projectedDigests($resolved);
        $sourcePaths = [
            ManagedAssetKind::SKILLS->value => $this->skillSourcePaths($resolved, null),
            ManagedAssetKind::SUBAGENTS->value => $this->subagentSourcePaths($resolved, $host, null),
        ];
        $desiredSourcePath = static fn (ManagedAssetTarget $target, string $entry): ?string => isset($sourcePaths[$target->kind->value]) && $target->host === $host
            ? $sourcePaths[$target->kind->value]($entry)
            : null;
        $assetPlan = (new ManagedAssetPlanner($this->rootPath, $desiredDigest, $desiredSourcePath))->planInstall($host, $withHooks, $drift);
        $instructionPlan = (new RepositoryInstructionSynchronizer($this->rootPath))->plan($host);
        $operations = $assetPlan->operations;
        $blocked = $assetPlan->blocked;
        foreach ($instructionPlan as $operation) {
            if ($operation->operation === ManagedAssetOperationKind::BLOCKED) {
                $blocked[] = $operation;
            } else {
                $operations[] = $operation;
            }
        }

        return new ManagedAssetChangePlan(
            ManagedAssetChangePlan::INTENT_INSTALL,
            $host,
            $withHooks,
            RepositorySetupStateToken::fromDriftProjections(
                $drift,
                $this->installStateFiles($host, $withHooks, $resolved),
            ),
            $operations,
            $blocked,
        );
    }

    /**
     * Applies only the exact typed plan the caller reviewed, and only while the
     * repository/source evidence bound into the plan remains current.
     *
     * @throws StaleRepositorySetupPlan
     */
    public function install(
        ManagedAssetChangePlan $plan,
        string $expectedState,
        ?AgentAssetSourcePaths $paths = null,
    ): ManagedAssetMutationResult {
        if ($plan->intent !== ManagedAssetChangePlan::INTENT_INSTALL) {
            throw new InvalidArgumentException('Expected an install setup plan.');
        }

        $resolved = $paths ?? $this->defaultSourcePaths();
        $this->assertCurrent($plan, $expectedState, $resolved);
        if ($plan->blocked !== []) {
            return new ManagedAssetMutationResult(
                $plan,
                false,
                [],
                $plan->blocked,
                ['Install was not applied because the reviewed plan contains blocked operations.'],
                $this->installStateToken($plan->agent, $plan->withHooks, $resolved),
            );
        }

        $outcome = (new RepositoryManagedAssetInstaller($this->rootPath))->apply($plan, $resolved);

        return new ManagedAssetMutationResult(
            $plan,
            $outcome['blocked'] === [],
            $outcome['applied'],
            $outcome['blocked'],
            $outcome['messages'],
            $this->installStateToken($plan->agent, $plan->withHooks, $resolved),
        );
    }

    /** Exactly what an uninstall would remove, and what it refuses to touch. */
    public function planUninstall(string $agent, bool $withHooks = false, ?AgentAssetSourcePaths $paths = null): ManagedAssetChangePlan
    {
        $resolved = $paths ?? $this->defaultSourcePaths();
        $host = $this->requireSupportedHost($agent);
        return $this->uninstallPlanFor($host, $withHooks, $this->managedAssetDrift($resolved));
    }

    /**
     * @param non-empty-string                  $host
     * @param list<ManagedAssetDriftProjection> $drift
     */
    private function uninstallPlanFor(string $host, bool $withHooks, array $drift): ManagedAssetChangePlan
    {
        $assetPlan = (new ManagedAssetPlanner($this->rootPath))->planUninstall($host, $withHooks, $drift);
        $instructionPlan = (new RepositoryInstructionSynchronizer($this->rootPath))->planUninstall($host);
        $operations = $assetPlan->operations;
        $blocked = $assetPlan->blocked;
        foreach ($instructionPlan as $operation) {
            if ($operation->operation === ManagedAssetOperationKind::BLOCKED) {
                $blocked[] = $operation;
            } else {
                $operations[] = $operation;
            }
        }

        return new ManagedAssetChangePlan(
            ManagedAssetChangePlan::INTENT_UNINSTALL,
            $host,
            $withHooks,
            RepositorySetupStateToken::fromDriftProjections(
                $drift,
                (new RepositoryInstructionSynchronizer($this->rootPath))->stateFiles($host),
            ),
            $operations,
            $blocked,
        );
    }

    /**
     * Removes only what the given plan authorised, and only if the repository
     * still looks the way the plan was computed against.
     *
     * @throws StaleRepositorySetupPlan
     */
    public function uninstall(
        ManagedAssetChangePlan $plan,
        string $expectedState,
        ?AgentAssetSourcePaths $paths = null,
    ): ManagedAssetMutationResult {
        if ($plan->intent !== ManagedAssetChangePlan::INTENT_UNINSTALL) {
            throw new InvalidArgumentException('Expected an uninstall setup plan.');
        }

        $resolved = $paths ?? $this->defaultSourcePaths();
        $this->assertCurrent($plan, $expectedState, $resolved);

        $assetOperations = array_values(array_filter(
            $plan->operations,
            static fn (ManagedAssetOperation $operation): bool => $operation->kind !== ManagedAssetKind::INSTRUCTIONS,
        ));
        $assetPlan = new ManagedAssetChangePlan(
            $plan->intent,
            $plan->agent,
            $plan->withHooks,
            $plan->expectedState,
            $assetOperations,
            [],
        );
        $uninstaller = new ManagedAssetUninstaller($this->rootPath);

        if ($plan->agent === 'claude'
            && $plan->withHooks
            && $this->containsClaudeHookReceiptRemoval($assetOperations)
        ) {
            try {
                (new ClaudeHookRegistrationProjector($this->rootPath))->removeOwnedRegistrations(true);
            } catch (InvalidArgumentException $exception) {
                $reason = 'Claude hook registrations changed before uninstall; no part of the reviewed plan was applied: '
                    . $exception->getMessage();

                return new ManagedAssetMutationResult(
                    $plan,
                    false,
                    [],
                    [...$plan->blocked, ...$this->blockedOperations($plan->operations, $reason)],
                    [$reason],
                    RepositorySetupStateToken::fromDriftProjections(
                        $this->managedAssetDrift($resolved),
                        (new RepositoryInstructionSynchronizer($this->rootPath))->stateFiles($plan->agent),
                    ),
                );
            }
        }

        $preflightBlocked = $uninstaller->preflight($assetPlan);
        if ($preflightBlocked !== []) {
            $reason = 'Uninstall was not applied because managed asset ownership changed before removal.';

            return new ManagedAssetMutationResult(
                $plan,
                false,
                [],
                [...$plan->blocked, ...$preflightBlocked],
                [$reason],
                RepositorySetupStateToken::fromDriftProjections(
                    $this->managedAssetDrift($resolved),
                    (new RepositoryInstructionSynchronizer($this->rootPath))->stateFiles($plan->agent),
                ),
            );
        }

        $instructionOutcome = (new RepositoryInstructionSynchronizer($this->rootPath))->applyUninstall($plan);
        if ($instructionOutcome['blocked'] !== []) {
            return new ManagedAssetMutationResult(
                $plan,
                $instructionOutcome['applied'] !== [],
                $instructionOutcome['applied'],
                [...$plan->blocked, ...$instructionOutcome['blocked']],
                $instructionOutcome['messages'],
                RepositorySetupStateToken::fromDriftProjections(
                    $this->managedAssetDrift($resolved),
                    (new RepositoryInstructionSynchronizer($this->rootPath))->stateFiles($plan->agent),
                ),
            );
        }

        $registrationMessages = [];
        $assetOutcome = ['applied' => [], 'blocked' => [], 'messages' => []];

        if ($plan->agent === 'claude'
            && $plan->withHooks
            && $this->containsClaudeHookReceiptRemoval($assetOperations)
        ) {
            $receiptOperations = [];
            $remainingAssetOperations = [];
            foreach ($assetOperations as $operation) {
                if ($operation->kind === ManagedAssetKind::HOOKS
                    && $operation->entry === ClaudeHookRegistrationProjector::RECEIPT_ENTRY
                ) {
                    $receiptOperations[] = $operation;

                    continue;
                }
                $remainingAssetOperations[] = $operation;
            }

            $remainingPlan = new ManagedAssetChangePlan(
                $plan->intent,
                $plan->agent,
                $plan->withHooks,
                $plan->expectedState,
                $remainingAssetOperations,
                [],
            );
            $assetOutcome = $uninstaller->apply($remainingPlan);
            if ($assetOutcome['blocked'] === []) {
                try {
                    if ((new ClaudeHookRegistrationProjector($this->rootPath))->removeOwnedRegistrations()) {
                        $registrationMessages[] = 'Removed agent-loop-owned Claude hook registrations; unrelated project hooks were preserved.';
                    }
                } catch (InvalidArgumentException $exception) {
                    $reason = 'Claude hook registrations changed after asset cleanup; registration ownership was preserved: '
                        . $exception->getMessage();

                    return new ManagedAssetMutationResult(
                        $plan,
                        $assetOutcome['applied'] !== [] || $instructionOutcome['applied'] !== [],
                        [...$instructionOutcome['applied'], ...$assetOutcome['applied']],
                        [...$plan->blocked, ...$this->blockedOperations($receiptOperations, $reason)],
                        [...$instructionOutcome['messages'], ...$assetOutcome['messages'], $reason],
                        RepositorySetupStateToken::fromDriftProjections(
                            $this->managedAssetDrift($resolved),
                            (new RepositoryInstructionSynchronizer($this->rootPath))->stateFiles($plan->agent),
                        ),
                    );
                }

                $receiptPlan = new ManagedAssetChangePlan(
                    $plan->intent,
                    $plan->agent,
                    $plan->withHooks,
                    $plan->expectedState,
                    $receiptOperations,
                    [],
                );
                $receiptOutcome = $uninstaller->apply($receiptPlan);
                $assetOutcome = [
                    'applied' => [...$assetOutcome['applied'], ...$receiptOutcome['applied']],
                    'blocked' => [...$assetOutcome['blocked'], ...$receiptOutcome['blocked']],
                    'messages' => [...$assetOutcome['messages'], ...$receiptOutcome['messages']],
                ];
            }
        } else {
            $assetOutcome = $uninstaller->apply($assetPlan);
        }

        $applied = [...$instructionOutcome['applied'], ...$assetOutcome['applied']];
        $runtimeBlocked = [...$instructionOutcome['blocked'], ...$assetOutcome['blocked']];

        return new ManagedAssetMutationResult(
            $plan,
            $runtimeBlocked === [] || $applied !== [],
            $applied,
            [...$plan->blocked, ...$runtimeBlocked],
            [
                ...$instructionOutcome['messages'],
                ...$registrationMessages,
                ...$assetOutcome['messages'],
            ],
            RepositorySetupStateToken::fromDriftProjections(
                $this->managedAssetDrift($resolved),
                (new RepositoryInstructionSynchronizer($this->rootPath))->stateFiles($plan->agent),
            ),
        );
    }

    /**
     * @param list<ManagedAssetOperation> $operations
     * @return list<ManagedAssetOperation>
     */
    private function blockedOperations(array $operations, string $reason): array
    {
        return array_map(
            static fn (ManagedAssetOperation $operation): ManagedAssetOperation => new ManagedAssetOperation(
                ManagedAssetOperationKind::BLOCKED,
                $operation->host,
                $operation->kind,
                $operation->entry,
                $operation->targetPath,
                $reason,
            ),
            $operations,
        );
    }

    /** @param list<ManagedAssetOperation> $operations */
    private function containsClaudeHookReceiptRemoval(array $operations): bool
    {
        foreach ($operations as $operation) {
            if ($operation->kind === ManagedAssetKind::HOOKS
                && $operation->entry === ClaudeHookRegistrationProjector::RECEIPT_ENTRY
            ) {
                return true;
            }
        }

        return false;
    }

    /** Repository-owned policy projection only; host/user settings stay outside this boundary. */
    public function syncPolicy(string $agent): RepositorySetupProjection
    {
        $host = $this->requireSupportedHost($agent);
        if (!in_array($host, HostPolicyProjector::supportedAgents(), true)) {
            throw new InvalidArgumentException('Repository policy projection is not supported for host: ' . $host);
        }

        (new HostPolicyProjector($this->rootPath))->sync($host);

        return $this->overview($host);
    }

    /** Applies only repository-declared local Git integration. */
    public function syncGitIntegration(): RepositorySetupProjection
    {
        (new RepositoryGitIntegrationSynchronizer($this->rootPath))->syncDeclared();

        return $this->overview();
    }

    /** @return list<RepositorySetupOperation> */
    public function legalOperations(?string $requestedAgent = null, ?AgentAssetSourcePaths $paths = null): array
    {
        $projection = $this->overview($requestedAgent);
        $host = $projection->host;
        if ($host === null || $projection->integration === null) {
            return [RepositorySetupOperation::HOST_USER_ACTION];
        }

        $host = $this->requireSupportedHost($host);
        $resolved = $paths ?? $this->defaultSourcePaths();
        $drift = $this->managedAssetDrift($resolved);

        return $this->operationsFor(
            $projection,
            $this->installPlanFor($host, false, $resolved, $drift),
            $this->uninstallPlanFor($host, false, $drift),
        );
    }

    /**
     * Everything a setup review shows for each requested host, in one pass: the managed-asset drift
     * is read once for all hosts, each host's install and uninstall plans (without hooks) once, and
     * its legal operations derive from exactly those plans. A host the owner refuses carries the
     * refusal instead of a projection.
     *
     * @param list<string> $agents
     *
     * @return array<string, RepositorySetupHostReview> keyed by the requested agent
     */
    public function reviewHosts(array $agents, ?AgentAssetSourcePaths $paths = null): array
    {
        $resolved = $paths ?? $this->defaultSourcePaths();
        $drift = null;
        $reviews = [];
        foreach ($agents as $agent) {
            try {
                $projection = $this->overview($agent);
                $host = $this->requireSupportedHost($agent);
                $drift ??= $this->managedAssetDrift($resolved);
                $install = $this->installPlanFor($host, false, $resolved, $drift);
                $uninstall = $this->uninstallPlanFor($host, false, $drift);
                $legal = match (true) {
                    $projection->host === null || $projection->integration === null => [RepositorySetupOperation::HOST_USER_ACTION],
                    $projection->host === $host => $this->operationsFor($projection, $install, $uninstall),
                    default => $this->operationsFor(
                        $projection,
                        $this->installPlanFor($this->requireSupportedHost($projection->host), false, $resolved, $drift),
                        $this->uninstallPlanFor($this->requireSupportedHost($projection->host), false, $drift),
                    ),
                };
                $reviews[$agent] = new RepositorySetupHostReview($agent, $projection, $legal, $install, $uninstall);
            } catch (InvalidArgumentException $exception) {
                $reviews[$agent] = new RepositorySetupHostReview($agent, error: $exception->getMessage());
            }
        }

        return $reviews;
    }

    /** @return list<RepositorySetupOperation> */
    private function operationsFor(
        RepositorySetupProjection $projection,
        ManagedAssetChangePlan $installPlan,
        ManagedAssetChangePlan $uninstallPlan,
    ): array {
        $integration = $projection->integration;
        if ($integration === null) {
            return [RepositorySetupOperation::HOST_USER_ACTION];
        }
        $operations = [];

        foreach ($installPlan->operations as $operation) {
            if ($operation->operation === ManagedAssetOperationKind::ADD) {
                $operations[] = RepositorySetupOperation::INSTALL_ASSETS;
                break;
            }
        }
        foreach ($installPlan->operations as $operation) {
            if ($operation->operation === ManagedAssetOperationKind::UPDATE) {
                $operations[] = RepositorySetupOperation::UPDATE_ASSETS;
                break;
            }
        }
        if ($uninstallPlan->mutates()) {
            $operations[] = RepositorySetupOperation::REMOVE_ASSETS;
        }
        if ($installPlan->blocked !== []) {
            $operations[] = RepositorySetupOperation::REVIEW_CONFLICT;
        }

        if ($integration->policy === RepositorySetupIntegrationState::MISSING) {
            $operations[] = RepositorySetupOperation::SYNC_POLICY;
        }
        if (in_array(
            $integration->policy,
            [RepositorySetupIntegrationState::CONFLICT, RepositorySetupIntegrationState::MANUAL],
            true,
        )) {
            $operations[] = RepositorySetupOperation::REVIEW_CONFLICT;
        }
        if ($integration->gitIntegration === RepositorySetupIntegrationState::MISSING) {
            $operations[] = RepositorySetupOperation::SYNC_GIT_INTEGRATION;
        }
        if ($projection->runtimeBoundary !== null) {
            $operations[] = RepositorySetupOperation::HOST_USER_ACTION;
        }

        return array_values(array_unique($operations, SORT_REGULAR));
    }

    /** @throws StaleRepositorySetupPlan */
    private function assertCurrent(
        ManagedAssetChangePlan $plan,
        string $expectedState,
        AgentAssetSourcePaths $paths,
    ): void {
        if (!$plan->expectedState->matches($expectedState)) {
            throw new StaleRepositorySetupPlan($plan->expectedState->value, $expectedState);
        }

        $observed = $plan->intent === ManagedAssetChangePlan::INTENT_INSTALL
            ? $this->installStateToken($plan->agent, $plan->withHooks, $paths)
            : RepositorySetupStateToken::fromDriftProjections(
                $this->managedAssetDrift($paths),
                (new RepositoryInstructionSynchronizer($this->rootPath))->stateFiles($plan->agent),
            );
        if (!$observed->matches($plan->expectedState->value)) {
            throw new StaleRepositorySetupPlan($plan->expectedState->value, $observed->value);
        }
    }

    private function installStateToken(string $agent, bool $withHooks, AgentAssetSourcePaths $paths): RepositorySetupStateToken
    {
        return RepositorySetupStateToken::fromDriftProjections(
            $this->managedAssetDrift($paths),
            $this->installStateFiles($agent, $withHooks, $paths),
        );
    }

    /** @return list<string> */
    private function installStateFiles(string $agent, bool $withHooks, AgentAssetSourcePaths $paths): array
    {
        $files = (new RepositoryInstructionSynchronizer($this->rootPath))->stateFiles($agent);
        $files[] = PackageResources::projectInstructions();
        foreach (FirstPartyPackageCatalog::instructionFragments($this->rootPath) as $fragmentPath) {
            $files[] = $fragmentPath;
        }

        $sourceRoots = [];
        foreach ((new ManagedSkillSourceResolver($this->rootPath))->resolve($paths) as $source) {
            $sourceRoots[] = $source->path;
        }
        if ($withHooks && $agent === 'codex') {
            $sourceRoots[] = $paths->absoluteHooksRoot();
        }
        if ($withHooks && $agent === 'claude') {
            $sourceRoots[] = $paths->absoluteClaudeHooksRoot();
        }

        foreach (array_values(array_unique($sourceRoots)) as $root) {
            array_push($files, ...$this->sourceFiles($root));
        }

        foreach ((new ManagedSubagentSourceResolver($this->rootPath))->resolve($paths) as $source) {
            if (is_file($source->path)) {
                $files[] = $source->path;
            }
        }

        $files = array_values(array_unique($files));
        sort($files, SORT_STRING);

        return $files;
    }

    /** @return list<string> */
    private function sourceFiles(string $root): array
    {
        if (!is_dir($root)) {
            return [];
        }

        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS),
        );
        foreach ($iterator as $item) {
            if ($item->isFile()) {
                $files[] = $item->getPathname();
            }
        }

        return $files;
    }

    /** @return non-empty-string */
    private function requireSupportedHost(string $agent): string
    {
        return InitAgent::parse($agent, InitAgent::canonicalNames())->canonicalName();
    }

    private function defaultSourcePaths(): AgentAssetSourcePaths
    {
        return $this->configuredAssetSources()['paths'];
    }

    /**
     * The commit-policy question (#1868), prefixed with a space, unless .agent-loop/init.json already stores a valid
     * git_actions.commit: then the project has decided, and asking again would cost the developer a message.
     */
    private function commitPolicyQuestion(): string
    {
        $layout = new ProjectLayout($this->rootPath);
        $canonicalConfig = $layout->configPath();
        $config = (new InitConfigLoader($this->rootPath))->load(
            is_file($canonicalConfig) ? $layout->display($canonicalConfig) : null,
        );

        return GitActionPolicy::fromConfig($config)->actions[GitActionPolicy::COMMIT]['source'] === ProjectLayout::CONFIG_RELATIVE
            ? ''
            : ' ' . self::COMMIT_POLICY_QUESTION;
    }

    /**
     * @return array{paths:AgentAssetSourcePaths,packageSkills:bool,packageSubagents:bool}
     */
    private function configuredAssetSources(): array
    {
        $layout = new ProjectLayout($this->rootPath);
        $canonicalConfig = $layout->configPath();
        $config = (new InitConfigLoader($this->rootPath))->load(
            is_file($canonicalConfig) ? $layout->display($canonicalConfig) : null,
        );

        return [
            'paths' => AgentAssetSourcePaths::fromConfig($this->rootPath, $config),
            'packageSkills' => $config['package_skills'],
            'packageSubagents' => $config['package_subagents'],
        ];
    }

    /**
     * {@see projectedHostSetup()} without its ownership fields (`installable`, `decision`, `unestablished`).
     *
     * @return list<array{host:non-empty-string,kinds:list<'skills'|'subagents'>,action:non-empty-string,overwrites:list<string>,unmanaged:list<string>,unverified:bool,error:Throwable|null}>
     */
    public function projectedHostDrift(): array
    {
        return array_map(
            static function (array $host): array {
                unset($host['installable'], $host['decision'], $host['unestablished']);

                return $host;
            },
            $this->projectedHostSetup(),
        );
    }

    /**
     * Hosts this project already projected (a skills or subagents manifest written for that host exists) whose
     * managed skills or subagents are not ready, by the same manifest check `setup host-status` uses. No runtime
     * probe and no other integration check; it never installs anything. A host whose inspection fails carries
     * the failure in `error` instead of hiding the other hosts' drift. `unmanaged` names desired targets that exist
     * without a manifest record; install-assets refuses them unless `action` carries `--adopt-existing`.
     *
     * `installable` is false when install-assets would change nothing that is not ready: then only `decision`, a human
     * decision about a target root whose ownership is not established ({@see ManagedTargetOwnership}), remains.
     * `unestablished` is true when such a root is involved, where install-assets only adds and never replaces.
     *
     * @return list<array{host:non-empty-string,kinds:list<'skills'|'subagents'>,action:non-empty-string,installable:bool,decision:non-empty-string|null,unestablished:bool,overwrites:list<string>,unmanaged:list<string>,unverified:bool,error:Throwable|null}>
     */
    public function projectedHostSetup(): array
    {
        $sources = $this->configuredAssetSources();
        $skillEntries = null;
        $drift = [];
        foreach (InitAgent::canonicalNames() as $host) {
            $roots = ['skills' => $this->skillsRoot($host), 'subagents' => $this->subagentsRoot($host)];
            if (!$this->manifestNamesHost($roots['skills'], $host) && !$this->manifestNamesHost($roots['subagents'], $host)) {
                continue;
            }

            try {
                $skillEntries ??= $this->expectedSkillEntries($sources['paths'], $sources['packageSkills']);
                $desired = [
                    'skills' => $skillEntries,
                    'subagents' => $this->expectedSubagentEntries($sources['paths'], $host, $sources['packageSubagents']),
                ];
                $digests = [
                    'skills' => $this->skillDigests($sources['paths'], $sources['packageSkills']),
                    'subagents' => $this->subagentDigests($sources['paths'], $host, $sources['packageSubagents']),
                ];
                $kinds = [];
                $overwrites = [];
                $unmanaged = [];
                $unverified = false;
                $installable = false;
                $halts = false;
                $decisions = [];
                $unestablished = false;
                foreach ($desired as $kind => $entries) {
                    $state = $this->manifestState($roots[$kind], $kind, $host, $entries, $digests[$kind]);
                    if (!$state['ready']) {
                        $kinds[] = $kind;
                    }
                    array_push($overwrites, ...$state['overwrites']);
                    array_push($unmanaged, ...$state['unmanaged']);
                    $unverified = $unverified || $state['unverified'];
                    $installable = $installable || $state['installable'];
                    $halts = $halts || $state['halts'];
                    if ($state['decision'] !== null) {
                        $decisions[] = $state['decision'];
                    }
                    $unestablished = $unestablished || !ManagedTargetOwnership::of($this->rootPath, $roots[$kind])->projectLocal;
                }
            } catch (Throwable $exception) {
                $drift[] = ['host' => $host, 'kinds' => [], 'action' => $this->installAssetsCommand($host, false), 'installable' => true, 'decision' => null, 'unestablished' => false, 'overwrites' => [], 'unmanaged' => [], 'unverified' => false, 'error' => $exception];

                continue;
            }
            if ($kinds !== []) {
                $drift[] = [
                    'host' => $host,
                    'kinds' => $kinds,
                    'action' => $this->installAssetsCommand($host, $unmanaged !== []),
                    'installable' => $installable && !$halts,
                    'decision' => $decisions === [] ? null : implode(' ', $decisions),
                    'unestablished' => $unestablished,
                    'overwrites' => $overwrites,
                    'unmanaged' => $unmanaged,
                    'unverified' => $unverified,
                    'error' => null,
                ];
            }
        }

        return $drift;
    }

    public function overview(?string $requestedAgent = null): RepositorySetupProjection
    {
        $sources = $this->configuredAssetSources();
        $contributors = (new RepositorySetupContributorProjector($this->rootPath))->project($sources['paths']);
        $probe = $this->runtimeProbe ?? new HostRuntimeProbe();
        $selection = $this->selectHost($requestedAgent, $probe);
        if ($selection['host'] === null) {
            return new RepositorySetupProjection(
                host: null,
                selection: $selection['selection'],
                runtime: null,
                integration: null,
                policyDetail: null,
                policyPath: null,
                runtimeBoundary: null,
                nextActionKind: RepositorySetupNextActionKind::DECISION_REQUIRED,
                nextAction: $selection['decision'],
                contributors: $contributors,
            );
        }

        $host = $selection['host'];
        $link = (new RepositoryActivation($this->rootPath))->linkInstruction(RepositoryActivation::launcherOutsidePath());
        $runtime = $probe->probe($host);
        $pending = ProjectMigration::pending($this->rootPath);
        if ($pending !== null) {
            // An old manifest cannot be compared, so what else the setup needs is known only after the migration.
            return new RepositorySetupProjection(
                host: $host,
                selection: $selection['selection'],
                runtime: new RepositorySetupRuntime(
                    status: RepositorySetupRuntimeState::from($runtime['status']),
                    command: $runtime['command'],
                    path: $runtime['path'],
                ),
                integration: null,
                policyDetail: null,
                policyPath: null,
                runtimeBoundary: null,
                nextActionKind: $pending->conflicts === [] ? RepositorySetupNextActionKind::COMMAND : RepositorySetupNextActionKind::HOST_WORK,
                nextAction: $pending->conflicts === [] ? ProjectMigration::COMMAND : $pending->summary(),
                contributors: $contributors,
                nextActionEffects: $pending->conflicts === [] ? $pending->summary() : null,
                link: $link,
            );
        }
        $policy = $this->policyStatus($host);
        $git = $this->gitIntegration();
        $skills = $this->manifestState(
            $this->skillsRoot($host),
            'skills',
            $host,
            $this->expectedSkillEntries($sources['paths'], $sources['packageSkills']),
            $this->skillDigests($sources['paths'], $sources['packageSkills']),
        );
        $subagents = $this->manifestState(
            $this->subagentsRoot($host),
            'subagents',
            $host,
            $this->expectedSubagentEntries($sources['paths'], $host, $sources['packageSubagents']),
            $this->subagentDigests($sources['paths'], $host, $sources['packageSubagents']),
        );
        $integration = new RepositorySetupIntegration(
            instructions: (new InitSyncInstructionsCommand($this->rootPath))->isCurrentFor($host)
                ? RepositorySetupIntegrationState::READY
                : RepositorySetupIntegrationState::MISSING,
            skills: $skills['ready'] ? RepositorySetupIntegrationState::READY : RepositorySetupIntegrationState::MISSING,
            subagents: $subagents['ready'] ? RepositorySetupIntegrationState::READY : RepositorySetupIntegrationState::MISSING,
            policy: RepositorySetupIntegrationState::from($policy['status']),
            gitIntegration: RepositorySetupIntegrationState::from($git['status']),
        );
        $next = $this->nextAction(
            $host,
            $integration,
            $policy,
            $git['action'],
            $skills['unmanaged'] !== [] || $subagents['unmanaged'] !== [],
            ($skills['installable'] || $subagents['installable']) && !$skills['halts'] && !$subagents['halts'],
            $skills['halts'] || $subagents['halts'],
            implode(' ', array_filter([$skills['decision'], $subagents['decision']], static fn (?string $decision): bool => $decision !== null)),
        );
        $otherVersion = $next['kind'] === RepositorySetupNextActionKind::NONE ? null : ProjectVersion::mismatch($this->rootPath);
        if ($otherVersion !== null) {
            // The files look outdated only to the version that runs.
            $next = ['kind' => RepositorySetupNextActionKind::HOST_WORK, 'action' => $otherVersion];
        }
        if ($next['kind'] === RepositorySetupNextActionKind::NONE) {
            // Before the commit step: the Git hooks call the command too.
            $next = $this->linkAction($link) ?? $this->firstUseAction($host, $policy['path']) ?? $next;
        }

        return new RepositorySetupProjection(
            host: $host,
            selection: $selection['selection'],
            runtime: new RepositorySetupRuntime(
                status: RepositorySetupRuntimeState::from($runtime['status']),
                command: $runtime['command'],
                path: $runtime['path'],
            ),
            integration: $integration,
            policyDetail: $policy['detail'],
            policyPath: $policy['path'],
            runtimeBoundary: $this->runtimeBoundary($host),
            nextActionKind: $next['kind'],
            nextAction: $next['action'],
            contributors: $contributors,
            outdated: [...$skills['outdated'], ...$subagents['outdated']],
            nextActionEffects: $next['effects'] ?? null,
            link: $link,
        );
    }

    /**
     * @return array{host:non-empty-string|null,selection:RepositorySetupSelection,decision:non-empty-string|null}
     */
    private function selectHost(?string $requestedAgent, HostRuntimeProbe $probe): array
    {
        if ($requestedAgent !== null) {
            try {
                $agent = InitAgent::parse($requestedAgent, InitAgent::canonicalNames());
            } catch (InvalidArgumentException $exception) {
                $decision = $exception->getMessage();

                return [
                    'host' => null,
                    'selection' => RepositorySetupSelection::MISSING,
                    'decision' => $decision === ''
                        ? 'Pass --agent=<' . implode('|', InitAgent::canonicalNames()) . '> because the requested host could not be resolved.'
                        : $decision,
                ];
            }

            return [
                'host' => $agent->canonicalName(),
                'selection' => RepositorySetupSelection::EXPLICIT,
                'decision' => null,
            ];
        }

        $available = [];
        foreach (InitAgent::canonicalNames() as $agent) {
            if ($probe->probe($agent)['status'] === 'available') {
                $available[] = $agent;
            }
        }

        if (count($available) === 1) {
            return [
                'host' => $available[0],
                'selection' => RepositorySetupSelection::AUTO,
                'decision' => null,
            ];
        }

        $canonical = implode('|', InitAgent::canonicalNames());
        if ($available === []) {
            return [
                'host' => null,
                'selection' => RepositorySetupSelection::MISSING,
                'decision' => 'Pass --agent=<' . $canonical . '> because no probed coding-host executable is visible on PATH. Hosts without a stable runtime probe must be selected explicitly.',
            ];
        }

        return [
            'host' => null,
            'selection' => RepositorySetupSelection::AMBIGUOUS,
            'decision' => 'Pass --agent=<' . implode('|', $available) . '> because multiple coding-host executables are visible on PATH.',
        ];
    }

    /**
     * @return array{status:'ready'|'missing'|'conflict'|'manual'|'waived'|'unsupported',path:non-empty-string|null,detail:non-empty-string}
     */
    private function policyStatus(string $host): array
    {
        if (!in_array($host, HostPolicyProjector::supportedAgents(), true)) {
            return [
                'status' => 'unsupported',
                'path' => null,
                'detail' => 'agent-loop has no repository policy projector for ' . $host . '; authority controls remain host/user owned',
            ];
        }

        return (new HostPolicyProjector($this->rootPath))->inspect($host);
    }

    /**
     * @param list<string> $desiredEntries
     *
     * `overwrites` names local content install-assets would replace or delete: locally edited entries (also stale or
     * incompatible ones, which the inspector classifies before it compares digests) and adopted project-owned
     * entries. `unverified` is true when some local content cannot be compared at all. `unmanaged` names desired
     * targets that exist without a manifest record (also without a manifest): install-assets refuses those unless it
     * runs with `--adopt-existing`, which records them without touching their content.
     *
     * `installable` is true when install-assets would change something here; `halts` when it stops here before
     * changing anything, also for the other kinds. In a root whose ownership is not
     * established ({@see ManagedTargetOwnership}) readiness follows the sync commands' own decisions: a desired entry is
     * ready only when it already equals this project's projection, recorded extras are ignored, and an entry
     * install-assets would refuse to replace yields `decision` instead of another install-assets advice.
     *
     * `outdated` names the desired entries the drift inspection calls stale: the installed copy is as the last install
     * wrote it, while its source, or what this agent-loop projects from it for this host, changed since. install-assets
     * updates them and discards no local content.
     *
     * @param callable(string): ?string $desiredDigest representation this project would project for a desired entry
     * @return array{ready:bool,installable:bool,halts:bool,decision:non-empty-string|null,overwrites:list<string>,unmanaged:list<string>,unverified:bool,outdated:list<string>}
     */
    private function manifestState(string $targetRoot, string $kind, string $agent, array $desiredEntries, callable $desiredDigest): array
    {
        if ($desiredEntries === []) {
            throw new RuntimeException('Expected managed ' . $kind . ' entries are unavailable for host inspection.');
        }

        if ($kind === 'skills') {
            $refusal = ManagedTargetOwnership::skillWriteRefusal($this->rootPath, $targetRoot);
            if ($refusal !== null) {
                return ['ready' => false, 'installable' => false, 'halts' => true, 'decision' => $refusal, 'overwrites' => [], 'unmanaged' => [], 'unverified' => false, 'outdated' => []];
            }
        }
        $ownership = ManagedTargetOwnership::of($this->rootPath, $targetRoot);
        if (!$ownership->projectLocal) {
            return $this->unestablishedState($ownership, $kind, $agent, $desiredEntries, $desiredDigest);
        }

        $manifestPath = rtrim($targetRoot, '/') . '/' . InitSyncManifest::fileName();
        $manifest = is_file($manifestPath) ? InitSyncManifest::load($targetRoot, $kind, $agent) : null;
        $unmanaged = [];
        foreach ($desiredEntries as $entry) {
            $targetPath = rtrim($targetRoot, '/') . '/' . $entry;
            // The same existence test the sync commands use before they refuse an unmanaged target.
            if (($manifest === null || !$manifest->isManaged($entry)) && (file_exists($targetPath) || is_link($targetPath))) {
                $unmanaged[] = $kind . '/' . $entry;
            }
        }
        if ($manifest === null) {
            return ['ready' => false, 'installable' => true, 'halts' => false, 'decision' => null, 'overwrites' => [], 'unmanaged' => $unmanaged, 'unverified' => false, 'outdated' => []];
        }

        $states = ManagedAssetDriftInspector::inspect($manifest, $targetRoot, $agent, $desiredEntries, $desiredDigest);
        $allManaged = array_filter($desiredEntries, static fn (string $entry): bool => !$manifest->isManaged($entry)) === [];
        $overwrites = $states['locally_modified'];
        foreach ([...$states['stale'], ...$states['incompatible'], ...$states['project_owned']] as $entry) {
            $metadata = $manifest->entry($entry);
            if ($metadata === null) {
                continue; // unmanaged existing target: install-assets refuses it instead of overwriting
            }
            $current = InitSyncManifest::representationDigest($targetRoot, $entry);
            $edited = $metadata['representation_sha256'] !== null && $current !== null
                && !hash_equals($metadata['representation_sha256'], $current);
            if ($metadata['adopted'] || $edited) {
                $overwrites[] = $entry;
            }
        }
        $overwrites = array_values(array_unique($overwrites));

        $ready = $allManaged
            && $states['locally_modified'] === []
            && $states['stale'] === []
            && $states['incompatible'] === []
            && $states['unverifiable'] === [];

        return [
            'ready' => $ready,
            'installable' => !$ready,
            'halts' => false,
            'decision' => null,
            'overwrites' => array_map(static fn (string $entry): string => $kind . '/' . $entry, $overwrites),
            'unmanaged' => $unmanaged,
            'unverified' => $states['unverifiable'] !== [],
            'outdated' => array_map(
                static fn (string $entry): string => $kind . '/' . $entry,
                array_values(array_intersect($states['stale'], $desiredEntries)),
            ),
        ];
    }

    /**
     * @param list<string> $desiredEntries
     * @param callable(string): ?string $desiredDigest
     * @return array{ready:bool,installable:bool,halts:bool,decision:non-empty-string|null,overwrites:list<string>,unmanaged:list<string>,unverified:bool,outdated:list<string>}
     */
    private function unestablishedState(ManagedTargetOwnership $ownership, string $kind, string $agent, array $desiredEntries, callable $desiredDigest): array
    {
        $targetRoot = $ownership->targetRoot;
        $manifest = is_file($targetRoot . '/' . InitSyncManifest::fileName()) ? InitSyncManifest::load($targetRoot, $kind, $agent) : null;
        $plan = $ownership->plan(
            $manifest,
            $desiredEntries,
            $desiredDigest,
            false,
            true,
        );
        if ($plan['failure'] !== null) {
            return [
                'ready' => false,
                'installable' => false,
                'halts' => true,
                'decision' => 'install-assets will not rewrite ' . $kind . ' there: ' . $plan['failure'] . '. Decide whether to update them by hand or point this host at a project-local ' . $kind . ' root.',
                'overwrites' => [],
                'unmanaged' => [],
                'unverified' => true,
                'outdated' => [],
            ];
        }

        $unmanaged = [];
        $blocked = [];
        $installable = false;
        foreach ($plan['decisions'] as $entry => $decision) {
            if ($decision === ManagedTargetOwnership::ADOPT) {
                $unmanaged[] = $kind . '/' . $entry;
                $installable = true;
            } elseif ($decision === ManagedTargetOwnership::INSTALL) {
                $installable = true;
            } elseif ($decision === ManagedTargetOwnership::BLOCKED) {
                $blocked[] = $kind . '/' . $entry;
            }
        }

        return [
            'ready' => !$installable && $blocked === [],
            'installable' => $installable,
            'halts' => false,
            'decision' => $blocked === [] ? null : implode(', ', $blocked) . ' in ' . $targetRoot . ' differ from what this project would project, and install-assets will not replace them because '
                . $ownership->reason() . '. Decide whether to keep them, update them by hand, or point this host at a project-local ' . $kind . ' root.',
            'overwrites' => [],
            'unmanaged' => $unmanaged,
            'unverified' => false,
            'outdated' => [],
        ];
    }

    /** @return \Closure(string): ?string */
    private function skillDigests(AgentAssetSourcePaths $paths, ?bool $includePackageSkills): \Closure
    {
        $sources = null;

        return function (string $entry) use (&$sources, $paths, $includePackageSkills): ?string {
            $sources ??= (new ManagedSkillSourceResolver($this->rootPath))->resolve($paths, $includePackageSkills);

            return isset($sources[$entry]) ? (new InitSyncSkillsCommand($this->rootPath))->projectedDigest($sources[$entry]->path) : null;
        };
    }

    /** @return \Closure(string): ?string source path this project resolves for a skill entry */
    private function skillSourcePaths(AgentAssetSourcePaths $paths, ?bool $includePackageSkills): \Closure
    {
        $sources = null;

        return function (string $entry) use (&$sources, $paths, $includePackageSkills): ?string {
            $sources ??= (new ManagedSkillSourceResolver($this->rootPath))->resolve($paths, $includePackageSkills);

            return isset($sources[$entry]) ? $sources[$entry]->path : null;
        };
    }

    /** @return \Closure(string): ?string source path this project resolves for a subagent entry */
    private function subagentSourcePaths(AgentAssetSourcePaths $paths, string $host, ?bool $includePackageSubagents): \Closure
    {
        $sources = null;

        return function (string $entry) use (&$sources, $paths, $host, $includePackageSubagents): ?string {
            if ($sources === null) {
                $suffix = (new ManagedAssetTargetCatalog($this->rootPath))->subagentSuffix($host);
                $sources = [];
                foreach ((new ManagedSubagentSourceResolver($this->rootPath))->resolve($paths, $includePackageSubagents) as $name => $source) {
                    $sources[$name . $suffix] = $source->assetSource->path;
                }
            }

            return $sources[$entry] ?? null;
        };
    }

    /** @return \Closure(string): ?string */
    private function subagentDigests(AgentAssetSourcePaths $paths, string $host, ?bool $includePackageSubagents): \Closure
    {
        $sources = null;

        return function (string $entry) use (&$sources, $paths, $host, $includePackageSubagents): ?string {
            if ($sources === null) {
                $suffix = (new ManagedAssetTargetCatalog($this->rootPath))->subagentSuffix($host);
                $sources = [];
                foreach ((new ManagedSubagentSourceResolver($this->rootPath))->resolve($paths, $includePackageSubagents) as $name => $source) {
                    $sources[$name . $suffix] = $source;
                }
            }

            return isset($sources[$entry]) ? (new InitSyncSubagentsCommand($this->rootPath))->projectedDigest($host, $sources[$entry]) : null;
        };
    }

    /** @return list<string> */
    private function expectedSkillEntries(AgentAssetSourcePaths $paths, bool $includePackageSkills): array
    {
        $entries = array_keys(
            (new ManagedSkillSourceResolver($this->rootPath))->resolve($paths, $includePackageSkills),
        );
        if ($entries === []) {
            throw new RuntimeException('No managed skill entries are available for host inspection.');
        }

        return $entries;
    }

    /** @return list<string> */
    private function expectedSubagentEntries(
        AgentAssetSourcePaths $paths,
        string $host,
        bool $includePackageSubagents,
    ): array {
        $suffix = (new ManagedAssetTargetCatalog($this->rootPath))->subagentSuffix($host);
        $sources = (new ManagedSubagentSourceResolver($this->rootPath))->resolve($paths, $includePackageSubagents);
        $entries = [];
        foreach (array_keys($sources) as $name) {
            $entries[] = $name . $suffix;
        }
        sort($entries, SORT_STRING);
        if ($entries === []) {
            throw new RuntimeException('No managed subagent entries are available for host inspection.');
        }

        return $entries;
    }

    /**
     * @param array{status:'ready'|'missing'|'conflict'|'manual'|'waived'|'unsupported',path:non-empty-string|null,detail:non-empty-string} $policy
     * @param non-empty-string|null $gitIntegrationAction
     * @param bool $adoptExisting a desired skill or subagent target exists unmanaged, which install-assets refuses without --adopt-existing
     * @param bool $installable install-assets would change a skill or subagent target that is not ready
     * @param bool $halts install-assets stops at a skill or subagent root before it changes anything
     * @param string $decision human decision about target roots whose ownership is not established, or ''
     * @return array{kind:RepositorySetupNextActionKind,action:non-empty-string|null,effects?:non-empty-string}
     */
    private function nextAction(
        string $host,
        RepositorySetupIntegration $integration,
        array $policy,
        ?string $gitIntegrationAction,
        bool $adoptExisting,
        bool $installable,
        bool $halts,
        string $decision,
    ): array {
        if ($halts && $decision !== '') {
            // install-assets stops at the skills or subagents before it reaches anything else, also the instructions.
            return ['kind' => RepositorySetupNextActionKind::DECISION_REQUIRED, 'action' => $decision];
        }
        if ($integration->instructions === RepositorySetupIntegrationState::MISSING || $installable) {
            $command = $this->installAssetsCommand($host, $adoptExisting);

            return [
                'kind' => RepositorySetupNextActionKind::COMMAND,
                'action' => $command,
                'effects' => 'This may update managed instructions in AGENTS.md, host instruction imports, project-local skills and subagents, and configured Git integration. Inspect the proposed changes with ' . $command . ' --dry-run.',
            ];
        }
        if ($decision !== '') {
            return ['kind' => RepositorySetupNextActionKind::DECISION_REQUIRED, 'action' => $decision];
        }

        if ($integration->policy === RepositorySetupIntegrationState::MISSING) {
            $command = (new RepositoryActivation($this->rootPath))->command() . ' setup sync-policy --agent=' . $host;

            return [
                'kind' => RepositorySetupNextActionKind::COMMAND,
                'action' => $command,
                'effects' => 'This writes rules that block the direct commands git push, gh pr create and gh pr merge for this host. They go to '
                    . (new ProjectLayout($this->rootPath))->display((string) $policy['path'])
                    . ($host === 'cursor' ? ' and the script .cursor/hooks/authority_policy.php, which also refuses other commands with these words, such as git stash push' : '')
                    . '. It grants no permission. Tasks also work without it. Inspect the proposed changes with ' . $command . ' --dry-run.',
            ];
        }

        if (in_array(
            $integration->policy,
            [RepositorySetupIntegrationState::CONFLICT, RepositorySetupIntegrationState::MANUAL],
            true,
        )) {
            $path = $policy['path'] === null ? '' : '; review ' . $policy['path'];

            return [
                'kind' => RepositorySetupNextActionKind::HOST_WORK,
                'action' => $policy['detail'] . $path . ' and preserve project-owned configuration before retrying.',
            ];
        }

        if ($integration->gitIntegration === RepositorySetupIntegrationState::MISSING && $gitIntegrationAction !== null) {
            $activation = new RepositoryActivation($this->rootPath);
            if ($activation->declaresGitHookPolicy() && $activation->hooksPathRunsOtherHooks($activation->gitHooksDirectory())) {
                return ['kind' => RepositorySetupNextActionKind::DECISION_REQUIRED, 'action' => $activation->otherHooksDecision() . '.'];
            }

            return ['kind' => RepositorySetupNextActionKind::COMMAND, 'action' => $gitIntegrationAction];
        }

        return ['kind' => RepositorySetupNextActionKind::NONE, 'action' => null];
    }

    /** @return array{status:'ready'|'missing'|'not_declared',action:non-empty-string|null} */
    private function gitIntegration(): array
    {
        $activation = new RepositoryActivation($this->rootPath);
        $checks = $activation->localGitIntegrationChecks();
        if ($checks === []) {
            return ['status' => 'not_declared', 'action' => null];
        }

        foreach ($checks as $check) {
            if (str_starts_with($check->render(), '[' . InitCheckLevel::WARN . ']')) {
                return ['status' => 'missing', 'action' => $activation->commitTemplateRepairCommand()];
            }
        }

        return ['status' => 'ready', 'action' => null];
    }

    /** @return non-empty-string */
    private function runtimeBoundary(string $host): string
    {
        if (in_array($host, HostPolicyProjector::supportedAgents(), true)
            && (new HostPolicyProjector($this->rootPath))->publicationWaiverReason() !== null) {
            // The projected-rule statements below would be false for a waived policy.
            // Host limitations that do not depend on the publication rules stay true.
            $hostCaveat = match ($host) {
                'claude' => ' ' . HostPolicyProjector::claudeUserScopeAction(),
                'cursor' => ' Cursor CLI policy and MCP authority coverage are separate and unclaimed. Runtime auto-detection and live hook/read-only enforcement remain unverified; select Cursor explicitly until Slice 3 supplies runtime evidence.',
                default => '',
            };

            return 'The project waived the agent-loop publication deny rules (host_policy.publication=host_managed), so agent-loop does not project git push / gh pr create / gh pr merge rules for ' . $host
                . '; rules a project already has stay in force until removed by hand. Authority controls remain host/user owned; agent-loop Contract approval, review, exact-head CI and merge gates are unchanged.'
                . $hostCaveat;
        }

        return match ($host) {
            'claude' => HostPolicyProjector::claudeUserScopeAction(),
            'codex' => 'Codex loads project rules only from a trusted project config layer. Agent-loop projects forbidden rules for the direct git push / gh pr create / gh pr merge command prefixes, so Auto-review cannot turn matched commands into an approval path. Project trust remains host/user owned; wrapper forms, MCP, and other authority routes remain separate and unclaimed.',
            'opencode' => 'OpenCode --auto automatically approves ask decisions. The projected agent-loop remote-mutation rules use deny because deny remains effective under --auto.',
            'copilot' => 'agent-loop projects portable instructions, skills, and agents for Copilot, but does not claim a repository-native authority policy projector for this host.',
            'gemini' => 'agent-loop projects portable instructions, skills, and agents for Gemini CLI, but does not claim a repository-native authority policy projector for this host.',
            'antigravity' => 'agent-loop projects portable instructions, skills, and agents for Antigravity. Runtime auto-detection is unavailable, and authority controls remain host/user owned.',
            'cursor' => 'agent-loop projects AGENTS.md, native Cursor skills and agents, read-only role metadata, and a fail-closed beforeShellExecution shell authority guard in .cursor/hooks.json. Cursor CLI policy and MCP authority coverage are separate and unclaimed. Runtime auto-detection and live hook/read-only enforcement remain unverified; select Cursor explicitly until Slice 3 supplies runtime evidence.',
            default => throw new InvalidArgumentException('Unsupported self-discovery host: ' . $host),
        };
    }

    /**
     * `--adopt-existing` keeps unmanaged content and only records it; `--force` is never offered here, because
     * install-assets forwards it to every sync it runs, also those this inspection does not cover.
     *
     * @return non-empty-string
     */
    private function installAssetsCommand(string $host, bool $adoptExisting): string
    {
        $activation = new RepositoryActivation($this->rootPath);

        return $activation->command() . ' setup install-assets --agent=' . $host
            . ($adoptExisting ? ' --adopt-existing' : '') . $activation->installAssetsGitSuffix();
    }

    /** A manifest another host wrote into a shared target root (environment overrides) does not count as projected. */
    private function manifestNamesHost(string $targetRoot, string $host): bool
    {
        $path = rtrim($targetRoot, '/') . '/' . InitSyncManifest::fileName();
        if (!is_file($path)) {
            return false;
        }
        $decoded = json_decode((string) file_get_contents($path), true);

        return !is_array($decoded) || ($decoded['agent'] ?? null) === $host;
    }

    /** @return array{kind:RepositorySetupNextActionKind,action:non-empty-string}|null */
    private function linkAction(?string $link): ?array
    {
        return $link === null ? null : [
            'kind' => RepositorySetupNextActionKind::HOST_WORK,
            'action' => $link . ' (this writes outside the project: ask the developer once whether you may).',
        ];
    }

    /**
     * The first-use steps after the host setup converged, or null when there are none. A repository that was never
     * scaffolded gets `setup scaffold` with a board prefix derived from the repository; once scaffolded, the setup
     * files stay uncommitted until `.agent-loop/init.json` is at HEAD, and the host commits exactly those, with the
     * developer's authorization. No committed `git_actions` setting can exist before that commit, and a setup default
     * never authorizes one. Without a commit, or with init.json ignored, the step does not apply.
     *
     * @return array{kind:RepositorySetupNextActionKind,action:non-empty-string}|null
     */
    private function firstUseAction(string $host, ?string $policyPath): ?array
    {
        if (GitWorkTree::ignores($this->rootPath, ProjectLayout::CONFIG_RELATIVE)) {
            return null;
        }
        $layout = new ProjectLayout($this->rootPath);
        if (!is_file($layout->configPath())) {
            $scaffold = (new RepositoryActivation($this->rootPath))->command() . ' setup scaffold --prefix=';
            $prefix = $this->derivedBoardPrefix();
            if ($prefix === null) {
                return [
                    'kind' => RepositorySetupNextActionKind::DECISION_REQUIRED,
                    'action' => 'Ask the developer once for a board prefix (uppercase letters and digits, starting with a letter), then run '
                        . $scaffold . '<PREFIX> --agent=' . $host . '.',
                ];
            }

            return ['kind' => RepositorySetupNextActionKind::COMMAND, 'action' => $scaffold . $prefix . ' --agent=' . $host];
        }
        $head = GitWorkTree::headCommit($this->rootPath);
        if ($head === null) {
            return [
                'kind' => RepositorySetupNextActionKind::HOST_WORK,
                'action' => GitWorkTree::missingCommit($this->rootPath)
                    . ' Commit only if the developer already authorized commits; otherwise ask the developer once whether you may.',
            ];
        }
        if (GitWorkTree::tracksPathAt($this->rootPath, $head, './' . ProjectLayout::CONFIG_RELATIVE)) {
            return null;
        }
        $changed = $this->uncommittedPaths();
        if ($changed === null || $changed === []) {
            return null;
        }

        $setupRoots = $this->setupPaths($layout, $host, $policyPath);
        $setup = [];
        $other = [];
        foreach ($changed as $path) {
            $root = $this->setupRootOf($path, $setupRoots);
            if ($root === null) {
                $other[] = $path;
            } else {
                $setup[$root] = true;
            }
        }
        if ($setup === []) {
            return null;
        }
        $setupList = implode(', ', array_values(array_filter($setupRoots, static fn (string $root): bool => isset($setup[$root]))));
        if ($other !== []) {
            $shown = array_slice($other, 0, 10);
            $more = count($other) > 10 ? ' and ' . (count($other) - 10) . ' more' : '';

            return [
                'kind' => RepositorySetupNextActionKind::DECISION_REQUIRED,
                'action' => 'Ask the developer once how to commit the Agent Loop setup: ' . $setupList
                    . ' are uncommitted together with other changes (' . implode(', ', $shown) . $more . '). '
                    . 'Commit only the setup paths, and only with the developer\'s authorization; a setup default never authorizes a commit.'
                    . $this->commitPolicyQuestion(),
            ];
        }

        return [
            'kind' => RepositorySetupNextActionKind::HOST_WORK,
            'action' => 'Commit the Agent Loop setup so a Contract\'s base commit contains it: commit only ' . $setupList
                . ', and only if the developer already authorized commits; otherwise ask the developer once whether you may.'
                . $this->commitPolicyQuestion() . ' A setup default never authorizes a commit.',
        ];
    }

    /** Adds a board to this project, also when it is already set up without one. */
    public function boardScaffoldCommand(): string
    {
        return (new RepositoryActivation($this->rootPath))->command() . ' setup scaffold --prefix=' . ($this->derivedBoardPrefix() ?? '<PREFIX>');
    }

    /**
     * The board prefix `setup scaffold` gets for a never-scaffolded repository: the package segment of the composer.json
     * name, else the checkout directory name, uppercased without other characters and leading digits. Null when neither
     * yields a prefix agent-kanban accepts.
     */
    private function derivedBoardPrefix(): ?string
    {
        $candidates = [];
        $composer = $this->rootPath . '/composer.json';
        $manifest = is_file($composer) ? json_decode((string) file_get_contents($composer), true) : null;
        if (is_array($manifest) && is_string($manifest['name'] ?? null)) {
            $segments = explode('/', $manifest['name']);
            $candidates[] = end($segments);
        }
        $root = realpath($this->rootPath);
        $candidates[] = basename($root === false ? $this->rootPath : $root);
        foreach ($candidates as $candidate) {
            $prefix = ltrim((string) preg_replace('/[^A-Z0-9]/', '', strtoupper($candidate)), '0123456789');
            if (preg_match('/^[A-Z][A-Z0-9]*$/D', $prefix) === 1) {
                return $prefix;
            }
        }

        return null;
    }

    /**
     * The project-relative paths the setup writes: the state root, the host instruction files, the host's skill and
     * subagent targets, its policy file (for Cursor also the authority hook script that `setup sync-policy` writes
     * beside it) and the Composer manifest. Targets outside the checkout are left out.
     *
     * @return list<string>
     */
    private function setupPaths(ProjectLayout $layout, string $host, ?string $policyPath): array
    {
        $paths = [
            $layout->stateRoot(),
            'AGENTS.md',
            'CLAUDE.md',
            'GEMINI.md',
            $this->skillsRoot($host),
            $this->subagentsRoot($host),
            $policyPath,
            $host === 'cursor' ? '.cursor/hooks/authority_policy.php' : null,
            'composer.json',
            'composer.lock',
        ];
        $relative = [];
        foreach ($paths as $path) {
            if ($path === null || $path === '') {
                continue;
            }
            $path = rtrim(str_replace('\\', '/', str_starts_with($path, '/') || preg_match('/^[A-Za-z]:/', $path) === 1 ? $layout->display($path) : $path), '/');
            if ($path !== '' && $path !== '.' && !str_starts_with($path, '../') && $path !== '..' && !str_starts_with($path, '/')) {
                $relative[$path] = true;
            }
        }

        return array_keys($relative);
    }

    /** @param list<string> $roots */
    private function setupRootOf(string $path, array $roots): ?string
    {
        foreach ($roots as $root) {
            if ($path === $root || str_starts_with($path, $root . '/')) {
                return $root;
            }
        }

        return null;
    }

    /**
     * Paths with tracked changes or untracked, not ignored, files, relative to the project root; a path outside a
     * project in a repository subdirectory keeps its repository path behind `:/`. Null when Git cannot tell.
     *
     * @return list<string>|null
     */
    private function uncommittedPaths(): ?array
    {
        $prefix = $this->git(['rev-parse', '--show-prefix']);
        $status = $this->git(['status', '--porcelain=v1', '-z', '--untracked-files=all', '--no-renames']);
        if ($prefix === null || $status === null) {
            return null;
        }
        // Porcelain paths are relative to the repository root, whatever the working directory.
        $prefix = trim($prefix);
        $paths = [];
        foreach (explode("\0", $status) as $entry) {
            if (strlen($entry) <= 3) {
                continue;
            }
            $path = substr($entry, 3);
            $paths[] = $prefix === '' ? $path : (str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : ':/' . $path);
        }

        return $paths;
    }

    /**
     * The standard output of a git command run in the project root, or null when it fails.
     *
     * @param list<string> $arguments
     */
    private function git(array $arguments): ?string
    {
        // Silenced like GitWorkTree's own calls: a machine without git makes proc_open warn before returning false.
        $process = @proc_open(['git', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->rootPath);
        if (!is_resource($process)) {
            return null;
        }
        $stdout = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return proc_close($process) === 0 && is_string($stdout) ? $stdout : null;
    }

    private function skillsRoot(string $host): string
    {
        return (new ManagedAssetTargetCatalog($this->rootPath))->skillsTargetRoot($host);
    }

    private function subagentsRoot(string $host): string
    {
        return (new ManagedAssetTargetCatalog($this->rootPath))->subagentsTargetRoot($host);
    }
}
