<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

/** Computes conservative managed-asset install/uninstall plans. */
final readonly class ManagedAssetPlanner
{
    /**
     * @param string|null $projectRoot when set, roots outside it are only added to, never changed or emptied
     * @param (\Closure(ManagedAssetTarget, string): ?string)|null $desiredDigest representation digest this project
     *        would project for an entry; outside the project an existing entry is kept only when it already equals it
     * @param (\Closure(ManagedAssetTarget, string): ?string)|null $desiredSourcePath source path this project resolves
     *        for an entry; inside the project an unchanged entry is left out only while its manifest records that source
     */
    public function __construct(
        private ?string $projectRoot = null,
        private ?\Closure $desiredDigest = null,
        private ?\Closure $desiredSourcePath = null,
    ) {
    }

    /** @param list<ManagedAssetDriftProjection> $projections */
    public function planInstall(string $agent, bool $withHooks, array $projections): ManagedAssetChangePlan
    {
        $operations = [];
        $blocked = [];

        foreach ($this->relevant($projections, $agent, $withHooks) as $projection) {
            $target = $projection->target;
            $refusal = $this->skillRefusal($target) ?? $this->oldClaudeHooksRefusal($projection);
            if ($refusal !== null) {
                $blocked[] = $refusal;
                continue;
            }
            $expectation = $target->expectation;
            if (!$expectation->isKnown()) {
                $blocked[] = new ManagedAssetOperation(
                    ManagedAssetOperationKind::BLOCKED,
                    $target->host,
                    $target->kind,
                    $target->label,
                    $target->targetRoot,
                    $expectation->failure ?? 'The source definition for this target could not be read.',
                );
                continue;
            }
            if ($projection->manifestState === ManagedAssetDriftProjection::MANIFEST_UNREADABLE) {
                // Without the manifest nothing says which files were changed locally, so none of them is replaced.
                $blocked[] = new ManagedAssetOperation(
                    ManagedAssetOperationKind::BLOCKED,
                    $target->host,
                    $target->kind,
                    $target->label,
                    $target->targetRoot,
                    $projection->failure ?? 'The manifest could not be read, so ownership is unproven.',
                );
                continue;
            }

            $desired = array_fill_keys($expectation->entries ?? [], true);
            $ownership = $this->ownership($target);
            foreach ($projection->stale as $entry) {
                // Outside the project a record this project does not want may be another project's (#1440): it is
                // left untouched, as recordProjections() leaves it, instead of blocking the whole install.
                if (isset($desired[$entry]) || $ownership !== null) {
                    continue;
                }
                $blocked[] = new ManagedAssetOperation(
                    ManagedAssetOperationKind::BLOCKED,
                    $target->host,
                    $target->kind,
                    $entry,
                    rtrim($target->targetRoot, '/') . '/' . $entry,
                    'This managed entry is no longer part of the desired projection. Safe install keeps its ownership evidence intact; review or remove it explicitly. `agent-loop setup install-assets --agent=' . $target->host . '` removes it; add `--dry-run` to see what it does.',
                );
            }

            foreach ($expectation->entries ?? [] as $entry) {
                // Outside the project an entry that already holds exactly this project's projection is a no-op, even
                // when it differs from the digest another install recorded for it (#1440).
                if ($ownership !== null && $this->equalsDesired($target, $entry)) {
                    continue;
                }
                // Inside the project an entry whose manifest record is current and whose content already equals this
                // project's projection would not change: it is no operation, so a plan lists only real changes
                // (voku/agent-ui#274). A stale record, or one naming another source than this project resolves now,
                // is still updated, so the manifest catches up with its source.
                if ($ownership === null
                    && in_array($entry, $projection->current, true)
                    && $this->equalsDesired($target, $entry)
                    && $this->recordsDesiredSource($target, $entry)
                ) {
                    continue;
                }
                $operation = $this->installOperationFor($projection, $entry);
                if ($ownership !== null && $operation->operation === ManagedAssetOperationKind::UPDATE) {
                    // "current" is judged against the recorded source, which may be another project's; an entry equal
                    // to this project's own projection was already skipped above.
                    $operation = new ManagedAssetOperation(
                        ManagedAssetOperationKind::BLOCKED,
                        $target->host,
                        $target->kind,
                        $entry,
                        $operation->targetPath,
                        'Not replaced: ' . $ownership->reason() . '.',
                    );
                }
                if ($operation->operation === ManagedAssetOperationKind::BLOCKED) {
                    $blocked[] = $operation;
                    continue;
                }
                $operations[] = $operation;
            }
        }

        return new ManagedAssetChangePlan(
            ManagedAssetChangePlan::INTENT_INSTALL,
            $agent,
            $withHooks,
            RepositorySetupStateToken::fromDriftProjections($projections),
            $operations,
            $blocked,
        );
    }

    /** @param list<ManagedAssetDriftProjection> $projections */
    public function planUninstall(string $agent, bool $withHooks, array $projections): ManagedAssetChangePlan
    {
        $operations = [];
        $blocked = [];

        foreach ($this->relevant($projections, $agent, $withHooks) as $projection) {
            $target = $projection->target;
            $refusal = $this->skillRefusal($target) ?? $this->oldClaudeHooksRefusal($projection);
            if ($refusal !== null) {
                $blocked[] = $refusal;
                continue;
            }
            if ($projection->manifestState !== ManagedAssetDriftProjection::MANIFEST_PRESENT) {
                $blocked[] = new ManagedAssetOperation(
                    ManagedAssetOperationKind::BLOCKED,
                    $target->host,
                    $target->kind,
                    $target->label,
                    $target->targetRoot,
                    $projection->manifestState === ManagedAssetDriftProjection::MANIFEST_MISSING
                        ? 'No manifest proves agent-loop owns anything here, so nothing is removable.'
                        : ($projection->failure ?? 'The manifest could not be read, so ownership is unproven.'),
                );
                continue;
            }

            $ownership = $this->ownership($target);
            if ($ownership !== null) {
                $blocked = [
                    ...$blocked,
                    ...$this->blockedRemovals(
                        $target,
                        array_values(array_unique(array_merge(...array_values($projection->buckets())))),
                        'Not removed: ' . $ownership->reason() . '.',
                    ),
                ];

                continue;
            }

            if ($this->claudeHookRegistrationBlocksUninstall($projection)) {
                $blocked[] = new ManagedAssetOperation(
                    ManagedAssetOperationKind::BLOCKED,
                    $target->host,
                    $target->kind,
                    ClaudeHookRegistrationProjector::RECEIPT_ENTRY,
                    rtrim($target->targetRoot, '/') . '/' . ClaudeHookRegistrationProjector::RECEIPT_ENTRY,
                    'Claude agent-loop hook registrations are missing or changed; sync or review them before uninstall.',
                );

                continue;
            }

            foreach ($projection->current as $entry) {
                $operations[] = new ManagedAssetOperation(
                    ManagedAssetOperationKind::REMOVE,
                    $target->host,
                    $target->kind,
                    $entry,
                    rtrim($target->targetRoot, '/') . '/' . $entry,
                );
            }

            $blocked = [
                ...$blocked,
                ...$this->blockedRemovals($target, $projection->locallyModified, 'This managed entry was modified locally; removing it would discard that change.'),
                ...$this->blockedRemovals($target, $projection->incompatible, 'This entry requires a host capability that is unsupported here, so its ownership cannot be verified.'),
                ...$this->blockedRemovals($target, $projection->unverifiable, 'The manifest carries no usable evidence for this entry, so ownership is unproven.'),
                ...$this->blockedRemovals($target, $projection->projectOwned, 'This path is project-owned; repository setup never removes it.'),
                ...$this->blockedRemovals($target, $projection->stale, 'This managed entry no longer matches a current source, so it is reported rather than silently deleted.'),
            ];
        }

        return new ManagedAssetChangePlan(
            ManagedAssetChangePlan::INTENT_UNINSTALL,
            $agent,
            $withHooks,
            RepositorySetupStateToken::fromDriftProjections($projections),
            $operations,
            $blocked,
        );
    }

    private function skillRefusal(ManagedAssetTarget $target): ?ManagedAssetOperation
    {
        if ($target->kind !== ManagedAssetKind::SKILLS || $this->projectRoot === null) {
            return null;
        }
        $reason = ManagedTargetOwnership::skillWriteRefusal($this->projectRoot, $target->targetRoot);

        return $reason === null ? null : new ManagedAssetOperation(
            ManagedAssetOperationKind::BLOCKED,
            $target->host,
            $target->kind,
            $target->label,
            $target->targetRoot,
            $reason,
        );
    }

    private function oldClaudeHooksRefusal(ManagedAssetDriftProjection $projection): ?ManagedAssetOperation
    {
        $target = $projection->target;
        if ($target->host !== 'claude' || $target->kind !== ManagedAssetKind::HOOKS
            || $projection->manifestState !== ManagedAssetDriftProjection::MANIFEST_PRESENT) {
            return null;
        }
        $reason = ClaudeHookRegistrationProjector::oldInstallRefusal(
            InitSyncManifest::load($target->targetRoot, $target->kind->value, $target->host)->managedEntries(),
        );

        return $reason === null ? null : new ManagedAssetOperation(
            ManagedAssetOperationKind::BLOCKED,
            $target->host,
            $target->kind,
            $target->label,
            $target->targetRoot,
            $reason,
        );
    }

    private function equalsDesired(ManagedAssetTarget $target, string $entry): bool
    {
        $desired = $this->desiredDigest === null ? null : ($this->desiredDigest)($target, $entry);
        $current = InitSyncManifest::representationDigest($target->targetRoot, $entry);

        return $desired !== null && $current !== null && hash_equals($desired, $current);
    }

    /**
     * Whether the manifest records, for this entry, the source this project resolves now. Drift is judged against the
     * recorded source, so an entry whose source moved to an identical copy elsewhere still reads as current; without
     * an update its record would keep the old source. Without a provider the recorded source is trusted.
     */
    private function recordsDesiredSource(ManagedAssetTarget $target, string $entry): bool
    {
        if ($this->desiredSourcePath === null) {
            return true;
        }
        $desired = ($this->desiredSourcePath)($target, $entry);
        $metadata = InitSyncManifest::load($target->targetRoot, $target->kind->value, $target->host)->entry($entry);
        if ($desired === null || $metadata === null || $metadata['semantic_owner'] === null) {
            return false;
        }
        $recorded = ManagedAssetSource::resolvePersistedPath(
            $metadata['semantic_owner'],
            $metadata['source_reference'],
            $metadata['source_path'],
        );

        return $recorded !== null && self::samePath($recorded, $desired);
    }

    private static function samePath(string $left, string $right): bool
    {
        $leftReal = realpath($left);
        $rightReal = realpath($right);

        return $leftReal !== false && $rightReal !== false
            ? $leftReal === $rightReal
            : rtrim($left, '/') === rtrim($right, '/');
    }

    /** The ownership of a target root outside the project, or null when the root is project-local (or unchecked). */
    private function ownership(ManagedAssetTarget $target): ?ManagedTargetOwnership
    {
        if ($this->projectRoot === null) {
            return null;
        }
        $ownership = ManagedTargetOwnership::of($this->projectRoot, $target->targetRoot);

        return $ownership->projectLocal ? null : $ownership;
    }

    private function claudeHookRegistrationBlocksUninstall(ManagedAssetDriftProjection $projection): bool
    {
        if ($projection->target->host !== 'claude' || $projection->target->kind !== ManagedAssetKind::HOOKS) {
            return false;
        }

        return !in_array(ClaudeHookRegistrationProjector::RECEIPT_ENTRY, $projection->current, true);
    }

    private function installOperationFor(ManagedAssetDriftProjection $projection, string $entry): ManagedAssetOperation
    {
        $target = $projection->target;
        $targetPath = rtrim($target->targetRoot, '/') . '/' . $entry;
        $buckets = $projection->buckets();
        foreach ([
            'project_owned' => 'This path is project-owned; repository setup will not overwrite it.',
            'locally_modified' => 'This managed entry was modified locally; overwriting it would discard that change.',
            'incompatible' => 'This managed entry requires a host capability that is unsupported here.',
            'unverifiable' => 'The manifest carries no usable evidence for this entry; overwriting it would be unsafe.',
        ] as $bucket => $reason) {
            if (in_array($entry, $buckets[$bucket], true)) {
                return new ManagedAssetOperation(
                    ManagedAssetOperationKind::BLOCKED,
                    $target->host,
                    $target->kind,
                    $entry,
                    $targetPath,
                    $reason,
                );
            }
        }

        if (in_array($entry, $projection->current, true) || in_array($entry, $projection->stale, true)) {
            return new ManagedAssetOperation(
                ManagedAssetOperationKind::UPDATE,
                $target->host,
                $target->kind,
                $entry,
                $targetPath,
            );
        }

        return new ManagedAssetOperation(ManagedAssetOperationKind::ADD, $target->host, $target->kind, $entry, $targetPath);
    }

    /**
     * @param list<string> $entries
     * @return list<ManagedAssetOperation>
     */
    private function blockedRemovals(ManagedAssetTarget $target, array $entries, string $reason): array
    {
        return array_map(
            static fn (string $entry): ManagedAssetOperation => new ManagedAssetOperation(
                ManagedAssetOperationKind::BLOCKED,
                $target->host,
                $target->kind,
                $entry,
                rtrim($target->targetRoot, '/') . '/' . $entry,
                $reason,
            ),
            $entries,
        );
    }

    /**
     * @param list<ManagedAssetDriftProjection> $projections
     * @return list<ManagedAssetDriftProjection>
     */
    private function relevant(array $projections, string $agent, bool $withHooks): array
    {
        return array_values(array_filter(
            $projections,
            static fn (ManagedAssetDriftProjection $projection): bool => $projection->target->host === $agent
                && ($withHooks || !$projection->target->kind->isOptionalExecutable()),
        ));
    }
}
