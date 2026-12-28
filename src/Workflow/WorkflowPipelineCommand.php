<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;
use voku\AgentLoop\Cli\OptionTokens;
use voku\AgentLoop\Execution\CandidateWorkspaceIdentity;
use voku\AgentLoop\Execution\CommitAuthority;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionPlan;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionProfileSelectionStore;
use voku\AgentLoop\Execution\ExecutionProjection;
use voku\AgentLoop\Execution\ExecutionStageKind;
use voku\AgentLoop\Execution\ExecutionState;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\GitHubActionsRunSource;
use voku\AgentLoop\Execution\RemoteValidationRunSource;
use voku\AgentLoop\Execution\StageExecutionBundle;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Execution\StageResult;
use voku\AgentLoop\Execution\ValidationRepairFeedback;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\ClosedRunRecord;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunPolicyEvaluation;
use voku\AgentLoop\Run\RunPolicyEvaluator;
use voku\AgentRecallCompiler\Review\BlindSpotFinding;
use voku\AgentRecallCompiler\Review\ReviewSeverity;

/**
 * Turnkey multi-stage pipeline runner for governed execution profiles.
 *
 * Automates progression through multi-stage profiles (surgical, standard, hardened)
 * with role-based briefings, review feedback loops, and deterministic verification.
 */
