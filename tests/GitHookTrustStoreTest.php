<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\GitHooks\HookConfigTrustStore;

final class GitHookTrustStoreTest extends TestCase
{
    private string $root;

    private string $storePath;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-hook-trust-' . bin2hex(random_bytes(6));
        $this->storePath = $this->root . '-external/hook-trust.json';
        mkdir($this->root . '/.agent-loop', 0o700, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
        $this->removeDirectory(dirname($this->storePath));
    }

    public function testExplicitTrustStoresDigestOutsideCheckoutAndAcceptsExactBytes(): void
    {
        $configPath = $this->writeConfig('{"pre_commit":{"checks":[{"command":"true"}]}}');
        $content = (string) file_get_contents($configPath);
        $store = new HookConfigTrustStore($this->storePath);

        self::assertSame(hash('sha256', $content), $store->trust($this->root, $configPath));
        self::assertFileExists($this->storePath);
        self::assertStringStartsNotWith($this->root . '/', $this->storePath);
        $store->assertTrusted($this->root, $configPath, $content);
    }

    public function testMissingTrustIsRefused(): void
    {
        $configPath = $this->writeConfig('{"pre_commit":{"checks":[{"command":"true"}]}}');

        try {
            (new HookConfigTrustStore($this->storePath))->assertTrusted(
                $this->root,
                $configPath,
                (string) file_get_contents($configPath),
            );
            self::fail('A missing trust record must be refused.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('not trusted', strtolower($exception->getMessage()));
        }
    }

    public function testChangedConfigBytesAreRefusedAfterTrust(): void
    {
        $configPath = $this->writeConfig('{"pre_commit":{"checks":[{"command":"true"}]}}');
        $store = new HookConfigTrustStore($this->storePath);
        $store->trust($this->root, $configPath);

        try {
            $store->assertTrusted($this->root, $configPath, '{"pre_commit":{"checks":[{"command":"false"}]}}');
            self::fail('Changed config bytes must be refused.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('changed', strtolower($exception->getMessage()));
        }
    }

    public function testRefusalsNameTheDigestsAndThatUncommittedBytesHaveNoCommit(): void
    {
        $trusted = '{"pre_commit":{"checks":[{"command":"true"}]}}';
        $changed = '{"pre_commit":{"checks":[{"command":"false"}]}}';
        $configPath = $this->writeConfig($trusted);
        $store = new HookConfigTrustStore($this->storePath);

        $this->assertRefused(fn () => $store->assertTrusted($this->root, $configPath, $trusted), [
            'current sha256:' . hash('sha256', $trusted),
            '--expect-sha256=' . hash('sha256', $trusted),
        ]);

        $store->trust($this->root, $configPath);
        $this->assertRefused(fn () => $store->assertTrusted($this->root, $configPath, $changed), [
            '.agent-loop/githooks.json',
            'trusted sha256:' . hash('sha256', $trusted),
            'current sha256:' . hash('sha256', $changed),
            '--expect-sha256=' . hash('sha256', $changed),
            'Git did not attribute the current bytes to a commit',
        ]);
    }

    public function testAChangedConfigThatEqualsHeadNamesTheCommitThatChangedIt(): void
    {
        $this->git('init', '-q');
        $configPath = $this->writeConfig('{"pre_commit":{"checks":[{"command":"true"}]}}');
        $this->git('add', '.agent-loop/githooks.json');
        $this->git('commit', '-q', '-m', 'first');
        $store = new HookConfigTrustStore($this->storePath);
        $store->trust($this->root, $configPath);

        $changed = '{"pre_commit":{"checks":[{"command":"false"}]}}';
        $this->writeConfig($changed);
        $this->git('commit', '-q', '-am', 'change hook config');
        $this->git('commit', '-q', '--allow-empty', '-m', 'unrelated later commit');
        $introducing = trim($this->git('rev-parse', 'HEAD~1'));

        $this->assertRefused(
            fn () => $store->assertTrusted($this->root, $configPath, $changed),
            ['the current bytes are from commit ' . $introducing],
        );

        $edited = '{"pre_commit":{"checks":[{"command":"echo"}]}}';
        $this->writeConfig($edited);
        $this->assertRefused(
            fn () => $store->assertTrusted($this->root, $configPath, $edited),
            ['Git did not attribute the current bytes to a commit'],
            [$introducing],
        );
    }

    public function testAnUntrackedFileAtADeletedPathIsNotAttributedToTheDeletingCommit(): void
    {
        $this->git('init', '-q');
        $configPath = $this->writeConfig('{"pre_commit":{"checks":[{"command":"true"}]}}');
        $this->git('add', '.agent-loop/githooks.json');
        $this->git('commit', '-q', '-m', 'add hook config');
        $store = new HookConfigTrustStore($this->storePath);
        $store->trust($this->root, $configPath);
        $this->git('rm', '-q', '.agent-loop/githooks.json');
        $this->git('commit', '-q', '-m', 'delete hook config');
        $deleting = trim($this->git('rev-parse', 'HEAD'));

        $recreated = '{"pre_commit":{"checks":[{"command":"false"}]}}';
        $this->writeConfig($recreated);
        $this->assertRefused(
            fn () => $store->assertTrusted($this->root, $configPath, $recreated),
            ['Git did not attribute the current bytes to a commit'],
            [$deleting],
        );
    }

    public function testBytesThatMatchHeadOnlyAfterLineEndingNormalisationAreNotFromACommit(): void
    {
        $this->git('init', '-q');
        file_put_contents($this->root . '/.gitattributes', "*.json text eol=lf\n");
        $configPath = $this->writeConfig("{\"pre_commit\":{\"checks\":[]}}\n");
        $this->git('add', '.gitattributes', '.agent-loop/githooks.json');
        $this->git('commit', '-q', '-m', 'add hook config');
        $store = new HookConfigTrustStore($this->storePath);
        $store->trust($this->root, $configPath);
        $committed = trim($this->git('rev-parse', 'HEAD'));

        $crlf = "{\"pre_commit\":{\"checks\":[]}}\r\n";
        $this->writeConfig($crlf);
        $this->assertRefused(
            fn () => $store->assertTrusted($this->root, $configPath, $crlf),
            ['Git did not attribute the current bytes to a commit'],
            [$committed],
        );
    }

    public function testAGlobCharacterNameIsNotAttributedToACommitOfAMatchingPath(): void
    {
        $this->git('init', '-q');
        $configPath = $this->root . '/.agent-loop/g[1].json';
        file_put_contents($configPath, '{"pre_commit":{"checks":[]}}');
        file_put_contents($this->root . '/.agent-loop/g1.json', 'one');
        $this->git('add', '.agent-loop');
        $this->git('commit', '-q', '-m', 'add both');
        $introducing = trim($this->git('rev-parse', 'HEAD'));
        file_put_contents($this->root . '/.agent-loop/g1.json', 'two');
        $this->git('commit', '-q', '-am', 'change only g1.json');
        $later = trim($this->git('rev-parse', 'HEAD'));

        $store = new HookConfigTrustStore($this->storePath);
        $this->assertRefused(
            fn () => $store->assertTrusted($this->root, $configPath, '{"pre_commit":{"checks":[]}}'),
            ['the current bytes are from commit ' . $introducing],
            [$later],
        );
    }

    public function testTheCheckedBytesNotTheFileOnDiskDecideTheCommit(): void
    {
        $this->git('init', '-q');
        $committed = '{"pre_commit":{"checks":[]}}';
        $configPath = $this->writeConfig($committed);
        $this->git('add', '.agent-loop/githooks.json');
        $this->git('commit', '-q', '-m', 'add hook config');
        $commit = trim($this->git('rev-parse', 'HEAD'));
        $store = new HookConfigTrustStore($this->storePath);

        // The file on disk still equals HEAD, but the bytes being checked do not.
        $this->assertRefused(
            fn () => $store->assertTrusted($this->root, $configPath, '{"pre_commit":{"checks":[{"command":"false"}]}}'),
            ['Git did not attribute the current bytes to a commit'],
            [$commit],
        );
    }

    public function testTheSuggestedCommandQuotesAConfigPathThatNeedsIt(): void
    {
        $configPath = $this->root . "/.agent-loop/hook's config.json";
        file_put_contents($configPath, '{"pre_commit":{"checks":[]}}');
        $plain = $this->writeConfig('{"pre_commit":{"checks":[]}}');
        $store = new HookConfigTrustStore($this->storePath);

        $this->assertRefused(
            fn () => $store->assertTrusted($this->root, $configPath, '{"pre_commit":{"checks":[]}}'),
            ["--config='.agent-loop/hook'\''s config.json' --expect-sha256="],
        );
        $this->assertRefused(
            fn () => $store->assertTrusted($this->root, $plain, '{"pre_commit":{"checks":[]}}'),
            ['--config=.agent-loop/githooks.json --expect-sha256='],
        );
    }

    public function testExpectedDigestTrustsOnlyTheReviewedBytes(): void
    {
        $content = '{"pre_commit":{"checks":[{"command":"true"}]}}';
        $configPath = $this->writeConfig($content);
        $store = new HookConfigTrustStore($this->storePath);
        $other = hash('sha256', 'other bytes');

        $this->assertRefused(fn () => $store->trust($this->root, $configPath, 'sha256:' . $other), [
            'expected sha256:' . $other,
            'current sha256:' . hash('sha256', $content),
        ]);
        self::assertFileDoesNotExist($this->storePath, 'A refused re-trust must record nothing.');
        $this->assertRefused(fn () => $store->trust($this->root, $configPath, 'not-a-digest'), ['64 hex characters', 'current sha256:' . hash('sha256', $content)]);
        self::assertFileDoesNotExist($this->storePath);

        self::assertSame(hash('sha256', $content), $store->trust($this->root, $configPath, strtoupper(hash('sha256', $content))));
        $store->assertTrusted($this->root, $configPath, $content);

        $before = (string) file_get_contents($this->storePath);
        $this->writeConfig('{"pre_commit":{"checks":[{"command":"false"}]}}');
        $this->assertRefused(fn () => $store->trust($this->root, $configPath, hash('sha256', $content)), ['does not have the expected bytes']);
        self::assertSame($before, (string) file_get_contents($this->storePath), 'A refused re-trust must keep the earlier record.');
    }

    public function testTrustIsScopedToCanonicalRepository(): void
    {
        $configPath = $this->writeConfig('{"pre_commit":{"checks":[{"command":"true"}]}}');
        $otherRoot = $this->root . '-other';
        mkdir($otherRoot . '/.agent-loop', 0o700, true);
        $otherConfig = $otherRoot . '/.agent-loop/githooks.json';
        file_put_contents($otherConfig, (string) file_get_contents($configPath));
        $store = new HookConfigTrustStore($this->storePath);
        $store->trust($this->root, $configPath);

        try {
            $store->assertTrusted($otherRoot, $otherConfig, (string) file_get_contents($otherConfig));
            self::fail('A trust record for another repository must not be accepted.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('not trusted', strtolower($exception->getMessage()));
        } finally {
            $this->removeDirectory($otherRoot);
        }
    }

    public function testTrustStoreInsideCheckoutIsRefused(): void
    {
        $configPath = $this->writeConfig('{"pre_commit":{"checks":[{"command":"true"}]}}');

        try {
            (new HookConfigTrustStore($this->root . '/.agent-loop/hook-trust.json'))->trust($this->root, $configPath);
            self::fail('Trust data must not be stored inside the checkout.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('outside', strtolower($exception->getMessage()));
        }
    }

    public function testSymlinkedStoreAncestorIntoCheckoutIsRefusedBeforeCreatingDirectories(): void
    {
        $configPath = $this->writeConfig('{"pre_commit":{"checks":[{"command":"true"}]}}');
        $outsideLink = $this->root . '-store-parent-link';
        $nestedDirectory = $this->root . '/.agent-loop/nested-store';
        if (!@symlink($this->root . '/.agent-loop', $outsideLink)) {
            self::markTestSkipped('symlink() is not available.');
        }

        try {
            try {
                (new HookConfigTrustStore($outsideLink . '/nested-store/hook-trust.json'))->trust($this->root, $configPath);
                self::fail('A trust-store path that resolves inside the checkout must be refused.');
            } catch (RuntimeException) {
                // Refusal is expected; the important property is that resolution has no filesystem side effect.
            }

            self::assertFalse(is_dir($nestedDirectory), 'The rejected path must not create a directory inside the checkout.');
        } finally {
            if (is_link($outsideLink)) {
                unlink($outsideLink);
            }
        }
    }

    public function testSymlinkedConfigIsRefused(): void
    {
        $outside = $this->root . '-outside.json';
        file_put_contents($outside, '{"pre_commit":{"checks":[{"command":"true"}]}}');
        $link = $this->root . '/.agent-loop/githooks.json';
        if (!@symlink($outside, $link)) {
            unlink($outside);
            self::markTestSkipped('symlink() is not available.');
        }

        try {
            (new HookConfigTrustStore($this->storePath))->trust($this->root, $link);
            self::fail('A symlinked hook config must not be trusted.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('symlink', strtolower($exception->getMessage()));
        } finally {
            if (is_link($link)) {
                unlink($link);
            }
            unlink($outside);
        }
    }

    public function testSymlinkedTrustStoreIsRefused(): void
    {
        $configPath = $this->writeConfig('{"pre_commit":{"checks":[{"command":"true"}]}}');
        $outside = $this->root . '-external-target.json';
        mkdir(dirname($this->storePath), 0o700, true);
        file_put_contents($outside, '{"schema_version":"1.0","repositories":[]}');
        if (!@symlink($outside, $this->storePath)) {
            unlink($outside);
            self::markTestSkipped('symlink() is not available.');
        }

        try {
            (new HookConfigTrustStore($this->storePath))->trust($this->root, $configPath);
            self::fail('A symlinked external trust store must be refused.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('symlink', strtolower($exception->getMessage()));
        } finally {
            if (is_link($this->storePath)) {
                unlink($this->storePath);
            }
            unlink($outside);
        }
    }

    public function testGroupOrWorldWritableTrustStoreFileIsRefused(): void
    {
        $configPath = $this->writeConfig('{"pre_commit":{"checks":[{"command":"true"}]}}');
        $content = (string) file_get_contents($configPath);
        $store = new HookConfigTrustStore($this->storePath);
        $store->trust($this->root, $configPath);
        self::assertTrue(chmod($this->storePath, 0660));

        try {
            $store->assertTrusted($this->root, $configPath, $content);
            self::fail('A group-writable trust record must be refused.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('writable by other users', strtolower($exception->getMessage()));
        }
    }

    public function testUnsafeExistingTrustDirectoryIsRejectedWithoutChangingItsPermissions(): void
    {
        $configPath = $this->writeConfig('{"pre_commit":{"checks":[{"command":"true"}]}}');
        $directory = $this->root . '-unsafe-store-directory';
        mkdir($directory, 0o700, true);
        self::assertTrue(chmod($directory, 0777));
        $permissionsBefore = fileperms($directory) & 0777;

        try {
            (new HookConfigTrustStore($directory . '/hook-trust.json'))->trust($this->root, $configPath);
            self::fail('An unsafe existing trust directory must be rejected.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('writable by other users', strtolower($exception->getMessage()));
        }

        self::assertSame($permissionsBefore, fileperms($directory) & 0777);
        $this->removeDirectory($directory);
    }

    public function testTrustStoreDirectoryOwnedByAnotherUserIsRefused(): void
    {
        if (!is_dir('/etc') || !is_file('/etc/passwd')) {
            self::markTestSkipped('A stable system-owned directory is not available.');
        }
        $effectiveUserId = $this->currentEffectiveUserId();
        if ($effectiveUserId === null || fileowner('/etc') === $effectiveUserId) {
            self::markTestSkipped('The test cannot distinguish another directory owner from the current user.');
        }

        $configPath = $this->writeConfig('{"pre_commit":{"checks":[{"command":"true"}]}}');
        $content = (string) file_get_contents($configPath);

        try {
            (new HookConfigTrustStore('/etc/passwd'))->assertTrusted($this->root, $configPath, $content);
            self::fail('A trust directory owned by another user must be refused.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('not owned by the current user', strtolower($exception->getMessage()));
        }
    }

    private function currentEffectiveUserId(): ?int
    {
        if (function_exists('posix_geteuid')) {
            return posix_geteuid();
        }
        if (PHP_OS_FAMILY !== 'Linux') {
            return null;
        }

        $status = @file_get_contents('/proc/self/status');
        if (!is_string($status) || preg_match('/^Uid:\\s+\\d+\\s+(\\d+)/m', $status, $matches) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    /**
     * @param callable(): mixed $action
     * @param list<string> $contains
     * @param list<string> $absent
     */
    private function assertRefused(callable $action, array $contains = [], array $absent = []): void
    {
        try {
            $action();
        } catch (RuntimeException $exception) {
            foreach ($contains as $fragment) {
                self::assertStringContainsString($fragment, $exception->getMessage());
            }
            foreach ($absent as $fragment) {
                self::assertStringNotContainsString($fragment, $exception->getMessage());
            }

            return;
        }
        self::fail('Expected a refusal.');
    }

    private function git(string ...$arguments): string
    {
        $command = ['git', '-C', $this->root, '-c', 'user.name=Test', '-c', 'user.email=test@example.invalid', '-c', 'core.hooksPath=/dev/null', '-c', 'commit.gpgsign=false', ...array_values($arguments)];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), implode(' ', $arguments) . ': ' . $stderr);

        return $stdout;
    }

    private function writeConfig(string $content): string
    {
        $path = $this->root . '/.agent-loop/githooks.json';
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o700, true);
        }
        file_put_contents($path, $content);

        return $path;
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path) || is_link($path)) {
            if (is_link($path)) {
                unlink($path);
            }

            return;
        }

        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            $child = $path . '/' . $entry;
            if (is_link($child) || is_file($child)) {
                unlink($child);
            } elseif (is_dir($child)) {
                $this->removeDirectory($child);
            }
        }

        rmdir($path);
    }
}
