<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

use JsonException;
use RuntimeException;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\CanonicalJson;

/**
 * Immutable, content-addressed records of a human attesting that a remote CI run validated a governed candidate (#1602).
 *
 * The record binds the run (provider, repository, run, attempt, head commit, workflow) to the exact Run, plan, stage,
 * attempt and candidate, and lists the approved commands the human says the run covers. Loop checked the run's facts
 * before writing; the command coverage is the human's attestation, not something Loop observed.
 *
 * @internal Owner-side evidence persistence.
 */
final readonly class RemoteValidationAttestationStore
{
    public const string STATEMENT = 'The named human attests that this remote run executed the listed approved validation commands on the bound candidate. agent-loop checked the run passed, its repository and that its commit holds exactly the candidate tree; it did not observe which commands ran.';

    public function __construct(private string $rootPath)
    {
    }

    /**
     * @param list<non-empty-string> $commands
     * @return non-empty-string the record's sha256 hex digest
     */
    public function record(StageExecutionBundle $bundle, RemoteValidationRun $run, array $commands, string $attestedBy, string $attestedAt): string
    {
        $data = [
            'schema_version' => '1.0',
            'kind' => 'remote_validation_attestation',
            'task_id' => $bundle->taskId,
            'run_id' => $bundle->runId,
            'contract_revision' => $bundle->contractRevision,
            'execution_plan_digest' => $bundle->executionPlanDigest,
            'stage_id' => $bundle->stageId,
            'attempt' => $bundle->attempt,
            'candidate_revision' => $bundle->candidateRevision,
            'commands' => $commands,
            'remote_run' => $run->toArray(),
            'attested_by' => $attestedBy,
            'attested_at' => $attestedAt,
            'statement' => self::STATEMENT,
        ];
        $json = CanonicalJson::pretty($data);
        $digest = hash('sha256', $json);
        $path = $this->path($bundle->taskId, $digest);
        if (is_file($path)) {
            return $digest;
        }
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create remote validation directory: ' . $directory);
        }
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($tmp, $json) === false || !rename($tmp, $path)) {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
            throw new RuntimeException('Unable to persist remote validation attestation: ' . $path);
        }

        return $digest;
    }

    /**
     * Loads a record and proves its content still hashes to `$digest`.
     *
     * @return array{task_id: string, run_id: string, contract_revision: int, execution_plan_digest: string, stage_id: string, attempt: int, candidate_revision: string, commands: list<string>, remote_run: array<string, mixed>, attested_by: string, attested_at: string}
     */
    public function load(string $taskId, string $digest): array
    {
        $path = $this->path($taskId, $digest);
        $json = is_file($path) ? file_get_contents($path) : false;
        if (!is_string($json)) {
            throw new RuntimeException('MISSING_EVIDENCE: remote validation attestation does not exist: ' . $digest);
        }
        if (!hash_equals($digest, hash('sha256', $json))) {
            throw new RuntimeException('STALE_EVIDENCE: remote validation attestation does not match its digest.');
        }
        try {
            $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('STALE_EVIDENCE: invalid remote validation attestation JSON.', 0, $exception);
        }
        if (!is_array($data) || ($data['schema_version'] ?? null) !== '1.0' || ($data['kind'] ?? null) !== 'remote_validation_attestation') {
            throw new RuntimeException('STALE_EVIDENCE: unsupported remote validation attestation schema.');
        }
        $commands = $data['commands'] ?? null;
        if (!is_array($commands) || !array_is_list($commands) || array_filter($commands, static fn (mixed $command): bool => !is_string($command) || $command === '') !== []) {
            throw new RuntimeException('STALE_EVIDENCE: remote validation attestation lists no commands.');
        }
        foreach (['task_id', 'run_id', 'execution_plan_digest', 'stage_id', 'candidate_revision', 'attested_by', 'attested_at'] as $key) {
            if (!is_string($data[$key] ?? null) || $data[$key] === '') {
                throw new RuntimeException('STALE_EVIDENCE: remote validation attestation lacks ' . $key . '.');
            }
        }
        if (!is_int($data['contract_revision'] ?? null) || !is_int($data['attempt'] ?? null) || !is_array($data['remote_run'] ?? null)) {
            throw new RuntimeException('STALE_EVIDENCE: remote validation attestation lacks its revision, attempt or run.');
        }

        /** @var array{task_id: string, run_id: string, contract_revision: int, execution_plan_digest: string, stage_id: string, attempt: int, candidate_revision: string, commands: list<string>, remote_run: array<string, mixed>, attested_by: string, attested_at: string} $data */
        return $data;
    }

    private function path(string $taskId, string $digest): string
    {
        if (preg_match('/^[a-f0-9]{64}$/', $digest) !== 1) {
            throw new RuntimeException('MISSING_EVIDENCE: invalid remote validation attestation digest: ' . $digest);
        }

        return (new ProjectLayout($this->rootPath))->runChildFile($taskId, 'remote-validation/' . $digest . '.json');
    }
}
