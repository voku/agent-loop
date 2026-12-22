<?php

declare(strict_types=1);

namespace voku\AgentLoop\Run;

use DateTimeImmutable;
use DateTimeInterface;
use JsonException;
use RuntimeException;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskValidity;
use voku\AgentLoop\Workflow\WorkflowActorAttribution;
use voku\AgentSession\Session;

final class RunVerificationReceiptStore
{
    public function __construct(private readonly string $rootPath)
    {
    }

    /**
     * @param list<array{command: string, status: string, exit_code: int|null, executed_at: string|null, recorded_by: string|null, duration_ms: int|null}> $obligations
     */
    public function record(
        GovernedRun $run,
        TaskContract $contract,
        Session $session,
        string $implementationSnapshot,
        string $verdict,
        array $obligations,
    ): RunVerificationReceipt {
        foreach ($obligations as &$obligation) {
            if ($obligation['recorded_by'] !== null) {
                $obligation['recorded_by'] = WorkflowActorAttribution::normalize(
                    $obligation['recorded_by'],
                    'record verification evidence',
                );
            }
        }
        unset($obligation);
        if (!in_array($verdict, ['satisfied', 'unsatisfied', 'accepted_risk'], true)) {
            throw new RuntimeException('Verification receipt verdict must be satisfied, unsatisfied, or accepted_risk.');
        }
        if (preg_match('/^sha256:[a-f0-9]{64}$/', $implementationSnapshot) !== 1) {
            throw new RuntimeException('Verification receipt implementation snapshot must be a sha256 digest.');
        }
        if ($contract->taskId !== $run->taskId || $session->taskId !== $run->taskId) {
            throw new RuntimeException('Verification receipt task lineage does not match governed Run.');
        }
        if ((new RunRetirementStore($this->rootPath))->findForRun($run) !== null) {
            throw new RuntimeException('Verification receipt refused: governed Run is retired.');
        }
        TaskValidity::assertStillWanted($this->rootPath, $contract, 'Verification receipt');
        if ($contract->revision !== $run->contractRevision) {
            throw new RuntimeException('Verification receipt Contract revision does not match governed Run.');
        }
        $contractHash = hash_file('sha256', $contract->path);
        if ($contractHash === false || !hash_equals($run->contractSource['sha256'], 'sha256:' . $contractHash)) {
            throw new RuntimeException('Verification receipt Contract digest does not match governed Run.');
        }
        if ($contract->validation === []) {
            throw new RuntimeException('Governed Contract has no verification obligations.');
        }
        $commands = array_column($obligations, 'command');
        if ($commands !== $contract->validation) {
            throw new RuntimeException('Verification receipt obligations do not exactly match Contract validation order.');
        }

        $record = fn (): RunVerificationReceipt => $this->persist($run, $contract, $session, $implementationSnapshot, $verdict, $obligations);

        return $verdict === 'unsatisfied'
            ? $record()
            : (new ExecutionStateStore($this->rootPath))->withNoPendingAttention($run->taskId, $run->runId, $record);
    }

