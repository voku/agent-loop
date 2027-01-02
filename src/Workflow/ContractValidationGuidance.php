<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\Init\InitContractSettings;
use voku\AgentLoop\PathResolver;

/**
 * Compares a Contract's validation commands with what the project declares and what this machine can run,
 * before approval, so a gap shows on the approval card instead of failing late in a Run (GH-1208 slice B).
 *
 * Findings are deterministic facts, never authority: nothing is executed, refused or approved because of them,
 * and the Contract keeps its exact commands. They are:
 *
 * - `declared_check_missing`: a `contract.validation.checks` command is neither one of the Contract's commands, for
 *   acceptance or before review, nor left to external CI (`contract.validation.external_ci`, #1974);
 * - `preparation_missing`: an entry runs an executable from a Git-ignored path (such as `vendor/bin/…`)
 *   while no declared `contract.validation.prepare` command comes before it. A Run that validates a
 *   tracked-files export has no ignored files, so that entry would exit 127 there;
 * - `not_runnable`: the entry's executable is neither on this machine's `PATH`, a shell builtin, nor an
 *   existing file, for example prose such as "Exact-head consumer workflow passes", or it is an interpreter whose
 *   script is a Git-ignored file that is missing, such as `php vendor/bin/phpstan` without PHPStan. A missing script
 *   that Git would track is not judged, because the task may be the one that adds it.
 *
 * The declared guidance is read from `.agent-loop/init.json` as committed at the Contract's base commit, like
 * `contract.focused_test_paths`, so an uncommitted edit cannot change it. The other two checks describe this
 * machine and working tree: `not_runnable` depends on `PATH` and existing files, `preparation_missing` on the
 * working tree's ignore rules, so they can differ between machines. Commands are compared exactly, after
 * trimming and dropping leading `NAME=value` environment assignments: `COMPOSER_ALLOW_SUPERUSER=1 composer ci`
 * matches a declared `composer ci`, but `composer install --no-interaction` does not match `composer install`. Only the first
 * simple command of an entry is inspected; one that is computed (`$VAR`, a backtick, a glob) or opens with
 * `!`, `#` or a subshell is not judged.
 */
