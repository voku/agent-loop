<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use Throwable;
use voku\AgentKanban\Config\BoardConfig;
use voku\AgentKanban\Domain\ArchiveDisposition;
use voku\AgentKanban\Domain\Card;
use voku\AgentKanban\Domain\CardId;
use voku\AgentKanban\Domain\CardMove;
use voku\AgentKanban\ExternalIssue\CardIssueObserver;
use voku\AgentKanban\ExternalIssue\ExternalIssueProvider;
use voku\AgentKanban\ExternalIssue\ExternalIssueStatus;
use voku\AgentKanban\Repository\BoardContext;
use voku\AgentKanban\Repository\BoardContextResolver;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunCommandInvocation;
use voku\AgentLoop\Run\RunManifest;
use voku\AgentLoop\Run\RunRetirementStore;
use voku\AgentLoop\Run\RunVerificationReceiptStore;

/**
 * Whether the board still wants the work an approved Contract names (#1478, "task validity").
 *
 * The linked card is the card whose id is the task id. Its state is read only through agent-kanban's typed
 * repository API (exists, findArchived, archivedDisposition, archivedBy) and, when an embedding host injects one,
 * an agent-kanban {@see ExternalIssueProvider} observed through {@see CardIssueObserver}. Loop configures no
 * provider itself, so the CLI never reaches a network. Each outcome is a disagreement that routes to a human
 * decision, with one exception: a card a named human archived with a disposition is that human's decision already,
 * which {@see BoardArchiveSettlement} carries out (#1406). Otherwise Loop restores, recreates and retires nothing
 * on its own, except the card its own close archived ({@see KanbanLaneSynchronizer::restoreForAmendment()}).
 */
