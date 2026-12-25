<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use voku\AgentLoop\Process\GitLocationEnvironment;

/**
 * Executes one already-approved Contract validation command through the shell and observes its exit code and whether
 * a test run in it executed any test.
 *
 * Shared by finish-owned validation (project checkout) and the deterministic verify stage (governed candidate
 * workspace) so both observe a declared command the same way.
 *
 * The command runs without inherited Git location variables, so a git it calls acts on the repository of its working
 * directory, not on one an outer hook or tool named (#1487).
 */
final readonly class DeclaredValidationShell
{
    /**
     * `failure` says why the command does not count as passed, and is null for a pass. The exit code stays the observed
     * one: PHPUnit and Pest can exit 0 without a test, see executedNoTest().
     *
     * @return array{exitCode: int, output: string, failure: non-empty-string|null}
     */
    public function executeDeclaredValidationShell(string $command, string $workingDirectory): array
    {
        $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        /** @var array<int, resource> $pipes */
        $pipes = [];
        // One pipe for both streams keeps the exact order of the writes; a caller that keeps only the end of the output
        // gets what the command wrote last, whichever stream that was. Two pipes cannot be ordered after the fact.
        $process = proc_open(
            $command,
            // @phpstan-ignore argument.type (the proc_open stub omits the documented ['redirect', int] descriptor)
            [
                0 => ['file', $nullDevice, 'r'],
                1 => ['pipe', 'w'],
                2 => ['redirect', 1],
            ],
            $pipes,
            $workingDirectory,
            GitLocationEnvironment::withoutRepositoryLocation(),
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to execute declared validation command: ' . $command);
        }

        $output = trim((string) stream_get_contents($pipes[1]));
        fclose($pipes[1]);

        // proc_close() reports a signal-killed command as the bare signal number (9, 15, ...), which would read as an
        // ordinary failing exit. The shell convention 128 + signal keeps it apart from exits the command chose.
        $status = proc_get_status($process);
        while ($status['running']) {
            usleep(1000);
            $status = proc_get_status($process);
        }
        proc_close($process);
        $exitCode = $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];
        if ($exitCode < 0) {
            throw new RuntimeException('Declared validation command terminated without an observable exit code: ' . $command);
        }

        return [
            'exitCode' => $exitCode,
            'output' => $output,
            'failure' => match (true) {
                $exitCode !== 0 => 'exit ' . $exitCode,
                self::executedNoTest($output) => 'exit 0, but no test was executed',
                default => null,
            },
        ];
    }

    /**
     * True if the output is from a test run (PHPUnit, ParaTest or Pest) that executed no test: it found none, or it
     * skipped all of them. PHPUnit exits 0 then for a folder without tests and for skipped tests, and before version 12
     * for a filter or a group without a match. A command with several test runs executed no test only if this holds for all of them. False
     * if the output has no such result, for example of a linter or with `--no-output`.
     */
    public static function executedNoTest(string $output): bool
    {
        $output = (string) preg_replace('/\e\[[0-9;]*m/', '', $output);
        $found = preg_match('/^(?:No tests executed!|\s*INFO\s+No tests found\.)\s*$/m', $output) === 1;

        // "OK (2 tests, 3 assertions)"
        if (preg_match('/^OK \([1-9]/m', $output) === 1) {
            return false;
        }
        // PHPUnit: "Tests: 2, Assertions: 0, Skipped: 2."
        preg_match_all('/^Tests: (\d+), Assertions: (\d+)(.*)$/m', $output, $results, PREG_SET_ORDER);
        foreach ($results as [, $tests, $assertions, $issues]) {
            $skipped = preg_match('/, Skipped: (\d+)/', $issues, $match) === 1 ? (int) $match[1] : 0;
            // PHPUnit before 11.5.51 and 12.5.9 counts a class that setUpBeforeClass() skips in "Skipped", but not in
            // "Tests". So the numbers can be equal although a test ran; its assertions show it.
            if ((int) $assertions > 0 || (int) $tests > $skipped) {
                return false;
            }
            $found = true;
        }
        // Pest: "  Tests:    1 skipped, 1 passed (1 assertions)"
        preg_match_all('/^[ \t]*Tests:\s+(\d+ .*?)(?: \(\d+ assertions?\))?\s*$/m', $output, $results);
        foreach ($results[1] as $result) {
            if (preg_match('/\A\d+ (?:skipped|todos?)(?:, \d+ (?:skipped|todos?))*\z/', $result) !== 1) {
                return false;
            }
            $found = true;
        }

        return $found;
    }
}
