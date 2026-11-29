<?php

declare(strict_types=1);

namespace voku\AgentLoop\GitHooks;

/**
 * Runs the configured `post_commit` checks after Git recorded a commit.
 *
 * A post-commit hook cannot undo the commit, so a check only reports: its output is shown
 * and a non-zero exit is named, but the runner itself always succeeds.
 */
final readonly class PostCommitRunner
{
    public function __construct(private GitHookConfig $config)
    {
    }

    /**
     * @param callable(string): int|null $commandRunner
     */
    public function run(?callable $commandRunner = null): int
    {
        $runner = $commandRunner ?? HookProcessEnvironment::passthru(...);

        foreach ($this->config->postCommitChecks as $check) {
            $exitCode = $runner($check['command']);
            if ($exitCode !== 0) {
                echo '[WARN] post-commit: ' . $check['name'] . ' exited with ' . $exitCode . "; the commit is already recorded.\n";
            }
        }

        return 0;
    }
}
