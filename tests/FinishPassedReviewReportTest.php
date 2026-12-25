<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use voku\AgentLearning\RunLearningDecisionStore;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunPolicyEvaluator;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;
use voku\AgentLoop\Workflow\DecisionHistory;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\ReviewAcknowledgementStore;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionService;
use voku\AgentLoop\Workflow\WorkflowLearningCommand;
use voku\AgentLoop\Workflow\WorkflowReviewReportReader;

/**
 * A `finish` before the pipeline review stores a blind-spot report that warns missing_review_checkpoint. Once the
 * review passed on the same candidate, the next `finish` writes that report again, but never one that a person
 * already confirmed or confirms in this call.
 */
final class FinishPassedReviewReportTest extends TestCase
{
    private const string CANDIDATE = "<?php\nfinal class Foo { public const int VALUE = 1; }\n";
    /** Passes until the ignored file vendor/broken exists, so a result can change while the candidate does not. */
    private const string VALIDATION = "php -r \"exit(is_file('vendor/broken') ? 1 : 0);\"";

    private VerifyStageRunFixture $run;

    protected function setUp(): void
    {
        $this->run = new VerifyStageRunFixture(inPlace: true);
    }

    protected function tearDown(): void
    {
        $this->run->remove();
    }

    public function testFinishWritesAnUnconfirmedReportAgainOnceTheReviewPassed(): void
    {
        $old = $this->reportBeforeReview();
        self::assertStringContainsString('missing_review_checkpoint', $this->report());
        $this->review(StageOutcome::PASS);
        $this->verify();

        $payload = $this->finish();

        $new = $this->sha256();
        self::assertNotSame($old, $new);
        self::assertStringNotContainsString('missing_review_checkpoint', $this->report());
        self::assertStringContainsString('review (context ctx:review)', $this->report());
        self::assertStringStartsWith('agent-loop finish VER-1 --reviewed-report-sha256 ' . $new . ' ', $payload['next_action']);
        self::assertSame($new, $payload['review_presentation']['review_sha256']);
        self::assertSame('ok', $payload['review_presentation']['summary']['audit_status']);
        self::assertStringNotContainsString($old, (string) json_encode($payload));
        self::assertSame([], $this->filesNaming($old), 'no stored file keeps the old digest');
        self::assertStringNotContainsString($old, $this->frontDoor('enter'));

        // The next finish does not write the report again, and the text names the same digest.
        self::assertTrue(touch($this->reportPath(), 1_000_000_000));
        $text = $this->frontDoor('finish');
        clearstatcache();
        self::assertSame(1_000_000_000, filemtime($this->reportPath()));
        self::assertStringContainsString('--reviewed-report-sha256 ' . $new . ' ', $text);
        self::assertStringNotContainsString('missing_review_checkpoint', $text);

        // Every record of the close names the new digest, and the closed task keeps its report.
        $closed = $this->finish('--reviewed-report-sha256', $new, '--learning', 'no_durable_learning', '--by', 'reviewer');
        self::assertTrue($closed['complete'], (string) json_encode($closed));
        $runId = (new RunManifestProjector($this->run->root))->project('VER-1')->runId;
        self::assertSame($new, (new ReviewAcknowledgementStore($this->run->root))->find('VER-1')?->reportSha256);
        self::assertSame($new, (new RunLearningDecisionStore($this->run->root . '/.agent-loop/learning'))->find($runId)?->reviewEvidenceSha256);
        self::assertStringContainsString($new, (string) json_encode((new DecisionHistory($this->run->root))->revisions('VER-1')));
        self::assertSame([], $this->filesNaming($old));
        self::assertTrue($this->finish()['complete']);
        clearstatcache();
        self::assertSame(1_000_000_000, filemtime($this->reportPath()));
    }

    public function testAReportThatAPersonConfirmedIsNeverWrittenAgain(): void
    {
        $old = $this->reportBeforeReview();
        (new WorkflowHumanDecisionService($this->run->root))->acknowledgeReview('VER-1', $old, 'reviewer');
        $this->review(StageOutcome::PASS);
        $this->verify();

        self::assertStringStartsWith('agent-loop finish VER-1 --learning ', $this->finish()['next_action']);
        self::assertSame($old, $this->sha256());

        // Nor after the task is closed with it.
        self::assertTrue($this->finish('--learning', 'no_durable_learning', '--by', 'reviewer')['complete']);
        self::assertTrue($this->finish()['complete']);
        self::assertSame($old, $this->sha256());
        self::assertSame($old, (new ReviewAcknowledgementStore($this->run->root))->find('VER-1')?->reportSha256);
    }

