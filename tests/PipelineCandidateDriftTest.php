<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLearning\RunLearningDecision;
use voku\AgentLearning\RunLearningDecisionStore;
use voku\AgentLoop\Execution\CandidateWorkspaceIdentity;
use voku\AgentLoop\Execution\CommitAuthority;
use voku\AgentLoop\Execution\ExecutionEvidenceKind;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionState;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\StageCandidateObservation;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;
use voku\AgentLoop\Workflow\ImplementationSnapshot;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowContextCommand;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionService;
use voku\AgentLoop\Workflow\WorkflowLearningRoot;
use voku\AgentLoop\Workflow\WorkflowCloseReadinessInspector;
use voku\AgentLoop\Workflow\WorkflowPipelineCommand;
use voku\AgentSession\SessionStore;

/**
 * A governed candidate that changes after its fresh-context reviews passed must
 * never carry those reviews over: the close gate and the pipeline commands
 * route to `pipeline recover`, which reopens build and makes the reviews stale,
 * both after completion and while the Run waits at verify (#1198).
 */
final class PipelineCandidateDriftTest extends TestCase
{
    private const string WRITE_FOREIGN = "php -r \"file_put_contents('foreign.txt', 'written by another task' . PHP_EOL);\"";
    private const string APPEND_TO_CANDIDATE = "php -r \"file_put_contents('src/Foo.php', PHP_EOL, FILE_APPEND);\"";
    private const string WRITE_SENTINEL = "php -r \"file_put_contents('sentinel.txt', 'ran');\"";

    private VerifyStageRunFixture $run;

    protected function setUp(): void
    {
        $this->run = new VerifyStageRunFixture();
        $this->run->reachVerifyWith("<?php\nfinal class Foo { public const int VALUE = 1; }\n");
    }

    protected function tearDown(): void
    {
        $this->run->remove();
    }

    public function testAnEditAtVerifyAfterReviewsPassedRoutesToRecoveryAndReopensBuild(): void
    {
        $reviewed = $this->state()->candidateRevision;
        self::assertSame('verify', $this->state()->currentStageId);
        file_put_contents($this->run->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 2; }\n");
        $changed = $this->candidate($this->run->workspace);
        self::assertNotSame($reviewed, $changed);

        [, $status] = $this->pipeline(['status', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame('candidate_changed', $status['status']);
        self::assertSame($changed, $status['workspace_candidate']);
        self::assertSame('agent-loop pipeline recover VER-1 --candidate ' . $changed . ' --workspace ' . escapeshellarg($this->run->workspace), $status['next_action']);

        [, $run] = $this->pipeline(['run', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame($status['next_action'], $run['next_action'], 'pipeline run must not dead-end at verify.');
        self::assertSame('candidate_changed', $run['status'], 'pipeline run reports the drift in JSON, not only as text.');
        self::assertSame($changed, $run['workspace_candidate']);
        self::assertSame('verify', $this->state()->currentStageId, 'Routing alone never changes execution state.');

        $historyBefore = $this->state()->toArray()['history'];
        [$exit, $recovered] = $this->pipeline(['recover', 'VER-1', '--candidate', $changed, '--workspace=' . $this->run->workspace]);
        self::assertSame(0, $exit, json_encode($recovered, JSON_THROW_ON_ERROR));
        self::assertSame('build', $recovered['current_stage']);
        // #1481: recover JSON carries the same commit_authority as status for the reopened build stage.
        self::assertSame(CommitAuthority::DENIED, $recovered['commit_authority']['status']);
        self::assertSame(CommitAuthority::REASON_PIPELINE_OWNS_CANDIDATE, $recovered['commit_authority']['reason_code']);
        [$reopenedExit, $reopened] = $this->pipeline(['status', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame(0, $reopenedExit, json_encode($reopened, JSON_THROW_ON_ERROR));
        self::assertSame($reopened['commit_authority'], $recovered['commit_authority']);

        $after = $this->state();
        self::assertSame($historyBefore, $after->toArray()['history'], 'Earlier results stay immutable history.');
        self::assertCount(1, $after->recoveryHistory);
        self::assertSame($reviewed, $after->recoveryHistory[0]['previous_candidate_revision']);
        self::assertSame($changed, $after->recoveryHistory[0]['observed_candidate_revision']);
        self::assertSame(count($historyBefore), $after->recoveryHistory[0]['history_count']);

        [$exit, $again] = $this->pipeline(['recover', 'VER-1', '--candidate', $changed, '--workspace=' . $this->run->workspace]);
        self::assertSame(0, $exit);
        self::assertSame('build', $again['current_stage']);
        self::assertCount(1, $this->state()->recoveryHistory, 'Repeating the same recovery is idempotent.');

        $failure = $this->closeFailure();
        self::assertSame('execution_review', $failure['gate']);
        self::assertStringContainsString('incomplete at stage build', $failure['detail']);
    }

    public function testAnEditAfterThePipelineCompletedBlocksCloseWithTheRecoveryCommand(): void
    {
        $gateway = new ExecutionGateway($this->run->root);
        self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $this->run->workspace)->complete());
        $reviewed = $this->state()->candidateRevision;
        $this->copyWorkspaceSourceIntoRoot();
        self::assertNull($gateway->candidateDrift('VER-1'), 'The owner checkout holds the reviewed candidate.');
        self::assertNull($this->pendingFailure());

        file_put_contents($this->run->root . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 3; }\n");
        $changed = $this->candidate($this->run->root);

        $failure = $this->closeFailure();
        self::assertSame('execution_review', $failure['gate']);
        self::assertStringContainsString('the workspace holds candidate ' . $changed . ', not the reviewed candidate ' . $reviewed, $failure['detail']);
        self::assertStringContainsString('agent-loop pipeline recover VER-1 --candidate ' . $changed, $failure['detail']);
        self::assertSame($failure['detail'], $this->pendingFailure(), 'workflow status blocks with the same reason as close.');

        [, $run] = $this->pipeline(['run', 'VER-1']);
        self::assertSame('agent-loop pipeline recover VER-1 --candidate ' . $changed, $run['next_action']);
        self::assertTrue($run['complete'], 'Routing reports the drift without reopening the pipeline.');

        [$exit, $recovered] = $this->pipeline(['recover', 'VER-1', '--candidate', $changed]);
        self::assertSame(0, $exit, json_encode($recovered, JSON_THROW_ON_ERROR));
        self::assertSame('build', $recovered['current_stage']);
        self::assertStringContainsString('incomplete at stage build', $this->closeFailure()['detail']);
    }

    public function testASquashMergeNextToOtherWorkNamesTheReviewedTreeInsteadOfRecovery(): void
    {
        $gateway = new ExecutionGateway($this->run->root);
        self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $this->run->workspace)->complete());
        $reviewed = $this->state()->candidateRevision;
        $reviewedSource = (string) file_get_contents($this->run->workspace . '/src/Foo.php');

        // Main takes the reviewed change plus another task's committed line in the same file (#1237).
        file_put_contents($this->run->root . '/src/Foo.php', $reviewedSource . "// another task\n");
        $this->run->git($this->run->root, 'add', 'src/Foo.php');
        $this->run->git($this->run->root, 'commit', '-qm', 'squash merge next to other work');

        [$kind, $commit] = $gateway->observeCandidateDrift('VER-1');
        self::assertSame('merged_with_other_work', $kind);
        self::assertIsString($commit);
        self::assertSame(explode(':', $reviewed)[2], $this->run->git($this->run->root, 'rev-parse', $commit . '^{tree}'));
        self::assertNull($gateway->candidateDrift('VER-1'), 'no recovery candidate is named');

        $failure = $this->closeFailure();
        self::assertSame('execution_review', $failure['gate']);
        // #1487: the guidance never switches the shared owner checkout; it names a separate worktree.
        self::assertStringContainsString('git worktree add --detach <dir> ' . $commit . ' && agent-loop finish VER-1 --workspace <dir>', $failure['detail']);
        self::assertStringNotContainsString('git switch', $failure['detail']);
        self::assertStringNotContainsString('pipeline recover', $failure['detail']);
        foreach (['status', 'run'] as $command) {
            [, $payload] = $this->pipeline([$command, 'VER-1']);
            self::assertSame('host_work', $payload['next_action_kind'], $command);
            self::assertStringContainsString('git worktree add --detach <dir> ' . $commit, $payload['next_action'], $command);
            self::assertStringNotContainsString('git switch', $payload['next_action'], $command);
        }

        // A worktree at the named commit holds the exact reviewed content.
        $finishTree = $this->run->root . '-finish';
        $this->run->git($this->run->root, 'worktree', 'add', '-q', '--detach', $finishTree, $commit);
        try {
            self::assertSame('unchanged', $gateway->observeCandidateDrift('VER-1', $finishTree)[0]);
        } finally {
            $this->run->git($this->run->root, 'worktree', 'remove', '--force', $finishTree);
        }
    }

    /**
     * #1487: after a squash merge next to other work, finish closes the Run from a registered worktree at the
     * named commit. The owner checkout keeps its HEAD, status and ignored files; every record stays in it and
     * binds the reviewed snapshot.
     */
    public function testFinishWithAWorkspaceClosesASquashMergedRunWithoutSwitchingTheOwnerCheckout(): void
    {
        $gateway = new ExecutionGateway($this->run->root);
        self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $this->run->workspace)->complete());
        $contract = (new TaskContractStore($this->run->root))->load('VER-1');
        $reviewedSnapshot = ImplementationSnapshot::capture($this->run->workspace, $contract)->digest;
        $reviewedSource = (string) file_get_contents($this->run->workspace . '/src/Foo.php');
        file_put_contents($this->run->root . '/src/Foo.php', $reviewedSource . "// another task\n");
        $this->run->git($this->run->root, 'add', 'src/Foo.php');
        $this->run->git($this->run->root, 'commit', '-qm', 'squash merge next to other work');
        [$kind, $commit] = $gateway->observeCandidateDrift('VER-1');
        self::assertSame('merged_with_other_work', $kind);
        self::assertIsString($commit);

        // An ignored file stands in for vendor/: switching the checkout would leave it out of step.
        file_put_contents($this->run->root . '/.git/info/exclude', "/vendor-sentinel\n", FILE_APPEND);
        file_put_contents($this->run->root . '/vendor-sentinel', 'installed for the merged lock file');
        $ownerBefore = $this->ownerCheckoutState();

        // Without --workspace finish still blocks, as before.
        self::assertNotSame(0, $this->finish([]));
        self::assertNull((new \voku\AgentLoop\Run\RunVerificationReceiptStore($this->run->root))->find('VER-1'));

        $finishTree = $this->run->root . '-finish';
        $this->run->git($this->run->root, 'worktree', 'add', '-q', '--detach', $finishTree, $commit);
        try {
            // Each projected finish step keeps observing the same worktree, so a host that follows next_action
            // never lands back on the owner checkout's merged content.
            $acknowledge = $this->finishPayload(['--workspace', $finishTree]);
            self::assertStringStartsWith('agent-loop finish VER-1 --reviewed-report-sha256 ', $acknowledge['next_action']);
            self::assertStringEndsWith(' --workspace ' . escapeshellarg($finishTree), $acknowledge['next_action']);
            $acknowledgeChoices = $this->finishChoiceCommands($finishTree, $acknowledge['next_action']);
            // The next action asks for the Learning conclusion in the same call; the card also offers the acknowledgement alone.
            self::assertStringContainsString(' --learning <no_durable_learning|findings_recorded|follow_up_required> --by <actor> ', $acknowledge['next_action']);
            $review = (new \voku\AgentLoop\Workflow\WorkflowReviewReportReader($this->run->root))->read('VER-1');
            self::assertIsString($review['sha256']);
            self::assertSame([
                'agent-loop finish VER-1 --reviewed-report-sha256 ' . $review['sha256'] . ' --by <actor> --workspace ' . escapeshellarg($finishTree),
                $acknowledge['next_action'],
            ], $acknowledgeChoices);
            // The review page the reviewer acknowledges is built from the worktree's reviewed content too.
            $presentation = $acknowledge['review_presentation'] ?? null;
            self::assertIsArray($presentation, 'finish --workspace keeps the review presentation');
            self::assertTrue($presentation['exists']);
            self::assertSame($reviewedSnapshot, $presentation['implementation_snapshot']);
            self::assertNull(\voku\AgentLoop\Workflow\ObservedWorkspace::bound($this->run->root), 'no binding outlives the call');
            self::assertSame($review['sha256'], $presentation['review_sha256']);
            $learning = $this->finishPayload(['--workspace', $finishTree, '--reviewed-report-sha256', $review['sha256'], '--by', 'fixture-reviewer']);
            self::assertStringStartsWith('agent-loop finish VER-1 --learning ', $learning['next_action']);
            self::assertStringEndsWith(' --workspace ' . escapeshellarg($finishTree), $learning['next_action']);
            $learningChoices = $this->finishChoiceCommands($finishTree, $learning['next_action']);
            self::assertNotSame([], $learningChoices);
            foreach ($learningChoices as $choice) {
                self::assertStringEndsWith(' --workspace ' . escapeshellarg($finishTree), $choice, 'every Learning choice keeps observing the worktree');
            }
            if (is_array($learning['next_action_invocation'] ?? null)) {
                self::assertSame(['--workspace', realpath($finishTree)], array_slice($learning['next_action_invocation']['arguments'], -2));
            }
            self::assertSame(0, $this->finish(['--workspace', $finishTree, '--learning', 'no_durable_learning', '--by', 'fixture-reviewer']));
        } finally {
            $this->run->git($this->run->root, 'worktree', 'remove', '--force', $finishTree);
        }

        $receipt = (new \voku\AgentLoop\Run\RunVerificationReceiptStore($this->run->root))->find('VER-1');
        self::assertNotNull($receipt, 'the receipt is written in the owner checkout');
        self::assertSame($reviewedSnapshot, $receipt->implementationSnapshot, 'the receipt binds the reviewed snapshot, not the merged one');
        self::assertSame($ownerBefore, $this->ownerCheckoutState(), 'the owner checkout keeps its HEAD, status and ignored files');
        self::assertSame('complete', (new \voku\AgentLoop\Run\RunManifestProjector($this->run->root))->project('VER-1')->state);
        // The closed Run is final: repeating finish with the (now removed) worktree reports it, as plain finish does.
        self::assertSame(0, $this->finish(['--workspace', $finishTree]));
        self::assertSame(0, $this->finish([]));
    }

