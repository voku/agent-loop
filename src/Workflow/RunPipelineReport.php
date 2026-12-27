<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use InvalidArgumentException;
use RuntimeException;
use voku\AgentLoop\Execution\AttentionResolution;
use voku\AgentLoop\Execution\AttentionResolutionStore;
use voku\AgentLoop\Execution\ExecutionEvidenceStore;
use voku\AgentLoop\Execution\ExecutionPlan;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionStage;
use voku\AgentLoop\Execution\ExecutionStageKind;
use voku\AgentLoop\Execution\ExecutionState;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Execution\StageResult;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunRetirementStore;

/**
 * The `pipeline` part of `workflow report`: what the execution history of the current Contract revision's Run holds.
 * Read-only. It names results as they were accepted and never says that a later round resolved an earlier finding.
 *
 * @phpstan-type PipelineStage array{stage_id: string, kind: 'change'|'check'|'review'|'other'}
 * @phpstan-type PipelineAnswer array{resolved_by: string, resolved_at: string, route: string|null, response: string|null, also_for?: non-empty-list<string>}
 * @phpstan-type PipelineResult array{
 *     stage_id: string,
 *     attempt: int,
 *     outcome: string,
 *     current_round: bool,
 *     summary: string,
 *     observations: list<string>,
 *     findings: list<array{id: string, severity: string, message: string, evidence: list<string>}>,
 *     answer?: PipelineAnswer
 * }
 * @phpstan-type PipelineReport array{
 *     status: 'none'|'unreadable'|'in_progress'|'attention'|'complete',
 *     retired_as: string|null,
 *     current_stage: string|null,
 *     current_attempt: int|null,
 *     attention: string|null,
 *     accepted_state: string|null,
 *     files: list<string>,
 *     excluded_files: list<string>,
 *     stages: list<PipelineStage>,
 *     results: list<PipelineResult>,
 *     unreadable_answers?: list<string>
 * }
 */
