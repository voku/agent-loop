<?php

declare(strict_types=1);

namespace voku\AgentLoop;

use Composer\InstalledVersions;
use voku\AgentKanban\Cli\CliApplication;
use voku\AgentKanban\Exception\AgentKanbanException;
use voku\AgentKanban\Repository\BoardContextResolver;
use voku\AgentLearning\Cli as LearningCli;
use voku\AgentLearning\FindingExporter;
use voku\AgentLearning\LearningNoteCli;
use voku\AgentMap\Cli\CliApplication as AgentMapCli;
use voku\AgentLoop\Analyzer\AnalyzersCommand;
use voku\AgentLoop\Cli\CommandCatalog;
use voku\AgentLoop\Cli\CommandId;
use voku\AgentLoop\Cli\CommandsCommand;
use voku\AgentLoop\Cli\RemovedCommands;
use voku\AgentLoop\Edit\EditCommand;
use voku\AgentLoop\ExternalIssue\GitHubIssueProvider;
use voku\AgentLoop\ExternalIssue\JiraIssueProvider;
use voku\AgentLoop\ExternalIssue\ProjectIssuePersistencePolicy;
use voku\AgentLoop\GitHooks\GitHooksCli;
use voku\AgentLoop\Init\InitCli;
use voku\AgentLoop\Init\RepositorySetupService;
use voku\AgentLoop\LineNotes\LineNotesCommand;
use voku\AgentLoop\Workflow\FocusedTestCoverageClaims;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\ImplementationSnapshot;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowCli;
use voku\AgentRecallCompiler\Cli as RecallCli;
use voku\AgentRecallCompiler\Review\ReviewCli as RecallReviewCli;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentSession\AmbiguousActiveSession;
use voku\AgentSession\Cli as SessionCli;
use voku\AgentSession\SessionStore;

/**
 * Unified entrypoint for the governed agentic-coding loop.
 *
 * Delegated package CLIs keep their own commands while ProjectLayout owns the
 * repository-local workflow-state defaults shared by the umbrella commands.
 */
final class Dispatcher
{
    public function __construct(
        private readonly string $rootPath,
    ) {
    }

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        if (MemoryLimit::shouldRaise((string) ini_get('memory_limit'))) {
            ini_set('memory_limit', MemoryLimit::MINIMUM);
        }

        $scriptName = $argv[0] ?? 'agent-loop';
        $rawNamespace = $argv[1] ?? 'help';
        if ($rawNamespace === '--version') {
            echo 'agent-loop ' . (InstalledVersions::getPrettyVersion('voku/agent-loop') ?? 'unknown') . "\n";

            return 0;
        }

        $rest = array_slice($argv, 2);
        $namespace = match ($rawNamespace) {
            '--help', '-h', '' => 'help',
            default => $rawNamespace,
        };

        $removed = RemovedCommands::message($namespace, $rest[0] ?? null);
        if ($removed !== null) {
            fwrite(STDERR, '[FAIL] ' . $removed . "\n");

            return 1;
        }

        $commandId = CommandId::tryFrom($namespace);
        if ($commandId === null) {
            return $this->printUsage(1, $rawNamespace);
        }

