<?php

declare(strict_types=1);

namespace voku\AgentLoop\Run;

use Closure;
use RuntimeException;
use voku\AgentLearning\RunLearningDecision;
use voku\AgentLearning\RunLearningDecisionStore;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowLearningRoot;
use voku\AgentSession\Session;
use voku\AgentSession\SessionStatus;
use voku\AgentSession\SessionStore;

/**
 * A governed Run that `workflow close` closed, and which is therefore frozen (#1237).
 *
 * Closing a Run records its final verification receipt and follows its durable
 * Learning decision. Both conclude the Run on one exact implementation. A later
 * edit in the owner checkout does not reopen that conclusion: an amendment is a
 * new approved Contract revision, which gets a new Run.
 *
 * The record exists only while every persisted fact still binds to the Run: the
 * Run is current and not retired, the approved Contract still has the Run's
 * revision and digest, the Session is done or pruned, the receipt and the
 * Learning decision name this Run, its revision, its Contract digest and one
 * implementation snapshot. Anything else is not a closed Run, and today's
 * currentness checks apply to it. This is a pure comparison of persisted
 * records: nothing is captured from the workspace. Corrupt owner files are not
 * tolerated; their decode errors propagate.
 */
final readonly class ClosedRunRecord
{
    private function __construct(
        public GovernedRun $run,
        public RunVerificationReceipt $receipt,
        public RunLearningDecision $learningDecision,
        public string $implementationSnapshot,
    ) {
    }

    public static function find(string $rootPath, string $taskId): ?self
    {
        $run = (new GovernedRunStore($rootPath))->find($taskId);
        if ($run === null) {
            return null;
        }

        return self::forRun(
            $rootPath,
            $run,
            (new TaskContractStore($rootPath))->find($taskId),
            self::boundSession($rootPath, $run),
        );
    }

    /**
     * The same answer as find() for a Run, Contract and Run-bound Session the caller already read.
     * A null Session means the Run's Session was pruned.
     */
    /**
     * @param (Closure(): ?RunLearningDecision)|null $learningDecisionReader the caller's read of the Run's
     *        Learning decision, so one projection reads it once (#1350); null reads it here
     */
    public static function forRun(
        string $rootPath,
        GovernedRun $run,
        ?TaskContract $contract,
        ?Session $session,
        ?Closure $learningDecisionReader = null,
    ): ?self {
        if ((new RunRetirementStore($rootPath))->findForRun($run) !== null) {
            return null;
        }
        if (!self::contractStillBinds($run, $contract)) {
            return null;
        }
        if ($session !== null && ($session->id !== $run->sessionId || $session->status !== SessionStatus::DONE)) {
            return null;
        }

        $receipt = (new RunVerificationReceiptStore($rootPath))->find($run->taskId);
        if ($receipt === null || !self::receiptBinds($run, $receipt)) {
            return null;
        }

        $snapshot = $receipt->implementationSnapshot;
        if ($snapshot === null) {
            return null;
        }

        $decision = $learningDecisionReader !== null
            ? $learningDecisionReader()
            : (new RunLearningDecisionStore(WorkflowLearningRoot::forRun($rootPath, $run)))->find($run->runId);
        if ($decision === null || !self::learningDecisionBinds($run, $receipt->contractRevision, $snapshot, $decision)) {
            return null;
        }

        return new self($run, $receipt, $decision, $snapshot);
    }

    /**
     * The command that amends a closed Run: a new Contract revision that needs its own approval.
     */
    public static function amendmentAction(string $taskId): string
    {
        return 'agent-loop workflow plan ' . $taskId
            . ' --by <planner> --file <task-context-file> --goal <goal> --validation <command> --supersede';
    }

    private static function boundSession(string $rootPath, GovernedRun $run): ?Session
    {
        $root = (new ProjectLayout($rootPath))->sessionsRoot();
        $sessions = new SessionStore();
        if (!is_dir($root) || !$sessions->exists($root, $run->sessionId)) {
            return null;
        }
        $session = $sessions->load($root, $run->sessionId);
        if ($session->taskId !== $run->taskId) {
            throw new RuntimeException('Governed Run Session belongs to another task.');
        }

        return $session;
    }

    private static function contractStillBinds(GovernedRun $run, ?TaskContract $contract): bool
    {
        if (
            $contract === null
            || $contract->taskId !== $run->taskId
            || !$contract->hasNonReservedApproval()
            || $contract->revision !== $run->contractRevision
        ) {
            return false;
        }
        $hash = hash_file('sha256', $contract->path);

        return $hash !== false && hash_equals($run->contractSource['sha256'], 'sha256:' . $hash);
    }

    private static function receiptBinds(GovernedRun $run, RunVerificationReceipt $receipt): bool
    {
        return $receipt->runId === $run->runId
            && $receipt->taskId === $run->taskId
            && $receipt->contractRevision === $run->contractRevision
            && hash_equals($run->contractSource['sha256'], $receipt->contractSha256)
            && in_array($receipt->verdict, ['satisfied', 'accepted_risk'], true);
    }

    private static function learningDecisionBinds(
        GovernedRun $run,
        int $contractRevision,
        string $implementationSnapshot,
        RunLearningDecision $decision,
    ): bool {
        return $decision->runId === $run->runId
            && !str_starts_with($decision->decidedBy, 'standing:')
            && $decision->contractRevision === $contractRevision
            && $decision->implementationSnapshot !== null
            && hash_equals($implementationSnapshot, $decision->implementationSnapshot);
    }
}
