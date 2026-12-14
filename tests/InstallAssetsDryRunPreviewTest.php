<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Init\InitSyncSkillsCommand;
use voku\AgentLoop\Init\InitSyncSubagentsCommand;

/**
 * #1431: the install-assets dry-run names, per entry it would write or remove, whether local content is lost.
 *
 * @internal
 */
final class InstallAssetsDryRunPreviewTest extends TestCase
{
    private const array ENV = ['CODEX_HOME', 'CODEX_SKILLS_DIR', 'CODEX_AGENTS_DIR', 'CLAUDE_SKILLS_DIR', 'CLAUDE_AGENTS_DIR'];

    private string $root;

    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-dry-run-preview-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/resources/skills/demo-skill', 0o775, true);
        file_put_contents($this->root . '/resources/skills/demo-skill/SKILL.md', "# Demo\n");
        mkdir($this->root . '/resources/subagents', 0o775, true);
        file_put_contents($this->root . '/resources/subagents/demo-role.md', "---\nname: demo-role\ndescription: Demo role.\n---\n\nLocate and stop.\n");
        foreach (self::ENV as $name) {
            $this->envBackup[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        $this->removeDirectory($this->root);
    }

    public function testNewEntriesAreInstalledWithoutLossNote(): void
    {
        self::assertStringContainsString('install demo-skill -> ' . $this->skillTarget() . "\n", $this->skills(['--dry-run']));
        self::assertStringContainsString('install demo-role.md -> ' . $this->subagentTarget() . "\n", $this->subagents(['--dry-run']));
    }

    public function testUnchangedProjectionIsReportedUnchangedWithoutLossNote(): void
    {
        $this->skills([]);
        $this->subagents([]);

        self::assertStringContainsString('unchanged demo-skill -> ' . $this->skillTarget() . "\n", $this->skills(['--dry-run']));
        self::assertStringContainsString('unchanged demo-role.md -> ' . $this->subagentTarget() . "\n", $this->subagents(['--dry-run']));
    }

    public function testChangedSourceIsAnUpdateWithoutLossNote(): void
    {
        $this->skills([]);
        $this->subagents([]);
        file_put_contents($this->root . '/resources/skills/demo-skill/SKILL.md', "# Demo, changed\n");
        file_put_contents($this->root . '/resources/subagents/demo-role.md', "---\nname: demo-role\ndescription: Demo role.\n---\n\nLocate, then stop.\n");

        self::assertStringContainsString('update demo-skill -> ' . $this->skillTarget() . "\n", $this->skills(['--dry-run']));
        self::assertStringContainsString('update demo-role.md -> ' . $this->subagentTarget() . "\n", $this->subagents(['--dry-run']));
    }

    public function testLocallyEditedEntryIsNamedAsLost(): void
    {
        $this->skills([]);
        $this->subagents([]);
        file_put_contents($this->skillTarget() . '/SKILL.md', "# Demo, edited here\n");
        file_put_contents($this->subagentTarget(), "edited here\n");

        self::assertStringContainsString('replace demo-skill -> ' . $this->skillTarget() . ' (locally edited; its local content would be lost)', $this->skills(['--dry-run']));
        self::assertStringContainsString('replace demo-role.md -> ' . $this->subagentTarget() . ' (locally edited; its local content would be lost)', $this->subagents(['--dry-run']));
    }

    public function testAdoptedEntryIsNamedAsLost(): void
    {
        mkdir($this->skillTarget(), 0o775, true);
        file_put_contents($this->skillTarget() . '/SKILL.md', "# Project-owned\n");
        mkdir(dirname($this->subagentTarget()), 0o775, true);
        file_put_contents($this->subagentTarget(), "project-owned\n");
        $this->skills(['--adopt-existing']);
        $this->subagents(['--adopt-existing']);

        self::assertStringContainsString('replace demo-skill -> ' . $this->skillTarget() . ' (adopted project-owned content; its local content would be lost)', $this->skills(['--dry-run']));
        self::assertStringContainsString('replace demo-role.md -> ' . $this->subagentTarget() . ' (adopted project-owned content; its local content would be lost)', $this->subagents(['--dry-run']));
    }

    public function testEntryOfALegacyManifestIsNamedAsNotComparable(): void
    {
        mkdir($this->skillTarget(), 0o775, true);
        file_put_contents($this->skillTarget() . '/SKILL.md', "# Old\n");
        file_put_contents(dirname($this->skillTarget()) . '/.agent-loop-manifest.json', '{"version":1,"kind":"skills","agent":"codex","entries":["demo-skill"]}');
        mkdir(dirname($this->subagentTarget()), 0o775, true);
        file_put_contents($this->subagentTarget(), "old\n");
        file_put_contents(dirname($this->subagentTarget()) . '/.agent-loop-manifest.json', '{"version":1,"kind":"subagents","agent":"claude","entries":["demo-role.md"]}');

        self::assertStringContainsString('replace demo-skill -> ' . $this->skillTarget() . ' (local edits cannot be compared; its local content would be lost)', $this->skills(['--dry-run']));
        self::assertStringContainsString('replace demo-role.md -> ' . $this->subagentTarget() . ' (local edits cannot be compared; its local content would be lost)', $this->subagents(['--dry-run']));
    }

    public function testForcedUnmanagedEntryIsNamedAsLost(): void
    {
        mkdir($this->skillTarget(), 0o775, true);
        file_put_contents($this->skillTarget() . '/SKILL.md', "# Hand-written\n");
        mkdir(dirname($this->subagentTarget()), 0o775, true);
        file_put_contents($this->subagentTarget(), "hand-written\n");

        self::assertStringContainsString('replace demo-skill -> ' . $this->skillTarget() . ' (unmanaged content; its local content would be lost)', $this->skills(['--dry-run', '--force']));
        self::assertStringContainsString('replace demo-role.md -> ' . $this->subagentTarget() . ' (unmanaged content; its local content would be lost)', $this->subagents(['--dry-run', '--force']));
    }

    public function testStaleRemovalNamesEditedContentOnly(): void
    {
        $this->skills([]);
        $this->subagents([]);
        file_put_contents($this->skillTarget() . '/SKILL.md', "# Demo, edited here\n");
        $this->removeDirectory($this->root . '/resources/skills/demo-skill');
        mkdir($this->root . '/resources/skills/other-skill', 0o775, true);
        file_put_contents($this->root . '/resources/skills/other-skill/SKILL.md', "# Other\n");
        unlink($this->root . '/resources/subagents/demo-role.md');
        file_put_contents($this->root . '/resources/subagents/other-role.md', "---\nname: other-role\ndescription: Other role.\n---\n\nStop.\n");

        self::assertStringContainsString('remove stale ' . $this->skillTarget() . ' (locally edited; its local content would be lost)', $this->skills(['--dry-run']));
        self::assertStringContainsString('remove stale ' . $this->subagentTarget() . "\n", $this->subagents(['--dry-run']));
    }

    private function skillTarget(): string
    {
        return $this->root . '/.codex/skills/demo-skill';
    }

    private function subagentTarget(): string
    {
        return $this->root . '/.claude/agents/demo-role.md';
    }

    /** @param list<string> $tokens */
    private function skills(array $tokens): string
    {
        ob_start();
        $exit = (new InitSyncSkillsCommand($this->root))->run(['--agent=codex', ...$tokens]);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);

        return $output;
    }

    /** @param list<string> $tokens */
    private function subagents(array $tokens): string
    {
        ob_start();
        $exit = (new InitSyncSubagentsCommand($this->root))->run(['--agent=claude', ...$tokens]);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);

        return $output;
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
