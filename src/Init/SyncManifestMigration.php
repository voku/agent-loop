<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use InvalidArgumentException;
use RuntimeException;
use voku\AgentLoop\ProjectLayout;

/**
 * Brings the `.agent-loop-manifest.json` files of installed host assets to the version {@see InitSyncManifest} reads.
 *
 * - Version 2 (0.16.4 to 0.18.3) misses only the package-relative source, so it becomes version 3 with every record kept.
 * - Version 1 (before 0.16.4) lists names without a digest, so nothing proves which files are unchanged. The manifest is
 *   removed and the files stay: the next install then asks what to do with them, as for any file it did not write.
 *   Outside this project that manifest may belong to other projects as well, so there a human decides.
 *
 * @phpstan-import-type Step from ProjectMigrationPlan
 * @phpstan-import-type Conflict from ProjectMigrationPlan
 */
final readonly class SyncManifestMigration
{
    /** @var list<int> */
    public const array OLD_VERSIONS = [self::NAMES_ONLY, self::ABSOLUTE_SOURCES];

    private const int NAMES_ONLY = 1;
    private const int ABSOLUTE_SOURCES = 2;

    public function __construct(private string $rootPath)
    {
    }

    public function plan(): ProjectMigrationPlan
    {
        $steps = [];
        $conflicts = [];
        foreach ($this->manifests() as $manifest) {
            $result = $this->examine(...$manifest);
            if (is_string($result)) {
                $conflicts[] = ['owner' => 'agent-loop', 'reason' => $result];
            } elseif ($result !== null) {
                $steps[] = $result['step'];
            }
        }

        return new ProjectMigrationPlan($steps, $conflicts);
    }

    public function apply(): void
    {
        foreach ($this->manifests() as $manifest) {
            $result = $this->examine(...$manifest);
            if (is_string($result)) {
                throw new RuntimeException($result);
            }
            if ($result === null) {
                continue;
            }
            $path = $manifest[0];
            if (!($result['content'] === null ? unlink($path) : $this->replace($path, $result['content']))) {
                throw new RuntimeException('Unable to migrate the sync manifest: ' . $path);
            }
        }
    }

    /** Writes a new file that nobody else can have prepared, for example as a link to somewhere else, and renames it. */
    private function replace(string $path, string $content): bool
    {
        $temporary = $path . '.migrate.' . bin2hex(random_bytes(6));
        $mode = fileperms($path);
        $handle = fopen($temporary, 'xb');
        if ($handle === false) {
            return false;
        }
        $written = fwrite($handle, $content) === strlen($content);
        if (fclose($handle) && $written && ($mode === false || chmod($temporary, $mode & 0o777)) && rename($temporary, $path)) {
            return true;
        }
        unlink($temporary);

        return false;
    }

    /** @return list<array{string, string, string, string}> path, kind, host and target root of every host manifest that exists */
    private function manifests(): array
    {
        $catalog = new ManagedAssetTargetCatalog($this->rootPath);
        $targets = [
            ['hooks', 'codex', $catalog->codexHooksTargetRoot()],
            ['hooks', 'claude', $catalog->claudeHooksTargetRoot()],
        ];
        foreach (InitAgent::canonicalNames() as $agent) {
            $targets[] = ['skills', $agent, $catalog->skillsTargetRoot($agent)];
            $targets[] = ['subagents', $agent, $catalog->subagentsTargetRoot($agent)];
        }

        $manifests = [];
        foreach ($targets as [$kind, $agent, $root]) {
            $path = rtrim($root, '/') . '/' . InitSyncManifest::fileName();
            if (is_file($path)) {
                $manifests[] = [$path, $kind, $agent, $root];
            }
        }

        return $manifests;
    }

    /**
     * The step one manifest needs and its new content (null to remove it), the conflict as text, or null when the
     * manifest is a current one or belongs to something else.
     *
     * @return array{step: Step, content: string|null}|string|null
     */
    private function examine(string $path, string $kind, string $agent, string $targetRoot): array|string|null
    {
        $display = (new ProjectLayout($this->rootPath))->display($path);
        $raw = is_readable($path) ? file_get_contents($path) : false;
        if ($raw === false) {
            return $display . ' cannot be read, so nothing says whether it is of an earlier version. Make it readable.';
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return $display . ' is not valid JSON. Repair or delete this file.';
        }
        if (($decoded['kind'] ?? null) !== $kind || ($decoded['agent'] ?? null) !== $agent) {
            return null;
        }
        if (($decoded['version'] ?? null) === InitSyncManifest::PROJECTION_VERSION) {
            $invalid = $this->invalid($path, $decoded, $kind, $agent);
            if ($invalid !== null) {
                return $invalid;
            }
        }
        $old = in_array($decoded['version'] ?? null, self::OLD_VERSIONS, true);
        if (!is_array($decoded['entries'] ?? null)) {
            return $old ? $display . ' has no list of entries. Repair or delete this file.' : null;
        }

        $names = [];
        foreach ($decoded['entries'] as $entry) {
            $name = is_array($entry) ? $entry['target'] ?? null : $entry;
            if (is_string($name)) {
                $names[] = $name;
            }
        }
        $oldHooks = $kind === 'hooks' && $agent === 'claude' ? ClaudeHookRegistrationProjector::oldInstallRefusal($names) : null;
        if ($oldHooks !== null) {
            return $oldHooks;
        }

        if (is_link($path) && $old) {
            return $display . ' is of an earlier version and a symbolic link. Replace it with a regular file first.';
        }
        if (($decoded['version'] ?? null) === self::NAMES_ONLY) {
            if (array_filter($decoded['entries'], static fn (mixed $entry): bool => !is_string($entry) || $entry === '') !== []) {
                return $display . ' lists an entry that is not a name. Repair or delete this file.';
            }
            $install = 'agent-loop setup install-assets --agent=' . $agent . ($kind === 'hooks' ? ' --with-hooks' : '');
            if (!ManagedTargetOwnership::of($this->rootPath, $targetRoot)->projectLocal) {
                return $display . ' was written before agent-loop 0.16.4 and lies outside this project, where other projects may use it. '
                    . 'Delete it when none does, then run ' . $install . ' again.';
            }

            return ['step' => $this->step('remove-manifest', $display, 'it was written before 0.16.4 and records no digests. The '
                . count($names) . ' installed files stay; afterwards ' . $install
                . ' --force replaces them, or --adopt-existing keeps them as your own'), 'content' => null];
        }
        if (($decoded['version'] ?? null) !== self::ABSOLUTE_SOURCES) {
            return null;
        }

        $entries = [];
        foreach ($decoded['entries'] as $entry) {
            $entries[] = is_array($entry) ? [...$entry, 'source_reference' => null] : $entry;
        }
        $payload = [...$decoded, 'version' => InitSyncManifest::PROJECTION_VERSION, 'entries' => $entries];
        $invalid = $this->invalid($path, $payload, $kind, $agent);
        if ($invalid !== null) {
            return $invalid;
        }

        return [
            'step' => $this->step('rewrite-manifest', $display, 'it was written before 0.18.4 and misses the source_reference field'),
            'content' => json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n",
        ];
    }

    /**
     * Why the owner of the current format refuses this payload, or null when it reads it.
     *
     * @param array<array-key, mixed> $payload
     */
    private function invalid(string $path, array $payload, string $kind, string $agent): ?string
    {
        try {
            InitSyncManifest::fromPayload($path, $payload, $kind, $agent);
        } catch (InvalidArgumentException $exception) {
            return $exception->getMessage() . '. Repair or delete this file.';
        }

        return null;
    }

    /** @return Step */
    private function step(string $kind, string $path, string $reason): array
    {
        return ['owner' => 'agent-loop', 'kind' => $kind, 'path' => $path, 'to' => null, 'reason' => $reason];
    }
}
