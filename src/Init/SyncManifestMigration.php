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
            $temporary = $path . '.migrate';
            $done = $result['content'] === null
                ? unlink($path)
                : file_put_contents($temporary, $result['content']) === strlen($result['content']) && rename($temporary, $path);
            if (!$done) {
                throw new RuntimeException('Unable to migrate the sync manifest: ' . $path);
            }
        }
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
     * manifest is a current one or none this class can judge; whoever loads that one says what is wrong with it.
     *
     * @return array{step: Step, content: string|null}|string|null
     */
    private function examine(string $path, string $kind, string $agent, string $targetRoot): array|string|null
    {
        $raw = file_get_contents($path);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded) || ($decoded['kind'] ?? null) !== $kind || ($decoded['agent'] ?? null) !== $agent || !is_array($decoded['entries'] ?? null)) {
            return null;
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

        $display = (new ProjectLayout($this->rootPath))->display($path);
        if (is_link($path) && in_array($decoded['version'] ?? null, self::OLD_VERSIONS, true)) {
            return $display . ' is of an earlier version and a symbolic link. Replace it with a regular file first.';
        }
        if (($decoded['version'] ?? null) === self::NAMES_ONLY) {
            if (!ManagedTargetOwnership::of($this->rootPath, $targetRoot)->projectLocal) {
                return $display . ' was written before agent-loop 0.16.4 and lies outside this project, where other projects may use it. '
                    . 'Delete it when none does, then run agent-loop setup install-assets --agent=' . $agent . ' again.';
            }

            return ['step' => $this->step('remove-manifest', $display, 'it was written before 0.16.4 and records no digests. The '
                . count($names) . ' installed files stay; afterwards agent-loop setup install-assets --agent=' . $agent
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
        try {
            InitSyncManifest::fromPayload($path, $payload, $kind, $agent);
        } catch (InvalidArgumentException $exception) {
            return $exception->getMessage() . '. Repair or delete this file.';
        }

        return [
            'step' => $this->step('rewrite-manifest', $display, 'it was written before 0.18.4 and misses the source_reference field'),
            'content' => json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n",
        ];
    }

    /** @return Step */
    private function step(string $kind, string $path, string $reason): array
    {
        return ['owner' => 'agent-loop', 'kind' => $kind, 'path' => $path, 'to' => null, 'reason' => $reason];
    }
}
