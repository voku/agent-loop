<?php

declare(strict_types=1);

namespace voku\AgentLoop\Run;

use DateTimeImmutable;
use DateTimeInterface;
use JsonException;
use RuntimeException;
use voku\AgentLearning\RunLearningDecisionStore;
use voku\AgentLoop\Execution\AttentionResolutionStore;
use voku\AgentLoop\Execution\EffectiveReviewPolicy;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionProfileSelectionStore;
use voku\AgentLoop\Execution\ExecutionStage;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Init\InitContractSettings;
use voku\AgentLoop\PathResolver;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Workflow\FocusedTestPathPattern;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskValidity;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowLearningRoot;
use voku\AgentSession\Session;
use voku\AgentSession\SessionStatus;
use voku\AgentSession\SessionStore;

final class GovernedRunStore
{
    public function __construct(private readonly string $rootPath)
    {
    }

    /**
     * @param string $learningRoot absolute path of the durable Learning repository this Run is governed against.
     *                             What gets persisted is a portable reference to it, never this absolute path.
     */
    public function prepare(TaskContract $contract, Session $session, string $learningRoot): GovernedRun
    {
        if (!$contract->hasNonReservedApproval()) {
            throw new RuntimeException('A governed Run requires a non-reserved approved Contract.');
        }
        if ($session->taskId !== $contract->taskId) {
            throw new RuntimeException('Session task does not match approved Contract task.');
        }
        TaskValidity::assertStillWanted($this->rootPath, $contract, 'Governed Run preparation');
        $learningRootReference = $this->portableLearningRoot($learningRoot);

        $contractSource = $this->contractSource($contract);

        $existing = $this->find($contract->taskId);
        if ($existing !== null) {
            $sameContract = $existing->contractRevision === $contract->revision
                && $existing->contractSource === $contractSource;
            if ($sameContract) {
                if ($existing->sessionId !== $session->id) {
                    throw new RuntimeException(sprintf(
                        'Existing governed Run %s is bound to Session %s, not %s.',
                        $existing->runId,
                        $existing->sessionId,
                        $session->id,
                    ));
                }
                if ($existing->learningRoot !== $learningRootReference) {
                    throw new RuntimeException(sprintf(
                        'Existing governed Run %s is governed against Learning root %s, not %s.',
                        $existing->runId,
                        $existing->learningRoot ?? 'the project-configured location',
                        $learningRootReference ?? 'the project-configured location',
                    ));
                }

                return $existing;
            }

            if ($contract->revision <= $existing->contractRevision) {
                throw new RuntimeException(sprintf(
                    'Existing governed Run %s is bound to Contract revision %d; current approved revision is %d.',
                    $existing->runId,
                    $existing->contractRevision,
                    $contract->revision,
                ));
            }
            // Refuses a carried revision that may not succeed this Run at all, before either path below.
            $continuation = $this->continuation($existing, $contract);
            if ($existing->sessionId === $session->id) {
                if ($continuation !== null) {
                    return $this->continueRun($existing, $contract, $contractSource, $learningRootReference);
                }
                throw new RuntimeException(sprintf(
                    'Cannot supersede governed Run %s with Contract revision %d while reusing its Session %s.',
                    $existing->runId,
                    $contract->revision,
                    $session->id,
                ));
            }
            $this->assertSupersededSessionIsClosed($existing);

            return $this->replaceSupersededRun(
                $existing,
                $contract,
                $contractSource,
                $session,
                $learningRootReference,
            );
        }

        $run = $this->newRun($contract, $contractSource, $session, $learningRootReference);
        $this->write($run);

        return $run;
    }

    /**
     * Refuse, before anything else is allocated for it, a Contract revision that prepare() would refuse
     * as the successor of the current Run because it only carries an earlier approval and may not succeed
     * that Run (see carriedContinuation()). prepare() repeats the check; this lets a caller fail before it
     * creates a Session.
     */
    public function assertMayPrepare(TaskContract $contract): void
    {
        TaskValidity::assertStillWanted($this->rootPath, $contract, 'Governed Run preparation');
        $existing = $this->find($contract->taskId);
        if ($existing !== null
            && $contract->revision > $existing->contractRevision
            && $this->continuation($existing, $contract) !== null
            && $this->keepsSession($existing)) {
            $this->assertKeptPlanMayContinue($existing, $contract);
        }
    }

    /**
     * Whether `$contract` only carries the human approval of the task's current governed Run, so that prepare()
     * continues that Run instead of replacing it when the Run keeps its Session. See carriedContinuation();
     * false when no Run exists or `$contract` is not newer than it. This does not read the Session: a Run whose
     * Session was dropped is still replaced, so callers check the Session themselves.
     *
     * @throws RuntimeException when `$contract` only carries an approval and may not succeed the Run
     */
    public function continuesCarriedRun(TaskContract $contract): bool
    {
        $existing = $this->find($contract->taskId);

        return $existing !== null
            && $contract->revision > $existing->contractRevision
            && $this->continuation($existing, $contract) !== null;
    }

    /**
     * Whether the task's governed Run is bound to Session `$sessionId` and either will continue to `$carried`
     * (see continuesCarriedRun()) or is already bound to it (see findForContract()), because enter continued it.
     * The decision reads run.json once, so a continuation committed concurrently cannot change it between reads.
     * This does not read the Session itself.
     *
     * @throws RuntimeException when `$carried` only carries an approval and may not succeed the Run
     */
    public function continuesInSession(TaskContract $carried, string $sessionId): bool
    {
        $run = $this->find($carried->taskId);
        if ($run === null || $run->sessionId !== $sessionId) {
            return false;
        }
        if ($run->contractRevision === $carried->revision) {
            return $run->contractSource === $this->contractSource($carried);
        }

        return $carried->revision > $run->contractRevision
            && $this->continuation($run, $carried) !== null;
    }

