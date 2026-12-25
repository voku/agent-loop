<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use InvalidArgumentException;
use JsonException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use voku\AgentLoop\PathResolver;

/** @SuppressWarnings("PHPMD.StaticAccess") */
final class InitSyncManifest
{
    private const string FILE_NAME = '.agent-loop-manifest.json';
    private const int LEGACY_VERSION = 1;
    private const int DRIFT_VERSION = 2;
    private const int PORTABLE_PROVENANCE_VERSION = 3;

    /**
     * @param array<string, array{source_id:string|null,semantic_owner:string|null,source_path:string|null,source_reference:string|null,source_sha256:string|null,representation_sha256:string|null,adopted:bool}> $entries
     * @param list<string> $requiredCapabilities
     */
    private function __construct(
        private readonly string $path,
        private readonly string $kind,
        private readonly string $agent,
        private array $entries,
        private array $requiredCapabilities,
        private int $version,
        private ?string $loadedSha256 = null,
    ) {
    }

    public static function fileName(): string
    {
        return self::FILE_NAME;
    }

    public static function load(string $targetRoot, string $kind, string $agent): self
    {
        $path = rtrim($targetRoot, '/') . '/' . self::FILE_NAME;
        if (!is_file($path)) {
            return new self($path, $kind, $agent, [], [], self::PORTABLE_PROVENANCE_VERSION);
        }

        $raw = file_get_contents($path);
        if (!is_string($raw)) {
            throw new InvalidArgumentException('Unable to read sync manifest: ' . $path);
        }

        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Invalid sync manifest JSON: ' . $path, 0, $exception);
        }

        if (!is_array($decoded)) {
            throw new InvalidArgumentException('Invalid sync manifest shape: ' . $path);
        }
        $version = $decoded['version'] ?? null;
        if (!in_array($version, [self::LEGACY_VERSION, self::DRIFT_VERSION, self::PORTABLE_PROVENANCE_VERSION], true)) {
            throw new InvalidArgumentException('Unsupported sync manifest version: ' . $path);
        }
        if (($decoded['kind'] ?? null) !== $kind || ($decoded['agent'] ?? null) !== $agent) {
            throw new InvalidArgumentException('Sync manifest kind/agent mismatch: ' . $path);
        }

        $rawEntries = $decoded['entries'] ?? null;
        if (!is_array($rawEntries) || !array_is_list($rawEntries)) {
            throw new InvalidArgumentException('Sync manifest entries must be a list: ' . $path);
        }

        $entries = match ($version) {
            self::LEGACY_VERSION => self::parseLegacyEntries($rawEntries, $path),
            self::DRIFT_VERSION => self::parseDriftEntries($rawEntries, $path, false),
            self::PORTABLE_PROVENANCE_VERSION => self::parseDriftEntries($rawEntries, $path, true),
        };

        $requiredCapabilities = [];
        if ($version !== self::LEGACY_VERSION) {
            $rawCapabilities = $decoded['required_capabilities'] ?? [];
            if (!is_array($rawCapabilities) || !array_is_list($rawCapabilities)) {
                throw new InvalidArgumentException('Sync manifest required_capabilities must be a list: ' . $path);
            }
            foreach ($rawCapabilities as $capability) {
                if (!is_string($capability) || trim($capability) === '') {
                    throw new InvalidArgumentException('Sync manifest capability must be a non-empty string: ' . $path);
                }
                $requiredCapabilities[] = $capability;
            }
            $requiredCapabilities = array_values(array_unique($requiredCapabilities));
            sort($requiredCapabilities, SORT_STRING);
        }

