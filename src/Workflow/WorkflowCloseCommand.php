<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use Throwable;
use voku\AgentLoop\Cli\OptionTokens;
use voku\AgentLoop\PathResolver;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\ClosedRunRecord;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\PipelineNextStep;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunManifestTransitionWriter;
use voku\AgentLoop\Run\RunPolicyEvaluator;
use voku\AgentLoop\Run\RunRetirementStore;
use voku\AgentLoop\Run\RunVerificationReceipt;
use voku\AgentLoop\Run\RunVerificationReceiptStore;
use voku\AgentSession\Session;
use voku\AgentSession\SessionStatus;
use voku\AgentSession\SessionStore;

/**
 * @phpstan-type CloseFailures list<array{gate: string, detail: string}>
 * @phpstan-type CloseOutcome array{outcome: 'already_closed', receipt: RunVerificationReceipt, manifest_path: string, frozen: bool, board: KanbanLaneSyncResult|null}
 *     |array{outcome: 'non_waivable', gate: string, route: string, message: string, failures: CloseFailures, next_action: string, next_action_kind: string}
 *     |array{outcome: 'lifecycle_blocked', state: string, gate_failures: CloseFailures, next_action: string, next_action_kind: string}
 *     |array{outcome: 'implementation_changed'}
 *     |array{outcome: 'accept_risk_by_missing'}
 *     |array{outcome: 'closed', accepted_risk: bool, receipt: RunVerificationReceipt, manifest_path: string, board: KanbanLaneSyncResult|null}
 */
