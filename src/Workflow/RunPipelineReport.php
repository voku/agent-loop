<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use InvalidArgumentException;
use RuntimeException;
use voku\AgentLoop\Execution\ExecutionEvidenceStore;
use voku\AgentLoop\Execution\ExecutionPlan;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionStageKind;
use voku\AgentLoop\Execution\ExecutionState;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Presentation\MessageCatalog;

/**
 * The `pipeline` part of `workflow report`: what the execution history of the current Contract revision's Run holds.
 * Read-only. It names results as they were accepted and never says that a later round resolved an earlier finding.
 *
 * @phpstan-import-type ReviewStage from ReviewResultSummary
 * @phpstan-type CheckStage array{stage_id: string, attempt: int, outcome: string, on_accepted_candidate: bool, summary: string|null}
 * @phpstan-type PipelineReport array{
 *     status: 'none'|'unreadable'|'in_progress'|'attention'|'complete',
 *     current_stage: string|null,
 *     current_attempt: int|null,
 *     attention: string|null,
 *     candidate_revision: string|null,
 *     build_attempts: int,
 *     files: list<string>|null,
 *     checks: list<CheckStage>,
 *     review_stages: list<ReviewStage>
 * }
 */
final readonly class RunPipelineReport
{
    private const array EMPTY = [
        'status' => 'none',
        'current_stage' => null,
        'current_attempt' => null,
        'attention' => null,
        'candidate_revision' => null,
        'build_attempts' => 0,
        'files' => null,
        'checks' => [],
        'review_stages' => [],
    ];

    public function __construct(private string $rootPath)
    {
    }

    /**
     * @return PipelineReport `none` without a history for this revision, `unreadable` when the history is damaged or
     *         belongs to another plan: the report keeps its other parts and names no result then
     */
    public function project(string $taskId): array
    {
        try {
            $state = (new ExecutionStateStore($this->rootPath))->find($taskId);
            if ($state === null || !ReviewResultSummary::isHistoryOfCurrentRevision($this->rootPath, $taskId, $state->runId)) {
                return self::EMPTY;
            }
            $plan = (new ExecutionPlanStore($this->rootPath))->find($taskId);
            // The language only labels text lines; none is read here.
            $reviewStages = (new ReviewResultSummary($this->rootPath, MessageCatalog::forLanguage('en')))->reviewStages($taskId);
            if ($plan === null || $reviewStages === null) {
                return ['status' => 'unreadable'] + self::EMPTY;
            }

            $files = $this->files($plan, $state);
            $buildAttempts = 0;
            $checks = [];
            foreach ($state->history as $accepted) {
                $result = $accepted->result;
                $stage = $plan->stage($result->stageId);
                if ($stage->mayMutate) {
                    ++$buildAttempts;
                }
                if ($stage->kind === ExecutionStageKind::DETERMINISTIC) {
                    $checks[] = [
                        'stage_id' => $result->stageId,
                        'attempt' => $result->attempt,
                        'outcome' => $result->outcome->value,
                        'on_accepted_candidate' => $result->candidateRevision === $state->candidateRevision,
                        // The output of a pass is long and says nothing that the outcome does not.
                        'summary' => $result->outcome === StageOutcome::PASS ? null : $result->summary,
                    ];
                }
            }
        } catch (RuntimeException|InvalidArgumentException) {
            return ['status' => 'unreadable'] + self::EMPTY;
        }

        return [
            'status' => match (true) {
                $state->attention !== null => 'attention',
                $state->currentStageId === null => 'complete',
                default => 'in_progress',
            },
            'current_stage' => $state->currentStageId,
            'current_attempt' => $state->currentStageId === null ? null : $state->currentAttempt,
            'attention' => $state->attention?->message,
            'candidate_revision' => $state->candidateRevision,
            'build_attempts' => $buildAttempts,
            'files' => $files,
            'checks' => $checks,
            'review_stages' => $reviewStages,
        ];
    }

    /**
     * The files that the accepted results of the current candidate name as evidence; a passing review has to name every
     * changed file. This is no diff: `workflow report` does not run git. A result was accepted with its evidence, so a
     * record that is missing or bound to something else means that the history is damaged.
     *
     * @return list<string>|null null when no result names a file
     *
     * @throws RuntimeException when an evidence record is missing or does not match its result
     */
    private function files(ExecutionPlan $plan, ExecutionState $state): ?array
    {
        $store = new ExecutionEvidenceStore($this->rootPath);
        $files = [];
        foreach ($state->history as $accepted) {
            $result = $accepted->result;
            if ($result->candidateRevision !== $state->candidateRevision) {
                continue;
            }
            foreach ($result->artifactReferences as $reference) {
                $source = $store->currentClaim($reference, $plan, $result->stageId, $result->attempt, $result->candidateRevision)->sourceReference;
                if (preg_match('/^(?:workspace|git-base)-file:(.+)$/s', $source, $match) === 1) {
                    $files[] = $match[1];
                }
            }
        }
        $files = array_values(array_unique($files));
        sort($files, SORT_STRING);

        return $files === [] ? null : $files;
    }
}
