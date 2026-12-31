<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use DateTimeImmutable;
use Throwable;
use voku\AgentKanban\Domain\CardId;
use voku\AgentKanban\Domain\CardMove;
use voku\AgentKanban\Domain\CardRevision;
use voku\AgentKanban\Domain\Lane;
use voku\AgentKanban\Repository\BoardContextResolver;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\CanonicalJson;
use voku\AgentLoop\Run\ClosedRunRecord;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunManifest;
use voku\AgentLoop\Run\RunManifestProjector;

/**
 * Brings the whole board in line with the workflow at once, where enter, finish and close do it for one task.
 *
 * It adds no rule of its own. Every difference is one the manifest of its task already reports, and that report says
 * who settles it: one that names a repair is settled the way that command settles it, and every other one is a
 * conflict, because a person moved or archived the card, holds it, or has to say what they want. A conflict is
 * listed and never touched.
 *
 * @phpstan-type SyncStep array{task_id: string, title: string|null, action: self::START|self::COMPLETE|self::END_RUN, code: string, from: string|null, to: string|null, archives: bool, run_id: string|null, run_status: string|null, decided_by: string|null, card_revision: string|null}
 * @phpstan-type SyncConflict array{task_id: string, title: string|null, code: string, lane: string|null, needs_decision: bool, summary: string, message: string}
 * @phpstan-type SyncResult array{task_id: string, status: 'done'|'unchanged'|'refused', lane: string|null, message: string|null}
 */
