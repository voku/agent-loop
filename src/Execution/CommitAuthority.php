<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

/**
 * What agent-loop's governed pipeline says about committing the candidate (#1481).
 *
 * One owner for both the stage prompt's commit rule and the `commit_authority` fact that `pipeline status`
 * projects, so the two cannot drift. It is a projection, not enforcement: it grants nothing and does not
 * override host, sandbox or repository rules. There is deliberately no "allowed" verdict: the absence of a
 * pipeline restriction is not permission to commit.
 */
final readonly class CommitAuthority
{
    public const string DENIED = 'denied';
    public const string UNKNOWN = 'unknown';

    public const string REASON_PIPELINE_OWNS_CANDIDATE = 'pipeline_owns_candidate';
    public const string REASON_NO_PIPELINE_RESTRICTION = 'no_pipeline_restriction';

    private function __construct(
        public string $status,
        public string $reasonCode,
        public string $reason,
    ) {
    }

    /** While the pipeline has not completed, it owns the uncommitted candidate; a commit would change it. */
    public static function activePipeline(): self
    {
        return new self(
            self::DENIED,
            self::REASON_PIPELINE_OWNS_CANDIDATE,
            'The governed pipeline owns the uncommitted candidate. Its stages forbid commits, and a commit would change the candidate under review.',
        );
    }

    /** After the pipeline completes, agent-loop places no pipeline restriction; that is not permission. */
    public static function completedPipeline(): self
    {
        return new self(
            self::UNKNOWN,
            self::REASON_NO_PIPELINE_RESTRICTION,
            'The governed pipeline is complete and places no commit restriction. That is not permission: host, sandbox and repository rules still apply.',
        );
    }

    /** The commit rule every stage prompt carries: stage prompts exist only while the pipeline is active. */
    public static function stageInstruction(bool $mutatingAgentStage): string
    {
        return $mutatingAgentStage
            ? 'Do not commit, push, merge, or rewrite unrelated work. Do not modify files outside the approved scope except disposable task-local work checks in a scratch area explicitly permitted by task or repository instructions. Scratch permission does not authorize other edits outside the approved scope or override host and sandbox restrictions.'
            : 'Do not commit, push, merge, rewrite unrelated work, or modify files outside the approved scope.';
    }

    /**
     * @return array{status: string, reason_code: string, reason: string, task_id: string, run_id: string}
     */
    public function toArray(string $taskId, string $runId): array
    {
        return [
            'status' => $this->status,
            'reason_code' => $this->reasonCode,
            'reason' => $this->reason,
            'task_id' => $taskId,
            'run_id' => $runId,
        ];
    }
}
