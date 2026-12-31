<?php

declare(strict_types=1);

namespace voku\AgentLoop\Analyzer;

use RuntimeException;
use voku\AgentLoop\Checkout\CheckoutLines;
use voku\AgentLoop\Checkout\LineAnchor;
use voku\AgentLoop\Process\CommandProcessResult;
use voku\AgentLoop\Process\CommandProcessRunner;
use voku\AgentLoop\Process\GitLocationEnvironment;

/**
 * Runs an analyzer and keeps what it said with the lines it said it about. A run that broke off, or whose output is no
 * result, is a failed run and never a clean one.
 */
final readonly class AnalyzerRun
{
    public const string OK = 'ok';
    public const string FAILED = 'failed';
    /** 1.0 remembered the text of the lines, 1.1 a hash of each. */
    public const string SCHEMA_VERSION = '1.1';

    private const int TIMEOUT_SECONDS = 1800;
    /** Problems kept of one run. `total` always counts all of them. */
    private const int MAX_PROBLEMS = 1000;
    private const int MAX_TEXT = 2000;

    /** @return array<string, mixed> what AnalyzerResults keeps */
    public static function of(Analyzer $analyzer, string $workspace): array
    {
        [$files, $started] = CheckoutState::before($workspace);
        $record = ['schema_version' => self::SCHEMA_VERSION, 'workspace' => $workspace, 'at' => gmdate('c'), 'started' => $started, 'files' => $files];
        $result = self::start($analyzer, $workspace);
        if (is_string($result)) {
            return [...$record, 'exit_code' => null, 'status' => self::FAILED, 'message' => $result, 'total' => 0, 'general' => [], 'problems' => []];
        }
        $record['exit_code'] = $result->exitCode;
        $report = $analyzer->format->output()->read($result->stdout, $result->stderr, $result->exitCode);
        if ($result->exitCode !== 0 && $report !== null && $report->problems === [] && $report->general === []) {
            $report = null;
        }
        $message = match (true) {
            $result->timedOut => 'It did not finish within ' . intdiv(self::TIMEOUT_SECONDS, 60) . ' minutes.',
            $result->exitCode < 0 => 'It was stopped by a signal.',
            $report === null => 'It gave no result in the format ' . $analyzer->format->value . ' (exit ' . $result->exitCode . '): ' . mb_substr(trim(mb_scrub(trim($result->stderr) . "\n" . trim($result->stdout), 'UTF-8')), -1500),
            $result->exitCode > 125 => 'It broke off with exit ' . $result->exitCode . '.',
            default => $report->incomplete === null ? null : 'It did not look at everything: ' . $report->incomplete,
        };
        [$problems, $general] = self::located($report->problems ?? [], $analyzer->directoryIn($workspace), $workspace, $started);
        array_push($general, ...($report->general ?? []));

        return [
            ...$record,
            'status' => $message === null ? self::OK : self::FAILED,
            'message' => $message,
            'total' => count($problems) + count($general),
            'general' => array_map(static fn (string $text): string => mb_substr($text, 0, self::MAX_TEXT), array_slice($general, 0, self::MAX_PROBLEMS)),
            'problems' => array_slice($problems, 0, self::MAX_PROBLEMS),
        ];
    }

    /** @return CommandProcessResult|string why it did not start */
    private static function start(Analyzer $analyzer, string $workspace): CommandProcessResult|string
    {
        if ($analyzer->problem !== null) {
            return $analyzer->problem;
        }
        $directory = $analyzer->directoryIn($workspace);
        if (!is_dir($directory)) {
            return 'There is no directory ' . $analyzer->directory . '.';
        }
        $program = $analyzer->command[0];
        $places = str_contains(str_replace('\\', '/', $program), '/')
            ? [str_starts_with($program, '/') ? $program : $directory . '/' . $program]
            : array_map(static fn (string $path): string => $path . '/' . $program, explode(PATH_SEPARATOR, (string) getenv('PATH')));
        if (PHP_OS_FAMILY !== 'Windows' && array_filter($places, static fn (string $file): bool => is_file($file) && is_executable($file)) === []) {
            return $program . ' is not installed' . ($analyzer->directory === '.' ? '' : ' in ' . $analyzer->directory) . '.';
        }
        // PHP reports a program it cannot start as a warning, which would stand in front of the JSON.
        set_error_handler(static fn (int $level, string $message): never => throw new RuntimeException($message));
        try {
            return (new CommandProcessRunner())->run($analyzer->command, $directory, self::TIMEOUT_SECONDS, environment: GitLocationEnvironment::withoutRepositoryLocation());
        } catch (RuntimeException $error) {
            return $program . ' could not be started: ' . $error->getMessage();
        } finally {
            restore_error_handler();
        }
    }

    /**
     * @param list<Problem> $problems
     *
     * @return array{list<array<string, mixed>>, list<string>} the problems of files in the checkout, and the text of the others
     */
    private static function located(array $problems, string $directory, string $workspace, int $started): array
    {
        $lines = new CheckoutLines();
        $located = [];
        $general = [];
        foreach ($problems as $problem) {
            $file = self::file($problem->file, $directory, $workspace);
            if ($file === null) {
                $general[] = $problem->file . ($problem->line === null ? '' : ':' . $problem->line) . ' ' . $problem->text;
                continue;
            }
            $content = $lines->hashed($workspace, $file);
            // Saved while the analyzer ran: nobody knows which content it read, so no line of it is remembered.
            $changed = (int) filemtime($workspace . '/' . $file) >= $started;
            $anchor = $content === null || $problem->line === null || $changed ? null : LineAnchor::at($content, $problem->line);
            $located[] = [
                'file' => $file,
                'line' => $problem->line,
                'anchor' => $anchor?->toArray(),
                'severity' => $problem->severity,
                'text' => mb_substr($problem->text, 0, self::MAX_TEXT),
                'rule' => $problem->rule,
                'tip' => $problem->tip === null ? null : mb_substr($problem->tip, 0, self::MAX_TEXT),
            ];
        }
        usort($located, static fn (array $a, array $b): int => [$a['file'], $a['line'] ?? 0] <=> [$b['file'], $b['line'] ?? 0]);

        return [$located, $general];
    }

    /** The path below the checkout. Most tools print it from where they run, some from the top of the project. */
    private static function file(string $printed, string $directory, string $workspace): ?string
    {
        $absolute = str_starts_with($printed, '/') || preg_match('~\A[A-Za-z]:~', $printed) === 1;
        foreach ($absolute ? [$printed] : [$directory . '/' . $printed, $workspace . '/' . $printed] as $path) {
            $real = is_file($path) ? str_replace('\\', '/', (string) realpath($path)) : '';
            if (str_starts_with($real, $workspace . '/')) {
                return substr($real, strlen($workspace) + 1);
            }
        }

        return null;
    }
}
