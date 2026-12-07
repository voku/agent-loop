<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\CanonicalJson;

/** Content identity for the approved implementation scope, independent of Git. */
final readonly class ImplementationSnapshot
{
    private const string VERSION = '1.0';

    /**
     * @param list<array{path: string, sha256: string}> $files
     * @param list<string> $deleted scoped paths the approved work removed since the Contract base commit
     */
    private function __construct(
        public string $taskId,
        public int $contractRevision,
        public array $files,
        public string $digest,
        public array $deleted = [],
    ) {
    }

    public static function capture(string $rootPath, TaskContract $contract): self
    {
        $authorityRoot = realpath($rootPath);
        if ($authorityRoot === false || !is_dir($authorityRoot)) {
            throw new RuntimeException('Implementation snapshot project root does not exist: ' . $rootPath);
        }
        // The owner checkout's layout names the metadata to leave out; the content is read where finish --workspace
        // observes it (#1487), which is the owner checkout itself unless a registered worktree is bound.
        [$stateRelative, $learningRelative, $projectStateFiles] = self::metadataRoots(rtrim(str_replace('\\', '/', $authorityRoot), '/'));
        $root = realpath(ObservedWorkspace::contentRoot($rootPath));
        if ($root === false || !is_dir($root)) {
            throw new RuntimeException('Implementation snapshot observed workspace does not exist: ' . ObservedWorkspace::contentRoot($rootPath));
        }
        $root = rtrim(str_replace('\\', '/', $root), '/');

        /** @var array<string, string> $files */
        $files = [];
        /** @var array<string, true> $regularFiles */
        $regularFiles = [];
        /** @var array<string, array{target: non-empty-string, resolved_relative: string}> $links */
        $links = [];
        /** @var list<string> $deleted */
        $deleted = [];
        foreach ($contract->focusedTestFilePaths() as $focusedPath) {
            $relative = self::normalizeRelative($focusedPath);
            if (is_dir($root . '/' . $relative)) {
                // A scope entry also covers everything below it. A carried approval covers only the one test
                // file the project's glob matched, so a directory there is never approved content.
                throw new RuntimeException(
                    'Implementation snapshot refuses a directory at focused test file ' . $relative
                    . ': the carried approval covers only that file. Remove the directory or revise the Contract for approval.',
                );
            }
        }
        foreach ($contract->scope as $scopePath) {
            $relative = self::normalizeRelative($scopePath);
            $absolute = $root . '/' . $relative;
            if (is_link($absolute)) {
                throw new RuntimeException('Implementation snapshot refuses symlinked scope: ' . $relative);
            }
            if (self::metadataScope($absolute, $relative, $stateRelative, $learningRelative, $projectStateFiles)) {
                throw new RuntimeException('Implementation snapshot scope is workflow/dependency metadata, not implementation content: ' . $relative);
            }
            if (is_file($absolute)) {
                $files[$relative] = self::hashFile($absolute, $relative);
                $regularFiles[$relative] = true;
                continue;
            }
            if (!is_dir($absolute)) {
                // Deleting a scoped path is approved work too, but it is only
                // provable against the commit the Contract was planned from: a
                // path Git tracked there and that is gone now is recorded as a
                // deletion, never silently skipped.
                if ($contract->baseCommit !== null && GitWorkTree::tracksPathAt($root, $contract->baseCommit, $relative)) {
                    $deleted[] = $relative;
                    continue;
                }
                throw new ImplementationSnapshotUnavailable(
                    'Implementation snapshot scoped path does not exist yet: ' . $relative
                    . ' (a deleted path needs a Contract base_commit that tracks it)',
                );
            }

            $before = count($files);
            $linksBefore = count($links);
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($absolute, RecursiveDirectoryIterator::SKIP_DOTS),
            );
            foreach ($iterator as $item) {
                if (!$item instanceof SplFileInfo) {
                    continue;
                }
                $path = str_replace('\\', '/', $item->getPathname());
                $fileRelative = self::relative($root, $path);
                if (self::excludedFile($fileRelative, $stateRelative, $learningRelative, $relative)) {
                    continue;
                }
                if ($item->isLink()) {
                    $links[$fileRelative] = self::inspectScopedSymlink($path, $fileRelative, $absolute, $root);
                    continue;
                }
                if (!$item->isFile()) {
                    continue;
                }
                $files[$fileRelative] = self::hashFile($path, $fileRelative);
                $regularFiles[$fileRelative] = true;
            }
            if (count($files) === $before && count($links) === $linksBefore) {
                throw new ImplementationSnapshotUnavailable('Implementation snapshot scoped directory contains no implementation files yet: ' . $relative);
            }
        }
        foreach ($links as $fileRelative => $link) {
            if (!isset($regularFiles[$link['resolved_relative']])) {
                throw new RuntimeException('Implementation snapshot refuses symlink without a bound regular target: ' . $fileRelative);
            }
            $files[$fileRelative] = self::hashSymlinkTarget($link['target']);
        }
        if ($files === [] && $deleted === []) {
            throw new ImplementationSnapshotUnavailable('Implementation snapshot has no scoped implementation files yet.');
        }

        ksort($files, SORT_STRING);
        $entries = [];
        foreach ($files as $path => $sha256) {
            $entries[] = ['path' => $path, 'sha256' => $sha256];
        }
        // The task id identifies the snapshot but is not hashed: adding it would
        // invalidate every digest already persisted in verification evidence.
        $payload = [
            'schema_version' => self::VERSION,
            'contract_revision' => $contract->revision,
            'files' => $entries,
        ];
        if ($deleted !== []) {
            sort($deleted, SORT_STRING);
            // Present only when something was deleted, for the same reason:
            // digests persisted before deletions were representable stay valid.
            $payload['deleted'] = $deleted;
        }
        $digest = 'sha256:' . hash('sha256', CanonicalJson::pretty($payload));

        return new self($contract->taskId, $contract->revision, $entries, $digest, $deleted);
    }

    /**
     * Scope paths that would make `capture()` unavailable at `finish`: neither a file nor a directory in the
     * work tree, and not a deletion of a path the Contract's base commit tracks. A stage that claims the
     * implementation is complete asks this first, so a planned file that was never created is reported at the
     * build stage and not after review and validation.
     *
     * @return list<string>
     */
    public static function missingScopePaths(string $rootPath, TaskContract $contract): array
    {
        $root = realpath(ObservedWorkspace::contentRoot($rootPath));
        if ($root === false || !is_dir($root)) {
            return [];
        }
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $missing = [];
        foreach ($contract->scope as $scopePath) {
            [$relative, $problem] = self::relativeScope($scopePath);
            if ($problem !== null) {
                continue;
            }
            $absolute = $root . '/' . $relative;
            if (is_link($absolute) || is_file($absolute) || is_dir($absolute)) {
                continue;
            }
            if ($contract->baseCommit !== null && GitWorkTree::tracksPathAt($root, $contract->baseCommit, $relative)) {
                continue;
            }
            $missing[] = $relative;
        }

        return $missing;
    }

    /**
     * Whether capture() refuses a Contract scope path as workflow/dependency
     * metadata whatever the task does with it. Planning asks this so a Contract
     * that can never pass the snapshot at finish is refused before approval.
     *
     * A path that is refused only while it is a directory (a directory of the
     * Learning root outside its history) is not refused here: a task may delete
     * it, and capture() then records the deletion. A path that is not a plain
     * repository-relative path is not this rule's question either.
     */
    public static function refusesScopeAsMetadata(string $rootPath, string $scopePath): bool
    {
        $root = realpath($rootPath);
        $root = rtrim(str_replace('\\', '/', $root === false ? $rootPath : $root), '/');
        [$relative, $problem] = self::relativeScope($scopePath);
        if ($problem !== null) {
            return false;
        }
        [$stateRelative, $learningRelative, $projectStateFiles] = self::metadataRoots($root);

        // Every path the explicit rule refuses is refused as a directory too, so this holds in any state.
        return self::excludedExplicitScopePath($relative, $stateRelative, $learningRelative, $projectStateFiles);
    }

    /** @return array{schema_version:string,contract_revision:int,files:list<array{path:string,sha256:string}>,deleted?:list<string>,digest:string} */
    public function toArray(): array
    {
        $array = [
            'schema_version' => self::VERSION,
            'contract_revision' => $this->contractRevision,
            'files' => $this->files,
        ];
        if ($this->deleted !== []) {
            $array['deleted'] = $this->deleted;
        }
        $array['digest'] = $this->digest;

        return $array;
    }

    private static function normalizeRelative(string $path): string
    {
        [$path, $problem] = self::relativeScope($path);
        if ($problem !== null) {
            throw new RuntimeException($problem . $path);
        }

        return $path;
    }

    /** @return array{string, ?string} the cleaned path and, when it is not a plain repository-relative path, why */
    private static function relativeScope(string $path): array
    {
        $path = trim(str_replace('\\', '/', $path));
        if (str_starts_with($path, './')) {
            $path = substr($path, 2);
        }
        if ($path === '' || str_starts_with($path, '/') || preg_match('/^[A-Za-z]:\//', $path) === 1) {
            return [$path, 'Implementation snapshot scope must be repository-relative: '];
        }
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return [$path, 'Implementation snapshot scope escapes or ambiguously addresses the repository: '];
            }
        }

        return [$path, null];
    }

    /** @return array{string, string, list<string>} state root, learning root and project state files, repository-relative */
    private static function metadataRoots(string $root): array
    {
        $layout = new ProjectLayout($root);

        return [
            self::relativeIfOwned($root, $layout->stateRoot()),
            self::relativeIfOwned($root, $layout->learningRoot()),
            array_values(array_filter([
                self::relativeIfOwned($root, $layout->configPath()),
                self::relativeIfOwned($root, $layout->gitHooksConfig()),
            ])),
        ];
    }

    /**
     * The one rule for metadata scope: a directory is judged as a directory,
     * a file or a not-yet-existing path as an explicit path.
     *
     * @param list<string> $projectStateFiles
     */
    private static function metadataScope(
        string $absolute,
        string $relative,
        string $stateRelative,
        string $learningRelative,
        array $projectStateFiles,
    ): bool {
        return is_dir($absolute)
            ? self::excludedScopeDirectory($relative, $stateRelative, $learningRelative)
            : self::excludedExplicitScopePath($relative, $stateRelative, $learningRelative, $projectStateFiles);
    }

    /**
     * Explicit project inputs under the workflow root may themselves be the
     * implementation being changed. Generated workflow state still may not.
     *
     * @param list<string> $projectStateFiles
     */
    private static function excludedExplicitScopePath(
        string $path,
        string $stateRelative,
        string $learningRelative,
        array $projectStateFiles,
    ): bool {
        if (self::inside($path, '.git') || $path === 'vendor') {
            return true;
        }
        if ($learningRelative !== '' && self::inside($path, $learningRelative . '/history')) {
            return true;
        }
        if ($stateRelative === '' || !self::inside($path, $stateRelative)) {
            return false;
        }
        if (in_array($path, $projectStateFiles, true)) {
            return false;
        }
        if (
            $learningRelative !== ''
            && self::inside($path, $learningRelative)
        ) {
            return false;
        }

        return true;
    }

    private static function excludedScopeDirectory(
        string $path,
        string $stateRelative,
        string $learningRelative,
    ): bool {
        if (self::inside($path, '.git') || $path === 'vendor') {
            return true;
        }
        if ($stateRelative !== '' && self::inside($path, $stateRelative)) {
            return true;
        }
        if ($learningRelative !== '' && self::inside($path, $learningRelative . '/history')) {
            return true;
        }

        return false;
    }

    private static function excludedFile(
        string $path,
        string $stateRelative,
        string $learningRelative,
        string $scopedDirectory,
    ): bool {
        if (self::inside($path, '.git')) {
            return true;
        }
        if ($stateRelative !== '' && self::inside($path, $stateRelative)) {
            return true;
        }
        if ($learningRelative !== '' && self::inside($path, $learningRelative . '/history')) {
            return true;
        }
        if (self::inside($path, 'vendor')) {
            if (!self::inside($scopedDirectory, 'vendor')) {
                return true;
            }
            if (self::inside($path, $scopedDirectory . '/vendor')) {
                return true;
            }
        }

        return false;
    }

    private static function inside(string $path, string $root): bool
    {
        return $path === $root || str_starts_with($path, $root . '/');
    }

    private static function relativeIfOwned(string $root, string $path): string
    {
        $path = str_replace('\\', '/', $path);
        if (!str_starts_with($path, $root . '/')) {
            return '';
        }

        return substr($path, strlen($root) + 1);
    }

    private static function relative(string $root, string $path): string
    {
        $path = str_replace('\\', '/', $path);
        if (!str_starts_with($path, $root . '/')) {
            throw new RuntimeException('Implementation snapshot path escapes project root: ' . $path);
        }

        return substr($path, strlen($root) + 1);
    }

    private static function hashFile(string $absolute, string $relative): string
    {
        $hash = hash_file('sha256', $absolute);
        if ($hash === false) {
            throw new RuntimeException('Unable to hash implementation file: ' . $relative);
        }

        return 'sha256:' . $hash;
    }

    /**
     * Bind a link as a link. The target is inspected only to prove that this
     * fixture link resolves to a regular file inside the same approved scope;
     * its bytes are represented by their own scoped file entry.
     */
    /** @return array{target: non-empty-string, resolved_relative: string} */
    private static function inspectScopedSymlink(string $absolute, string $relative, string $scopeAbsolute, string $root): array
    {
        $target = readlink($absolute);
        if (!is_string($target) || strlen($target) > 4096 || str_contains($target, "\0")
            || str_starts_with($target, '/') || preg_match('~^[A-Za-z]:[\\\\/]~', $target) === 1) {
            throw new RuntimeException('Implementation snapshot refuses unsafe symlink target: ' . $relative);
        }
        $scope = realpath($scopeAbsolute);
        $resolved = realpath($absolute);
        if ($scope === false || $resolved === false || !is_file($resolved) || !self::isInsidePath($resolved, $scope)) {
            throw new RuntimeException('Implementation snapshot refuses unresolved or out-of-scope symlink: ' . $relative);
        }

        return ['target' => $target, 'resolved_relative' => self::relative($root, $resolved)];
    }

    private static function hashSymlinkTarget(string $target): string
    {
        return 'sha256:' . hash('sha256', "agent-loop:implementation-snapshot:symlink:v1\0" . $target);
    }

    private static function isInsidePath(string $path, string $root): bool
    {
        $path = rtrim(str_replace('\\\\', '/', $path), '/');
        $root = rtrim(str_replace('\\\\', '/', $root), '/');

        return $path === $root || str_starts_with($path, $root . '/');
    }
}
