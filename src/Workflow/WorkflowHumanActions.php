<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Throwable;

/**
 * What a human can do to a task with an open governed Run without being asked: pause it on the board or give it up.
 *
 * Neither is a pending decision, so no decision card names them. `workflow status <task>` reports them as facts a
 * user interface binds its own control to: the lane that pauses the task with the card revision it was read from
 * (`board card move --to --actor --expected-revision`, with `--board` when a board is named), and the exact Run (`workflow retire --run`). Null means that
 * the action is not possible now. Both commands check again before they write.
 */
final readonly class WorkflowHumanActions
{
    public function __construct(private string $rootPath)
    {
    }

    /** @return array{pause: array{card_id: string, lane: string, card_revision: string, board: string|null}|null, abandon: array{run_id: string}|null} */
    public function project(string $taskId): array
    {
        $runId = TaskValidity::openRunId($this->rootPath, $taskId);
        // An open Run can be given up under any Contract revision, but the board pauses only an approved one
        // ({@see TaskValidity::askedWithOpenRun()}).
        $approved = (new TaskContractStore($this->rootPath))->find($taskId)?->status === TaskContract::APPROVED;

        return [
            'pause' => $runId === null || !$approved ? null : $this->pause($taskId),
            'abandon' => $runId === null ? null : ['run_id' => $runId],
        ];
    }

    /** @return array{card_id: string, lane: string, card_revision: string, board: string|null}|null */
    private function pause(string $taskId): ?array
    {
        $listed = null;
        try {
            $listed = BoardRunSync::listedCard($this->rootPath, $taskId);
        } catch (Throwable) {
            // The manifest reports a board it cannot read; nothing can be moved on it.
        }
        if ($listed === null) {
            return null;
        }
        $card = $listed['card'];
        $lane = KanbanLaneSynchronizer::pauseLane($listed['context']->config, $card);

        return $lane === null ? null : [
            'card_id' => $card->id->toString(),
            'lane' => $lane->toString(),
            'card_revision' => $card->revision->toString(),
            'board' => TaskValidity::boardKey($this->rootPath, $taskId),
        ];
    }
}
