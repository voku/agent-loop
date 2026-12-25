<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Edit\Verify\MapRefresher;
use voku\AgentLoop\Execution\AcceptedStageResult;
use voku\AgentLoop\Execution\AttentionKind;
use voku\AgentLoop\Execution\AttentionRequest;
use voku\AgentLoop\Execution\ExecutionEvidenceClaim;
use voku\AgentLoop\Execution\ExecutionEvidenceKind;
use voku\AgentLoop\Execution\ExecutionEvidenceStore;
use voku\AgentLoop\Execution\ExecutionPlan;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionProfileSelectionStore;
use voku\AgentLoop\Execution\ExecutionState;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Execution\StageResult;
use voku\AgentLoop\ProjectLayout;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLearning\RunLearningDecision;
use voku\AgentLearning\RunLearningDecisionStatus;
use voku\AgentLearning\RunLearningDecisionStore;
use voku\AgentLoop\Run\CanonicalJson;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunPolicyEvaluation;
use voku\AgentLoop\Run\RunPolicyEvaluator;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\ImplementationSnapshot;
use voku\AgentLoop\Workflow\PostExecutionEvidenceBoundary;
use voku\AgentLoop\Workflow\ReviewAcknowledgementStore;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowCloseCommand;
use voku\AgentLoop\Workflow\WorkflowCloseReadiness;
use voku\AgentLoop\Workflow\WorkflowCloseReadinessInspector;
use voku\AgentLoop\Workflow\WorkflowReviewReportReader;
use voku\AgentLoop\Workflow\WorkflowStatusCommand;
use voku\AgentSession\Session;
use voku\AgentSession\SessionStatus;
use voku\AgentSession\SessionStore;
use voku\AgentSession\ValidationEvidenceStore;
use voku\AgentSession\ValidationStatus;
use voku\AgentLoop\Tests\Support\CachedAgentMapBuilder;
use voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture;
use voku\AgentMap\Index\IndexWriter;

final class WorkflowCloseReadinessStatusTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-close-readiness-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
    }

    protected function tearDown(): void
    {
        $this->rm($this->root);
    }


    public function testOutOfScopeDriftGuidanceNamesEachPathInItsOwnAddScope(): void
    {
        // Ordinary paths keep the exact guidance they had while the paths were re-split from text (#1237).
        self::assertSame(
            'the candidate worktree changed paths outside the approved scope after the reviewed candidate abc: README.md, notes.txt'
            . '; recovery would refuse them, so revert those paths in that worktree, or supersede the Contract with agent-loop workflow plan T-1 --by <actor> --supersede'
            . " --add-scope 'README.md' --add-scope 'notes.txt'",
            WorkflowCloseReadinessInspector::driftGuidance('changed_outside_scope', 'README.md, notes.txt', 'T-1', 'abc', outsideScopePaths: ['README.md', 'notes.txt']),
        );
        // A path that contains ', ' stays one path.
        $guidance = (string) WorkflowCloseReadinessInspector::driftGuidance('changed_outside_scope', 'notes, draft.txt', 'T-1', 'abc', outsideScopePaths: ['notes, draft.txt']);
        self::assertStringEndsWith("--supersede --add-scope 'notes, draft.txt'", $guidance);
        self::assertSame(1, substr_count($guidance, '--add-scope '));
    }

    public function testRecoveredPipelineStatusOutranksAnUnacknowledgedHistoricalReport(): void
    {
        $policy = (new RunPolicyEvaluator())->evaluate('ABC-123', 'governed', [
            'contract' => ['state' => 'approved'],
            'approval' => ['state' => 'current'],
            'session' => ['state' => 'active'],
            'recall' => ['state' => 'compiled'],
            'execution_contract' => ['state' => 'ready'],
            'verification' => [
                'state' => 'blocked',
                'gate' => 'execution_review',
                'reason' => 'recovered execution pipeline: independent review pipeline is incomplete at stage build',
            ],
            'review' => ['state' => 'unacknowledged'],
            'learning' => ['state' => 'stale'],
        ], []);

        self::assertSame('incomplete', $policy->state);
        self::assertFalse($policy->mutationAllowed);
        self::assertFalse($policy->ordinaryCloseAllowed);
        self::assertSame('agent-loop pipeline stage ABC-123', $policy->nextAction);
    }

    public function testMissingPersistedReviewEvidenceStaysOnExecutionReviewGate(): void
    {
        $this->git('init', '-q');
        $this->git('config', 'user.email', 'tests@example.test');
        $this->git('config', 'user.name', 'Tests');
        $this->git('add', 'src/Foo.php');
        $this->git('commit', '-qm', 'base');

        $this->prepareGovernedRun(ValidationStatus::PASSED, 0, ExecutionProfileName::STANDARD);
        $contract = (new TaskContractStore($this->root))->load('ABC-123');
        $run = (new GovernedRunStore($this->root))->findForContract($contract);
        self::assertNotNull($run);
        $plan = (new ExecutionPlanStore($this->root))->prepare($run, $contract);
        self::assertSame('standard', $plan->profile->value);
        self::assertNotNull($plan->baseCommit);
        $candidateTree = $this->git('rev-parse', 'HEAD^{tree}');
        $candidateRevision = 'git-tree-v1:' . $plan->baseCommit . ':' . $candidateTree;

        $sourceContents = file_get_contents($this->root . '/src/Foo.php');
        if (!is_string($sourceContents)) {
            throw new RuntimeException('Unable to read the close-readiness fixture source.');
        }
        $reference = (new ExecutionEvidenceStore($this->root))->record(new ExecutionEvidenceClaim(
            $plan->taskId,
            $plan->runId,
            $plan->contractRevision,
            $plan->digest(),
            'correctness-review',
            1,
            $candidateRevision,
            ExecutionEvidenceKind::ARTIFACT,
            'workspace-file:src/Foo.php',
            'sha256:' . hash('sha256', $sourceContents),
        ));
        $build = new StageResult(
            'fixture:build',
            $plan->taskId,
            $plan->runId,
            $plan->contractRevision,
            $plan->digest(),
            'build',
            1,
            StageOutcome::COMPLETED,
            $candidateRevision,
            [],
            [],
            'Fixture build completed.',
            'ctx:build',
        );
        $correctness = new StageResult(
            'fixture:correctness-review',
            $plan->taskId,
            $plan->runId,
            $plan->contractRevision,
            $plan->digest(),
            'correctness-review',
            1,
            StageOutcome::PASS,
            $candidateRevision,
            [$reference],
            [],
            'Fixture correctness review passed.',
            'ctx:correctness-review',
        );
        $blindspots = new StageResult(
            'fixture:blindspot-review',
            $plan->taskId,
            $plan->runId,
            $plan->contractRevision,
            $plan->digest(),
            'blindspot-review',
            1,
            StageOutcome::PASS,
            $candidateRevision,
            [],
            [],
            'Fixture blind-spot review passed.',
            'ctx:blindspot-review',
        );
        $state = new ExecutionState(
            $plan->taskId,
            $plan->runId,
            $plan->contractRevision,
            $plan->digest(),
            null,
            1,
            $candidateRevision,
            null,
            [
                new AcceptedStageResult($build, null, '2026-10-20T00:00:00+00:00'),
                new AcceptedStageResult($correctness, null, '2026-10-20T00:01:00+00:00'),
                new AcceptedStageResult($blindspots, null, '2026-10-20T00:02:00+00:00'),
            ],
        );
        $stateStore = new ExecutionStateStore($this->root);
        $statePath = $stateStore->path('ABC-123');
        if (!is_dir(dirname($statePath))) {
            mkdir(dirname($statePath), 0o775, true);
        }
        file_put_contents($statePath, json_encode($state->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $evidenceRoot = (new ProjectLayout($this->root))->executionEvidenceRoot('ABC-123');
        $evidenceFiles = glob($evidenceRoot . '/*.json') ?: [];
        self::assertCount(1, $evidenceFiles);
        self::assertTrue(unlink($evidenceFiles[0]));

        [$statusExit, $statusOutput] = $this->runStatus(['--details', '--format=json']);
        $status = json_decode($statusOutput, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(2, $statusExit);
        self::assertSame('blocked', $status['manifest']['state'] ?? null);
        self::assertSame('execution_review', $status['manifest']['references']['verification']['gate'] ?? null);
        self::assertStringContainsString(
            'semantic review stage correctness-review has stale review evidence',
            (string) ($status['manifest']['references']['verification']['reason'] ?? ''),
        );
        $nextAction = (string) ($status['manifest']['next_action'] ?? '');
        self::assertStringContainsString('resolve the blocked independent execution review', $nextAction);
        self::assertStringNotContainsString('pipeline status ABC-123', $nextAction);
        self::assertStringNotContainsString('--reviewed-report-sha256', $nextAction);
        self::assertSame('host_work', $status['policy']['next_action_kind'] ?? null);
    }

    /** @return iterable<string, array{0: bool, 1: bool, 2: list<string>}> */
    public static function staleIntegrityEvidence(): iterable
    {
        yield 'stale validation evidence' => [true, false, ["stale validation evidence for 'vendor/bin/phpunit'"]];
        yield 'stale review evidence' => [false, true, ['stale review evidence']];
        yield 'stale validation and review evidence' => [true, true, ["stale validation evidence for 'vendor/bin/phpunit'", 'stale review evidence']];
    }

    /**
     * GH-1240: a pipeline mid-stage regenerates validation and review
     * evidence itself, so stale evidence must not hide its next stage behind
     * the generic host-work sentence.
     *
     * @param list<string> $expectedIntegrity
     */
    #[DataProvider('staleIntegrityEvidence')]
    public function testInProgressPipelineStageOutranksStaleIntegrityEvidence(
        bool $staleValidation,
        bool $staleReview,
        array $expectedIntegrity,
    ): void {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0, ExecutionProfileName::STANDARD);
        $this->writeExecutionState('correctness-review', null);
        $this->makeIntegrityEvidenceStale($staleValidation, $staleReview);

        $readiness = $this->inspectReadiness();
        self::assertSame(
            ['gate' => 'execution_review', 'detail' => 'independent review pipeline is incomplete at stage correctness-review'],
            $readiness->firstFailure(),
        );
        // The integrity gates are not removed or weakened, only ordered after
        // the actionable stage (the fixture's Learning binding is stale too).
        $integrity = implode("\n", array_map(
            static fn (array $failure): string => $failure['detail'],
            array_filter($readiness->nonWaivableFailures, static fn (array $failure): bool => $failure['gate'] === 'integrity'),
        ));
        foreach ($expectedIntegrity as $expected) {
            self::assertStringContainsString($expected, $integrity);
        }
        if (!$staleReview) {
            self::assertStringNotContainsString('stale review evidence', $integrity);
        }
        if (!$staleValidation) {
            self::assertStringNotContainsString('stale validation evidence', $integrity);
        }

        $this->assertStatusRoutesToThePipelineStage('independent review pipeline is incomplete at stage correctness-review');
    }

    public function testPendingPipelineAttentionOutranksStaleIntegrityEvidence(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0, ExecutionProfileName::STANDARD);
        $this->writeExecutionState(null, new AttentionRequest(
            'attention:fixture',
            'ABC-123',
            $this->runId(),
            AttentionKind::REVIEW_CHANGES_REQUIRED,
            'Fixture review requested changes.',
            'correctness-review',
            '2026-10-20T00:03:00+00:00',
        ));
        $this->makeIntegrityEvidenceStale(true, true);

        self::assertSame(
            ['gate' => 'execution_review', 'detail' => 'independent review pipeline is waiting for Attention'],
            $this->inspectReadiness()->firstFailure(),
        );

        $this->assertStatusRoutesToTheAttention('attention:fixture');
    }

    public function testAnInProgressStageIsReportedWhenTheImplementationSnapshotIsUnavailable(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0, ExecutionProfileName::STANDARD);
        $this->writeExecutionState('correctness-review', null);
        unlink($this->root . '/src/Foo.php');

        $readiness = $this->inspectReadiness();
        self::assertSame(
            [['gate' => 'execution_review', 'detail' => 'independent review pipeline is incomplete at stage correctness-review']],
            $readiness->nonWaivableFailures,
            'An ordinary in-progress pipeline is not hidden behind the unavailable snapshot (#1252).',
        );
        self::assertSame('implementation', $readiness->gateFailures[0]['gate'] ?? null);
    }

    public function testNotStartedPipelineKeepsStaleIntegrityEvidenceFirst(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0, ExecutionProfileName::STANDARD);
        unlink($this->root . '/.agent-loop/runs/ABC-123/execution-state.json');
        $this->makeIntegrityEvidenceStale(true, false);

        $readiness = $this->inspectReadiness();
        self::assertSame('integrity', $readiness->firstFailure()['gate'] ?? null);
        $last = $readiness->nonWaivableFailures[count($readiness->nonWaivableFailures) - 1];
        self::assertSame(
            ['gate' => 'execution_review', 'detail' => 'independent review pipeline has not started'],
            $last,
        );
    }

    public function testFailedValidationStillOutranksAnInProgressPipelineStage(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::FAILED, 1, ExecutionProfileName::STANDARD);
        $this->writeExecutionState('correctness-review', null);

        $readiness = $this->inspectReadiness();
        self::assertSame('validation', $readiness->firstFailure()['gate'] ?? null);
        self::assertSame('execution_review', $readiness->nonWaivableFailures[1]['gate'] ?? null);
    }

    public function testFailedCurrentValidationBlocksStatusWithSameReasonAsClose(): void
    {
        $this->prepareGovernedRun(ValidationStatus::FAILED, 1);

        [$statusExit, $statusOutput] = $this->runStatus(['--details', '--format=json']);
        $status = json_decode($statusOutput, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(2, $statusExit);
        self::assertSame('blocked', $status['manifest']['state'] ?? null);
        self::assertSame('blocked', $status['manifest']['references']['verification']['state'] ?? null);
        self::assertSame('validation', $status['manifest']['references']['verification']['gate'] ?? null);
        $reason = (string) ($status['manifest']['references']['verification']['reason'] ?? '');
        self::assertStringContainsString('vendor/bin/phpunit (failed)', $reason);
        // Naming finish here was the self-loop: finish re-runs the same failing
        // obligation. The canonical step is now the host work that can change it.
        self::assertSame('host_work', $status['manifest']['next_action_kind'] ?? null);
        self::assertStringContainsString(
            'change the implementation',
            (string) ($status['manifest']['next_action'] ?? ''),
        );

        [$closeExit, $closeOutput] = $this->runClose();
        self::assertSame(1, $closeExit);
        self::assertStringContainsString($reason, $closeOutput);
        self::assertStringContainsString('lifecycle state is blocked; session was not closed', $closeOutput);
    }

    public function testPassingCurrentValidationMakesStatusReadyThenCloseComplete(): void
    {
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0);

        [$readyExit, $readyOutput] = $this->runStatus(['--details', '--format=json']);
        $ready = json_decode($readyOutput, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(0, $readyExit);
        self::assertSame('ready_to_close', $ready['manifest']['state'] ?? null);
        self::assertSame('ready', $ready['manifest']['references']['verification']['state'] ?? null);
        self::assertSame('agent-loop finish ABC-123', $ready['manifest']['next_action'] ?? null);

        [$closeExit, $closeOutput] = $this->runClose();
        self::assertSame(0, $closeExit, $closeOutput);

        [$completeExit, $completeOutput] = $this->runStatus(['--details', '--format=json']);
        $complete = json_decode($completeOutput, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(0, $completeExit);
        self::assertSame('complete', $complete['manifest']['state'] ?? null);
        self::assertSame('passed', $complete['manifest']['references']['verification']['state'] ?? null);
        self::assertSame('none', $complete['manifest']['next_action'] ?? null);
    }

    public function testEmptyEditBundleDirectoryDoesNotBlockClose(): void
    {
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0);
        mkdir($this->root . '/.agent-loop/edit/ABC-123', 0o775, true);

        [$readyExit, $readyOutput] = $this->runStatus(['--details', '--format=json']);
        $ready = json_decode($readyOutput, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(0, $readyExit);
        self::assertSame('ready_to_close', $ready['manifest']['state'] ?? null);

        [$closeExit, $closeOutput] = $this->runClose();
        self::assertSame(0, $closeExit, $closeOutput);
    }

    /** The hand edit of a caller, for example: nothing else in the closing check asks whether the verdict is still about the sources. */
    public function testAChangeAfterThePassedEditVerificationBlocksClose(): void
    {
        file_put_contents($this->root . '/src/Caller.php', "<?php\nfinal class Caller {}\n");
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0);
        $bundle = $this->root . '/.agent-loop/edit/ABC-123';
        mkdir($bundle, 0o775, true);
        file_put_contents($bundle . '/verification-result.json', json_encode(['status' => 'passed']));
        (new IndexWriter())->write(CachedAgentMapBuilder::build($this->root, ['src']), $bundle . '/' . MapRefresher::FILE_NAME);
        self::assertTrue($this->inspectReadiness()->isReady());

        file_put_contents($this->root . '/src/Caller.php', "<?php\nfinal class Caller {\n");
        [$exit, $output] = $this->runClose();

        self::assertSame(1, $exit);
        self::assertStringContainsString('src/Caller.php changed after the edit verification of bundle ABC-123; run `agent-loop edit verify --bundle=.agent-loop/edit/ABC-123 --run-commands` again', $output);
    }

    public function testMultiPlanEditBundlesAllVerifiedPassCloseGate(): void
    {
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0);
        mkdir($this->root . '/.agent-loop/edit/ABC-123-plan1', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/edit/ABC-123-plan1/execution.json', '{}');
        file_put_contents($this->root . '/.agent-loop/edit/ABC-123-plan1/verification-result.json', json_encode(['status' => 'passed']));

        mkdir($this->root . '/.agent-loop/edit/ABC-123-plan2', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/edit/ABC-123-plan2/execution.json', '{}');
        file_put_contents($this->root . '/.agent-loop/edit/ABC-123-plan2/verification-result.json', json_encode(['status' => 'passed']));

        [$readyExit, $readyOutput] = $this->runStatus(['--details', '--format=json']);
        $ready = json_decode($readyOutput, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(0, $readyExit);
        self::assertSame('ready_to_close', $ready['manifest']['state'] ?? null);

        [$closeExit, $closeOutput] = $this->runClose();
        self::assertSame(0, $closeExit, $closeOutput);
    }

    public function testMultiPlanEditBundlesWithOneFailingBlocksClose(): void
    {
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0);
        mkdir($this->root . '/.agent-loop/edit/ABC-123-plan1', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/edit/ABC-123-plan1/execution.json', '{}');
        file_put_contents($this->root . '/.agent-loop/edit/ABC-123-plan1/verification-result.json', json_encode(['status' => 'passed']));

        mkdir($this->root . '/.agent-loop/edit/ABC-123-plan2', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/edit/ABC-123-plan2/execution.json', '{}');
        // missing verification-result.json

        [$readyExit, $readyOutput] = $this->runStatus(['--details', '--format=json']);
        $ready = json_decode($readyOutput, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(2, $readyExit);
        self::assertSame('blocked', $ready['manifest']['state'] ?? null);

        [$closeExit, $closeOutput] = $this->runClose();
        self::assertSame(1, $closeExit);
        self::assertStringContainsString('missing verification-result.json for edit bundle ABC-123-plan2', $closeOutput);
    }

    public function testIncompleteScopeVerificationFromAgentEditBlocksClose(): void
    {
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0);
        mkdir($this->root . '/.agent-loop/edit/ABC-123', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/edit/ABC-123/execution.json', '{}');
        // The Git-free verdict agent-edit 0.2 can produce: Map-indexed files were observed, files outside the Map index were not.
        file_put_contents($this->root . '/.agent-loop/edit/ABC-123/verification-result.json', json_encode([
            'status' => 'incomplete',
            'changed_files' => ['src/Service.php'],
            'scope' => [
                'status' => 'scope_unproven',
                'changed_files_source' => 'map_manifest_diff',
                'proven' => 'map_indexed_files',
                'unproven' => 'files_outside_map_index',
            ],
        ], JSON_THROW_ON_ERROR));

        [$readyExit, $readyOutput] = $this->runStatus(['--details', '--format=json']);
        $ready = json_decode($readyOutput, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(2, $readyExit);
        self::assertSame('blocked', $ready['manifest']['state'] ?? null);

        [$closeExit, $closeOutput] = $this->runClose();
        self::assertSame(1, $closeExit);
        self::assertStringContainsString('edit verification status incomplete for edit bundle ABC-123', $closeOutput);
    }

    public function testOpenResidueFromAgentEditBlocksCloseAndExplainsTheNextStep(): void
    {
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0);
        mkdir($this->root . '/.agent-loop/edit/ABC-123', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/edit/ABC-123/execution.json', '{}');
        // agent-edit 0.3: the PHP edit passed, but docs/templates still mention the old symbol.
        file_put_contents($this->root . '/.agent-loop/edit/ABC-123/verification-result.json', json_encode([
            'status' => 'incomplete',
            'changed_files' => ['src/Service.php'],
            'residue' => [
                'status' => 'open',
                'open' => 2,
                'historical' => 1,
                'references' => [['path' => 'README.md', 'line' => 3, 'confidence' => 'class_member_qualified', 'matched' => 'Service::oldName']],
            ],
        ], JSON_THROW_ON_ERROR));

        [$closeExit, $closeOutput] = $this->runClose();

        self::assertSame(1, $closeExit);
        self::assertStringContainsString('2 non-historical Markdown/template mention(s) of the old symbol remain', $closeOutput);
        self::assertStringContainsString('--accept-residue=REASON', $closeOutput);

        // Accepted with a recorded reason: agent-edit reports passed and the gate opens.
        file_put_contents($this->root . '/.agent-loop/edit/ABC-123/verification-result.json', json_encode([
            'status' => 'passed',
            'residue' => ['status' => 'accepted', 'open' => 2, 'historical' => 1, 'disposition' => 'docs follow-up'],
        ], JSON_THROW_ON_ERROR));
        [$acceptedExit, $acceptedOutput] = $this->runClose();
        self::assertStringNotContainsString('edit verification status', $acceptedOutput, $acceptedOutput);
        self::assertSame(0, $acceptedExit, $acceptedOutput);
    }

    public function testOpenResidueIsProjectedAsStructuredHostWork(): void
    {
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0);
        mkdir($this->root . '/.agent-loop/edit/ABC-123', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/edit/ABC-123/execution.json', '{}');
        file_put_contents($this->root . '/.agent-loop/edit/ABC-123/verification-result.json', json_encode([
            'status' => 'incomplete',
            'residue' => [
                'status' => 'open',
                'open' => 1,
                'historical' => 2,
                'truncated' => false,
                'references' => [[
                    'kind' => 'markdown_reference', 'confidence' => 'class_member_qualified', 'path' => 'README.md', 'line' => 3,
                    'start_file_pos' => 5, 'end_file_pos' => 21, 'matched' => 'Service::oldName', 'historical' => false,
                ]],
            ],
        ], JSON_THROW_ON_ERROR));

        [$exit, $output] = $this->runStatus(['--details', '--format=json']);
        $status = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(2, $exit);
        self::assertSame('host_work', $status['policy']['next_action_kind']);
        self::assertNull($status['policy']['next_action_invocation']);
        self::assertStringContainsString('manifest.references.verification.host_work', $status['policy']['next_action']);

        $work = $status['manifest']['references']['verification']['host_work'];
        self::assertSame('edit_residue', $work['kind']);
        self::assertSame('.agent-loop/edit/ABC-123', $work['bundles'][0]['bundle']);
        self::assertSame(1, $work['bundles'][0]['open']);
        self::assertSame(2, $work['bundles'][0]['historical']);
        self::assertEquals(
            ['path' => 'README.md', 'line' => 3, 'confidence' => 'class_member_qualified', 'matched' => 'Service::oldName', 'start_file_pos' => 5, 'end_file_pos' => 21],
            $work['bundles'][0]['references'][0],
        );
        $paths = array_column($work['bundles'][0]['completion_paths'], null, 'path');
        self::assertSame(['edit', 'refactor', 'verify', '--bundle=.agent-loop/edit/ABC-123'], $paths['fix_and_reverify']['invocation']['arguments']);
        self::assertFalse($paths['fix_and_reverify']['invocation']['template']);
        self::assertSame('--accept-residue=<reason>', $paths['accept_residue']['invocation']['arguments'][4]);
        self::assertTrue($paths['accept_residue']['invocation']['template']);
    }

    public function testAnIncompleteResultWithoutResidueGetsNoResidueHostWork(): void
    {
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0);
        mkdir($this->root . '/.agent-loop/edit/ABC-123', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/edit/ABC-123/execution.json', '{}');
        file_put_contents($this->root . '/.agent-loop/edit/ABC-123/verification-result.json', json_encode([
            'status' => 'incomplete',
            'scope' => ['status' => 'scope_unproven'],
        ], JSON_THROW_ON_ERROR));

        [, $output] = $this->runStatus(['--details', '--format=json']);
        $status = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        self::assertArrayNotHasKey('host_work', $status['manifest']['references']['verification']);
        self::assertStringNotContainsString('host_work', $status['policy']['next_action']);
    }

    public function testWhitespaceCompilationIdIsNotAcceptedAsIdentifyingACompilation(): void
    {
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0);

        // The owner reader reports the empty string as an absent compilation
        // id but returns a whitespace-only one unchanged. Selected guidance
        // may not be matched against outcome records under such an id.
        file_put_contents(
            $this->root . '/.agent-loop/recall/ABC-123/meta.json',
            json_encode([
                'task_id' => 'ABC-123',
                'compilation_id' => '   ',
                'selected_guidance' => ['guidance.readiness-fixture'],
                'selected_constraints' => [],
                'output_hashes' => [],
            ], JSON_THROW_ON_ERROR),
        );

        [$closeExit, $closeOutput] = $this->runClose();

        self::assertSame(1, $closeExit, $closeOutput);
        self::assertStringContainsString('selected guidance without a compilation id', $closeOutput);
        self::assertStringNotContainsString('missing explicit recall outcome for', $closeOutput);
    }

    public function testMissingRecallSelectionLogRoutesToTheDraftLoggingThatCanAdvanceIt(): void
    {
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0);
        file_put_contents(
            $this->root . '/.agent-loop/recall/ABC-123/meta.json',
            json_encode([
                'task_id' => 'ABC-123',
                'compilation_id' => 'readiness-fixture',
                'selected_guidance' => ['guidance.readiness-fixture'],
                'selected_constraints' => [],
                'output_hashes' => [],
            ], JSON_THROW_ON_ERROR),
        );
        file_put_contents(
            $this->root . '/.agent-loop/recall/ABC-123/recall-log.draft.json',
            "{}\n",
        );

        [$statusExit, $statusOutput] = $this->runStatus(['--details', '--format=json']);
        $status = json_decode($statusOutput, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(2, $statusExit);
        self::assertSame('recall_outcomes', $status['manifest']['references']['verification']['gate'] ?? null);
        self::assertSame(RunPolicyEvaluation::KIND_COMMAND_TEMPLATE, $status['manifest']['next_action_kind'] ?? null);
        $action = (string) ($status['manifest']['next_action'] ?? '');
        // The completed draft goes back through finish, so the same invocation
        // that logs the selection events can also close the Run.
        self::assertStringContainsString('agent-loop finish ABC-123 --recall-outcome-draft', $action);
        self::assertStringContainsString('.agent-loop/recall/ABC-123/recall-log.draft.json', $action);
        self::assertStringContainsString('--by <actor> --commit <commit>', $action);
        self::assertStringNotContainsString('agent-loop recall log-outcome', $action);
        self::assertStringNotContainsString('workflow status', $action);
    }

    /**
     * GH-1252: a Learning decision bound to an older implementation is the only
     * stale evidence; it is reported through the integrity gate, not through the
     * post-execution evidence boundary, and an in-progress stage still goes first.
     */
    public function testStaleLearningBindingAloneStaysBehindAnInProgressStage(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0, ExecutionProfileName::STANDARD);
        $this->writeExecutionState('correctness-review', null);
        $this->recordLearningDecisionForAnotherImplementation();

        $readiness = $this->inspectReadiness();
        self::assertNotNull($readiness->boundary);
        self::assertSame([], $readiness->boundary->integrityFailures());
        self::assertCount(2, $readiness->nonWaivableFailures);
        self::assertSame(
            ['gate' => 'execution_review', 'detail' => 'independent review pipeline is incomplete at stage correctness-review'],
            $readiness->nonWaivableFailures[0],
        );
        self::assertSame('integrity', $readiness->nonWaivableFailures[1]['gate']);
        self::assertStringStartsWith('stale Learning decision: current Contract revision 1 / implementation ', $readiness->nonWaivableFailures[1]['detail']);

        $this->assertStatusRoutesToThePipelineStage('independent review pipeline is incomplete at stage correctness-review');
    }

    public function testStaleLearningBindingAloneOutranksANotStartedPipeline(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0, ExecutionProfileName::STANDARD);
        unlink($this->root . '/.agent-loop/runs/ABC-123/execution-state.json');
        $this->recordLearningDecisionForAnotherImplementation();

        $readiness = $this->inspectReadiness();
        self::assertNotNull($readiness->boundary);
        self::assertSame([], $readiness->boundary->integrityFailures());
        self::assertCount(2, $readiness->nonWaivableFailures);
        self::assertSame('integrity', $readiness->nonWaivableFailures[0]['gate']);
        self::assertStringStartsWith('stale Learning decision: ', $readiness->nonWaivableFailures[0]['detail']);
        self::assertSame(
            ['gate' => 'execution_review', 'detail' => 'independent review pipeline has not started'],
            $readiness->nonWaivableFailures[1],
        );

        [$manifest, $policy] = $this->projectManifestAndPolicy();
        $verification = $manifest['verification'];
        self::assertSame('integrity', $verification['gate'] ?? null);
        self::assertStringStartsWith('stale Learning decision: ', (string) ($verification['reason'] ?? ''));
        // GH-1252 follow-up 1: the not-started pipeline does not take the
        // route; the decision is re-taken first. With the review acknowledged
        // the stale binding stays an integrity entry (stale evidence), and the
        // verification reference names the policy's Learning template.
        self::assertTrue($readiness->firstFailureIsStaleLearningBinding());
        self::assertSame(RunPolicyEvaluation::KIND_COMMAND_TEMPLATE, $policy->nextActionKind);
        self::assertSame(
            'agent-loop finish ABC-123 --learning <no_durable_learning|findings_recorded|follow_up_required> --by <actor> [--finding <finding-id> ...] [--follow-up-ref <follow-up-ref>]',
            $policy->nextAction,
        );
        self::assertSame($policy->nextAction, $verification['action'] ?? null);
        self::assertNotNull($policy->nextActionInvocation);
        self::assertSame($policy->nextActionInvocation->toArray(), $verification['action_invocation'] ?? null);
    }

    /** Before the acknowledgement the stale binding keeps workflow status, and the policy routes the acknowledgement. */
    public function testStaleLearningBindingWithAnUnacknowledgedReviewKeepsWorkflowStatus(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0);
        $this->recordLearningDecisionForAnotherImplementation();
        $acknowledgement = (new ReviewAcknowledgementStore($this->root))->path('ABC-123');
        self::assertFileExists($acknowledgement);
        unlink($acknowledgement);

        $readiness = $this->inspectReadiness();
        self::assertTrue($readiness->firstFailureIsStaleLearningBinding());

        [$manifest, $policy] = $this->projectManifestAndPolicy();
        self::assertSame('unacknowledged', $manifest['review']['state'] ?? null);
        self::assertSame('integrity', $manifest['verification']['gate'] ?? null);
        self::assertSame('agent-loop workflow status ABC-123 --format=json', $manifest['verification']['action'] ?? null);
        self::assertSame(
            ['executable' => 'agent-loop', 'arguments' => ['workflow', 'status', 'ABC-123', '--format=json'], 'template' => false],
            $manifest['verification']['action_invocation'] ?? null,
        );
        self::assertStringStartsWith('agent-loop finish ABC-123 --reviewed-report-sha256 sha256:', $policy->nextAction);
    }

    /** Recorded review observations make both templates ask for the no_durable_learning reason alike (D2). */
    public function testStaleLearningBindingWithReviewObservationsAlignsTheObservedTemplate(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0);
        $this->writeExecutionStateWithObservedReview('Budget 0 still admits one target.');
        $this->recordLearningDecisionForAnotherImplementation();

        self::assertTrue($this->inspectReadiness()->firstFailureIsStaleLearningBinding());

        [$manifest, $policy] = $this->projectManifestAndPolicy();
        self::assertSame(['Budget 0 still admits one target.'], $manifest['learning']['review_observations'] ?? null);
        self::assertSame('integrity', $manifest['verification']['gate'] ?? null);
        self::assertSame(
            'agent-loop finish ABC-123 --learning <no_durable_learning|findings_recorded|follow_up_required> --by <actor> [--finding <finding-id> ...] [--follow-up-ref <follow-up-ref>] [--learning-reason <required-for-no_durable_learning:why-the-review-observations-need-no-durable-learning>]',
            $policy->nextAction,
        );
        self::assertSame($policy->nextAction, $manifest['verification']['action'] ?? null);
        self::assertNotNull($policy->nextActionInvocation);
        self::assertSame($policy->nextActionInvocation->toArray(), $manifest['verification']['action_invocation'] ?? null);
    }

    /** Another integrity entry ahead of the stale binding keeps workflow status, even with an acknowledged review. */
    public function testStaleValidationAheadOfAStaleLearningBindingKeepsWorkflowStatus(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0);
        $this->makeIntegrityEvidenceStale(true, false);
        $this->acknowledgeCurrentReport();

        $readiness = $this->inspectReadiness();
        $first = $readiness->firstFailure();
        self::assertNotNull($first);
        self::assertSame('integrity', $first['gate']);
        self::assertStringStartsWith("stale validation evidence for 'vendor/bin/phpunit'", $first['detail']);
        self::assertNotNull($readiness->staleLearningBinding());
        self::assertContains($readiness->staleLearningBinding(), $readiness->nonWaivableFailures);
        self::assertFalse($readiness->firstFailureIsStaleLearningBinding());

        [$manifest] = $this->projectManifestAndPolicy();
        self::assertSame('ok', $manifest['review']['state'] ?? null);
        self::assertSame('agent-loop workflow status ABC-123 --format=json', $manifest['verification']['action'] ?? null);
    }

    /** workflow close --format=json names a runnable next step for an authority violation. */
    public function testCloseJsonNamesWorkflowStatusForAReservedStandingLearningActor(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0);
        $this->writeReservedStandingLearningDecision();

        ob_start();
        $exit = (new WorkflowCloseCommand($this->root))->run(['ABC-123', '--status', 'done', '--format=json']);
        $payload = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(1, $exit);
        self::assertIsArray($payload);
        self::assertSame('learning_authority', $payload['non_waivable_failures'][0]['gate'] ?? null);
        self::assertSame('agent-loop workflow status ABC-123 --format=json', $payload['next_action'] ?? null);
        self::assertSame('command', $payload['next_action_kind'] ?? null);
        self::assertStringContainsString('reserved standing: actor carries no authority', (string) ($payload['error'] ?? ''));
        self::assertStringNotContainsString('finish ABC-123 --learning', (string) ($payload['error'] ?? ''));
    }

    /** #1340 item 1: workflow close names a runnable next step for a first-failing stale Learning binding. */
    public function testCloseJsonNamesWorkflowStatusForAStaleLearningBinding(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0);
        $this->recordLearningDecisionForAnotherImplementation();
        self::assertTrue($this->inspectReadiness()->firstFailureIsStaleLearningBinding());

        $payload = $this->runCloseJson();

        self::assertSame('integrity', $payload['non_waivable_failures'][0]['gate'] ?? null);
        self::assertStringStartsWith('stale Learning decision: ', (string) ($payload['non_waivable_failures'][0]['detail'] ?? ''));
        self::assertSame('agent-loop workflow status ABC-123 --format=json', $payload['next_action'] ?? null);
        self::assertSame('command', $payload['next_action_kind'] ?? null);
        self::assertStringContainsString('stale Learning decision', (string) ($payload['error'] ?? ''));
        self::assertStringContainsString('a named actor must record the Learning decision again', (string) ($payload['error'] ?? ''));
        self::assertStringNotContainsString('stale post-execution evidence', (string) ($payload['error'] ?? ''));
        self::assertStringNotContainsString('finish ABC-123 --learning', (string) ($payload['error'] ?? ''));

        [$exit, $output] = $this->runClose();
        self::assertSame(1, $exit);
        self::assertStringContainsString('[FAIL] workflow close: the Learning decision was recorded on an older evidence boundary', $output);
        self::assertStringNotContainsString('stale post-execution evidence cannot be accepted as risk', $output);
    }

    /** #1340 item 1: another integrity entry ahead of the stale binding keeps the generic close result. */
    public function testCloseJsonKeepsTheGenericResultForOtherStaleIntegrityEvidence(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0);
        $this->makeIntegrityEvidenceStale(true, false);
        $readiness = $this->inspectReadiness();
        self::assertNotNull($readiness->staleLearningBinding());
        self::assertFalse($readiness->firstFailureIsStaleLearningBinding());

        $payload = $this->runCloseJson();

        self::assertSame('integrity', $payload['non_waivable_failures'][0]['gate'] ?? null);
        self::assertStringStartsWith("stale validation evidence for 'vendor/bin/phpunit'", (string) ($payload['non_waivable_failures'][0]['detail'] ?? ''));
        self::assertSame('none', $payload['next_action'] ?? null);
        self::assertSame('host_work', $payload['next_action_kind'] ?? null);
        self::assertSame('stale post-execution evidence cannot be accepted as risk; session was not closed.', $payload['error'] ?? null);
    }

    /**
     * #1340 item 3: a legacy Learning decision that never recorded its own
     * evidence boundary is projected as decided, close readiness reports it as
     * a stale binding, and with the review acknowledged both still name one
     * command through the verification action.
     */
    public function testLegacyUnboundLearningDecisionAlignsTheVerificationActionWithThePolicy(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0);
        $this->recordLegacyUnboundLearningDecision();

        $readiness = $this->inspectReadiness();
        self::assertTrue($readiness->firstFailureIsStaleLearningBinding());
        self::assertStringStartsWith('stale Learning decision: ', (string) ($readiness->staleLearningBinding()['detail'] ?? ''));

        [$manifest, $policy] = $this->projectManifestAndPolicy();
        self::assertSame('decided', $manifest['learning']['state'] ?? null);
        self::assertSame('ok', $manifest['review']['state'] ?? null);
        self::assertSame('integrity', $manifest['verification']['gate'] ?? null);
        self::assertSame(RunPolicyEvaluation::KIND_COMMAND_TEMPLATE, $policy->nextActionKind);
        self::assertSame(
            'agent-loop finish ABC-123 --learning <no_durable_learning|findings_recorded|follow_up_required> --by <actor> [--finding <finding-id> ...] [--follow-up-ref <follow-up-ref>]',
            $policy->nextAction,
        );
        self::assertSame($policy->nextAction, $manifest['verification']['action'] ?? null);
        self::assertNotNull($policy->nextActionInvocation);
        self::assertSame($policy->nextActionInvocation->toArray(), $manifest['verification']['action_invocation'] ?? null);
    }

    /** #1340 item 4: a failed validation put in front moves the recorded stale-binding position with it. */
    public function testFailedValidationAheadOfAStaleLearningBindingMovesItsPosition(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::FAILED, 1);
        $this->recordLearningDecisionForAnotherImplementation();

        $readiness = $this->inspectReadiness();
        self::assertSame('validation', $readiness->firstFailure()['gate'] ?? null);
        self::assertSame(1, $readiness->staleLearningBindingPosition);
        $binding = $readiness->staleLearningBinding();
        self::assertNotNull($binding);
        self::assertSame($readiness->nonWaivableFailures[1], $binding);
        self::assertSame('integrity', $binding['gate']);
        self::assertStringStartsWith('stale Learning decision: ', $binding['detail']);
        self::assertFalse($readiness->firstFailureIsStaleLearningBinding());

        $payload = $this->runCloseJson();
        self::assertSame('validation', $payload['non_waivable_failures'][0]['gate'] ?? null);
        self::assertStringNotContainsString('stale Learning decision', (string) ($payload['error'] ?? ''));
    }

    /** #1340 item 2: close readiness uses the caller's Learning decision reader instead of reading the decision itself. */
    public function testCloseReadinessUsesTheCallersLearningDecisionReaderOnce(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0);
        $contract = (new TaskContractStore($this->root))->load('ABC-123');
        $run = (new GovernedRunStore($this->root))->findForContract($contract);
        self::assertNotNull($run);
        $session = (new SessionStore())->load($this->root . '/.agent-loop/sessions', $run->sessionId);
        $store = new RunLearningDecisionStore($this->root . '/.agent-loop/learning');
        $current = $store->find($run->runId);
        self::assertNotNull($current);
        // The persisted decision is current; only the reader's decision is stale.
        $stale = new RunLearningDecision(
            $current->runId,
            $current->decision,
            $current->decidedBy,
            $current->decidedAt,
            $current->reason,
            $current->findingIds,
            $current->followUpRef,
            $current->path,
            $current->contractRevision,
            'sha256:' . str_repeat('3', 64),
            $current->validationEvidenceSha256,
            $current->reviewEvidenceSha256,
        );
        $calls = 0;
        $reader = static function () use (&$calls, $stale): RunLearningDecision {
            ++$calls;

            return $stale;
        };

        $readiness = (new WorkflowCloseReadinessInspector($this->root))->inspect($contract, $run, $session, $reader);

        self::assertSame(1, $calls);
        self::assertTrue($readiness->firstFailureIsStaleLearningBinding());
        self::assertNull((new WorkflowCloseReadinessInspector($this->root))->inspect($contract, $run, $session)->staleLearningBinding());
    }

    /**
     * #1350 item 1: one projection reads the Learning decision once, and close
     * readiness judges the decision that read returned, not a second read.
     */
    public function testOneProjectionReadsTheLearningDecisionOnceForReadinessAndLearning(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0);
        $contract = (new TaskContractStore($this->root))->load('ABC-123');
        $run = (new GovernedRunStore($this->root))->findForContract($contract);
        self::assertNotNull($run);
        $current = (new RunLearningDecisionStore($this->root . '/.agent-loop/learning'))->find($run->runId);
        self::assertNotNull($current);
        // The persisted decision stays current; only the finder's read is stale,
        // so a second read from the store would see a different decision.
        $stale = new RunLearningDecision(
            $current->runId,
            $current->decision,
            $current->decidedBy,
            $current->decidedAt,
            $current->reason,
            $current->findingIds,
            $current->followUpRef,
            $current->path,
            $current->contractRevision,
            'sha256:' . str_repeat('3', 64),
            $current->validationEvidenceSha256,
            $current->reviewEvidenceSha256,
        );
        $calls = 0;
        $finder = static function () use (&$calls, $stale): RunLearningDecision {
            ++$calls;

            return $stale;
        };

        $manifest = (new RunManifestProjector($this->root, $finder))->project('ABC-123');

        self::assertSame(1, $calls, 'close readiness and the Learning reference share one read');
        self::assertSame('stale', $manifest->references['learning']['state'] ?? null);
        self::assertSame('integrity', $manifest->references['verification']['gate'] ?? null);
        self::assertStringContainsString('stale Learning decision', (string) ($manifest->references['verification']['reason'] ?? ''));
    }

    /** #1340 item 2: an unreadable Learning decision, read once, is still reported by both references. */
    public function testUnreadableLearningDecisionIsReportedByVerificationAndLearning(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0);
        $contract = (new TaskContractStore($this->root))->load('ABC-123');
        $run = (new GovernedRunStore($this->root))->findForContract($contract);
        self::assertNotNull($run);
        $path = (new RunLearningDecisionStore($this->root . '/.agent-loop/learning'))->path($run->runId);
        file_put_contents($path, '{not json');

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');
        $codes = array_column($manifest->disagreements, 'code');

        self::assertContains('learning.unreadable', $codes);
        self::assertContains('verification.readiness_unreadable', $codes);
        self::assertSame('invalid', $manifest->references['learning']['state'] ?? null);
    }

    /** #1340 item 4: the stale binding is identified by its position, not by an entry with the same value. */
    public function testStaleLearningBindingIsIdentifiedByPositionNotByValue(): void
    {
        $entry = ['gate' => 'integrity', 'detail' => 'stale Learning decision: current Contract revision 1 / implementation sha256:x no longer matches the decision evidence boundary'];

        $behind = new WorkflowCloseReadiness(null, [$entry, $entry], [], [], [], 1);
        self::assertSame($entry, $behind->firstFailure());
        self::assertSame($entry, $behind->staleLearningBinding());
        self::assertFalse($behind->firstFailureIsStaleLearningBinding());

        $first = new WorkflowCloseReadiness(null, [$entry, $entry], [], [], [], 0);
        self::assertTrue($first->firstFailureIsStaleLearningBinding());

        $none = new WorkflowCloseReadiness(null, [$entry], [], [], []);
        self::assertNull($none->staleLearningBinding());
        self::assertFalse($none->firstFailureIsStaleLearningBinding());

        $this->expectException(\InvalidArgumentException::class);
        new WorkflowCloseReadiness(null, [$entry], [], [], [], 1);
    }

    /**
     * A plan or state bound to another Run or plan has no pending stage to
     * resume, so it keeps the established ordering behind integrity failures.
     */
    public function testStaleExecutionStateStaysBehindStaleIntegrityEvidence(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0, ExecutionProfileName::STANDARD);
        $this->writeExecutionState('correctness-review', null, 'sha256:' . str_repeat('1', 64));

        // Alone, the stale state is the first failure but has no stage to resume.
        self::assertSame(
            [['gate' => 'execution_review', 'detail' => 'execution state is stale for the current Run and execution plan']],
            $this->inspectReadiness()->nonWaivableFailures,
        );
        $route = $this->assertStatusDoesNotRouteToPipelineStatus('execution_review');
        self::assertSame(RunPolicyEvaluation::KIND_HOST_WORK, $route['next_action_kind']);
        self::assertStringContainsString('resolve the blocked independent execution review', $route['next_action']);

        $this->makeIntegrityEvidenceStale(true, false);

        $readiness = $this->inspectReadiness();
        $first = $readiness->firstFailure();
        self::assertNotNull($first);
        self::assertSame('integrity', $first['gate']);
        self::assertStringStartsWith("stale validation evidence for 'vendor/bin/phpunit'", $first['detail']);
        self::assertSame(
            ['gate' => 'execution_review', 'detail' => 'execution state is stale for the current Run and execution plan'],
            $readiness->nonWaivableFailures[count($readiness->nonWaivableFailures) - 1],
        );

        $this->assertStatusRoutesToReviewAcknowledgement();
    }

    public function testStaleExecutionPlanStaysBehindStaleIntegrityEvidence(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0);
        $this->writeExecutionState('correctness-review', null);
        $this->rebindExecutionPlanToAnotherRun();

        self::assertSame(
            [['gate' => 'execution_review', 'detail' => 'execution plan is stale for the current Run and Contract']],
            $this->inspectReadiness()->nonWaivableFailures,
        );
        $route = $this->assertStatusDoesNotRouteToPipelineStatus('execution_review');
        self::assertSame(RunPolicyEvaluation::KIND_HOST_WORK, $route['next_action_kind']);
        self::assertStringContainsString('resolve the blocked independent execution review', $route['next_action']);

        $this->makeIntegrityEvidenceStale(true, false);

        $readiness = $this->inspectReadiness();
        self::assertSame('integrity', $readiness->firstFailure()['gate'] ?? null);
        self::assertSame(
            ['gate' => 'execution_review', 'detail' => 'execution plan is stale for the current Run and Contract'],
            $readiness->nonWaivableFailures[count($readiness->nonWaivableFailures) - 1],
        );

        $this->assertStatusRoutesToReviewAcknowledgement();
    }

    public function testManualProfileHasNoExecutionReviewGateAndKeepsIntegrityFirst(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0, ExecutionProfileName::MANUAL);
        self::assertSame(ExecutionProfileName::MANUAL, $this->prepareExecutionPlan()->profile);
        $this->makeIntegrityEvidenceStale(true, false);

        $readiness = $this->inspectReadiness();
        self::assertSame('integrity', $readiness->firstFailure()['gate'] ?? null);
        self::assertSame(
            [],
            array_values(array_filter(
                $readiness->nonWaivableFailures,
                static fn (array $failure): bool => $failure['gate'] === 'execution_review',
            )),
        );

        $this->assertStatusRoutesToReviewAcknowledgement();
    }

    public function testDeterministicVerifyStageOutranksStaleIntegrityEvidence(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0, ExecutionProfileName::STANDARD);
        $this->writeExecutionState('verify', null);
        $this->makeIntegrityEvidenceStale(true, true);

        $readiness = $this->inspectReadiness();
        self::assertSame(
            ['gate' => 'execution_review', 'detail' => 'independent review pipeline is incomplete at stage verify'],
            $readiness->firstFailure(),
        );
        self::assertSame('integrity', $readiness->nonWaivableFailures[1]['gate'] ?? null);

        $this->assertStatusRoutesToThePipelineStage('independent review pipeline is incomplete at stage verify');
    }

    public function testValidationConflictAttentionOutranksStaleIntegrityWhenSessionValidationPassed(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0, ExecutionProfileName::STANDARD);
        $this->writeExecutionState(null, $this->validationConflict());
        $this->makeIntegrityEvidenceStale(false, true);

        $readiness = $this->inspectReadiness();
        self::assertSame(
            ['gate' => 'execution_review', 'detail' => 'independent review pipeline is waiting for Attention'],
            $readiness->firstFailure(),
        );
        self::assertSame('integrity', $readiness->nonWaivableFailures[1]['gate'] ?? null);

        $this->assertStatusRoutesToTheAttention('attention:validation-conflict');
    }

    public function testFailedSessionValidationOutranksValidationConflictAttention(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::FAILED, 1, ExecutionProfileName::STANDARD);
        $this->writeExecutionState(null, $this->validationConflict());

        $readiness = $this->inspectReadiness();
        self::assertSame('validation', $readiness->firstFailure()['gate'] ?? null);
        self::assertSame(
            ['gate' => 'execution_review', 'detail' => 'independent review pipeline is waiting for Attention'],
            $readiness->nonWaivableFailures[1] ?? null,
        );

        $route = $this->assertStatusDoesNotRouteToPipelineStatus('validation');
        self::assertSame(RunPolicyEvaluation::KIND_HOST_WORK, $route['next_action_kind']);
        self::assertStringStartsWith('change the implementation so the declared validation passes: ', $route['next_action']);
    }

    /**
     * GH-1252: a persisted decision by the reserved standing: actor is an
     * authority violation with its own learning_authority gate, not stale
     * integrity evidence. It keeps the integrity entry's position: behind a
     * pending stage, while the manifest marks the Learning reference invalid.
     */
    public function testReservedStandingLearningActorIsListedBehindAPendingStage(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0, ExecutionProfileName::STANDARD);
        $this->writeExecutionState('correctness-review', null);
        $this->writeReservedStandingLearningDecision();

        $readiness = $this->inspectReadiness();
        self::assertSame(
            [
                ['gate' => 'execution_review', 'detail' => 'independent review pipeline is incomplete at stage correctness-review'],
                ['gate' => 'learning_authority', 'detail' => 'Persisted Learning decision uses an unverified reserved standing: actor.'],
            ],
            $readiness->nonWaivableFailures,
        );

        [$manifest, $policy] = $this->projectManifestAndPolicy();
        self::assertSame('invalid', $manifest['learning']['state'] ?? null);
        self::assertStringContainsString('standing:', (string) ($manifest['learning']['reason'] ?? ''));
        self::assertSame('execution_review', $manifest['verification']['gate'] ?? null);
        // The pending stage keeps the route; the Learning template is not offered yet.
        self::assertSame('agent-loop pipeline stage ABC-123', $manifest['verification']['action'] ?? null);
        self::assertSame('agent-loop pipeline stage ABC-123', $policy->nextAction);
        self::assertSame(RunPolicyEvaluation::KIND_COMMAND, $policy->nextActionKind);
    }

    /**
     * Without a pipeline the learning_authority failure is first, and the
     * verification reference names the same finish --learning template, with
     * the same invocation, as the policy next action.
     */
    public function testReservedStandingLearningActorWithoutAPipelineRoutesToTheFinishLearningTemplate(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0);
        $this->writeReservedStandingLearningDecision();

        self::assertSame(
            [['gate' => 'learning_authority', 'detail' => 'Persisted Learning decision uses an unverified reserved standing: actor.']],
            $this->inspectReadiness()->nonWaivableFailures,
        );

        [$manifest, $policy] = $this->projectManifestAndPolicy();
        self::assertSame('invalid', $manifest['learning']['state'] ?? null);
        $verification = $manifest['verification'];
        self::assertSame('blocked', $verification['state'] ?? null);
        self::assertSame('learning_authority', $verification['gate'] ?? null);
        self::assertSame('Persisted Learning decision uses an unverified reserved standing: actor.', $verification['reason'] ?? null);
        self::assertSame(RunPolicyEvaluation::KIND_COMMAND_TEMPLATE, $policy->nextActionKind);
        self::assertSame(
            'agent-loop finish ABC-123 --learning <no_durable_learning|findings_recorded|follow_up_required> --by <actor> [--finding <finding-id> ...] [--follow-up-ref <follow-up-ref>]',
            $policy->nextAction,
        );
        self::assertSame($policy->nextAction, $verification['action'] ?? null);
        self::assertNotNull($policy->nextActionInvocation);
        self::assertSame($policy->nextActionInvocation->toArray(), $verification['action_invocation'] ?? null);

        // workflow close names the authority violation, not stale evidence.
        [$exit, $output] = $this->runClose();
        self::assertSame(1, $exit);
        self::assertStringContainsString('[FAIL] learning_authority: Persisted Learning decision uses an unverified reserved standing: actor.', $output);
        self::assertStringContainsString('reserved standing: actor carries no authority', $output);
        self::assertStringNotContainsString('stale post-execution evidence', $output);
    }

    /** A not-started pipeline stays behind the authority violation, as it stayed behind integrity. */
    public function testReservedStandingLearningActorOutranksANotStartedPipeline(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0, ExecutionProfileName::STANDARD);
        unlink($this->root . '/.agent-loop/runs/ABC-123/execution-state.json');
        $this->writeReservedStandingLearningDecision();

        self::assertSame(
            [
                ['gate' => 'learning_authority', 'detail' => 'Persisted Learning decision uses an unverified reserved standing: actor.'],
                ['gate' => 'execution_review', 'detail' => 'independent review pipeline has not started'],
            ],
            $this->inspectReadiness()->nonWaivableFailures,
        );

        [$manifest, $policy] = $this->projectManifestAndPolicy();
        self::assertSame('learning_authority', $manifest['verification']['gate'] ?? null);
        self::assertSame(RunPolicyEvaluation::KIND_COMMAND_TEMPLATE, $policy->nextActionKind);
        self::assertSame(
            'agent-loop finish ABC-123 --learning <no_durable_learning|findings_recorded|follow_up_required> --by <actor> [--finding <finding-id> ...] [--follow-up-ref <follow-up-ref>]',
            $policy->nextAction,
        );
        self::assertSame($policy->nextAction, $manifest['verification']['action'] ?? null);
        self::assertNotNull($policy->nextActionInvocation);
        self::assertSame($policy->nextActionInvocation->toArray(), $manifest['verification']['action_invocation'] ?? null);
    }

    /**
     * finish --learning refuses until the exact current review report is
     * acknowledged, so the verification reference does not offer the Learning
     * template before then; the policy routes the acknowledgement first.
     */
    public function testReservedStandingLearningActorWithAnUnacknowledgedReviewDoesNotOfferTheLearningTemplate(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0);
        $this->writeReservedStandingLearningDecision();
        $acknowledgement = (new ReviewAcknowledgementStore($this->root))->path('ABC-123');
        self::assertFileExists($acknowledgement);
        unlink($acknowledgement);

        self::assertSame(
            [['gate' => 'learning_authority', 'detail' => 'Persisted Learning decision uses an unverified reserved standing: actor.']],
            $this->inspectReadiness()->nonWaivableFailures,
        );

        [$manifest, $policy] = $this->projectManifestAndPolicy();
        self::assertSame('unacknowledged', $manifest['review']['state'] ?? null);
        self::assertSame('learning_authority', $manifest['verification']['gate'] ?? null);
        self::assertSame('agent-loop workflow status ABC-123 --format=json', $manifest['verification']['action'] ?? null);
        self::assertSame(
            ['executable' => 'agent-loop', 'arguments' => ['workflow', 'status', 'ABC-123', '--format=json'], 'template' => false],
            $manifest['verification']['action_invocation'] ?? null,
        );
        self::assertSame(RunPolicyEvaluation::KIND_COMMAND_TEMPLATE, $policy->nextActionKind);
        self::assertStringStartsWith('agent-loop finish ABC-123 --reviewed-report-sha256 sha256:', $policy->nextAction);
    }

    /** Failed validation still goes first; the authority violation stays listed. */
    public function testFailedValidationStillOutranksAReservedStandingLearningActor(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::FAILED, 1);
        $this->writeReservedStandingLearningDecision();

        $readiness = $this->inspectReadiness();
        self::assertSame('validation', $readiness->firstFailure()['gate'] ?? null);
        self::assertSame(
            ['gate' => 'learning_authority', 'detail' => 'Persisted Learning decision uses an unverified reserved standing: actor.'],
            $readiness->nonWaivableFailures[1] ?? null,
        );
        self::assertCount(2, $readiness->nonWaivableFailures);
    }

    /** GH-1252: the verification reference and the policy name one command for a recovered pipeline. */
    public function testProjectedVerificationActionEqualsPolicyNextActionForARecoveredPipeline(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0, ExecutionProfileName::STANDARD);
        $this->writeExecutionState('build', null, null, [[
            'recovered_at' => '2026-10-20T00:05:00+00:00',
            'previous_candidate_revision' => 'git-tree-v1:fixture:previous',
            'observed_candidate_revision' => 'git-tree-v1:fixture:fixture',
            'changed_files' => ['src/Foo.php'],
            'history_count' => 1,
            'build_attempt' => 1,
        ]]);

        [$manifest, $policy] = $this->projectManifestAndPolicy();
        $verification = $manifest['verification'];
        self::assertSame('execution_review', $verification['gate'] ?? null);
        self::assertSame(
            'recovered execution pipeline: independent review pipeline is incomplete at stage build',
            $verification['reason'] ?? null,
        );
        self::assertSame('agent-loop pipeline stage ABC-123', $verification['action'] ?? null);
        self::assertSame($verification['action'], $policy->nextAction);
        self::assertSame(RunPolicyEvaluation::KIND_COMMAND, $policy->nextActionKind);
    }

    public function testProjectedVerificationActionEqualsPolicyNextActionForANotStartedPipeline(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0, ExecutionProfileName::STANDARD);
        unlink($this->root . '/.agent-loop/runs/ABC-123/execution-state.json');

        [$manifest, $policy] = $this->projectManifestAndPolicy();
        $verification = $manifest['verification'];
        self::assertSame('execution_review', $verification['gate'] ?? null);
        self::assertSame('independent review pipeline has not started', $verification['reason'] ?? null);
        self::assertSame('agent-loop pipeline stage ABC-123', $verification['action'] ?? null);
        self::assertSame($verification['action'], $policy->nextAction);
        self::assertSame(RunPolicyEvaluation::KIND_COMMAND, $policy->nextActionKind);
    }

    /** Without the plan nothing says that this Run requires two reviews, so it must not close as if it required none. */
    public function testAMissingExecutionPlanNeverClosesTheRun(): void
    {
        $this->commitFixtureBase();
        $session = $this->prepareGovernedRun(ValidationStatus::PASSED, 0, ExecutionProfileName::STANDARD);
        unlink($this->root . '/.agent-loop/runs/ABC-123/execution-plan.json');
        unlink($this->root . '/.agent-loop/runs/ABC-123/execution-state.json');

        self::assertSame(
            [['gate' => 'execution_plan', 'detail' => 'the execution plan of the current governed Run is missing, so its required reviews are unknown; restore it with agent-loop enter ABC-123']],
            $this->inspectReadiness()->nonWaivableFailures,
        );
        [$manifest, $policy] = $this->projectManifestAndPolicy();
        self::assertSame('missing_plan', $manifest['execution_plan']['state'] ?? null);
        self::assertSame('execution_plan', $manifest['verification']['gate'] ?? null);
        self::assertFalse($policy->mutationAllowed);
        self::assertSame('agent-loop enter ABC-123', $policy->nextAction);
        self::assertSame($policy->nextAction, $manifest['verification']['action'] ?? null);
        self::assertSame(RunPolicyEvaluation::KIND_COMMAND, $policy->nextActionKind);

        ob_start();
        $exit = (new WorkflowCloseCommand($this->root))->run(['ABC-123', '--status', 'done', '--accept-risk', 'No plan.', '--accept-risk-by', 'lars', '--format=json']);
        $payload = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $exit);
        self::assertSame('agent-loop enter ABC-123', $payload['next_action'] ?? null);
        self::assertSame(SessionStatus::ACTIVE, (new SessionStore())->load($this->root . '/.agent-loop/sessions', $session->id)->status);
    }

    /** A new plan the recorded stage results do not belong to would hide the loss; enter refuses and writes nothing. */
    public function testEnterRestoresNoPlanThatTheRecordedStageResultsDoNotBelongTo(): void
    {
        $this->commitFixtureBase();
        $this->prepareGovernedRun(ValidationStatus::PASSED, 0, ExecutionProfileName::STANDARD);
        $plan = $this->root . '/.agent-loop/runs/ABC-123/execution-plan.json';
        $original = (string) file_get_contents($plan);
        unlink($plan);
        // This Contract pins no base commit, so a plan resolved now would bind the new HEAD.
        $this->git('commit', '--allow-empty', '-qm', 'later');

        foreach (['first', 'repeated'] as $round) {
            $payload = $this->enterPayload();
            self::assertFalse($payload['mutation_ready'], $round);
            self::assertStringContainsString('does not match its recorded stage results', (string) json_encode($payload['blockers'] ?? null), $round);
            self::assertFileDoesNotExist($plan, $round);
        }

        file_put_contents($plan, $original);
        self::assertNotContains('enter.preparation_failed', array_column($this->enterPayload()['blockers'] ?? [], 'code'));
    }

    /** @return array<string, mixed> */
    private function enterPayload(): array
    {
        ob_start();
        (new HostFrontDoorApplication($this->root))->run('enter', ['ABC-123', '--format=json']);
        $payload = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return $payload;
    }

    private function validationConflict(): AttentionRequest
    {
        return new AttentionRequest(
            'attention:validation-conflict',
            'ABC-123',
            $this->runId(),
            AttentionKind::VALIDATION_CONFLICT,
            'Fixture pre-review validation conflicts with the candidate.',
            'pre-review-validation',
            '2026-10-20T00:03:00+00:00',
        );
    }

    /** Bind the current blind-spot report to the current snapshot and acknowledge it. */
    private function acknowledgeCurrentReport(): void
    {
        $contract = (new TaskContractStore($this->root))->load('ABC-123');
        $run = (new GovernedRunStore($this->root))->findForContract($contract);
        self::assertNotNull($run);
        $review = (new WorkflowReviewReportReader($this->root))->read('ABC-123');
        self::assertNotNull($review['sha256']);
        (new ReviewAcknowledgementStore($this->root))->record(
            $run,
            $contract,
            ImplementationSnapshot::capture($this->root, $contract),
            $review['sha256'],
            'lars',
        );
    }

    /** A completed pipeline state whose accepted review stage recorded one non-blocking observation. */
    private function writeExecutionStateWithObservedReview(string $observation): void
    {
        $plan = $this->prepareExecutionPlan();
        $candidate = 'git-tree-v1:fixture:fixture';
        $review = new StageResult(
            'fixture:review',
            $plan->taskId,
            $plan->runId,
            $plan->contractRevision,
            $plan->digest(),
            'correctness-review',
            1,
            StageOutcome::PASS,
            $candidate,
            [],
            [],
            'Fixture review passed.',
            'ctx:review',
            observations: [$observation],
        );
        $state = new ExecutionState(
            $plan->taskId,
            $plan->runId,
            $plan->contractRevision,
            $plan->digest(),
            null,
            1,
            $candidate,
            null,
            [new AcceptedStageResult($review, null, '2026-10-20T00:00:00+00:00')],
            [],
        );
        $statePath = (new ExecutionStateStore($this->root))->path('ABC-123');
        if (!is_dir(dirname($statePath))) {
            mkdir(dirname($statePath), 0o775, true);
        }
        file_put_contents($statePath, json_encode($state->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** Re-record the Learning decision at the same Contract revision for another implementation snapshot. */
    private function recordLearningDecisionForAnotherImplementation(): void
    {
        $contract = (new TaskContractStore($this->root))->load('ABC-123');
        $run = (new GovernedRunStore($this->root))->findForContract($contract);
        self::assertNotNull($run);
        $store = new RunLearningDecisionStore($this->root . '/.agent-loop/learning');
        $current = $store->find($run->runId);
        self::assertNotNull($current);
        $store->record(
            $run->runId,
            RunLearningDecisionStatus::NO_DURABLE_LEARNING,
            'lars',
            'Decision taken on an earlier implementation.',
            contractRevision: $contract->revision,
            implementationSnapshot: 'sha256:' . str_repeat('2', 64),
            validationEvidenceSha256: $current->validationEvidenceSha256,
            reviewEvidenceSha256: $current->reviewEvidenceSha256,
        );
    }

    /** A decision recorded without its evidence boundary, as before GH-1252. */
    private function recordLegacyUnboundLearningDecision(): void
    {
        $contract = (new TaskContractStore($this->root))->load('ABC-123');
        $run = (new GovernedRunStore($this->root))->findForContract($contract);
        self::assertNotNull($run);
        $store = new RunLearningDecisionStore($this->root . '/.agent-loop/learning');
        // The owner never replaces a bound decision with an unbound one, so
        // the fixture starts from no decision, as a pre-binding Run did.
        $path = $store->path($run->runId);
        self::assertFileExists($path);
        unlink($path);
        $legacy = $store->record($run->runId, RunLearningDecisionStatus::NO_DURABLE_LEARNING, 'lars', 'Decision recorded before evidence binding.');
        self::assertNull($legacy->contractRevision);
        self::assertNull($legacy->implementationSnapshot);
    }

    /** @return array<string, mixed> */
    private function runCloseJson(): array
    {
        ob_start();
        $exit = (new WorkflowCloseCommand($this->root))->run(['ABC-123', '--status', 'done', '--format=json']);
        $payload = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $exit);
        self::assertIsArray($payload);

        return $payload;
    }

    /**
     * The owner refuses to record a standing: actor and has no typed API for a
     * legacy artifact. Keep the owner-written decision bound to the current
     * evidence and change only its actor, so the fixture depends on one
     * persisted key instead of the whole private schema.
     */
    private function writeReservedStandingLearningDecision(): void
    {
        $contract = (new TaskContractStore($this->root))->load('ABC-123');
        $run = (new GovernedRunStore($this->root))->findForContract($contract);
        self::assertNotNull($run);
        $store = new RunLearningDecisionStore($this->root . '/.agent-loop/learning');
        $current = $store->find($run->runId);
        self::assertNotNull($current);
        $path = $store->path($run->runId);
        $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame($current->decidedBy, $data['decided_by'] ?? null);
        $data['decided_by'] = 'standing:spoofed';
        file_put_contents($path, json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        $legacy = $store->find($run->runId);
        self::assertNotNull($legacy);
        self::assertSame('standing:spoofed', $legacy->decidedBy);
        self::assertSame($current->implementationSnapshot, $legacy->implementationSnapshot);
        self::assertSame($current->validationEvidenceSha256, $legacy->validationEvidenceSha256);
        self::assertSame($current->reviewEvidenceSha256, $legacy->reviewEvidenceSha256);
    }

    /** Rewrite the persisted plan, with a matching digest, so it is bound to another Run. */
    private function rebindExecutionPlanToAnotherRun(): void
    {
        $path = (new ExecutionPlanStore($this->root))->path('ABC-123');
        $plan = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($plan);
        $plan['run_id'] = 'run-from-another-contract';
        unset($plan['digest']);
        $plan['digest'] = 'sha256:' . hash('sha256', CanonicalJson::pretty($plan));
        file_put_contents($path, CanonicalJson::pretty($plan));
        self::assertSame('run-from-another-contract', (new ExecutionPlanStore($this->root))->load('ABC-123')->runId);
    }

    /** @return array{0: array<string, mixed>, 1: RunPolicyEvaluation} */
    private function projectManifestAndPolicy(): array
    {
        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        return [$manifest->references, (new RunPolicyEvaluator())->evaluateManifest($manifest)];
    }

    /**
     * @return array{action: string, next_action: string, next_action_kind: string}
     */
    private function assertStatusDoesNotRouteToPipelineStatus(string $expectedGate): array
    {
        [, $statusOutput] = $this->runStatus(['--details', '--format=json']);
        $status = json_decode($statusOutput, true, 512, JSON_THROW_ON_ERROR);
        $verification = $status['manifest']['references']['verification'] ?? [];
        self::assertSame('blocked', $verification['state'] ?? null);
        self::assertSame($expectedGate, $verification['gate'] ?? null);
        $route = [
            'action' => (string) ($verification['action'] ?? ''),
            'next_action' => (string) ($status['manifest']['next_action'] ?? ''),
            'next_action_kind' => (string) ($status['policy']['next_action_kind'] ?? ''),
        ];
        self::assertStringNotContainsString('pipeline status', $route['action']);
        self::assertStringNotContainsString('pipeline status', $route['next_action']);

        return $route;
    }

    /**
     * Stale validation evidence rewrites the report to the current snapshot, so
     * the policy asks for the review acknowledgement first.
     */
    private function assertStatusRoutesToReviewAcknowledgement(): void
    {
        $route = $this->assertStatusDoesNotRouteToPipelineStatus('integrity');
        self::assertSame('agent-loop workflow status ABC-123 --format=json', $route['action']);
        self::assertStringStartsWith('agent-loop finish ABC-123 --reviewed-report-sha256 sha256:', $route['next_action']);
        self::assertSame(RunPolicyEvaluation::KIND_COMMAND_TEMPLATE, $route['next_action_kind']);
    }

    private function prepareGovernedRun(
        ValidationStatus $validationStatus,
        int $exitCode,
        ?ExecutionProfileName $profile = null,
    ): Session {
        $contracts = new TaskContractStore($this->root);
        $contracts->create(
            'ABC-123',
            'Make status and close answer the same readiness question.',
            ['src/Foo.php'],
            [],
            ['vendor/bin/phpunit'],
            'lars',
        );
        $contract = $contracts->approve('ABC-123', 'lars', $contracts->load('ABC-123')->revision);
        $snapshot = ImplementationSnapshot::capture($this->root, $contract);
        if ($profile !== null) {
            // The profile is fixed once the governed Run exists.
            (new ExecutionProfileSelectionStore($this->root))->select('ABC-123', $profile, 'phpunit-fixture');
        }

        $sessions = new SessionStore();
        $session = $sessions->create($this->root . '/.agent-loop/sessions', 'ABC-123', by: 'lars');
        $run = ManualProfileLifecycleFixture::run($this->root, $contract, $session, $this->root . '/.agent-loop/learning');

        mkdir($this->root . '/.agent-loop/recall/ABC-123/reviews', 0o775, true);
        file_put_contents(
            $this->root . '/.agent-loop/recall/ABC-123/meta.json',
            json_encode([
                'task_id' => 'ABC-123',
                'compilation_id' => 'readiness-fixture',
                'selected_guidance' => [],
                'selected_constraints' => [],
                'output_hashes' => [],
            ], JSON_THROW_ON_ERROR),
        );
        file_put_contents(
            $this->root . '/.agent-loop/recall/ABC-123/reviews/ABC-123.blindspots.json',
            json_encode([
                'version' => 2,
                'task_id' => 'ABC-123',
                'status' => 'ok',
                'contract_revision' => $contract->revision,
                'implementation_snapshot' => $snapshot->digest,
                'findings' => [],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        );

        (new ValidationEvidenceStore())->record(
            $session,
            $contract->revision,
            'vendor/bin/phpunit',
            $validationStatus,
            $exitCode,
            10,
            'lars',
            implementationSnapshot: $snapshot->digest,
        );

        $review = (new WorkflowReviewReportReader($this->root))->read('ABC-123');
        self::assertSame('unacknowledged', $review['status']);
        self::assertNotNull($review['sha256']);
        (new ReviewAcknowledgementStore($this->root))->record(
            $run,
            $contract,
            $snapshot,
            $review['sha256'],
            'lars',
        );

        $boundary = PostExecutionEvidenceBoundary::inspect($this->root, $contract, $session);
        $validationSha = $boundary->validationEvidenceSha256();
        $reviewSha = $boundary->reviewEvidenceSha256();
        self::assertNotNull($validationSha);
        self::assertNotNull($reviewSha);

        (new RunLearningDecisionStore($this->root . '/.agent-loop/learning'))->record(
            $run->runId,
            RunLearningDecisionStatus::NO_DURABLE_LEARNING,
            'lars',
            'Readiness regression fixture has no durable learning.',
            contractRevision: $contract->revision,
            implementationSnapshot: $snapshot->digest,
            validationEvidenceSha256: $validationSha,
            reviewEvidenceSha256: $reviewSha,
        );

        return $session;
    }

    private function commitFixtureBase(): void
    {
        $this->git('init', '-q');
        $this->git('config', 'user.email', 'tests@example.test');
        $this->git('config', 'user.name', 'Tests');
        $this->git('add', 'src/Foo.php');
        $this->git('commit', '-qm', 'base');
    }

    private function prepareExecutionPlan(): ExecutionPlan
    {
        $contract = (new TaskContractStore($this->root))->load('ABC-123');
        $run = (new GovernedRunStore($this->root))->findForContract($contract);
        self::assertNotNull($run);

        return (new ExecutionPlanStore($this->root))->prepare($run, $contract);
    }

    private function runId(): string
    {
        $contract = (new TaskContractStore($this->root))->load('ABC-123');
        $run = (new GovernedRunStore($this->root))->findForContract($contract);
        self::assertNotNull($run);

        return $run->runId;
    }

    /**
     * @param list<array{
     *     recovered_at: string,
     *     previous_candidate_revision: string,
     *     observed_candidate_revision: string,
     *     changed_files: list<string>,
     *     history_count: int,
     *     build_attempt: int
     * }> $recoveryHistory
     */
    private function writeExecutionState(
        ?string $currentStageId,
        ?AttentionRequest $attention,
        ?string $planDigest = null,
        array $recoveryHistory = [],
    ): void {
        $plan = $this->prepareExecutionPlan();
        $candidate = 'git-tree-v1:fixture:fixture';
        $build = new StageResult(
            'fixture:build',
            $plan->taskId,
            $plan->runId,
            $plan->contractRevision,
            $plan->digest(),
            'build',
            1,
            StageOutcome::COMPLETED,
            $candidate,
            [],
            [],
            'Fixture build completed.',
            'ctx:build',
        );
        $state = new ExecutionState(
            $plan->taskId,
            $plan->runId,
            $plan->contractRevision,
            $planDigest ?? $plan->digest(),
            $currentStageId,
            1,
            $candidate,
            $attention,
            [new AcceptedStageResult($build, null, '2026-10-20T00:00:00+00:00')],
            $recoveryHistory,
        );
        $statePath = (new ExecutionStateStore($this->root))->path('ABC-123');
        if (!is_dir(dirname($statePath))) {
            mkdir(dirname($statePath), 0o775, true);
        }
        file_put_contents($statePath, json_encode($state->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * Stale validation evidence comes from changing the scoped file; stale
     * review evidence from a report bound to another snapshot.
     */
    private function makeIntegrityEvidenceStale(bool $validation, bool $review): void
    {
        if ($validation) {
            file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo { public int \$changed = 1; }\n");
        }
        $contract = (new TaskContractStore($this->root))->load('ABC-123');
        $reportPath = $this->root . '/.agent-loop/recall/ABC-123/reviews/ABC-123.blindspots.json';
        $report = json_decode((string) file_get_contents($reportPath), true, 512, JSON_THROW_ON_ERROR);
        $report['implementation_snapshot'] = $review
            ? 'sha256:' . str_repeat('0', 64)
            : ImplementationSnapshot::capture($this->root, $contract)->digest;
        file_put_contents($reportPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }

    private function inspectReadiness(): WorkflowCloseReadiness
    {
        $contract = (new TaskContractStore($this->root))->load('ABC-123');
        $run = (new GovernedRunStore($this->root))->findForContract($contract);
        self::assertNotNull($run);
        $session = (new SessionStore())->load($this->root . '/.agent-loop/sessions', $run->sessionId);

        return (new WorkflowCloseReadinessInspector($this->root))->inspect($contract, $run, $session);
    }

    /**
     * #1480: the verification reference still names pipeline status, but the policy presents the pending
     * Attention itself, the resolve gate pipeline status names, so enter and finish attach its card.
     */
    private function assertStatusRoutesToTheAttention(string $attentionId): void
    {
        [, $statusOutput] = $this->runStatus(['--details', '--format=json']);
        $status = json_decode($statusOutput, true, 512, JSON_THROW_ON_ERROR);
        $verification = $status['manifest']['references']['verification'] ?? [];
        self::assertSame('execution_review', $verification['gate'] ?? null);
        self::assertSame('independent review pipeline is waiting for Attention', $verification['reason'] ?? null);
        self::assertSame('agent-loop pipeline status ABC-123 --format=json', $verification['action'] ?? null);
        self::assertSame($attentionId, $status['manifest']['references']['execution_plan']['pipeline']['attention_id'] ?? null);
        self::assertSame('agent-loop workflow attention ABC-123 --resolve ' . $attentionId . ' --by <actor>', $status['manifest']['next_action'] ?? null);
        self::assertSame('decision_required', $status['policy']['next_action_kind'] ?? null);
    }

    private function assertStatusRoutesToThePipelineStage(string $expectedReason): void
    {
        [, $statusOutput] = $this->runStatus(['--details', '--format=json']);
        $status = json_decode($statusOutput, true, 512, JSON_THROW_ON_ERROR);
        $verification = $status['manifest']['references']['verification'] ?? [];
        self::assertSame('blocked', $verification['state'] ?? null);
        self::assertSame('execution_review', $verification['gate'] ?? null);
        self::assertSame($expectedReason, $verification['reason'] ?? null);
        // The verification reference names the same command as the policy, not an extra hop through workflow status (#1252).
        self::assertSame('agent-loop pipeline stage ABC-123', $verification['action'] ?? null);
        self::assertEquals(
            ['executable' => 'agent-loop', 'arguments' => ['pipeline', 'stage', 'ABC-123'], 'template' => false],
            $verification['action_invocation'] ?? null,
        );
        self::assertSame('agent-loop pipeline stage ABC-123', $status['manifest']['next_action'] ?? null);
        self::assertSame('command', $status['policy']['next_action_kind'] ?? null);
    }

    /**
     * @param list<string> $options
     * @return array{0: int, 1: string}
     */
    private function runStatus(array $options): array
    {
        ob_start();
        $exit = (new WorkflowStatusCommand($this->root))->run(['ABC-123', ...$options]);
        $output = (string) ob_get_clean();

        return [$exit, $output];
    }

    /** @return array{0: int, 1: string} */
    private function runClose(): array
    {
        ob_start();
        $exit = (new WorkflowCloseCommand($this->root))->run(['ABC-123', '--status', 'done']);
        $output = (string) ob_get_clean();

        return [$exit, $output];
    }

    private function git(string ...$arguments): string
    {
        exec(
            'git -C ' . escapeshellarg($this->root) . ' '
                . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1',
            $output,
            $exit,
        );
        if ($exit !== 0) {
            throw new RuntimeException('git ' . implode(' ', $arguments) . ' failed: ' . implode(PHP_EOL, $output));
        }

        return trim(implode(PHP_EOL, $output));
    }

    private function rm(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
    }
}
