<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

use InvalidArgumentException;

/** @internal Owner-side evidence value; external hosts submit only StageResult references. */
final readonly class ExecutionEvidenceClaim
{
    /** The declared command ran in the workspace that holds the candidate. */
    public const string WORKSPACE_IN_PLACE = 'in_place';
    /** The declared command ran in an exported copy of the candidate (tracked files only). */
    public const string WORKSPACE_EXPORT = 'export';

    public string $taskId;
    public string $runId;
    public string $executionPlanDigest;
    public string $stageId;
    public string $candidateRevision;
    public string $sourceReference;
    public string $sourceDigest;

    public function __construct(
        string $taskId,
        string $runId,
        public int $contractRevision,
        string $executionPlanDigest,
        string $stageId,
        public int $attempt,
        string $candidateRevision,
        public ExecutionEvidenceKind $kind,
        string $sourceReference,
        string $sourceDigest,
        /** sha256 of the approved Contract content the validation ran under; null when not observed. */
        public ?string $contractDigest = null,
        /** The declared command's observed exit code; null when not recorded. */
        public ?int $exitCode = null,
        /** One of the WORKSPACE_* constants; null when not recorded. */
        public ?string $workspaceMode = null,
        /** {@see ValidationEnvironmentIdentity::digest()}; null when the environment could not be fully observed. */
        public ?string $environmentDigest = null,
        /** Whether the whole workspace tree was unchanged after the command; null when not observed. */
        public ?bool $treeUnchanged = null,
        /** For VALIDATION_REUSED only: the reference of the executed VALIDATION claim whose result is reused. */
        public ?string $reusedFrom = null,
    ) {
        $this->taskId = trim($taskId);
        $this->runId = trim($runId);
        $this->executionPlanDigest = trim($executionPlanDigest);
        $this->stageId = trim($stageId);
        $this->candidateRevision = trim($candidateRevision);
        $this->sourceReference = trim($sourceReference);
        $this->sourceDigest = trim($sourceDigest);

        if ($this->taskId === '' || $this->runId === '' || $this->stageId === '' || $this->candidateRevision === '' || $this->sourceReference === '') {
            throw new InvalidArgumentException('Execution evidence claim requires non-empty task, Run, stage, candidate, and source references.');
        }
        if ($this->contractRevision < 1 || $this->attempt < 1) {
            throw new InvalidArgumentException('Execution evidence claim requires positive Contract revision and attempt.');
        }
        if (preg_match('/^sha256:[a-f0-9]{64}$/', $this->executionPlanDigest) !== 1) {
            throw new InvalidArgumentException('Execution evidence claim requires an execution-plan sha256 digest.');
        }
        if (preg_match('/^sha256:[a-f0-9]{64}$/', $this->sourceDigest) !== 1) {
            throw new InvalidArgumentException('Execution evidence claim requires a source sha256 digest.');
        }
        foreach ([$this->contractDigest, $this->environmentDigest] as $digest) {
            if ($digest !== null && preg_match('/^sha256:[a-f0-9]{64}$/', $digest) !== 1) {
                throw new InvalidArgumentException('Execution evidence claim identity digests must be sha256 digests.');
            }
        }
        if ($this->exitCode !== null && $this->exitCode < 0) {
            throw new InvalidArgumentException('Execution evidence claim exit code must be non-negative.');
        }
        if ($this->workspaceMode !== null && !in_array($this->workspaceMode, [self::WORKSPACE_IN_PLACE, self::WORKSPACE_EXPORT], true)) {
            throw new InvalidArgumentException('Execution evidence claim workspace mode is unsupported.');
        }
        if ($this->reusedFrom !== null && preg_match('/^execution-evidence:sha256:[a-f0-9]{64}$/', $this->reusedFrom) !== 1) {
            throw new InvalidArgumentException('Execution evidence claim must reuse an owner evidence reference.');
        }
        if (($this->kind === ExecutionEvidenceKind::VALIDATION_REUSED) !== ($this->reusedFrom !== null)) {
            throw new InvalidArgumentException('Only a reused validation claim names, and must name, the claim it reuses.');
        }
    }

    /**
     * @return array{
     *     task_id: string,
     *     run_id: string,
     *     contract_revision: int,
     *     execution_plan_digest: string,
     *     stage_id: string,
     *     attempt: int,
     *     candidate_revision: string,
     *     evidence_kind: string,
     *     source_reference: string,
     *     source_digest: string,
     *     contract_digest?: string,
     *     exit_code?: int,
     *     workspace_mode?: string,
     *     environment_digest?: string,
     *     tree_after_command?: 'changed'|'unchanged',
     *     reused_from?: string
     * }
     *
     * Optional identity fields are omitted while null, so a claim recorded without them keeps its content address.
     */
    public function toArray(): array
    {
        $claim = [
            'task_id' => $this->taskId,
            'run_id' => $this->runId,
            'contract_revision' => $this->contractRevision,
            'execution_plan_digest' => $this->executionPlanDigest,
            'stage_id' => $this->stageId,
            'attempt' => $this->attempt,
            'candidate_revision' => $this->candidateRevision,
            'evidence_kind' => $this->kind->value,
            'source_reference' => $this->sourceReference,
            'source_digest' => $this->sourceDigest,
        ];
        if ($this->contractDigest !== null) {
            $claim['contract_digest'] = $this->contractDigest;
        }
        if ($this->exitCode !== null) {
            $claim['exit_code'] = $this->exitCode;
        }
        if ($this->workspaceMode !== null) {
            $claim['workspace_mode'] = $this->workspaceMode;
        }
        if ($this->environmentDigest !== null) {
            $claim['environment_digest'] = $this->environmentDigest;
        }
        if ($this->treeUnchanged !== null) {
            $claim['tree_after_command'] = $this->treeUnchanged ? 'unchanged' : 'changed';
        }
        if ($this->reusedFrom !== null) {
            $claim['reused_from'] = $this->reusedFrom;
        }

        return $claim;
    }
}
