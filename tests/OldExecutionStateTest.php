<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Execution\AttentionResolutionStore;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\StageCandidateObservation;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;
use voku\AgentLoop\Workflow\DecisionHistory;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionService;

/** Pipeline progress saved before 0.20.108 has no list of the human answers that still apply (#1868). */
final class OldExecutionStateTest extends TestCase
{
    private const string VALID = "<?php\nfinal class Foo { public const int X = 1; }\n";
    private const string REFUSAL = 'The saved pipeline progress of VER-1 was written before agent-loop 0.20.108 and cannot be continued: '
        . 'it does not say which human answers still apply. Plan the task again with agent-loop workflow plan VER-1 --supersede.';

    private VerifyStageRunFixture $fixture;
    private ExecutionGateway $gateway;

    protected function setUp(): void
    {
        $this->fixture = new VerifyStageRunFixture();
        $this->gateway = new ExecutionGateway($this->fixture->root);
    }

    protected function tearDown(): void
    {
        $this->fixture->remove();
    }

    /** @return iterable<string, array{list<string>}> */
    public static function missingLists(): iterable
    {
        yield 'before 0.20.107' => [['routed_review_attention_ids', 'routed_validation_attention_ids']];
        yield 'before 0.20.108' => [['routed_validation_attention_ids']];
    }

    /** @param list<string> $lists */
    #[DataProvider('missingLists')]
    public function testUnfinishedProgressWithoutTheListsIsRefused(array $lists): void
    {
        $this->fixture->reachPreReviewWith(self::VALID);
        $before = $this->dropFromState($lists);

        try {
            $this->gateway->runDeterministicStage('VER-1', 'pre-review-validation', $this->fixture->workspace);
            self::fail('Old pipeline progress must not be continued.');
        } catch (RuntimeException $refused) {
            self::assertSame(self::REFUSAL, $refused->getMessage());
        }
        self::assertSame($before, $this->stateFile(), 'A refusal changes nothing.');
    }

    public function testAPendingQuestionInOldProgressIsRefusedBeforeTheAnswerIsStored(): void
    {
        $this->fixture->reachPreReviewWith("<?php\nbroken 1\n");
        $attention = null;
        for ($next = 2; $attention === null; ++$next) {
            $attention = $this->gateway->runDeterministicStage('VER-1', 'pre-review-validation', $this->fixture->workspace)->attention;
            if ($attention === null) {
                file_put_contents($this->fixture->workspace . '/src/Foo.php', "<?php\nbroken $next\n");
                $build = $this->gateway->prepareStage('VER-1', 'build');
                $candidate = $this->fixture->candidate();
                $this->gateway->recordStageCandidate(new StageCandidateObservation(
                    $build->taskId,
                    $build->runId,
                    $build->contractRevision,
                    $build->executionPlanDigest,
                    $build->stageId,
                    $build->attempt,
                    $build->candidateRevision,
                    $candidate,
                ));
                $this->fixture->submit($this->gateway, $build, StageOutcome::COMPLETED, $candidate, 'ctx:broken-' . $next);
            }
        }
        $this->dropFromState(['routed_validation_attention_ids']);

        try {
            (new WorkflowHumanDecisionService($this->fixture->root))->resolveAttention('VER-1', $attention->id, 'reviewer', 'Fix only the syntax.');
            self::fail('An answer must not go to old pipeline progress.');
        } catch (RuntimeException $refused) {
            self::assertStringContainsString(self::REFUSAL, $refused->getMessage());
        }
        self::assertSame([], (new AttentionResolutionStore($this->fixture->root))->listForTask('VER-1'));
    }

    public function testReadingOldProgressStillWorks(): void
    {
        $this->fixture->reachPreReviewWith(self::VALID);
        $this->dropFromState(['routed_validation_attention_ids']);

        $state = (new ExecutionStateStore($this->fixture->root))->find('VER-1');
        self::assertNotNull($state);
        self::assertTrue($state->lacksOpenAnswers);
        self::assertSame(StageOutcome::COMPLETED, $state->history[0]->result->outcome);
        self::assertStringContainsString('"stage":"build"', json_encode((new DecisionHistory($this->fixture->root))->revisions('VER-1'), JSON_THROW_ON_ERROR));
    }

    public function testAFinishedPipelineHasNoOpenAnswerAndStaysValid(): void
    {
        $this->fixture->reachPreReviewWith(self::VALID);
        $state = json_decode($this->stateFile(), true, 512, JSON_THROW_ON_ERROR);
        $state['current_stage_id'] = null;
        unset($state['routed_review_attention_ids'], $state['routed_validation_attention_ids']);
        file_put_contents($this->statePath(), json_encode($state, JSON_THROW_ON_ERROR));

        self::assertTrue($this->gateway->observeProjection('VER-1')?->complete());
    }

    public function testPlanningTheTaskAgainStartsAFreshRun(): void
    {
        $this->fixture->reachPreReviewWith(self::VALID);
        $this->dropFromState(['routed_validation_attention_ids']);
        $oldRun = (new ExecutionStateStore($this->fixture->root))->find('VER-1')?->runId;

        self::assertSame(0, $this->loop('workflow', 'plan', 'VER-1', '--supersede', '--by', 'approver', '--goal', 'Change Foo.', '--file', 'src/Foo.php', '--validation', 'php -l src/Foo.php'));
        self::assertSame(0, $this->loop('workflow', 'approve', 'VER-1', '--revision', '2', '--by', 'approver'));
        self::assertSame(0, $this->loop('enter', 'VER-1'));
        self::assertSame(0, $this->loop('pipeline', 'stage', 'VER-1'));

        $state = (new ExecutionStateStore($this->fixture->root))->find('VER-1');
        self::assertNotNull($state);
        self::assertNotSame($oldRun, $state->runId);
        self::assertFalse($state->lacksOpenAnswers);
    }

    /** @param list<string> $keys */
    private function dropFromState(array $keys): string
    {
        $state = json_decode($this->stateFile(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($state);
        foreach ($keys as $key) {
            self::assertArrayHasKey($key, $state);
            unset($state[$key]);
        }
        $old = json_encode($state, JSON_THROW_ON_ERROR);
        file_put_contents($this->statePath(), $old);

        return $old;
    }

    private function loop(string ...$arguments): int
    {
        ob_start();
        try {
            return (new Dispatcher($this->fixture->root))->run(['agent-loop', ...array_values($arguments)]);
        } finally {
            ob_end_clean();
        }
    }

    private function stateFile(): string
    {
        return (string) file_get_contents($this->statePath());
    }

    private function statePath(): string
    {
        return (new ExecutionStateStore($this->fixture->root))->path('VER-1');
    }
}
