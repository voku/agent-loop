<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use voku\AgentLoop\Process\GitLocationEnvironment;

/**
 * Executes one already-approved Contract validation command through the shell and observes its exit code.
 *
 * Shared by finish-owned validation (project checkout) and the deterministic verify stage (governed candidate
 * workspace) so both observe a declared command the same way.
 *
 * The command runs without inherited Git location variables, so a git it calls acts on the repository of its working
 * directory, not on one an outer hook or tool named (#1487).
 */
final readonly class DeclaredValidationShell
{
    /** @return array{exitCode: int, output: string} */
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
        ];
    }
}
