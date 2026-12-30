<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Init\ClaudeHookRegistrationProjector;
use voku\AgentLoop\Init\InitSyncManifest;
use voku\AgentLoop\Init\ProjectMigration;
use voku\AgentLoop\Init\RepositorySetupNextActionKind;
use voku\AgentLoop\Init\RepositorySetupService;
use voku\AgentLoop\Tests\Support\LifecycleCellFixture;
use voku\AgentLoop\Tests\Support\ProjectAssets;

/** `setup migrate` and the check that `enter`, `finish` and `quick` make before they read a saved file. */
final class ProjectMigrationTest extends TestCase
{
    private const string MANIFEST = '/.claude/skills/.agent-loop-manifest.json';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-migration-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/.agent-loop/todo/jira', 0o775, true);
        mkdir($this->root . '/.agent-loop/learning/history', 0o775, true);
        mkdir($this->root . '/.claude/skills/demo', 0o775, true);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    public function testEveryOwnerIsMigratedInOneRunAndTheSecondRunFindsNothing(): void
    {
        $this->oldProject();
        $before = $this->files();

        $check = $this->loop(['setup', 'migrate', '--check', '--format=json']);
        self::assertSame(1, $check['exit'], $check['stderr']);
        $plan = json_decode($check['stdout'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['project-migration', true, false, []], [$plan['type'], $plan['needed'], $plan['applied'], $plan['conflicts']]);
        self::assertSame(['agent-kanban', 'agent-learning', 'agent-loop'], array_values(array_unique(array_column($plan['steps'], 'owner'))));
        self::assertContains('.agent-loop/todo/jira/ABC-1.md', array_column($plan['steps'], 'path'));
        self::assertContains('.agent-loop/learning/history/outcomes.jsonl', array_column($plan['steps'], 'path'));
        self::assertSame($before, $this->files(), '--check changes nothing');

        $apply = $this->loop(['setup', 'migrate', '--format=json']);
        self::assertSame(0, $apply['exit'], $apply['stderr']);
        $applied = json_decode($apply['stdout'], true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($applied['applied']);
        self::assertSame($plan['steps'], $applied['steps']);

        self::assertFileExists($this->root . '/.agent-loop/todo/cards/ABC-1.md');
        self::assertFileDoesNotExist($this->root . '/.agent-loop/todo/jira/ABC-1.md');
        self::assertStringContainsString('outcome.2026-06-20.001', (string) file_get_contents($this->root . '/.agent-loop/learning/history/outcome-summaries.jsonl'));
        self::assertFileDoesNotExist($this->root . self::MANIFEST);
        self::assertSame("# Demo\n", file_get_contents($this->root . '/.claude/skills/demo/SKILL.md'), 'an installed file stays');

        $again = $this->loop(['setup', 'migrate', '--check']);
        self::assertSame([0, "[OK] setup migrate: nothing to migrate\n"], [$again['exit'], $again['stdout']]);
    }

    /** @param list<string> $command */
    #[DataProvider('workCommands')]
    public function testWorkStopsUntilTheProjectIsMigrated(array $command): void
    {
        $this->oldProject();
        $before = $this->files();

        $result = $this->loop([...$command, '--format=json']);

        self::assertSame(1, $result['exit'], $result['stderr']);
        $payload = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);
        $name = $command[0] === 'workflow' ? 'quick' : $command[0];
        self::assertSame($name . '.migration_required', $payload['error']['code']);
        self::assertSame(['command', 'agent-loop setup migrate'], [$payload['next_action_kind'], $payload['next_action']]);
        self::assertSame(['setup', 'migrate'], $payload['next_action_invocation']['arguments']);
        self::assertSame($before, $this->files());

        $text = $this->loop($command);
        self::assertSame(1, $text['exit']);
        self::assertStringContainsString('Next: agent-loop setup migrate', $text['stderr']);
        self::assertSame(0, $this->loop([...array_slice($command, 0, $command[0] === 'workflow' ? 2 : 1), '--help'])['exit'], 'help needs no migration');
    }

    /** @return iterable<string, array{list<string>}> */
    public static function workCommands(): iterable
    {
        yield 'enter' => [['enter', 'ABC-1']];
        yield 'finish' => [['finish', 'ABC-1']];
        yield 'quick' => [['quick', 'Fix it', '--file=src/Foo.php']];
        yield 'workflow quick' => [['workflow', 'quick', 'Fix it', '--file=src/Foo.php']];
    }

    public function testSetupNamesTheMigration(): void
    {
        $this->oldProject();

        $next = (new RepositorySetupService($this->root))->overview('claude');
        self::assertSame([RepositorySetupNextActionKind::COMMAND, 'agent-loop setup migrate'], [$next->nextActionKind, $next->nextAction]);
        self::assertStringContainsString("Next:\n  vendor/bin/agent-loop setup migrate\n", $this->loop(['setup', 'status'])['stdout']);
        self::assertStringContainsString('[WARN] Saved files: ', $this->loop(['setup', 'doctor'])['stdout']);
    }

    public function testAConflictOfOneOwnerKeepsEveryOwnerFromChangingAnything(): void
    {
        $this->oldProject();
        file_put_contents($this->root . '/.claude/.agent-loop-manifest.json', ProjectAssets::manifest('hooks', 'claude', ['hooks/session.php', 'settings.json#hooks']));
        $before = $this->files();

        $result = $this->loop(['setup', 'migrate']);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('[FAIL] agent-loop: These Claude hooks were installed before agent-loop 0.20.65', $result['stdout']);
        self::assertSame($before, $this->files());
        self::assertSame('host_work', json_decode($this->loop(['enter', 'ABC-1', '--format=json'])['stdout'], true, 512, JSON_THROW_ON_ERROR)['next_action_kind']);
    }

    public function testFilesThatCannotBeCheckedStopWorkWithTheReason(): void
    {
        file_put_contents($this->root . '/board.json', '{"projectPrefix":"ABC"}');
        symlink($this->root . '/board.json', $this->root . '/.agent-loop/todo/kanban.config.json');

        $payload = json_decode($this->loop(['enter', 'ABC-1', '--format=json'])['stdout'], true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(['enter.migration_required', 'host_work'], [$payload['error']['code'], $payload['next_action_kind']]);
        self::assertStringContainsString('The saved files could not be checked: ', $payload['next_action']);
        self::assertStringContainsString('must not contain symbolic links', $payload['next_action']);
        $text = $this->loop(['setup', 'migrate', '--check']);
        self::assertSame([1, ''], [$text['exit'], $text['stdout']]);
        $json = $this->loop(['setup', 'migrate', '--check', '--format=json']);
        $plan = json_decode($json['stdout'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([1, '', true, false], [$json['exit'], $json['stderr'], $plan['needed'], $plan['applied']]);
        self::assertStringContainsString('must not contain symbolic links', $plan['conflicts'][0]['reason']);

        $board = $this->loop(['board', 'summary']);
        self::assertSame([1, '', "[FAIL] Board tree must not contain symbolic links.\n"], [$board['exit'], $board['stdout'], $board['stderr']]);
    }

    #[DataProvider('damagedManifests')]
    public function testADamagedManifestIsAConflictAndNothingIsChanged(string $content, string $reason): void
    {
        $this->oldProject();
        mkdir($this->root . '/.claude/agents');
        file_put_contents($this->root . '/.claude/agents/.agent-loop-manifest.json', $content);
        $before = $this->files();

        $result = $this->loop(['setup', 'migrate']);

        self::assertSame(1, $result['exit']);
        self::assertMatchesRegularExpression('~\.claude/agents/\.agent-loop-manifest\.json\b.*' . preg_quote($reason, '~') . '~', $result['stdout']);
        self::assertSame($before, $this->files());
    }

    /** @return iterable<string, array{string, string}> */
    public static function damagedManifests(): iterable
    {
        yield 'no JSON' => ['{"version":1,', 'is not valid JSON'];
        yield 'no entries' => ['{"version":1,"kind":"subagents","agent":"claude"}', 'has no list of entries'];
        yield 'an entry that is no name' => ['{"version":1,"kind":"subagents","agent":"claude","entries":[42]}', 'lists an entry that is not a name'];
        yield 'a current one without entries' => ['{"version":3,"kind":"subagents","agent":"claude","entries":null}', 'Repair or delete this file'];
        yield 'a current one with a damaged entry' => ['{"version":3,"kind":"subagents","agent":"claude","entries":["demo"]}', 'Repair or delete this file'];
    }

    public function testTheNewManifestIsNotWrittenThroughAPreparedLink(): void
    {
        $manifest = json_decode(ProjectAssets::manifest('skills', 'claude', ['demo']), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest['entries']);
        foreach ($manifest['entries'] as &$entry) {
            unset($entry['source_reference']);
            $entry['source_path'] = '/old/demo';
        }
        unset($entry);
        file_put_contents($this->root . self::MANIFEST, json_encode([...$manifest, 'version' => 2], JSON_THROW_ON_ERROR));
        chmod($this->root . self::MANIFEST, 0o640);
        file_put_contents($this->root . '/outside', 'keep');
        symlink($this->root . '/outside', $this->root . self::MANIFEST . '.migrate');

        (new ProjectMigration($this->root))->apply();

        self::assertSame('keep', file_get_contents($this->root . '/outside'));
        self::assertFalse(is_link($this->root . self::MANIFEST));
        self::assertSame(0o640, fileperms($this->root . self::MANIFEST) & 0o777);
        self::assertSame(['demo'], InitSyncManifest::load($this->root . '/.claude/skills', 'skills', 'claude')->managedEntries());
    }

    public function testAnOldHookManifestNamesTheCommandThatInstallsHooks(): void
    {
        mkdir($this->root . '/.codex');
        file_put_contents($this->root . '/.codex/.agent-loop-manifest.json', '{"version":1,"kind":"hooks","agent":"codex","entries":["hooks.json"]}');

        self::assertStringContainsString('--agent=codex --with-hooks --force', $this->loop(['setup', 'migrate', '--check'])['stdout']);
    }

    public function testAnOldManifestBlocksTheTypedInstallPlan(): void
    {
        $this->oldProject();

        $plan = (new RepositorySetupService($this->root))->planInstall('claude');

        $skills = array_filter($plan->operations, static fn ($operation): bool => str_contains($operation->targetPath, '.claude/skills'));
        self::assertSame([], $skills);
        self::assertStringContainsString('Sync manifest of an earlier version', implode("\n", array_map(static fn ($operation): string => (string) $operation->reason, $plan->blocked)));
    }

    public function testACurrentOrForeignManifestNeedsNothing(): void
    {
        rmdir($this->root . '/.agent-loop/todo/jira');
        file_put_contents($this->root . self::MANIFEST, ProjectAssets::manifest('skills', 'claude', ['demo']));
        file_put_contents($this->root . '/.claude/.agent-loop-manifest.json', ProjectAssets::manifest('hooks', 'claude', [ClaudeHookRegistrationProjector::RECEIPT_ENTRY]));
        mkdir($this->root . '/tools');
        InitSyncManifest::load($this->root . '/tools', 'tools', 'evidence')->writePathList(['itp-context/composer.json']);

        self::assertNull(ProjectMigration::pending($this->root));
        self::assertSame(['itp-context/composer.json'], InitSyncManifest::load($this->root . '/tools', 'tools', 'evidence')->managedEntries());
    }

    public function testAnUnknownOptionIsRefused(): void
    {
        $result = $this->loop(['setup', 'migrate', '--chekc']);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('got --chekc', $result['stderr']);
    }

    private function oldProject(): void
    {
        file_put_contents($this->root . '/.agent-loop/todo/board.md', "# Board Metadata\n\n- **Project prefix:** ABC\n");
        file_put_contents($this->root . '/.agent-loop/todo/jira/ABC-1.md', "# ABC-1: Greet\n\n- **Ticket:** ABC-1\n- **Lane:** READY\n- **Status:** Selected\n- **Updated:** 2026-06-20 00:00:00\n- **Summary:** Greet.\n");
        file_put_contents(
            $this->root . '/.agent-loop/learning/history/outcomes.jsonl',
            '{"id":"outcome.2026-06-20.001","task_id":"ABC-1","helpful":[],"harmful":[],"result":"successful"}' . "\n",
        );
        file_put_contents($this->root . '/.claude/skills/demo/SKILL.md', "# Demo\n");
        file_put_contents($this->root . self::MANIFEST, '{"version":1,"kind":"skills","agent":"claude","entries":["demo"]}');
    }

    /** @return array<string, string> */
    private function files(): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $files[$file->getPathname()] = (string) file_get_contents($file->getPathname());
        }
        ksort($files);

        return $files;
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function loop(array $arguments): array
    {
        return LifecycleCellFixture::process($this->root, $arguments);
    }
}
