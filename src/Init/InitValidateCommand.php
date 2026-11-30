<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use InvalidArgumentException;
use voku\AgentLoop\Cli\OptionTokens;
use voku\AgentLoop\ProjectLayout;

final readonly class InitValidateCommand
{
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

        $kind = InitAssetKind::fromCli(OptionTokens::value($tokens, 'kind'));
        if ($kind === null) {
            fwrite(\STDERR, "Missing or invalid required option: --kind\n");

            return 1;
        }

        $requestedConfig = OptionTokens::value($tokens, 'config');
        $layout = new ProjectLayout($this->rootPath);
        $canonicalConfig = $layout->configPath();
        $config = (new InitConfigLoader($this->rootPath))->load(
            $requestedConfig ?? (is_file($canonicalConfig) ? $layout->display($canonicalConfig) : null),
        );
        foreach ($config['warnings'] as $warning) {
            echo $warning . "\n";
        }

        try {
            $agentName = $this->parseOptionalAgent($kind, $tokens, $config['agents']);
        } catch (InvalidArgumentException $exception) {
            fwrite(\STDERR, $exception->getMessage() . "\n");

            return 1;
        }

        $overrides = $this->readPathOverrides($tokens);
        if ($agentName === 'claude' && isset($overrides['hooks-root'])) {
            $overrides['claude-hooks-root'] = $overrides['hooks-root'];
            unset($overrides['hooks-root']);
        }

        $paths = AgentAssetSourcePaths::fromSources($this->rootPath, $config['paths'], $overrides);

        if ($kind->isSkills()) {
            return $this->validateSkills($paths);
        }

        if ($kind->isSubagents()) {
            return $this->validateSubagents($paths);
        }

        if ($kind->isHooks()) {
            return $agentName === 'claude' ? $this->validateClaudeHooks($paths) : $this->validateHooks($paths);
        }

        $skillsExit = $this->validateSkills($paths);
        $subagentsExit = $this->validateSubagents($paths);
        $hooksExit = $this->validateHooks($paths);

        return ($skillsExit === 0 && $subagentsExit === 0 && $hooksExit === 0) ? 0 : 1;
    }

    private function validateSkills(AgentAssetSourcePaths $paths): int
    {
        $skillFiles = $this->findSkillFiles($paths->absoluteSkillsRoot());
        foreach ($this->findDirectoriesWithoutSkillFile($paths->absoluteSkillsRoot()) as $directoryName) {
            echo '[WARN] validate skills: ' . InitConfigLoader::oneLine($paths->skillsRoot()) . '/' . $directoryName . ' has no SKILL.md and is never loaded' . "\n";
        }
        if ($skillFiles === []) {
            echo '[WARN] validate skills: no skills found under ' . InitConfigLoader::oneLine($paths->skillsRoot()) . '/*/SKILL.md' . "\n";

            return 0;
        }

        $errors = [];
        foreach ($skillFiles as $directoryName => $skillFile) {
            if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/', $directoryName) !== 1 || $directoryName === '.' || $directoryName === '..' || str_starts_with($directoryName, '.')) {
                $errors[] = '[FAIL] validate skills: invalid skill directory name ' . $directoryName;

                continue;
            }

            if (!is_readable($skillFile)) {
                $errors[] = '[FAIL] validate skills: unreadable skill ' . $directoryName;

                continue;
            }

            $content = file_get_contents($skillFile);
            if (!is_string($content) || trim($content) === '') {
                $errors[] = '[FAIL] validate skills: empty skill ' . $directoryName;
            }
        }

        if ($errors !== []) {
            foreach ($errors as $error) {
                echo $error . "\n";
            }

            return 1;
        }

        echo '[OK] validate skills: ' . count($skillFiles) . ' skill file(s) valid' . "\n";

        return 0;
    }

    private function validateSubagents(AgentAssetSourcePaths $paths): int
    {
        $subagentFiles = $this->findSubagentFiles($paths->absoluteSubagentsRoot());
        if ($subagentFiles === []) {
            echo '[WARN] validate subagents: no subagents found under ' . InitConfigLoader::oneLine($paths->subagentsRoot()) . '/*.md' . "\n";

            return 0;
        }

        $errors = [];
        foreach ($subagentFiles as $subagentFile) {
            foreach (SubagentDefinition::validationErrors($subagentFile) as $error) {
                $errors[] = '[FAIL] validate subagents: ' . basename($subagentFile) . ': ' . $error;
            }
        }

        if ($errors !== []) {
            foreach ($errors as $error) {
                echo $error . "\n";
            }

            return 1;
        }

        echo '[OK] validate subagents: ' . count($subagentFiles) . ' subagent file(s) valid' . "\n";

        return 0;
    }

    private function validateHooks(AgentAssetSourcePaths $paths): int
    {
        $hooksRoot = $paths->absoluteHooksRoot();
        if (!is_file($hooksRoot . '/hooks.json') && !is_dir($hooksRoot . '/hooks')) {
            echo '[WARN] validate hooks: no hooks found under ' . InitConfigLoader::oneLine($paths->hooksRoot()) . "\n";

            return 0;
        }

        $errors = CodexHooksDefinition::validationErrors($hooksRoot);
        if ($errors !== []) {
            foreach ($errors as $error) {
                echo '[FAIL] validate hooks: ' . $error . "\n";
            }

            return 1;
        }

        $definition = CodexHooksDefinition::fromRoot($hooksRoot);
        echo '[OK] validate hooks: hooks.json and ' . count($definition->scriptNames()) . ' hook file(s) valid' . "\n";

        return 0;
    }

    private function validateClaudeHooks(AgentAssetSourcePaths $paths): int
    {
        $hooksRoot = $paths->absoluteClaudeHooksRoot();
        if (!is_file($hooksRoot . '/hooks.json') && !is_dir($hooksRoot . '/hooks')) {
            echo '[WARN] validate hooks: no hooks found under ' . InitConfigLoader::oneLine($paths->claudeHooksRoot()) . "\n";

            return 0;
        }

        $errors = ClaudeHooksDefinition::validationErrors($hooksRoot);
        if ($errors !== []) {
            foreach ($errors as $error) {
                echo '[FAIL] validate hooks: ' . $error . "\n";
            }

            return 1;
        }

        $definition = ClaudeHooksDefinition::fromRoot($hooksRoot);
        echo '[OK] validate hooks: hooks.json and ' . count($definition->scriptNames()) . ' hook file(s) valid' . "\n";

        return 0;
    }

    /**
     * @param list<string> $tokens
     * @param array<string, array<string, string>> $configAgents
     */
    private function parseOptionalAgent(InitAssetKind $kind, array $tokens, array $configAgents): ?string
    {
        $agentValue = OptionTokens::value($tokens, 'agent');
        if ($agentValue === null) {
            return null;
        }

        $allowed = match (true) {
            $kind->isHooks() => ['codex', 'claude'],
            $kind->isSubagents() => ['codex', 'copilot', 'antigravity'],
            default => ['codex', 'claude', 'copilot', 'antigravity'],
        };

        $agent = InitAgent::parse($agentValue, $allowed, false, $configAgents);
        foreach ($agent->messages() as $message) {
            echo $message . "\n";
        }

        return $agent->canonicalName();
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

    /**
     * @param list<string> $tokens
     */
    private function validateTokens(array $tokens): ?string
    {
        $valueOptions = ['kind', 'agent', 'config', 'skills-root', 'subagents-root', 'hooks-root', 'tools-root'];
        $count = count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            if (!str_starts_with($token, '--')) {
                return 'Unknown setup validate argument: ' . $token;
            }

            $normalized = strtok(substr($token, 2), '=');
            if (!in_array($normalized, $valueOptions, true)) {
                return 'Unknown setup validate option: --' . $normalized;
            }

            if (!str_contains($token, '=')) {
                $candidate = $tokens[$i + 1] ?? null;
                if (!is_string($candidate) || str_starts_with($candidate, '--')) {
                    return 'Missing value for setup validate option: --' . $normalized;
                }

                ++$i;
            }
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    private function findSkillFiles(string $skillsRoot): array
    {
        if (!is_dir($skillsRoot)) {
            return [];
        }

        $files = [];
        foreach (scandir($skillsRoot) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $skillFile = $skillsRoot . '/' . $entry . '/SKILL.md';
            if (is_file($skillFile)) {
                $files[$entry] = $skillFile;
            }
        }

        ksort($files);

        return $files;
    }

    /**
     * @return list<string> visible directories under the skills root that hold no SKILL.md
     */
    private function findDirectoriesWithoutSkillFile(string $skillsRoot): array
    {
        $directories = [];
        foreach (is_dir($skillsRoot) ? (scandir($skillsRoot) ?: []) : [] as $entry) {
            if (!str_starts_with($entry, '.') && is_dir($skillsRoot . '/' . $entry) && !is_file($skillsRoot . '/' . $entry . '/SKILL.md')) {
                $directories[] = $entry;
            }
        }

        return $directories;
    }

    /**
     * @return list<string>
     */
    private function findSubagentFiles(string $subagentsRoot): array
    {
        if (!is_dir($subagentsRoot)) {
            return [];
        }

        $files = [];
        foreach (scandir($subagentsRoot) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || !str_ends_with($entry, '.md')) {
                continue;
            }

            $path = $subagentsRoot . '/' . $entry;
            if (is_file($path)) {
                $files[] = $path;
            }
        }

        sort($files);

        return $files;
    }
}
