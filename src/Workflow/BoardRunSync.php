<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use voku\AgentKanban\Domain\Card;
use voku\AgentKanban\Domain\CardId;
use voku\AgentKanban\Domain\CardMove;
use voku\AgentKanban\Domain\Lane;
use voku\AgentKanban\Repository\BoardContext;
use voku\AgentKanban\Repository\BoardContextResolver;
use voku\AgentLoop\Run\RunManifestProjector;

/**
 * Keeps the board and an open governed Run in step at every Loop command (#1406), with the board winning.
 *
 * Enter and finish call {@see self::beforeCommand()} before they read the task:
 *
 * - a card a named human archived ends the Run ({@see BoardArchiveSettlement}; the pipeline's writing subcommands
 *   settle it too);
 * - a card a named human moved out of work (not out of BLOCKED) back to a lane where work waits (READY, BACKLOG), or
 *   to BLOCKED, pauses the task: Loop moves nothing and TaskValidity routes it to a human decision ({@see TaskValidity::CARD_PAUSED});
 * - any other card that waits in such a lane while the Run is open is moved to the active lane, as `enter` does
 *   when it prepares a Run ({@see KanbanLaneSynchronizer::synchronizeWorkStart()}). workflow status and pipeline
 *   status stay read-only and report the drift with `enter` as its repair.
 *
 * The mover and the lane it left are agent-kanban's `Moved by` and `Moved from`; agent-loop's own moves name
 * {@see KanbanLaneSynchronizer::ACTOR}. A move that names nobody records neither, and Loop then moves the card.
 */
final readonly class BoardRunSync
{
    /** Lanes where approved work waits to start; a card that left work for one of them by a named move is paused. */
    public const array WAITING_LANES = ['BACKLOG', 'READY', 'TODO', 'PLANNED'];

    /** The projected drift of a card that waits while its Run is open ({@see RunManifestProjector}). */
    public const array DRIFT_CODES = ['board.backlog_with_governed_run', 'board.ready_with_governed_run'];

    public function __construct(private string $rootPath)
    {
    }

    public function beforeCommand(string $taskId): void
    {
        $contract = (new TaskContractStore($this->rootPath))->find($taskId);
        if ($contract !== null) {
            (new BoardCardLinkStore($this->rootPath))->recordCard($contract->taskId);
        }
        (new BoardArchiveSettlement($this->rootPath))->settle($taskId);
        if (
            $contract === null
            || $contract->status !== TaskContract::APPROVED
            || TaskValidity::openRunId($this->rootPath, $taskId) === null
            // Fails closed: a board it cannot read, an unlisted or paused card each yield a code, and nothing moves.
            || TaskValidity::candidateGiveUpCode($this->rootPath, $contract) !== null
        ) {
            return;
        }
        // The Run's own projection decides whether the waiting card is drift Loop repairs: not once the Run is
        // complete, not while a foreign live claim holds the card, not where the board permits no move.
        $repairable = array_filter(
            (new RunManifestProjector($this->rootPath))->project($taskId)->disagreements,
            static fn (array $disagreement): bool => in_array($disagreement['code'], self::DRIFT_CODES, true)
                && isset($disagreement['repair_invocation']),
        );
        if ($repairable === []) {
            return;
        }
        // The card as it is now decides, and only that card is moved: a named human who paused it after the checks
        // above wins, and so does any later write, which changes the revision the move names.
        $listed = self::listedCard($this->rootPath, $taskId);
        if ($listed === null || self::pausedBy($listed['card']) !== null) {
            return;
        }
        (new KanbanLaneSynchronizer($this->rootPath))->synchronizeWorkStart($contract, judgedRevision: $listed['card']->revision);
    }

    /**
     * The task's card while it is on its board, with the board that holds it; null when the task id is no card id of
     * a configured board or the card is not on its board. A card agent-kanban cannot read throws.
     *
     * @return array{card: Card, context: BoardContext}|null
     */
    public static function listedCard(string $rootPath, string $taskId, ?BoardRootSnapshot $board = null): ?array
    {
        $cardId = CardId::tryFromString($taskId);
        $boardRoot = BoardRootSnapshot::resolve($rootPath, $board);
        $resolver = new BoardContextResolver();
        if ($cardId === null || $resolver->resolveOptional($boardRoot) === null) {
            return null;
        }
        foreach ($resolver->resolveAll($boardRoot) as $context) {
            if ($context->config->projectPrefix === $cardId->prefix && $context->repository->exists($cardId)) {
                return ['card' => $context->repository->load($cardId), 'context' => $context];
            }
        }

        return null;
    }

    /**
     * Who paused the card: the name of a named move (not agent-loop's own, not a reserved `standing:` actor) that took
     * it from a lane of work back to a lane where work waits, or to BLOCKED: the way out of DOING a board has when it
     * permits none back to READY. Null when the card was not paused that way. A move out of a waiting lane or out of
     * BLOCKED leaves no lane of work, so it pauses nothing.
     */
    public static function pausedBy(Card $card): ?string
    {
        $movedBy = self::humanMover($card);
        $movedFrom = CardMove::movedFrom($card);
        if (
            $movedBy === null
            || $movedFrom === null
            || !self::holdsNoWork($card->lane)
            || self::holdsNoWork($movedFrom)
        ) {
            return null;
        }

        return $movedBy;
    }

    /** The named human whose move put the card in its lane; null for agent-loop's own, a `standing:` or an unnamed move. */
    public static function humanMover(Card $card): ?string
    {
        $movedBy = CardMove::movedBy($card);

        return $movedBy === null || $movedBy === KanbanLaneSynchronizer::ACTOR || str_starts_with($movedBy, 'standing:')
            ? null
            : $movedBy;
    }

    /** Whether no work goes on in this lane: work waits there, or it is BLOCKED. */
    public static function holdsNoWork(Lane $lane): bool
    {
        return in_array(strtoupper($lane->toString()), [...self::WAITING_LANES, 'BLOCKED'], true);
    }

    public static function waits(Card $card): bool
    {
        return in_array(strtoupper($card->lane->toString()), self::WAITING_LANES, true);
    }
}
