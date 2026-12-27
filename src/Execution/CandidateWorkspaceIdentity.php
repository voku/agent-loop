<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

use RuntimeException;
use voku\AgentLoop\GitHooks\GitHookConfig;
use voku\AgentLoop\ProjectLayout;

/**
 * Observes which governed candidate a workspace actually holds.
 *
 * The identity is the content-addressed `git-tree-v1:<base>:<tree>` form that execution consumers report for
 * mutating stages: the workspace's files (tracked and untracked, honouring ignore rules) staged into a private
 * index on top of the governed base commit. Loop recomputes it itself, so a consumer-supplied path is evidence
 * only after its content matches the candidate the Run already accepted. Loop's own state root is excluded: it is
 * governance state that Loop itself writes while verifying, not candidate content. The repository configuration
 * that lives below it ({@see self::REPOSITORY_CONFIGURATION}) is the exception: it is tracked with the code, Loop
 * does not write it during a Run, and a Contract that changes it must have that change reviewed and verified.
 */
final readonly class CandidateWorkspaceIdentity
{
    /** @var non-empty-list<non-empty-string> */
    public const array REPOSITORY_CONFIGURATION = [GitHookConfig::DEFAULT_PATH, ProjectLayout::CONFIG_RELATIVE];

    /**
     * Observes the `git-tree-v1:<base>:<tree>` candidate the workspace holds on top of the governed base.
     *
     * With a non-empty `$scopePaths` the candidate is the base overlaid with only those paths from the workspace, so
     * files other tasks keep uncommitted in a shared checkout never become part of it.
     *
     * @param list<string> $scopePaths literal repository-relative paths of the approved Contract scope
     */
    public function observe(string $workspace, ?string $baseCommit, ?string $excludedStatePath = null, array $scopePaths = []): string
    {
        if ($baseCommit === null || preg_match('/^[0-9a-f]{40,64}$/', $baseCommit) !== 1) {
            throw new RuntimeException('STALE_CANDIDATE: observing a candidate requires an exact governed base commit.');
        }

        return 'git-tree-v1:' . $baseCommit . ':' . $this->tree($workspace, $baseCommit, $excludedStatePath, $scopePaths);
    }

    /**
     * Returns the `git-tree-v1:<base>:<tree>` identity it observed and proved, the same value {@see self::observe()}
     * yields for these arguments, so a caller need not observe the workspace again right after the check.
     *
     * @param list<string> $scopePaths when non-empty, the workspace is compared with the candidate on those paths only
     */
    public function assertHolds(string $workspace, ?string $baseCommit, string $candidateRevision, ?string $excludedStatePath = null, array $scopePaths = []): string
    {
        if ($baseCommit === null || preg_match('/^[0-9a-f]{40,64}$/', $baseCommit) !== 1) {
            throw new RuntimeException('STALE_CANDIDATE: verify requires an exact governed base commit.');
        }

        $observedTree = $this->tree($workspace, $baseCommit, $excludedStatePath, $scopePaths);
        $expectedTree = $this->expectedTree($workspace, $baseCommit, $candidateRevision);

        if (!hash_equals($expectedTree, $observedTree)) {
            throw new RuntimeException(sprintf(
                'CANDIDATE_MISMATCH: verify workspace %s holds git-tree-v1:%s:%s, not the governed candidate %s.',
                $workspace,
                $baseCommit,
                $observedTree,
                $candidateRevision,
            ));
        }

        return 'git-tree-v1:' . $baseCommit . ':' . $observedTree;
    }

    /**
     * Normalizes approved Contract scope entries the way hand-written Contracts spell them: backslashes become `/`, a
     * leading `./` and trailing `/` are dropped. An entry naming the whole repository (`.`) yields an empty scope, which
     * keeps the exact whole-tree identity. Absolute and escaping entries are kept so that they are refused.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    public static function normalizeScope(array $paths): array
    {
        $normalized = [];
        foreach ($paths as $path) {
            $path = str_replace('\\', '/', trim($path));
            while (str_starts_with($path, './')) {
                $path = substr($path, 2);
            }
            if ($path === '.') {
                return [];
            }
            $path = $path === '/' ? $path : rtrim($path, '/');
            $normalized[] = $path;
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Whether the workspace differs from the governed base on paths outside the approved scope (a shared checkout).
     *
     * @param list<string> $scopePaths
     */
    public function differsOutsideScope(string $workspace, string $baseCommit, ?string $excludedStatePath, array $scopePaths): bool
    {
        return !hash_equals(
            $this->tree($workspace, $baseCommit, $excludedStatePath, $scopePaths),
            $this->tree($workspace, $baseCommit, $excludedStatePath, []),
        );
    }

    /**
     * The commit for the accepted candidate when the workspace's committed HEAD already holds it merged with other
     * committed work on the approved scope (a squash merge next to another task's changelog entry), otherwise null.
     *
     * Every path the candidate changed from the base must be in the scope, the scope must have no uncommitted or
     * untracked change, and HEAD's version of each such path must hold the candidate's change from the base next
     * to lines only inserted ({@see self::headHoldsChange()}). The returned commit has exactly the candidate tree on the governed
     * base, deterministic author/committer data, and no ref points at it: it only names the reviewed content.
     *
     * @param list<string> $scopePaths literal repository-relative paths of the approved Contract scope (non-empty)
     */
    public function mergedCandidateCommit(string $workspace, string $baseCommit, string $candidateRevision, array $scopePaths): ?string
    {
        if ($scopePaths === [] || hash_equals($baseCommit, $candidateRevision)) {
            return null;
        }
        $this->assertSafeScope($scopePaths);
        $head = $this->git($workspace, ['rev-parse', '--verify', 'HEAD']);
        if (!hash_equals($baseCommit, $head)) {
            $this->assertDescendsFrom($workspace, $head, $baseCommit);
        }
        $candidateTree = $this->candidateTree($baseCommit, $candidateRevision);
        // Every scope path, not only those present now: a staged deletion of a committed file must count too.
        if ($this->git($workspace, ['--literal-pathspecs', 'status', '--porcelain=v1', '-z', '--untracked-files=all', '--', ...$scopePaths], [], false) !== '') {
            return null;
        }
        // The files themselves, read through a private index, so skip-worktree or assume-unchanged flags in the real
        // index cannot hide an edit from the check above.
        if (!hash_equals($this->git($workspace, ['rev-parse', '--verify', 'HEAD^{tree}']), $this->tree($workspace, $head, null, $scopePaths))) {
            return null;
        }

        $changed = $this->git($workspace, ['diff-tree', '-r', '--no-renames', '--name-only', '-z', $baseCommit . '^{tree}', $candidateTree], [], false);
        $paths = array_values(array_filter(explode("\0", $changed), static fn (string $path): bool => $path !== ''));
        if ($paths === []) {
            return null;
        }
        foreach ($paths as $path) {
            if (!$this->scopeCovers($scopePaths, $path) || !$this->headHoldsChange($workspace, $baseCommit, $candidateTree, $path)) {
                return null;
            }
        }

        return $this->git($workspace, ['commit-tree', $candidateTree, '-p', $baseCommit, '-m', 'agent-loop: reviewed candidate ' . $candidateRevision], [
            'GIT_AUTHOR_NAME' => 'agent-loop',
            'GIT_AUTHOR_EMAIL' => 'agent-loop@localhost',
            'GIT_AUTHOR_DATE' => '@0 +0000',
            'GIT_COMMITTER_NAME' => 'agent-loop',
            'GIT_COMMITTER_EMAIL' => 'agent-loop@localhost',
            'GIT_COMMITTER_DATE' => '@0 +0000',
        ]);
    }

    /**
     * Whether HEAD's version of `$path` holds the candidate's change of it from the base, next to other inserted
     * lines (another task's changelog entry). HEAD must be the candidate's version with lines only inserted, none of
     * them a line the candidate removed from the base (which would undo a reviewed deletion, or be the base itself),
     * and with the candidate's file mode and type. Anything else, binary content, or a path deleted on one side
     * only is not an adoption, so the drift gate keeps its usual kinds there.
     */
    private function headHoldsChange(string $workspace, string $baseCommit, string $candidateTree, string $path): bool
    {
        $candidate = $this->entry($workspace, $candidateTree, $path);
        $head = $this->entry($workspace, 'HEAD', $path);
        if ($candidate === $head) {
            return true; // identical mode and content, or deleted in both
        }
        if ($candidate === null || $head === null || $candidate['mode'] !== $head['mode'] || $candidate['type'] !== 'blob' || $head['type'] !== 'blob') {
            return false; // deleted on one side, another mode, or a gitlink/tree that is not identical
        }
        $numstat = $this->git($workspace, ['diff', '--no-ext-diff', '--no-textconv', '--no-renames', '--numstat', $candidate['id'], $head['id']]);
        if (preg_match('/^\d+\t0\t/', $numstat) !== 1) {
            return false;
        }
        $base = $this->entry($workspace, $baseCommit, $path);
        if ($base === null) {
            return true; // the candidate added the file: it removed nothing that could come back
        }
        $removed = $this->diffLines($workspace, $base['id'], $candidate['id'], '-');
        $inserted = $this->diffLines($workspace, $candidate['id'], $head['id'], '+');

        return array_intersect_key($removed, $inserted) === [];
    }

    /**
     * The distinct lines a zero-context diff marks with `$sign` (`-` removed, `+` added), as keys.
     *
     * @return array<string, true>
     */
    private function diffLines(string $workspace, string $from, string $to, string $sign): array
    {
        $diff = $this->git($workspace, ['diff', '--no-ext-diff', '--no-textconv', '--no-color', '-U0', $from, $to], [], false);
        $lines = [];
        $inHunks = false;
        foreach (explode("\n", $diff) as $line) {
            // Everything before the first hunk is the one file header (`--- a/...`, `+++ b/...`); after it a line
            // starting `--- ` is content (`-- x` removed), never a header.
            if (str_starts_with($line, '@@')) {
                $inHunks = true;

                continue;
            }
            if ($inHunks && $line !== '' && $line[0] === $sign) {
                $lines[substr($line, 1)] = true;
            }
        }

        return $lines;
    }

    /**
     * The tree entry of `$path` in `$treeish` (mode, object type and id), or null only when the path is absent there.
     *
     * @return array{mode: string, type: string, id: string}|null
     */
    private function entry(string $workspace, string $treeish, string $path): ?array
    {
        $entry = $this->git($workspace, ['--literal-pathspecs', 'ls-tree', '-z', $treeish, '--', $path], [], false);
        if ($entry === '') {
            return null;
        }
        if (preg_match('/^(\d+) (blob|commit|tree) ([0-9a-f]{40,64})\t/', $entry, $match) !== 1) {
            throw new RuntimeException('STALE_CANDIDATE: unexpected tree entry for ' . $path . ' in ' . $treeish . '.');
        }

        return ['mode' => $match[1], 'type' => $match[2], 'id' => $match[3]];
    }

    /** Writes the files of an accepted candidate into an empty directory, without registering a Git worktree. */
    public function exportCandidate(string $workspace, string $baseCommit, string $candidateRevision, string $destination): void
    {
        $tree = $this->expectedTree($workspace, $baseCommit, $candidateRevision);
        $index = tempnam(sys_get_temp_dir(), 'agent-loop-export-index-');
        if (!is_string($index) || !unlink($index)) {
            throw new RuntimeException('Unable to prepare a private Git index for the candidate export.');
        }
        $environment = ['GIT_INDEX_FILE' => $index];
        try {
            $this->git($workspace, ['read-tree', $tree], $environment);
            $this->git($workspace, ['checkout-index', '-a', '--prefix=' . rtrim($destination, '/') . '/'], $environment);
        } finally {
            if (is_file($index)) {
                unlink($index);
            }
        }
    }

    /** Refuse tracked candidate files changed in a disposable validation export. */
    /** @param list<string> $scopePaths */
    public function assertExportHolds(string $workspace, string $baseCommit, string $candidateRevision, string $destination, array $scopePaths): void
    {
        $tree = $this->expectedTree($workspace, $baseCommit, $candidateRevision);
        $index = tempnam(sys_get_temp_dir(), 'agent-loop-export-check-');
        if (!is_string($index) || !unlink($index)) {
            throw new RuntimeException('Unable to prepare a private Git index for candidate export verification.');
        }
        $environment = ['GIT_INDEX_FILE' => $index];
        try {
            $this->git($workspace, ['read-tree', $tree], $environment);
            $changed = $this->git($workspace, ['--work-tree=' . $destination, 'diff', '--no-ext-diff', '--name-only', '-z', '--'], $environment, false);
            $untracked = $this->git($workspace, ['--work-tree=' . $destination, 'ls-files', '--others', '--exclude-standard', '-z', '--', '.'], $environment, false);
            $untrackedCandidateFile = false;
            foreach (explode("\0", $untracked) as $path) {
                foreach ($scopePaths as $scope) {
                    if ($path === $scope || str_starts_with($path, rtrim($scope, '/') . '/')) {
                        $untrackedCandidateFile = true;
                        break 2;
                    }
                }
            }
            if ($scopePaths === []) {
                $untrackedCandidateFile = $untracked !== '';
            }
            if ($changed !== '' || $untrackedCandidateFile) {
                throw new RuntimeException('CANDIDATE_MISMATCH: a declared validation command changed candidate files in the export.');
            }
        } finally {
            if (is_file($index)) {
                unlink($index);
            }
        }
    }

    /** The `git-tree-v1:<base>:<tree>` form of an accepted stage candidate, which is a bare base commit while nothing changed. */
    public function normalize(string $workspace, string $baseCommit, string $candidateRevision): string
    {
        return 'git-tree-v1:' . $baseCommit . ':' . $this->expectedTree($workspace, $baseCommit, $candidateRevision);
    }

    /** Ensure a candidate workspace belongs to the owner's Git repository. */
    public function assertSameRepository(string $ownerWorkspace, string $candidateWorkspace): void
    {
        $candidatePrefix = $this->git($candidateWorkspace, ['rev-parse', '--show-prefix'], [], false);
        $candidateReal = realpath($candidateWorkspace);
        if (!is_string($candidateReal) || ($candidatePrefix !== "\n" && $candidatePrefix !== "\r\n")) {
            throw new RuntimeException('STALE_CANDIDATE: candidate workspace must be the root of its Git worktree.');
        }

        $ownerCommonDir = $this->gitPath($ownerWorkspace, ['rev-parse', '--path-format=absolute', '--git-common-dir']);
        $candidateCommonDir = $this->gitPath($candidateWorkspace, ['rev-parse', '--path-format=absolute', '--git-common-dir']);
        $ownerReal = realpath($ownerCommonDir);
        $candidateCommonReal = realpath($candidateCommonDir);
        if (!is_string($ownerReal) || !is_string($candidateCommonReal) || !hash_equals($ownerReal, $candidateCommonReal)) {
            throw new RuntimeException('STALE_CANDIDATE: candidate workspace is not a linked worktree of the owner repository.');
        }

        $registered = $this->git($ownerWorkspace, ['worktree', 'list', '--porcelain', '-z'], [], false);
        foreach (explode("\0", $registered) as $entry) {
            if (!str_starts_with($entry, 'worktree ')) {
                continue;
            }

            $registeredRoot = realpath(substr($entry, strlen('worktree ')));
            if (is_string($registeredRoot) && hash_equals($registeredRoot, $candidateReal)) {
                return;
            }
        }

        throw new RuntimeException('STALE_CANDIDATE: candidate workspace is not a registered linked worktree of the owner repository.');
    }

    /** Whether $workspace is a linked worktree, not the repository's main checkout. */
    public function isLinkedWorktree(string $workspace): bool
    {
        $gitDir = realpath($this->gitPath($workspace, ['rev-parse', '--path-format=absolute', '--git-dir']));
        $commonDir = realpath($this->gitPath($workspace, ['rev-parse', '--path-format=absolute', '--git-common-dir']));

        return is_string($gitDir) && is_string($commonDir) && !hash_equals($commonDir, $gitDir);
    }

    /**
     * Register a new linked worktree of the owner's repository at $path, detached at $baseCommit (#1724). Git refuses
     * an existing non-empty $path, so nothing already there is overwritten.
     */
    public function addDetachedWorktree(string $ownerWorkspace, string $path, string $baseCommit): void
    {
        $this->git($ownerWorkspace, ['worktree', 'add', '--detach', '--quiet', $path, $baseCommit . '^{commit}']);
    }

    /** Whether $workspace holds work that $baseCommit has not: changed or untracked files, or commits of its own. */
    public function holdsWork(string $workspace, string $baseCommit): bool
    {
        return $this->changedPaths($workspace) !== []
            || trim($this->git($workspace, ['rev-list', '--max-count=1', 'HEAD', '--not', $baseCommit . '^{commit}'])) !== '';
    }

    /**
     * The paths `git status` reports in $workspace, untracked files included and ignored files left out (#1724): what
     * a change there would add to the candidate.
     *
     * @return list<string>
     */
    public function changedPaths(string $workspace): array
    {
        $records = explode("\0", $this->git($workspace, ['status', '--porcelain=v1', '-z', '--untracked-files=all'], [], false));
        $paths = [];
        for ($index = 0, $count = count($records); $index < $count; ++$index) {
            $record = $records[$index];
            if (strlen($record) < 4) {
                continue;
            }
            $paths[] = substr($record, 3);
            if (in_array($record[0], ['R', 'C'], true) || in_array($record[1], ['R', 'C'], true)) {
                ++$index; // the rename or copy source follows as its own record
            }
        }

        return $paths;
    }

    /**
     * Whether another live, registered checkout shares the owner's Git repository.
     *
     * Registration alone is not evidence of task ownership. Do not read the other worktree or
     * infer which checkout contains the intended implementation.
     */
    public function hasOtherRegisteredWorktree(string $ownerWorkspace): bool
    {
        $ownerRoot = realpath($ownerWorkspace);
        if (!is_string($ownerRoot)) {
            throw new RuntimeException('STALE_CANDIDATE: owner worktree cannot be resolved.');
        }

        $registered = $this->git($ownerWorkspace, ['worktree', 'list', '--porcelain', '-z'], [], false);
        foreach (explode("\0", $registered) as $entry) {
            if (!str_starts_with($entry, 'worktree ')) {
                continue;
            }
            $root = realpath(substr($entry, strlen('worktree ')));
            if (is_string($root) && $root !== $ownerRoot) {
                return true;
            }
        }

        return false;
    }

    private function expectedTree(string $workspace, string $baseCommit, string $candidateRevision): string
    {
        return hash_equals($baseCommit, $candidateRevision)
            ? $this->git($workspace, ['rev-parse', '--verify', $baseCommit . '^{tree}'])
            : $this->candidateTree($baseCommit, $candidateRevision);
    }

    private function candidateTree(string $baseCommit, string $candidateRevision): string
    {
        if (preg_match(
            '/^git-tree-v1:' . preg_quote($baseCommit, '/') . ':([0-9a-f]{40}|[0-9a-f]{64})$/',
            $candidateRevision,
            $matches,
        ) !== 1) {
            throw new RuntimeException('STALE_CANDIDATE: candidate identity is not a content-addressed Git tree bound to the governed base commit.');
        }

        return $matches[1];
    }

    /** @param non-empty-list<string> $arguments */
    private function gitPath(string $workspace, array $arguments): string
    {
        return rtrim($this->git($workspace, $arguments, [], false), "\r\n");
    }

    /**
     * The `git-tree-v1:<base>:<tree>` candidate a commit holds on top of the governed base (#1602): the commit's whole
     * tree with Loop's state root taken from the base, except the tracked repository configuration, as
     * {@see self::observe()} builds it for a workspace without a scope. It equals an accepted candidate only when the
     * commit changes nothing outside the candidate, so a remote run on that commit validated exactly that candidate.
     */
    public function observeCommit(string $repository, string $baseCommit, string $commit, ?string $excludedStatePath = null): string
    {
        if (preg_match('/^[0-9a-f]{40,64}$/', $baseCommit) !== 1 || preg_match('/^[0-9a-f]{40,64}$/', $commit) !== 1) {
            throw new RuntimeException('STALE_CANDIDATE: observing a commit requires an exact governed base and an exact commit.');
        }
        try {
            $this->git($repository, ['cat-file', '-e', $commit . '^{commit}']);
        } catch (RuntimeException $missing) {
            throw new RuntimeException(sprintf('REMOTE_VALIDATION_COMMIT_MISSING: commit %s is not in this repository; fetch it first (git fetch origin %s).', $commit, $commit), previous: $missing);
        }
        if (!hash_equals($baseCommit, $commit)) {
            $this->assertDescendsFrom($repository, $commit, $baseCommit);
        }

        $index = tempnam(sys_get_temp_dir(), 'agent-loop-commit-index-');
        if (!is_string($index) || !unlink($index)) {
            throw new RuntimeException('Unable to prepare a private Git index for commit observation.');
        }
        $environment = ['GIT_INDEX_FILE' => $index];
        try {
            $this->git($repository, ['read-tree', $commit], $environment);
            if ($excludedStatePath !== null) {
                $this->git($repository, ['reset', '-q', $baseCommit, '--', $excludedStatePath], $environment);
                foreach ($this->configurationWithin($excludedStatePath, []) as $path) {
                    if ($this->git($repository, ['--literal-pathspecs', 'ls-tree', '--name-only', $baseCommit, '--', $path]) !== ''
                        || $this->git($repository, ['--literal-pathspecs', 'ls-tree', '--name-only', $commit, '--', $path]) !== '') {
                        $this->git($repository, ['--literal-pathspecs', 'reset', '-q', $commit, '--', $path], $environment);
                    }
                }
            }

            return 'git-tree-v1:' . $baseCommit . ':' . $this->git($repository, ['write-tree'], $environment);
        } finally {
            if (is_file($index)) {
                unlink($index);
            }
        }
    }

    /** @param list<string> $scopePaths */
    private function tree(string $workspace, string $baseCommit, ?string $excludedStatePath, array $scopePaths = []): string
    {
        // The candidate is the workspace's files laid over the governed base, so
        // it does not depend on HEAD: committing the work yields the same tree as
        // leaving it uncommitted. HEAD must still descend from the base, so a
        // workspace on another line of history is never mistaken for this Run's.
        $head = $this->git($workspace, ['rev-parse', '--verify', 'HEAD']);
        if (!hash_equals($baseCommit, $head)) {
            $this->assertDescendsFrom($workspace, $head, $baseCommit);
        }
        $this->assertSafeScope($scopePaths);

        $index = tempnam(sys_get_temp_dir(), 'agent-loop-verify-index-');
        if (!is_string($index) || !unlink($index)) {
            throw new RuntimeException('Unable to prepare a private Git index for candidate observation.');
        }
        $environment = ['GIT_INDEX_FILE' => $index];
        try {
            $this->git($workspace, ['read-tree', $baseCommit], $environment);
            if ($scopePaths === []) {
                $this->git($workspace, ['add', '-A', '--', '.'], $environment);
            } else {
                // Entries inside the excluded state root are reset below anyway; staging them here would fail in a
                // repository that ignores its whole state root, and its tracked configuration is bound below.
                $present = array_values(array_filter(
                    $this->presentScopePaths($workspace, $baseCommit, $scopePaths),
                    fn (string $path): bool => $excludedStatePath === null || !$this->withinStateRoot($path, $excludedStatePath),
                ));
                if ($present !== []) {
                    $this->git($workspace, ['--literal-pathspecs', 'add', '-A', '--', ...$present], $environment);
                }
            }
            if ($excludedStatePath !== null) {
                $this->git($workspace, ['reset', '-q', $baseCommit, '--', $excludedStatePath], $environment);
                $tracked = $this->trackedConfiguration($workspace, $baseCommit, $this->configurationWithin($excludedStatePath, $scopePaths));
                if ($tracked !== []) {
                    // Forced: a repository may ignore its whole state root and force-track the configuration (agent-ui).
                    // Only tracked paths are staged, so an ignored, untracked configuration never enters a candidate.
                    $this->git($workspace, ['--literal-pathspecs', 'add', '-A', '-f', '--', ...$tracked], $environment);
                }
            }

            return $this->git($workspace, ['write-tree'], $environment);
        } finally {
            if (is_file($index)) {
                unlink($index);
            }
        }
    }

    /**
     * The repository configuration files the excluded state root would hide. A scoped observation keeps only those
     * its approved scope names, so another task's configuration edit in a shared checkout stays foreign.
     *
     * @param list<string> $scopePaths
     * @return list<string>
     */
    private function configurationWithin(string $excludedStatePath, array $scopePaths): array
    {
        $configuration = [];
        foreach (self::REPOSITORY_CONFIGURATION as $path) {
            if (!$this->withinStateRoot($path, $excludedStatePath) || $path === $this->stateRoot($excludedStatePath)) {
                continue;
            }
            if ($scopePaths !== [] && !$this->scopeCovers($scopePaths, $path)) {
                continue;
            }
            $configuration[] = $path;
        }

        return $configuration;
    }

    private function stateRoot(string $excludedStatePath): string
    {
        $root = trim(str_replace('\\', '/', $excludedStatePath), '/');
        while (str_starts_with($root, './')) {
            $root = substr($root, 2);
        }

        return $root;
    }

    /** Whether a repository-relative path is the excluded state root or lies below it. */
    private function withinStateRoot(string $path, string $excludedStatePath): bool
    {
        $root = $this->stateRoot($excludedStatePath);

        return $root !== '' && ($path === $root || str_starts_with($path, $root . '/'));
    }

    /**
     * The configuration paths Git tracks at the base or in the workspace index: only those belong to a candidate.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    private function trackedConfiguration(string $workspace, string $baseCommit, array $paths): array
    {
        if ($paths === []) {
            return [];
        }

        // One query each for all paths, not one per path: this runs on every candidate observation. Both commands
        // print entries relative to the workspace, as the paths are given; a path is tracked when an entry is the
        // path itself or lies below it, which is what a non-empty answer for that path alone meant.
        $entries = [
            ...explode("\0", $this->git($workspace, ['--literal-pathspecs', 'ls-tree', '-z', '--name-only', $baseCommit, '--', ...$paths], [], false)),
            ...explode("\0", $this->git($workspace, ['--literal-pathspecs', 'ls-files', '-z', '--cached', '--', ...$paths], [], false)),
        ];
        $tracked = [];
        foreach ($paths as $path) {
            foreach ($entries as $entry) {
                if ($entry === $path || str_starts_with($entry, $path . '/')) {
                    $tracked[] = $path;
                    break;
                }
            }
        }

        return $tracked;
    }

    /** @param list<string> $scopePaths */
    private function scopeCovers(array $scopePaths, string $path): bool
    {
        foreach ($scopePaths as $scope) {
            if ($path === $scope || str_starts_with($path, rtrim($scope, '/') . '/')) {
                return true;
            }
        }

        return false;
    }

    private function assertDescendsFrom(string $workspace, string $head, string $baseCommit): void
    {
        $refusal = sprintf('STALE_CANDIDATE: verify workspace HEAD %s does not descend from the governed base %s.', $head, $baseCommit);
        try {
            $mergeBase = $this->git($workspace, ['merge-base', $baseCommit, $head]);
        } catch (RuntimeException $exception) {
            // No common history at all (e.g. an orphan branch).
            throw new RuntimeException($refusal, previous: $exception);
        }
        if (!hash_equals($baseCommit, $mergeBase)) {
            throw new RuntimeException($refusal);
        }
    }

    /**
     * Scope entries are literal repository-relative paths (a file or a directory prefix), never Git pathspec magic:
     * `:(exclude)` or glob characters must not be able to hide or redirect an in-scope difference.
     *
     * @param list<string> $scopePaths
     */
    private function assertSafeScope(array $scopePaths): void
    {
        foreach ($scopePaths as $path) {
            if ($path === '' || str_contains($path, "\0") || str_starts_with($path, '/')) {
                throw new RuntimeException('STALE_CANDIDATE: verify scope entry is not a repository-relative path: ' . addcslashes($path, "\0..\37"));
            }
            foreach (explode('/', $path) as $segment) {
                if ($segment === '' || $segment === '.' || $segment === '..') {
                    throw new RuntimeException('STALE_CANDIDATE: verify scope entry is ambiguous or escapes the repository: ' . $path);
                }
            }
        }
    }

    /**
     * Scope entries that name something the candidate can contain: a path of the base, or a tracked or untracked and
     * not ignored path of the workspace. Staging a path that exists nowhere, or one that is only ignored, is a Git
     * error, and it contributes nothing to the candidate.
     *
     * @param list<string> $scopePaths
     * @return list<string>
     */
    private function presentScopePaths(string $workspace, string $baseCommit, array $scopePaths): array
    {
        $present = [];
        foreach ($scopePaths as $path) {
            if ($this->git($workspace, ['--literal-pathspecs', 'ls-tree', '-r', '--name-only', $baseCommit, '--', $path]) !== ''
                || $this->git($workspace, ['--literal-pathspecs', 'ls-files', '--cached', '--others', '--exclude-standard', '--', $path]) !== '') {
                $present[] = $path;
            }
        }

        return $present;
    }

    /**
     * @param non-empty-list<string> $arguments
     * @param array<string, string> $environment
     */
    private function git(string $workspace, array $arguments, array $environment = [], bool $trimOutput = true): string
    {
        $pipes = [];
        $stderr = tmpfile();
        if ($stderr === false) {
            throw new RuntimeException('Unable to inspect the verify workspace with git.');
        }

        $process = proc_open(
            ['git', ...$arguments],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => $stderr],
            $pipes,
            $workspace,
            $this->childEnvironment($environment),
        );
        if (!is_resource($process)) {
            fclose($stderr);
            throw new RuntimeException('Unable to inspect the verify workspace with git.');
        }
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exitCode = proc_close($process);
        rewind($stderr);
        $errorOutput = (string) stream_get_contents($stderr);
        fclose($stderr);
        if ($exitCode !== 0) {
            throw new RuntimeException('STALE_CANDIDATE: git ' . $arguments[0] . ' failed in the verify workspace: ' . trim($errorOutput));
        }

        return $trimOutput ? trim($stdout) : $stdout;
    }

    /**
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private function childEnvironment(array $overrides): array
    {
        $environment = getenv();
        foreach ([
            'GIT_DIR',
            'GIT_WORK_TREE',
            'GIT_INDEX_FILE',
            'GIT_COMMON_DIR',
            'GIT_OBJECT_DIRECTORY',
            'GIT_ALTERNATE_OBJECT_DIRECTORIES',
            'GIT_PREFIX',
            'GIT_NAMESPACE',
            'GIT_CEILING_DIRECTORIES',
        ] as $key) {
            unset($environment[$key]);
        }

        return array_merge($environment, $overrides);
    }
}
