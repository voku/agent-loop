<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use DateTimeImmutable;
use Throwable;
use voku\AgentKanban\Board;
use voku\AgentKanban\Config\BoardConfig;
use voku\AgentKanban\Domain\ArchiveDisposition;
use voku\AgentKanban\Domain\Card;
use voku\AgentKanban\Domain\CardCollection;
use voku\AgentKanban\Domain\CardId;
use voku\AgentKanban\Domain\CardRestore;
use voku\AgentKanban\Domain\CardRevision;
use voku\AgentKanban\Domain\Lane;
use voku\AgentKanban\Exception\AgentKanbanException;
use voku\AgentKanban\Exception\ConflictException;
use voku\AgentKanban\Mutation\CardMutationService;
use voku\AgentKanban\Repository\BoardContext;
use voku\AgentKanban\Repository\BoardContextResolver;
use voku\AgentKanban\Transition\TransitionPolicy;
use voku\AgentKanban\Verification\BoardVerifier;
use voku\AgentKanban\Verification\Violation;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunVerificationReceiptStore;

/**
 * Synchronize Kanban card lane with governed lifecycle transitions.
 *
 * Loop delegates card mutations to agent-kanban's typed owner APIs and
 * respects the board's configured lanes and transitions.
 *
 * Three identities stay apart (#1406): the Contract's approver authorises the work, this
 * synchronisation moves the card as {@see self::ACTOR}, and the executing agent claims and works
 * it. The synchronisation never creates, changes or releases a claim, and it never moves a card
 * that someone else holds a live claim on.
 */
