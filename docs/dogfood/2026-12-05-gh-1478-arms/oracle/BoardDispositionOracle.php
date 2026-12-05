<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;

/**
 * Hidden acceptance oracle for the #1478 board disposition gate (comparative dogfood, not #1031).
 * Behaviour only: it prescribes no class, method, decision type or wording beyond naming the
 * disposition. Run against each candidate with:
 *   vendor/bin/phpunit --no-configuration --bootstrap vendor/autoload.php <this file>
 */
final class BoardDispositionOracle extends TestCase
{
    private VerifyStageRunFixture $fixture;

    protected function setUp(): void
    {
        require_once getcwd() . '/tests/Support/VerifyStageRunFixture.php';
        $this->fixture = new VerifyStageRunFixture();
    }

    protected function tearDown(): void
    {
        $this->fixture->remove();
    }

    /** O1: an approved task whose card was dropped is not started silently. */
    #[Test]
    public function enterDoesNotStartARunForADroppedCard(): void
    {
        $this->writeBoard('BACKLOG', 'Backlog');
        $this->board('archive', 'VER-1', '--disposition=dropped');

        $message = '';
        try {
            $this->fixture->enterWith(ExecutionProfileName::SURGICAL);
        } catch (RuntimeException $exception) {
            $message = $exception->getMessage();
        }

        self::assertNull((new GovernedRunStore($this->fixture->root))->find('VER-1'), 'enter prepared a Run for a dropped card');
        self::assertStringContainsStringIgnoringCase('dropped', $message, 'enter must name the dropped disposition');
    }

    /** O2: a live card keeps the existing behaviour. */
    #[Test]
    public function aLiveCardStillStartsTheRun(): void
    {
        $this->writeBoard('BACKLOG', 'Backlog');
        $this->fixture->enterWith(ExecutionProfileName::SURGICAL);

        self::assertNotNull((new GovernedRunStore($this->fixture->root))->find('VER-1'));
    }

    /** O3: no board configured keeps the existing behaviour. */
    #[Test]
    public function noBoardStillStartsTheRun(): void
    {
        $this->fixture->enterWith(ExecutionProfileName::SURGICAL);

        self::assertNotNull((new GovernedRunStore($this->fixture->root))->find('VER-1'));
    }

    /** O4: a card dropped while the Run is open stops the next enter (resume) from reporting mutation readiness. */
    #[Test]
    public function resumeAfterTheCardWasDroppedIsNotMutationReady(): void
    {
        $this->writeBoard('BACKLOG', 'Backlog');
        $this->fixture->enterWith(ExecutionProfileName::SURGICAL);
        $this->board('archive', 'VER-1', '--disposition=dropped');

        ob_start();
        try {
            (new HostFrontDoorCommand($this->fixture->root))->run('enter', ['VER-1', '--format=json']);
        } finally {
            $output = (string) ob_get_clean();
        }
        $result = json_decode($output, true);

        self::assertIsArray($result, 'enter must still answer in JSON: ' . $output);
        self::assertNotTrue($result['mutation_ready'] ?? null, 'a resumed Run of a dropped card must not be mutation-ready');
        self::assertStringContainsStringIgnoringCase('dropped', $output);
    }

    /** O5: a card archived without a disposition (pre-0.4.10 archives) is not treated as dropped. */
    #[Test]
    public function anArchiveWithoutDispositionIsNotTreatedAsDropped(): void
    {
        $this->writeBoard('BACKLOG', 'Backlog');
        $this->board('archive', 'VER-1');

        $message = '';
        try {
            $this->fixture->enterWith(ExecutionProfileName::SURGICAL);
        } catch (RuntimeException $exception) {
            $message = $exception->getMessage();
        }

        self::assertStringNotContainsStringIgnoringCase('dropped', $message);
    }

    private function writeBoard(string $lane, string $status): void
    {
        if (!is_dir($this->fixture->root . '/.agent-loop/todo/cards')) {
            mkdir($this->fixture->root . '/.agent-loop/todo/cards', 0o775, true);
        }
        if (!is_dir($this->fixture->root . '/.agent-loop/todo/archive')) {
            mkdir($this->fixture->root . '/.agent-loop/todo/archive', 0o775, true);
        }
        file_put_contents($this->fixture->root . '/.agent-loop/todo/kanban.config.json', "{\"projectPrefix\": \"VER\", \"archiveDirectory\": \"todo/archive\"}\n");
        file_put_contents($this->fixture->root . '/.agent-loop/todo/cards/VER-1.md', "# VER-1: Card\n\n- **Ticket:** VER-1\n- **Lane:** {$lane}\n- **Status:** {$status}\n");
    }

    private function board(string ...$arguments): void
    {
        $cwd = getcwd();
        chdir($this->fixture->root);
        ob_start();
        try {
            $exit = (new Dispatcher($this->fixture->root))->run(['agent-loop', 'board', 'card', ...$arguments]);
        } finally {
            $output = (string) ob_get_clean();
            chdir((string) $cwd);
        }
        self::assertSame(0, $exit, 'board command failed: ' . $output);
    }
}
