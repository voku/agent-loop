<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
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
        self::assertSame(['exitCode' => 7, 'output' => ''], $this->execute('exit(7);'));
    }

    public function testCommandKilledByASignalReportsTheShellConventionNotTheBareSignalNumber(): void
    {
        $result = (new DeclaredValidationShell())->executeDeclaredValidationShell('echo started; kill -KILL $$', sys_get_temp_dir());

        self::assertSame(['exitCode' => 128 + 9, 'output' => 'started'], $result);
    }

    public function testExitThatEqualsASignalNumberStaysAnOrdinaryExit(): void
    {
        self::assertSame(9, $this->execute('exit(9);')['exitCode']);
    }

    /** @return array{exitCode: int, output: string} */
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
