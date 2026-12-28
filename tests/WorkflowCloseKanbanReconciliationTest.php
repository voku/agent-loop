<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentKanban\ExternalIssue\ExternalIssueProvider;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Run\ClosedRunRecord;
use voku\AgentLoop\Run\RunRetirementStore;
use voku\AgentLoop\Run\RunVerificationReceiptStore;
use voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture;
use voku\AgentLoop\Tests\Support\RecordingExternalIssueProvider;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\TaskValidity;

/**
 * #1406: the linked card follows the governed lifecycle through the real front doors. enter moves a
 * READY card to DOING, a successful close archives it as completed, a close repeated after a crash
 * between the receipt and the archive reconciles it, and a board that refuses never touches the
 * closed Run. AmysEcho NG-76 and NG-77 ran from approval to merge with their cards left in READY.
 */
#[Group('slow')]
final class WorkflowCloseKanbanReconciliationTest extends TestCase
{
    private const TASK = 'KAN-1406';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-close-kanban-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/.agent-loop/todo/cards', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/todo/kanban.config.json', json_encode([
            'projectPrefix' => 'KAN',
            'cardDirectory' => 'todo/cards',
            'archiveDirectory' => 'todo/archive',
            'lanes' => ['BACKLOG', 'READY', 'DOING', 'VERIFY', 'BLOCKED'],
            'transitions' => [
                'BACKLOG' => ['READY'],
                'READY' => ['DOING', 'BLOCKED'],
                'DOING' => ['VERIFY', 'BLOCKED'],
                'VERIFY' => ['DOING'],
                'BLOCKED' => ['READY', 'DOING', 'BACKLOG'],
            ],
            'requiredFieldsByLane' => ['READY' => ['taskBrief']],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        file_put_contents($this->cardPath(), "# " . self::TASK . ": Follow the lifecycle\n\n- **Ticket:** " . self::TASK
            . "\n- **Lane:** READY\n- **Status:** Selected\n\n## Agent Task Brief\n\nKeep the card with the Run.\n");
        $this->writeImplementation('Hello ');
        self::assertSame(0, $this->dispatch([
            'agent-loop', 'workflow', 'plan', self::TASK,
            '--by', 'lars',
            '--file', 'src/Greeter.php',
            '--goal', 'Keep the Kanban card with the governed lifecycle.',
            '--validation', 'php -l src/Greeter.php',
        ]));
        self::assertSame(0, $this->dispatch(['agent-loop', 'map', 'build', '--paths=src', '--backend=structural']), 'map build');
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'approve', self::TASK, '--revision', '1', '--by', 'lars']), 'approve');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testTheCardStartsWithTheRunAndIsArchivedAsCompletedOnClose(): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $card = (string) file_get_contents($this->cardPath());
        self::assertStringContainsString('- **Lane:** DOING', $card, 'enter starts a READY card');
        self::assertStringNotContainsString('Claim', $card, 'agent-loop claims nothing');

        $this->finish();

        self::assertNotNull(ClosedRunRecord::find($this->root, self::TASK));
        self::assertFileDoesNotExist($this->cardPath());
        $archived = (string) file_get_contents($this->archivePath());
        self::assertStringContainsString('- **Lane:** VERIFY', $archived);
        self::assertStringContainsString('completed', $archived);
        $manifest = $this->statusPayload()['manifest'];
        self::assertSame('complete', $manifest['state']);
        self::assertSame([], $manifest['disagreements']);

        // Repeating close changes nothing more.
        [$exit, $payload] = $this->closeJson();
        self::assertSame(0, $exit);
        self::assertSame('already_closed', $payload['status']);
        self::assertNull($payload['board']);
        self::assertSame('none', $payload['next_action']);
    }

    public function testCloseRecoversAfterProcessKillBetweenReceiptAndBoardSync(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('Requires POSIX signal termination.');
        }

        self::assertSame(0, $this->frontDoor('enter'));
        $this->writeImplementation('Hello ', '!');
        $this->frontDoor('finish');
        $this->frontDoor('finish', ['--reviewed-report-sha256', $this->reviewSha256(), '--by', 'lars']);

        $path = (new RunVerificationReceiptStore($this->root))->path(self::TASK);
        self::assertFileDoesNotExist($path);
        $card = file_get_contents($this->cardPath());
        self::assertIsString($card);
        // Hold MarkdownCardRepository's write lock so the child cannot race past the receipt.
        $lock = fopen(dirname($this->cardPath()) . '/.' . basename($this->cardPath()) . '.lock', 'c');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX));
        $log = $this->root . '/finish.log';
        $child = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', 'finish', self::TASK,
                '--learning', 'no_durable_learning', '--learning-reason', 'none', '--by', 'lars'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            $this->root,
        );
        self::assertIsResource($child);
        try {
            $deadline = microtime(true) + 10;
            while (!is_file($path) && proc_get_status($child)['running'] && microtime(true) < $deadline) {
                usleep(10000);
            }
            self::assertFileExists($path, (string) file_get_contents($log));
            $receipt = $this->receiptBytes();
            self::assertTrue(proc_terminate($child, 9));
            $deadline = microtime(true) + 5;
            do {
                usleep(10000);
                $status = proc_get_status($child);
            } while ($status['running'] && microtime(true) < $deadline);
            self::assertTrue($status['signaled']);
            self::assertSame(9, $status['termsig']);
        } finally {
            if (proc_get_status($child)['running']) {
                proc_terminate($child, 9);
            }
            fclose($lock);
            proc_close($child);
        }

        self::assertSame($card, file_get_contents($this->cardPath()));
        self::assertFileDoesNotExist($this->archivePath());
        for ($i = 0; $i < 2; ++$i) {
            [$exit, $output] = $this->closeTextProcess();
            self::assertSame(0, $exit, $output);
            self::assertSame($receipt, $this->receiptBytes());
            self::assertFileDoesNotExist($this->cardPath());
            self::assertSame([$this->archivePath()], glob(dirname($this->archivePath()) . '/*.md'));
        }
        self::assertStringContainsString('completed', (string) file_get_contents($this->archivePath()));
        self::assertSame([], $this->statusPayload()['manifest']['disagreements']);
    }

    /** A crash between the persisted receipt and the archive: the card is still active; closing again finishes the job. */
    public function testARepeatedCloseReconcilesACardLeftBehindByACrash(): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $this->finish();
        // As if the process had stopped before the archive: the card back where it was.
        rename($this->archivePath(), $this->cardPath());
        $this->rewriteLane('DOING');
        $receipt = $this->receiptBytes();
        $reported = $this->statusPayload()['manifest']['disagreements'][0] ?? [];
        self::assertSame('board.active_after_run_complete', $reported['code'] ?? null);
        self::assertSame('agent-loop workflow close KAN-1406 --status done', $reported['repair_action'] ?? null, 'a closed Run names the close that reconciles it');

        [$exit, $payload] = $this->closeJson();

        self::assertSame(0, $exit, json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertSame('already_closed', $payload['status']);
        self::assertTrue($payload['board']['archived']);
        self::assertNull($payload['board']['warning']);
        self::assertFileDoesNotExist($this->cardPath());
        self::assertFileExists($this->archivePath());
        self::assertSame($receipt, $this->receiptBytes(), 'the closed Run is not changed');
    }

    /** With an archive, a VERIFY card of a closed Run is reported and archived by the close the report names. */
    public function testAVerifyCardOfAClosedRunIsArchivedByTheNamedClose(): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $this->finish();
        rename($this->archivePath(), $this->cardPath());
        $this->rewriteLane('VERIFY');
        $reported = $this->statusPayload()['manifest']['disagreements'][0] ?? [];
        self::assertSame('agent-loop workflow close KAN-1406 --status done', $reported['repair_action'] ?? null);

        [$exit, $payload] = $this->closeJson();

        self::assertSame(0, $exit);
        self::assertTrue($payload['board']['archived']);
        self::assertSame([], $this->statusPayload()['manifest']['disagreements']);
    }

    /**
     * A board without an archive (agent-kanban's inferred and board.md boards have none): VERIFY is the
     * completed state. The close moves the card there, the Run converges to none, no command is invented.
     */
    public function testWithoutAnArchiveTheCardEndsInVerifyAndTheRunConverges(): void
    {
        $config = $this->root . '/.agent-loop/todo/kanban.config.json';
        $data = json_decode((string) file_get_contents($config), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        unset($data['archiveDirectory']);
        file_put_contents($config, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $this->finish();

        self::assertStringContainsString('- **Lane:** VERIFY', (string) file_get_contents($this->cardPath()));
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/todo/archive');
        $manifest = $this->statusPayload()['manifest'];
        self::assertSame([], $manifest['disagreements']);
        self::assertSame('none', $manifest['next_action']);

        [$exit, $payload] = $this->closeJson();
        self::assertSame(0, $exit);
        self::assertFalse($payload['board']['mutated'], 'repeating it changes nothing');
        self::assertNull($payload['board']['warning']);
        self::assertSame('none', $payload['next_action']);
    }

    /**
     * Without an archive, a card someone holds cannot be finished by any command agent-loop could run:
     * close names the release in its warning and offers no command, and status names the holder's step.
     */
    public function testAHeldCardWithoutAnArchiveNamesTheReleaseAndNoUnusableCommand(): void
    {
        $config = $this->root . '/.agent-loop/todo/kanban.config.json';
        $data = json_decode((string) file_get_contents($config), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        unset($data['archiveDirectory']);
        file_put_contents($config, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        // The executing agent claims its card; agent-loop does not know who executes.
        file_put_contents($this->cardPath(), str_replace(
            "- **Status:** Selected\n",
            "- **Status:** Selected\n- **Claim:** claude|claimed=2026-12-01T12:00:00+00:00|expires=-|rev=" . str_repeat('0', 64) . "\n",
            (string) file_get_contents($this->cardPath()),
        ));
        $this->finish();
        self::assertStringContainsString('- **Lane:** DOING', (string) file_get_contents($this->cardPath()), 'a held card is not moved');

        [$exit, $payload] = $this->closeJson();

        self::assertSame(0, $exit);
        self::assertNull($payload['board']['repair_action'], 'board card archive fails without an archive');
        self::assertStringContainsString('agent-loop board card release KAN-1406', (string) $payload['board']['warning']);
        self::assertSame('none', $payload['next_action']);
        $reported = $this->statusPayload()['manifest']['disagreements'][0] ?? [];
        self::assertSame('board.active_after_run_complete', $reported['code'] ?? null);
        self::assertArrayNotHasKey('repair_action', $reported, 'close cannot move a held card: no close is offered');
        self::assertStringContainsString('claimed by "claude"', (string) ($reported['message'] ?? ''));
    }

    /** A board that refuses leaves the Run closed and its receipt byte-identical, and says how to finish the card. */
    public function testABoardRefusalNeverTouchesTheClosedRunAndNamesTheRepair(): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        // Someone else holds the card while the Run closes.
        file_put_contents($this->cardPath(), str_replace(
            "- **Status:** Selected\n",
            "- **Status:** Selected\n- **Claim:** someone-else|claimed=2026-12-01T12:00:00+00:00|expires=-|rev=" . str_repeat('0', 64) . "\n",
            (string) file_get_contents($this->cardPath()),
        ));
        $this->finish();
        self::assertNotNull(ClosedRunRecord::find($this->root, self::TASK), 'the Run closed');
        self::assertFileExists($this->cardPath(), 'the held card was not archived');
        $receipt = $this->receiptBytes();
        $card = (string) file_get_contents($this->cardPath());

        [$exit, $payload] = $this->closeJson();

        self::assertSame(0, $exit);
        self::assertSame('already_closed', $payload['status']);
        self::assertFalse($payload['board']['mutated']);
        self::assertStringContainsString('someone-else', (string) $payload['board']['warning']);
        self::assertSame('agent-loop board card archive KAN-1406 --disposition=completed', $payload['board']['repair_action']);
        self::assertSame('agent-loop board card archive KAN-1406 --disposition=completed', $payload['next_action']);
        self::assertSame($receipt, $this->receiptBytes());
        self::assertSame($card, file_get_contents($this->cardPath()), 'the claim is left exactly as it was');

        ob_start();
        $textExit = (new Dispatcher($this->root))->run(['agent-loop', 'workflow', 'close', self::TASK, '--status', 'done']);
        $text = (string) ob_get_clean();
        self::assertSame(0, $textExit);
        self::assertStringContainsString('[WARN] workflow close:', $text);
        self::assertStringContainsString('[ACTION REQUIRED] agent-loop board card archive KAN-1406 --disposition=completed', $text);
    }

    /**
     * A card whose id the archive already holds cannot be archived: close refuses every time. Status reports
     * the card for a human and names no close, so the next action never loops on a command that cannot work.
     */
    public function testADuplicateOfAnArchivedCardNamesNoCloseThatCannotWork(): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $this->finish();
        copy($this->archivePath(), $this->cardPath());
        $this->rewriteLane('VERIFY');

        $disagreement = $this->activeAfterRunComplete();
        self::assertArrayNotHasKey('repair_action', $disagreement);
        self::assertArrayNotHasKey('repair_invocation', $disagreement);
        self::assertStringContainsString('an archived card with this id already exists', $disagreement['message']);
        self::assertStringNotContainsString('workflow close', $disagreement['message']);

        [$exit, $payload] = $this->closeJson();
        self::assertSame(0, $exit);
        self::assertNull($payload['board']['repair_action']);
        self::assertSame('none', $payload['next_action']);
        self::assertFileExists($this->cardPath(), 'the duplicate stays for a human');
        self::assertStringNotContainsString('workflow close', $this->activeAfterRunComplete()['message']);
    }

    /** The duplicate comes first, as in the synchronizer: a release would not let the close archive it either. */
    public function testAHeldDuplicateOfAnArchivedCardNamesNoReleaseBeforeACloseThatCannotWork(): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $this->finish();
        copy($this->archivePath(), $this->cardPath());
        $this->rewriteLane('VERIFY');
        file_put_contents($this->cardPath(), preg_replace(
            '/^(- \*\*Status:\*\* [^\n]*\n)/m',
            "$1- **Claim:** someone-else|claimed=2026-12-01T12:00:00+00:00|expires=-|rev=" . str_repeat('0', 64) . "\n",
            (string) file_get_contents($this->cardPath()),
            1,
        ));
        self::assertStringContainsString('someone-else', (string) file_get_contents($this->cardPath()));

        $disagreement = $this->activeAfterRunComplete();
        self::assertArrayNotHasKey('repair_action', $disagreement);
        self::assertStringContainsString('an archived card with this id already exists', $disagreement['message']);
        self::assertStringNotContainsString('workflow close', $disagreement['message']);

        [$exit, $payload] = $this->closeJson();
        self::assertSame(0, $exit);
        self::assertStringContainsString('an archived card with this id already exists', (string) $payload['board']['warning']);
        self::assertNull($payload['board']['repair_action']);
        self::assertSame('none', $payload['next_action']);
    }

    /** A lane field agent-loop does not fill: status names no close as a repair, and close offers no retry. */
    public function testARequiredFieldTheSyncDoesNotFillNamesNoRepair(): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $configPath = $this->root . '/.agent-loop/todo/kanban.config.json';
        $config = json_decode((string) file_get_contents($configPath), true, 512, JSON_THROW_ON_ERROR);
        $config['requiredFieldsByLane'] = ['READY' => ['taskBrief'], 'VERIFY' => ['validation']];
        file_put_contents($configPath, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        $this->finish();
        self::assertFileExists($this->cardPath(), 'the card stays on the board');

        $disagreement = $this->activeAfterRunComplete();
        self::assertArrayNotHasKey('repair_action', $disagreement);
        self::assertArrayNotHasKey('repair_invocation', $disagreement);
        self::assertStringContainsString('the board refuses the move on the way', $disagreement['message']);
        self::assertStringContainsString('validation', $disagreement['message']);

        [$exit, $payload] = $this->closeJson();
        self::assertSame(0, $exit);
        self::assertStringContainsString('validation', (string) $payload['board']['warning']);
        self::assertNull($payload['board']['repair_action']);
        self::assertSame('none', $payload['next_action']);
    }

    /** A lane field the card already has does not hold the close back: agent-kanban's verifier, not the config, decides. */
    public function testARequiredFieldTheCardAlreadyHasStillNamesTheClose(): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $configPath = $this->root . '/.agent-loop/todo/kanban.config.json';
        $config = json_decode((string) file_get_contents($configPath), true, 512, JSON_THROW_ON_ERROR);
        $config['requiredFieldsByLane'] = ['READY' => ['taskBrief', 'assignee'], 'VERIFY' => ['assignee']];
        file_put_contents($configPath, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        file_put_contents($this->cardPath(), str_replace(
            "- **Status:** ",
            "- **Assignee:** lars\n- **Status:** ",
            (string) file_get_contents($this->cardPath()),
        ));
        // As if the close had stopped before the board: the closed Run's card is still in DOING.
        $card = (string) file_get_contents($this->cardPath());
        $this->finish();
        if (!is_file($this->cardPath())) {
            rename($this->archivePath(), $this->cardPath());
            $this->rewriteLane('DOING');
        }
        self::assertStringContainsString('Assignee', (string) file_get_contents($this->cardPath()), $card);

        $disagreement = $this->activeAfterRunComplete();
        self::assertSame('agent-loop workflow close KAN-1406 --status done', $disagreement['repair_action'] ?? null);

        [$exit, $payload] = $this->closeJson();
        self::assertSame(0, $exit);
        self::assertTrue($payload['board']['archived'], (string) json_encode($payload['board']));
    }

    /** @return array<string, mixed> */
    private function activeAfterRunComplete(): array
    {
        $matches = array_values(array_filter(
            $this->statusPayload()['manifest']['disagreements'],
            static fn (array $disagreement): bool => $disagreement['code'] === 'board.active_after_run_complete',
        ));
        self::assertCount(1, $matches);

        return $matches[0];
    }

    /**
     * A prepared Run whose card went back to READY without a name (another tool, a hand edit): status reports it,
     * and the enter that report names moves it to DOING although enter prepares nothing (#1406, from GH-1406-lanes).
     */
    public function testAReadyCardOfAPreparedRunIsReportedAndStartedByTheNamedEnter(): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $this->rewriteLane('READY');

        $reported = $this->statusPayload()['manifest']['disagreements'][0] ?? [];
        self::assertSame('board.ready_with_governed_run', $reported['code'] ?? null);
        self::assertStringContainsString('KAN-1406 is in READY while', (string) ($reported['message'] ?? ''));
        self::assertSame('agent-loop enter KAN-1406', $reported['repair_action'] ?? null);
        self::assertStringContainsString('- **Lane:** READY', (string) file_get_contents($this->cardPath()), 'status moves nothing');

        self::assertSame(0, $this->frontDoor('enter'), 'the named enter');

        self::assertStringContainsString('- **Lane:** DOING', (string) file_get_contents($this->cardPath()));
        self::assertSame([], $this->statusPayload()['manifest']['disagreements']);
    }

    /** The named-human counterpart: a card a human moved back to READY by name stays put, and the task pauses. */
    public function testAReadyCardANamedHumanMovedBackStaysWhereTheyPutIt(): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        // The fixture board lets DOING go back to READY, so a human can take the card out of work in one move.
        $config = $this->root . '/.agent-loop/todo/kanban.config.json';
        file_put_contents($config, str_replace('"DOING": [', '"DOING": [' . "\n" . '                "READY",', (string) file_get_contents($config)));
        self::assertSame(0, $this->dispatch(['agent-loop', 'board', 'card', 'move', self::TASK, '--to=READY', '--actor=lars']));
        $card = (string) file_get_contents($this->cardPath());

        self::assertSame(2, $this->frontDoor('enter'), 'enter stops at the human decision');

        self::assertSame($card, file_get_contents($this->cardPath()), 'the card stays where the human put it');
        self::assertSame([TaskValidity::CARD_PAUSED], array_column($this->statusPayload()['manifest']['disagreements'], 'code'));
    }

    /** enter on a prepared Run moves only a card that waits: a BLOCKED card stays where a human put it (GH-1406-lanes). */
    public function testAnEnterThatPreparesNothingNeverMovesABlockedCard(): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $this->rewriteLane('BLOCKED');
        $card = (string) file_get_contents($this->cardPath());

        self::assertSame(0, $this->frontDoor('enter'), 'enter again');

        self::assertSame($card, file_get_contents($this->cardPath()));
    }

    /** The first preparation leaves a card a named human blocked in BLOCKED; an unnamed BLOCKED card still starts. */
    public function testTheFirstPreparationLeavesACardANamedHumanBlocked(): void
    {
        self::assertSame(0, $this->dispatch(['agent-loop', 'board', 'card', 'move', self::TASK, '--to=BLOCKED', '--actor=lars']));

        $this->frontDoor('enter');

        self::assertStringContainsString('- **Lane:** BLOCKED', (string) file_get_contents($this->cardPath()));
        self::assertStringContainsString('- **Moved by:** lars', (string) file_get_contents($this->cardPath()));
    }

    public function testTheFirstPreparationStartsAnUnnamedBlockedCard(): void
    {
        self::assertSame(0, $this->dispatch(['agent-loop', 'board', 'card', 'move', self::TASK, '--to=BLOCKED']));

        self::assertSame(0, $this->frontDoor('enter'), 'enter');

        self::assertStringContainsString('- **Lane:** DOING', (string) file_get_contents($this->cardPath()));
    }

    /** The next action of a closed Run whose card is still active is the close the board report names, as a command. */
    public function testTheNextActionOfAClosedRunWithAnActiveCardIsTheNamedClose(): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $this->finish();
        rename($this->archivePath(), $this->cardPath());
        $this->rewriteLane('DOING');

        $manifest = $this->statusPayload()['manifest'];

        self::assertSame('command', $manifest['next_action_kind']);
        self::assertSame('agent-loop workflow close KAN-1406 --status done', $manifest['next_action']);
        self::assertEquals(
            ['executable' => 'agent-loop', 'arguments' => ['workflow', 'close', 'KAN-1406', '--status', 'done'], 'template' => false],
            $manifest['next_action_invocation'],
        );
    }

    /**
     * A closed Run whose card is still active, with a board agent-kanban cannot read (#1406): close refuses as
     * before, but its text and JSON carry the projection's own diagnosis instead of a bare "blocked", and the
     * receipt stays byte-identical. Once the board is repaired, the same close reconciles the card.
     */
    #[DataProvider('unreadableBoards')]
    public function testAnUnreadableBoardAfterCloseKeepsItsDiagnosisAndRecoversOnceRepaired(string $break, string $agentKanbanError): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $this->finish();
        rename($this->archivePath(), $this->cardPath());
        $this->rewriteLane('DOING');
        $receipt = $this->receiptBytes();
        $config = $this->root . '/.agent-loop/todo/kanban.config.json';
        $intact = ['config' => (string) file_get_contents($config), 'card' => (string) file_get_contents($this->cardPath())];
        if ($break === 'config') {
            file_put_contents($config, "{not json\n");
        } else {
            file_put_contents($this->cardPath(), "no card here\n");
        }

        [$exit, $payload] = $this->closeJson();

        self::assertSame(1, $exit);
        self::assertSame('error', $payload['status']);
        $error = (string) $payload['error'];
        self::assertStringContainsString('Final Run projection is not complete after close: blocked', $error);
        self::assertStringContainsString('repair the agent-kanban artifact this task depends on (board.unreadable)', $error);
        self::assertStringContainsString($agentKanbanError, $error);
        self::assertStringContainsString('The durable close evidence already recorded is unchanged', $error);
        self::assertSame($receipt, $this->receiptBytes());

        [$textExit, $text] = $this->closeTextProcess();
        self::assertSame(1, $textExit);
        self::assertStringContainsString('[FAIL] workflow close: Final Run projection is not complete after close: blocked', $text);
        self::assertStringContainsString($agentKanbanError, $text);
        self::assertSame($receipt, $this->receiptBytes());

        file_put_contents($config, $intact['config']);
        file_put_contents($this->cardPath(), $intact['card']);
        [$exit, $payload] = $this->closeJson();

        self::assertSame(0, $exit, json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertSame('already_closed', $payload['status']);
        self::assertTrue($payload['board']['archived']);
        self::assertFileDoesNotExist($this->cardPath());
        self::assertSame($receipt, $this->receiptBytes(), 'the closed Run is not reopened');
    }

    /** @return iterable<string, array{string, string}> */
    public static function unreadableBoards(): iterable
    {
        yield 'invalid board configuration' => ['config', 'Invalid JSON in config file'];
        yield 'malformed card file' => ['card', 'Card is missing required field "Lane"'];
    }

    /**
     * Decision (A) and NG-8 (i) on #1406: a named human brought the archived card of a closed Run back after that
     * close, for example to finish the other items of a multi-item card. The closed Run leaves it alone: status names
     * no close, and neither workflow close nor finish archives it again. The receipt stays as it was.
     */
    public function testACardANamedHumanRestoredAfterTheCloseIsLeftAlone(): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $this->finish();
        $receipt = $this->receiptBytes();
        sleep(1); // agent-kanban records the restore to the second; the close is a second older
        $this->restore(['--by=maria']);

        $manifest = $this->statusPayload()['manifest'];
        self::assertSame('complete', $manifest['state']);
        self::assertSame([], $manifest['disagreements'], 'a restore after the close is no drift');
        self::assertSame('none', $manifest['next_action']);
        self::assertSame('maria', $manifest['references']['board']['restored_by'] ?? null);
        self::assertIsString($manifest['references']['board']['restored_at'] ?? null);

        [$exit, $payload] = $this->closeJson();

        self::assertSame(0, $exit, json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertSame('already_closed', $payload['status']);
        self::assertFalse($payload['board']['archived']);
        self::assertFalse($payload['board']['mutated']);
        self::assertNull($payload['board']['repair_action']);
        self::assertStringContainsString('maria', (string) $payload['board']['warning']);
        self::assertSame('none', $payload['next_action']);
        self::assertFileExists($this->cardPath());
        self::assertFileDoesNotExist($this->archivePath());

        $this->frontDoor('finish');
        self::assertFileExists($this->cardPath(), 'finish on the closed Run closes nothing and leaves the card too');
        self::assertFileDoesNotExist($this->archivePath());
        self::assertSame($receipt, $this->receiptBytes(), 'the closed Run is not changed');
    }

    /**
     * An unnamed restore, or a named one that is not later than the close (left over by a crash of that close), is
     * no human decision Loop can see: the close is named and archives the card as before.
     */
    #[DataProvider('restoresThatAreNoDecision')]
    public function testARestoreThatIsNoLaterNamedDecisionIsReconciledByTheClose(string $by, ?int $restoredSecondsAfterClose): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $this->finish();
        $this->restore($by === '' ? [] : ['--by=' . $by]);
        if ($restoredSecondsAfterClose !== null) {
            $this->rewriteRestoredAt($restoredSecondsAfterClose);
        }

        self::assertSame('agent-loop workflow close KAN-1406 --status done', $this->activeAfterRunComplete()['repair_action'] ?? null);
        [$exit, $payload] = $this->closeJson();

        self::assertSame(0, $exit, json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertTrue($payload['board']['archived']);
        self::assertFileDoesNotExist($this->cardPath());
        self::assertStringNotContainsString('Restored', (string) file_get_contents($this->archivePath()));
    }

    /** @return iterable<string, array{string, int|null}> */
    public static function restoresThatAreNoDecision(): iterable
    {
        yield 'unnamed restore' => ['', null];
        yield 'named, before the close' => ['maria', -60];
        yield 'named, in the second of the close' => ['maria', 0];
        yield "agent-loop's own restore, after the close" => ['agent-loop', 60];
        yield 'a standing: restore, after the close' => ['standing:nightly', 60];
    }

    /**
     * An old restore never blocks completion: a later Run on the same task, planned and approved anew, archives the
     * card as usual when it closes, and that archive drops the restore fields.
     */
    public function testALaterRunArchivesACardANamedHumanRestored(): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $this->finish();
        sleep(1);
        $this->restore(['--by=maria']);
        self::assertSame([], $this->statusPayload()['manifest']['disagreements']);

        self::assertSame(0, $this->dispatch([
            'agent-loop', 'workflow', 'plan', self::TASK, '--by', 'lars', '--supersede',
            '--file', 'src/Greeter.php',
            '--goal', 'Finish the next item of the restored card.',
            '--validation', 'php -l src/Greeter.php',
        ]), 'plan the next item');
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'approve', self::TASK, '--revision', '2', '--by', 'lars']), 'approve');
        self::assertSame(0, $this->frontDoor('enter'), 'enter the next Run');
        $this->writeImplementation('Hi ');
        $this->finish();

        self::assertFileDoesNotExist($this->cardPath());
        $archived = (string) file_get_contents($this->archivePath());
        self::assertStringContainsString('completed', $archived);
        self::assertStringNotContainsString('Restored', $archived);
    }

    /**
     * The close archived the card itself, so the person who approves the next revision is not asked whether the board
     * still wants the task: enter brings the card back to work with the new Run and says so once.
     */
    public function testAnAmendmentTakesTheCardItsCloseArchivedBackToWork(): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $this->finish();
        $this->approveNextRevision();

        [$exit, $payload] = $this->frontDoorJson('enter');

        self::assertSame([], array_column($payload['blockers'] ?? [], 'message'), 'nobody took the task off the board');
        self::assertSame(0, $exit);
        self::assertTrue($payload['mutation_ready']);
        self::assertSame('replaced', $payload['run_transition']);
        self::assertFileDoesNotExist($this->archivePath());
        self::assertStringContainsString('- **Lane:** DOING', (string) file_get_contents($this->cardPath()));
        $restored = array_values(array_filter($payload['warnings'], static fn (array $warning): bool => $warning['code'] === 'enter.kanban_card_restored'));
        self::assertCount(1, $restored);
        self::assertStringContainsString(self::TASK, $restored[0]['message']);
        self::assertStringNotContainsString("\n", $restored[0]['message']);

        [$exit, $payload] = $this->frontDoorJson('enter');
        self::assertSame(0, $exit);
        self::assertNotContains('enter.kanban_card_restored', array_column($payload['warnings'], 'code'));

        $this->finish();
        self::assertFileDoesNotExist($this->cardPath());
        self::assertStringNotContainsString('Restored', (string) file_get_contents($this->archivePath()));
    }

    /**
     * A person's own archive between the close and the new Run keeps its meaning, although a closed Run exists. The
     * unnamed `completed` one leaves the same card as the close did, except for the archiver the close records.
     *
     * @param list<string> $options
     */
    #[DataProvider('archivesByAPersonAfterTheClose')]
    public function testAnArchiveByAPersonAfterTheCloseStillDecidesOverTheAmendment(array $options, ?string $question): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $this->finish();
        $this->approveNextRevision();
        $this->restore();
        $this->archive($options);

        [$exit, $payload] = $this->frontDoorJson('enter');

        self::assertFalse($payload['mutation_ready']);
        self::assertFileExists($this->archivePath());
        self::assertFileDoesNotExist($this->cardPath());
        self::assertNotContains('enter.kanban_card_restored', array_column($payload['warnings'], 'code'));
        if ($question === null) {
            $retirement = (new RunRetirementStore($this->root))->find(self::TASK);
            self::assertSame(RunRetirementStore::BOARD_COMPLETED, $retirement?->status);
            self::assertSame('maria', $retirement->retiredBy);

            return;
        }
        self::assertSame(2, $exit);
        self::assertSame('decision_required', $payload['next_action_kind']);
        self::assertSame([$question], array_column($payload['blockers'], 'code'));
    }

    /** @return iterable<string, array{list<string>, string|null}> the code of the question, or null when the archive ends the Run */
    public static function archivesByAPersonAfterTheClose(): iterable
    {
        yield 'completed, by a named human' => [['--disposition=completed', '--by=maria'], null];
        yield 'completed, without a name' => [['--disposition=completed'], TaskValidity::CARD_ARCHIVED_UNATTRIBUTED];
        yield 'no disposition, by a named human' => [['--by=maria'], TaskValidity::CARD_ARCHIVED_UNATTRIBUTED];
        yield 'neither disposition nor name' => [[], TaskValidity::CARD_ARCHIVED_UNATTRIBUTED];
        yield 'dropped, by a named human' => [['--disposition=dropped', '--by=maria'], TaskValidity::CARD_DROPPED];
        yield 'dropped, without a name' => [['--disposition=dropped'], TaskValidity::CARD_DROPPED];
    }

    public function testAnUnnamedArchiveWhileTheRunOfTheAmendmentIsOpenStillAsks(): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $this->finish();
        $this->approveNextRevision();
        self::assertSame(0, $this->frontDoor('enter'), 'enter the amendment');
        $this->archive(['--disposition=completed']);

        foreach (['enter', 'finish'] as $command) {
            [$exit, $payload] = $this->frontDoorJson($command);

            self::assertSame(2, $exit, $command);
            self::assertSame([TaskValidity::CARD_ARCHIVED_UNATTRIBUTED], array_column($payload['blockers'], 'code'), $command);
            self::assertFileExists($this->archivePath(), $command);
        }
    }

    /** The archiver's name alone proves nothing: without the receipt of a closed Run, the archive was not the close's. */
    public function testAnArchiveInTheNameOfTheCloseWithoutAClosedRunStillAsks(): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $this->archive(['--disposition=completed', '--by=standing:agent-loop']);
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'retire', self::TASK, '--status', 'abandoned', '--reason', 'Planned again.', '--by', 'lars']), 'retire');
        $this->approveNextRevision();

        [$exit, $payload] = $this->frontDoorJson('enter');

        self::assertSame(2, $exit);
        self::assertSame([TaskValidity::CARD_ARCHIVED_UNATTRIBUTED], array_column($payload['blockers'], 'code'));
        self::assertFileExists($this->archivePath());
    }

    /**
     * A restore the board refuses leaves the card archived beside the new, open Run. The reserved archiver is no human,
     * so that asks instead of ending the Run, and the next enter brings the card back once the board permits it.
     */
    public function testARefusedRestoreAsksAndTheNextEnterTriesAgain(): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $this->finish();
        $this->approveNextRevision();
        $config = $this->requireNextActionIn('VERIFY');

        [$exit, $payload] = $this->frontDoorJson('enter');

        self::assertSame(2, $exit);
        self::assertSame([TaskValidity::CARD_ARCHIVED_UNATTRIBUTED], array_column($payload['blockers'] ?? [], 'code'));
        self::assertNull((new RunRetirementStore($this->root))->find(self::TASK), 'the close is no human who ends the Run');
        self::assertStringContainsString('stays in the archive', $this->warning($payload, 'enter.kanban_sync_failed'));

        file_put_contents($this->configPath(), $config);
        [$exit, $payload] = $this->frontDoorJson('enter');

        self::assertSame(0, $exit);
        self::assertTrue($payload['mutation_ready']);
        self::assertStringContainsString('in DOING', $this->warning($payload, 'enter.kanban_card_restored'));
        self::assertStringContainsString('- **Lane:** DOING', (string) file_get_contents($this->cardPath()));
    }

    /** The restore reads the board first, and must not turn enter's own answer about it into a failure. */
    public function testAnUnreadableArchivedCardIsLeftToEntersOwnCheck(): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $this->finish();
        $this->approveNextRevision();
        file_put_contents($this->archivePath(), "no card\n");

        [$exit, $payload] = $this->frontDoorJson('enter');

        self::assertSame(2, $exit);
        self::assertSame([TaskValidity::BOARD_UNREADABLE], array_column($payload['blockers'] ?? [], 'code'));
        self::assertSame("no card\n", file_get_contents($this->archivePath()));
    }

    /** The next revision can be approved while the Run of the amendment is open and its card is still archived. */
    public function testARefusedRestoreIsTriedAgainAfterAnotherRevision(): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $this->finish();
        $this->approveNextRevision();
        $config = $this->requireNextActionIn('VERIFY');
        self::assertSame(2, $this->frontDoor('enter'), 'the refused restore asks');
        $this->approveNextRevision(3);
        file_put_contents($this->configPath(), $config);

        [, $payload] = $this->frontDoorJson('enter');

        self::assertNotContains(TaskValidity::CARD_ARCHIVED_UNATTRIBUTED, array_column($payload['blockers'] ?? [], 'code'));
        self::assertFileExists($this->cardPath());
        self::assertFileDoesNotExist($this->archivePath());
    }

    /** Once a human answered that question by ending the Run, no later enter undoes the archive. */
    public function testARunAHumanEndedOverTheArchivedCardIsNotRevived(): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $this->finish();
        $this->approveNextRevision();
        $config = $this->requireNextActionIn('VERIFY');
        self::assertSame(2, $this->frontDoor('enter'), 'the refused restore asks');
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'retire', self::TASK, '--status', 'abandoned', '--reason', 'Not wanted.', '--by', 'lars']), 'retire');
        file_put_contents($this->configPath(), $config);

        $this->frontDoor('enter');
        self::assertFileExists($this->archivePath());

        $this->approveNextRevision(3);
        foreach (['first', 'second'] as $enter) {
            [, $payload] = $this->frontDoorJson('enter');
            self::assertSame([TaskValidity::CARD_ARCHIVED_UNATTRIBUTED], array_column($payload['blockers'] ?? [], 'code'), $enter);
            self::assertFileExists($this->archivePath(), $enter);
        }
    }

    public function testARefusedMoveAfterTheRestoreSaysTheCardIsBack(): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $this->finish();
        $this->approveNextRevision();
        $this->requireNextActionIn('DOING');

        [, $payload] = $this->frontDoorJson('enter');

        self::assertStringContainsString('is back on the board, but stays in VERIFY', $this->warning($payload, 'enter.kanban_sync_failed'));
        self::assertStringContainsString('- **Lane:** VERIFY', (string) file_get_contents($this->cardPath()));
    }

    /** The restored card is linked again, so the host's tracker is asked before enter prepares or allows anything. */
    public function testAnInactiveIssueStopsTheEnterThatRestoresTheCard(): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $this->finish();
        $this->approveNextRevision();

        [$exit, $payload] = $this->frontDoorJson('enter', new RecordingExternalIssueProvider());

        self::assertSame(2, $exit);
        self::assertFalse($payload['mutation_ready']);
        self::assertSame([TaskValidity::ISSUE_INACTIVE_REMOTELY], array_column($payload['blockers'] ?? [], 'code'));
        self::assertArrayNotHasKey('run_transition', $payload, 'no Run is prepared');
    }

    /** No Run closed, no archive: a refused close (nothing validated or reviewed yet) leaves the card alone. */
    public function testAnUnclosedRunNeverArchivesTheCard(): void
    {
        self::assertSame(0, $this->frontDoor('enter'), 'enter');
        $card = (string) file_get_contents($this->cardPath());

        [$exit, $payload] = $this->closeJson();

        self::assertSame(1, $exit, 'nothing is validated or reviewed yet');
        self::assertArrayNotHasKey('board', $payload);
        self::assertSame($card, file_get_contents($this->cardPath()));
        self::assertNull((new RunVerificationReceiptStore($this->root))->find(self::TASK));
    }

    private function finish(): void
    {
        $this->writeImplementation('Hello ', '!');
        $this->frontDoor('finish');
        $this->frontDoor('finish', ['--reviewed-report-sha256', $this->reviewSha256(), '--by', 'lars']);
        $this->frontDoor('finish', ['--learning', 'no_durable_learning', '--learning-reason', 'none', '--by', 'lars']);
        self::assertSame('complete', $this->statusPayload()['manifest']['state'], 'finish must close the Run');
    }

    private function cardPath(): string
    {
        return $this->root . '/.agent-loop/todo/cards/' . self::TASK . '.md';
    }

    private function archivePath(): string
    {
        return $this->root . '/.agent-loop/todo/archive/' . self::TASK . '.md';
    }

    private function rewriteLane(string $lane): void
    {
        $content = (string) file_get_contents($this->cardPath());
        file_put_contents($this->cardPath(), (string) preg_replace('/^- \*\*Lane:\*\* \S+$/m', '- **Lane:** ' . $lane, $content));
    }

    /** @param list<string> $options */
    private function restore(array $options = []): void
    {
        self::assertSame(0, $this->dispatch(['agent-loop', 'board', 'card', 'restore', self::TASK, ...$options]), 'card restore');
        self::assertFileExists($this->cardPath());
    }

    private function approveNextRevision(int $revision = 2): void
    {
        self::assertSame(0, $this->dispatch([
            'agent-loop', 'workflow', 'plan', self::TASK, '--by', 'lars', '--supersede',
            '--file', 'src/Greeter.php',
            '--goal', 'Amend the closed task.',
            '--validation', 'php -l src/Greeter.php',
        ]), 'plan the amendment');
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'approve', self::TASK, '--revision', (string) $revision, '--by', 'lars']), 'approve the amendment');
    }

    private function configPath(): string
    {
        return $this->root . '/.agent-loop/todo/kanban.config.json';
    }

    /** Makes the board refuse the task's card in that lane; returns the configuration before. */
    private function requireNextActionIn(string $lane): string
    {
        $before = (string) file_get_contents($this->configPath());
        $config = json_decode($before, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        $config['requiredFieldsByLane'][$lane] = ['nextAction'];
        file_put_contents($this->configPath(), json_encode($config, JSON_THROW_ON_ERROR));

        return $before;
    }

    /** @param array<string, mixed> $payload */
    private function warning(array $payload, string $code): string
    {
        $messages = array_column($payload['warnings'], 'message', 'code');
        self::assertArrayHasKey($code, $messages);

        return $messages[$code];
    }

    /** @param list<string> $options */
    private function archive(array $options): void
    {
        self::assertSame(0, $this->dispatch(['agent-loop', 'board', 'card', 'archive', self::TASK, ...$options]), 'card archive');
        self::assertFileExists($this->archivePath());
    }

    /** Sets the card's `Restored at` relative to the closed Run's `verified_at`. */
    private function rewriteRestoredAt(int $secondsAfterClose): void
    {
        $receipt = (new RunVerificationReceiptStore($this->root))->find(self::TASK);
        self::assertNotNull($receipt);
        $at = (new \DateTimeImmutable($receipt->verifiedAt))->modify(sprintf('%+d seconds', $secondsAfterClose))->format(DATE_ATOM);
        $content = (string) file_get_contents($this->cardPath());
        $rewritten = (string) preg_replace('/^- \*\*Restored at:\*\* .+$/m', '- **Restored at:** ' . $at, $content, -1, $count);
        self::assertSame(1, $count, 'the named restore recorded its time');
        file_put_contents($this->cardPath(), $rewritten);
    }

    private function receiptBytes(): string
    {
        $receipt = (new RunVerificationReceiptStore($this->root))->find(self::TASK);
        self::assertNotNull($receipt);

        return (string) file_get_contents($receipt->path);
    }

    /**
     * The text close in its own process: its refusal goes to STDERR.
     *
     * @return array{0: int, 1: string}
     */
    private function closeTextProcess(): array
    {
        $stderr = $this->root . '/close-stderr.txt';
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', 'workflow', 'close', self::TASK, '--status', 'done'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $stderr, 'w']],
            $pipes,
            $this->root,
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($process);
        $output .= (string) file_get_contents($stderr);
        unlink($stderr);

        return [$exit, $output];
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function closeJson(): array
    {
        ob_start();
        $exit = (new Dispatcher($this->root))->run(['agent-loop', 'workflow', 'close', self::TASK, '--status', 'done', '--format=json']);
        $payload = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return [$exit, $payload];
    }

    private function writeImplementation(string $greeting, string $suffix = ''): void
    {
        file_put_contents(
            $this->root . '/src/Greeter.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace Consumer;\n\nfinal class Greeter\n{\n    public function greet(string \$name): string\n    {\n        return '" . $greeting . "' . \$name . '" . $suffix . "';\n    }\n}\n",
        );
    }

    private function reviewSha256(): string
    {
        $sha = $this->statusPayload()['manifest']['references']['review']['source']['sha256'] ?? null;
        self::assertIsString($sha);

        return $sha;
    }

    /** @return array<string, mixed> */
    private function statusPayload(): array
    {
        ob_start();
        (new Dispatcher($this->root))->run(['agent-loop', 'workflow', 'status', self::TASK, '--details', '--format=json']);
        $decoded = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /** @param list<string> $rest */
    private function frontDoor(string $command, array $rest = []): int
    {
        if ($command === 'enter') {
            ManualProfileLifecycleFixture::beforeEnter($this->root, self::TASK);
        }
        ob_start();
        $exit = (new HostFrontDoorCommand($this->root))->run($command, [self::TASK, ...$rest]);
        ob_end_clean();

        return $exit;
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function frontDoorJson(string $command, ?ExternalIssueProvider $provider = null): array
    {
        if ($command === 'enter') {
            ManualProfileLifecycleFixture::beforeEnter($this->root, self::TASK);
        }
        ob_start();
        $exit = (new HostFrontDoorApplication($this->root, $provider, 'status = open'))->run($command, [self::TASK, '--details', '--format=json']);
        $payload = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return [$exit, $payload];
    }

    /** @param list<string> $argv */
    private function dispatch(array $argv): int
    {
        ob_start();
        $exit = (new Dispatcher($this->root))->run($argv);
        ob_end_clean();

        return $exit;
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($directory);
    }
}
