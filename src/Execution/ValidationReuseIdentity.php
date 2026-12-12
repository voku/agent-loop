<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

use voku\AgentLoop\Process\GitLocationEnvironment;

/**
 * The identity under which `verify` may reuse a command that a candidate-validation stage of the same Run already
 * passed in place, instead of executing it again.
 *
 * It binds the canonical real path of the workspace the command runs in, so a receipt recorded in one checkout or
 * worktree never stands for another one with the same content (a command may depend on its directory), and the
 * whole-tree observation of the workspace and what that observation leaves out but a declared command
 * may read: the tracked files under the state root (board cards, Learning records; not `runs/`, which Loop writes
 * during the Run), the installed Composer and npm dependency state, the Git metadata a command may read (HEAD, the
 * index entries, the refs and the local configuration), and the `php`, `composer`, `node` and `npm` that a command
 * resolves on PATH from the workspace. Anything it cannot observe makes the identity unknown, and an unknown identity
 * is never reused.
 *
 * `gitIndependentDigest()` is the same identity without HEAD, the index entries and the refs; `finish` uses it only for
 * a command that `validation.reuse.git_independent_commands` declares Git-metadata-independent at the Contract base.
 * `verify` never does.
 *
 * Not covered, by decision: other ignored or untracked files, files outside the checkout (global tool configuration,
 * caches, symlinked path repositories), environment variables, php.ini beyond the loaded extensions, system packages,
 * network services and time.
 *
 * @internal Owner-side execution evidence; not a public extension point.
 */