    /**
     * @param list<array{command: string, status: string, exit_code: int|null, executed_at: string|null, recorded_by: string|null, duration_ms: int|null}> $obligations
     */
    private function persist(
        GovernedRun $run,
        TaskContract $contract,
        Session $session,
        string $implementationSnapshot,
        string $verdict,
        array $obligations,
    ): RunVerificationReceipt {
        $supersedes = [];
        $existing = $this->find($run->taskId);
        if ($existing !== null) {
            if (
                $existing->runId !== $run->runId
                || $existing->contractRevision !== $contract->revision
                || $existing->contractSha256 !== $run->contractSource['sha256']
            ) {
                throw new RuntimeException('Governed Run already has a different final verification receipt.');
            }

            if (
                $existing->implementationSnapshot === $implementationSnapshot
                && $existing->verdict === $verdict
                && $existing->obligations === $obligations
                && $existing->sourceSessionId === $session->id
            ) {
                return $existing;
            }

            // A receipt attests one implementation, so a changed implementation needs a new receipt
            // rather than a rewritten one. Work can legitimately continue after a first finish - the
            // closing Run's own review gate can demand a follow-up change - and refusing to re-verify
            // would seal the Run: `workflow close` would fail forever on evidence that no longer
            // matches the code. The successor therefore supersedes its predecessor and carries the
            // whole chain, so nothing that was attested is lost. Run identity and the approved
            // Contract stay immutable: a different Run or Contract is still refused above.
            $supersedes = [...$existing->supersedes, $existing->asSupersededEntry()];
        }

        $receipt = new RunVerificationReceipt(
            $run->runId,
            $run->taskId,
            $contract->revision,
            $run->contractSource['sha256'],
            $verdict,
            $obligations,
            $session->id,
            (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
            $this->path($run->taskId),
            $implementationSnapshot,
            $supersedes,
        );
        $this->write($receipt);

        return $receipt;
    }

    public function find(string $taskId): ?RunVerificationReceipt
    {
        return $this->findAt($this->path($taskId), $taskId);
    }

    /** The receipt of a current or an archived Run, with the same checks. */
    public function findAt(string $path, string $taskId): ?RunVerificationReceipt
    {
        if (!is_file($path)) {
            return null;
        }
        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            throw new RuntimeException('Unable to read run verification receipt: ' . $path);
        }

        return $this->decode($contents, $path, $taskId);
    }

    public function path(string $taskId): string
    {
        return (new ProjectLayout($this->rootPath))->runFile($taskId, 'verification.json');
    }

