<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class GitHooksExecutablePathTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-hook-bin-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);
        exec('git -C ' . escapeshellarg($this->root) . ' init --quiet 2>/dev/null');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testRootPackageBinaryIsUsedWhenComposerWrapperIsAbsent(): void
    {
        $binary = $this->root . '/bin/agent-loop';
        mkdir(dirname($binary), 0o775, true);
        file_put_contents($binary, "#!/usr/bin/env php\n");
        chmod($binary, 0o755);

        self::assertSame($binary, $this->resolvedBin());
    }

    public function testComposerWrapperIsPreferredWhenBothBinariesExist(): void
    {
        $packageBinary = $this->root . '/bin/agent-loop';
        $composerBinary = $this->root . '/vendor/bin/agent-loop';
        mkdir(dirname($packageBinary), 0o775, true);
        mkdir(dirname($composerBinary), 0o775, true);
        file_put_contents($packageBinary, "#!/usr/bin/env php\n");
        file_put_contents($composerBinary, "#!/usr/bin/env php\n");
        chmod($packageBinary, 0o755);
        chmod($composerBinary, 0o755);

        self::assertSame($composerBinary, $this->resolvedBin());
    }

    public function testExplicitEnvironmentOverrideRemainsAuthoritative(): void
    {
        self::assertSame('php -d memory_limit=4G tools/agent-loop.php', $this->resolvedBin([
            'AGENT_LOOP_BIN' => 'php -d memory_limit=4G tools/agent-loop.php',
        ]));
    }

    public function testAnIsolatedInstallIsFound(): void
    {
        $binary = $this->root . '/tools/agent-loop/vendor/bin/agent-loop';
        mkdir(dirname($binary), 0o775, true);
        file_put_contents($binary, "#!/usr/bin/env php\n");
        chmod($binary, 0o755);

        self::assertSame($binary, $this->resolvedBin());
    }

    #[DataProvider('missingPrograms')]
    public function testAMissingProgramIsNamedWithWhatInstallsIt(string $bin, string $remedy): void
    {
        $process = $this->hookRun(['AGENT_LOOP_BIN' => $bin]);

        self::assertSame(127, $process->getExitCode());
        self::assertStringContainsString('This Git hook could not run ' . $bin . ': ' . $remedy, $process->getErrorOutput());
    }

    /** @return iterable<string, array{string, string}> */
    public static function missingPrograms(): iterable
    {
        yield 'Composer' => ['vendor/bin/agent-loop', 'run composer install.'];
        yield 'isolated' => ['tools/agent-loop/vendor/bin/agent-loop', 'run composer install --working-dir=tools/agent-loop.'];
        yield 'standalone' => ['agent-loop-that-is-not-there', 'put it on PATH'];
    }

    /** A login shell may reset PATH; the commit came from a shell that finds the program. */
    public function testTheProgramOnThePathOfTheCommitIsUsed(): void
    {
        mkdir($this->root . '/only here');
        file_put_contents($this->root . '/only here/agent-loop-of-this-test', "#!/bin/sh\necho \"ran \$1\"\n");
        chmod($this->root . '/only here/agent-loop-of-this-test', 0o755);

        $process = $this->hookRun(['AGENT_LOOP_BIN' => 'agent-loop-of-this-test', 'PATH' => $this->root . '/only here:' . getenv('PATH')]);

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
        self::assertSame("ran githooks\n", $process->getOutput());
    }

    /** @param array<string, string> $environment */
    private function hookRun(array $environment): Process
    {
        $helper = dirname(__DIR__) . '/resources/githooks/lib/agent-loop-hooks.sh';
        $process = new Process(['bash', '-c', '. "$1"; agent_loop_hooks_run "$AGENT_LOOP_BIN githooks"', 'hook', $helper], $this->root, $environment);
        $process->run();

        return $process;
    }

    /** @param array<string, string> $environment */
    private function resolvedBin(array $environment = []): string
    {
        $helper = $this->root . '/agent-loop-hooks.sh';
        self::assertTrue(copy(dirname(__DIR__) . '/resources/githooks/lib/agent-loop-hooks.sh', $helper));
        $script = 'source ' . escapeshellarg($helper) . '; printf "%s" "${AGENT_LOOP_BIN:-}"';
        $processEnvironment = getenv();
        unset($processEnvironment['AGENT_LOOP_BIN']);
        $processEnvironment = array_merge($processEnvironment, $environment);
        $process = proc_open(
            ['bash', '-lc', $script],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
            $processEnvironment,
        );
        self::assertIsResource($process);

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame(0, proc_close($process), (string) $stderr);

        return trim((string) $stdout);
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        foreach ((array) scandir($path) as $entry) {
            if ($entry === '.' || $entry === '..' || !is_string($entry)) {
                continue;
            }

            $child = $path . '/' . $entry;
            if (is_dir($child)) {
                $this->removeDirectory($child);

                continue;
            }

            unlink($child);
        }

        rmdir($path);
    }
}