final readonly class BoardSync
{
    /** The card waits while its Run is open: it goes to the active lane. */
    public const string START = 'start';
    /** The Run is closed and its card is not completed: it goes to the completed state of the board. */
    public const string COMPLETE = 'complete';
    /** A named human archived the card while its Run is open: the Run ends as they decided. */
    public const string END_RUN = 'end_run';

    public function __construct(private string $rootPath)
    {
    }

    /** @return array{sha256: string, steps: list<SyncStep>, conflicts: list<SyncConflict>} */
    public function plan(): array
    {
        $titles = $this->cardTitles();
        $taskIds = array_map('strval', array_values(array_unique([
            ...(new ContractDirectoryScan())->directoryNames((new ProjectLayout($this->rootPath))->contractsRoot(), 'Cannot read the Contract directory.'),
            ...(new GovernedRunStore($this->rootPath))->taskIds(),
            ...array_map('strval', array_keys($titles)),
        ])));
        sort($taskIds, SORT_STRING);
        $steps = [];
        $conflicts = [];
        foreach ((new WorkflowCoordinationProjector($this->rootPath))->manifests($taskIds) as $taskId => $manifest) {
            $taskId = (string) $taskId;
            if (!$manifest instanceof RunManifest) {
                continue; // workflow status --all lists it as unknown; its card says nothing about a Run
            }
            foreach ($manifest->disagreements as $disagreement) {
                if (!str_starts_with($disagreement['code'], 'board.')) {
                    continue;
                }
                $title = $titles[$taskId] ?? null;
                $step = isset($disagreement['repair_invocation']) ? $this->step($taskId, $title, $disagreement['code']) : null;
                if ($step !== null) {
                    $steps[] = $step;
                    continue;
                }
                $lane = $manifest->references['board']['lane'] ?? null;
                $conflicts[] = [
                    'task_id' => $taskId,
                    'title' => $title,
                    'code' => $disagreement['code'],
                    'lane' => is_string($lane) ? $lane : null,
                    'needs_decision' => in_array($disagreement['code'], TaskValidity::CODES, true),
                    'summary' => $this->summary($taskId, $disagreement['code']) ?? $disagreement['message'],
                    'message' => $disagreement['message'],
                ];
            }
        }

        return ['sha256' => hash('sha256', CanonicalJson::compact(['steps' => $steps])), 'steps' => $steps, 'conflicts' => $conflicts];
    }

    /**
     * Runs the steps of a plan that is still the one a person was shown: the caller compared its digest. One step that
     * is refused does not stop the others.
     *
     * @param list<SyncStep> $steps
     *
     * @return list<SyncResult>
     */
    public function apply(array $steps): array
    {
        return array_map($this->run(...), $steps);
    }

    /** The conflict in one or two sentences, without the commands its message names; null where the message is all there is. */
    private function summary(string $taskId, string $code): ?string
    {
        $card = in_array($code, [TaskValidity::CARD_PAUSED, 'board.active_after_run_complete', ...BoardRunSync::DRIFT_CODES], true)
            ? BoardRunSync::listedCard($this->rootPath, $taskId)['card'] ?? null
            : null;
        $pausedBy = $card === null ? null : BoardRunSync::pausedBy($card);
        if ($card !== null && $code === TaskValidity::CARD_PAUSED && $pausedBy !== null) {
            return sprintf(
                '%s moved the card from %s to %s while its Run is open. Continue the work, or give it up.',
                $pausedBy,
                CardMove::movedFrom($card),
                $card->lane,
            );
        }
        $claim = $card?->claim;
        if ($claim !== null && !$claim->isExpired(new DateTimeImmutable())) {
            return sprintf('%s holds the card. It can move once they release it.', $claim->actor);
        }

        return match ($code) {
            TaskValidity::CARD_DROPPED => 'The card is archived as dropped, and the Contract of the task is still approved.',
            TaskValidity::CARD_ARCHIVED_UNATTRIBUTED => 'The card is archived while its Run is open, and it does not say who decided that and how the work ended.',
            TaskValidity::CARD_MISSING => 'The board does not have the card of this task any more.',
            'board.active_without_governed_lifecycle' => 'The card is in the lane of work, and the task has neither a Contract nor a Run.',
            RunManifestProjector::COMPLETED_WITHOUT_GOVERNANCE_EVIDENCE => 'The card is in VERIFY, and the task has neither a Contract nor a Run. Archive the card as completed, or reopen the work.',
            default => null,
        };
    }

    /** @return SyncStep|null null when the card changed between the manifest and this read */
    private function step(string $taskId, ?string $title, string $code): ?array
    {
        $step = [
            'task_id' => $taskId, 'title' => $title, 'action' => self::START, 'code' => $code, 'from' => null, 'to' => null,
            'archives' => false, 'run_id' => (new GovernedRunStore($this->rootPath))->find($taskId)?->runId,
            'run_status' => null, 'decided_by' => null, 'card_revision' => null,
        ];
        if ($code === TaskValidity::CARD_ARCHIVED_BY_HUMAN) {
            $archive = BoardArchiveSettlement::namedArchive($this->rootPath, $taskId);

            return $archive === null ? null : [
                ...$step,
                'action' => self::END_RUN,
                'run_status' => BoardArchiveSettlement::retirementStatus($archive['disposition']),
                'decided_by' => $archive['archived_by'],
            ];
        }
        $listed = BoardRunSync::listedCard($this->rootPath, $taskId);
        if ($listed === null) {
            return null;
        }
        $config = $listed['context']->config;
        $step['from'] = $listed['card']->lane->toString();
        $step['card_revision'] = $listed['card']->revision->toString();
        if (in_array($code, BoardRunSync::DRIFT_CODES, true)) {
            $step['to'] = KanbanLaneSynchronizer::activeLane($config)?->toString();

            return $step;
        }
        $completed = KanbanLaneSynchronizer::completedLane($config);
        $step['action'] = self::COMPLETE;
        $step['to'] = ($completed ?? $listed['card']->lane)->toString();
        $step['archives'] = $config->archiveDirectory !== null && $completed?->equals(Lane::fromString('DONE')) !== true;

        return $step;
    }

    /**
     * @param SyncStep $step
     *
     * @return SyncResult
     */
    private function run(array $step): array
    {
        try {
            if ($step['action'] === self::END_RUN) {
                $retirement = (new BoardArchiveSettlement($this->rootPath))->settle($step['task_id']);

                return self::result($step, $retirement === null ? 'unchanged' : 'done', null, null);
            }
            $contract = (new TaskContractStore($this->rootPath))->find($step['task_id']);
            $revision = CardRevision::fromHex((string) $step['card_revision']);
            $lanes = new KanbanLaneSynchronizer($this->rootPath);
            if ($contract === null) {
                return self::result($step, 'unchanged', $step['from'], null);
            }
            if ($step['action'] === self::START) {
                $moved = $lanes->synchronizeWorkStart($contract, judgedRevision: $revision);
            } else {
                $closed = ClosedRunRecord::find($this->rootPath, $step['task_id']);
                $moved = $closed === null ? null : $lanes->synchronizeCompletion($contract, closedAt: $closed->receipt->verifiedAt, judgedRevision: $revision);
            }

            return match (true) {
                $moved === null => self::result($step, 'unchanged', null, null),
                $moved->warning !== null => self::result($step, 'refused', $moved->currentLane, $moved->warning),
                default => self::result($step, $moved->mutated ? 'done' : 'unchanged', $moved->currentLane, null),
            };
        } catch (Throwable $exception) {
            return self::result($step, 'refused', null, $exception->getMessage());
        }
    }

    /**
     * @param SyncStep $step
     * @param 'done'|'unchanged'|'refused' $status
     *
     * @return SyncResult
     */
    private static function result(array $step, string $status, ?string $lane, ?string $message): array
    {
        return ['task_id' => $step['task_id'], 'status' => $status, 'lane' => $lane, 'message' => $message];
    }

    /** @return array<array-key, string> the title of every card on a board; a card that cannot be read has an empty one */
    private function cardTitles(): array
    {
        $boardRoot = (new ProjectLayout($this->rootPath))->boardRoot();
        $resolver = new BoardContextResolver();
        $titles = [];
        foreach ($resolver->resolveOptional($boardRoot) === null ? [] : $resolver->resolveAll($boardRoot) as $context) {
            $read = $context->repository->loadAllLenient();
            foreach ($read->failures as $failure) {
                if ($failure->cardId !== null && CardId::tryFromString($failure->cardId) !== null) {
                    $titles[$failure->cardId] = '';
                }
            }
            foreach ($read->cards->all() as $card) {
                $titles[$card->id->toString()] = $card->title;
            }
        }

        return $titles;
    }
}
