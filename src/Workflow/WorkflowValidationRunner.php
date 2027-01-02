<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\Init\InitValidationReuseSettings;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentSession\Session;
use voku\AgentSession\ValidationEvidence;
use voku\AgentSession\ValidationEvidenceStore;
use voku\AgentSession\ValidationStatus;

/**
 * Executes only the validation obligations already authorized by the approved Contract.
 *
 * The runner observes exit codes and binds them to the exact implementation snapshot and to the commit that is checked
 * out: a pass counts until a later commit changes a file outside the approved scope. A test run that executed no test
 * is a failure, also with exit code 0.
 * It never upgrades a failed command, invents a command, or accepts risk.
 *
 * A reused pass is normally bound to Git metadata as well, so after a commit only a command declared
 * Git-metadata-independent at the Contract base (`validation.reuse.git_independent_commands`) can still
 * be reused, and its note names that declaration.
 */
final readonly class WorkflowValidationRunner
{
    public const string RECORDED_BY = 'agent-loop.finish';

    /** recorded_by of a pass finish reused from the pipeline instead of executing; report, review and close readiness show it as reused. */
    public const string RECORDED_BY_REUSED = 'agent-loop.finish.reused';

    public static function isReused(?string $recordedBy): bool
    {
        return $recordedBy === self::RECORDED_BY_REUSED;
    }

    public function __construct(private string $rootPath)
    {
    }

    public function run(TaskContract $contract, GovernedRun $run, Session $session): void
    {
        $this->assertBinding($contract, $run, $session);
        $snapshot = ImplementationSnapshot::capture($this->rootPath, $contract);
        $store = new ValidationEvidenceStore();
        $selection = $store->select(
            $session,
            $contract->revision,
            $snapshot->digest,
            $contract->validation,
        );

        /** @var array<string, ValidationEvidence> $passes the latest result of a command on this snapshot, when it is a pass */
        $passes = [];
        // A result finish already observed on this snapshot that is not a pass (a failure, before --revalidate) is
        // newer than any pre-review pass, so nothing is reused in this run: the commands really execute again.
        $observedNonPass = false;
        // A pass finish itself executed on this snapshot (for example before an interruption) counts as "a command
        // executed": as within one call, the commands after it execute too, across finish calls.
        $executedByFinish = false;
        $outside = new PassOutsideScope($this->rootPath, $contract);
        foreach ($contract->validation as $command) {
            $current = $selection->currentFor($command);
            if ($current?->status === ValidationStatus::PASSED) {
                $passes[$command] = $current;
                $executedByFinish = $executedByFinish || ($current->recordedBy === self::RECORDED_BY && $outside->outdated($current, $store->all($session)) === null);
            } elseif ($current !== null) {
                $observedNonPass = true;
            }
        }

        $diagStore = new ValidationDiagnosticStore($this->rootPath);
        $gateway = new ExecutionGateway($this->rootPath);
        // Like verify, finish reuses a command only while every earlier one was reused: once one executes, it may
        // change state that the reuse identity does not cover, so the rest execute as well.
        // Bound to a --workspace (#1487), the content is observed in that worktree: only a receipt the accepted verify
        // attempt recorded in that same worktree, or a remote verify pass of the same candidate tree, can match there
        // (#1724), so a pass from anywhere else executes.
        $mayReuse = !$observedNonPass && !$executedByFinish;
        $boundWorkspace = ObservedWorkspace::bound($this->rootPath);
        $failed = false;

        foreach ($contract->validation as $command) {
            // Asked again for each command: one that ran in this call ends the passes behind it. Behind a failure only such
            // passes are replaced, because no risk can be accepted next to them.
            $pass = $passes[$command] ?? null;
            if ($pass === null ? $failed : $outside->outdated($pass, $store->all($session)) === null) {
                continue;
            }

            // Read before the command, so a commit that arrives while it runs ends this pass.
            $headCommit = GitWorkTree::headCommit(ObservedWorkspace::contentRoot($this->rootPath));
            $reused = $mayReuse ? $gateway->finishReusableValidation($contract->taskId, $command, $boundWorkspace) : null;
            // The reused pass is bound to the snapshot captured above, so the scope must still be that snapshot now.
            if (is_array($reused) && hash_equals($snapshot->digest, ImplementationSnapshot::capture($this->rootPath, $contract)->digest)) {
                $store->record(
                    $session,
                    $contract->revision,
                    $command,
                    ValidationStatus::PASSED,
                    0,
                    null,
                    self::RECORDED_BY_REUSED,
                    match (true) {
                        isset($reused['remote']) && $reused['remote']['attested_by'] === null => sprintf(
                            'not executed on this host: %s attempt %d accepted the remote run %s on exactly this candidate, whose jobs and steps the Contract-approved remote acceptance coverage maps to this command (%s)',
                            $reused['stage_id'],
                            $reused['attempt'],
                            $reused['remote']['url'],
                            $reused['reference'],
                        ),
                        isset($reused['remote']) => sprintf(
                            'not executed on this host: %s attempt %d accepted the remote run %s on exactly this candidate, attested by %s to cover this command (%s)',
                            $reused['stage_id'],
                            $reused['attempt'],
                            $reused['remote']['url'],
                            $reused['remote']['attested_by'],
                            $reused['reference'],
                        ),
                        default => sprintf(
                            'reused, not executed: %s attempt %d passed it on the accepted candidate and the identity is unchanged%s (%s)',
                            $reused['stage_id'],
                            $reused['attempt'],
                            $reused['git_independent']
                                ? ' apart from HEAD, the index and the refs, because ' . InitValidationReuseSettings::KEY . ' in .agent-loop/init.json as committed at the Contract base commit declares this command Git-metadata-independent'
                                : '',
                            $reused['reference'],
                        ),
                    },
                    implementationSnapshot: $snapshot->digest,
                    headCommit: $headCommit,
                );
                continue;
            }
            $mayReuse = false;

            $started = hrtime(true);
            $execResult = (new DeclaredValidationShell())->executeDeclaredValidationShell($command, ObservedWorkspace::contentRoot($this->rootPath));
            $exitCode = $execResult['exitCode'];
            $output = $execResult['output'];
            $durationMs = max(0, (int) ((hrtime(true) - $started) / 1_000_000));

            $after = ImplementationSnapshot::capture($this->rootPath, $contract);
            if (!hash_equals($snapshot->digest, $after->digest)) {
                throw new RuntimeException(sprintf(
                    "Validation command '%s' changed approved implementation scope while it was being observed; refusing stale validation evidence.",
                    $command,
                ));
            }

            $store->record(
                $session,
                $contract->revision,
                $command,
                $execResult['failure'] === null ? ValidationStatus::PASSED : ValidationStatus::FAILED,
                $exitCode,
                $durationMs,
                self::RECORDED_BY,
                $exitCode === 0 ? $execResult['failure'] : null,
                implementationSnapshot: $snapshot->digest,
                headCommit: $headCommit,
            );

            if ($execResult['failure'] !== null) {
                $diag = ValidationDiagnostic::fromExecution(
                    $contract->taskId,
                    $contract->revision,
                    $command,
                    $exitCode,
                    $output,
                );
                // The first failure is the one to repair.
                if (!$failed) {
                    $diagStore->record($diag);
                }
                $failed = true;
                // Only --revalidate goes on: without it, the first failure ends finish.
                if (!$observedNonPass) {
                    return;
                }
            }
        }

        if (!$failed) {
            $diagStore->clear($contract->taskId);
        }
    }

    private function assertBinding(TaskContract $contract, GovernedRun $run, Session $session): void
    {
        if ($contract->status !== TaskContract::APPROVED) {
            throw new RuntimeException('Finish-owned validation requires an approved Contract.');
        }
        if ($contract->taskId !== $run->taskId || $session->taskId !== $run->taskId) {
            throw new RuntimeException('Finish-owned validation task lineage does not match the governed Run.');
        }
        if ($contract->revision !== $run->contractRevision) {
            throw new RuntimeException('Finish-owned validation Contract revision does not match the governed Run.');
        }
        if ($session->id !== $run->sessionId || $session->status->isClosed()) {
            throw new RuntimeException('Finish-owned validation requires the active Session bound to the governed Run.');
        }
    }
}
