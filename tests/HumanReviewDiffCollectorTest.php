<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Workflow\HumanReviewDiffCollector;
use voku\AgentLoop\Workflow\TaskContract;

final class HumanReviewDiffCollectorTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    #[After]
    public function cleanupTempDirs(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->removeDirectory($dir);
        }
        $this->tempDirs = [];
    }

    public function testTheCommittedConfigurationIsShownAndGeneratedStateIsNot(): void
    {
        $config = ['.agent-loop/githooks.json', '.agent-loop/init.json'];

        self::assertSame($config, HumanReviewDiffCollector::visibleChangedPaths([...$config, '.agent-loop/runs/T-1/run.json'], ['src'], '.agent-loop'));
    }

    public function testCollectsAllApplicationChangeNamesButRendersOnlyApprovedScope(): void
    {
        if (!$this->gitAvailable()) {
            self::markTestSkipped('Git is required for review-diff integration coverage.');
        }

        $root = $this->tempDir();
        $this->git($root, ['init']);
        $this->git($root, ['config', 'user.email', 'review@example.test']);
        $this->git($root, ['config', 'user.name', 'Review Test']);
        file_put_contents($root . '/README.md', "before\n");
        file_put_contents($root . '/outside.txt', "outside before\n");
        $this->git($root, ['add', 'README.md', 'outside.txt']);
        $this->git($root, ['commit', '-m', 'base']);
        $base = trim($this->git($root, ['rev-parse', 'HEAD']));

        file_put_contents($root . '/README.md', "after <tracked>\n");
        file_put_contents($root . '/outside.txt', "outside after\n");
        file_put_contents($root . '/outside-new.txt', "outside new\n");
        mkdir($root . '/src');
        file_put_contents($root . '/src/New.php', "<?php\n\necho '<untracked>';\n");
        mkdir($root . '/.agent-loop');
        file_put_contents($root . '/.agent-loop/generated.json', "{\"generated\":true}\n");

        $contract = new TaskContract(
            taskId: 'REVIEW-1',
            goal: 'Review bounded changes.',
            scope: ['README.md', 'src'],
            nonGoals: [],
            validation: ['composer test'],
            status: TaskContract::APPROVED,
            revision: 1,
            createdAt: '2026-08-20T20:00:00+00:00',
            updatedAt: '2026-08-20T20:00:00+00:00',
            path: $root . '/contract.json',
            plannedBy: 'planner',
            baseCommit: $base,
            approvedBy: 'reviewer',
            approvedAt: '2026-08-20T20:00:00+00:00',
        );

        $diff = (new HumanReviewDiffCollector($root))->collect($contract);

        self::assertTrue($diff->available, $diff->unavailableReason ?? 'diff unavailable');
        self::assertSame($base, $diff->baseCommit);
        self::assertSame(['README.md', 'outside-new.txt', 'outside.txt', 'src/New.php'], $diff->changedFiles);
        self::assertSame(['outside-new.txt', 'src/New.php'], $diff->untrackedFiles);
        self::assertStringContainsString('after <tracked>', $diff->patch);
        self::assertStringContainsString('new file mode untracked', $diff->patch);
        self::assertStringContainsString("+echo '<untracked>';", $diff->patch);
        self::assertStringNotContainsString('outside after', $diff->patch);
        self::assertStringNotContainsString('outside new', $diff->patch);
        self::assertStringNotContainsString('generated', $diff->patch);
    }

    public function testEveryFileThatTheTaskTouchedIsListed(): void
    {
        $root = $this->tempDir();
        $this->git($root, ['init']);
        $this->git($root, ['config', 'user.email', 'review@example.test']);
        $this->git($root, ['config', 'user.name', 'Review Test']);
        mkdir($root . '/src');
        foreach (['Moved', 'MovedLater', 'PutBack', 'Staged', 'Before'] as $class) {
            file_put_contents($root . '/src/' . $class . '.php', "<?php\n// one\n// two\nfinal class {$class}\n{\n}\n");
        }
        $this->git($root, ['add', '.']);
        $this->git($root, ['commit', '-m', 'before the base']);
        file_put_contents($root . '/src/Before.php', "<?php\n// changed before the task\n");
        $this->git($root, ['add', '.']);
        $this->git($root, ['commit', '-m', 'base']);
        $base = trim($this->git($root, ['rev-parse', 'HEAD']));
        $contract = new TaskContract(
            taskId: 'REVIEW-MOVE',
            goal: 'Move files.',
            scope: ['src/New.php', 'src/NewLater.php'],
            nonGoals: [],
            validation: ['composer test'],
            status: TaskContract::APPROVED,
            revision: 1,
            createdAt: '2026-08-20T20:00:00+00:00',
            updatedAt: '2026-08-20T20:00:00+00:00',
            path: $root . '/contract.json',
            plannedBy: 'planner',
            baseCommit: $base,
            approvedBy: 'reviewer',
            approvedAt: '2026-08-20T20:00:00+00:00',
        );

        $this->git($root, ['mv', 'src/Moved.php', 'src/New.php']);
        file_put_contents($root . '/src/PutBack.php', "<?php\n// committed\n");
        $this->git($root, ['add', '.']);
        $this->git($root, ['commit', '-m', 'move, and change another file']);
        $this->git($root, ['mv', 'src/MovedLater.php', 'src/NewLater.php']);
        // The commit and the index still hold these changes, although the working tree shows none.
        file_put_contents($root . '/src/Staged.php', "<?php\n// staged\n");
        $this->git($root, ['add', 'src/Staged.php']);
        foreach (['PutBack', 'Staged'] as $class) {
            file_put_contents($root . "/src/{$class}.php", $this->git($root, ['show', $base . ":src/{$class}.php"]));
        }
        $expected = ['src/Moved.php', 'src/MovedLater.php', 'src/New.php', 'src/NewLater.php', 'src/PutBack.php', 'src/Staged.php'];

        $diff = (new HumanReviewDiffCollector($root))->collect($contract);

        self::assertSame($expected, $diff->changedFiles);
        self::assertSame([], $diff->untrackedFiles);

        // HEAD before the base: what the base commit changed is no change of the task.
        $this->git($root, ['reset', '-q', '--soft', $base . '~1']);
        self::assertSame($expected, (new HumanReviewDiffCollector($root))->collect($contract)->changedFiles);
    }

    public function testAnInheritedGitLocationCannotRedirectTheDiffToAnotherRepository(): void
    {
        if (!$this->gitAvailable()) {
            self::markTestSkipped('Git is required for review-diff integration coverage.');
        }

        $root = $this->tempDir();
        $this->git($root, ['init']);
        $this->git($root, ['config', 'user.email', 'review@example.test']);
        $this->git($root, ['config', 'user.name', 'Review Test']);
        file_put_contents($root . '/README.md', "before\n");
        $this->git($root, ['add', 'README.md']);
        $this->git($root, ['commit', '-m', 'base']);
        $base = trim($this->git($root, ['rev-parse', 'HEAD']));
        file_put_contents($root . '/README.md', "reviewed change\n");
        // An outer hook or tool exports the location of another repository that also holds the base commit.
        $other = $this->tempDir();
        $this->git($other, ['clone', '-q', $root, '.']);
        file_put_contents($other . '/README.md', "other repository change\n");

        $contract = new TaskContract(
            taskId: 'REVIEW-ENV',
            goal: 'Review the working directory.',
            scope: ['README.md'],
            nonGoals: [],
            validation: ['composer test'],
            status: TaskContract::APPROVED,
            revision: 1,
            createdAt: '2026-08-20T20:00:00+00:00',
            updatedAt: '2026-08-20T20:00:00+00:00',
            path: $root . '/contract.json',
            plannedBy: 'planner',
            baseCommit: $base,
            approvedBy: 'reviewer',
            approvedAt: '2026-08-20T20:00:00+00:00',
        );

        $inherited = ['GIT_DIR' => getenv('GIT_DIR'), 'GIT_WORK_TREE' => getenv('GIT_WORK_TREE')];
        putenv('GIT_DIR=' . $other . '/.git');
        putenv('GIT_WORK_TREE=' . $other);
        try {
            $diff = (new HumanReviewDiffCollector($root))->collect($contract);
        } finally {
            foreach ($inherited as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }

        self::assertTrue($diff->available, $diff->unavailableReason ?? 'diff unavailable');
        self::assertStringContainsString('reviewed change', $diff->patch);
        self::assertStringNotContainsString('other repository change', $diff->patch);
    }

    public function testExplicitStateRootScopeRemainsReviewable(): void
    {
        if (!$this->gitAvailable()) {
            self::markTestSkipped('Git is required for review-diff integration coverage.');
        }

        $root = $this->tempDir();
        $this->git($root, ['init']);
        $this->git($root, ['config', 'user.email', 'review@example.test']);
        $this->git($root, ['config', 'user.name', 'Review Test']);
        mkdir($root . '/.agent-loop');
        file_put_contents($root . '/.agent-loop/project-policy.json', "{\"enabled\":false}\n");
        $this->git($root, ['add', '.agent-loop/project-policy.json']);
        $this->git($root, ['commit', '-m', 'base']);
        $base = trim($this->git($root, ['rev-parse', 'HEAD']));
        file_put_contents($root . '/.agent-loop/project-policy.json', "{\"enabled\":true}\n");
        file_put_contents($root . '/.agent-loop/generated.json', "{\"generated\":true}\n");

        $contract = new TaskContract(
            taskId: 'REVIEW-STATE',
            goal: 'Review one explicit project-owned state input.',
            scope: ['.agent-loop/project-policy.json'],
            nonGoals: [],
            validation: ['composer test'],
            status: TaskContract::APPROVED,
            revision: 1,
            createdAt: '2026-08-20T20:00:00+00:00',
            updatedAt: '2026-08-20T20:00:00+00:00',
            path: $root . '/contract.json',
            plannedBy: 'planner',
            baseCommit: $base,
            approvedBy: 'reviewer',
            approvedAt: '2026-08-20T20:00:00+00:00',
        );

        $diff = (new HumanReviewDiffCollector($root))->collect($contract);

        self::assertTrue($diff->available, $diff->unavailableReason ?? 'diff unavailable');
        self::assertSame(['.agent-loop/project-policy.json'], $diff->changedFiles);
        self::assertSame([], $diff->untrackedFiles);
        self::assertStringContainsString('+{"enabled":true}', $diff->patch);
        self::assertStringNotContainsString('generated', $diff->patch);
    }

    public function testMissingBaseCommitFailsClosedInsteadOfGuessingHead(): void
    {
        $root = $this->tempDir();
        $contract = new TaskContract(
            taskId: 'REVIEW-2',
            goal: 'Review without baseline.',
            scope: ['README.md'],
            nonGoals: [],
            validation: ['composer test'],
            status: TaskContract::APPROVED,
            revision: 1,
            createdAt: '2026-08-20T20:00:00+00:00',
            updatedAt: '2026-08-20T20:00:00+00:00',
            path: $root . '/contract.json',
            plannedBy: 'planner',
        );

        $diff = (new HumanReviewDiffCollector($root))->collect($contract);

        self::assertFalse($diff->available);
        self::assertSame([], $diff->changedFiles);
        self::assertStringContainsString('no base commit', strtolower($diff->unavailableReason ?? ''));
    }

    private function gitAvailable(): bool
    {
        $result = $this->process(getcwd() ?: '.', ['git', '--version']);

        return $result['exit'] === 0;
    }

    /** @param list<string> $args */
    private function git(string $root, array $args): string
    {
        $result = $this->process($root, ['git', ...$args]);
        self::assertSame(0, $result['exit'], $result['stderr']);

        return $result['stdout'];
    }

    /**
     * @param non-empty-list<string> $command
     * @return array{exit:int,stdout:string,stderr:string}
     */
    private function process(string $root, array $command): array
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        if (!is_resource($process)) {
            return ['exit' => 127, 'stdout' => '', 'stderr' => 'Unable to start process.'];
        }
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [
            'exit' => proc_close($process),
            'stdout' => is_string($stdout) ? $stdout : '',
            'stderr' => is_string($stderr) ? $stderr : '',
        ];
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/agent-loop-human-review-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0o777, true));
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_link($path) || is_file($path)) {
                unlink($path);
            } elseif (is_dir($path)) {
                $this->removeDirectory($path);
            }
        }
        rmdir($dir);
    }
}
