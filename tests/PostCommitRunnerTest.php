<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\GitHooks\GitHookConfig;
use voku\AgentLoop\GitHooks\GitHooksCli;
use voku\AgentLoop\GitHooks\HookConfigTrustStore;
use voku\AgentLoop\GitHooks\PostCommitRunner;

/**
 * post_commit checks (issue #1236): run once after the commit, reported only, never a failing exit, and behind the
 * same trust gate as pre-commit checks because they run commands from the same file.
 *
 * @internal
 */
final class PostCommitRunnerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-post-commit-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/.agent-loop', 0o775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
        exec('rm -rf ' . escapeshellarg($this->root . '-trust'));
    }

    public function testEveryCheckRunsOnceAndAFailureIsReportedWithoutAFailingExit(): void
    {
        $config = GitHookConfig::fromArray(['post_commit' => ['checks' => [
            ['name' => 'objects readable', 'command' => 'check-objects'],
            ['name' => 'disk space', 'command' => 'check-disk'],
            ['name' => 'lint', 'type' => 'php-lint'],
        ]]]);
        $ran = [];
        $runner = static function (string $command) use (&$ran): int {
            $ran[] = $command;

            return $command === 'check-disk' ? 3 : 0;
        };

        ob_start();
        $exit = (new PostCommitRunner($this->root, $config->postCommitChecks(), $runner))->run();
        $output = (string) ob_get_clean();

        self::assertSame(0, $exit);
        self::assertSame(['check-objects', 'check-disk'], $ran, 'each command check runs exactly once; the per-file check is not run');
        self::assertStringContainsString('post-commit: objects readable ok', $output);
        self::assertStringContainsString('post-commit: disk space failed (exit 3)', $output);
        self::assertStringContainsString('post-commit: lint skipped', $output);
        self::assertStringContainsString('the commit was already written; 1 check(s) reported a problem', $output);
    }

    public function testPostCommitChecksAreParsedSeparatelyFromPreCommitChecks(): void
    {
        $config = GitHookConfig::fromArray([
            'pre_commit' => ['checks' => [['name' => 'pre', 'command' => 'pre-cmd']]],
            'post_commit' => ['checks' => [['name' => 'post', 'command' => 'post-cmd']]],
        ]);

        self::assertSame(['pre-cmd'], array_column($config->checks, 'command'));
        self::assertSame(['post-cmd'], array_column($config->postCommitChecks(), 'command'));
        self::assertSame([], GitHookConfig::fromArray([])->postCommitChecks());
    }

    public function testUntrustedPostCommitChecksDoNotRunAndStillExitZero(): void
    {
        $marker = $this->root . '/untrusted.marker';
        $this->writeConfig(['post_commit' => ['checks' => [['name' => 'marker', 'command' => 'touch ' . escapeshellarg($marker)]]]]);

        $exit = $this->cli()->run(['post-commit']);

        self::assertSame(0, $exit);
        self::assertFileDoesNotExist($marker, 'post_commit checks sit behind the hook-config trust gate');
    }

    public function testTrustedPostCommitChecksRunAndAFailingCheckStillExitsZero(): void
    {
        $marker = $this->root . '/trusted.marker';
        $this->writeConfig(['post_commit' => ['checks' => [
            ['name' => 'marker', 'command' => 'touch ' . escapeshellarg($marker)],
            ['name' => 'broken', 'command' => 'exit 7'],
        ]]]);
        $cli = $this->cli();

        ob_start();
        try {
            self::assertSame(0, $cli->run(['trust']));
            $exit = $cli->run(['post-commit']);
        } finally {
            $output = (string) ob_get_clean();
        }

        self::assertSame(0, $exit);
        self::assertFileExists($marker);
        self::assertStringContainsString('post-commit: broken failed (exit 7)', $output);
    }

    public function testUntrustedPostCommitOnlyChecksNeverBlockThePreCommitHook(): void
    {
        $this->writeConfig(['post_commit' => ['checks' => [['name' => 'post', 'command' => 'true']]]]);

        ob_start();
        try {
            $exit = $this->cli()->run(['pre-commit']);
        } finally {
            ob_end_clean();
        }

        self::assertSame(0, $exit, 'pre-commit only asserts trust for the pre_commit checks it runs');
    }

    public function testAnInvalidPostCommitEntryChangesNoOtherHookAndIsReportedAsNotRun(): void
    {
        $marker = $this->root . '/pre.marker';
        $this->writeConfig([
            'pre_commit' => ['checks' => [['name' => 'pre', 'command' => 'touch ' . escapeshellarg($marker)]]],
            'post_commit' => ['checks' => [['type' => 'bogus'], ['name' => 'no command']]],
        ]);
        $config = GitHookConfig::load($this->root);
        self::assertSame(['pre'], array_column($config->checks, 'name'), 'pre_commit parsing ignores post_commit entries');

        $cli = $this->cli();
        ob_start();
        try {
            self::assertSame(0, $cli->run(['trust']));
            $postExit = $cli->run(['post-commit']);
        } finally {
            ob_end_clean();
        }

        self::assertSame(0, $postExit, 'an invalid post_commit entry is reported as not run, never a failing exit');
        $this->expectException(\InvalidArgumentException::class);
        $config->postCommitChecks();
    }

    public function testWithoutPostCommitChecksTheCommandIsANoOp(): void
    {
        ob_start();
        $exit = $this->cli()->run(['post-commit']);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exit);
        self::assertSame('', $output);
    }

    public function testTheBundledWrapperIsExecutableAndAlwaysExitsZero(): void
    {
        $wrapper = dirname(__DIR__) . '/resources/githooks/post-commit';

        self::assertTrue(is_executable($wrapper));
        $source = (string) file_get_contents($wrapper);
        self::assertStringContainsString('githooks post-commit', $source);
        self::assertStringEndsWith("exit 0\n", $source);
        exec('bash -n ' . escapeshellarg($wrapper), $_output, $syntax);
        self::assertSame(0, $syntax);
    }

    /** @param array<string, mixed> $config */
    private function writeConfig(array $config): void
    {
        file_put_contents($this->root . '/.agent-loop/githooks.json', json_encode($config, JSON_THROW_ON_ERROR));
    }

    private function cli(): GitHooksCli
    {
        return new GitHooksCli($this->root, new HookConfigTrustStore($this->root . '-trust/hook-trust.json'));
    }
}