    /**
     * Whether `$contract`, a revision newer than `$run`'s, continues that open Run (#1263): it only carries
     * the human approval the Run already works under and adds focused test files. Execution stays bound to
     * the Run's plan; nothing records a new human approval.
     *
     * False, for the ordinary replacement, when `$contract` holds its own approval, carries a human
     * approval newer than the Run's, or carries it across a base refresh (a new base starts a new Run). Every other carried revision is refused: one whose Run was retired or
     * closed, whose approval tuple or carried-from revision is not the Run's human-approved revision, whose
     * intent differs from the Run's revision, that adds a path no focused-test glob committed at its base
     * commit admits, that skips a revision not carried from the same approval, or whose Run already recorded
     * its Learning decision (it stays bound to the Run's revision). While the Run keeps its Session, a carried
     * revision is also refused when the kept execution plan no longer fits it: a plan not bound to the Run, an
     * execution profile selected for the carried revision other than the plan's, or a recorded but unapplied
     * resolution of its pending Attention. A Run whose Session was dropped is replaced instead.
     *
     * @param list<TaskContract> $revisions the task's earlier revisions, from the Run's human-approved one on
     *
     * @throws RuntimeException when `$contract` may not succeed the Run
     */
    public function carriedContinuation(GovernedRun $run, TaskContract $contract, array $revisions): bool
    {
        if ($this->continuationFrom($run, $contract, $revisions) === null) {
            return false;
        }
        if ($this->keepsSession($run)) {
            $this->assertKeptPlanMayContinue($run, $contract);
        }

        return true;
    }

    /**
     * Whether preparing a successor keeps the Run's Session (open, done and reopened, or pruned and rehydrated)
     * and so continues the Run with its execution plan, instead of replacing the Run in a new Session (a Session
     * dropped by an earlier plan command, #1358).
     */
    private function keepsSession(GovernedRun $run): bool
    {
        $sessions = new SessionStore();
        $root = (new ProjectLayout($this->rootPath))->sessionsRoot();

        return !is_dir($root)
            || !$sessions->exists($root, $run->sessionId)
            || $sessions->load($root, $run->sessionId)->status !== SessionStatus::DROPPED;
    }

    /**
     * Refuse a continuation that would keep an execution plan the carried revision no longer matches. Only a
     * continued Run keeps its plan; a Run replaced because its Session was dropped gets a new plan, so these
     * checks never stop that replacement.
     *
     * @throws RuntimeException
     */
    private function assertKeptPlanMayContinue(GovernedRun $run, TaskContract $contract): void
    {
        $plan = (new ExecutionPlanStore($this->rootPath))->find($run->taskId);
        if ($plan !== null && !$plan->isBoundToRun($run)) {
            throw $this->refusal($run, $contract, 'its execution plan is not bound to the Run');
        }
        // The kept plan fixes the execution profile; a human who selected another one for the carried
        // revision must get it through a new, human-approved revision, never a silently kept plan.
        if ($plan !== null) {
            $selected = (new ExecutionProfileSelectionStore($this->rootPath))->resolve($contract);
            if ($selected !== $plan->profile) {
                throw $this->refusal($run, $contract, sprintf(
                    'execution profile %s is selected for revision %d, but the Run\'s execution plan uses %s',
                    $selected->value,
                    $contract->revision,
                    $plan->profile->value,
                ));
            }
            // A reviewer selection (task override or committed list) is a second dimension of the same choice:
            // the kept plan must run the stages this revision would compile, or the selection is silently dropped.
            try {
                $effective = EffectiveReviewPolicy::resolve($this->rootPath, $contract);
            } catch (RuntimeException $exception) {
                throw $this->refusal($run, $contract, sprintf(
                    'its review policy cannot be resolved (%s); fix the policy and select the execution profile again, which needs the Run\'s Session to be closed',
                    $exception->getMessage(),
                ));
            }
            $wanted = array_map(static fn (ExecutionStage $stage): string => $stage->id, $effective->profile->stages);
            $kept = array_map(static fn (ExecutionStage $stage): string => $stage->id, $plan->stages);
            if ($wanted !== $kept) {
                throw $this->refusal($run, $contract, sprintf(
                    'revision %d would run the stages %s, but the Run\'s execution plan runs %s',
                    $contract->revision,
                    implode(' -> ', $wanted),
                    implode(' -> ', $kept),
                ));
            }
        }
        $state = (new ExecutionStateStore($this->rootPath))->find($run->taskId);
        $attention = $state !== null && $state->runId === $run->runId ? $state->attention : null;
        if ($attention !== null) {
            foreach ((new AttentionResolutionStore($this->rootPath))->listForTask($run->taskId) as $resolution) {
                if ($resolution->attentionId === $attention->id) {
                    throw $this->refusal($run, $contract, sprintf('a human resolution of Attention %s is recorded but not yet applied', $attention->id));
                }
            }
        }
    }

    private function refusal(GovernedRun $run, TaskContract $contract, string $why): RuntimeException
    {
        return new RuntimeException(sprintf(
            'Contract revision %d for %s only carries an earlier approval, but it cannot continue governed Run %s: %s. '
            . 'A successor needs a human approval: rerun `agent-loop workflow plan %s ... --supersede` and approve the new revision.',
            $contract->revision,
            $contract->taskId,
            $run->runId,
            $why,
            $contract->taskId,
        ));
    }

