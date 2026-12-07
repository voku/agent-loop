<?php

declare(strict_types=1);

namespace voku\AgentLoop\Dogfood;

use RuntimeException;

/**
 * Decides what a pull request recorded, from the paths it touched.
 *
 * This is the part of the self-shape gate that has actually been wrong. As
 * Bash it watched `findings/validated/` alone, but `learn finding-transition`
 * moves a consolidated finding out of that directory - the normal end of its
 * lifecycle - so a change whose entire subject was recording learning looked
 * as though it had recorded none, and the gate then chose a status it could
 * not satisfy.
 *
 * Findings are therefore matched by identity across every state directory. A
 * shell script could have done that too; what it could not do is be tested,
 * which is why the defect shipped.
 */
final readonly class SelfShapeEvidence
{
    private const string FINDINGS_PREFIX = '.agent-loop/learning/findings/';

    private const string MEMORY_FILE = 'MEMORY.md';

    /**
     * @param list<string> $changedPaths every path added or renamed between base and head
     * @param bool $memoryChanged whether MEMORY.md differs between base and head
     * @param array<string, string> $findingTasks the governed task that recorded each added Finding, by Finding ID
     */
    public function __construct(
        private array $changedPaths,
        private bool $memoryChanged,
        private array $findingTasks = [],
    ) {
    }

    /**
     * Reads the recording task of every Finding the change adds from the Finding files at head.
     *
     * A Finding that cannot be read or names no task fails closed: the gate
     * would otherwise have to guess whose Learning decision covers it.
     *
     * @param list<string> $changedPaths
     */
    public static function fromRepository(string $root, array $changedPaths, bool $memoryChanged): self
    {
        $probe = new self($changedPaths, $memoryChanged);
        $tasks = [];
        foreach ($probe->recordedFindingIds() as $findingId) {
            $tasks[$findingId] = self::recordingTask($root, $probe->pathsOf($findingId), $findingId);
        }

        return new self($changedPaths, $memoryChanged, $tasks);
    }

    /**
     * Finding IDs this change recorded, in stable order and without repeats.
     *
     * A rename shows the same finding under two paths; the ID is what the
     * Learning decision cites, so the ID is what gets de-duplicated.
     *
     * @return list<string>
     */
    public function recordedFindingIds(): array
    {
        $ids = [];
        foreach ($this->changedPaths as $path) {
            $normalized = str_replace('\\', '/', $path);
            if (!str_starts_with($normalized, self::FINDINGS_PREFIX) || !str_ends_with($normalized, '.json')) {
                continue;
            }
            $id = basename($normalized, '.json');
            if (str_starts_with($id, 'finding.')) {
                $ids[$id] = true;
            }
        }

        return array_keys($ids);
    }

    /**
     * The Learning decision this change's own evidence supports.
     *
     * A Finding this change adds was recorded by its own governed task, whose
     * `finish` already recorded the Learning decision that cites it. The
     * self-shape Run is a different lineage, and `workflow learn` refuses to
     * cite a Finding from another lineage, so self-shape cites none and records
     * `no_durable_learning`, naming those Findings in its reason (#1576).
     *
     * Such a Finding is still evidence for a `MEMORY.md` change. A `MEMORY.md`
     * change with no finding behind it is not a status to be selected around:
     * the repository's promotion rule says a durable rule needs evidence, so it
     * fails here instead.
     */
    public function learningStatus(bool $verifiedExistingGuidanceMaintenance = false): string
    {
        if ($this->memoryChanged
            && !$verifiedExistingGuidanceMaintenance
            && $this->recordedFindingIds() === []) {
            throw new RuntimeException(
                self::MEMORY_FILE . ' changed but no project finding was recorded; a durable rule needs evidence.',
            );
        }

        return 'no_durable_learning';
    }

    public function learningReason(): string
    {
        $findingIds = $this->recordedFindingIds();
        if ($findingIds === []) {
            return 'The self-shape gate observed no new reusable guidance beyond the durable changes already represented by this pull request.';
        }

        $cited = [];
        foreach ($findingIds as $findingId) {
            $task = $this->findingTasks[$findingId] ?? null;
            if ($task === null) {
                throw new RuntimeException('The recording task of ' . $findingId . ' is unknown; read the Findings with fromRepository().');
            }
            $cited[] = $findingId . ' (task ' . $task . ')';
        }

        return 'This pull request adds Findings recorded by other governed tasks: ' . implode(', ', $cited)
            . '. Each task recorded its own Learning decision for them, so the self-shape Run cites none.';
    }

    /** @return list<string> */
    private function pathsOf(string $findingId): array
    {
        $paths = [];
        foreach ($this->changedPaths as $path) {
            $normalized = str_replace('\\', '/', $path);
            if (str_starts_with($normalized, self::FINDINGS_PREFIX) && basename($normalized, '.json') === $findingId) {
                $paths[] = $normalized;
            }
        }

        return $paths;
    }

    /** @param list<string> $paths */
    private static function recordingTask(string $root, array $paths, string $findingId): string
    {
        foreach ($paths as $path) {
            $file = $root . '/' . $path;
            if (!is_file($file)) {
                continue;
            }
            $raw = file_get_contents($file);
            $data = is_string($raw) ? json_decode($raw, true) : null;
            $task = is_array($data) ? ($data['task_id'] ?? null) : null;
            if (!is_string($task) || trim($task) === '') {
                throw new RuntimeException('Finding ' . $findingId . ' at ' . $path . ' is unreadable or names no task_id.');
            }

            return $task;
        }

        throw new RuntimeException('Finding ' . $findingId . ' is added by this change but no file of it exists at head.');
    }
}
