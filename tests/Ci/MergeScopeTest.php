<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Ci;

use PHPUnit\Framework\TestCase;

/**
 * tools/verify-merge-scope.php: a merge into a branch must not drop target work that the
 * branch's own commits never touched (#1497, #1533).
 *
 * @internal
 */
final class MergeScopeTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/merge-scope-' . bin2hex(random_bytes(6));
        mkdir($this->root);
        $this->git('init', '-q', '-b', 'main');
        $this->git('config', 'user.email', 'test@example.invalid');
        $this->git('config', 'user.name', 'Test');
        $this->commit(['feature.php' => "<?php // v1\n", 'other.php' => "<?php // other v1\n"], 'base');
        $this->git('checkout', '-q', '-b', 'branch');
        $this->commit(['scoped.php' => "<?php // branch work\n"], 'branch work');
        $this->git('checkout', '-q', 'main');
        $this->commit(['feature.php' => "<?php // v2 from the target\n"], 'target work');
        $this->git('checkout', '-q', 'branch');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testABranchThatMergesTheTargetCleanlyPasses(): void
    {
        $this->git('merge', '-q', '--no-edit', 'main');

        [$exit, $output] = $this->runGuard();

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('drops no target work', $output);
    }

    public function testAMergeThatPutsTargetWorkBackToAnEarlierVersionFails(): void
    {
        $this->git('merge', '-q', '--no-commit', 'main');
        file_put_contents($this->root . '/feature.php', "<?php // v1\n");
        $this->git('add', 'feature.php');
        $this->git('commit', '-q', '--no-edit');

        [$exit, $output] = $this->runGuard();

        self::assertSame(1, $exit, $output);
        self::assertStringContainsString('feature.php (back to the version from', $output);
    }

    public function testAMergeThatDeletesATargetFileFails(): void
    {
        $this->git('merge', '-q', '--no-commit', 'main');
        $this->git('rm', '-q', 'other.php');
        $this->git('commit', '-q', '--no-edit');

        [$exit, $output] = $this->runGuard();

        self::assertSame(1, $exit, $output);
        self::assertStringContainsString('other.php (deleted)', $output);
    }

    public function testANewAdaptationInsideAMergeIsListedForReviewButPasses(): void
    {
        $this->git('merge', '-q', '--no-commit', 'main');
        file_put_contents($this->root . '/feature.php', "<?php // v2 from the target, adapted to the branch\n");
        $this->git('add', 'feature.php');
        $this->git('commit', '-q', '--no-edit');

        [$exit, $output] = $this->runGuard();

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString("review them:\n  feature.php", $output);
    }

    public function testAMissingTargetIsAUsageError(): void
    {
        $exitCode = 0;
        $output = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->tool()) . ' 2>&1', $output, $exitCode);

        self::assertSame(2, $exitCode);
    }

    /** @return array{0: int, 1: string} */
    private function runGuard(): array
    {
        $exitCode = 0;
        $output = [];
        exec(
            escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->tool()) . ' main HEAD ' . escapeshellarg($this->root) . ' 2>&1',
            $output,
            $exitCode,
        );

        return [$exitCode, implode("\n", $output)];
    }

    private function tool(): string
    {
        return dirname(__DIR__, 2) . '/tools/verify-merge-scope.php';
    }

    /** @param array<string, string> $files */
    private function commit(array $files, string $message): void
    {
        foreach ($files as $path => $content) {
            file_put_contents($this->root . '/' . $path, $content);
            $this->git('add', $path);
        }
        $this->git('commit', '-q', '-m', $message);
    }

    private function git(string ...$args): void
    {
        $exitCode = 0;
        $output = [];
        exec('git -C ' . escapeshellarg($this->root) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $output, $exitCode);
        self::assertSame(0, $exitCode, implode("\n", $output));
    }
}