    /**
     * #1487/#1724: bound to a --workspace, finish executes a declared command that plain finish would reuse from
     * verify when that verify recorded no identity receipt for the workspace (no frozen validation policy). Reuse
     * from the verify worktree itself is pinned in WorkflowFinishValidationReuseTest.
     */
    public function testFinishBoundToAWorkspaceExecutesWhenVerifyRecordedNoReceiptForIt(): void
    {
        foreach ([false, true] as $bound) {
            $fixture = new VerifyStageRunFixture(inPlace: true);
            $counter = sys_get_temp_dir() . '/agent-loop-bound-reuse-' . bin2hex(random_bytes(5));
            try {
                $command = 'php -r ' . escapeshellarg('file_put_contents(' . var_export($counter, true) . ', "x", FILE_APPEND);');
                $fixture->reachPreReviewWith("<?php\nfinal class Foo { public int \$x = 1; }\n", [$command]);
                $gateway = new ExecutionGateway($fixture->root);
                self::assertSame('review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $fixture->root)->currentStageId);
                $candidate = $gateway->projection('VER-1')->candidateRevision;
                $fixture->submit($gateway, $gateway->prepareStage('VER-1', 'review'), \voku\AgentLoop\Execution\StageOutcome::PASS, $candidate, 'ctx:review');
                self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $fixture->root)->complete());
                self::assertSame(1, strlen((string) @file_get_contents($counter)), 'verify reused the pre-review pass');

                $contract = (new TaskContractStore($fixture->root))->load('VER-1');
                $run = (new \voku\AgentLoop\Run\GovernedRunStore($fixture->root))->find('VER-1');
                self::assertNotNull($run);
                $session = (new \voku\AgentSession\SessionStore())->load((new ProjectLayout($fixture->root))->sessionsRoot(), $run->sessionId);
                $finish = static function () use ($fixture, $contract, $run, $session): int {
                    (new \voku\AgentLoop\Workflow\WorkflowValidationRunner($fixture->root))->run($contract, $run, $session);

                    return 0;
                };
                // The in-place fixture holds the reviewed content itself, so binding it isolates the reuse rule.
                $bound ? \voku\AgentLoop\Workflow\ObservedWorkspace::during($fixture->root, $fixture->root, $finish) : $finish();

                $evidence = (new \voku\AgentSession\ValidationEvidenceStore())->select(
                    $session,
                    $contract->revision,
                    ImplementationSnapshot::capture($fixture->root, $contract)->digest,
                    $contract->validation,
                )->currentFor($command);
                self::assertNotNull($evidence);
                self::assertSame(\voku\AgentSession\ValidationStatus::PASSED, $evidence->status);
                if ($bound) {
                    self::assertSame(2, strlen((string) file_get_contents($counter)), 'bound finish executed the command: verify recorded no receipt');
                    self::assertFalse(\voku\AgentLoop\Workflow\WorkflowValidationRunner::isReused($evidence->recordedBy));
                } else {
                    self::assertSame(1, strlen((string) file_get_contents($counter)), 'plain finish reused the pass');
                    self::assertTrue(\voku\AgentLoop\Workflow\WorkflowValidationRunner::isReused($evidence->recordedBy));
                }
            } finally {
                $fixture->remove();
                @unlink($counter);
            }
        }
    }

    /**
     * #1487: a finish bound to a real registered worktree runs the declared command in that worktree and binds the
     * evidence to the worktree's content, not to the owner checkout, which does not hold the candidate.
     */
    public function testFinishBoundToARealWorktreeRunsTheDeclaredValidationThere(): void
    {
        $fixture = new VerifyStageRunFixture();
        $log = sys_get_temp_dir() . '/agent-loop-bound-cwd-' . bin2hex(random_bytes(5));
        try {
            $command = 'php -r ' . escapeshellarg('file_put_contents(' . var_export($log, true) . ', getcwd() . "\n", FILE_APPEND);');
            $fixture->reachPreReviewWith("<?php\nfinal class Foo { public int \$x = 1; }\n", [$command]);
            $gateway = new ExecutionGateway($fixture->root);
            self::assertSame('review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $fixture->workspace)->currentStageId);
            $candidate = $gateway->projection('VER-1')->candidateRevision;
            $fixture->submit($gateway, $gateway->prepareStage('VER-1', 'review'), StageOutcome::PASS, $candidate, 'ctx:review');
            self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $fixture->workspace)->complete());
            $workspace = realpath($fixture->workspace);
            self::assertIsString($workspace);
            $before = file($log, FILE_IGNORE_NEW_LINES);
            self::assertIsArray($before);

            $contract = (new TaskContractStore($fixture->root))->load('VER-1');
            $run = (new GovernedRunStore($fixture->root))->find('VER-1') ?? self::fail('No governed Run.');
            $session = (new SessionStore())->load((new ProjectLayout($fixture->root))->sessionsRoot(), $run->sessionId);
            $observed = null;
            \voku\AgentLoop\Workflow\ObservedWorkspace::during(
                $fixture->root,
                $fixture->workspace,
                static function () use ($fixture, $contract, $run, $session, &$observed): int {
                    (new \voku\AgentLoop\Workflow\WorkflowValidationRunner($fixture->root))->run($contract, $run, $session);
                    $observed = ImplementationSnapshot::capture($fixture->root, $contract)->digest;

                    return 0;
                },
            );

            $after = file($log, FILE_IGNORE_NEW_LINES);
            self::assertIsArray($after);
            self::assertCount(count($before) + 1, $after, 'the bound finish executed the declared command');
            self::assertSame($workspace, realpath((string) end($after)), 'in the registered worktree, not in the owner checkout');
            self::assertIsString($observed);
            self::assertNotSame(ImplementationSnapshot::capture($fixture->root, $contract)->digest, $observed, 'the owner checkout does not hold the candidate');

            $evidence = (new \voku\AgentSession\ValidationEvidenceStore())->select($session, $contract->revision, $observed, $contract->validation)->currentFor($command);
            self::assertNotNull($evidence, 'the pass is bound to the worktree content');
            self::assertSame(\voku\AgentSession\ValidationStatus::PASSED, $evidence->status);
            self::assertFalse(\voku\AgentLoop\Workflow\WorkflowValidationRunner::isReused($evidence->recordedBy));
        } finally {
            $fixture->remove();
            @unlink($log);
        }
    }

    /** #1487: finish --workspace refuses, before recording anything, a directory that cannot stand for the reviewed candidate. */
    public function testFinishWithAWorkspaceRefusesAnUnregisteredOrUnrelatedDirectory(): void
    {
        $gateway = new ExecutionGateway($this->run->root);
        self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $this->run->workspace)->complete());
        $reviewedSource = (string) file_get_contents($this->run->workspace . '/src/Foo.php');
        file_put_contents($this->run->root . '/src/Foo.php', $reviewedSource . "// another task\n");
        $this->run->git($this->run->root, 'add', 'src/Foo.php');
        $this->run->git($this->run->root, 'commit', '-qm', 'squash merge next to other work');
        [, $commit] = $gateway->observeCandidateDrift('VER-1');
        self::assertIsString($commit);
        $records = $this->ownerRecords();

        $copy = $this->run->root . '-copy';
        $unrelated = $this->run->root . '-unrelated';
        $this->run->git($this->run->root, 'worktree', 'add', '-q', '--detach', $copy, $commit);
        exec('cp -a ' . escapeshellarg($copy) . ' ' . escapeshellarg($copy . '-unregistered'));
        $this->run->git($this->run->root, 'worktree', 'remove', '--force', $copy);
        $this->run->git($this->run->root, 'worktree', 'add', '-q', '--detach', $unrelated, 'HEAD');
        try {
            foreach ([$copy . '-unregistered', $unrelated, $this->run->root . '-missing'] as $workspace) {
                [$exit, $output] = $this->finishOutput(['--workspace', $workspace]);
                self::assertNotSame(0, $exit, $workspace);
                self::assertStringContainsString('STALE_CANDIDATE: finish --workspace', $output, $workspace);
                self::assertSame($records, $this->ownerRecords(), $workspace . ': nothing is recorded');
            }
        } finally {
            $this->run->git($this->run->root, 'worktree', 'remove', '--force', $unrelated);
            exec('rm -rf ' . escapeshellarg($copy . '-unregistered'));
        }
    }

    /**
     * #1487: the Finding-ID finish records Learning between two finish runs, so a workspace that finish refuses
     * is refused before that, even when the owner checkout itself would close.
     */
    public function testFinishWithAWorkspaceAndAFindingRefusesAnUnobservableDirectoryBeforeRecordingLearning(): void
    {
        $gateway = new ExecutionGateway($this->run->root);
        self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $this->run->workspace)->complete());
        file_put_contents($this->run->root . '/src/Foo.php', (string) file_get_contents($this->run->workspace . '/src/Foo.php'));
        $this->run->git($this->run->root, 'add', 'src/Foo.php');
        $this->run->git($this->run->root, 'commit', '-qm', 'exact merge');
        $this->finish([]);
        $review = (new \voku\AgentLoop\Workflow\WorkflowReviewReportReader($this->run->root))->read('VER-1');
        self::assertIsString($review['sha256']);
        $this->finish(['--reviewed-report-sha256', $review['sha256'], '--by', 'fixture-reviewer']);
        $run = (new GovernedRunStore($this->run->root))->find('VER-1');
        self::assertNotNull($run);
        $finding = (new \voku\AgentLearning\FindingCreator())->createValidated(
            root: $this->run->root . '/.agent-loop/learning',
            taskId: 'VER-1',
            session: $run->sessionId,
            createdBy: 'fixture-reviewer',
            scope: ['src/Foo.php'],
            observation: 'o',
            evidence: [['type' => 'runtime_observation', 'summary' => 's']],
            hypothesis: 'h',
            validatedConclusion: 'c',
            confidence: 'high',
            sensitivity: 'public',
        )->finding;
        $records = $this->ownerRecords();

        [$exit, $output] = $this->finishOutput(['--workspace', $this->run->root . '-missing', '--by', 'fixture-reviewer', '--finding', $finding->id]);

        self::assertNotSame(0, $exit);
        self::assertStringContainsString('STALE_CANDIDATE: finish --workspace', $output);
        self::assertNull((new RunLearningDecisionStore($this->run->root . '/.agent-loop/learning'))->find($run->runId));
        self::assertSame($records, $this->ownerRecords(), 'nothing is recorded');
        self::assertNotSame('complete', (new \voku\AgentLoop\Run\RunManifestProjector($this->run->root))->project('VER-1')->state);
    }

    public function testAMergeThatRewritesAReviewedLineIsStillAChangedCandidate(): void
    {
        $gateway = new ExecutionGateway($this->run->root);
        self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $this->run->workspace)->complete());

        file_put_contents($this->run->root . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 2; }\n// another task\n");
        $this->run->git($this->run->root, 'add', 'src/Foo.php');
        $this->run->git($this->run->root, 'commit', '-qm', 'merge that also rewrites the reviewed line');

        self::assertSame('changed', $gateway->observeCandidateDrift('VER-1')[0]);
        self::assertStringContainsString('pipeline recover VER-1', $this->closeFailure()['detail']);
    }

    public function testACompletedWorktreeRunBeforeAdoptionStaysCompleteInTheUntouchedOwnerCheckout(): void
    {
        $gateway = new ExecutionGateway($this->run->root);
        self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $this->run->workspace)->complete());
        $state = file_get_contents((new ExecutionStateStore($this->run->root))->path('VER-1'));

        self::assertNull($gateway->candidateDrift('VER-1'), 'An owner checkout holding the base has not changed the candidate.');
        self::assertTrue($gateway->candidateAwaitingAdoption('VER-1'));
        self::assertStringContainsString('adopt the reviewed candidate from its worktree before finish', (string) $this->pendingFailure());
        self::assertStringNotContainsString('pipeline recover', (string) $this->pendingFailure());
        foreach (['status', 'run'] as $command) {
            [, $payload] = $this->pipeline([$command, 'VER-1']);
            self::assertTrue($payload['complete'], $command);
            self::assertSame('host_work', $payload['next_action_kind'], $command);
            self::assertStringContainsString('adopt the reviewed candidate from its worktree before finish', $payload['next_action'], $command . ': no finish/status cycle.');
        }
        self::assertSame($state, file_get_contents((new ExecutionStateStore($this->run->root))->path('VER-1')));

        [, $explicit] = $this->pipeline(['status', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame('complete', $explicit['status'], 'The worktree still holds the reviewed candidate.');
    }

    public function testCommitAuthorityNamesACandidateNotAdoptedIntoTheOwnerCheckout(): void
    {
        // #1615: a completed pipeline whose owner checkout still holds the base denies commits because the
        // candidate is not here yet, not because the pipeline owns an uncommitted candidate.
        $gateway = new ExecutionGateway($this->run->root);
        self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $this->run->workspace)->complete());

        [, $status] = $this->pipeline(['status', 'VER-1']);
        self::assertSame('candidate_changed', $status['status']);
        self::assertStringContainsString('adopt the reviewed candidate from its worktree before finish', $status['next_action']);
        $notAdopted = CommitAuthority::candidateNotAdopted()->toArray('VER-1', $status['commit_authority']['run_id']);
        self::assertSame($notAdopted, $status['commit_authority']);
        self::assertSame('denied', $notAdopted['status']);
        self::assertSame('candidate_not_adopted', $notAdopted['reason_code']);
        self::assertStringContainsString('complete, but this checkout still holds the base', $notAdopted['reason']);
        [, $run] = $this->pipeline(['run', 'VER-1']);
        self::assertSame($notAdopted, $run['commit_authority'], 'pipeline run reports what pipeline status reports.');
        [, $all] = $this->pipeline(['status', '--all']);
        self::assertSame('candidate_changed', $all['pipelines'][0]['pipeline_state']);
        self::assertSame($notAdopted, $all['pipelines'][0]['commit_authority']);

        [, $named] = $this->pipeline(['status', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame('complete', $named['status']);
        self::assertSame('no_pipeline_restriction', $named['commit_authority']['reason_code']);

        copy($this->run->workspace . '/src/Foo.php', $this->run->root . '/src/Foo.php');
        [, $adopted] = $this->pipeline(['status', 'VER-1']);
        self::assertSame('complete', $adopted['status']);
        self::assertSame(CommitAuthority::completedPipeline()->toArray('VER-1', $adopted['commit_authority']['run_id']), $adopted['commit_authority']);

        file_put_contents($this->run->root . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 3; }\n");
        [, $changed] = $this->pipeline(['status', 'VER-1']);
        self::assertSame('candidate_changed', $changed['status']);
        self::assertSame(CommitAuthority::activePipeline()->toArray('VER-1', $changed['commit_authority']['run_id']), $changed['commit_authority'], 'Other drift keeps pipeline_owns_candidate.');
    }

    public function testTheContextGitActionsLineNamesTheSameReasonAsPipelineStatus(): void
    {
        // #2011: both views describe one state, so they must give one reason for the denied commit.
        self::assertTrue((new ExecutionGateway($this->run->root))->runDeterministicStage('VER-1', 'verify', $this->run->workspace)->complete());
        $line = function (): string {
            $lines = (new WorkflowContextCommand($this->run->root))->build('VER-1', 120, 12000)['lines'];

            return implode("\n", array_filter($lines, static fn (string $line): bool => str_starts_with(ltrim($line), 'Git actions: ')));
        };

        $notAdopted = $line();
        self::assertStringContainsString('commit denied until the reviewed candidate is adopted (candidate_not_adopted; project: ', $notAdopted);
        self::assertStringNotContainsString('active pipeline', $notAdopted, 'The pipeline is complete.');

        copy($this->run->workspace . '/src/Foo.php', $this->run->root . '/src/Foo.php');
        self::assertStringNotContainsString('commit denied', $line(), 'An adopted candidate lifts the restriction.');

        file_put_contents($this->run->root . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 3; }\n");
        self::assertStringContainsString('commit denied by the active pipeline (pipeline_owns_candidate; project: ', $line());
    }

    public function testNamingTheUntouchedOwnerCheckoutAsWorkspaceNeverRecoversToTheBase(): void
    {
        $statePath = (new ExecutionStateStore($this->run->root))->path('VER-1');
        $state = file_get_contents($statePath);
        [, $atVerify] = $this->pipeline(['status', 'VER-1', '--workspace=' . $this->run->root]);
        self::assertSame('host_work', $atVerify['next_action_kind']);
        self::assertStringContainsString('still holds the base on the approved scope', $atVerify['next_action']);
        self::assertStringNotContainsString('pipeline recover', $atVerify['next_action']);
        [, $runAtVerify] = $this->pipeline(['run', 'VER-1', '--workspace=' . $this->run->root]);
        self::assertSame($atVerify['next_action'], $runAtVerify['next_action'], 'pipeline run names the same host work.');
        self::assertSame($state, file_get_contents($statePath), 'Routing alone never changes execution state.');

        $gateway = new ExecutionGateway($this->run->root);
        self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $this->run->workspace)->complete());
        $completed = file_get_contents($statePath);
        foreach (['status', 'run'] as $command) {
            [, $payload] = $this->pipeline([$command, 'VER-1', '--workspace=' . $this->run->root]);
            self::assertSame('host_work', $payload['next_action_kind'], $command);
            self::assertStringContainsString('adopt the reviewed candidate from its worktree before finish', $payload['next_action'], $command);
            self::assertStringNotContainsString('pipeline recover', $payload['next_action'], $command);
        }
        self::assertSame($completed, file_get_contents($statePath));
    }

    public function testNamingAnotherWorktreeThatHoldsOnlyTheBaseNeverRecoversToTheBase(): void
    {
        $plan = (new ExecutionPlanStore($this->run->root))->load('VER-1');
        self::assertNotNull($plan->baseCommit);
        $clean = $this->run->workspace . '-clean';
        $this->run->git($this->run->root, 'worktree', 'add', '-q', '--detach', $clean, $plan->baseCommit);
        try {
            $statePath = (new ExecutionStateStore($this->run->root))->path('VER-1');
            $state = file_get_contents($statePath);
            foreach (['status', 'run'] as $command) {
                [, $payload] = $this->pipeline([$command, 'VER-1', '--workspace=' . $clean]);
                self::assertSame('host_work', $payload['next_action_kind'], $command);
                self::assertStringContainsString('still holds the base', $payload['next_action'], $command);
                self::assertStringNotContainsString('pipeline recover', $payload['next_action'], $command);
            }
            self::assertSame($state, file_get_contents($statePath), 'Routing alone never changes execution state.');

            self::assertTrue((new ExecutionGateway($this->run->root))->runDeterministicStage('VER-1', 'verify', $this->run->workspace)->complete());
            [, $completed] = $this->pipeline(['status', 'VER-1', '--workspace=' . $clean]);
            self::assertSame('host_work', $completed['next_action_kind']);
            self::assertStringNotContainsString('pipeline recover', $completed['next_action']);
        } finally {
            exec('git -C ' . escapeshellarg($this->run->root) . ' worktree remove --force ' . escapeshellarg($clean) . ' 2>/dev/null');
        }
    }

    public function testAnUnrelatedOwnerEditNextToAnUnadoptedCandidateNeverRecoversOverTheReviewedWork(): void
    {
        $this->run->remove();
        $this->run = new VerifyStageRunFixture();
        $this->run->reachPreReviewWith("<?php\nfinal class Foo { public const int VALUE = 1; }\n", legacyPlan: true, additionalScope: ['src/Foo.php', 'prepare.php']);
        $gateway = new ExecutionGateway($this->run->root);
        $this->run->submit($gateway, $gateway->prepareStage('VER-1', 'review'), StageOutcome::PASS, $gateway->projection('VER-1')->candidateRevision, 'ctx:review');
        $statePath = (new ExecutionStateStore($this->run->root))->path('VER-1');

        // The reviewed src/Foo.php lives only in the worktree; the owner checkout edits another in-scope file.
        file_put_contents($this->run->root . '/prepare.php', "<?php\n// unrelated owner edit\n", FILE_APPEND);
        $observed = $this->candidate($this->run->root);
        $atVerify = file_get_contents($statePath);
        foreach (['status', 'run'] as $command) {
            [, $payload] = $this->pipeline([$command, 'VER-1', '--workspace=' . $this->run->root]);
            self::assertSame('host_work', $payload['next_action_kind'], $command . ': the revert is never routed to recovery as a command.');
            self::assertStringContainsString('holds base content again on a path that candidate changed', $payload['next_action'], $command);
            self::assertStringContainsString(
                'if the revert is intended, run agent-loop pipeline recover VER-1 --candidate ' . $observed . ' --workspace ' . escapeshellarg($this->run->root),
                $payload['next_action'],
                $command,
            );
            self::assertNull($payload['workspace_candidate'] ?? null, $command);
        }
        self::assertSame($atVerify, file_get_contents($statePath), 'Routing alone never changes execution state.');

        self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $this->run->workspace)->complete());
        $completed = file_get_contents($statePath);
        self::assertSame(['reverts_reviewed_paths', $observed], $gateway->observeCandidateDrift('VER-1'));
        self::assertNull($gateway->candidateDrift('VER-1'), 'The intended-revert candidate is guidance, not a recovery route.');
        foreach (['status', 'run'] as $command) {
            [, $payload] = $this->pipeline([$command, 'VER-1']);
            self::assertSame('host_work', $payload['next_action_kind'], $command);
            self::assertStringContainsString('if the revert is intended, run agent-loop pipeline recover VER-1 --candidate ' . $observed, $payload['next_action'], $command);
        }
        self::assertStringContainsString('holds base content again', (string) $this->pendingFailure());
        self::assertStringContainsString('agent-loop pipeline recover VER-1 --candidate ' . $observed, (string) $this->pendingFailure());
        self::assertSame($completed, file_get_contents($statePath));

        // The named intended-revert command is one recovery accepts.
        [$exit, $recovered] = $this->pipeline(['recover', 'VER-1', '--candidate', $observed]);
        self::assertSame(0, $exit, json_encode($recovered, JSON_THROW_ON_ERROR));
        self::assertSame('build', $recovered['current_stage']);
    }

    public function testAnOutOfScopeEditInACandidateWorktreeNamesThosePathsInsteadOfARecoveryThatWouldFail(): void
    {
        $statePath = (new ExecutionStateStore($this->run->root))->path('VER-1');
        $reviewed = $this->state()->candidateRevision;
        file_put_contents($this->run->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 2; }\n");
        file_put_contents($this->run->workspace . '/README.md', "Unrelated change.\n");
        file_put_contents($this->run->workspace . '/notes.txt', "Another unrelated change.\n");
        $state = file_get_contents($statePath);

        $gateway = new ExecutionGateway($this->run->root);
        self::assertSame(['changed_outside_scope', 'README.md, notes.txt', ['README.md', 'notes.txt']], $gateway->observeCandidateDrift('VER-1', $this->run->workspace));
        self::assertNull($gateway->candidateDrift('VER-1', $this->run->workspace));
        $guidance = WorkflowCloseReadinessInspector::driftGuidance('changed_outside_scope', 'README.md, notes.txt', 'VER-1', $reviewed, outsideScopePaths: ['README.md', 'notes.txt']);
        self::assertNotNull($guidance, 'The close gate reports the new drift kind too.');

        foreach (['status', 'run'] as $command) {
            [$exit, $payload] = $this->pipeline([$command, 'VER-1', '--workspace=' . $this->run->workspace]);
            self::assertSame(0, $exit, $command . ': ' . json_encode($payload, JSON_THROW_ON_ERROR));
            self::assertSame('candidate_changed', $payload['status'], $command);
            self::assertSame('host_work', $payload['next_action_kind'], $command);
            self::assertSame($guidance, $payload['next_action'], $command . ': pipeline and close gate name the same host work.');
            self::assertNull($payload['workspace_candidate'] ?? null, $command);
        }
        self::assertStringContainsString('changed paths outside the approved scope after the reviewed candidate ' . $reviewed . ': README.md, notes.txt', $guidance);
        self::assertStringContainsString('revert those paths in that worktree', $guidance);
        self::assertStringContainsString('agent-loop workflow plan VER-1 --by <actor> --supersede --add-scope ' . escapeshellarg('README.md') . ' --add-scope ' . escapeshellarg('notes.txt'), $guidance);
        self::assertStringNotContainsString('pipeline recover', $guidance);
        self::assertSame($state, file_get_contents($statePath), 'Routing alone never changes execution state.');

        // The same holds once the pipeline completed and the worktree changes afterwards.
        unlink($this->run->workspace . '/README.md');
        unlink($this->run->workspace . '/notes.txt');
        file_put_contents($this->run->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 1; }\n");
        self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $this->run->workspace)->complete());
        file_put_contents($this->run->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 2; }\n");
        file_put_contents($this->run->workspace . '/README.md', "Unrelated change.\n");
        [, $completed] = $this->pipeline(['status', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame('host_work', $completed['next_action_kind']);
        self::assertStringContainsString(': README.md;', $completed['next_action']);
        self::assertStringNotContainsString('pipeline recover', $completed['next_action']);
    }

    public function testAnOutOfScopePathContainingACommaAndSpaceKeepsOneAddScopeHint(): void
    {
        $reviewed = $this->state()->candidateRevision;
        file_put_contents($this->run->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 2; }\n");
        file_put_contents($this->run->workspace . '/notes, draft.txt', "An unrelated change.\n");

        $gateway = new ExecutionGateway($this->run->root);
        self::assertSame(['changed_outside_scope', 'notes, draft.txt', ['notes, draft.txt']], $gateway->observeCandidateDrift('VER-1', $this->run->workspace));

        [$exit, $payload] = $this->pipeline(['status', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame(0, $exit, json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertSame('host_work', $payload['next_action_kind']);
        self::assertStringEndsWith('--supersede --add-scope ' . escapeshellarg('notes, draft.txt'), $payload['next_action']);
        self::assertSame(1, substr_count($payload['next_action'], '--add-scope '), 'one path, one hint');
        self::assertStringContainsString('after the reviewed candidate ' . $reviewed . ': notes, draft.txt;', $payload['next_action']);
    }

    public function testAnUnreachableGovernedBaseNamesTheMissingCommitAndStillBlocksClose(): void
    {
        $gateway = new ExecutionGateway($this->run->root);
        self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $this->run->workspace)->complete());
        $plan = (new ExecutionPlanStore($this->run->root))->load('VER-1');
        $base = (string) $plan->baseCommit;
        $this->copyWorkspaceSourceIntoRoot();

        // Replace the history that held the base, as after a shallow clone or a rewritten branch.
        $branch = $this->run->git($this->run->root, 'rev-parse', '--abbrev-ref', 'HEAD');
        $this->run->git($this->run->root, 'worktree', 'remove', '--force', $this->run->workspace);
        $this->run->git($this->run->root, 'checkout', '-q', '--orphan', 'rewritten');
        $this->run->git($this->run->root, 'commit', '-qm', 'rewritten history');
        $this->run->git($this->run->root, 'branch', '-q', '-D', $branch);
        $this->run->git($this->run->root, 'reflog', 'expire', '--expire=now', '--all');
        $this->run->git($this->run->root, 'gc', '-q', '--prune=now');

        $failure = $this->pendingFailure();
        self::assertNotNull($failure, 'Close stays fail-closed when the drift comparison cannot run.');
        self::assertStringContainsString('cannot be compared with the reviewed candidate', $failure);
        self::assertStringContainsString('the governed base commit ' . $base . ' is not in this repository', $failure);
        self::assertStringContainsString('git fetch origin ' . $base, $failure);
    }

    public function testAnEditAtVerifyWithPendingAttentionWaitsForTheAttentionInsteadOfRecovery(): void
    {
        $this->run->remove();
        $this->run = new VerifyStageRunFixture();
        $this->run->reachVerifyWith("<?php\nfinal class Foo { this is not php }\n");
        $gateway = new ExecutionGateway($this->run->root);
        self::assertNotNull($gateway->runDeterministicStage('VER-1', 'verify', $this->run->workspace)->attention);
        $statePath = (new ExecutionStateStore($this->run->root))->path('VER-1');
        $state = file_get_contents($statePath);

        file_put_contents($this->run->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 8; }\n");

        foreach (['status', 'run'] as $command) {
            [, $payload] = $this->pipeline([$command, 'VER-1', '--workspace=' . $this->run->workspace]);
            self::assertSame('waiting_for_attention', $payload['status'], $command);
            self::assertStringNotContainsString('pipeline recover', $payload['next_action'], $command);
            self::assertNull($payload['workspace_candidate'] ?? null, $command);
        }
        self::assertSame($state, file_get_contents($statePath), 'Routing alone never changes execution state.');
        $failure = $this->closeFailure();
        self::assertSame('execution_review', $failure['gate']);
        self::assertStringContainsString('waiting for Attention', $failure['detail']);
        self::assertStringNotContainsString('pipeline recover', $failure['detail']);
    }

    public function testARecoveryFollowedByFreshBuildReviewsAndVerifyCompletesAndPassesTheReviewGate(): void
    {
        $this->run->remove();
        $this->run = new VerifyStageRunFixture();
        $this->run->reachPreReviewWith("<?php\nfinal class Foo { public const int VALUE = 1; }\n", profile: ExecutionProfileName::STANDARD);
        $gateway = new ExecutionGateway($this->run->root);
        self::assertSame('correctness-review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $this->run->workspace)->currentStageId);
        $this->reviewTwice($gateway, 'first');
        self::assertSame('verify', $this->state()->currentStageId);

        file_put_contents($this->run->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 2; }\n");
        $changed = $this->candidate($this->run->workspace);
        [, $status] = $this->pipeline(['status', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame($changed, $status['workspace_candidate']);
        [$exit, $recovered] = $this->pipeline(['recover', 'VER-1', '--candidate', $changed, '--workspace=' . $this->run->workspace]);
        self::assertSame(0, $exit, json_encode($recovered, JSON_THROW_ON_ERROR));
        self::assertSame('build', $recovered['current_stage']);

        $build = $gateway->prepareStage('VER-1', 'build');
        $gateway->recordStageCandidate(new StageCandidateObservation(
            $build->taskId,
            $build->runId,
            $build->contractRevision,
            $build->executionPlanDigest,
            $build->stageId,
            $build->attempt,
            $build->candidateRevision,
            $this->run->candidate(),
        ));
        $this->run->submit($gateway, $build, StageOutcome::COMPLETED, $this->run->candidate(), 'ctx:build-after-recovery');
        self::assertSame('correctness-review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $this->run->workspace)->currentStageId);
        $this->reviewTwice($gateway, 'after-recovery');
        self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $this->run->workspace)->complete());

        [, $done] = $this->pipeline(['status', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame('complete', $done['status']);
        $this->copyWorkspaceSourceIntoRoot();
        self::assertNull($this->pendingFailure());
        $contract = (new TaskContractStore($this->run->root))->load('VER-1');
        $run = (new GovernedRunStore($this->run->root))->findForContract($contract);
        self::assertNotNull($run);
        $session = (new SessionStore())->activeForTask((new ProjectLayout($this->run->root))->sessionsRoot(), 'VER-1');
        self::assertNotNull($session);
        $readiness = (new WorkflowCloseReadinessInspector($this->run->root))->inspect($contract, $run, $session);
        self::assertSame([], array_values(array_filter(
            [...$readiness->nonWaivableFailures, ...$readiness->gateFailures],
            static fn (array $failure): bool => $failure['gate'] === 'execution_review',
        )), 'The execution_review gate accepts the fresh reviews of the recovered candidate.');
    }

    private function reviewTwice(ExecutionGateway $gateway, string $round): void
    {
        $candidate = $gateway->projection('VER-1')->candidateRevision;
        $this->run->submit($gateway, $gateway->prepareStage('VER-1', 'correctness-review'), StageOutcome::PASS, $candidate, 'ctx:correctness-' . $round);
        $this->run->submit($gateway, $gateway->prepareStage('VER-1', 'blindspot-review'), StageOutcome::PASS, $candidate, 'ctx:blindspot-' . $round);
    }

    public function testAnInScopeEditNextToForeignFilesAtVerifyRecoversOnlyTheApprovedScope(): void
    {
        $statePath = (new ExecutionStateStore($this->run->root))->path('VER-1');
        $this->copyWorkspaceSourceIntoRoot();
        file_put_contents($this->run->root . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 4; }\n");
        file_put_contents($this->run->root . '/foreign.txt', "unrelated\n");
        $state = file_get_contents($statePath);

        $this->run->git($this->run->root, 'add', 'foreign.txt');
        $indexBefore = $this->run->git($this->run->root, 'write-tree');
        $changed = $this->candidate($this->run->root, ['src/Foo.php']);
        self::assertNotSame($changed, $this->candidate($this->run->root));
        foreach (['status', 'run'] as $command) {
            [$exit, $payload] = $this->pipeline([$command, 'VER-1', '--workspace=' . $this->run->root]);
            self::assertSame(0, $exit, $command . ': ' . json_encode($payload, JSON_THROW_ON_ERROR));
            self::assertSame('command', $payload['next_action_kind'], $command);
            self::assertSame($changed, $payload['workspace_candidate'], $command);
            self::assertSame('candidate_changed', $payload['status'], $command);
        }
        self::assertSame($state, file_get_contents($statePath), 'Routing alone never changes execution state.');
        [$exit, $recovered] = $this->pipeline(['recover', 'VER-1', '--candidate', $changed, '--workspace=' . $this->run->root]);
        self::assertSame(0, $exit, json_encode($recovered, JSON_THROW_ON_ERROR));
        self::assertSame('build', $recovered['current_stage']);
        self::assertSame(['src/Foo.php'], $this->state()->recoveryHistory[0]['changed_files']);
        self::assertSame("unrelated\n", file_get_contents($this->run->root . '/foreign.txt'));
        self::assertSame($indexBefore, $this->run->git($this->run->root, 'write-tree'));
    }

    public function testAForeignOutOfScopeEditDoesNotTurnAnUnadoptedCandidateIntoRecovery(): void
    {
        $gateway = new ExecutionGateway($this->run->root);
        self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $this->run->workspace)->complete());
        file_put_contents($this->run->root . '/README.md', "Unrelated owner-checkout change.\n");

        self::assertNull($gateway->candidateDrift('VER-1'));
        self::assertTrue($gateway->candidateAwaitingAdoption('VER-1'));
        [, $status] = $this->pipeline(['status', 'VER-1']);
        self::assertSame('host_work', $status['next_action_kind']);
        self::assertStringContainsString('adopt the reviewed candidate', $status['next_action']);
        $failure = $this->closeFailure();
        self::assertSame('execution_review', $failure['gate']);
        self::assertStringContainsString('adopt the reviewed candidate', $failure['detail']);
    }

    public function testRevertingTheAdoptedCandidateInTheOwnerCheckoutBlocksClose(): void
    {
        $gateway = new ExecutionGateway($this->run->root);
        self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $this->run->workspace)->complete());
        $base = (string) file_get_contents($this->run->root . '/src/Foo.php');
        $this->copyWorkspaceSourceIntoRoot();
        self::assertFalse($gateway->candidateAwaitingAdoption('VER-1'));

        file_put_contents($this->run->root . '/src/Foo.php', $base);

        self::assertTrue($gateway->candidateAwaitingAdoption('VER-1'));
        self::assertStringContainsString('still holds the base, not the reviewed candidate', $this->closeFailure()['detail']);
    }

    public function testAnInScopeEditNextToForeignOwnerCheckoutFilesCanRecoverAfterVerify(): void
    {
        $gateway = new ExecutionGateway($this->run->root);
        self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $this->run->workspace)->complete());
        $this->copyWorkspaceSourceIntoRoot();
        file_put_contents($this->run->root . '/README.md', "Unrelated owner-checkout change.\n");
        self::assertSame('unchanged', $gateway->observeCandidateDrift('VER-1')[0], 'Verify tolerates foreign files outside the scope.');

        file_put_contents($this->run->root . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 7; }\n");

        $changed = $this->candidate($this->run->root, ['src/Foo.php']);
        self::assertSame(['changed', $changed], $gateway->observeCandidateDrift('VER-1'));
        self::assertSame($changed, $gateway->candidateDrift('VER-1'));
        $failure = $this->closeFailure();
        self::assertSame('execution_review', $failure['gate']);
        self::assertStringContainsString('--candidate ' . $changed, $failure['detail']);
        [$exit, $recovered] = $this->pipeline(['recover', 'VER-1', '--candidate', $changed]);
        self::assertSame(0, $exit, json_encode($recovered, JSON_THROW_ON_ERROR));
        self::assertSame('build', $recovered['current_stage']);
        self::assertSame("Unrelated owner-checkout change.\n", file_get_contents($this->run->root . '/README.md'));
    }

    public function testARunThatResumedVerifyAfterAResolvedFailureCanStillRecoverItsRepairedCandidate(): void
    {
        $broken = new VerifyStageRunFixture();
        try {
            $broken->reachVerifyWith("<?php\nfinal class Foo { this is not php }\n");
            $gateway = new ExecutionGateway($broken->root);
            $failure = $gateway->runDeterministicStage('VER-1', 'verify', $broken->workspace);
            self::assertNotNull($failure->attention);
            $resumed = (new WorkflowHumanDecisionService($broken->root))->resolveAttention('VER-1', $failure->attention->id, 'reviewer', 'Repair the candidate.');
            self::assertSame('verify', $resumed->currentStageId);

            file_put_contents($broken->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 8; }\n");
            $repaired = $gateway->candidateDrift('VER-1', $broken->workspace);
            self::assertNotNull($repaired);

            $level = ob_get_level();
            ob_start();
            try {
                $exit = (new WorkflowPipelineCommand($broken->root))->run(['recover', 'VER-1', '--candidate', $repaired, '--workspace=' . $broken->workspace, '--format=json']);
                $payload = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
            } finally {
                while (ob_get_level() > $level) {
                    ob_end_clean();
                }
            }
            self::assertSame(0, $exit, json_encode($payload, JSON_THROW_ON_ERROR));
            self::assertSame('build', $payload['current_stage'], 'The named recovery command must succeed.');
        } finally {
            $broken->remove();
        }
    }

    public function testAnEditAfterTheLearningDecisionNamesTheSupersedeRouteInsteadOfRecovery(): void
    {
        $gateway = new ExecutionGateway($this->run->root);
        self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $this->run->workspace)->complete());
        $this->copyWorkspaceSourceIntoRoot();
        $this->finish([]);
        $review = (new \voku\AgentLoop\Workflow\WorkflowReviewReportReader($this->run->root))->read('VER-1');
        self::assertIsString($review['sha256']);
        $this->finish(['--reviewed-report-sha256', $review['sha256'], '--by', 'fixture-reviewer']);
        self::assertSame(0, $this->finish(['--learning', 'no_durable_learning', '--by', 'fixture-reviewer']));
        $receipt = (new \voku\AgentLoop\Run\RunVerificationReceiptStore($this->run->root))->find('VER-1');
        self::assertNotNull($receipt);
        $receiptBytes = file_get_contents($receipt->path);
        $stateBytes = file_get_contents((new ExecutionStateStore($this->run->root))->path('VER-1'));

        file_put_contents($this->run->root . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 9; }\n");

        // finish closed the Run, so it is frozen (#1237): the edit is neither a
        // recovery of the reviewed candidate nor a reason to reopen the closed Run.
        self::assertSame(['none', null], $gateway->observeCandidateDrift('VER-1'));
        self::assertNull($gateway->candidateDrift('VER-1'));
        foreach (['status', 'run'] as $command) {
            [$exit, $payload] = $this->pipeline([$command, 'VER-1']);
            self::assertSame(0, $exit, $command . ': ' . json_encode($payload, JSON_THROW_ON_ERROR));
            self::assertSame('complete', $payload['status'], $command);
            self::assertTrue($payload['complete'], $command);
            self::assertSame('none', $payload['next_action'], $command);
            self::assertSame('none', $payload['next_action_kind'], $command);
        }
        $manifest = (new \voku\AgentLoop\Run\RunManifestProjector($this->run->root))->project('VER-1');
        self::assertSame('complete', $manifest->state);
        self::assertSame('none', $manifest->nextAction);
        // The amendment route is a new Contract revision, never the old evidence.
        $amendment = (string) ($manifest->references['closure']['amendment_action'] ?? '');
        self::assertStringContainsString('agent-loop workflow plan VER-1', $amendment);
        self::assertStringContainsString('--supersede', $amendment);
        self::assertSame($receiptBytes, file_get_contents($receipt->path), 'the closed receipt stays untouched');
        self::assertSame($stateBytes, file_get_contents((new ExecutionStateStore($this->run->root))->path('VER-1')), 'no recovery reopened the pipeline');
        [$exit, $recovered] = $this->pipeline(['recover', 'VER-1', '--candidate', $this->candidate($this->run->root)]);
        self::assertSame(1, $exit);
        self::assertStringContainsString('--supersede', (string) $recovered['message']);
    }

    public function testAModeOnlyChangeAfterCloseDoesNotRetractTheRecordedCompletion(): void
    {
        $gateway = new ExecutionGateway($this->run->root);
        self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $this->run->workspace)->complete());
        $this->copyWorkspaceSourceIntoRoot();
        $this->finish([]);
        $review = (new \voku\AgentLoop\Workflow\WorkflowReviewReportReader($this->run->root))->read('VER-1');
        self::assertIsString($review['sha256']);
        $this->finish(['--reviewed-report-sha256', $review['sha256'], '--by', 'fixture-reviewer']);
        self::assertSame(0, $this->finish(['--learning', 'no_durable_learning', '--by', 'fixture-reviewer']));
        self::assertNull($this->pendingFailure());

        self::assertTrue(chmod($this->run->root . '/src/Foo.php', 0o755));

        self::assertNull($this->pendingFailure(), 'The receipt path must not block a closed Run for a mode-only change.');
    }

    /** #1350: the completed-candidate drift check reads the Learning decision through the caller's reader. */
    public function testTheModeOnlyDriftCheckUsesTheCallersLearningDecisionReader(): void
    {
        $gateway = new ExecutionGateway($this->run->root);
        self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $this->run->workspace)->complete());
        $this->copyWorkspaceSourceIntoRoot();
        $this->finish([]);
        $review = (new \voku\AgentLoop\Workflow\WorkflowReviewReportReader($this->run->root))->read('VER-1');
        self::assertIsString($review['sha256']);
        $this->finish(['--reviewed-report-sha256', $review['sha256'], '--by', 'fixture-reviewer']);
        self::assertSame(0, $this->finish(['--learning', 'no_durable_learning', '--by', 'fixture-reviewer']));
        self::assertTrue(chmod($this->run->root . '/src/Foo.php', 0o755));
        $contract = (new TaskContractStore($this->run->root))->load('VER-1');
        $run = (new GovernedRunStore($this->run->root))->findForContract($contract);
        self::assertNotNull($run);
        $store = new RunLearningDecisionStore(WorkflowLearningRoot::forRun($this->run->root, $run));
        $calls = 0;
        $reader = static function () use (&$calls, $store, $run): ?RunLearningDecision {
            ++$calls;

            return $store->find($run->runId);
        };

        $failure = (new WorkflowCloseReadinessInspector($this->run->root))->pendingRecoveredExecutionFailure($contract, $run, $reader);

        self::assertSame(1, $calls, 'the drift check reads the decision through the caller\'s reader');
        self::assertNull($failure, 'the recorded completion is kept, as with its own read');
    }

    public function testRecoveryAtVerifyStaysFailClosedForOutOfScopeChanges(): void
    {
        file_put_contents($this->run->workspace . '/README.md', "Unrelated change.\n");
        $changed = $this->candidate($this->run->workspace);
        $path = (new ExecutionStateStore($this->run->root))->path('VER-1');
        $before = file_get_contents($path);

        [$exit, $payload] = $this->pipeline(['recover', 'VER-1', '--candidate', $changed, '--workspace=' . $this->run->workspace]);

        self::assertSame(1, $exit);
        self::assertStringContainsString('outside approved Contract scope', $payload['message']);
        self::assertSame($before, file_get_contents($path));
        self::assertSame('verify', $this->state()->currentStageId);
    }

    public function testRecoveryIsStillRefusedAtAnAgentStage(): void
    {
        file_put_contents($this->run->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 2; }\n");
        $changed = $this->candidate($this->run->workspace);
        [$exit] = $this->pipeline(['recover', 'VER-1', '--candidate', $changed, '--workspace=' . $this->run->workspace]);
        self::assertSame(0, $exit);
        self::assertSame('build', $this->state()->currentStageId);

        file_put_contents($this->run->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 4; }\n");
        [$exit, $payload] = $this->pipeline(['recover', 'VER-1', '--candidate', $this->candidate($this->run->workspace), '--workspace=' . $this->run->workspace]);

        self::assertSame(1, $exit);
        self::assertStringContainsString('RECOVERY_BLOCKED', $payload['message']);
    }

    public function testAnUnchangedWorkspaceKeepsTodaysBehaviour(): void
    {
        [, $status] = $this->pipeline(['status', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame('in_progress', $status['status']);
        self::assertNull($status['workspace_candidate']);
        self::assertStringStartsWith('agent-loop pipeline run VER-1', $status['next_action']);

        [$exit, $run] = $this->pipeline(['run', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame(0, $exit, json_encode($run, JSON_THROW_ON_ERROR));
        self::assertSame('complete', $run['status'], 'pipeline run uses the status words of pipeline status.');
        self::assertTrue($run['complete']);
        self::assertArrayNotHasKey('workspace_candidate', $run);
    }

    public function testABarePipelineRunAtVerifyNamesTheWorkspaceAndStatusRoutes(): void
    {
        $statePath = (new ExecutionStateStore($this->run->root))->path('VER-1');
        $state = file_get_contents($statePath);
        file_put_contents($this->run->root . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 8; }\n");

        [$exit, $payload] = $this->pipeline(['run', 'VER-1']);

        self::assertNotSame(0, $exit, 'A mismatched candidate at verify still fails.');
        $message = (string) ($payload['message'] ?? json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertStringStartsWith('CANDIDATE_MISMATCH:', $message);
        self::assertStringContainsString('agent-loop pipeline run VER-1 --workspace <that worktree>', $message);
        self::assertStringContainsString('agent-loop pipeline status VER-1 --workspace .', $message);
        self::assertSame($state, file_get_contents($statePath), 'The failed comparison records nothing.');
    }

    /** `pipeline submit --auto-verify` runs verify too: without --workspace it names the same routes as a bare `pipeline run`. */
    public function testAutoVerifyAfterTheLastReviewNamesTheWorkspaceAndStatusRoutes(): void
    {
        $this->run->remove();
        $this->run = new VerifyStageRunFixture();
        $this->run->reachPreReviewWith("<?php\nfinal class Foo { public const int VALUE = 1; }\n", legacyPlan: true);
        $candidate = (new ExecutionGateway($this->run->root))->projection('VER-1')->candidateRevision;

        [$exit, $payload] = $this->pipeline(['submit', 'VER-1', '--outcome', 'pass', '--context-id', 'ctx:review', '--candidate', $candidate, '--artifact', 'src/Foo.php', '--auto-verify']);

        self::assertNotSame(0, $exit, 'A mismatched candidate at verify still fails.');
        $message = (string) ($payload['message'] ?? json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertStringStartsWith('CANDIDATE_MISMATCH: verify workspace ', $message);
        self::assertStringContainsString('agent-loop pipeline run VER-1 --workspace <that worktree>', $message);
        self::assertStringContainsString('agent-loop pipeline status VER-1 --workspace .', $message);
    }

    /** A validation command that edits the candidate is not a candidate that lives elsewhere: no worktree hint. */
    public function testAValidationCommandThatChangesTheCandidateGetsNoWorktreeHint(): void
    {
        $this->run->remove();
        $this->run = new VerifyStageRunFixture();
        $this->run->reachVerifyWith(
            "<?php\nfinal class Foo { public const int VALUE = 1; }\n",
            ["php -r \"file_put_contents('src/Foo.php', PHP_EOL, FILE_APPEND);\""],
        );
        $this->copyWorkspaceSourceIntoRoot();

        [$exit, $payload] = $this->pipeline(['run', 'VER-1']);

        self::assertNotSame(0, $exit);
        $message = (string) ($payload['message'] ?? json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertStringStartsWith('CANDIDATE_MISMATCH: a declared validation command changed', $message);
        self::assertStringNotContainsString('No --workspace was given', $message);
        self::assertStringNotContainsString('--workspace <that worktree>', $message);
    }

    public function testAManualRunIsNeverRoutedToRecovery(): void
    {
        $manual = new VerifyStageRunFixture();
        try {
            $manual->enterWith(ExecutionProfileName::MANUAL);
            file_put_contents($manual->root . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 5; }\n");

            self::assertNull((new ExecutionGateway($manual->root))->candidateDrift('VER-1'));
            foreach (['status', 'run'] as $command) {
                $level = ob_get_level();
                ob_start();
                try {
                    (new WorkflowPipelineCommand($manual->root))->run([$command, 'VER-1', '--format=json']);
                    $payload = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
                } finally {
                    while (ob_get_level() > $level) {
                        ob_end_clean();
                    }
                }
                self::assertTrue($payload['complete'], $command);
                self::assertSame('agent-loop finish VER-1', $payload['next_action'], $command);
            }

            // Called anyway, it is refused, and without a PHP message: the Run has neither a result nor a recovery.
            file_put_contents($manual->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 5; }\n");
            $level = ob_get_level();
            ob_start();
            try {
                $exit = (new WorkflowPipelineCommand($manual->root))->run(['recover', 'VER-1', '--candidate', $manual->candidate(), '--workspace=' . $manual->workspace, '--format=json']);
                $payload = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
            } finally {
                while (ob_get_level() > $level) {
                    ob_end_clean();
                }
            }
            self::assertSame(1, $exit);
            self::assertStringContainsString('RECOVERY_BLOCKED', $payload['message']);
        } finally {
            $manual->remove();
        }
    }

    /** #1487: a Run that accepted no candidate has nothing a worktree could hold; the refusal says so. */
    public function testFinishWithAWorkspaceOnARunWithoutACandidateNamesWhy(): void
    {
        $manual = new VerifyStageRunFixture();
        try {
            $manual->enterWith(ExecutionProfileName::MANUAL);
            $level = ob_get_level();
            ob_start();
            try {
                $exit = (new \voku\AgentLoop\Workflow\HostFrontDoorApplication($manual->root))->run('finish', ['VER-1', '--format=json', '--workspace', $manual->root]);
                $output = (string) ob_get_contents();
            } finally {
                while (ob_get_level() > $level) {
                    ob_end_clean();
                }
            }

            self::assertNotSame(0, $exit);
            self::assertStringContainsString('has no reviewed candidate to observe: this Run has accepted no candidate', $output);
            self::assertStringNotContainsString('(none)', $output);
        } finally {
            $manual->remove();
        }
    }

    public function testDriftBeforeTheCorrectnessReviewStopsTheStageAndRecoveryReopensBuildOnce(): void
    {
        $gateway = $this->reachCorrectnessReview();
        $reviewed = $this->state()->candidateRevision;
        file_put_contents($this->run->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 2; }\n");
        $changed = $this->candidate($this->run->workspace);
        $recover = 'agent-loop pipeline recover VER-1 --candidate ' . $changed . ' --workspace ' . escapeshellarg($this->run->workspace);
        $statePath = (new ExecutionStateStore($this->run->root))->path('VER-1');
        $state = file_get_contents($statePath);

        [, $status] = $this->pipeline(['status', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame('candidate_changed', $status['status']);
        self::assertSame($changed, $status['workspace_candidate']);
        self::assertSame($recover, $status['next_action']);
        self::assertSame('command', $status['next_action_kind']);

        [$exit, $stage] = $this->pipeline(['stage', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame(1, $exit, 'A confirmed drift hands out no review.');
        self::assertSame('candidate_changed', $stage['status']);
        self::assertArrayNotHasKey('prompt', $stage);
        self::assertSame($status['next_action'], $stage['next_action']);
        self::assertSame($status['next_action_kind'], $stage['next_action_kind']);
        [$textExit, $text] = $this->pipelineText(['stage', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame(1, $textExit);
        self::assertStringContainsString('Next: ' . $recover, $text, 'Text names the same next step as JSON.');
        self::assertStringNotContainsString('Stage Prompt', $text);
        self::assertSame($state, file_get_contents($statePath), 'Routing alone never changes execution state.');

        [$exit, $recovered] = $this->pipeline(['recover', 'VER-1', '--candidate', $changed, '--workspace=' . $this->run->workspace]);
        self::assertSame(0, $exit, json_encode($recovered, JSON_THROW_ON_ERROR));
        self::assertSame('build', $recovered['current_stage']);
        [$exit, $again] = $this->pipeline(['recover', 'VER-1', '--candidate', $changed, '--workspace=' . $this->run->workspace]);
        self::assertSame(0, $exit);
        self::assertSame('build', $again['current_stage']);
        self::assertCount(1, $this->state()->recoveryHistory, 'Repeating the same recovery reopens build once.');
        self::assertSame($reviewed, $this->state()->recoveryHistory[0]['previous_candidate_revision']);

        $build = $gateway->prepareStage('VER-1', 'build');
        $gateway->recordStageCandidate(new StageCandidateObservation(
            $build->taskId,
            $build->runId,
            $build->contractRevision,
            $build->executionPlanDigest,
            $build->stageId,
            $build->attempt,
            $build->candidateRevision,
            $this->run->candidate(),
        ));
        $this->run->submit($gateway, $build, StageOutcome::COMPLETED, $this->run->candidate(), 'ctx:build-after-review-recovery');
        self::assertSame('pre-review-validation', $this->state()->currentStageId, 'Pre-review validation runs again for the new candidate.');
        [$exit, $validated] = $this->pipeline(['run', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame(0, $exit, json_encode($validated, JSON_THROW_ON_ERROR));
        self::assertSame('correctness-review', $validated['current_stage']);
        self::assertSame('agent-loop pipeline stage VER-1 --workspace ' . escapeshellarg($this->run->workspace), $validated['next_action'], 'pipeline run hands the named workspace on to the review stage.');
        self::assertSame($changed, $this->state()->candidateRevision);
        [$exit, $fresh] = $this->pipeline(['stage', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame(0, $exit, 'The reviews run again on the recovered candidate.');
        self::assertSame('correctness-review', $fresh['stage_id']);
    }

    public function testDriftBeforeTheBlindspotReviewStopsTheStage(): void
    {
        $gateway = $this->reachCorrectnessReview();
        $candidate = $gateway->projection('VER-1')->candidateRevision;
        $this->run->submit($gateway, $gateway->prepareStage('VER-1', 'correctness-review'), StageOutcome::PASS, $candidate, 'ctx:correctness-before-drift');
        self::assertSame('blindspot-review', $this->state()->currentStageId);
        file_put_contents($this->run->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 5; }\n");
        $changed = $this->candidate($this->run->workspace);

        [$exit, $stage] = $this->pipeline(['stage', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame(1, $exit);
        self::assertSame('candidate_changed', $stage['status']);
        self::assertArrayNotHasKey('prompt', $stage);
        self::assertSame('agent-loop pipeline recover VER-1 --candidate ' . $changed . ' --workspace ' . escapeshellarg($this->run->workspace), $stage['next_action']);

        [$exit, $recovered] = $this->pipeline(['recover', 'VER-1', '--candidate', $changed, '--workspace=' . $this->run->workspace]);
        self::assertSame(0, $exit, json_encode($recovered, JSON_THROW_ON_ERROR));
        self::assertSame('build', $recovered['current_stage']);
    }

    public function testFollowingNextActionFromANamedWorkspaceStopsTheNextReviewOnDrift(): void
    {
        $gateway = $this->reachCorrectnessReview();
        $workspace = ' --workspace ' . escapeshellarg($this->run->workspace);

        [$exit, $stage] = $this->pipeline(['stage', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame(0, $exit);
        self::assertStringStartsWith('agent-loop pipeline submit VER-1 ', $stage['next_action']);
        self::assertStringEndsWith($workspace, $stage['next_action'], 'The review submit template keeps the named workspace.');

        $bundle = $gateway->prepareStage('VER-1', 'correctness-review');
        $artifacts = [];
        foreach ($gateway->expectedArtifactCitations($bundle) as $citation) {
            $artifacts[] = '--artifact=' . $citation;
        }
        [$exit, $submitted] = $this->pipeline(['submit', 'VER-1', '--outcome=pass', '--summary=Reviewed.', '--context-id=ctx:correctness-chain', ...$artifacts, '--workspace=' . $this->run->workspace]);
        self::assertSame(0, $exit, json_encode($submitted, JSON_THROW_ON_ERROR));
        self::assertSame('blindspot-review', $this->state()->currentStageId);
        self::assertSame('agent-loop pipeline stage VER-1' . $workspace, $submitted['next_action'], 'submit hands the named workspace on to the next review.');

        file_put_contents($this->run->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 11; }\n");
        [$exit, $next] = $this->pipeline(['stage', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame(1, $exit, 'Following next_action reaches the drift check before the blindspot review.');
        self::assertSame('candidate_changed', $next['status']);
        self::assertArrayNotHasKey('prompt', $next);
    }

    /** A candidate worktree keeps whole-tree identity, unlike the owner checkout (see the shared-checkout tests). */
    public function testAnOutOfScopeDriftInACandidateWorktreeStillStopsTheReview(): void
    {
        $this->reachCorrectnessReview();
        file_put_contents($this->run->workspace . '/README.md', "Unrelated change.\n");

        [, $status] = $this->pipeline(['status', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame('candidate_changed', $status['status']);
        self::assertSame('host_work', $status['next_action_kind']);
        self::assertStringContainsString('README.md', $status['next_action']);
        self::assertStringNotContainsString('pipeline recover', $status['next_action']);

        [$exit, $stage] = $this->pipeline(['stage', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame(1, $exit);
        self::assertArrayNotHasKey('prompt', $stage);
        self::assertSame($status['next_action'], $stage['next_action']);
        self::assertSame('host_work', $stage['next_action_kind']);
    }

    public function testUnrelatedDirtyAndCommittedOwnerFilesDoNotBlockReview(): void
    {
        $this->reachCorrectnessReview();
        $this->copyWorkspaceSourceIntoRoot();
        file_put_contents($this->run->root . '/foreign.txt', "unrelated\n");

        foreach ([false, true] as $commitForeign) {
            if ($commitForeign) {
                $this->run->git($this->run->root, 'add', 'foreign.txt');
                $this->run->git($this->run->root, 'commit', '-qm', 'unrelated task');
            }
            [, $status] = $this->pipeline(['status', 'VER-1', '--workspace=' . $this->run->root]);
            self::assertSame('in_progress', $status['status']);
            [$exit, $stage] = $this->pipeline(['stage', 'VER-1', '--workspace=' . $this->run->root]);
            self::assertSame(0, $exit, json_encode($stage, JSON_THROW_ON_ERROR));
            self::assertArrayHasKey('prompt', $stage);
        }

        $reviewed = $this->state()->candidateRevision;
        foreach (['correctness-review', 'blindspot-review'] as $review) {
            if ($review === 'blindspot-review') {
                [$exit, $stage] = $this->pipeline(['stage', 'VER-1', '--workspace=' . $this->run->root]);
                self::assertSame(0, $exit, json_encode($stage, JSON_THROW_ON_ERROR));
            }
            [$exit, $submitted] = $this->pipeline(['submit', 'VER-1', '--outcome', 'pass', '--summary', 'Reviewed.', '--context-id', 'ctx:' . $review, '--artifact', 'src/Foo.php', '--workspace=' . $this->run->root]);
            self::assertSame(0, $exit, $review . ': ' . json_encode($submitted, JSON_THROW_ON_ERROR));
        }
        self::assertSame('verify', $this->state()->currentStageId);

        $stateBefore = file_get_contents((new ExecutionStateStore($this->run->root))->path('VER-1'));
        [$exit, $recovered] = $this->pipeline(['recover', 'VER-1', '--candidate', $reviewed, '--workspace=' . $this->run->root]);
        self::assertSame(0, $exit, json_encode($recovered, JSON_THROW_ON_ERROR));
        self::assertSame($stateBefore, file_get_contents((new ExecutionStateStore($this->run->root))->path('VER-1')), 'Nothing to recover: the scoped candidate is unchanged.');

        [$exit, $verified] = $this->pipeline(['run', 'VER-1', '--workspace=' . $this->run->root]);
        self::assertSame(0, $exit, json_encode($verified, JSON_THROW_ON_ERROR));
        self::assertTrue($verified['complete']);
        self::assertSame($reviewed, $this->state()->candidateRevision);
        self::assertSame([], $this->state()->recoveryHistory);
        self::assertSame("unrelated\n", file_get_contents($this->run->root . '/foreign.txt'));
    }

    /** Another task editing its own files while validation runs in the shared checkout does not fail this Run. */
    public function testAnOutOfScopeEditWhileInPlaceValidationRunsDoesNotFailTheStage(): void
    {
        $shared = new VerifyStageRunFixture(inPlace: true);
        try {
            $shared->reachPreReviewWith("<?php\nfinal class Foo { public const int VALUE = 1; }\n", ['php -l src/Foo.php', self::WRITE_FOREIGN]);
            $gateway = new ExecutionGateway($shared->root);

            $projection = $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $shared->root);

            self::assertSame('review', $projection->currentStageId);
            $result = $this->lastResult($shared);
            self::assertSame(StageOutcome::PASS->value, $result['outcome']);
            self::assertStringContainsString('Files outside the approved scope changed in the shared checkout while the declared validation ran', $result['summary']);
            self::assertStringContainsString('in-place validation does not isolate a Run', $result['summary']);
            self::assertSame("written by another task\n", file_get_contents($shared->root . '/foreign.txt'));
        } finally {
            $shared->remove();
        }
    }

    /**
     * The reuse receipt is bound to the whole tree, not only to the scope: a command during which another task wrote
     * an out-of-scope file records none, so verify executes it again instead of reusing its result.
     */
    public function testAnOutOfScopeEditWhileInPlaceValidationRunsRecordsNoReuseReceiptForThatCommand(): void
    {
        $shared = new VerifyStageRunFixture(inPlace: true);
        try {
            $shared->reachPreReviewWith("<?php\nfinal class Foo { public const int VALUE = 1; }\n", ['php -l src/Foo.php', self::WRITE_FOREIGN]);
            $gateway = new ExecutionGateway($shared->root);
            $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $shared->root);
            self::assertSame(StageOutcome::PASS->value, $this->lastResult($shared)['outcome']);

            $receipts = [];
            foreach (glob($shared->root . '/.agent-loop/runs/VER-1/execution-evidence/*.json') ?: [] as $path) {
                $evidence = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
                if (($evidence['evidence_kind'] ?? null) === ExecutionEvidenceKind::VALIDATION_IDENTITY->value) {
                    $receipts[] = $evidence['source_reference'];
                }
            }
            self::assertSame(['php -l src/Foo.php'], $receipts, 'Only the command during which nothing changed has a receipt.');

            unlink($shared->root . '/foreign.txt');
            $candidate = $gateway->projection('VER-1')->candidateRevision;
            $shared->submit($gateway, $gateway->prepareStage('VER-1', 'review'), StageOutcome::PASS, $candidate, 'ctx:review');
            self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $shared->root)->complete());

            $summary = $this->lastResult($shared)['summary'];
            self::assertStringContainsString('[REUSED] php -l src/Foo.php', $summary);
            self::assertStringNotContainsString('[REUSED] ' . self::WRITE_FOREIGN, $summary);
            self::assertStringContainsString('[OK] ' . self::WRITE_FOREIGN, $summary);
        } finally {
            $shared->remove();
        }
    }

    /**
     * A receipt binds the whole tree its own command started from, not the tree at stage start: a command that runs
     * after an earlier one changed an out-of-scope file, and changes nothing itself, still records its receipt.
     */
    public function testACommandAfterAnOutOfScopeChangeRecordsAReceiptForTheTreeItStartedFrom(): void
    {
        $shared = new VerifyStageRunFixture(inPlace: true);
        try {
            $shared->reachPreReviewWith("<?php\nfinal class Foo { public const int VALUE = 1; }\n", [self::WRITE_FOREIGN, 'php -l src/Foo.php']);
            $gateway = new ExecutionGateway($shared->root);
            $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $shared->root);
            self::assertSame(StageOutcome::PASS->value, $this->lastResult($shared)['outcome']);

            self::assertSame(['php -l src/Foo.php'], $this->validationReceipts($shared));
        } finally {
            $shared->remove();
        }
    }

    /**
     * verify looks a receipt up against the whole tree as it is just before the lookup: an out-of-scope edit made
     * after the stage started (which no longer fails the stage) must not let a command be reused on a changed input.
     */
    public function testVerifyLooksUpReuseAgainstTheCurrentWholeTreeNotTheStageStartTree(): void
    {
        $shared = new VerifyStageRunFixture(inPlace: true);
        try {
            $shared->reachPreReviewWith("<?php\nfinal class Foo { public const int VALUE = 1; }\n", ['php -l src/Foo.php']);
            $gateway = new ExecutionGateway($shared->root);
            $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $shared->root);
            self::assertSame(['php -l src/Foo.php'], $this->validationReceipts($shared));
            $candidate = $gateway->projection('VER-1')->candidateRevision;
            $shared->submit($gateway, $gateway->prepareStage('VER-1', 'review'), StageOutcome::PASS, $candidate, 'ctx:review');

            $bundle = $gateway->prepareStage('VER-1', 'verify');
            $statePath = (new \ReflectionMethod($gateway, 'relativeStateRoot'))->invoke($gateway);
            self::assertTrue($statePath === null || is_string($statePath));
            $identity = new CandidateWorkspaceIdentity();
            // The tree verify observed when it started; another task then edits an out-of-scope file.
            $stageStartTree = $identity->observe($shared->root, $bundle->baseCommit, $statePath);
            file_put_contents($shared->root . '/foreign.txt', 'written by another task' . PHP_EOL);

            $result = (new \ReflectionMethod($gateway, 'runContractValidation'))->invoke(
                $gateway,
                $bundle,
                $shared->root,
                false,
                null,
                $stageStartTree,
                static fn (): string => $identity->observe($shared->root, $bundle->baseCommit, $statePath),
            );
            self::assertIsArray($result);
            self::assertTrue($result['passed']);
            $summary = implode("\n", $result['summary']);
            self::assertStringNotContainsString('[REUSED] php -l src/Foo.php', $summary);
            self::assertStringContainsString('[OK] php -l src/Foo.php', $summary);
        } finally {
            $shared->remove();
        }
    }

    /** A change to the Run's own scope while validation runs invalidates the evidence: no PASS, no reuse receipt. */
    public function testAnInScopeEditWhileInPlaceValidationRunsFailsTheStage(): void
    {
        $shared = new VerifyStageRunFixture(inPlace: true);
        try {
            $shared->reachPreReviewWith("<?php\nfinal class Foo { public const int VALUE = 1; }\n", [self::APPEND_TO_CANDIDATE]);
            $gateway = new ExecutionGateway($shared->root);

            $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $shared->root);

            $result = $this->lastResult($shared);
            self::assertSame('pre-review-validation', $result['stage_id']);
            self::assertSame(StageOutcome::FAILED->value, $result['outcome']);
            self::assertStringContainsString('CANDIDATE_MISMATCH: a declared validation command changed the governed candidate', $result['summary']);
            $kinds = array_map(
                static fn (string $path): mixed => json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR)['evidence_kind'] ?? null,
                glob($shared->root . '/.agent-loop/runs/VER-1/execution-evidence/*.json') ?: [],
            );
            self::assertNotContains(ExecutionEvidenceKind::VALIDATION_IDENTITY->value, $kinds, 'No reuse receipt for a candidate that changed.');
            self::assertNotSame('review', $this->state($shared)->currentStageId);
        } finally {
            $shared->remove();
        }
    }

    /** A candidate worktree keeps whole-tree identity: any change there while validation runs fails the stage. */
    public function testAnOutOfScopeEditWhileValidationRunsInACandidateWorktreeStillFailsTheStage(): void
    {
        $worktree = new VerifyStageRunFixture();
        try {
            $worktree->reachPreReviewWith("<?php\nfinal class Foo { public const int VALUE = 1; }\n", ['php -l src/Foo.php', self::WRITE_FOREIGN]);
            $gateway = new ExecutionGateway($worktree->root);

            $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $worktree->workspace);

            $result = $this->lastResult($worktree);
            self::assertSame(StageOutcome::FAILED->value, $result['outcome']);
            self::assertStringContainsString('CANDIDATE_MISMATCH', $result['summary']);
        } finally {
            $worktree->remove();
        }
    }

    /** At verify too, only the scope decides in the owner checkout; the accepted candidate is still re-proved. */
    public function testAnOutOfScopeEditWhileVerifyRunsInTheOwnerCheckoutStillCompletes(): void
    {
        $shared = new VerifyStageRunFixture(inPlace: true);
        try {
            $shared->reachVerifyWith("<?php\nfinal class Foo { public const int VALUE = 1; }\n", ['php -l src/Foo.php', self::WRITE_FOREIGN]);

            self::assertTrue((new ExecutionGateway($shared->root))->runDeterministicStage('VER-1', 'verify', $shared->root)->complete());
            self::assertStringContainsString('Files outside the approved scope changed', $this->lastResult($shared)['summary']);
        } finally {
            $shared->remove();
        }
    }

    /** A scoped change before validation stops verify before any declared command runs. */
    public function testAnInScopeEditBeforeVerifyInvokesNoDeclaredCommand(): void
    {
        $shared = new VerifyStageRunFixture(inPlace: true);
        try {
            $shared->reachVerifyWith("<?php\nfinal class Foo { public const int VALUE = 1; }\n", ['php -l src/Foo.php', self::WRITE_SENTINEL]);
            file_put_contents($shared->root . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 2; }\n");
            $level = ob_get_level();
            ob_start();
            try {
                (new WorkflowPipelineCommand($shared->root))->run(['run', 'VER-1', '--workspace=' . $shared->root, '--format=json']);
                $payload = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
            } finally {
                while (ob_get_level() > $level) {
                    ob_end_clean();
                }
            }

            self::assertFileDoesNotExist($shared->root . '/sentinel.txt', 'No declared command ran against the changed candidate.');
            self::assertSame('candidate_changed', $payload['status']);
            self::assertStringStartsWith('agent-loop pipeline recover VER-1 --candidate ', $payload['next_action']);
        } finally {
            $shared->remove();
        }
    }

    public function testAChangedOwnerCheckoutNextToAnUnchangedRunWorktreeIsOnlyAHint(): void
    {
        $this->reachCorrectnessReview();
        file_put_contents($this->run->root . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 9; }\n");
        $statePath = (new ExecutionStateStore($this->run->root))->path('VER-1');
        $state = file_get_contents($statePath);

        [, $status] = $this->pipeline(['status', 'VER-1']);
        self::assertSame('in_progress', $status['status']);
        self::assertSame('agent-loop pipeline stage VER-1', $status['next_action']);
        self::assertNull($status['workspace_candidate']);
        self::assertIsString($status['workspace_hint']);
        self::assertStringContainsString('agent-loop pipeline status VER-1 --workspace', $status['workspace_hint']);
        self::assertStringNotContainsString('pipeline recover', json_encode($status, JSON_THROW_ON_ERROR));

        [$exit, $stage] = $this->pipeline(['stage', 'VER-1']);
        self::assertSame(0, $exit, 'Without a named workspace the review is not blocked.');
        self::assertSame('correctness-review', $stage['stage_id']);
        self::assertArrayHasKey('prompt', $stage);
        self::assertSame($status['workspace_hint'], $stage['workspace_hint']);
        self::assertStringNotContainsString('pipeline recover', $stage['next_action']);

        [, $named] = $this->pipeline(['status', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame('in_progress', $named['status']);
        self::assertSame('agent-loop pipeline stage VER-1 --workspace ' . escapeshellarg($this->run->workspace), $named['next_action'], 'The next stage command keeps the named workspace.');
        self::assertNull($named['workspace_candidate']);
        self::assertNull($named['workspace_hint']);
        [$exit, $namedStage] = $this->pipeline(['stage', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame(0, $exit, 'The unchanged Run worktree lets the review start.');
        self::assertSame('correctness-review', $namedStage['stage_id']);
        self::assertArrayHasKey('prompt', $namedStage);
        self::assertSame($state, file_get_contents($statePath));
    }

    public function testAnOwnerCheckoutThatOnlyAwaitsAdoptionGetsNoHint(): void
    {
        $gateway = $this->reachCorrectnessReview();
        self::assertSame('awaiting_adoption', $gateway->observeCandidateDrift('VER-1')[0], 'The owner checkout still holds the governed base.');

        [, $status] = $this->pipeline(['status', 'VER-1']);
        self::assertSame('in_progress', $status['status']);
        self::assertNull($status['workspace_hint'], 'An owner checkout at the base is the normal worktree setup, not a difference.');
        [$exit, $stage] = $this->pipeline(['stage', 'VER-1']);
        self::assertSame(0, $exit);
        self::assertSame('correctness-review', $stage['stage_id']);
        self::assertNull($stage['workspace_hint']);
        [, $text] = $this->pipelineText(['status', 'VER-1']);
        self::assertStringNotContainsString('Hint:', $text);
    }

    public function testRecoveryAtAReviewStageRefusesUnderTheLockACandidateThatChangedMeanwhile(): void
    {
        $gateway = $this->reachCorrectnessReview();
        $accepted = $gateway->projection('VER-1')->candidateRevision;
        file_put_contents($this->run->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 2; }\n");
        $evaluatedAgainst = $this->candidate($this->run->workspace);
        file_put_contents($this->run->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 3; }\n");
        $observed = $this->candidate($this->run->workspace);
        self::assertNotSame($accepted, $evaluatedAgainst);
        $plan = (new ExecutionPlanStore($this->run->root))->load('VER-1');
        $stateStore = new ExecutionStateStore($this->run->root);
        $statePath = $stateStore->path('VER-1');
        $state = file_get_contents($statePath);

        try {
            // A recovery evaluated against a candidate the state no longer holds, as
            // when another process accepted a new candidate between evaluation and lock.
            $stateStore->recoverCompleted($plan, $evaluatedAgainst, $observed, ['src/Foo.php'], $this->run->workspace);
            self::fail('A review-stage recovery evaluated against a stale accepted candidate must be refused under the lock.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('STALE_CANDIDATE: completed execution candidate changed while recovery was being evaluated.', $exception->getMessage());
        }

        self::assertSame($state, file_get_contents($statePath));
        self::assertSame('correctness-review', $this->state()->currentStageId);
        self::assertSame($accepted, $this->state()->candidateRevision);
        self::assertSame([], $this->state()->recoveryHistory);
    }

    public function testDriftBeforeAReviewStageResumedAfterAttentionStillStopsTheStage(): void
    {
        $gateway = $this->reachCorrectnessReview();
        $candidate = $gateway->projection('VER-1')->candidateRevision;
        $this->run->submit($gateway, $gateway->prepareStage('VER-1', 'correctness-review'), StageOutcome::BLOCKED, $candidate, 'ctx:correctness-blocked');
        $attention = $this->state()->attention;
        self::assertNotNull($attention);
        (new WorkflowHumanDecisionService($this->run->root))->resolveAttention('VER-1', $attention->id, 'reviewer', 'Continue the review.');
        self::assertSame('correctness-review', $this->state()->currentStageId);
        self::assertNull($this->state()->attention);

        file_put_contents($this->run->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 7; }\n");
        $changed = $this->candidate($this->run->workspace);
        $recover = 'agent-loop pipeline recover VER-1 --candidate ' . $changed . ' --workspace ' . escapeshellarg($this->run->workspace);

        [, $status] = $this->pipeline(['status', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame('candidate_changed', $status['status']);
        self::assertSame($recover, $status['next_action']);
        [$exit, $stage] = $this->pipeline(['stage', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame(1, $exit, 'A review resumed after Attention is still a review stage.');
        self::assertArrayNotHasKey('prompt', $stage);
        self::assertSame($recover, $stage['next_action']);

        [$exit, $recovered] = $this->pipeline(['recover', 'VER-1', '--candidate', $changed, '--workspace=' . $this->run->workspace]);
        self::assertSame(0, $exit, json_encode($recovered, JSON_THROW_ON_ERROR));
        self::assertSame('build', $recovered['current_stage']);
    }

    public function testRecoveryAtAReviewStageWaitsForPendingAttention(): void
    {
        $gateway = $this->reachCorrectnessReview();
        $candidate = $gateway->projection('VER-1')->candidateRevision;
        $this->run->submit($gateway, $gateway->prepareStage('VER-1', 'correctness-review'), StageOutcome::BLOCKED, $candidate, 'ctx:correctness-blocked');
        self::assertNotNull($this->state()->attention);
        file_put_contents($this->run->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 6; }\n");
        $statePath = (new ExecutionStateStore($this->run->root))->path('VER-1');
        $state = file_get_contents($statePath);

        [, $status] = $this->pipeline(['status', 'VER-1', '--workspace=' . $this->run->workspace]);
        self::assertSame('waiting_for_attention', $status['status']);
        [$exit, $payload] = $this->pipeline(['recover', 'VER-1', '--candidate', $this->candidate($this->run->workspace), '--workspace=' . $this->run->workspace]);
        self::assertSame(1, $exit);
        self::assertStringContainsString('RECOVERY_BLOCKED', $payload['message']);
        self::assertSame($state, file_get_contents($statePath));
    }

    public function testRecoveryAtAReviewStageRefusesACandidateTheWorkspaceNoLongerHolds(): void
    {
        $this->reachCorrectnessReview();
        file_put_contents($this->run->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 2; }\n");
        $stale = $this->candidate($this->run->workspace);
        file_put_contents($this->run->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 3; }\n");
        $statePath = (new ExecutionStateStore($this->run->root))->path('VER-1');
        $state = file_get_contents($statePath);

        [$exit, $payload] = $this->pipeline(['recover', 'VER-1', '--candidate', $stale, '--workspace=' . $this->run->workspace]);
        self::assertSame(1, $exit);
        self::assertStringContainsString('CANDIDATE_MISMATCH', $payload['message']);
        self::assertSame($state, file_get_contents($statePath));
        self::assertSame('correctness-review', $this->state()->currentStageId);
    }

    public function testRecoveryAtAReviewStageKeepsAClarificationAnswerForTheRebuiltReview(): void
    {
        $gateway = $this->reachCorrectnessReview();
        $candidate = $gateway->projection('VER-1')->candidateRevision;
        $this->run->submit($gateway, $gateway->prepareStage('VER-1', 'correctness-review'), StageOutcome::NEEDS_CLARIFICATION, $candidate, 'ctx:correctness-question');
        $attention = $this->state()->attention;
        self::assertNotNull($attention);
        (new WorkflowHumanDecisionService($this->run->root))->resolveAttention('VER-1', $attention->id, 'reviewer', 'Invented answer: the constant stays public.');
        self::assertStringContainsString('Invented answer', $gateway->prepareStage('VER-1', 'correctness-review')->prompt, 'Without drift the resumed review receives the answer.');

        $buildPrompt = $this->recoverAndRebuild($gateway, 9);

        self::assertStringContainsString("# Pending human response for review correctness-review (clarification_required Attention)\nThis response remains pending until that review runs.", $buildPrompt);
        self::assertStringNotContainsString('capped review', $buildPrompt, 'A clarification answer is not a ruling on a capped review (#1407).');
        self::assertStringContainsString('Invented answer', $gateway->prepareStage('VER-1', 'correctness-review')->prompt, 'Recovery before the resumed review ran keeps the answer for its next run.');
    }

    public function testRecoveryAtAReviewStageKeepsACappedReviewResponseForTheRebuiltReview(): void
    {
        $gateway = $this->reachCorrectnessReview();
        for ($round = 0; $this->state()->attention === null; ++$round) {
            self::assertLessThan(5, $round, 'The review cap raises an Attention.');
            $this->run->submit($gateway, $gateway->prepareStage('VER-1', 'correctness-review'), StageOutcome::CHANGES_REQUIRED, $this->state()->candidateRevision, 'ctx:correctness-' . $round);
            // The round, and with it the review budget, is settled once the other review has its verdict.
            $this->run->submit($gateway, $gateway->prepareStage('VER-1', 'blindspot-review'), StageOutcome::PASS, $this->state()->candidateRevision, 'ctx:blindspot-' . $round);
            if ($this->state()->attention === null) {
                $this->rebuild($gateway, 20 + $round);
            }
        }
        $attention = $this->state()->attention;
        self::assertNotNull($attention);
        (new WorkflowHumanDecisionService($this->run->root))->resolveAttention('VER-1', $attention->id, 'reviewer', 'Invented ruling: keep the value object final.');
        $this->rebuild($gateway, 40);
        self::assertSame('correctness-review', $this->state()->currentStageId);
        self::assertSame([$attention->id], $this->state()->routedReviewAttentionIds);

        $buildPrompt = $this->recoverAndRebuild($gateway, 41);

        self::assertStringContainsString('# Pending human response for capped review correctness-review (review_changes_required Attention)', $buildPrompt);
        self::assertStringContainsString('Invented ruling', $gateway->prepareStage('VER-1', 'correctness-review')->prompt, 'A routed review response survives recovery.');
    }

    public function testRecoveryAtAReviewStageKeepsARoutedValidationResponseForTheRebuiltBuild(): void
    {
        $this->run->remove();
        $this->run = new VerifyStageRunFixture();
        $this->run->reachPreReviewWith("<?php\nbroken 1\n", profile: ExecutionProfileName::STANDARD);
        $gateway = new ExecutionGateway($this->run->root);
        for ($failure = 2; ($attention = $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $this->run->workspace)->attention) === null; ++$failure) {
            self::assertLessThanOrEqual(ExecutionStateStore::MAX_VALIDATION_FAILURES, $failure, 'The validation cap raises an Attention.');
            file_put_contents($this->run->workspace . '/src/Foo.php', "<?php\nbroken {$failure}\n");
            $this->submitBuildCandidate($gateway);
        }
        self::assertNotNull($attention);
        (new WorkflowHumanDecisionService($this->run->root))->resolveAttention('VER-1', $attention->id, 'reviewer', 'Invented validation ruling: fix only the syntax.');
        self::assertSame([$attention->id], $this->state()->routedValidationAttentionIds);
        $this->rebuild($gateway, 50);
        self::assertSame('correctness-review', $this->state()->currentStageId);

        // First-party profiles consume a validation response when that validation
        // passes, before any review runs. A plan whose failed validation routes back
        // to build past a review keeps it pending at the review; model that state.
        $statePath = (new ExecutionStateStore($this->run->root))->path('VER-1');
        $persisted = json_decode((string) file_get_contents($statePath), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($persisted);
        self::assertSame([], $persisted['routed_validation_attention_ids'] ?? []);
        $persisted['routed_validation_attention_ids'] = [$attention->id];
        self::assertNotFalse(file_put_contents($statePath, json_encode($persisted, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)));

        $buildPrompt = $this->recoverAndRebuild($gateway, 51);

        self::assertStringContainsString("# Pending human response for failed validation pre-review-validation\nThis response remains available to the repair stage until its validation passes.", $buildPrompt);
        self::assertStringContainsString('Invented validation ruling: fix only the syntax.', $buildPrompt, 'A routed validation response survives recovery to the rebuilt build.');
        self::assertSame([], $this->state()->routedValidationAttentionIds, 'The passing validation after the rebuild consumes it.');
    }

    /** @return string the rebuilt build's prompt */
    private function recoverAndRebuild(ExecutionGateway $gateway, int $value): string
    {
        file_put_contents($this->run->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = {$value}; }\n");
        [$exit, $recovered] = $this->pipeline(['recover', 'VER-1', '--candidate', $this->candidate($this->run->workspace), '--workspace=' . $this->run->workspace]);
        self::assertSame(0, $exit, json_encode($recovered, JSON_THROW_ON_ERROR));
        self::assertSame('build', $this->state()->currentStageId);

        return $this->submitBuild($gateway);
    }

    private function rebuild(ExecutionGateway $gateway, int $value): void
    {
        file_put_contents($this->run->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = {$value}; }\n");
        $this->submitBuild($gateway);
    }

    /** @return string the submitted build's prompt */
    private function submitBuild(ExecutionGateway $gateway): string
    {
        $prompt = $this->submitBuildCandidate($gateway);
        self::assertSame('correctness-review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $this->run->workspace)->currentStageId);

        return $prompt;
    }

    /** @return string the submitted build's prompt */
    private function submitBuildCandidate(ExecutionGateway $gateway): string
    {
        $build = $gateway->prepareStage('VER-1', 'build');
        $gateway->recordStageCandidate(new StageCandidateObservation(
            $build->taskId,
            $build->runId,
            $build->contractRevision,
            $build->executionPlanDigest,
            $build->stageId,
            $build->attempt,
            $build->candidateRevision,
            $this->run->candidate(),
        ));
        $this->run->submit($gateway, $build, StageOutcome::COMPLETED, $this->run->candidate(), 'ctx:build-' . $build->attempt);

        return $build->prompt;
    }

    private function reachCorrectnessReview(): ExecutionGateway
    {
        $this->run->remove();
        $this->run = new VerifyStageRunFixture();
        $this->run->reachPreReviewWith("<?php\nfinal class Foo { public const int VALUE = 1; }\n", profile: ExecutionProfileName::STANDARD);
        $gateway = new ExecutionGateway($this->run->root);
        self::assertSame('correctness-review', $gateway->runDeterministicStage('VER-1', 'pre-review-validation', $this->run->workspace)->currentStageId);

        return $gateway;
    }

    /**
     * @param list<string> $arguments
     * @return array{0: int, 1: string}
     */
    private function pipelineText(array $arguments): array
    {
        $level = ob_get_level();
        ob_start();
        try {
            $exit = (new WorkflowPipelineCommand($this->run->root))->run($arguments);
            $output = (string) ob_get_clean();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        return [$exit, $output];
    }

    /** @return array{gate: string, detail: string} */
    private function closeFailure(): array
    {
        $contract = (new TaskContractStore($this->run->root))->load('VER-1');
        $run = (new GovernedRunStore($this->run->root))->findForContract($contract);
        self::assertNotNull($run);
        $session = (new SessionStore())->activeForTask((new ProjectLayout($this->run->root))->sessionsRoot(), 'VER-1');
        self::assertNotNull($session);
        $failure = (new WorkflowCloseReadinessInspector($this->run->root))->inspect($contract, $run, $session)->firstFailure();
        self::assertNotNull($failure);

        return $failure;
    }

    /** @return array{string, string, string} HEAD, porcelain status and the ignored sentinel of the owner checkout */
    private function ownerCheckoutState(): array
    {
        return [
            $this->run->git($this->run->root, 'rev-parse', 'HEAD'),
            $this->run->git($this->run->root, 'status', '--porcelain'),
            (string) file_get_contents($this->run->root . '/vendor-sentinel'),
        ];
    }

    /** @return array<string, string> every file below the owner checkout's .agent-loop with its content hash */
    private function ownerRecords(): array
    {
        $records = [];
        $root = $this->run->root . '/.agent-loop';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $records[substr($file->getPathname(), strlen($root))] = (string) hash_file('sha256', $file->getPathname());
            }
        }
        ksort($records);

        return $records;
    }

    /**
     * @param list<string> $options
     * @return array{int, string}
     */
    private function finishOutput(array $options): array
    {
        $level = ob_get_level();
        ob_start();
        try {
            $exit = (new \voku\AgentLoop\Workflow\HostFrontDoorApplication($this->run->root))->run('finish', ['VER-1', '--format=json', ...$options]);

            return [$exit, (string) ob_get_contents()];
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

    /**
     * @param list<string> $options
     * @return array<string, mixed>
     */
    private function finishPayload(array $options): array
    {
        [, $output] = $this->finishOutput($options);
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertIsString($payload['next_action'] ?? null, $output);

        return $payload;
    }

    /**
     * The finish commands of the decision card for `$nextAction` while finish observes `$workspace`.
     *
     * @return list<string>
     */
    private function finishChoiceCommands(string $workspace, string $nextAction): array
    {
        $decision = null;
        \voku\AgentLoop\Workflow\ObservedWorkspace::during($this->run->root, $workspace, function () use (&$decision, $nextAction): int {
            $decision = (new \voku\AgentLoop\Workflow\WorkflowHumanDecisionProjector($this->run->root))->project('VER-1', $nextAction, 'decision_required');

            return 0;
        });
        $choices = is_array($decision) ? ($decision['card']['choices'] ?? null) : null;
        self::assertIsArray($choices, 'a decision card is projected for ' . $nextAction);
        $commands = [];
        foreach ($choices as $choice) {
            $command = is_array($choice) ? ($choice['command'] ?? null) : null;
            if (is_string($command) && str_starts_with($command, 'agent-loop finish ')) {
                $commands[] = $command;
            }
        }

        return $commands;
    }

    /** @param list<string> $options */
    private function finish(array $options): int
    {
        $level = ob_get_level();
        ob_start();
        try {
            return (new \voku\AgentLoop\Workflow\HostFrontDoorApplication($this->run->root))->run('finish', ['VER-1', '--format=json', ...$options]);
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }

    private function pendingFailure(): ?string
    {
        $contract = (new TaskContractStore($this->run->root))->load('VER-1');
        $run = (new GovernedRunStore($this->run->root))->findForContract($contract);
        self::assertNotNull($run);

        return (new WorkflowCloseReadinessInspector($this->run->root))->pendingRecoveredExecutionFailure($contract, $run);
    }

    private function copyWorkspaceSourceIntoRoot(): void
    {
        $source = file_get_contents($this->run->workspace . '/src/Foo.php');
        self::assertIsString($source);
        self::assertNotFalse(file_put_contents($this->run->root . '/src/Foo.php', $source));
    }

    /** @param list<string> $scope */
    private function candidate(string $workspace, array $scope = []): string
    {
        $plan = (new ExecutionPlanStore($this->run->root))->load('VER-1');
        if ($plan->baseCommit === null) {
            throw new RuntimeException('Fixture execution plan has no governed base.');
        }
        $stateRoot = realpath((new ProjectLayout($this->run->root))->stateRoot());
        $root = realpath($this->run->root);
        $relative = is_string($stateRoot) && is_string($root) && str_starts_with($stateRoot, $root . '/') ? substr($stateRoot, strlen($root) + 1) : null;

        return (new \voku\AgentLoop\Execution\CandidateWorkspaceIdentity())->observe($workspace, $plan->baseCommit, $relative, $scope);
    }

    /** @return list<string> the commands that recorded a validation-reuse receipt */
    private function validationReceipts(VerifyStageRunFixture $fixture): array
    {
        $receipts = [];
        foreach (glob($fixture->root . '/.agent-loop/runs/VER-1/execution-evidence/*.json') ?: [] as $path) {
            $evidence = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
            if (is_array($evidence) && ($evidence['evidence_kind'] ?? null) === ExecutionEvidenceKind::VALIDATION_IDENTITY->value && is_string($evidence['source_reference'] ?? null)) {
                $receipts[] = $evidence['source_reference'];
            }
        }
        sort($receipts);

        return $receipts;
    }

    /** @return array<string, mixed> */
    private function lastResult(VerifyStageRunFixture $fixture): array
    {
        $history = $this->state($fixture)->toArray()['history'];
        self::assertIsArray($history);
        $last = end($history);
        self::assertIsArray($last);
        self::assertIsArray($last['result']);

        return $last['result'];
    }

    private function state(?VerifyStageRunFixture $fixture = null): ExecutionState
    {
        $state = (new ExecutionStateStore(($fixture ?? $this->run)->root))->find('VER-1');
        self::assertInstanceOf(ExecutionState::class, $state);

        return $state;
    }

    /**
     * @param list<string> $arguments
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function pipeline(array $arguments): array
    {
        $level = ob_get_level();
        ob_start();
        try {
            $exit = (new WorkflowPipelineCommand($this->run->root))->run([...$arguments, '--format=json']);
            $output = (string) ob_get_clean();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        return [$exit, json_decode($output, true, 512, JSON_THROW_ON_ERROR)];
    }
}
