<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use InvalidArgumentException;
use RuntimeException;
use voku\AgentLoop\Cli\OptionTokens;
use voku\AgentLoop\PackageResources;
use voku\AgentLoop\PathResolver;
use voku\AgentLoop\ProjectLayout;

final readonly class InitInstallAssetsCommand
{
    public function __construct(private string $rootPath)
    {
    }

    /** @param list<string> $tokens */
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
        $configPath = $requestedConfig ?? (is_file($canonicalConfig) ? $layout->display($canonicalConfig) : null);
        $config = (new InitConfigLoader($this->rootPath))->load($configPath);
        foreach ([...$config['warnings'], ...$config['agent_skills_ignored'], ...$config['agent_skills_missing']] as $warning) {
            echo $warning . "\n";
        }

        try {
            $agent = InitAgent::parse(
                OptionTokens::value($tokens, 'agent'),
                InitAgent::canonicalNames(),
                true,
                $config['agents'],
            );
        } catch (InvalidArgumentException $exception) {
            fwrite(\STDERR, $exception->getMessage() . "\n");

            return 1;
        }

        foreach ($agent->messages() as $message) {
            echo $message . "\n";
        }

        $withHooks = OptionTokens::hasFlag($tokens, 'with-hooks');
        if ($withHooks && !self::phpOnPath()) {
            echo '[FAIL] install assets: the host hooks are PHP programs, and there is no php on PATH. Install PHP, or leave out --with-hooks.' . "\n";

            return 1;
        }
        if ($withHooks && !$agent->isAll() && !in_array($agent->canonicalName(), ['codex', 'claude'], true)) {
            echo '[FAIL] install assets: --with-hooks is only supported for codex, claude, or all.' . "\n";

            return 1;
        }

        $packageRoot = dirname(__DIR__, 2);
        $includePackageSkills = !OptionTokens::hasFlag($tokens, 'no-package-skills')
            && $config['package_skills'] !== false;
        $includePackageSubagents = !OptionTokens::hasFlag($tokens, 'no-package-subagents')
            && $config['package_subagents'] !== false;

        $skillRoots = [];
        if ($includePackageSkills) {
            try {
                $skillRoots = $this->firstPartySkillRoots($packageRoot, $this->rootPath);
            } catch (InvalidArgumentException $exception) {
                fwrite(\STDERR, $exception->getMessage() . "\n");

                return 1;
            }
        }

        // The resolved config, narrowed only by explicit --no-package-* flags,
        // yields the same desired set status, doctor and host-status compute;
        // install-assets materializes all of it plus explicit extra roots.
        $paths = AgentAssetSourcePaths::fromConfig($this->rootPath, $config)
            ->withPackageSkills($includePackageSkills)
            ->withPackageSubagents($includePackageSubagents);
        $configuredSkillsRoot = $paths->absoluteSkillsRoot();
        if (is_dir($configuredSkillsRoot) && !in_array($configuredSkillsRoot, $skillRoots, true)) {
            $skillRoots[] = $configuredSkillsRoot;
        }
        $configuredExtraSkillRoots = $paths->absoluteExtraSkillRoots();
        array_push($skillRoots, ...$configuredExtraSkillRoots);

        $extraSkillRoots = OptionTokens::values($tokens, 'extra-skills-root');
        $absoluteExtraSkillRoots = [];
        foreach ($extraSkillRoots as $extraSkillRoot) {
            $absoluteExtraSkillRoots[] = PathResolver::join($this->rootPath, $extraSkillRoot);
        }
        array_push($skillRoots, ...$absoluteExtraSkillRoots);
        $skillRoots = array_values(array_unique($skillRoots));

        $subagentRoots = [];
        if ($includePackageSubagents) {
            $subagentsRoot = PackageResources::subagentsRoot();
            if (is_dir($subagentsRoot)) {
                $subagentRoots[] = $subagentsRoot;
            }
        }
        $configuredSubagentsRoot = $paths->absoluteSubagentsRoot();
        if (is_dir($configuredSubagentsRoot) && !in_array($configuredSubagentsRoot, $subagentRoots, true)) {
            $subagentRoots[] = $configuredSubagentsRoot;
        }
        $extraSubagentRoots = OptionTokens::values($tokens, 'extra-subagents-root');
        $absoluteExtraSubagentRoots = [];
        foreach ($extraSubagentRoots as $extraSubagentRoot) {
            $absoluteExtraSubagentRoots[] = PathResolver::join($this->rootPath, $extraSubagentRoot);
        }
        array_push($subagentRoots, ...$absoluteExtraSubagentRoots);

        $installsSubagents = $agent->isAll()
            || in_array($agent->canonicalName(), InitAgent::canonicalNames(), true);
        $hookAgents = !$withHooks
            ? []
            : ($agent->isAll() ? ['codex', 'claude'] : [$agent->canonicalName()]);

        foreach ($skillRoots as $skillRoot) {
            if (!is_dir($skillRoot)) {
                fwrite(\STDERR, 'Skills root is missing: ' . $skillRoot . "\n");

                return 1;
            }
            if (!is_readable($skillRoot)) {
                fwrite(\STDERR, 'Skills root is unreadable: ' . $skillRoot . "\n");

                return 1;
            }
        }
        if ($installsSubagents && $includePackageSubagents && $subagentRoots === []) {
            fwrite(\STDERR, "No subagents roots configured or found.\n");

            return 1;
        }
        foreach ($hookAgents as $hookAgent) {
            $hooksRoot = PackageResources::hooksRoot($hookAgent);
            if (!is_file($hooksRoot . '/hooks.json')) {
                fwrite(\STDERR, 'Bundled ' . $hookAgent . ' hooks are missing: ' . $hooksRoot . '/hooks.json' . "\n");

                return 1;
            }
        }

        try {
            $skillSources = (new ManagedSkillSourceResolver($this->rootPath))->resolve($paths, null, $absoluteExtraSkillRoots);
            $subagentSources = $installsSubagents
                ? (new ManagedSubagentSourceResolver($this->rootPath))->resolve($paths, null, $absoluteExtraSubagentRoots)
                : [];
        } catch (InvalidArgumentException $exception) {
            echo '[FAIL] install assets: ' . $exception->getMessage() . "\n";

            return 1;
        }

        $dryRun = in_array('--dry-run', $tokens, true);
        $forwarded = $this->forwardedTokens($tokens);
        $force = OptionTokens::hasFlag($tokens, 'force');
        $adoptExisting = OptionTokens::hasFlag($tokens, 'adopt-existing');
        $agents = $agent->isAll() ? InitAgent::canonicalNames() : [$agent->canonicalName()];

        $skillsExit = (new InitSyncSkillsCommand($this->rootPath))->syncResolved(
            $agents,
            $skillSources,
            // A project may switch the package set off and own none itself; the step then only warns and prunes.
            $skillRoots === [] ? [$configuredSkillsRoot] : $skillRoots,
            $dryRun,
            $force,
            $adoptExisting,
        );
        if ($skillsExit !== 0) {
            return $skillsExit;
        }

        if ($installsSubagents) {
            $subagentsExit = (new InitSyncSubagentsCommand($this->rootPath))->syncResolved(
                $agents,
                $subagentSources,
                $subagentRoots === [] ? [$configuredSubagentsRoot] : $subagentRoots,
                $dryRun,
                $force,
                $adoptExisting,
            );
            if ($subagentsExit !== 0) {
                return $subagentsExit;
            }
        }

        foreach ($hookAgents as $hookAgent) {
            $hooksRoot = PackageResources::hooksRoot($hookAgent);
            $hooksExit = (new InitSyncHooksCommand($this->rootPath))->run(array_merge(
                ['--agent=' . $hookAgent, '--hooks-root=' . $hooksRoot],
                $forwarded,
            ));
            if ($hooksExit !== 0) {
                return $hooksExit;
            }
        }

        $instructionsExit = (new InitSyncInstructionsCommand($this->rootPath))->sync($agent, $dryRun);
        if ($instructionsExit !== 0) {
            return $instructionsExit;
        }

        $gitHooksExit = $this->activateLocalGitIntegration($tokens, $forwarded);
        if ($gitHooksExit !== 0) {
            return $gitHooksExit;
        }

        echo $withHooks
            ? '[IMPORTANT] install assets: executable host hooks were explicitly requested with --with-hooks.' . "\n"
            : '[INFO] install assets: executable host hooks were not registered; ' . (self::phpOnPath() ? 'rerun with --with-hooks to opt in.' : 'they need php on PATH.') . "\n";

        if (in_array('codex', $agents, true) && !$this->codexConfigNamesSkillDescriptions()) {
            echo '[INFO] install assets: Codex 0.176.0 and later show the model skill names without their descriptions. '
                . 'To show the descriptions, set `omit_skill_descriptions = false` under `[features]` in .codex/config.toml '
                . '(Codex reads it in trusted projects only); `true` keeps the Codex default. Either value ends this note.' . "\n";
        }

        $extraSources = [];
        if (is_dir($configuredSkillsRoot) && !in_array($configuredSkillsRoot, $this->firstPartySkillRoots($packageRoot, $this->rootPath), true)) {
            $extraSources[] = 'configured repository guidance';
        }
        if ($configuredExtraSkillRoots !== []) {
            $extraSources[] = count($configuredExtraSkillRoots) . ' configured local skill source(s)';
        }
        if ($extraSkillRoots !== []) {
            $extraSources[] = count($extraSkillRoots) . ' explicit local skill source(s)';
        }
        $sourceDescription = $extraSources === []
            ? 'first-party package guidance'
            : 'first-party package guidance plus ' . implode(' and ', $extraSources);

        echo $dryRun
            ? '[DRY-RUN] install assets: ' . $sourceDescription . ' validated; no files written.' . "\n"
            : '[OK] install assets: installed ' . $sourceDescription . ' without downloading remote code.' . "\n";

        return 0;
    }

    /**
     * Whether the project already decided how Codex lists skills. The file stays the project's own: only the key's
     * presence is read, and nothing is written.
     */
    private function codexConfigNamesSkillDescriptions(): bool
    {
        $path = rtrim($this->rootPath, '/') . '/.codex/config.toml';
        if (!is_file($path) || !is_readable($path)) {
            return false;
        }

        return str_contains((string) file_get_contents($path), 'omit_skill_descriptions');
    }

    /**
     * Activates the local Git integration this repository declared.
     *
     * Hook and commit-template activation used to be a separate, optional step
     * that only `setup doctor` mentioned, so repositories that tracked a hook
     * policy routinely committed with the policy inert. It runs here only when
     * `.agent-loop/githooks.json` exists - that file is how a repository opts in.
     * `--skip-git-config` leaves Git configuration alone and writes inert hook
     * files only while Git does not already run hooks from that directory.
     *
     * @param list<string> $tokens
     * @param list<string> $forwarded
     */
    private function activateLocalGitIntegration(array $tokens, array $forwarded): int
    {
        $activation = new RepositoryActivation($this->rootPath);
        if (!$activation->declaresGitHookPolicy()) {
            return 0;
        }

        if ($activation->hooksPathRunsOtherHooks($activation->gitHooksDirectory())) {
            // Assets are installed; switching Git to other hooks is the owner's decision.
            echo '[WARN] install assets: left Git hooks untouched: ' . $activation->otherHooksDecision() . '.' . "\n";

            return 0;
        }

        $arguments = $activation->syncGitHooksTokens();
        if (OptionTokens::hasFlag($tokens, 'skip-git-config')) {
            if ($activation->hooksPathPointsTo($activation->gitHooksDirectory())) {
                // The hook files are live: rewriting them changes what Git runs, which
                // is the Git integration step --skip-git-config defers.
                echo '[INFO] install assets: left the active Git hooks in ' . $activation->gitHooksDirectory()
                    . ' untouched (--skip-git-config; core.hooksPath points there). Updating them is the separate Git step: '
                    . $activation->syncGitHooksCommand() . "\n";

                return 0;
            }
            $arguments[] = '--skip-git-config';
        }

        return (new InitSyncGitHooksCommand($this->rootPath))->run(
            array_values(array_unique(array_merge($arguments, $forwarded))),
        );
    }

    /** @return list<string> */
    private function firstPartySkillRoots(string $packageRoot, string $projectRoot): array
    {
        try {
            return FirstPartySkillRoots::resolve($packageRoot, $projectRoot);
        } catch (RuntimeException $exception) {
            throw new InvalidArgumentException($exception->getMessage(), 0, $exception);
        }
    }

    /**
     * @param list<string> $tokens
     * @return list<string>
     */
    private function forwardedTokens(array $tokens): array
    {
        $forwarded = [];
        foreach (['dry-run', 'force', 'adopt-existing'] as $flag) {
            if (in_array('--' . $flag, $tokens, true)) {
                $forwarded[] = '--' . $flag;
            }
        }

        return $forwarded;
    }

    /** @param list<string> $tokens */
    private function validateTokens(array $tokens): ?string
    {
        $valueOptions = ['agent', 'config', 'extra-skills-root', 'extra-subagents-root'];
        $flagOptions = ['dry-run', 'force', 'adopt-existing', 'skip-git-config', 'with-hooks', 'no-package-skills', 'no-package-subagents'];
        $count = count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            if (!str_starts_with($token, '--')) {
                return 'Unknown setup install-assets argument: ' . $token;
            }

            $normalized = strtok(substr($token, 2), '=');
            if (!is_string($normalized) || !in_array($normalized, array_merge($valueOptions, $flagOptions), true)) {
                return 'Unknown setup install-assets option: --' . (is_string($normalized) ? $normalized : '');
            }

            if (in_array($normalized, $valueOptions, true) && !str_contains($token, '=')) {
                $candidate = $tokens[$i + 1] ?? null;
                if (!is_string($candidate) || str_starts_with($candidate, '--')) {
                    return 'Missing value for setup install-assets option: --' . $normalized;
                }

                ++$i;
            }
        }

        return null;
    }

    private static function phpOnPath(): bool
    {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            if ($directory !== '' && is_executable($directory . '/php')) {
                return true;
            }
        }

        return false;
    }
}
