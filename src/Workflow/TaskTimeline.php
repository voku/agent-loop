<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use RuntimeException;
use Throwable;
use voku\AgentKanban\Repository\BoardContextResolver;
use voku\AgentKanban\Domain\Card;
use voku\AgentKanban\Domain\CardId;
use voku\AgentLearning\LearningCatalog;
use voku\AgentLearning\RunLearningDecisionStore;
use voku\AgentLoop\Execution\AttentionResolutionStore;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunRetirementStore;
use voku\AgentLoop\Run\RunVerificationReceiptStore;

/**
 * What happened to a task, in one list: its card, every Contract revision, the Run of each of them, and what was
 * learned. Only what is still recorded: a deleted archive leaves no trace here. Each event has the time its owner recorded and is derived from nothing else. An event whose owner recorded
 * no time has none here and stands at the end; no place in the order is guessed for it.
 *
 * For display. It records nothing and grants nothing.
 *
 * @phpstan-type TaskEvent array{at: string|null, owner: string, kind: string, title: string, by: string|null, detail: string|null, revision: int|null}
 */
final readonly class TaskTimeline
{
    private const string LOOP = 'agent-loop';
    private const string KANBAN = 'agent-kanban';
    private const string LEARNING = 'agent-learning';

    public function __construct(private string $rootPath)
    {
    }

    /**
     * The newest event first. `unreadable` names the parts that could not be read, so that a list with a gap does not
     * pass as the whole story.
     *
     * @return array{events: list<TaskEvent>, unreadable: list<string>}
     */
    public function forTask(string $taskId): array
    {
        $events = [];
        $unreadable = [];
        $read = static function (string $part, Closure $reader) use (&$events, &$unreadable): void {
            try {
                array_push($events, ...$reader());
            } catch (Throwable) {
                $unreadable[] = $part;
            }
        };
        $read('card', fn (): array => $this->card($taskId));
        $revisions = [];
        $contracts = new TaskContractStore($this->rootPath);
        $read('earlier contracts', static function () use ($contracts, $taskId, &$revisions): array {
            $revisions = $contracts->supersededRevisions($taskId);

            return [];
        });
        $read('contract', static function () use ($contracts, $taskId, &$revisions): array {
            $current = $contracts->find($taskId);
            if ($current !== null) {
                $revisions[] = $current;
            }

            return [];
        });
        foreach ($revisions as $contract) {
            array_push($events, ...self::contract($contract));
            // One read for each revision, so that a damaged Run hides no other.
            $read('run of revision ' . $contract->revision, fn (): array => $this->run($taskId, $contract->revision));
        }
        $read('learning', fn (): array => $this->learning($taskId));
        // The sort is stable. Reading order is the order of work: a Contract before its Run, a Run before the next revision.
        $events = array_reverse($events);
        usort($events, self::newestFirst(...));

        return ['events' => $events, 'unreadable' => $unreadable];
    }

    /** @return list<TaskEvent> */
    private function card(string $taskId): array
    {
        $listed = BoardRunSync::listedCard($this->rootPath, $taskId)['card'] ?? null;
        $card = $listed ?? $this->archivedCard($taskId);
        if ($card === null) {
            return [];
        }
        // A card may name only the day. Its parsed value would then claim that it was created at midnight.
        $created = $card->createdAtRaw !== '' && !str_contains($card->createdAtRaw, ':') ? $card->createdAtRaw : $card->createdAt?->format(DateTimeInterface::ATOM);
        $events = [self::event($created, self::KANBAN, 'card_created', 'Card created', detail: $card->title)];
        if ($listed === null) {
            // agent-kanban records who archived a card and why, but not when.
            ['disposition' => $disposition, 'archived_by' => $by] = BoardArchiveSettlement::recordedBy($card);
            $events[] = self::event(null, self::KANBAN, 'card_archived', 'Card archived' . ($disposition === null ? '' : ' as ' . $disposition->value), $by);
        }

        return $events;
    }

    private function archivedCard(string $taskId): ?Card
    {
        $cardId = CardId::tryFromString($taskId);
        $boardRoot = BoardRootSnapshot::resolve($this->rootPath, null);
        $resolver = new BoardContextResolver();
        if ($cardId === null || $resolver->resolveOptional($boardRoot) === null) {
            return null;
        }
        foreach ($resolver->resolveAll($boardRoot) as $context) {
            $card = $context->config->projectPrefix === $cardId->prefix ? $context->repository->findArchived($cardId) : null;
            if ($card !== null) {
                return $card;
            }
        }

        return null;
    }

    /** @return list<TaskEvent> */
    private static function contract(TaskContract $contract): array
    {
        $revision = $contract->revision;
        $events = [self::event($contract->createdAt, self::LOOP, 'contract_planned', 'Contract planned', $contract->plannedBy, $contract->goal, $revision)];
        if ($contract->hasCarriedApproval()) {
            // Its approval fields repeat the decision about the earlier revision, which is an event of that one.
            $events[] = self::event($contract->createdAt, self::LOOP, 'contract_approval_carried', 'Approval carried over', detail: 'From revision ' . $contract->approvalCarriedFromRevision . '. No new human approval was recorded.', revision: $revision);
        } elseif ($contract->approvedBy !== null) {
            $events[] = $contract->isDelegatedApproval()
                ? self::event($contract->approvedAt, self::LOOP, 'contract_approval_delegated', 'Contract approved by an agent', $contract->approvedBy, 'Under the delegated approval policy. No human approval was recorded.', $revision)
                : self::event($contract->approvedAt, self::LOOP, 'contract_approved', 'Contract approved', $contract->approvedBy, revision: $revision);
        }
        if ($contract->rejectedBy !== null) {
            $asked = $contract->rejectionKind === TaskContract::CHANGE_REQUEST;
            $events[] = self::event($contract->rejectedAt, self::LOOP, $asked ? 'contract_change_requested' : 'contract_rejected', $asked ? 'Changes to the Contract requested' : 'Contract rejected', $contract->rejectedBy, $contract->rejectionReason, $revision);
        }
        if ($contract->retiredBy !== null) {
            $events[] = self::event($contract->retiredAt, self::LOOP, 'contract_retired', 'Contract retired', $contract->retiredBy, $contract->retirementReason, $revision);
        }

        return $events;
    }

    /** @return list<TaskEvent> */
    private function run(string $taskId, int $revision): array
    {
        $store = new GovernedRunStore($this->rootPath);
        $run = $store->findForRevision($taskId, $revision);
        if ($run === null) {
            return [];
        }
        $events = [self::event($run->preparedAt, self::LOOP, 'run_started', 'Run started', detail: $run->runId, revision: $revision)];

        $state = (new ExecutionStateStore($this->rootPath))->findAt($store->recordPath($run, 'execution-state.json'), $run->taskId);
        // Plan and state are written together, so a plan alone means that the state was lost, not that nothing ran.
        if ($state === null ? file_exists($store->recordPath($run, 'execution-plan.json')) : $state->runId !== $run->runId) {
            throw new RuntimeException('The execution state of ' . $run->runId . ' is missing or belongs to another Run.');
        }
        foreach ($state->history ?? [] as $accepted) {
            $result = $accepted->result;
            $events[] = self::event($accepted->acceptedAt, self::LOOP, 'stage_' . $result->outcome->value, $result->stageId . ': ' . $result->outcome->value, detail: trim($result->summary) === '' ? null : $result->summary, revision: $revision);
        }
        $attention = $state?->attention;
        if ($attention !== null) {
            $events[] = self::event($attention->createdAt, self::LOOP, 'attention_required', 'Waits for a human' . ($attention->stageId === null ? '' : ' at ' . $attention->stageId), detail: $attention->message, revision: $revision);
        }
        foreach ((new AttentionResolutionStore($this->rootPath))->listIn($store->recordPath($run, 'attention-resolutions'), $run->taskId) as $resolution) {
            if ($resolution->runId === $run->runId) {
                $events[] = self::event($resolution->resolvedAt, self::LOOP, 'attention_resolved', 'Answered at ' . $resolution->stageId, $resolution->actor, $resolution->response, $revision);
            }
        }

        $receipt = (new RunVerificationReceiptStore($this->rootPath))->findAt($store->recordPath($run, 'verification.json'), $run->taskId);
        if ($receipt?->runId === $run->runId) {
            foreach ($receipt->supersedes as $earlier) {
                // Of these the owner kept the verdict and the time, not the commands.
                $events[] = self::event($earlier['verified_at'], self::LOOP, 'verification_' . $earlier['verdict'], 'Verification ' . $earlier['verdict'], detail: 'Of an earlier implementation.', revision: $revision);
            }
            $events[] = self::event($receipt->verifiedAt, self::LOOP, 'verification_' . $receipt->verdict, 'Verification ' . $receipt->verdict, detail: implode("\n", array_column($receipt->obligations, 'command')), revision: $revision);
        }
        $acknowledgements = new ReviewAcknowledgementStore($this->rootPath);
        $path = $store->recordPath($run, 'review-acknowledgement.json');
        foreach ([...$acknowledgements->supersededAt($path, $run->taskId), $acknowledgements->findAt($path, $run->taskId)] as $review) {
            if ($review?->runId === $run->runId) {
                $events[] = self::event($review->acknowledgedAt, self::LOOP, 'review_acknowledged', 'Review acknowledged', $review->acknowledgedBy, $review->acknowledgedBy === ReviewAcknowledgement::FAST_PATH_ACTOR ? 'Written by finish for a quick task. Nobody reviewed it.' : null, $revision);
            }
        }
        $learning = (new RunLearningDecisionStore(WorkflowLearningRoot::forRun($this->rootPath, $run)))->find($run->runId);
        if ($learning !== null) {
            $events[] = self::event($learning->decidedAt, self::LEARNING, 'learning_decided', 'Learning decided: ' . $learning->decision->value, $learning->decidedBy, $learning->reason, $revision);
        }
        $retirement = (new RunRetirementStore($this->rootPath))->findAt($store->recordPath($run, 'retirement.json'), $run->taskId);
        if ($retirement?->runId === $run->runId) {
            $events[] = self::event($retirement->retiredAt, self::LOOP, 'run_retired', 'Run ended as ' . $retirement->status, $retirement->retiredBy, $retirement->reason, $revision);
        }

        return $events;
    }

    /** @return list<TaskEvent> */
    private function learning(string $taskId): array
    {
        $run = (new GovernedRunStore($this->rootPath))->find($taskId);
        $root = $run === null ? (new ProjectLayout($this->rootPath))->learningRoot() : WorkflowLearningRoot::forRun($this->rootPath, $run);
        if (!is_dir($root)) {
            return [];
        }
        $task = (new LearningCatalog($root))->forTask($taskId);
        $events = [];
        foreach ($task->findings as $finding) {
            $events[] = self::event($finding->createdAt, self::LEARNING, 'finding_created', 'Finding ' . $finding->id, detail: $finding->observation);
        }
        foreach ($task->proposals as $proposal) {
            foreach ([
                ['created', $proposal->createdAt, $proposal->proposedBy],
                ['approved', $proposal->approvedAt, $proposal->approvedBy],
                ['acknowledged', $proposal->acknowledgedAt, $proposal->acknowledgedBy],
                ['applied', $proposal->appliedAt, $proposal->appliedBy],
                ['retired', $proposal->retiredAt, $proposal->retiredBy],
            ] as [$step, $at, $by]) {
                if ($at !== null) {
                    $events[] = self::event($at, self::LEARNING, 'proposal_' . $step, 'Proposal ' . $step . ': ' . $proposal->id, $by, $step === 'created' ? $proposal->reason : null);
                }
            }
        }

        return $events;
    }

    /** @return TaskEvent */
    private static function event(?string $at, string $owner, string $kind, string $title, ?string $by = null, ?string $detail = null, ?int $revision = null): array
    {
        if ($at !== null && self::instant($at) === null) {
            // The day alone, for example. It has no place in the order, but it is not lost.
            $detail = 'Recorded as ' . trim($at) . '.' . ($detail === null ? '' : ' ' . $detail);
            $at = null;
        }

        return [
            'at' => $at,
            'owner' => $owner,
            'kind' => $kind,
            'title' => $title,
            'by' => $by,
            'detail' => $detail,
            'revision' => $revision,
        ];
    }

    /** Null for a text that names no moment, such as "soon": strtotime() would read more into it than was written. */
    private static function instant(string $at): ?DateTimeImmutable
    {
        return DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $at) ?: null;
    }

    /**
     * By instant, because the same moment has several notations. An event without a time goes to the end.
     *
     * @param TaskEvent $left
     * @param TaskEvent $right
     */
    private static function newestFirst(array $left, array $right): int
    {
        return [$right['at'] !== null, self::instant($right['at'] ?? '')] <=> [$left['at'] !== null, self::instant($left['at'] ?? '')];
    }
}
