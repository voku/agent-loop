<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Run\RunPolicyEvaluation;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionProjector;
use voku\AgentLoop\Workflow\WorkflowPipelineCommand;
use voku\AgentLoop\Workflow\WorkflowReviewReportReader;

/**
 * GH-1234: a verify stage that stops for a non-validation reason must present its own
 * decision card, not the Learning disposition that is also pending.
 */
final class ExecutionAttentionDecisionCardTest extends TestCase
{
    private VerifyStageRunFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = new VerifyStageRunFixture();
        $this->fixture->reachVerifyWith("<?php\nfinal class Foo { public const int VALUE = 1; }\n");
        copy($this->fixture->workspace . '/src/Foo.php', $this->fixture->root . '/src/Foo.php');

        // Validation passes and the review is acknowledged, so a Learning disposition is pending.
        $this->finish();
        $review = (new WorkflowReviewReportReader($this->fixture->root))->read('VER-1');
        $this->finish('--reviewed-report-sha256', (string) ($review['sha256'] ?? ''), '--by', 'reviewer');

        // Drift only the consistency check sees: the task's own Markdown no longer parses.
        mkdir($this->fixture->root . '/.agent-loop/tasks', 0o775, true);
        file_put_contents($this->fixture->root . '/.agent-loop/tasks/VER-1.md', '');
        self::assertFalse((new ExecutionGateway($this->fixture->root))->runDeterministicStage('VER-1', 'verify', $this->fixture->workspace)->complete());
    }

    protected function tearDown(): void
    {
        $this->fixture->remove();
    }

    public function testPipelineStatusPresentsTheStoppedStageInsteadOfTheLearningDecision(): void
    {
        $status = $this->pipelineStatus();

        self::assertSame('runner_failed', $status['attention']['kind']);
        self::assertSame(RunPolicyEvaluation::KIND_DECISION_REQUIRED, $status['next_action_kind']);
        $decision = $status['human_decision'];
        self::assertSame('execution_attention', $decision['type']);
        self::assertSame($status['attention']['id'], $decision['subject']['attention_id']);
        self::assertSame('verify', $decision['subject']['stage_id']);

        $card = $decision['card'];
        self::assertSame('execution_attention', $card['why_now']['kind']);
        self::assertStringContainsString('[FAIL] tasks', implode("\n", $card['why_now']['changes']), 'the card names the failing check');
        $choices = array_column($card['choices'], 'command', 'id');
        self::assertSame(['fix_then_resolve', 'inspect'], array_keys($choices));
        self::assertSame($status['next_action'], $choices['fix_then_resolve']);
        self::assertStringNotContainsString('--learning', implode(' ', array_filter($choices)), 'Learning is not offered while the pipeline is stopped');
    }

    public function testTheSharedProjectorPresentsTheAttentionForItsResolveGate(): void
    {
        $status = $this->pipelineStatus();

        // enter, finish, the text renderer and agent-ui all project through this path.
        $decision = (new WorkflowHumanDecisionProjector($this->fixture->root))->project(
            'VER-1',
            (string) $status['next_action'],
            RunPolicyEvaluation::KIND_DECISION_REQUIRED,
        );

        self::assertNotNull($decision);
        self::assertSame('execution_attention', $decision['type'], 'before GH-1234 this was learning_disposition');
    }

    public function testAGateThatIsNotThisAttentionKeepsItsOwnCard(): void
    {
        $decision = (new WorkflowHumanDecisionProjector($this->fixture->root))->project(
            'VER-1',
            'agent-loop finish VER-1 --learning <disposition> --by <actor>',
            RunPolicyEvaluation::KIND_DECISION_REQUIRED,
        );

        self::assertNotNull($decision);
        self::assertSame('learning_disposition', $decision['type']);
    }

    /** @return array<string, mixed> */
    private function pipelineStatus(): array
    {
        ob_start();
        $exit = (new WorkflowPipelineCommand($this->fixture->root))->run(['status', 'VER-1', '--format=json']);
        $payload = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(0, $exit);
        self::assertIsArray($payload);

        /** @var array<string, mixed> $payload */
        return $payload;
    }

    private function finish(string ...$options): void
    {
        ob_start();
        (new HostFrontDoorApplication($this->fixture->root))->run('finish', array_values(['VER-1', '--format=json', ...$options]));
        ob_end_clean();
    }
}
