<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use voku\AgentKanban\Domain\ArchiveDisposition;
use voku\AgentKanban\Domain\CardId;
use voku\AgentKanban\Repository\BoardContextResolver;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunRetirement;
use voku\AgentLoop\Run\RunRetirementStore;

/**
 * The board wins (#1406): a named human who archives a task's card ends its open governed Run.
 *
 * The card records the disposition and the archiver (agent-kanban `card archive --disposition=... --by=<name>`);
 * agent-kanban stores both and judges neither. This class is where Loop decides what they mean, and only for an
 * open Run of an approved Contract:
 *
 * - archived as `completed` by a named human: the Run is retired as `board_completed`. It ends as done on the
 *   board's word; Loop records that it verified nothing (no validation, review or Learning was required).
 * - archived as `dropped` by a named human: the Run is retired as `abandoned`.
 *
 * The retirement names the archiver as the human who decided, and its reason names the card. An archive without
 * a name, or without a disposition, is not settled here: TaskValidity routes it to a human decision. A task
 * without an open Run is never settled; its Contract keeps today's task-validity routing.
 */
final readonly class BoardArchiveSettlement
{
    public function __construct(private string $rootPath)
    {
    }

    /**
     * The disposition and archiver of the task's archived card, or null when the task id is no card id of a
     * configured board, or the card is on its board or was never archived. Either field is null when the archive
     * does not record it; a reserved `standing:` archiver is no human and reads as null. A card agent-kanban cannot
     * read throws.
     *
     * @return array{card_id: string, disposition: ArchiveDisposition|null, archived_by: string|null}|null
     */
    public static function archive(string $rootPath, string $taskId): ?array
    {
        $cardId = CardId::tryFromString($taskId);
        $boardRoot = (new ProjectLayout($rootPath))->boardRoot();
        $resolver = new BoardContextResolver();
        if ($cardId === null || $resolver->resolveOptional($boardRoot) === null) {
            return null;
        }
        foreach ($resolver->resolveAll($boardRoot) as $context) {
            if ($context->config->projectPrefix !== $cardId->prefix) {
                continue;
            }
            if ($context->repository->exists($cardId) || $context->repository->findArchived($cardId) === null) {
                return null;
            }
            $archivedBy = $context->repository->archivedBy($cardId);

            return [
                'card_id' => $cardId->toString(),
                'disposition' => $context->repository->archivedDisposition($cardId),
                'archived_by' => $archivedBy === null || str_starts_with($archivedBy, 'standing:') ? null : $archivedBy,
            ];
        }

        return null;
    }

    /**
     * The archive of {@see self::archive()} when it names both a disposition and a human, else null.
     *
     * @return array{card_id: string, disposition: ArchiveDisposition, archived_by: string}|null
     */
    public static function namedArchive(string $rootPath, string $taskId): ?array
    {
        $archive = self::archive($rootPath, $taskId);
        if ($archive === null || $archive['disposition'] === null || $archive['archived_by'] === null) {
            return null;
        }

        return ['card_id' => $archive['card_id'], 'disposition' => $archive['disposition'], 'archived_by' => $archive['archived_by']];
    }

    /** The retirement status a named archive with this disposition gives the Run. */
    public static function retirementStatus(ArchiveDisposition $disposition): string
    {
        return $disposition === ArchiveDisposition::COMPLETED ? RunRetirementStore::BOARD_COMPLETED : 'abandoned';
    }

    /**
     * Retire the task's open Run when a named human archived its card, and return that retirement; null when there
     * is nothing to settle. Enter, finish, workflow status and pipeline call it before they read the task, so the
     * human's decision takes effect at the next Loop command. A board that cannot be read settles nothing here: the
     * manifest reports it as unreadable.
     */
    public function settle(string $taskId): ?RunRetirement
    {
        $contract = (new TaskContractStore($this->rootPath))->find($taskId);
        $run = (new GovernedRunStore($this->rootPath))->find($taskId);
        // TaskValidity owns the question (an open Run of an approved Contract) and fails closed on a board it cannot
        // read: an unreadable board settles nothing, and the manifest reports it.
        if ($contract === null || $run === null || TaskValidity::candidateGiveUpCode($this->rootPath, $contract) !== TaskValidity::CARD_ARCHIVED_BY_HUMAN) {
            return null;
        }
        $archive = self::namedArchive($this->rootPath, $taskId)
            ?? throw new RuntimeException('The board card of ' . $taskId . ' changed while agent-loop settled its archive; nothing was retired.');

        return (new WorkflowHumanDecisionService($this->rootPath))->retireRun(
            $taskId,
            self::retirementStatus($archive['disposition']),
            self::reason($archive['card_id'], $archive['disposition'], $archive['archived_by']),
            $archive['archived_by'],
            $run->runId,
        );
    }

    public static function reason(string $cardId, ArchiveDisposition $disposition, string $archivedBy): string
    {
        return $disposition === ArchiveDisposition::COMPLETED
            ? sprintf(
                'Board card %s was archived as completed by %s. agent-loop ended this Run on the board\'s word and verified nothing: '
                . 'no validation, review or Learning decision was required.',
                $cardId,
                $archivedBy,
            )
            : sprintf('Board card %s was archived as dropped by %s: the board no longer wants this work.', $cardId, $archivedBy);
    }
}
