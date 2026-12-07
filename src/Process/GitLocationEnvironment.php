<?php

declare(strict_types=1);

namespace voku\AgentLoop\Process;

/**
 * The current process environment without the variables that tell Git where a repository is.
 *
 * Inherited from a Git hook or an outer tool, GIT_DIR, GIT_WORK_TREE, GIT_INDEX_FILE and the like make every git in a
 * child process act on that repository instead of the one its working directory belongs to. A child that is meant to
 * observe its own working directory runs with this environment, so Git discovers the repository from there (#1487).
 */
final class GitLocationEnvironment
{
    public const array KEYS = [
        'GIT_DIR',
        'GIT_WORK_TREE',
        'GIT_INDEX_FILE',
        'GIT_COMMON_DIR',
        'GIT_OBJECT_DIRECTORY',
        'GIT_ALTERNATE_OBJECT_DIRECTORIES',
        'GIT_PREFIX',
        'GIT_NAMESPACE',
        'GIT_CEILING_DIRECTORIES',
    ];

    /** @return array<string, string> */
    public static function withoutRepositoryLocation(): array
    {
        $environment = getenv();
        foreach (self::KEYS as $key) {
            unset($environment[$key]);
        }

        return $environment;
    }
}
