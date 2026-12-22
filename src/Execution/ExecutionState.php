<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

use voku\AgentRecallCompiler\Review\ReviewSeverity;

final readonly class ExecutionState
{
    /**
     * @param list<AcceptedStageResult> $history
     * @param list<array{
     *     recovered_at: string,
     *     previous_candidate_revision: string,
     *     observed_candidate_revision: string,
     *     changed_files: list<string>,
     *     history_count: int,
     *     build_attempt: int
     * }> $recoveryHistory
     * @param list<non-empty-string> $routedReviewAttentionIds
     * @param list<non-empty-string> $routedValidationAttentionIds
     * @param bool $lacksOpenAnswers the file is from before 0.20.108 and its pipeline is unfinished: the two lists of open
     *                               answers are missing, not empty, so the pipeline can be read but not continued
     */
    public function __construct(
        public string $taskId,
        public string $runId,
        public int $contractRevision,
        public string $executionPlanDigest,
        public ?string $currentStageId,
        public int $currentAttempt,
        public string $candidateRevision,
        public ?AttentionRequest $attention,
        public array $history,
        public array $recoveryHistory = [],
        public ?string $lastAttentionId = null,
        public array $routedReviewAttentionIds = [],
        public array $routedValidationAttentionIds = [],
        public bool $lacksOpenAnswers = false,
    ) {
    }

    /**
     * Observations of every accepted passing review result. Review stages run in
     * fresh contexts that never see earlier observations, so a later pass
     * without observations is no evidence that earlier ones were resolved. A
     * passing review's typed findings are non-blocking too and count here, one
     * line each (StageResult::findingLine()), so the Learning gate covers them.
     * So do the INFO and WARN findings of a changes_required result: the rework
     * resolves its FAIL findings, and the fresh re-review never sees the rest.
     *
     * @return list<non-empty-string>
     */
    public function reviewObservations(): array
    {
        $observations = [];
        foreach ($this->history as $accepted) {
            $outcome = $accepted->result->outcome;
            if ($outcome === StageOutcome::PASS) {
                foreach ($accepted->result->observations as $observation) {
                    $observations[] = $observation;
                }
            }
            if ($outcome !== StageOutcome::PASS && $outcome !== StageOutcome::CHANGES_REQUIRED) {
                continue;
            }
            foreach ($accepted->result->findings as $finding) {
                if ($finding->severity !== ReviewSeverity::FAIL) {
                    $observations[] = StageResult::findingLine($finding);
                }
            }
        }

        return array_values(array_unique($observations));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'schema_version' => '1.0',
            'kind' => 'governed_execution_state',
            'task_id' => $this->taskId,
            'run_id' => $this->runId,
            'contract_revision' => $this->contractRevision,
            'execution_plan_digest' => $this->executionPlanDigest,
            'current_stage_id' => $this->currentStageId,
            'current_attempt' => $this->currentAttempt,
            'candidate_revision' => $this->candidateRevision,
            'attention' => $this->attention?->toArray(),
            'history' => array_map(static fn (AcceptedStageResult $result): array => $result->toArray(), $this->history),
            'recovery_history' => $this->recoveryHistory,
            'last_attention_id' => $this->lastAttentionId,
            'routed_review_attention_ids' => $this->routedReviewAttentionIds,
            'routed_validation_attention_ids' => $this->routedValidationAttentionIds,
        ];
    }
}