        return match ($commandId) {
            CommandId::Enter => (new HostFrontDoorApplication($this->rootPath))->run('enter', $rest),
            CommandId::Finish => (new HostFrontDoorApplication($this->rootPath))->run('finish', $rest),
            CommandId::Quick => (new HostFrontDoorApplication($this->rootPath))->run('quick', $rest),
            CommandId::Repair => (new HostFrontDoorApplication($this->rootPath))->run('repair', $rest),
            CommandId::Pipeline => (new HostFrontDoorApplication($this->rootPath))->run('pipeline', $rest),
            CommandId::Analyzers => (new AnalyzersCommand($this->rootPath))->run($rest),
            CommandId::LineNotes => (new LineNotesCommand($this->rootPath))->run($rest),
            CommandId::Edit => (new EditCommand($this->rootPath))->run($rest),
            CommandId::Board => $this->dispatchBoard($scriptName, $rest),
            CommandId::Verify => (new AgentLoopVerifier($this->rootPath))->run($rest),
            CommandId::Learn => $this->dispatchLearn($scriptName, $rest),
            CommandId::Recall => $this->dispatchRecall($scriptName, $rest),
            CommandId::Session => $this->dispatchSession($scriptName, $rest),
            CommandId::Workflow => $this->dispatchWorkflow($rest),
            CommandId::Map => $this->dispatchMap($scriptName, $rest),
            CommandId::Memory => (new MemoryPromotionAnalyzer($this->rootPath))->run($rest),
            CommandId::Review => $this->dispatchReview($scriptName, $rest),
            CommandId::Setup => (new InitCli($this->rootPath))->run($rest),
            CommandId::Githooks => (new GitHooksCli($this->rootPath))->run($rest),
            CommandId::Commands => (new CommandsCommand())->run($rest),
            CommandId::Help => $this->printUsage(0),
        };
    }

    /**
     * agent-kanban has no tracker access of its own; a card's `External issue` system selects one of these readers.
     * `external_issues` in init.json decides whether what they read may be written into files.
     *
     * @param list<string> $arguments
     */
    private function board(array $arguments = []): CliApplication
    {
        return new CliApplication($this->layout()->boardRoot(), providerClasses: [
            'github' => GitHubIssueProvider::class,
            'jira' => JiraIssueProvider::class,
        ], persistencePolicy: new ProjectIssuePersistencePolicy($this->rootPath, $arguments));
    }

    /**
     * agent-kanban names the files it looks for; here one command writes them.
     *
     * @param list<string> $rest
     */
    private function dispatchBoard(string $scriptName, array $rest): int
    {
        $exit = $this->board($rest)->run($this->subArgv($scriptName, $rest));
        if ($exit !== 0 && !$this->hasOption($rest, 'root') && !$this->hasOption($rest, 'config')) {
            try {
                // setup scaffold makes a board in the state root, which a project with another board folder does not read.
                $missing = $this->layout()->boardRoot() === $this->layout()->stateRoot()
                    && (new BoardContextResolver())->resolveOptional($this->layout()->boardRoot()) === null;
            } catch (AgentKanbanException) {
                $missing = false;
            }
            if ($missing) {
                fwrite(STDERR, 'This project has no board yet. Run: ' . (new RepositorySetupService($this->rootPath))->boardScaffoldCommand() . "\n");
            }
        }

        return $exit;
    }

    /** @param list<string> $rest */
    private function dispatchLearn(string $scriptName, array $rest): int
    {
        $command = $rest[0] ?? 'help';
        if ($command === 'finding-export') {
            return $this->dispatchFindingExport(array_slice($rest, 1));
        }
        if ($command === 'capture') {
            $rest[0] = 'finding-capture';
        }
        // A standalone install has no program agent-learning-note beside it.
        if ($command === 'note') {
            return (new LearningNoteCli())->run($this->subArgv($scriptName, array_slice($rest, 1)));
        }

        if (!in_array($command, ['help', '--help', '-h', ''], true) && !$this->hasOption($rest, 'root')) {
            $layout = $this->layout();
            $rest[] = '--root';
            $rest[] = $layout->learningRoot();
        }

        $exit = (new LearningCli())->run($this->subArgv($scriptName, $rest));
        if ($exit === 0 && in_array($command, ['help', '--help', '-h', ''], true)) {
            echo "\nagent-loop extension:\n";
            echo "  note ...   the commands of agent-learning-note; note help lists them\n";
            echo "  capture --task TASK --by ACTOR --observation TEXT --hypothesis TEXT --evidence TEXT [--scope PATH]\n";
            echo "  finding-export --target-package PACKAGE --source-repository OWNER/REPO [--root PATH]\n";
        }

        return $exit;
    }

    /** @param list<string> $tokens */
    private function dispatchFindingExport(array $tokens): int
    {
        $targetPackage = $this->optionValue($tokens, 'target-package');
        $sourceRepository = $this->optionValue($tokens, 'source-repository');
        if ($targetPackage === null || $sourceRepository === null) {
            fwrite(STDERR, "[FAIL] learn finding-export: --target-package and --source-repository are required.\n");

            return 1;
        }

        try {
            echo (new FindingExporter())->export(
                $this->optionValue($tokens, 'root') ?? $this->layout()->learningRoot(),
                $targetPackage,
                $sourceRepository,
            );

            return 0;
        } catch (\Throwable $throwable) {
            fwrite(STDERR, '[FAIL] learn finding-export: ' . $throwable->getMessage() . "\n");

            return 1;
        }
    }

    /** @param list<string> $rest */
    private function dispatchSession(string $scriptName, array $rest): int
    {
        $resolved = $this->resolveSessionArgv($rest);
        if ($resolved === null) {
            return 1;
        }

        if (!$this->hasOption($resolved, 'root')) {
            $resolved[] = '--root';
            $resolved[] = $this->layout()->sessionsRoot();
        }

        $resolved = $this->bindGovernedValidation($resolved);
        if ($resolved === null) {
            return 1;
        }

        return (new SessionCli())->run($this->subArgv($scriptName, $resolved));
    }

    /** @param list<string> $rest */
    private function dispatchWorkflow(array $rest): int
    {
        return (new WorkflowCli($this->rootPath))->run($rest);
    }

    /** @param list<string> $rest */
    private function dispatchReview(string $scriptName, array $rest): int
    {
        $command = $this->resolveReviewArgv($rest);
        try {
            $contract = $this->governedReviewContract($command);
            // Binding captures the implementation snapshot, which refuses unsafe or missing scope by throwing.
            $resolved = $this->bindGovernedReview($command, $contract);
        } catch (\RuntimeException $exception) {
            fwrite(STDERR, '[FAIL] review ' . ($command[0] ?? '') . ': ' . $exception->getMessage() . "\n");

            return 1;
        }
        if ($resolved === null) {
            return 1;
        }

        if (in_array($resolved[0] ?? null, ['blindspots', 'code'], true)) {
            $prompting = (new InitConfigLoader($this->rootPath))->effectivePrompting();
            if (!in_array('--language', $resolved, true)) {
                $resolved[] = '--language';
                $resolved[] = $prompting['language'];
            }
            if ($resolved[0] === 'blindspots' && !in_array('--tone', $resolved, true)) {
                $resolved[] = '--tone';
                $resolved[] = $prompting['blindspots']['tone'];
            }
        }

        // The focused-test coverage claims (#1263) come from the same Contract read as the binding above. Recall's
        // review CLI cannot take them as argv, so the governed review would otherwise write a prompt without them.
        return (new RecallReviewCli($this->rootPath))
            ->withCoverageClaims($contract !== null ? FocusedTestCoverageClaims::forContract($contract) : [])
            ->run($this->subArgv($scriptName, $resolved));
    }

    /**
     * The task's approved Contract for a governed `review blindspots` or `review code`, read once so the blind-spot
     * binding and the coverage claims describe the same revision. Null for other commands, an unsafe task id, or a
     * task without an approved Contract.
     *
     * @param list<string> $resolved
     *
     * @throws \RuntimeException when the task's Contract cannot be read or decoded
     */
    private function governedReviewContract(array $resolved): ?TaskContract
    {
        $taskId = $resolved[1] ?? null;
        if (!in_array($resolved[0] ?? null, ['blindspots', 'code'], true) || !is_string($taskId) || !$this->isSafeTaskId($taskId)) {
            return null;
        }
        $contract = (new TaskContractStore($this->rootPath))->find($taskId);

        return $contract !== null && $contract->status === TaskContract::APPROVED ? $contract : null;
    }

    /** @param list<string> $rest */
    private function dispatchMap(string $scriptName, array $rest): int
    {
        $languages = null;
        try {
            $rest = $this->withDeclaredMapOptions($rest);
            // Commands that read the map renew a stale one, with the readers of the project.
            $languages = (new ProjectLayout($this->rootPath))->knownMapLanguages();
        } catch (\RuntimeException $exception) {
            // A wrong setting does not stop a question to the map.
            if (($rest[0] ?? null) === 'build') {
                fwrite(STDERR, '[FAIL] map build: ' . $exception->getMessage() . "\n");

                return 1;
            }
        }

        $exit = (new AgentMapCli(
            projectRoot: $this->rootPath,
            mapRoot: $this->layout()->mapRoot(),
            languages: $languages,
        ))->run($this->subArgv($scriptName, $rest));
        $missing = $exit === 0 ? null : PhpRuntime::missingExtension();
        if ($missing !== null) {
            fwrite(STDERR, '[FAIL] map: this is ' . $missing . ".\n");
        }

        return $exit;
    }

    /**
     * `map build` uses the project's declared languages and paths unless the caller supplies
     * either option itself. `map build` and `map refresh` both use the declared
     * `map.phpstan_config` unless the caller supplies --phpstan-config (#1403), and say so on
     * stderr, because a refresh of a map built on another configuration switches it. Explicit CLI
     * options stay authoritative; invalid persisted settings stop a build that needs them instead
     * of silently falling back to defaults.
     *
     * @param list<string> $rest
     *
     * @return list<string>
     */
    private function withDeclaredMapOptions(array $rest): array
    {
        $command = $rest[0] ?? null;
        if (($command !== 'build' && $command !== 'refresh')
            || $this->hasOption($rest, 'help')
            || in_array('-h', $rest, true)) {
            return $rest;
        }

        $layout = new ProjectLayout($this->rootPath);
        if (!$this->hasOption($rest, 'phpstan-config')) {
            $configuration = $layout->mapPhpStanConfig();
            if ($configuration !== null) {
                $rest[] = '--phpstan-config=' . $configuration;
                fwrite(STDERR, '[INFO] map ' . $command . ': using the PHPStan configuration ' . $configuration
                    . ' that map.phpstan_config declares in .agent-loop/init.json; pass --phpstan-config to choose another.' . "\n");
            }
        }
        if ($command !== 'build') {
            return $rest;
        }

        if (!$this->hasOption($rest, 'languages')) {
            $languages = $layout->mapLanguages();
            if (!$languages->isPhpOnly()) {
                $rest[] = '--languages=' . implode(',', $languages->names());
            }
        }

        if (!$this->hasOption($rest, 'paths')) {
            $paths = $layout->mapPaths();
            if ($paths !== []) {
                $rest[] = '--paths=' . implode(',', $paths);
            }
        }

        return $rest;
    }

    /** @param list<string> $tokens */
    private function hasOption(array $tokens, string $name): bool
    {
        foreach ($tokens as $token) {
            if ($token === '--' . $name || str_starts_with($token, '--' . $name . '=')) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $tokens */
    private function optionValue(array $tokens, string $name): ?string
    {
        $prefix = '--' . $name . '=';
        $count = count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            if (str_starts_with($tokens[$i], $prefix)) {
                $value = substr($tokens[$i], strlen($prefix));

                return $value !== '' ? $value : null;
            }
            if ($tokens[$i] !== '--' . $name) {
                continue;
            }

            $value = $tokens[$i + 1] ?? null;

            return is_string($value) && $value !== '' && !str_starts_with($value, '--') ? $value : null;
        }

        return null;
    }

    /**
     * @param list<string> $rest
     * @return list<string>|null
     */
    private function bindGovernedValidation(array $rest): ?array
    {
        if (($rest[0] ?? null) !== 'validation' || ($rest[1] ?? null) !== 'record') {
            return $rest;
        }
        $sessionId = $rest[2] ?? null;
        if (!is_string($sessionId) || $sessionId === '') {
            return $rest;
        }
        $sessionRoot = $this->optionValue($rest, 'root') ?? $this->layout()->sessionsRoot();
        $store = new SessionStore();
        if (!$store->exists($sessionRoot, $sessionId)) {
            return $rest;
        }
        $session = $store->load($sessionRoot, $sessionId);
        $contract = (new TaskContractStore($this->rootPath))->find($session->taskId);
        if ($contract === null || $contract->status !== TaskContract::APPROVED) {
            return $rest;
        }
        if ($this->hasOption($rest, 'implementation-snapshot')) {
            echo "[ERROR] Governed validation snapshot identity is derived by agent-loop; do not pass --implementation-snapshot.\n";

            return null;
        }
        $revision = $this->optionValue($rest, 'contract-revision');
        if ($revision === null || filter_var($revision, FILTER_VALIDATE_INT) === false || (int) $revision !== $contract->revision) {
            echo "[ERROR] Governed validation must record current Contract revision {$contract->revision}.\n";

            return null;
        }
        $snapshot = ImplementationSnapshot::capture($this->rootPath, $contract);

        return array_merge($rest, ['--implementation-snapshot', $snapshot->digest]);
    }

    /**
     * @param list<string> $rest
     * @return list<string>|null
     */
    private function bindGovernedReview(array $rest, ?TaskContract $contract): ?array
    {
        if (($rest[0] ?? null) !== 'blindspots' || $contract === null) {
            return $rest;
        }
        if ($this->hasOption($rest, 'contract-revision') || $this->hasOption($rest, 'implementation-snapshot')) {
            echo "[ERROR] Governed review evidence identity is derived by agent-loop; do not pass Contract/snapshot binding options.\n";

            return null;
        }
        $snapshot = ImplementationSnapshot::capture($this->rootPath, $contract);

        return array_merge($rest, [
            '--contract-revision', (string) $contract->revision,
            '--implementation-snapshot', $snapshot->digest,
        ]);
    }

    /**
     * @param list<string> $rest
     * @return list<string>
     */
    private function resolveReviewArgv(array $rest): array
    {
        $command = $rest[0] ?? null;
        if (!in_array($command, ['blindspots', 'code'], true)) {
            return $rest;
        }

        foreach ($rest as $token) {
            if ($token === '--output-dir' || str_starts_with($token, '--output-dir=')) {
                return $rest;
            }
        }

        $taskId = $rest[1] ?? '';
        if (!$this->isSafeTaskId($taskId)) {
            return $rest;
        }

        return array_merge($rest, ['--output-dir', $this->layout()->recallTaskDirectory($taskId)]);
    }

    /** @param list<string> $rest */
    private function dispatchRecall(string $scriptName, array $rest): int
    {
        $exit = (new RecallCli())->run($this->subArgv($scriptName, $this->resolveRecallArgv($rest)));

        if ($exit === 0 && ($rest[0] ?? null) === 'compile' && array_intersect(['--help', '-h'], $rest) === []) {
            echo "\n[NOTE] Recall artifacts were written for review or harness ingestion.\n";
            echo "[ACTION REQUIRED] Pass system.md / validation-plan.md into your agent workflow manually unless your harness consumes them automatically.\n";
        }

        return $exit;
    }

    /**
     * Resolve task IDs accepted as ergonomic aliases by Session commands to
     * the one active Session id. Durable Contract/Learning operations are not
     * Session commands and therefore have no compatibility aliases here.
     *
     * @param list<string> $rest
     * @return list<string>|null
     */
    private function resolveSessionArgv(array $rest): ?array
    {
        $command = $rest[0] ?? null;
        $tokens = array_slice($rest, 1);
        $positionalIndex = match ($command) {
            'record', 'checkpoint', 'close', 'claim', 'show' => 0,
            'validation' => 1,
            default => null,
        };
        if ($positionalIndex === null || !isset($tokens[$positionalIndex])) {
            return $rest;
        }

        $candidate = $tokens[$positionalIndex];
        if (str_starts_with($candidate, '--')) {
            return $rest;
        }

        $sessionRoot = $this->optionValue($rest, 'root') ?? $this->layout()->sessionsRoot();
        if (!is_dir($sessionRoot)) {
            return $rest;
        }

        $store = new SessionStore();
        try {
            $store->load($sessionRoot, $candidate);

            return $rest;
        } catch (\RuntimeException) {
            // Resolve the candidate as a task id below.
        }

        $ambiguityMessage = null;
        try {
            $active = $store->activeForTask($sessionRoot, $candidate);
        } catch (AmbiguousActiveSession $exception) {
            $ambiguityMessage = $exception->getMessage();
        }
        if ($ambiguityMessage !== null) {
            echo '[ERROR] ' . $ambiguityMessage . "\n";

            return null;
        }
        if ($active === null) {
            $open = $store->openForTask($sessionRoot, $candidate);
            if (count($open) === 1) {
                $active = $open[0];
            }
        }
        if ($active === null) {
            if ($store->allForTask($sessionRoot, $candidate) === []) {
                return $rest;
            }
            echo "[ERROR] Multiple sessions found for task {$candidate}. Pass the generated session id explicitly.\n";

            return null;
        }

        $tokens[$positionalIndex] = $active->id;

        return array_merge([$command], $tokens);
    }

    /**
     * @param list<string> $rest
     * @return list<string>
     */
    private function resolveRecallArgv(array $rest): array
    {
        $command = $rest[0] ?? null;
        if (in_array($command, ['compile', 'log-outcome'], true) && !$this->hasOption($rest, 'root')) {
            $rest[] = '--root';
            $rest[] = $this->layout()->learningRoot();
        }

        if ($command !== 'compile') {
            return $rest;
        }

        if ($this->hasOption($rest, 'output-dir')) {
            return $rest;
        }

        $taskId = $this->optionValue($rest, 'task');
        if ($taskId === null || !$this->isSafeTaskId($taskId)) {
            return $rest;
        }

        return array_merge($rest, ['--output-dir', $this->layout()->recallTaskDirectory($taskId)]);
    }

    private function isSafeTaskId(string $taskId): bool
    {
        return preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/', $taskId) === 1
            && !str_contains($taskId, '..');
    }

    /**
     * @param list<string> $rest
     * @return list<string>
     */
    private function subArgv(string $scriptName, array $rest): array
    {
        return array_merge([$scriptName], $rest);
    }

    private function layout(): ProjectLayout
    {
        return new ProjectLayout($this->rootPath);
    }

    private function printUsage(int $exitCode, string $unknownNamespace = ''): int
    {
        if ($unknownNamespace !== '') {
            fwrite(STDERR, "Unknown command: {$unknownNamespace}\n\n");
        }

        $usage = CommandCatalog::renderUsage();

        if ($unknownNamespace === '') {
            echo $usage;
        } else {
            fwrite(STDERR, $usage);
        }

        return $exitCode;
    }
}
