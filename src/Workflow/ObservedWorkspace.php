<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;

/**
 * The checkout whose content one `finish --workspace` call observes (#1487).
 *
 * The owner checkout stays the authority root: every store, review report, receipt, Session and Learning
 * decision is read and written there. Only content observation (the implementation snapshot, the declared
 * validation's working directory, the close-gate drift comparison and the review diff) moves to the named
 * registered worktree, and only while the operation runs. Nothing persists the workspace.
 *
 * finish reads the snapshot through many owners (manifest projection, close gate, review acknowledgement,
 * Learning); one binding consulted where content is read keeps all of them on the same tree, so none of them
 * can bind evidence to the owner checkout's merged content by accident.
 */
final class ObservedWorkspace
{
    /** @var array<string, string> real authority root => real observed workspace */
    private static array $bindings = [];

    /** @var array<string, true> real authority roots whose binding outlives during() until retaining() ends */
    private static array $retained = [];

    /**
     * Run `$operation` while content readers for `$authorityRoot` observe `$workspace`. The caller has
     * already verified that `$workspace` is a registered worktree holding the reviewed candidate.
     *
     * @param callable(): int $operation
     */
    public static function during(string $authorityRoot, string $workspace, callable $operation): int
    {
        $root = self::real($authorityRoot);
        $observed = self::real($workspace);
        if (isset(self::$bindings[$root])) {
            throw new RuntimeException('An observed workspace is already bound for ' . $root . '; finish --workspace does not nest.');
        }
        self::$bindings[$root] = $observed;
        try {
            return $operation();
        } finally {
            if (!isset(self::$retained[$root])) {
                unset(self::$bindings[$root]);
            }
        }
    }

    /**
     * Run `$operation` so that a binding which during() makes inside it stays until `$operation` returns. The
     * front door builds read-only presentation (the review page, decision card) after finish itself has returned;
     * that presentation must observe the same reviewed content as finish did.
     *
     * @param callable(): int $operation
     */
    public static function retaining(string $authorityRoot, callable $operation): int
    {
        $root = realpath($authorityRoot);
        if ($root === false || isset(self::$retained[$root])) {
            return $operation();
        }
        self::$retained[$root] = true;
        try {
            return $operation();
        } finally {
            unset(self::$retained[$root], self::$bindings[$root]);
        }
    }

    /** Where content under `$rootPath` is observed: the bound workspace, or `$rootPath` itself. */
    public static function contentRoot(string $rootPath): string
    {
        return self::bound($rootPath) ?? $rootPath;
    }

    /** The workspace bound for `$rootPath`, or null when content is observed at the root itself. */
    public static function bound(string $rootPath): ?string
    {
        if (self::$bindings === []) {
            return null;
        }
        $root = realpath($rootPath);

        return $root === false ? null : (self::$bindings[$root] ?? null);
    }

    private static function real(string $path): string
    {
        $real = realpath($path);
        if ($real === false || !is_dir($real)) {
            throw new RuntimeException('Observed workspace path does not exist: ' . $path);
        }

        return $real;
    }
}