    private function write(RunVerificationReceipt $receipt): void
    {
        $directory = dirname($receipt->path);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create run verification directory: ' . $directory);
        }
        $tmp = $receipt->path . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($tmp, CanonicalJson::pretty($receipt->toArray())) === false || !rename($tmp, $receipt->path)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to write run verification receipt: ' . $receipt->path);
        }
    }

    private function decode(string $json, string $path, string $expectedTaskId): RunVerificationReceipt
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Invalid run verification receipt JSON in ' . $path . ': ' . $exception->getMessage(), 0, $exception);
        }
        $schema = is_array($data) ? ($data['schema_version'] ?? null) : null;
        if (!is_array($data) || !in_array($schema, ['1.0', '1.1', '1.2'], true) || ($data['kind'] ?? null) !== 'run_verification_receipt') {
            throw new RuntimeException('Unsupported run verification receipt schema in ' . $path . '.');
        }
        $taskId = PersistedJson::requiredString($data, 'task_id', $path);
        if ($taskId !== $expectedTaskId) {
            throw new RuntimeException('Verification receipt task id does not match requested task: ' . $path);
        }
        $revision = $data['contract_revision'] ?? null;
        if (!is_int($revision) || $revision < 1) {
            throw new RuntimeException('Verification receipt contract_revision must be positive in ' . $path . '.');
        }
        $sha = PersistedJson::requiredString($data, 'contract_sha256', $path);
        if (preg_match('/^sha256:[a-f0-9]{64}$/', $sha) !== 1) {
            throw new RuntimeException('Verification receipt contract_sha256 is invalid in ' . $path . '.');
        }
        $implementationSnapshot = null;
        if ($schema === '1.1' || $schema === '1.2') {
            $implementationSnapshot = PersistedJson::requiredString($data, 'implementation_snapshot', $path);
            if (preg_match('/^sha256:[a-f0-9]{64}$/', $implementationSnapshot) !== 1) {
                throw new RuntimeException('Verification receipt implementation_snapshot is invalid in ' . $path . '.');
            }
        }
        $verdict = PersistedJson::requiredString($data, 'verdict', $path);
        if (!in_array($verdict, ['satisfied', 'unsatisfied', 'accepted_risk'], true)) {
            throw new RuntimeException('Verification receipt verdict is invalid in ' . $path . '.');
        }
        $obligations = $data['obligations'] ?? null;
        if (!is_array($obligations)) {
            throw new RuntimeException('Verification receipt obligations must be an array in ' . $path . '.');
        }
        $normalized = [];
        foreach ($obligations as $obligation) {
            if (!is_array($obligation)) {
                throw new RuntimeException('Verification receipt obligation must be an object in ' . $path . '.');
            }
            $command = PersistedJson::requiredString($obligation, 'command', $path . '#obligation');
            $status = PersistedJson::requiredString($obligation, 'status', $path . '#obligation');
            if (!in_array($status, ['passed', 'failed', 'missing'], true)) {
                throw new RuntimeException('Verification receipt obligation status is invalid in ' . $path . '.');
            }
            $exitCode = $obligation['exit_code'] ?? null;
            if ($exitCode !== null && (!is_int($exitCode) || $exitCode < 0)) {
                throw new RuntimeException('Verification receipt obligation exit_code is invalid in ' . $path . '.');
            }
            $duration = $obligation['duration_ms'] ?? null;
            if ($duration !== null && (!is_int($duration) || $duration < 0)) {
                throw new RuntimeException('Verification receipt obligation duration_ms is invalid in ' . $path . '.');
            }
            $normalized[] = [
                'command' => $command,
                'status' => $status,
                'exit_code' => $exitCode,
                'executed_at' => $this->nullableString($obligation['executed_at'] ?? null, $path . '#obligation.executed_at'),
                'recorded_by' => $this->nullableActor($obligation['recorded_by'] ?? null, $path . '#obligation.recorded_by'),
                'duration_ms' => $duration,
            ];
        }

        return new RunVerificationReceipt(
            PersistedJson::requiredString($data, 'run_id', $path),
            $taskId,
            $revision,
            $sha,
            $verdict,
            $normalized,
            PersistedJson::requiredString($data, 'source_session_id', $path),
            PersistedJson::requiredString($data, 'verified_at', $path),
            $path,
            $implementationSnapshot,
            $this->supersedesField($data, $path),
        );
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return list<array{implementation_snapshot: string|null, verdict: string, source_session_id: string, verified_at: string}>
     */
    private function supersedesField(array $data, string $path): array
    {
        $raw = $data['supersedes'] ?? [];
        if (!is_array($raw)) {
            throw new RuntimeException('Verification receipt supersedes must be an array in ' . $path . '.');
        }

        $entries = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                throw new RuntimeException('Verification receipt supersedes entry must be an object in ' . $path . '.');
            }

            $snapshot = $this->nullableString($entry['implementation_snapshot'] ?? null, $path . '#supersedes.implementation_snapshot');
            if ($snapshot !== null && preg_match('/^sha256:[a-f0-9]{64}$/', $snapshot) !== 1) {
                throw new RuntimeException('Verification receipt supersedes implementation_snapshot is invalid in ' . $path . '.');
            }

            $verdict = PersistedJson::requiredString($entry, 'verdict', $path . '#supersedes');
            if (!in_array($verdict, ['satisfied', 'unsatisfied', 'accepted_risk'], true)) {
                throw new RuntimeException('Verification receipt supersedes verdict is invalid in ' . $path . '.');
            }

            $entries[] = [
                'implementation_snapshot' => $snapshot,
                'verdict' => $verdict,
                'source_session_id' => PersistedJson::requiredString($entry, 'source_session_id', $path . '#supersedes'),
                'verified_at' => PersistedJson::requiredString($entry, 'verified_at', $path . '#supersedes'),
            ];
        }

        return $entries;
    }

    private function nullableString(mixed $value, string $path): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || trim($value) === '') {
            throw new RuntimeException($path . ' must be null or non-empty string.');
        }

        return trim($value);
    }

    private function nullableActor(mixed $value, string $path): ?string
    {
        $actor = $this->nullableString($value, $path);

        return $actor === null ? null : WorkflowActorAttribution::normalize($actor, 'read verification evidence');
    }
}
