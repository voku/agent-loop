<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\Init\AgentAssetSourcePaths;
use voku\AgentLoop\Init\InitSyncManifest;
use voku\AgentLoop\Init\InitSyncSkillsCommand;
use voku\AgentLoop\Init\InitSyncSubagentsCommand;
use voku\AgentLoop\Init\ManagedAssetChangePlan;
use voku\AgentLoop\Init\ManagedAssetKind;
use voku\AgentLoop\Init\ManagedAssetOperation;
use voku\AgentLoop\Init\ManagedAssetOperationKind;
use voku\AgentLoop\Init\ManagedAssetPlanner;
use voku\AgentLoop\Init\ManagedAssetTarget;
use voku\AgentLoop\Init\RepositorySetupService;

/**
 * A managed asset that already holds exactly what this project projects is not a change (voku/agent-ui#274):
 * Setup offered "update managed assets" with every installed skill counted, byte-identical ones included.
 */
final class ManagedAssetUnchangedPlanTest extends TestCase
{
    private string $root;

    private string|false $claudeSkillsDir;

    private string|false $claudeAgentsDir;

    protected function setUp(): void
    {
        $this->claudeSkillsDir = getenv('CLAUDE_SKILLS_DIR');
        $this->claudeAgentsDir = getenv('CLAUDE_AGENTS_DIR');
        putenv('CLAUDE_SKILLS_DIR');
        putenv('CLAUDE_AGENTS_DIR');

        $this->root = sys_get_temp_dir() . '/agent-loop-unchanged-plan-' . bin2hex(random_bytes(6));
        foreach (['fixture/skills/managed-skill', 'fixture/subagents', 'resources/skills/demo-skill', 'resources/subagents'] as $directory) {
            if (!mkdir($this->root . '/' . $directory, 0o775, true) && !is_dir($this->root . '/' . $directory)) {
                throw new RuntimeException('Unable to create fixture directory ' . $directory);
            }
        }
        file_put_contents($this->root . '/fixture/skills/managed-skill/SKILL.md', "# Managed skill\n");
        file_put_contents($this->root . '/fixture/subagents/managed-role.md', "---\nname: managed-role\ndescription: Managed role.\n---\n\nLocate and stop.\n");
        file_put_contents($this->root . '/resources/skills/demo-skill/SKILL.md', "# Demo\n");
        file_put_contents($this->root . '/resources/subagents/demo-role.md', "---\nname: demo-role\ndescription: Demo role.\n---\n\nLocate and stop.\n");
    }

    protected function tearDown(): void
    {
        putenv($this->claudeSkillsDir === false ? 'CLAUDE_SKILLS_DIR' : 'CLAUDE_SKILLS_DIR=' . $this->claudeSkillsDir);
        putenv($this->claudeAgentsDir === false ? 'CLAUDE_AGENTS_DIR' : 'CLAUDE_AGENTS_DIR=' . $this->claudeAgentsDir);
        $this->removeDirectory($this->root);
    }

    public function testAPlanRightAfterAnInstallHoldsNoSkillOrSubagentChange(): void
    {
        $service = new RepositorySetupService($this->root);
        $first = $service->planInstall('claude', false, $this->paths());
        self::assertSame(ManagedAssetOperationKind::ADD, $this->operation($first, 'managed-skill')?->operation);
        self::assertSame(ManagedAssetOperationKind::ADD, $this->operation($first, 'managed-role.md')?->operation);
        self::assertTrue($service->install($first, $first->expectedState->value, $this->paths())->succeeded);

        $again = $service->planInstall('claude', false, $this->paths());

        self::assertSame([], $this->assetOperations($again), 'An installed, unchanged asset is no change.');
        self::assertSame([], $again->blocked);
    }

