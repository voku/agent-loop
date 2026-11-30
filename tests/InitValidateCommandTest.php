<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Init\InitValidateCommand;

/**
 * @internal
 */
final class InitValidateCommandTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-init-validate-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testValidateSkillsWarnsAndSucceedsWhenNoSkillsExist(): void
    {
        $result = $this->runValidate(['--kind=skills']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('[WARN] validate skills: no skills found under resources/skills/*/SKILL.md', $result['output']);
    }

    public function testValidateSkillsSucceedsWhenSkillsAreValid(): void
    {
        mkdir($this->root . '/resources/skills/phpstan-debugging', 0o775, true);
        file_put_contents($this->root . '/resources/skills/phpstan-debugging/SKILL.md', "# Skill\n");

        $result = $this->runValidate(['--kind=skills']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('[OK] validate skills: 1 skill file(s) valid', $result['output']);
    }

    public function testValidateSkillsWarnsAboutADirectoryWithoutSkillFileButStaysGreen(): void
    {
        mkdir($this->root . '/resources/skills/valid', 0o775, true);
        file_put_contents($this->root . '/resources/skills/valid/SKILL.md', "# Skill\n");
        mkdir($this->root . '/resources/skills/orphan/tools', 0o775, true);
        mkdir($this->root . '/resources/skills/.cache', 0o775, true);

        $result = $this->runValidate(['--kind=skills']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('[WARN] validate skills: resources/skills/orphan has no SKILL.md and is never loaded', $result['output']);
        self::assertStringNotContainsString('.cache', $result['output']);
        self::assertStringContainsString('[OK] validate skills: 1 skill file(s) valid', $result['output']);
    }

    public function testValidateSkillsFailsForEmptySkill(): void
    {
        mkdir($this->root . '/resources/skills/phpstan-debugging', 0o775, true);
        file_put_contents($this->root . '/resources/skills/phpstan-debugging/SKILL.md', " \n\t");

        $result = $this->runValidate(['--kind=skills']);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('[FAIL] validate skills: empty skill phpstan-debugging', $result['output']);
    }

    public function testValidateSkillsFailsForInvalidSkillName(): void
    {
        mkdir($this->root . '/resources/skills/.hidden', 0o775, true);
        file_put_contents($this->root . '/resources/skills/.hidden/SKILL.md', "# Hidden\n");

        $result = $this->runValidate(['--kind=skills']);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('[FAIL] validate skills: invalid skill directory name .hidden', $result['output']);
    }

    public function testValidateSkillsRespectsSkillsRootOverride(): void
    {
        mkdir($this->root . '/custom/skills/demo', 0o775, true);
        file_put_contents($this->root . '/custom/skills/demo/SKILL.md', "# Demo\n");

        $result = $this->runValidate(['--kind=skills', '--skills-root=custom/skills']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('[OK] validate skills: 1 skill file(s) valid', $result['output']);
    }

    public function testValidateSkillsRespectsConfigPath(): void
    {
        mkdir($this->root . '/config-skills/demo', 0o775, true);
        file_put_contents($this->root . '/config-skills/demo/SKILL.md', "# Demo\n");
        file_put_contents($this->root . '/.agent-loop.init.json', json_encode([
            'version' => 1,
            'paths' => [
                'skills_root' => 'config-skills',
            ],
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES));

        $result = $this->runValidate(['--kind=skills', '--config=.agent-loop.init.json']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('[OK] validate skills: 1 skill file(s) valid', $result['output']);
    }

    public function testCliSkillsRootOverridesConfigPath(): void
    {
        mkdir($this->root . '/config-skills/demo', 0o775, true);
        mkdir($this->root . '/cli-skills/real', 0o775, true);
        file_put_contents($this->root . '/config-skills/demo/SKILL.md', "# Config\n");
        file_put_contents($this->root . '/cli-skills/real/SKILL.md', "# Cli\n");
        file_put_contents($this->root . '/.agent-loop.init.json', json_encode([
            'version' => 1,
            'paths' => [
                'skills_root' => 'config-skills',
            ],
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES));

        $result = $this->runValidate(['--kind=skills', '--config=.agent-loop.init.json', '--skills-root=cli-skills']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('[OK] validate skills: 1 skill file(s) valid', $result['output']);
    }

    public function testValidateSubagentsWarnsAndSucceedsWhenNoSubagentsExist(): void
    {
        $result = $this->runValidate(['--kind=subagents']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('[WARN] validate subagents: no subagents found under resources/subagents/*.md', $result['output']);
    }

    public function testValidateSubagentsSucceedsWhenSubagentsAreValid(): void
    {
        mkdir($this->root . '/resources/subagents', 0o775, true);
        file_put_contents($this->root . '/resources/subagents/reviewer.md', "---\nname: reviewer\ndescription: Review things\n---\n\n# Reviewer\n");

        $result = $this->runValidate(['--kind=subagents']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('[OK] validate subagents: 1 subagent file(s) valid', $result['output']);
    }

    public function testValidateSubagentsAcceptsCodexAgent(): void
    {
        mkdir($this->root . '/resources/subagents', 0o775, true);
        file_put_contents($this->root . '/resources/subagents/reviewer.md', "---\nname: reviewer\ndescription: Review things\n---\n\n# Reviewer\n");

        $result = $this->runValidate(['--kind=subagents', '--agent=codex']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString('[OK] validate subagents: 1 subagent file(s) valid', $result['output']);
    }

    public function testValidateSubagentsFailsForInvalidName(): void
    {
        mkdir($this->root . '/resources/subagents', 0o775, true);
        file_put_contents($this->root . '/resources/subagents/reviewer.md', "---\nname: nope\ndescription: Review things\n---\n\n# Reviewer\n");

        $result = $this->runValidate(['--kind=subagents']);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString("Subagent name 'nope' must match filename stem 'reviewer'", $result['output']);
    }

    public function testValidateHooksWarnsAndSucceedsWhenNoHooksExist(): void
    {
        $result = $this->runValidate(['--kind=hooks']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('[WARN] validate hooks: no hooks found under resources/hooks/codex', $result['output']);
    }

    public function testValidateHooksSucceedsWhenHooksAreValid(): void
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

        $result = $this->runValidate(['--kind=hooks']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('[OK] validate hooks: hooks.json and 3 hook file(s) valid', $result['output']);
    }

    public function testValidateHooksFailsWhenRequiredEventIsMissing(): void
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
            ],
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES));
        file_put_contents($this->root . '/resources/hooks/codex/hooks/session_context.php', "<?php\nreturn;\n");

        $result = $this->runValidate(['--kind=hooks']);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('hooks.json misses required event SubagentStart', $result['output']);
    }

    public function testValidateAllRunsAllChecksAndSucceeds(): void
    {
        mkdir($this->root . '/resources/skills/demo', 0o775, true);
        mkdir($this->root . '/resources/subagents', 0o775, true);
        mkdir($this->root . '/resources/hooks/codex/hooks', 0o775, true);
        file_put_contents($this->root . '/resources/skills/demo/SKILL.md', "# Demo\n");
        file_put_contents($this->root . '/resources/subagents/reviewer.md', "---\nname: reviewer\ndescription: Review things\n---\n\n# Reviewer\n");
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

        $result = $this->runValidate(['--kind=all']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('[OK] validate skills: 1 skill file(s) valid', $result['output']);
        self::assertStringContainsString('[OK] validate subagents: 1 subagent file(s) valid', $result['output']);
        self::assertStringContainsString('[OK] validate hooks: hooks.json and 3 hook file(s) valid', $result['output']);
    }

    public function testValidatePrintsConfiguredRootsOnOneLine(): void
    {
        $this->writeConfigPaths([
            'skills_root' => "sk\n[OK] forged skills",
            'subagents_root' => "sub\r\n[OK] forged subagents",
            'codex_hooks_root' => "ho\u{202E}\n[OK] forged hooks",
        ]);

        $result = $this->runValidate(['--kind=all', '--config=.agent-loop.init.json']);

        self::assertSame(0, $result['exit']);
        self::assertStringNotContainsString("\n[OK] forged", $result['output']);
        self::assertStringNotContainsString("\u{202E}", $result['output']);
        self::assertStringContainsString('[WARN] validate skills: no skills found under sk\\n[OK] forged skills/*/SKILL.md', $result['output']);
        self::assertStringContainsString('[WARN] validate subagents: no subagents found under sub\\r\\n[OK] forged subagents/*.md', $result['output']);
        self::assertStringContainsString('[WARN] validate hooks: no hooks found under ho\\u202e\\n[OK] forged hooks', $result['output']);
    }

    public function testValidateClaudeHooksPrintsConfiguredRootOnOneLine(): void
    {
        $this->writeConfigPaths(['claude_hooks_root' => "cl\n[OK] forged claude hooks"]);

        $result = $this->runValidate(['--kind=hooks', '--agent=claude', '--config=.agent-loop.init.json']);

        self::assertSame(0, $result['exit']);
        self::assertStringNotContainsString("\n[OK] forged", $result['output']);
        self::assertStringContainsString('[WARN] validate hooks: no hooks found under cl\\n[OK] forged claude hooks', $result['output']);
    }

    /** Without --config the canonical .agent-loop/init.json applies, as it does for doctor and status. */
    public function testValidateLoadsTheCanonicalConfigWithoutAConfigOption(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'version' => 1,
            'paths' => ['claude_hooks_root' => 'configured-claude-hooks'],
        ], \JSON_THROW_ON_ERROR));

        $result = $this->runValidate(['--kind=hooks', '--agent=claude']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('[WARN] validate hooks: no hooks found under configured-claude-hooks', $result['output']);
    }

    public function testValidateSkillsPrintsSkillsRootOnOneLineForADirectoryWithoutSkillFile(): void
    {
        $skillsRoot = "sk\n[OK] forged skills";
        mkdir($this->root . '/' . $skillsRoot . '/notes', 0o775, true);
        $this->writeConfigPaths(['skills_root' => $skillsRoot]);

        $result = $this->runValidate(['--kind=skills', '--config=.agent-loop.init.json']);

        self::assertStringNotContainsString("\n[OK] forged", $result['output']);
        self::assertStringContainsString('[WARN] validate skills: sk\\n[OK] forged skills/notes has no SKILL.md and is never loaded', $result['output']);
    }

    /**
     * @param array<string, string> $paths
     */
    private function writeConfigPaths(array $paths): void
    {
        file_put_contents($this->root . '/.agent-loop.init.json', json_encode([
            'version' => 1,
            'paths' => $paths,
        ], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param list<string> $tokens
     *
     * @return array{exit: int, output: string}
     */
    private function runValidate(array $tokens): array
    {
        $command = new InitValidateCommand($this->root);

        ob_start();
        $exit = $command->run($tokens);
        $output = (string) ob_get_clean();

        return ['exit' => $exit, 'output' => $output];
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
