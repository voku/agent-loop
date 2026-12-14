<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;

/**
 * The one scan of the Contract directory behind every project-wide task list (`workflow status --all`,
 * `pipeline status --all`): the names of the task directories, nothing more. What a name must look like, and what
 * happens to one that does not, stays with each caller.
 */
final class ContractDirectoryScan
{
    /**
     * @return list<string> names of the visible task directories, in directory order; empty when there is no directory
     * @throws RuntimeException when the directory exists but cannot be listed: that must never read as "no tasks"
     */
    public static function directoryNames(string $root, string $failureMessage): array
    {
        if (!file_exists($root) && !is_link($root)) {
            return [];
        }
        $entries = is_dir($root) && !is_link($root) ? scandir($root) : false;
        if ($entries === false) {
            throw new RuntimeException($failureMessage);
        }

        $names = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.') || !is_dir($root . '/' . $entry)) {
                continue;
            }
            $names[] = (string) $entry;
        }

        return $names;
    }
}
