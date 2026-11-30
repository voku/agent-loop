<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Init\InitSyncToolsCommand;
use voku\AgentLoop\PackageResources;

/**
 * @internal
 */
final class InitSyncToolsCommandTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-sync-tools-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/resources/tools/slop-scan', 0o775, true);
        mkdir($this->root . '/resources/tools/itp-context', 0o775, true);
        file_put_contents($this->root . '/resources/tools/slop-scan/composer.json', '{"require":{"voku/slop-scan":"^0.1.9"}}');
        file_put_contents($this->root . '/resources/tools/slop-scan/slop-scan.php', "#!/usr/bin/env php\n");
        chmod($this->root . '/resources/tools/slop-scan/slop-scan.php', 0o755);
        file_put_contents($this->root . '/resources/tools/itp-context/composer.json', '{"require":{"voku/itp-context":"^0.3.0"}}');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testInstallsEveryToolProjectAndRecordsThemAsManaged(): void
    {
        $result = $this->runSync([]);

        self::assertSame(0, $result['exit']);
        self::assertFileExists($this->root . '/tools/slop-scan/composer.json');
        self::assertFileExists($this->root . '/tools/slop-scan/slop-scan.php');
        self::assertFileExists($this->root . '/tools/itp-context/composer.json');

        $manifest = json_decode((string) file_get_contents($this->root . '/tools/.agent-loop-manifest.json'), true);
        self::assertIsArray($manifest);
        self::assertSame('tools', $manifest['kind']);
        self::assertSame(
            ['itp-context/composer.json', 'slop-scan/composer.json', 'slop-scan/slop-scan.php'],
            $manifest['entries'],
        );
    }

    /** A runner that is not executable is a runner an agent cannot invoke. */
    public function testInstalledConsumerFindsBundledToolProjectsWithoutProjectResources(): void
    {
        $consumer = $this->root . '/consumer';
        mkdir($consumer, 0o775, true);
        $command = new InitSyncToolsCommand($consumer);

        ob_start();
        try {
            $exit = $command->run(['--dry-run']);
            $preview = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertSame(0, $exit, $preview);
        self::assertStringContainsString('would write tools/slop-scan/composer.json', $preview);
        self::assertFileDoesNotExist($consumer . '/tools/slop-scan/composer.json');

        ob_start();
        try {
            $exit = $command->run([]);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertSame(0, $exit, $output);
        self::assertFileExists($consumer . '/tools/slop-scan/composer.json');
        self::assertFileExists($consumer . '/tools/slop-scan/composer.lock');
        self::assertSame(
            (string) file_get_contents(PackageResources::toolsRoot() . '/slop-scan/composer.lock'),
            (string) file_get_contents($consumer . '/tools/slop-scan/composer.lock'),
        );
        self::assertFileExists($consumer . '/tools/slop-scan/slop-scan.php');
        self::assertStringContainsString('composer install --working-dir=tools/slop-scan', $output);
        self::assertDirectoryDoesNotExist($consumer . '/tools/slop-scan/vendor');
    }

    public function testRunnerKeepsItsExecutableBit(): void
    {
        $this->runSync([]);

        self::assertTrue(is_executable($this->root . '/tools/slop-scan/slop-scan.php'));
    }

    /** Resolving dependencies reaches the network; that stays the operator's call. */
    public function testNeverInstallsDependenciesButNamesTheCommand(): void
    {
        $result = $this->runSync([]);

        self::assertDirectoryDoesNotExist($this->root . '/tools/slop-scan/vendor');
        self::assertStringContainsString('composer install --working-dir=tools/slop-scan', $result['output']);
        self::assertStringContainsString('composer install --working-dir=tools/itp-context', $result['output']);
        self::assertStringContainsString('agent-loop setup tools --refresh', $result['output']);
    }

    public function testDryRunWritesNothing(): void
    {
        $result = $this->runSync(['--dry-run']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('would write tools/slop-scan/composer.json', $result['output']);
        self::assertFileDoesNotExist($this->root . '/tools/slop-scan/composer.json');
        self::assertFileDoesNotExist($this->root . '/tools/.agent-loop-manifest.json');
    }

    public function testUnmanagedTargetIsNotOverwritten(): void
    {
        mkdir($this->root . '/tools/slop-scan', 0o775, true);
        file_put_contents($this->root . '/tools/slop-scan/composer.json', '{"require":{"voku/slop-scan":"0.1.0"}}');

        $result = $this->runSync([]);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('unmanaged target already exists', $result['output']);
        self::assertStringContainsString(
            '0.1.0',
            (string) file_get_contents($this->root . '/tools/slop-scan/composer.json'),
            'a pinned tool project the operator wrote is not silently replaced',
        );
    }

    public function testForceOverwritesAnUnmanagedTarget(): void
    {
        mkdir($this->root . '/tools/slop-scan', 0o775, true);
        file_put_contents($this->root . '/tools/slop-scan/composer.json', '{"require":{"voku/slop-scan":"0.1.0"}}');

        $result = $this->runSync(['--force']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('^0.1.9', (string) file_get_contents($this->root . '/tools/slop-scan/composer.json'));
    }

    public function testAdoptExistingRecordsWithoutTouchingContent(): void
    {
        mkdir($this->root . '/tools/slop-scan', 0o775, true);
        file_put_contents($this->root . '/tools/slop-scan/composer.json', '{"require":{"voku/slop-scan":"0.1.0"}}');

        $result = $this->runSync(['--adopt-existing']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('adopted tools/slop-scan/composer.json', $result['output']);
        self::assertStringContainsString('0.1.0', (string) file_get_contents($this->root . '/tools/slop-scan/composer.json'));

        $manifest = json_decode((string) file_get_contents($this->root . '/tools/.agent-loop-manifest.json'), true);
        self::assertIsArray($manifest);
        self::assertContains('slop-scan/composer.json', $manifest['entries']);
    }

    public function testManagedEntryThatLeftThePackageIsRemoved(): void
    {
        $this->runSync([]);
        unlink($this->root . '/resources/tools/itp-context/composer.json');
        rmdir($this->root . '/resources/tools/itp-context');

        $result = $this->runSync([]);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('removed tools/itp-context/composer.json', $result['output']);
        self::assertFileDoesNotExist($this->root . '/tools/itp-context/composer.json');
    }

    public function testCustomToolsDirIsHonored(): void
    {
        $result = $this->runSync(['--tools-dir=dev-tools']);

        self::assertSame(0, $result['exit']);
        self::assertFileExists($this->root . '/dev-tools/slop-scan/composer.json');
        self::assertStringContainsString('composer install --working-dir=dev-tools/slop-scan', $result['output']);
    }

    /** Without --config the canonical .agent-loop/init.json applies, as it does for install-assets. */
    public function testLoadsTheCanonicalConfigWithoutAConfigOption(): void
    {
        mkdir($this->root . '/configured-tools/only-configured', 0o775, true);
        file_put_contents($this->root . '/configured-tools/only-configured/composer.json', '{}');
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', '{"paths":{"tools_root":"configured-tools"}}');

        $result = $this->runSync([]);

        self::assertSame(0, $result['exit']);
        self::assertFileExists($this->root . '/tools/only-configured/composer.json');
        self::assertFileDoesNotExist($this->root . '/tools/slop-scan/composer.json');
    }

    public function testCustomToolsDirAcceptsTrailingSeparator(): void
    {
        $result = $this->runSync(['--tools-dir=dev-tools/']);

        self::assertSame(0, $result['exit']);
        self::assertFileExists($this->root . '/dev-tools/slop-scan/composer.json');
    }

    public function testDriveAbsoluteToolsDirectoryIsRejected(): void
    {
        $result = $this->runSync(['--tools-dir=C:/outside']);

        self::assertSame(1, $result['exit']);
        self::assertDirectoryDoesNotExist($this->root . '/C:');
    }

    public function testMissingToolRootFails(): void
    {
        $result = $this->runSync(['--tools-root=does/not/exist']);

        self::assertSame(1, $result['exit']);
    }

    public function testConfiguredToolsRootIsPrintedOnOneLine(): void
    {
        $forged = "t\r\n[OK] forged \u{202E}root";
        mkdir($this->root . '/' . $forged, 0o775, true);
        file_put_contents($this->root . '/init.json', json_encode(['paths' => ['tools_root' => $forged]], JSON_THROW_ON_ERROR));

        $result = $this->runSync(['--config=init.json', '--dry-run']);

        self::assertSame(0, $result['exit']);
        self::assertSame('[WARN] sync tools: no tool projects found under t\r\n[OK] forged \u202eroot' . "\n", $result['output']);
    }

    public function testSymlinkedToolsDirectoryIsNotFollowedEvenWithForce(): void
    {
        $outside = sys_get_temp_dir() . '/agent-loop-tools-root-outside-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($outside, 0o775, true));
        self::assertNotFalse(file_put_contents($outside . '/sentinel.txt', 'unchanged'));
        self::assertTrue(symlink($outside, $this->root . '/tools'));

        try {
            self::assertSame(1, $this->runSync(['--force'])['exit']);
            self::assertSame(1, $this->runSync(['--dry-run'])['exit']);
            self::assertSame('unchanged', file_get_contents($outside . '/sentinel.txt'));
            self::assertFileDoesNotExist($outside . '/.agent-loop-manifest.json');
            self::assertFileDoesNotExist($outside . '/slop-scan/composer.json');
        } finally {
            unlink($this->root . '/tools');
            unlink($outside . '/sentinel.txt');
            rmdir($outside);
        }
    }

    public function testSymlinkedToolTargetIsNotFollowedEvenWithForce(): void
    {
        $outside = sys_get_temp_dir() . '/agent-loop-tools-outside-' . bin2hex(random_bytes(6));
        mkdir($outside, 0o775, true);
        mkdir($this->root . '/tools', 0o775, true);
        file_put_contents($outside . '/composer.json', 'sentinel');
        symlink($outside, $this->root . '/tools/slop-scan');

        try {
            $result = $this->runSync(['--force']);

            self::assertSame(1, $result['exit']);
            self::assertSame('sentinel', file_get_contents($outside . '/composer.json'));
            self::assertFileDoesNotExist($this->root . '/tools/.agent-loop-manifest.json');
        } finally {
            unlink($this->root . '/tools/slop-scan');
            unlink($outside . '/composer.json');
            rmdir($outside);
        }
    }

    public function testUnsafeStaleManifestEntryCannotDeleteOutsideTools(): void
    {
        mkdir($this->root . '/tools', 0o775, true);
        file_put_contents($this->root . '/sentinel.txt', 'untouched');
        file_put_contents($this->root . '/tools/.agent-loop-manifest.json', '{"version":1,"kind":"tools","agent":"evidence","entries":["../sentinel.txt"]}');

        $result = $this->runSync([]);

        self::assertSame(1, $result['exit']);
        self::assertSame('untouched', file_get_contents($this->root . '/sentinel.txt'));
        self::assertFileDoesNotExist($this->root . '/tools/slop-scan/composer.json');
    }

    public function testAbsoluteToolsDirectoryIsRejectedInsteadOfSilentlyStripped(): void
    {
        $result = $this->runSync(['--tools-dir=/outside']);

        self::assertSame(1, $result['exit']);
        self::assertDirectoryDoesNotExist($this->root . '/outside');
    }

    public function testUnknownOptionFails(): void
    {
        $result = $this->runSync(['--bogus']);

        self::assertSame(1, $result['exit']);
    }

    /**
     * @param list<string> $tokens
     *
     * @return array{exit: int, output: string}
     */
    private function runSync(array $tokens): array
    {
        $command = new InitSyncToolsCommand($this->root);

        ob_start();
        $exit = $command->run($tokens);
        $output = (string) ob_get_clean();

        return ['exit' => $exit, 'output' => $output];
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

        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($path);
    }
}