final readonly class TaskValidity
{
    /** The linked card is archived with the disposition `dropped`. */
    public const string CARD_DROPPED = 'board.task_card_dropped';

    /**
     * The task id is a card id of a configured board, but that card is neither on the board nor archived. A task that
     * began before there was a board is not asked ({@see self::startedWithoutBoard()}).
     */
    public const string CARD_MISSING = 'board.task_card_missing';

    /** The host's external issue provider explicitly reports the linked card's issue as inactive. */
    public const string ISSUE_INACTIVE_REMOTELY = 'board.task_issue_inactive_remotely';

    /** The host's external issue provider failed, so the issue is not known to be active (fail closed). */
    public const string ISSUE_PROVIDER_FAILED = 'board.task_issue_provider_failed';

    /** Prefix of {@see self::candidateGiveUpCode()} when the task's card cannot be read; not a decision code. */
    public const string BOARD_UNREADABLE = 'board.unreadable';

    /**
     * The linked card is archived as completed without the name of the human who archived it, or without any
     * disposition, while the task's governed Run is open (#1406). Loop ends a Run on the board's word only when a
     * named human archived the card, so a human decides.
     */
    public const string CARD_ARCHIVED_UNATTRIBUTED = 'board.task_card_archived_unattributed';

    /**
     * A named human archived the linked card with a disposition while the task's governed Run is open (#1406). This
     * is no decision: the human already made it. {@see BoardArchiveSettlement} retires the Run at the next enter,
     * finish or pipeline stage command; workflow status and pipeline status stay read-only, and until then the
     * manifest names finish as the repair.
     */
    public const string CARD_ARCHIVED_BY_HUMAN = 'board.task_card_archived_by_human';

    /**
     * A named human moved the linked card out of work back to a lane where work waits (READY, BACKLOG) while the
     * task's governed Run is open (#1406): the board paused the task. Loop does not move it back; a human decides.
     */
    public const string CARD_PAUSED = 'board.task_card_paused';

    /** Every code that stops enter and finish at a human decision. */
    public const array CODES = [self::CARD_DROPPED, self::CARD_MISSING, self::CARD_ARCHIVED_UNATTRIBUTED, self::CARD_PAUSED, self::ISSUE_INACTIVE_REMOTELY, self::ISSUE_PROVIDER_FAILED];

    /**
     * @param ExternalIssueProvider $provider agent-kanban's CardIssueObserver asks a provider that implements
     *        ExternalIssueStatusLookup for the issue's status; only an explicit inactive answer blocks. A key absent
     *        from a listing-only provider's active issues for $query is unknown and blocks nothing (#1479).
     */
    public function __construct(
        private string $rootPath,
        private ExternalIssueProvider $provider,
        private string $query = '',
    ) {
    }

    /** @param list<array{code: string, owner: string, message: string}> $disagreements */
    public static function blocks(array $disagreements): bool
    {
        return array_intersect(array_column($disagreements, 'code'), self::CODES) !== [];
    }

    /**
     * The disagreement for a linked card that is no longer on its board, or null when the board raises no question.
     *
     * - A named human archived the card with a disposition while the Run is open: CARD_ARCHIVED_BY_HUMAN, which
     *   {@see BoardArchiveSettlement} settles at the next Loop command (#1406). Its repair is `finish`.
     * - Archived as dropped (by nobody named, or without an open Run): CARD_DROPPED, a human decision.
     * - Archived otherwise while the Run is open (completed without a name, or without a disposition):
     *   CARD_ARCHIVED_UNATTRIBUTED, a human decision. Without an open Run such an archive is not questioned.
     * - Neither on the board nor archived: CARD_MISSING, a human decision.
     *
     * A disposition agent-kanban cannot read throws, so the caller reports the board as unreadable. Board commands
     * name the card id, agent-loop commands the task id, which may differ from it in letter case.
     *
     * @return array{code: string, owner: string, message: string, repair_action?: string, repair_invocation?: array{executable: non-empty-string, arguments: list<string>, template: bool}}|null
     */
    public static function unlistedCard(BoardContext $context, CardId $cardId, string $boardSelector, ?string $openRunId, TaskContract $contract): ?array
    {
        $taskId = $contract->taskId;
        $archivedCard = $context->repository->findArchived($cardId);
        $archived = $archivedCard !== null;
        // One snapshot: the disposition and the archiver always come from the same archive.
        ['disposition' => $disposition, 'archived_by' => $archivedBy] = $archivedCard === null
            ? ['disposition' => null, 'archived_by' => null]
            : BoardArchiveSettlement::recordedBy($archivedCard);
        if ($openRunId !== null && $archivedBy !== null && $disposition !== null) {
            return [
                'code' => self::CARD_ARCHIVED_BY_HUMAN,
                'owner' => 'agent-loop',
                'message' => sprintf(
                    'Board card %s was archived as %s by %s while governed Run %s is open: the board ends the task. agent-loop '
                    . 'retires the Run as %s at the next enter, finish or pipeline stage command; no validation, '
                    . 'review or Learning decision is required.',
                    $cardId->toString(),
                    $disposition->value,
                    InitConfigLoader::untrustedValue($archivedBy),
                    $openRunId,
                    BoardArchiveSettlement::retirementStatus($disposition),
                ),
                'repair_action' => 'agent-loop finish ' . $taskId . ' --format=json',
                'repair_invocation' => (new RunCommandInvocation('agent-loop', ['finish', $taskId, '--format=json']))->toArray(),
            ];
        }
        if ($disposition === ArchiveDisposition::DROPPED) {
            return self::disagreement(self::CARD_DROPPED, sprintf(
                'Board card %s is archived with disposition `%s`: the work this task\'s Contract names was abandoned on '
                . 'the board. agent-loop prepares, continues and closes nothing for it until a human decides: restore '
                . 'the card to continue (%s), or %s',
                $cardId->toString(),
                ArchiveDisposition::DROPPED->value,
                self::restoreCommand($cardId->toString(), $boardSelector),
                self::giveUp($taskId, $openRunId, $contract->revision, $contract->status),
            ));
        }
        if ($archived && $openRunId !== null) {
            return self::disagreement(self::CARD_ARCHIVED_UNATTRIBUTED, sprintf(
                'Board card %s is archived %s while governed Run %s is open. agent-loop ends a Run on the board\'s word only '
                . 'when a named human archived the card with a disposition, so it prepares, continues and closes nothing '
                . 'for the task until a human decides: restore the card to continue (%s), %sor %s',
                $cardId->toString(),
                $disposition === null ? 'without a disposition' : 'as ' . $disposition->value . ' without the name of the human who archived it',
                $openRunId,
                self::restoreCommand($cardId->toString(), $boardSelector),
                // Only a completed archive can close the Run on the board's word; the retirement refuses any other.
                $disposition === ArchiveDisposition::COMPLETED
                    ? 'close the Run as completed on the board\'s word (' . self::boardCompletedCommand($taskId, $openRunId) . '), '
                    : '',
                self::giveUp($taskId, $openRunId, $contract->revision, $contract->status),
            ));
        }
        if ($archived) {
            return null;
        }

        return self::disagreement(self::CARD_MISSING, sprintf(
            'Board card %s is neither on its board nor archived, although this task\'s Contract names it. agent-loop '
            . 'prepares, continues and closes nothing for it until a human decides: recreate the card through '
            . 'agent-kanban to continue, or %s',
            $cardId->toString(),
            self::giveUp($taskId, $openRunId, $contract->revision, $contract->status),
        ));
    }

    /**
     * Asks the injected provider whether the active linked card's issue is still active. Only enter and finish
     * call this, each at most once per command, so no read-only projection reaches the provider. A provider that
     * fails blocks (fail closed). Once the Run is ready to close (its verification is complete) the provider is no
     * longer asked: an issue the delivering merge closed must not force an abandoned retirement. A candidate or
     * rejected revision that gives up an approved one without a Run is asked too, so the decision stays in front
     * through every give-up step.
     *
     * @return array{code: string, owner: string, message: string}|null
     */
    public function remote(RunManifest $manifest): ?array
    {
        if (
            ($manifest->references['board']['state'] ?? null) !== 'linked'
            || in_array($manifest->state, ['ready_to_close', 'complete', 'retired'], true)
        ) {
            return null;
        }
        $taskId = $manifest->taskId;
        $contract = (new TaskContractStore($this->rootPath))->find($taskId);
        $run = (new GovernedRunStore($this->rootPath))->find($taskId);
        $hasRun = $contract === null ? null : self::askedWithOpenRun($this->rootPath, $contract, $run);
        if ($contract === null || $hasRun === null) {
            return null;
        }
        // The projection just read this card as linked, so the board resolves and the task id is a card id.
        $cardId = CardId::fromString($taskId);
        $context = self::cardBoard((new ProjectLayout($this->rootPath))->boardRoot(), $cardId);
        if ($context === null) {
            return null;
        }
        $card = $context->repository->load($cardId);
        $giveUp = self::giveUp($taskId, $hasRun ? $run?->runId : null, $contract->revision, $contract->status);

        try {
            // Absence from a filtered or paged active query is unknown, never closure (#1479): only an explicit
            // inactive status from a provider that implements ExternalIssueStatusLookup blocks.
            $observation = (new CardIssueObserver())->observe($card, $this->provider, $this->query);
        } catch (Throwable $exception) {
            // Only the failure kind is reported: a client's exception message may carry a credentialed URL.
            return self::disagreement(self::ISSUE_PROVIDER_FAILED, sprintf(
                'The external issue provider %s failed (%s) while agent-loop checked whether the issue of board card %s '
                . 'is still active. Without its answer agent-loop prepares, continues and closes nothing for the task '
                . '(fail closed). A human decides: run the command again once the provider answers, or %s',
                InitConfigLoader::untrustedValue($this->provider instanceof AnswerOnceExternalIssueProvider ? $this->provider->providerClass() : $this->provider::class),
                InitConfigLoader::untrustedValue($exception::class),
                $cardId->toString(),
                $giveUp,
            ));
        }

        if ($observation->status === ExternalIssueStatus::Inactive) {
            return self::disagreement(self::ISSUE_INACTIVE_REMOTELY, sprintf(
                'Board card %s is active, but its %s issue %s is no longer active remotely: the work this task\'s '
                . 'Contract names may no longer be wanted. agent-loop prepares, continues and closes nothing for it '
                . 'until a human decides: reactivate the issue (or remove the card\'s issue reference) to continue, or %s',
                $cardId->toString(),
                InitConfigLoader::untrustedValue($observation->system),
                InitConfigLoader::untrustedValue($observation->key),
                $giveUp,
            ));
        }

        return null;
    }

    /**
     * The commands still needed to give the task up, in order, each executable as printed once its placeholders are
     * filled. An open governed Run is retired directly, bound to its exact id ($openRunId) so the command cannot
     * retire a later Run (#1483). Without one only a rejected Contract revision can be retired, and
     * only a candidate revision can be rejected, so an approved revision is first superseded by a throwaway
     * candidate; after each step only the remaining steps are returned.
     *
     * @return list<string>
     */
    public static function giveUpCommands(string $taskId, ?string $openRunId, int $revision, string $contractStatus): array
    {
        if ($openRunId !== null) {
            return [self::retireRunCommand($taskId, $openRunId)];
        }
        $candidate = $contractStatus === TaskContract::APPROVED ? $revision + 1 : $revision;
        $retire = 'agent-loop workflow retire ' . $taskId . ' --revision ' . $candidate . ' --status abandoned --reason <reason> --by <named-human>';
        $reject = 'agent-loop workflow reject ' . $taskId . ' --revision ' . $candidate . ' --by <named-human> --reason <reason>';

        return match ($contractStatus) {
            TaskContract::APPROVED => [
                'agent-loop workflow plan ' . $taskId . ' --by <named-human> --supersede --file <path> --goal <text> --validation <command>',
                $reject,
                $retire,
            ],
            TaskContract::CANDIDATE => [$reject, $retire],
            default => [$retire],
        };
    }

    /**
     * The decision for a card a named human paused (#1406): moved out of work back to a lane where work waits, or to BLOCKED, while
     * the Run is open. Continuing moves the card on in the human's name; agent-loop then takes it to the active lane.
     *
     * @return array{code: string, owner: string, message: string}
     */
    public static function pausedCard(Card $card, BoardConfig $config, string $pausedBy, string $boardSelector, string $openRunId, TaskContract $contract): array
    {
        $resume = self::resumeCommand($card, $config, $boardSelector);

        return self::disagreement(self::CARD_PAUSED, sprintf(
            'Board card %s was moved from %s to %s by %s while governed Run %s is open: the board paused the task. '
            . 'agent-loop moves the card back for nobody and prepares, continues and closes nothing for the task until '
            . 'a human decides: %s, or %s',
            $card->id->toString(),
            CardMove::movedFrom($card)?->toString() ?? 'a lane of work',
            $card->lane->toString(),
            InitConfigLoader::untrustedValue($pausedBy),
            $openRunId,
            $resume === null
                ? 'the board permits no move toward its active lane, so continuing needs the board changed first'
                : 'move the card on to continue (' . $resume . ')',
            self::giveUp($contract->taskId, $openRunId, $contract->revision, $contract->status),
        ));
    }

    /** The move that continues a paused card, in a named human's name, or null when the board permits none. */
    public static function resumeCommand(Card $card, BoardConfig $config, string $boardSelector): ?string
    {
        $lane = KanbanLaneSynchronizer::resumeLane($config, $card);

        return $lane === null
            ? null
            : 'agent-loop board card move ' . $card->id->toString() . ' --to=' . $lane->toString() . ' --actor=<named-human>' . $boardSelector;
    }

    /**
     * The retirement that closes that exact Run as completed on the board's word (#1406); executable as printed once
     * its placeholders are filled, and refused unless the card is archived as completed.
     */
    public static function boardCompletedCommand(string $taskId, string $runId): string
    {
        return 'agent-loop workflow retire ' . $taskId . ' --run ' . $runId . ' --status ' . RunRetirementStore::BOARD_COMPLETED . ' --reason <reason> --by <named-human>';
    }

    /** The Run retirement bound to that exact Run (#1483), executable as printed once its placeholders are filled. */
    public static function retireRunCommand(string $taskId, string $runId): string
    {
        return 'agent-loop workflow retire ' . $taskId . ' --run ' . $runId . ' --status abandoned --reason <reason> --by <named-human>';
    }

    /**
     * Whether this candidate or rejected revision is a step of giving up an approved revision that never got a
     * Run: it directly follows an approved revision. The task-validity decision then stays in front with the
     * remaining steps instead of an approval or rejection card for the throwaway revision. The caller checks
     * that no Run exists.
     */
    public static function givesUpApprovedRevision(string $rootPath, TaskContract $contract): bool
    {
        if ($contract->status !== TaskContract::CANDIDATE && !$contract->isRetirableRejection()) {
            return false;
        }
        $previous = array_values(array_filter(
            (new TaskContractStore($rootPath))->supersededRevisions($contract->taskId),
            static fn (TaskContract $revision): bool => $revision->revision === $contract->revision - 1,
        ));

        return $previous !== [] && $previous[0]->approvedBy !== null;
    }

    /**
     * Whether the task has an open governed Run: one that is neither retired nor holds final verification
     * evidence. Only such a Run is given up with `workflow retire --status abandoned`; an ended Run of an earlier
     * revision leaves the current Contract revision without one.
     */
    public static function hasOpenRun(string $rootPath, string $taskId): bool
    {
        return self::openRunId($rootPath, $taskId) !== null;
    }

    /** The id of the task's open governed Run ({@see self::hasOpenRun()}), or null. */
    public static function openRunId(string $rootPath, string $taskId): ?string
    {
        $run = (new GovernedRunStore($rootPath))->find($taskId);

        return $run !== null && !self::runEnded($rootPath, $run) ? $run->runId : null;
    }

    /**
     * Whether task validity is asked for this Contract revision, and with which Run: null when it is not asked,
     * true when an open Run is given up by retiring it, false when only Contract steps give the task up.
     *
     * - A retired Contract revision is not asked.
     * - A Run that ended (retired, or holding the final verification evidence close records) under this revision
     *   ends the question: the task was given up or closed. An ended Run of an earlier revision counts as no Run.
     * - An approved revision is asked. A candidate or rejected revision is asked only without an open Run and when
     *   it is a step of giving up an approved revision ({@see self::givesUpApprovedRevision()}).
     */
    public static function askedWithOpenRun(string $rootPath, TaskContract $contract, ?GovernedRun $run): ?bool
    {
        if ($contract->isRetired()) {
            return null;
        }
        $open = $run !== null && !self::runEnded($rootPath, $run);
        if ($run !== null && !$open && $run->contractRevision === $contract->revision) {
            return null;
        }
        if ($contract->status !== TaskContract::APPROVED && ($open || !self::givesUpApprovedRevision($rootPath, $contract))) {
            return null;
        }

        return $open;
    }

    /**
     * The authoritative rule for whether a governed Run ended: it is retired, or holds its own final verification
     * evidence, which `workflow retire` refuses to retire. TaskContractStore::runStillOpenFor() reuses it.
     */
    public static function runEnded(string $rootPath, GovernedRun $run): bool
    {
        return (new RunRetirementStore($rootPath))->findForRun($run) !== null
            || (new RunVerificationReceiptStore($rootPath))->find($run->taskId)?->runId === $run->runId;
    }

    /**
     * Before a Contract exists: CARD_DROPPED or CARD_MISSING when the task id is a card id of a configured board
     * whose card is archived as dropped or is neither on the board nor archived, else null. `quick` refuses then,
     * because the Contract it would approve would stop at this decision at once. A disposition agent-kanban cannot
     * read throws.
     */
    public static function unlistedCardCode(string $rootPath, string $taskId, ?BoardRootSnapshot $board = null): ?string
    {
        $boardRoot = BoardRootSnapshot::resolve($rootPath, $board);
        $resolver = new BoardContextResolver();
        $cardId = CardId::tryFromString($taskId);
        if ($cardId === null || $resolver->resolveOptional($boardRoot) === null) {
            return null;
        }
        foreach ($resolver->resolveAll($boardRoot) as $context) {
            if ($context->config->projectPrefix !== $cardId->prefix || $context->repository->exists($cardId)) {
                continue;
            }
            if ($context->repository->archivedDisposition($cardId) === ArchiveDisposition::DROPPED) {
                return self::CARD_DROPPED;
            }

            return $context->repository->findArchived($cardId) === null ? self::CARD_MISSING : null;
        }

        return null;
    }

    /**
     * Whether the task began before the project had a board for its card id and Loop never saw such a card since: then
     * a board without the card raises no question. Every other task, also one without a record, still asks.
     */
    public static function startedWithoutBoard(string $rootPath, string $taskId): bool
    {
        return (new BoardCardLinkStore($rootPath))->state($taskId) === BoardCardLinkStore::NO_BOARD;
    }

    /**
     * What to say when no configured board takes the card id of a task whose card Loop saw before, else null. The
     * caller asks only when it found no such board. It is a board that cannot be read, not a task without a board:
     * whether the board still wants the task is unknown.
     */
    public static function linkedBoardGone(string $rootPath, string $taskId): ?string
    {
        if (CardId::tryFromString($taskId) === null || (new BoardCardLinkStore($rootPath))->state($taskId) !== BoardCardLinkStore::LINKED) {
            return null;
        }

        return sprintf('The board that held card %s is not configured any more. Restore its configuration and cards, so that agent-loop can read what the board says about the task. If it was removed on purpose, ask the developer what becomes of the task.', $taskId);
    }

    /**
     * Why candidate `$contract` is only a step of giving the task up, or null: the task-validity code of its unlisted
     * card (CARD_DROPPED, CARD_MISSING) while the candidate follows an approved revision and no Run is open
     * ({@see self::askedWithOpenRun()}). Fails closed (#1482): a card agent-kanban cannot read yields
     * `board.unreadable: <read error>`, so approval and a change request are refused until the board can be read.
     * The card is read first, so a task whose card is listed never reads its Run.
     */
    public static function candidateGiveUpCode(string $rootPath, TaskContract $contract, ?BoardRootSnapshot $board = null): ?string
    {
        $archive = null;
        $pausedBy = null;
        try {
            $code = self::unlistedCardCode($rootPath, $contract->taskId, $board);
            // Who archived the card, and how, decides the code while a Run is open (#1406).
            $archive = $code === self::CARD_MISSING ? null : BoardArchiveSettlement::archive($rootPath, $contract->taskId, $board);
            $listed = $code === null && $archive === null ? BoardRunSync::listedCard($rootPath, $contract->taskId, $board) : null;
            $pausedBy = $listed === null ? null : BoardRunSync::pausedBy($listed['card']);
            if ($code === self::CARD_MISSING && self::startedWithoutBoard($rootPath, $contract->taskId)) {
                $code = null;
            } elseif ($code === null && $archive === null && $listed === null && ($gone = self::linkedBoardGone($rootPath, $contract->taskId)) !== null) {
                $code = self::BOARD_UNREADABLE . ': ' . $gone;
            }
        } catch (Throwable $exception) {
            $code = self::BOARD_UNREADABLE . ': ' . $exception->getMessage();
        }
        if ($code === null && $archive === null && $pausedBy === null) {
            return null;
        }
        $asked = self::askedWithOpenRun($rootPath, $contract, (new GovernedRunStore($rootPath))->find($contract->taskId));
        if ($asked === null) {
            return null;
        }
        if ($pausedBy !== null) {
            // A card a named human moved out of work pauses only a Run that is open (#1406).
            return $asked ? self::CARD_PAUSED : null;
        }
        if ($asked && $archive !== null && $archive['disposition'] !== null && $archive['archived_by'] !== null) {
            return self::CARD_ARCHIVED_BY_HUMAN;
        }
        if ($code !== null) {
            return $code;
        }

        // A card archived otherwise than as dropped raises no question without an open Run.
        return $asked ? self::CARD_ARCHIVED_UNATTRIBUTED : null;
    }

    /**
     * The owner-side task-validity guard for every Loop-owned writer that prepares, records or closes work for an
     * approved Contract (#1483): it refuses, before the writer writes anything, while {@see self::candidateGiveUpCode()}
     * says the board no longer wants the task. A closed or retired Run stays unquestioned, and giving the task up
     * (`workflow retire`) never passes through here. A board that cannot be read refuses too (fail closed, #1482).
     * Writers call it themselves, so a new entry point cannot skip it; remote issue validity stays a front-door check.
     */
    public static function assertStillWanted(string $rootPath, TaskContract $contract, string $action): void
    {
        $code = self::candidateGiveUpCode($rootPath, $contract);
        if ($code === null) {
            (new BoardCardLinkStore($rootPath))->recordCard($contract->taskId);

            return;
        }
        if (str_starts_with($code, self::BOARD_UNREADABLE)) {
            throw new RuntimeException(sprintf(
                '%s refused (%s): the board card of %s could not be read, so whether the board still wants the task is unknown; nothing was written. Repair the board and try again.',
                $action,
                $code,
                $contract->taskId,
            ));
        }

        if ($code === self::CARD_PAUSED) {
            throw new RuntimeException(sprintf(
                '%s refused (%s): a named human moved the board card of %s out of work, which pauses the task; nothing was written. Move the card on to continue, or give the task up as agent-loop workflow status %s names.',
                $action,
                $code,
                $contract->taskId,
                $contract->taskId,
            ));
        }
        if ($code === self::CARD_ARCHIVED_BY_HUMAN) {
            throw new RuntimeException(sprintf(
                '%s refused (%s): a named human archived the board card of %s, which ends the task; nothing was written. agent-loop finish %s retires the Run as the board decided.',
                $action,
                $code,
                $contract->taskId,
                $contract->taskId,
            ));
        }

        throw new RuntimeException(sprintf(
            '%s refused (%s): the board no longer wants %s (task validity); nothing was written. Restore or recreate the card, or give the task up as agent-loop workflow status %s names.',
            $action,
            $code,
            $contract->taskId,
            $contract->taskId,
        ));
    }

    public static function restoreCommand(string $cardId, string $boardSelector): string
    {
        return 'agent-loop board card restore ' . $cardId . $boardSelector;
    }

    /**
     * ` --board=<key>` for {@see self::boardKey()}, else ''.
     */
    public static function boardSelector(string $rootPath, string $taskId, ?BoardRootSnapshot $board = null): string
    {
        $key = self::boardKey($rootPath, $taskId, $board);

        return $key === null ? '' : ' --board=' . escapeshellarg($key);
    }

    /**
     * The key of the task's board when it is not the one agent-kanban resolves by default, else null (also when the
     * task id is no card id or no board resolves).
     */
    public static function boardKey(string $rootPath, string $taskId, ?BoardRootSnapshot $board = null): ?string
    {
        $cardId = CardId::tryFromString($taskId);
        if ($cardId === null) {
            return null;
        }

        try {
            $boardRoot = BoardRootSnapshot::resolve($rootPath, $board);
            $resolver = new BoardContextResolver();
            $default = $resolver->resolveOptional($boardRoot);
            if ($default === null || $default->config->projectPrefix === $cardId->prefix) {
                return null;
            }
            foreach ($resolver->resolveAll($boardRoot) as $key => $context) {
                if ($context->config->projectPrefix === $cardId->prefix) {
                    return (string) $key;
                }
            }
        } catch (Throwable) {
            // The manifest reports an unreadable board; the command then names no board.
        }

        return null;
    }

    private static function cardBoard(string $boardRoot, CardId $cardId): ?BoardContext
    {
        foreach ((new BoardContextResolver())->resolveAll($boardRoot) as $context) {
            if ($context->config->projectPrefix === $cardId->prefix && $context->repository->exists($cardId)) {
                return $context;
            }
        }

        return null;
    }

    private static function giveUp(string $taskId, ?string $openRunId, int $revision, string $contractStatus): string
    {
        $commands = self::giveUpCommands($taskId, $openRunId, $revision, $contractStatus);

        return count($commands) === 1
            ? sprintf('give the task up (%s).', $commands[0])
            : sprintf(
                'give the task up: no governed Run exists to retire, only a rejected revision can be retired and only a '
                . 'candidate revision rejected, so run %s.',
                implode(', then ', $commands),
            );
    }

    /** @return array{code: string, owner: string, message: string} */
    private static function disagreement(string $code, string $message): array
    {
        return ['code' => $code, 'owner' => 'agent-kanban', 'message' => $message];
    }
}