final readonly class KanbanLaneSynchronizer
{
    /** The actor of every lane move this synchronisation makes: the workflow itself, never the Contract's approver or planner. */
    public const string ACTOR = 'agent-loop';

    /**
     * The archiver a governed close records, so that its own archive is told apart from one a person made without a
     * name. The reserved `standing:` prefix names no human: {@see BoardArchiveSettlement} never ends a Run on it.
     */
    public const string CLOSE_ARCHIVER = 'standing:agent-loop';

    public function __construct(private string $rootPath)
    {
    }

    /**
     * enter/resume: moves a linked card to the board's active lane (DOING) along permitted transitions.
     *
     * @param string|null $executingActor the agent executing the Run, when the caller knows it; its own
     *     live claim does not hold the card back. Any other live claim does.
     * @param CardRevision|null $judgedRevision the revision of the card the caller judged safe to move
     *     ({@see BoardRunSync}); a card that changed since, such as one a named human just paused, is left alone.
     *     Every write after this read names the revision it read, so agent-kanban refuses a change after it too.
     */
    public function synchronizeWorkStart(TaskContract $contract, ?string $executingActor = null, ?CardRevision $judgedRevision = null): ?KanbanLaneSyncResult
    {
        $cardId = CardId::tryFromString($contract->taskId);
        if ($cardId === null) {
            return null; // an ad-hoc task id has no card
        }
        $context = $this->resolveBoardContext($cardId);
        if ($context === null || !$context->repository->exists($cardId)) {
            return null;
        }

        $card = $context->repository->load($cardId);
        $currentLane = $card->lane;
        $currentRevision = $card->revision;
        if ($judgedRevision !== null && !$currentRevision->equals($judgedRevision)) {
            return new KanbanLaneSyncResult(
                taskId: $contract->taskId,
                previousLane: $currentLane->toString(),
                currentLane: $currentLane->toString(),
                mutated: false,
                newRevision: $currentRevision->toString(),
            );
        }

        $activeLane = self::activeLane($context->config);
        if ($activeLane === null) {
            return new KanbanLaneSyncResult(
                taskId: $contract->taskId,
                previousLane: $currentLane->toString(),
                currentLane: $currentLane->toString(),
                mutated: false,
                warning: 'Kanban board has no recognized active lane.',
                newRevision: $currentRevision->toString(),
            );
        }

        if ($currentLane->equals($activeLane)) {
            return new KanbanLaneSyncResult(
                taskId: $contract->taskId,
                previousLane: $currentLane->toString(),
                currentLane: $activeLane->toString(),
                mutated: false,
                newRevision: $currentRevision->toString(),
            );
        }

        // READY is where approved work waits: it starts now (#1406). Later lanes are not moved back, and a card a
        // named human blocked stays where they put it: the human wins (#1406).
        if (
            in_array(strtoupper($currentLane->toString()), ['VERIFY', 'DONE', 'CLOSED', 'ARCHIVED'], true)
            || (strtoupper($currentLane->toString()) === 'BLOCKED' && BoardRunSync::humanMover($card) !== null)
        ) {
            return new KanbanLaneSyncResult(
                taskId: $contract->taskId,
                previousLane: $currentLane->toString(),
                currentLane: $currentLane->toString(),
                mutated: false,
                newRevision: $currentRevision->toString(),
            );
        }

        $transitionPolicy = new TransitionPolicy($context->config);
        $targetLane = $activeLane;
        $path = self::findTransitionPath($transitionPolicy, $currentLane, $activeLane);
        if ($path === null) {
            // No way to the active lane: at least to the lane where approved work waits.
            foreach (['READY', 'TODO', 'PLANNED'] as $candidate) {
                $laneCandidate = Lane::fromString($candidate);
                // Never the card's own lane: agent-kanban allows a "move" to the same lane, which would
                // rewrite the card on every enter without moving it on (#1408).
                if ($laneCandidate->equals($currentLane)) {
                    continue;
                }
                if ($context->config->supportsLane($laneCandidate) && $transitionPolicy->canTransition($currentLane, $laneCandidate)) {
                    $targetLane = $laneCandidate;
                    $path = [$laneCandidate];
                    break;
                }
            }
        }

        if ($path === null) {
            return new KanbanLaneSyncResult(
                taskId: $contract->taskId,
                previousLane: $currentLane->toString(),
                currentLane: $currentLane->toString(),
                mutated: false,
                warning: sprintf(
                    'Card %s cannot transition from %s to %s: no permitted transition path in board configuration.',
                    $cardId,
                    $currentLane,
                    $targetLane,
                ),
                newRevision: $currentRevision->toString(),
            );
        }

        $claimWarning = $this->foreignClaim($card, $executingActor);
        if ($claimWarning !== null) {
            // Only the holder can release it, so no repair command (#1686): a legacy approver claim, which agent-loop
            // itself left before 0.21.10, holds the card until a human releases it.
            return new KanbanLaneSyncResult(
                taskId: $contract->taskId,
                previousLane: $currentLane->toString(),
                currentLane: $currentLane->toString(),
                mutated: false,
                warning: $claimWarning . sprintf(
                    ' Retaining source lane %s until the claim is released (agent-loop board card release %s%s --by=<holder>); then agent-loop enter %s moves it on.',
                    $currentLane,
                    $cardId,
                    $this->boardSelector($cardId),
                    $contract->taskId,
                ),
                newRevision: $currentRevision->toString(),
            );
        }

        $mutationService = new CardMutationService(
            $context->rootPath,
            $context->config,
            $context->repository,
            $transitionPolicy,
        );
        $start = $card;
        try {
            foreach ($path as $stepLane) {
                $card = $this->satisfyRequiredFields($mutationService, $context->config, $card, $stepLane, $contract);
                $card = $this->moveCard($mutationService, $card, $stepLane);
            }
        } catch (Throwable $exception) {
            return $this->refused($contract, $start, $card, sprintf(
                'Kanban lane synchronization refused for %s: %s. The card stays in %s.',
                $cardId,
                $exception->getMessage(),
                $card->lane,
            ), 'agent-loop enter ' . $contract->taskId);
        }

        return new KanbanLaneSyncResult(
            taskId: $contract->taskId,
            previousLane: $currentLane->toString(),
            currentLane: $card->lane->toString(),
            mutated: true,
            newRevision: $card->revision->toString(),
        );
    }

    /**
     * After a successful governed close: the linked card reaches the board's completed state (#1406).
     *
     * The caller passes only a Run whose close receipt is persisted (a {@see \voku\AgentLoop\Run\ClosedRunRecord}).
     * The completed state of a board: its DONE lane where it has one; else VERIFY, and with an archive
     * the archive after VERIFY, with the disposition `completed`; else, with an archive only, the archive.
     * A board with none of these keeps the card and says so. Repeating it changes nothing more: a card
     * in its completed lane, or archived, is left alone. Nothing here can change the closed Run; a
     * refusal names an executable repair command, or none when only a human can resolve it.
     *
     * A card a named human restored from the archive after this close ({@see self::restoredAfterClose()}) is a human
     * decision (#1406): it is left where it is, with a warning and no repair.
     *
     * @param string|null $executingActor as for {@see self::synchronizeWorkStart()}
     * @param string|null $closedAt the closed Run's close time, its receipt's `verified_at`
     * @param CardRevision|null $judgedRevision as for {@see self::synchronizeWorkStart()}
     */
    public function synchronizeCompletion(TaskContract $contract, ?string $executingActor = null, ?string $closedAt = null, ?CardRevision $judgedRevision = null): ?KanbanLaneSyncResult
    {
        $cardId = CardId::tryFromString($contract->taskId);
        if ($cardId === null) {
            return null; // an ad-hoc task id has no card
        }
        $context = $this->resolveBoardContext($cardId);
        // No board, no card, or the card is archived already: nothing to reconcile.
        if ($context === null || !$context->repository->exists($cardId)) {
            return null;
        }

        $card = $context->repository->load($cardId);
        if ($judgedRevision !== null && !$card->revision->equals($judgedRevision)) {
            return new KanbanLaneSyncResult(
                taskId: $contract->taskId,
                previousLane: $card->lane->toString(),
                currentLane: $card->lane->toString(),
                mutated: false,
                newRevision: $card->revision->toString(),
            );
        }
        $restored = $closedAt === null ? null : self::restoredAfterClose($card, $closedAt);
        if ($restored !== null) {
            return new KanbanLaneSyncResult(
                taskId: $contract->taskId,
                previousLane: $card->lane->toString(),
                currentLane: $card->lane->toString(),
                mutated: false,
                warning: sprintf(
                    'Card %s was restored from the archive by %s at %s, after this Run closed; agent-loop leaves it where it is.',
                    $cardId,
                    $restored['by'],
                    $restored['at'],
                ),
                newRevision: $card->revision->toString(),
            );
        }
        $start = $card;
        $currentLane = $card->lane;
        $retry = sprintf('agent-loop workflow close %s --status done', $contract->taskId);
        // A card on a second board needs that board named, or the CLI looks on the default board (#1408).
        $board = $this->boardSelector($cardId);
        $byHand = sprintf('agent-loop board card archive %s%s --disposition=completed', $cardId, $board);

        $config = $context->config;
        $transitionPolicy = new TransitionPolicy($config);
        $archive = $config->archiveDirectory !== null;
        $target = self::completedLane($config) ?? ($archive ? $currentLane : null);
        if ($target === null) {
            // Only a human can say what completed means on this board: no command to offer.
            return new KanbanLaneSyncResult(
                taskId: $contract->taskId,
                previousLane: $currentLane->toString(),
                currentLane: $currentLane->toString(),
                mutated: false,
                warning: sprintf('Card %s: the board has no DONE or VERIFY lane and no archive; the completed card stays in %s.', $cardId, $currentLane),
                newRevision: $card->revision->toString(),
            );
        }
        $archiveAfter = $archive && !$target->equals(Lane::fromString('DONE'));

        $archivedDuplicate = $archive
            && file_exists($context->rootPath . '/' . $config->archiveDirectory . '/' . $cardId->toString() . '.md');
        $path = $currentLane->equals($target) ? [] : self::findTransitionPath($transitionPolicy, $currentLane, $target);
        if ($path === null) {
            return new KanbanLaneSyncResult(
                taskId: $contract->taskId,
                previousLane: $currentLane->toString(),
                currentLane: $currentLane->toString(),
                mutated: false,
                warning: sprintf('Card %s cannot transition from %s to %s: no permitted transition path in board configuration.', $cardId, $currentLane, $target),
                newRevision: $card->revision->toString(),
                // The archive takes a card from any lane; a lane move needs a permitted path a human must add.
                // An archived card with the same id makes that archive fail too (after it wrote the disposition).
                repairAction: $archive && !$archivedDuplicate ? $byHand : null,
            );
        }

        if ($archiveAfter && $archivedDuplicate) {
            // Archiving would refuse every time; a human decides which card file is the real one.
            return new KanbanLaneSyncResult(
                taskId: $contract->taskId,
                previousLane: $currentLane->toString(),
                currentLane: $currentLane->toString(),
                mutated: false,
                warning: sprintf('Card %s: an archived card with this id already exists in %s; the completed card stays in %s until a human resolves the duplicate.', $cardId, $config->archiveDirectory, $currentLane),
                newRevision: $card->revision->toString(),
            );
        }

        if ($path === [] && !$archiveAfter) {
            // Already where completed work goes on this board, claimed or not.
            return new KanbanLaneSyncResult(
                taskId: $contract->taskId,
                previousLane: $currentLane->toString(),
                currentLane: $currentLane->toString(),
                mutated: false,
                newRevision: $card->revision->toString(),
            );
        }

        $claimWarning = $this->foreignClaim($card, $executingActor);
        if ($claimWarning !== null) {
            // The holder decides. Where the board has an archive, a human can archive the card as it is;
            // otherwise the holder releases the claim and closing again moves the card on.
            return new KanbanLaneSyncResult(
                taskId: $contract->taskId,
                previousLane: $currentLane->toString(),
                currentLane: $currentLane->toString(),
                mutated: false,
                warning: $claimWarning . ($archiveAfter
                    ? ' The completed card was not archived.'
                    : sprintf(
                        ' The completed card stays in %s until the claim is released (agent-loop board card release %s%s --by=<holder>); then %s moves it on.',
                        $currentLane,
                        $cardId,
                        $board,
                        $retry,
                    )),
                newRevision: $card->revision->toString(),
                repairAction: $archiveAfter ? $byHand : null,
            );
        }

        $mutationService = new CardMutationService($context->rootPath, $config, $context->repository, $transitionPolicy);
        try {
            foreach ($path as $stepLane) {
                $card = $this->satisfyRequiredFields($mutationService, $config, $card, $stepLane, $contract);
                $card = $this->moveCard($mutationService, $card, $stepLane);
            }
            if ($archiveAfter) {
                $card = $mutationService->archive(
                    $cardId,
                    $card->revision,
                    disposition: ArchiveDisposition::COMPLETED,
                    archivedBy: self::CLOSE_ARCHIVER,
                )->card;
            }
        } catch (Throwable $exception) {
            // The archive writes the disposition before it moves the file: report what the board holds.
            try {
                $card = $context->repository->load($cardId);
            } catch (Throwable) {
                // Gone or unreadable: the last card this run wrote stays the report.
            }

            // Only a lost race (another write changed the card or took its place) can pass on a retry; a
            // board rule, missing field or unwritable path refuses the same close again, so no command.
            return $this->refused($contract, $start, $card, sprintf(
                'Kanban completion synchronization refused for %s: %s The card stays in %s.',
                $cardId,
                rtrim($exception->getMessage(), '.') . '.',
                $card->lane,
            ), $exception instanceof ConflictException ? $retry : null);
        }

        return new KanbanLaneSyncResult(
            taskId: $contract->taskId,
            previousLane: $currentLane->toString(),
            currentLane: $card->lane->toString(),
            mutated: true,
            newRevision: $card->revision->toString(),
            archived: $archiveAfter,
        );
    }

    /**
     * enter on an amendment: brings the card that the close of the preceding Run archived back to the active lane, for
     * a revision with its own approval, not a carried one, whose Run does not exist yet or is still open. It runs
     * before the Run is prepared, and every enter tries again while the card is archived. A card a person archived is
     * never touched: an archive replaces the archiver, a restore removes it, and agent-kanban refuses a card changed
     * since it was read.
     *
     * @return KanbanLaneSyncResult|null null when there is no such card; enter's own checks report an unreadable board
     */
    public function restoreForAmendment(string $taskId): ?KanbanLaneSyncResult
    {
        $contract = (new TaskContractStore($this->rootPath))->find($taskId);
        $cardId = CardId::tryFromString($taskId);
        if ($contract === null || $cardId === null || !$contract->hasNonReservedApproval() || $contract->hasCarriedApproval()) {
            return null;
        }
        $run = (new GovernedRunStore($this->rootPath))->find($taskId);
        $open = TaskValidity::askedWithOpenRun($this->rootPath, $contract, $run);
        // Any other code is a decision of a person, or a board that cannot be read.
        if ($open === null || !in_array(TaskValidity::candidateGiveUpCode($this->rootPath, $contract), [null, TaskValidity::CARD_ARCHIVED_UNATTRIBUTED], true)) {
            return null;
        }
        $context = $this->resolveBoardContext($cardId);
        $archived = $context === null || $context->repository->exists($cardId) ? null : $context->repository->findArchived($cardId);
        if (
            $context === null
            || $archived === null
            || ($archived->extensionFields[ArchiveDisposition::FIELD_LABEL] ?? null) !== ArchiveDisposition::COMPLETED->value
            || ($archived->extensionFields[ArchiveDisposition::ARCHIVED_BY_LABEL] ?? null) !== self::CLOSE_ARCHIVER
            // The open Run of an amendment, also of an earlier one, began after the close.
            || !$this->closedBefore($taskId, $open && $run !== null ? $run->contractRevision : $contract->revision)
        ) {
            return null;
        }

        $card = null;
        try {
            $transitionPolicy = new TransitionPolicy($context->config);
            $mutationService = new CardMutationService($context->rootPath, $context->config, $context->repository, $transitionPolicy);
            $card = $mutationService->restore($cardId, $archived->revision, restoredBy: self::ACTOR)->card;
            $activeLane = self::activeLane($context->config);
            // synchronizeWorkStart() moves a card from any lane but this one, where the close left it.
            if ($activeLane !== null && strtoupper($card->lane->toString()) === 'VERIFY') {
                foreach (self::findTransitionPath($transitionPolicy, $card->lane, $activeLane) ?? [] as $stepLane) {
                    $card = $this->satisfyRequiredFields($mutationService, $context->config, $card, $stepLane, $contract);
                    $card = $this->moveCard($mutationService, $card, $stepLane);
                }
            }
        } catch (Throwable $exception) {
            $reason = rtrim($exception->getMessage(), '.');
            if ($card !== null) {
                return $this->refused($contract, $archived, $card, sprintf('Card %s is back on the board, but stays in %s: %s.', $card->id, $card->lane, $reason), null);
            }
            try {
                // A parallel enter brought it back, or only the last write of this restore failed.
                $card = $context->repository->load($cardId);
            } catch (Throwable) {
                return $this->refused($contract, $archived, $archived, sprintf('Card %s stays in the archive, where the close of the earlier Run put it: %s.', $cardId, $reason), null);
            }
        }

        return new KanbanLaneSyncResult(
            taskId: $taskId,
            previousLane: $archived->lane->toString(),
            currentLane: $card->lane->toString(),
            mutated: true,
            newRevision: $card->revision->toString(),
        );
    }

    /** Whether the last Run before this Contract revision closed with its receipt. */
    private function closedBefore(string $taskId, int $revision): bool
    {
        $runs = new GovernedRunStore($this->rootPath);
        while (--$revision > 0) {
            $earlier = $runs->findForRevision($taskId, $revision);
            if ($earlier !== null) {
                return (new RunVerificationReceiptStore($this->rootPath))
                    ->findAt(dirname($earlier->path) . '/verification.json', $taskId)?->belongsTo($earlier) === true;
            }
        }

        return false;
    }

    /** A live claim of anyone but the executing agent holds the card where it is; it is named, never changed. */
    private function foreignClaim(Card $card, ?string $executingActor): ?string
    {
        $claim = $card->claim;
        if ($claim === null || $claim->isExpired(new DateTimeImmutable()) || ($executingActor !== null && $claim->actor === $executingActor)) {
            return null;
        }

        return sprintf('Card %s is already claimed by "%s"; agent-loop does not move a card someone else holds.', $card->id, $claim->actor);
    }

    /** One permitted lane step as {@see self::ACTOR}; the card's claim stays exactly as it was. */
    private function moveCard(CardMutationService $mutationService, Card $card, Lane $to): Card
    {
        return $mutationService->move($card->id, $to, actor: self::ACTOR, expectedRevision: $card->revision)->card;
    }

    /** A refusal after `$start`: anything already persisted (a lane step, a filled field) is reported as a change. */
    private function refused(TaskContract $contract, Card $start, Card $card, string $warning, ?string $repairAction): KanbanLaneSyncResult
    {
        return new KanbanLaneSyncResult(
            taskId: $contract->taskId,
            previousLane: $start->lane->toString(),
            currentLane: $card->lane->toString(),
            mutated: !$card->revision->equals($start->revision),
            warning: $warning,
            newRevision: $card->revision->toString(),
            repairAction: $repairAction,
        );
    }

    private function resolveBoardContext(CardId $cardId): ?BoardContext
    {
        $boardRoot = (new ProjectLayout($this->rootPath))->boardRoot();
        if (!is_dir($boardRoot)) {
            return null;
        }

        $resolver = new BoardContextResolver();
        $context = $resolver->resolveOptional($boardRoot);
        if ($context === null) {
            return null;
        }

        if ($context->config->projectPrefix !== $cardId->prefix) {
            $context = $this->contextForPrefix($resolver->resolveAll($boardRoot), $cardId->prefix);
        }

        return $context;
    }

    /**
     * ` --board=<id>` when the card's board is not the one agent-kanban resolves by default, else ''.
     * The id is the key agent-kanban resolves the board under (its configured id, else its key).
     */
    private function boardSelector(CardId $cardId): string
    {
        $boardRoot = (new ProjectLayout($this->rootPath))->boardRoot();
        $resolver = new BoardContextResolver();
        $default = $resolver->resolveOptional($boardRoot);
        if ($default !== null && $default->config->projectPrefix === $cardId->prefix) {
            return '';
        }
        foreach ($resolver->resolveAll($boardRoot) as $key => $context) {
            if ($context->config->projectPrefix === $cardId->prefix) {
                return ' --board=' . escapeshellarg((string) $key);
            }
        }

        return '';
    }

    /** @param array<string, BoardContext> $contexts */
    private function contextForPrefix(array $contexts, string $prefix): ?BoardContext
    {
        foreach ($contexts as $context) {
            if ($context->config->projectPrefix === $prefix) {
                return $context;
            }
        }

        return null;
    }

    /** The lane of work on this board, or null when it has none that is recognised. */
    public static function activeLane(BoardConfig $config): ?Lane
    {
        if ($config->supportsLane(Lane::fromString('DOING'))) {
            return Lane::fromString('DOING');
        }

        foreach (['IN_PROGRESS', 'IN PROGRESS', 'ACTIVE'] as $candidate) {
            if ($config->supportsLane(Lane::fromString($candidate))) {
                return Lane::fromString($candidate);
            }
        }

        return null;
    }

    /**
     * The lane a human moves a card to so that it continues toward the board's active lane (#1406): the active lane
     * when the card may go there directly, else the first step of the permitted path; null when there is none.
     */
    public static function resumeLane(BoardConfig $config, Card $card): ?Lane
    {
        $active = self::activeLane($config);
        $path = $active === null ? null : self::findTransitionPath(new TransitionPolicy($config), $card->lane, $active);

        return $path[0] ?? null;
    }

    /**
     * The lane a named human moves a card in work to so that the task pauses ({@see BoardRunSync::pausedBy()}): one
     * the board lets it enter directly, with the fields it has, and leave again toward the active lane. Lanes where
     * work waits come before BLOCKED. Null when there is none or when the card is not in a lane of work.
     */
    public static function pauseLane(BoardConfig $config, Card $card): ?Lane
    {
        if (BoardRunSync::holdsNoWork($card->lane)) {
            return null;
        }
        $policy = new TransitionPolicy($config);
        foreach (['READY', 'TODO', 'PLANNED', 'BACKLOG', 'BLOCKED'] as $candidate) {
            $lane = Lane::fromString($candidate);
            if (
                $config->supportsLane($lane)
                && $policy->canTransition($card->lane, $lane)
                && self::laneRefusals($config, $card, $lane) === []
                && self::resumeLane($config, $card->withLane($lane)) !== null
            ) {
                return $lane;
            }
        }

        return null;
    }

    /**
     * Who restored the card from the archive, and when, if a named human did so after the closed Run's close
     * (`$closedAt`, its receipt's `verified_at`) (#1406, decision (A)): agent-kanban's `Restored by` and
     * `Restored at`. An unnamed restore, one by agent-loop's own or a reserved `standing:` actor (as
     * {@see BoardRunSync::humanMover()} reads a move), one without a readable time, or one not later than the close
     * (left over by a crash of that close) is no such decision. A later Run's archive removes both fields.
     *
     * @return array{by: string, at: string}|null
     */
    public static function restoredAfterClose(Card $card, string $closedAt): ?array
    {
        $by = CardRestore::restoredBy($card);
        $at = CardRestore::restoredAt($card);
        if ($by === null || $by === self::ACTOR || str_starts_with($by, 'standing:') || $at === null) {
            return null;
        }
        // The receipt writes verified_at as DATE_ATOM; any other value names no close to compare with.
        $closed = DateTimeImmutable::createFromFormat(DATE_ATOM, $closedAt);

        return $closed !== false && $at > $closed ? ['by' => $by, 'at' => $at->format(DATE_ATOM)] : null;
    }

    /** The lane completed work ends in, before the archive where that lane is not DONE; null when the board has neither. */
    public static function completedLane(BoardConfig $config): ?Lane
    {
        foreach (['DONE', 'VERIFY'] as $candidate) {
            if ($config->supportsLane(Lane::fromString($candidate))) {
                return Lane::fromString($candidate);
            }
        }

        return null;
    }

    /**
     * Why completing this card would refuse every time, judged by agent-kanban's own verifier as each move of the
     * completion persists it: the card in each lane on the permitted path to the board's completed lane. A missing
     * task brief does not count, since the synchronisation fills it from the Contract goal. Null when the moves pass,
     * or when only the archive is left, which runs no verifier (#1408).
     */
    public static function completionRefusal(BoardConfig $config, Card $card): ?string
    {
        $target = self::completedLane($config);
        if ($target === null || $card->lane->equals($target)) {
            return null;
        }
        $path = self::findTransitionPath(new TransitionPolicy($config), $card->lane, $target);
        if ($path === null) {
            return sprintf('no permitted transition path from %s to %s', $card->lane, $target);
        }

        foreach ($path as $stepLane) {
            foreach (self::laneRefusals($config, $card, $stepLane) as $violation) {
                if ($violation->field !== 'taskBrief') {
                    return $violation->message;
                }
            }
        }

        return null;
    }

    /**
     * Why agent-kanban would refuse to persist the card in this lane, judged by its own verifier as a move writes it:
     * the new lane and a fresh Updated timestamp.
     *
     * @return list<Violation>
     */
    private static function laneRefusals(BoardConfig $config, Card $card, Lane $lane): array
    {
        $moved = $card->with(lane: $lane, updatedAt: new DateTimeImmutable());
        $report = (new BoardVerifier())->verify(new Board($config, CardCollection::fromArray([$moved]), $config->cardDirectory));

        return array_values(array_filter(
            $report->errors(),
            static fn (Violation $violation): bool => $violation->cardId === $card->id->toString(),
        ));
    }

    /**
     * @return list<Lane>|null
     */
    private static function findTransitionPath(TransitionPolicy $policy, Lane $from, Lane $to): ?array
    {
        if ($policy->canTransition($from, $to)) {
            return [$to];
        }

        /** @var list<list<Lane>> $queue */
        $queue = [[$from]];
        $visited = [$from->toString() => true];

        while ($queue !== []) {
            $currentPath = array_shift($queue);
            $lastLane = $currentPath[array_key_last($currentPath)] ?? null;
            if (!$lastLane instanceof Lane) {
                continue;
            }
            $targets = $policy->allowedTargets($lastLane);

            foreach ($targets as $targetStr) {
                $targetLane = Lane::fromString($targetStr);
                if ($targetLane->equals($to)) {
                    /** @var list<Lane> $fullPath */
                    $fullPath = array_slice(array_merge($currentPath, [$targetLane]), 1);
                    return $fullPath;
                }

                if (!isset($visited[$targetStr])) {
                    $visited[$targetStr] = true;
                    $queue[] = array_merge($currentPath, [$targetLane]);
                }
            }
        }

        return null;
    }

    private function satisfyRequiredFields(
        CardMutationService $mutationService,
        BoardConfig $config,
        Card $card,
        Lane $stepLane,
        TaskContract $contract,
    ): Card {
        $requiredFields = $config->requiredFieldsByLane[$stepLane->toString()] ?? [];
        if (in_array('taskBrief', $requiredFields, true) && $card->taskBrief === '') {
            $brief = trim($contract->goal);
            if ($brief !== '') {
                $updateResult = $mutationService->update(
                    $card->id,
                    taskBrief: $brief,
                    expectedRevision: $card->revision,
                );
                return $updateResult->card;
            }
        }

        return $card;
    }
}
