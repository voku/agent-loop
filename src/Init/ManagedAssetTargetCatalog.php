<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use InvalidArgumentException;
use voku\AgentLoop\PathResolver;

/**
 * The single owner-side answer to "where does agent-loop project host assets,
 * and what should be there right now".
 *
 * This resolution used to exist three times — in `setup status`, in the setup
 * projection, and implicitly in the sync commands — which is how a host root
 * can drift in one place and stay right in another. Every consumer now asks
 * here, so a new host or a moved directory is one edit.
 *
 * Resolution is mutation-free and honours the documented host environment
 * overrides.
 */
final readonly class ManagedAssetTargetCatalog
{
    public function __construct(private string $rootPath)
    {
    }

    /** @return list<ManagedAssetTarget> */
    public function targets(AgentAssetSourcePaths $paths): array
    {
        return $this->buildTargets($paths, false);
    }

    /**
     * The targets for a read-only report (`setup status`, `setup doctor`).
     *
     * As {@see targets()}, except that subagent sources that cannot be resolved, for example because two sources own
     * the same entry name, become the failure of every subagent target's expectation instead of an exception, so the
     * report can name the error on those targets and still report the others. Everything that plans or applies a
     * change keeps asking {@see targets()} and so keeps failing closed.
     *
     * @return list<ManagedAssetTarget>
     */
    public function reportTargets(AgentAssetSourcePaths $paths): array
    {
        return $this->buildTargets($paths, true);
    }

    /** @return list<ManagedAssetTarget> */
    private function buildTargets(AgentAssetSourcePaths $paths, bool $reportSubagentSourceError): array
    {
        $skillEntries = $this->skillEntries($paths);

        $targets = [];
        foreach (InitAgent::canonicalNames() as $agent) {
            $targets[] = new ManagedAssetTarget(
                $agent . ' skills',
                $agent,
                ManagedAssetKind::SKILLS,
                $this->skillsTargetRoot($agent),
                ManagedAssetEntryExpectation::known($skillEntries),
            );
        }
        foreach (InitAgent::canonicalNames() as $agent) {
            $targets[] = new ManagedAssetTarget(
                $agent . ' subagents',
                $agent,
                ManagedAssetKind::SUBAGENTS,
                $this->subagentsTargetRoot($agent),
                $this->subagentExpectation($paths, $this->subagentSuffix($agent), $reportSubagentSourceError),
            );
        }

        $targets[] = new ManagedAssetTarget(
            'codex hooks',
            'codex',
            ManagedAssetKind::HOOKS,
            $this->codexHooksTargetRoot(),
            $this->codexHookEntries($paths),
        );
        $targets[] = new ManagedAssetTarget(
            'claude hooks',
            'claude',
            ManagedAssetKind::HOOKS,
            $this->claudeHooksTargetRoot(),
            $this->claudeHookEntries($paths),
        );

        return $targets;
    }

    /** @return list<ManagedAssetTarget> */
    public function targetsForHost(AgentAssetSourcePaths $paths, string $host): array
    {
        return array_values(array_filter(
            $this->targets($paths),
            static fn (ManagedAssetTarget $target): bool => $target->host === $host,
        ));
    }

    /** Suffix the given host expects for a projected subagent file. */
    public function subagentSuffix(string $host): string
    {
        return match ($host) {
            'codex' => '.toml',
            'copilot' => '.agent.md',
            'claude', 'opencode', 'gemini', 'antigravity', 'cursor' => '.md',
            default => throw new InvalidArgumentException('Unsupported self-discovery host: ' . $host),
        };
    }

    public function skillsTargetRoot(string $host): string
    {
        return match ($host) {
            'codex' => PathResolver::fromEnvironment($this->rootPath, 'CODEX_SKILLS_DIR')
                ?? (($home = PathResolver::fromEnvironment($this->rootPath, 'CODEX_HOME')) !== null ? $home . '/skills' : $this->rootPath . '/.codex/skills'),
            'claude' => PathResolver::fromEnvironment($this->rootPath, 'CLAUDE_SKILLS_DIR') ?? $this->rootPath . '/.claude/skills',
            'opencode' => PathResolver::fromEnvironment($this->rootPath, 'OPENCODE_SKILLS_DIR') ?? $this->rootPath . '/.opencode/skills',
            'copilot' => PathResolver::fromEnvironment($this->rootPath, 'COPILOT_SKILLS_DIR') ?? $this->rootPath . '/.github/skills',
            'gemini' => PathResolver::fromEnvironment($this->rootPath, 'GEMINI_SKILLS_DIR') ?? $this->rootPath . '/.gemini/skills',
            'antigravity' => PathResolver::fromEnvironment($this->rootPath, 'ANTIGRAVITY_SKILLS_DIR') ?? $this->rootPath . '/.agents/skills',
            'cursor' => PathResolver::fromEnvironment($this->rootPath, 'CURSOR_SKILLS_DIR') ?? $this->rootPath . '/.cursor/skills',
            default => throw new InvalidArgumentException('Unsupported skill status target: ' . $host),
        };
    }

    public function subagentsTargetRoot(string $host): string
    {
        return match ($host) {
            'codex' => PathResolver::fromEnvironment($this->rootPath, 'CODEX_AGENTS_DIR')
                ?? (($home = PathResolver::fromEnvironment($this->rootPath, 'CODEX_HOME')) !== null ? $home . '/agents' : $this->rootPath . '/.codex/agents'),
            'claude' => PathResolver::fromEnvironment($this->rootPath, 'CLAUDE_AGENTS_DIR') ?? $this->rootPath . '/.claude/agents',
            'opencode' => PathResolver::fromEnvironment($this->rootPath, 'OPENCODE_AGENTS_DIR') ?? $this->rootPath . '/.opencode/agents',
            'copilot' => PathResolver::fromEnvironment($this->rootPath, 'COPILOT_AGENTS_DIR') ?? $this->rootPath . '/.github/agents',
            'gemini' => PathResolver::fromEnvironment($this->rootPath, 'GEMINI_AGENTS_DIR') ?? $this->rootPath . '/.gemini/agents',
            'antigravity' => PathResolver::fromEnvironment($this->rootPath, 'ANTIGRAVITY_AGENTS_DIR') ?? $this->rootPath . '/.agents/agents',
            'cursor' => PathResolver::fromEnvironment($this->rootPath, 'CURSOR_AGENTS_DIR') ?? $this->rootPath . '/.cursor/agents',
            default => throw new InvalidArgumentException('Unsupported subagent status target: ' . $host),
        };
    }

    public function codexHooksTargetRoot(): string
    {
        return PathResolver::fromEnvironment($this->rootPath, 'CODEX_HOME') ?? $this->rootPath . '/.codex';
    }

    public function claudeHooksTargetRoot(): string
    {
        return $this->rootPath . '/.claude';
    }

    /**
     * Skill entries present in the configured source tree.
     *
     * Deliberately separate from {@see skillEntries()}: this counts what the
     * repository actually ships, while the projection expectation also
     * includes the sibling-owner skills in the resolved first-party set.
     *
     * @return list<string>
     */
    public function skillSourceEntries(AgentAssetSourcePaths $paths): array
    {
        $entries = [];
        $skillsRoot = $paths->absoluteSkillsRoot();
        if (is_dir($skillsRoot)) {
            foreach (scandir($skillsRoot) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                if (is_file($skillsRoot . '/' . $entry . '/SKILL.md')) {
                    if (FirstPartyPackageCatalog::isSkillAllowedForProject($entry, $skillsRoot . '/' . $entry, $this->rootPath)) {
                        $entries[] = $entry;
                    }
                }
            }
        }
        sort($entries, SORT_STRING);

        return $entries;
    }

    /** @return list<string> */
    public function skillEntries(AgentAssetSourcePaths $paths): array
    {
        return array_keys((new ManagedSkillSourceResolver($this->rootPath))->resolve($paths));
    }

    /** @return list<string> */
    public function hookScriptFiles(string $hooksRoot): array
    {
        $hookScriptsDir = rtrim($hooksRoot, '/') . '/hooks';
        if (!is_dir($hookScriptsDir)) {
            return [];
        }

        $files = [];
        foreach (scandir($hookScriptsDir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (is_file($hookScriptsDir . '/' . $entry) && str_ends_with($entry, '.php')) {
                $files[] = $entry;
            }
        }
        sort($files, SORT_STRING);

        return $files;
    }

    /** @return list<string> */
    public function subagentEntries(AgentAssetSourcePaths $paths, string $targetSuffix): array
    {
        $sources = (new ManagedSubagentSourceResolver($this->rootPath))->resolve($paths);
        $entries = [];
        foreach (array_keys($sources) as $name) {
            $entries[] = $name . $targetSuffix;
        }

        sort($entries, SORT_STRING);

        return $entries;
    }

    private function subagentExpectation(AgentAssetSourcePaths $paths, string $targetSuffix, bool $reportSourceError): ManagedAssetEntryExpectation
    {
        try {
            return ManagedAssetEntryExpectation::known($this->subagentEntries($paths, $targetSuffix));
        } catch (InvalidArgumentException $exception) {
            if (!$reportSourceError) {
                throw $exception;
            }

            return ManagedAssetEntryExpectation::unknown(
                $exception->getMessage() !== '' ? $exception->getMessage() : 'Subagent sources could not be resolved.',
            );
        }
    }

    /**
     * Codex hook entries the bundled definition projects.
     *
     * An unreadable definition is reported with its reason rather than as an
     * empty expectation, because "no hooks are expected here" would license a
     * removal that "we cannot read the hook definition" must not.
     */
    public function codexHookEntries(AgentAssetSourcePaths $paths): ManagedAssetEntryExpectation
    {
        $hooksRoot = $paths->absoluteHooksRoot();
        if (!is_file($hooksRoot . '/hooks.json')) {
            return ManagedAssetEntryExpectation::known([]);
        }

        $errors = CodexHooksDefinition::validationErrors($hooksRoot);
        if ($errors !== []) {
            return ManagedAssetEntryExpectation::unknown(
                'Bundled Codex hook definition is invalid: ' . implode('; ', $errors),
            );
        }

        try {
            $definition = CodexHooksDefinition::fromRoot($hooksRoot);
        } catch (InvalidArgumentException $exception) {
            return ManagedAssetEntryExpectation::unknown(
                'Bundled Codex hook definition could not be read: ' . $exception->getMessage(),
            );
        }

        $entries = ['hooks.json'];
        foreach ($definition->scriptNames() as $scriptName) {
            $entries[] = 'hooks/' . $scriptName;
        }
        sort($entries, SORT_STRING);

        return ManagedAssetEntryExpectation::known($entries);
    }

    public function claudeHookEntries(AgentAssetSourcePaths $paths): ManagedAssetEntryExpectation
    {
        $hooksRoot = $paths->absoluteClaudeHooksRoot();
        if (!is_file($hooksRoot . '/hooks.json')) {
            return ManagedAssetEntryExpectation::known([]);
        }

        $errors = ClaudeHooksDefinition::validationErrors($hooksRoot);
        if ($errors !== []) {
            return ManagedAssetEntryExpectation::unknown(
                'Bundled Claude hook definition is invalid: ' . implode('; ', $errors),
            );
        }

        try {
            $definition = ClaudeHooksDefinition::fromRoot($hooksRoot);
        } catch (InvalidArgumentException $exception) {
            return ManagedAssetEntryExpectation::unknown(
                'Bundled Claude hook definition could not be read: ' . $exception->getMessage(),
            );
        }

        $entries = [ClaudeHookRegistrationProjector::RECEIPT_ENTRY];
        foreach ($definition->scriptNames() as $scriptName) {
            $entries[] = 'hooks/' . $scriptName;
        }
        sort($entries, SORT_STRING);

        return ManagedAssetEntryExpectation::known($entries);
    }

    /** @return list<string> */
    public function subagentSourceFiles(AgentAssetSourcePaths $paths): array
    {
        $root = $paths->absoluteSubagentsRoot();
        if (!is_dir($root)) {
            return [];
        }

        $files = [];
        foreach (scandir($root) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || !str_ends_with($entry, '.md')) {
                continue;
            }
            if (is_file($root . '/' . $entry)) {
                $files[] = $entry;
            }
        }
        sort($files, SORT_STRING);

        return $files;
    }
}
