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
        return self::ask($rootPath, ['git', '--no-replace-objects', 'cat-file', 'blob', $commit . ':./' . $relativePath]);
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

    /** @param non-empty-list<string> $command */
    private static function ask(string $workingDirectory, array $command): ?string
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
            [...getenv(), 'GIT_GRAFT_FILE' => '/dev/null'],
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
