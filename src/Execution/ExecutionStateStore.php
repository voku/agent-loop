<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;
use JsonException;
use RuntimeException;
use voku\AgentRecallCompiler\Review\BlindSpotFinding;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\Run\CanonicalJson;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunVerificationReceipt;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;

final readonly class ExecutionStateStore
{
    /**
     * The default review budget: every this-many-th `changes_required` of a Run (counted across its review stages) needs a
     * human decision before the Run continues; the count is not reset by Attention resolution or recovery, so the next
     * prompt comes after another full set. A project may configure another finite budget, which the execution plan
     * freezes (`ExecutionPlan::reviewAttentionEvery()`).
     */
    public const int MAX_REVIEW_ROUNDS = 3;

    /**
     * Consecutive failed runs of one candidate-validation stage that stopped at the same declared command before a
     * human decides (#1518). Counted per stage; see MAX_CONSECUTIVE_VALIDATION_FAILURES for failures of any command.
     */
    public const int MAX_VALIDATION_FAILURES = 3;

    /**
     * Consecutive failed runs of one candidate-validation stage after which a human decides whatever failed (#1518).
     * MAX_VALIDATION_FAILURES bounds a repair that keeps failing the same declared command; a sequence whose failing
     * command changes (an environment fix exposing the next problem, then a candidate defect) keeps repairing until
     * this absolute bound, so changing diagnostics cannot loop forever.
     */
    public const int MAX_CONSECUTIVE_VALIDATION_FAILURES = 2 * self::MAX_VALIDATION_FAILURES;

    /** The sentence a review-budget Attention's message opens with; the review's own text follows it. */
    private const string REVIEW_BUDGET_MESSAGE = 'Review requested changes in %d rounds; a human decides how to continue.';

    public function __construct(private string $rootPath)
    {
    }

    /**
     * The findings of a review-budget Attention after a round with several of them, each as `<stage id>: <summary>`
     * on one line, in plan order; an empty list for every other message. A single review's text follows the opening
     * sentence on the same line, so no text a stage writes there reads as this form.
     *
     * @return list<string>
     */
    public static function roundFindings(string $attentionMessage): array
    {
        $opening = str_replace('%d', '\d+', preg_quote(self::REVIEW_BUDGET_MESSAGE, '/'));
        if (preg_match('/\A' . $opening . '\n(.+)\z/s', $attentionMessage, $match) !== 1) {
            return [];
        }
        $findings = explode("\n", $match[1]);

        return count($findings) > 1 ? $findings : [];
    }

    public function prepare(ExecutionPlan $plan): ExecutionState
    {
        $lock = $this->acquireLock($plan->taskId);
        try {
            return $this->prepareUnlocked($plan);
        } finally {
            $this->releaseLock($lock);
        }
    }

    public function projection(ExecutionPlan $plan): ExecutionProjection
    {
        return $this->projectionFromState($plan, $this->loadForPlan($plan));
    }

    /**
     * Project persisted state without preparing it: null when no state exists
     * yet; state bound to another plan throws, as projection() would refuse it.
     */
    public function observeProjection(ExecutionPlan $plan): ?ExecutionProjection
    {
        $state = $this->find($plan->taskId);
        if ($state === null) {
            return null;
        }
        $this->assertBinding($state, $plan);

        return $this->projectionFromState($plan, $state);
    }

    public function assertEvidenceClaim(ExecutionPlan $plan, ExecutionEvidenceClaim $claim): void
    {
        $lock = $this->acquireLock($plan->taskId);
        try {
            $state = $this->find($plan->taskId) ?? $this->prepareUnlocked($plan);
            $this->assertBinding($state, $plan);
            try {
                $this->authority()->assertClaimCurrent($plan, $state, $claim);
            } catch (StageResultRejected $refused) {
                // StageResultRejected names a refused stage result; an evidence claim keeps the plain type.
                throw new RuntimeException($refused->getMessage(), 0, $refused);
            }
        } finally {
            $this->releaseLock($lock);
        }
    }

    public function accept(ExecutionPlan $plan, StageResult $result): ExecutionProjection
    {
        $lock = $this->acquireLock($plan->taskId);
        try {
            $state = $this->find($plan->taskId) ?? $this->prepareUnlocked($plan);
            $this->assertBinding($state, $plan);

            foreach ($state->history as $index => $accepted) {
                if ($accepted->result->submissionId !== $result->submissionId) {
                    continue;
                }
                if ($accepted->result->toArray() !== $result->toArray()) {
                    throw new StageResultRejected('Stage submission id was already accepted with different content: ' . $result->submissionId);
                }
                if ($this->isStaleAfterRecovery($state, $index)) {
                    throw new StageResultRejected('STALE_STAGE_RESULT: accepted stage result predates the latest candidate recovery and cannot be replayed.');
                }

                return $this->projectionFromState($plan, $state);
            }

            if ($state->attention !== null) {
                throw new RuntimeException('Execution is waiting for Attention ' . $state->attention->id . '.');
            }
            if ($state->currentStageId === null) {
                throw new RuntimeException('Execution plan is already complete.');
            }
            $this->assertResultBinding($state, $plan, $result);
            // The current stage, or another stage of the open review round.
            $stage = $plan->stage($result->stageId);
            $this->authority()->assertAcceptable($plan, $state, $stage, $result);
            $acceptedAt = $this->now();
            $history = $state->history;

            // A review round takes one verdict per stage, in any order (#1868). While a stage has none the first such
            // stage in plan order is current; the complete round goes on only if every verdict is a pass, and
            // otherwise to one rework for all of them.
            $roundVerdict = $stage->reviewRound && in_array($result->outcome, [StageOutcome::PASS, StageOutcome::CHANGES_REQUIRED], true);
            $roundVerdicts = $roundVerdict ? [$stage->id => $result] + $plan->roundVerdicts($history) : [];
            $roundOpen = $roundVerdict ? array_values(array_diff($plan->reviewRound(), array_keys($roundVerdicts))) : [];
            $roundRejected = array_filter($roundVerdicts, static fn (StageResult $verdict): bool => $verdict->outcome === StageOutcome::CHANGES_REQUIRED);
            // The result a due review budget stops on: this one, or for a round that ends with a pass the changes_required
            // accepted last before it. A round counts once, and only when it is complete.
            $rejected = match (true) {
                !$roundVerdict => $result->outcome === StageOutcome::CHANGES_REQUIRED ? $result : null,
                $roundOpen !== [] || $roundRejected === [] => null,
                $result->outcome === StageOutcome::CHANGES_REQUIRED => $result,
                default => $this->latestOf($roundRejected, $history),
            };
            $reviewRounds = $plan->changesRequiredRounds([...array_map(static fn (AcceptedStageResult $accepted): StageResult => $accepted->result, $history), $result]);
            $reviewRoundsExhausted = $rejected !== null && $reviewRounds % $plan->reviewAttentionEvery() === 0;
            $repairStageId = $stage->transitions[StageOutcome::FAILED->value] ?? null;
            // A failed verify establishes failure, not its cause (#1528): it never
            // repairs source on its own; the human decides at its Attention.
            $validationRepair = $stage->kind === ExecutionStageKind::DETERMINISTIC
                && $stage->id !== 'verify'
                && $result->outcome === StageOutcome::FAILED
                && $repairStageId !== null
                && $plan->stage($repairStageId)->mayMutate;
            // A repair that keeps failing the same deterministic validation is
            // not converging; without a bound an unattended host would loop.
            $validationFailures = $validationRepair ? $this->consecutiveFailures($stage->id, $history) + 1 : 0;
            // Read the failed command once, now, and keep it on the accepted result (#1586): the streak counts
            // stored signatures only, so later damage to earlier evidence cannot change it.
            $failureSignature = $validationRepair ? $this->failureSignature($plan, $result) : null;
            $sameFailures = $validationRepair ? $this->sameFailureStreak($stage->id, $history, $failureSignature) : 0;
            $sameCommandBound = $validationRepair && $sameFailures % self::MAX_VALIDATION_FAILURES === 0;
            $validationRepairsExhausted = $sameCommandBound
                || ($validationRepair && $validationFailures % self::MAX_CONSECUTIVE_VALIDATION_FAILURES === 0);
            $capHandoff = null;
            // The result an Attention is about and resumes from: the review the budget stops on, else this one.
            $stopped = $reviewRoundsExhausted ? $rejected : $result;
            // What the budget decision shows of the review: after a round with several findings each of them, named
            // by its stage in plan order, so the human does not decide on the last one alone.
            // Each of them is one line after the opening sentence, the form roundFindings() reads; one finding follows
            // the sentence on its line, as before.
            $rejectedSummary = ' ' . $stopped->summary;
            if ($reviewRoundsExhausted && count($roundRejected) > 1) {
                $rejectedSummary = "\n" . implode("\n", array_map(
                    static fn (string $stageId): string => trim($stageId . ': ' . preg_replace('/\s+/', ' ', trim($roundRejected[$stageId]->summary))),
                    array_values(array_filter($plan->reviewRound(), static fn (string $stageId): bool => isset($roundRejected[$stageId]))),
                ));
            }
            if ($reviewRoundsExhausted || $validationRepairsExhausted) {
                // The cap cannot turn a stage-illegal outcome into durable Attention.
                $stage->next($result->outcome);
                $reworkStageId = $plan->stage($stopped->stageId)->next($stopped->outcome);
                // Keep that stage's findings as the handoff to its rework stage:
                // once a human resolves the cap, that stage resumes with them.
                $capHandoff = new HandoffEnvelope(
                    $plan->taskId,
                    $plan->runId,
                    $plan->contractRevision,
                    $stopped->stageId,
                    $reworkStageId,
                    $result->candidateRevision,
                    $plan->digest(),
                    $stopped->artifactReferences,
                    $stopped->validationReferences,
                    $acceptedAt,
                );
            }
            if ($reviewRoundsExhausted || $validationRepairsExhausted || (!$validationRepair && in_array($result->outcome, [StageOutcome::BLOCKED, StageOutcome::NEEDS_CLARIFICATION, StageOutcome::FAILED], true))) {
                $attention = new AttentionRequest(
                    'attention:' . bin2hex(random_bytes(8)),
                    $plan->taskId,
                    $plan->runId,
                    match (true) {
                        $reviewRoundsExhausted => AttentionKind::REVIEW_CHANGES_REQUIRED,
                        $validationRepairsExhausted => AttentionKind::VALIDATION_CONFLICT,
                        $result->outcome === StageOutcome::NEEDS_CLARIFICATION => AttentionKind::CLARIFICATION_REQUIRED,
                        default => AttentionKind::RUNNER_FAILED,
                    },
                    match (true) {
                        $reviewRoundsExhausted => trim(sprintf(self::REVIEW_BUDGET_MESSAGE, $reviewRounds) . $rejectedSummary),
                        // Name the bound that fired (#1586): the same declared command, or any cause.
                        $validationRepairsExhausted && $sameCommandBound => trim(sprintf('%s failed the same way %d times in a row (same declared command, or could not complete); a human decides how to continue. %s', $stage->id, $sameFailures, $result->summary)),
                        $validationRepairsExhausted => trim(sprintf('%s failed %d times in a row with changing failures (limit %d for any cause); a human decides how to continue. %s', $stage->id, $validationFailures, self::MAX_CONSECUTIVE_VALIDATION_FAILURES, $result->summary)),
                        default => trim($result->summary) !== '' ? trim($result->summary) : 'Execution stage requires human attention.',
                    },
                    $stopped->stageId,
                    $acceptedAt,
                );
                $history[] = new AcceptedStageResult($result, $capHandoff, $acceptedAt, $failureSignature, $validationRepair);
                $next = new ExecutionState(
                    $state->taskId,
                    $state->runId,
                    $state->contractRevision,
                    $state->executionPlanDigest,
                    // The stage and attempt the Attention is about; outside a review round that is the current stage.
                    $stopped->stageId,
                    $stopped->attempt,
                    $result->candidateRevision,
                    $attention,
                    $history,
                    $state->recoveryHistory,
                    $state->lastAttentionId,
                    $this->routedReviewAttentionIdsAfterAccept($plan, $state, $stage->id, $stopped->stageId),
                    $this->routedValidationAttentionIdsAfterAccept($plan, $state, $stage->id, $result->outcome, $stopped->stageId),
                );
                $this->write($next);

                return $this->projectionFromState($plan, $next);
            }

            $nextStageId = $stage->next($result->outcome);
            if ($roundVerdict) {
                // The plan keeps the chain's transitions: the round leaves where its last stage's pass leads, or to rework.
                $round = $plan->reviewRound();
                $nextStageId = $roundOpen[0] ?? ($roundRejected === []
                    ? $plan->stage(end($round) ?: $stage->id)->next(StageOutcome::PASS)
                    : $stage->next(StageOutcome::CHANGES_REQUIRED));
            }
            $handoff = new HandoffEnvelope(
                $plan->taskId,
                $plan->runId,
                $plan->contractRevision,
                $stage->id,
                $nextStageId,
                $result->candidateRevision,
                $plan->digest(),
                $result->artifactReferences,
                $result->validationReferences,
                $acceptedAt,
            );
            $history[] = new AcceptedStageResult($result, $handoff, $acceptedAt, $failureSignature, $validationRepair);
            $nextAttempt = $nextStageId === null ? 0 : $this->attemptFor($nextStageId, $history);
            $next = new ExecutionState(
                $state->taskId,
                $state->runId,
                $state->contractRevision,
                $state->executionPlanDigest,
                $nextStageId,
                $nextAttempt,
                $result->candidateRevision,
                null,
                $history,
                $state->recoveryHistory,
                $this->carriedAttentionId($plan, $state, $stage->id, $nextStageId),
                $this->routedReviewAttentionIdsAfterAccept($plan, $state, $stage->id, $nextStageId),
                $this->routedValidationAttentionIdsAfterAccept($plan, $state, $stage->id, $result->outcome, $nextStageId),
            );
            $this->write($next);

            return $this->projectionFromState($plan, $next);
        } finally {
            $this->releaseLock($lock);
        }
    }

    /**
     * Reopen a completed execution on the same approved plan after the owner
     * has proven a different current workspace candidate.
     *
     * @param list<string> $changedFiles
     */
    public function recoverCompleted(
        ExecutionPlan $plan,
        string $previousCandidateRevision,
        string $observedCandidateRevision,
        array $changedFiles,
        ?string $candidateWorkspace = null,
    ): ExecutionProjection {
        $lock = $this->acquireLock($plan->taskId);
        try {
            $state = $this->find($plan->taskId) ?? $this->prepareUnlocked($plan);
            $this->assertBinding($state, $plan);

            if (hash_equals($state->candidateRevision, $observedCandidateRevision)) {
                return $this->projectionFromState($plan, $state);
            }

            $lastRecovery = $state->recoveryHistory[array_key_last($state->recoveryHistory)] ?? null;
            if (is_array($lastRecovery)
                && hash_equals($lastRecovery['previous_candidate_revision'], $previousCandidateRevision)
                && hash_equals($lastRecovery['observed_candidate_revision'], $observedCandidateRevision)
                && $state->candidateRevision === $previousCandidateRevision
                && $state->currentStageId === 'build'
                && $state->currentAttempt === $lastRecovery['build_attempt']) {
                return $this->projectionFromState($plan, $state);
            }

            // A run waiting at the deterministic verify stage has passed every
            // agent stage, so its candidate can change the same way a completed
            // one can; recovery invalidates those passes in both cases.
            $verifyPending = $state->currentStageId === 'verify'
                && $state->attention === null
                && $plan->stage('verify')->kind === ExecutionStageKind::DETERMINISTIC;
            // A run waiting at a review stage has an accepted candidate that no
            // review has seen yet; a changed workspace makes that review stale before
            // it starts, so recovery reopens build the same way (#1407).
            $reviewPending = !$verifyPending && self::waitsAtReviewStage($plan, $state);
            if (($state->currentStageId !== null && !$verifyPending && !$reviewPending) || $state->attention !== null) {
                throw new RuntimeException('RECOVERY_BLOCKED: only a completed execution, or one waiting at a review stage or at verify after its candidate passed, can recover a changed candidate.');
            }
            if (!hash_equals($state->candidateRevision, $previousCandidateRevision)) {
                throw new RuntimeException('STALE_CANDIDATE: completed execution candidate changed while recovery was being evaluated.');
            }
            if ($changedFiles === []) {
                throw new RuntimeException('RECOVERY_BLOCKED: candidate revisions differ but no unambiguous changed files were observed.');
            }

            $lastAccepted = $state->history[array_key_last($state->history)] ?? null;
            if ($verifyPending) {
                // A verify that already failed on this candidate, and whose Attention
                // was resolved back to verify, does not change what the reviews passed.
                $lastAccepted = null;
                foreach (array_reverse($state->history) as $accepted) {
                    if ($accepted->result->stageId === 'verify'
                        && $accepted->result->outcome !== StageOutcome::PASS
                        && hash_equals($accepted->result->candidateRevision, $state->candidateRevision)) {
                        continue;
                    }
                    $lastAccepted = $accepted;
                    break;
                }
                if (!$lastAccepted instanceof AcceptedStageResult
                    || $lastAccepted->result->outcome !== StageOutcome::PASS
                    || $plan->stage($lastAccepted->result->stageId)->kind !== ExecutionStageKind::AGENT
                    || !hash_equals($lastAccepted->result->candidateRevision, $state->candidateRevision)) {
                    throw new RuntimeException('RECOVERY_BLOCKED: execution waiting at verify has no final agent-stage PASS bound to its accepted candidate.');
                }
            } elseif (!$reviewPending && (!$lastAccepted instanceof AcceptedStageResult
                || $lastAccepted->result->stageId !== 'verify'
                || $lastAccepted->result->outcome !== StageOutcome::PASS
                || !hash_equals($lastAccepted->result->candidateRevision, $state->candidateRevision)
                || $plan->stage('verify')->kind !== ExecutionStageKind::DETERMINISTIC)) {
                throw new RuntimeException('RECOVERY_BLOCKED: completed execution has no final PASS verification bound to its accepted candidate.');
            }

            $build = $plan->stage('build');
            if ($build->kind !== ExecutionStageKind::AGENT || !$build->mayMutate) {
                throw new RuntimeException('RECOVERY_BLOCKED: execution plan has no mutating agent build stage.');
            }
            $this->assertRecoveryCandidateInput(
                $plan,
                $previousCandidateRevision,
                $observedCandidateRevision,
                $changedFiles,
                $candidateWorkspace,
            );
            $this->assertSafeChangedFiles($changedFiles);
            $attempt = $this->attemptFor('build', $state->history);
            $recoveryHistory = $state->recoveryHistory;
            $recoveryHistory[] = [
                'recovered_at' => $this->now(),
                'previous_candidate_revision' => $previousCandidateRevision,
                'observed_candidate_revision' => $observedCandidateRevision,
                'changed_files' => $changedFiles,
                'history_count' => count($state->history),
                'build_attempt' => $attempt,
            ];
            $routedReviewAttentionIds = $state->routedReviewAttentionIds;
            if ($reviewPending && $state->lastAttentionId !== null) {
                // A review resumed after a resolved Attention holds the human's answer
                // only as last_attention_id. Recovery reopens build before that review
                // ran, so the answer is routed on to the rebuilt build and the review's
                // next run, as a capped review's response is.
                $resolution = (new AttentionResolutionStore($this->rootPath))->load($plan->taskId, $state->lastAttentionId);
                if ($resolution->taskId !== $plan->taskId
                    || $resolution->runId !== $plan->runId
                    || $resolution->contractRevision !== $plan->contractRevision
                    || !hash_equals($resolution->executionPlanDigest, $plan->digest())) {
                    throw new RuntimeException('ATTENTION_RESOLUTION_STALE: the review response being recovered does not match the current execution.');
                }
                if ($resolution->stageId === $state->currentStageId) {
                    $routedReviewAttentionIds = $this->appendRoutedReviewAttentionId($routedReviewAttentionIds, $resolution->attentionId);
                }
            }
            $next = new ExecutionState(
                $state->taskId,
                $state->runId,
                $state->contractRevision,
                $state->executionPlanDigest,
                'build',
                $attempt,
                $state->candidateRevision,
                null,
                $state->history,
                $recoveryHistory,
                // A human response routed to a review or validation stays pending until that
                // stage passes; recovery from a review stage reopens build before it did.
                routedReviewAttentionIds: $routedReviewAttentionIds,
                routedValidationAttentionIds: $state->routedValidationAttentionIds,
            );
            $this->write($next);

            return $this->projectionFromState($plan, $next);
        } finally {
            $this->releaseLock($lock);
        }
    }

    /**
     * Whether the execution waits, without Attention, at a read-only agent stage
     * (a review) whose predecessor passed on the accepted candidate. That review
     * has not started yet; a workspace that no longer holds the candidate would
     * spend it on content that is not governed.
     */
    public static function waitsAtReviewStage(ExecutionPlan $plan, ExecutionState $state): bool
    {
        if ($state->currentStageId === null || $state->attention !== null) {
            return false;
        }
        $stage = $plan->stage($state->currentStageId);
        if ($stage->kind !== ExecutionStageKind::AGENT || $stage->mayMutate) {
            return false;
        }
        // A review that stopped for Attention on this candidate (blocked, needs
        // clarification, failed) and was resumed after its resolution still waits
        // on the candidate its predecessor passed, as at verify above.
        // A result of another stage of the same review round is not a predecessor either: whatever it says, this
        // review still waits on the candidate the validation before the round passed.
        foreach (array_reverse($state->history) as $accepted) {
            $sibling = $stage->reviewRound && $accepted->result->stageId !== $stage->id && $plan->stage($accepted->result->stageId)->reviewRound;
            if (($sibling || ($accepted->result->stageId === $stage->id && $accepted->result->outcome !== StageOutcome::PASS))
                && hash_equals($accepted->result->candidateRevision, $state->candidateRevision)) {
                continue;
            }

            return $accepted->result->outcome === StageOutcome::PASS
                && hash_equals($accepted->result->candidateRevision, $state->candidateRevision);
        }

        return false;
    }

    /**
     * Null for a resolution without a route. For the repair route, the stage it resumes, or a refusal unless the
     * pending Attention is this attempt's stopped verify of the current candidate and the plan declares the route.
     */
    private function verifyRepairTarget(ExecutionPlan $plan, ExecutionState $state, ?string $route): ?string
    {
        if ($route === null) {
            return null;
        }
        if ($route !== AttentionResolution::ROUTE_REPAIR) {
            throw new RuntimeException('ATTENTION_ROUTE_INVALID: unknown Attention resolution route ' . $route . '.');
        }
        $attention = $state->attention;
        $repairStageId = $attention === null ? null : self::verifyRepairStage($plan, $attention);
        $last = $state->history === [] ? null : $state->history[array_key_last($state->history)]->result;
        if ($repairStageId === null
            || $state->currentStageId !== 'verify'
            || $last === null
            || $last->stageId !== 'verify'
            || $last->attempt !== $state->currentAttempt
            || $last->outcome !== StageOutcome::BLOCKED
            || !hash_equals($last->candidateRevision, $state->candidateRevision)) {
            throw new RuntimeException('ATTENTION_ROUTE_INVALID: source repair can be authorized only for the current stopped verify of a plan with a frozen validation policy, on its unchanged candidate.');
        }

        return $repairStageId;
    }

    /**
     * The mutation stage a human may authorize one source repair to from this Attention (#1528), or null: only a
     * stopped verify of a plan that froze a validation policy, whose route back to build the plan itself declares.
     * The Attention's own result is checked separately against the state.
     */
    public static function verifyRepairStage(ExecutionPlan $plan, AttentionRequest $attention): ?string
    {
        if ($plan->validationPolicy === null
            || $attention->kind !== AttentionKind::RUNNER_FAILED
            || $attention->stageId !== 'verify') {
            return null;
        }
        $stage = $plan->stage('verify');
        $repairStageId = $stage->kind === ExecutionStageKind::DETERMINISTIC
            ? ($stage->transitions[StageOutcome::FAILED->value] ?? null)
            : null;

        return $repairStageId !== null && $plan->stage($repairStageId)->mayMutate ? $repairStageId : null;
    }

    public function resolveAttention(ExecutionPlan $plan, string $attentionId, ?string $actor = null, ?string $response = null, ?\voku\AgentLoop\Workflow\WorkflowAttentionProjection $reviewed = null, ?string $route = null): ExecutionProjection
    {
        $lock = $this->acquireLock($plan->taskId);
        try {
            $state = $this->find($plan->taskId) ?? $this->prepareUnlocked($plan);
            $this->assertBinding($state, $plan);
            if ($state->attention === null || $state->attention->id !== $attentionId) {
                // The first sentence stays stable for callers that match it; the ids say which Attention to resolve.
                throw new RuntimeException(sprintf(
                    'No matching pending Attention exists for this execution. Requested: %s; pending: %s.',
                    $attentionId,
                    $state->attention === null ? 'none' : $state->attention->id,
                ));
            }
            if ($state->currentStageId === null) {
                throw new RuntimeException('Completed execution cannot resolve stage Attention.');
            }
            if ($reviewed !== null && ($reviewed->attention->id !== $attentionId
                || $reviewed->attention->runId !== $state->runId
                || $reviewed->contractRevision !== $state->contractRevision
                || !hash_equals($reviewed->executionPlanDigest, $state->executionPlanDigest)
                || $reviewed->attempt !== $state->currentAttempt
                || $reviewed->candidateRevision !== $state->candidateRevision
                || $reviewed->headCommit !== GitWorkTree::headCommit($this->rootPath))) {
                throw new RuntimeException('ATTENTION_RESOLUTION_STALE: reviewed execution state has changed.');
            }
            if ($route !== null) {
                // Refused before anything is recorded: a repair needs its legal route on this exact attempt.
                $this->verifyRepairTarget($plan, $state, $route);
            }
            $resolutions = new AttentionResolutionStore($this->rootPath);
            if ($actor !== null) {
                $resolutions->record(
                    $plan,
                    $state->attention,
                    $state->currentAttempt,
                    $actor,
                    $response,
                    $route,
                );
            }
            $resolutions->assertCurrent(
                $plan,
                $state->attention,
                $state->currentAttempt,
            );
            // The persisted resolution, not the caller, decides the route: a recovery resumes what was recorded, and a
            // caller that names another route is refused even without an actor, rather than silently overruled.
            $recordedRoute = $resolutions->load($plan->taskId, $attentionId)->route;
            if ($route !== null && $route !== $recordedRoute) {
                throw new RuntimeException('ATTENTION_RESOLUTION_STALE: this Attention was already resolved with a different route.');
            }
            $repairStageId = $this->verifyRepairTarget($plan, $state, $recordedRoute);

            // A review that exhausted its rounds still requested changes. Once a
            // human resolves that, the Run follows the review's own changes route
            // (e.g. back to build) so a fix made after the Attention can become
            // the next candidate; repeating the review would only re-judge the
            // old one. A capped validation repair resumes its mutation stage for
            // the same reason. Every other Attention resumes the stage that raised it.
            $resumeStageId = $state->currentStageId;
            $resumeAttempt = $state->currentAttempt + 1;
            if ($repairStageId !== null) {
                $resumeStageId = $repairStageId;
                $resumeAttempt = $this->attemptFor($repairStageId, $state->history);
            } elseif (in_array($state->attention->kind, [AttentionKind::REVIEW_CHANGES_REQUIRED, AttentionKind::VALIDATION_CONFLICT], true)) {
                $reworkStageId = $plan->stage($state->currentStageId)->repairRoute();
                if ($reworkStageId === null) {
                    throw new RuntimeException('Stage ' . $state->currentStageId . ' has no repair route to resume.');
                }
                $resumeStageId = $reworkStageId;
                $resumeAttempt = $this->attemptFor($reworkStageId, $state->history);
            } elseif ($plan->stage($state->currentStageId)->reviewRound) {
                // The round is still open: its first stage without a verdict is current again, as before the Attention.
                $verdicts = $plan->roundVerdicts($state->history);
                foreach ($plan->reviewRound() as $roundStageId) {
                    if (!isset($verdicts[$roundStageId])) {
                        $resumeStageId = $roundStageId;
                        $resumeAttempt = $this->attemptFor($roundStageId, $state->history);

                        break;
                    }
                }
            }

            $next = new ExecutionState(
                $state->taskId,
                $state->runId,
                $state->contractRevision,
                $state->executionPlanDigest,
                $resumeStageId,
                $resumeAttempt,
                $state->candidateRevision,
                null,
                $state->history,
                $state->recoveryHistory,
                $attentionId,
                // A review round has several open stages but one last_attention_id: an answer to a round stage is kept
                // by its id until that stage returns its next result, so a later question of another stage of the
                // round, or a recovery, does not replace it.
                $state->attention->kind === AttentionKind::REVIEW_CHANGES_REQUIRED
                    || ($repairStageId === null && $plan->stage($state->currentStageId)->reviewRound)
                    ? $this->appendRoutedReviewAttentionId($state->routedReviewAttentionIds, $attentionId)
                    : $this->restoreLegacyRoutedReviewAttentionId($plan, $state),
                // An authorized verify repair, like a capped validation, keeps its response for every repair stage
                // attempt (a build clarification included) until verify passes again.
                $state->attention->kind === AttentionKind::VALIDATION_CONFLICT || $repairStageId !== null
                    ? $this->appendRoutedValidationAttentionId(
                        $this->restoreLegacyRoutedValidationAttentionIds($plan, $state),
                        $attentionId,
                    )
                    : $this->restoreLegacyRoutedValidationAttentionIds($plan, $state),
            );
            $this->write($next);

            return $this->projectionFromState($plan, $next);
        } finally {
            $this->releaseLock($lock);
        }
    }

    /**
     * Serialize the successful receipt write with stages that can raise Attention (#1483).
     *
     * @param \Closure(): RunVerificationReceipt $write
     */
    public function withNoPendingAttention(string $taskId, string $runId, \Closure $write): RunVerificationReceipt
    {
        $lock = $this->acquireLock($taskId);
        try {
            $state = $this->find($taskId);
            if ($state !== null && $state->runId === $runId && $state->attention !== null) {
                throw new RuntimeException('Successful verification receipt refused: pending Attention ' . $state->attention->id . '.');
            }

            return $write();
        } finally {
            $this->releaseLock($lock);
        }
    }

    public function find(string $taskId): ?ExecutionState
    {
        return $this->findAt($this->path($taskId), $taskId);
    }

    /** The state of a current or an archived Run, with the same checks. */
    public function findAt(string $path, string $taskId): ?ExecutionState
    {
        if (!is_file($path)) {
            return null;
        }
        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            throw new RuntimeException('Unable to read execution state: ' . $path);
        }

        return $this->decode($contents, $path, $taskId);
    }

    public function path(string $taskId): string
    {
        return (new ProjectLayout($this->rootPath))->executionStatePath($taskId);
    }

    private function prepareUnlocked(ExecutionPlan $plan): ExecutionState
    {
        $existing = $this->find($plan->taskId);
        if ($existing !== null) {
            $this->assertBinding($existing, $plan);

            return $existing;
        }

        $state = new ExecutionState(
            $plan->taskId,
            $plan->runId,
            $plan->contractRevision,
            $plan->digest(),
            $plan->firstStageId(),
            $plan->firstStageId() === null ? 0 : 1,
            $plan->baseCommit ?? 'run:' . $plan->runId . ':initial',
            null,
            [],
        );
        $this->write($state);

        return $state;
    }

    private function loadForPlan(ExecutionPlan $plan): ExecutionState
    {
        $state = $this->find($plan->taskId) ?? $this->prepare($plan);
        $this->assertBinding($state, $plan);

        return $state;
    }

    private function assertBinding(ExecutionState $state, ExecutionPlan $plan): void
    {
        if ($state->taskId !== $plan->taskId
            || $state->runId !== $plan->runId
            || $state->contractRevision !== $plan->contractRevision
            || !hash_equals($state->executionPlanDigest, $plan->digest())) {
            throw new RuntimeException('Execution state is stale for the current governed execution plan.');
        }
    }

    private function assertResultBinding(ExecutionState $state, ExecutionPlan $plan, StageResult $result): void
    {
        if ($result->taskId !== $plan->taskId
            || $result->runId !== $plan->runId
            || $result->contractRevision !== $plan->contractRevision
            || !hash_equals($result->executionPlanDigest, $plan->digest())) {
            throw new StageResultRejected('Stage result does not match the current execution stage binding.');
        }
        $attempt = $result->stageId === $state->currentStageId
            ? $state->currentAttempt
            : (self::openReviewStages($plan, $state)[$result->stageId] ?? null);
        if ($attempt === null && self::openReviewStages($plan, $state) !== [] && in_array($result->stageId, $plan->reviewRound(), true)) {
            throw new StageResultRejected('Stage result refused: review stage ' . $result->stageId . ' already has a result in the open review round.');
        }
        if ($result->attempt !== $attempt) {
            throw new StageResultRejected('Stage result does not match the current execution stage binding.');
        }
    }

    /**
     * The review-round stages that can take a result now, in plan order, each with the attempt that result must carry:
     * those without a verdict in the open round. A round is open while the current stage is one of its stages; the
     * list is empty otherwise and while the Run waits for Attention.
     *
     * @return array<string, int>
     */
    public static function openReviewStages(ExecutionPlan $plan, ExecutionState $state): array
    {
        if ($state->currentStageId === null || $state->attention !== null || !$plan->stage($state->currentStageId)->reviewRound) {
            return [];
        }
        $verdicts = $plan->roundVerdicts($state->history);
        $open = [];
        foreach ($plan->reviewRound() as $stageId) {
            if (!isset($verdicts[$stageId])) {
                $open[$stageId] = $stageId === $state->currentStageId ? $state->currentAttempt : self::attemptFor($stageId, $state->history);
            }
        }

        return $open;
    }

    /**
     * @param non-empty-array<string, StageResult> $results
     * @param list<AcceptedStageResult> $history
     */
    private function latestOf(array $results, array $history): StageResult
    {
        foreach (array_reverse($history) as $accepted) {
            if (in_array($accepted->result, $results, true)) {
                return $accepted->result;
            }
        }

        return $results[array_key_first($results)];
    }

    /** @param list<AcceptedStageResult> $history */
    private static function attemptFor(string $stageId, array $history): int
    {
        $accepted = 0;
        foreach ($history as $entry) {
            if ($entry->result->stageId === $stageId) {
                ++$accepted;
            }
        }

        return $accepted + 1;
    }

    /**
     * Preserve a resolved validation-cap response across nested clarification
     * or another validation cap. Consume it only after the failed validation
     * stage eventually passes, not when an intermediate build asks a question.
     *
     * @return list<non-empty-string>
     */
    private function routedValidationAttentionIdsAfterAccept(
        ExecutionPlan $plan,
        ExecutionState $state,
        string $acceptedStageId,
        StageOutcome $outcome,
        ?string $nextStageId,
    ): array {
        $pendingAttentionIds = $nextStageId === null
            ? []
            : $this->restoreLegacyRoutedValidationAttentionIds($plan, $state);
        if ($pendingAttentionIds === []) {
            return [];
        }

        $pending = [];
        $store = new AttentionResolutionStore($this->rootPath);
        foreach ($pendingAttentionIds as $attentionId) {
            $resolution = $store->load($plan->taskId, $attentionId);
            if ($resolution->taskId !== $plan->taskId
                || $resolution->runId !== $plan->runId
                || $resolution->contractRevision !== $plan->contractRevision
                || !hash_equals($resolution->executionPlanDigest, $plan->digest())
                || $plan->stage($resolution->stageId)->kind !== ExecutionStageKind::DETERMINISTIC) {
                throw new RuntimeException('ATTENTION_RESOLUTION_STALE: pending validation response does not match the current execution.');
            }
            if ($acceptedStageId === $resolution->stageId && $outcome === StageOutcome::PASS) {
                continue;
            }
            $pending[] = $attentionId;
        }

        return $pending;
    }

    /**
     * Restore a validation-cap response saved by an older release as just
     * last_attention_id, before the durable pending-validation list existed.
     *
     * @return list<non-empty-string>
     */
    private function restoreLegacyRoutedValidationAttentionIds(ExecutionPlan $plan, ExecutionState $state): array
    {
        $attentionId = $state->lastAttentionId;
        if ($attentionId === null || $state->currentStageId === null) {
            return $state->routedValidationAttentionIds;
        }

        $resolution = (new AttentionResolutionStore($this->rootPath))->load($plan->taskId, $attentionId);
        if ($resolution->taskId !== $plan->taskId
            || $resolution->runId !== $plan->runId
            || $resolution->contractRevision !== $plan->contractRevision
            || !hash_equals($resolution->executionPlanDigest, $plan->digest())) {
            throw new RuntimeException('ATTENTION_RESOLUTION_STALE: previous validation response does not match the current execution.');
        }

        $validationStage = $plan->stage($resolution->stageId);
        if ($validationStage->kind !== ExecutionStageKind::DETERMINISTIC
            || ($validationStage->transitions[StageOutcome::FAILED->value] ?? null) !== $state->currentStageId) {
            return $state->routedValidationAttentionIds;
        }
        foreach (array_reverse($state->history) as $accepted) {
            if ($accepted->result->stageId !== $resolution->stageId) {
                continue;
            }
            if ($accepted->result->attempt === $resolution->attempt
                && $accepted->result->outcome === StageOutcome::FAILED) {
                return $this->appendRoutedValidationAttentionId($state->routedValidationAttentionIds, $attentionId);
            }

            break;
        }

        return $state->routedValidationAttentionIds;
    }

    /**
     * @param list<non-empty-string> $ids
     * @return list<non-empty-string>
     */
    private function appendRoutedValidationAttentionId(array $ids, string $attentionId): array
    {
        if (trim($attentionId) === '') {
            throw new RuntimeException('ATTENTION_RESOLUTION_STALE: validation response requires a non-empty Attention id.');
        }
        $ids[] = $attentionId;

        return array_values(array_unique($ids));
    }

    /**
     * A capped review's response remains pending while a routed repair path
     * moves toward that review's next attempt. Intermediate stages retain the
     * binding without receiving the response; the mutation stage and target
     * review receive it, and the target review consumes it.
     */
    private function carriedAttentionId(ExecutionPlan $plan, ExecutionState $state, string $acceptedStageId, ?string $nextStageId): ?string
    {
        if ($state->lastAttentionId === null || $nextStageId === null || $state->currentStageId === null) {
            return null;
        }
        $resolution = (new AttentionResolutionStore($this->rootPath))->load($plan->taskId, $state->lastAttentionId);

        // The stage that just returned its result is the current one, or another stage of the open review round.
        $reviewRepairStage = $plan->stage($resolution->stageId)->transitions[StageOutcome::CHANGES_REQUIRED->value] ?? null;
        if ($reviewRepairStage !== null
            && $resolution->stageId !== $acceptedStageId
            && $plan->canReachStage($reviewRepairStage, $nextStageId)) {
            return $state->lastAttentionId;
        }

        return $resolution->stageId === $nextStageId && $resolution->stageId !== $acceptedStageId
            ? $state->lastAttentionId
            : null;
    }

    /**
     * Keep a capped review decision bound to the review it routes toward while
     * build and deterministic validation run. The target review consumes it
     * after returning a result.
     *
     * @return list<non-empty-string>
     */
    private function routedReviewAttentionIdsAfterAccept(
        ExecutionPlan $plan,
        ExecutionState $state,
        string $acceptedStageId,
        ?string $nextStageId,
    ): array {
        if ($state->routedReviewAttentionIds === [] || $nextStageId === null) {
            return [];
        }

        $pending = [];
        $store = new AttentionResolutionStore($this->rootPath);
        foreach ($state->routedReviewAttentionIds as $attentionId) {
            $resolution = $store->load($plan->taskId, $attentionId);
            if ($resolution->taskId !== $plan->taskId
                || $resolution->runId !== $plan->runId
                || $resolution->contractRevision !== $plan->contractRevision
                || !hash_equals($resolution->executionPlanDigest, $plan->digest())) {
                throw new RuntimeException('ATTENTION_RESOLUTION_STALE: routed review response does not match the current execution.');
            }

            $targetReview = $resolution->stageId;
            if ($targetReview === $acceptedStageId) {
                continue;
            }
            $repairStage = $plan->stage($targetReview)->next(StageOutcome::CHANGES_REQUIRED);
            if ($targetReview === $nextStageId
                || ($repairStage !== null && $plan->canReachStage($repairStage, $nextStageId))) {
                $pending[] = $attentionId;
            }
        }

        return $pending;
    }

    /**
     * @param list<non-empty-string> $attentionIds
     * @return list<non-empty-string>
     */
    private function appendRoutedReviewAttentionId(array $attentionIds, string $attentionId): array
    {
        $attentionId = trim($attentionId);
        if ($attentionId === '') {
            throw new RuntimeException('ATTENTION_RESOLUTION_STALE: review response requires a non-empty Attention id.');
        }

        $attentionIds[] = $attentionId;

        return array_values(array_unique($attentionIds));
    }

    /**
     * Older state files did not persist routed review Attention ids. If a
     * routed build opens a second Attention before accepting its next result,
     * its previous last_attention_id is the only durable reference to the
     * capped review decision. Reconstruct that pending binding from the exact
     * review changes-required result that opened it.
     *
     * @return list<non-empty-string>
     */
    private function restoreLegacyRoutedReviewAttentionId(ExecutionPlan $plan, ExecutionState $state): array
    {
        $attentionId = $state->lastAttentionId;
        if ($attentionId === null || $state->currentStageId === null) {
            return $state->routedReviewAttentionIds;
        }

        $store = new AttentionResolutionStore($this->rootPath);
        $resolution = $store->load($plan->taskId, $attentionId);
        if ($resolution->taskId !== $plan->taskId
            || $resolution->runId !== $plan->runId
            || $resolution->contractRevision !== $plan->contractRevision
            || !hash_equals($resolution->executionPlanDigest, $plan->digest())) {
            throw new RuntimeException('ATTENTION_RESOLUTION_STALE: prior review response does not match the current execution.');
        }

        $reviewStage = $plan->stage($resolution->stageId);
        $roleId = $reviewStage->roleId;
        if ($roleId === null) {
            return $state->routedReviewAttentionIds;
        }
        $capabilities = $plan->role($roleId)->requiredCapabilities;
        if (!in_array('review', $capabilities, true) && !in_array('architecture-review', $capabilities, true)) {
            return $state->routedReviewAttentionIds;
        }

        $repairStageId = $reviewStage->next(StageOutcome::CHANGES_REQUIRED);
        if ($repairStageId === null || $repairStageId !== $state->currentStageId) {
            return $state->routedReviewAttentionIds;
        }

        foreach (array_reverse($state->history) as $accepted) {
            if ($accepted->result->stageId !== $resolution->stageId) {
                continue;
            }
            if ($accepted->result->attempt !== $resolution->attempt
                || $accepted->result->outcome !== StageOutcome::CHANGES_REQUIRED) {
                return $state->routedReviewAttentionIds;
            }

            return $this->appendRoutedReviewAttentionId($state->routedReviewAttentionIds, $attentionId);
        }

        return $state->routedReviewAttentionIds;
    }

    /** @param list<AcceptedStageResult> $history */
    private function consecutiveFailures(string $stageId, array $history): int
    {
        $count = 0;
        foreach (array_reverse($history) as $entry) {
            if ($entry->result->stageId !== $stageId) {
                continue;
            }
            if ($entry->result->outcome !== StageOutcome::FAILED) {
                break;
            }
            ++$count;
        }

        return $count;
    }

    /**
     * How many of the trailing consecutive failures of `$stageId`, the current one included, failed the same declared
     * command. It compares the signatures recorded when each failure was accepted and reads no evidence (#1586). An
     * unknown signature (unreadable at acceptance, or history from before #1586) matches nothing: it ends the streak
     * and never counts as the same failure; the bound of consecutive failures of any cause still applies.
     *
     * @param list<AcceptedStageResult> $history
     */
    private function sameFailureStreak(string $stageId, array $history, ?string $signature): int
    {
        if ($signature === null) {
            return 1;
        }
        $count = 1;
        foreach (array_reverse($history) as $entry) {
            if ($entry->result->stageId !== $stageId) {
                continue;
            }
            if ($entry->result->outcome !== StageOutcome::FAILED || $entry->failureSignature !== $signature) {
                break;
            }
            ++$count;
        }

        return $count;
    }

    /**
     * The declared command a failed candidate validation stopped at: the last validation evidence it recorded, since
     * the commands stop at the first failure. A run that executed no command (it could not complete) has the empty
     * signature; null when the evidence cannot be read.
     */
    private function failureSignature(ExecutionPlan $plan, StageResult $result): ?string
    {
        $references = $result->validationReferences;
        if ($references === []) {
            return '';
        }
        $signature = null;
        try {
            $signature = (new ExecutionEvidenceStore($this->rootPath))->assertCurrent(
                $references[array_key_last($references)],
                ExecutionEvidenceKind::VALIDATION,
                $plan,
                $result->stageId,
                $result->attempt,
                $result->candidateRevision,
            )->sourceReference;
        } catch (RuntimeException) {
            // Missing or stale evidence names no command; the signature stays unknown and matches no other.
        }

        return $signature;
    }

    private function projectionFromState(ExecutionPlan $plan, ExecutionState $state): ExecutionProjection
    {
        $handoffs = [];
        foreach ($state->history as $accepted) {
            if ($accepted->handoff !== null) {
                $handoffs[] = $accepted->handoff;
            }
        }

        return new ExecutionProjection(
            $state->taskId,
            $state->runId,
            $state->contractRevision,
            $plan->profile,
            $state->executionPlanDigest,
            $state->currentStageId,
            $state->currentAttempt,
            $state->attention,
            $handoffs,
            $state->candidateRevision,
            self::openReviewStages($plan, $state),
        );
    }

    private function write(ExecutionState $state): void
    {
        $path = $this->path($state->taskId);
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create execution state directory: ' . $directory);
        }
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($tmp, CanonicalJson::pretty($state->toArray())) === false || !rename($tmp, $path)) {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
            throw new RuntimeException('Unable to write execution state: ' . $path);
        }
    }

    /** @return resource */
    private function acquireLock(string $taskId): mixed
    {
        $path = (new ProjectLayout($this->rootPath))->executionStateLockPath($taskId);
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create execution lock directory: ' . $directory);
        }
        $lock = fopen($path, 'c+');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            throw new RuntimeException('Unable to acquire execution state lock: ' . $path);
        }

        return $lock;
    }

    /** @param resource $lock */
    private function releaseLock(mixed $lock): void
    {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    private function decode(string $json, string $path, string $expectedTaskId): ExecutionState
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Invalid execution state JSON in ' . $path . ': ' . $exception->getMessage(), 0, $exception);
        }
        if (!is_array($data) || ($data['schema_version'] ?? null) !== '1.0' || ($data['kind'] ?? null) !== 'governed_execution_state') {
            throw new RuntimeException('Unsupported execution state schema in ' . $path . '.');
        }
        $taskId = $this->requiredString($data, 'task_id', $path);
        if ($taskId !== $expectedTaskId) {
            throw new RuntimeException('Execution state task id does not match requested task.');
        }
        $revision = $data['contract_revision'] ?? null;
        $attempt = $data['current_attempt'] ?? null;
        if (!is_int($revision) || $revision < 1 || !is_int($attempt) || $attempt < 0) {
            throw new RuntimeException('Execution state revision/attempt fields are invalid in ' . $path . '.');
        }
        $currentStageId = $data['current_stage_id'] ?? null;
        if ($currentStageId !== null && (!is_string($currentStageId) || trim($currentStageId) === '')) {
            throw new RuntimeException('Execution state current_stage_id must be a non-empty string or null.');
        }
        $lastAttentionId = $data['last_attention_id'] ?? null;
        if ($lastAttentionId !== null && (!is_string($lastAttentionId) || trim($lastAttentionId) === '')) {
            throw new RuntimeException('Execution state last_attention_id must be a non-empty string or null.');
        }
        $routedReviewAttentionIds = $data['routed_review_attention_ids'] ?? [];
        if (!is_array($routedReviewAttentionIds) || !array_is_list($routedReviewAttentionIds)) {
            throw new RuntimeException('Execution state routed_review_attention_ids must be an array.');
        }
        foreach ($routedReviewAttentionIds as $attentionId) {
            if (!is_string($attentionId) || trim($attentionId) === '') {
                throw new RuntimeException('Execution state routed_review_attention_ids must contain non-empty strings.');
            }
        }
        $routedValidationAttentionIds = $data['routed_validation_attention_ids'] ?? [];
        if (!is_array($routedValidationAttentionIds) || !array_is_list($routedValidationAttentionIds)) {
            throw new RuntimeException('Execution state routed_validation_attention_ids must be an array.');
        }
        foreach ($routedValidationAttentionIds as $attentionId) {
            if (!is_string($attentionId) || trim($attentionId) === '') {
                throw new RuntimeException('Execution state routed_validation_attention_ids must contain non-empty strings.');
            }
        }

        return new ExecutionState(
            $taskId,
            $this->requiredString($data, 'run_id', $path),
            $revision,
            $this->requiredDigest($data, 'execution_plan_digest', $path),
            is_string($currentStageId) ? trim($currentStageId) : null,
            $attempt,
            $this->requiredString($data, 'candidate_revision', $path),
            $this->decodeAttention($data['attention'] ?? null, $path),
            $this->decodeHistory($data['history'] ?? null, $path),
            $this->decodeRecoveryHistory($data['recovery_history'] ?? [], $path),
            $lastAttentionId,
            $routedReviewAttentionIds,
            $routedValidationAttentionIds,
        );
    }

    /**
     * @return list<array{
     *     recovered_at: string,
     *     previous_candidate_revision: string,
     *     observed_candidate_revision: string,
     *     changed_files: list<string>,
     *     history_count: int,
     *     build_attempt: int
     * }>
     */
    private function decodeRecoveryHistory(mixed $value, string $path): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new RuntimeException('Execution state recovery_history must be an array in ' . $path . '.');
        }
        $history = [];
        foreach ($value as $index => $entry) {
            $entryPath = $path . '#recovery_history[' . $index . ']';
            if (!is_array($entry)) {
                throw new RuntimeException('Execution recovery history entry is invalid in ' . $entryPath . '.');
            }
            $historyCount = $entry['history_count'] ?? null;
            $buildAttempt = $entry['build_attempt'] ?? null;
            if (!is_int($historyCount) || $historyCount < 1 || !is_int($buildAttempt) || $buildAttempt < 1) {
                throw new RuntimeException('Execution recovery history boundary is invalid in ' . $entryPath . '.');
            }
            $changedFiles = $entry['changed_files'] ?? null;
            if (!is_array($changedFiles) || !array_is_list($changedFiles) || $changedFiles === []) {
                throw new RuntimeException('Execution recovery changed_files must be a non-empty list in ' . $entryPath . '.');
            }
            $this->assertSafeChangedFiles($changedFiles);
            $history[] = [
                'recovered_at' => $this->requiredString($entry, 'recovered_at', $entryPath),
                'previous_candidate_revision' => $this->requiredString($entry, 'previous_candidate_revision', $entryPath),
                'observed_candidate_revision' => $this->requiredString($entry, 'observed_candidate_revision', $entryPath),
                'changed_files' => $changedFiles,
                'history_count' => $historyCount,
                'build_attempt' => $buildAttempt,
            ];
        }

        return $history;
    }

    public function assertSafeChangedFiles(mixed $paths, string $errorPrefix = 'RECOVERY_BLOCKED'): void
    {
        if (!is_array($paths) || !array_is_list($paths) || $paths === []) {
            throw new RuntimeException($errorPrefix . ': changed file evidence must be a non-empty ordered list.');
        }
        $seen = [];
        foreach ($paths as $path) {
            if (!is_string($path)
                || $path === ''
                || str_starts_with($path, '/')
                || str_contains($path, "\0")
                || str_contains($path, '\\')
                || preg_match('//u', $path) !== 1
                || preg_match('/[\x00-\x1f\x7f]/', $path) === 1) {
                throw new RuntimeException($errorPrefix . ': changed file evidence contains an ambiguous repository path.');
            }
            foreach (explode('/', $path) as $segment) {
                if ($segment === '' || $segment === '.' || $segment === '..') {
                    throw new RuntimeException($errorPrefix . ': changed file evidence contains an unsafe repository path.');
                }
            }
            if (isset($seen[$path])) {
                throw new RuntimeException($errorPrefix . ': changed file evidence contains duplicate repository paths.');
            }
            $seen[$path] = true;
        }
    }

    /** @param list<string> $changedFiles */
    private function assertRecoveryCandidateInput(
        ExecutionPlan $plan,
        string $previousCandidateRevision,
        string $observedCandidateRevision,
        array $changedFiles,
        ?string $candidateWorkspace,
    ): void {
        $root = realpath($this->rootPath);
        if (!is_string($root) || !is_dir($root)) {
            throw new RuntimeException('RECOVERY_BLOCKED: repository root cannot be resolved.');
        }
        $contract = (new TaskContractStore($root))->load($plan->taskId);
        // The Contract must bind the Run and the plan the Run's execution anchor: after a continuation under a
        // carried approval (#1263) the plan keeps the revision it was prepared for.
        $run = $contract->status === TaskContract::APPROVED
            ? (new GovernedRunStore($root))->findForContract($contract)
            : null;
        if ($run === null
            || $contract->taskId !== $plan->taskId
            || !$plan->isBoundToRun($run)
            || ($contract->baseCommit !== null && $contract->baseCommit !== $plan->baseCommit)) {
            throw new RuntimeException('RECOVERY_BLOCKED: current approved Contract does not match the execution plan.');
        }
        $candidateRoot = realpath($candidateWorkspace ?? $root);
        if (!is_string($candidateRoot) || !is_dir($candidateRoot)) {
            throw new RuntimeException('RECOVERY_BLOCKED: candidate workspace cannot be resolved.');
        }
        $identity = new CandidateWorkspaceIdentity();
        $identity->assertSameRepository($root, $candidateRoot);
        $verifiedChangedFiles = (new CompletedPipelineRecovery($root))->candidateChangedFilesWithinApprovedScope(
            $plan,
            $contract,
            $previousCandidateRevision,
            $observedCandidateRevision,
            'RECOVERY_BLOCKED',
        );
        $scope = $candidateRoot === $root ? CandidateWorkspaceIdentity::normalizeScope($contract->scope) : [];
        $identity->assertHolds(
            $candidateRoot,
            $plan->baseCommit,
            $observedCandidateRevision,
            $this->relativeStateRoot($root),
            $scope,
        );
        if ($verifiedChangedFiles !== $changedFiles) {
            throw new RuntimeException(
                'RECOVERY_BLOCKED: supplied changed files do not match the owner-recomputed candidate diff.',
            );
        }
    }

    private function relativeStateRoot(string $root): ?string
    {
        $stateRoot = realpath((new ProjectLayout($root))->stateRoot());
        if (!is_string($stateRoot) || !str_starts_with($stateRoot, $root . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return str_replace(DIRECTORY_SEPARATOR, '/', substr($stateRoot, strlen($root) + 1));
    }

    private function isStaleAfterRecovery(ExecutionState $state, int $historyIndex): bool
    {
        foreach ($state->recoveryHistory as $recovery) {
            if ($historyIndex < $recovery['history_count']) {
                return true;
            }
        }

        return false;
    }

    private function decodeAttention(mixed $value, string $path): ?AttentionRequest
    {
        if ($value === null) {
            return null;
        }
        if (!is_array($value)) {
            throw new RuntimeException('Execution state attention must be an object or null in ' . $path . '.');
        }
        $kind = AttentionKind::tryFrom($this->requiredString($value, 'kind', $path . '#attention'));
        if (!$kind instanceof AttentionKind) {
            throw new RuntimeException('Unsupported execution Attention kind in ' . $path . '.');
        }
        $stageId = $value['stage_id'] ?? null;
        if ($stageId !== null && (!is_string($stageId) || trim($stageId) === '')) {
            throw new RuntimeException('Execution Attention stage_id must be a string or null.');
        }

        return new AttentionRequest(
            $this->requiredString($value, 'id', $path . '#attention'),
            $this->requiredString($value, 'task_id', $path . '#attention'),
            $this->requiredString($value, 'run_id', $path . '#attention'),
            $kind,
            $this->requiredString($value, 'message', $path . '#attention'),
            is_string($stageId) ? trim($stageId) : null,
            $this->requiredString($value, 'created_at', $path . '#attention'),
        );
    }

    /** @return list<AcceptedStageResult> */
    private function decodeHistory(mixed $value, string $path): array
    {
        if (!is_array($value)) {
            throw new RuntimeException('Execution state history must be an array in ' . $path . '.');
        }
        $history = [];
        foreach ($value as $index => $entry) {
            if (!is_array($entry) || !is_array($entry['result'] ?? null)) {
                throw new RuntimeException('Execution state history entry is invalid in ' . $path . '.');
            }
            $result = $this->decodeResult($entry['result'], $path . '#history[' . $index . '].result');
            $handoffValue = $entry['handoff'] ?? null;
            $handoff = $handoffValue === null ? null : $this->decodeHandoff($handoffValue, $path . '#history[' . $index . '].handoff');
            $signatureRecorded = array_key_exists('failure_signature', $entry);
            $signature = $entry['failure_signature'] ?? null;
            if ($signature !== null && !is_string($signature)) {
                throw new RuntimeException('Execution state history failure_signature must be a string or null in ' . $path . '#history[' . $index . '].');
            }
            $history[] = new AcceptedStageResult(
                $result,
                $handoff,
                $this->requiredString($entry, 'accepted_at', $path . '#history[' . $index . ']'),
                $signature,
                $signatureRecorded,
            );
        }

        return $history;
    }

    /** @param array<string, mixed> $data */
    private function decodeResult(array $data, string $path): StageResult
    {
        $revision = $data['contract_revision'] ?? null;
        $attempt = $data['attempt'] ?? null;
        if (!is_int($revision) || $revision < 1 || !is_int($attempt) || $attempt < 1) {
            throw new RuntimeException('Stage result revision/attempt is invalid in ' . $path . '.');
        }
        $outcome = StageOutcome::tryFrom($this->requiredString($data, 'outcome', $path));
        if (!$outcome instanceof StageOutcome) {
            throw new RuntimeException('Unsupported StageResult outcome in ' . $path . '.');
        }

        return new StageResult(
            $this->requiredString($data, 'submission_id', $path),
            $this->requiredString($data, 'task_id', $path),
            $this->requiredString($data, 'run_id', $path),
            $revision,
            $this->requiredDigest($data, 'execution_plan_digest', $path),
            $this->requiredString($data, 'stage_id', $path),
            $attempt,
            $outcome,
            $this->requiredString($data, 'candidate_revision', $path),
            ExecutionArtifactValue::stringList($data['artifact_references'] ?? null, $path . '#artifact_references'),
            ExecutionArtifactValue::stringList($data['validation_references'] ?? null, $path . '#validation_references'),
            is_string($data['summary'] ?? null) ? trim($data['summary']) : '',
            array_key_exists('context_id', $data)
                ? $this->requiredString($data, 'context_id', $path)
                : null,
            ExecutionArtifactValue::stringList($data['consistency_references'] ?? [], $path . '#consistency_references'),
            ExecutionArtifactValue::stringList($data['observations'] ?? [], $path . '#observations'),
            $this->findings($data['findings'] ?? [], $path . '#findings'),
        );
    }

    /**
     * Records written before typed findings existed carry none; a present but
     * malformed list fails closed like any other corrupt state.
     *
     * @return list<BlindSpotFinding>
     */
    private function findings(mixed $value, string $path): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new RuntimeException('Stage result findings must be a list in ' . $path . '.');
        }
        $findings = [];
        foreach ($value as $index => $finding) {
            try {
                $findings[] = StageResult::findingFromArray($finding);
            } catch (InvalidArgumentException $exception) {
                throw new RuntimeException('Invalid stage result finding ' . $index . ' in ' . $path . ': ' . $exception->getMessage(), 0, $exception);
            }
        }

        return $findings;
    }

    private function decodeHandoff(mixed $value, string $path): HandoffEnvelope
    {
        if (!is_array($value)) {
            throw new RuntimeException('Execution handoff must be an object in ' . $path . '.');
        }
        if (($value['schema_version'] ?? null) !== '1.0' || ($value['kind'] ?? null) !== 'execution_handoff') {
            throw new RuntimeException('Unsupported execution handoff schema in ' . $path . '.');
        }
        $revision = $value['contract_revision'] ?? null;
        if (!is_int($revision) || $revision < 1) {
            throw new RuntimeException('Execution handoff Contract revision is invalid in ' . $path . '.');
        }
        $toStage = $value['to_stage'] ?? null;
        if ($toStage !== null && (!is_string($toStage) || trim($toStage) === '')) {
            throw new RuntimeException('Execution handoff to_stage must be string or null in ' . $path . '.');
        }

        return new HandoffEnvelope(
            $this->requiredString($value, 'task_id', $path),
            $this->requiredString($value, 'run_id', $path),
            $revision,
            $this->requiredString($value, 'from_stage', $path),
            is_string($toStage) ? trim($toStage) : null,
            $this->requiredString($value, 'candidate_revision', $path),
            $this->requiredDigest($value, 'execution_plan_digest', $path),
            ExecutionArtifactValue::stringList($value['artifact_references'] ?? null, $path . '#artifact_references'),
            ExecutionArtifactValue::stringList($value['validation_references'] ?? null, $path . '#validation_references'),
            $this->requiredString($value, 'accepted_at', $path),
        );
    }

    /**
     * @param array<string, mixed> $data
     * @return non-empty-string
     */
    private function requiredDigest(array $data, string $key, string $path): string
    {
        return ExecutionArtifactValue::sha256($data[$key] ?? null, $path . '#' . $key);
    }

    /**
     * @param array<string, mixed> $data
     * @return non-empty-string
     */
    private function requiredString(array $data, string $key, string $path): string
    {
        return ExecutionArtifactValue::string($data[$key] ?? null, $path . '#' . $key);
    }

    private function authority(): ExecutionStageResultAuthority
    {
        return new ExecutionStageResultAuthority($this->rootPath);
    }

    private function now(): string
    {
        return (new DateTimeImmutable())->format(DateTimeInterface::ATOM);
    }
}