final readonly class WorkflowCloseCommand
{
    public function __construct(private string $rootPath)
    {
    }

    /** @param list<string> $args */
    public function run(array $args): int
    {
        try {
            $taskId = new WorkflowTaskId($args[0] ?? '');
            $options = $this->parse(array_slice($args, 1));
            if ($options['status'] !== 'done') {
                if ($options['format'] === 'json') {
                    echo json_encode([
                        'schema_version' => '1.0',
                        'command' => 'workflow close',
                        'task_id' => $taskId->value,
                        'status' => 'error',
                        'error' => 'workflow close currently gates only --status done. Use agent-loop session close directly for other statuses.',
                        'next_action_kind' => 'host_work',
                    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";

                    return 1;
                }

                echo "[FAIL] workflow close currently gates only --status done. Use agent-loop session close directly for other statuses.\n";

                return 1;
            }

            $report = $options['format'] === 'json' ? null : static function (string $line): void {
                echo $line . "\n";
            };
            $result = $this->close($taskId->value, $options['acceptRisk'], $options['acceptRiskBy'], $report);

            return $options['format'] === 'json' ? $this->renderJson($taskId->value, $result) : $this->renderText($taskId->value, $result);
        } catch (Throwable $exception) {
            if (OptionTokens::wantsJson($args)) {
                $candidate = $args[0] ?? null;
                $taskIdVal = is_string($candidate) && !str_starts_with($candidate, '-') ? $candidate : null;
                echo json_encode([
                    'schema_version' => '1.0',
                    'command' => 'workflow close',
                    'task_id' => $taskIdVal,
                    'status' => 'error',
                    'error' => $exception->getMessage(),
                    'next_action_kind' => 'host_work',
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";

                return 1;
            }

            fwrite(STDERR, '[FAIL] workflow close: ' . $exception->getMessage() . "\n");

            return 1;
        }
    }

    /**
     * Close the governed Run of a task, printing nothing.
     *
     * This is everything `workflow close --status done` decides after parsing its arguments, shared
     * with {@see WorkflowHumanDecisionService::acceptRiskAndCloseWithBoard()}. A refusal the CLI reports as an
     * outcome is returned; any other failure is thrown. `$report` receives the progress lines the
     * text CLI prints, in order and when they happen, so a later failure still follows them.
     * A reporter must not change the workspace.
     *
     * @param (Closure(string): void)|null $report
     * @return CloseOutcome
     */
    public function close(string $taskId, ?string $acceptRisk, ?string $acceptRiskBy, ?Closure $report = null): array
    {
        if ($acceptRisk !== null && trim($acceptRisk) === '') {
            throw new RuntimeException('Risk acceptance requires a non-empty reason.');
        }
        $report ??= static function (string $line): void {
        };
        $contract = (new TaskContractStore($this->rootPath))->load($taskId);
        if ($contract->status !== TaskContract::APPROVED) {
            throw new RuntimeException('Successful close requires the current durable Task Contract to be approved.');
        }
        $run = (new GovernedRunStore($this->rootPath))->find($taskId)
            ?? throw new RuntimeException('Successful close requires a governed Run.');
        if ((new RunRetirementStore($this->rootPath))->findForRun($run) !== null) {
            throw new RuntimeException('Successful close refused: governed Run is retired.');
        }
        $session = $this->sessionForRun($run);
        // A closed Run is frozen (#1237): closing it again re-inspects nothing.
        $closedReceipt = ClosedRunRecord::forRun($this->rootPath, $run, $contract, $session)?->receipt;
        if ($session === null || $closedReceipt !== null) {
            $receipt = $closedReceipt ?? (new RunVerificationReceiptStore($this->rootPath))->find($taskId);
            if ($receipt !== null) {
                // A crash between the receipt and the card (#1406): closing again reconciles it.
                $board = $this->reconcileBoard($run, $contract);

                return [
                    'outcome' => 'already_closed',
                    'receipt' => $receipt,
                    'manifest_path' => $this->refreshCompleteManifest($taskId),
                    'frozen' => $closedReceipt !== null,
                    'board' => $board,
                ];
            }
            throw new RuntimeException('Governed Run Session is missing before final verification evidence was persisted.');
        }

        $readiness = (new WorkflowCloseReadinessInspector($this->rootPath))->inspect($contract, $run, $session);
        foreach ($readiness->passedMessages as $message) {
            $report($message);
        }
        foreach ($readiness->nonWaivableFailures as $failure) {
            $report("[FAIL] {$failure['gate']}: {$failure['detail']}");
        }
        if ($readiness->nonWaivableFailures !== []) {
            $gate = $readiness->nonWaivableFailures[0]['gate'];
            // The stale Learning binding is reported as an integrity entry
            // but, unlike other stale evidence, a named actor clears it by
            // recording the Learning decision again (#1340).
            $route = $readiness->firstFailureIsStaleLearningBinding() ? 'stale_learning_binding' : $gate;

            return [
                'outcome' => 'non_waivable',
                'gate' => $gate,
                'route' => $route,
                'message' => match ($route) {
                    'contract_binding' => 'accepted risk cannot waive Contract binding; session was not closed.',
                    'approval_authority' => $readiness->nonWaivableFailures[0]['detail'] . ' Accepted risk does not replace that decision; session was not closed.',
                    'execution_contract' => "Run agent-loop workflow status {$taskId} --format=json and satisfy or revise the execution contract. Accepted risk does not bypass this contract gate.",
                    'execution_plan' => "the execution plan is missing; restore it with agent-loop enter {$taskId}. Accepted risk does not replace it; session was not closed.",
                    'execution_review' => 'independent review must complete before successful close; session was not closed.',
                    'learning_authority' => "a Learning decision signed by the reserved standing: actor carries no authority and cannot be accepted as risk; a named actor must record the Learning decision again (agent-loop workflow status {$taskId} --format=json names the next step); session was not closed.",
                    'stale_learning_binding' => "the Learning decision was recorded on an older evidence boundary (stale Learning decision) and cannot be accepted as risk; a named actor must record the Learning decision again (agent-loop workflow status {$taskId} --format=json names the next step); session was not closed.",
                    default => 'stale post-execution evidence cannot be accepted as risk; session was not closed.',
                },
                'failures' => $readiness->nonWaivableFailures,
                'next_action' => match ($route) {
                    'execution_contract' => "agent-loop workflow status {$taskId} --format=json",
                    'execution_plan' => "agent-loop enter {$taskId}",
                    'execution_review' => PipelineNextStep::action($taskId, $readiness->nonWaivableFailures[0]['detail']),
                    // The Learning template needs an acknowledged review first;
                    // workflow status names whichever step comes next.
                    'approval_authority', 'learning_authority', 'stale_learning_binding' => "agent-loop workflow status {$taskId} --format=json",
                    default => 'none',
                },
                'next_action_kind' => in_array($route, ['execution_plan', 'execution_review', 'approval_authority', 'learning_authority', 'stale_learning_binding'], true) ? 'command' : 'host_work',
            ];
        }

        foreach ($readiness->gateFailures as $failure) {
            $report("[FAIL] {$failure['gate']}: {$failure['detail']}");
        }

        $acceptedRisk = $acceptRisk !== null;
        if (!$acceptedRisk) {
            $policy = (new RunPolicyEvaluator())->evaluateManifest((new RunManifestProjector($this->rootPath))->project($taskId));
            if (!$policy->ordinaryCloseAllowed) {
                return [
                    'outcome' => 'lifecycle_blocked',
                    'state' => $policy->state,
                    'gate_failures' => $readiness->gateFailures,
                    'next_action' => $policy->nextAction,
                    'next_action_kind' => $policy->nextActionKind,
                ];
            }
            if ($readiness->gateFailures !== []) {
                throw new RuntimeException(
                    'Canonical lifecycle policy authorized ordinary close while close readiness still reported gate failures.',
                );
            }
        }

        $boundary = $readiness->boundary
            ?? throw new RuntimeException('Close readiness did not preserve the post-execution evidence boundary.');
        $currentSnapshot = ImplementationSnapshot::capture($this->rootPath, $contract);
        if (!hash_equals($boundary->implementation->digest, $currentSnapshot->digest)) {
            return ['outcome' => 'implementation_changed'];
        }

        if ($acceptedRisk) {
            if ($acceptRiskBy === null) {
                return ['outcome' => 'accept_risk_by_missing'];
            }
            // Accepted risk waives gate failures, never task validity (#1483): refused before the risk record.
            TaskValidity::assertStillWanted($this->rootPath, $contract, 'Accepted-risk close');
            $path = (new AcceptedRiskWriter($this->rootPath))->write($taskId, $acceptRisk, $acceptRiskBy, $readiness->gateFailures);
            $report("[WARN] workflow close: accepted risk recorded at {$path}");
        } else {
            $report('[OK] workflow close: gates passed');
        }

        $receipt = (new RunVerificationReceiptStore($this->rootPath))->record(
            $run,
            $contract,
            $session,
            $boundary->implementation->digest,
            $readiness->gateFailures === [] ? 'satisfied' : 'accepted_risk',
            $readiness->validationObligations,
        );

        if (!$session->status->isClosed()) {
            (new SessionStore())->setStatus($session, SessionStatus::DONE);
        }
        $board = $this->reconcileBoard($run, $contract);

        return [
            'outcome' => 'closed',
            'accepted_risk' => $acceptedRisk,
            'receipt' => $receipt,
            'manifest_path' => $this->refreshCompleteManifest($taskId),
            'board' => $board,
        ];
    }

    /**
     * The linked card follows a provably completed Run (#1406): only when the close receipt of this
     * Run is persisted and binds it ({@see ClosedRunRecord}), never on the close call alone. The
     * closed Run is never changed here: a board that cannot be read or refuses is reported with the
     * command that repeats the reconciliation.
     */
    private function reconcileBoard(GovernedRun $run, TaskContract $contract): ?KanbanLaneSyncResult
    {
        $closed = ClosedRunRecord::forRun($this->rootPath, $run, $contract, $this->sessionForRun($run));
        if ($closed === null) {
            return null;
        }
        try {
            return (new KanbanLaneSynchronizer($this->rootPath))->synchronizeCompletion($contract, closedAt: $closed->receipt->verifiedAt);
        } catch (Throwable $exception) {
            return new KanbanLaneSyncResult(
                taskId: $contract->taskId,
                previousLane: 'unknown',
                currentLane: 'unknown',
                mutated: false,
                warning: sprintf('Kanban completion synchronization for %s could not read the board: %s', $contract->taskId, $exception->getMessage()),
                repairAction: sprintf('agent-loop workflow close %s --status done', $contract->taskId),
            );
        }
    }

    /**
     * The board result of a close as `workflow close` and `finish` report it in JSON.
     *
     * @return array{previous_lane: string, current_lane: string, mutated: bool, archived: bool, warning: string|null, repair_action: string|null}|null
     */
    public static function boardPayload(?KanbanLaneSyncResult $board): ?array
    {
        return $board === null ? null : [
            'previous_lane' => $board->previousLane,
            'current_lane' => $board->currentLane,
            'mutated' => $board->mutated,
            'archived' => $board->archived,
            'warning' => $board->warning,
            'repair_action' => $board->repairAction,
        ];
    }

    /**
     * The lines `workflow close` and `finish` print for the board result of a close.
     *
     * @return list<string>
     */
    public static function boardLines(string $taskId, ?KanbanLaneSyncResult $board): array
    {
        if ($board === null) {
            return [];
        }
        if ($board->warning === null) {
            if ($board->archived) {
                return ["[OK] workflow close: Kanban card {$taskId} archived as completed"];
            }

            return $board->mutated ? ["[OK] workflow close: Kanban card {$taskId} moved to {$board->currentLane}"] : [];
        }
        $lines = ["[WARN] workflow close: {$board->warning}"];
        if ($board->repairAction !== null) {
            $lines[] = "[ACTION REQUIRED] {$board->repairAction}";
        }

        return $lines;
    }

    private function renderBoard(string $taskId, ?KanbanLaneSyncResult $board): void
    {
        foreach (self::boardLines($taskId, $board) as $line) {
            echo $line . "\n";
        }
    }

    /** @param CloseOutcome $result */
    private function renderJson(string $taskId, array $result): int
    {
        $payload = ['schema_version' => '1.0', 'command' => 'workflow close', 'task_id' => $taskId];
        $payload += match ($result['outcome']) {
            'already_closed' => [
                'status' => 'already_closed',
                'receipt_path' => PathResolver::relativeTo($this->rootPath, $result['receipt']->path),
                'manifest_path' => PathResolver::relativeTo($this->rootPath, $result['manifest_path']),
                'board' => self::boardPayload($result['board']),
                'next_action' => $result['board']->repairAction ?? 'none',
                'next_action_kind' => $result['board']?->repairAction === null ? 'none' : 'command',
            ],
            'non_waivable' => [
                'status' => 'error',
                'error' => $result['message'],
                'non_waivable_failures' => $result['failures'],
                'next_action' => $result['next_action'],
                'next_action_kind' => $result['next_action_kind'],
            ],
            'lifecycle_blocked' => [
                'status' => 'error',
                'error' => "lifecycle state is {$result['state']}; session was not closed.",
                'gate_failures' => $result['gate_failures'],
                'next_action' => $result['next_action'],
                'next_action_kind' => $result['next_action_kind'],
            ],
            'implementation_changed' => [
                'status' => 'error',
                'error' => 'implementation changed after post-execution evidence was evaluated; session was not closed.',
                'next_action_kind' => 'host_work',
            ],
            'accept_risk_by_missing' => [
                'status' => 'error',
                'error' => '--accept-risk also requires --accept-risk-by <name>.',
                'next_action_kind' => 'host_work',
            ],
            'closed' => [
                'status' => 'closed',
                'accepted_risk' => $result['accepted_risk'],
                'receipt_path' => PathResolver::relativeTo($this->rootPath, $result['receipt']->path),
                'manifest_path' => PathResolver::relativeTo($this->rootPath, $result['manifest_path']),
                'board' => self::boardPayload($result['board']),
                'next_action' => $result['board']->repairAction ?? 'none',
                'next_action_kind' => $result['board']?->repairAction === null ? 'none' : 'command',
            ],
        };
        echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";

        return in_array($result['outcome'], ['already_closed', 'closed'], true) ? 0 : 1;
    }

    /** @param CloseOutcome $result */
    private function renderText(string $taskId, array $result): int
    {
        switch ($result['outcome']) {
            case 'already_closed':
                echo $result['frozen']
                    ? "[OK] workflow close: governed Run is already closed; durable close evidence remains at {$result['manifest_path']}\n"
                    : "[OK] workflow close: Session already pruned; durable close evidence remains at {$result['manifest_path']}\n";
                $this->renderBoard($taskId, $result['board']);

                return 0;
            case 'non_waivable':
                if ($result['gate'] === 'contract_binding') {
                    echo "[FAIL] workflow close: accepted risk cannot waive Contract binding; session was not closed.\n";
                } elseif ($result['gate'] === 'execution_contract') {
                    echo "[ACTION REQUIRED] Run agent-loop workflow status {$taskId} --format=json and satisfy or revise the execution contract. Accepted risk does not bypass this contract gate.\n";
                } elseif ($result['gate'] === 'execution_plan') {
                    echo "[ACTION REQUIRED] The execution plan is missing. Run agent-loop enter {$taskId} to restore it, then complete its stages. Accepted risk does not replace it.\n";
                } elseif ($result['gate'] === 'execution_review') {
                    echo "[ACTION REQUIRED] Run {$result['next_action']}, complete the independent review stages, then close again.\n";
                } elseif (in_array($result['route'], ['approval_authority', 'learning_authority', 'stale_learning_binding'], true)) {
                    echo "[FAIL] workflow close: {$result['message']}\n";
                } else {
                    echo "[FAIL] workflow close: stale post-execution evidence cannot be accepted as risk; session was not closed.\n";
                }

                return 1;
            case 'lifecycle_blocked':
                echo "[FAIL] workflow close: lifecycle state is {$result['state']}; session was not closed.\n";
                if ($result['next_action'] !== 'none') {
                    echo "[ACTION REQUIRED] {$result['next_action']}\n";
                }

                return 1;
            case 'implementation_changed':
                echo "[FAIL] integrity: implementation changed after post-execution evidence was evaluated.\n";
                echo "[FAIL] workflow close: session was not closed.\n";

                return 1;
            case 'accept_risk_by_missing':
                echo "[FAIL] workflow close: --accept-risk also requires --accept-risk-by <name>.\n";

                return 1;
            default:
                echo "[OK] workflow close: durable verification receipt persisted at {$result['receipt']->path}\n";
                echo "[OK] workflow close: disposable Session marked done\n";
                echo "[OK] workflow close: final Run projection is complete at {$result['manifest_path']}\n";
                $this->renderBoard($taskId, $result['board']);

                return 0;
        }
    }

    private function refreshCompleteManifest(string $taskId): string
    {
        $path = (new RunManifestTransitionWriter($this->rootPath))->writeRecoveryProjection($taskId);
        $manifest = (new RunManifestProjector($this->rootPath))->project($taskId);
        if ($manifest->state !== 'complete') {
            // The projection names why and what to repair, for example an unreadable board (#1406): the refusal
            // carries it, and the receipt this close (or an earlier one) persisted stays as it is.
            throw new RuntimeException(
                'Final Run projection is not complete after close: ' . $manifest->state
                . ($manifest->nextAction === 'none' ? '' : '; next: ' . rtrim($manifest->nextAction, '.'))
                . '. The durable close evidence already recorded is unchanged. Refusing successful close.',
            );
        }

        return $path;
    }

    private function sessionForRun(GovernedRun $run): ?Session
    {
        $root = (new ProjectLayout($this->rootPath))->sessionsRoot();
        if (!is_dir($root)) {
            return null;
        }
        $store = new SessionStore();
        if (!$store->exists($root, $run->sessionId)) {
            return null;
        }
        $session = $store->load($root, $run->sessionId);
        if ($session->taskId !== $run->taskId) {
            throw new RuntimeException('Governed Run Session belongs to another task.');
        }

        return $session;
    }

    /**
     * @param list<string> $tokens
     * @return array{status: string, acceptRisk: string|null, acceptRiskBy: string|null, format: string}
     */
    private function parse(array $tokens): array
    {
        $status = null;
        $risk = null;
        $riskBy = null;
        $format = 'text';
        for ($i = 0, $count = count($tokens); $i < $count; ++$i) {
            $token = $tokens[$i];
            if ($token === '--json') {
                $format = 'json';
                continue;
            }
            if ($token === '--format=json' || $token === '--format=text') {
                $format = substr($token, 9);
                continue;
            }
            if ($token === '--format') {
                if (!isset($tokens[$i + 1]) || str_starts_with($tokens[$i + 1], '--')) {
                    throw new InvalidArgumentException('--format requires a value.');
                }
                $formatVal = trim($tokens[++$i]);
                if (!in_array($formatVal, ['text', 'json'], true)) {
                    throw new InvalidArgumentException('--format must be "text" or "json".');
                }
                $format = $formatVal;
                continue;
            }
            if (!in_array($token, ['--status', '--accept-risk', '--accept-risk-by'], true)) {
                throw new InvalidArgumentException('Unknown option: ' . $token);
            }
            if (!isset($tokens[$i + 1]) || str_starts_with($tokens[$i + 1], '--')) {
                throw new InvalidArgumentException($token . ' requires a value.');
            }
            $value = trim($tokens[++$i]);
            if ($value === '') {
                throw new InvalidArgumentException($token . ' requires a non-empty value.');
            }
            match ($token) {
                '--status' => $status = $value,
                '--accept-risk' => $risk = $value,
                '--accept-risk-by' => $riskBy = $value,
            };
        }
        if ($status === null) {
            throw new InvalidArgumentException('--status done is required.');
        }

        return [
            'status' => $status,
            'acceptRisk' => $risk,
            'acceptRiskBy' => $riskBy,
            'format' => $format,
        ];
    }
}
