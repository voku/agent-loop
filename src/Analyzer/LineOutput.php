<?php

declare(strict_types=1);

namespace voku\AgentLoop\Analyzer;

/**
 * Text output that names a file and a line, the way compilers and linters of most languages print it:
 *
 *     src/main.go:7:9: too many return values              Go, Rust (short), mypy, Ruff, javac, Kotlin, Stylelint (unix)
 *     src/app.ts(1,14): error TS2322: Type ...             TypeScript
 *     [ERROR] /project/src/A.java:[2,20] incompatible ...  Maven
 *      --> main.blood:16:22                                Blood, Rust: the message stands above
 *       at src/a.ts:2:1                                slop-scan: the message stands above, between how sure it is and the rule
 *       1:5  error  'a' is not defined  no-undef           ESLint and Stylelint for people: the file stands above
 */
final readonly class LineOutput implements AnalyzerOutput
{
    /** No white space and no colon in a path, so that ordinary sentences and times are no places. */
    private const string PATH = '(?<file>(?:[A-Za-z]:)?[^\s:()\[\]"\'`<>|,]*[A-Za-z_][^\s:()\[\]"\'`<>|,]*)';
    /** `app/(shop)/[id]/my page.ts`: anything but a colon, when it ends like the name of a file. */
    private const string ANY_PATH = '(?<file>(?:[A-Za-z]:)?[^\s:][^\t:]*\.[A-Za-z]\w*)';

    private const array ONE_LINE = [
        '~\A\[(?<level>ERROR|WARNING)\] ' . self::PATH . ':\[(?<line>\d+),\d+\] (?<text>.+)\z~',
        '~\A(?:(?<level>[ew]): )?' . self::PATH . ': ?\((?<line>\d+), ?\d+\): (?<text>.+)\z~',
        '~\A' . self::PATH . '\((?<line>\d+)(?:,\d+)*\): (?<text>.+)\z~',
        '~\A(?:(?<level>[ew]): |vet: |\s+)?(?:file://)?' . self::PATH . ':(?<line>\d+)(?::\d+)?(?:: | - | )(?<text>\S.*)\z~',
        '~\A' . self::ANY_PATH . '\((?<line>\d+),\d+\): (?<text>.+)\z~',
        '~\A(?:vet: |\s+)?' . self::ANY_PATH . ':(?<line>\d+)(?::\d+)?: (?<text>\S.*)\z~',
        '~\A' . self::ANY_PATH . ':(?<cell>cell \d+):\d+:\d+: (?<text>.+)\z~',
    ];

    /** A tool that says so itself did not look at everything, whatever else it found. */
    private const string BROKE_OFF = '~\A(?:panic: |goroutine \d+ \[|Traceback \(most recent call last\)|thread \'.*\' panicked at )|\(errors prevented further checking\)~';
    /** An error of the whole run. The second one only counts the errors before it. */
    private const string WHOLE_RUN = '~\A(?:fatal )?error(?:\[[\w-]+\]| [A-Z]+\d+)?: \S~i';
    private const string SUMMARY = '~\A(?:fatal )?error: (?:could not compile |aborting due to |\d+ )~i';

    public function read(string $stdout, string $stderr, int $exitCode): ?AnalyzerReport
    {
        /** @var list<array{file: string, line: int, text: string, level: string, tip: string|null}> $found */
        $found = [];
        $general = [];
        $incomplete = null;
        $file = null;
        $message = $before = '';
        $text = mb_scrub($stdout . "\n" . $stderr, 'UTF-8');
        foreach (preg_split('/\r\n|\n|\r/', (string) preg_replace('/\x1b(?:\[[0-9;]*[A-Za-z]|\([A-Z0-9])/', '', $text)) ?: [] as $line) {
            $last = array_key_last($found);
            if (preg_match('~\A\s*--> ' . self::ANY_PATH . ':(?<line>\d+)(?::\d+)?\s*\z~', $line, $match) === 1) {
                $at = $match['file'] . ':' . $match['line'];
                if (preg_match('~\Anote: (.+)\z~', $message, $note) === 1) {
                    if ($last !== null) {
                        $found[$last]['tip'] = trim(($found[$last]['tip'] ?? '') . "\n" . $at . ' ' . $note[1]);
                    }
                } elseif ($message !== '') {
                    $found[] = ['file' => $match['file'], 'line' => (int) $match['line'], 'text' => self::withoutPlace($message, $match['file']), 'level' => '', 'tip' => null];
                    // It has a place after all.
                    $general = end($general) === $message ? array_slice($general, 0, -1) : $general;
                }
                $message = '';
                continue;
            }
            // Two spaces: the lines of a stack trace have four, and name no rule.
            if (preg_match('~\A  at ' . self::ANY_PATH . ':(?<line>\d+):\d+\z~', $line, $match) === 1
                && preg_match('~\A[a-z]+  (?<text>\S.*\S)  (?<rule>[\w-]+(?:\.[\w-]+)+)\z~', $message, $said) === 1) {
                // What it finds is a guess, so never an error.
                $found[] = ['file' => $match['file'], 'line' => (int) $match['line'], 'text' => $said['text'] . ' [' . $said['rule'] . ']', 'level' => 'warning', 'tip' => null];
                continue;
            }
            if ($file !== null && preg_match('~\A\s+(?<line>\d+):\d+\s+(?<level>error|warning|✖|⚠|×)\s+(?<text>\S.*)\z~u', $line, $match) === 1) {
                $found[] = ['file' => $file, 'line' => (int) $match['line'], 'text' => $match['text'], 'level' => $match['level'], 'tip' => null];
                continue;
            }
            if (preg_match(self::BROKE_OFF, $line) === 1) {
                $incomplete ??= trim($line);
                continue;
            }
            // Go explains a problem on indented lines below it. golangci-lint shows the code there, with a "^" under it.
            if ($last !== null && $message === $found[$last]['text'] && preg_match('~\A\t\s*(\S.*)\z~', $line, $match) === 1) {
                [$found[$last]['text'], $before] = rtrim($match[1]) === '^' ? [$before, $before] : [$found[$last]['text'] . ' ' . rtrim($match[1]), $found[$last]['text']];
                $message = $found[$last]['text'];
                continue;
            }
            foreach (self::ONE_LINE as $pattern) {
                // A stack trace of Go has the shape of a problem: "/p/main.go:2 +0x28".
                if (preg_match($pattern, $line, $match) !== 1 || preg_match('~\A\+0x[0-9a-f]+\z~', $match['text']) === 1) {
                    continue;
                }
                $cell = $match['cell'] ?? '';
                $row = ['file' => $match['file'], 'line' => (int) ($match['line'] ?? 0), 'text' => rtrim($match['text']) . ($cell === '' ? '' : ' (' . $cell . ')'), 'level' => $match['level'] ?? '', 'tip' => null];
                if (preg_match('~\Anote: (.+)\z~', $row['text'], $note) === 1) {
                    // A note explains the problem before it, on the same line or elsewhere.
                    if ($last !== null) {
                        $same = [$row['file'], $row['line']] === [$found[$last]['file'], $found[$last]['line']];
                        $found[$last]['tip'] = trim(($found[$last]['tip'] ?? '') . "\n" . ($same ? '' : $row['file'] . ':' . $row['line'] . ' ') . $note[1]);
                    }
                    continue 2;
                }
                $found[] = $row;
                $message = $before = $row['text'];
                continue 2;
            }
            if (trim($line) !== '' && preg_match('~\A\s*(?:\||\d+\s*\|)~', $line) !== 1) {
                $message = trim($line);
                if (preg_match(self::WHOLE_RUN, $line) === 1 && preg_match(self::SUMMARY, $line) !== 1) {
                    $general[] = $message;
                }
            }
            $file = preg_match('~\A(?:/|[A-Za-z]:|\.{0,2}[\w@-])(?:\S*|.*\.\w+)\z~', rtrim($line)) === 1 ? rtrim($line) : ($line === '' ? null : $file);
        }

        $problems = [];
        foreach ($found as $row) {
            $problem = self::problem($row);
            // A tool that writes to both streams says the same thing twice.
            $problems[serialize([$problem->file, $problem->line, $problem->text])] = $problem;
        }
        $general = array_values(array_unique($general));
        if ($problems === [] && ($exitCode !== 0 || self::isOtherFormat($stdout))) {
            return null;
        }
        // Only warnings, and an error that belongs to no file: that error is why the tool stopped.
        if ($exitCode !== 0 && $general !== [] && array_filter($problems, static fn (Problem $problem): bool => $problem->severity === Problem::ERROR) === []) {
            $incomplete ??= $general[0];
        }

        return new AnalyzerReport(array_values($problems), $general, $incomplete);
    }

    /** JSON and XML name files and lines too, but not in a way that is read here. */
    private static function isOtherFormat(string $printed): bool
    {
        $printed = trim($printed);

        return preg_match('~\A<(?:\?xml|checkstyle)\b~', $printed) === 1
            || is_array(json_decode($printed, true))
            || is_array(json_decode(strtok($printed, "\n") ?: '', true));
    }

    /** @param array{file: string, line: int, text: string, level: string, tip: string|null} $row */
    private static function problem(array $row): Problem
    {
        $text = $row['text'];
        $level = $row['level'];
        $rule = null;
        // "Error return value is not checked" is a sentence.
        if (preg_match('~\A(?!(?-i:Error [a-z]))(?:fatal )?(?<level>error|warning|information)(?:\[(?<rule>[\w-]+)\]| (?<code>[A-Z]+\d+))?:? (?<text>.+)\z~i', $text, $match) === 1) {
            $level = $match['level'];
            $rule = ($match['rule'] !== '' ? $match['rule'] : $match['code']) ?: null;
            $text = $match['text'];
        } elseif (preg_match('~\A(?<rule>[A-Z]{1,5}\d{2,5}):? (?:\[\*\] )?(?<text>.+)\z~', $text, $match) === 1) {
            [$rule, $text] = [$match['rule'], $match['text']];
        }
        if ($rule === null && preg_match('~\A(?<text>.*\S)\s+\[(?:(?<level>error|warning)/)?(?<rule>[\w@/-]+(?:\.[\w-]+)*)\]\z~i', $text, $match) === 1) {
            $text = $match['text'];
            $level = $match['level'] !== '' ? $match['level'] : $level;
            // Stylelint prints [error] where others print the rule.
            if (in_array(strtolower($match['rule']), [Problem::ERROR, Problem::WARNING], true)) {
                $level = $match['rule'];
            } else {
                $rule = $match['rule'];
            }
        }
        if ($rule === null && preg_match('~\A(?<text>.*\S)\s+\((?<rule>report\w+)\)\z~', $text, $match) === 1) {
            [$text, $rule] = [$match['text'], $match['rule']];
        }
        if ($rule === null && preg_match('~\A(?<text>.*\S)\s{2,}(?<rule>[a-z@][\w@/-]*)\z~', $text, $match) === 1) {
            [$text, $rule] = [$match['text'], $match['rule']];
        }

        return new Problem(
            $row['file'],
            $row['line'] > 0 ? $row['line'] : null,
            $text,
            in_array(strtolower($level), ['warning', 'information', 'w', '⚠'], true) ? Problem::WARNING : Problem::ERROR,
            $rule,
            $row['tip'],
        );
    }

    /** Blood names the place in the message too: "... at main.blood:16:22 (expr 0)". */
    private static function withoutPlace(string $message, string $file): string
    {
        return (string) preg_replace('~ at ' . preg_quote($file, '~') . ':\d+(?::\d+)?(?: \([^()]*\))?\z~', '', $message);
    }
}
