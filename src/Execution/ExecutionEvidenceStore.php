<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

use DateTimeImmutable;
use DateTimeInterface;
use JsonException;
use RuntimeException;
use Throwable;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\CanonicalJson;

/** @internal Owner-side evidence persistence; external hosts submit references, not records. */
final readonly class ExecutionEvidenceStore
{
    public function __construct(private string $rootPath)
    {
    }

    /** @return non-empty-string */
    public function referenceFor(ExecutionEvidenceClaim $claim): string
    {
        return 'execution-evidence:sha256:' . hash('sha256', CanonicalJson::pretty($claim->toArray()));
    }

    /** @return non-empty-string */
    public function record(ExecutionEvidenceClaim $claim): string
    {
        $reference = $this->referenceFor($claim);
        $record = new ExecutionEvidenceRecord(
            $reference,
            $claim,
            (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
        );
        $path = $this->path($claim->taskId, $reference);
        if (is_file($path)) {
            $existing = $this->load($claim->taskId, $reference);
            if ($existing->claim->toArray() !== $claim->toArray()) {
                throw new RuntimeException('EVIDENCE_MISMATCH: owner evidence reference already exists with different content.');
            }

            return $reference;
        }

        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create execution evidence directory: ' . $directory);
        }
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($tmp, CanonicalJson::pretty($record->toArray())) === false || !rename($tmp, $path)) {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
            throw new RuntimeException('Unable to persist execution evidence: ' . $path);
        }

        return $reference;
    }

    public function assertCurrent(
        string $reference,
        ExecutionEvidenceKind $kind,
        ExecutionPlan $plan,
        string $stageId,
        int $attempt,
        string $candidateRevision,
    ): ExecutionEvidenceClaim {
        $record = $this->load($plan->taskId, $reference);
        $claim = $record->claim;
        if ($claim->taskId !== $plan->taskId
            || $claim->runId !== $plan->runId
            || $claim->contractRevision !== $plan->contractRevision
            || !hash_equals($claim->executionPlanDigest, $plan->digest())
            || $claim->stageId !== $stageId
            || $claim->attempt !== $attempt
            || $claim->candidateRevision !== $candidateRevision
            || ($claim->kind !== $kind && !($kind === ExecutionEvidenceKind::VALIDATION && $claim->kind === ExecutionEvidenceKind::VALIDATION_REUSED))) {
            throw new RuntimeException('STALE_EVIDENCE: owner evidence does not match the current execution binding.');
        }
        if ($claim->kind === ExecutionEvidenceKind::VALIDATION_REUSED) {
            $this->assertReusedSource($claim);
        }

        return $claim;
    }

    /**
     * Finds an executed, passing validation of the same Run that the given identity may reuse.
     *
     * Every identity must be equal: Run, Contract revision and content, execution plan, candidate, exact command and
     * validation environment, and the source must have run in place, exited 0 and left the workspace tree unchanged.
     * A source that lacks any of these fields, cannot be read, or does not match its content address is skipped, so
     * the caller executes rather than fails. Reused claims are never sources themselves.
     */
    public function findReusableValidation(
        string $taskId,
        string $runId,
        int $contractRevision,
        string $executionPlanDigest,
        string $candidateRevision,
        string $command,
        string $contractDigest,
        string $environmentDigest,
    ): ?ExecutionEvidenceRecord {
        foreach ($this->readableRecords($taskId) as $record) {
            $claim = $record->claim;
            if ($claim->kind === ExecutionEvidenceKind::VALIDATION
                && $claim->reusedFrom === null
                && $claim->taskId === $taskId
                && $claim->runId === $runId
                && $claim->contractRevision === $contractRevision
                && hash_equals($claim->executionPlanDigest, $executionPlanDigest)
                && $claim->candidateRevision === $candidateRevision
                && $claim->sourceReference === trim($command)
                && $claim->exitCode === 0
                && $claim->workspaceMode === ExecutionEvidenceClaim::WORKSPACE_IN_PLACE
                && $claim->treeUnchanged === true
                && $claim->contractDigest !== null && hash_equals($claim->contractDigest, $contractDigest)
                && $claim->environmentDigest !== null && hash_equals($claim->environmentDigest, $environmentDigest)) {
                return $record;
            }
        }

        return null;
    }

    /**
     * Counts the current Run's validation claims that executed a command and those that reused an earlier result.
     *
     * @return array{executed: int, reused: int}
     */
    public function validationCounts(string $taskId, string $runId, string $executionPlanDigest): array
    {
        $counts = ['executed' => 0, 'reused' => 0];
        foreach ($this->readableRecords($taskId) as $record) {
            $claim = $record->claim;
            if ($claim->runId !== $runId || !hash_equals($claim->executionPlanDigest, $executionPlanDigest)) {
                continue;
            }
            if ($claim->kind === ExecutionEvidenceKind::VALIDATION) {
                ++$counts['executed'];
            } elseif ($claim->kind === ExecutionEvidenceKind::VALIDATION_REUSED) {
                ++$counts['reused'];
            }
        }

        return $counts;
    }

    /**
     * Every evidence record of the task that loads and matches its content address, in reference order. Corrupt,
     * foreign or unreadable record files are skipped: callers use this only to avoid work, never to refuse it.
     *
     * @return list<ExecutionEvidenceRecord>
     */
    private function readableRecords(string $taskId): array
    {
        // An unsafe task evidence directory is a real fault and propagates; only individual records are skipped.
        $directory = dirname($this->path($taskId, 'execution-evidence:sha256:' . str_repeat('0', 64)));
        $files = is_dir($directory) ? (glob($directory . '/*.json') ?: []) : [];
        sort($files, SORT_STRING);
        $records = [];
        foreach ($files as $file) {
            if (preg_match('/\/([a-f0-9]{64})\.json\z/', $file, $matches) !== 1) {
                continue;
            }
            try {
                $records[] = $this->load($taskId, 'execution-evidence:sha256:' . $matches[1]);
            } catch (Throwable) {
                continue;
            }
        }

        return $records;
    }

    /** A reused claim stands only while its source is a current executed in-place pass of the same command, Run and candidate. */
    private function assertReusedSource(ExecutionEvidenceClaim $claim): void
    {
        try {
            $source = $this->load($claim->taskId, (string) $claim->reusedFrom)->claim;
        } catch (RuntimeException $exception) {
            throw new RuntimeException('STALE_EVIDENCE: reused validation evidence names an unreadable source claim.', 0, $exception);
        }
        if ($source->kind !== ExecutionEvidenceKind::VALIDATION
            || $source->runId !== $claim->runId
            || $source->contractRevision !== $claim->contractRevision
            || !hash_equals($source->executionPlanDigest, $claim->executionPlanDigest)
            || $source->candidateRevision !== $claim->candidateRevision
            || $source->sourceReference !== $claim->sourceReference
            || $source->exitCode !== 0
            || $source->workspaceMode !== ExecutionEvidenceClaim::WORKSPACE_IN_PLACE) {
            throw new RuntimeException('STALE_EVIDENCE: reused validation evidence does not match its source claim.');
        }
    }

    private function load(string $taskId, string $reference): ExecutionEvidenceRecord
    {
        $path = $this->path($taskId, $reference);
        if (!is_file($path)) {
            throw new RuntimeException('MISSING_EVIDENCE: owner evidence reference does not exist: ' . $reference);
        }
        $json = file_get_contents($path);
        if (!is_string($json)) {
            throw new RuntimeException('Unable to read execution evidence: ' . $path);
        }
        try {
            $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('STALE_EVIDENCE: invalid execution evidence JSON.', 0, $exception);
        }
        if (!is_array($data) || ($data['schema_version'] ?? null) !== '1.0' || ($data['kind'] ?? null) !== 'execution_evidence') {
            throw new RuntimeException('STALE_EVIDENCE: unsupported execution evidence schema.');
        }
        $contractRevision = $data['contract_revision'] ?? null;
        $attempt = $data['attempt'] ?? null;
        if (!is_int($contractRevision) || $contractRevision < 1 || !is_int($attempt) || $attempt < 1) {
            throw new RuntimeException('STALE_EVIDENCE: invalid execution evidence revision or attempt.');
        }
        $kind = ExecutionEvidenceKind::tryFrom(ExecutionArtifactValue::string($data['evidence_kind'] ?? null, $path . '#evidence_kind'));
        if (!$kind instanceof ExecutionEvidenceKind) {
            throw new RuntimeException('STALE_EVIDENCE: unsupported execution evidence kind.');
        }
        $claim = new ExecutionEvidenceClaim(
            ExecutionArtifactValue::string($data['task_id'] ?? null, $path . '#task_id'),
            ExecutionArtifactValue::string($data['run_id'] ?? null, $path . '#run_id'),
            $contractRevision,
            ExecutionArtifactValue::sha256($data['execution_plan_digest'] ?? null, $path . '#execution_plan_digest'),
            ExecutionArtifactValue::string($data['stage_id'] ?? null, $path . '#stage_id'),
            $attempt,
            ExecutionArtifactValue::string($data['candidate_revision'] ?? null, $path . '#candidate_revision'),
            $kind,
            ExecutionArtifactValue::string($data['source_reference'] ?? null, $path . '#source_reference'),
            ExecutionArtifactValue::sha256($data['source_digest'] ?? null, $path . '#source_digest'),
            isset($data['contract_digest']) ? ExecutionArtifactValue::sha256($data['contract_digest'], $path . '#contract_digest') : null,
            $this->optionalExitCode($data, $path),
            isset($data['workspace_mode']) ? ExecutionArtifactValue::string($data['workspace_mode'], $path . '#workspace_mode') : null,
            isset($data['environment_digest']) ? ExecutionArtifactValue::sha256($data['environment_digest'], $path . '#environment_digest') : null,
            $this->optionalTreeUnchanged($data, $path),
            isset($data['reused_from']) ? ExecutionArtifactValue::string($data['reused_from'], $path . '#reused_from') : null,
        );
        $record = new ExecutionEvidenceRecord(
            ExecutionArtifactValue::string($data['reference'] ?? null, $path . '#reference'),
            $claim,
            ExecutionArtifactValue::string($data['recorded_at'] ?? null, $path . '#recorded_at'),
        );
        $expected = $this->referenceFor($claim);
        if (!hash_equals($expected, $record->reference) || !hash_equals($reference, $record->reference)) {
            throw new RuntimeException('STALE_EVIDENCE: execution evidence reference does not match persisted content.');
        }

        return $record;
    }

    /** @param array<mixed> $data */
    private function optionalExitCode(array $data, string $path): ?int
    {
        if (!array_key_exists('exit_code', $data)) {
            return null;
        }
        if (!is_int($data['exit_code']) || $data['exit_code'] < 0) {
            throw new RuntimeException('STALE_EVIDENCE: invalid execution evidence exit code: ' . $path);
        }

        return $data['exit_code'];
    }

    /** @param array<mixed> $data */
    private function optionalTreeUnchanged(array $data, string $path): ?bool
    {
        if (!array_key_exists('tree_after_command', $data)) {
            return null;
        }

        return match ($data['tree_after_command']) {
            'unchanged' => true,
            'changed' => false,
            default => throw new RuntimeException('STALE_EVIDENCE: invalid execution evidence tree observation: ' . $path),
        };
    }

    private function path(string $taskId, string $reference): string
    {
        if (preg_match('/^execution-evidence:sha256:([a-f0-9]{64})$/', $reference, $matches) !== 1) {
            throw new RuntimeException('MISSING_EVIDENCE: invalid owner evidence reference: ' . $reference);
        }

        return (new ProjectLayout($this->rootPath))->runChildFile(
            $taskId,
            'execution-evidence/' . $matches[1] . '.json',
        );
    }
}
