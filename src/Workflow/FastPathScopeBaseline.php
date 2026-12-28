<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\PathResolver;
use voku\AgentLoop\ProjectLayout;

/**
 * Reads what was already changed when a fast-path task started. The front door records it and checks the scope with it;
 * the review result and the review page only tell those files from the ones that the task changed.
 */
final readonly class FastPathScopeBaseline
{
    public function __construct(private string $rootPath)
    {
    }

    /**
     * The files outside the scope that were changed before the task started and have the same content since. None when
     * the task has no baseline, or when it worked in another worktree: that one began without these changes.
     *
     * @return list<string>
     * @throws RuntimeException when the plan, which says where the task worked, is unreadable
     */
    public function unchangedSinceStart(TaskContract $contract): array
    {
        $entries = $this->read($contract)['entries'] ?? [];
        // Asked of the plan itself, because a closed Run no longer claims its worktree.
        if ($entries === [] || (new ExecutionPlanStore($this->rootPath))->find($contract->taskId)?->boundWorkspace() !== null) {
            return [];
        }

        return array_keys(array_filter($entries, fn (string $fingerprint, string $path): bool => $this->fingerprint($path) === $fingerprint, ARRAY_FILTER_USE_BOTH));
    }

    /** False while finish reads another worktree, of an isolated Run or given with --workspace. */
    private function observesOwnerCheckout(): bool
    {
        return in_array(ObservedWorkspace::bound($this->rootPath), [null, realpath($this->rootPath)], true);
    }

    /**
     * What was changed in the owner checkout when the task began; null while finish reads another worktree. It says
     * nothing about the content there, so that worktree is judged against the Contract base alone.
     *
     * @return null|array{entries: array<string, string>, changelog_lines: array<string, int>, earlier_lines: array<string, int>}
     */
    public function read(TaskContract $contract): ?array
    {
        $path = $this->path($contract);
        if (!$this->observesOwnerCheckout() || !is_file($path)) {
            return null;
        }
        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            return null;
        }
        // Unreadable content is simply not a usable baseline, and the shape
        // check below already rejects anything that is not one, so a decoding
        // failure needs no separate answer.
        $data = json_decode($contents, true);
        if (
            !is_array($data)
            || ($data['schema_version'] ?? null) !== '1.0'
            || ($data['task_id'] ?? null) !== $contract->taskId
            || ($data['contract_revision'] ?? null) !== $contract->revision
            || ($data['base_commit'] ?? null) !== $contract->baseCommit
            || !is_array($data['entries'] ?? null)
        ) {
            return null;
        }

        $entries = [];
        foreach ($data['entries'] as $path => $fingerprint) {
            if (!is_string($path) || !is_string($fingerprint)) {
                return null;
            }
            $entries[$path] = $fingerprint;
        }
        // A baseline of an earlier release has no such lines; then every line counts, as it did there.
        $lines = ['changelog_lines' => [], 'earlier_lines' => []];
        foreach (array_keys($lines) as $kind) {
            foreach (is_array($data[$kind] ?? null) ? $data[$kind] : [] as $path => $count) {
                if (is_string($path) && is_int($count) && $count > 0) {
                    $lines[$kind][$path] = $count;
                }
            }
        }

        return ['entries' => $entries, ...$lines];
    }

    public function path(TaskContract $contract): string
    {
        return (new ProjectLayout($this->rootPath))->runFile($contract->taskId, 'fast-path-scope-baseline.json');
    }

    /** The content of a file as a comparable value; null when it cannot be compared, as for a link. */
    public function fingerprint(string $path): ?string
    {
        $absolute = PathResolver::join($this->rootPath, $path);
        if (is_link($absolute)) {
            return null;
        }
        if (is_file($absolute)) {
            $hash = hash_file('sha256', $absolute);

            return $hash === false ? null : 'file:' . $hash;
        }

        return file_exists($absolute) ? null : 'absent';
    }
}
