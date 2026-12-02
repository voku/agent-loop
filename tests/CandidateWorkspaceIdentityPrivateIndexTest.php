<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Execution\CandidateWorkspaceIdentity;

/**
 * The private observation index is seeded from the workspace index to reuse its stat cache. That is an
 * optimisation only: the observed candidate must equal a cold read of the base plus the workspace files,
 * including for local changes the workspace index does not hold and for entries that index tells git to trust.
 */
final class CandidateWorkspaceIdentityPrivateIndexTest extends TestCase
{
    private const string STATE = '.agent-loop';

    private string $root;
    private string $base;
    private CandidateWorkspaceIdentity $identity;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-identity-index-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o777, true);
        mkdir($this->root . '/.agent-loop', 0o777, true);
        file_put_contents($this->root . '/src/A.php', "<?php // a\n");
        file_put_contents($this->root . '/src/B.php', "<?php // b\n");
        file_put_contents($this->root . '/.agent-loop/init.json', "{}\n");
        $this->git(['init', '-q']);
        $this->git(['add', '-A']);
        $this->commit('base');
        $this->base = trim($this->git(['rev-parse', 'HEAD']));
        $this->identity = new CandidateWorkspaceIdentity();
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testCommittedAndUncommittedWorkspaceChangesMatchAColdObservation(): void
    {
        file_put_contents($this->root . '/src/A.php', "<?php // a committed\n");
        $this->git(['add', '-A']);
        $this->commit('later');
        // Uncommitted on top of a HEAD that moved past the base: the workspace index disagrees with both.
        file_put_contents($this->root . '/src/A.php', "<?php // a dirty\n");
        unlink($this->root . '/src/B.php');
        file_put_contents($this->root . '/src/C.php', "<?php // untracked\n");

        self::assertSame($this->coldIdentity(), $this->identity->observe($this->root, $this->base, self::STATE));
    }

    public function testAnAssumeUnchangedEntryCannotHideAChange(): void
    {
        $this->git(['update-index', '--assume-unchanged', 'src/A.php']);
        file_put_contents($this->root . '/src/A.php', "<?php // changed behind the flag\n");

        $observed = $this->identity->observe($this->root, $this->base, self::STATE);

        self::assertSame($this->coldIdentity(), $observed);
        self::assertNotSame($this->identity->normalize($this->root, $this->base, $this->base), $observed);
    }

    public function testASkipWorktreeEntryCannotHideAChange(): void
    {
        $this->git(['update-index', '--skip-worktree', 'src/B.php']);
        file_put_contents($this->root . '/src/B.php', "<?php // changed behind the flag\n");

        self::assertSame($this->coldIdentity(), $this->identity->observe($this->root, $this->base, self::STATE));
    }

    /** The identity a fresh private index (no workspace stat cache, no index flags) yields. */
    private function coldIdentity(): string
    {
        $index = $this->root . '/../' . basename($this->root) . '.cold-index';
        $environment = 'GIT_INDEX_FILE=' . escapeshellarg($index) . ' ';
        try {
            foreach ([
                ['read-tree', $this->base],
                ['add', '-A', '--', '.'],
                ['reset', '-q', $this->base, '--', self::STATE],
            ] as $arguments) {
                $this->git($arguments, $environment);
            }

            return 'git-tree-v1:' . $this->base . ':' . trim($this->git(['write-tree'], $environment));
        } finally {
            if (is_file($index)) {
                unlink($index);
            }
        }
    }

    private function commit(string $message): void
    {
        $this->git(['-c', 'user.name=t', '-c', 'user.email=t@example.org', 'commit', '-q', '-m', $message]);
    }

    /** @param list<string> $arguments */
    private function git(array $arguments, string $environment = ''): string
    {
        $command = $environment . 'git -C ' . escapeshellarg($this->root) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1';
        exec($command, $output, $exitCode);
        self::assertSame(0, $exitCode, $command . "\n" . implode("\n", $output));

        return implode("\n", $output);
    }
}
