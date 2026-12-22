<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

/**
 * What agent-loop's governed pipeline says about committing the candidate (#1481).
 *
 * One owner for both the stage prompt's commit rule and the `commit_authority` fact that `pipeline status`
 * projects, so the two cannot drift. It is a projection, not enforcement: it grants nothing and does not
 * override host, sandbox or repository rules. There is deliberately no "allowed" verdict: the absence of a
 * pipeline restriction is not permission to commit. `publish_candidate_only` (#1724) is the one narrow exception the
 * pipeline itself names: the exact candidate may be published for trusted CI, nothing more.
 */
final readonly class CommitAuthority
{
    public const string DENIED = 'denied';
    public const string UNKNOWN = 'unknown';
    /** Remote acceptance (#1724): only the exact candidate may be committed and pushed, nothing else. */
    public const string PUBLISH_CANDIDATE_ONLY = 'publish_candidate_only';

    public const string REASON_PIPELINE_OWNS_CANDIDATE = 'pipeline_owns_candidate';
    public const string REASON_NO_PIPELINE_RESTRICTION = 'no_pipeline_restriction';
    public const string REASON_NO_ACTIVE_PIPELINE = 'no_active_pipeline';
    public const string REASON_PIPELINE_STATE_UNREADABLE = 'pipeline_state_unreadable';
    public const string REASON_REMOTE_ACCEPTANCE_PUBLICATION = 'remote_acceptance_publication';
    /** A completed pipeline compared with a checkout that still holds the base, not the reviewed candidate (#1615). */
    public const string REASON_CANDIDATE_NOT_ADOPTED = 'candidate_not_adopted';

    /** Pipeline states in which the pipeline owns the uncommitted candidate. */
    private const array ACTIVE_STATES = ['not_started', 'in_progress', 'waiting_for_attention', 'candidate_changed'];

    /**
     * States that confirm there is no pipeline to own a candidate: no Run, or an approved Contract without a Run. A
     * stale plan or a legacy Run is not among them: such a Run may still own an uncommitted candidate, so it reads as
     * unreadable until the Run ends (#1481).
     */
    private const array ABSENT_STATES = ['none', 'selected'];

    /** @param array{base_commit: string, candidate_revision: string}|null $publication */
    private function __construct(
        public string $status,
        public string $reasonCode,
        public string $reason,
        public ?array $publication = null,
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

    /**
     * A completed pipeline whose compared checkout still holds the base on the approved scope (#1615): the reviewed
     * candidate lives in another worktree. A commit here would not contain it, so it stays denied until it is adopted.
     */
    public static function candidateNotAdopted(): self
    {
        return new self(
            self::DENIED,
            self::REASON_CANDIDATE_NOT_ADOPTED,
            'The governed pipeline is complete, but this checkout still holds the base, not the reviewed candidate. Adopt the reviewed candidate from its worktree first; a commit here would not contain it.',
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

    /**
     * While a Run that froze remote acceptance waits at verify for its CI evidence (#1724), the host may publish exactly
     * the candidate so trusted CI can run on it, and nothing else.
     */
    public static function remoteAcceptancePublication(string $baseCommit, string $candidateRevision): self
    {
        return new self(
            self::PUBLISH_CANDIDATE_ONLY,
            self::REASON_REMOTE_ACCEPTANCE_PUBLICATION,
            sprintf(
                'The governed pipeline waits at verify for trusted CI evidence of candidate %s. It allows exactly one thing: commit exactly the candidate tree with the base %s as its parent and push that commit fast-forward (no force) to the branch the host is authorized to push. It grants no other commit, push, pull request, merge, approval or repair; host, sandbox and repository rules still apply.',
                $candidateRevision,
                $baseCommit,
            ),
            ['base_commit' => $baseCommit, 'candidate_revision' => $candidateRevision],
        );
    }

    /**
     * The one policy for `pipeline status <task-id>` and `pipeline status --all` (#1481). A complete pipeline is
     * checked first, so a closed Run reads the same in both views; an ended (retired or verified) Run then has no
     * active pipeline; only a recognised active state is denied. Anything unrecognised cannot be determined.
     * `$publication` is the remote acceptance publication an in-progress Run waits for at verify (#1724), if any.
     * `$candidateNotAdopted` says that a `candidate_changed` pipeline is complete and its compared checkout still
     * holds the base (#1615); it only changes the reason a commit is denied.
     *
     * @param array{base_commit: string, candidate_revision: string}|null $publication
     */
    public static function forPipelineState(string $pipelineState, bool $runEnded, ?array $publication = null, bool $candidateNotAdopted = false): self
    {
        if ($pipelineState === 'complete') {
            return self::completedPipeline();
        }
        if ($runEnded || in_array($pipelineState, self::ABSENT_STATES, true)) {
            return self::noActivePipeline();
        }
        if ($pipelineState === 'in_progress' && $publication !== null) {
            return self::remoteAcceptancePublication($publication['base_commit'], $publication['candidate_revision']);
        }
        if ($candidateNotAdopted && $pipelineState === 'candidate_changed') {
            return self::candidateNotAdopted();
        }
        if (in_array($pipelineState, self::ACTIVE_STATES, true)) {
            return self::activePipeline();
        }

        return self::unreadable();
    }

    /** Confirmed absence: no Run, an approved Contract without a Run, or a Run that ended. Not permission. */
    public static function noActivePipeline(): self
    {
        return new self(
            self::UNKNOWN,
            self::REASON_NO_ACTIVE_PIPELINE,
            'No governed pipeline is active for this task. That is not permission: host, sandbox and repository rules still apply.',
        );
    }

    /** The pipeline state could not be determined; this never means that no pipeline is active. */
    public static function unreadable(): self
    {
        return new self(
            self::UNKNOWN,
            self::REASON_PIPELINE_STATE_UNREADABLE,
            'The governed pipeline state could not be read, so an active pipeline cannot be ruled out. Treat it as unknown, never as permission.',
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
     * @return array{status: string, reason_code: string, reason: string, task_id: string, run_id: string|null, base_commit?: string, candidate_revision?: string}
     */
    public function toArray(string $taskId, ?string $runId): array
    {
        return [
            'status' => $this->status,
            'reason_code' => $this->reasonCode,
            'reason' => $this->reason,
            'task_id' => $taskId,
            'run_id' => $runId,
        ] + ($this->publication ?? []);
    }
}
