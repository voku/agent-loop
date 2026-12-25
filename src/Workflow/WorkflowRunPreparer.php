<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Closure;
use RuntimeException;
use voku\AgentLearning\ValidationException;
use voku\AgentLoop\Execution\CandidateWorkspaceIdentity;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Map\ProjectMapBuilder;
use voku\AgentLoop\PathResolver;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\CanonicalJson;
use voku\AgentLoop\Run\ClosedRunRecord;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\MapReadinessObservation;
use voku\AgentLoop\Run\RunManifestTransitionWriter;
use Throwable;
use voku\AgentMap\Inspect\MapReadiness;
use voku\AgentMap\Build\StructuralOnlySemanticAnalyzer;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\IO\SourceLanguage;
use voku\AgentMap\MapArtifactPaths;
use voku\AgentMap\Prepare\MapPreparationException;
use voku\AgentMap\Prepare\MapPreparationRequest;
use voku\AgentMap\Prepare\MapPreparationService;
use voku\AgentMap\Search\SearchMaintenanceRequest;
use voku\AgentMap\Search\SearchMaintenanceService;
use voku\AgentRecallCompiler\CompileRequest;
use voku\AgentRecallCompiler\CompileResult;
use voku\AgentRecallCompiler\Output\CompiledRecallOutputSuperseder;
use voku\AgentRecallCompiler\RecallCompiler;
use voku\AgentSession\Session;
use voku\AgentSession\SessionStatus;
use voku\AgentSession\SessionStore;

/**
 * Deterministically prepares an already-approved Contract for governed work.
 *
 * Approval remains outside this class. Repeated calls reuse the durable Run and
 * active Session when possible and rehydrate the Run-bound Session after pruning.
 */
