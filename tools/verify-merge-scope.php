<?php

declare(strict_types=1);

/**
 * Fails when merging a branch into its target would drop target work: a path that none of
 * the branch's own non-merge commits changed goes back to an earlier target version or is
 * deleted.
 *
 * A merge of the target into the branch can silently drop target work outside the
 * branch's scope (for example after an earlier `-s ours` merge leaves two merge bases):
 * Git reports no conflict, the branch's own tests still pass because the dropped tests
 * went with the dropped code, and the PR diff hides it among the reviewed changes (#1497,
 * #1533). This compares the paths the integration would change on the target with the
 * paths the branch's own commits changed; any extra path came from a merge. It fails when
 * such a path is back to an earlier version from the target's history or deleted; a path with
 * new content (a deliberate adaptation inside a merge, as in #1493) is listed for review.
 *
 * It cannot see a merge that drops part of a file the branch also changed, or that mixes a
 * drop with new content in one file; review and tests stay responsible for those.
 *
 * Usage: php tools/verify-merge-scope.php <target-ref> [head-ref] [repository-root]
 * Exit codes: 0 no dropped target work (paths a merge changed with new content are listed for review),
 * 1 a merge put a path back to an earlier target version or deleted it, 2 usage or Git error, or the
 * branch conflicts with the target (nothing to check until the branch resolves it).
 */

$target = $argv[1] ?? null;
$head = $argv[2] ?? 'HEAD';
$root = $argv[3] ?? dirname(__DIR__);
if ($target === null || $target === '' || str_starts_with($target, '-') || str_starts_with($head, '-')) {
    fwrite(STDERR, "Usage: php tools/verify-merge-scope.php <target-ref> [head-ref] [repository-root]\n");
    exit(2);
}

// Unquoted path output and literal pathspecs, so a path with non-ASCII or glob characters is looked up as itself.
$run = static function (string ...$args) use ($root): array {
    $process = proc_open(['git', '--literal-pathspecs', '-c', 'core.quotePath=false', '-C', $root, ...array_values($args)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        fwrite(STDERR, "merge-scope: cannot run git\n");
        exit(2);
    }
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return [proc_close($process), $out, $err];
};
$git = static function (string ...$args) use ($run): string {
    [$exitCode, $out, $err] = $run(...$args);
    if ($exitCode !== 0) {
        fwrite(STDERR, 'merge-scope: git ' . implode(' ', $args) . ' failed: ' . trim($err) . "\n");
        exit(2);
    }

    return $out;
};
$paths = static fn (string $out): array => array_values(array_unique(array_filter(explode("\n", $out), static fn (string $line): bool => $line !== '')));

$targetSha = trim($git('rev-parse', '--verify', '--end-of-options', $target . '^{commit}'));
$headSha = trim($git('rev-parse', '--verify', '--end-of-options', $head . '^{commit}'));

// The tree the target would have after the merge, without touching the work tree or the index.
// merge-tree exits 1 on a conflict: there is no integrated tree to check until the branch resolves it.
[$mergeExit, $mergeOut, $mergeErr] = $run('merge-tree', '--write-tree', '--name-only', '--no-messages', $targetSha, $headSha);
if ($mergeExit === 1) {
    $conflicted = array_slice(array_values(array_unique(array_filter(explode("\n", $mergeOut), static fn (string $line): bool => $line !== ''))), 1);
    fwrite(STDERR, sprintf("merge-scope: %s conflicts with %s in %d path(s); merge the target into the branch, resolve them and rerun:\n  %s\n", substr($headSha, 0, 12), substr($targetSha, 0, 12), count($conflicted), implode("\n  ", $conflicted)));
    exit(2);
}
if ($mergeExit !== 0) {
    fwrite(STDERR, 'merge-scope: git merge-tree failed: ' . trim($mergeErr) . "\n");
    exit(2);
}
$integrated = strtok($mergeOut, "\n");
$integrationPaths = $paths($git('diff', '--no-renames', '--name-only', $targetSha, (string) $integrated));
$branchPaths = $paths($git('log', '--no-merges', '--no-renames', '--format=', '--name-only', $targetSha . '..' . $headSha));

$extra = array_values(array_diff($integrationPaths, $branchPaths));
sort($extra);

// Only a merge changed these paths. A merge that puts a path back to an earlier version from the target's own
// history, or deletes it, dropped target work (#1497); new content is a deliberate merge adaptation to review.
$dropped = [];
$adapted = [];
foreach ($extra as $path) {
    $blob = trim($git('ls-tree', '--object-only', (string) $integrated, '--', $path));
    if ($blob === '') {
        $dropped[] = $path . ' (deleted)';
        continue;
    }
    $introducedAt = trim($git('log', '-1', '--format=%h', '--find-object=' . $blob, $targetSha, '--', $path));
    if ($introducedAt !== '') {
        $dropped[] = $path . ' (back to the version from ' . $introducedAt . ')';
    } else {
        $adapted[] = $path;
    }
}

$subject = sprintf('merging %s into %s', substr($headSha, 0, 12), substr($targetSha, 0, 12));
if ($adapted !== []) {
    fwrite(STDOUT, sprintf("merge-scope: %s: a merge into the branch, not its own commits, changed %d path(s) with new content; review them:\n  %s\n", $subject, count($adapted), implode("\n  ", $adapted)));
}
if ($dropped === []) {
    fwrite(STDOUT, sprintf("merge-scope: %s drops no target work (%d path(s) changed, %d by the branch's own commits)\n", $subject, count($integrationPaths), count($integrationPaths) - count($extra)));
    exit(0);
}

fwrite(STDOUT, sprintf("merge-scope: %s would undo target work in %d path(s) that no non-merge commit of the branch changed:\n  %s\n", $subject, count($dropped), implode("\n  ", $dropped)));
fwrite(STDOUT, "A merge into the branch put them back to an earlier target version or deleted them. Check `git diff <merge>^2 <merge> -- <path>` for each merge of the target, restore the target's version, and rerun.\n");
exit(1);
