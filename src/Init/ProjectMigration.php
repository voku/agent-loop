<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use RuntimeException;
use Throwable;
use voku\AgentKanban\Migration\BoardMigration;
use voku\AgentKanban\Migration\BoardMigrationPlan;
use voku\AgentLearning\OutcomeHistoryMigration;
use voku\AgentLoop\ProjectLayout;

/**
 * Brings the saved files of a project to the format this version reads.
 *
 * Each owner knows its own old format: agent-kanban the board and its cards, agent-learning the outcome history, and
 * {@see SyncManifestMigration} the manifests of installed assets. This class only asks all of them, in one order.
 * Nothing else reads an old format, so what is not migrated is refused and never half read.
 *
 * Compiled Recall output and Map indexes are not migrated. They are derived, and the next run builds them again.
 *
 * @phpstan-import-type Step from ProjectMigrationPlan
 * @phpstan-import-type Conflict from ProjectMigrationPlan
 */
final readonly class ProjectMigration
{
    public const string COMMAND = 'agent-loop setup migrate';

    private ProjectLayout $layout;

    private SyncManifestMigration $manifests;

    public function __construct(string $rootPath)
    {
        $this->layout = new ProjectLayout($rootPath);
        $this->manifests = new SyncManifestMigration($rootPath);
    }

    /**
     * The automatic check of the commands that start or continue work: the plan when the project needs a migration, or
     * null. Files that cannot be read cannot be checked either, so they are a conflict and never "nothing to do".
     */
    public static function pending(string $rootPath): ?ProjectMigrationPlan
    {
        try {
            $plan = (new self($rootPath))->plan();
        } catch (Throwable $exception) {
            return new ProjectMigrationPlan([], [['owner' => 'agent-loop', 'reason' => 'The saved files could not be checked: ' . $exception->getMessage()]]);
        }

        return $plan->isNeeded() ? $plan : null;
    }

    public function plan(): ProjectMigrationPlan
    {
        $boardRoot = $this->layout->boardRoot();
        $learningRoot = $this->layout->learningRoot();
        $board = is_dir($boardRoot) ? (new BoardMigration())->plan($boardRoot) : new BoardMigrationPlan([], []);
        $manifests = $this->manifests->plan();

        return new ProjectMigrationPlan(
            [
                ...$this->steps('agent-kanban', $boardRoot, $board->toArray()['steps']),
                ...$this->steps('agent-learning', $learningRoot, is_dir($learningRoot) ? (new OutcomeHistoryMigration())->plan($learningRoot) : []),
                ...$manifests->steps,
            ],
            [
                ...array_map(static fn (string $reason): array => ['owner' => 'agent-kanban', 'reason' => $reason], $board->conflicts),
                ...$manifests->conflicts,
            ],
        );
    }

    /**
     * Carries out the current plan and returns it. While any owner reports a conflict, no owner changes anything. A run
     * that was interrupted is finished by the next one.
     */
    public function apply(): ProjectMigrationPlan
    {
        $plan = $this->plan();
        if ($plan->conflicts !== []) {
            throw new RuntimeException('Nothing was changed: ' . implode(' ', array_column($plan->conflicts, 'reason')));
        }

        $owners = array_column($plan->steps, 'owner');
        if (in_array('agent-kanban', $owners, true)) {
            (new BoardMigration())->apply($this->layout->boardRoot());
        }
        if (in_array('agent-learning', $owners, true)) {
            (new OutcomeHistoryMigration())->apply($this->layout->learningRoot());
        }
        $this->manifests->apply();

        return $plan;
    }

    /**
     * @param list<array{kind: string, path: string, to: string|null, reason: string}> $steps
     *
     * @return list<Step>
     */
    private function steps(string $owner, string $root, array $steps): array
    {
        $display = fn (string $path): string => $this->layout->display(str_starts_with($path, '/') ? $path : $root . '/' . $path);

        return array_map(static fn (array $step): array => [
            'owner' => $owner,
            'kind' => $step['kind'],
            'path' => $display($step['path']),
            'to' => $step['to'] === null ? null : $display($step['to']),
            'reason' => $step['reason'],
        ], $steps);
    }
}