    public function testACallThatConfirmsTheStoredReportIsAcceptedForIt(): void
    {
        $old = $this->reportBeforeReview();
        $this->review(StageOutcome::PASS);
        $this->verify();

        $payload = $this->finish('--reviewed-report-sha256', $old, '--by', 'reviewer');

        self::assertSame('accepted', $payload['mutation_status'], (string) json_encode($payload));
        self::assertStringStartsWith('agent-loop finish VER-1 --learning ', $payload['next_action']);
        self::assertSame($old, $this->sha256());
        self::assertSame($old, (new ReviewAcknowledgementStore($this->run->root))->find('VER-1')?->reportSha256);
        $this->finish();
        self::assertSame($old, $this->sha256());
    }

    public function testALearningDecisionThatNamesTheStoredReportKeepsIt(): void
    {
        $old = $this->reportBeforeReview();
        $this->review(StageOutcome::PASS);
        $this->verify();
        $this->expectOutputRegex('/recorded for/');
        self::assertSame(0, (new WorkflowLearningCommand($this->run->root))->run(['VER-1', '--status', 'no_durable_learning', '--by', 'reviewer']));

        self::assertStringStartsWith('agent-loop finish VER-1 --reviewed-report-sha256 ' . $old . ' ', $this->finish()['next_action']);
        self::assertSame($old, $this->sha256());
        self::assertTrue($this->finish('--reviewed-report-sha256', $old, '--by', 'reviewer')['complete']);
    }

    public function testAReviewThatDidNotPassChangesNothing(): void
    {
        $old = $this->reportBeforeReview();
        $this->review(StageOutcome::CHANGES_REQUIRED);
        self::assertTrue(touch($this->reportPath(), 1_000_000_000));

        $this->finish();

        clearstatcache();
        self::assertSame(1_000_000_000, filemtime($this->reportPath()), 'the report was not written');
        self::assertSame($old, $this->sha256());
    }

    public function testAPassedReviewOfAnotherCandidateChangesNothing(): void
    {
        // The candidate lives in a worktree; the checkout that finish observes, and its report, still hold the base.
        $this->run->remove();
        $this->run = new VerifyStageRunFixture();
        $old = $this->reportBeforeReview();
        $this->review(StageOutcome::PASS);
        $this->verify();

        $this->finish();

        self::assertSame($old, $this->sha256());
    }

    public function testAPassedReviewFromBeforeAnEditChangesNothing(): void
    {
        $this->reportBeforeReview();
        $this->review(StageOutcome::PASS);
        $this->verify();
        file_put_contents($this->run->root . '/src/Foo.php', "<?php\nfinal class Foo { public const int VALUE = 2; }\n");
        ob_start();
        try {
            (new Dispatcher($this->run->root))->run(['agent-loop', 'review', 'blindspots', 'VER-1']);
        } finally {
            ob_end_clean();
        }
        $edited = $this->sha256();

        self::assertSame('unacknowledged', (new WorkflowReviewReportReader($this->run->root))->read('VER-1')['status']);
        $this->finish();

        self::assertSame($edited, $this->sha256());
        self::assertStringContainsString('missing_review_checkpoint', $this->report());
    }

    public function testFinishFromTheReviewedWorktreeWritesTheReportAgain(): void
    {
        $this->run->remove();
        $this->run = new VerifyStageRunFixture();
        $this->run->reachPreReviewWith(self::CANDIDATE, [self::VALIDATION], legacyPlan: true);
        $this->finish('--workspace', $this->run->workspace);
        self::assertStringContainsString('missing_review_checkpoint', $this->report());

        // The verify stage is still open: the passed review alone is enough.
        $this->review(StageOutcome::PASS);
        $this->finish('--workspace', $this->run->workspace);

        self::assertStringNotContainsString('missing_review_checkpoint', $this->report());
        self::assertStringContainsString('review (context ctx:review)', $this->report());
    }

