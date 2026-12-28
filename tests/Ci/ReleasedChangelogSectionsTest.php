<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Ci;

use PHPUnit\Framework\TestCase;

/** @internal */
final class ReleasedChangelogSectionsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/released-changelog-' . bin2hex(random_bytes(6));
        mkdir($this->root);
        $this->git('init', '-q');
        $this->git('config', 'user.email', 'test@example.invalid');
        $this->git('config', 'user.name', 'Test');
        $this->write("## [Unreleased]\n\n## [1.1.0] - 2026-01-02\n\n### Fixed\n\n- released fix\n\n## [1.0.0] - 2026-01-01\n\n- first\n");
        $this->git('add', 'CHANGELOG.md');
        $this->git('commit', '-q', '-m', 'release 1.1.0');
        $this->git('tag', '1.1.0');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testAnEntryUnderUnreleasedPasses(): void
    {
        $this->write("## [Unreleased]\n\n### Added\n\n- new thing\n\n## [1.1.0] - 2026-01-02\n\n### Fixed\n\n- released fix\n\n## [1.0.0] - 2026-01-01\n\n- first\n");

        self::assertSame(0, $this->runGuard());
    }

    public function testAnUntaggedReleasePrepSectionPasses(): void
    {
        $this->write("## [Unreleased]\n\n## [1.2.0] - 2026-01-03\n\n- prepared\n\n## [1.1.0] - 2026-01-02\n\n### Fixed\n\n- released fix\n\n## [1.0.0] - 2026-01-01\n\n- first\n");

        self::assertSame(0, $this->runGuard());
    }

    public function testAnEntryMergedIntoTheReleasedSectionFails(): void
    {
        $this->write("## [Unreleased]\n\n## [1.1.0] - 2026-01-02\n\n### Fixed\n\n- released fix\n- merged after the tag\n\n## [1.0.0] - 2026-01-01\n\n- first\n");

        self::assertSame(1, $this->runGuard());
    }

    public function testAChangeToAnOlderReleasedSectionFails(): void
    {
        $this->write("## [Unreleased]\n\n## [1.1.0] - 2026-01-02\n\n### Fixed\n\n- released fix\n\n## [1.0.0] - 2026-01-01\n\n- first, edited\n");

        self::assertSame(1, $this->runGuard());
    }

    /** Main cut 1.2.0, the tag is not there yet, and merging main put the entry of the branch into the new section. */
    public function testAnEntryMergedIntoASectionThatOnlyMainHasReleasedFails(): void
    {
        $older = "## [1.1.0] - 2026-01-02\n\n### Fixed\n\n- released fix\n\n## [1.0.0] - 2026-01-01\n\n- first\n";
        $main = "## [Unreleased]\n\n## [1.2.0] - 2026-01-03\n\n- on main\n\n" . $older;
        $this->write($main);
        $this->git('commit', '-qam', 'release 1.2.0');
        $this->git('update-ref', 'refs/remotes/origin/main', 'HEAD');
        self::assertSame(0, $this->runGuard());

        $this->write(str_replace("- on main\n", "- on main\n- entry of the branch\n", $main));
        self::assertSame(1, $this->runGuard());

        // Before the tag, main can still correct the section, and a branch can lack its newest entries.
        foreach (['- on main, corrected', ''] as $line) {
            $this->write(str_replace('- on main', $line, $main));
            self::assertSame(0, $this->runGuard());
        }

        $this->write(str_replace("## [Unreleased]\n", "## [Unreleased]\n\n- entry of the branch\n", $main));
        self::assertSame(0, $this->runGuard());

        // The tagged section below stays compared with its tag, also when main has the same wrong text.
        $this->write(str_replace('- released fix', '- released fix, edited', $main));
        self::assertSame(1, $this->runGuard());
        $this->git('commit', '-qam', 'edit a released section');
        $this->git('update-ref', 'refs/remotes/origin/main', 'HEAD');
        self::assertSame(1, $this->runGuard());
    }

    private function runGuard(): int
    {
        $exitCode = 0;
        $output = [];
        exec(
            escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/tools/verify-released-changelog.php')
                . ' ' . escapeshellarg($this->root) . ' 2>&1',
            $output,
            $exitCode,
        );

        return $exitCode;
    }

    private function write(string $content): void
    {
        file_put_contents($this->root . '/CHANGELOG.md', $content);
    }

    private function git(string ...$args): void
    {
        $command = 'git -C ' . escapeshellarg($this->root);
        foreach ($args as $arg) {
            $command .= ' ' . escapeshellarg($arg);
        }
        exec($command . ' 2>&1', $output, $exitCode);
        self::assertSame(0, $exitCode, implode("\n", $output));
    }
}