    /**
     * @return array{approval: array{revision: int, approved_by: string, approved_at: string, recorded_by: string|null, approval_policy?: 'delegated'}, scope_added: list<string>}|null
     */
    private function continuation(GovernedRun $run, TaskContract $contract): ?array
    {
        if (!$contract->hasCarriedApproval()) {
            // Retirement and close only stop a carried successor; a revision with its own approval replaces the Run.
            return null;
        }

        return $this->continuationFrom($run, $contract, (new TaskContractStore($this->rootPath))->supersededRevisions($contract->taskId));
    }

    /**
     * @param list<TaskContract> $revisions
     *
     * @return array{approval: array{revision: int, approved_by: string, approved_at: string, recorded_by: string|null, approval_policy?: 'delegated'}, scope_added: list<string>}|null
     */
    private function continuationFrom(GovernedRun $run, TaskContract $contract, array $revisions): ?array
    {
        $this->assertCarriedApprovalMaySucceed($run, $contract);
        $carriedFrom = $contract->approvalCarriedFromRevision;
        if ($carriedFrom === null || $contract->revision <= $run->contractRevision) {
            return null;
        }
        $refuse = fn (string $why): RuntimeException => $this->refusal($run, $contract, $why);

        $byRevision = [];
        foreach ($revisions as $revision) {
            $byRevision[$revision->revision] = $revision;
        }
        $runRevision = $byRevision[$run->contractRevision]
            ?? throw $refuse(sprintf('the Run\'s revision %d is not in the Contract history', $run->contractRevision));
        if (($contract->scopeExtension['kind'] ?? null) === TaskContract::SCOPE_EXTENSION_BASE_REFRESH
            && $contract->baseCommit !== $runRevision->baseCommit) {
            // A refreshed base is a new starting point: the carried approval starts a new Run on it instead of
            // continuing the one that worked from the old base.
            return null;
        }
        $approvedRevision = $run->currentContinuation()['approval']['revision']
            ?? $runRevision->approvalCarriedFromRevision
            ?? $runRevision->revision;
        if ($carriedFrom > $approvedRevision) {
            // A human approved a revision after the one the Run works under: that decision replaces the Run.
            return null;
        }

        $approval = $byRevision[$approvedRevision] ?? null;
        $approvedBy = $approval?->approvedBy;
        $approvedAt = $approval?->approvedAt;
        if ($carriedFrom !== $approvedRevision
            || $approval === null
            || $approvedBy === null
            || $approvedAt === null
            || !$approval->hasRecordedNonReservedApproval()
            || $approval->hasCarriedApproval()) {
            throw $refuse(sprintf('the Run works under the approval of revision %d', $approvedRevision));
        }
        for ($revision = max($run->contractRevision, $approvedRevision + 1); $revision <= $contract->revision; ++$revision) {
            $carried = $revision === $contract->revision ? $contract : ($byRevision[$revision] ?? null);
            if ($carried === null
                || $carried->approvalCarriedFromRevision !== $approvedRevision
                || $carried->approvedBy !== $approvedBy
                || $carried->approvedAt !== $approvedAt
                || $carried->recordedBy !== $approval->recordedBy
                || $carried->approvalPolicy !== $approval->approvalPolicy) {
                throw $refuse(sprintf('revision %d does not carry the approval of revision %d unchanged', $revision, $approvedRevision));
            }
        }

        if ($contract->goal !== $runRevision->goal
            || $contract->nonGoals !== $runRevision->nonGoals
            || $contract->validation !== $runRevision->validation
            // The ordered pre-review list and the surfaces are approved intent too (#1492): a carried
            // approval continues only an unchanged one, and a historical Contract without them compares [] to [].
            || $contract->preReviewValidation !== $runRevision->preReviewValidation
            || $contract->surfaces !== $runRevision->surfaces
            || $contract->acceptanceCriteria !== $runRevision->acceptanceCriteria
            || $contract->acceptanceObservations !== $runRevision->acceptanceObservations
            || $contract->tags !== $runRevision->tags
            || $contract->behaviorAnchors !== $runRevision->behaviorAnchors
            || $contract->operatingPromptManifest !== $runRevision->operatingPromptManifest
            || $contract->operatingPrompts !== $runRevision->operatingPrompts
            || $contract->baseCommit !== $runRevision->baseCommit) {
            throw $refuse(sprintf('its intent differs from revision %d', $run->contractRevision));
        }
        if (array_diff($runRevision->scope, $contract->scope) !== []) {
            throw $refuse(sprintf('it drops scope of revision %d', $run->contractRevision));
        }
        $scopeAdded = array_values(array_diff($contract->scope, $runRevision->scope));
        $patterns = (new InitContractSettings($this->rootPath))->committedFocusedTestPatterns($contract->baseCommit)['patterns'];
        foreach ($scopeAdded as $added) {
            if (!in_array($added, $contract->focusedTestFilePaths(), true) || FocusedTestPathPattern::matching($patterns, $added) === []) {
                throw $refuse('it adds ' . $added . ', which no focused-test glob committed at its base commit admits');
            }
        }

        if ((new RunLearningDecisionStore(WorkflowLearningRoot::forRun($this->rootPath, $run)))->find($run->runId) !== null) {
            throw $refuse(sprintf('the Run recorded its Learning decision, which stays bound to revision %d', $run->contractRevision));
        }
        return [
            'approval' => [
                'revision' => $approvedRevision,
                'approved_by' => $approvedBy,
                'approved_at' => $approvedAt,
                'recorded_by' => $approval->recordedBy,
            ] + ($approval->isDelegatedApproval() ? ['approval_policy' => TaskContract::APPROVAL_POLICY_DELEGATED] : []),
            'scope_added' => $scopeAdded,
        ];
    }

    public function find(string $taskId): ?GovernedRun
    {
        $path = $this->path($taskId);
        if (!is_file($path)) {
            return null;
        }
        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            throw new RuntimeException('Unable to read governed Run artifact: ' . $path);
        }

