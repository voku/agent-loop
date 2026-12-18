<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use voku\AgentLoop\Execution\ExecutionPlan;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionState;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Presentation\Mermaid\MermaidDiagram;
use voku\AgentLoop\Presentation\Mermaid\MermaidSubsetValidator;
use voku\AgentLoop\Presentation\MessageCatalog;

/**
 * One sequence diagram of a governed Run, derived from typed state agent-loop already holds: the frozen execution
 * plan (its stages and the route it declares per outcome) and the Run's execution history (its accepted stage
 * results). Nothing is stored for it, and the same plan and state give the same source.
 *
 * A column is a stage, in plan order. An arrow is one accepted result, in the order agent-loop accepted them,
 * labelled with its outcome and pointing at the stage the plan routes that outcome to: the end of the plan for a
 * final route, its own stage for an outcome the plan routes nowhere. A repair is an arrow back to an earlier column.
 * A verdict of a review-round stage points at the stage the Run moved to instead, as its handoff records it.
 * The note marks where the Run stands. No outcome has a notation of its own, so a new token draws like every other.
 *
 * Stage ids, outcome tokens and the Attention kind appear as recorded. Model-written text (summaries, observations,
 * Attention messages) and times never enter the source. Presentation only: the diagram records nothing and grants
 * nothing.
 */
final readonly class RunHistoryDiagram
{
    private const string END = 'done';

    public function __construct(private MessageCatalog $catalog)
    {
    }

    /**
     * The diagram of the Run of the task's current Contract revision; null as diagram() says, when the task has no
     * plan or no state, and when the history on disk is that of the Run of an earlier revision.
     */
    public function forTask(string $rootPath, string $taskId): ?RunHistory
    {
        $plan = (new ExecutionPlanStore($rootPath))->find($taskId);
        $state = (new ExecutionStateStore($rootPath))->find($taskId);

        return $plan === null || $state === null || !ReviewResultSummary::isHistoryOfCurrentRevision($rootPath, $taskId, $state->runId)
            ? null
            : $this->history($plan, $state);
    }

    /** The Mermaid form of history(). */
    public function diagram(ExecutionPlan $plan, ExecutionState $state): ?MermaidDiagram
    {
        return $this->history($plan, $state)?->diagram;
    }

    /**
     * Null rather than a guess: without an accepted result, for a state bound to another plan, for a result or a
     * current stage the plan does not name, and when the source leaves the subset the renderer draws faithfully
     * (MermaidSubsetValidator, which also bounds its size: 120 arrows).
     */
    public function history(ExecutionPlan $plan, ExecutionState $state): ?RunHistory
    {
        if ($state->history === [] || $state->executionPlanDigest !== $plan->digest()) {
            return null;
        }

        // A stage id may be a Mermaid keyword ("end") and contains "-", so a column is named by its place in the plan.
        $columns = [];
        $stages = [];
        $labels = [];
        $lines = ['sequenceDiagram'];
        foreach ($plan->stages as $index => $stage) {
            $columns[$stage->id] = 's' . ($index + 1);
            $stages[$stage->id] = $stage;
            $labels[$columns[$stage->id]] = $stage->id;
            $lines[] = sprintf('participant %s as %s', $columns[$stage->id], $stage->id);
        }
        if ($state->currentStageId !== null && !isset($columns[$state->currentStageId])) {
            return null;
        }
        $position = $state->currentStageId === null ? self::END : $columns[$state->currentStageId];

        $arrows = [];
        $edges = [];
        $targets = [$position];
        foreach ($state->history as $accepted) {
            $stage = $stages[$accepted->result->stageId] ?? null;
            if ($stage === null) {
                return null;
            }
            $outcome = $accepted->result->outcome->value;
            // A review round keeps the chain's transitions in the plan, but its verdicts route by the whole round:
            // the recorded handoff says where the Run moved, the next open review or where the complete round led.
            $moved = $stage->reviewRound && in_array($outcome, ['pass', 'changes_required'], true) ? $accepted->handoff : null;
            $targets[] = $target = match (true) {
                // At the review budget a round that ends with a pass keeps the finding's handoff: the Run did not
                // move to the rework, it waits at the review whose finding the human decides on.
                $moved !== null && $moved->fromStage !== $stage->id && isset($columns[$moved->fromStage]) => $columns[$moved->fromStage],
                $moved !== null && $moved->toStage === null => self::END,
                $moved !== null && isset($columns[$moved->toStage]) => $columns[$moved->toStage],
                !array_key_exists($outcome, $stage->transitions) => $columns[$stage->id],
                $stage->transitions[$outcome] === null => self::END,
                default => $columns[$stage->transitions[$outcome]],
            };
            $arrows[] = sprintf('%s ->> %s: %s', $columns[$stage->id], $target, $outcome);
            $edges[] = [$columns[$stage->id], $target, $outcome];
        }
        if (in_array(self::END, $targets, true)) {
            $labels[self::END] = $this->t('end of the plan');
            $lines[] = sprintf('participant %s as %s', self::END, $labels[self::END]);
        }

        $note = match (true) {
            $state->attention !== null => sprintf($this->t('Run waits here for a human: %s'), $state->attention->kind->value),
            $state->currentStageId === null => $this->t('Run is here: the plan is complete'),
            default => sprintf($this->t('Run is here, attempt %d'), $state->currentAttempt),
        };
        $lines = [...$lines, ...$arrows, sprintf('Note over %s: %s', $position, $note)];
        $diagram = (new MermaidSubsetValidator())->validate(implode("\n    ", $lines) . "\n");
        if (!$diagram->isValid()) {
            return null;
        }

        $place = array_flip(array_keys($labels));

        return new RunHistory(
            $diagram,
            array_values($labels),
            array_map(static fn (array $edge): array => ['from' => $place[$edge[0]], 'to' => $place[$edge[1]], 'label' => $edge[2]], $edges),
            $place[$position],
            $note,
        );
    }

    private function t(string $english): string
    {
        return $this->catalog->text($english);
    }
}
