<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

/**
 * What a lifecycle synchronisation did to a linked Kanban card.
 *
 * `mutated` is true when any change was persisted, also when a later step failed (#1406): the
 * lane and revision are then the ones the board holds. `archived` is true when the card was
 * archived as completed work. `repairAction` names the command that finishes a synchronisation
 * that could not complete; null when nothing is left to do.
 */
final readonly class KanbanLaneSyncResult
{
    public function __construct(
        public string $taskId,
        public string $previousLane,
        public string $currentLane,
        public bool $mutated,
        public ?string $warning = null,
        public ?string $newRevision = null,
        public bool $archived = false,
        public ?string $repairAction = null,
    ) {
    }
}
