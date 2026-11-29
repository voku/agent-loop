<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\GitHooks\GitHookConfig;
use voku\AgentLoop\GitHooks\GitHooksCli;
use voku\AgentLoop\GitHooks\HookConfigTrustStore;
use voku\AgentLoop\GitHooks\PostCommitRunner;
use voku\AgentLoop\PackageResources;

/** GH-1236: `post_commit` checks in .agent-loop/githooks.json, run informationally after a commit. */
final class PostCommitHookTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-post-commit-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/.agent-loop', 0o775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root) . ' ' . escapeshellarg($this->root . '-trust'));
    }

    public function testPostCommitChecksAreParsedWithThePreCommitCheckShape(): void
    {
        $config = GitHookConfig::fromArray([
            'pre_commit' => ['checks' => [['name' => 'lint', 'type' => 'php-lint']]],
            'post_commit' => ['checks' => [['name' => 'objects', 'command' => 'scripts/check-objects.sh', 'optional' => true]]],
        ]);

        self::assertSame([['name' => 'objects', 'command' => 'scripts/check-objects.sh', 'optional' => true, 'per_file' => false]], $config->postCommitChecks);
        self::assertSame('php -l', $config->checks[0]['command'], 'pre-commit checks are unaffected');
        self::assertSame([], GitHookConfig::fromArray([])->postCommitChecks);
    }

    public function testAPerFileCheckIsRefusedBecauseNoFileListExistsAfterACommit(): void
    {
        $config = GitHookConfig::fromArray(['post_commit' => ['checks' => [['name' => 'lint', 'type' => 'php-lint']]]]);

        self::assertSame([], $config->postCommitChecks);
        self::assertStringContainsString('post_commit check "lint" is per-file', (string) $config->postCommitError);
    }

    public function testABadPostCommitEntryOnlyWarnsAfterTheCommitAndNeverBlocksTheOtherHooks(): void
    {
        $config = GitHookConfig::fromArray(['post_commit' => ['checks' => [['name' => 'lint', 'type' => 'php-lint']]]]);
        self::assertStringContainsString('post_commit check "lint" is per-file', (string) $config->postCommitError);

        file_put_contents($this->root . '/.agent-loop/githooks.json', (string) json_encode(['post_commit' => ['checks' => [['name' => 'lint', 'type' => 'php-lint']]]]));
        ob_start();
        try {
            $preCommit = (new GitHooksCli($this->root, $this->store()))->run(['pre-commit']);
            $postCommit = (new GitHooksCli($this->root, $this->store()))->run(['post-commit']);
        } finally {
            $output = (string) ob_get_clean();
        }

        self::assertSame(0, $preCommit, 'pre-commit does not depend on post_commit');
        self::assertSame(0, $postCommit);
        self::assertStringContainsString('[WARN] post-commit: invalid post_commit configuration, no check ran', $output);
    }

    public function testUntrustedPostCommitChecksDoNotBlockPreCommit(): void
    {
        $marker = $this->root . '/untrusted.marker';
        $this->writeConfig('touch ' . escapeshellarg($marker));

        ob_start();
        try {
            $exit = (new GitHooksCli($this->root, $this->store()))->run(['pre-commit']);
        } finally {
            ob_end_clean();
        }

        self::assertSame(0, $exit, 'pre-commit runs none of these commands, so it needs no trust for them');
        self::assertFileDoesNotExist($marker);
    }

    public function testAFailingCheckIsReportedButNeverFailsTheHook(): void
    {
        $config = GitHookConfig::fromArray(['post_commit' => ['checks' => [
            ['name' => 'broken objects', 'command' => 'first'],
            ['name' => 'second', 'command' => 'second'],
        ]]]);
        $ran = [];

        ob_start();
        $exit = (new PostCommitRunner($config))->run(static function (string $command) use (&$ran): int {
            $ran[] = $command;

            return $command === 'first' ? 3 : 0;
        });
        $output = (string) ob_get_clean();

        self::assertSame(0, $exit, 'a post-commit hook cannot undo the commit');
        self::assertSame(['first', 'second'], $ran, 'a failing check does not stop the next one');
        self::assertStringContainsString('[WARN] post-commit: broken objects exited with 3; the commit is already recorded.', $output);
    }

    public function testUntrustedPostCommitConfigRunsNothing(): void
    {
        $marker = $this->root . '/untrusted.marker';
        $this->writeConfig('touch ' . escapeshellarg($marker));

        ob_start();
        try {
            $exit = (new GitHooksCli($this->root, $this->store()))->run(['post-commit']);
        } finally {
            ob_end_clean();
        }

        self::assertSame(1, $exit, 'an unreviewed command never runs');
        self::assertFileDoesNotExist($marker);
    }

    public function testTrustedPostCommitConfigRunsItsChecks(): void
    {
        $marker = $this->root . '/trusted.marker';
        $this->writeConfig('touch ' . escapeshellarg($marker));
        $cli = new GitHooksCli($this->root, $this->store());

        ob_start();
        try {
            self::assertSame(0, $cli->run(['trust']));
            self::assertSame(0, $cli->run(['post-commit']));
        } finally {
            ob_end_clean();
        }

        self::assertFileExists($marker);
    }

    public function testTheManagedWrapperSkipsProjectsWithoutPostCommitChecksAndNeverFails(): void
    {
        $wrapper = PackageResources::gitHooksRoot() . '/post-commit';
        self::assertTrue(is_executable($wrapper));
        $source = (string) file_get_contents($wrapper);

        self::assertStringContainsString("grep -q '\"post_commit\"' .agent-loop/githooks.json 2>/dev/null || exit 0", $source);
        self::assertStringContainsString('githooks post-commit" || true', $source);
        self::assertStringEndsWith("exit 0\n", $source);
    }

    private function writeConfig(string $command): void
    {
        file_put_contents($this->root . '/.agent-loop/githooks.json', json_encode([
            'post_commit' => ['checks' => [['name' => 'marker', 'command' => $command]]],
        ], JSON_THROW_ON_ERROR));
    }

    private function store(): HookConfigTrustStore
    {
        return new HookConfigTrustStore($this->root . '-trust/hook-trust.json');
    }
}
