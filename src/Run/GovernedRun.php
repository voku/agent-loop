<?php

declare(strict_types=1);

namespace voku\AgentLoop\Run;

/**
 * @phpstan-type ContractSource array{path: string, sha256: string}
 * @phpstan-type ExecutionAnchor array{contract_revision: int, contract_source: ContractSource}
 * @phpstan-type CarriedRevision array{
 *     from_contract_revision: int,
 *     from_contract_source: ContractSource,
 *     to_contract_revision: int,
 *     to_contract_source: ContractSource,
 *     approval: array{revision: int, approved_by: string, approved_at: string, recorded_by: string|null, approval_policy?: 'delegated'},
 *     scope_added: list<string>,
 *     patterns: list<string>,
 *     added_by: string,
 *     session_id: string,
 *     continued_at: string,
 *     new_human_approval: false
 * }
 */
final readonly class GovernedRun
{
    /**
     * @param array{path: string, sha256: string} $contractSource
     * @param string|null $learningRoot project-relative location of the durable Learning repository this Run is
     *                                   governed against, or null when that repository lives outside the project and
     *                                   its location is therefore owned by project configuration.
     *
     *                                   Never an absolute path. A checkout sits at a different absolute path on every
     *                                   machine, so baking one in would make a completed Run unexplainable after a
     *                                   clone — durable truth that stops being true when the directory moves.
     * @param ExecutionAnchor|null $executionAnchor the Contract revision and source the Run's execution plan, state,
     *                                               StageResults and Attention resolutions stay bound to after the Run
     *                                               continued under a revision that only carries an earlier approval.
     *                                               Null means the Run's own revision and source.
     * @param list<CarriedRevision> $carriedRevisions every continuation under a carried approval, oldest first. Each
     *                                                 names the human approval it repeats; none records a new one.
     */
    public function __construct(
        public string $runId,
        public string $taskId,
        public int $contractRevision,
        public array $contractSource,
        public string $sessionId,
        public ?string $learningRoot,
        public string $preparedAt,
        public string $path,
        public ?array $executionAnchor = null,
        public array $carriedRevisions = [],
    ) {
    }

    /** The Contract revision the Run's execution plan is bound to. */
    public function executionAnchorRevision(): int
    {
        return $this->executionAnchor['contract_revision'] ?? $this->contractRevision;
    }

    /** @return array{path: string, sha256: string} the Contract source the Run's execution plan is bound to */
    public function executionAnchorSource(): array
    {
        return $this->executionAnchor['contract_source'] ?? $this->contractSource;
    }

    /** @return CarriedRevision|null the continuation that bound the Run to its current revision, if any */
    public function currentContinuation(): ?array
    {
        return $this->carriedRevisions === [] ? null : $this->carriedRevisions[array_key_last($this->carriedRevisions)];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        // The continuation keys are additive: a Run that never continued keeps its earlier shape.
        return [
            'schema_version' => '1.0',
            'kind' => 'governed_run',
            'run_id' => $this->runId,
            'task_id' => $this->taskId,
            'contract_revision' => $this->contractRevision,
            'contract_source' => $this->contractSource,
            'session_id' => $this->sessionId,
            'learning_root' => $this->learningRoot,
            'prepared_at' => $this->preparedAt,
        ] + ($this->executionAnchor === null ? [] : ['execution_anchor' => $this->executionAnchor])
            + ($this->carriedRevisions === [] ? [] : ['carried_revisions' => $this->carriedRevisions]);
    }
}
