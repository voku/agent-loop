<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use DateTimeImmutable;
use DateTimeInterface;
use JsonException;
use RuntimeException;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\CanonicalJson;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentLoop\Run\PersistedJson;

final readonly class ReviewAcknowledgementStore
{
    private const string ARCHIVE = 'review-acknowledgements/archive';

    public function __construct(private string $rootPath)
    {
    }

    public function record(
        GovernedRun $run,
        TaskContract $contract,
        ImplementationSnapshot $implementation,
        string $reportSha256,
        string $acknowledgedBy,
        ?string $recordedBy = null,
    ): ReviewAcknowledgement {
        $recordedBy = WorkflowActorAttribution::recorder($recordedBy);
        $acknowledgedBy = trim($acknowledgedBy);
        if ($acknowledgedBy === '') {
            throw new RuntimeException('Review acknowledgement requires a named actor.');
        }
        if (str_starts_with($acknowledgedBy, 'standing:')) {
            throw new RuntimeException('The standing: actor prefix is reserved and cannot acknowledge a review.');
        }
        if (preg_match('/^sha256:[a-f0-9]{64}$/', $reportSha256) !== 1) {
            throw new RuntimeException('Review acknowledgement report identity must be a sha256 digest.');
        }
        if (
            $run->taskId !== $contract->taskId
            || $run->taskId !== $implementation->taskId
            || $run->contractRevision !== $contract->revision
            || $implementation->contractRevision !== $contract->revision
        ) {
            throw new RuntimeException('Review acknowledgement does not match the current Run / Contract / implementation boundary.');
        }
        TaskValidity::assertStillWanted($this->rootPath, $contract, 'Review acknowledgement');

        $path = $this->path($run->taskId);
        $existing = $this->load($path, $run->taskId);
        if ($existing !== null) {
            // A legacy reserved pseudo-actor has no acknowledgement authority.
            // Archive it even when the evidence boundary is unchanged, then let
            // a named reviewer record a new decision without erasing the audit.
            if (!str_starts_with($existing->acknowledgedBy, 'standing:')) {
                $sameBoundary = $existing->runId === $run->runId
                    && $existing->contractRevision === $contract->revision
                    && hash_equals($existing->implementationSnapshot, $implementation->digest)
                    && hash_equals($existing->reportSha256, $reportSha256);
                if ($sameBoundary) {
                    if ($existing->acknowledgedBy !== $acknowledgedBy) {
                        throw new RuntimeException(
                            'The current review report is already acknowledged by ' . $existing->acknowledgedBy . '.',
                        );
                    }
                    if ($existing->recordedBy !== $recordedBy) {
                        throw new RuntimeException(
                            'The current review report is already acknowledged with a different recorder; the existing record is kept unchanged.',
                        );
                    }

                    return $existing;
                }
            }

            $this->archive($existing);
        }

        $acknowledgement = new ReviewAcknowledgement(
            runId: $run->runId,
            taskId: $run->taskId,
            contractRevision: $contract->revision,
            implementationSnapshot: $implementation->digest,
            reportSha256: $reportSha256,
            acknowledgedBy: $acknowledgedBy,
            acknowledgedAt: (new DateTimeImmutable('now'))->format(DateTimeInterface::ATOM),
            path: $path,
            recordedBy: $recordedBy,
        );
        $this->write($acknowledgement);

        return $acknowledgement;
    }

    public function find(string $taskId): ?ReviewAcknowledgement
    {
        return $this->findAt($this->path($taskId), $taskId);
    }

    /** The acknowledgement of a current or an archived Run, with the same checks. */
    public function findAt(string $path, string $taskId): ?ReviewAcknowledgement
    {
        $acknowledgement = $this->load($path, $taskId);
        if ($acknowledgement !== null && str_starts_with($acknowledgement->acknowledgedBy, 'standing:')) {
            return null;
        }

        return $acknowledgement;
    }

    /**
     * The acknowledgements a later one of the same Run replaced, from the archive beside the one at $path, with the
     * same checks. The earliest first.
     *
     * @return list<ReviewAcknowledgement>
     */
    public function supersededAt(string $path, string $taskId): array
    {
        $directory = dirname($path) . '/' . self::ARCHIVE;
        $entries = is_dir($directory) ? scandir($directory) : [];
        if ($entries === false) {
            throw new RuntimeException('Unable to list review acknowledgements: ' . $directory);
        }
        $acknowledgements = [];
        foreach (preg_grep('/^[a-f0-9]{64}\.json$/D', $entries) ?: [] as $entry) {
            if (!(new ProjectLayout($this->rootPath))->isRunPathWithinRunsRoot($directory . '/' . $entry)) {
                throw new RuntimeException('Review acknowledgement is outside the runs directory: ' . $directory . '/' . $entry);
            }
            $acknowledgement = $this->findAt($directory . '/' . $entry, $taskId);
            if ($acknowledgement !== null) {
                $acknowledgements[] = $acknowledgement;
            }
        }
        usort($acknowledgements, static fn (ReviewAcknowledgement $left, ReviewAcknowledgement $right): int => strcmp($left->acknowledgedAt, $right->acknowledgedAt));

        return $acknowledgements;
    }

    private function load(string $path, string $taskId): ?ReviewAcknowledgement
    {
        if (!is_file($path)) {
            return null;
        }
        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            throw new RuntimeException('Unable to read review acknowledgement: ' . $path);
        }

        return $this->decode($contents, $path, $taskId);
    }

    public function path(string $taskId): string
    {
        return (new ProjectLayout($this->rootPath))->runFile($taskId, 'review-acknowledgement.json');
    }

    private function write(ReviewAcknowledgement $acknowledgement): void
    {
        $directory = dirname($acknowledgement->path);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create review acknowledgement directory: ' . $directory);
        }
        $this->atomicWrite($acknowledgement->path, CanonicalJson::pretty($acknowledgement->toArray()));
    }

    private function archive(ReviewAcknowledgement $acknowledgement): void
    {
        $json = CanonicalJson::pretty($acknowledgement->toArray());
        $layout = new ProjectLayout($this->rootPath);
        $directory = $layout->runDirectory($acknowledgement->taskId, self::ARCHIVE);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create review acknowledgement archive directory: ' . $directory);
        }
        $path = $layout->runChildFile(
            $acknowledgement->taskId,
            self::ARCHIVE . '/' . hash('sha256', $json) . '.json',
        );
        if (!is_file($path)) {
            $this->atomicWrite($path, $json);
        }
    }

    private function atomicWrite(string $path, string $contents): void
    {
        $temporary = $path . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($temporary, $contents) === false) {
            throw new RuntimeException('Unable to write temporary review acknowledgement: ' . $temporary);
        }
        if (!rename($temporary, $path)) {
            if (is_file($temporary) && !unlink($temporary)) {
                throw new RuntimeException('Unable to remove failed review acknowledgement temporary file: ' . $temporary);
            }
            throw new RuntimeException('Unable to publish review acknowledgement: ' . $path);
        }
    }

    private function decode(string $json, string $path, string $expectedTaskId): ReviewAcknowledgement
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Invalid review acknowledgement JSON in ' . $path . ': ' . $exception->getMessage(), 0, $exception);
        }
        if (
            !is_array($data)
            || ($data['schema_version'] ?? null) !== '1.0'
            || ($data['kind'] ?? null) !== 'review_acknowledgement'
        ) {
            throw new RuntimeException('Unsupported review acknowledgement schema in ' . $path . '.');
        }

        $taskId = PersistedJson::requiredString($data, 'task_id', $path);
        if ($taskId !== $expectedTaskId) {
            throw new RuntimeException('Review acknowledgement belongs to another task: ' . $path);
        }
        $revision = $data['contract_revision'] ?? null;
        if (!is_int($revision) || $revision < 1) {
            throw new RuntimeException('Review acknowledgement contract_revision must be positive in ' . $path . '.');
        }
        $snapshot = $this->digest($data['implementation_snapshot'] ?? null, 'implementation_snapshot', $path);
        $reportSha256 = $this->digest($data['report_sha256'] ?? null, 'report_sha256', $path);

        return new ReviewAcknowledgement(
            runId: PersistedJson::requiredString($data, 'run_id', $path),
            taskId: $taskId,
            contractRevision: $revision,
            implementationSnapshot: $snapshot,
            reportSha256: $reportSha256,
            acknowledgedBy: PersistedJson::requiredString($data, 'acknowledged_by', $path),
            acknowledgedAt: PersistedJson::requiredString($data, 'acknowledged_at', $path),
            path: $path,
            recordedBy: WorkflowActorAttribution::recorderFromRecord($data, $path),
        );
    }

    private function digest(mixed $value, string $name, string $path): string
    {
        if (!is_string($value) || preg_match('/^sha256:[a-f0-9]{64}$/', $value) !== 1) {
            throw new RuntimeException($path . ' requires ' . $name . ' to be a sha256 digest.');
        }

        return $value;
    }
}