final readonly class WorkflowRunPreparer
{
    private Closure $recallCompiler;

    /** @param null|callable(CompileRequest): CompileResult $recallCompiler */
    public function __construct(private string $rootPath, ?callable $recallCompiler = null)
    {
        $this->recallCompiler = $recallCompiler === null
            ? (new RecallCompiler())->compile(...)
            : Closure::fromCallable($recallCompiler);
    }

    public function discoveryReadiness(TaskContract $contract): MapReadiness
    {
        $readiness = $this->mapReadiness();
        $this->assertDiscoveryReady($contract->scope, $readiness);

        return $readiness;
    }

    /**
     * Bring Map discovery up to date for this Contract instead of asking the
     * host to do it first.
     *
     * Map readiness is deterministic: the repair never needs a human decision,
     * so requiring the host to run `agent-map build` before the lifecycle was
     * choreography, not governance. Reconciliation stays task-driven - a
     * Contract with no existing PHP scope still builds nothing - and stays
     * idempotent, because a ready snapshot is left untouched.
     *
     * The ranked Search index is deliberately not built here. It is optional
     * capability, and making it a silent precondition would turn an optional
     * owner feature into a mandatory preparation gate. When an existing Search
     * projection is present, agent-map owns its reconciliation against the
     * prepared Map snapshot.
     */
    public function reconcileDiscovery(TaskContract $contract): MapReadiness
    {
        return $this->reconcileDiscoveryForScope($contract->scope);
    }

    /**
     * The same for a scope that has no Contract yet: `quick` prepares the map first, so that a file agent-map cannot
     * read leaves no approved Contract behind.
     *
     * @param list<string> $scope
     */
    public function reconcileDiscoveryForScope(array $scope): MapReadiness
    {
        $readiness = $this->mapReadiness();
        if ($this->discoveryBlocker($scope, $readiness) === null) {
            return $readiness;
        }

        // A failed rebuild may have changed the map too.
        MapReadinessObservation::forget($this->rootPath);
        try {
            $this->rebuildMap($scope, $readiness);
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'agent-map could not prepare discovery for this Contract: ' . $exception->getMessage(),
                0,
                $exception,
            );
        }

        // Fail closed: reconciliation may not invent readiness it did not reach.
        $readiness = $this->mapReadiness();
        $this->assertDiscoveryReady($scope, $readiness);

        return $readiness;
    }

    /**
     * Rebuild through the Map owner's own API.
     *
     * Automatic preparation proves the configured `map.paths` and already-approved,
     * existing Contract scope in the declared map languages (PHP unless `map.languages`
     * says more), plus any stale map entries that need refreshing. It never
     * performs an unbounded repository-wide discovery or carries unrelated entries
     * forward from an unreadable snapshot. Explicit Map commands remain the front
     * door for intentionally broader discovery.
     *
     * @param list<string> $contractScope
     */
    private function rebuildMap(array $contractScope, MapReadiness $readiness): void
    {
        $maps = ProjectMapBuilder::forProject($this->rootPath);
        $scope = array_values(array_unique([...$maps->paths(), ...$this->existingMapScope($contractScope, $maps)]));
        $stale = array_column($readiness->staleEntries, 'path');
        $rebuildPaths = array_values(array_unique([...$scope, ...$stale]));
        if ($rebuildPaths === []) {
            return;
        }

        $layout = new ProjectLayout($this->rootPath);
        $artifacts = MapArtifactPaths::forProject($this->rootPath, $layout->mapRoot());

        if ($maps->indexesBeyondPhp() || $maps->paths() !== []) {
            // agent-map's incremental prepare/refresh cover PHP-only maps and refuse the rest.
            // A configured project scope also needs the full owner build so it can be unioned
            // with the Contract scope while preserving the map's recorded coverage.
            (new SearchMaintenanceService())->refreshIfPresent(new SearchMaintenanceRequest(
                index: $maps->rebuild($artifacts, $scope),
                artifacts: $artifacts,
            ));

            return;
        }

        // A missing map is built structurally, which executes no PHPStan configuration. Otherwise the
        // declared configuration is selected; without one agent-map refuses to rebuild a map built
        // on an explicit configuration and names the configuration to select.
        $backend = $readiness->mapState === 'missing' ? 'structural' : 'auto';
        try {
            $prepared = (new MapPreparationService())->prepare(new MapPreparationRequest(
                root: $this->rootPath,
                indexPath: $artifacts->indexJson(),
                outputPath: $artifacts->indexJson(),
                format: 'json',
                paths: $rebuildPaths,
                pathsProvided: $readiness->mapState === 'missing',
                scanPaths: [],
                scanPathsProvided: false,
                excludes: [],
                excludesProvided: false,
                backend: $backend,
                phpStanConfig: $backend === 'structural' ? null : $layout->mapPhpStanConfig(),
                phpStanMemoryLimit: null,
                artifacts: $artifacts,
            ));
        } catch (MapPreparationException $exception) {
            throw new RuntimeException(
                'agent-map refused bounded discovery preparation: ' . $exception->getMessage()
                . ' Existing map was left untouched. Recovery: ' . $exception->recoveryCommand,
                0,
                $exception,
            );
        }

        (new SearchMaintenanceService())->refreshIfPresent(new SearchMaintenanceRequest(
            index: $prepared->index,
            artifacts: $artifacts,
        ));

    }

    public function prepare(
        TaskContract $contract,
        MapReadiness $mapReadiness,
    ): WorkflowRunPreparationResult {
        if (!$contract->hasNonReservedApproval()) {
            throw new RuntimeException('Governed Run preparation requires a non-reserved approved Contract.');
        }

        $learningRoot = (new ProjectLayout($this->rootPath))->learningRoot();
        $runs = new GovernedRunStore($this->rootPath);
        // Refuse a carried successor that may not succeed the Run (a retired or closed Run, or one that does
        // not carry the Run's approval unchanged) before a Session exists for it, so a retried enter repeats
        // the same refusal instead of finding a Session the refusal left behind.
        $runs->assertMayPrepare($contract);
        // Likewise refuse an execution plan that cannot be resolved (no Git base commit, an invalid review policy)
        // before the Session and Run exist, instead of after they were written (#1482).
        (new ExecutionPlanStore($this->rootPath))->assertPreparable($contract);
        // Computed before the first write: an error here stops preparation before anything exists, like the
        // discovery check it repeats, and can never fail a Run that is already prepared.
        $unindexedScopeWarning = $this->unindexedScopeWarning($contract, $mapReadiness);
        $previous = $runs->find($contract->taskId);
        $session = $this->prepareSession($contract);
        $run = $runs->prepare($contract, $session, $learningRoot);
        $transition = match (true) {
            $previous === null => WorkflowRunPreparationResult::PREPARED,
            $previous->runId !== $run->runId => WorkflowRunPreparationResult::REPLACED,
            $previous->contractRevision !== $run->contractRevision => WorkflowRunPreparationResult::CONTINUED,
            default => WorkflowRunPreparationResult::REUSED,
        };
        $recallOutputDir = (new ProjectLayout($this->rootPath))->recallTaskDirectory($contract->taskId);

        // Recall is derived state. Supersede any previous/partial task-local
        // output only after the exact governed Run/Session can be established,
        // and before projecting or compiling the new governed context.
        (new CompiledRecallOutputSuperseder())->archiveIfPresent($recallOutputDir);

        $recallInput = $this->writeGovernedRecallInput($run, $contract);
        $preparedManifestPath = (new RunManifestTransitionWriter($this->rootPath))->write($contract->taskId);
        // The manifest write prepared the execution plan; an isolated Run gets its worktree before any work starts.
        $this->prepareIsolatedWorkspace($contract->taskId);

        $operatingPromptManifest = $this->operatingPromptManifest($contract);
        /** @var list<non-empty-string> $operatingPromptManifests */
        $operatingPromptManifests = $operatingPromptManifest === null ? [] : [$operatingPromptManifest];

        $layout = new ProjectLayout($this->rootPath);
        /** @var list<non-empty-string> $documentManifests */
        $documentManifests = array_values(array_filter(
            $layout->recallDocumentManifests(),
            static fn (string $manifest): bool => $manifest !== '',
        ));
        $kanbanSyncResult = (new KanbanLaneSynchronizer($this->rootPath))->synchronizeWorkStart($contract);
        $kanbanWarning = $kanbanSyncResult?->warning;
        $kanbanContext = (new WorkflowKanbanContextProjector($this->rootPath))->project($contract->taskId);

        $mapIndex = null;
        $mapRoot = null;
        $mapSearchIndex = null;
        $searchWarning = null;
        if ($mapReadiness->mapState === 'ready') {
            $mapIndex = $mapReadiness->mapPath;
            $mapRoot = $this->rootPath;

            if ($mapReadiness->rankedSearchReady()) {
                $mapSearchIndex = $mapReadiness->searchPath;
            } else {
                $searchWarning = 'agent-map Search is ' . $mapReadiness->searchState
                    . ' at ' . $layout->display($mapReadiness->searchPath)
                    . '; Recall compiles without ranked map evidence.' . self::searchRepair($mapReadiness);
            }
        }

        $compile = fn (string $learningRoot, string $noticeManifest = ''): CompileResult => ($this->recallCompiler)(new CompileRequest(
            learningRoot: $learningRoot,
            taskBrief: $recallInput,
            outputDirectory: $recallOutputDir,
            operatingPromptManifests: $operatingPromptManifests,
            documentManifests: $noticeManifest === '' ? $documentManifests : [...$documentManifests, $noticeManifest],
            kanbanContextProjection: $kanbanContext,
            mapIndex: $mapIndex,
            mapRoot: $mapRoot,
            mapSearchIndex: $mapSearchIndex,
        ));
        $learningWarning = null;
        try {
            $compile($learningRoot);
        } catch (ValidationException $exception) {
            // Only a quick task goes on without learning, and only for this reason.
            $staleProof = in_array('fast_path', $contract->tags, true)
                ? StaleLearningProof::onlyCauseOf($exception, $this->rootPath, $learningRoot)
                : null;
            if ($staleProof === null) {
                throw $exception;
            }
            $withoutLearning = $staleProof->recallInput($contract->taskId);
            $compile($withoutLearning['learningRoot'], $withoutLearning['noticeManifest']);
            $learningWarning = $staleProof->warning();
        }

        $compiledManifestPath = (new RunManifestTransitionWriter($this->rootPath))->write($contract->taskId);

        return new WorkflowRunPreparationResult(
            $run,
            $session,
            $learningRoot,
            $preparedManifestPath,
            $compiledManifestPath,
            $searchWarning,
            $kanbanWarning,
            $transition,
            $unindexedScopeWarning,
            $learningWarning,
        );
    }

    /**
     * Create the isolated Run's worktree the execution plan froze (#1724), detached at the Contract base, and run the
     * plan's prepare commands there once. An existing worktree is reused, never recreated: it must still be a
     * registered worktree of this repository, and its edits are left as they are. A failing prepare command fails
     * enter; running enter again reuses the worktree and retries prepare. enter also calls it for a Run it does not
     * prepare again, so a worktree removed meanwhile is created again at the base instead of leaving the Run without one.
     */
    public function prepareIsolatedWorkspace(string $taskId): void
    {
        $plans = new ExecutionPlanStore($this->rootPath);
        // Only the worktree bound to the task's current, unclosed Run: a closed Run's removed worktree stays removed.
        if ($plans->boundWorkspace($taskId) === null) {
            return;
        }
        $plan = $plans->load($taskId);
        $workspace = $plan->workspace;
        if ($workspace === null || $plan->baseCommit === null) {
            return;
        }
        $identity = new CandidateWorkspaceIdentity();
        $prepared = (new ProjectLayout($this->rootPath))->runChildFile($taskId, 'isolated-workspace-prepared');
        if (!file_exists($workspace['path'])) {
            $identity->addDetachedWorktree($this->rootPath, $workspace['path'], $plan->baseCommit);
            if (is_file($prepared)) {
                unlink($prepared);
            }
        }
        $identity->assertSameRepository($this->rootPath, $workspace['path']);
        if (is_file($prepared) && trim((string) file_get_contents($prepared)) === $plan->digest()) {
            return;
        }
        $shell = new DeclaredValidationShell();
        foreach ($workspace['prepare'] as $command) {
            $result = $shell->executeDeclaredValidationShell($command, $workspace['path']);
            if ($result['exitCode'] !== 0) {
                throw new RuntimeException(sprintf(
                    'WORKSPACE_PREPARE_FAILED: `%s` exited %d in the Run worktree %s; fix the cause and run enter again, which reuses the worktree and retries prepare. Output tail: %s',
                    $command,
                    $result['exitCode'],
                    $workspace['path'],
                    trim(mb_substr(mb_scrub($result['output'], 'UTF-8'), -2000)),
                ));
            }
        }
        // Prepare output Git does not ignore would join the candidate, which compares the whole worktree, so it is
        // refused before the Run records the worktree as prepared.
        $residue = $identity->changedPaths($workspace['path']);
        if ($residue !== []) {
            throw new RuntimeException(sprintf(
                'WORKSPACE_PREPARE_DIRTY: the prepare commands left changes in the Run worktree %s that Git does not ignore: %s; ignore or remove them (or fix the prepare command), then run enter again, which reuses the worktree and retries prepare.',
                $workspace['path'],
                implode(', ', array_slice($residue, 0, 20)) . (count($residue) > 20 ? sprintf(' and %d more', count($residue) - 20) : ''),
            ));
        }
        if (file_put_contents($prepared, $plan->digest() . "\n") === false) {
            throw new RuntimeException('Unable to record the prepared Run worktree: ' . $prepared);
        }
    }

    /** @param list<string> $scope */
    private function assertDiscoveryReady(array $scope, MapReadiness $readiness): void
    {
        $blocker = $this->discoveryBlocker($scope, $readiness);
        if ($blocker !== null) {
            throw new RuntimeException($blocker->reason . ' ' . $blocker->nextAction);
        }
    }

    /** @param list<string> $scope */
    private function discoveryBlocker(array $scope, MapReadiness $readiness): ?DiscoveryRepair
    {
        $maps = ProjectMapBuilder::forProject($this->rootPath);
        $existingPhpScope = $this->existingMapScope($scope, $maps);
        $requiredScope = array_values(array_unique([...$maps->paths(), ...$existingPhpScope]));
        if ($requiredScope === []) {
            return null;
        }
        // A PHP-only project keeps its wording and repair commands byte for byte.
        $subject = $maps->indexesBeyondPhp()
            ? 'Existing map scope (' . $maps->languagesOption() . ')'
            : ($maps->paths() !== [] ? 'Configured map scope and existing PHP scope' : 'Existing PHP scope');
        // `map refresh` is the owner's PHP-only incremental path and refuses any other map, so a
        // project that declared more names the full build that keeps the map's recorded scope.
        // The PHP-only commands name a declared `map.phpstan_config` (#1403).
        $layout = new ProjectLayout($this->rootPath);
        $configuration = $layout->mapPhpStanConfig();
        $configurationOption = $configuration !== null ? ' --phpstan-config=' . escapeshellarg($configuration) : '';
        $build = $maps->indexesBeyondPhp() || $maps->paths() !== []
            ? $maps->rebuildCommand(MapArtifactPaths::forProject($this->rootPath, $layout->mapRoot()), $requiredScope)
            : 'agent-loop map build --paths=src,tests' . $configurationOption;
        $refresh = $maps->indexesBeyondPhp() || $maps->paths() !== []
            ? $build
            : 'agent-loop map refresh' . $configurationOption;
        // Every refusal below names the index agent-map judged. A repository can
        // hold more than one - a repository-local `.agent-map/` beside the
        // governed `.agent-loop/map/` - and a message that reports only which
        // files are stale leaves a host refreshing the other one and seeing no
        // change. The path is the owner's own answer, reported unchanged.
        $index = ' (index: ' . $readiness->mapPath . ')';
        if ($readiness->mapState === 'missing') {
            return new DiscoveryRepair(
                $subject . ' requires agent-map discovery before governed preparation: '
                . implode(', ', $requiredScope) . $index . '.',
                $build,
            );
        }
        if ($readiness->mapState === 'invalid') {
            return new DiscoveryRepair(
                $subject . ' requires a readable agent-map snapshot before governed preparation: '
                . ($readiness->mapFailure ?? 'agent-map reported an invalid snapshot') . $index . '.',
                $build,
            );
        }
        if ($readiness->mapState === 'stale') {
            $stale = array_column($readiness->staleEntries, 'path');
            $visible = array_slice($stale, 0, 5);
            return new DiscoveryRepair(
                $subject . ' is not covered by a fresh agent-map snapshot before governed preparation (stale map entries: '
                . implode(', ', $visible)
                . (count($stale) > count($visible) ? sprintf(' (+%d more)', count($stale) - count($visible)) : '')
                . ')' . $index . '.',
                $refresh,
            );
        }

        $map = $readiness->currentMap();
        if ($map === null) {
            return new DiscoveryRepair(
                'agent-map reported a ready snapshot without a readable current map' . $index . '.',
                $build,
            );
        }

        $missingScope = [];
        foreach ($existingPhpScope as $relative) {
            // A file outside the recorded scope of a PHPStan-built map is reported as a warning
            // (unindexedScopeWarning()), not refused: its refresh rebuilds only the recorded scope, so no repair
            // this refusal could name would index it (#1867).
            if ($map->file($relative) === null && !$this->outsideRecordedMapScope($map, $maps, $relative)) {
                $missingScope[] = $relative;
            }
        }
        foreach ($maps->paths() as $configuredPath) {
            if (!$this->mapScopeCovers($map, $maps, $configuredPath)) {
                $missingScope[] = $configuredPath;
            }
        }
        if ($missingScope !== []) {
            return new DiscoveryRepair(
                $subject . ' is not covered by a fresh agent-map snapshot before governed preparation (scope not indexed: '
                . implode(', ', $missingScope) . ')' . $index . '.',
                $refresh,
            );
        }

        return null;
    }

    /** A search index of a map that holds only the files of the task would find nothing else either. */
    private static function searchRepair(MapReadiness $readiness): string
    {
        $map = $readiness->currentMap();
        $files = $map === null ? [] : ProjectMapBuilder::scopeOfSingleFiles($map);
        $more = count($files) - 3;

        return $files === []
            ? ' Run `agent-loop map search-index build` or refresh it first.'
            : ' The map holds only ' . implode(', ', array_slice($files, 0, 3)) . ($more > 0 ? ' and ' . $more . ' more' : '')
                . '. If the project has other source files, queries and callers miss them:'
                . ' run `agent-loop map build --paths=<source directories>`, then `agent-loop map search-index build`.';
    }

    private function mapScopeCovers(AgentMapIndex $map, ProjectMapBuilder $maps, string $path): bool
    {
        $scope = $map->fingerprint?->semanticScope;
        if ($scope === null
            || !$maps->isRecordedBackendCompatible($map)
            || $maps->isExcludedBy($scope->excludes, $path)) {
            return false;
        }

        foreach ($scope->paths as $recordedPath) {
            if ($maps->isCoveredByRecordedScope($recordedPath, $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The warning for existing PHP Contract scope files that the map does not index because they lie outside its
     * recorded scope, or null when there are none. Preparation goes on without map facts for them (#1867).
     */
    public function unindexedScopeWarning(TaskContract $contract, MapReadiness $readiness): ?string
    {
        $map = $readiness->currentMap();
        $scope = $map?->fingerprint?->semanticScope;
        if ($map === null || $scope === null) {
            return null;
        }
        $maps = ProjectMapBuilder::forProject($this->rootPath);
        $outside = array_values(array_filter(
            $this->existingMapScope($contract->scope, $maps),
            fn (string $relative): bool => $map->file($relative) === null && $this->outsideRecordedMapScope($map, $maps, $relative),
        ));
        if ($outside === []) {
            return null;
        }
        // A path the map excludes cannot be indexed by widening map.paths: the owner refuses to rebuild it.
        $excluded = array_values(array_filter($outside, static fn (string $relative): bool => $maps->isExcludedBy($scope->excludes, $relative)));
        $unscoped = array_values(array_diff($outside, $excluded));

        $sentences = [];
        if ($unscoped !== []) {
            $one = count($unscoped) === 1;
            $sentences[] = 'Contract scope outside the agent-map scope (' . implode(', ', $scope->paths) . ') is not indexed: '
                . implode(', ', $unscoped) . '. Governed preparation continues without map facts for ' . ($one ? 'it' : 'them')
                . '; to index ' . ($one ? 'it' : 'them') . ', add ' . ($one ? 'its directory' : 'their directories')
                . ' to map.paths in ' . ProjectLayout::CONFIG_RELATIVE . ' and rebuild the map.';
        }
        if ($excluded !== []) {
            $one = count($excluded) === 1;
            $sentences[] = 'Contract scope that the agent-map excludes is not indexed: ' . implode(', ', $excluded)
                . '. Governed preparation continues without map facts for ' . ($one ? 'it' : 'them')
                . '; the map does not index excluded paths.';
        }

        return implode(' ', $sentences) . ' Index: ' . $readiness->mapPath . '.';
    }

    /**
     * Whether an existing PHP scope file lies outside what preparation can index without a new map scope: only
     * for a PHPStan-built, PHP-only map without configured `map.paths`, whose refresh rebuilds just the recorded
     * scope. agent-map patches such a file into a structural map, a configured scope is rebuilt as a union with
     * the Contract scope, and a snapshot without a readable recorded scope or from another backend proves
     * nothing, so in those cases the file stays required.
     */
    private function outsideRecordedMapScope(AgentMapIndex $map, ProjectMapBuilder $maps, string $relative): bool
    {
        return $maps->paths() === []
            && !$maps->indexesBeyondPhp()
            && $map->fingerprint?->semanticScope !== null
            && $maps->isRecordedBackendCompatible($map)
            && $map->backend !== AgentMapBuilder::forLanguages([SourceLanguage::PHP], new StructuralOnlySemanticAnalyzer())->backend()
            && !$this->mapScopeCovers($map, $maps, $relative);
    }

    /**
     * Existing Contract scope files in a language the project declared for its map.
     *
     * @param list<string> $scope
     * @return list<string>
     */
    private function existingMapScope(array $scope, ProjectMapBuilder $maps): array
    {
        $projectRoot = realpath($this->rootPath);
        if (!is_string($projectRoot)) {
            throw new RuntimeException('Project root cannot be resolved for discovery readiness: ' . $this->rootPath);
        }
        $projectRoot = rtrim(str_replace('\\', '/', $projectRoot), '/');

        $existingPhpScope = [];
        foreach ($scope as $scopePath) {
            $absolute = realpath(PathResolver::join($projectRoot, $scopePath));
            if (!is_string($absolute)) {
                continue;
            }
            $absolute = str_replace('\\', '/', $absolute);
            if (!str_starts_with($absolute, $projectRoot . '/')) {
                continue;
            }
            $relative = substr($absolute, strlen($projectRoot) + 1);
            if ($relative === '' || !$maps->requiresMap($relative) || !is_file($absolute)) {
                continue;
            }
            $existingPhpScope[$relative] = true;
        }

        return array_keys($existingPhpScope);
    }

    /** Whether the map must be rebuilt, or is usable, is decided on the files as they are now. */
    private function mapReadiness(): MapReadiness
    {
        return MapReadinessObservation::observe($this->rootPath);
    }

    private function prepareSession(TaskContract $contract): Session
    {
        $sessionsRoot = (new ProjectLayout($this->rootPath))->sessionsRoot();
        $sessions = new SessionStore();
        $runs = new GovernedRunStore($this->rootPath);
        $active = $this->activeSession($contract->taskId);
        $boundRun = $runs->findForContract($contract);

        if ($boundRun !== null) {
            if ($active === null && ClosedRunRecord::find($this->rootPath, $contract->taskId)?->run->runId === $boundRun->runId) {
                // A closed Run is frozen (#1237): reopening its Session would let new evidence
                // land under a receipt and Learning decision that already concluded the Run.
                throw new RuntimeException(sprintf(
                    'Governed Run %s is closed: its verification receipt and Learning decision are final, so it is not reopened. '
                    . 'Amend it through a new Contract revision: `%s`, then approve that revision.',
                    $boundRun->runId,
                    ClosedRunRecord::amendmentAction($contract->taskId),
                ));
            }
            if ($active !== null) {
                if ($active->id !== $boundRun->sessionId) {
                    throw new RuntimeException(sprintf(
                        'Governed Run %s is bound to Session %s, but a different active Session %s exists for task %s.',
                        $boundRun->runId,
                        $boundRun->sessionId,
                        $active->id,
                        $contract->taskId,
                    ));
                }

                return $active;
            }

            if ($sessions->exists($sessionsRoot, $boundRun->sessionId)) {
                // A Run binds to exactly one Session id, and the branch below already recovers a Session
                // that was pruned away entirely. A Session that is merely closed carries strictly more
                // information than a pruned one, so refusing it here would seal the Run: work that
                // legitimately continues after a finish - a follow-up change demanded by the closing
                // Run's own review gate, for example - could reuse neither the bound Session nor a
                // freshly started one. SessionStore::reopen() keeps that narrow: only a Session closed
                // as done reopens, and it refuses while another open Session exists for the task.
                return $sessions->reopen(
                    $sessions->load($sessionsRoot, $boundRun->sessionId),
                    sprintf('Governed Run %s continues after its Session was closed.', $boundRun->runId),
                );
            }

            return $sessions->rehydrate(
                $sessionsRoot,
                $boundRun->sessionId,
                $contract->taskId,
                $contract->plannedBy,
                $contract->baseCommit,
            );
        }

        $currentRun = $runs->find($contract->taskId);
        if ($currentRun !== null && $currentRun->contractRevision < $contract->revision && $runs->continuesCarriedRun($contract)) {
            // #1263: a revision that only carries the Run's approval continues the Run in its own Session.
            if ($active !== null) {
                if ($active->id !== $currentRun->sessionId) {
                    throw new RuntimeException(sprintf(
                        'Governed Run %s is bound to Session %s, but a different active Session %s exists for task %s.',
                        $currentRun->runId,
                        $currentRun->sessionId,
                        $active->id,
                        $contract->taskId,
                    ));
                }

                return $active;
            }
            if (!$sessions->exists($sessionsRoot, $currentRun->sessionId)) {
                return $sessions->rehydrate(
                    $sessionsRoot,
                    $currentRun->sessionId,
                    $contract->taskId,
                    $contract->plannedBy,
                    $contract->baseCommit,
                );
            }
            $closed = $sessions->load($sessionsRoot, $currentRun->sessionId);
            if ($closed->status === SessionStatus::DONE) {
                // #1358: a Session closed as done (a host finished or switched) carries strictly more than
                // a lost one, which is rehydrated above, so the open Run continues in it. reopen() refuses
                // while another open Session exists for the task.
                return $sessions->reopen(
                    $closed,
                    sprintf('Governed Run %s continues under a carried revision after its Session was closed.', $currentRun->runId),
                );
            }
            // A Session dropped by an earlier plan command is not reopened for the continuation: the drop
            // was a deliberate supersession, so the Run is replaced in a new Session, as before #1263.
        }
        if ($currentRun !== null) {
            if ($currentRun->contractRevision >= $contract->revision) {
                throw new RuntimeException(sprintf(
                    'Governed Run %s is bound to Contract revision %d and cannot be reconciled to approved revision %d.',
                    $currentRun->runId,
                    $currentRun->contractRevision,
                    $contract->revision,
                ));
            }

            if ($active !== null) {
                if ($active->id !== $currentRun->sessionId) {
                    throw new RuntimeException(sprintf(
                        'Governed Run %s is bound to Session %s, but a different active Session %s exists for task %s.',
                        $currentRun->runId,
                        $currentRun->sessionId,
                        $active->id,
                        $contract->taskId,
                    ));
                }
                $sessions->setStatus($active, SessionStatus::DROPPED);
                $active = null;
            } elseif ($sessions->exists($sessionsRoot, $currentRun->sessionId)) {
                $superseded = $sessions->load($sessionsRoot, $currentRun->sessionId);
                if (!$superseded->status->isClosed()) {
                    throw new RuntimeException(sprintf(
                        'Governed Run %s cannot be superseded while Session %s is %s.',
                        $currentRun->runId,
                        $superseded->id,
                        $superseded->status->value,
                    ));
                }
            }
        }

        if ($active !== null) {
            return $active;
        }

        return $sessions->create(
            $sessionsRoot,
            $contract->taskId,
            sprintf('%s-r%d-%s', $contract->taskId, $contract->revision, bin2hex(random_bytes(4))),
            $contract->plannedBy,
            $contract->baseCommit,
        );
    }

    private function writeGovernedRecallInput(GovernedRun $run, TaskContract $contract): string
    {
        $directory = dirname($run->path);
        $this->writeRunContractSnapshot($directory . '/contract.json', $run, $contract);

        $path = $directory . '/recall-input.json';
        $input = [
            'schema_version' => '1.0',
            'kind' => 'governed_recall_input',
            'run_id' => $run->runId,
            'contract' => [
                'path' => 'contract.json',
                'sha256' => $run->contractSource['sha256'],
                'revision' => $contract->revision,
            ],
        ];
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($tmp, CanonicalJson::pretty($input)) === false || !rename($tmp, $path)) {
            $cleanupFailed = is_file($tmp) && !unlink($tmp);
            throw new RuntimeException(
                'Unable to persist governed Recall input: ' . $path
                . ($cleanupFailed ? ' (temporary file left behind: ' . $tmp . ')' : ''),
            );
        }

        return $path;
    }

    private function writeRunContractSnapshot(string $path, GovernedRun $run, TaskContract $contract): void
    {
        $contents = file_get_contents($contract->path);
        if (!is_string($contents)) {
            throw new RuntimeException('Unable to read approved Contract for governed Run snapshot: ' . $contract->path);
        }

        $digest = 'sha256:' . hash('sha256', $contents);
        if (!hash_equals($run->contractSource['sha256'], $digest)) {
            throw new RuntimeException('Approved Contract digest changed before governed Run snapshot could be persisted.');
        }

        if (is_file($path)) {
            $existing = file_get_contents($path);
            if (!is_string($existing)) {
                throw new RuntimeException('Unable to read governed Run Contract snapshot: ' . $path);
            }
            if (hash_equals($contents, $existing)) {
                return;
            }
            if (!$this->snapshotIsArchivedContinuationSource($run, $existing)) {
                throw new RuntimeException('Governed Run Contract snapshot does not match the approved Contract source: ' . $path);
            }
        }

        $tmp = $path . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($tmp, $contents) === false || !rename($tmp, $path)) {
            $cleanupFailed = is_file($tmp) && !unlink($tmp);
            throw new RuntimeException(
                'Unable to persist governed Run Contract snapshot: ' . $path
                . ($cleanupFailed ? ' (temporary file left behind: ' . $tmp . ')' : ''),
            );
        }
    }

    /**
     * Whether `$snapshot` is the Run's snapshot of a revision it continued from, already kept in the
     * continuation archive, so the snapshot of the carried revision may replace it. An enter interrupted after
     * run.json can leave the snapshot of any earlier revision of the chain, so every revision the Run continued
     * from counts, but only along a chain whose every entry leads from the source the previous one led to.
     */
    private function snapshotIsArchivedContinuationSource(GovernedRun $run, string $snapshot): bool
    {
        $digest = 'sha256:' . hash('sha256', $snapshot);
        $layout = new ProjectLayout($this->rootPath);
        $previous = null;
        $fromRevision = null;
        foreach ($run->carriedRevisions as $continuation) {
            if ($previous !== null && $previous['to_contract_source'] !== $continuation['from_contract_source']) {
                return false;
            }
            if (hash_equals($continuation['from_contract_source']['sha256'], $digest)) {
                $fromRevision = $continuation['from_contract_revision'];
            }
            $previous = $continuation;
        }
        if ($fromRevision === null) {
            return false;
        }
        $archived = $layout->runDirectory(
            $run->taskId,
            GovernedRunStore::continuedSnapshotDirectory($fromRevision),
        ) . '/contract.json';
        $kept = is_file($archived) ? file_get_contents($archived) : false;

        return is_string($kept) && hash_equals($kept, $snapshot);
    }

    private function operatingPromptManifest(TaskContract $contract): ?string
    {
        if ($contract->operatingPrompts === []) {
            return null;
        }
        $manifest = $contract->operatingPromptManifest;
        if ($manifest === null) {
            throw new RuntimeException('Approved operating prompts require operating_prompt_manifest.');
        }

        $resolved = PathResolver::join($this->rootPath, $manifest);
        if (!is_file($resolved)) {
            throw new RuntimeException('Approved operating prompt manifest not found: ' . $resolved);
        }

        return $resolved;
    }

    /**
     * The Session owner decides which Sessions are active: ephemeral exploration
     * Sessions never are, and more than one open governed Session is refused by
     * the owner itself (AmbiguousActiveSession).
     */
    private function activeSession(string $taskId): ?Session
    {
        $root = (new ProjectLayout($this->rootPath))->sessionsRoot();
        if (!is_dir($root)) {
            return null;
        }

        return (new SessionStore())->activeForTask($root, $taskId);
    }
}
