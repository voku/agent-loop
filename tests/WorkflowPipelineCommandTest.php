<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\Execution\CommitAuthority;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionPlan;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionStage;
use voku\AgentLoop\Execution\ExecutionStageKind;
use voku\AgentLoop\Execution\ExecutionState;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\ReviewTriageGuidance;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowContextCommand;
use voku\AgentLoop\Workflow\WorkflowExecutionProfileCommand;
use voku\AgentLoop\Workflow\WorkflowDecisionTerminalRenderer;
use voku\AgentLoop\Workflow\WorkflowPipelineCommand;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;
use voku\AgentLoop\Workflow\WorkflowRejectCommand;
use voku\AgentLoop\Workflow\WorkflowRetireCommand;

final class WorkflowPipelineCommandTest extends TestCase
{
    private string $root;
    private string $baseCommit;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . "/agent-loop-pipeline-" . bin2hex(random_bytes(5));
        mkdir($this->root . "/.agent-loop/learning", 0o775, true);
        mkdir($this->root . "/src", 0o775, true);
        mkdir($this->root . "/docs", 0o775, true);
        file_put_contents($this->root . "/src/Foo.php", "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . "/docs/CHANGELOG.md", "# Changelog\n");
        // A real base commit: the deterministic verify stage validates the governed candidate held by the checkout.
        file_put_contents($this->root . "/.gitignore", "/.agent-loop/\n");
        $git = "git -C " . escapeshellarg($this->root);
        exec("$git init -q && $git config user.email x@y.test && $git config user.name X && $git add . && $git commit -qm base", $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
        $this->baseCommit = trim((string) shell_exec("$git rev-parse HEAD"));
    }

    protected function tearDown(): void
    {
        $this->rm($this->root);
    }

    public function testPipelineHelpPrintsUsage(): void
    {
        $command = new WorkflowPipelineCommand($this->root);
        $res = $this->captureRun($command, ["--help"]);
        self::assertSame(0, $res["exit"]);
        self::assertStringContainsString("agent-loop pipeline status", $res["stdout"]);
        self::assertStringContainsString("agent-loop pipeline stage", $res["stdout"]);
        self::assertStringContainsString("agent-loop pipeline run", $res["stdout"]);
        self::assertStringContainsString("agent-loop pipeline submit", $res["stdout"]);
        self::assertStringContainsString("--workspace <path>", $res["stdout"]);
        self::assertStringContainsString("agent-loop pipeline recover", $res["stdout"]);
    }

    public function testPipelineStatusReportsSurgicalStageProgression(): void
    {
        $this->prepareSurgicalRun("PIPE-1");

        $command = new WorkflowPipelineCommand($this->root);
        $statusRes = $this->captureRun($command, ["status", "PIPE-1", "--format=json"]);
        self::assertSame(0, $statusRes["exit"]);
        $status = json_decode($statusRes["stdout"], true, 512, JSON_THROW_ON_ERROR);

        self::assertSame("surgical", $status["profile"]);
        self::assertSame("in_progress", $status["status"]);
        self::assertSame("investigate", $status["current_stage"]);
        self::assertSame("investigator", $status["role"]);
        self::assertNull($status["context_guidance"]);
        self::assertFalse($status["may_mutate"]);
        self::assertSame(1, $status["attempt"]);
        self::assertFalse($status["complete"]);

        // Inspect stage briefing
        $stageRes = $this->captureRun($command, ["stage", "PIPE-1", "--format=json"]);
        self::assertSame(0, $stageRes["exit"]);
        $stage = json_decode($stageRes["stdout"], true, 512, JSON_THROW_ON_ERROR);

        self::assertSame("investigate", $stage["stage_id"]);
        self::assertSame("investigator", $stage["role"]);
        self::assertFalse($stage["may_mutate"]);
        self::assertContains("completed", $stage["accepted_outcomes"]);
        self::assertStringContainsString("# Governed execution stage", $stage["prompt"]);
    }

    public function testStagePromptListsEachRequiredValidationCommandOnItsOwnLine(): void
    {
        // Joined with " | ", separate commands read like one shell pipeline whose exit status only the last decides.
        $this->prepareSurgicalRun("PIPE-VALIDATION-LINES", validation: ["php -l src/Foo.php", "test -f src/Foo.php"]);
        $command = new WorkflowPipelineCommand($this->root);

        $stageRes = $this->captureRun($command, ["stage", "PIPE-VALIDATION-LINES", "--format=json"]);
        self::assertSame(0, $stageRes["exit"]);
        $stage = json_decode($stageRes["stdout"], true, 512, JSON_THROW_ON_ERROR);

        self::assertStringContainsString(
            "Required validation (the verify stage runs each command separately):\n- php -l src/Foo.php\n- test -f src/Foo.php\n",
            $stage["prompt"],
        );
        self::assertStringNotContainsString("php -l src/Foo.php | test -f src/Foo.php", $stage["prompt"]);
        self::assertStringNotContainsString('Right after you submit completed', $stage["prompt"]);

        // The checks follow a build at once, not after the reviews, so its prompt must not send the builder through all of them first.
        self::assertSame(0, $this->captureRun($command, ["submit", "PIPE-VALIDATION-LINES", "--outcome=completed"])["exit"]);
        $buildRes = $this->captureRun($command, ["stage", "PIPE-VALIDATION-LINES", "--format=json"]);
        $build = json_decode($buildRes["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame("build", $build["stage_id"]);
        self::assertStringContainsString(
            "Required validation (agent-loop runs each command separately right after you submit, before the next review):\n- php -l src/Foo.php\n- test -f src/Foo.php\n"
            . sprintf(ReviewTriageGuidance::CHECKED_AFTER_SUBMIT, 'required') . "\n",
            $build["prompt"],
        );
    }

    public function testABuildIsToldWhichAcceptanceCommandsDoNotRunAfterItsSubmit(): void
    {
        foreach (["PIPE-ACCEPTANCE-ONLY" => ["php -l src/Foo.php", "test -f src/Foo.php"], "PIPE-ALL-COVERED" => ["php -l src/Foo.php"]] as $taskId => $acceptance) {
            $this->prepareSurgicalRun($taskId, validation: $acceptance, preReview: ["php -l src/Foo.php"]);
            $command = new WorkflowPipelineCommand($this->root);
            self::assertSame(0, $this->captureRun($command, ["submit", $taskId, "--outcome=completed"])["exit"]);
            $build = json_decode($this->captureRun($command, ["stage", $taskId, "--format=json"])["stdout"], true, 512, JSON_THROW_ON_ERROR);

            self::assertStringContainsString("\n" . sprintf(ReviewTriageGuidance::CHECKED_AFTER_SUBMIT, 'pre-review') . "\n", $build["prompt"]);
            self::assertSame(
                $taskId === "PIPE-ACCEPTANCE-ONLY",
                str_contains($build["prompt"], ReviewTriageGuidance::NOT_CHECKED_AFTER_SUBMIT),
                $taskId,
            );
        }
    }

    public function testMutatingStageGuidesSubmissionFromTheEditedWorkspace(): void
    {
        $this->prepareSurgicalRun("PIPE-WORKSPACE");
        $command = new WorkflowPipelineCommand($this->root);

        $readOnly = $this->captureRun($command, ["stage", "PIPE-WORKSPACE", "--format=json"]);
        self::assertSame(0, $readOnly["exit"]);
        $investigate = json_decode($readOnly["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($investigate["may_mutate"]);
        self::assertStringNotContainsString("--workspace", $investigate["next_action"]);
        self::assertStringNotContainsString('Use --workspace <path> to identify the checkout containing your edits.', $investigate["prompt"]);
        self::assertStringNotContainsString('Experiments are not automatically regression tests', $investigate["prompt"]);

        $submitted = $this->captureRun($command, ["submit", "PIPE-WORKSPACE", "--outcome=completed"]);
        self::assertSame(0, $submitted["exit"]);
        $result = $this->captureRun($command, ["stage", "PIPE-WORKSPACE", "--format=json"]);
        self::assertSame(0, $result["exit"]);
        $build = json_decode($result["stdout"], true, 512, JSON_THROW_ON_ERROR);

        self::assertTrue($build["may_mutate"]);
        self::assertStringContainsString('--workspace "<workspace-with-edits>"', $build["next_action"]);
        self::assertStringContainsString('--workspace <path>', $build["prompt"]);
        self::assertStringContainsString('When an implementation question needs an executable experiment', $build["prompt"]);
        self::assertStringContainsString('Experiments are not automatically regression tests', $build["prompt"]);
        self::assertStringContainsString('record consequential observations using existing evidence', $build["prompt"]);
        self::assertStringContainsString('--candidate <identity>', $build["prompt"]);
        self::assertStringContainsString('optional except for an intentional revert to the base', $build["prompt"]);
        self::assertStringContainsString('checked against the workspace', $build["prompt"]);

        // A build stage records no observations or findings; the text prints the line directly before Next.
        $recording = "the stage's agent ends with the completion marker line of the prompt; record that result with the Next command"
            . ' (outcome as --outcome, summary as --summary, each artifact_references entry as one --artifact; validation_references is not passed).';
        self::assertSame($recording, $build["result_recording"]);
        self::assertSame($recording, $investigate["result_recording"]);

        $text = $this->captureRun($command, ["stage", "PIPE-WORKSPACE"]);
        self::assertSame(0, $text["exit"]);
        self::assertStringEndsWith("\n\nResult: " . $recording . "\nNext: " . $build["next_action"] . "\n", $text["stdout"]);
        self::assertStringContainsString('--workspace "<workspace-with-edits>"', $text["stdout"]);
        self::assertStringContainsString('--candidate <identity>', $text["stdout"]);
    }

    public function testDeterministicMutatingStageDoesNotSuggestUncheckedWorkspace(): void
    {
        $taskId = "PIPE-DETERMINISTIC-WORKSPACE";
        $this->prepareSurgicalRun($taskId);
        $this->persistDeterministicMutatingVerifyStage($taskId);
        $command = new WorkflowPipelineCommand($this->root);

        $investigate = $this->captureRun($command, ["submit", $taskId, "--outcome=completed"]);
        self::assertSame(0, $investigate["exit"], $investigate["stdout"]);
        $build = $this->captureRun($command, ["submit", $taskId, "--outcome=completed", "--context-id=ctx:build", "--auto-verify"]);
        self::assertSame(0, $build["exit"], $build["stdout"]);
        $review = $this->captureRun($command, ["submit", $taskId, "--outcome=pass", "--context-id=ctx:review"]);
        self::assertSame(0, $review["exit"], $review["stdout"]);

        $response = $this->captureRun($command, ["stage", $taskId, "--format=json"]);
        self::assertSame(0, $response["exit"], $response["stdout"]);
        $briefing = json_decode($response["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(ExecutionStageKind::DETERMINISTIC->value, $briefing["kind"]);
        self::assertTrue($briefing["may_mutate"]);
        self::assertSame('command_template', $briefing['next_action_kind']);
        self::assertSame('agent-loop pipeline run ' . $taskId . ' --workspace "<workspace-with-candidate>"', $briefing['next_action']);
        self::assertStringNotContainsString("Use --workspace <path>", $briefing["prompt"]);
        self::assertStringNotContainsString('Experiments are not automatically regression tests', $briefing["prompt"]);

        // status names the same template, and a complete command once the caller named the workspace.
        $status = json_decode($this->captureRun($command, ["status", $taskId, "--format=json"])["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('command_template', $status['next_action_kind']);
        self::assertSame($briefing['next_action'], $status['next_action']);
        $named = json_decode($this->captureRun($command, ["status", $taskId, "--workspace", $this->root, "--format=json"])["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('command', $named['next_action_kind']);
        self::assertSame('agent-loop pipeline run ' . $taskId . ' --workspace ' . escapeshellarg($this->root), $named['next_action']);

        // stage names the complete command for a named workspace too (#1868), and a deterministic stage has no
        // result to record.
        $namedStage = json_decode($this->captureRun($command, ["stage", $taskId, "--workspace", $this->root, "--format=json"])["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['command', $named['next_action']], [$namedStage['next_action_kind'], $namedStage['next_action']]);
        self::assertArrayNotHasKey('result_recording', $briefing);
        self::assertArrayNotHasKey('result_recording', $namedStage);
        $text = $this->captureRun($command, ["stage", $taskId, "--workspace", $this->root])["stdout"];
        self::assertStringEndsWith("\n\nNext: " . $named['next_action'] . "\n", $text);
        self::assertStringNotContainsString("Result:", $text);

        // A Run bound to its own worktree needs no workspace, named or not.
        $this->persistDeterministicMutatingVerifyStage($taskId, $this->root);
        foreach ([[], ["--workspace", $this->root]] as $workspace) {
            $bound = json_decode($this->captureRun($command, ["stage", $taskId, ...$workspace, "--format=json"])["stdout"], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(['command', 'agent-loop pipeline run ' . $taskId], [$bound['next_action_kind'], $bound['next_action']]);
        }
    }

    /**
     * Persist a valid plan and its bound state with a deterministic stage marked mutating.
     *
     * @param string|null $workspace the worktree the Run is bound to, if any
     */
    private function persistDeterministicMutatingVerifyStage(string $taskId, ?string $workspace = null): void
    {
        $planStore = new ExecutionPlanStore($this->root);
        $original = $planStore->load($taskId);
        $stages = array_map(
            static fn (ExecutionStage $stage): ExecutionStage => $stage->id === "verify"
                ? new ExecutionStage($stage->id, $stage->kind, $stage->roleId, true, $stage->requires, $stage->transitions, $stage->contextPolicy)
                : $stage,
            $original->stages,
        );
        $plan = new ExecutionPlan(
            $original->taskId,
            $original->runId,
            $original->contractRevision,
            $original->contractSource,
            $original->baseCommit,
            $original->profile,
            $original->roles,
            $stages,
            $original->preparedAt,
            workspace: $workspace === null ? null : ExecutionPlan::workspace(['path' => $workspace, 'prepare' => []]),
        );
        self::assertNotFalse(file_put_contents($planStore->path($taskId), json_encode($plan->toArray(), JSON_THROW_ON_ERROR)));

        $stateStore = new ExecutionStateStore($this->root);
        $originalState = $stateStore->find($taskId);
        self::assertNotNull($originalState);
        $state = new ExecutionState(
            $originalState->taskId,
            $originalState->runId,
            $originalState->contractRevision,
            $plan->digest(),
            $originalState->currentStageId,
            $originalState->currentAttempt,
            $originalState->candidateRevision,
            $originalState->attention,
            $originalState->history,
            $originalState->recoveryHistory,
        );
        self::assertNotFalse(file_put_contents($stateStore->path($taskId), json_encode($state->toArray(), JSON_THROW_ON_ERROR)));
    }

    public function testReviewGuidanceAndCandidateFileVisibilityInSharedCheckout(): void
    {
        $this->prepareSurgicalRun("PIPE-VISIBILITY", files: ["src"]);
        $command = new WorkflowPipelineCommand($this->root);
        self::assertSame(0, $this->captureRun($command, ["submit", "PIPE-VISIBILITY", "--outcome=completed"])["exit"]);

        file_put_contents($this->root . "/src/Foo.php", "<?php\nfinal class Foo { }\n");
        file_put_contents($this->root . "/src/Existing.php", "<?php\nfinal class Existing { }\n");
        file_put_contents($this->root . "/docs/CHANGELOG.md", "outside scope\n");
        $result = $this->captureRun($command, ["submit", "PIPE-VISIBILITY", "--outcome=completed", "--context-id=builder", "--auto-verify", "--format=json"]);
        self::assertSame(0, $result["exit"]);
        $transition = json_decode($result["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(["src/Existing.php", "src/Foo.php"], $transition["candidate_changed_files"]);
        self::assertStringContainsString("pre-existing scoped changes", $transition["candidate_scope_notice"]);

        $status = $this->captureRun($command, ["status", "PIPE-VISIBILITY", "--format=json"]);
        $projection = json_decode($status["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame("fresh_required", $projection["context_policy"]);
        self::assertStringContainsString("separate host context", $projection["context_guidance"]);
        self::assertStringContainsString("agent-loop does not start one", $projection["context_guidance"]);
        $textStatus = $this->captureRun($command, ["status", "PIPE-VISIBILITY"]);
        self::assertStringContainsString("Context guidance: Run this stage in a separate host context", $textStatus["stdout"]);
        $reused = $this->captureRun($command, ["submit", "PIPE-VISIBILITY", "--outcome=pass", "--context-id=builder", "--auto-verify", "--format=json"]);
        self::assertNotSame(0, $reused["exit"]);
        $rejection = json_decode($reused["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertStringContainsString("CONTEXT_REUSE_FORBIDDEN", $rejection["message"]);
        $unchanged = $this->captureRun($command, ["status", "PIPE-VISIBILITY", "--format=json"]);
        self::assertSame("review", json_decode($unchanged["stdout"], true, 512, JSON_THROW_ON_ERROR)["current_stage"]);
    }

    public function testPipelineProgressionWithReviewFeedbackLoop(): void
    {
        $this->prepareSurgicalRun("PIPE-2");
        $command = new WorkflowPipelineCommand($this->root);

        // 1. Submit investigate -> advances to build
        $res1 = $this->captureRun($command, [
            "submit", "PIPE-2",
            "--outcome=completed",
            "--summary=Investigation completed successfully.",
            "--format=json",
        ]);
        self::assertSame(0, $res1["exit"]);
        $p1 = json_decode($res1["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame("build", $p1["current_stage"]);
        self::assertSame(1, $p1["attempt"]);

        // 2. Submit build -> advances to review
        $res2 = $this->captureRun($command, [
            "submit", "PIPE-2",
            "--outcome=completed",
            "--summary=Implementation completed in Foo.php.", "--context-id=ctx:build-1", "--auto-verify",
            "--format=json",
        ]);
        self::assertSame(0, $res2["exit"]);
        $p2 = json_decode($res2["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame("review", $p2["current_stage"]);
        self::assertSame(1, $p2["attempt"]);

        // 3. Reviewer rejects: submit changes_required -> loops back to build!
        $res3 = $this->captureRun($command, [
            "submit", "PIPE-2",
            "--outcome=changes_required",
            "--summary=Add missing null-check in Foo.php.", "--context-id=ctx:review-1",
            "--artifact=src/Foo.php",
            "--format=json",
        ]);
        self::assertSame(0, $res3["exit"]);
        $p3 = json_decode($res3["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame("build", $p3["current_stage"]);
        self::assertSame(2, $p3["attempt"], "Attempt counter for build must increment upon review loopback.");

        // Inspect stage in build to verify handoff feedback from review
        $stageRes = $this->captureRun($command, ["stage", "PIPE-2", "--format=json"]);
        self::assertSame(0, $stageRes["exit"]);
        $stage = json_decode($stageRes["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertNotNull($stage["prior_handoff"]);
        self::assertSame("review", $stage["prior_handoff"]["from_stage"]);
        self::assertSame("build", $stage["prior_handoff"]["to_stage"]);

        // 4. Builder repairs the candidate and re-submits build -> advances to review (attempt 2).
        // An unchanged re-submission without a rebuttal would be refused as a no-op repair.
        file_put_contents($this->root . "/src/Foo.php", "<?php\nfinal class Foo { public function run(?string \$value): string { return \$value ?? ''; } }\n");
        $res4 = $this->captureRun($command, [
            "submit", "PIPE-2",
            "--outcome=completed",
            "--summary=Added null-check.", "--context-id=ctx:build-2", "--auto-verify",
            "--format=json",
        ]);
        self::assertSame(0, $res4["exit"]);
        $p4 = json_decode($res4["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame("review", $p4["current_stage"]);

        // 5. Reviewer accepts: submit pass -> advances to verify
        $res5 = $this->captureRun($command, [
            "submit", "PIPE-2",
            "--outcome=pass",
            "--summary=All checks satisfied.", "--context-id=ctx:review-2",
            "--artifact=src/Foo.php",
            "--format=json",
        ]);
        self::assertSame(0, $res5["exit"]);
        $p5 = json_decode($res5["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame("verify", $p5["current_stage"]);
    }

    public function testReviewStageTemplateCitesEveryChangedCandidateFileAndPreselectsNoOutcome(): void
    {
        $stage = $this->reviewStageAfterDeletingFooAndAddingNew("PIPE-TEMPLATE-1");

        self::assertSame(["src/Foo.php", "src/New.php"], $stage["expected_artifacts"]);
        self::assertSame(
            'agent-loop pipeline submit PIPE-TEMPLATE-1 --outcome "<pass|changes_required>" --summary "<summary>"'
            . ' --context-id "<host-context-id>" --artifact \'deleted-file:src/Foo.php\' --artifact \'src/New.php\'',
            $stage["next_action"],
        );
        self::assertSame("host_work", $stage["next_action_kind"]);
        // How the marker's result becomes the Next command (#1868); a review stage also records observations and findings.
        self::assertSame(
            "the stage's agent ends with the completion marker line of the prompt; record that result with the Next command"
            . ' (outcome as --outcome, summary as --summary, each artifact_references entry as one --artifact,'
            . ' each observations entry as one --observation, each findings entry as one --finding; validation_references is not passed).',
            $stage["result_recording"],
        );
        $text = $this->captureRun(new WorkflowPipelineCommand($this->root), ["stage", "PIPE-TEMPLATE-1"]);
        self::assertStringEndsWith("\n\nResult: " . $stage["result_recording"] . "\nNext: " . $stage["next_action"] . "\n", $text["stdout"]);
        self::assertStringContainsString("artifact_references must hold at least one file that exists in the current candidate", $stage["prompt"]);
        self::assertStringContainsString("On pipeline submit each entry is one --artifact <path>", $stage["prompt"]);
    }

    public function testSurgicalReviewerUsesTheReviewerBriefing(): void
    {
        $task = "PIPE-RECALL";
        $this->reviewStageAfterDeletingFooAndAddingNew($task);
        $directory = $this->root . '/.agent-loop/recall/' . $task;
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }
        file_put_contents($directory . '/system.md', 'BUILDER BRIEFING');
        file_put_contents($directory . '/system.reviewer.md', 'REVIEWER BRIEFING');
        file_put_contents($directory . '/meta.json', json_encode([
            'task_id' => $task,
            'output_hashes' => ['system.reviewer.md' => hash('sha256', 'REVIEWER BRIEFING')],
        ], JSON_THROW_ON_ERROR));
        $result = $this->captureRun(new WorkflowPipelineCommand($this->root), ['stage', $task, '--format=json']);
        self::assertSame(0, $result['exit'], $result['stdout']);
        $stage = json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('REVIEWER BRIEFING', $stage['prompt']);
        self::assertStringNotContainsString('BUILDER BRIEFING', $stage['prompt']);
    }

    public function testReviewPassBuiltFromTheStageTemplatePassesTheEvidenceCheck(): void
    {
        $stage = $this->reviewStageAfterDeletingFooAndAddingNew("PIPE-TEMPLATE-2");
        $command = new WorkflowPipelineCommand($this->root);

        // The shape the old template suggested is still refused; only the template changed.
        $bare = $this->captureRun($command, ["submit", "PIPE-TEMPLATE-2", "--outcome", "pass", "--summary", "ok", "--context-id", "ctx:review", "--format=json"]);
        self::assertSame(1, $bare["exit"]);
        self::assertStringContainsString("review PASS must cite every changed candidate file", $bare["stdout"]);

        $result = $this->captureRun($command, [...$this->argumentsFromTemplate($stage["next_action"], "pass"), "--format=json"]);
        self::assertSame(0, $result["exit"], $result["stdout"]);
        self::assertSame("verify", json_decode($result["stdout"], true, 512, JSON_THROW_ON_ERROR)["current_stage"]);
    }

    public function testReviewChangesRequiredBuiltFromTheStageTemplatePassesTheEvidenceCheck(): void
    {
        $stage = $this->reviewStageAfterDeletingFooAndAddingNew("PIPE-TEMPLATE-3");
        $command = new WorkflowPipelineCommand($this->root);

        $bare = $this->captureRun($command, ["submit", "PIPE-TEMPLATE-3", "--outcome", "changes_required", "--summary", "src/New.php is wrong", "--context-id", "ctx:review", "--format=json"]);
        self::assertSame(1, $bare["exit"]);
        self::assertStringContainsString("must cite current candidate files before returning changes_required", $bare["stdout"]);

        $result = $this->captureRun($command, [...$this->argumentsFromTemplate($stage["next_action"], "changes_required"), "--format=json"]);
        self::assertSame(0, $result["exit"], $result["stdout"]);
        self::assertSame("build", json_decode($result["stdout"], true, 512, JSON_THROW_ON_ERROR)["current_stage"]);
    }

    public function testReviewStageAlsoNamesHowAnOutcomeThatIsNoVerdictIsRecorded(): void
    {
        $stage = $this->reviewStageAfterDeletingFooAndAddingNew("PIPE-NON-VERDICT");

        // #1958: the verdict template stays as it is; the other outcomes the review accepts get their own command,
        // with the same arguments and no artifact citation, finding or observation.
        self::assertSame(["changes_required", "pass", "blocked", "needs_clarification", "failed"], $stage["accepted_outcomes"]);
        self::assertSame(["blocked", "needs_clarification", "failed"], $stage["non_verdict_submission"]["outcomes"]);
        self::assertSame(
            'agent-loop pipeline submit PIPE-NON-VERDICT --outcome "<blocked|needs_clarification|failed>" --summary "<summary>" --context-id "<host-context-id>"',
            $stage["non_verdict_submission"]["next_action"],
        );
        self::assertSame(
            "A review that ends with blocked, needs_clarification or failed records that outcome with this command instead of the Next command:"
            . " the summary states the question or what stopped the review; no --artifact is needed, and --finding and --observation are not taken.",
            $stage["non_verdict_submission"]["guidance"],
        );

        $text = $this->captureRun(new WorkflowPipelineCommand($this->root), ["stage", "PIPE-NON-VERDICT"])["stdout"];
        self::assertStringContainsString(
            "\nOther outcomes: " . $stage["non_verdict_submission"]["guidance"] . "\nOther outcomes command: " . $stage["non_verdict_submission"]["next_action"] . "\n",
            $text,
        );

        // A build stage records its outcomes with its Next command and gets no second one.
        $this->prepareSurgicalRun("PIPE-NON-VERDICT-BUILD");
        $build = json_decode($this->captureRun(new WorkflowPipelineCommand($this->root), ["stage", "PIPE-NON-VERDICT-BUILD", "--format=json"])["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey("non_verdict_submission", $build);
    }

    public function testDeletionOnlyReviewTemplateAlsoAsksForAnExistingCandidateFile(): void
    {
        $this->prepareSurgicalRun("PIPE-TEMPLATE-5", validation: ["true"], files: ["src"]);
        $command = new WorkflowPipelineCommand($this->root);
        self::assertSame(0, $this->captureRun($command, ["submit", "PIPE-TEMPLATE-5", "--outcome=completed"])["exit"]);
        unlink($this->root . "/src/Foo.php");
        self::assertSame(0, $this->captureRun($command, ["submit", "PIPE-TEMPLATE-5", "--outcome=completed", "--context-id=ctx:build", "--auto-verify"])["exit"]);

        $stage = json_decode($this->captureRun($command, ["stage", "PIPE-TEMPLATE-5", "--format=json"])["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertStringEndsWith(' --artifact \'deleted-file:src/Foo.php\' --artifact \'<candidate-file>\'', $stage["next_action"]);
        self::assertStringContainsString("any existing candidate file when the diff only deletes files", $stage["prompt"]);

        // The deleted-file citation alone is refused for changes_required.
        $deletedOnly = $this->captureRun($command, ["submit", "PIPE-TEMPLATE-5", "--outcome", "changes_required", "--context-id", "ctx:review", "--artifact", "deleted-file:src/Foo.php", "--format=json"]);
        self::assertSame(1, $deletedOnly["exit"]);
        self::assertStringContainsString("must cite current candidate files", $deletedOnly["stdout"]);

        $result = $this->captureRun($command, [
            ...$this->argumentsFromTemplate($stage["next_action"], "changes_required", "docs/CHANGELOG.md"),
            "--format=json",
        ]);
        self::assertSame(0, $result["exit"], $result["stdout"]);
        self::assertSame("build", json_decode($result["stdout"], true, 512, JSON_THROW_ON_ERROR)["current_stage"]);
    }

    public function testTemplateCitationOfAFileNameWithACommaSurvivesSubmit(): void
    {
        $this->prepareSurgicalRun("PIPE-TEMPLATE-6", validation: ["true"], files: ["src"]);
        $command = new WorkflowPipelineCommand($this->root);
        self::assertSame(0, $this->captureRun($command, ["submit", "PIPE-TEMPLATE-6", "--outcome=completed"])["exit"]);
        file_put_contents($this->root . "/src/A,B.php", "<?php\n");
        file_put_contents($this->root . "/src/Foo.php", "<?php\nfinal class Foo { }\n");
        self::assertSame(0, $this->captureRun($command, ["submit", "PIPE-TEMPLATE-6", "--outcome=completed", "--context-id=ctx:build", "--auto-verify"])["exit"]);

        $stage = json_decode($this->captureRun($command, ["stage", "PIPE-TEMPLATE-6", "--format=json"])["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertStringEndsWith(' --artifact \'src/A,B.php\' --artifact \'src/Foo.php\'', $stage["next_action"]);

        $result = $this->captureRun($command, [...$this->argumentsFromTemplate($stage["next_action"], "pass"), "--format=json"]);
        self::assertSame(0, $result["exit"], $result["stdout"]);
        self::assertSame("verify", json_decode($result["stdout"], true, 512, JSON_THROW_ON_ERROR)["current_stage"]);
    }

    public function testCommaSeparatedArtifactListIsStillSplit(): void
    {
        $this->prepareSurgicalRun("PIPE-TEMPLATE-7", validation: ["true"], files: ["src"]);
        $command = new WorkflowPipelineCommand($this->root);
        self::assertSame(0, $this->captureRun($command, ["submit", "PIPE-TEMPLATE-7", "--outcome=completed"])["exit"]);
        file_put_contents($this->root . "/src/New.php", "<?php\n");
        file_put_contents($this->root . "/src/Foo.php", "<?php\nfinal class Foo { }\n");
        self::assertSame(0, $this->captureRun($command, ["submit", "PIPE-TEMPLATE-7", "--outcome=completed", "--context-id=ctx:build", "--auto-verify"])["exit"]);

        $result = $this->captureRun($command, ["submit", "PIPE-TEMPLATE-7", "--outcome=pass", "--context-id=ctx:review", "--artifact=src/Foo.php, src/New.php", "--format=json"]);
        self::assertSame(0, $result["exit"], $result["stdout"]);
    }

    public function testReviewStageTemplateAsksForACandidateFileWhenNoChangedFileIsKnown(): void
    {
        $this->prepareSurgicalRun("PIPE-TEMPLATE-4");
        $command = new WorkflowPipelineCommand($this->root);
        self::assertSame(0, $this->captureRun($command, ["submit", "PIPE-TEMPLATE-4", "--outcome=completed"])["exit"]);
        self::assertSame(0, $this->captureRun($command, ["submit", "PIPE-TEMPLATE-4", "--outcome=completed", "--context-id=ctx:build", "--auto-verify"])["exit"]);

        $stage = json_decode($this->captureRun($command, ["stage", "PIPE-TEMPLATE-4", "--format=json"])["stdout"], true, 512, JSON_THROW_ON_ERROR);

        self::assertSame([], $stage["expected_artifacts"]);
        self::assertStringEndsWith(' --artifact \'<candidate-file>\'', $stage["next_action"]);
    }

    public function testPipelineSubmitReviewPassWithExclusionReasonContainingComma(): void
    {
        $this->prepareSurgicalRun("PIPE-EXCLUDE-1", files: ["src/Foo.php", "docs/CHANGELOG.md"]);

        $command = new WorkflowPipelineCommand($this->root);

        // 1. Submit investigate -> advances to build
        $res1 = $this->captureRun($command, [
            "submit", "PIPE-EXCLUDE-1",
            "--outcome=completed",
            "--summary=Investigation complete.",
            "--format=json",
        ]);
        self::assertSame(0, $res1["exit"]);

        // Modify src/Foo.php and docs/CHANGELOG.md in candidate
        file_put_contents($this->root . "/src/Foo.php", "<?php\nfinal class Foo { public string \$val = '1'; }\n");
        file_put_contents($this->root . "/docs/CHANGELOG.md", "# Changelog\n- Item\n");
        exec("git -C " . escapeshellarg($this->root) . " add src/Foo.php docs/CHANGELOG.md");

        // 2. Submit build -> advances to review
        $res2 = $this->captureRun($command, [
            "submit", "PIPE-EXCLUDE-1",
            "--outcome=completed",
            "--summary=Updated Foo.php.",
            "--context-id=ctx:build-1", "--auto-verify",
            "--format=json",
        ]);
        self::assertSame(0, $res2["exit"]);

        // 3. Reviewer submits pass with --exclude-artifact having comma in justification
        $res3 = $this->captureRun($command, [
            "submit", "PIPE-EXCLUDE-1",
            "--outcome=pass",
            "--summary=Review pass with excluded changelog.",
            "--artifact=src/Foo.php",
            "--exclude-artifact=docs/CHANGELOG.md=docs only, no behavior change, verified safe",
            "--context-id=ctx:review-1",
            "--format=json",
        ]);
        self::assertSame(0, $res3["exit"], $res3["stdout"] . ' ' . $res3["stderr"]);
        $p3 = json_decode($res3["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame("verify", $p3["current_stage"]);
    }

    public function testPipelineRunCompletesDeterministicVerification(): void
    {
        $this->prepareSurgicalRun("PIPE-3");
        $command = new WorkflowPipelineCommand($this->root);

        // Advance through investigate and build
        $this->captureRun($command, ["submit", "PIPE-3", "--outcome=completed", "--summary=Done"]);
        $this->captureRun($command, ["submit", "PIPE-3", "--outcome=completed", "--summary=Done", "--context-id=ctx:build", "--auto-verify"]);

        // Review passes -> next is deterministic verify
        $this->captureRun($command, ["submit", "PIPE-3", "--outcome=pass", "--summary=Passed", "--context-id=ctx:review"]);

        // In verify stage, running pipeline run executes deterministic verify
        // Create valid evidence for verifier so verify passes
        $runRes = $this->captureRun($command, ["run", "PIPE-3", "--format=json"]);
        // If verifier needs full repository git tree, let us see how it behaves:
        $p = json_decode($runRes["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayHasKey("complete", $p);
    }

    public function testPipelineRunVerifiesAnExplicitLinkedCandidateWorkspace(): void
    {
        $this->prepareSurgicalRun("PIPE-WORKSPACE", ["test -f .agent-loop/candidate-marker"]);
        $workspace = $this->root . "-candidate";
        $git = "git -C " . escapeshellarg($this->root);
        exec("$git worktree add -q --detach " . escapeshellarg($workspace) . " " . escapeshellarg($this->baseCommit));
        try {
            self::assertFileExists($workspace . "/src/Foo.php");
            mkdir($workspace . "/.agent-loop", 0o775, true);
            file_put_contents($workspace . "/.agent-loop/candidate-marker", "candidate worktree\n");
            $command = new WorkflowPipelineCommand($this->root);

            $investigate = $this->captureRun($command, ["submit", "PIPE-WORKSPACE", "--outcome=completed"]);
            self::assertSame(0, $investigate["exit"], $investigate["stdout"]);
            // The linked checkout holds only an ignored validation fixture; explicitly submit the unchanged owner.
            $build = $this->captureRun($command, [
                "submit", "PIPE-WORKSPACE", "--outcome=completed", "--context-id=ctx:build-workspace", "--auto-verify",
                "--workspace", $workspace,
            ]);
            self::assertSame(0, $build["exit"], $build["stdout"]);
            $review = $this->captureRun($command, ["submit", "PIPE-WORKSPACE", "--outcome=pass", "--context-id=ctx:review-workspace"]);
            self::assertSame(0, $review["exit"], $review["stdout"]);

            $run = $this->captureRun($command, ["run", "PIPE-WORKSPACE", "--workspace", $workspace, "--format=json"]);
            self::assertSame(0, $run["exit"], $run["stdout"]);
            $payload = json_decode($run["stdout"], true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($payload["complete"]);
        } finally {
            exec("$git worktree remove --force " . escapeshellarg($workspace) . " 2>/dev/null");
            $this->rm($workspace);
        }
    }

    public function testPipelineSubmitAutoVerifyUsesExplicitLinkedCandidateWorkspace(): void
    {
        $this->prepareSurgicalRun("PIPE-WORKSPACE-SUBMIT", [
            "test -f .agent-loop/candidate-marker",
            "grep -q changed-candidate src/Foo.php",
        ]);
        $workspace = $this->root . "-candidate-submit";
        $git = "git -C " . escapeshellarg($this->root);
        exec("$git worktree add -q --detach " . escapeshellarg($workspace) . " " . escapeshellarg($this->baseCommit));
        try {
            mkdir($workspace . "/.agent-loop", 0o775, true);
            file_put_contents($workspace . "/.agent-loop/candidate-marker", "candidate worktree\n");
            file_put_contents($workspace . "/src/Foo.php", "<?php\nfinal class Foo {} // changed-candidate\n");
            $command = new WorkflowPipelineCommand($this->root);

            $this->captureRun($command, ["submit", "PIPE-WORKSPACE-SUBMIT", "--outcome=completed"]);
            $build = $this->captureRun($command, [
                "submit", "PIPE-WORKSPACE-SUBMIT", "--outcome=completed", "--context-id=ctx:build-workspace-submit", "--auto-verify",
                "--workspace", $workspace, "--format=json",
            ]);
            self::assertSame(0, $build["exit"], $build["stdout"]);
            $review = $this->captureRun($command, [
                "submit", "PIPE-WORKSPACE-SUBMIT", "--outcome=pass", "--context-id=ctx:review-workspace-submit",
                "--artifact", "src/Foo.php", "--auto-verify", "--workspace", $workspace, "--format=json",
            ]);

            self::assertSame(0, $review["exit"], $review["stdout"]);
            $payload = json_decode($review["stdout"], true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($payload["complete"]);
        } finally {
            exec("$git worktree remove --force " . escapeshellarg($workspace) . " 2>/dev/null");
            $this->rm($workspace);
        }
    }

    public function testPipelineCompletedStageInspection(): void
    {
        $this->prepareSurgicalRun("PIPE-4");
        $command = new WorkflowPipelineCommand($this->root);

        // Advance through all stages
        $this->captureRun($command, ["submit", "PIPE-4", "--outcome=completed", "--summary=Done"]);
        $this->captureRun($command, ["submit", "PIPE-4", "--outcome=completed", "--summary=Done", "--context-id=ctx:build", "--auto-verify"]);
        $this->captureRun($command, ["submit", "PIPE-4", "--outcome=pass", "--summary=Passed", "--context-id=ctx:review"]);
        $this->captureRun($command, ["run", "PIPE-4"]);

        // Now test stage and status on complete pipeline
        $stageRes = $this->captureRun($command, ["stage", "PIPE-4", "--format=json"]);
        self::assertSame(0, $stageRes["exit"]);
        $stage = json_decode($stageRes["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame("complete", $stage["status"]);

        $statusRes = $this->captureRun($command, ["status", "PIPE-4", "--format=json"]);
        self::assertSame(0, $statusRes["exit"]);
        $status = json_decode($statusRes["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($status["complete"]);
        self::assertSame("complete", $status["status"]);
        self::assertSame("agent-loop finish PIPE-4", $status["next_action"]);
    }

    public function testCommitAuthorityIsDeniedWhileThePipelineIsActiveAndUnknownOnceComplete(): void
    {
        $this->prepareSurgicalRun("PIPE-COMMIT");
        $command = new WorkflowPipelineCommand($this->root);
        $runId = (new ExecutionPlanStore($this->root))->load("PIPE-COMMIT")->runId;

        $active = $this->commitAuthority($command, "PIPE-COMMIT", "in_progress");
        self::assertSame([
            "status" => CommitAuthority::DENIED,
            "reason_code" => CommitAuthority::REASON_PIPELINE_OWNS_CANDIDATE,
            "reason" => CommitAuthority::activePipeline()->reason,
            "task_id" => "PIPE-COMMIT",
            "run_id" => $runId,
        ], $active);
        $text = $this->captureRun($command, ["status", "PIPE-COMMIT"]);
        self::assertSame(1, substr_count($text["stdout"], "Commits: "));
        self::assertStringContainsString("Commits: denied (pipeline_owns_candidate)", $text["stdout"]);

        // The stage prompt's commit rule comes from the same owner value.
        $stage = json_decode($this->captureRun($command, ["stage", "PIPE-COMMIT", "--format=json"])["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertStringContainsString(CommitAuthority::stageInstruction(false), $stage["prompt"]);

        $this->captureRun($command, ["submit", "PIPE-COMMIT", "--outcome=completed", "--summary=Done"]);
        $build = json_decode($this->captureRun($command, ["stage", "PIPE-COMMIT", "--format=json"])["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertStringContainsString(CommitAuthority::stageInstruction(true), $build["prompt"]);
        $this->captureRun($command, ["submit", "PIPE-COMMIT", "--outcome=completed", "--summary=Done", "--context-id=ctx:build", "--auto-verify"]);
        $this->captureRun($command, ["submit", "PIPE-COMMIT", "--outcome=pass", "--summary=Passed", "--context-id=ctx:review"]);
        $this->captureRun($command, ["run", "PIPE-COMMIT"]);

        $complete = $this->commitAuthority($command, "PIPE-COMMIT", "complete");
        self::assertSame(CommitAuthority::UNKNOWN, $complete["status"]);
        self::assertSame(CommitAuthority::REASON_NO_PIPELINE_RESTRICTION, $complete["reason_code"]);
        self::assertStringContainsString("not permission", $complete["reason"]);
        self::assertStringContainsString("Commits: unknown (no_pipeline_restriction)", $this->captureRun($command, ["status", "PIPE-COMMIT"])["stdout"]);

        // A completed pipeline whose candidate changes again reports candidate_changed, which stays denied.
        file_put_contents($this->root . "/src/Foo.php", "<?php\nfinal class Foo { public const int CHANGED_AFTER_COMPLETION = 1; }\n");
        self::assertSame(CommitAuthority::DENIED, $this->commitAuthority($command, "PIPE-COMMIT", "candidate_changed", ["--workspace", $this->root])["status"]);
    }

    public function testCommitAuthorityIsDeniedWhileThePipelineWaitsForAttention(): void
    {
        $this->prepareSurgicalRun("PIPE-COMMIT-ATT");
        $command = new WorkflowPipelineCommand($this->root);
        $this->captureRun($command, ["submit", "PIPE-COMMIT-ATT", "--outcome=needs_clarification", "--summary=Which behaviour is intended?"]);

        self::assertSame(CommitAuthority::DENIED, $this->commitAuthority($command, "PIPE-COMMIT-ATT", "waiting_for_attention")["status"]);
    }

    public function testOnATerminalThePendingDecisionIsTheLastThingAPipelineCommandPrints(): void
    {
        $this->prepareSurgicalRun("PIPE-LAST");
        $terminal = new WorkflowPipelineCommand($this->root, terminal: new WorkflowDecisionTerminalRenderer(80, 60, false));
        $fullCard = "agent-loop enter PIPE-LAST --details\n";

        // The transition that stops on Attention: its own rows first, then the decision.
        $submit = $this->captureRun($terminal, ["submit", "PIPE-LAST", "--outcome=needs_clarification", "--summary=Which behaviour is intended?"])["stdout"];
        self::assertStringStartsWith("[WAIT] Pipeline requires attention: ", $submit);
        self::assertStringEndsWith($fullCard, $submit);
        self::assertGreaterThan(strpos($submit, "\nResolve: "), strpos($submit, "\n\n? "), $submit);

        // Status: the status rows first, then the decision.
        $status = $this->captureRun($terminal, ["status", "PIPE-LAST"])["stdout"];
        self::assertStringStartsWith("agent-loop pipeline status PIPE-LAST\n", $status);
        self::assertStringEndsWith($fullCard, $status);
        self::assertGreaterThan(strpos($status, "\nNext: "), strpos($status, "\n\n? "), $status);
        self::assertSame(1, substr_count($status, "\n? "), "a card that fits the terminal says its question once");

        // Anywhere else the decision stays first (#1185) and the status rows follow it.
        $plain = $this->captureRun(new WorkflowPipelineCommand($this->root), ["status", "PIPE-LAST"])["stdout"];
        self::assertStringStartsWith("Decision: ", $plain);
        self::assertMatchesRegularExpression('/\nNext: agent-loop workflow attention PIPE-LAST --resolve \S+ --by <actor>\n$/', $plain);
        self::assertSame($plain, $this->captureRun(new WorkflowPipelineCommand($this->root, terminal: false), ["status", "PIPE-LAST"])["stdout"]);
    }

    public function testCommitAuthorityIsDeniedForAChangedCandidate(): void
    {
        $this->reviewStageAfterDeletingFooAndAddingNew("PIPE-COMMIT-DRIFT");
        file_put_contents($this->root . "/src/New.php", "<?php\nfinal class NewClass { public const int CHANGED = 1; }\n");
        $command = new WorkflowPipelineCommand($this->root);

        self::assertSame(CommitAuthority::DENIED, $this->commitAuthority($command, "PIPE-COMMIT-DRIFT", "candidate_changed", ["--workspace", $this->root])["status"]);
    }

    public function testPipelineTransitionJsonReportsTheSameCommitAuthorityAsStatus(): void
    {
        $this->prepareSurgicalRun("PIPE-COMMIT-RUN");
        $command = new WorkflowPipelineCommand($this->root);
        $runId = (new ExecutionPlanStore($this->root))->load("PIPE-COMMIT-RUN")->runId;

        $investigate = $this->transition($command, ["submit", "PIPE-COMMIT-RUN", "--outcome=completed", "--summary=Done"], "in_progress");
        self::assertSame(CommitAuthority::activePipeline()->toArray("PIPE-COMMIT-RUN", $runId), $investigate["commit_authority"]);
        self::assertSame($this->commitAuthority($command, "PIPE-COMMIT-RUN", "in_progress"), $investigate["commit_authority"], "submit and status agree");
        $this->transition($command, ["submit", "PIPE-COMMIT-RUN", "--outcome=completed", "--summary=Done", "--context-id=ctx:build", "--auto-verify"], "in_progress");
        $this->transition($command, ["submit", "PIPE-COMMIT-RUN", "--outcome=pass", "--summary=Passed", "--context-id=ctx:review"], "in_progress");

        $complete = $this->transition($command, ["run", "PIPE-COMMIT-RUN"], "complete");
        self::assertSame(CommitAuthority::forPipelineState("complete", false)->toArray("PIPE-COMMIT-RUN", $runId), $complete["commit_authority"]);
        self::assertSame($this->commitAuthority($command, "PIPE-COMMIT-RUN", "complete"), $complete["commit_authority"], "run and status agree");

        // A drifted candidate after completion stays denied in the transition view too.
        file_put_contents($this->root . "/src/Foo.php", "<?php\nfinal class Foo { public const int CHANGED_AFTER_COMPLETION = 1; }\n");
        $drift = $this->transition($command, ["run", "PIPE-COMMIT-RUN", "--workspace", $this->root], "candidate_changed", null);
        self::assertSame(CommitAuthority::forPipelineState("candidate_changed", false)->toArray("PIPE-COMMIT-RUN", $runId), $drift["commit_authority"]);
        self::assertSame(CommitAuthority::DENIED, $drift["commit_authority"]["status"]);

        // The text output carries no commit line of its own.
        $this->prepareSurgicalRun("PIPE-COMMIT-TEXT");
        $text = $this->captureRun($command, ["submit", "PIPE-COMMIT-TEXT", "--outcome=completed", "--summary=Done"]);
        self::assertStringNotContainsString("Commits:", $text["stdout"]);
    }

    public function testTheContextGitActionsLineFollowsThePipelineCommitAuthority(): void
    {
        $this->prepareSurgicalRun("PIPE-COMMIT-CTX");
        file_put_contents($this->root . "/.agent-loop/init.json", json_encode(["git_actions" => ["commit" => "permitted"]], JSON_THROW_ON_ERROR));
        $command = new WorkflowPipelineCommand($this->root);
        $gitActions = function (): string {
            $lines = (new WorkflowContextCommand($this->root))->build("PIPE-COMMIT-CTX", 120, 12000)["lines"];
            $matching = array_values(array_filter($lines, static fn (string $line): bool => str_starts_with(ltrim($line), "Git actions: ")));
            self::assertCount(1, $matching);

            return $matching[0];
        };

        self::assertSame(CommitAuthority::DENIED, $this->commitAuthority($command, "PIPE-COMMIT-CTX", "in_progress")["status"]);
        $active = $gitActions();
        self::assertStringContainsString("commit denied by the active pipeline (pipeline_owns_candidate; project: permitted);", $active);
        self::assertStringNotContainsString("Commit permitted lets agents commit", $active, "An active pipeline withholds the standing commit permission.");
        self::assertStringContainsString("Project policy grants no execution authority;", $active);

        $this->captureRun($command, ["submit", "PIPE-COMMIT-CTX", "--outcome=completed", "--summary=Done"]);
        $this->captureRun($command, ["submit", "PIPE-COMMIT-CTX", "--outcome=completed", "--summary=Done", "--context-id=ctx:build", "--auto-verify"]);
        $this->captureRun($command, ["submit", "PIPE-COMMIT-CTX", "--outcome=pass", "--summary=Passed", "--context-id=ctx:review"]);
        $this->captureRun($command, ["run", "PIPE-COMMIT-CTX"]);

        self::assertSame(CommitAuthority::REASON_NO_PIPELINE_RESTRICTION, $this->commitAuthority($command, "PIPE-COMMIT-CTX", "complete")["reason_code"]);
        $complete = $gitActions();
        self::assertStringContainsString("commit permitted (init.json);", $complete);
        self::assertStringContainsString("Commit permitted lets agents commit finished work without asking;", $complete);

        // An edit after completion, before finish: pipeline status denies commits, and so does the line.
        file_put_contents($this->root . "/src/Foo.php", "<?php\nfinal class Foo { public const int CHANGED_AFTER_COMPLETION = 1; }\n");
        self::assertSame(CommitAuthority::DENIED, $this->commitAuthority($command, "PIPE-COMMIT-CTX", "candidate_changed", ["--workspace", $this->root])["status"]);
        $changed = $gitActions();
        self::assertStringContainsString("commit denied by the active pipeline (pipeline_owns_candidate; project: permitted);", $changed);
        self::assertStringNotContainsString("Commit permitted lets agents commit", $changed);
    }

    public function testPipelineTransitionJsonDeniesCommitsWhileWaitingForAttention(): void
    {
        $this->prepareSurgicalRun("PIPE-COMMIT-RUN-ATT");
        $command = new WorkflowPipelineCommand($this->root);

        $waiting = $this->transition($command, ["submit", "PIPE-COMMIT-RUN-ATT", "--outcome=needs_clarification", "--summary=Which behaviour is intended?"], "waiting_for_attention", 1);
        self::assertSame(CommitAuthority::DENIED, $waiting["commit_authority"]["status"]);
        self::assertSame(CommitAuthority::REASON_PIPELINE_OWNS_CANDIDATE, $waiting["commit_authority"]["reason_code"]);
    }

    /**
     * @param list<string> $argv
     * @return array<string, mixed>
     */
    private function transition(WorkflowPipelineCommand $command, array $argv, string $expectedStatus, ?int $expectedExit = 0): array
    {
        $res = $this->captureRun($command, [...$argv, "--format=json"]);
        if ($expectedExit !== null) {
            self::assertSame($expectedExit, $res["exit"], $res["stdout"]);
        }
        $payload = json_decode($res["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame("pipeline", $payload["command"]);
        self::assertSame($expectedStatus, $payload["status"]);
        self::assertIsArray($payload["commit_authority"]);

        return $payload;
    }

    public function testPipelineStatusWithCommitAuthorityStaysReadOnly(): void
    {
        $this->prepareSurgicalRun("PIPE-COMMIT-RO");
        $command = new WorkflowPipelineCommand($this->root);
        $before = $this->agentLoopFiles();
        $this->captureRun($command, ["status", "PIPE-COMMIT-RO", "--format=json"]);
        $this->captureRun($command, ["status", "PIPE-COMMIT-RO"]);

        self::assertSame($before, $this->agentLoopFiles());
    }

    public function testStatusAllListsEveryTaskReadOnlyAndAgreesWithTheTaskView(): void
    {
        $command = new WorkflowPipelineCommand($this->root);
        // ALL-A: active pipeline, with a historical Run directory that must not be listed.
        $this->prepareSurgicalRun("ALL-A");
        $current = (new ExecutionPlanStore($this->root))->load("ALL-A")->runId;
        $history = $this->root . "/.agent-loop/runs/.history/ALL-A/run-old";
        mkdir($history, 0777, true);
        file_put_contents($history . "/run.json", "{}");
        // ALL-B: waiting for an Attention.
        $this->prepareSurgicalRun("ALL-B");
        $this->captureRun($command, ["submit", "ALL-B", "--outcome=needs_clarification", "--summary=Which behaviour?"]);
        // ALL-C: approved, never entered, so no Run and no plan.
        ob_start();
        (new WorkflowPlanCommand($this->root))->run(["ALL-C", "--by", "lars", "--file", "src/Foo.php", "--goal", "No plan yet.", "--validation", "true", "--base-commit", $this->baseCommit]);
        (new WorkflowApproveCommand($this->root))->run(["ALL-C", "--revision", "1", "--by", "lars"]);
        ob_end_clean();
        // ALL-D: unreadable execution state next to valid ones.
        $this->prepareSurgicalRun("ALL-D");
        $runIdOfAllD = (new ExecutionPlanStore($this->root))->load("ALL-D")->runId;
        $this->captureRun($command, ["status", "ALL-D", "--format=json"]);
        file_put_contents($this->root . "/.agent-loop/runs/ALL-D/execution-state.json", "{not json");
        self::assertFileExists($this->root . "/.agent-loop/runs/ALL-D/execution-state.json");

        $before = $this->agentLoopFiles();
        $json = $this->captureRun($command, ["status", "--all", "--format=json"]);
        $text = $this->captureRun($command, ["status", "--all"]);
        self::assertSame($before, $this->agentLoopFiles(), "pipeline status --all must not write anything");
        self::assertFileDoesNotExist($this->root . "/.agent-loop/runs/ALL-C/execution-plan.json");

        self::assertSame(0, $json["exit"], $json["stdout"]);
        $payload = json_decode($json["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame("project", $payload["scope"]);
        self::assertSame("unknown", $payload["workspace_attribution"]);
        self::assertArrayNotHasKey("commit_authority", $payload, "no project-wide verdict");
        $byTask = array_column($payload["pipelines"], null, "task_id");
        self::assertSame(["ALL-A", "ALL-B", "ALL-C", "ALL-D"], array_keys($byTask));
        self::assertSame(array_keys($byTask), array_column($payload["pipelines"], "task_id"), "sorted by task id");

        self::assertSame($current, $byTask["ALL-A"]["run_id"], "only the current Run is listed");
        self::assertSame(["in_progress", CommitAuthority::DENIED, CommitAuthority::REASON_PIPELINE_OWNS_CANDIDATE], $this->entry($byTask["ALL-A"]));
        self::assertSame(["waiting_for_attention", CommitAuthority::DENIED, CommitAuthority::REASON_PIPELINE_OWNS_CANDIDATE], $this->entry($byTask["ALL-B"]));
        self::assertNull($byTask["ALL-C"]["run_id"]);
        self::assertSame(["selected", CommitAuthority::UNKNOWN, CommitAuthority::REASON_NO_ACTIVE_PIPELINE], $this->entry($byTask["ALL-C"]));
        self::assertSame(["unreadable", CommitAuthority::UNKNOWN, CommitAuthority::REASON_PIPELINE_STATE_UNREADABLE], $this->entry($byTask["ALL-D"]));
        self::assertSame($runIdOfAllD, $byTask["ALL-D"]["run_id"], "an unreadable pipeline still names its Run");

        foreach (["ALL-A", "ALL-B"] as $taskId) {
            $taskView = json_decode($this->captureRun($command, ["status", $taskId, "--format=json"])["stdout"], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame($taskView["commit_authority"], $byTask[$taskId]["commit_authority"], $taskId . ": task and project views agree");
        }

        self::assertSame(0, $text["exit"]);
        $lines = array_values(array_filter(explode("\n", $text["stdout"]), static fn (string $line): bool => str_starts_with($line, "ALL-")));
        self::assertSame([
            "ALL-A: in_progress, commits denied (pipeline_owns_candidate)",
            "ALL-B: waiting_for_attention, commits denied (pipeline_owns_candidate)",
            "ALL-C: selected, commits unknown (no_active_pipeline)",
            "ALL-D: unreadable, commits unknown (pipeline_state_unreadable)",
        ], $lines);
    }

    /** #1481: a Run whose execution plan or state is missing is reported, not prepared, by the task view. */
    public function testPipelineStatusDoesNotPrepareAMissingPlanOrState(): void
    {
        $command = new WorkflowPipelineCommand($this->root);
        $this->prepareSurgicalRun("RO-STATE");
        unlink($this->root . "/.agent-loop/runs/RO-STATE/execution-state.json");
        $this->prepareSurgicalRun("RO-PLAN");
        unlink($this->root . "/.agent-loop/runs/RO-PLAN/execution-state.json");
        unlink($this->root . "/.agent-loop/runs/RO-PLAN/execution-plan.json");

        $expected = [
            "RO-STATE" => ["not_started", CommitAuthority::DENIED],
            "RO-PLAN" => ["missing_plan", CommitAuthority::UNKNOWN],
        ];
        foreach ($expected as $taskId => [$pipelineState, $authority]) {
            $before = $this->agentLoopFiles();
            $json = $this->captureRun($command, ["status", $taskId, "--format=json"]);
            $text = $this->captureRun($command, ["status", $taskId]);
            self::assertSame($before, $this->agentLoopFiles(), $taskId . ": pipeline status must not write anything");

            self::assertSame(0, $json["exit"], $json["stdout"]);
            $payload = json_decode($json["stdout"], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame("not_prepared", $payload["status"]);
            self::assertSame($pipelineState, $payload["pipeline_state"]);
            self::assertSame($authority, $payload["commit_authority"]["status"]);
            self::assertSame("agent-loop pipeline stage " . $taskId, $payload["next_action"]);
            $all = json_decode($this->captureRun($command, ["status", "--all", "--format=json"])["stdout"], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(array_column($all["pipelines"], null, "task_id")[$taskId]["commit_authority"], $payload["commit_authority"], $taskId . ": task and project views agree");
            self::assertSame(0, $text["exit"]);
            self::assertStringContainsString("Status: not_prepared", $text["stdout"]);
        }
    }

    /** #1481: the lifecycle states --all must classify without writing, pinned by real task fixtures. */
    public function testStatusAllClassifiesEndedSupersededPlanlessAndRejectedTasks(): void
    {
        $command = new WorkflowPipelineCommand($this->root);
        // ALL-RETIRED: the Run was retired.
        $this->prepareSurgicalRun("ALL-RETIRED");
        ob_start();
        (new WorkflowRetireCommand($this->root))->run(["ALL-RETIRED", "--status", "abandoned", "--reason", "Obsolete.", "--by", "lars"]);
        ob_end_clean();
        // ALL-NEWER: revision 2 is approved but not entered; the Run still belongs to revision 1.
        $this->prepareSurgicalRun("ALL-NEWER");
        $this->supersede("ALL-NEWER");
        ob_start();
        (new WorkflowApproveCommand($this->root))->run(["ALL-NEWER", "--revision", "2", "--by", "lars"]);
        ob_end_clean();
        // ALL-NOPLAN: the Run exists, its execution plan was deleted.
        $this->prepareSurgicalRun("ALL-NOPLAN");
        unlink($this->root . "/.agent-loop/runs/ALL-NOPLAN/execution-state.json");
        unlink($this->root . "/.agent-loop/runs/ALL-NOPLAN/execution-plan.json");
        // ALL-REJECTED: revision 2 was rejected; the Run still belongs to revision 1.
        $this->prepareSurgicalRun("ALL-REJECTED");
        $this->supersede("ALL-REJECTED");
        ob_start();
        (new WorkflowRejectCommand($this->root))->run(["ALL-REJECTED", "--revision", "2", "--by", "lars", "--reason", "Not this way."]);
        ob_end_clean();

        $before = $this->agentLoopFiles();
        $json = $this->captureRun($command, ["status", "--all", "--format=json"]);
        self::assertSame($before, $this->agentLoopFiles(), "pipeline status --all must not write anything");
        self::assertSame(0, $json["exit"], $json["stdout"]);
        $byTask = array_column(json_decode($json["stdout"], true, 512, JSON_THROW_ON_ERROR)["pipelines"], null, "task_id");

        // An ended Run has no active pipeline; a plan left by another revision, or a Run without one, is unknown
        // state, which is never permission.
        self::assertSame(["in_progress", CommitAuthority::UNKNOWN, CommitAuthority::REASON_NO_ACTIVE_PIPELINE], $this->entry($byTask["ALL-RETIRED"]));
        self::assertSame(["stale_plan", CommitAuthority::UNKNOWN, CommitAuthority::REASON_PIPELINE_STATE_UNREADABLE], $this->entry($byTask["ALL-NEWER"]));
        self::assertSame(["missing_plan", CommitAuthority::UNKNOWN, CommitAuthority::REASON_PIPELINE_STATE_UNREADABLE], $this->entry($byTask["ALL-NOPLAN"]));
        self::assertSame(["stale_plan", CommitAuthority::UNKNOWN, CommitAuthority::REASON_PIPELINE_STATE_UNREADABLE], $this->entry($byTask["ALL-REJECTED"]));
        self::assertFileDoesNotExist($this->root . "/.agent-loop/runs/ALL-NOPLAN/execution-plan.json");
    }

    public function testStatusAllReportsACompletedPipelineLikeTheTaskView(): void
    {
        $this->prepareSurgicalRun("ALL-DONE");
        $command = new WorkflowPipelineCommand($this->root);
        $this->captureRun($command, ["submit", "ALL-DONE", "--outcome=completed", "--summary=Done"]);
        $this->captureRun($command, ["submit", "ALL-DONE", "--outcome=completed", "--summary=Done", "--context-id=ctx:build", "--auto-verify"]);
        $this->captureRun($command, ["submit", "ALL-DONE", "--outcome=pass", "--summary=Passed", "--context-id=ctx:review"]);
        $this->captureRun($command, ["run", "ALL-DONE"]);

        $payload = json_decode($this->captureRun($command, ["status", "--all", "--format=json"])["stdout"], true, 512, JSON_THROW_ON_ERROR);
        $entry = array_column($payload["pipelines"], null, "task_id")["ALL-DONE"];
        self::assertSame(["complete", CommitAuthority::UNKNOWN, CommitAuthority::REASON_NO_PIPELINE_RESTRICTION], $this->entry($entry));
        $taskView = json_decode($this->captureRun($command, ["status", "ALL-DONE", "--format=json"])["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($taskView["commit_authority"], $entry["commit_authority"]);

        // A completed candidate changed afterwards in the owner checkout: both views report candidate_changed, denied.
        file_put_contents($this->root . "/src/Foo.php", "<?php\nfinal class Foo { public const int EDITED_AFTER_COMPLETION = 1; }\n");
        $before = $this->agentLoopFiles();
        $payload = json_decode($this->captureRun($command, ["status", "--all", "--format=json"])["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($before, $this->agentLoopFiles(), "the drift comparison must not write anything");
        $entry = array_column($payload["pipelines"], null, "task_id")["ALL-DONE"];
        self::assertSame(["candidate_changed", CommitAuthority::DENIED, CommitAuthority::REASON_PIPELINE_OWNS_CANDIDATE], $this->entry($entry));
        $taskView = json_decode($this->captureRun($command, ["status", "ALL-DONE", "--format=json"])["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame("candidate_changed", $taskView["status"]);
        self::assertSame($taskView["commit_authority"], $entry["commit_authority"]);
    }

    public function testStatusAllRefusesWorkspaceScopingAndAnUnreadableTaskList(): void
    {
        $this->prepareSurgicalRun("ALL-REFUSE");
        $command = new WorkflowPipelineCommand($this->root);
        $scoped = $this->captureRun($command, ["status", "--all", "--workspace", $this->root, "--format=json"]);
        self::assertSame(1, $scoped["exit"]);
        self::assertStringContainsString("not scoped to a workspace", $scoped["stdout"]);

        $contracts = $this->root . "/.agent-loop/contracts";
        rename($contracts, $contracts . ".real");
        symlink($contracts . ".real", $contracts);
        $unreadable = $this->captureRun($command, ["status", "--all", "--format=json"]);
        self::assertSame(1, $unreadable["exit"], "an unreadable task list must not read as no pipelines");
        self::assertSame("error", json_decode($unreadable["stdout"], true, 512, JSON_THROW_ON_ERROR)["status"]);
        unlink($contracts);
        rename($contracts . ".real", $contracts);
    }

    public function testCommitAuthorityPolicyPrecedenceIsDeterministic(): void
    {
        // A complete pipeline reads the same whether or not its Run ended, so a closed Run agrees in both views.
        self::assertSame(CommitAuthority::REASON_NO_PIPELINE_RESTRICTION, CommitAuthority::forPipelineState("complete", true)->reasonCode);
        self::assertSame(CommitAuthority::REASON_NO_PIPELINE_RESTRICTION, CommitAuthority::forPipelineState("complete", false)->reasonCode);
        // An ended Run whose pipeline stopped midway has no active pipeline.
        self::assertSame(CommitAuthority::REASON_NO_ACTIVE_PIPELINE, CommitAuthority::forPipelineState("in_progress", true)->reasonCode);
        foreach (["not_started", "in_progress", "waiting_for_attention", "candidate_changed"] as $state) {
            self::assertSame(CommitAuthority::DENIED, CommitAuthority::forPipelineState($state, false)->status, $state);
        }
        foreach (["none", "selected"] as $state) {
            self::assertSame(CommitAuthority::REASON_NO_ACTIVE_PIPELINE, CommitAuthority::forPipelineState($state, false)->reasonCode, $state);
        }
        // A stale or missing plan may still own an uncommitted candidate: unreadable while the Run is open,
        // confirmed absence only once it ended.
        foreach (["stale_plan", "missing_plan"] as $state) {
            self::assertSame(CommitAuthority::REASON_PIPELINE_STATE_UNREADABLE, CommitAuthority::forPipelineState($state, false)->reasonCode, $state);
            self::assertSame(CommitAuthority::REASON_NO_ACTIVE_PIPELINE, CommitAuthority::forPipelineState($state, true)->reasonCode, $state);
        }
        // Anything not recognised, including a state that could not be read, is never reported as absence.
        foreach (["unreadable", "stale_state", "some_future_state"] as $state) {
            self::assertSame(CommitAuthority::REASON_PIPELINE_STATE_UNREADABLE, CommitAuthority::forPipelineState($state, false)->reasonCode, $state);
        }
    }

    /**
     * #1724: a remote acceptance publication narrows only an in-progress, open Run; every other state keeps its value,
     * and only the publication carries the base and candidate.
     */
    public function testARemoteAcceptancePublicationChangesOnlyTheInProgressAuthority(): void
    {
        $publication = ['base_commit' => str_repeat('a', 40), 'candidate_revision' => 'git-tree-v1:' . str_repeat('a', 40) . ':' . str_repeat('b', 40)];
        $published = CommitAuthority::forPipelineState("in_progress", false, $publication)->toArray("VER-1", "run:1");

        self::assertSame([CommitAuthority::PUBLISH_CANDIDATE_ONLY, CommitAuthority::REASON_REMOTE_ACCEPTANCE_PUBLICATION], [$published["status"], $published["reason_code"]]);
        self::assertSame($publication, array_intersect_key($published, $publication));
        self::assertStringContainsString("commit exactly the candidate tree with the base " . $publication["base_commit"] . " as its parent", $published["reason"]);
        foreach (["complete", "not_started", "waiting_for_attention", "candidate_changed", "none", "selected", "stale_plan", "unreadable"] as $state) {
            foreach ([false, true] as $runEnded) {
                self::assertSame(
                    CommitAuthority::forPipelineState($state, $runEnded)->toArray("VER-1", "run:1"),
                    CommitAuthority::forPipelineState($state, $runEnded, $publication)->toArray("VER-1", "run:1"),
                    $state,
                );
            }
        }
        self::assertSame(CommitAuthority::REASON_NO_ACTIVE_PIPELINE, CommitAuthority::forPipelineState("in_progress", true, $publication)->reasonCode, "an ended Run publishes nothing");
        self::assertArrayNotHasKey("base_commit", CommitAuthority::forPipelineState("in_progress", false)->toArray("VER-1", "run:1"));
    }

    /**
     * @param array<string, mixed> $entry
     * @return list<mixed>
     */
    private function entry(array $entry): array
    {
        self::assertIsArray($entry["commit_authority"]);

        return [$entry["pipeline_state"], $entry["commit_authority"]["status"], $entry["commit_authority"]["reason_code"]];
    }

    /**
     * @param list<string> $extra
     * @return array<string, mixed>
     */
    private function commitAuthority(WorkflowPipelineCommand $command, string $taskId, string $expectedStatus, array $extra = []): array
    {
        $res = $this->captureRun($command, ["status", $taskId, ...$extra, "--format=json"]);
        self::assertSame(0, $res["exit"], $res["stdout"]);
        $status = json_decode($res["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($expectedStatus, $status["status"]);
        self::assertIsArray($status["commit_authority"]);

        return $status["commit_authority"];
    }

    /** @return array<string, string> relative path => content hash below .agent-loop */
    private function agentLoopFiles(): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root . "/.agent-loop", RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            $files[substr((string) $file, strlen($this->root))] = (string) hash_file("sha256", (string) $file);
        }
        ksort($files);

        return $files;
    }

    public function testPipelineSubmitRejectsInvalidOutcome(): void
    {
        $this->prepareSurgicalRun("PIPE-5");
        $command = new WorkflowPipelineCommand($this->root);

        $res = $this->captureRun($command, ["submit", "PIPE-5", "--outcome=invalid_outcome", "--format=json"]);
        self::assertSame(1, $res["exit"]);
        $payload = json_decode($res["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame("error", $payload["status"]);
        self::assertStringContainsString("Invalid outcome", $payload["message"]);
    }

    /**
     * @param list<string> $args
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function captureRun(WorkflowPipelineCommand $command, array $args): array
    {
        $level = ob_get_level();
        ob_start();
        $stderrStream = fopen("php://memory", "r+");
        $prevStderr = ini_get("error_log");
        try {
            $exit = $command->run($args);
            $stdout = (string) ob_get_clean();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        // Catch any output from stderr if captured or mock
        return ["exit" => $exit, "stdout" => $stdout, "stderr" => $stdout];
    }

    /**
     * Drive a surgical Run to its review stage with one deleted and one added scoped file.
     *
     * @return array<string, mixed>
     */
    private function reviewStageAfterDeletingFooAndAddingNew(string $taskId): array
    {
        $this->prepareSurgicalRun($taskId, validation: ["true"], files: ["src"]);
        $command = new WorkflowPipelineCommand($this->root);
        self::assertSame(0, $this->captureRun($command, ["submit", $taskId, "--outcome=completed"])["exit"]);
        unlink($this->root . "/src/Foo.php");
        file_put_contents($this->root . "/src/New.php", "<?php\nfinal class NewClass {}\n");
        $build = $this->captureRun($command, ["submit", $taskId, "--outcome=completed", "--context-id=ctx:build", "--auto-verify", "--format=json"]);
        self::assertSame(0, $build["exit"], $build["stdout"]);

        $stage = json_decode($this->captureRun($command, ["stage", $taskId, "--format=json"])["stdout"], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame("review", $stage["stage_id"]);

        return $stage;
    }

    /**
     * Fill the template's placeholders the way a host would and split it like a shell.
     *
     * @return list<string>
     */
    private function argumentsFromTemplate(string $template, string $outcome, string $candidateFile = "<candidate-file>"): array
    {
        self::assertStringStartsWith("agent-loop pipeline submit ", $template);
        $filled = strtr(substr($template, strlen("agent-loop pipeline ")), [
            "<pass|changes_required>" => $outcome,
            "<summary>" => "Reviewed the complete diff.",
            "<host-context-id>" => "ctx:review",
            "<candidate-file>" => $candidateFile,
        ]);
        self::assertStringNotContainsString("<", $filled, "Every placeholder of the template must be one this test fills.");
        preg_match_all('/"([^"]*)"|\'([^\']*)\'|(\S+)/', $filled, $matches, PREG_SET_ORDER);

        return array_map(static fn (array $match): string => $match[count($match) - 1], $matches);
    }

    /**
     * @param list<string> $validation
     * @param list<string> $files
     * @param list<string> $preReview
     */
    private function prepareSurgicalRun(string $taskId, array $validation = ["php -l src/Foo.php"], array $files = ["src/Foo.php"], array $preReview = []): void
    {
        ob_start();
        (new WorkflowPlanCommand($this->root))->run([
            $taskId,
            ...array_merge(...array_map(static fn (string $command): array => ["--pre-review-validation", $command], $preReview)),
            "--by", "lars",
            ...array_merge(...array_map(static fn (string $f): array => ["--file", $f], $files)),
            "--goal", "Pipeline execution test.",
            ...array_merge(...array_map(static fn (string $command): array => ["--validation", $command], $validation)),
            "--base-commit", $this->baseCommit,
        ]);
        $revision = (new TaskContractStore($this->root))->load($taskId)->revision;
        (new WorkflowApproveCommand($this->root))->run([$taskId, '--revision', (string) $revision, '--by', 'lars']);
        (new WorkflowExecutionProfileCommand($this->root))->run([$taskId, "--profile", "surgical", "--by", "lars"]);
        ob_end_clean();

        ob_start();
        (new HostFrontDoorCommand(
            $this->root,
        ))->run("enter", [$taskId, "--format=json"]);
        ob_end_clean();
    }

    private function supersede(string $taskId): void
    {
        ob_start();
        (new WorkflowPlanCommand($this->root))->run([
            $taskId, "--by", "lars", "--supersede", "--file", "src/Foo.php", "--file", "src/Bar.php",
            "--goal", "Pipeline execution test.", "--validation", "php -l src/Foo.php", "--base-commit", $this->baseCommit,
        ]);
        ob_end_clean();
    }

    private function rm(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
