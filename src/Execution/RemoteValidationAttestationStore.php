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
 * A `declared` record (#1724) has no attesting human: the plan froze the project's remote acceptance coverage, which the
 * Contract approval authorized, and Loop observed that every job and step it maps to the listed commands succeeded in
 * the run. It names the observed jobs and steps and the `.agent-loop/init.json` blob at the base the coverage came from.
 *
 * @internal Owner-side evidence persistence.
 *
 * @phpstan-type Record array{task_id: string, run_id: string, contract_revision: int, execution_plan_digest: string, stage_id: string, attempt: int, candidate_revision: string, commands: list<string>, remote_run: array<string, mixed>, attested_by: string|null, attested_at: string, coverage?: string, observed_jobs?: array<string|int, mixed>, coverage_source?: array<string, mixed>}
 * @phpstan-type DeclaredCoverage array{observed_jobs: list<array{command: string, job: string, head_sha: string, conclusion: string, steps: list<array{name: string, conclusion: string}>}>, coverage_source: array{path: string, commit: string, blob: string|null}}
 */
final readonly class RemoteValidationAttestationStore
{
    public const string STATEMENT = 'The named human attests that this remote run executed the listed approved validation commands on the bound candidate. agent-loop checked the run passed, its repository and that its commit holds exactly the candidate tree; it did not observe which commands ran.';

    public const string COVERAGE_DECLARED = 'declared';

    public const string DECLARED_STATEMENT = 'No human attested this run. The Contract-approved remote acceptance coverage maps each listed command to CI jobs and steps; agent-loop observed that this run of the trusted workflow, on an allowed event and in the origin repository, ran on a commit holding exactly the bound candidate with the trusted workflow file unchanged from the base, and that every mapped job and step concluded success.';

    public function __construct(private string $rootPath)
    {
    }

    /**
     * @param list<non-empty-string> $commands
     * @param DeclaredCoverage|null $declared the observed declared coverage when no human attests (#1724)
     * @return non-empty-string the record's sha256 hex digest
     */
    public function record(StageExecutionBundle $bundle, RemoteValidationRun $run, array $commands, ?string $attestedBy, string $attestedAt, ?array $declared = null): string
    {
        if (($attestedBy === null) !== ($declared !== null)) {
            throw new RuntimeException('A remote validation record is either attested by a named human or observed on the declared coverage.');
        }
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
        if ($declared !== null) {
            // The human form keeps its exact keys; only a declared record names its coverage.
            $data = ['coverage' => self::COVERAGE_DECLARED, 'statement' => self::DECLARED_STATEMENT] + $declared + $data;
        }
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
     * @return Record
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
        foreach (['task_id', 'run_id', 'execution_plan_digest', 'stage_id', 'candidate_revision', 'attested_at'] as $key) {
            if (!is_string($data[$key] ?? null) || $data[$key] === '') {
                throw new RuntimeException('STALE_EVIDENCE: remote validation attestation lacks ' . $key . '.');
            }
        }
        // Either a named human attested it, or it is a declared record that names its observed jobs and coverage source.
        $declared = ($data['coverage'] ?? null) === self::COVERAGE_DECLARED;
        $attested = is_string($data['attested_by'] ?? null) && $data['attested_by'] !== '';
        if ($declared === $attested
            || ($declared && (!array_key_exists('attested_by', $data) || !is_array($data['observed_jobs'] ?? null) || !is_array($data['coverage_source'] ?? null)))
            || (!$declared && array_key_exists('coverage', $data))) {
            throw new RuntimeException('STALE_EVIDENCE: remote validation attestation names neither a human nor its declared coverage.');
        }
        if (!is_int($data['contract_revision'] ?? null) || !is_int($data['attempt'] ?? null) || !is_array($data['remote_run'] ?? null)) {
            throw new RuntimeException('STALE_EVIDENCE: remote validation attestation lacks its revision, attempt or run.');
        }

        /** @var Record $data */
        return $data;
    }

    /** @return array{record: Record, command: string, digest: string} */
    public function bound(ExecutionPlan $plan, StageResult $result, ExecutionEvidenceClaim $claim): array
    {
        if (preg_match('/^remote:([a-f0-9]{64}):(.+)$/s', $claim->sourceReference, $matches) !== 1
            || !hash_equals('sha256:' . hash('sha256', $claim->sourceReference), $claim->sourceDigest)) {
            throw new StageResultRejected('EVIDENCE_MISMATCH: remote validation evidence does not name its attestation.');
        }
        if ($result->outcome !== StageOutcome::PASS) {
            throw new StageResultRejected('EVIDENCE_MISMATCH: remote validation evidence stands only for a pass.');
        }
        $attestation = $this->load($plan->taskId, $matches[1]);
        if ($attestation['task_id'] !== $plan->taskId
            || $attestation['run_id'] !== $plan->runId
            || $attestation['contract_revision'] !== $plan->contractRevision
            || !hash_equals($attestation['execution_plan_digest'], $plan->digest())
            || $attestation['stage_id'] !== $result->stageId
            || $attestation['attempt'] !== $result->attempt
            || $attestation['candidate_revision'] !== $result->candidateRevision
            || !in_array($matches[2], $attestation['commands'], true)) {
            throw new StageResultRejected('STALE_EVIDENCE: the remote validation attestation does not bind this stage result.');
        }
        return ['record' => $attestation, 'command' => $matches[2], 'digest' => $matches[1]];
    }

    private function path(string $taskId, string $digest): string
    {
        if (preg_match('/^[a-f0-9]{64}$/', $digest) !== 1) {
            throw new RuntimeException('MISSING_EVIDENCE: invalid remote validation attestation digest: ' . $digest);
        }

        return (new ProjectLayout($this->rootPath))->runChildFile($taskId, 'remote-validation/' . $digest . '.json');
    }
}
