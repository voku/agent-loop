<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Init\InitSyncGitHooksCommand;
use voku\AgentLoop\Init\RepositoryGitIntegrationSynchronizer;

/**
 * The managed post-commit wrapper exists exactly while .agent-loop/githooks.json declares post_commit checks
 * (issue #1236). A repository without them keeps its own `.githooks/post-commit` untouched, as before.
 *
 * @internal
 */
final class InitSyncGitHooksPostCommitTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-githooks-post-commit-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/.agent-loop', 0o775, true);
        exec('git -C ' . escapeshellarg($this->root) . ' init --quiet 2>/dev/null');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testSyncInstallsTheWrapperOnlyWhilePostCommitChecksAreDeclared(): void
    {
        $this->declarePostCommitChecks(true);
        self::assertSame(0, $this->sync(), 'sync with post_commit checks');
        $wrapper = $this->root . '/.githooks/post-commit';
        self::assertFileExists($wrapper);
        self::assertTrue(is_executable($wrapper));
        self::assertFileEquals(dirname(__DIR__) . '/resources/githooks/post-commit', $wrapper);

        $this->declarePostCommitChecks(false);
        self::assertSame(0, $this->sync(), 'sync after the checks were removed');
        self::assertFileDoesNotExist($wrapper, 'the managed wrapper is stale once no post_commit checks are declared');
    }

    public function testSyncLeavesAnUnmanagedPostCommitAloneWhenNoChecksAreDeclared(): void
    {
        $this->declarePostCommitChecks(false);
        mkdir($this->root . '/.githooks', 0o775, true);
        file_put_contents($this->root . '/.githooks/post-commit', "#!/bin/sh\necho local\n");

        self::assertSame(0, $this->sync());
        self::assertSame("#!/bin/sh\necho local\n", (string) file_get_contents($this->root . '/.githooks/post-commit'));
    }

    public function testAnInvalidHookConfigurationFailsTheSyncInsteadOfGuessingTheHooks(): void
    {
        file_put_contents($this->root . '/.agent-loop/githooks.json', '{not json');

        self::assertSame(1, $this->sync());
        self::assertFileDoesNotExist($this->root . '/.githooks/post-commit');

        $this->expectException(\InvalidArgumentException::class);
        (new RepositoryGitIntegrationSynchronizer($this->root))->syncDeclared();
    }

    public function testDeclaredRepositorySyncInstallsAndRemovesTheWrapper(): void
    {
        $this->declarePostCommitChecks(true);
        (new RepositoryGitIntegrationSynchronizer($this->root))->syncDeclared();
        $wrapper = $this->root . '/.githooks/post-commit';
        self::assertFileExists($wrapper);
        self::assertTrue(is_executable($wrapper));

        $this->declarePostCommitChecks(false);
        (new RepositoryGitIntegrationSynchronizer($this->root))->syncDeclared();
        self::assertFileDoesNotExist($wrapper);
    }

    private function declarePostCommitChecks(bool $declared): void
    {
        file_put_contents($this->root . '/.agent-loop/githooks.json', json_encode(
            $declared ? ['post_commit' => ['checks' => [['name' => 'objects', 'command' => 'true']]]] : new \stdClass(),
            JSON_THROW_ON_ERROR,
        ));
    }

    private function sync(): int
    {
        ob_start();
        try {
            return (new InitSyncGitHooksCommand($this->root))->run([]);
        } finally {
            ob_end_clean();
        }
    }
}