final readonly class ValidationReuseIdentity
{
    /** Ignored dependency state that a declared command may read; each is recorded as present with its digest, or absent. */
    private const array DEPENDENCY_MANIFESTS = ['vendor/composer/installed.json', 'node_modules/.package-lock.json'];

    /** Executables resolved on PATH whose resolved file is bound by digest. */
    private const array TOOL_FILES = ['composer', 'npm'];

    /**
     * @param string|null $stateRoot the workspace-relative state root, for example `.agent-loop`; null when it lies
     *                               outside the workspace, which leaves the identity unknown
     * @param null|\Closure(string): ?string $probe replaces running a probe: receives its description (`cd <workspace> && <argv>`)
     *                                            and returns its trimmed output, or null when it fails
     */
    public function __construct(private ?string $stateRoot, private ?\Closure $probe = null)
    {
    }

    /**
     * The identity digest for a command in a workspace whose whole tree was observed as `$wholeTree`, or null when
     * part of the environment cannot be observed.
     *
     * @return non-empty-string|null
     */
    public function digest(string $workspace, string $wholeTree, string $command): ?string
    {
        $path = self::canonicalWorkspace($workspace);
        $environment = $this->environment($workspace);
        $stateFiles = $this->trackedStateFiles($workspace);
        $git = $this->gitMetadata($workspace);
        if ($path === null || $environment === null || $stateFiles === null || $git === null) {
            return null;
        }

        // A value that cannot be encoded exactly (invalid UTF-8) has no identity; it is never substituted.
        $json = json_encode([
            'schema' => 'validation-reuse-identity-v4',
            'workspace' => $path,
            'command' => $command,
            'whole_tree' => $wholeTree,
            'state_root_files' => $stateFiles,
            'git' => $git,
            'environment' => $environment,
        ], JSON_UNESCAPED_SLASHES);

        return $json === false ? null : 'sha256:' . hash('sha256', $json);
    }

    /**
     * The identity digest of a command that a human declared Git-metadata-independent
     * (`validation.reuse.git_independent_commands`), or null when part of the environment cannot be observed.
     *
     * It binds everything `digest()` binds except HEAD, the index entries and the refs, so it stays the same when the
     * candidate is committed. The local Git configuration stays bound. A distinct schema keeps the two digests apart.
     *
     * @return non-empty-string|null
     */
    public function gitIndependentDigest(string $workspace, string $wholeTree, string $command): ?string
    {
        $path = self::canonicalWorkspace($workspace);
        $environment = $this->environment($workspace);
        $stateFiles = $this->trackedStateFiles($workspace);
        $config = $this->gitConfig($workspace);
        if ($path === null || $environment === null || $stateFiles === null || $config === null) {
            return null;
        }

        $json = json_encode([
            'schema' => 'validation-reuse-identity-v4-git-independent',
            'workspace' => $path,
            'command' => $command,
            'whole_tree' => $wholeTree,
            'state_root_files' => $stateFiles,
            'git' => ['config' => $config],
            'environment' => $environment,
        ], JSON_UNESCAPED_SLASHES);

        return $json === false ? null : 'sha256:' . hash('sha256', $json);
    }

    /** The workspace's canonical real path with forward slashes, or null when it cannot be resolved. */
    private static function canonicalWorkspace(string $workspace): ?string
    {
        $path = realpath($workspace);

        return $path === false ? null : str_replace('\\', '/', $path);
    }

    /**
     * Digests of the tracked files under the state root, which the whole-tree observation resets to the base.
     *
     * @return array<string, string>|null
     */
    private function trackedStateFiles(string $workspace): ?array
    {
        $root = $this->stateRoot === null ? '' : trim($this->stateRoot, '/');
        if ($root === '') {
            return null;
        }
        $listing = $this->probe($workspace, ['git', 'ls-files', '-z', '--', $root]);
        if ($listing === null) {
            return null;
        }

        $files = [];
        foreach (explode("\0", $listing) as $path) {
            if ($path === '' || str_starts_with($path, $root . '/runs/')) {
                continue;
            }
            $absolute = rtrim($workspace, '/') . '/' . $path;
            if (!file_exists($absolute)) {
                $files[$path] = 'absent';
                continue;
            }
            $digest = is_file($absolute) && is_readable($absolute) ? hash_file('sha256', $absolute) : false;
            if ($digest === false) {
                return null;
            }
            $files[$path] = 'sha256:' . $digest;
        }
        ksort($files, SORT_STRING);

        return $files;
    }

    /**
     * Digests of the Git metadata that the whole-tree observation does not depend on but a command such as
     * `git diff --exit-code` or a changelog check against a ref may read: HEAD, the index entries, the refs and the
     * local configuration. A repository without commits records HEAD as absent.
     *
     * @return array<string, string>|null
     */
    private function gitMetadata(string $workspace): ?array
    {
        $index = $this->probe($workspace, ['git', 'ls-files', '-s', '-z']);
        $refs = $this->probe($workspace, ['git', 'for-each-ref', '--format=%(refname) %(objectname)']);
        $config = $this->gitConfig($workspace);
        if ($index === null || $refs === null || $config === null) {
            return null;
        }
        $head = $this->probe($workspace, ['git', 'rev-parse', '--verify', '-q', 'HEAD'], silentFailureIsAbsence: true);

        return [
            'head' => $head === null || $head === '' ? 'absent' : $head,
            'index' => 'sha256:' . hash('sha256', $index),
            'refs' => 'sha256:' . hash('sha256', $refs),
            'config' => $config,
        ];
    }

    /** The digest of the local Git configuration, or null when it cannot be read. */
    private function gitConfig(string $workspace): ?string
    {
        $config = $this->probe($workspace, ['git', 'config', '--local', '--list', '-z']);

        return $config === null ? null : 'sha256:' . hash('sha256', $config);
    }

    /** @return array<string, mixed>|null */
    private function environment(string $workspace): ?array
    {
        $dependencies = [];
        foreach (self::DEPENDENCY_MANIFESTS as $relative) {
            $digest = $this->fileDigest(rtrim($workspace, '/') . '/' . $relative);
            if ($digest === null) {
                return null;
            }
            $dependencies[$relative] = $digest;
        }

        $php = $this->resolvedRuntime($workspace, 'php', ['-r', 'echo PHP_VERSION, "|"; $e = get_loaded_extensions(); sort($e); echo implode(",", $e);']);
        $node = $this->resolvedRuntime($workspace, 'node', ['--version']);
        if ($php === null || $node === null) {
            return null;
        }
        $tools = [];
        foreach (self::TOOL_FILES as $tool) {
            $resolved = $this->resolve($workspace, $tool);
            if ($resolved === null) {
                return null;
            }
            $digest = $resolved === 'absent' ? 'absent' : $this->fileDigest($resolved);
            if ($digest === null) {
                return null;
            }
            $tools[$tool] = $resolved === 'absent' ? 'absent' : $resolved . ' ' . $digest;
        }

        return ['dependencies' => $dependencies, 'php' => $php, 'node' => $node, 'tools' => $tools];
    }

    /**
     * The resolved path and probe output of a runtime on PATH, `absent` when it is not installed, or null when unknown.
     *
     * @param list<string> $versionArguments
     */
    private function resolvedRuntime(string $workspace, string $name, array $versionArguments): ?string
    {
        $resolved = $this->resolve($workspace, $name);
        if ($resolved === null || $resolved === 'absent') {
            return $resolved;
        }
        $version = $this->probe($workspace, [$resolved, ...$versionArguments]);

        return $version === null || $version === '' ? null : $resolved . ' ' . $version;
    }

    /**
     * The real path a tool resolves to on PATH from the workspace, as a declared command resolves it, `absent` when
     * none, or null when it cannot be resolved. A relative PATH entry resolves against the workspace.
     */
    private function resolve(string $workspace, string $name): ?string
    {
        $path = $this->probe($workspace, ['sh', '-c', 'command -v "$1"', 'sh', $name], silentFailureIsAbsence: true);
        if ($path === null) {
            return null;
        }
        if ($path === '') {
            return 'absent';
        }
        $real = realpath(str_starts_with($path, '/') ? $path : rtrim($workspace, '/') . '/' . $path);

        return $real === false ? null : $real;
    }

    /** `absent`, `sha256:<digest>`, or null when the file exists but cannot be read. */
    private function fileDigest(string $path): ?string
    {
        if (!file_exists($path)) {
            return 'absent';
        }
        $digest = is_file($path) && is_readable($path) ? hash_file('sha256', $path) : false;

        return $digest === false ? null : 'sha256:' . $digest;
    }

    /**
     * Runs a probe in the workspace and returns its trimmed output, or null when it fails. It runs
     * without the Git location variables a Git hook or an outer tool may have set (GIT_DIR, GIT_INDEX_FILE, ...), as
     * declared validation runs (DeclaredValidationShell), so it observes the repository and index the command it
     * stands for does.
     *
     * @param non-empty-list<string> $argv
     * @param bool                   $silentFailureIsAbsence a non-zero exit without output is an observed absence
     *                                                       (`command -v`, `rev-parse --verify -q HEAD`): ''
     */
    private function probe(string $workspace, array $argv, bool $silentFailureIsAbsence = false): ?string
    {
        if ($this->probe !== null) {
            return ($this->probe)('cd ' . escapeshellarg($workspace) . ' && ' . implode(' ', $argv));
        }

        $pipes = [];
        $process = proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $workspace, GitLocationEnvironment::withoutRepositoryLocation());
        if (!is_resource($process)) {
            return null;
        }
        $output = trim((string) stream_get_contents($pipes[1]), "\n");
        fclose($pipes[1]);
        if (proc_close($process) !== 0) {
            return $silentFailureIsAbsence && $output === '' ? '' : null;
        }

        return $output;
    }
}
