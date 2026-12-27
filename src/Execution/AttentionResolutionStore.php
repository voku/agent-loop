<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\CanonicalJson;
use voku\AgentLoop\Workflow\WorkflowActorAttribution;

/** @internal Owner-side persistence used by the human workflow Attention transition. */
final readonly class AttentionResolutionStore
{
    public function __construct(private string $rootPath)
    {
    }

    public function record(
        ExecutionPlan $plan,
        AttentionRequest $attention,
        int $attempt,
        string $actor,
        ?string $response = null,
        ?string $route = null,
    ): AttentionResolution {
        $actor = WorkflowActorAttribution::normalize($actor, 'resolve execution Attention');
        if ($attention->taskId !== $plan->taskId || $attention->runId !== $plan->runId || $attention->stageId === null) {
            throw new RuntimeException('ATTENTION_MISMATCH: Attention does not belong to the current governed execution.');
        }
        $path = $this->path($plan->taskId, $attention->id);
        if (is_file($path)) {
            $existing = $this->load($plan->taskId, $attention->id);
            if ($existing->taskId === $plan->taskId
                && $existing->runId === $plan->runId
                && $existing->contractRevision === $plan->contractRevision
                && hash_equals($existing->executionPlanDigest, $plan->digest())
                && $existing->stageId === $attention->stageId
                && $existing->attempt === $attempt) {
                if ($existing->route !== $route) {
                    // The recorded route is the authoritative decision; a retry
                    // with another route must not change it silently.
                    throw new RuntimeException('ATTENTION_RESOLUTION_STALE: this Attention was already resolved with a different route.');
                }
                // The human decision for this exact attempt is already recorded,
                // but execution did not resume (for example the process stopped
                // between the record and the state write). That record is the
                // authoritative decision: a retry completes the transition with
                // it rather than overwriting it or failing for good. Callers read
                // the applied actor and response from the returned record.
                return $existing;
            }

            throw new RuntimeException('ATTENTION_RESOLUTION_STALE: refusing to overwrite an existing Attention resolution record.');
        }

        $resolution = new AttentionResolution(
            $attention->id,
            $plan->taskId,
            $plan->runId,
            $plan->contractRevision,
            $plan->digest(),
            $attention->stageId,
            $attempt,
            $actor,
            (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
            $response,
            $attention->kind,
            $route,
        );
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create Attention resolution directory: ' . $directory);
        }
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($tmp, CanonicalJson::pretty($resolution->toArray())) === false || !rename($tmp, $path)) {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
            throw new RuntimeException('Unable to persist Attention resolution: ' . $path);
        }

        return $resolution;
    }

    public function assertCurrent(
        ExecutionPlan $plan,
        AttentionRequest $attention,
        int $attempt,
    ): void {
        $resolution = $this->load($plan->taskId, $attention->id);
        if ($resolution->taskId !== $plan->taskId
            || $resolution->runId !== $plan->runId
            || $resolution->contractRevision !== $plan->contractRevision
            || !hash_equals($resolution->executionPlanDigest, $plan->digest())
            || $attention->stageId === null
            || $resolution->stageId !== $attention->stageId
            || $resolution->attempt !== $attempt) {
            throw new RuntimeException('ATTENTION_RESOLUTION_STALE: authoritative Attention resolution does not match the current execution attempt.');
        }
    }

    public function load(string $taskId, string $attentionId): AttentionResolution
    {
        $path = $this->path($taskId, $attentionId);
        $resolution = $this->loadPath($path);
        if ($resolution->taskId !== $taskId || $resolution->attentionId !== $attentionId) {
            throw new RuntimeException('ATTENTION_RESOLUTION_STALE: resolution identity does not match its requested task and Attention.');
        }

        return $resolution;
    }

    /** @return list<AttentionResolution> */
    public function listForTask(string $taskId): array
    {
        return $this->listIn((new ProjectLayout($this->rootPath))->executionAttentionResolutionsRoot($taskId), $taskId);
    }

    /**
     * The resolutions that can be read, and the files that cannot: for a reader that only looks back. The decision that is
     * due now is loaded by its id, which fails when it cannot be read.
     *
     * @return array{resolutions: list<AttentionResolution>, unreadable: list<string>}
     */
    public function readableForTask(string $taskId): array
    {
        return $this->readableIn((new ProjectLayout($this->rootPath))->executionAttentionResolutionsRoot($taskId), $taskId);
    }

    /**
     * The same for a current or an archived Run.
     *
     * @return array{resolutions: list<AttentionResolution>, unreadable: list<string>}
     */
    public function readableIn(string $directory, string $taskId): array
    {
        $read = ['resolutions' => [], 'unreadable' => []];
        foreach (self::fileNames($directory) as $entry) {
            try {
                $read['resolutions'][] = $this->loadListed($directory, $entry, $taskId);
            } catch (RuntimeException|InvalidArgumentException) {
                $read['unreadable'][] = $entry;
            }
        }

        return $read;
    }

    /**
     * The resolutions of a current or an archived Run, with the same checks.
     *
     * @return list<AttentionResolution>
     */
    public function listIn(string $directory, string $taskId): array
    {
        $resolutions = [];
        foreach (self::fileNames($directory) as $entry) {
            $resolutions[] = $this->loadListed($directory, $entry, $taskId);
        }
        usort($resolutions, static fn (AttentionResolution $left, AttentionResolution $right): int => strcmp($left->resolvedAt, $right->resolvedAt) ?: strcmp($left->attentionId, $right->attentionId));

        return $resolutions;
    }

    /** @return list<string> */
    private static function fileNames(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }
        $entries = scandir($directory);
        if ($entries === false) {
            throw new RuntimeException('Unable to list Attention resolutions.');
        }

        return array_values(preg_grep('/^[a-f0-9]{64}\.json$/D', $entries) ?: []);
    }

    private function loadListed(string $directory, string $entry, string $taskId): AttentionResolution
    {
        $path = $directory . '/' . $entry;
        if (is_link($path)) {
            throw new RuntimeException('Attention resolution must not be a symbolic link: ' . $path);
        }
        $resolution = $this->loadPath($path);
        if ($resolution->taskId !== $taskId || !hash_equals(substr($entry, 0, 64), hash('sha256', $resolution->attentionId))) {
            throw new RuntimeException('ATTENTION_RESOLUTION_STALE: resolution identity does not match its task and path.');
        }

        return $resolution;
    }

    private function loadPath(string $path): AttentionResolution
    {
        if (!is_file($path)) {
            throw new RuntimeException('ATTENTION_RESOLUTION_REQUIRED: human-owned Attention has no authoritative resolution record.');
        }
        $json = file_get_contents($path);
        if (!is_string($json)) {
            throw new RuntimeException('Unable to read Attention resolution: ' . $path);
        }
        try {
            $data = json_decode($json, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('ATTENTION_RESOLUTION_STALE: invalid Attention resolution JSON: ' . $path, 0, $exception);
        }
        if (!is_array($data) || ($data['schema_version'] ?? null) !== '1.0' || ($data['kind'] ?? null) !== 'execution_attention_resolution') {
            throw new RuntimeException('ATTENTION_RESOLUTION_STALE: unsupported Attention resolution schema: ' . $path);
        }
        $revision = $data['contract_revision'] ?? null;
        $attempt = $data['attempt'] ?? null;
        if (!is_int($revision) || $revision < 1 || !is_int($attempt) || $attempt < 1) {
            throw new RuntimeException('ATTENTION_RESOLUTION_STALE: invalid Attention resolution revision or attempt.');
        }
        $response = $data['response'] ?? null;
        if ($response !== null && !is_string($response)) {
            throw new RuntimeException('ATTENTION_RESOLUTION_STALE: invalid Attention response.');
        }

        $attentionKind = null;
        if (array_key_exists('attention_kind', $data)) {
            $attentionKind = is_string($data['attention_kind']) ? AttentionKind::tryFrom($data['attention_kind']) : null;
            if ($attentionKind === null) {
                throw new RuntimeException('ATTENTION_RESOLUTION_STALE: invalid Attention kind.');
            }
        }

        $route = null;
        if (array_key_exists('route', $data)) {
            if ($data['route'] !== AttentionResolution::ROUTE_REPAIR) {
                throw new RuntimeException('ATTENTION_RESOLUTION_STALE: invalid Attention resolution route.');
            }
            $route = AttentionResolution::ROUTE_REPAIR;
        }

        $actor = WorkflowActorAttribution::normalize(
            ExecutionArtifactValue::string($data['actor'] ?? null, $path . '#actor'),
            'resolve execution Attention',
        );

        return new AttentionResolution(
            ExecutionArtifactValue::string($data['attention_id'] ?? null, $path . '#attention_id'),
            ExecutionArtifactValue::string($data['task_id'] ?? null, $path . '#task_id'),
            ExecutionArtifactValue::string($data['run_id'] ?? null, $path . '#run_id'),
            $revision,
            ExecutionArtifactValue::sha256($data['execution_plan_digest'] ?? null, $path . '#execution_plan_digest'),
            ExecutionArtifactValue::string($data['stage_id'] ?? null, $path . '#stage_id'),
            $attempt,
            $actor,
            ExecutionArtifactValue::string($data['resolved_at'] ?? null, $path . '#resolved_at'),
            $response,
            $attentionKind,
            $route,
        );
    }

    private function path(string $taskId, string $attentionId): string
    {
        $digest = hash('sha256', $attentionId);

        return (new ProjectLayout($this->rootPath))->runChildFile(
            $taskId,
            'attention-resolutions/' . $digest . '.json',
        );
    }
}
