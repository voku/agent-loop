<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Throwable;
use voku\AgentKanban\Domain\ArchiveDisposition;
use voku\AgentKanban\Domain\CardCollection;
use voku\AgentKanban\Domain\CardId;
use voku\AgentKanban\ExternalIssue\DriftKind;
use voku\AgentKanban\ExternalIssue\ExternalIssueComparator;
use voku\AgentKanban\ExternalIssue\ExternalIssueProvider;
use voku\AgentKanban\Repository\BoardContext;
use voku\AgentKanban\Repository\BoardContextResolver;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunManifest;

/**
 * Whether the board still wants the work an approved Contract names (#1478, "task validity").
 *
 * The linked card is the card whose id is the task id. Its state is read only through agent-kanban's typed
 * repository API (exists, findArchived, archivedDisposition) and, when an embedding host injects one, an
 * agent-kanban {@see ExternalIssueProvider} compared through {@see ExternalIssueComparator}. Loop configures no
 * provider itself, so the CLI never reaches a network. Each outcome is a disagreement that routes to a human
 * decision; Loop restores, recreates and retires nothing on its own.
 */
final readonly class TaskValidity
{
    /** The linked card is archived with the disposition `dropped`. */
    public const string CARD_DROPPED = 'board.task_card_dropped';

    /** The task id is a card id of a configured board, but that card is neither on the board nor archived. */
    public const string CARD_MISSING = 'board.task_card_missing';

    /** The host's external issue provider no longer reports the linked card's issue as active. */
    public const string ISSUE_INACTIVE_REMOTELY = 'board.task_issue_inactive_remotely';

    /** The host's external issue provider failed, so the issue is not known to be active (fail closed). */
    public const string ISSUE_PROVIDER_FAILED = 'board.task_issue_provider_failed';

    /** Every code that stops enter and finish at a human decision. */
    public const array CODES = [self::CARD_DROPPED, self::CARD_MISSING, self::ISSUE_INACTIVE_REMOTELY, self::ISSUE_PROVIDER_FAILED];

    /**
     * @param ExternalIssueProvider $provider agent-kanban's ExternalIssueComparator matches a card without an
     *        explicit External issue reference by its card id, so the provider's active issues for $query must
     *        include the task's card id (or the card must name its issue); otherwise the task blocks as no longer
     *        active remotely.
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
     * The disagreement for a linked card that is no longer on its board, or null when today's behaviour stands:
     * a card archived as completed or without a disposition is not questioned. A disposition agent-kanban cannot
     * read throws, so the caller reports the board as unreadable.
     *
     * @return array{code: string, owner: string, message: string}|null
     */
    public static function unlistedCard(BoardContext $context, CardId $cardId, string $boardSelector, bool $hasRun, int $revision): ?array
    {
        $taskId = $cardId->toString();
        if ($context->repository->archivedDisposition($cardId) === ArchiveDisposition::DROPPED) {
            return self::disagreement(self::CARD_DROPPED, sprintf(
                'Board card %s is archived with disposition `%s`: the work this approved Contract names was abandoned on '
                . 'the board. agent-loop prepares, continues and closes nothing for it until a human decides: restore '
                . 'the card to continue (%s), or %s',
                $taskId,
                ArchiveDisposition::DROPPED->value,
                self::restoreCommand($taskId, $boardSelector),
                self::giveUp($taskId, $hasRun, $revision),
            ));
        }
        if ($context->repository->findArchived($cardId) !== null) {
            return null;
        }

        return self::disagreement(self::CARD_MISSING, sprintf(
            'Board card %s is neither on its board nor archived, although this approved Contract names it. agent-loop '
            . 'prepares, continues and closes nothing for it until a human decides: recreate the card through '
            . 'agent-kanban to continue, or %s',
            $taskId,
            self::giveUp($taskId, $hasRun, $revision),
        ));
    }

    /**
     * Asks the injected provider whether the active linked card's issue is still active. Only enter and finish
     * call this, each at most once per command, so no read-only projection reaches the provider. A provider that
     * fails blocks (fail closed).
     *
     * @return array{code: string, owner: string, message: string}|null
     */
    public function remote(RunManifest $manifest): ?array
    {
        $revision = $manifest->references['contract']['revision'] ?? null;
        if (
            ($manifest->references['contract']['state'] ?? null) !== TaskContract::APPROVED
            || ($manifest->references['board']['state'] ?? null) !== 'linked'
            || in_array($manifest->state, ['complete', 'retired'], true)
            || !is_int($revision)
        ) {
            return null;
        }
        // The projection just read this card as linked, so the board resolves and the task id is a card id.
        $taskId = $manifest->taskId;
        $cardId = CardId::fromString($taskId);
        $context = self::cardBoard((new ProjectLayout($this->rootPath))->boardRoot(), $cardId);
        if ($context === null) {
            return null;
        }
        $card = $context->repository->load($cardId);
        $giveUp = self::giveUp($taskId, (new GovernedRunStore($this->rootPath))->find($taskId) !== null, $revision);

        try {
            $system = $this->provider->systemName();
            $issues = $this->provider->fetchActiveIssues($this->query);
        } catch (Throwable $exception) {
            // Only the failure kind is reported: a client's exception message may carry a credentialed URL.
            return self::disagreement(self::ISSUE_PROVIDER_FAILED, sprintf(
                'The external issue provider %s failed (%s) while agent-loop checked whether the issue of board card %s '
                . 'is still active. Without its answer agent-loop prepares, continues and closes nothing for the task '
                . '(fail closed). A human decides: run the command again once the provider answers, or %s',
                InitConfigLoader::untrustedValue($this->provider::class),
                InitConfigLoader::untrustedValue($exception::class),
                $taskId,
                $giveUp,
            ));
        }

        $drift = (new ExternalIssueComparator())->compare(CardCollection::fromArray([$card]), $issues, $context->config, $system);
        foreach ($drift->entries as $entry) {
            if ($entry->kind === DriftKind::NoLongerActiveRemotely && $entry->cardId === $taskId) {
                return self::disagreement(self::ISSUE_INACTIVE_REMOTELY, sprintf(
                    'Board card %s is active, but its %s issue %s is no longer active remotely: the work this approved '
                    . 'Contract names may no longer be wanted. agent-loop prepares, continues and closes nothing for it '
                    . 'until a human decides: reactivate the issue (or remove the card\'s issue reference) to continue, or %s',
                    $taskId,
                    InitConfigLoader::untrustedValue($system),
                    InitConfigLoader::untrustedValue($entry->externalKey),
                    $giveUp,
                ));
            }
        }

        return null;
    }

    /**
     * The commands that give the task up, in order, each executable as printed once its placeholders are filled.
     * A governed Run is retired directly. Without one only a rejected Contract revision can be retired, and only a
     * candidate revision can be rejected, so the approved revision is first superseded by a candidate.
     *
     * @return list<string>
     */
    public static function giveUpCommands(string $taskId, bool $hasRun, int $revision): array
    {
        if ($hasRun) {
            return ['agent-loop workflow retire ' . $taskId . ' --status abandoned --reason <reason> --by <named-human>'];
        }
        $candidate = $revision + 1;

        return [
            'agent-loop workflow plan ' . $taskId . ' --by <named-human> --supersede --file <path> --goal <text> --validation <command>',
            'agent-loop workflow reject ' . $taskId . ' --revision ' . $candidate . ' --by <named-human> --reason <reason>',
            'agent-loop workflow retire ' . $taskId . ' --revision ' . $candidate . ' --status abandoned --reason <reason> --by <named-human>',
        ];
    }

    public static function restoreCommand(string $taskId, string $boardSelector): string
    {
        return 'agent-loop board card restore ' . $taskId . $boardSelector;
    }

    /**
     * ` --board=<key>` when the task's card belongs to a board other than the one agent-kanban resolves by default,
     * else '' (also when the task id is no card id or no board resolves).
     */
    public static function boardSelector(string $rootPath, string $taskId): string
    {
        try {
            $cardId = CardId::fromString($taskId);
            $boardRoot = (new ProjectLayout($rootPath))->boardRoot();
            $resolver = new BoardContextResolver();
            $default = $resolver->resolveOptional($boardRoot);
            if ($default === null || $default->config->projectPrefix === $cardId->prefix) {
                return '';
            }
            foreach ($resolver->resolveAll($boardRoot) as $key => $context) {
                if ($context->config->projectPrefix === $cardId->prefix) {
                    return ' --board=' . escapeshellarg((string) $key);
                }
            }
        } catch (Throwable) {
            // The manifest reports an unreadable board; the command then names no board.
        }

        return '';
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

    private static function giveUp(string $taskId, bool $hasRun, int $revision): string
    {
        $commands = self::giveUpCommands($taskId, $hasRun, $revision);

        return count($commands) === 1
            ? sprintf('give the task up (%s).', $commands[0])
            : sprintf(
                'give the task up: no governed Run exists to retire, and only a candidate revision can be rejected, so run %s.',
                implode(', then ', $commands),
            );
    }

    /** @return array{code: string, owner: string, message: string} */
    private static function disagreement(string $code, string $message): array
    {
        return ['code' => $code, 'owner' => 'agent-kanban', 'message' => $message];
    }
}
