<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use InvalidArgumentException;
use voku\AgentLoop\Cli\OptionTokens;
use voku\AgentLoop\PathResolver;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\ProjectLayout;

final readonly class InitStatusCommand
{
    /**
     * @var list<array{alias: string, canonical: string}>
     */
    private const array BUILTIN_ALIASES = [
        ['alias' => 'openai-codex', 'canonical' => 'codex'],
        ['alias' => 'claude-code', 'canonical' => 'claude'],
        ['alias' => 'open-code', 'canonical' => 'opencode'],
        ['alias' => 'github-copilot', 'canonical' => 'copilot'],
        ['alias' => 'gemini-cli', 'canonical' => 'gemini'],
        ['alias' => 'agy', 'canonical' => 'antigravity'],
        ['alias' => 'google-antigravity', 'canonical' => 'antigravity'],
    ];

    public function __construct(private string $rootPath)
    {
    }

    /**
     * @param list<string> $tokens
     */
    public function run(array $tokens): int
    {
        $argumentError = $this->validateTokens($tokens);
        if ($argumentError !== null) {
            fwrite(\STDERR, $argumentError . "\n");

            return 1;
        }

        $requestedConfig = OptionTokens::value($tokens, 'config');
        $layout = new ProjectLayout($this->rootPath);
        $canonicalConfig = $layout->configPath();
        $config = (new InitConfigLoader($this->rootPath))->load(
            $requestedConfig ?? (is_file($canonicalConfig) ? $layout->display($canonicalConfig) : null),
        );
        foreach ([...$config['warnings'], ...$config['agent_skills_ignored'], ...$config['agent_skills_missing']] as $warning) {
            echo $warning . "\n";
        }

        $paths = AgentAssetSourcePaths::fromConfig($this->rootPath, $config, $this->readPathOverrides($tokens));

        echo "agent-loop setup status\n\n";

        $activation = new RepositoryActivation($this->rootPath);
        $projectedAgents = $this->projectedSkillAgents();
        $gitIntegrationChecks = $activation->localGitIntegrationChecks();

        echo "Activation:\n";
        foreach ($this->buildActivationResults($activation, $projectedAgents, $gitIntegrationChecks) as $result) {
            echo $result->render() . "\n";
        }
        echo "\n";

        echo "Source paths:\n";
        foreach ($this->buildSourceResults($paths) as $result) {
            echo $result->render() . "\n";
        }
        echo "\n";

        echo "Local overrides:\n";
        foreach ($this->localOverrideLines($config['prompting']) as $line) {
            echo $line . "\n";
        }
        echo "\n";

        echo "Agent aliases:\n";
        foreach (self::BUILTIN_ALIASES as $aliasDefinition) {
            echo InitCheckResult::info('alias ' . $aliasDefinition['alias'] . ' -> ' . $aliasDefinition['canonical'])->render() . "\n";
        }
        echo "\n";

        $staleLines = [];
        $driftLines = [];
        echo "Target manifests:\n";
        // The digests the install plan compares with, so an entry install-assets would replace is not listed as current.
        $projectedDigests = (new RepositorySetupService($this->rootPath))->projectedDigests($paths);
        foreach ((new ManagedAssetTargetCatalog($this->rootPath))->reportTargets($paths) as $target) {
            [$manifestLine, $staleLine, $targetDriftLines] = $this->reportManifestTarget($target, $projectedDigests);
            echo $manifestLine . "\n";
            if ($staleLine !== null) {
                $staleLines[] = $staleLine;
            }
            foreach ($targetDriftLines as $driftLine) {
                $driftLines[] = $driftLine;
            }
        }
        echo "\n";

        echo "Stale managed entries:\n";
        foreach ($staleLines as $staleLine) {
            echo $staleLine . "\n";
        }

        echo "\nManaged asset drift:\n";
        if ($driftLines === []) {
            echo "[INFO] no projected managed assets with drift evidence\n";
        } else {
            foreach ($driftLines as $driftLine) {
                echo $driftLine . "\n";
            }
        }

        $nextCommands = $this->buildNextCommands($activation, $projectedAgents, $gitIntegrationChecks);
        if ($nextCommands !== []) {
            echo "\nNext:\n";
            foreach ($nextCommands as $command) {
                echo '  ' . $command . "\n";
            }
        }

        return 0;
    }

    /**
     * Where each overridable presentation value comes from (#1868, decision 10). The local file is the developer's
     * own and never Contract evidence; Contracts record the committed project file.
     *
     * @param array{language: string, blindspots: array{tone: 'measured'|'direct'|'unflinching'}} $prompting
     *
     * @return list<string>
     */
    private function localOverrideLines(array $prompting): array
    {
        $local = (new InitConfigLoader($this->rootPath))->localOverrides($prompting);
        if (!$local['present']) {
            return [InitCheckResult::info('no ' . ProjectLayout::LOCAL_CONFIG_RELATIVE . '; project values apply (overridable: ' . implode(', ', InitConfigLoader::LOCAL_OVERRIDE_KEYS) . ')')->render()];
        }
        $lines = $local['warnings'];
        if (GitWorkTree::detected($this->rootPath) && !GitWorkTree::ignores($this->rootPath, ProjectLayout::LOCAL_CONFIG_RELATIVE)) {
            $lines[] = '[WARN] local config: ' . ProjectLayout::LOCAL_CONFIG_RELATIVE . ' is not ignored by Git; add it to .gitignore so it is never committed';
        }
        $project = ['prompting.language' => $prompting['language'], 'prompting.blindspots.tone' => $prompting['blindspots']['tone']];
        foreach ($local['overridden'] as $key => $value) {
            $lines[] = InitCheckResult::info($key . ' = ' . $value . ' from ' . ProjectLayout::LOCAL_CONFIG_RELATIVE . ' (project: ' . ($project[$key] ?? 'unset') . ')')->render();
        }
        if ($local['overridden'] === [] && $local['warnings'] === []) {
            $lines[] = InitCheckResult::info(ProjectLayout::LOCAL_CONFIG_RELATIVE . ' overrides nothing')->render();
        }

        return $lines;
    }

    /**
     * @param list<string> $projectedAgents
     * @param list<InitCheckResult> $gitIntegrationChecks
     * @return list<InitCheckResult>
     */
    private function buildActivationResults(
        RepositoryActivation $activation,
        array $projectedAgents,
        array $gitIntegrationChecks,
    ): array {
        $results = [$activation->cliCheck()];

        $results[] = $projectedAgents === []
            ? InitCheckResult::warn(
                'Host skills: not projected for any host, so no running agent can read them; run '
                . $activation->installAssetsCommand(),
            )
            : InitCheckResult::ok('Host skills: projected for ' . implode(', ', $projectedAgents));

        return [...$results, ...$gitIntegrationChecks];
    }

    /**
     * @param list<string> $projectedAgents
     * @param list<InitCheckResult> $gitIntegrationChecks
     * @return list<string>
     */
    private function buildNextCommands(
        RepositoryActivation $activation,
        array $projectedAgents,
        array $gitIntegrationChecks,
    ): array {
        $commands = [];
        if ($projectedAgents === []) {
            $commands[] = $activation->installAssetsCommand();
        }

        foreach ($gitIntegrationChecks as $check) {
            if (str_starts_with($check->render(), '[WARN]')) {
                $commands[] = $activation->commitTemplateRepairCommand();

                break;
            }
        }

        return $commands;
    }

    /** @return list<string> */
    private function projectedSkillAgents(): array
    {
        $catalog = new ManagedAssetTargetCatalog($this->rootPath);
        $agents = [];
        foreach (InitAgent::canonicalNames() as $agent) {
            $manifestPath = rtrim($catalog->skillsTargetRoot($agent), '/') . '/' . InitSyncManifest::fileName();
            if (is_file($manifestPath)) {
                $agents[] = $agent;
            }
        }

        return $agents;
    }

    /** @return list<InitCheckResult> */
    private function buildSourceResults(AgentAssetSourcePaths $paths): array
    {
        $catalog = new ManagedAssetTargetCatalog($this->rootPath);
        $hooksRoot = $paths->absoluteHooksRoot();
        $hooksJsonExists = is_file($hooksRoot . '/hooks.json');
        $hookScriptsCount = count($catalog->hookScriptFiles($hooksRoot));

        return [
            InitCheckResult::ok('skills-root: ' . InitConfigLoader::oneLine($paths->skillsRoot()) . ' (' . count($catalog->skillSourceEntries($paths)) . ' skill(s))'),
            InitCheckResult::ok('subagents-root: ' . InitConfigLoader::oneLine($paths->subagentsRoot()) . ' (' . count($catalog->subagentSourceFiles($paths)) . ' file(s))'),
            InitCheckResult::ok('hooks-root: ' . InitConfigLoader::oneLine($paths->hooksRoot()) . ' (hooks.json: ' . ($hooksJsonExists ? 'yes' : 'no') . ', scripts: ' . $hookScriptsCount . ')'),
            InitCheckResult::info('tools-root: ' . InitConfigLoader::oneLine($paths->toolsRoot()) . ' (' . (is_dir($paths->absoluteToolsRoot()) ? 'found' : 'missing') . ')'),
        ];
    }

    /**
     * @param \Closure(ManagedAssetTarget, string): ?string $projectedDigests
     * @return array{0: string, 1: ?string, 2: list<string>}
     */
    private function reportManifestTarget(ManagedAssetTarget $target, \Closure $projectedDigests): array
    {
        $label = $target->label;
        $targetRoot = $target->targetRoot;
        $desiredEntries = $target->desiredEntries();

        if (!$target->hasManifest()) {
            // A subagent target names the error that keeps its sources from resolving although nothing is installed
            // for its host; a hook target keeps its line.
            $sourceError = $target->kind === ManagedAssetKind::SUBAGENTS ? $target->expectation->failure : null;

            return [
                '[INFO] ' . $label . ': no manifest at ' . $target->manifestPath() . ($sourceError === null ? '' : '; source invalid: ' . $sourceError),
                null,
                $this->unmanagedTargetLines($label, $targetRoot, $desiredEntries),
            ];
        }

        try {
            $manifest = InitSyncManifest::load($targetRoot, $target->kind->value, $target->host);
        } catch (InvalidArgumentException $exception) {
            return ['[WARN] ' . $label . ': ' . $exception->getMessage(), null, []];
        }

        $managedEntryCount = count($manifest->managedEntries());
        $manifestLine = '[OK] ' . $label . ': manifest found (' . $managedEntryCount . ' managed entrie(s))';

        if ($desiredEntries === null) {
            $staleLine = '[INFO] ' . $label . ': stale entries not checked (source invalid)';
        } else {
            $staleEntries = $manifest->staleEntries($desiredEntries);
            $staleLine = $staleEntries === []
                ? '[OK] ' . $label . ': no stale managed entries'
                : '[WARN] ' . $label . ': stale managed entries: ' . implode(', ', $staleEntries);
        }

        $projection = (new ManagedAssetDriftProjector())->projectTarget($target, $projectedDigests);
        if ($projection->failure !== null) {
            if (!$manifest->hasDriftEvidence()) {
                return [$manifestLine, $staleLine, $this->driftLines($label, [
                    'current' => [],
                    'locally_modified' => [],
                    'stale' => [],
                    'incompatible' => [],
                    'project_owned' => [],
                    'unverifiable' => $manifest->managedEntries(),
                ])];
            }

            return [
                $manifestLine,
                $staleLine,
                ['[WARN] ' . $label . ': ' . $projection->failure],
            ];
        }

        return [$manifestLine, $staleLine, $this->driftLines($label, [
            'current' => $projection->current,
            'locally_modified' => $projection->locallyModified,
            'stale' => $projection->stale,
            'incompatible' => $projection->incompatible,
            'project_owned' => $projection->projectOwned,
            'unverifiable' => $projection->unverifiable,
        ])];
    }

    /**
     * @param list<string>|null $desiredEntries
     * @return list<string>
     */
    private function unmanagedTargetLines(string $label, string $targetRoot, ?array $desiredEntries): array
    {
        if ($desiredEntries === null) {
            return [];
        }

        $projectOwned = [];
        foreach ($desiredEntries as $entry) {
            if (InitSyncManifest::representationDigest($targetRoot, $entry) !== null) {
                $projectOwned[] = $entry;
            }
        }
        if ($projectOwned === []) {
            return [];
        }

        sort($projectOwned, SORT_STRING);

        return ['[INFO] ' . $label . ': unmanaged/project-owned: ' . implode(', ', $projectOwned)];
    }

    /**
     * @param array{
     *     current:list<string>,
     *     locally_modified:list<string>,
     *     stale:list<string>,
     *     incompatible:list<string>,
     *     project_owned:list<string>,
     *     unverifiable:list<string>
     * } $states
     * @return list<string>
     */
    private function driftLines(string $label, array $states): array
    {
        $lines = [];
        if ($states['current'] !== []) {
            $lines[] = '[OK] ' . $label . ': current: ' . implode(', ', $states['current']);
        }
        if ($states['locally_modified'] !== []) {
            $lines[] = '[WARN] ' . $label . ': locally modified: ' . implode(', ', $states['locally_modified']);
        }
        if ($states['stale'] !== []) {
            $lines[] = '[WARN] ' . $label . ': stale: ' . implode(', ', $states['stale']);
        }
        if ($states['incompatible'] !== []) {
            $lines[] = '[WARN] ' . $label . ': incompatible with installed runtime capabilities: ' . implode(', ', $states['incompatible']);
        }
        if ($states['project_owned'] !== []) {
            $lines[] = '[INFO] ' . $label . ': unmanaged/project-owned: ' . implode(', ', $states['project_owned']);
        }
        if ($states['unverifiable'] !== []) {
            $lines[] = '[WARN] ' . $label . ': drift evidence unavailable for legacy managed entries; resync to establish a baseline: ' . implode(', ', $states['unverifiable']);
        }

        return $lines;
    }

    /**
     * @param list<string> $tokens
     * @return array<string, string>
     */
    private function readPathOverrides(array $tokens): array
    {
        $overrides = [];
        foreach (['skills-root', 'subagents-root', 'hooks-root', 'tools-root'] as $option) {
            $value = OptionTokens::value($tokens, $option);
            if ($value !== null) {
                $overrides[$option] = $value;
            }
        }

        return $overrides;
    }

    /** @param list<string> $tokens */
    private function validateTokens(array $tokens): ?string
    {
        $valueOptions = ['config', 'skills-root', 'subagents-root', 'hooks-root', 'tools-root'];
        $count = count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            if (!str_starts_with($token, '--')) {
                return 'Unknown setup status argument: ' . $token;
            }

            $normalized = strtok(substr($token, 2), '=');
            if (!in_array($normalized, $valueOptions, true)) {
                return 'Unknown setup status option: --' . $normalized;
            }

            if (!str_contains($token, '=')) {
                $candidate = $tokens[$i + 1] ?? null;
                if (!is_string($candidate) || str_starts_with($candidate, '--')) {
                    return 'Missing value for setup status option: --' . $normalized;
                }

                ++$i;
            }
        }

        return null;
    }
}
