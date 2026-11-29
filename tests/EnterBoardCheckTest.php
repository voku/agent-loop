<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\TaskContractStore;

/**
 * GH-1233: a task card that verify would reject is refused at enter, before a Run exists, instead
 * of passing build and both reviews and stopping only at verify.
 */
final class EnterBoardCheckTest extends TestCase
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

    public function testEnterRefusesAnInvalidTaskCardAndPreparesOnceItIsFixed(): void
    {
        $this->writeBoard(<<<'MD'
# VER-1: Written by hand

- **Ticket:** VER-1
- **Lane:** READY
- **Status:** Ready
MD);

        try {
            $this->fixture->enterWith(ExecutionProfileName::SURGICAL);
            self::fail('enter must refuse an invalid task card');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('enter.preparation_failed', $exception->getMessage());
            self::assertStringContainsString('[FAIL] board: missing-task-brief', $exception->getMessage());
        }
        self::assertNull((new GovernedRunStore($this->fixture->root))->find('VER-1'), 'no Run exists before the card is fixed');

        // The remedy the refusal names: complete the card, keeping it in READY.
        $this->writeBoard(<<<'MD'
# VER-1: Written by hand

- **Ticket:** VER-1
- **Lane:** READY
- **Status:** Ready

## Agent Task Brief

Change Foo within the approved scope.
MD);
        ob_start();
        try {
            $exit = (new HostFrontDoorCommand($this->fixture->root))->run('enter', ['VER-1', '--format=json']);
        } finally {
            $output = (string) ob_get_clean();
        }

        self::assertSame(0, $exit, $output);
        self::assertNotNull((new GovernedRunStore($this->fixture->root))->find('VER-1'));
    }

    public function testQuickRefusesBeforeItCreatesAContract(): void
    {
        $root = $this->fixture->root;
        mkdir($root . '/src', 0o775, true);
        file_put_contents($root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($root . '/.gitignore', "/.agent-loop/\n");
        foreach ([['init', '-q'], ['config', 'user.email', 'x@y.test'], ['config', 'user.name', 'X'], ['add', '.'], ['commit', '-qm', 'base']] as $arguments) {
            $this->fixture->git($root, ...$arguments);
        }
        $this->writeBoard(<<<'MD'
# VER-1: Written by hand

- **Ticket:** VER-1
- **Lane:** READY
- **Status:** Ready
MD);

        ob_start();
        try {
            $exit = (new HostFrontDoorCommand($root))->run('quick', ['VER-1', 'Edit Foo', '--file=src/Foo.php', '--actor=lars', '--format=json']);
        } finally {
            $output = (string) ob_get_clean();
        }

        self::assertNotSame(0, $exit);
        self::assertStringContainsString('missing-task-brief', $output);
        self::assertNull((new TaskContractStore($root))->find('VER-1'), 'a refused quick leaves no Contract that would block a retry');
    }

    public function testAValidBoardDoesNotChangeEnter(): void
    {
        $this->writeBoard(<<<'MD'
# VER-1: Backlog card

- **Ticket:** VER-1
- **Lane:** BACKLOG
- **Status:** Backlog
MD);

        $this->fixture->enterWith(ExecutionProfileName::SURGICAL);

        self::assertNotNull((new GovernedRunStore($this->fixture->root))->find('VER-1'));
    }

    private function writeBoard(string $card): void
    {
        if (!is_dir($this->fixture->root . '/.agent-loop/todo/cards')) {
            mkdir($this->fixture->root . '/.agent-loop/todo/cards', 0o775, true);
        }
        file_put_contents($this->fixture->root . '/.agent-loop/todo/board.md', "# Board Metadata\n\n- **Project prefix:** VER\n");
        file_put_contents($this->fixture->root . '/.agent-loop/todo/cards/VER-1.md', $card . "\n");
    }
}