final readonly class WorkflowPipelineCommand
{
    /**
     * @param WorkflowDecisionTerminalRenderer|false|null $terminal the terminal a pending decision is laid out for,
     *        false for the plain rows, null to find out where this process writes
     */
    public function __construct(
        private string $rootPath,
        private ?RemoteValidationRunSource $remoteRuns = null,
        private WorkflowDecisionTerminalRenderer|false|null $terminal = null,
    ) {
    }

    /**
     * @param list<string> $args
     */
    public function run(array $args): int
    {
        $format = "text";
        try {
            if ($args === [] || in_array($args[0], ["help", "--help", "-h"], true)) {
                $this->printHelp();

                return 0;
            }

            $subcommand = $args[0];
            $rest = array_slice($args, 1);

            $knownSubcommands = ["status", "stage", "bundle", "run", "submit", "recover", "remote-validation"];
            if (!in_array($subcommand, $knownSubcommands, true)) {
                // If first arg looks like a task-id, default to "run"
                $taskId = $subcommand;
                $tokens = $rest;
                $format = OptionTokens::value($tokens, "format") ?? "text";
                $this->settleBoardArchive($taskId);

                return $this->taskValidityRefusal($taskId, "run", $format) ?? $this->pipelineRun($taskId, $this->withBoundWorkspace($taskId, $tokens), $format);
            }

            if ($rest === [] || in_array($rest[0], ["help", "--help", "-h"], true)) {
                $this->printHelp();

                return 0;
            }

            if ($subcommand === "status" && $rest[0] === "--all") {
                $format = OptionTokens::value($rest, "format") ?? "text";
                foreach (array_slice($rest, 1) as $token) {
                    if (!in_array($token, ["--format=text", "--format=json", "--format", "text", "json"], true)) {
                        throw new InvalidArgumentException("pipeline status --all accepts only --format text|json; it is not scoped to a workspace or task.");
                    }
                }
                if (!in_array($format, ["text", "json"], true)) {
                    throw new InvalidArgumentException("--format must be text or json.");
                }

                return $this->statusAll($format);
            }

            $taskId = $rest[0];
            $tokens = array_slice($rest, 1);
            $format = OptionTokens::value($tokens, "format") ?? "text";
            if (!in_array($format, ["text", "json"], true)) {
                throw new InvalidArgumentException("--format must be text or json.");
            }
            if ($subcommand !== "status") {
                $this->settleBoardArchive($taskId);
            }

            if ($subcommand !== "status" && $subcommand !== "recover") {
                $refusal = $this->taskValidityRefusal($taskId, $subcommand, $format);
                if ($refusal !== null) {
                    return $refusal;
                }
            }

            $tokens = $this->withBoundWorkspace($taskId, $tokens);

            return match ($subcommand) {
                "status" => $this->status($taskId, $tokens, $format),
                "stage", "bundle" => $this->stage($taskId, $tokens, $format),
                "run" => $this->pipelineRun($taskId, $tokens, $format),
                "recover" => $this->recover($taskId, $tokens, $format),
                "remote-validation" => $this->remoteValidation($taskId, $tokens, $format),
                default => $this->submit($taskId, $tokens, $format),
            };
        } catch (InvalidArgumentException $exception) {
            if ($format === "json") {
                echo json_encode([
                    "schema_version" => "1.0",
                    "command" => "pipeline",
                    "status" => "error",
                    "message" => $exception->getMessage(),
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            } else {
                fwrite(STDERR, "[FAIL] pipeline: " . $exception->getMessage() . "\n");
            }

            return 1;
        } catch (Throwable $exception) {
            if ($format === "json") {
                echo json_encode([
                    "schema_version" => "1.0",
                    "command" => "pipeline",
                    "status" => "error",
                    "message" => $exception->getMessage(),
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            } else {
                fwrite(STDERR, "[FAIL] pipeline: " . $exception->getMessage() . "\n");
            }

            return 1;
        }
    }

    /**
     * The board wins (#1406): a named human's archive ends the open Run before a pipeline writer reads it.
     * `pipeline status` is read-only and only projects the pending settlement.
     */
    private function settleBoardArchive(string $taskIdString): void
    {
        // An invalid task id is refused by the subcommand itself, with its own message.
        if (WorkflowTaskId::isValid($taskIdString)) {
            (new BoardArchiveSettlement($this->rootPath))->settle($taskIdString);
        }
    }

    /**
     * #1478: while the task's card is dropped or missing, no stage is handed out, accepted or run; the pending
     * human task-validity decision comes first. Only the local board facts count here: an injected issue provider
     * belongs to the embedding host's enter and finish.
     */
    private function taskValidityRefusal(string $taskIdString, string $subcommand, string $format): ?int
    {
        $taskId = (new WorkflowTaskId($taskIdString))->value;
        $manifest = (new RunManifestProjector($this->rootPath))->project($taskId);
        if (!TaskValidity::blocks($manifest->disagreements)) {
            return null;
        }
        $policy = (new RunPolicyEvaluator())->evaluateManifest($manifest);
        $message = 'the task waits for a human task-validity decision; no stage advances until it is resolved.';
        if ($format === "json") {
            $payload = [
                "schema_version" => "1.0",
                "command" => "pipeline " . $subcommand,
                "task_id" => $taskId,
                "status" => "decision_required",
                "message" => $message,
                "blockers" => $policy->blockers,
                "next_action" => $policy->nextAction,
                "next_action_kind" => $policy->nextActionKind,
            ];
            try {
                $decision = (new WorkflowHumanDecisionProjector($this->rootPath))->project($taskId, $policy->nextAction, $policy->nextActionKind, $policy->blockers);
                if ($decision !== null) {
                    $payload["human_decision"] = $decision;
                }
            } catch (Throwable) {
                // The card is presentation; failing to build it must not hide the gate in next_action.
            }
            echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        } else {
            fwrite(STDERR, "[FAIL] pipeline " . $subcommand . ": " . $message . "\n");
            fwrite(STDERR, "Decision required: " . $policy->nextAction . "\n");
        }

        return 2;
    }

    /**
     * #1481: every task's pipeline state and commit authority without a task id, for hosts and hooks. Read-only:
     * it reads through RunManifestProjector and never prepares a plan. Which checkout each pipeline uses is not
     * recorded, so it is reported as unknown, and the per-task facts are never combined into one verdict.
     */
    private function statusAll(string $format): int
    {
        $pipelines = [];
        foreach ($this->contractTaskIds() as $taskId) {
            [$runId, $pipelineState, $runEnded, $publication, $notAdopted] = $this->observedPipeline($taskId);
            $pipelines[] = [
                "task_id" => $taskId,
                "run_id" => $runId,
                "pipeline_state" => $pipelineState,
                "commit_authority" => CommitAuthority::forPipelineState($pipelineState, $runEnded, $publication, $notAdopted)->toArray($taskId, $runId),
            ];
        }
        $note = "agent-loop records no checkout for a pipeline, except the own worktree of an isolated Run; each entry applies to its task and Run, not to a checkout. unknown is never permission.";

        if ($format === "json") {
            echo json_encode([
                "schema_version" => "1.0",
                "command" => "pipeline status",
                "scope" => "project",
                "workspace_attribution" => "unknown",
                "workspace_note" => $note,
                "pipelines" => $pipelines,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

            return 0;
        }
        echo "agent-loop pipeline status --all\n";
        echo "Checkout: unknown (" . $note . ")\n";
        foreach ($pipelines as $pipeline) {
            echo $pipeline["task_id"] . ": " . $pipeline["pipeline_state"] . ", commits " . $pipeline["commit_authority"]["status"]
                . " (" . $pipeline["commit_authority"]["reason_code"] . ")\n";
        }

        return 0;
    }

    /** @return list<string> task ids with a Contract directory, sorted */
    private function contractTaskIds(): array
    {
        $root = (new ProjectLayout($this->rootPath))->contractsRoot();
        // An unreadable task list must fail, not read as "no pipelines".
        $entries = (new ContractDirectoryScan())->directoryNames($root, "pipeline status --all cannot read the Contract directory " . $root . "; no task list is reported.");
        $taskIds = [];
        foreach ($entries as $entry) {
            try {
                $taskIds[] = (new WorkflowTaskId($entry))->value;
            } catch (Throwable) {
                // Not a task directory agent-loop wrote.
            }
        }
        sort($taskIds, SORT_STRING);

        return $taskIds;
    }

    /**
     * Read-only host view of the same publication that pipeline status offers in the owner checkout.
     * An absent view never implies permission to publish.
     *
     * @return array{candidate_tree: string, base_commit: string, workflow: string, instruction: string, restriction: string}|null
     */
    public function pendingPublication(string $taskId, string $expectedRunId): ?array
    {
        [$runId, $state, $ended, $publication] = $this->observedPipeline($taskId);
        if ($runId !== $expectedRunId || $publication === null) {
            return null;
        }
        $authority = CommitAuthority::forPipelineState($state, $ended, $publication)->toArray($taskId, $runId);
        if ($authority['status'] !== CommitAuthority::PUBLISH_CANDIDATE_ONLY) {
            return null;
        }

        return [
            'candidate_tree' => $publication['candidate_tree'],
            'base_commit' => $publication['base_commit'],
            'workflow' => $publication['workflow'],
            'instruction' => $this->publicationHostWork($taskId, $publication, null),
            'restriction' => $authority['reason'],
        ];
    }

    /**
     * The task's current Run (the one RunManifestProjector selects), its pipeline state, and the remote acceptance
     * publication an in-progress Run waits for in the owner checkout (#1724). A failure to read it is "unreadable",
     * never absence.
     *
     * The fifth element says that a completed pipeline's owner checkout still holds the base (#1615).
     *
     * @return array{string|null, string, bool, array{base_commit: string, candidate_revision: string, candidate_tree: string, workflow: string, events: non-empty-list<string>}|null, bool}
     */
    private function observedPipeline(string $taskId): array
    {
        $runId = null;
        try {
            // Read the Run first, so an unreadable pipeline still names the Run it belongs to.
            $run = (new GovernedRunStore($this->rootPath))->find($taskId);
            $runId = $run?->runId;
            $manifest = (new RunManifestProjector($this->rootPath))->project($taskId);
            $runEnded = $run !== null && TaskValidity::runEnded($this->rootPath, $run);
            $plan = $manifest->references["execution_plan"] ?? null;
            $plan = is_array($plan) ? $plan : [];
            $pipeline = is_array($plan["pipeline"] ?? null) ? $plan["pipeline"] : [];
            $progress = is_string($pipeline["state"] ?? null) ? $pipeline["state"] : null;
            $pipelineState = match ($plan["state"] ?? null) {
                "prepared" => $progress === null ? "unreadable" : ($progress === "stale" ? "stale_state" : $progress),
                "stale" => "stale_plan",
                "none" => "none",
                "selected" => "selected",
                RunManifestProjector::PLAN_MISSING => RunManifestProjector::PLAN_MISSING,
                default => "unreadable",
            };

            $notAdopted = false;
            if ($pipelineState === "complete" && !$runEnded) {
                $drift = $this->completedCandidateDrift($taskId);
                if ($drift !== null) {
                    // The task view reports candidate_changed ahead of complete; so does this listing.
                    $pipelineState = "candidate_changed";
                    $notAdopted = $drift === 'awaiting_adoption';
                }
            }
            $publication = null;
            if ($pipelineState === "in_progress" && !$runEnded) {
                // The same owner-checkout observation `pipeline status <task-id>` makes without --workspace.
                $gateway = new ExecutionGateway($this->rootPath);
                $observed = $gateway->observeStatusProjection($taskId);
                if ($observed !== null && $observed[0]->runId !== $runId) {
                    return [$runId, "unreadable", false, null, false];
                }
                $publication = $observed === null ? null : $gateway->remoteAcceptancePublication($observed[0], $observed[1]);
            }

            return [$runId, $pipelineState, $runEnded, $publication, $notAdopted];
        } catch (Throwable) {
            return [$runId, "unreadable", false, null, false];
        }
    }

    /**
     * The same owner-checkout comparison `pipeline status <task-id>` makes for a completed pipeline without
     * --workspace (driftRoute()): the drift kind when it changed, else null. A failed comparison throws, so the
     * entry becomes unreadable, not complete.
     */
    private function completedCandidateDrift(string $taskId): ?string
    {
        $gateway = new ExecutionGateway($this->rootPath);
        [$recoveryCandidate, $driftHostWork, $kind] = $this->driftRoute($gateway, $taskId, $gateway->projection($taskId), null);

        return $recoveryCandidate !== null || $driftHostWork !== null ? $kind : null;
    }

    /**
     * The Run's execution plan or state is missing (a Run that predates plans, or a crash after run.json). Status reports that
     * with the commit authority `pipeline status --all` gives for the task, and routes to `pipeline stage`, which
     * prepares them, instead of preparing them itself (#1481).
     */
    private function notPreparedStatus(string $taskId, string $format): int
    {
        [$runId, $pipelineState, $runEnded, $publication, $notAdopted] = $this->observedPipeline($taskId);
        $commitAuthority = CommitAuthority::forPipelineState($pipelineState, $runEnded, $publication, $notAdopted)->toArray($taskId, $runId);
        $nextAction = "agent-loop pipeline stage " . $taskId;
        if ($format === "json") {
            echo json_encode([
                "schema_version" => "1.0",
                "command" => "pipeline status",
                "task_id" => $taskId,
                "status" => "not_prepared",
                "pipeline_state" => $pipelineState,
                "complete" => false,
                "commit_authority" => $commitAuthority,
                "next_action" => $nextAction,
                "next_action_kind" => RunPolicyEvaluation::KIND_HOST_WORK,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

            return 0;
        }
        echo "agent-loop pipeline status " . $taskId . "\n";
        echo "Status: not_prepared (the Run has no execution plan or state yet; status does not prepare them)\n";
        echo "Commits: " . $commitAuthority["status"] . " (" . $commitAuthority["reason_code"] . ")\n";
        echo "Next action: " . $nextAction . "\n";

        return 0;
    }

    /**
     * @param list<string> $tokens
     */
    private function status(string $taskIdString, array $tokens, string $format): int
    {
        $taskId = (new WorkflowTaskId($taskIdString))->value;
        $gateway = new ExecutionGateway($this->rootPath);
        // Read-only (#1481): status never prepares a missing plan or state.
        $observed = $gateway->observeStatusProjection($taskId);
        if ($observed === null) {
            return $this->notPreparedStatus($taskId, $format);
        }
        [$plan, $projection] = $observed;

        $isComplete = $projection->complete();
        $currentStage = null;
        $currentStageKind = null;
        $currentRole = null;
        $mayMutate = false;
        $contextPolicy = null;
        $contextIdRequired = false;

        if ($projection->currentStageId !== null) {
            $stage = $plan->stage($projection->currentStageId);
            $currentStage = $stage->id;
            $currentStageKind = $stage->kind->value;
            $currentRole = $stage->roleId;
            $mayMutate = $stage->mayMutate;
            $contextPolicy = $stage->contextPolicy->value;
            $contextIdRequired = $plan->requiresContextId($stage->id);
        }

        $handoffs = array_map(
            static fn ($h) => $h->toArray(),
            $projection->handoffs,
        );
        // Same binding as the Learning gate: only the current Run's observations count there.
        $state = (new ExecutionStateStore($this->rootPath))->find($taskId);
        $run = (new GovernedRunStore($this->rootPath))->find($taskId);
        $observations = $state !== null && ($run === null || $run->runId === $state->runId) ? $state->reviewObservations() : [];
        $repairFeedback = ValidationRepairFeedback::forRepairStage($plan, $state, $currentStage);

        $statusStr = "in_progress";
        $nextActionKind = RunPolicyEvaluation::KIND_HOST_WORK;
        $nextAction = "agent-loop pipeline stage " . $taskId;

        [$recoveryCandidate, $driftHostWork, $driftKind] = $this->driftRoute($gateway, $taskId, $projection, OptionTokens::value($tokens, 'workspace'));
        $workspaceHint = $this->workspaceHint($gateway, $taskId, $projection, OptionTokens::value($tokens, 'workspace'));
        $publication = $recoveryCandidate === null && $driftHostWork === null
            ? $gateway->remoteAcceptancePublication($plan, $projection, OptionTokens::value($tokens, 'workspace'))
            : null;
        if ($recoveryCandidate !== null) {
            $statusStr = "candidate_changed";
            $nextActionKind = RunPolicyEvaluation::KIND_COMMAND;
            $nextAction = $this->recoverCommand($taskId, $recoveryCandidate, OptionTokens::value($tokens, 'workspace'));
        } elseif ($driftHostWork !== null) {
            $statusStr = "candidate_changed";
            $nextActionKind = RunPolicyEvaluation::KIND_HOST_WORK;
            $nextAction = $driftHostWork;
        } elseif ($isComplete) {
            $statusStr = "complete";
            [$nextAction, $nextActionKind] = $this->completeStep($taskId);
        } elseif ($projection->attention !== null) {
            $statusStr = "waiting_for_attention";
            $nextActionKind = RunPolicyEvaluation::KIND_DECISION_REQUIRED;
            $nextAction = sprintf(
                "agent-loop workflow attention %s --resolve %s --by <actor>",
                $taskId,
                $projection->attention->id,
            );
        } elseif ($publication !== null) {
            $nextAction = $this->publicationHostWork($taskId, $publication, OptionTokens::value($tokens, 'workspace'));
        } elseif ($currentStageKind === ExecutionStageKind::DETERMINISTIC->value) {
            // An isolated Run's deterministic stage runs in its bound worktree (#1724): nothing is left to fill in.
            $bound = (new ExecutionPlanStore($this->rootPath))->boundWorkspace($taskId);
            // A workspace the caller named is the one to run in: the command is complete, as for an agent stage.
            $named = $bound === null ? OptionTokens::value($tokens, 'workspace') : null;
            $nextActionKind = $bound === null && $named === null ? RunPolicyEvaluation::KIND_COMMAND_TEMPLATE : RunPolicyEvaluation::KIND_COMMAND;
            $nextAction = "agent-loop pipeline run " . $taskId . match (true) {
                $bound !== null => '',
                $named !== null => ' --workspace ' . escapeshellarg($named),
                default => ' --workspace "<workspace-with-candidate>"',
            };
        } else {
            $nextAction = $this->stageCommand($gateway, $taskId, OptionTokens::value($tokens, 'workspace'));
        }

        $contextGuidance = $contextPolicy === "fresh_required" && $projection->attention === null
            ? "Run this stage in a separate host context from its predecessor; submit its distinct context ID. Use host-native delegation or an available execution consumer; agent-loop does not start one."
            : self::investigationGuidance($taskId, $plan, $state, $projection);

        // #1481: only a completed pipeline lifts its own commit restriction, and even then agent-loop does not
        // grant permission; candidate_changed is reported before complete, so a drifted candidate stays denied.
        // A retired Run never reaches here (ExecutionGateway::observeStatusProjection() refuses it); the policy checks complete
        // before an ended Run, so a closed Run reads no_pipeline_restriction as before.
        $commitAuthority = CommitAuthority::forPipelineState($statusStr, false, $publication, $isComplete && $driftKind === 'awaiting_adoption');

        $payload = [
            "schema_version" => "1.0",
            "command" => "pipeline status",
            "task_id" => $taskId,
            "profile" => $projection->profile->value,
            "status" => $statusStr,
            "complete" => $isComplete,
            "current_stage" => $currentStage,
            "stage_kind" => $currentStageKind,
            "role" => $currentRole,
            "may_mutate" => $mayMutate,
            "context_policy" => $contextPolicy,
            "context_id_required" => $contextIdRequired,
            "context_guidance" => $contextGuidance,
            "attempt" => $projection->currentAttempt,
            "candidate_revision" => $projection->candidateRevision,
            "workspace_candidate" => $recoveryCandidate,
            "workspace_hint" => $workspaceHint,
            "validation_failure" => $repairFeedback,
            "attention" => $projection->attention?->toArray(),
            "handoffs_count" => count($projection->handoffs),
            "handoffs" => $handoffs,
            "review_observations" => $observations,
            "commit_authority" => $commitAuthority->toArray($taskId, $plan->runId),
        ] + self::openReviewStages($taskId, $projection) + [
            "next_action" => $nextAction,
            "next_action_kind" => $nextActionKind,
        ];

        if ($format === "json") {
            $payload = $this->withHumanDecision($payload, $taskId, $nextAction, $nextActionKind);
            echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        } else {
            // #1185: the decision first; the status lines and the stage's own message follow as details. On a
            // terminal the decision is the last thing printed instead, so that those lines do not scroll it away.
            $decision = $projection->attention !== null ? $this->decisionText($taskId, $nextAction, $nextActionKind) : null;
            echo $decision !== null && !$decision[1] ? $decision[0] . "\n" : '';
            echo "agent-loop pipeline status " . $taskId . "\n";
            echo "Profile: " . $projection->profile->value . "\n";
            echo "Status: " . $statusStr . "\n";
            echo "Complete: " . ($isComplete ? "yes" : "no") . "\n";
            echo "Commits: " . $commitAuthority->status . " (" . $commitAuthority->reasonCode . ")\n";
            if ($currentStage !== null) {
                echo "Current stage: " . $currentStage . " (attempt " . $projection->currentAttempt . ")\n";
                echo "Stage role: " . ($currentRole ?? "none") . " (mutation: " . ($mayMutate ? "allowed" : "read-only") . ")\n";
                echo "Context policy: " . $contextPolicy . "\n";
                echo "Context identity required: " . ($contextIdRequired ? "yes" : "no") . "\n";
            }
            if ($contextGuidance !== null) {
                echo "Context guidance: " . $contextGuidance . "\n";
            }
            if ($repairFeedback !== null) {
                echo "Validation failure (JSON-escaped untrusted data):\n" . $this->jsonEncodedValidationFeedback($repairFeedback) . "\n";
            }
            if ($projection->attention !== null) {
                echo "[ATTENTION] " . $projection->attention->message . " (ID: " . $projection->attention->id . ")\n";
            }
            foreach ($observations as $observation) {
                echo "Review observation: " . $observation . "\n";
            }
            echo self::openReviewStagesText($taskId, $projection);
            if ($workspaceHint !== null) {
                echo "Hint: " . $workspaceHint . "\n";
            }
            echo "Next: " . $nextAction . "\n";
            echo $decision !== null && $decision[1] ? "\n" . $decision[0] : '';
        }

        return 0;
    }

    /**
     * @param list<string> $tokens
     */
    private function stage(string $taskIdString, array $tokens, string $format): int
    {
        $taskId = (new WorkflowTaskId($taskIdString))->value;
        $gateway = new ExecutionGateway($this->rootPath);
        $projection = $gateway->projection($taskId);

        if ($projection->complete()) {
            if ($format === "json") {
                echo json_encode([
                    "schema_version" => "1.0",
                    "command" => "pipeline stage",
                    "task_id" => $taskId,
                    "status" => "complete",
                    "message" => "Execution pipeline is already complete.",
                    "next_action" => "agent-loop finish " . $taskId,
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            } else {
                echo "[OK] Pipeline is complete for " . $taskId . ". Next: agent-loop finish " . $taskId . "\n";
            }

            return 0;
        }

        if ($projection->attention !== null) {
            throw new RuntimeException(sprintf(
                "Pipeline is waiting for attention %s: %s",
                $projection->attention->id,
                $projection->attention->message,
            ));
        }

        // --stage names another stage of the open review round (#1868); the gateway refuses any other stage.
        $currentStageId = OptionTokens::value($tokens, 'stage') ?? $projection->currentStageId;
        if ($currentStageId === null) {
            throw new RuntimeException("No current execution stage available.");
        }

        $candidateWorkspace = OptionTokens::value($tokens, 'workspace');
        $namedReviewWorkspace = $candidateWorkspace !== null && $gateway->waitsAtReviewStage($taskId) ? $candidateWorkspace : null;
        if ($namedReviewWorkspace !== null) {
            // A named workspace that no longer holds the governed candidate would
            // spend the review on content no stage accepted (#1407).
            [$recoveryCandidate, $driftHostWork] = $this->driftRoute($gateway, $taskId, $projection, $candidateWorkspace);
            if ($recoveryCandidate !== null || $driftHostWork !== null) {
                return $this->refuseDriftedStage($taskId, $currentStageId, $projection, $candidateWorkspace, $recoveryCandidate, $driftHostWork, $format);
            }
        }
        $workspaceHint = $this->workspaceHint($gateway, $taskId, $projection, $candidateWorkspace);

        $bundle = $gateway->prepareStage($taskId, $currentStageId, $candidateWorkspace, OptionTokens::value($tokens, 'context-id'));
        $acceptedOutcomes = array_map(static fn (StageOutcome $o): string => $o->value, $bundle->acceptedOutcomes);

        $outcomeArgument = $acceptedOutcomes[0] ?? "completed";
        $artifactArguments = '';
        if ($this->isReviewStage($taskId, $bundle)) {
            // The evidence owner refuses a review PASS that does not cite every changed candidate file and a
            // CHANGES_REQUIRED that cites no current candidate file, so the template carries both up front.
            $outcomeArgument = '"<' . implode('|', array_intersect(
                [StageOutcome::PASS->value, StageOutcome::CHANGES_REQUIRED->value],
                $acceptedOutcomes,
            )) . '>"';
            $citations = $gateway->expectedArtifactCitations($bundle);
            if (array_filter($citations, static fn (string $citation): bool => !str_starts_with($citation, 'deleted-file:')) === []) {
                // CHANGES_REQUIRED needs one file that exists in the candidate; a deletion-only diff names none.
                $citations[] = '<candidate-file>';
            }
            foreach ($citations as $citation) {
                $artifactArguments .= ' --artifact ' . escapeshellarg($citation);
            }
        }

        $plans = new ExecutionPlanStore($this->rootPath);
        $publication = $bundle->kind === ExecutionStageKind::DETERMINISTIC
            ? $gateway->remoteAcceptancePublication($plans->load($taskId), $projection, $candidateWorkspace)
            : null;
        // An isolated Run's commands take its bound worktree when --workspace is omitted (#1724).
        $boundWorkspace = $plans->boundWorkspace($taskId);
        // A workspace the caller named is the one to run in: the command is complete, as pipeline status prints it.
        $namedRunWorkspace = $boundWorkspace === null ? $candidateWorkspace : null;
        $submitCommand = static fn (string $outcome, string $artifacts): string => sprintf(
            "agent-loop pipeline submit %s%s --outcome %s --summary \"<summary>\"%s%s%s",
            $taskId,
            // Named whenever more than one review of the round is open, so each reviewer submits its own stage.
            count($projection->openReviewStages) > 1 ? ' --stage ' . $bundle->stageId : '',
            $outcome,
            $bundle->contextIdRequired || self::investigatesForABuild($plans->load($taskId), $bundle->stageId) ? ' --context-id "<host-context-id>"' : '',
            $bundle->mayMutate && $boundWorkspace === null ? ' --workspace "<workspace-with-edits>"' : '',
            // A review submit ignores the workspace for the candidate; it carries it so the
            // next review stage it names compares the same workspace again (#1407).
            $artifacts . ($namedReviewWorkspace === null || $boundWorkspace !== null ? '' : ' --workspace ' . escapeshellarg($namedReviewWorkspace)),
        );
        $nextAction = $bundle->kind === ExecutionStageKind::DETERMINISTIC
            ? ($publication !== null ? $this->publicationHostWork($taskId, $publication, $candidateWorkspace) : 'agent-loop pipeline run ' . $taskId . match (true) {
                $boundWorkspace !== null => '',
                $namedRunWorkspace !== null => ' --workspace ' . escapeshellarg($namedRunWorkspace),
                default => ' --workspace "<workspace-with-candidate>"',
            })
            : $submitCommand($outcomeArgument, $artifactArguments);

        // A review's Next command records a verdict; a review may also end with an outcome that is no verdict (#1958).
        // The evidence owner asks such a result for no artifact citation and refuses findings and observations on it.
        $nonVerdictOutcomes = $this->isReviewStage($taskId, $bundle) ? array_values(array_intersect(
            $acceptedOutcomes,
            [StageOutcome::NEEDS_CLARIFICATION->value, StageOutcome::BLOCKED->value, StageOutcome::FAILED->value],
        )) : [];
        $nonVerdictSubmission = $nonVerdictOutcomes === [] ? null : [
            'outcomes' => $nonVerdictOutcomes,
            'next_action' => $submitCommand(count($nonVerdictOutcomes) === 1 ? $nonVerdictOutcomes[0] : '"<' . implode('|', $nonVerdictOutcomes) . '>"', ''),
            'guidance' => 'A review that ends with ' . (count($nonVerdictOutcomes) === 1 ? $nonVerdictOutcomes[0] : implode(', ', array_slice($nonVerdictOutcomes, 0, -1)) . ' or ' . $nonVerdictOutcomes[count($nonVerdictOutcomes) - 1]) . ' records that outcome with this command instead of the Next command: the summary states the question or what stopped the review; no --artifact is needed, and --finding and --observation are not taken.',
        ];

        // The prompt's completion marker and the Next command name the same result (#1868): whoever works an agent
        // stage reports with the marker line, and the host records exactly that with Next.
        $resultRecording = $bundle->kind === ExecutionStageKind::DETERMINISTIC ? null : sprintf(
            'the stage\'s agent ends with the completion marker line of the prompt; record that result with the Next command (outcome as --outcome, summary as --summary, each artifact_references entry as one --artifact%s; validation_references is not passed).',
            $this->isReviewStage($taskId, $bundle) ? ', each observations entry as one --observation, each findings entry as one --finding' : '',
        );

        $payload = [
            "schema_version" => "1.0",
            "command" => "pipeline stage",
            "task_id" => $taskId,
            "stage_id" => $bundle->stageId,
            "attempt" => $bundle->attempt,
            "kind" => $bundle->kind->value,
            "role" => $bundle->roleId,
            "may_mutate" => $bundle->mayMutate,
            "context_policy" => $bundle->contextPolicy->value,
            "context_id_required" => $bundle->contextIdRequired,
            "allowed_scope" => $bundle->allowedScope,
            "required_validation" => $bundle->requiredValidation,
            "expected_artifacts" => $bundle->expectedArtifacts,
            "accepted_outcomes" => $acceptedOutcomes,
            "prior_handoff" => $bundle->priorHandoff?->toArray(),
            "completion_marker" => $bundle->completionMarker,
            "prompt" => $bundle->prompt,
            "workspace_hint" => $workspaceHint,
        ] + self::openReviewStages($taskId, $projection) + ($boundWorkspace === null ? [] : ["workspace" => $boundWorkspace]) + ($resultRecording === null ? [] : ["result_recording" => $resultRecording]) + ($nonVerdictSubmission === null ? [] : ["non_verdict_submission" => $nonVerdictSubmission]) + [
            "next_action" => $nextAction,
            "next_action_kind" => $bundle->kind === ExecutionStageKind::DETERMINISTIC && $publication === null
                ? ($boundWorkspace === null && $namedRunWorkspace === null ? RunPolicyEvaluation::KIND_COMMAND_TEMPLATE : RunPolicyEvaluation::KIND_COMMAND)
                : RunPolicyEvaluation::KIND_HOST_WORK,
        ];

        if ($format === "json") {
            echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        } else {
            echo "=== Pipeline Stage: " . $bundle->stageId . " (Attempt " . $bundle->attempt . ") ===\n";
            echo "Role: " . ($bundle->roleId ?? "deterministic") . "\n";
            echo "Mutation: " . ($bundle->mayMutate ? "allowed" : "read-only") . "\n";
            echo "Context policy: " . $bundle->contextPolicy->value . "\n";
            echo "Context identity required: " . ($bundle->contextIdRequired ? "yes" : "no") . "\n";
            echo "Allowed scope: " . implode(", ", $bundle->allowedScope) . "\n";
            echo "Accepted outcomes: " . implode(", ", $acceptedOutcomes) . "\n";
            if ($boundWorkspace !== null) {
                echo "Workspace: " . $boundWorkspace . " (this Run's own worktree: make every edit and run the project's commands there; run agent-loop itself from this checkout)\n";
            }
            if ($bundle->priorHandoff !== null) {
                echo "\n--- Prior Handoff from " . $bundle->priorHandoff->fromStage . " ---\n";
                echo "Candidate: " . $bundle->priorHandoff->candidateRevision . "\n";
            }
            echo "\n--- Stage Prompt ---\n";
            echo $bundle->prompt . "\n";
            if ($workspaceHint !== null) {
                echo "\nHint: " . $workspaceHint . "\n";
            }
            if ($nonVerdictSubmission !== null) {
                echo "\nOther outcomes: " . $nonVerdictSubmission['guidance'] . "\n" . 'Other outcomes command: ' . $nonVerdictSubmission['next_action'] . "\n";
            }
            $round = self::openReviewStagesText($taskId, $projection);
            echo $round === '' ? '' : "\n" . $round;
            echo $resultRecording === null ? "\n" : "\nResult: " . $resultRecording . "\n";
            echo "Next: " . $nextAction . "\n";
        }

        return 0;
    }

    /**
     * An isolated Run works in its bound worktree throughout (#1724): an omitted `--workspace` means that worktree, and
     * a different one is refused, so no stage, repair, verify or publication of the Run observes another checkout.
     *
     * @param list<string> $tokens
     *
     * @return list<string>
     */
    private function withBoundWorkspace(string $taskId, array $tokens): array
    {
        $bound = (new ExecutionPlanStore($this->rootPath))->boundWorkspace($taskId);
        if ($bound === null) {
            return $tokens;
        }
        $named = OptionTokens::value($tokens, 'workspace');
        if ($named === null) {
            // A missing or foreign worktree fails closed before any stage of the Run reads another checkout.
            (new CandidateWorkspaceIdentity())->assertSameRepository($this->rootPath, is_dir($bound) ? $bound : throw new RuntimeException(sprintf(
                'STALE_CANDIDATE: the isolated Run worktree %s of %s is missing; run agent-loop enter %s to create it again at the Contract base, or restore it.',
                $bound,
                $taskId,
                $taskId,
            )));

            return [...$tokens, '--workspace=' . $bound];
        }
        if (realpath($named) === false || realpath($named) !== realpath($bound)) {
            throw new InvalidArgumentException(sprintf(
                'WORKSPACE_BOUND: the isolated Run of %s works in %s; omit --workspace or name that worktree.',
                $taskId,
                $bound,
            ));
        }

        return $tokens;
    }

    /**
     * `finish` cannot record an implementation whose Contract names a path that does not exist and was not
     * deleted. Refusing the completing submission of a mutating stage reports that before review and validation
     * are spent on the candidate.
     */
    private function assertScopePathsExist(string $taskId, ?string $candidateWorkspace): void
    {
        $contract = (new TaskContractStore($this->rootPath))->load($taskId);
        $missing = ImplementationSnapshot::missingScopePaths($candidateWorkspace ?? $this->rootPath, $contract);
        if ($missing === []) {
            return;
        }

        throw new RuntimeException(sprintf(
            'SCOPE_PATH_MISSING: the Contract scope names %s, which %s not exist in the workspace and %s not a deletion of a tracked path, so `finish` could not record the implementation. Create %s, or replace the scope with `agent-loop workflow plan %s --supersede --file <path> ...` before completing this stage.',
            implode(', ', $missing),
            count($missing) === 1 ? 'does' : 'do',
            count($missing) === 1 ? 'is' : 'are',
            count($missing) === 1 ? 'it' : 'them',
            $taskId,
        ));
    }

    /**
     * @param list<string> $tokens
     *
     * @SuppressWarnings("PHPMD.StaticAccess")
     */
    private function submit(string $taskIdString, array $tokens, string $format): int
    {
        // Malformed observations and findings first: their message names the actual mistake.
        $observations = $this->observations($tokens);
        $findings = $this->findings($tokens);
        $this->assertKnownSubmitOptions($tokens);
        $taskId = (new WorkflowTaskId($taskIdString))->value;
        $outcomeRaw = OptionTokens::value($tokens, "outcome");
        if ($outcomeRaw === null) {
            throw new InvalidArgumentException("pipeline submit requires --outcome <name>.");
        }

        $outcome = StageOutcome::tryFrom($outcomeRaw);
        if ($outcome === null) {
            $allowed = implode(", ", array_map(static fn (StageOutcome $o): string => $o->value, StageOutcome::cases()));
            throw new InvalidArgumentException("Invalid outcome: {$outcomeRaw}. Allowed: {$allowed}");
        }

        $summary = OptionTokens::value($tokens, "summary") ?? ("Stage result: " . $outcome->value);
        $candidate = OptionTokens::value($tokens, "candidate");
        $contextId = OptionTokens::value($tokens, "context-id");
        $artifactPaths = OptionTokens::values($tokens, "artifact");
        $artifactsFile = OptionTokens::value($tokens, "artifacts-file");
        if ($artifactsFile !== null && trim($artifactsFile) !== '') {
            $realArtifactsFile = realpath($artifactsFile) ?: realpath($this->rootPath . '/' . ltrim($artifactsFile, '/'));
            if ($realArtifactsFile === false || !is_file($realArtifactsFile)) {
                throw new RuntimeException("Artifacts file not found: " . $artifactsFile);
            }
            $fileContent = file_get_contents($realArtifactsFile);
            if (!is_string($fileContent)) {
                throw new RuntimeException("Unable to read artifacts file: " . $artifactsFile);
            }
            $decoded = json_decode($fileContent, true);
            if (is_array($decoded) && array_is_list($decoded)) {
                foreach ($decoded as $item) {
                    if (is_string($item) && trim($item) !== '') {
                        $artifactPaths[] = trim($item);
                    }
                }
            } else {
                foreach (explode("\n", $fileContent) as $line) {
                    $line = trim($line);
                    if ($line !== '' && !str_starts_with($line, '#')) {
                        $artifactPaths[] = $line;
                    }
                }
            }
        }
        $excludedArtifacts = OptionTokens::values($tokens, "exclude-artifact");
        $autoVerify = OptionTokens::hasFlag($tokens, "auto-verify") || OptionTokens::value($tokens, "auto-verify") === "true";
        $candidateWorkspace = OptionTokens::value($tokens, "workspace");

        $gateway = new ExecutionGateway($this->rootPath);
        $projection = $gateway->projection($taskId);
        if ($projection->complete()) {
            throw new RuntimeException("Pipeline is already complete.");
        }
        if ($projection->attention !== null) {
            throw new RuntimeException("Pipeline is waiting for attention: " . $projection->attention->message);
        }

        $currentStageId = OptionTokens::value($tokens, 'stage') ?? $projection->currentStageId;
        if ($currentStageId === null) {
            throw new RuntimeException("No current stage to submit.");
        }

        $bundle = $gateway->prepareStageForSubmission($taskId, $currentStageId);
        if ($observations !== []) {
            $this->assertObservationsAllowed($taskId, $bundle, $outcome);
        }
        if ($findings !== []) {
            $this->assertFindingsAllowed($taskId, $bundle, $outcome, $findings);
        }
        // Only a completing submission claims the workspace; blocked/failed/clarification must stay reportable from any workspace.
        $completing = $outcome === StageOutcome::COMPLETED;
        if ($completing && $bundle->mayMutate) {
            $this->assertScopePathsExist($taskId, $candidateWorkspace);
        }
        $observedCandidate = $completing ? $gateway->observeStageCandidate($bundle, $candidate, $candidateWorkspace) : null;
        $effectiveCandidate = $observedCandidate === null ? ($candidate ?? $bundle->candidateRevision) : $observedCandidate->candidateRevision;
        if ($observedCandidate !== null && $observedCandidate->changesOutsideScope) {
            fwrite(STDERR, "NOTE: the workspace holds changes outside the approved scope. They are not part of the candidate and are neither validated nor reviewed.\n");
        }
        if ($completing) {
            // Artifact claims for a changed candidate are only accepted once its candidate evidence exists. The
            // record is idempotent, so retrying after a later refusal is safe.
            $gateway->recordObservedCandidate($bundle, $effectiveCandidate);
        }
        /** @var list<non-empty-string> $artifactReferences */
        $artifactReferences = [];
        // A value may list several paths separated by commas, unless it is exactly the citation of one changed
        // candidate file: a file name may contain a comma, and the stage template cites such a file as one value.
        $literalCitations = $gateway->expectedArtifactCitations($bundle);
        foreach ($artifactPaths as $artifactPath) {
            $listed = in_array(trim($artifactPath), $literalCitations, true) ? [$artifactPath] : explode(',', $artifactPath);
            foreach ($listed as $path) {
                $path = trim($path);
                if ($path !== '') {
                    $artifactReferences[] = $gateway->recordStageArtifactPath($bundle, $path, $effectiveCandidate);
                }
            }
        }
        foreach ($excludedArtifacts as $pair) {
            $pair = trim($pair);
            if ($pair === '') {
                continue;
            }
            $parts = explode('=', $pair, 2);
            $path = trim($parts[0]);
            $reason = trim($parts[1] ?? '');
            if ($path === '' || $reason === '') {
                throw new RuntimeException("Option --exclude-artifact expects <path>=<justification reason>, got: " . $pair);
            }
            $artifactReferences[] = $gateway->recordStageArtifactExclusion($bundle, $path, $reason, $effectiveCandidate);
        }

        $submissionId = sprintf(
            "submission:%s:%d:%s",
            $bundle->stageId,
            $bundle->attempt,
            bin2hex(random_bytes(4)),
        );

        $stageResult = new StageResult(
            $submissionId,
            $bundle->taskId,
            $bundle->runId,
            $bundle->contractRevision,
            $bundle->executionPlanDigest,
            $bundle->stageId,
            $bundle->attempt,
            $outcome,
            $effectiveCandidate,
            $artifactReferences,
            [],
            $summary,
            $contextId,
            observations: $observations,
            findings: $findings,
        );

        $newProjection = $gateway->submitStageResult($stageResult);

        // Auto-advance through deterministic stage if enabled and next stage is deterministic
        if ($autoVerify && $newProjection->currentStageId !== null) {
            $plan = (new ExecutionPlanStore($this->rootPath))->load($taskId);
            $nextStage = $plan->stage($newProjection->currentStageId);
            // Under remote acceptance (#1724) verify waits for trusted CI evidence instead of running the acceptance list here.
            if ($nextStage->kind === ExecutionStageKind::DETERMINISTIC && !$this->awaitsRemoteAcceptance($plan, $nextStage->id)) {
                $newProjection = $this->runDeterministicStage($gateway, $taskId, $nextStage->id, $candidateWorkspace);
            }
        }

        $candidateFiles = null;
        if ($completing && $bundle->mayMutate && $newProjection->currentStageId !== null && $newProjection->attention === null) {
            try {
                $candidateFiles = $gateway->changedCandidateFilesOrThrow($bundle->baseCommit, $effectiveCandidate);
            } catch (RuntimeException $exception) {
                fwrite(STDERR, "NOTE: stage submission succeeded, but candidate file listing is unavailable: " . $exception->getMessage() . "\nInspect the next stage before review.\n");
            }
        }

        return $this->renderTransition($taskId, $newProjection, $format, $candidateFiles, $candidateWorkspace);
    }

    /**
     * The first build may run in the context that investigated, which has read the files already. Without this a host
     * learns only which stages need a fresh context. The reviews are not concerned.
     */
    private static function investigationGuidance(string $taskId, ExecutionPlan $plan, ?ExecutionState $state, ExecutionProjection $projection): ?string
    {
        if ($projection->currentStageId === null || $projection->attention !== null) {
            return null;
        }
        $context = ExecutionGateway::investigationContext($plan, $state, $plan->stage($projection->currentStageId));

        return $context === null ? null : sprintf(
            'Host context %1$s investigated and may build too: it has read the files already. If it is still available, let it go on with agent-loop pipeline stage %2$s --context-id %1$s, which leaves out Recall content that this context already has. In any other context leave the option out. The reviews still need their own fresh contexts.',
            $context,
            $taskId,
        );
    }

    /** Its context id is not needed for a proof, but names the context that may go on with the build. */
    private static function investigatesForABuild(ExecutionPlan $plan, string $stageId): bool
    {
        $stage = $plan->stage($stageId);
        $next = $stage->transitions[StageOutcome::COMPLETED->value] ?? null;

        return $stage->kind === ExecutionStageKind::AGENT && !$stage->mayMutate && $next !== null && $plan->stage($next)->mayMutate;
    }

    private const array SUBMIT_OPTIONS = [
        'outcome', 'summary', 'candidate', 'context-id', 'artifact', 'artifacts-file',
        'exclude-artifact', 'observation', 'finding', 'auto-verify', 'workspace', 'format', 'stage',
    ];

    /**
     * The review-round stages that still take a result, for `pipeline status` and `pipeline stage` (#1868). Absent
     * when no round is open; the guidance is given only when a host can start more than one review.
     *
     * @return array{}|array{open_review_stages: list<string>, review_round_guidance?: string}
     */
    private static function openReviewStages(string $taskId, ExecutionProjection $projection): array
    {
        $open = array_keys($projection->openReviewStages);
        if ($open === []) {
            return [];
        }

        return ['open_review_stages' => $open] + (count($open) < 2 ? [] : [
            'review_round_guidance' => sprintf(
                'These review stages form one review round and may be reviewed at the same time, each in its own fresh context: prepare each with agent-loop pipeline stage %s --stage <id> and submit it with --stage <id>. Rework starts only after every stage has a result.',
                $taskId,
            ),
        ]);
    }

    /** The same facts for the text format, so a host that reads text also learns that the reviews may run side by side. */
    private static function openReviewStagesText(string $taskId, ExecutionProjection $projection): string
    {
        $round = self::openReviewStages($taskId, $projection);
        if ($round === []) {
            return '';
        }

        return 'Open reviews: ' . implode(', ', $round['open_review_stages']) . "\n"
            . (isset($round['review_round_guidance']) ? 'Review round: ' . $round['review_round_guidance'] . "\n" : '');
    }

    /**
     * A misspelled option (`--observations`) would otherwise be ignored and the
     * finding it carried lost without notice.
     *
     * @param list<string> $tokens
     */
    private function assertKnownSubmitOptions(array $tokens): void
    {
        $count = count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            if (!str_starts_with($token, '--')) {
                continue;
            }
            $name = explode('=', substr($token, 2), 2)[0];
            if (!in_array($name, self::SUBMIT_OPTIONS, true)) {
                throw new InvalidArgumentException('Unknown option for pipeline submit: --' . $name);
            }
            // The token after a space-form value option is its value, unless it is
            // itself an option, which is then checked like any other.
            $next = $tokens[$i + 1] ?? null;
            if (!str_contains($token, '=') && $name !== 'auto-verify' && is_string($next) && !str_starts_with($next, '--')) {
                ++$i;
            }
        }
    }

    /**
     * Every --observation must carry its text. The shared option reader drops an
     * empty value and a value that starts with `--`; for an observation either
     * would silently lose a finding, so both are refused instead.
     *
     * @param list<string> $tokens
     *
     * @return list<string>
     */
    private function observations(array $tokens): array
    {
        $observations = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            if (str_starts_with($token, '--observation=')) {
                $value = substr($token, strlen('--observation='));
            } elseif ($token === '--observation') {
                $value = $tokens[$i + 1] ?? '';
                if (str_starts_with($value, '--')) {
                    throw new InvalidArgumentException('--observation requires a value; use --observation="<text>" when the text starts with --.');
                }
                ++$i;
            } else {
                continue;
            }
            if (trim($value) === '') {
                throw new InvalidArgumentException('--observation requires a non-empty value.');
            }
            $observations[] = $value;
        }

        return $observations;
    }

    /**
     * Every --finding carries one typed review finding as a JSON object in
     * Recall's BlindSpotFinding shape (StageResult::FINDING_FORMAT). A malformed
     * one is refused here with the format, never dropped or stored half-read.
     *
     * @param list<string> $tokens
     *
     * @return list<BlindSpotFinding>
     */
    private function findings(array $tokens): array
    {
        $findings = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            if (str_starts_with($token, '--finding=')) {
                $value = substr($token, strlen('--finding='));
            } elseif ($token === '--finding') {
                $value = $tokens[$i + 1] ?? '';
                ++$i;
            } else {
                continue;
            }
            try {
                $decoded = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new InvalidArgumentException('--finding expects one JSON object: ' . StageResult::FINDING_FORMAT, 0, $exception);
            }
            $findings[] = StageResult::findingFromArray($decoded);
        }

        return $findings;
    }

    /**
     * Typed findings belong to a review stage's pass or changes_required result;
     * a FAIL finding is blocking and so never part of a pass.
     *
     * @param list<BlindSpotFinding> $findings
     */
    private function assertFindingsAllowed(string $taskId, StageExecutionBundle $bundle, StageOutcome $outcome, array $findings): void
    {
        if (!$this->isReviewStage($taskId, $bundle)) {
            throw new InvalidArgumentException('--finding is only accepted on review stages; stage ' . $bundle->stageId . ' is not one.');
        }
        if ($outcome !== StageOutcome::PASS && $outcome !== StageOutcome::CHANGES_REQUIRED) {
            throw new InvalidArgumentException('--finding is accepted with --outcome pass or changes_required.');
        }
        if ($outcome === StageOutcome::PASS) {
            foreach ($findings as $finding) {
                if ($finding->severity === ReviewSeverity::FAIL) {
                    throw new InvalidArgumentException('--finding ' . $finding->id . ' is FAIL, a blocking finding: use --outcome changes_required, or INFO or WARN for a non-blocking one.');
                }
            }
        }
    }

    /**
     * Observations are a passing reviewer's non-blocking findings. A blocking
     * finding is CHANGES_REQUIRED, and non-review stages have nothing to observe,
     * so both are refused rather than silently stored.
     */
    private function assertObservationsAllowed(string $taskId, StageExecutionBundle $bundle, StageOutcome $outcome): void
    {
        if (!$this->isReviewStage($taskId, $bundle)) {
            throw new InvalidArgumentException('--observation is only accepted on review stages; stage ' . $bundle->stageId . ' is not one.');
        }
        if ($outcome !== StageOutcome::PASS) {
            throw new InvalidArgumentException('--observation records non-blocking findings of a passing review; with --outcome changes_required, record a non-blocking finding as --finding with severity INFO or WARN.');
        }
    }

    private function isReviewStage(string $taskId, StageExecutionBundle $bundle): bool
    {
        $capabilities = $bundle->roleId === null
            ? []
            : (new ExecutionPlanStore($this->rootPath))->load($taskId)->role($bundle->roleId)->requiredCapabilities;

        return in_array('review', $capabilities, true) || in_array('architecture-review', $capabilities, true);
    }

    /**
     * A completed execution, or one waiting at verify (with an explicit workspace),
     * whose workspace now holds a different candidate is routed to the explicit
     * recovery command instead of reporting completion or dead-ending at verify.
     * Observation only.
     *
     * @param array{0: string, 1: non-empty-string|null, 2?: non-empty-list<string>} $observation
     * @return non-empty-string|null
     */
    private function recoveryCandidate(array $observation): ?string
    {
        [$kind, $observed] = $observation;

        return $kind === 'changed' ? $observed : null;
    }

    /**
     * For an execution at verify or completed whose drift cannot be recovered (awaiting adoption,
     * foreign owner-checkout files, worktree paths outside the scope, after the Learning
     * decision, reverted reviewed paths), the same host work
     * the close gate names, so pipeline status and finish do not point at each other.
     *
     * @param array{0: string, 1: non-empty-string|null, 2?: non-empty-list<string>} $observation
     */
    private function driftHostWork(array $observation, string $taskId, ExecutionProjection $projection, ?string $candidateWorkspace): ?string
    {
        [$kind, $observed] = $observation;
        if (!$projection->complete() && $projection->currentStageId !== 'verify') {
            return $this->reviewDriftHostWork($kind, $observed, $taskId, $projection, (string) $candidateWorkspace);
        }
        if (!$projection->complete() && $kind === 'awaiting_adoption') {
            // At verify, a workspace that still holds the base is not where the
            // reviewed candidate lives; name the worktree, never a recovery.
            return 'the workspace ' . escapeshellarg((string) $candidateWorkspace) . ' still holds the base on the approved scope, not the reviewed candidate ' . $projection->candidateRevision
                . '; run agent-loop pipeline run ' . $taskId . ' --workspace <the worktree that holds the reviewed candidate>';
        }
        if (!in_array($kind, ['awaiting_adoption', 'changed_with_foreign_files', 'changed_outside_scope', 'changed_after_learning', 'reverts_reviewed_paths', 'merged_with_other_work'], true)) {
            return null;
        }

        return WorkflowCloseReadinessInspector::driftGuidance($kind, $observed, $taskId, $projection->candidateRevision, $candidateWorkspace, $observation[2] ?? []);
    }

    /**
     * Drift found before a review stage starts that recovery cannot take (#1407): name
     * the candidate to restore or the workspace to name instead, never a new recovery
     * route for foreign files, reverts or out-of-scope paths.
     */
    private function reviewDriftHostWork(string $kind, ?string $observed, string $taskId, ExecutionProjection $projection, string $candidateWorkspace): ?string
    {
        if (in_array($kind, ['none', 'unchanged', 'changed'], true)) {
            return null;
        }
        $difference = match ($kind) {
            'awaiting_adoption' => 'still holds the base on the compared paths',
            'changed_outside_scope' => 'changed paths outside the approved scope (' . $observed . ')',
            'reverts_reviewed_paths' => 'holds base content again on a path the candidate changed',
            'changed_with_foreign_files' => 'changed the approved scope and also holds changes outside it',
            default => 'holds other content',
        };

        return sprintf(
            'the workspace %s %s, not the governed candidate %s, so stage %s does not start; restore that candidate there, or name the workspace that holds it: agent-loop pipeline stage %s --workspace <that workspace>',
            escapeshellarg($candidateWorkspace),
            $difference,
            $projection->candidateRevision,
            (string) $projection->currentStageId,
            $taskId,
        );
    }

    /**
     * Without a named workspace the owner checkout proves nothing about the Run's own
     * worktree (#1407), so a difference there is only a hint asking for that workspace:
     * no status change, no recovery and no blocked review. An owner checkout that still
     * holds the governed base only awaits adoption of the Run's worktree candidate, the
     * normal worktree setup, so it gets no hint either.
     */
    private function workspaceHint(ExecutionGateway $gateway, string $taskId, ExecutionProjection $projection, ?string $candidateWorkspace): ?string
    {
        if ($candidateWorkspace !== null || $projection->complete() || $projection->attention !== null
            || $projection->currentStageId === 'verify' || !$gateway->waitsAtReviewStage($taskId)) {
            return null;
        }
        $check = 'Name it to check it: agent-loop pipeline status ' . $taskId . ' --workspace <run-workspace>';
        try {
            [$kind] = $gateway->observeCandidateDrift($taskId);
        } catch (RuntimeException $exception) {
            // Advisory only: an owner checkout that cannot be compared (for example a
            // missing base) must not stop a review that this check never governed,
            // but the failed comparison is shown, not hidden.
            return 'the owner checkout could not be compared with the governed candidate ' . $projection->candidateRevision
                . ' (' . $exception->getMessage() . '); the workspace the Run uses was not compared either. ' . $check;
        }
        if (in_array($kind, ['none', 'unchanged', 'awaiting_adoption'], true)) {
            return null;
        }

        return 'the owner checkout does not hold the governed candidate ' . $projection->candidateRevision
            . '. This does not show whether the workspace the Run uses changed: that workspace was not compared. ' . $check;
    }

    /**
     * The next `pipeline stage` command. At a review stage it keeps a workspace the host
     * already named, so following next_action compares that workspace again instead of
     * falling back to the owner-checkout hint (#1407).
     */
    private function stageCommand(ExecutionGateway $gateway, string $taskId, ?string $candidateWorkspace): string
    {
        $command = 'agent-loop pipeline stage ' . $taskId;

        return $candidateWorkspace !== null && $gateway->waitsAtReviewStage($taskId)
            ? $command . ' --workspace ' . escapeshellarg($candidateWorkspace)
            : $command;
    }

    private function refuseDriftedStage(string $taskId, string $stageId, ExecutionProjection $projection, string $candidateWorkspace, ?string $recoveryCandidate, ?string $driftHostWork, string $format): int
    {
        $nextAction = $recoveryCandidate !== null ? $this->recoverCommand($taskId, $recoveryCandidate, $candidateWorkspace) : (string) $driftHostWork;
        $nextActionKind = $recoveryCandidate !== null ? RunPolicyEvaluation::KIND_COMMAND : RunPolicyEvaluation::KIND_HOST_WORK;
        $message = sprintf(
            'the workspace %s no longer holds the governed candidate %s; stage %s is not handed out.',
            escapeshellarg($candidateWorkspace),
            $projection->candidateRevision,
            $stageId,
        );
        if ($format === "json") {
            echo json_encode([
                "schema_version" => "1.0",
                "command" => "pipeline stage",
                "task_id" => $taskId,
                "status" => "candidate_changed",
                "stage_id" => $stageId,
                "message" => $message,
                "candidate_revision" => $projection->candidateRevision,
                "workspace_candidate" => $recoveryCandidate,
                "next_action" => $nextAction,
                "next_action_kind" => $nextActionKind,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        } else {
            echo "[FAIL] pipeline stage: " . $message . "\n";
            echo "Next: " . $nextAction . "\n";
        }

        return 1;
    }

    /**
     * Observes candidate drift once and derives both routes from that one observation: the
     * recovery candidate, or else the host work for drift that cannot be recovered, and the observed drift kind.
     *
     * @return array{0: non-empty-string|null, 1: string|null, 2: string}
     */
    private function driftRoute(ExecutionGateway $gateway, string $taskId, ExecutionProjection $projection, ?string $candidateWorkspace): array
    {
        $observation = $this->driftObservation($gateway, $taskId, $projection, $candidateWorkspace);
        $recoveryCandidate = $this->recoveryCandidate($observation);

        return [$recoveryCandidate, $recoveryCandidate === null ? $this->driftHostWork($observation, $taskId, $projection, $candidateWorkspace) : null, $observation[0]];
    }

    /** @return array{0: string, 1: non-empty-string|null, 2?: non-empty-list<string>} */
    private function driftObservation(ExecutionGateway $gateway, string $taskId, ExecutionProjection $projection, ?string $candidateWorkspace): array
    {
        if ($projection->attention !== null) {
            return ['none', null];
        }
        // While a Run waits at verify or at a review stage the candidate may live
        // in a separate worktree, so only an explicit workspace says where to
        // compare; the owner checkout alone gets a hint (workspaceHint()). A
        // completed Run closes in the owner checkout, which is compared by default.
        if (!$projection->complete() && ($candidateWorkspace === null
            || ($projection->currentStageId !== 'verify' && !$gateway->waitsAtReviewStage($taskId)))) {
            return ['none', null];
        }

        return $gateway->observeCandidateDrift($taskId, $candidateWorkspace);
    }

    private function recoverCommand(string $taskId, string $candidate, ?string $candidateWorkspace): string
    {
        return 'agent-loop pipeline recover ' . $taskId . ' --candidate ' . $candidate
            . ($candidateWorkspace === null ? '' : ' --workspace ' . escapeshellarg($candidateWorkspace));
    }

    /**
     * @param list<string> $tokens
     */
    private function recover(string $taskIdString, array $tokens, string $format): int
    {
        $taskId = (new WorkflowTaskId($taskIdString))->value;
        $candidate = OptionTokens::value($tokens, "candidate");
        if ($candidate === null) {
            throw new InvalidArgumentException("pipeline recover requires --candidate <content-addressed-revision>.");
        }

        $workspace = OptionTokens::value($tokens, "workspace");
        $projection = (new ExecutionGateway($this->rootPath))->recoverCompletedPipeline($taskId, $candidate, $workspace);

        return $this->renderTransition($taskId, $projection, $format);
    }

    /**
     * Accepts a passed remote CI run as the validation of the current deterministic stage (#1602): for a host that
     * cannot run the approved checks. A named human attests that the run covers them; Loop binds the run to the exact
     * candidate (see {@see ExecutionGateway::acceptRemoteValidation()}). Only verify of a plan whose base declares
     * remote acceptance takes a run without --by (#1724): the Contract-approved coverage stands in for the attestation.
     *
     * @param list<string> $tokens
     */
    private function remoteValidation(string $taskIdString, array $tokens, string $format): int
    {
        $taskId = (new WorkflowTaskId($taskIdString))->value;
        $runUrl = OptionTokens::value($tokens, "run");
        $attestedBy = OptionTokens::value($tokens, "by");
        $missing = new InvalidArgumentException("pipeline remote-validation requires --run <github-actions-run-url> and --by <named-human>; --by can be left out only at verify of a plan whose base declares contract.validation.remote_acceptance for exactly its acceptance commands.");
        if ($runUrl === null) {
            throw $missing;
        }
        $gateway = new ExecutionGateway($this->rootPath);
        $stageId = OptionTokens::value($tokens, "stage") ?? $gateway->projection($taskId)->currentStageId;
        if ($stageId === null) {
            throw new RuntimeException("The execution pipeline of " . $taskId . " is already complete.");
        }
        if ($attestedBy === null && !$this->awaitsRemoteAcceptance((new ExecutionPlanStore($this->rootPath))->load($taskId), $stageId)) {
            throw $missing;
        }
        $remote = ($this->remoteRuns ?? new GitHubActionsRunSource())->find($runUrl);
        $workspace = OptionTokens::value($tokens, "workspace");
        $projection = $gateway->acceptRemoteValidation($taskId, $stageId, $remote, $attestedBy, $workspace);

        return $this->renderTransition($taskId, $projection, $format, candidateWorkspace: $workspace);
    }

    /**
     * @param list<string> $tokens
     */
    private function pipelineRun(string $taskIdString, array $tokens, string $format): int
    {
        $taskId = (new WorkflowTaskId($taskIdString))->value;
        $requestedProfile = OptionTokens::value($tokens, "profile");
        $actor = OptionTokens::value($tokens, "by") ?? "pipeline-runner";
        $candidateWorkspace = OptionTokens::value($tokens, "workspace");
        // Under remote acceptance (#1724) verify waits for trusted CI; --local-verify runs it here instead, for when CI is unavailable.
        $localVerify = OptionTokens::hasFlag($tokens, "local-verify");
        $autoVerify = true; // Default auto-verify to true in run mode unless explicitly disabled
        if (OptionTokens::value($tokens, "auto-verify") === "false") {
            $autoVerify = false;
        }

        $contractStore = new TaskContractStore($this->rootPath);
        $contract = $contractStore->load($taskId);
        if ($contract->status !== TaskContract::APPROVED) {
            throw new RuntimeException("Task " . $taskId . " does not have an approved Contract.");
        }

        $runStore = new GovernedRunStore($this->rootPath);
        $run = $runStore->findForContract($contract);
        if (!$run instanceof GovernedRun) {
            throw new RuntimeException("Task " . $taskId . " does not have an active governed Run. Call `agent-loop enter " . $taskId . "` first.");
        }

        if ($requestedProfile !== null) {
            $profileName = ExecutionProfileName::tryFrom($requestedProfile);
            if ($profileName === null) {
                throw new InvalidArgumentException("Unknown execution profile: " . $requestedProfile);
            }
            $selectionStore = new ExecutionProfileSelectionStore($this->rootPath);
            if ($selectionStore->find($taskId) === null && $runStore->findForContract($contract) === null) {
                $selectionStore->select($taskId, $profileName, $actor);
            }
        }

        $gateway = new ExecutionGateway($this->rootPath);
        $projection = $gateway->projection($taskId);
        $planStore = new ExecutionPlanStore($this->rootPath);

        [$recoveryCandidate, $driftHostWork, $driftKind] = $this->driftRoute($gateway, $taskId, $projection, $candidateWorkspace);
        if ($recoveryCandidate !== null) {
            return $this->renderTransition($taskId, $projection, $format, candidateWorkspace: $candidateWorkspace, recoveryCandidate: $recoveryCandidate);
        }
        if ($driftHostWork !== null) {
            return $this->renderTransition($taskId, $projection, $format, candidateWorkspace: $candidateWorkspace, driftHostWork: $driftHostWork, candidateNotAdopted: $driftKind === 'awaiting_adoption');
        }

        // Loop through deterministic stages automatically
        while (!$projection->complete() && $projection->attention === null) {
            $stageId = $projection->currentStageId;
            if ($stageId === null) {
                break;
            }

            $plan = $planStore->load($taskId);
            $stage = $plan->stage($stageId);

            if ($stage->kind === ExecutionStageKind::DETERMINISTIC) {
                if ($autoVerify && ($localVerify || !$this->awaitsRemoteAcceptance($plan, $stageId))) {
                    $projection = $this->runDeterministicStage($gateway, $taskId, $stageId, $candidateWorkspace);
                } else {
                    break;
                }
            } else {
                // Agent stage reached; requires agent execution
                break;
            }
        }

        return $this->renderTransition($taskId, $projection, $format, candidateWorkspace: $candidateWorkspace);
    }

    /** Whether `$stageId` is verify of a plan whose base declares remote acceptance (#1724): it waits for trusted CI evidence. */
    private function awaitsRemoteAcceptance(ExecutionPlan $plan, string $stageId): bool
    {
        return $stageId === 'verify' && (new ExecutionPlanStore($this->rootPath))->remoteAcceptance($plan) !== null;
    }

    /**
     * The host work while a Run waits at verify for trusted CI evidence (#1724): publish exactly the candidate, let the
     * trusted workflow run on it, and attach the run. It names the local fallback for when CI is unavailable, and that
     * GitHub starts a `pull_request` run only for an open pull request when no push starts the workflow.
     *
     * @param array{base_commit: string, candidate_revision: string, candidate_tree: string, workflow: string, events: non-empty-list<string>} $publication
     */
    private function publicationHostWork(string $taskId, array $publication, ?string $candidateWorkspace): string
    {
        $workspace = $candidateWorkspace === null ? '' : ' --workspace ' . escapeshellarg($candidateWorkspace);
        $needsPullRequest = in_array('pull_request', $publication['events'], true) && !in_array('push', $publication['events'], true);

        return sprintf(
            'publish the reviewed candidate for trusted CI: commit exactly the candidate tree %1$s with the base %2$s as its only parent (for example git commit-tree %1$s -p %2$s -m "<message>"), push that commit fast-forward, without force, to the branch you are authorized to push,%7$s and wait until the trusted workflow %3$s (%4$s) completes on it; then run agent-loop pipeline remote-validation %5$s --run <github-actions-run-url>%6$s. If CI is unavailable%8$s, run agent-loop pipeline run %5$s --local-verify%6$s instead.',
            $publication['candidate_tree'],
            $publication['base_commit'],
            $publication['workflow'],
            implode(' or ', $publication['events']),
            $taskId,
            $workspace,
            $needsPullRequest ? ' make sure a pull request is open for it (the workflow starts only for an open one; open one only where the project or the developer allows it),' : '',
            $needsPullRequest ? ' or you may not open the pull request' : '',
        );
    }

    /**
     * A bare `pipeline run` (or `submit --auto-verify`) at verify compares the owner checkout, and a candidate that
     * lives elsewhere or changed there failed with only CANDIDATE_MISMATCH. The failure stays a failure; it now names the routes.
     */
    private function runDeterministicStage(ExecutionGateway $gateway, string $taskId, string $stageId, ?string $candidateWorkspace): ExecutionProjection
    {
        try {
            return $gateway->runDeterministicStage($taskId, $stageId, $candidateWorkspace);
        } catch (RuntimeException $exception) {
            // Only a workspace that holds another tree than the candidate is a candidate living elsewhere; other
            // mismatches (a validation command that edited the candidate) get no worktree hint.
            if ($candidateWorkspace !== null || $stageId !== 'verify' || !str_starts_with($exception->getMessage(), 'CANDIDATE_MISMATCH: verify workspace ') || !str_contains($exception->getMessage(), ' holds git-tree-v1:')) {
                throw $exception;
            }

            throw new RuntimeException(
                $exception->getMessage()
                . ' No --workspace was given, so the owner checkout was compared. If the reviewed candidate lives in another worktree, run agent-loop pipeline run '
                . $taskId . ' --workspace <that worktree>; if the candidate changed in this checkout, run agent-loop pipeline status '
                . $taskId . ' --workspace . for the recovery route.',
                0,
                $exception,
            );
        }
    }

    /**
     * Attaches the same human decision projection enter and finish attach, so a host that meets a
     * stopped pipeline here has the card it must show before asking.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function withHumanDecision(array $payload, string $taskId, string $nextAction, string $nextActionKind): array
    {
        if ($nextActionKind !== RunPolicyEvaluation::KIND_DECISION_REQUIRED) {
            return $payload;
        }
        try {
            $decision = (new WorkflowHumanDecisionProjector($this->rootPath))->project($taskId, $nextAction, $nextActionKind);
        } catch (Throwable) {
            // The card is presentation; failing to build it must not hide the gate in next_action.
            return $payload;
        }
        if ($decision !== null) {
            $payload['human_decision'] = $decision;
        }

        return $payload;
    }

    /** @param list<string>|null $candidateFiles */
    private function renderTransition(string $taskId, ExecutionProjection $projection, string $format, ?array $candidateFiles = null, ?string $candidateWorkspace = null, ?string $recoveryCandidate = null, ?string $driftHostWork = null, bool $candidateNotAdopted = false): int
    {
        $isComplete = $projection->complete();
        $currentStage = $projection->currentStageId;

        $nextAction = "agent-loop pipeline stage " . $taskId;
        $nextActionKind = RunPolicyEvaluation::KIND_HOST_WORK;

        $plan = (new ExecutionPlanStore($this->rootPath))->load($taskId);
        $publication = $recoveryCandidate === null && $driftHostWork === null
            ? (new ExecutionGateway($this->rootPath))->remoteAcceptancePublication($plan, $projection, $candidateWorkspace)
            : null;
        if ($recoveryCandidate !== null) {
            $nextAction = $this->recoverCommand($taskId, $recoveryCandidate, $candidateWorkspace);
            $nextActionKind = RunPolicyEvaluation::KIND_COMMAND;
        } elseif ($driftHostWork !== null) {
            $nextAction = $driftHostWork;
            $nextActionKind = RunPolicyEvaluation::KIND_HOST_WORK;
        } elseif ($isComplete) {
            [$nextAction, $nextActionKind] = $this->completeStep($taskId);
        } elseif ($projection->attention !== null) {
            $nextAction = sprintf(
                "agent-loop workflow attention %s --resolve %s --by <actor>",
                $taskId,
                $projection->attention->id,
            );
            $nextActionKind = RunPolicyEvaluation::KIND_DECISION_REQUIRED;
        } elseif ($publication !== null) {
            $nextAction = $this->publicationHostWork($taskId, $publication, $candidateWorkspace);
        } elseif ($currentStage !== null) {
            $stage = $plan->stage($currentStage);
            if ($stage->kind === ExecutionStageKind::DETERMINISTIC) {
                $nextAction = "agent-loop pipeline run " . $taskId;
                if ($candidateWorkspace === null) {
                    $nextAction .= ' --workspace "<workspace-with-candidate>"';
                    $nextActionKind = RunPolicyEvaluation::KIND_COMMAND_TEMPLATE;
                } else {
                    $nextAction .= ' --workspace ' . escapeshellarg($candidateWorkspace);
                    $nextActionKind = RunPolicyEvaluation::KIND_COMMAND;
                }
            } else {
                $nextAction = $this->stageCommand(new ExecutionGateway($this->rootPath), $taskId, $candidateWorkspace);
                $nextActionKind = RunPolicyEvaluation::KIND_HOST_WORK;
            }
        }

        $status = $this->transitionStatus($projection, $recoveryCandidate !== null || $driftHostWork !== null);
        $payload = [
            "schema_version" => "1.0",
            "command" => "pipeline",
            "task_id" => $taskId,
            "profile" => $projection->profile->value,
            "status" => $status,
            "complete" => $isComplete,
            "current_stage" => $currentStage,
            "attempt" => $projection->currentAttempt,
            "attention" => $projection->attention?->toArray(),
            "next_action" => $nextAction,
            "next_action_kind" => $nextActionKind,
            // #1481: the same owner value `pipeline status` reports for this state, so a host
            // driving run/submit/recover sees that commits are denied without a status call.
            "commit_authority" => CommitAuthority::forPipelineState($status, false, $publication, $isComplete && $candidateNotAdopted)->toArray($taskId, $plan->runId),
        ];

        $state = (new ExecutionStateStore($this->rootPath))->find($taskId);
        $repairFeedback = ValidationRepairFeedback::forRepairStage($plan, $state, $currentStage);
        if ($repairFeedback !== null) {
            $payload['validation_failure'] = $repairFeedback;
        }

        if ($recoveryCandidate !== null) {
            $payload["workspace_candidate"] = $recoveryCandidate;
        }

        $contextGuidance = self::investigationGuidance($taskId, $plan, $state, $projection);
        if ($contextGuidance !== null) {
            $payload['context_guidance'] = $contextGuidance;
        }

        if ($candidateFiles !== null) {
            $payload["candidate_changed_files"] = $candidateFiles;
            $payload["candidate_scope_notice"] = "These are all changed files in the accepted candidate; pre-existing scoped changes are included and ownership is not inferred.";
        }

        if ($format === "json") {
            $payload = $this->withHumanDecision($payload, $taskId, $nextAction, $nextActionKind);
            echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        } else {
            if ($repairFeedback !== null) {
                echo "Validation failure (JSON-escaped untrusted data):\n" . $this->jsonEncodedValidationFeedback($repairFeedback) . "\n";
            }
            $this->renderTransitionText($taskId, $projection, $nextAction, $candidateFiles, $recoveryCandidate, $driftHostWork !== null);
            echo $contextGuidance === null ? '' : 'Context guidance: ' . $contextGuidance . "\n";
        }

        return $projection->attention !== null || $repairFeedback !== null ? 1 : 0;
    }

    /**
     * A complete pipeline is finished through `finish`, unless finish already closed the Run:
     * a closed Run is frozen (#1237), so nothing is left to do for it.
     *
     * @return array{0: string, 1: string}
     */
    private function completeStep(string $taskId): array
    {
        if (ClosedRunRecord::find($this->rootPath, $taskId) !== null) {
            return ['none', RunPolicyEvaluation::KIND_NONE];
        }

        return ['agent-loop finish ' . $taskId, RunPolicyEvaluation::KIND_COMMAND];
    }

    /** The same status words `pipeline status` reports, so a JSON consumer of `pipeline run` sees drift without the text output. */
    private function transitionStatus(ExecutionProjection $projection, bool $candidateChanged): string
    {
        return match (true) {
            $candidateChanged => 'candidate_changed',
            $projection->complete() => 'complete',
            $projection->attention !== null => 'waiting_for_attention',
            default => 'in_progress',
        };
    }

    /**
     * Text form of the pending human decision: the owner's brief and each choice's command, as enter and finish
     * print it. Presentation only: when it cannot be built, there is no text and the gate stays visible in the
     * Next/Resolve line.
     *
     * @return array{string, bool}|null the text, and whether it is the last thing the command prints: it is first
     *         (#1185) except on a terminal, where the rows after it would scroll it off the screen
     */
    private function decisionText(string $taskId, string $nextAction, string $nextActionKind): ?array
    {
        try {
            $projection = (new WorkflowHumanDecisionProjector($this->rootPath))->project($taskId, $nextAction, $nextActionKind);
            if ($projection !== null) {
                $terminal = $this->terminal ?? WorkflowDecisionTerminalRenderer::detect() ?? false;

                return [WorkflowHumanDecisionTextRenderer::renderBrief($projection, true, $terminal), $terminal !== false];
            }
        } catch (Throwable) {
            // The brief is presentation; failing to build it must not hide the gate itself.
        }

        return null;
    }

    /** @param list<string>|null $candidateFiles */
    private function renderTransitionText(string $taskId, ExecutionProjection $projection, string $nextAction, ?array $candidateFiles, ?string $recoveryCandidate = null, bool $driftBlocked = false): void
    {
        if ($driftBlocked) {
            echo "[CHANGED] " . ($projection->complete() ? 'The pipeline is complete, but the' : 'The') . " workspace no longer holds the reviewed candidate " . $projection->candidateRevision . ".\n";
            echo "Next: " . $nextAction . "\n";

            return;
        }
        if ($recoveryCandidate !== null) {
            echo "[CHANGED] The workspace holds candidate " . $recoveryCandidate . ", not the reviewed candidate " . $projection->candidateRevision . ".\n";
            echo "Reopen the pipeline for fresh reviews: " . $nextAction . "\n";

            return;
        }
        if ($candidateFiles !== null) {
            echo "Accepted candidate changed files (including any pre-existing scoped changes; ownership not inferred):\n";
            foreach ($candidateFiles as $file) {
                echo "  " . $file . "\n";
            }
        }
        if ($projection->complete()) {
            echo "[OK] Pipeline execution complete for " . $taskId . ".\n";
            echo "Next: " . $nextAction . "\n";
        } elseif ($projection->attention !== null) {
            $decision = $this->decisionText($taskId, $nextAction, RunPolicyEvaluation::KIND_DECISION_REQUIRED);
            echo $decision !== null && !$decision[1] ? $decision[0] . "\n" : '';
            echo "[WAIT] Pipeline requires attention: " . $projection->attention->message . "\n";
            echo "Attention ID: " . $projection->attention->id . "\n";
            echo "Resolve: " . $nextAction . "\n";
            echo $decision !== null && $decision[1] ? "\n" . $decision[0] : '';
        } else {
            echo "Pipeline active: " . $taskId . "\n";
            echo "Profile: " . $projection->profile->value . "\n";
            echo "Stage: " . ($projection->currentStageId ?? "none") . " (Attempt " . $projection->currentAttempt . ")\n";
            echo "Next: " . $nextAction . "\n";
        }
    }

    private function jsonEncodedValidationFeedback(string $feedback): string
    {
        return json_encode($feedback, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    private function printHelp(): void
    {
        echo <<<TXT
Usage:
  agent-loop pipeline status <task-id> [--workspace <path>] [--format text|json]
  agent-loop pipeline status --all [--format text|json]
  agent-loop pipeline stage <task-id> [--stage <open-review-stage>] [--context-id <id>] [--workspace <path>] [--format text|json]
  agent-loop pipeline run <task-id> [--profile surgical|standard|hardened] [--by <actor>] [--workspace <path>] [--auto-verify] [--local-verify] [--format text|json]
  agent-loop pipeline submit <task-id> [--stage <open-review-stage>] --outcome <completed|pass|changes_required|blocked|needs_clarification|failed> [--summary "<text>"] [--candidate <rev>] [--context-id <opaque-id>] [--artifact <path|deleted-file:path>] [--artifacts-file <path>] [--exclude-artifact <path>=<reason>] [--observation "<non-blocking review finding>" ...] [--finding '<json>' ...] [--auto-verify] [--workspace <path>] [--format text|json]
  agent-loop pipeline recover <task-id> --candidate <content-addressed-revision> [--workspace <path>] [--format text|json]
  agent-loop pipeline remote-validation <task-id> --run <github-actions-run-url> [--by <named-human>] [--stage <verify|pre-review-validation>] [--workspace <path>] [--format text|json]
    --by is required unless the plan's base declares contract.validation.remote_acceptance for exactly its acceptance commands (#1724).
    --finding takes one typed review finding (Recall BlindSpotFinding) per option, only on a review stage:
      {"id":"<id>","severity":"INFO|WARN|FAIL","message":"<problem and fix>","evidence":["<path>:<line>"]}
    With --outcome pass only INFO or WARN; a FAIL finding needs --outcome changes_required.

Automated multi-stage execution runner for governed task profiles.
TXT;
        echo "\n";
    }

}
