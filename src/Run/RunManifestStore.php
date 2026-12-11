<?php

declare(strict_types=1);

namespace voku\AgentLoop\Run;

use JsonException;
use RuntimeException;
use voku\AgentLoop\PathResolver;
use voku\AgentLoop\ProjectLayout;

final readonly class RunManifestStore
{
    /**
     * Owner references that keep moving after a Run has finished: a later map refresh or search-index
     * build changes them without changing what the Run proved (#1703).
     */
    private const array POST_CLOSE_DRIFTING_REFERENCES = ['map', 'search_index'];

    public function __construct(private string $rootPath)
    {
    }

    public function path(string $taskId): string
    {
        return (new ProjectLayout($this->rootPath))->runFile($taskId, 'manifest.json');
    }

    public function write(RunManifest $manifest): string
    {
        $path = $this->path($manifest->taskId);
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create run-manifest directory: ' . $directory);
        }

        $temporary = $path . '.tmp-' . getmypid() . '-' . bin2hex(random_bytes(4));
        if (file_put_contents($temporary, $manifest->toJson(), LOCK_EX) === false) {
            throw new RuntimeException('Unable to write temporary run manifest: ' . $temporary);
        }
        if (!rename($temporary, $path)) {
            if (is_file($temporary)) {
                unlink($temporary);
            }

            throw new RuntimeException('Unable to publish run manifest: ' . $path);
        }

        return $path;
    }

    /** @return array<string, mixed>|null */
    public function read(string $taskId): ?array
    {
        $path = $this->path($taskId);
        if (!is_file($path)) {
            return null;
        }

        try {
            $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Invalid run manifest JSON in ' . $path . ': ' . $exception->getMessage(), 0, $exception);
        }

        if (!is_array($decoded)) {
            throw new RuntimeException('Invalid run manifest in ' . $path . '.');
        }
        if (($decoded['schema_version'] ?? null) !== RunManifest::SCHEMA_VERSION) {
            throw new RuntimeException('Unsupported run-manifest schema version in ' . $path . '.');
        }

        return $decoded;
    }

    /**
     * @return array{
     *     state: 'missing'|'current'|'stale',
     *     path: string,
     *     current_sha256: string,
     *     stored_sha256: string|null,
     *     reason?: string,
     *     reference_drift?: non-empty-list<string>
     * }
     */
    public function status(RunManifest $manifest): array
    {
        $currentJson = $manifest->toJson();
        $currentSha = hash('sha256', $currentJson);
        $relativePath = PathResolver::relativeTo($this->rootPath, $this->path($manifest->taskId));

        try {
            $stored = $this->read($manifest->taskId);
        } catch (RuntimeException $exception) {
            return [
                'state' => 'stale',
                'path' => $relativePath,
                'current_sha256' => 'sha256:' . $currentSha,
                'stored_sha256' => null,
                'reason' => $exception->getMessage(),
            ];
        }

        if ($stored === null) {
            return [
                'state' => 'missing',
                'path' => $relativePath,
                'current_sha256' => 'sha256:' . $currentSha,
                'stored_sha256' => null,
            ];
        }

        $storedJson = CanonicalJson::pretty($stored);
        $storedSha = hash('sha256', $storedJson);
        $status = [
            'state' => hash_equals($storedSha, $currentSha) ? 'current' : 'stale',
            'path' => $relativePath,
            'current_sha256' => 'sha256:' . $currentSha,
            'stored_sha256' => 'sha256:' . $storedSha,
        ];

        $drift = $status['state'] === 'stale' ? $this->postCloseReferenceDrift($stored, $manifest) : [];
        if ($drift !== []) {
            $status['state'] = 'current';
            $status['reference_drift'] = $drift;
        }

        return $status;
    }

    /**
     * For a finished Run (closed or retired), the references that moved since the manifest was stored,
     * when nothing else differs; empty when the Run is unfinished or anything else changed.
     *
     * @param array<string, mixed> $stored
     *
     * @return list<string>
     */
    private function postCloseReferenceDrift(array $stored, RunManifest $manifest): array
    {
        if (!isset($manifest->references['closure']) && !isset($manifest->references['retirement'])) {
            return [];
        }

        $live = $manifest->toArray();
        $storedReferences = is_array($stored['references'] ?? null) ? $stored['references'] : [];
        $drift = [];
        foreach (self::POST_CLOSE_DRIFTING_REFERENCES as $name) {
            if (CanonicalJson::pretty([$storedReferences[$name] ?? null]) !== CanonicalJson::pretty([$manifest->references[$name] ?? null])) {
                $drift[] = $name;
            }
            unset($storedReferences[$name], $live['references'][$name]);
        }
        $stored['references'] = $storedReferences;

        return CanonicalJson::pretty($stored) === CanonicalJson::pretty($live) ? $drift : [];
    }
}