        return new self($path, $kind, $agent, $entries, $requiredCapabilities, $version, hash('sha256', $raw));
    }

    public function isManaged(string $entry): bool
    {
        return array_key_exists($entry, $this->entries);
    }

    /** @return list<string> */
    public function managedEntries(): array
    {
        $entries = array_keys($this->entries);
        sort($entries, SORT_STRING);

        return $entries;
    }

    /**
     * @param list<string> $desiredEntries
     * @return list<string>
     */
    public function staleEntries(array $desiredEntries): array
    {
        $desired = array_fill_keys($desiredEntries, true);
        $stale = [];
        foreach (array_keys($this->entries) as $entry) {
            if (!isset($desired[$entry])) {
                $stale[] = $entry;
            }
        }
        sort($stale, SORT_STRING);

        return $stale;
    }

    public function hasDriftEvidence(): bool
    {
        return $this->version !== self::LEGACY_VERSION;
    }

    /** @return list<string> */
    public function requiredCapabilities(): array
    {
        return $this->requiredCapabilities;
    }

    /**
     * @return array{source_id:string|null,semantic_owner:string|null,source_path:string|null,source_reference:string|null,source_sha256:string|null,representation_sha256:string|null,adopted:bool}|null
     */
    public function entry(string $entry): ?array
    {
        $record = $this->entries[$entry] ?? null;
        if ($record !== null && $record['source_path'] !== null && !PathResolver::isAbsolute($record['source_path'])) {
            $record['source_path'] = dirname($this->path) . '/' . $record['source_path'];
        }

        return $record;
    }

    /**
     * Names the local content that replacing or removing `$entry` under `$targetRoot` would lose, or null when nothing
     * local is lost: the target is absent, or it still matches the representation this manifest recorded for it.
     */
    public function localContentAtRisk(string $targetRoot, string $entry): ?string
    {
        $path = rtrim($targetRoot, '/') . '/' . $entry;
        if (!file_exists($path) && !is_link($path)) {
            return null;
        }

        $metadata = $this->entry($entry);
        if ($metadata === null) {
            return 'unmanaged content';
        }
        if ($metadata['adopted']) {
            return 'adopted project-owned content';
        }

        $current = self::representationDigest($targetRoot, $entry);
        if ($metadata['representation_sha256'] === null || $current === null) {
            return 'local edits cannot be compared';
        }

        return hash_equals($metadata['representation_sha256'], $current) ? null : 'locally edited';
    }

    /** Dry-run suffix for {@see localContentAtRisk()}: empty when nothing local is lost. */
    public static function lossNote(?string $risk): string
    {
        return $risk === null ? '' : ' (' . $risk . '; its local content would be lost)';
    }

    /**
     * Legacy writer retained for repository-local manifests that are not host projections.
     *
     * @param list<string> $entries
     */
    public function write(array $entries): void
    {
        $entries = array_values(array_unique($entries));
        sort($entries, SORT_STRING);

        $this->writePayload([
            'version' => self::LEGACY_VERSION,
            'kind' => $this->kind,
            'agent' => $this->agent,
            'entries' => $entries,
        ]);

        $this->entries = self::parseLegacyEntries($entries, $this->path);
        $this->requiredCapabilities = [];
        $this->version = self::LEGACY_VERSION;
    }

    /**
     * Records fresh projections for `$sources`.
     *
     * @param array<string, ManagedAssetSource> $sources target entry => semantic source
     * @param list<HostCapability> $requiredCapabilities
     * @param list<string> $adoptedEntries
     */
    public function writeProjections(
        array $sources,
        array $requiredCapabilities,
        array $adoptedEntries = [],
    ): void {
        $this->writeProjectionRecords(
            $sources,
            self::capabilityValues($requiredCapabilities),
            $adoptedEntries,
            [],
        );
    }

    /**
     * Records fresh projections for `$sources` in a root outside the project, like {@see writeProjections()}, but
     * keeps the capabilities the manifest already requires and adds `$requiredCapabilities` to them. Such a root is
     * shared, and the records this write keeps may belong to another project whose requirements must survive it.
     * `$retainedEntries` names those records; they are kept verbatim and never re-derived from current sources.
     *
     * @param array<string, ManagedAssetSource> $sources target entry => semantic source
     * @param list<HostCapability> $requiredCapabilities
     * @param list<string> $adoptedEntries
     * @param list<string> $retainedEntries
     */
    public function writeSharedProjections(
        array $sources,
        array $requiredCapabilities,
        array $adoptedEntries,
        array $retainedEntries,
    ): void {
        $this->writeProjectionRecords(
            $sources,
            [...$this->requiredCapabilities, ...self::capabilityValues($requiredCapabilities)],
            $adoptedEntries,
            $retainedEntries,
        );
    }

    /**
     * @param list<HostCapability> $capabilities
     *
     * @return list<string>
     */
    private static function capabilityValues(array $capabilities): array
    {
        return array_map(static fn (HostCapability $capability): string => $capability->value, $capabilities);
    }

    /**
     * @param array<string, ManagedAssetSource> $sources
     * @param list<string> $capabilityValues
     * @param list<string> $adoptedEntries
     * @param list<string> $retainedEntries
     */
    private function writeProjectionRecords(
        array $sources,
        array $capabilityValues,
        array $adoptedEntries,
        array $retainedEntries,
    ): void {
        $adopted = array_fill_keys($adoptedEntries, true);
        $targetRoot = dirname($this->path);
        $entries = [];

        foreach ($sources as $target => $source) {
            $sourceDigest = self::digestPath($source->path);
            if ($sourceDigest === null) {
                throw new InvalidArgumentException('Managed projection source is missing or unreadable: ' . $source->path);
            }
            $representationDigest = self::representationDigest($targetRoot, $target);
            if ($representationDigest === null) {
                throw new InvalidArgumentException('Managed projection target is missing or unreadable: ' . $targetRoot . '/' . $target);
            }

            $entry = [
                'source_id' => $source->id,
                'semantic_owner' => $source->owner,
                'source_path' => $source->reference === null ? $this->recordedSourcePath($source) : null,
                'source_reference' => $source->reference,
                'source_sha256' => $sourceDigest,
                'representation_sha256' => $representationDigest,
                'adopted' => isset($adopted[$target]),
            ];
            $entries[$target] = $entry;
        }

        if ($this->hasDriftEvidence()) {
            foreach ($retainedEntries as $target) {
                $existing = $this->entries[$target] ?? null;
                if ($existing !== null && !isset($entries[$target])) {
                    $entries[$target] = $existing;
                }
            }
        }

        ksort($entries, SORT_STRING);
        $records = [];
        foreach ($entries as $target => $entry) {
            $records[] = self::projectionRecord($target, $entry, self::PORTABLE_PROVENANCE_VERSION);
        }

        $capabilityValues = array_values(array_unique($capabilityValues));
        sort($capabilityValues, SORT_STRING);

        $this->writePayload([
            'version' => self::PORTABLE_PROVENANCE_VERSION,
            'kind' => $this->kind,
            'agent' => $this->agent,
            'required_capabilities' => $capabilityValues,
            'entries' => $records,
        ]);

        $this->entries = $entries;
        $this->requiredCapabilities = $capabilityValues;
        $this->version = self::PORTABLE_PROVENANCE_VERSION;
    }

    /**
     * A project's own source is recorded relative to this manifest when the manifest lies inside the same project, so
     * a committed manifest names no local directory and is the same in every checkout. Every other path stays absolute.
     */
    private function recordedSourcePath(ManagedAssetSource $source): string
    {
        $targetRoot = realpath(dirname($this->path));
        if ($source->projectRoot === null || $targetRoot === false) {
            return $source->path;
        }
        $targetRoot = str_replace('\\', '/', $targetRoot);
        if (!str_starts_with($targetRoot . '/', $source->projectRoot . '/')) {
            return $source->path;
        }

        $targetSegments = explode('/', $targetRoot);
        $sourceSegments = explode('/', $source->path);
        $shared = 0;
        while (isset($targetSegments[$shared], $sourceSegments[$shared]) && $targetSegments[$shared] === $sourceSegments[$shared]) {
            ++$shared;
        }

        return implode('/', [...array_fill(0, count($targetSegments) - $shared, '..'), ...array_slice($sourceSegments, $shared)]);
    }

    /**
     * Drops entries from a drift-evidence manifest, keeping every other record
     * exactly as it was.
     *
     * Uninstall needs this because a partial removal must leave the retained
     * entries' ownership evidence intact — rebuilding the manifest from current
     * sources would quietly re-bless entries the caller was told were blocked.
     * Removing the last managed entry deletes the manifest, so an emptied
     * target does not keep claiming ownership of nothing.
     *
     * @param list<string> $entriesToRemove
     */
    public function removeEntries(array $entriesToRemove): void
    {
        if (!$this->hasDriftEvidence()) {
            throw new InvalidArgumentException(
                'Refusing to rewrite a manifest without drift evidence: ' . $this->path,
            );
        }

        $removal = array_fill_keys($entriesToRemove, true);
        $retained = [];
        foreach ($this->entries as $target => $entry) {
            if (isset($removal[$target])) {
                continue;
            }
            $retained[$target] = $entry;
        }

        if ($retained === []) {
            $this->assertUnchangedSinceLoad();
            if (is_file($this->path) && !unlink($this->path)) {
                throw new InvalidArgumentException('Unable to remove emptied sync manifest: ' . $this->path);
            }
            $this->entries = [];
            $this->loadedSha256 = null;

            return;
        }

        ksort($retained, SORT_STRING);
        $records = [];
        foreach ($retained as $target => $entry) {
            $records[] = self::projectionRecord($target, $entry, $this->version);
        }

        $this->writePayload([
            'version' => $this->version,
            'kind' => $this->kind,
            'agent' => $this->agent,
            'required_capabilities' => $this->requiredCapabilities,
            'entries' => $records,
        ]);

        $this->entries = $retained;
    }

    public static function digestPath(string $path): ?string
    {
        if (is_link($path)) {
            return null;
        }
        if (is_file($path)) {
            $hash = hash_file('sha256', $path);

            return $hash === false ? null : 'sha256:' . $hash;
        }
        if (!is_dir($path)) {
            return null;
        }

        $root = rtrim(str_replace('\\', '/', $path), '/');
        $files = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
        );
        foreach ($iterator as $item) {
            if (!$item instanceof SplFileInfo) {
                continue;
            }
            if ($item->isLink()) {
                return null;
            }
            if (!$item->isFile()) {
                continue;
            }
            $absolute = str_replace('\\', '/', $item->getPathname());
            if (!str_starts_with($absolute, $root . '/')) {
                return null;
            }
            $relative = substr($absolute, strlen($root) + 1);
            $hash = hash_file('sha256', $item->getPathname());
            if ($hash === false) {
                return null;
            }
            $files[$relative] = $hash;
        }
        return self::digestFileHashes($files);
    }

    /**
     * The digest {@see digestPath()} computes for a directory holding exactly these files, for content that is not
     * written yet (a projection this project would install).
     *
     * @param array<string, string> $contents path relative to the directory => file content
     */
    public static function digestContents(array $contents): string
    {
        return self::digestFileHashes(array_map(static fn (string $content): string => hash('sha256', $content), $contents));
    }

    /** The digest {@see digestPath()} computes for a regular file with this content. */
    public static function digestContent(string $content): string
    {
        return 'sha256:' . hash('sha256', $content);
    }

    /** @param array<string, string> $files relative path => sha256 of its content */
    private static function digestFileHashes(array $files): string
    {
        ksort($files, SORT_STRING);

        $context = hash_init('sha256');
        foreach ($files as $relative => $hash) {
            hash_update($context, strlen($relative) . ':' . $relative . strlen($hash) . ':' . $hash);
        }

        return 'sha256:' . hash_final($context);
    }

    public static function representationDigest(string $targetRoot, string $entry): ?string
    {
        if (!str_contains($entry, '#')) {
            return self::digestPath(rtrim($targetRoot, '/') . '/' . $entry);
        }

        [$relativePath, $fragment] = explode('#', $entry, 2);
        if ($relativePath === '' || $fragment === '') {
            return null;
        }

        $path = rtrim($targetRoot, '/') . '/' . $relativePath;
        if (!is_file($path)) {
            return null;
        }
        $raw = file_get_contents($path);
        if (!is_string($raw)) {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !array_key_exists($fragment, $decoded)) {
            return null;
        }

        return 'sha256:' . hash('sha256', serialize([$fragment => self::normalizeJson($decoded[$fragment])]));
    }

    /**
     * @param list<mixed> $rawEntries
     * @return array<string, array{source_id:null,semantic_owner:null,source_path:null,source_reference:null,source_sha256:null,representation_sha256:null,adopted:false}>
     */
    private static function parseLegacyEntries(array $rawEntries, string $path): array
    {
        $entries = [];
        foreach ($rawEntries as $entry) {
            if (!is_string($entry) || trim($entry) === '') {
                throw new InvalidArgumentException('Sync manifest entry must be a non-empty string: ' . $path);
            }
            $entries[$entry] = [
                'source_id' => null,
                'semantic_owner' => null,
                'source_path' => null,
                'source_reference' => null,
                'source_sha256' => null,
                'representation_sha256' => null,
                'adopted' => false,
            ];
        }
        ksort($entries, SORT_STRING);

        return $entries;
    }

    /**
     * @param list<mixed> $rawEntries
     * @return array<string, array{source_id:string,semantic_owner:string,source_path:string|null,source_reference:string|null,source_sha256:string,representation_sha256:string,adopted:bool}>
     */
    private static function parseDriftEntries(array $rawEntries, string $path, bool $portableProvenance): array
    {
        $entries = [];
        foreach ($rawEntries as $record) {
            if (!is_array($record)) {
                throw new InvalidArgumentException('Sync manifest projection entry must be an object: ' . $path);
            }
            $target = $record['target'] ?? null;
            $sourceId = $record['source_id'] ?? null;
            $owner = $record['semantic_owner'] ?? null;
            $sourcePath = $record['source_path'] ?? null;
            $sourceReference = $portableProvenance ? ($record['source_reference'] ?? null) : null;
            $sourceSha = $record['source_sha256'] ?? null;
            $representationSha = $record['representation_sha256'] ?? null;
            $adopted = $record['adopted'] ?? false;
            foreach ([$target, $sourceId, $owner, $sourceSha, $representationSha] as $value) {
                if (!is_string($value) || trim($value) === '') {
                    throw new InvalidArgumentException('Sync manifest projection metadata must use non-empty strings: ' . $path);
                }
            }
            if ($portableProvenance) {
                if ($sourcePath !== null && (!is_string($sourcePath) || trim($sourcePath) === '')) {
                    throw new InvalidArgumentException('Sync manifest source_path must be null or a non-empty string: ' . $path);
                }
                if ($sourceReference !== null && (!is_string($sourceReference) || trim($sourceReference) === '')) {
                    throw new InvalidArgumentException('Sync manifest source_reference must be null or a non-empty string: ' . $path);
                }
                if (($sourcePath === null) === ($sourceReference === null)) {
                    throw new InvalidArgumentException('Sync manifest projection must contain exactly one source locator: ' . $path);
                }
            } elseif (!is_string($sourcePath) || trim($sourcePath) === '') {
                throw new InvalidArgumentException('Sync manifest projection metadata must use non-empty strings: ' . $path);
            }
            if (!is_bool($adopted)) {
                throw new InvalidArgumentException('Sync manifest adopted flag must be boolean: ' . $path);
            }
            if (preg_match('/^sha256:[a-f0-9]{64}$/D', $sourceSha) !== 1
                || preg_match('/^sha256:[a-f0-9]{64}$/D', $representationSha) !== 1
            ) {
                throw new InvalidArgumentException('Sync manifest projection digests must use sha256: identities: ' . $path);
            }
            if (isset($entries[$target])) {
                throw new InvalidArgumentException('Duplicate sync manifest projection target: ' . $target);
            }
            $entries[$target] = [
                'source_id' => $sourceId,
                'semantic_owner' => $owner,
                'source_path' => $sourcePath,
                'source_reference' => $sourceReference,
                'source_sha256' => $sourceSha,
                'representation_sha256' => $representationSha,
                'adopted' => $adopted,
            ];
        }
        ksort($entries, SORT_STRING);

        return $entries;
    }

    /**
     * @param array{source_id:string|null,semantic_owner:string|null,source_path:string|null,source_reference:string|null,source_sha256:string|null,representation_sha256:string|null,adopted:bool} $entry
     * @return array<string, string|bool|null>
     */
    private static function projectionRecord(string $target, array $entry, int $version): array
    {
        $record = [
            'target' => $target,
            'source_id' => $entry['source_id'],
            'semantic_owner' => $entry['semantic_owner'],
            'source_path' => $entry['source_path'],
        ];
        if ($version === self::PORTABLE_PROVENANCE_VERSION) {
            $record['source_reference'] = $entry['source_reference'];
        }
        $record['source_sha256'] = $entry['source_sha256'];
        $record['representation_sha256'] = $entry['representation_sha256'];
        $record['adopted'] = $entry['adopted'];

        return $record;
    }

    /** @param array<string, mixed> $payload */
    private function writePayload(array $payload): void
    {
        $directory = dirname($this->path);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new InvalidArgumentException('Unable to create sync manifest directory: ' . $directory);
        }

        try {
            $json = json_encode(
                $payload,
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
            ) . "\n";
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Unable to encode sync manifest: ' . $this->path, 0, $exception);
        }
        $this->assertUnchangedSinceLoad();
        $digest = hash('sha256', $json);
        if ($digest === $this->loadedSha256) {
            return;
        }
        if (file_put_contents($this->path, $json) === false) {
            throw new InvalidArgumentException('Unable to write sync manifest: ' . $this->path);
        }
        $this->loadedSha256 = $digest;
    }

    /**
     * Best-effort guard against a concurrent writer: the manifest is only rewritten while its bytes still equal what
     * this instance loaded (or last wrote), and while it is still absent when it was absent. This is a comparison, not
     * a lock: a writer that lands between this check and the write is still lost. Files a command already installed
     * before the check fails stay on disk without a manifest record.
     */
    private function assertUnchangedSinceLoad(): void
    {
        $raw = is_file($this->path) ? file_get_contents($this->path) : null;
        $current = is_string($raw) ? hash('sha256', $raw) : null;
        if ($current !== $this->loadedSha256) {
            throw new InvalidArgumentException(
                'Sync manifest changed since it was loaded, so it was not overwritten: ' . $this->path,
            );
        }
    }

    private static function normalizeJson(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            $normalized = [];
            foreach ($value as $item) {
                $normalized[] = self::normalizeJson($item);
            }

            return $normalized;
        }
        ksort($value, SORT_STRING);
        foreach ($value as $key => $item) {
            $value[$key] = self::normalizeJson($item);
        }

        return $value;
    }
}