        return $this->decode($contents, $path, $taskId);
    }

    /**
     * The task ids that have a governed Run, ordered deterministically.
     *
     * `find()` answers about a task you can already name, which is all the CLI
     * ever needs. A consumer showing a project rather than a task has no such
     * list: the board is the only enumerable set of work available to it, and
     * a task with a governed Run but no card - a supported state, reported by
     * `enter` without complaint - is then not merely unrendered but absent from
     * the question. The ordering is the owner's so that two consumers cannot
     * disagree about what "all governed work" is.
     *
     * Superseded Runs live under the history root and are a different question,
     * so anything beginning with a dot is skipped; a directory carrying no
     * `run.json` is a leftover rather than a Run.
     *
     * @return list<string>
     */
    public function taskIds(): array
    {
        $layout = new ProjectLayout($this->rootPath);
        $directory = $layout->runsRoot();
        if (!is_dir($directory)) {
            return [];
        }

        $entries = scandir($directory);
        if ($entries === false) {
            throw new RuntimeException('Unable to enumerate governed Runs: ' . $directory);
        }

        $taskIds = [];
        foreach ($entries as $entry) {
            if ($entry === '' || str_starts_with($entry, '.')) {
                continue;
            }
            try {
                $runPath = $layout->runFile($entry, 'run.json');
            } catch (RuntimeException) {
                continue;
            }
            if (is_link($runPath) || !is_file($runPath)) {
                continue;
            }

            $taskIds[] = $entry;
        }
        sort($taskIds, SORT_STRING);

        return $taskIds;
    }

    /**
     * A carried approval repeats an earlier human decision; it never outranks a later one. Once a human
     * retired the Run, or the Run was closed, its successor needs a human approval made for that purpose.
     */
    private function assertCarriedApprovalMaySucceed(GovernedRun $existing, TaskContract $contract): void
    {
        if (!$contract->hasCarriedApproval()) {
            return;
        }
        $retired = (new RunRetirementStore($this->rootPath))->findForRun($existing) !== null;
        $closed = (new RunVerificationReceiptStore($this->rootPath))->find($existing->taskId)?->runId === $existing->runId;
        if (!$retired && !$closed) {
            return;
        }

        throw new RuntimeException(sprintf(
            'Contract revision %d for %s only carries the approval of revision %d, and governed Run %s has been %s. '
            . 'A successor Run needs a human approval: rerun `agent-loop workflow plan %s ... --supersede` and approve the new revision.',
            $contract->revision,
            $contract->taskId,
            $contract->approvalCarriedFromRevision ?? 0,
            $existing->runId,
            $retired ? 'retired' : 'closed',
            $contract->taskId,
        ));
    }

    public function findForContract(TaskContract $contract): ?GovernedRun
    {
        $existing = $this->find($contract->taskId);
        if ($existing === null) {
            return null;
        }

        return $existing->contractRevision === $contract->revision
            && $existing->contractSource === $this->contractSource($contract)
                ? $existing
                : null;
    }

    public function path(string $taskId): string
    {
        return (new ProjectLayout($this->rootPath))->runFile($taskId, 'run.json');
    }

    /** @return array{path: string, sha256: string} */
    private function contractSource(TaskContract $contract): array
    {
        $contractHash = hash_file('sha256', $contract->path);
        if ($contractHash === false) {
            throw new RuntimeException('Unable to hash approved Contract: ' . $contract->path);
        }

        return [
            'path' => PathResolver::relativeTo($this->rootPath, $contract->path),
            'sha256' => 'sha256:' . $contractHash,
        ];
    }

    /** @param array{path: string, sha256: string} $contractSource */
    private function newRun(
        TaskContract $contract,
        array $contractSource,
        Session $session,
        ?string $learningRootReference,
    ): GovernedRun {
        return new GovernedRun(
            'run:' . $contract->taskId . ':' . bin2hex(random_bytes(8)),
            $contract->taskId,
            $contract->revision,
            $contractSource,
            $session->id,
            $learningRootReference,
            (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
            $this->path($contract->taskId),
        );
    }

    private function assertSupersededSessionIsClosed(GovernedRun $run): void
    {
        $layout = new ProjectLayout($this->rootPath);
        $sessions = new SessionStore();
        if (!$sessions->exists($layout->sessionsRoot(), $run->sessionId)) {
            return;
        }

        $session = $sessions->load($layout->sessionsRoot(), $run->sessionId);
        if (!$session->status->isClosed()) {
            throw new RuntimeException(sprintf(
                'Cannot supersede governed Run %s while its Session %s is %s. Close or drop the Session first.',
                $run->runId,
                $session->id,
                $session->status->value,
            ));
        }
    }

    /** @param array{path: string, sha256: string} $contractSource */
    private function replaceSupersededRun(
        GovernedRun $existing,
        TaskContract $contract,
        array $contractSource,
        Session $session,
        ?string $learningRootReference,
    ): GovernedRun {
        $replacement = $this->newRun($contract, $contractSource, $session, $learningRootReference);
        $archiveDirectory = $this->archive($existing);

        try {
            $this->writeSupersession($archiveDirectory . '/supersession.json', $existing, $replacement, $contract);
            $this->write($replacement);
        } catch (RuntimeException $exception) {
            $this->restoreArchive($archiveDirectory, dirname($existing->path), $exception);
            throw $exception;
        }

        return $replacement;
    }

    /**
     * Advance the open Run to `$contract`, which only carries the approval the Run works under (#1263). The Run
     * keeps its id, Session and execution plan, which stays bound to the anchor revision; run.json is the single
     * commit point, written last, so a retry after a crash converges. Holds the Contract mutation lock, so no
     * revision can be written while the decision is re-checked and committed.
     *
     * @param array{path: string, sha256: string} $contractSource
     */
    private function continueRun(GovernedRun $existing, TaskContract $contract, array $contractSource, ?string $learningRootReference): GovernedRun
    {
        if ($existing->learningRoot !== $learningRootReference) {
            throw new RuntimeException(sprintf(
                'Existing governed Run %s is governed against Learning root %s, not %s.',
                $existing->runId,
                $existing->learningRoot ?? 'the project-configured location',
                $learningRootReference ?? 'the project-configured location',
            ));
        }

        return (new TaskContractStore($this->rootPath))->withCurrentRevision(
            $contract->taskId,
            $contract->revision,
            function (TaskContract $locked) use ($existing, $contractSource): GovernedRun {
                $current = $this->find($existing->taskId);
                if ($this->contractSource($locked) !== $contractSource
                    || $current === null
                    || $current->toArray() !== $existing->toArray()) {
                    throw new RuntimeException(sprintf(
                        'Governed Run %s or its Contract changed while the Run was continued; run enter again.',
                        $existing->runId,
                    ));
                }
                $continuation = $this->continuation($current, $locked)
                    ?? throw new RuntimeException('Governed Run ' . $current->runId . ' no longer continues under revision ' . $locked->revision . '.');
                $this->assertKeptPlanMayContinue($current, $locked);
                $extension = $locked->scopeExtension
                    ?? throw new RuntimeException('A carried Contract revision requires its scope extension.');
                if (!isset($extension['patterns'], $extension['added_by'])) {
                    // Only a focused-test carry continues a Run; a base refresh always starts a new one.
                    throw new RuntimeException('Governed Run ' . $current->runId . ' continues only a focused-test scope extension.');
                }
                $this->archiveContinuedSnapshot($current);

                $planExists = (new ExecutionPlanStore($this->rootPath))->find($current->taskId) !== null;
                $continued = new GovernedRun(
                    $current->runId,
                    $current->taskId,
                    $locked->revision,
                    $contractSource,
                    $current->sessionId,
                    $current->learningRoot,
                    $current->preparedAt,
                    $current->path,
                    // A plan prepared later binds the Run's own revision, so only an existing plan needs an anchor.
                    $current->executionAnchor ?? ($planExists
                        ? ['contract_revision' => $current->contractRevision, 'contract_source' => $current->contractSource]
                        : null),
                    [...$current->carriedRevisions, [
                        'from_contract_revision' => $current->contractRevision,
                        'from_contract_source' => $current->contractSource,
                        'to_contract_revision' => $locked->revision,
                        'to_contract_source' => $contractSource,
                        'approval' => $continuation['approval'],
                        'scope_added' => $continuation['scope_added'],
                        'patterns' => $extension['patterns'],
                        'added_by' => $extension['added_by'],
                        'session_id' => $current->sessionId,
                        'continued_at' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
                        'new_human_approval' => false,
                    ]],
                );
                $this->write($continued);

                return $continued;
            },
        );
    }

    /**
     * Keep the Run-directory Contract snapshot and Recall input of the revision the Run leaves, so the Run
     * stays explainable once both are rewritten for the carried revision. Idempotent for a retried continuation.
     *
     * An artifact that is not of the revision the Run leaves is not archived under that revision: an enter
     * interrupted after run.json leaves the snapshot of an earlier revision, which its own archive already keeps.
     */
    private function archiveContinuedSnapshot(GovernedRun $run): void
    {
        $layout = new ProjectLayout($this->rootPath);
        $directory = $layout->runDirectory($run->taskId, self::continuedSnapshotDirectory($run->contractRevision));
        foreach (['contract.json', 'recall-input.json'] as $name) {
            $source = $layout->runFile($run->taskId, $name);
            if (!is_file($source)) {
                continue;
            }
            $contents = file_get_contents($source);
            if (!is_string($contents)) {
                throw new RuntimeException('Unable to read governed Run artifact for its continuation archive: ' . $source);
            }
            if (!hash_equals($run->contractSource['sha256'], self::artifactContractDigest($name, $contents))) {
                continue;
            }
            if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
                throw new RuntimeException('Unable to create governed Run continuation archive: ' . $directory);
            }
            $target = $directory . '/' . $name;
            if (is_file($target)) {
                if (!hash_equals((string) file_get_contents($target), $contents)) {
                    throw new RuntimeException('Governed Run continuation archive differs from the Run artifact it keeps: ' . $target);
                }
                continue;
            }
            $tmp = $target . '.tmp.' . bin2hex(random_bytes(6));
            if (file_put_contents($tmp, $contents) === false || !rename($tmp, $target)) {
                if (is_file($tmp) && !unlink($tmp)) {
                    throw new RuntimeException('Unable to remove temporary governed Run continuation archive: ' . $tmp);
                }
                throw new RuntimeException('Unable to write governed Run continuation archive: ' . $target);
            }
        }
    }

    /**
     * The Contract source digest a Run artifact belongs to: the snapshot's own digest, or the digest the Recall
     * input names. An empty string for a Recall input that names none, so it matches no source.
     */
    private static function artifactContractDigest(string $name, string $contents): string
    {
        if ($name === 'contract.json') {
            return 'sha256:' . hash('sha256', $contents);
        }
        $input = json_decode($contents, true);
        $digest = is_array($input) && is_array($input['contract'] ?? null) ? ($input['contract']['sha256'] ?? null) : null;

        return is_string($digest) ? $digest : '';
    }

    /** Run-relative directory that keeps the Run's snapshot of `$revision` after the Run continued past it. */
    public static function continuedSnapshotDirectory(int $revision): string
    {
        return sprintf('carried/rev-%03d', $revision);
    }

    private function archive(GovernedRun $run): string
    {
        $layout = new ProjectLayout($this->rootPath);
        $archiveRoot = $layout->runHistoryRoot($run->taskId);
        if (!is_dir($archiveRoot) && !mkdir($archiveRoot, 0o775, true) && !is_dir($archiveRoot)) {
            throw new RuntimeException('Unable to create governed Run history directory: ' . $archiveRoot);
        }

        $runPathSegment = preg_replace('/[^A-Za-z0-9._-]+/', '-', $run->runId);
        if (!is_string($runPathSegment) || trim($runPathSegment, '-.') === '') {
            throw new RuntimeException('Unable to derive archive path from governed Run id: ' . $run->runId);
        }
        $archiveDirectory = $archiveRoot . '/' . trim($runPathSegment, '-');
        if (file_exists($archiveDirectory)) {
            throw new RuntimeException('Governed Run archive already exists: ' . $archiveDirectory);
        }

        $currentDirectory = dirname($run->path);
        if (!rename($currentDirectory, $archiveDirectory)) {
            throw new RuntimeException(sprintf(
                'Unable to archive governed Run %s from %s to %s.',
                $run->runId,
                $currentDirectory,
                $archiveDirectory,
            ));
        }

        return $archiveDirectory;
    }

    private function restoreArchive(string $archiveDirectory, string $currentDirectory, RuntimeException $cause): void
    {
        if (is_dir($currentDirectory)) {
            $entries = array_values(array_diff(scandir($currentDirectory) ?: [], ['.', '..']));
            if ($entries !== [] || !rmdir($currentDirectory)) {
                throw new RuntimeException(
                    'Unable to restore superseded governed Run after replacement failure because the current Run directory is not empty: '
                    . $currentDirectory,
                    0,
                    $cause,
                );
            }
        }
        if (!rename($archiveDirectory, $currentDirectory)) {
            throw new RuntimeException(
                'Unable to restore superseded governed Run after replacement failure: ' . $archiveDirectory,
                0,
                $cause,
            );
        }

        $supersessionPath = $currentDirectory . '/supersession.json';
        if (is_file($supersessionPath) && !unlink($supersessionPath)) {
            throw new RuntimeException(
                'Governed Run was restored after replacement failure, but supersession metadata could not be removed: '
                . $supersessionPath,
                0,
                $cause,
            );
        }
    }

    private function writeSupersession(
        string $path,
        GovernedRun $existing,
        GovernedRun $replacement,
        TaskContract $contract,
    ): void {
        $document = [
            'schema_version' => '1.0',
            'kind' => 'governed_run_supersession',
            'task_id' => $existing->taskId,
            'superseded_run_id' => $existing->runId,
            'replacement_run_id' => $replacement->runId,
            'superseded_contract_revision' => $existing->contractRevision,
            'replacement_contract_revision' => $replacement->contractRevision,
            'approved_by' => $contract->approvedBy,
            'approved_at' => $contract->approvedAt,
            'recorded_at' => (new DateTimeImmutable())->format(DateTimeInterface::ATOM),
        ] + ($contract->hasCarriedApproval()
            // The replacement repeats an earlier human approval; name it rather than let it read as a new one.
            ? ['approval_carried_from_revision' => $contract->approvalCarriedFromRevision]
            : []) + ($contract->isDelegatedApproval() ? ['approval_policy' => TaskContract::APPROVAL_POLICY_DELEGATED] : []);
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($tmp, CanonicalJson::pretty($document)) === false || !rename($tmp, $path)) {
            if (is_file($tmp) && !unlink($tmp)) {
                throw new RuntimeException('Unable to remove temporary governed Run supersession artifact: ' . $tmp);
            }
            throw new RuntimeException('Unable to write governed Run supersession artifact: ' . $path);
        }
    }

    private function write(GovernedRun $run): void
    {
        $directory = dirname($run->path);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create governed Run directory: ' . $directory);
        }
        $tmp = $run->path . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($tmp, CanonicalJson::pretty($run->toArray())) === false || !rename($tmp, $run->path)) {
            if (is_file($tmp) && !unlink($tmp)) {
                throw new RuntimeException('Unable to remove temporary governed Run artifact: ' . $tmp);
            }
            throw new RuntimeException('Unable to write governed Run artifact: ' . $run->path);
        }
    }

    /**
     * The Run that ended with a Contract revision: from the archive, or still in place, where a newer revision
     * leaves it until it is entered. Null when none is recorded.
     *
     * @throws RuntimeException when the Run of that revision cannot be read
     */
    public function findForRevision(string $taskId, int $revision): ?GovernedRun
    {
        $archive = (new ProjectLayout($this->rootPath))->runHistoryRoot($taskId);
        foreach (is_dir($archive) ? (scandir($archive) ?: []) : [] as $entry) {
            $directory = $archive . '/' . $entry;
            if (str_starts_with($entry, '.') || is_link($directory) || !is_dir($directory)) {
                continue;
            }
            $path = $directory . '/run.json';
            try {
                if (!is_file($path) || is_link($path)) {
                    throw new RuntimeException('Archived governed Run artifact is missing or a symbolic link: ' . $path);
                }
                $run = $this->readAt($path, $taskId);
            } catch (RuntimeException $damage) {
                if ($this->supersededRevision($directory . '/supersession.json') === $revision) {
                    throw $damage;
                }
                continue;
            }
            if ($run->contractRevision === $revision) {
                return $run;
            }
        }
        $current = $this->find($taskId);

        return $current?->contractRevision === $revision ? $current : null;
    }

    /** A record beside the Run's run.json, which is in the archive once a newer revision has been entered. */
    public function recordPath(GovernedRun $run, string $name): string
    {
        $path = dirname($run->path) . '/' . $name;
        if (file_exists($path) && !(new ProjectLayout($this->rootPath))->isRunPathWithinRunsRoot($path)) {
            throw new RuntimeException('Run record is outside the runs directory: ' . $path);
        }

        return $path;
    }

    /** The Contract revision an archived Run was replaced at, as its supersession record names it. */
    private function supersededRevision(string $path): ?int
    {
        $contents = is_file($path) && !is_link($path) ? file_get_contents($path) : null;
        $record = is_string($contents) ? json_decode($contents, true) : null;
        $revision = is_array($record) ? ($record['superseded_contract_revision'] ?? null) : null;

        return is_int($revision) ? $revision : null;
    }

    /**
     * Read the run.json at $path - a current or an archived Run - with the same checks find() applies, so a
     * read-only consumer such as RunRetentionInventory accepts exactly what the store loads.
     */
    public function readAt(string $path, string $expectedTaskId): GovernedRun
    {
        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            throw new RuntimeException('Unable to read governed Run artifact: ' . $path);
        }

        return $this->decode($contents, $path, $expectedTaskId);
    }

    private function decode(string $json, string $path, string $expectedTaskId): GovernedRun
    {
        try {
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Invalid governed Run JSON in ' . $path . ': ' . $exception->getMessage(), 0, $exception);
        }
        if (!is_array($data) || ($data['schema_version'] ?? null) !== '1.0' || ($data['kind'] ?? null) !== 'governed_run') {
            throw new RuntimeException('Unsupported governed Run schema in ' . $path . '.');
        }

        $taskId = PersistedJson::requiredString($data, 'task_id', $path);
        if ($taskId !== $expectedTaskId) {
            throw new RuntimeException('Governed Run task id does not match requested task: ' . $path);
        }
        $revision = $data['contract_revision'] ?? null;
        if (!is_int($revision) || $revision < 1) {
            throw new RuntimeException('Governed Run contract_revision must be a positive integer in ' . $path . '.');
        }
        $source = $this->decodedSource($data['contract_source'] ?? null, 'contract_source', $path);
        $sessionId = PersistedJson::requiredString($data, 'session_id', $path);
        $carriedRevisions = $this->decodedCarriedRevisions($data, $revision, $source, $sessionId, $path);
        $anchor = null;
        if (array_key_exists('execution_anchor', $data)) {
            $value = $data['execution_anchor'];
            $anchorRevision = is_array($value) ? ($value['contract_revision'] ?? null) : null;
            // The anchor is the revision some continuation left, which is not necessarily the first (#1358).
            $anchoredEntries = array_values(array_filter(
                $carriedRevisions,
                static fn (array $entry): bool => $entry['from_contract_revision'] === $anchorRevision,
            ));
            if (!is_array($value) || $anchoredEntries === []) {
                throw new RuntimeException('Governed Run execution_anchor must name a revision the Run continued from in ' . $path . '.');
            }
            $anchor = [
                'contract_revision' => $anchoredEntries[0]['from_contract_revision'],
                'contract_source' => $this->decodedSource($value['contract_source'] ?? null, 'execution_anchor.contract_source', $path),
            ];
            if ($anchor['contract_source'] !== $anchoredEntries[0]['from_contract_source']) {
                throw new RuntimeException('Governed Run execution_anchor must name a revision the Run continued from with the Contract source it continued from in ' . $path . '.');
            }
        }

        return new GovernedRun(
            PersistedJson::requiredString($data, 'run_id', $path),
            $taskId,
            $revision,
            $source,
            $sessionId,
            $this->optionalLearningRoot($data, $path),
            PersistedJson::requiredString($data, 'prepared_at', $path),
            $path,
            $anchor,
            $carriedRevisions,
        );
    }

    /** @return array{path: string, sha256: string} */
    private function decodedSource(mixed $source, string $field, string $path): array
    {
        if (!is_array($source)) {
            throw new RuntimeException('Governed Run ' . $field . ' must be an object in ' . $path . '.');
        }
        $sourcePath = PersistedJson::requiredString($source, 'path', $path . '#' . $field);
        $sourceHash = PersistedJson::requiredString($source, 'sha256', $path . '#' . $field);
        if (preg_match('/^sha256:[a-f0-9]{64}$/', $sourceHash) !== 1) {
            throw new RuntimeException('Governed Run ' . $field . '.sha256 is invalid in ' . $path . '.');
        }

        return ['path' => $sourcePath, 'sha256' => $sourceHash];
    }

    /**
     * Read the continuation lineage, absent from a Run that never continued. Each entry must lead from the
     * previous one's revision and Contract source under the same approval tuple, the last to the Run's own,
     * and none may claim a new human approval.
     *
     * @param array<string, mixed> $data
     * @param array{path: string, sha256: string} $source
     *
     * @return list<array{
     *     from_contract_revision: int,
     *     from_contract_source: array{path: string, sha256: string},
     *     to_contract_revision: int,
     *     to_contract_source: array{path: string, sha256: string},
     *     approval: array{revision: int, approved_by: string, approved_at: string, recorded_by: string|null, approval_policy?: 'delegated'},
     *     scope_added: list<string>,
     *     patterns: list<string>,
     *     added_by: string,
     *     session_id: string,
     *     continued_at: string,
     *     new_human_approval: false
     * }>
     */
    private function decodedCarriedRevisions(array $data, int $revision, array $source, string $sessionId, string $path): array
    {
        if (!array_key_exists('carried_revisions', $data)) {
            return [];
        }
        $invalid = static fn (string $why): RuntimeException => new RuntimeException(
            'Governed Run carried_revisions is invalid (' . $why . ') in ' . $path . '.',
        );
        $entries = $data['carried_revisions'];
        if (!is_array($entries) || $entries === [] || !array_is_list($entries)) {
            throw $invalid('it must be a non-empty list');
        }
        $isStringList = static fn (mixed $value): bool => is_array($value) && $value !== [] && array_is_list($value)
            && array_filter($value, static fn (mixed $item): bool => !is_string($item) || trim($item) === '') === [];

        $decoded = [];
        $previous = null;
        foreach ($entries as $index => $entry) {
            $context = $path . '#carried_revisions.' . $index;
            $from = is_array($entry) ? ($entry['from_contract_revision'] ?? null) : null;
            $to = is_array($entry) ? ($entry['to_contract_revision'] ?? null) : null;
            $approval = is_array($entry) ? ($entry['approval'] ?? null) : null;
            $approvedRevision = is_array($approval) ? ($approval['revision'] ?? null) : null;
            $recordedBy = is_array($approval) ? ($approval['recorded_by'] ?? null) : null;
            if (!is_array($entry) || !is_int($from) || !is_int($to) || $from < 1 || $to <= $from
                || !is_array($approval) || !is_int($approvedRevision) || $approvedRevision < 1 || $approvedRevision > $from
                || ($recordedBy !== null && (!is_string($recordedBy) || trim($recordedBy) === ''))) {
                throw $invalid('entry ' . $index . ' must lead from an earlier to a later revision under an earlier approval');
            }
            if (($entry['new_human_approval'] ?? null) !== false) {
                throw $invalid('entry ' . $index . ' must record new_human_approval false');
            }
            if (!$isStringList($entry['scope_added'] ?? null) || !$isStringList($entry['patterns'] ?? null)) {
                throw $invalid('entry ' . $index . ' must list the scope it added and the globs that admitted it');
            }
            $fromSource = $this->decodedSource($entry['from_contract_source'] ?? null, 'carried_revisions.' . $index . '.from_contract_source', $path);
            if (array_key_exists('approval_policy', $approval) && $approval['approval_policy'] !== TaskContract::APPROVAL_POLICY_DELEGATED) {
                throw $invalid('entry ' . $index . ' names an unknown approval_policy');
            }
            $entryApproval = [
                'revision' => $approvedRevision,
                'approved_by' => PersistedJson::requiredString($approval, 'approved_by', $context . '.approval'),
                'approved_at' => PersistedJson::requiredString($approval, 'approved_at', $context . '.approval'),
                'recorded_by' => $recordedBy,
            ] + (array_key_exists('approval_policy', $approval) ? ['approval_policy' => TaskContract::APPROVAL_POLICY_DELEGATED] : []);
            if ($previous !== null && ($previous['to_contract_revision'] !== $from || $previous['approval'] !== $entryApproval)) {
                throw $invalid('entry ' . $index . ' does not continue the previous entry under the same approval');
            }
            if ($previous !== null && $previous['to_contract_source'] !== $fromSource) {
                throw $invalid('entry ' . $index . ' does not continue from the Contract source the previous entry led to');
            }
            if (PersistedJson::requiredString($entry, 'session_id', $context) !== $sessionId) {
                throw $invalid('entry ' . $index . ' names another Session');
            }
            /** @var list<string> $scopeAdded */
            $scopeAdded = $entry['scope_added'];
            /** @var list<string> $patterns */
            $patterns = $entry['patterns'];
            $previous = [
                'from_contract_revision' => $from,
                'from_contract_source' => $fromSource,
                'to_contract_revision' => $to,
                'to_contract_source' => $this->decodedSource($entry['to_contract_source'] ?? null, 'carried_revisions.' . $index . '.to_contract_source', $path),
                'approval' => $entryApproval,
                'scope_added' => $scopeAdded,
                'patterns' => $patterns,
                'added_by' => PersistedJson::requiredString($entry, 'added_by', $context),
                'session_id' => $sessionId,
                'continued_at' => PersistedJson::requiredString($entry, 'continued_at', $context),
                'new_human_approval' => false,
            ];
            $decoded[] = $previous;
        }
        if ($previous['to_contract_revision'] !== $revision || $previous['to_contract_source'] !== $source) {
            throw $invalid('the last entry must lead to the Run\'s own Contract revision and source');
        }

        return $decoded;
    }

    /**
     * A Learning repository inside the project is recorded project-relative, which survives a clone.
     * One outside the project has no portable path, so the Run records that its location is
     * configuration-owned and re-resolves it through ProjectLayout on every read.
     */
    private function portableLearningRoot(string $learningRoot): ?string
    {
        $normalized = rtrim(str_replace('\\', '/', $learningRoot), '/');
        if ($normalized === '') {
            throw new RuntimeException('A governed Run requires a durable Learning root.');
        }

        $reference = PathResolver::relativeTo($this->rootPath, $normalized);
        if (!PathResolver::isAbsolute($reference)) {
            return $reference;
        }

        $configured = (new ProjectLayout($this->rootPath))->learningRoot();
        if (rtrim(str_replace('\\', '/', $configured), '/') !== $normalized) {
            throw new RuntimeException(sprintf(
                'Learning root %s is outside the project and is not the configured one, so no governed Run could '
                . 'record it portably. Set paths.learning_root in .agent-loop/init.json instead of passing it per command.',
                $normalized,
            ));
        }

        return null;
    }

    /** @param array<string, mixed> $data */
    private function optionalLearningRoot(array $data, string $path): ?string
    {
        if (!array_key_exists('learning_root', $data)) {
            throw new RuntimeException($path . ' requires non-empty learning_root.');
        }
        $value = $data['learning_root'];
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || trim($value) === '' || PathResolver::isAbsolute($value)) {
            throw new RuntimeException($path . ' learning_root must be a project-relative path or null.');
        }

        return trim($value);
    }
}
