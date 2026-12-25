<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Tests\Support\PhpUnitProjectFixture;
use voku\AgentLoop\Workflow\DeclaredValidationShell;

final class DeclaredValidationShellTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function streamOrders(): iterable
    {
        foreach (['STDERR' => 'STDOUT', 'STDOUT' => 'STDERR'] as $first => $last) {
            foreach (['' => 'without', "\n" => 'with'] as $lineBreak => $label) {
                yield "{$first} before {$last} {$label} line break" => [
                    "fwrite({$first}, str_repeat('n', 100000) . " . var_export($lineBreak, true) . "); fwrite({$last}, 'Foo.php:91 real error' . " . var_export($lineBreak, true) . '); exit(1);',
                    str_repeat('n', 100000) . $lineBreak . 'Foo.php:91 real error',
                ];
            }
        }
    }

    #[DataProvider('streamOrders')]
    public function testOutputEndsWithWhatTheCommandWroteLast(string $code, string $expected): void
    {
        $result = $this->execute($code);

        self::assertSame(1, $result['exitCode']);
        self::assertSame($expected, $result['output']);
    }

    public function testAlternatingWritesKeepTheirOrder(): void
    {
        $result = $this->execute('for ($i = 0; $i < 500; ++$i) { fwrite($i % 2 === 0 ? STDOUT : STDERR, $i . PHP_EOL); }');

        self::assertSame(implode(PHP_EOL, range(0, 499)), $result['output']);
    }

    public function testLargeUnbrokenOutputOnBothStreamsIsCompleteInLinearTime(): void
    {
        $start = microtime(true);
        $result = $this->execute('for ($i = 0; $i < 16384; ++$i) { fwrite(STDOUT, str_repeat("o", 1024)); fwrite(STDERR, str_repeat("e", 1024)); }');

        self::assertSame(0, $result['exitCode']);
        self::assertSame(16384 * 1024, substr_count($result['output'], 'o'));
        self::assertSame(16384 * 1024, substr_count($result['output'], 'e'));
        self::assertLessThan(15.0, microtime(true) - $start);
    }

    public function testEmptyOutputKeepsTheExitCode(): void
    {
        self::assertSame(['exitCode' => 7, 'output' => '', 'failure' => 'exit 7'], $this->execute('exit(7);'));
    }

    public function testCommandKilledByASignalReportsTheShellConventionNotTheBareSignalNumber(): void
    {
        $result = (new DeclaredValidationShell())->executeDeclaredValidationShell('echo started; kill -KILL $$', sys_get_temp_dir());

        self::assertSame(['exitCode' => 128 + 9, 'output' => 'started', 'failure' => 'exit 137'], $result);
    }

    public function testExitThatEqualsASignalNumberStaysAnOrdinaryExit(): void
    {
        self::assertSame(9, $this->execute('exit(9);')['exitCode']);
    }

    /** @return iterable<string, array{list<string>, int, ?string}> PHPUnit arguments per run, exit code, failure */
    public static function phpUnitRuns(): iterable
    {
        $none = 'exit 0, but no test was executed';

        yield 'one test passes' => [['tests/PassTest.php'], 0, null];
        yield 'some tests are skipped' => [['tests'], 0, null];
        yield 'all tests are skipped' => [['tests/SkipTest.php'], 0, $none];
        yield 'a folder without tests' => [['empty'], 0, $none];
        // PHPUnit 9 to 11 exit 0 for a filter that matches nothing; PHPUnit 12 does so with this option.
        yield 'a filter that matches nothing' => [['--do-not-fail-on-empty-test-suite --filter testThree tests'], 0, $none];
        yield 'a group that matches nothing' => [['--do-not-fail-on-empty-test-suite --group slow tests'], 0, $none];
        yield 'colors' => [['--colors=always tests/SkipTest.php'], 0, $none];
        yield 'names of the tests' => [['--testdox tests/SkipTest.php'], 0, $none];
        yield 'the second of two runs executes a test' => [['empty', 'tests/PassTest.php'], 0, null];
        yield 'none of two runs executes a test' => [['empty', 'tests/SkipTest.php'], 0, $none];
    }

    /** @param list<string> $runs */
    #[DataProvider('phpUnitRuns')]
    public function testARealTestRunWithoutAnExecutedTestIsNoSuccess(array $runs, int $exitCode, ?string $failure): void
    {
        $project = sys_get_temp_dir() . '/agent-loop-shell-phpunit-' . bin2hex(random_bytes(6));
        PhpUnitProjectFixture::create($project);
        try {
            $result = (new DeclaredValidationShell())->executeDeclaredValidationShell(implode(' && ', array_map(PhpUnitProjectFixture::command(...), $runs)), $project);
        } finally {
            exec('rm -rf ' . escapeshellarg($project));
        }

        self::assertSame([$exitCode, $failure], [$result['exitCode'], $result['failure']], $result['output']);
    }

    /** @return iterable<string, array{string, bool}> output that other tools and versions wrote, recorded from real runs */
    public static function recordedOutputs(): iterable
    {
        yield 'PHPUnit 9.6, filter without a match' => ["PHPUnit 9.6.39 by Sebastian Bergmann and contributors.\n\nNo tests executed!", true];
        yield 'PHPUnit 9.6, all skipped' => ["SS                                                                  2 / 2 (100%)\n\nTime: 00:00.003, Memory: 4.00 MB\n\nOK, but incomplete, skipped, or risky tests!\nTests: 2, Assertions: 0, Skipped: 2.", true];
        yield 'PHPUnit 9.6, one passed' => ["OK, but incomplete, skipped, or risky tests!\nTests: 3, Assertions: 1, Skipped: 2.", false];
        yield 'PHPUnit 10.5, one passed, one class skipped in setUpBeforeClass()' => ["OK, but some tests were skipped!\nTests: 1, Assertions: 1, Skipped: 1.", false];
        yield 'Pest 3, filter without a match' => ["\n   INFO  No tests found.\n", true];
        yield 'Pest 3, all skipped' => ["\n  Tests:    1 skipped (0 assertions)\n  Duration: 0.05s\n", true];
        yield 'Pest 3, one passed' => ["\n  Tests:    1 skipped, 1 passed (1 assertions)\n  Duration: 0.06s\n", false];
        yield 'PHPUnit, all skipped, then Jest' => ["Tests: 1, Assertions: 0, Skipped: 1.\nTests:       2 passed, 2 total", false];
        yield 'PHPStan' => ["\n [OK] No errors\n", false];
        yield 'no output' => ['', false];
        yield 'a sentence about it' => ["Usage: it prints \"No tests executed!\" for an empty folder.", false];
    }

    #[DataProvider('recordedOutputs')]
    public function testTheOutputOfOtherToolsIsRead(string $output, bool $executedNoTest): void
    {
        self::assertSame($executedNoTest, DeclaredValidationShell::executedNoTest($output));
    }

    /** @return array{exitCode: int, output: string, failure: non-empty-string|null} */
    private function execute(string $code): array
    {
        return (new DeclaredValidationShell())->executeDeclaredValidationShell(
            escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code),
            sys_get_temp_dir(),
        );
    }

    public function testAnInheritedGitLocationCannotRedirectGitInTheCommand(): void
    {
        exec('git --version', $ignored, $gitExit);
        if ($gitExit !== 0) {
            self::markTestSkipped('Git is required.');
        }
        $base = sys_get_temp_dir() . '/agent-loop-shell-git-' . bin2hex(random_bytes(6));
        $work = $base . '/work';
        $other = $base . '/other';
        mkdir($work, 0o775, true);
        mkdir($other, 0o775, true);
        exec('env -u GIT_DIR -u GIT_WORK_TREE git -C ' . escapeshellarg($work) . ' init -q 2>&1');
        exec('env -u GIT_DIR -u GIT_WORK_TREE git -C ' . escapeshellarg($other) . ' init -q 2>&1');

        $expected = realpath($work);
        $inherited = ['GIT_DIR' => getenv('GIT_DIR'), 'GIT_WORK_TREE' => getenv('GIT_WORK_TREE')];
        putenv('GIT_DIR=' . $other . '/.git');
        putenv('GIT_WORK_TREE=' . $other);
        try {
            $result = (new DeclaredValidationShell())->executeDeclaredValidationShell('git rev-parse --show-toplevel', $work);
        } finally {
            foreach ($inherited as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
            exec('rm -rf ' . escapeshellarg($base));
        }

        self::assertSame(0, $result['exitCode'], $result['output']);
        self::assertSame($expected, $result['output'], 'git acts on the working directory, not on the inherited GIT_DIR');
    }
}
