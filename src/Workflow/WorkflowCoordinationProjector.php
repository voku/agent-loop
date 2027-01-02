<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use JsonException;
use RuntimeException;
use Throwable;
use voku\AgentKanban\Domain\Card;
use voku\AgentKanban\Repository\BoardContextResolver;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\MapReadinessObservation;
use voku\AgentLoop\Run\RunManifest;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunPolicyEvaluation;
use voku\AgentLoop\Run\RunPolicyEvaluator;
use voku\AgentSession\Session;
use voku\AgentSession\SessionStore;

/**
 * The read-only, workspace-wide coordination view behind `workflow status --all` (#1406).
 *
 * It lists every task an owner knows of (Contracts, Runs, Sessions, board cards) and groups it by the canonical next
 * action that `workflow status <task-id>` already computes. It adds facts a developer needs to coordinate several
 * agents (claims, Sessions, the pending decision) but no authority: nothing here claims, takes over, retires or
 * approves. Whether a host or agent process is running is not observable from owner state, so the view says
 * "unknown" instead of reading an open Session, a live claim or a recent commit as a running agent.
 */
final readonly class WorkflowCoordinationProjector
{
    public const string HUMAN_DECISION = 'human_decision';
    public const string RUNNABLE_OR_REPAIRABLE = 'runnable_or_repairable';
    public const string BLOCKED = 'blocked';
    public const string COMPLETED = 'completed';
    public const string UNKNOWN = 'unknown';

    /** @var list<string> */
    public const array GROUPS = [self::HUMAN_DECISION, self::RUNNABLE_OR_REPAIRABLE, self::BLOCKED, self::COMPLETED, self::UNKNOWN];

    /**
     * @param (Closure(): ?string)|null $headCommitReader reads the checkout's HEAD; defaults to asking git. A test
     *        passes its own to count the reads.
     * @param (Closure(): string)|null $boardRootResolver walks the board tree and resolves its root; defaults to
     *        {@see ProjectLayout::boardRoot()}. A test passes its own to count the walks of one view.
     */
    public function __construct(
        private string $rootPath,
        private ?Closure $headCommitReader = null,
        private ?Closure $boardRootResolver = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function project(DateTimeImmutable $now): array
    {
        return MapReadinessObservation::during($this->rootPath, fn (): array => $this->view($now));
    }

    /** @return array<string, mixed> */
    private function view(DateTimeImmutable $now): array
    {
        $unreadable = [];
        $layout = new ProjectLayout($this->rootPath);
        // One board-tree walk for this whole view: its own board read and every pending decision's validity and
        // presentation reads (voku/agent-ui#256). The snapshot lives only for this call: the next view walks again,
        // and no writer receives it. A refused tree is not kept, so each later read refuses it again.
        $board = new BoardRootSnapshot($this->rootPath, $this->boardRootResolver);

        $contractReader = function () use ($layout, &$unreadable): array {
            return $this->contractTaskIds($layout->contractsRoot(), $unreadable);
        };
        $contractTasks = $this->read('contracts', $unreadable, $contractReader);
        $runTasks = $this->read('runs', $unreadable, fn (): array => (new GovernedRunStore($this->rootPath))->taskIds());
        /** @var array<string, list<Session>> $sessionsByTask */
        $sessionsByTask = [];
        // One broken Session, or one of a schema version this agent-session does not read, must not hide the others
        // or the tasks they name (#1689).
        $sessionReader = static function () use ($layout, &$unreadable): array {
            $listing = (new SessionStore())->listing($layout->sessionsRoot());
            foreach ($listing->unreadable as $broken) {
                $unreadable[] = ['source' => 'sessions', 'error' => self::text($broken->id . ': ' . $broken->reason)];
            }
            foreach ($listing->unsupported as $unsupported) {
                $unreadable[] = ['source' => 'sessions', 'error' => self::text($unsupported->declaredVersion === null
                    ? $unsupported->id . ': declares no schema version this agent-session reads'
                    : sprintf('%s: schema version %s is not one this agent-session reads', $unsupported->id, $unsupported->declaredVersion))];
            }

            return $listing->sessions;
        };
        foreach ($this->read('sessions', $unreadable, $sessionReader) as $session) {
            $sessionsByTask[$session->taskId][] = $session;
        }
        /** @var array<string, Card> $cards */
        $cards = [];
        /** @var array<string, string> $cardBoards the board key of each card in $cards */
        $cardBoards = [];
        /** @var array<string, string> $failedCardIds card id => why its file did not parse */
        $failedCardIds = [];
        // A plain closure: an arrow function would capture $unreadable by value and drop the card failures.
        $boardReader = function () use ($board, &$unreadable, &$failedCardIds): array {
            return $this->boardCards($board->boardRoot(), $unreadable, $failedCardIds);
        };
        foreach ($this->read('board', $unreadable, $boardReader) as [$boardKey, $card]) {
            $cardId = $card->id->toString();
            if (isset($cardBoards[$cardId])) {
                // Two boards hold the same id: the last board is shown, and the collision is reported, not hidden (#1689).
                $unreadable[] = ['source' => 'board', 'error' => self::text(sprintf(
                    'Card id %s exists on boards %s and %s; the task shows the card from %s.',
                    $cardId,
                    $cardBoards[$cardId],
                    $boardKey,
                    $boardKey,
                ))];
            }
            $cards[$cardId] = $card;
            $cardBoards[$cardId] = $boardKey;
        }

        // A card file that failed to parse still names a task: it is listed as unknown, not dropped (#1689).
        $taskIds = array_values(array_unique([...$contractTasks, ...$runTasks, ...array_keys($sessionsByTask), ...array_keys($cards), ...array_keys($failedCardIds)]));
        // Only a task that no other owner source knows is unknown for its card alone; one with a Contract or Run keeps its own state.
        $cardOnlyFailures = array_diff_key($failedCardIds, array_flip([...$contractTasks, ...$runTasks]), $sessionsByTask, $cards);
        $taskIds = array_map('strval', $taskIds);
        sort($taskIds, SORT_STRING);

        $groups = array_fill_keys(self::GROUPS, []);
        $decisions = new WorkflowHumanDecisionProjector($this->rootPath, $this->headCommitOnce(), $board);
        foreach ($this->manifests($taskIds) as $taskId => $manifest) {
            // PHP turns a digits-only array key into an int; the task id is always a string (#1406).
            $taskId = (string) $taskId;
            $entry = [
                'task_id' => $taskId,
                'title' => isset($cards[$taskId]) ? self::text($cards[$taskId]->title) : null,
                'run_id' => null,
                'contract_revision' => null,
                'board' => $this->board($cards[$taskId] ?? null),
                'claim' => $this->claim($cards[$taskId] ?? null, $now),
                'sessions' => $this->sessions($sessionsByTask[$taskId] ?? []),
                'state' => null,
                'next_action_kind' => null,
                'next_action' => null,
                'next_action_invocation' => null,
                'blockers' => [],
                'human_decision' => null,
                'disagreements' => [],
                'error' => null,
            ];
            if (!$manifest instanceof RunManifest) {
                $entry['error'] = self::text($manifest);
                $groups[self::UNKNOWN][] = self::encodable($entry);
                continue;
            }
            if (isset($cardOnlyFailures[$taskId])) {
                $entry['error'] = self::text('The card of this task could not be read: ' . $cardOnlyFailures[$taskId]);
                $groups[self::UNKNOWN][] = self::encodable($entry);
                continue;
            }

            $policy = (new RunPolicyEvaluator())->evaluateManifest($manifest);
            $group = self::group($policy);
            $contract = $manifest->references['contract'] ?? null;
            // A task without a card on the board, such as an archived one, is still named by what it was to do.
            $entry['title'] ??= is_array($contract) && is_string($contract['goal'] ?? null) ? self::text($contract['goal']) : null;
            $entry['run_id'] = $manifest->runId;
            $entry['contract_revision'] = is_array($contract) && is_int($contract['revision'] ?? null) ? $contract['revision'] : null;
            $entry['state'] = $policy->state;
            $entry['next_action_kind'] = $policy->nextActionKind;
            $entry['next_action'] = $policy->nextAction;
            $entry['next_action_invocation'] = $policy->nextActionInvocation?->toArray();
            $entry['blockers'] = $policy->blockers;
            $entry['disagreements'] = $manifest->disagreements;
            if ($group === self::HUMAN_DECISION) {
                try {
                    // The owner's whole decision: subject, card and the brief a host explains it from, never a summary of its own.
                    $entry['human_decision'] = $decisions->projectManifest($manifest);
                } catch (Throwable $exception) {
                    // A decision that cannot be presented exactly is unknown, never a guessed subject.
                    $entry['error'] = 'The pending decision could not be read: ' . self::text($exception->getMessage());
                    $group = self::UNKNOWN;
                }
            }
            $isolated = self::encodable($entry);
            $groups[$isolated === $entry ? $group : self::UNKNOWN][] = $isolated;
        }

        return [
            'schema_version' => '1.0',
            'command' => 'workflow status',
            'scope' => 'project',
            'observed_at' => $now->format(DateTimeInterface::ATOM),
            'host_runtime' => 'unknown',
            'workspace_attribution' => 'unknown',
            'note' => 'Advisory coordination view; it grants no authority. The question of a decision is not enough to ask a human from: read its brief with `workflow status <task-id>` first. Whether an agent is running, and in which checkout, is not observable from owner state. A live claim or an open Session is not proof of a running agent, and an expired claim is not proof that it stopped.',
            'counts' => array_map('count', $groups),
            'groups' => $groups,
            'unreadable_sources' => $unreadable,
        ];
    }

    /**
     * One HEAD snapshot per view (voku/agent-ui#256). Every pending Contract approval names the checkout's HEAD.
     * Asking git once per approval started one subprocess per task. On a workspace with hundreds of pending
     * approvals, that was a sixth of the view's time. Another process can still move HEAD while the view is
     * built: every approval in one view then names the HEAD read at its first approval, as the view is one
     * snapshot, and the next view reads HEAD again.
     *
     * @return Closure(): ?string
     */
    private function headCommitOnce(): Closure
    {
        $reader = $this->headCommitReader ?? fn (): ?string => GitWorkTree::headCommit($this->rootPath);
        $read = false;
        $head = null;

        return static function () use ($reader, &$read, &$head): ?string {
            if (!$read) {
                $head = $reader();
                $read = true;
            }

            return $head;
        };
    }

    /** The coordination group of a task, derived only from the policy that `workflow status <task-id>` reports. */
    public static function group(RunPolicyEvaluation $policy): string
    {
        if ($policy->nextActionKind === RunPolicyEvaluation::KIND_DECISION_REQUIRED) {
            return self::HUMAN_DECISION;
        }

        return match ($policy->state) {
            'complete', 'retired' => self::COMPLETED,
            'blocked' => self::BLOCKED,
            'incomplete', 'experiment', 'ready_to_close' => self::RUNNABLE_OR_REPAIRABLE,
            default => self::UNKNOWN,
        };
    }

    /**
     * One manifest per task, or the reason a task could not be projected. A batch shares one read snapshot; if any
     * task fails it, every task is projected on its own so one unreadable task cannot hide the others.
     *
     * @param list<string> $taskIds
     * @return array<array-key, RunManifest|string> keyed by task id; a digits-only id becomes an int key
     */
    public function manifests(array $taskIds): array
    {
        $valid = [];
        $results = [];
        foreach ($taskIds as $taskId) {
            try {
                $valid[] = (new WorkflowTaskId($taskId))->value;
                $results[$taskId] = '';
            } catch (Throwable $exception) {
                $results[$taskId] = $exception->getMessage();
            }
        }

        $projector = new RunManifestProjector($this->rootPath);
        try {
            foreach ($projector->projectMany($valid) as $manifest) {
                $results[$manifest->taskId] = $manifest;
            }
        } catch (Throwable) {
            foreach ($valid as $taskId) {
                try {
                    $results[$taskId] = $projector->project($taskId);
                } catch (Throwable $exception) {
                    $results[$taskId] = $exception->getMessage();
                }
            }
        }

        return $results;
    }

    /**
     * The items of one owner source. A source that cannot be read contributes no items, and its failure is recorded
     * in $unreadable, which the view reports as unreadable_sources: the failure is shown, not swallowed.
     *
     * @template T
     * @param list<array{source: string, error: string}> $unreadable
     * @param callable(): list<T> $reader
     * @return list<T>
     */
    private function read(string $source, array &$unreadable, callable $reader): array
    {
        $items = [];
        try {
            $items = $reader();
        } catch (Throwable $exception) {
            $unreadable[] = ['source' => $source, 'error' => self::text($exception->getMessage())];
        }

        return $items;
    }

    /**
     * @SuppressWarnings("PHPMD.StaticAccess")
     * @param list<array{source: string, error: string}> $unreadable
     * @param array<string, string> $failedCardIds card id => failure message
     * @return list<array{0: string, 1: Card}> each card with the key of its board
     */
    private function boardCards(string $boardRoot, array &$unreadable, array &$failedCardIds): array
    {
        $resolver = new BoardContextResolver();
        if ($resolver->resolveOptionalWithProvenance($boardRoot) === null) {
            return [];
        }
        // Every configured board, as the manifest reads a card on a second board (#1408).
        $cards = [];
        foreach ($resolver->resolveAll($boardRoot) as $boardKey => $context) {
            $source = 'board:' . $boardKey;
            try {
                $result = $context->repository->loadAllLenient();
            } catch (Throwable $exception) {
                $unreadable[] = ['source' => $source, 'error' => self::text($exception->getMessage())];
                continue;
            }
            foreach ($result->failures as $failure) {
                $unreadable[] = ['source' => $source, 'error' => self::text($failure->file . ': ' . $failure->message)];
                // agent-kanban names the card of a file it cannot parse when the file name is a card id; one it cannot
                // name, or a card id that is no task id, names no task.
                $failedId = $failure->cardId;
                if ($failedId !== null && WorkflowTaskId::isValid($failedId)) {
                    $failedCardIds[$failedId] = self::text($failure->message);
                }
            }
            foreach ($result->cards->all() as $card) {
                $cards[] = [(string) $boardKey, $card];
            }
        }

        return $cards;
    }

    /**
     * @param list<array{source: string, error: string}> $unreadable
     * @return list<string> task ids with a Contract directory
     */
    private function contractTaskIds(string $root, array &$unreadable): array
    {
        $entries = (new ContractDirectoryScan())->directoryNames($root, 'Cannot read the Contract directory ' . $root . '.');
        $taskIds = [];
        foreach ($entries as $entry) {
            if (!mb_check_encoding($entry, 'UTF-8')) {
                // Such a name is no task id and cannot be shown as JSON; list it escaped instead of failing the view.
                $unreadable[] = ['source' => 'contracts', 'error' => 'Contract directory name is not valid UTF-8: ' . self::text($entry)];
                continue;
            }
            $taskIds[] = $entry;
        }

        return $taskIds;
    }

    /** @return array{card_id: string, lane: string, revision: string}|null */
    private function board(?Card $card): ?array
    {
        return $card === null ? null : [
            'card_id' => $card->id->toString(),
            'lane' => $card->lane->toString(),
            'revision' => $card->revision->toString(),
        ];
    }

    /** @return array{actor: string, claimed_at: string, expires_at: string|null, revision_at_claim: string, expired: bool}|null */
    private function claim(?Card $card, DateTimeImmutable $now): ?array
    {
        $claim = $card?->claim;

        return $claim === null ? null : [
            'actor' => self::text($claim->actor),
            'claimed_at' => $claim->claimedAt->format(DateTimeInterface::ATOM),
            'expires_at' => $claim->expiresAt?->format(DateTimeInterface::ATOM),
            'revision_at_claim' => $claim->revisionAtClaim->toString(),
            'expired' => $claim->isExpired($now),
        ];
    }

    /**
     * @param list<Session> $sessions
     * @return list<array{session_id: string, status: string, ephemeral: bool, claimed_by: string|null, updated_at: string}>
     */
    private function sessions(array $sessions): array
    {
        $rows = array_map(static fn (Session $session): array => [
            'session_id' => $session->id,
            'status' => $session->status->value,
            'ephemeral' => $session->ephemeral,
            'claimed_by' => $session->claimedBy === null ? null : self::text($session->claimedBy),
            'updated_at' => $session->updatedAt,
        ], $sessions);
        usort($rows, static fn (array $a, array $b): int => strcmp($a['session_id'], $b['session_id']));

        return $rows;
    }

    /**
     * The entry unchanged when it encodes as JSON; otherwise an unknown entry with only its identity and an escaped
     * error, so owner text with invalid bytes in one task cannot fail the view for every task.
     *
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private static function encodable(array $entry): array
    {
        try {
            json_encode($entry, JSON_THROW_ON_ERROR);

            return $entry;
        } catch (JsonException $exception) {
            $isolated = $entry;
            foreach (['run_id', 'contract_revision', 'state', 'next_action_kind', 'next_action', 'next_action_invocation', 'human_decision'] as $field) {
                $isolated[$field] = null;
            }
            $isolated['blockers'] = [];
            $isolated['disagreements'] = [];
            foreach (['board', 'claim', 'sessions'] as $field) {
                if (json_encode($isolated[$field] ?? null) === false) {
                    $isolated[$field] = $field === 'sessions' ? [] : null;
                }
            }
            $isolated['error'] = 'Owner text for this task is not valid UTF-8 (' . $exception->getMessage() . '); run agent-loop workflow status '
                . self::text(is_scalar($entry['task_id'] ?? null) ? (string) $entry['task_id'] : '') . ' for the owner\'s own error. '
                . self::text(is_string($entry['next_action'] ?? null) ? $entry['next_action'] : (is_string($entry['error'] ?? null) ? $entry['error'] : ''));

            return $isolated;
        }
    }

    /** Owner text as valid UTF-8: invalid bytes are shown as \xNN, so one stray byte cannot fail the whole view. */
    private static function text(string $value): string
    {
        if (mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        return (string) preg_replace_callback(
            '/[\x80-\xFF]/',
            static fn (array $byte): string => sprintf('\\x%02X', ord($byte[0])),
            $value,
        );
    }
}
