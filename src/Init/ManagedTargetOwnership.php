<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

/**
 * Whether this project may replace or remove what a managed target root holds.
 *
 * The manifest records where an asset came from, not who consumes it: a root outside the project (a shared
 * CODEX_HOME, an `*_SKILLS_DIR` override) may also serve other projects, whose entries look exactly like stale or
 * outdated ones from here. Source provenance is not consumer ownership, and consumer ownership is not mutation
 * authority (#1431, #1440).
 *
 * Skill writes require a project-local root, even for first installation (#1440). For other assets:
 * Only a root whose canonical path lies inside the canonical project root is demonstrably project-local; there the
 * sync commands keep their existing behaviour. Every other root, including one whose path cannot be resolved, has
 * unestablished ownership: a vacant target may be installed, an identical one is left alone, and everything else
 * (replace, update to another version, stale removal, uninstall, `--force`) is blocked. `--adopt-existing` there
 * only records an unmanaged target and grants no later replace or remove.
 */
final readonly class ManagedTargetOwnership
{
    public const string INSTALL = 'install';
    public const string KEEP = 'keep';
    public const string BLOCKED = 'blocked';
    public const string ADOPT = 'adopt';

    private function __construct(
        public string $targetRoot,
        public bool $projectLocal,
    ) {
    }

    public static function of(string $projectRoot, string $targetRoot): self
    {
        $project = self::canonical($projectRoot);
        $target = self::canonical($targetRoot);

        if ($project !== null && $target !== null && PHP_OS_FAMILY === 'Windows') {
            $project = strtolower($project);
            $target = strtolower($target);
        }

        return new self(
            rtrim($targetRoot, '/'),
            $project !== null && $target !== null && ($target === $project || str_starts_with($target, rtrim($project, '/') . '/')),
        );
    }

    /** @return non-empty-string|null */
    public static function skillWriteRefusal(string $projectRoot, string $targetRoot): ?string
    {
        $manifest = rtrim($targetRoot, '/') . '/' . InitSyncManifest::fileName();
        if (self::of($projectRoot, $targetRoot)->projectLocal && !is_link($manifest)) {
            return null;
        }

        return 'Managed skills require a project-local directory and a regular manifest. Refusing ' . InitConfigLoader::oneLine($targetRoot)
            . '. Set the host skills directory inside this checkout (for example CODEX_SKILLS_DIR="$PWD/.codex/skills" for Codex).';
    }

    /** Why this root's entries are only ever added or left alone. */
    public function reason(): string
    {
        return 'ownership of ' . $this->targetRoot . ' is not established: it lies outside this project, so other projects may use what it holds';
    }

    /**
     * Decides, for a root that is not project-local, what may happen to each desired entry. The same decisions drive
     * the dry-run preview and the real run.
     *
     * A null manifest means none exists yet. `retain` lists every recorded entry the manifest must keep verbatim: whatever this run does not newly install or
     * adopt. `failure` is set when the command must stop before touching anything.
     *
     * @param list<string> $desiredEntries entries this command would materialize
     * @param callable(string): ?string $desiredDigest representation digest this project would project for an entry
     * @return array{decisions:array<string, self::INSTALL|self::KEEP|self::BLOCKED|self::ADOPT>,reasons:array<string, string>,retain:list<string>,failure:?string}
     */
    public function plan(?InitSyncManifest $manifest, array $desiredEntries, callable $desiredDigest, bool $force, bool $adoptExisting): array
    {
        if ($manifest !== null && !$manifest->hasDriftEvidence() && $manifest->managedEntries() !== []) {
            return [
                'decisions' => [],
                'reasons' => [],
                'retain' => [],
                'failure' => 'the manifest in ' . $this->targetRoot . ' carries no drift evidence, so its records cannot be preserved, and '
                    . $this->reason(),
            ];
        }

        $decisions = [];
        $reasons = [];
        foreach ($desiredEntries as $entry) {
            $path = $this->targetRoot . '/' . (str_contains($entry, '#') ? explode('#', $entry, 2)[0] : $entry);
            if (!file_exists($path) && !is_link($path)) {
                $decisions[$entry] = self::INSTALL;

                continue;
            }

            if ($manifest === null || !$manifest->isManaged($entry)) {
                if ($adoptExisting) {
                    $decisions[$entry] = self::ADOPT;

                    continue;
                }
                if (!$force) {
                    return [
                        'decisions' => [],
                        'reasons' => [],
                        'retain' => [],
                        'failure' => 'unmanaged target already exists ' . $path . ' (use --adopt-existing to record it as managed without touching its content; --force does not overwrite it because '
                            . $this->reason() . ')',
                    ];
                }

                $decisions[$entry] = self::BLOCKED;
                $reasons[$entry] = 'unmanaged content; --force does not overwrite it because ' . $this->reason();

                continue;
            }

            $current = InitSyncManifest::representationDigest($this->targetRoot, $entry);
            $desired = $desiredDigest($entry);
            if ($current !== null && $desired !== null && hash_equals($desired, $current)) {
                $decisions[$entry] = self::KEEP;

                continue;
            }

            $decisions[$entry] = self::BLOCKED;
            $reasons[$entry] = 'differs from what this project would project; not replaced because ' . $this->reason();
        }

        $retain = [];
        foreach ($manifest?->managedEntries() ?? [] as $entry) {
            $decision = $decisions[$entry] ?? null;
            if ($decision !== self::INSTALL && $decision !== self::ADOPT) {
                $retain[] = $entry;
            }
        }

        return ['decisions' => $decisions, 'reasons' => $reasons, 'retain' => $retain, 'failure' => null];
    }

    /**
     * Canonical absolute path: the realpath of the nearest existing ancestor (symlink aliases resolved) plus the
     * not-yet-existing remainder. Null when the path is relative, cannot be resolved, or its remainder climbs out.
     * On Windows a drive-letter path (`C:/...`, `C:\\...`) is absolute too; its walk stops at the drive root.
     */
    private static function canonical(string $path): ?string
    {
        $path = str_replace('\\', '/', $path);
        $driveLetter = PHP_OS_FAMILY === 'Windows' && preg_match('#\A[A-Za-z]:/#', $path) === 1;
        if (!$driveLetter && !str_starts_with($path, '/')) {
            return null;
        }

        $remainder = [];
        $current = self::withDriveRoot(rtrim($path, '/'));
        while ($current !== '' && !file_exists($current)) {
            $segment = basename($current);
            if (is_link($current) || $segment === '..') {
                return null;
            }
            if ($segment !== '.') {
                array_unshift($remainder, $segment);
            }
            $parent = self::withDriveRoot(str_replace('\\', '/', dirname($current)));
            if ($parent === $current || preg_match('#\A[A-Za-z]:/\z#', $current) === 1) {
                return null;
            }
            $current = $parent === '/' ? '' : $parent;
        }

        $resolved = realpath($current === '' ? '/' : $current);
        if ($resolved === false) {
            return null;
        }
        $resolved = rtrim(str_replace('\\', '/', $resolved), '/');

        return $remainder === [] ? ($resolved === '' ? '/' : $resolved) : $resolved . '/' . implode('/', $remainder);
    }

    /** `C:` alone names the drive's current directory on Windows; the walk means its root `C:/`. */
    private static function withDriveRoot(string $path): string
    {
        return preg_match('#\A[A-Za-z]:\z#', $path) === 1 ? $path . '/' : $path;
    }
}