    public function testAChangedSourceStillPlansAnUpdateAndALocalEditStaysBlocked(): void
    {
        $service = new RepositorySetupService($this->root);
        $first = $service->planInstall('claude', false, $this->paths());
        self::assertTrue($service->install($first, $first->expectedState->value, $this->paths())->succeeded);

        file_put_contents($this->root . '/fixture/skills/managed-skill/SKILL.md', "# Managed skill, revised\n");
        file_put_contents($this->root . '/.claude/agents/managed-role.md', "---\nname: managed-role\ndescription: Edited here.\n---\n\nLocal.\n");

        $plan = $service->planInstall('claude', false, $this->paths());

        self::assertSame(ManagedAssetOperationKind::UPDATE, $this->operation($plan, 'managed-skill')?->operation);
        self::assertSame(ManagedAssetOperationKind::BLOCKED, $this->operation($plan, 'managed-role.md', true)?->operation);
        self::assertCount(1, $this->assetOperations($plan));
    }

    public function testASourceMovedToAnIdenticalCopyIsUpdatedSoTheManifestRecordsTheNewSource(): void
    {
        $service = new RepositorySetupService($this->root);
        $first = $service->planInstall('claude', false, $this->paths());
        self::assertTrue($service->install($first, $first->expectedState->value, $this->paths())->succeeded);
        $moved = $this->movedSkillCopy();

        $plan = $service->planInstall('claude', false, $this->paths('fixture/skills-moved'));

        self::assertSame(ManagedAssetOperationKind::UPDATE, $this->operation($plan, 'managed-skill')?->operation);
        self::assertCount(1, $this->assetOperations($plan), 'Only the skill whose source moved is a change.');
        self::assertTrue($service->install($plan, $plan->expectedState->value, $this->paths('fixture/skills-moved'))->succeeded);
        $record = InitSyncManifest::load($this->root . '/.claude/skills', 'skills', 'claude')->entry('managed-skill');
        self::assertSame(realpath($moved), realpath((string) ($record['source_path'] ?? '')));
        self::assertSame([], $this->assetOperations($service->planInstall('claude', false, $this->paths('fixture/skills-moved'))));
    }

    public function testWithoutADesiredSourceProviderTheRecordedSourceIsTrusted(): void
    {
        $service = new RepositorySetupService($this->root);
        $first = $service->planInstall('claude', false, $this->paths());
        self::assertTrue($service->install($first, $first->expectedState->value, $this->paths())->succeeded);
        $moved = $this->movedSkillCopy();
        $movedDigest = (new InitSyncSkillsCommand($this->root))->projectedDigest($moved);
        $digest = static fn (ManagedAssetTarget $target, string $entry): ?string => $target->kind === ManagedAssetKind::SKILLS && $entry === 'managed-skill'
            ? $movedDigest
            : null;

        $plan = (new ManagedAssetPlanner($this->root, $digest))
            ->planInstall('claude', false, $service->managedAssetDrift($this->paths('fixture/skills-moved')));

        self::assertNull($this->operation($plan, 'managed-skill'));
        self::assertNull($this->operation($plan, 'managed-skill', true));
    }

    public function testRepeatSyncPreservesIdenticalFilesAndManifests(): void
    {
        foreach ([
            'skills' => [new InitSyncSkillsCommand($this->root), 'skills/demo-skill/SKILL.md'],
            'subagents' => [new InitSyncSubagentsCommand($this->root), 'agents/demo-role.md'],
        ] as $kind => [$command, $relative]) {
            $first = $this->runCommand($command, ['--agent=claude']);
            self::assertSame(0, $first['exit'], $first['output']);
            $target = $this->root . '/.claude/' . $relative;
            $manifest = $this->root . '/.claude/' . explode('/', $relative)[0] . '/.agent-loop-manifest.json';
            foreach ([$target, $manifest] as $path) {
                self::assertFileExists($path);
                self::assertTrue(touch($path, 1000000000));
            }

            $again = $this->runCommand($command, ['--agent=claude']);
            self::assertSame(0, $again['exit'], $again['output']);
            clearstatcache();
            foreach ([$target, $manifest] as $path) {
                self::assertSame(1000000000, filemtime($path), $path);
            }
            self::assertStringContainsString('[OK] sync ' . $kind . ': unchanged demo-', $again['output']);
        }
    }

