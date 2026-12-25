<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

use RuntimeException;
use voku\AgentRecallCompiler\Review\ReviewSeverity;
use voku\AgentLoop\Workflow\TaskContractStore;

final readonly class ExecutionStageResultAuthority
{
    public function __construct(private string $rootPath)
    {
    }

    public function assertAcceptable(
        ExecutionPlan $plan,
        ExecutionState $state,
        ExecutionStage $stage,
        StageResult $result,
    ): void {
        $this->assertCandidate($plan, $state, $stage, $result->candidateRevision, $result->outcome);
        $this->assertExecutionContext($plan, $state, $stage, $result);
        $this->assertObservations($plan, $stage, $result);

        $evidence = new ExecutionEvidenceStore($this->rootPath);
        $artifactClaims = [];
        foreach ($result->artifactReferences as $reference) {
            $claim = $evidence->assertCurrent(
                $reference,
                ExecutionEvidenceKind::ARTIFACT,
                $plan,
                $result->stageId,
                $result->attempt,
                $result->candidateRevision,
            );
            if (
                str_starts_with($claim->sourceReference, 'workspace-file:')
                || str_starts_with($claim->sourceReference, 'git-base-file:')
                || str_starts_with($claim->sourceReference, 'excluded-file:')
            ) {
                // Evidence may have been persisted through any owner-side
                // entry point. Recheck file claims at acceptance so a reviewer
                // cannot pass by directly storing a stale or misclassified
                // artifact claim.
                $this->assertArtifactClaim($plan, $claim);
            }
            $artifactClaims[] = $claim;
        }
        $this->assertReworkProgress($plan, $state, $stage, $result, $artifactClaims);
        $validationCommands = [];
        foreach ($result->validationReferences as $reference) {
            try {
                $claim = $evidence->assertCurrent(
                    $reference,
                    ExecutionEvidenceKind::VALIDATION,
                    $plan,
                    $result->stageId,
                    $result->attempt,
                    $result->candidateRevision,
                );
                $validationCommands[] = $claim->sourceReference;
            } catch (RuntimeException $notValidation) {
                // Only the deterministic validation stages may name an attested remote run (#1602) and only verify a
                // reused command; anything else stays refused as before.
                if ($stage->kind !== ExecutionStageKind::DETERMINISTIC || ($stage->id !== 'verify' && !ExecutionProfile::isCandidateValidationStage($stage->id))) {
                    throw $notValidation;
                }
                $validationCommands[] = $this->remoteValidationCommand($evidence, $plan, $state, $result, $reference, $notValidation);
            }
        }

        foreach ($result->consistencyReferences as $reference) {
            $evidence->assertCurrent(
                $reference,
                ExecutionEvidenceKind::CONSISTENCY,
                $plan,
                $result->stageId,
                $result->attempt,
                $result->candidateRevision,
            );
        }

        $this->assertReviewEvidence($plan, $stage, $result, $artifactClaims);

        if ($stage->kind === ExecutionStageKind::DETERMINISTIC) {
            // Validation references are the Contract commands verify executed on the candidate (each asserted current
            // above); the consistency check itself is never one of them, and verify produces no artifacts.
            if ($result->artifactReferences !== []) {
                throw new StageResultRejected('EVIDENCE_MISMATCH: deterministic verification cannot claim artifacts.');
            }
            if ($stage->id === 'verify' && $result->outcome === StageOutcome::PASS && count($result->consistencyReferences) !== 1) {
                throw new StageResultRejected('MISSING_EVIDENCE: deterministic verification requires one current owner consistency receipt.');
            }
            if (ExecutionProfile::isCandidateValidationStage($stage->id) && $result->consistencyReferences !== []) {
                throw new StageResultRejected('EVIDENCE_MISMATCH: candidate validation cannot claim final consistency evidence.');
            }
            if (ExecutionProfile::isCandidateValidationStage($stage->id) && $result->outcome === StageOutcome::PASS) {
                // A plan that froze a validation policy (#1518) requires exactly its frozen pre-review list.
                $required = $plan->validationPolicy === null
                    ? (new TaskContractStore($this->rootPath))->load($plan->taskId)->validation
                    : $plan->validationPolicy['pre_review'];
                if ($validationCommands !== $required) {
                    throw new StageResultRejected('MISSING_EVIDENCE: pre-review validation requires each declared Contract command in order.');
                }
            }
            if ($stage->id === 'verify' && $plan->validationPolicy !== null) {
                $this->assertFrozenAcceptanceEvidence($plan->validationPolicy['acceptance'], $result, $validationCommands);
            }
        } elseif ($result->consistencyReferences !== []) {
            throw new StageResultRejected('EVIDENCE_MISMATCH: only deterministic stages may submit consistency receipts.');
        }
    }

    /**
     * Verify of a plan with a frozen validation policy (#1518): a PASS needs current evidence, executed in verify or
     * validly reused per exact command, for every frozen acceptance command in the approved order. A FAILED result never
     * repairs on its own (#1528), but it must still be one verify confirmed: the consistency check passed (its receipt
     * exists only then) and the commands ran in the approved order up to the failing one.
     *
     * @param non-empty-list<string> $acceptance
     * @param list<string> $validationCommands
     */
    private function assertFrozenAcceptanceEvidence(array $acceptance, StageResult $result, array $validationCommands): void
    {
        if ($result->outcome === StageOutcome::PASS && $validationCommands !== $acceptance) {
            throw new StageResultRejected('MISSING_EVIDENCE: verification requires current evidence for each frozen acceptance command in order.');
        }
        if ($result->outcome === StageOutcome::FAILED
            && (count($result->consistencyReferences) !== 1
                || $validationCommands === []
                || $validationCommands !== array_slice($acceptance, 0, count($validationCommands)))) {
            throw new StageResultRejected('MISSING_EVIDENCE: a failed verification needs a passing consistency receipt and the frozen acceptance commands it ran in order.');
        }
    }

    /**
     * The command an attested remote run covers (#1602). The attestation record must still hash to the digest its
     * evidence names and bind this exact Run, plan, stage, attempt and candidate, and a remote run only ever stands for
     * a pass. A reference that is no remote validation evidence of this attempt is, for verify, looked up as a reused
     * command; for any other stage it is refused with the ordinary validation refusal.
     */
    private function remoteValidationCommand(
        ExecutionEvidenceStore $evidence,
        ExecutionPlan $plan,
        ExecutionState $state,
        StageResult $result,
        string $reference,
        RuntimeException $notValidation,
    ): string {
        try {
            $claim = $evidence->assertCurrent(
                $reference,
                ExecutionEvidenceKind::REMOTE_VALIDATION,
                $plan,
                $result->stageId,
                $result->attempt,
                $result->candidateRevision,
            );
        } catch (RuntimeException) {
            if ($result->stageId !== 'verify') {
                throw $notValidation;
            }

            return $this->reusedValidationCommand($evidence, $plan, $state, $result, $reference, $notValidation);
        }
        $bound = (new RemoteValidationAttestationStore($this->rootPath))->bound($plan, $result, $claim);
        $attestation = $bound['record'];
        // A record without an attesting human stands only for verify of a plan whose base declares remote acceptance (#1724).
        if ($attestation['attested_by'] === null && ($result->stageId !== 'verify' || (new ExecutionPlanStore($this->rootPath))->remoteAcceptance($plan) === null)) {
            throw new StageResultRejected('EVIDENCE_MISMATCH: a remote run without a human attestation stands only for verify of a plan whose base declares remote acceptance for exactly its acceptance commands.');
        }

        return $bound['command'];
    }

    /**
     * A reused verify command must name an existing identity receipt that the latest accepted candidate-validation
     * pass of this Run recorded on this exact candidate. Returns the command that receipt covers. A reference that is
     * not reused evidence of this verify attempt either is refused with the ordinary validation refusal.
     */
    private function reusedValidationCommand(
        ExecutionEvidenceStore $evidence,
        ExecutionPlan $plan,
        ExecutionState $state,
        StageResult $result,
        string $reference,
        RuntimeException $notValidation,
    ): string {
        try {
            $reused = $evidence->assertCurrent(
                $reference,
                ExecutionEvidenceKind::REUSED_VALIDATION,
                $plan,
                $result->stageId,
                $result->attempt,
                $result->candidateRevision,
            );
        } catch (RuntimeException) {
            throw $notValidation;
        }
        if (!str_starts_with($reused->sourceReference, 'reused:')) {
            throw new StageResultRejected('EVIDENCE_MISMATCH: reused validation does not name its identity receipt.');
        }
        $identityReference = substr($reused->sourceReference, strlen('reused:'));

        $latest = null;
        foreach (array_reverse($state->history) as $accepted) {
            if (ExecutionProfile::isCandidateValidationStage($accepted->result->stageId)) {
                $latest = $accepted->result;
                break;
            }
        }
        if ($latest === null || $latest->outcome !== StageOutcome::PASS || $latest->candidateRevision !== $result->candidateRevision) {
            throw new StageResultRejected('STALE_EVIDENCE: reused validation requires a passing candidate validation of this candidate.');
        }
        $identity = $evidence->assertCurrent(
            $identityReference,
            ExecutionEvidenceKind::VALIDATION_IDENTITY,
            $plan,
            $latest->stageId,
            $latest->attempt,
            $result->candidateRevision,
        );
        if (!hash_equals($reused->sourceDigest, 'sha256:' . hash('sha256', $identity->sourceReference . "\0" . $identityReference))) {
            throw new StageResultRejected('EVIDENCE_MISMATCH: reused validation does not match its identity receipt.');
        }

        return $identity->sourceReference;
    }

    public function assertClaimCurrent(
        ExecutionPlan $plan,
        ExecutionState $state,
        ExecutionEvidenceClaim $claim,
    ): void {
        if ($state->attention !== null) {
            throw new RuntimeException('EVIDENCE_MISMATCH: execution is waiting for Attention.');
        }
        if ($state->currentStageId === null) {
            throw new RuntimeException('EVIDENCE_MISMATCH: execution plan is already complete.');
        }
        if ($claim->taskId !== $plan->taskId
            || $claim->runId !== $plan->runId
            || $claim->contractRevision !== $plan->contractRevision
            || !hash_equals($claim->executionPlanDigest, $plan->digest())
            // The current stage, or another stage of the open review round with the attempt its result must carry.
            || $claim->attempt !== ($claim->stageId === $state->currentStageId
                ? $state->currentAttempt
                : (ExecutionStateStore::openReviewStages($plan, $state)[$claim->stageId] ?? null))) {
            throw new RuntimeException('EVIDENCE_MISMATCH: evidence claim does not match the current execution stage binding.');
        }

        $stage = $plan->stage($claim->stageId);
        if ($claim->kind === ExecutionEvidenceKind::CANDIDATE) {
            $this->assertCandidateClaim($plan, $state, $stage, $claim);

            return;
        }

        $this->assertCandidate($plan, $state, $stage, $claim->candidateRevision);
        if ($claim->kind === ExecutionEvidenceKind::ARTIFACT) {
            $this->assertArtifactClaim($plan, $claim);
        }
    }

    /**
     * Observations are a passing review's non-blocking findings. The owner
     * enforces that, not only the CLI, so a typed caller cannot store them on a
     * stage or outcome where finish would silently ignore them.
     */
    private function assertObservations(ExecutionPlan $plan, ExecutionStage $stage, StageResult $result): void
    {
        if ($result->observations === [] && $result->findings === []) {
            return;
        }
        $capabilities = $stage->roleId === null ? [] : $plan->role($stage->roleId)->requiredCapabilities;
        $reviewStage = in_array('review', $capabilities, true) || in_array('architecture-review', $capabilities, true);
        if ($result->observations !== []) {
            if (!$reviewStage) {
                throw new StageResultRejected('EVIDENCE_MISMATCH: only review stages may record observations.');
            }
            if ($result->outcome !== StageOutcome::PASS) {
                throw new StageResultRejected('EVIDENCE_MISMATCH: observations record non-blocking findings of a passing review; a blocking finding is changes_required, and a non-blocking one next to it is an INFO or WARN entry of findings.');
            }
        }
        if ($result->findings === []) {
            return;
        }
        if (!$reviewStage) {
            throw new StageResultRejected('EVIDENCE_MISMATCH: only review stages may record review findings.');
        }
        if ($result->outcome !== StageOutcome::PASS && $result->outcome !== StageOutcome::CHANGES_REQUIRED) {
            throw new StageResultRejected('EVIDENCE_MISMATCH: review findings belong to a pass or changes_required review result.');
        }
        if ($result->outcome === StageOutcome::PASS) {
            foreach ($result->findings as $finding) {
                if ($finding->severity === ReviewSeverity::FAIL) {
                    throw new StageResultRejected('EVIDENCE_MISMATCH: review finding ' . $finding->id . ' is FAIL, a blocking finding; submit changes_required, or use INFO or WARN for a non-blocking one.');
                }
            }
        }
    }

    private function assertExecutionContext(
        ExecutionPlan $plan,
        ExecutionState $state,
        ExecutionStage $stage,
        StageResult $result,
    ): void {
        if ($stage->kind !== ExecutionStageKind::AGENT
            || in_array($result->outcome, [StageOutcome::BLOCKED, StageOutcome::NEEDS_CLARIFICATION, StageOutcome::FAILED], true)) {
            return;
        }

        if (!$plan->requiresContextId($stage->id)) {
            return;
        }
        if ($result->contextId === null) {
            throw new StageResultRejected(
                'MISSING_CONTEXT_EVIDENCE: stage ' . $stage->id
                . ' requires an observable host context id for independent-review lineage.',
            );
        }
        if ($stage->contextPolicy !== ExecutionContextPolicy::FRESH_REQUIRED) {
            return;
        }

        foreach ($stage->requires as $requiredStageId) {
            $requiredStage = $plan->stage($requiredStageId);
            if ($requiredStage->kind !== ExecutionStageKind::AGENT) {
                continue;
            }

            $predecessor = $this->latestAcceptedResultForStage($state, $requiredStageId);
            if (!$predecessor instanceof StageResult || $predecessor->contextId === null) {
                throw new StageResultRejected(
                    'MISSING_CONTEXT_EVIDENCE: fresh stage ' . $stage->id
                    . ' cannot prove isolation from predecessor ' . $requiredStageId . '.',
                );
            }
            if (hash_equals($predecessor->contextId, $result->contextId)) {
                throw new StageResultRejected(
                    'CONTEXT_REUSE_FORBIDDEN: fresh stage ' . $stage->id
                    . ' reused predecessor context ' . $requiredStageId . '.',
                );
            }
        }

        // The reviews of one round are independent of each other: none requires another, so each verdict of the round
        // so far is checked here instead.
        if ($stage->reviewRound) {
            foreach ($plan->roundVerdicts($state->history) as $siblingStageId => $sibling) {
                if ($siblingStageId !== $stage->id && $sibling->contextId !== null && hash_equals($sibling->contextId, $result->contextId)) {
                    throw new StageResultRejected(
                        'CONTEXT_REUSE_FORBIDDEN: fresh stage ' . $stage->id
                        . ' reused the context of ' . $siblingStageId . ' in the same review round.',
                    );
                }
            }
        }

        // A fresh stage must also be independent of every context that mutated
        // the candidate, not only of its direct predecessor (e.g. a blind-spot
        // review after a correctness review must not reuse the builder).
        foreach ($state->history as $accepted) {
            $prior = $accepted->result;
            if ($prior->contextId === null || !hash_equals($prior->contextId, $result->contextId)) {
                continue;
            }
            $priorStage = $plan->stage($prior->stageId);
            if ($priorStage->kind === ExecutionStageKind::AGENT && $priorStage->mayMutate) {
                throw new StageResultRejected(
                    'CONTEXT_REUSE_FORBIDDEN: fresh stage ' . $stage->id
                    . ' reused mutating context ' . $prior->stageId . '.',
                );
            }
        }
    }

    /**
     * A repair stage entered because a review returned changes_required must
     * either change the rejected candidate or dispute the finding with cited
     * current-candidate evidence and a rebuttal. Completing with the exact
     * rejected candidate and neither would only replay the same validation and
     * review, so it is refused before it can consume a review round. Blocked,
     * clarification and failure outcomes, repairs after failed validation, and
     * a build that follows a human-resolved Attention are not governed here.
     *
     * @param list<ExecutionEvidenceClaim> $artifactClaims
     */
    private function assertReworkProgress(
        ExecutionPlan $plan,
        ExecutionState $state,
        ExecutionStage $stage,
        StageResult $result,
        array $artifactClaims,
    ): void {
        if ($result->outcome !== StageOutcome::COMPLETED
            || $stage->kind !== ExecutionStageKind::AGENT
            || !$stage->mayMutate
            || $state->lastAttentionId !== null) {
            return;
        }
        $latestKey = array_key_last($state->history);
        if ($latestKey === null) {
            return;
        }
        // After a review round every changes_required of it rejected the candidate, whichever verdict came last.
        $rejected = $state->history[$latestKey]->result;
        foreach ($plan->roundVerdicts($state->history) as $verdict) {
            if ($verdict->outcome === StageOutcome::CHANGES_REQUIRED) {
                $rejected = $verdict;

                break;
            }
        }
        if ($rejected->outcome !== StageOutcome::CHANGES_REQUIRED
            || ($plan->stage($rejected->stageId)->transitions[StageOutcome::CHANGES_REQUIRED->value] ?? null) !== $stage->id
            || !hash_equals($rejected->candidateRevision, $result->candidateRevision)
            || !hash_equals($state->candidateRevision, $result->candidateRevision)) {
            return;
        }
        if (self::isEvidencedDispute($result, $artifactClaims)) {
            return;
        }

        throw new StageResultRejected(
            'CANDIDATE_MISMATCH: ' . $stage->id . ' completed with the exact candidate that ' . $rejected->stageId
            . ' rejected and without rebuttal evidence, so another review round would repeat the same candidate. '
            . 'Continue by registering a changed candidate (--workspace <path>), or dispute the finding by submitting '
            . 'completed with a --summary rebuttal and at least one --artifact <current candidate file> as evidence, '
            . 'or report blocked or needs_clarification.',
        );
    }

    /**
     * A dispute is a reasoned claim, not proof: it needs a rebuttal (see
     * isRebuttalSummary()) and at least one cited file of the current
     * candidate. The fresh review that follows decides whether it holds.
     *
     * @param list<ExecutionEvidenceClaim> $artifactClaims
     */
    private static function isEvidencedDispute(StageResult $result, array $artifactClaims): bool
    {
        if (!self::isRebuttalSummary($result)) {
            return false;
        }
        foreach ($artifactClaims as $claim) {
            if (str_starts_with($claim->sourceReference, 'workspace-file:')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a repair stage's summary states a rebuttal rather than the CLI's
     * default summary, the unfilled `<summary>` of a suggested command, or the
     * unfilled summary of the completion-protocol template.
     */
    public static function isRebuttalSummary(StageResult $result): bool
    {
        return !in_array(
            $result->summary,
            ['', '<summary>', ExecutionGateway::COMPLETION_SUMMARY_PLACEHOLDER, 'Stage result: ' . $result->outcome->value],
            true,
        );
    }

    private function latestAcceptedResultForStage(ExecutionState $state, string $stageId): ?StageResult
    {
        foreach (array_reverse($state->history) as $accepted) {
            if ($accepted->result->stageId === $stageId) {
                return $accepted->result;
            }
        }

        return null;
    }

    /**
     * @param list<ExecutionEvidenceClaim> $artifactClaims
     */
    private function assertReviewEvidence(
        ExecutionPlan $plan,
        ExecutionStage $stage,
        StageResult $result,
        array $artifactClaims,
    ): void {
        if ($stage->kind !== ExecutionStageKind::AGENT || $stage->roleId === null) {
            return;
        }

        $capabilities = $plan->role($stage->roleId)->requiredCapabilities;
        if (!in_array('review', $capabilities, true) && !in_array('architecture-review', $capabilities, true)) {
            return;
        }
        if (!in_array($result->outcome, [StageOutcome::PASS, StageOutcome::CHANGES_REQUIRED], true)) {
            return;
        }
        if ($result->outcome === StageOutcome::CHANGES_REQUIRED) {
            $citesCurrentCandidateFile = false;
            foreach ($artifactClaims as $claim) {
                if (str_starts_with($claim->sourceReference, 'workspace-file:')) {
                    $citesCurrentCandidateFile = true;
                    break;
                }
            }
            if (!$citesCurrentCandidateFile) {
                throw new StageResultRejected(
                    'MISSING_EVIDENCE: review stage ' . $stage->id
                    . ' must cite current candidate files before returning ' . $result->outcome->value . '.',
                );
            }
        }
        if ($result->outcome === StageOutcome::PASS) {
            $this->assertCompleteReviewCoverage($plan, $result, $artifactClaims);
        }
    }

    /**
     * A review PASS must reference every file changed from the governed base.
     *
     * @param list<ExecutionEvidenceClaim> $artifactClaims
     */
    private function assertCompleteReviewCoverage(
        ExecutionPlan $plan,
        StageResult $result,
        array $artifactClaims,
    ): void {
        if ($plan->baseCommit === null) {
            throw new StageResultRejected('MISSING_EVIDENCE: review PASS is not bound to the governed Git candidate.');
        }
        if (hash_equals($plan->baseCommit, $result->candidateRevision)) {
            $candidateTree = $plan->baseCommit;
        } elseif (preg_match(
            '/^git-tree-v1:' . preg_quote($plan->baseCommit, '/') . ':([0-9a-f]{40}|[0-9a-f]{64})$/',
            $result->candidateRevision,
            $matches,
        ) === 1) {
            $candidateTree = $matches[1];
        } else {
            throw new StageResultRejected('MISSING_EVIDENCE: review PASS is not bound to the governed Git candidate.');
        }

        $root = realpath($this->rootPath);
        if (!is_string($root)) {
            throw new RuntimeException('MISSING_EVIDENCE: repository root cannot be resolved for review coverage.');
        }
        $process = proc_open(
            ['git', '--no-replace-objects', 'diff', '--no-ext-diff', '--name-only', '-z', '--no-renames', $plan->baseCommit, $candidateTree, '--'],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            $root,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('MISSING_EVIDENCE: unable to inspect changed files for review coverage.');
        }
        fclose($pipes[0]);
        $changedOutput = stream_get_contents($pipes[1]);
        $errorOutput = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        if ($exit !== 0 || !is_string($changedOutput)) {
            throw new RuntimeException(
                'MISSING_EVIDENCE: unable to inspect changed files for review coverage: '
                . trim(is_string($errorOutput) ? $errorOutput : ''),
            );
        }

        $reviewed = [];
        $excluded = [];
        foreach ($artifactClaims as $claim) {
            foreach (['workspace-file:', 'git-base-file:'] as $prefix) {
                if (str_starts_with($claim->sourceReference, $prefix)) {
                    $reviewed[substr($claim->sourceReference, strlen($prefix))] = true;
                    break;
                }
            }
            if (str_starts_with($claim->sourceReference, 'excluded-file:')) {
                $excluded[substr($claim->sourceReference, strlen('excluded-file:'))] = true;
            }
        }
        $changed = array_values(array_filter(explode("\0", $changedOutput), static fn (string $path): bool => $path !== ''));
        $missing = array_values(array_filter($changed, static fn (string $path): bool => !isset($reviewed[$path]) && !isset($excluded[$path])));
        if ($missing !== []) {
            throw new StageResultRejected(
                'MISSING_EVIDENCE: review PASS must cite every changed candidate file or declare an explicit justified exclusion; missing: '
                . implode(', ', $missing),
            );
        }
    }

    private function assertCandidateClaim(
        ExecutionPlan $plan,
        ExecutionState $state,
        ExecutionStage $stage,
        ExecutionEvidenceClaim $claim,
    ): void {
        if ($stage->kind !== ExecutionStageKind::AGENT || !$stage->mayMutate) {
            throw new StageResultRejected('CANDIDATE_MISMATCH: candidate observations are accepted only for mutating agent stages.');
        }
        if (!hash_equals($state->candidateRevision, $claim->sourceReference)) {
            throw new StageResultRejected('STALE_CANDIDATE: candidate observation does not derive from the current governed candidate.');
        }
        if (hash_equals($state->candidateRevision, $claim->candidateRevision)) {
            throw new StageResultRejected('CANDIDATE_MISMATCH: unchanged candidate state does not require an external candidate observation.');
        }
        $expectedDigest = $this->candidateObservationDigest($state->candidateRevision, $claim->candidateRevision);
        if (!hash_equals($expectedDigest, $claim->sourceDigest)) {
            throw new StageResultRejected('EVIDENCE_MISMATCH: candidate observation digest does not match its candidate lineage.');
        }

        $this->assertCandidateObject($plan, $claim->candidateRevision);
        $this->assertRecoveredCandidateWithinScope($plan, $state, $stage, $claim->candidateRevision);
    }

    private function assertCandidate(
        ExecutionPlan $plan,
        ExecutionState $state,
        ExecutionStage $stage,
        string $candidateRevision,
        ?StageOutcome $outcome = null,
    ): void {
        $this->assertRecoveredCandidateWithinScope($plan, $state, $stage, $candidateRevision);
        $lastRecoveryKey = array_key_last($state->recoveryHistory);
        $lastRecovery = $lastRecoveryKey === null ? null : $state->recoveryHistory[$lastRecoveryKey];
        if (is_array($lastRecovery)
            && $stage->id === 'build'
            && $state->candidateRevision === $lastRecovery['previous_candidate_revision']
            && $candidateRevision === $lastRecovery['previous_candidate_revision']
            && $outcome !== null
            && !in_array($outcome, [StageOutcome::BLOCKED, StageOutcome::NEEDS_CLARIFICATION, StageOutcome::FAILED], true)) {
            throw new StageResultRejected('CANDIDATE_MISMATCH: recovered build must register a changed candidate before it can complete.');
        }
        if (hash_equals($state->candidateRevision, $candidateRevision)) {
            return;
        }
        if (!$stage->mayMutate) {
            throw new StageResultRejected('CANDIDATE_MISMATCH: non-mutating stage cannot change the governed candidate identity.');
        }

        $this->assertCandidateObject($plan, $candidateRevision);

        $claim = new ExecutionEvidenceClaim(
            $plan->taskId,
            $plan->runId,
            $plan->contractRevision,
            $plan->digest(),
            $stage->id,
            $state->currentAttempt,
            $candidateRevision,
            ExecutionEvidenceKind::CANDIDATE,
            $state->candidateRevision,
            $this->candidateObservationDigest($state->candidateRevision, $candidateRevision),
        );
        $evidence = new ExecutionEvidenceStore($this->rootPath);
        $evidence->assertCurrent(
            $evidence->referenceFor($claim),
            ExecutionEvidenceKind::CANDIDATE,
            $plan,
            $stage->id,
            $state->currentAttempt,
            $candidateRevision,
        );
    }

    private function assertRecoveredCandidateWithinScope(
        ExecutionPlan $plan,
        ExecutionState $state,
        ExecutionStage $stage,
        string $candidateRevision,
    ): void {
        if ($stage->kind !== ExecutionStageKind::AGENT || !$stage->mayMutate || $state->recoveryHistory === []) {
            return;
        }
        $recovery = $state->recoveryHistory[array_key_last($state->recoveryHistory)];
        $contract = (new TaskContractStore($this->rootPath))->load($plan->taskId);
        (new CompletedPipelineRecovery($this->rootPath))->candidateChangedFilesWithinApprovedScope(
            $plan,
            $contract,
            $recovery['previous_candidate_revision'],
            $candidateRevision,
        );
    }

    private function assertCandidateObject(ExecutionPlan $plan, string $candidateRevision): void
    {
        $baseCommit = $plan->baseCommit;
        if ($baseCommit === null || preg_match('/^[0-9a-f]{40,64}$/', $baseCommit) !== 1) {
            throw new StageResultRejected('STALE_CANDIDATE: mutating stage has no exact governed base commit.');
        }
        if (preg_match(
            '/^git-tree-v1:' . preg_quote($baseCommit, '/') . ':([0-9a-f]{40}|[0-9a-f]{64})$/',
            $candidateRevision,
            $matches,
        ) !== 1) {
            throw new StageResultRejected('STALE_CANDIDATE: candidate identity is not a content-addressed Git tree bound to the governed base commit.');
        }

        $this->assertTreeObject($matches[1]);
    }

    private function assertTreeObject(string $tree): void
    {
        $root = realpath($this->rootPath);
        if (!is_string($root)) {
            throw new RuntimeException('STALE_CANDIDATE: repository root cannot be resolved.');
        }
        $process = proc_open(
            ['git', '--no-replace-objects', 'cat-file', '-t', $tree],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            $root,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('STALE_CANDIDATE: unable to inspect candidate Git object.');
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        if ($exit !== 0 || trim(is_string($stdout) ? $stdout : '') !== 'tree') {
            throw new RuntimeException('STALE_CANDIDATE: candidate Git object is missing or is not a tree: ' . trim(is_string($stderr) ? $stderr : ''));
        }
    }

    private function assertArtifactClaim(ExecutionPlan $plan, ExecutionEvidenceClaim $claim): void
    {
        $workspacePrefix = 'workspace-file:';
        $basePrefix = 'git-base-file:';
        $exclusionPrefix = 'excluded-file:';
        $candidateTree = null;
        if (str_starts_with($claim->sourceReference, $workspacePrefix)) {
            $treeish = $this->candidateTreeish($plan, $claim->candidateRevision);
            $relativePath = substr($claim->sourceReference, strlen($workspacePrefix));
        } elseif (str_starts_with($claim->sourceReference, $basePrefix)) {
            $stage = $plan->stage($claim->stageId);
            $capabilities = $stage->roleId === null ? [] : $plan->role($stage->roleId)->requiredCapabilities;
            if (!in_array('review', $capabilities, true) && !in_array('architecture-review', $capabilities, true)) {
                throw new StageResultRejected('EVIDENCE_MISMATCH: base-file evidence is accepted only for review stages.');
            }
            $treeish = $plan->baseCommit
                ?? throw new StageResultRejected('STALE_EVIDENCE: deleted-file evidence has no governed Git base.');
            $candidateTree = $this->candidateTreeish($plan, $claim->candidateRevision);
            $relativePath = substr($claim->sourceReference, strlen($basePrefix));
        } elseif (str_starts_with($claim->sourceReference, $exclusionPrefix)) {
            $stage = $plan->stage($claim->stageId);
            $capabilities = $stage->roleId === null ? [] : $plan->role($stage->roleId)->requiredCapabilities;
            if (!in_array('review', $capabilities, true) && !in_array('architecture-review', $capabilities, true)) {
                throw new StageResultRejected('EVIDENCE_MISMATCH: excluded-file evidence is accepted only for review stages.');
            }
            $treeish = $this->candidateTreeish($plan, $claim->candidateRevision);
            $relativePath = substr($claim->sourceReference, strlen($exclusionPrefix));
        } else {
            throw new StageResultRejected('EVIDENCE_MISMATCH: external artifact evidence must reference a candidate, deleted base, or excluded file.');
        }
        if (preg_match('/^[0-9a-f]{40,64}$/', $treeish) !== 1) {
            throw new StageResultRejected('STALE_EVIDENCE: artifact source is not bound to an exact Git object.');
        }
        if ($relativePath === ''
            || str_starts_with($relativePath, '/')
            || str_contains($relativePath, "\0")
            || str_contains($relativePath, '\\')) {
            throw new StageResultRejected('EVIDENCE_MISMATCH: artifact evidence uses an invalid workspace-relative path.');
        }
        foreach (explode('/', $relativePath) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new StageResultRejected('EVIDENCE_MISMATCH: artifact evidence uses an unsafe workspace-relative path.');
            }
        }

        $root = realpath($this->rootPath);
        if (!is_string($root)) {
            throw new RuntimeException('STALE_EVIDENCE: repository root cannot be resolved for artifact verification.');
        }
        if ($candidateTree !== null) {
            $this->assertPathAbsentFromCandidate($candidateTree, $relativePath, $root);
        }
        $process = proc_open(
            ['git', '--no-replace-objects', 'cat-file', 'blob', $treeish . ':' . $relativePath],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            $root,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('MISSING_EVIDENCE: unable to inspect artifact in the governed candidate.');
        }
        fclose($pipes[0]);
        $hash = hash_init('sha256');
        while (!feof($pipes[1])) {
            $chunk = fread($pipes[1], 1024 * 1024);
            if ($chunk === false) {
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_terminate($process);
                proc_close($process);
                throw new RuntimeException('MISSING_EVIDENCE: unable to read artifact from the governed candidate.');
            }
            hash_update($hash, $chunk);
        }
        fclose($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        if ($exit !== 0) {
            throw new RuntimeException('MISSING_EVIDENCE: artifact is not present as a Git blob in the governed candidate: ' . trim(is_string($stderr) ? $stderr : ''));
        }
        $actualDigest = 'sha256:' . hash_final($hash);
        if (!hash_equals($actualDigest, $claim->sourceDigest)) {
            throw new StageResultRejected('EVIDENCE_MISMATCH: artifact digest does not match the governed candidate content.');
        }
    }

    private function assertPathAbsentFromCandidate(string $candidateTree, string $relativePath, string $root): void
    {
        $process = proc_open(
            ['git', '--no-replace-objects', 'cat-file', '-e', $candidateTree . ':' . $relativePath],
            [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            $root,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('MISSING_EVIDENCE: unable to verify deleted-file evidence against the candidate.');
        }
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        if ($exit === 0) {
            throw new StageResultRejected('EVIDENCE_MISMATCH: git-base-file evidence is valid only when the path is absent from the candidate.');
        }
    }

    private function candidateTreeish(ExecutionPlan $plan, string $candidateRevision): string
    {
        $baseCommit = $plan->baseCommit;
        if ($baseCommit === null || preg_match('/^[0-9a-f]{40,64}$/', $baseCommit) !== 1) {
            throw new StageResultRejected('STALE_EVIDENCE: artifact evidence has no exact governed Git base.');
        }
        if (hash_equals($baseCommit, $candidateRevision)) {
            return $baseCommit;
        }
        if (preg_match(
            '/^git-tree-v1:' . preg_quote($baseCommit, '/') . ':([0-9a-f]{40}|[0-9a-f]{64})$/',
            $candidateRevision,
            $matches,
        ) !== 1) {
            throw new StageResultRejected('STALE_EVIDENCE: artifact evidence candidate is not bound to the governed Git base.');
        }

        return $matches[1];
    }

    /** @return non-empty-string */
    private function candidateObservationDigest(string $previousCandidateRevision, string $candidateRevision): string
    {
        return 'sha256:' . hash('sha256', $previousCandidateRevision . "\0" . $candidateRevision);
    }
}
