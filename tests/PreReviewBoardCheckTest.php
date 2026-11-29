<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\ValidationRepairFeedback;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;

/**
 * GH-1233: a task card that verify would reject is caught by candidate validation, before the
 * reviews judge a frozen candidate, and its diagnostic reaches the build repair stage.
 */
final class PreReviewBoardCheckTest extends TestCase
{
    private VerifyStageRunFixture $fixture;

    protected function setUp(): void
    {
        $this->fixture = new VerifyStageRunFixture();
    }

    protected function tearDown(): void
    {
        $this->fixture->remove();
    }

    public function testAnInvalidTaskCardFailsPreReviewValidationAndRoutesItsDiagnosticToBuild(): void
    {
        $this->writeBoard(<<<'MD'
# VER-1: Written by hand

- **Ticket:** VER-1
- **Lane:** READY
- **Status:** Ready
MD);
        $this->fixture->reachPreReviewWith("<?php\nfinal class Foo { public const int VALUE = 1; }\n");

        $projection = (new ExecutionGateway($this->fixture->root))->runDeterministicStage('VER-1', 'pre-review-validation', $this->fixture->workspace);

        self::assertSame('build', $projection->currentStageId, 'the candidate goes back to build, not on to the reviews');
        $feedback = $this->repairFeedback();
        self::assertNotNull($feedback);
        self::assertStringContainsString('[FAIL] board: missing-task-brief', $feedback);
    }

    public function testAValidBoardAddsNothingToAPassingStage(): void
    {
        $this->writeBoard(<<<'MD'
# VER-1: Backlog card

- **Ticket:** VER-1
- **Lane:** BACKLOG
- **Status:** Backlog
MD);
        $this->fixture->reachPreReviewWith("<?php\nfinal class Foo { public const int VALUE = 1; }\n");

        $projection = (new ExecutionGateway($this->fixture->root))->runDeterministicStage('VER-1', 'pre-review-validation', $this->fixture->workspace);

        self::assertNotSame('build', $projection->currentStageId);
        $state = (new ExecutionStateStore($this->fixture->root))->find('VER-1');
        self::assertNotNull($state);
        $history = $state->history;
        $last = end($history);
        self::assertNotFalse($last);
        self::assertSame('pre-review-validation', $last->result->stageId);
        self::assertStringNotContainsString('board', $last->result->summary);
    }

    private function writeBoard(string $card): void
    {
        mkdir($this->fixture->root . '/.agent-loop/todo/cards', 0o775, true);
        file_put_contents($this->fixture->root . '/.agent-loop/todo/board.md', "# Board Metadata\n\n- **Project prefix:** VER\n");
        file_put_contents($this->fixture->root . '/.agent-loop/todo/cards/VER-1.md', $card . "\n");
    }

    private function repairFeedback(): ?string
    {
        $plan = (new ExecutionPlanStore($this->fixture->root))->load('VER-1');
        $state = (new ExecutionStateStore($this->fixture->root))->find('VER-1');

        return ValidationRepairFeedback::forRepairStage($plan, $state, $state?->currentStageId);
    }
}
