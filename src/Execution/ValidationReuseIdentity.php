<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

/**
 * The identity under which `verify` may reuse a command that a candidate-validation stage of the same Run already
 * passed in place, instead of executing it again.
 *
 * It binds the whole-tree observation of the workspace and what that observation leaves out but a declared command
 * may read: the tracked files under the state root (board cards, Learning records; not `runs/`, which Loop writes
 * during the Run), the installed Composer and npm dependency state, and the `php`, `composer`, `node` and `npm` that
 * a command resolves on PATH. Anything it cannot observe makes the identity unknown, and an unknown identity is never
 * reused.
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
     * @param null|\Closure(string): ?string $probe runs a shell probe and returns its trimmed output, or null when it fails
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
        $environment = $this->environment($workspace);
        $stateFiles = $this->trackedStateFiles($workspace);
        if ($environment === null || $stateFiles === null) {
            return null;
        }

        // A value that cannot be encoded exactly (invalid UTF-8) has no identity; it is never substituted.
        $json = json_encode([
            'schema' => 'validation-reuse-identity-v2',
            'command' => $command,
            'whole_tree' => $wholeTree,
            'state_root_files' => $stateFiles,
            'environment' => $environment,
        ], JSON_UNESCAPED_SLASHES);

        return $json === false ? null : 'sha256:' . hash('sha256', $json);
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
        $listing = $this->probe('git -C ' . escapeshellarg($workspace) . ' ls-files -z -- ' . escapeshellarg($root));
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

        $php = $this->resolvedRuntime('php', "-r 'echo PHP_VERSION, \"|\"; \$e = get_loaded_extensions(); sort(\$e); echo implode(\",\", \$e);'");
        $node = $this->resolvedRuntime('node', '--version');
        if ($php === null || $node === null) {
            return null;
        }
        $tools = [];
        foreach (self::TOOL_FILES as $tool) {
            $resolved = $this->resolve($tool);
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

    /** The resolved path and probe output of a runtime on PATH, `absent` when it is not installed, or null when unknown. */
    private function resolvedRuntime(string $name, string $versionArguments): ?string
    {
        $resolved = $this->resolve($name);
        if ($resolved === null || $resolved === 'absent') {
            return $resolved;
        }
        $version = $this->probe(escapeshellarg($resolved) . ' ' . $versionArguments);

        return $version === null || $version === '' ? null : $resolved . ' ' . $version;
    }

    /** The real path a tool resolves to on PATH, `absent` when none, or null when it cannot be resolved. */
    private function resolve(string $name): ?string
    {
        $path = $this->probe('command -v ' . escapeshellarg($name));
        if ($path === null) {
            return null;
        }
        if ($path === '') {
            return 'absent';
        }
        $real = realpath($path);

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

    private function probe(string $command): ?string
    {
        if ($this->probe !== null) {
            return ($this->probe)($command);
        }

        $output = [];
        $exit = 0;
        exec($command . ' 2>/dev/null', $output, $exit);
        if ($exit !== 0) {
            // `command -v` exits non-zero when the tool is absent; that is an observed absence, not an unknown.
            return str_starts_with($command, 'command -v ') && $output === [] ? '' : null;
        }

        return implode("\n", $output) === '' ? '' : trim(implode("\n", $output), "\n");
    }
}
