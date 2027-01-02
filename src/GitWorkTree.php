<?php

declare(strict_types=1);

namespace voku\AgentLoop;

/**
 * Answers Git working-tree questions by asking Git rather than assuming a `.git` shape.
 */
final readonly class GitWorkTree
{
    public static function detected(string $rootPath): bool
    {
        return self::ask($rootPath, ['git', 'rev-parse', '--is-inside-work-tree']) === 'true';
    }

    /** Exact current commit for provenance-bound work, or null when Git cannot provide one. */
    public static function headCommit(string $rootPath): ?string
    {
        $head = self::ask($rootPath, ['git', 'rev-parse', '--verify', 'HEAD']);
        if ($head === null || preg_match('/^[0-9a-f]{40,64}$/', $head) !== 1) {
            return null;
        }

        return $head;
    }

    /** What is missing before a change can be compared with a commit, as an instruction, or null when a commit is there. */
    public static function missingCommit(string $rootPath): ?string
    {
        if (self::headCommit($rootPath) !== null) {
            return null;
        }
        $why = 'Agent Loop compares a change with a Git commit, and ';
        if (self::ask($rootPath, ['git', '--version']) === null) {
            return $why . 'git was not found. Install Git.';
        }

        return self::detected($rootPath)
            ? $why . 'this repository has none yet. Make a first commit.'
            : $why . 'this directory is not in a Git repository. Run git init, then make a first commit.';
    }

    /**
     * Resolve a revision expression to one exact commit, or refuse it.
     *
     * Only commit objects are accepted. Passing arguments as an array and
     * ending option parsing prevents a caller-supplied ref from becoming an
     * option to Git.
     */
    public static function resolveCommit(string $rootPath, string $revision): ?string
    {
        $revision = trim($revision);
        if ($revision === '') {
            return null;
        }

        $commit = self::ask($rootPath, ['git', 'rev-parse', '--verify', '--end-of-options', $revision . '^{commit}']);

        return $commit !== null && preg_match('/^[0-9a-f]{40,64}$/D', $commit) === 1
            ? $commit
            : null;
    }

    /**
     * Whether Git ignores a repository-relative path.
     *
     * The answer depends on global excludes, nested `.gitignore` files and
     * `info/exclude`, so Git remains the only useful authority.
     */
    public static function ignores(string $rootPath, string $relativePath): bool
    {
        return self::ask($rootPath, ['git', 'check-ignore', '--quiet', '--', $relativePath]) !== null;
    }

    /**
     * Whether a commit contains a repository-relative path, file or directory.
     *
     * A deleted path can no longer be asked about in the working tree; only the
     * commit it was planned from can prove it was there.
     */
    public static function tracksPathAt(string $rootPath, string $commit, string $relativePath): bool
    {
        if (preg_match('/^[0-9a-f]{7,64}$/', $commit) !== 1 || $relativePath === '' || str_starts_with($relativePath, '/')) {
            return false;
        }

        return self::ask($rootPath, ['git', 'cat-file', '-e', $commit . ':' . $relativePath]) !== null;
    }

    /**
     * The content of a repository-relative file as committed in $commit, or null when Git cannot provide it.
     *
     * $relativePath is relative to $rootPath, which may be a subdirectory of the repository. Reads the
     * committed blob, never the working tree, so an uncommitted edit cannot change the answer.
     * Surrounding whitespace is trimmed.
     */
    public static function fileAt(string $rootPath, string $commit, string $relativePath): ?string
    {
        if (
            preg_match('/^[0-9a-f]{7,64}$/', $commit) !== 1
            || $relativePath === ''
            || str_starts_with($relativePath, '/')
            || in_array('..', explode('/', $relativePath), true)
        ) {
            return null;
        }

        // `<commit>:./<path>` resolves from the working directory, so a project in a repository
        // subdirectory reads its own file, not the one at the repository root. Replace refs are
        // ignored: a local `git replace` must not change what the commit is shown to contain.
        $command = ['git', '--no-replace-objects', 'cat-file', 'blob', $commit . ':./' . $relativePath];
        if (preg_match('/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/D', $commit) !== 1) {
            return self::ask($rootPath, $command);
        }
        // A full commit id is the hash of its content, so a clear answer about it never changes and is asked for once.
        // One workflow command reads the same configuration dozens of times, each time in a new process.
        /** @var array<string, string|null> $known */
        static $known = [];
        $key = $rootPath . "\0" . $commit . "\0" . $relativePath;
        if (array_key_exists($key, $known)) {
            return $known[$key];
        }
        $content = self::ask($rootPath, $command);
        // No content is clear only when Git has the commit and lists nothing at the path. Anything else is asked again:
        // a fetch can still bring the commit.
        if ($content === null && self::ask($rootPath, ['git', '--no-replace-objects', '--literal-pathspecs', 'ls-tree', '--name-only', $commit, '--', $relativePath]) !== '') {
            return null;
        }
        if (count($known) >= 32) {
            array_shift($known);
        }
        $known[$key] = $content;

        return $content;
    }

    /**
     * The last commit that changed a repository-relative file, when $content is exactly the bytes
     * of that file's HEAD blob; null when the bytes differ, the path is not in HEAD (untracked, or
     * deleted and recreated), or Git cannot tell. It names where the given bytes came from, which a
     * reviewer can then inspect; the caller's bytes are hashed, so a concurrent edit of the file
     * cannot change the answer.
     */
    public static function lastCommitOfFileWithBytes(string $rootPath, string $relativePath, string $content): ?string
    {
        if ($relativePath === '' || str_starts_with($relativePath, '/') || in_array('..', explode('/', $relativePath), true)) {
            return null;
        }
        $headBlob = self::ask($rootPath, ['git', '--no-replace-objects', 'rev-parse', '--verify', '--quiet', 'HEAD:./' . $relativePath]);
        if ($headBlob === null || preg_match('/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/D', $headBlob) !== 1) {
            return null;
        }
        // A Git blob id is the hash of "blob <size>\0<bytes>" in the repository's object format,
        // so equal ids mean equal raw bytes, independent of eol or attribute filters.
        $object = 'blob ' . strlen($content) . "\0" . $content;
        $contentBlob = strlen($headBlob) === 40 ? sha1($object) : hash('sha256', $object);
        if (!hash_equals($headBlob, $contentBlob)) {
            return null;
        }
        // Literal pathspecs: a name such as `g[1].json` must not match `g1.json`.
        $commit = self::ask($rootPath, ['git', '--literal-pathspecs', '--no-replace-objects', 'log', '-1', '--format=%H', 'HEAD', '--', $relativePath]);

        return $commit !== null && preg_match('/^[0-9a-f]{40,64}$/D', $commit) === 1 ? $commit : null;
    }

    /** Repository-local/effective Git config value, or null when unset/unavailable. */
    public static function configValue(string $rootPath, string $key): ?string
    {
        return self::ask($rootPath, ['git', 'config', '--get', $key]);
    }

    /**
     * A path-typed config value: Git expands a leading `~` the way it does when
     * it uses the value itself.
     */
    public static function configPathValue(string $rootPath, string $key): ?string
    {
        return self::ask($rootPath, ['git', 'config', '--type=path', '--get', $key]);
    }

    /** The path Git uses for $name inside the repository's Git directory, e.g. "hooks". */
    public static function gitPath(string $rootPath, string $name): ?string
    {
        return self::ask($rootPath, ['git', 'rev-parse', '--git-path', $name]);
    }

    /**
     * Whether $ancestor is $descendant or one of its ancestors. False when it is not, and also when either is not a
     * full commit id or Git cannot tell: callers use it to allow something, so an unknown answer must not.
     */
    public static function isAncestor(string $rootPath, string $ancestor, string $descendant): bool
    {
        if (preg_match('/^[0-9a-f]{40,64}$/D', $ancestor) !== 1 || preg_match('/^[0-9a-f]{40,64}$/D', $descendant) !== 1) {
            return false;
        }

        return self::ask($rootPath, ['git', '--no-replace-objects', 'merge-base', '--is-ancestor', $ancestor, $descendant]) !== null;
    }

    /**
     * The commits through which the work of another branch may have reached this one after $commit: what was merged, and
     * where the main branch stands in it after a fast-forward or a rebase.
     *
     * @return list<string>
     */
    public static function joinedSince(string $rootPath, string $commit): array
    {
        if (preg_match('/^[0-9a-f]{40,64}$/D', $commit) !== 1) {
            return [];
        }
        $joined = [];
        foreach (explode("\n", self::ask($rootPath, ['git', '--no-replace-objects', 'rev-list', '--first-parent', '--merges', '--parents', $commit . '..HEAD']) ?? '') as $line) {
            array_push($joined, ...array_slice(explode(' ', trim($line)), 2));
        }
        $branch = trim(self::ask($rootPath, ['git', 'symbolic-ref', '--quiet', 'HEAD']) ?? '');
        $main = self::ask($rootPath, ['git', 'for-each-ref', '--format=%(refname)', 'refs/heads/main', 'refs/heads/master', 'refs/remotes/*/main', 'refs/remotes/*/master', 'refs/remotes/*/HEAD']) ?? '';
        foreach (array_diff(array_filter(explode("\n", $main)), [$branch]) as $ref) {
            $shared = trim(self::ask($rootPath, ['git', '--no-replace-objects', 'merge-base', 'HEAD', $ref]) ?? '');
            if ($shared !== '' && $shared !== $commit && self::isAncestor($rootPath, $commit, $shared)) {
                $joined[] = $shared;
            }
        }

        return array_values(array_unique($joined));
    }

    /**
     * The paths of tracked files, relative to $rootPath, that differ between $commit and the files as they are now, or
     * that $commit changed since it and $from went separate ways; null when Git cannot tell.
     *
     * @return list<string>|null
     */
    public static function changedSince(string $rootPath, string $commit, ?string $from = null): ?array
    {
        foreach ([$commit, $from ?? $commit] as $id) {
            if (preg_match('/^[0-9a-f]{40,64}$/D', $id) !== 1) {
                return null;
            }
        }
        $paths = self::ask($rootPath, ['git', '--no-replace-objects', 'diff', '--no-ext-diff', '--no-renames', '--relative', '--name-only', '-z', $from === null ? $commit : $from . '...' . $commit]);

        return $paths === null ? null : array_values(array_filter(explode("\0", $paths), static fn (string $path): bool => $path !== ''));
    }

    /**
     * Whether no repository-relative path in $paths (a file or a directory, relative to $rootPath) differs between the
     * commits $from and $to. False when any differs, and also when a commit is not a full commit id, a path is not
     * normalized or Git cannot tell. Compares committed trees only, never the working tree.
     *
     * @param list<string> $paths
     */
    public static function pathsUnchangedBetween(string $rootPath, string $from, string $to, array $paths): bool
    {
        if (preg_match('/^[0-9a-f]{40,64}$/D', $from) !== 1 || preg_match('/^[0-9a-f]{40,64}$/D', $to) !== 1 || $paths === []) {
            return false;
        }
        $pathspecs = [];
        foreach ($paths as $path) {
            if ($path === '' || str_starts_with($path, '/') || in_array('..', explode('/', $path), true)) {
                return false;
            }
            // A literal pathspec: a scope entry never acts as a glob or another pathspec magic.
            $pathspecs[] = ':(literal)' . $path;
        }

        // --quiet exits 0 only when nothing differs; any difference or error leaves ask() without an answer.
        return self::ask($rootPath, ['git', '--no-replace-objects', 'diff', '--quiet', '--no-ext-diff', '--no-textconv', $from, $to, '--', ...$pathspecs]) !== null;
    }

    /**
     * Whether the trees of the commits $from and $to differ. False when they are the same tree (an empty commit), and
     * also when either is not a full commit id or Git cannot tell: callers use it to allow something.
     */
    public static function treesDiffer(string $rootPath, string $from, string $to): bool
    {
        if (preg_match('/^[0-9a-f]{40,64}$/D', $from) !== 1 || preg_match('/^[0-9a-f]{40,64}$/D', $to) !== 1) {
            return false;
        }
        $fromTree = self::ask($rootPath, ['git', '--no-replace-objects', 'rev-parse', '--verify', '--end-of-options', $from . '^{tree}']);
        $toTree = self::ask($rootPath, ['git', '--no-replace-objects', 'rev-parse', '--verify', '--end-of-options', $to . '^{tree}']);

        return $fromTree !== null && $toTree !== null && $fromTree !== '' && $toTree !== '' && $fromTree !== $toTree;
    }

    /**
     * Whether a remote-tracking branch contains $commit: it was published upstream, not only committed locally. False
     * when no remote-tracking branch contains it, when it is not a full commit id, or when Git cannot tell.
     */
    public static function publishedOnRemote(string $rootPath, string $commit): bool
    {
        if (preg_match('/^[0-9a-f]{40,64}$/D', $commit) !== 1) {
            return false;
        }
        $refs = self::ask($rootPath, ['git', '--no-replace-objects', 'for-each-ref', '--contains', $commit, '--format=%(refname)', 'refs/remotes/']);

        return $refs !== null && $refs !== '';
    }

    /**
     * Where the repository that holds $directory fetches from and pushes to: every remote's addresses, and addresses a
     * branch or `remote.pushDefault` names directly, all as Git would use them (`insteadOf` applied). Null when
     * $directory is in no repository or Git cannot tell. The addresses may contain credentials.
     *
     * @return list<array{name: string, address: string}>|null
     */
    public static function remoteAddresses(string $directory): ?array
    {
        $remotes = self::ask($directory, ['git', 'remote', '-v'], true);
        $settings = self::ask($directory, ['git', 'config', '-z', '--list'], true);
        if ($remotes === null || $settings === null || self::ask($directory, ['git', 'rev-parse', '--is-inside-work-tree'], true) !== 'true') {
            return null;
        }
        $addresses = self::listedRemotes($remotes);
        if ($addresses === null) {
            return null;
        }

        $names = ['.' => true, ...array_fill_keys(array_column($addresses, 'name'), true)];
        $direct = [];
        foreach (explode("\0", $settings) as $setting) {
            [$key, $value] = [...explode("\n", $setting, 2), ''];
            if (preg_match('/^(?:branch\..*\.(?:remote|pushremote)|remote\.pushdefault)$/Ds', $key) === 1 && $value !== '' && !isset($names[$value])) {
                $direct[] = ['name' => $key, 'address' => $value];
            }
        }
        if ($direct === []) {
            return $addresses;
        }

        // Git rewrites an address only as part of a remote, so each one is asked about as a remote of this one command.
        // Through the environment: arguments are visible to other users and an address may contain a credential.
        $count = (int) getenv('GIT_CONFIG_COUNT');
        $configuration = [];
        foreach ($direct as $index => $entry) {
            $configuration['GIT_CONFIG_KEY_' . ($count + $index)] = 'remote.agent-loop-direct-' . $index . '.url';
            $configuration['GIT_CONFIG_VALUE_' . ($count + $index)] = $entry['address'];
        }
        $configuration['GIT_CONFIG_COUNT'] = (string) ($count + count($direct));
        $rewritten = self::listedRemotes(self::ask($directory, ['git', 'remote', '-v'], true, $configuration) ?? '');
        $found = [];
        foreach ($rewritten ?? [] as $remote) {
            if (preg_match('/^agent-loop-direct-(\d+)$/D', $remote['name'], $matches) === 1 && isset($direct[(int) $matches[1]])) {
                $found[$matches[1]] = true;
                $addresses[] = ['name' => $direct[(int) $matches[1]]['name'], 'address' => $remote['address']];
            }
        }

        return count($found) === count($direct) ? $addresses : null;
    }

    /** @return list<array{name: string, address: string}>|null what `git remote -v` printed, or null when it is unclear */
    private static function listedRemotes(string $output): ?array
    {
        $remotes = [];
        foreach ($output === '' ? [] : explode("\n", $output) as $line) {
            // Settings such as `remote.upstream.prune` name a remote that has no address.
            if (preg_match('/^[^\t]+\t?$/D', $line) === 1) {
                continue;
            }
            // A partial clone appends its filter: `origin<TAB>address (fetch) [blob:none]`.
            if (preg_match('/^([^\t]+)\t(.*) \((?:fetch|push)\)(?: \[[^\]]*\])?$/D', $line, $matches) !== 1) {
                return null;
            }
            $remotes[] = ['name' => $matches[1], 'address' => $matches[2]];
        }

        return $remotes;
    }

    /**
     * The files below $directory that Git tracks or would track, or null when Git does not answer. A removed file is
     * still listed until its removal is staged.
     *
     * @return list<string>|null
     */
    public static function files(string $directory): ?array
    {
        $listed = self::ask($directory, ['git', 'ls-files', '-z', '--cached', '--others', '--exclude-standard'], true);

        return $listed === null ? null : array_values(array_unique(array_filter(explode("\0", $listed), static fn (string $file): bool => $file !== '')));
    }

    /** Whether both are the same directory of one repository, in one or two of its worktrees. */
    public static function sameDirectoryInWorktrees(string $directory, string $other): bool
    {
        $command = ['git', 'rev-parse', '--path-format=absolute', '--git-common-dir', '--show-prefix'];
        $shared = self::ask($directory, $command, true);

        return $shared !== null && $shared !== '' && $shared === self::ask($other, $command, true);
    }

    /** The directory of the repository that holds the existing $path (links followed), or null when none does. */
    public static function repositoryDirectory(string $path): ?string
    {
        $directory = realpath($path);
        while ($directory !== false && !file_exists($directory . '/.git')) {
            if ($directory === dirname($directory)) {
                return null;
            }
            $directory = dirname($directory);
        }

        return $directory === false ? null : $directory;
    }

    /**
     * Whether files written at the absolute $paths, all in one directory, stay out of version control: true when no
     * repository holds them, or when Git ignores each one. Symbolic links are followed first. Any unclear answer is
     * false, so callers may use it to allow something. `$outsideOnly` accepts only paths that no repository holds.
     *
     * @param non-empty-list<string> $paths
     */
    public static function staysUntracked(array $paths, bool $outsideOnly = false): bool
    {
        $resolvedPaths = [];
        $directory = '';
        foreach ($paths as $path) {
            $rest = '';
            $resolved = realpath($path);
            while ($resolved === false) {
                if (is_link($path) || $path === dirname($path)) {
                    return false;
                }
                $rest = '/' . basename($path) . $rest;
                $path = dirname($path);
                $resolved = realpath($path);
            }
            $resolvedPaths[] = $resolved . $rest;
            $holder = is_dir($resolved) ? $resolved : dirname($resolved);
            if ($directory !== '' && self::repositoryDirectory($holder) !== self::repositoryDirectory($directory)) {
                return false;
            }
            $directory = $holder;
        }
        if (self::repositoryDirectory($directory) === null) {
            return true;
        }
        if ($outsideOnly) {
            return false;
        }
        // Prints the ignored ones, one quoted path a line; a file Git already tracks is not among them.
        $ignored = self::ask($directory, ['git', 'check-ignore', '--', ...$resolvedPaths], true);

        return $ignored !== null && count(explode("\n", $ignored)) === count($resolvedPaths);
    }

    /**
     * @param non-empty-list<string> $command
     * @param bool $discover ask about the repository that holds $workingDirectory, even inside a Git hook, where GIT_DIR
     *                       and its relatives name another one
     * @param array<string, string> $environment
     */
    private static function ask(string $workingDirectory, array $command, bool $discover = false, array $environment = []): ?string
    {
        if (!is_dir($workingDirectory)) {
            return null;
        }

        // Silenced deliberately, and only here: a machine without git makes
        // proc_open emit "posix_spawn() failed" before returning false. The
        // false is the answer callers already handle.
        $process = @proc_open(
            $command,
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $workingDirectory,
            // A local $GIT_DIR/info/grafts file must not rewrite ancestry that callers treat as proof.
            [
                ...($discover ? array_diff_key(getenv(), ['GIT_DIR' => '', 'GIT_WORK_TREE' => '', 'GIT_COMMON_DIR' => '', 'GIT_INDEX_FILE' => '', 'GIT_PREFIX' => '', 'GIT_NAMESPACE' => '']) : getenv()),
                'GIT_GRAFT_FILE' => '/dev/null',
                ...$environment,
            ],
        );
        if (!is_resource($process)) {
            return null;
        }

        $stdout = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        if (proc_close($process) !== 0 || !is_string($stdout)) {
            return null;
        }

        return trim($stdout);
    }
}
