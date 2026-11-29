<?php

declare(strict_types=1);

namespace voku\AgentLoop\GitHooks;

/**
 * Runs the `post_commit` checks of `.agent-loop/githooks.json` once, after Git has written the commit.
 *
 * A post-commit check cannot undo or block the commit it inspects, so a failing check is reported and the run still
 * exits 0: the point is to notice a problem the moment it happens (for example loose objects written as 0-byte files
 * on a nearly full disk), not to turn a successful commit into an apparent failure. A check declared per file has no
 * staged file list here and is reported as skipped instead of being run with no argument.
 */
final readonly class PostCommitRunner
{
    /**
     * @param list<array{name: string, command: string, optional: bool, per_file: bool}> $checks the parsed `post_commit` checks
     * @param \Closure(string): int|null $commandRunner runs one command line and returns its exit status; the default
     *                                                  streams output and passes only the safe hook environment
     */
    public function __construct(
        private string $rootPath,
        private array $checks,
        private ?\Closure $commandRunner = null,
    ) {
    }

    /**
     * The checks could not run at all (for example an untrusted configuration). The commit already exists, so this is
     * reported on stderr and exits 0 like every other post-commit outcome.
     */
    public static function reportNotRun(string $reason): int
    {
        fwrite(\STDERR, 'post-commit checks not run: ' . $reason . "\n");

        return 0;
    }

    public function run(): int
    {
        $runner = $this->commandRunner ?? $this->defaultRunner();
        $failed = [];
        foreach ($this->checks as $check) {
            if ($check['per_file']) {
                echo 'post-commit: ' . $check['name'] . " skipped (per-file checks need staged files, which a post-commit hook does not have)\n";
                continue;
            }

            $exitCode = $runner($check['command']);
            if ($exitCode === 0) {
                echo 'post-commit: ' . $check['name'] . " ok\n";
                continue;
            }

            $failed[] = $check['name'];
            echo 'post-commit: ' . $check['name'] . ' failed (exit ' . $exitCode . ")\n";
        }

        if ($failed !== []) {
            echo 'post-commit: the commit was already written; ' . count($failed) . " check(s) reported a problem above.\n";
        }

        return 0;
    }

    /** @return \Closure(string): int */
    private function defaultRunner(): \Closure
    {
        return function (string $command): int {
            // A declared check is shell command text, as for pre-commit checks: run it through an explicit shell.
            $process = proc_open(['/bin/sh', '-c', $command], [0 => \STDIN, 1 => \STDOUT, 2 => \STDERR], $pipes, $this->rootPath, HookProcessEnvironment::inherited());
            if (!is_resource($process)) {
                return 127;
            }

            return proc_close($process);
        };
    }
}