final readonly class RunPipelineReport
{
    private const array EMPTY = [
        'status' => 'none',
        'retired_as' => null,
        'current_stage' => null,
        'current_attempt' => null,
        'attention' => null,
        'accepted_state' => null,
        'files' => [],
        'excluded_files' => [],
        'stages' => [],
        'results' => [],
    ];

    public function __construct(private string $rootPath)
    {
    }

    /**
     * @return PipelineReport `none` without a pipeline history for this revision, `unreadable` when the history is
     *         damaged or its parts belong to different plans: the report keeps its other parts and names no result then
     */
    public function project(string $taskId): array
    {
        $unreadable = ['status' => 'unreadable'] + self::EMPTY;
        try {
            $unreadable['retired_as'] = $this->retiredAs($taskId);

            return ['retired_as' => $unreadable['retired_as']] + $this->history($taskId);
        } catch (RuntimeException|InvalidArgumentException) {
            return $unreadable;
        }
    }

    /** What a retired Contract or Run ended as; a retired task has no next step, whatever its history says. */
    private function retiredAs(string $taskId): ?string
    {
        $contract = (new TaskContractStore($this->rootPath))->find($taskId);
        if ($contract?->isRetired() === true) {
            return 'rejected';
        }
        $run = (new GovernedRunStore($this->rootPath))->find($taskId);

        // The retired Run of an earlier revision stays on disk until the Run of the next one is entered.
        return $run === null || $run->contractRevision !== $contract?->revision ? null : (new RunRetirementStore($this->rootPath))->findForRun($run)?->status;
    }

    /** @return PipelineReport */
    private function history(string $taskId): array
    {
        $state = (new ExecutionStateStore($this->rootPath))->find($taskId);
        if ($state === null || !ReviewResultSummary::isHistoryOfCurrentRevision($this->rootPath, $taskId, $state->runId)) {
            return self::EMPTY;
        }
        $plan = (new ExecutionPlanStore($this->rootPath))->find($taskId)
            ?? throw new RuntimeException('The execution plan of this Run is missing.');
        self::assertBinding($plan, $state->runId, $state->contractRevision, $state->executionPlanDigest);
        if ($plan->stages === []) {
            return self::EMPTY;
        }

        return [
            'status' => self::status($state),
            'retired_as' => null,
            'current_stage' => $state->currentStageId,
            'current_attempt' => $state->currentStageId === null ? null : $state->currentAttempt,
            'attention' => $state->attention?->message,
            'stages' => array_map(static fn (ExecutionStage $stage): array => ['stage_id' => $stage->id, 'kind' => self::kind($stage)], $plan->stages),
        ] + $this->accepted($state, $plan);
    }

    /**
     * What the accepted results hold, each checked against the plan and its evidence.
     *
     * @return array{accepted_state: string|null, files: list<string>, excluded_files: list<string>, results: list<PipelineResult>, unreadable_answers?: list<string>}
     */
    private function accepted(ExecutionState $state, ExecutionPlan $plan): array
    {
        $roundStarts = self::roundStarts($state, $plan);
        $evidence = new ExecutionEvidenceStore($this->rootPath);
        $stored = (new AttentionResolutionStore($this->rootPath))->readableForTask($plan->taskId);
        $answers = self::answers($stored['resolutions'], $plan);
        $built = false;
        $results = [];
        $files = [];
        $excluded = [];
        foreach ($state->history as $index => $accepted) {
            $result = $accepted->result;
            self::assertBinding($plan, $result->runId, $result->contractRevision, $result->executionPlanDigest);
            $current = $index >= $roundStarts[$result->stageId] && $result->candidateRevision === $state->candidateRevision;
            $built = $built || ($plan->stage($result->stageId)->mayMutate && $result->outcome === StageOutcome::COMPLETED);
            $sources = self::sources($evidence, $plan, $result);
            if ($result->candidateRevision === $state->candidateRevision) {
                array_push($files, ...self::paths($sources, '/^(?:workspace|git-base)-file:(.+)$/s'));
                array_push($excluded, ...self::paths($sources, '/^excluded-file:(.+)$/s'));
            }
            $answer = $answers[$result->stageId][$result->attempt] ?? null;
            if ($answer !== null && ($others = self::otherRejections($state, $plan, $index)) !== []) {
                $answer['also_for'] = $others;
            }
            $results[] = self::result($result, $current) + ($answer === null ? [] : ['answer' => $answer]);
        }

        return [
            // Before the first accepted build the state names the base commit, which is no result.
            'accepted_state' => $built ? $state->candidateRevision : null,
            'files' => self::sorted($files),
            'excluded_files' => self::sorted($excluded),
            'results' => $results,
        ] + ($stored['unreadable'] === [] ? [] : ['unreadable_answers' => $stored['unreadable']]);
    }

    /**
     * The other reviews that asked for changes in the round of a review: a person who answers it decides about all.
     *
     * @return list<string>
     */
    private static function otherRejections(ExecutionState $state, ExecutionPlan $plan, int $index): array
    {
        $rejected = static fn (StageResult $result): bool => $result->outcome === StageOutcome::CHANGES_REQUIRED;
        $answered = $state->history[$index]->result;
        $others = [];
        while ($rejected($answered) && --$index >= 0 && !$plan->stage($state->history[$index]->result->stageId)->mayMutate) {
            $result = $state->history[$index]->result;
            if ($rejected($result) && $result->stageId !== $answered->stageId) {
                array_unshift($others, $result->stageId);
            }
        }

        return array_values(array_unique($others));
    }

    /**
     * How a person resolved the stops of this Run, by the stage and the attempt that stopped. The answer to a review
     * round belongs to the review that the round stopped on, so it appears once.
     *
     * @param list<AttentionResolution> $resolutions
     * @return array<string, array<int, PipelineAnswer>>
     */
    private static function answers(array $resolutions, ExecutionPlan $plan): array
    {
        $answers = [];
        foreach ($resolutions as $resolution) {
            if ($resolution->runId === $plan->runId && $resolution->contractRevision === $plan->contractRevision && $resolution->executionPlanDigest === $plan->digest()) {
                $answers[$resolution->stageId][$resolution->attempt] = [
                    'resolved_by' => $resolution->actor,
                    'resolved_at' => $resolution->resolvedAt,
                    'route' => $resolution->route,
                    'response' => $resolution->response,
                ];
            }
        }

        return $answers;
    }

    /**
     * The history index from which on a result of a stage counts. The candidate alone does not tell that: a repair that
     * only disputes a finding keeps it, and so does a recovery until the next build is accepted. A completed build or
     * hardening makes the stages after it in the plan run again, not the ones before it.
     *
     * @return array<string, int>
     */
    private static function roundStarts(ExecutionState $state, ExecutionPlan $plan): array
    {
        $completed = [];
        foreach ($state->history as $index => $accepted) {
            if ($accepted->result->outcome === StageOutcome::COMPLETED) {
                $completed[$accepted->result->stageId] = $index;
            }
        }
        $start = max([0, ...array_column($state->recoveryHistory, 'history_count')]);
        $starts = [];
        foreach ($plan->stages as $stage) {
            $start = $stage->mayMutate ? max($start, $completed[$stage->id] ?? 0) : $start;
            $starts[$stage->id] = $start;
        }

        return $starts;
    }

    /** @return PipelineResult */
    private static function result(StageResult $result, bool $currentRound): array
    {
        return [
            'stage_id' => $result->stageId,
            'attempt' => $result->attempt,
            'outcome' => $result->outcome->value,
            'current_round' => $currentRound,
            'summary' => $result->summary,
            'observations' => $result->observations,
            'findings' => array_map(static fn ($finding): array => $finding->toArray(), $result->findings),
        ];
    }

    /** @return 'in_progress'|'attention'|'complete' */
    private static function status(ExecutionState $state): string
    {
        return match (true) {
            $state->attention !== null => 'attention',
            $state->currentStageId === null => 'complete',
            default => 'in_progress',
        };
    }

    /**
     * A review is every read-only agent stage that can ask for changes, also one that the close gate does not count as
     * a reviewer, such as independent-verification.
     *
     * @return 'change'|'check'|'review'|'other'
     */
    private static function kind(ExecutionStage $stage): string
    {
        return match (true) {
            $stage->kind === ExecutionStageKind::DETERMINISTIC => 'check',
            $stage->mayMutate => 'change',
            array_key_exists(StageOutcome::CHANGES_REQUIRED->value, $stage->transitions) => 'review',
            default => 'other',
        };
    }

    private static function assertBinding(ExecutionPlan $plan, string $runId, int $contractRevision, string $planDigest): void
    {
        if ($runId !== $plan->runId || $contractRevision !== $plan->contractRevision || $planDigest !== $plan->digest()) {
            throw new RuntimeException('The execution history names another Run, Contract revision or plan.');
        }
    }

    /**
     * What the evidence of a result names. A result was accepted with its evidence, so a record that is missing or
     * bound to something else means that the history is damaged.
     *
     * @return list<string>
     */
    private static function sources(ExecutionEvidenceStore $evidence, ExecutionPlan $plan, StageResult $result): array
    {
        $sources = [];
        foreach ([...$result->artifactReferences, ...$result->validationReferences, ...$result->consistencyReferences] as $reference) {
            $sources[] = $evidence->currentClaim($reference, $plan, $result->stageId, $result->attempt, $result->candidateRevision)->sourceReference;
        }

        return $sources;
    }

    /**
     * @param list<string> $sources
     * @return list<string>
     */
    private static function paths(array $sources, string $pattern): array
    {
        $paths = [];
        foreach ($sources as $source) {
            if (preg_match($pattern, $source, $match) === 1) {
                $paths[] = $match[1];
            }
        }

        return $paths;
    }

    /**
     * @param list<string> $paths
     * @return list<string>
     */
    private static function sorted(array $paths): array
    {
        $paths = array_values(array_unique($paths));
        sort($paths, SORT_STRING);

        return $paths;
    }
}
