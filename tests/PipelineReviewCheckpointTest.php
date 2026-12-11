<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;
use voku\AgentLoop\Workflow\PipelineReviewCheckpoint;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowReviewPreparer;
use voku\AgentLoop\Workflow\WorkflowReviewReportReader;

/**
 * GH-1706: the governed pipeline's passed review reaches Recall's blind-spot audit as a ReviewCheckpoint,
 * so the report names it instead of warning missing_review_checkpoint; anything short of a pass on the
 * accepted candidate passes no checkpoint.
 */
final class PipelineReviewCheckpointTest extends TestCase
{
    private const string CANDIDATE = "<?php\nfinal class Foo { public const int VALUE = 1; }\n";

    private VerifyStageRunFixture $run;

    protected function setUp(): void
    {
        $this->run = new VerifyStageRunFixture();
    }

    protected function tearDown(): void
    {
        $this->run->remove();
    }

    public function testAPassedReviewOnTheAcceptedCandidateBecomesTheCheckpointAndClearsTheWarning(): void
    {
        $this->run->reachVerifyWith(self::CANDIDATE);

        $checkpoint = (new PipelineReviewCheckpoint($this->run->root))->forTask('VER-1');

        self::assertNotNull($checkpoint);
        self::assertSame('agent-loop pipeline review passed on the accepted candidate: review (context ctx:review)', $checkpoint->source);

        (new WorkflowReviewPreparer($this->run->root))->prepare((new TaskContractStore($this->run->root))->load('VER-1'));
        $report = (string) file_get_contents((new WorkflowReviewReportReader($this->run->root))->absolutePath('VER-1'));
        self::assertStringNotContainsString('missing_review_checkpoint', $report);
        self::assertStringContainsString('review_checkpoint_supplied', $report);
        self::assertStringContainsString('review (context ctx:review)', $report);
    }

    public function testNoReviewYetPassesNoCheckpointAndKeepsTheWarning(): void
    {
        $this->run->reachPreReviewWith(self::CANDIDATE, legacyPlan: true);

        self::assertNull((new PipelineReviewCheckpoint($this->run->root))->forTask('VER-1'));

        (new WorkflowReviewPreparer($this->run->root))->prepare((new TaskContractStore($this->run->root))->load('VER-1'));
        $report = (string) file_get_contents((new WorkflowReviewReportReader($this->run->root))->absolutePath('VER-1'));
        self::assertStringContainsString('missing_review_checkpoint', $report);
        self::assertStringNotContainsString('review_checkpoint_supplied', $report);
    }

    public function testAReviewThatRequiredChangesPassesNoCheckpoint(): void
    {
        $this->run->reachPreReviewWith(self::CANDIDATE, legacyPlan: true);
        $gateway = new ExecutionGateway($this->run->root);
        $candidate = $gateway->projection('VER-1')->candidateRevision;
        $this->run->submit($gateway, $gateway->prepareStage('VER-1', 'review'), StageOutcome::CHANGES_REQUIRED, $candidate, 'ctx:review');

        self::assertNull((new PipelineReviewCheckpoint($this->run->root))->forTask('VER-1'));
    }

    public function testATaskWithoutAnExecutionPlanPassesNoCheckpoint(): void
    {
        self::assertNull((new PipelineReviewCheckpoint($this->run->root))->forTask('VER-1'));
    }
}
