<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use voku\AgentLoop\Execution\CandidateWorkspaceIdentity;

/**
 * Which other governed tasks a refactor touched (#1483, V2-04 decision: record, do not block).
 *
 * The refactor gate reads only `--task`, so a plan applied under a local label or another task id can change files
 * that a governed task's Contract scopes. Loop is not a filesystem security boundary: such an apply is not refused.
 * This records the overlap as evidence beside the receipt so that review and close can see it.
 *
 * A task counts while its governed work is still open ({@see TaskContractStore::runStillOpenFor()}), whatever its
 * Contract status; a Contract that cannot be read is recorded as `unreadable`, never skipped.
 */
final readonly class GovernedOverlap
{
    public const string FILE = 'governed-overlap.json';

    public function __construct(private string $projectRoot)
    {
    }

    /**
     * @param list<string> $paths repository-relative paths the refactor changed or would change
     * @return list<array{task_id: string, contract_status: string, contract_revision: int|null, paths: list<string>}>
     */
    public function find(string $label, array $paths): array
    {
        $paths = CandidateWorkspaceIdentity::normalizeScope($paths);
        if ($paths === []) {
            return [];
        }
        $store = new TaskContractStore($this->projectRoot);
        $overlaps = [];
        foreach ($store->taskIds() as $taskId) {
            if ($taskId === $label) {
                continue;
            }
            try {
                $contract = $store->find($taskId);
                if (!$contract instanceof TaskContract || !$store->runStillOpenFor($contract)) {
                    continue;
                }
            } catch (RuntimeException) {
                $overlaps[] = ['task_id' => $taskId, 'contract_status' => 'unreadable', 'contract_revision' => null, 'paths' => []];
                continue;
            }
            $scope = CandidateWorkspaceIdentity::normalizeScope($contract->scope);
            $covered = $scope === []
                ? $paths
                : array_values(array_filter($paths, static fn (string $path): bool => self::covers($scope, $path)));
            if ($covered !== []) {
                $overlaps[] = ['task_id' => $taskId, 'contract_status' => $contract->status, 'contract_revision' => $contract->revision, 'paths' => $covered];
            }
        }

        return $overlaps;
    }

    /**
     * Records the overlap of one apply in its bundle and returns it. Paths come from the agent-edit receipt: the
     * observed `changed_files` of an apply, or the `planned_changes` of a dry run. Nothing is written when nothing
     * overlaps or the bundle holds no receipt.
     *
     * @return list<array{task_id: string, contract_status: string, contract_revision: int|null, paths: list<string>}>
     */
    public function record(string $label, string $bundle): array
    {
        $paths = self::receiptPaths($bundle . '/execution.json');
        $overlaps = $paths === null ? [] : $this->find($label, $paths);
        if ($overlaps === []) {
            return [];
        }
        $payload = json_encode([
            'schema_version' => '1.0',
            'owner' => 'agent-loop',
            'label' => $label,
            'enforced' => false,
            'overlaps' => $overlaps,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (@file_put_contents($bundle . '/' . self::FILE, $payload . "\n") === false) {
            throw new RuntimeException('Unable to record the governed overlap in ' . $bundle . '/' . self::FILE);
        }

        return $overlaps;
    }

    /**
     * The overlap an earlier apply recorded in a bundle, or null when it recorded none.
     *
     * @return list<array<string, mixed>>|null
     */
    public static function recorded(string $bundle): ?array
    {
        $path = $bundle . '/' . self::FILE;
        if (!is_file($path)) {
            return null;
        }
        $overlapRecord = json_decode((string) file_get_contents($path), true);
        $overlaps = is_array($overlapRecord) ? ($overlapRecord['overlaps'] ?? null) : null;
        if (!is_array($overlaps) || !array_is_list($overlaps)) {
            throw new RuntimeException('Recorded governed overlap is unreadable: ' . $path);
        }

        /** @var list<array<string, mixed>> $overlaps */
        return $overlaps;
    }

    /** @param list<array<string, mixed>> $overlaps */
    public static function describe(array $overlaps): string
    {
        $parts = [];
        foreach ($overlaps as $overlap) {
            $paths = is_array($overlap['paths'] ?? null) ? $overlap['paths'] : [];
            $parts[] = sprintf(
                '%s (contract %s): %s',
                is_string($overlap['task_id'] ?? null) ? $overlap['task_id'] : '?',
                is_string($overlap['contract_status'] ?? null) ? $overlap['contract_status'] : '?',
                $paths === [] ? 'scope unknown' : implode(', ', array_filter($paths, 'is_string')),
            );
        }

        return implode('; ', $parts);
    }

    /**
     * The documented agent-edit receipt fields (`docs/receipts.md`, schema 1.0) that name the touched files.
     *
     * @return list<string>|null
     */
    private static function receiptPaths(string $receipt): ?array
    {
        if (!is_file($receipt)) {
            return null;
        }
        $receiptFields = json_decode((string) file_get_contents($receipt), true);
        if (!is_array($receiptFields)) {
            return null;
        }
        $paths = [];
        foreach (is_array($receiptFields['changed_files'] ?? null) ? $receiptFields['changed_files'] : [] as $path) {
            if (is_string($path)) {
                $paths[] = $path;
            }
        }
        foreach (is_array($receiptFields['planned_changes'] ?? null) ? $receiptFields['planned_changes'] : [] as $change) {
            foreach (['path', 'final_path'] as $key) {
                if (is_array($change) && is_string($change[$key] ?? null)) {
                    $paths[] = $change[$key];
                }
            }
        }

        return array_values(array_unique($paths));
    }

    /** @param list<string> $scope */
    private static function covers(array $scope, string $path): bool
    {
        foreach ($scope as $entry) {
            if ($path === $entry || str_starts_with($path, rtrim($entry, '/') . '/')) {
                return true;
            }
        }

        return false;
    }
}