    public function testAnUnreadableReportIsStillRefused(): void
    {
        $this->reportBeforeReview();
        $this->review(StageOutcome::PASS);
        $this->verify();
        file_put_contents($this->reportPath(), '{broken');

        $payload = $this->finish();

        self::assertSame('refused', $payload['mutation_status']);
        self::assertStringStartsWith('Refusing to replace invalid persisted blind-spot report', $payload['error']['message']);
        self::assertSame('{broken', $this->report());
    }

    public function testAPendingAttentionKeepsTheReport(): void
    {
        $old = $this->reportBeforeReview();
        $this->review(StageOutcome::PASS);
        mkdir($this->run->root . '/vendor');
        file_put_contents($this->run->root . '/vendor/broken', '');
        (new ExecutionGateway($this->run->root))->runDeterministicStage('VER-1', 'verify', $this->run->workspace);
        self::assertNotNull((new RunPolicyEvaluator())->pendingAttention((new RunManifestProjector($this->run->root))->project('VER-1')));

        self::assertSame('decision_required', $this->finish()['next_action_kind']);

        self::assertSame($old, $this->sha256());
    }

    public function testAChangedProjectConfigKeepsTheReportUntilAHumanDecided(): void
    {
        $this->run->remove();
        $this->run = new VerifyStageRunFixture(inPlace: true, delegated: true);
        $old = $this->reportBeforeReview();
        $this->review(StageOutcome::PASS);
        $this->verify();
        $config = $this->run->root . '/.agent-loop/init.json';
        $approved = (string) file_get_contents($config);
        file_put_contents($config, "{\"contract\":{\"approval\":\"delegated\",\"interview\":\"required\"}}\n");

        self::assertSame('decision_required', $this->finish()['next_action_kind']);
        self::assertSame($old, $this->sha256());

        file_put_contents($config, $approved);
        $this->finish();
        self::assertStringNotContainsString('missing_review_checkpoint', $this->report());
    }

    public function testARetiredTaskKeepsItsReport(): void
    {
        $old = $this->reportBeforeReview();
        $this->review(StageOutcome::PASS);
        $this->verify();
        (new WorkflowHumanDecisionService($this->run->root))->retireRun('VER-1', 'abandoned', 'Not needed any more.', 'maintainer');

        self::assertSame('none', $this->finish()['next_action']);

        self::assertSame($old, $this->sha256());
    }

    /** The build is submitted and `finish` ran before the review: the digest of the report it stored. */
    private function reportBeforeReview(): string
    {
        $this->run->reachPreReviewWith(self::CANDIDATE, [self::VALIDATION], legacyPlan: true);
        $this->finish();

        return $this->sha256();
    }

    private function review(StageOutcome $outcome): void
    {
        $gateway = new ExecutionGateway($this->run->root);
        $candidate = $gateway->projection('VER-1')->candidateRevision;
        $this->run->submit($gateway, $gateway->prepareStage('VER-1', 'review'), $outcome, $candidate, 'ctx:review');
    }

    private function verify(): void
    {
        self::assertTrue((new ExecutionGateway($this->run->root))->runDeterministicStage('VER-1', 'verify', $this->run->workspace)->complete());
    }

    /** @return array<string, mixed> */
    private function finish(string ...$options): array
    {
        $payload = json_decode($this->frontDoor('finish', '--format=json', ...$options), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        /** @var array<string, mixed> $payload */
        return $payload;
    }

    private function frontDoor(string $command, string ...$options): string
    {
        ob_start();
        try {
            (new HostFrontDoorApplication($this->run->root))->run($command, ['VER-1', ...array_values($options)]);
        } finally {
            $output = (string) ob_get_clean();
        }

        return $output;
    }

    private function reportPath(): string
    {
        return (new WorkflowReviewReportReader($this->run->root))->absolutePath('VER-1');
    }

    private function report(): string
    {
        return (string) file_get_contents($this->reportPath());
    }

    private function sha256(): string
    {
        return 'sha256:' . hash('sha256', $this->report());
    }

    /** @return list<string> */
    private function filesNaming(string $digest): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->run->root . '/.agent-loop', RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && str_contains((string) file_get_contents($file->getPathname()), $digest)) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
