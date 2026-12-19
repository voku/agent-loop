<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

/** Read-only classification of persisted host projections against current source, target and capability truth. */
final readonly class ManagedAssetDriftInspector
{
    /**
     * @param list<string>|null $desiredEntries
     * @param (callable(string): ?string)|null $desiredDigest representation digest this project would project for an
     *        entry now, the one the install plan compares an installed entry with; null (also per entry) leaves the
     *        entry to the recorded digests alone
     * @return array{
     *     current:list<string>,
     *     locally_modified:list<string>,
     *     stale:list<string>,
     *     incompatible:list<string>,
     *     project_owned:list<string>,
     *     unverifiable:list<string>
     * }
     */
    public static function inspect(
        InitSyncManifest $manifest,
        string $targetRoot,
        string $agent,
        ?array $desiredEntries,
        ?callable $desiredDigest = null,
    ): array {
        $states = [
            'current' => [],
            'locally_modified' => [],
            'stale' => [],
            'incompatible' => [],
            'project_owned' => [],
            'unverifiable' => [],
        ];
        $capabilitiesCompatible = self::capabilitiesCompatible($manifest, $agent);
        $desired = $desiredEntries === null ? null : array_fill_keys($desiredEntries, true);

        foreach ($manifest->managedEntries() as $entry) {
            $metadata = $manifest->entry($entry);
            if (!$manifest->hasDriftEvidence()
                || $metadata === null
                || $metadata['semantic_owner'] === null
                || $metadata['source_sha256'] === null
                || $metadata['representation_sha256'] === null
            ) {
                $states['unverifiable'][] = $entry;

                continue;
            }

            $sourcePath = ManagedAssetSource::resolvePersistedPath(
                $metadata['semantic_owner'],
                $metadata['source_reference'],
                $metadata['source_path'],
            );
            if ($sourcePath === null) {
                $states['unverifiable'][] = $entry;

                continue;
            }
            if ($desired !== null && !isset($desired[$entry])) {
                $states['stale'][] = $entry;

                continue;
            }
            if ($metadata['adopted']) {
                $states['project_owned'][] = $entry;

                continue;
            }
            if (!$capabilitiesCompatible) {
                $states['incompatible'][] = $entry;

                continue;
            }

            $representationDigest = InitSyncManifest::representationDigest($targetRoot, $entry);
            if ($representationDigest === null || !hash_equals($metadata['representation_sha256'], $representationDigest)) {
                $states['locally_modified'][] = $entry;

                continue;
            }

            $sourceDigest = InitSyncManifest::digestPath($sourcePath);
            if ($sourceDigest === null || !hash_equals($metadata['source_sha256'], $sourceDigest)) {
                $states['stale'][] = $entry;

                continue;
            }

            // The file is as the last install wrote it and its source is unchanged, but this agent-loop would project
            // it differently now, for example after an upgrade that changed only how a host's file is rendered
            // (#1868). Install replaces it like any other stale entry.
            $projected = $desiredDigest === null ? null : $desiredDigest($entry);
            if ($projected !== null && !hash_equals($projected, $representationDigest)) {
                $states['stale'][] = $entry;

                continue;
            }

            $states['current'][] = $entry;
        }

        if ($desiredEntries !== null) {
            foreach ($desiredEntries as $entry) {
                if ($manifest->isManaged($entry)) {
                    continue;
                }

                if (InitSyncManifest::representationDigest($targetRoot, $entry) !== null) {
                    $states['project_owned'][] = $entry;
                }
            }
        }

        foreach (array_keys($states) as $state) {
            $states[$state] = array_values(array_unique($states[$state]));
            sort($states[$state], SORT_STRING);
        }

        return $states;
    }

    private static function capabilitiesCompatible(InitSyncManifest $manifest, string $agent): bool
    {
        foreach ($manifest->requiredCapabilities() as $capabilityId) {
            $capability = HostCapability::tryFrom($capabilityId);
            if ($capability === null || HostCapabilityMatrix::status($agent, $capability) === HostCapabilityStatus::Unsupported) {
                return false;
            }
        }

        return true;
    }
}
