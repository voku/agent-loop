<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

use InvalidArgumentException;

final readonly class AttentionResolution
{
    /** The only recorded route: the human authorized one source-repair transition instead of a retry (#1528). */
    public const string ROUTE_REPAIR = 'repair';

    public string $attentionId;
    public string $taskId;
    public string $runId;
    public string $executionPlanDigest;
    public string $stageId;
    public string $actor;
    public string $resolvedAt;

    public function __construct(
        string $attentionId,
        string $taskId,
        string $runId,
        public int $contractRevision,
        string $executionPlanDigest,
        string $stageId,
        public int $attempt,
        string $actor,
        string $resolvedAt,
        public ?string $response = null,
        public ?AttentionKind $attentionKind = null,
        public ?string $route = null,
    ) {
        $this->attentionId = trim($attentionId);
        $this->taskId = trim($taskId);
        $this->runId = trim($runId);
        $this->executionPlanDigest = trim($executionPlanDigest);
        $this->stageId = trim($stageId);
        $this->actor = trim($actor);
        $this->resolvedAt = trim($resolvedAt);

        if ($this->attentionId === '' || $this->taskId === '' || $this->runId === '' || $this->stageId === '' || $this->actor === '' || $this->resolvedAt === '') {
            throw new InvalidArgumentException('Attention resolution requires non-empty identity, binding, actor, and timestamp fields.');
        }
        if ($this->contractRevision < 1 || $this->attempt < 1) {
            throw new InvalidArgumentException('Attention resolution requires positive Contract revision and attempt.');
        }
        if ($response !== null && (trim($response) === '' || strlen($response) > 4000)) {
            throw new InvalidArgumentException('Attention response must be non-empty and at most 4000 bytes.');
        }
        if ($route !== null && $route !== self::ROUTE_REPAIR) {
            throw new InvalidArgumentException('Attention resolution route must be absent or "repair".');
        }
        if (preg_match('/^sha256:[a-f0-9]{64}$/', $this->executionPlanDigest) !== 1) {
            throw new InvalidArgumentException('Attention resolution requires an execution-plan sha256 digest.');
        }
    }

    /**
     * `attention_kind` is written only when known; a resolution recorded before
     * the kind was kept has none and still loads. `route` is written only for an
     * authorized repair; a resolution without it resumes the stopped stage.
     *
     * @return array<string, int|string|null>
     */
    public function toArray(): array
    {
        $data = [
            'schema_version' => '1.0',
            'kind' => 'execution_attention_resolution',
            'attention_id' => $this->attentionId,
            'task_id' => $this->taskId,
            'run_id' => $this->runId,
            'contract_revision' => $this->contractRevision,
            'execution_plan_digest' => $this->executionPlanDigest,
            'stage_id' => $this->stageId,
            'attempt' => $this->attempt,
            'actor' => $this->actor,
            'resolved_at' => $this->resolvedAt,
            'response' => $this->response,
        ];
        if ($this->attentionKind !== null) {
            $data['attention_kind'] = $this->attentionKind->value;
        }
        if ($this->route !== null) {
            $data['route'] = $this->route;
        }

        return $data;
    }
}
