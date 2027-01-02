<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use voku\AgentLoop\Analyzer\AnalyzerFormat;
use voku\AgentLoop\Analyzer\Problem;
use voku\AgentLoop\Presentation\TerminalText;

/**
 * Immutable diagnostic record for a failed validation command.
 *
 * Categorizes and parses tool-specific failure output (PHPStan, PHPUnit,
 * syntax errors, etc.) so autonomous repair loops receive actionable targets.
 */
final readonly class ValidationDiagnostic
{
    public const string TOOL_PHPSTAN = 'phpstan';
    public const string TOOL_PHPUNIT = 'phpunit';
    public const string TOOL_PHP_LINTER = 'php_linter';
    public const string TOOL_PHP_CS_FIXER = 'php_cs_fixer';
    public const string TOOL_GENERIC = 'generic';

    /** Bytes of raw output kept in the persisted diagnostic. */
    private const int RAW_OUTPUT_LIMIT = 32768;

    /** Failed tests whose further message lines, such as the diff, are kept. */
    private const int DETAILED_FAILURES = 5;

    /** Lines kept of the expected side, of the actual side and of the lines around them. */
    private const int DETAIL_LINES = 6;

    private const int DETAIL_WIDTH = 200;

    /**
     * @param list<array{file?: string, line?: int, message: string}> $errors
     */
    public function __construct(
        public string $taskId,
        public int $contractRevision,
        public string $command,
        public int $exitCode,
        public string $rawOutput,
        public string $toolCategory,
        public array $errors,
        public string $recordedAt,
    ) {
    }

    public static function fromExecution(
        string $taskId,
        int $contractRevision,
        string $command,
        int $exitCode,
        string $rawOutput,
    ): self {
        $category = self::detectToolCategory($command, $rawOutput);
        // A failure with exit code 0 is a test run without any test (DeclaredValidationShell), so the output names no error.
        $errors = $exitCode === 0
            ? [['message' => 'No test was executed, so this command proves nothing; check its path, filter and group, and whether all tests were skipped']]
            : self::parseErrors($category, $rawOutput, $exitCode);

        $cappedOutput = self::outputTail($rawOutput);

        return new self(
            taskId: $taskId,
            contractRevision: $contractRevision,
            command: $command,
            exitCode: $exitCode,
            rawOutput: $cappedOutput,
            toolCategory: $category,
            errors: $errors,
            recordedAt: gmdate('c'),
        );
    }

    /**
     * The last RAW_OUTPUT_LIMIT bytes of the output, where a failing command usually
     * prints the error that explains it. The cut moves forward past UTF-8
     * continuation bytes, so it never splits a character and never exceeds the limit.
     */
    private static function outputTail(string $rawOutput): string
    {
        $start = strlen($rawOutput) - self::RAW_OUTPUT_LIMIT;
        if ($start <= 0) {
            return $rawOutput;
        }
        while ($start < strlen($rawOutput) && (ord($rawOutput[$start]) & 0xC0) === 0x80) {
            ++$start;
        }

        return substr($rawOutput, $start);
    }

    /**
     * The message lines after the first one, each on a line of its own. The two sides of a diff are limited
     * separately, so that a long expected value does not push out the actual one. A count stands where lines are missing.
     */
    private static function boundedDetails(string $lines, int $limit): string
    {
        $details = '';
        $seen = [];
        $omitted = 0;
        $gap = static fn (int $lines): string => $lines === 0 ? '' : "\n(more lines: " . $lines . ')';
        // Without /u, \R also matches the byte 0x85, which is a part of characters such as "✅".
        foreach (preg_split('/\r\n|\r|\n/', $lines, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $line) {
            $side = in_array($line[0], ['-', '+'], true) ? $line[0] : '';
            $seen[$side] = ($seen[$side] ?? 0) + 1;
            if ($seen[$side] > $limit) {
                ++$omitted;
                continue;
            }
            $details .= $gap($omitted) . "\n" . mb_strimwidth($line, 0, self::DETAIL_WIDTH, '…', 'UTF-8');
            $omitted = 0;
        }

        return $details . $gap($omitted);
    }

    /**
     * Why the command failed, as one bounded line: the first recognised error with its location, else the end of the
     * output. `complete` says whether `repair` has nothing to add to it.
     *
     * @return array{text: string, complete: bool}|null null when the command printed nothing
     */
    public function failureDetail(): ?array
    {
        $error = $this->errors[0] ?? null;
        if ($error === null || ($this->exitCode !== 0 && trim($this->rawOutput) === '')) {
            return null;
        }
        if ($error['message'] === self::lastLines($this->rawOutput)) {
            $text = TerminalText::line($error['message']);
            $cut = mb_strlen($text) > self::DETAIL_WIDTH;

            return ['text' => $cut ? '…' . mb_substr($text, 1 - self::DETAIL_WIDTH) : $text, 'complete' => !$cut];
        }
        $location = isset($error['file']) ? $error['file'] . (isset($error['line']) ? ':' . $error['line'] : '') . ' - ' : '';
        $message = explode("\n", $error['message'], 2);
        $text = TerminalText::line($location . $message[0]);
        $shown = mb_strimwidth($text, 0, self::DETAIL_WIDTH, '…', 'UTF-8');

        return ['text' => $shown, 'complete' => $shown === $text && !isset($message[1]) && count($this->errors) === 1];
    }

    /** The end of an output in which no error was recognised, joined to one line. */
    private static function lastLines(string $output): string
    {
        $lines = array_filter(array_map('trim', explode("\n", $output)), static fn (string $line): bool => $line !== '');

        return implode(' | ', array_slice($lines, -5));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schema_version' => '1.0',
            'task_id' => $this->taskId,
            'contract_revision' => $this->contractRevision,
            'command' => $this->command,
            'exit_code' => $this->exitCode,
            'tool_category' => $this->toolCategory,
            'errors' => $this->errors,
            'raw_output' => $this->rawOutput,
            'recorded_at' => $this->recordedAt,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $errors = [];
        $rawErrors = $data['errors'] ?? [];
        if (is_array($rawErrors)) {
            foreach ($rawErrors as $error) {
                if (is_array($error) && isset($error['message']) && is_string($error['message'])) {
                    $item = ['message' => $error['message']];
                    if (isset($error['file']) && is_string($error['file'])) {
                        $item['file'] = $error['file'];
                    }
                    if (isset($error['line']) && is_int($error['line'])) {
                        $item['line'] = $error['line'];
                    }
                    $errors[] = $item;
                }
            }
        }

        return new self(
            taskId: (string) ($data['task_id'] ?? ''),
            contractRevision: (int) ($data['contract_revision'] ?? 1),
            command: (string) ($data['command'] ?? ''),
            exitCode: (int) ($data['exit_code'] ?? 1),
            rawOutput: (string) ($data['raw_output'] ?? ''),
            toolCategory: (string) ($data['tool_category'] ?? self::TOOL_GENERIC),
            errors: $errors,
            recordedAt: (string) ($data['recorded_at'] ?? gmdate('c')),
        );
    }

    private static function detectToolCategory(string $command, string $output): string
    {
        $lowerCmd = strtolower($command);
        if (str_contains($lowerCmd, 'phpstan')) {
            return self::TOOL_PHPSTAN;
        }
        if (str_contains($lowerCmd, 'phpunit') || str_contains($lowerCmd, 'codecept')) {
            return self::TOOL_PHPUNIT;
        }
        if (str_contains($lowerCmd, 'php -l')) {
            return self::TOOL_PHP_LINTER;
        }
        if (str_contains($lowerCmd, 'php-cs-fixer') || str_contains($lowerCmd, 'cs-fixer')) {
            return self::TOOL_PHP_CS_FIXER;
        }

        // Detect from output patterns
        if (str_contains($output, 'PHP Parse error:')) {
            return self::TOOL_PHP_LINTER;
        }
        if (str_contains($output, 'PHPUnit') || str_contains($output, 'FAILURES!')) {
            return self::TOOL_PHPUNIT;
        }
        if (str_contains($output, '[ERROR] Found') && str_contains($output, 'error')) {
            return self::TOOL_PHPSTAN;
        }

        return self::TOOL_GENERIC;
    }

    /**
     * @return list<array{file?: string, line?: int, message: string}>
     */
    private static function parseErrors(string $category, string $output, int $exitCode): array
    {
        $errors = [];

        switch ($category) {
            case self::TOOL_PHP_LINTER:
                if (preg_match('/Parse error:\s*(.*?)\s+in\s+([^\r\n]+?)\s+on line\s+(\d+)/i', $output, $matches)) {
                    $errors[] = [
                        'file' => trim($matches[2]),
                        'line' => (int) $matches[3],
                        'message' => 'Parse error: ' . trim($matches[1]),
                    ];
                }
                break;

            case self::TOOL_PHPSTAN:
                // Pattern 1: Table format - "Line   path/to/file.php" followed by "12     Message"
                $currentFile = null;
                $lines = explode("\n", $output);
                foreach ($lines as $line) {
                    $trimmed = trim($line);
                    if (preg_match('/^Line\s+([a-zA-Z0-9_\/.-]+\.php)/', $trimmed, $m)) {
                        $currentFile = trim($m[1]);
                        continue;
                    }
                    if ($currentFile !== null && preg_match('/^(\d+)\s+(.+)$/', $trimmed, $m)) {
                        $msg = trim($m[2]);
                        if (!str_starts_with($msg, '------') && !str_starts_with($msg, "\u{1F6AA}") && !str_starts_with($msg, "\u{1F4A1}")) {
                            $errors[] = [
                                'file' => $currentFile,
                                'line' => (int) $m[1],
                                'message' => $msg,
                            ];
                        }
                    }
                }

                // Pattern 2: Single-line format "path/to/file.php:12:Message"
                if ($errors === [] && preg_match_all('/([a-zA-Z0-9_\/.-]+\.php):(\d+):([^\r\n]+)/', $output, $matches, PREG_SET_ORDER)) {
                    foreach ($matches as $match) {
                        $errors[] = [
                            'file' => trim($match[1]),
                            'line' => (int) $match[2],
                            'message' => trim($match[3]),
                        ];
                    }
                }
                break;

            case self::TOOL_PHPUNIT:
                // Name, message up to the next blank line (its diff is part of it), then the location: a line that is
                // only the absolute path of a PHP file and a line number. Anything else is still the test's own text.
                if (preg_match_all('/(*BSR_ANYCRLF)\d+\)\s+([^\r\n]+)[\r\n]+([^\r\n]+)((?:\R[^\r\n]++)*+)(?:[\r\n]+((?:[A-Za-z]:)?[\\\\\/][^\r\n:]+\.(?:php|phpt|inc)):(\d+)(?=[\r\n]|\z))?/', $output, $matches, PREG_SET_ORDER)) {
                    foreach ($matches as $index => $match) {
                        $err = [
                            'message' => trim($match[1]) . ': ' . trim($match[2])
                                . self::boundedDetails($match[3], $index < self::DETAILED_FAILURES ? self::DETAIL_LINES : 0),
                        ];
                        if (isset($match[4], $match[5])) {
                            $err['file'] = $match[4];
                            $err['line'] = (int) $match[5];
                        }
                        $errors[] = $err;
                    }
                }
                break;

            case self::TOOL_PHP_CS_FIXER:
                if (preg_match_all('/\d+\)\s+([a-zA-Z0-9_\/.-]+\.php)/', $output, $matches, PREG_SET_ORDER)) {
                    foreach ($matches as $match) {
                        $errors[] = [
                            'file' => trim($match[1]),
                            'message' => 'Code style violation; run php-cs-fixer to format.',
                        ];
                    }
                }
                break;
        }

        if ($errors === []) {
            // A script that dies: the last lines are its stack trace, the message stands above them.
            if (preg_match('/^(?:PHP )?((?:Fatal|Parse) error:)\s*(\S.*?) in (\S.*?)(?::| on line )(\d+)\s*$/m', $output, $matches) === 1) {
                $errors[] = ['file' => $matches[3], 'line' => (int) $matches[4], 'message' => $matches[1] . ' ' . $matches[2]];
            }
            $output = str_replace("\r\n", "\n", $output);
            $found = $errors === [] ? (self::failedTests($output) ?: self::goTests($output) ?: self::problems($output, $exitCode)) : [];
            if (isset($found[Problem::ERROR])) {
                return $found[Problem::ERROR];
            }
            $lastLines = self::lastLines($output);
            $errors[] = ['message' => $lastLines !== '' ? $lastLines : 'Validation command exited with non-zero status.'];
            // Warnings alone need not be why the command failed.
            array_push($errors, ...$found[Problem::WARNING] ?? []);
        }

        return $errors;
    }

    /**
     * The failed tests of `node --test`, which prints TAP or a list of "test at", and of other TAP output.
     *
     * @return array<string, non-empty-list<array{file?: string, line?: int, message: string}>> as errors
     */
    private static function failedTests(string $output): array
    {
        $tap = '^( *)not ok \d+ (?:- )?(?<name>.+)(?:\R\1  ---\R(?<yaml>(?:\1  (?!\.\.\.).*\R)*))?';
        $list = '^test at (?<file>.+):(?<line>\d+):\d+\R✖ (?<name>.+?) \([\d.]+ms\)(?<todo>.*)\R(?<text>(?:(?!test at | +at ).*\R)*)';
        preg_match_all('/' . (str_contains($output, "\ntest at ") ? $list : $tap) . '/mu', $output, $tests, PREG_SET_ORDER);
        // Why no further test ran stands above the tests that failed before.
        preg_match_all('/^Bail out!.*\S/m', $output, $stopped);
        $found = $stopped[0] === [] ? [] : [Problem::ERROR => array_map(static fn (string $line): array => ['message' => $line], $stopped[0])];
        foreach ($tests as $index => $test) {
            $yaml = $test['yaml'] ?? '';
            // A group only repeats that a test in it failed.
            if (preg_match('/(?<!\\\\)#\s*TODO\b/i', $test['name'] . ($test['todo'] ?? '')) === 1 || str_contains($yaml, "'subtestsFailed'")) {
                continue;
            }
            if (!isset($test['file']) && preg_match('/^ *location: \'(?<file>.+):(?<line>\d+):\d+\'$/m', $yaml, $place) === 1) {
                $test += $place;
            }
            foreach (['error', 'message'] as $key) {
                if (preg_match('/^( *)' . $key . ': (?|\|-?\R((?:\1  .*\R)+)|\'(.*)\'$|"(.*)"$|([^|\s].*))/m', $yaml, $error) === 1) {
                    break;
                }
            }
            $text = trim($test['text'] ?? $error[2] ?? '', "\r\n");
            $lines = explode("\n", (string) preg_replace('/^ {' . strspn($text, ' ') . '}/m', '', $text), 2);
            $found[Problem::ERROR][] = (isset($test['file'], $test['line']) ? ['file' => $test['file'], 'line' => (int) $test['line']] : [])
                + ['message' => $test['name'] . ($text === '' ? '' : ': ' . $lines[0]) . self::boundedDetails($lines[1] ?? '', $index < self::DETAILED_FAILURES ? self::DETAIL_LINES : 0)];
        }

        return $found;
    }

    /**
     * What `go test` says. It names a file without its directory, so the test and its package have to say which one it is.
     *
     * @return array<string, non-empty-list<array{file?: string, line?: int, message: string}>> as errors
     */
    private static function goTests(string $output): array
    {
        $goRoot = preg_match('~^\t(.+/src/)testing/testing\.go:~m', $output, $path) === 1 ? $path[1] : '/pkg/mod/';
        $errors = $tests = $failed = $notes = $places = [];
        $last = '';
        foreach (preg_match('/^(?:FAIL|ok  )\t/m', $output) === 1 ? explode("\n", $output) : [] as $line) {
            $depth = strspn($line, ' ');
            if (preg_match('/^ *(?:=== (?:RUN|NAME|CONT)|--- (FAIL|PASS|SKIP):) +(\S+)/', $line, $is) === 1) {
                $tests[$depth] = $last = $is[2];
                $failed[$last] = $is[1] === 'FAIL';
            } elseif (preg_match('/^(?:vet: )?(\S+\.go):(\d+):\d+: (.+)/', $line, $is) === 1) {
                $errors[] = ['file' => $is[1], 'line' => (int) $is[2], 'message' => $is[3]];
            } elseif (preg_match('/^ +(\S+\.go):(\d+): (.*)/', $line, $is) === 1 && isset($tests[$depth - 4])) {
                $notes[] = [$tests[$depth - 4], $is[3], ''];
                $places[array_key_last($notes)] = ['file' => $is[1], 'line' => (int) $is[2]];
            } elseif (preg_match('/^panic: (.+?)(?: \[recovered.*)?$/', $line) === 1) {
                $failed[$last] = true;
                $notes[] = [$last, (string) preg_replace('/ \[recovered.*/', '', $line), ''];
            } elseif (preg_match('/^\t(\S+\.go):(\d+)/', $line, $is) === 1 && $notes !== []) {
                // The first call of the project's own code is where it panicked.
                if (!str_starts_with($is[1], $goRoot) && !str_contains($is[1], '/pkg/mod/')) {
                    $places[array_key_last($notes)] ??= ['file' => $is[1], 'line' => (int) $is[2]];
                }
            } elseif (preg_match('/^(?:FAIL|ok  )\t(\S+)/', $line, $is) === 1) {
                foreach (array_filter($notes, static fn (array $note): bool => $failed[$note[0]] ?? false) as $index => [$test, $text, $more]) {
                    $errors[] = ($places[$index] ?? []) + ['message' => $test . ' (' . $is[1] . '): ' . $text . self::boundedDetails($more, self::DETAIL_LINES)];
                }
                $tests = $failed = $notes = $places = [];
            } elseif ($depth >= 8 && $notes !== []) {
                $notes[array_key_last($notes)][2] .= "\n" . trim($line);
            }
        }

        return $errors === [] ? [] : [Problem::ERROR => $errors];
    }

    /**
     * What a compiler or linter of any language says, read as `agent-loop analyzers` reads it.
     *
     * @return array<string, non-empty-list<array{file?: string, line?: int, message: string}>> by severity
     */
    private static function problems(string $output, int $exitCode): array
    {
        $found = [];
        // Lines last: it is the only one that takes a part of an output for a result.
        foreach ([AnalyzerFormat::EslintJson, AnalyzerFormat::PhpStanJson, AnalyzerFormat::Checkstyle, AnalyzerFormat::Lines] as $format) {
            $report = $found === [] ? $format->output()->read($output, '', $exitCode) : null;
            foreach ($report->problems ?? [] as $problem) {
                $found[$problem->severity][] = ['file' => $problem->file]
                    + ($problem->line === null ? [] : ['line' => $problem->line])
                    + ['message' => $problem->text . ($problem->rule === null ? '' : ' [' . $problem->rule . ']') . ($problem->tip === null ? '' : "\n" . $problem->tip)];
            }
            // An error of the whole run or a crash belongs to no file, and can be the reason for the others.
            foreach (array_unique([...$report->general ?? [], ...array_filter([$report?->incomplete])]) as $message) {
                $found[Problem::ERROR][] = ['message' => $message];
            }
        }

        return $found;
    }
}