final readonly class ContractValidationGuidance
{
    public const string DECLARED_CHECK_MISSING = 'declared_check_missing';
    public const string PREPARATION_MISSING = 'preparation_missing';
    public const string NOT_RUNNABLE = 'not_runnable';

    /** The label every surface prints before externalCiEntries(). */
    public const string EXTERNAL_CI_LABEL = 'Left to external CI, not verified by agent-loop';

    /** Shell builtins and keywords that may start a validation entry; they are never looked up on PATH. */
    private const array SHELL_WORDS = [
        '.', ':', '[', '[[', 'alias', 'bg', 'break', 'builtin', 'case', 'cd', 'command', 'continue', 'coproc',
        'declare', 'dirs', 'echo', 'env', 'eval', 'exec', 'exit', 'export', 'false', 'fg', 'for', 'function',
        'getopts', 'hash', 'if', 'jobs', 'let', 'local', 'popd', 'printf', 'pushd', 'pwd', 'read', 'readonly',
        'return', 'select', 'set', 'shift', 'shopt', 'source', 'test', 'time', 'times', 'trap', 'true', 'type',
        'typeset', 'ulimit', 'umask', 'unalias', 'unset', 'until', 'wait', 'while',
    ];

    /** @param string|null $searchPath the `PATH` to resolve bare executables in; null means this process's `PATH` */
    public function __construct(private string $rootPath, private ?string $searchPath = null)
    {
    }

    /**
     * @param list<string> $validation the Contract's validation commands, in order
     * @param list<string> $preReview the commands it runs before review; they count as run, and are not judged themselves
     *
     * @return array{
     *     base_commit: string|null,
     *     prepare: list<string>,
     *     checks: list<string>,
     *     warnings: list<string>,
     *     findings: list<array{code: string, entry: int|null, command: string, executable: string|null}>
     * }
     */
    public function evaluate(array $validation, ?string $baseCommit, array $preReview = []): array
    {
        $settings = new InitContractSettings($this->rootPath);
        $declared = $settings->committedValidation($baseCommit);
        $external = $settings->committedExternalChecks($baseCommit);
        $externalCommands = array_map(self::comparable(...), array_column($external['checks'], 'command'));
        $commands = array_map(trim(...), $validation);
        $comparable = array_map(self::comparable(...), $commands);
        $prepare = array_map(self::comparable(...), $declared['prepare']);
        $covered = [...$comparable, ...array_map(self::comparable(...), $preReview), ...$externalCommands];
        $findings = [];
        foreach ($declared['checks'] as $check) {
            if (!in_array(self::comparable($check), $covered, true)) {
                $findings[] = ['code' => self::DECLARED_CHECK_MISSING, 'entry' => null, 'command' => $check, 'executable' => null];
            }
        }

        $preparedSoFar = false;
        foreach ($commands as $index => $command) {
            $executable = self::executable($command);
            if ($executable !== null) {
                $code = $this->executableFinding($executable, $declared['prepare'] !== [], $preparedSoFar);
                $script = $code === null && !$preparedSoFar ? self::script($comparable[$index]) : null;
                if ($script !== null && !is_file($this->rootPath . '/' . $script) && GitWorkTree::ignores($this->rootPath, $script)) {
                    $code = self::NOT_RUNNABLE;
                    $executable = $script;
                }
                if ($code !== null) {
                    $findings[] = ['code' => $code, 'entry' => $index + 1, 'command' => $command, 'executable' => $executable];
                }
            }
            $preparedSoFar = $preparedSoFar || in_array($comparable[$index], $prepare, true);
        }

        return [
            'base_commit' => $baseCommit,
            'prepare' => $declared['prepare'],
            'checks' => $declared['checks'],
            'warnings' => [...$declared['warnings'], ...$external['warnings']],
            'findings' => $findings,
        ];
    }

    /**
     * The checks this Contract leaves to the project's external CI (#1974): declared in `contract.validation.external_ci`
     * at its base commit and run by neither of its command lists. A command the Contract lists stays a Loop check.
     *
     * @return list<array{command: string, ci_file: string, verified_by_loop: false}>
     */
    public function leftToExternalCi(TaskContract $contract): array
    {
        $own = array_map(self::comparable(...), [...$contract->validation, ...$contract->preReviewValidation]);
        $left = [];
        foreach ((new InitContractSettings($this->rootPath))->committedExternalChecks($contract->baseCommit)['checks'] as $check) {
            if (!in_array(self::comparable($check['command']), $own, true)) {
                $left[] = [...$check, 'verified_by_loop' => false];
            }
        }

        return $left;
    }

    /**
     * One `command (CI file)` text per check, from a report, summary or card subject; [] when it carries none.
     *
     * @param array<array-key, mixed> $source
     *
     * @return list<string>
     */
    public static function externalCiEntries(array $source): array
    {
        $entries = [];
        foreach (is_array($source['external_ci'] ?? null) ? $source['external_ci'] : [] as $check) {
            if (is_array($check) && is_string($check['command'] ?? null) && is_string($check['ci_file'] ?? null)) {
                $entries[] = $check['command'] . ' (' . $check['ci_file'] . ')';
            }
        }

        return $entries;
    }

    /**
     * Every line `workflow plan` and `quick` print for an evaluation: the config warnings, with their own
     * `[WARN] ` prefix dropped and the committed source named as `workflow plan` does for focused-test
     * globs, then one line per finding.
     *
     * @param array{warnings: list<string>, findings: list<array{code: string, entry: int|null, command: string, executable: string|null}>} $evaluation
     *
     * @return list<string>
     */
    public static function outputLines(array $evaluation): array
    {
        return [
            ...array_map(static fn (string $warning): string => (str_starts_with($warning, '[WARN] ') ? substr($warning, 7) : $warning)
                . ' (in .agent-loop/init.json as committed at the Contract base commit)', $evaluation['warnings']),
            ...self::warningLines($evaluation['findings']),
        ];
    }

    /**
     * One line per finding, for `workflow plan` and `quick` output.
     *
     * @param list<array{code: string, entry: int|null, command: string, executable: string|null}> $findings
     *
     * @return list<string>
     */
    public static function warningLines(array $findings): array
    {
        return array_map(static fn (array $finding): string => match ($finding['code']) {
            self::DECLARED_CHECK_MISSING => sprintf(
                'validation omits the project check declared in contract.validation.checks: %s',
                $finding['command'],
            ),
            self::PREPARATION_MISSING => sprintf(
                'validation #%d runs %s from a Git-ignored path, and no contract.validation.prepare command comes before it; validation of a tracked-files export would not find it: %s',
                $finding['entry'] ?? 0,
                $finding['executable'] ?? '',
                $finding['command'],
            ),
            default => sprintf(
                str_contains($finding['executable'] ?? '', '/')
                    ? 'validation #%d does not start with a runnable command (%s does not exist or is not executable; if it is a dependency, prepare it first or declare its preparation in contract.validation.prepare): %s'
                    : 'validation #%d does not start with a runnable command (%s is not on this machine\'s PATH or a shell builtin): %s',
                $finding['entry'] ?? 0,
                $finding['executable'] ?? '',
                $finding['command'],
            ),
        }, $findings);
    }

    /**
     * Whether an unquoted `|` stands inside a word, as in `--filter Nth|Split` (#2064). The shell reads it as a pipe and
     * takes the exit code of the last command only, so such a check never passes, or passes although the tests fail.
     *
     * A `|` with a space beside it, `||`, `>|`, and a quoted or escaped `|` are not meant. A command with `$(` or a
     * backtick is not judged, because quotes start anew inside it. This is no shell parser: a `|` that is no pipe, as in
     * a `case` pattern, a comment or `${…}`, is reported too, and the quoted command of `sh -c "…"` is not looked into.
     */
    public static function hasPipeInsideAWord(string $command): bool
    {
        if (str_contains($command, '$(') || str_contains($command, '`')) {
            return false;
        }
        $unquoted = preg_replace('/\\\\.|\'[^\']*+\'|"(?:[^"\\\\]++|\\\\.)*+"/s', 'x', $command) ?? $command;

        return preg_match('/[^\s|>]\|[^\s|]/', $unquoted) === 1;
    }

    /** The script of a command such as `php vendor/bin/phpstan analyse`: a plain path below the project, right after its interpreter. */
    private static function script(string $command): ?string
    {
        return preg_match('~^(?:php|python|node|ruby|perl|bash|sh)[\d.]*[ \t]+(?:-d[ \t]*[\w.=-]+[ \t]+)*+(?:\./)*+([\w.@][\w.@+-]*(?:/[\w.@+-]+)+)(?=[ \t]|$)~D', $command, $match) === 1 ? $match[1] : null;
    }

    private function executableFinding(string $executable, bool $prepareDeclared, bool $preparedSoFar): ?string
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            // A native Windows path such as `.\vendor\bin\phpunit.bat` is a path, not a bare name.
            $executable = str_replace('\\', '/', $executable);
        }
        if (str_starts_with($executable, '/') || preg_match('#^[A-Za-z]:/#', $executable) === 1) {
            return self::runnableFile($executable) ? null : self::NOT_RUNNABLE;
        }
        if (!str_contains($executable, '/')) {
            return in_array($executable, self::SHELL_WORDS, true) || $this->onSearchPath($executable) ? null : self::NOT_RUNNABLE;
        }

        $relative = preg_replace('#^(\./)+#', '', $executable) ?? $executable;
        $ignored = GitWorkTree::ignores($this->rootPath, $relative);
        if ($ignored && $prepareDeclared && !$preparedSoFar) {
            return self::PREPARATION_MISSING;
        }
        // Joined by hand: PathResolver::join() turns every backslash into a separator, but on Unix a backslash is part
        // of a file name. On Windows, separators were already normalised above.
        if (self::runnableFile(rtrim($this->rootPath, '/') . '/' . $relative) || ($ignored && $preparedSoFar)) {
            return null;
        }

        return self::NOT_RUNNABLE;
    }

    /** A file the shell can start: Unix needs the execute bit, Windows has none. */
    private static function runnableFile(string $path): bool
    {
        return is_file($path) && (DIRECTORY_SEPARATOR === '\\' || is_executable($path));
    }

    /**
     * A command as compared with declared guidance: trimmed, with leading `NAME=value` environment assignments
     * removed, so `COMPOSER_ALLOW_SUPERUSER=1 composer ci` satisfies a declared `composer ci`. Only plain values
     * (letters, digits and `_.,:/@%+=-`) are recognised: a quote, `$`, `;`, `#` or any other shell operator leaves the
     * command compared as written, so `X=1;# composer ci`, where the check is a comment, never counts as present.
     */
    private static function comparable(string $command): string
    {
        return preg_replace('/^(?:[A-Za-z_][A-Za-z0-9_]*=[A-Za-z0-9_.,:\/@%+=-]*[ \t]+)+/', '', trim($command)) ?? trim($command);
    }

    /** Resolved like `HostRuntimeProbe`: with `PATHEXT` extensions on Windows, where the executable bit does not exist. */
    private function onSearchPath(string $name): bool
    {
        $searchPath = $this->searchPath ?? (string) getenv('PATH');
        $extensions = [''];
        if (DIRECTORY_SEPARATOR === '\\') {
            $pathExt = getenv('PATHEXT');
            $extensions = ['', ...(is_string($pathExt) && $pathExt !== ''
                ? array_values(array_filter(explode(';', $pathExt), static fn (string $value): bool => $value !== ''))
                : ['.COM', '.EXE', '.BAT', '.CMD'])];
        }
        foreach (explode(PATH_SEPARATOR, $searchPath) as $directory) {
            if ($directory === '') {
                continue;
            }
            foreach ($extensions as $extension) {
                $candidate = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $name . $extension;
                if (is_file($candidate) && (DIRECTORY_SEPARATOR === '\\' || is_executable($candidate))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The executable of the entry's first simple command, after leading `NAME=value` assignments;
     * null when it starts with an operator or is computed, which this check does not judge.
     */
    private static function executable(string $command): ?string
    {
        $offset = 0;
        $length = strlen($command);
        while (true) {
            while ($offset < $length && ctype_space($command[$offset])) {
                ++$offset;
            }
            $word = '';
            $quote = null;
            for (; $offset < $length; ++$offset) {
                $char = $command[$offset];
                if ($quote !== null) {
                    if ($char === $quote) {
                        $quote = null;
                    } else {
                        $word .= $char;
                    }

                    continue;
                }
                if ($char === "'" || $char === '"') {
                    $quote = $char;

                    continue;
                }
                // cmd.exe runs the command on Windows, where a backslash separates path segments and escapes nothing.
                if ($char === '\\' && DIRECTORY_SEPARATOR === '/' && $offset + 1 < $length) {
                    $word .= $command[++$offset];

                    continue;
                }
                if (ctype_space($char) || str_contains(';&|<>()', $char)) {
                    break;
                }
                $word .= $char;
            }
            if ($word === '' || $word === '!' || str_starts_with($word, '#') || strpbrk($word, '$`*?[{~') !== false) {
                return null;
            }
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*=/', $word) !== 1) {
                return $word;
            }
        }
    }
}