    public function testSkillDryRunSaysUnchangedUntilTheSourceChanges(): void
    {
        self::assertSame(0, $this->runCommand(new InitSyncSkillsCommand($this->root), ['--agent=claude'])['exit']);

        $unchanged = $this->runCommand(new InitSyncSkillsCommand($this->root), ['--agent=claude', '--dry-run']);
        self::assertSame(0, $unchanged['exit'], $unchanged['output']);
        self::assertStringContainsString('[DRY-RUN] sync skills: unchanged demo-skill', $unchanged['output']);

        file_put_contents($this->root . '/resources/skills/demo-skill/SKILL.md', "# Demo, revised\n");
        $changed = $this->runCommand(new InitSyncSkillsCommand($this->root), ['--agent=claude', '--dry-run']);
        self::assertStringContainsString('[DRY-RUN] sync skills: update demo-skill', $changed['output']);
    }

    public function testSubagentDryRunSaysUnchangedUntilTheSourceChanges(): void
    {
        self::assertSame(0, $this->runCommand(new InitSyncSubagentsCommand($this->root), ['--agent=claude'])['exit']);

        $unchanged = $this->runCommand(new InitSyncSubagentsCommand($this->root), ['--agent=claude', '--dry-run']);
        self::assertSame(0, $unchanged['exit'], $unchanged['output']);
        self::assertStringContainsString('[DRY-RUN] sync subagents: unchanged demo-role.md', $unchanged['output']);

        file_put_contents($this->root . '/resources/subagents/demo-role.md', "---\nname: demo-role\ndescription: Demo role.\n---\n\nLocate, then stop.\n");
        $changed = $this->runCommand(new InitSyncSubagentsCommand($this->root), ['--agent=claude', '--dry-run']);
        self::assertStringContainsString('[DRY-RUN] sync subagents: update demo-role.md', $changed['output']);
    }

    /** An identical copy of managed-skill's source under another skills root; the original stays in place. */
    private function movedSkillCopy(): string
    {
        $moved = $this->root . '/fixture/skills-moved/managed-skill';
        if (!mkdir($moved, 0o775, true) && !is_dir($moved)) {
            throw new RuntimeException('Unable to create the moved skill source.');
        }
        copy($this->root . '/fixture/skills/managed-skill/SKILL.md', $moved . '/SKILL.md');

        return $moved;
    }

    private function paths(string $skillsRoot = 'fixture/skills'): AgentAssetSourcePaths
    {
        return new AgentAssetSourcePaths(
            $this->root,
            $skillsRoot,
            'fixture/subagents',
            'fixture/hooks',
            'fixture/tools',
            'fixture/claude-hooks',
        );
    }

    /** @return list<ManagedAssetOperation> */
    private function assetOperations(ManagedAssetChangePlan $plan): array
    {
        return array_values(array_filter(
            $plan->operations,
            static fn (ManagedAssetOperation $operation): bool => in_array($operation->kind, [ManagedAssetKind::SKILLS, ManagedAssetKind::SUBAGENTS], true),
        ));
    }

    private function operation(ManagedAssetChangePlan $plan, string $entry, bool $blocked = false): ?ManagedAssetOperation
    {
        foreach ($blocked ? $plan->blocked : $plan->operations as $operation) {
            if ($operation->entry === $entry) {
                return $operation;
            }
        }

        return null;
    }

    /**
     * @param list<string> $tokens
     *
     * @return array{exit: int, output: string}
     */
    private function runCommand(InitSyncSkillsCommand|InitSyncSubagentsCommand $command, array $tokens): array
    {
        ob_start();
        $exit = $command->run($tokens);

        return ['exit' => $exit, 'output' => (string) ob_get_clean()];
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
        foreach ($iterator as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($path);
    }
}
