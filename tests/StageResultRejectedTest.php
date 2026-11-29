<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\StageExecutionBundle;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Execution\StageResult;
use voku\AgentLoop\Execution\StageResultRejected;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowExecutionProfileCommand;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;

/**
 * A consumer that persisted a stage result (agent-loop-runner) may give it up only when agent-loop definitively
 * refuses that exact result. StageResultRejected is that signal; state conditions and operational failures keep the
 * plain RuntimeException type (#1120).
 *
 * @internal
 */
final class StageResultRejectedTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-rejected-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/\n");
        $git = 'git -C ' . escapeshellarg($this->root);
        exec("$git init -q && $git config user.email tests@example.test && $git config user.name Tests && $git add src/Foo.php .gitignore && $git commit -qm base", $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
        $base = trim((string) shell_exec("$git rev-parse HEAD"));

        ob_start();
        self::assertSame(0, (new WorkflowPlanCommand($this->root))->run([
            'ABC-123', '--by', 'lars', '--file', 'src/Foo.php',
            '--goal', 'Prove the typed refusal boundary.',
            '--validation', 'php -l src/Foo.php', '--base-commit', $base,
        ]));
        $revision = (new TaskContractStore($this->root))->load('ABC-123')->revision;
        self::assertSame(0, (new WorkflowApproveCommand($this->root))->run(['ABC-123', '--revision', (string) $revision, '--by', 'lars']));
        self::assertSame(0, (new WorkflowExecutionProfileCommand($this->root))->run(['ABC-123', '--profile', 'surgical', '--by', 'lars']));
        self::assertSame(0, (new HostFrontDoorCommand($this->root))->run('enter', ['ABC-123', '--format=json']));
        ob_end_clean();
    }

    protected function tearDown(): void
    {
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    public function testAnAuthorityRefusalIsTypedAndKeepsItsMessage(): void
    {
        $gateway = new ExecutionGateway($this->root);
        $investigate = $gateway->prepareStage('ABC-123', 'investigate');

        try {
            $gateway->submitStageResult($this->stageResult($investigate, 'submission:observed', StageOutcome::COMPLETED, 'Investigated.', ['not a review']));
            self::fail('Observations on a non-review stage must be refused.');
        } catch (StageResultRejected $refused) {
            self::assertStringStartsWith('EVIDENCE_MISMATCH: only review stages may record observations', $refused->getMessage());
            self::assertInstanceOf(RuntimeException::class, $refused, 'Existing RuntimeException handlers keep working.');
        }
    }

    public function testAConflictingDuplicateSubmissionIsTyped(): void
    {
        $gateway = new ExecutionGateway($this->root);
        $investigate = $gateway->prepareStage('ABC-123', 'investigate');
        $gateway->submitStageResult($this->stageResult($investigate, 'submission:once', StageOutcome::COMPLETED, 'Investigated.'));

        $this->expectException(StageResultRejected::class);
        $this->expectExceptionMessage('Stage submission id was already accepted with different content: submission:once');
        $gateway->submitStageResult($this->stageResult($investigate, 'submission:once', StageOutcome::COMPLETED, 'Different summary.'));
    }

    public function testAnOpenAttentionIsAStateConditionNotARefusal(): void
    {
        $gateway = new ExecutionGateway($this->root);
        $investigate = $gateway->prepareStage('ABC-123', 'investigate');
        $gateway->submitStageResult($this->stageResult($investigate, 'submission:clarify', StageOutcome::NEEDS_CLARIFICATION, 'A human must clarify first.'));

        try {
            $gateway->submitStageResult($this->stageResult($investigate, 'submission:after-attention', StageOutcome::COMPLETED, 'Investigated.'));
            self::fail('A result must not be accepted while Attention is open.');
        } catch (RuntimeException $exception) {
            self::assertNotInstanceOf(StageResultRejected::class, $exception, 'Resolving the Attention makes the same result acceptable, so it is not a definitive refusal.');
            self::assertStringContainsString('waiting for Attention', $exception->getMessage());
        }
    }

    /** @param list<non-empty-string> $observations */
    private function stageResult(StageExecutionBundle $bundle, string $submissionId, StageOutcome $outcome, string $summary, array $observations = []): StageResult
    {
        return new StageResult(
            $submissionId,
            $bundle->taskId,
            $bundle->runId,
            $bundle->contractRevision,
            $bundle->executionPlanDigest,
            $bundle->stageId,
            $bundle->attempt,
            $outcome,
            $bundle->candidateRevision,
            [],
            [],
            $summary,
            observations: $observations,
        );
    }
}
