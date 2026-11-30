<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Init\InitSyncHooksCommand;
use voku\AgentLoop\Init\InitInstallAssetsCommand;
use voku\AgentLoop\Init\InitSyncSkillsCommand;
use voku\AgentLoop\Init\InitSyncSubagentsCommand;

/**
 * @internal
 */
final class InitSyncCommandTest extends TestCase
{
    private string $root;

    /**
     * @var array<string, string|false>
     */
    private array $envBackup = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-init-sync-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);
        $this->backupEnv(['CODEX_HOME', 'CODEX_SKILLS_DIR', 'CODEX_AGENTS_DIR', 'COPILOT_SKILLS_DIR', 'CLAUDE_SKILLS_DIR', 'GEMINI_SKILLS_DIR', 'ANTIGRAVITY_SKILLS_DIR', 'CURSOR_SKILLS_DIR', 'CLAUDE_AGENTS_DIR', 'COPILOT_AGENTS_DIR', 'GEMINI_AGENTS_DIR', 'ANTIGRAVITY_AGENTS_DIR', 'CURSOR_AGENTS_DIR']);
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $name => $value) {
            if ($value === false) {
                putenv($name);

                continue;
            }

            putenv($name . '=' . $value);
        }

        $this->removeDirectory($this->root);
    }

    public function testSyncSubagentsInstallsClaudeRolesForAllClients(): void
    {
        mkdir($this->root . '/resources/subagents', 0o775, true);
        file_put_contents(
            $this->root . '/resources/subagents/demo-role.md',
            "---\nname: demo-role\ndescription: Demo role.\n---\n\nLocate and stop.\n",
        );

        $result = $this->runSyncSubagents(['--agent=all']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertFileExists($this->root . '/.claude/agents/demo-role.md');
        self::assertFileExists($this->root . '/.github/agents/demo-role.agent.md');
        self::assertFileExists($this->root . '/.gemini/agents/demo-role.md');
        self::assertFileExists($this->root . '/.agents/agents/demo-role.md');
        self::assertFileExists($this->root . '/.cursor/agents/demo-role.md');

        $manifest = json_decode((string) file_get_contents($this->root . '/.claude/agents/.agent-loop-manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(3, $manifest['version']);
        self::assertSame('claude', $manifest['agent']);
        self::assertContains('demo-role.md', array_column($manifest['entries'], 'target'));
        self::assertSame(['subagent-projection'], $manifest['required_capabilities']);
    }

    public function testSyncSkillsCopiesCanonicalDirectoriesIntoCodexTarget(): void
    {
        mkdir($this->root . '/resources/skills/demo-skill', 0o775, true);
        file_put_contents($this->root . '/resources/skills/demo-skill/SKILL.md', "# Demo\n");
        file_put_contents($this->root . '/resources/skills/demo-skill/notes.txt', "demo\n");

        $result = $this->runSyncSkills(['--agent=codex']);

        self::assertSame(0, $result['exit']);
        self::assertFileExists($this->root . '/.codex/skills/demo-skill/SKILL.md');
        self::assertFileExists($this->root . '/.codex/skills/.agent-loop-manifest.json');

        $manifest = json_decode((string) file_get_contents($this->root . '/.codex/skills/.agent-loop-manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(3, $manifest['version']);
        self::assertSame(['skill-projection'], $manifest['required_capabilities']);
        self::assertCount(1, $manifest['entries']);
        self::assertSame('demo-skill', $manifest['entries'][0]['target']);
        self::assertSame('project:skill:demo-skill', $manifest['entries'][0]['source_id']);
        self::assertSame('project', $manifest['entries'][0]['semantic_owner']);
        self::assertFalse($manifest['entries'][0]['adopted']);
        self::assertStringStartsWith('sha256:', $manifest['entries'][0]['source_sha256']);
        self::assertStringStartsWith('sha256:', $manifest['entries'][0]['representation_sha256']);
    }

    public function testSyncSkillsDryRunWritesNoFiles(): void
    {
        mkdir($this->root . '/resources/skills/demo-skill', 0o775, true);
        file_put_contents($this->root . '/resources/skills/demo-skill/SKILL.md', "# Demo\n");

        $result = $this->runSyncSkills(['--agent=codex', '--dry-run']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('[DRY-RUN] sync skills: install demo-skill', $result['output']);
        self::assertDirectoryDoesNotExist($this->root . '/.codex/skills');
    }

    /** @param list<string> $tokens */
    #[DataProvider('emptySkillSourceModes')]
    public function testSyncSkillsPrunesLastManagedSkillAndPreservesManualSkill(array $tokens): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', '{"version":1,"package_skills":false}');
        mkdir($this->root . '/resources/skills/demo-skill', 0o775, true);
        file_put_contents($this->root . '/resources/skills/demo-skill/SKILL.md', "# Demo\n");
        $installed = $this->runSyncSkills($tokens);
        self::assertSame(0, $installed['exit'], $installed['output']);

        $targetRoot = $this->root . '/.codex/skills';
        mkdir($targetRoot . '/manual-skill', 0o775, true);
        file_put_contents($targetRoot . '/manual-skill/SKILL.md', "# Manual\n");
        $manifestPath = $targetRoot . '/.agent-loop-manifest.json';
        $manifestBefore = file_get_contents($manifestPath);
        $this->removeDirectory($this->root . '/resources/skills/demo-skill');

        $dryRun = $this->runSyncSkills([...$tokens, '--dry-run']);
        self::assertSame(0, $dryRun['exit'], $dryRun['output']);
        self::assertStringContainsString('remove stale ' . $targetRoot . '/demo-skill', $dryRun['output']);
        self::assertSame($manifestBefore, file_get_contents($manifestPath));
        self::assertSame("# Demo\n", file_get_contents($targetRoot . '/demo-skill/SKILL.md'));
        self::assertSame("# Manual\n", file_get_contents($targetRoot . '/manual-skill/SKILL.md'));

        $synced = $this->runSyncSkills($tokens);
        self::assertSame(0, $synced['exit'], $synced['output']);
        self::assertDirectoryDoesNotExist($targetRoot . '/demo-skill');
        self::assertSame("# Manual\n", file_get_contents($targetRoot . '/manual-skill/SKILL.md'));
        $manifestAfter = file_get_contents($manifestPath);
        $manifest = json_decode((string) $manifestAfter, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([], $manifest['entries']);

        $repeated = $this->runSyncSkills($tokens);
        self::assertSame(0, $repeated['exit'], $repeated['output']);
        self::assertSame($manifestAfter, file_get_contents($manifestPath));
        self::assertSame("# Manual\n", file_get_contents($targetRoot . '/manual-skill/SKILL.md'));
    }

    /** @return iterable<string, array{list<string>}> */
    public static function emptySkillSourceModes(): iterable
    {
        yield 'configured project root' => [['--agent=codex']];
        yield 'explicit root' => [['--agent=codex', '--skills-root=resources/skills']];
    }

    public function testEmptyProjectSkillSyncPrunesStaleProjectSkillAndRetainsPackageProvenance(): void
    {
        mkdir($this->root . '/resources/skills/demo-skill', 0o775, true);
        file_put_contents($this->root . '/resources/skills/demo-skill/SKILL.md', "# Demo\n");
        ob_start();
        $exit = (new InitInstallAssetsCommand($this->root))->run(['--agent=codex', '--skip-git-config']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);
        $targetRoot = $this->root . '/.codex/skills';
        $manifestPath = $targetRoot . '/.agent-loop-manifest.json';
        $manifestBefore = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        $expectedEntries = array_values(array_filter(
            $manifestBefore['entries'],
            static fn (array $entry): bool => $entry['target'] !== 'demo-skill',
        ));
        self::assertNotEmpty($expectedEntries);
        $packageSkillBefore = file_get_contents($targetRoot . '/agent-loop-workflow/SKILL.md');
        $this->removeDirectory($this->root . '/resources/skills/demo-skill');

        $synced = $this->runSyncSkills(['--agent=codex']);
        self::assertSame(0, $synced['exit'], $synced['output']);
        self::assertDirectoryDoesNotExist($targetRoot . '/demo-skill');
        $manifestAfter = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($expectedEntries, $manifestAfter['entries']);
        self::assertSame($packageSkillBefore, file_get_contents($targetRoot . '/agent-loop-workflow/SKILL.md'));
    }

    public function testSyncSkillsRefusesToOverwriteUnmanagedTargetsWithoutForce(): void
    {
        mkdir($this->root . '/resources/skills/demo-skill', 0o775, true);
        mkdir($this->root . '/.codex/skills/demo-skill', 0o775, true);
        file_put_contents($this->root . '/resources/skills/demo-skill/SKILL.md', "# Demo\n");
        file_put_contents($this->root . '/.codex/skills/demo-skill/SKILL.md', "# Existing\n");

        $result = $this->runSyncSkills(['--agent=codex']);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('unmanaged target already exists', $result['output']);
    }

    public function testSyncSkillsUsesGeminiTargetWithoutAliasWarning(): void
    {
        mkdir($this->root . '/resources/skills/demo-skill', 0o775, true);
        file_put_contents($this->root . '/resources/skills/demo-skill/SKILL.md', "# Demo\n");

        $result = $this->runSyncSkills(['--agent=gemini-cli']);

        self::assertSame(0, $result['exit']);
        self::assertStringNotContainsString('legacy', strtolower($result['output']));
        self::assertFileExists($this->root . '/.gemini/skills/demo-skill/SKILL.md');
        self::assertFileDoesNotExist($this->root . '/.agents/skills/demo-skill/SKILL.md');
    }

    public function testSyncSkillsUsesCursorNativeTarget(): void
    {
        mkdir($this->root . '/resources/skills/demo-skill', 0o775, true);
        file_put_contents($this->root . '/resources/skills/demo-skill/SKILL.md', "# Demo\n");

        $result = $this->runSyncSkills(['--agent=cursor']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertFileExists($this->root . '/.cursor/skills/demo-skill/SKILL.md');
        self::assertFileExists($this->root . '/.cursor/skills/.agent-loop-manifest.json');
    }

    public function testSyncSubagentsRendersCodexTargets(): void
    {
        mkdir($this->root . '/resources/subagents', 0o775, true);
        file_put_contents($this->root . '/resources/subagents/reviewer.md', "---\nname: reviewer\ndescription: Review things\n---\n\n# Reviewer\nCheck \"quoted\" values.\n");

        $result = $this->runSyncSubagents(['--agent=codex']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertFileExists($this->root . '/.codex/agents/reviewer.toml');
        $content = file_get_contents($this->root . '/.codex/agents/reviewer.toml') ?: '';
        self::assertStringContainsString('name = "reviewer"', $content);
        self::assertStringContainsString('description = "Review things"', $content);
        self::assertStringContainsString('developer_instructions = "# Reviewer\\nCheck', $content);

        $prefix = 'developer_instructions = ';
        $line = array_values(array_filter(
            explode("\n", $content),
            static fn (string $value): bool => str_starts_with($value, $prefix),
        ))[0] ?? '';
        $instructions = json_decode(substr($line, strlen($prefix)), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame("# Reviewer\nCheck \"quoted\" values.\n", $instructions);
        self::assertFileExists($this->root . '/.codex/agents/.agent-loop-manifest.json');
    }

    public function testSyncSubagentsRendersCopilotTargets(): void
    {
        mkdir($this->root . '/resources/subagents', 0o775, true);
        file_put_contents($this->root . '/resources/subagents/reviewer.md', "---\nname: reviewer\ndescription: Review things\n---\n\n# Reviewer\n");

        $result = $this->runSyncSubagents(['--agent=copilot']);

        self::assertSame(0, $result['exit']);
        self::assertFileExists($this->root . '/.github/agents/reviewer.agent.md');
        self::assertStringContainsString('name: "reviewer"', file_get_contents($this->root . '/.github/agents/reviewer.agent.md') ?: '');
    }

    public function testSyncSubagentsRendersCursorTargets(): void
    {
        mkdir($this->root . '/resources/subagents', 0o775, true);
        file_put_contents(
            $this->root . '/resources/subagents/reviewer.md',
            "---\nname: reviewer\ndescription: Review things\n---\n\n# Reviewer\n",
        );

        $result = $this->runSyncSubagents(['--agent=cursor']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertFileExists($this->root . '/.cursor/agents/reviewer.md');
        self::assertFileExists($this->root . '/.cursor/agents/.agent-loop-manifest.json');
        self::assertStringContainsString('name: "reviewer"', file_get_contents($this->root . '/.cursor/agents/reviewer.md') ?: '');
    }

    public function testSyncSubagentsRendersAntigravityTargets(): void
    {
        mkdir($this->root . '/resources/subagents', 0o775, true);
        file_put_contents($this->root . '/resources/subagents/reviewer.md', "---\nname: reviewer\ndescription: Review things\n---\n\n# Reviewer\n");

        $result = $this->runSyncSubagents(['--agent=antigravity']);

        self::assertSame(0, $result['exit']);
        self::assertFileExists($this->root . '/.agents/agents/reviewer.md');
        $content = file_get_contents($this->root . '/.agents/agents/reviewer.md') ?: '';
        self::assertStringContainsString('kind: "local"', $content);
        self::assertStringContainsString('max_turns: 12', $content);
    }

    public function testSyncSkillsUsesCatalogEnvironmentTarget(): void
    {
        $target = $this->root . '/custom-claude-skills';
        putenv('CLAUDE_SKILLS_DIR=' . $target);

        mkdir($this->root . '/resources/skills/demo-skill', 0o775, true);
        file_put_contents($this->root . '/resources/skills/demo-skill/SKILL.md', "# Demo\n");

        $result = $this->runSyncSkills(['--agent=claude']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertFileExists($target . '/demo-skill/SKILL.md');
        self::assertFileDoesNotExist($this->root . '/.claude/skills/demo-skill/SKILL.md');
    }

    public function testSyncSubagentsUsesCatalogEnvironmentTarget(): void
    {
        $target = $this->root . '/custom-claude-agents';
        putenv('CLAUDE_AGENTS_DIR=' . $target);

        mkdir($this->root . '/resources/subagents', 0o775, true);
        file_put_contents(
            $this->root . '/resources/subagents/reviewer.md',
            "---\nname: reviewer\ndescription: Review things\n---\n\n# Reviewer\n",
        );

        $result = $this->runSyncSubagents(['--agent=claude']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertFileExists($target . '/reviewer.md');
        self::assertFileDoesNotExist($this->root . '/.claude/agents/reviewer.md');
    }

    public function testSyncHooksCopiesManifestAndScripts(): void
    {
        mkdir($this->root . '/resources/hooks/codex/hooks', 0o775, true);
        file_put_contents($this->root . '/resources/hooks/codex/hooks.json', json_encode([
            'hooks' => [
                'SessionStart' => [[
                    'hooks' => [[
                        'type' => 'command',
                        'command' => 'php $(git rev-parse --show-toplevel)/.codex/hooks/session_context.php',
                    ]],
                ]],
                'SubagentStart' => [[
                    'hooks' => [[
                        'type' => 'command',
                        'command' => 'php $(git rev-parse --show-toplevel)/.codex/hooks/subagent_context.php',
                    ]],
                ]],
                'PreToolUse' => [[
                    'hooks' => [[
                        'type' => 'command',
                        'command' => 'php $(git rev-parse --show-toplevel)/.codex/hooks/pre_tool_use_policy.php',
                    ]],
                ]],
            ],
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES));
        file_put_contents($this->root . '/resources/hooks/codex/hooks/session_context.php', "<?php\nreturn;\n");
        file_put_contents($this->root . '/resources/hooks/codex/hooks/subagent_context.php', "<?php\nreturn;\n");
        file_put_contents($this->root . '/resources/hooks/codex/hooks/pre_tool_use_policy.php', "<?php\nreturn;\n");

        $result = $this->runSyncHooks(['--agent=codex']);

        self::assertSame(0, $result['exit']);
        self::assertFileExists($this->root . '/.codex/hooks.json');
        self::assertFileExists($this->root . '/.codex/hooks/session_context.php');
        self::assertFileExists($this->root . '/.codex/.agent-loop-manifest.json');

        $manifest = json_decode((string) file_get_contents($this->root . '/.codex/.agent-loop-manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(3, $manifest['version']);
        self::assertContains('session-bootstrap', $manifest['required_capabilities']);
        self::assertContains('subagent-bootstrap', $manifest['required_capabilities']);
        self::assertContains('pre-tool-guardrail', $manifest['required_capabilities']);
        self::assertContains('hooks.json', array_column($manifest['entries'], 'target'));
    }

    public function testSyncHooksDryRunWritesNoFiles(): void
    {
        mkdir($this->root . '/resources/hooks/codex/hooks', 0o775, true);
        file_put_contents($this->root . '/resources/hooks/codex/hooks.json', json_encode([
            'hooks' => [
                'SessionStart' => [[
                    'hooks' => [[
                        'type' => 'command',
                        'command' => 'php $(git rev-parse --show-toplevel)/.codex/hooks/session_context.php',
                    ]],
                ]],
                'SubagentStart' => [[
                    'hooks' => [[
                        'type' => 'command',
                        'command' => 'php $(git rev-parse --show-toplevel)/.codex/hooks/subagent_context.php',
                    ]],
                ]],
                'PreToolUse' => [[
                    'hooks' => [[
                        'type' => 'command',
                        'command' => 'php $(git rev-parse --show-toplevel)/.codex/hooks/pre_tool_use_policy.php',
                    ]],
                ]],
            ],
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES));
        file_put_contents($this->root . '/resources/hooks/codex/hooks/session_context.php', "<?php\nreturn;\n");
        file_put_contents($this->root . '/resources/hooks/codex/hooks/subagent_context.php', "<?php\nreturn;\n");
        file_put_contents($this->root . '/resources/hooks/codex/hooks/pre_tool_use_policy.php', "<?php\nreturn;\n");

        $result = $this->runSyncHooks(['--agent=codex', '--dry-run']);

        self::assertSame(0, $result['exit']);
        self::assertDirectoryDoesNotExist($this->root . '/.codex/hooks');
    }

    public function testSyncHooksPrintsConfiguredHookRootsOnOneLine(): void
    {
        file_put_contents($this->root . '/init.json', json_encode(['paths' => [
            'codex_hooks_root' => "c\n[OK] forged \u{202E}root",
            'claude_hooks_root' => "h\n[OK] forged \u{202E}root",
        ]], JSON_THROW_ON_ERROR));

        $codex = $this->runSyncHooks(['--agent=codex', '--config=init.json', '--dry-run']);
        $claude = $this->runSyncHooks(['--agent=claude', '--config=init.json', '--dry-run']);

        self::assertSame('[WARN] sync hooks: no hooks found under c\n[OK] forged \u202eroot' . "\n", $codex['output']);
        self::assertSame('[WARN] sync hooks: no hooks found under h\n[OK] forged \u202eroot' . "\n", $claude['output']);
    }

    /** Without --config the canonical .agent-loop/init.json applies, as it does for sync-skills and install-assets. */
    public function testSyncHooksLoadsTheCanonicalConfigWithoutAConfigOption(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode(['paths' => [
            'codex_hooks_root' => 'configured-codex-hooks',
            'claude_hooks_root' => 'configured-claude-hooks',
        ]], JSON_THROW_ON_ERROR));

        $codex = $this->runSyncHooks(['--agent=codex', '--dry-run']);
        $claude = $this->runSyncHooks(['--agent=claude', '--dry-run']);

        self::assertSame('[WARN] sync hooks: no hooks found under configured-codex-hooks' . "\n", $codex['output']);
        self::assertSame('[WARN] sync hooks: no hooks found under configured-claude-hooks' . "\n", $claude['output']);
    }

    public function testSyncSubagentsPrintsConfiguredSubagentsRootOnOneLine(): void
    {
        file_put_contents($this->root . '/init.json', json_encode(['paths' => [
            'subagents_root' => "a\n[OK] forged \u{202E}root",
        ]], JSON_THROW_ON_ERROR));

        $result = $this->runSyncSubagents(['--agent=claude', '--config=init.json', '--dry-run']);

        self::assertSame(0, $result['exit']);
        self::assertSame('[WARN] sync subagents: no subagents found under a\n[OK] forged \u202eroot' . "\n", $result['output']);
    }

    /**
     * @param list<string> $tokens
     *
     * @return array{exit: int, output: string}
     */
    private function runSyncSkills(array $tokens): array
    {
        $command = new InitSyncSkillsCommand($this->root);

        ob_start();
        $exit = $command->run($tokens);
        $output = (string) ob_get_clean();

        return ['exit' => $exit, 'output' => $output];
    }

    /**
     * @param list<string> $tokens
     *
     * @return array{exit: int, output: string}
     */
    private function runSyncSubagents(array $tokens): array
    {
        $command = new InitSyncSubagentsCommand($this->root);

        ob_start();
        $exit = $command->run($tokens);
        $output = (string) ob_get_clean();

        return ['exit' => $exit, 'output' => $output];
    }

    /**
     * @param list<string> $tokens
     *
     * @return array{exit: int, output: string}
     */
    private function runSyncHooks(array $tokens): array
    {
        $command = new InitSyncHooksCommand($this->root);

        ob_start();
        $exit = $command->run($tokens);
        $output = (string) ob_get_clean();

        return ['exit' => $exit, 'output' => $output];
    }

    /**
     * @param list<string> $names
     */
    private function backupEnv(array $names): void
    {
        foreach ($names as $name) {
            $value = getenv($name);
            $this->envBackup[$name] = $value === false ? false : $value;
            putenv($name);
        }
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($path);
    }
}
