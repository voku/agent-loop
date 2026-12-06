<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentKanban\ExternalIssue\ExternalIssueProvider;
use voku\AgentKanban\ExternalIssue\ExternalIssueRecord;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;

/**
 * #1478 task validity: an approved Contract whose board card was dropped, went missing, or whose issue is
 * no longer active remotely used to be entered, resumed and finished silently. Loop now stops at a human
 * decision, reading the card only through agent-kanban's typed API.
 */
final class TaskCardValidityRoutingTest extends TestCase
{
    private const string TASK = 'KAN-1478';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-task-validity-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/.agent-loop/todo/cards', 0o775, true);
        mkdir($this->root . '/.agent-loop/todo/archive', 0o775, true);
        file_put_contents(
            $this->root . '/.agent-loop/todo/kanban.config.json',
            "{\"projectPrefix\": \"KAN\", \"archiveDirectory\": \"todo/archive\"}\n",
        );
        file_put_contents($this->cardPath(), '# ' . self::TASK . ": Validate the task\n\n- **Ticket:** " . self::TASK
            . "\n- **Lane:** READY\n- **Status:** Selected\n\n## Agent Task Brief\n\nKeep the task valid.\n");
        file_put_contents($this->root . '/src/Greeter.php', "<?php\n\nfinal class Greeter {}\n");
        $this->planAndApprove(self::TASK);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testADroppedCardBeforeTheFirstEnterPreparesNoRunAndAsksAHuman(): void
    {
        $this->archive(['--disposition=dropped']);

        [$exit, $payload] = $this->frontDoor('enter');

        self::assertSame(2, $exit);
        self::assertFalse($payload['mutation_ready']);
        $this->assertDecisionNames(RunManifestProjector::TASK_CARD_DROPPED, 'disposition `dropped`', $payload);
        self::assertSame('archived_dropped', $payload['manifest']['references']['board']['state']);
        self::assertSame('dropped', $payload['manifest']['references']['board']['archive_disposition']);
        self::assertNull((new GovernedRunStore($this->root))->find(self::TASK), 'no Run is prepared');
    }

    public function testACardDroppedAfterTheRunWasPreparedStopsResumeAndFinish(): void
    {
        [, $entered] = $this->frontDoor('enter');
        self::assertTrue($entered['mutation_ready'], 'an active card enters as before');
        self::assertSame([], $entered['manifest']['disagreements']);

        $this->archive(['--disposition=dropped']);

        [$exit, $resumed] = $this->frontDoor('enter');
        self::assertSame(2, $exit);
        self::assertFalse($resumed['mutation_ready']);
        $this->assertDecisionNames(RunManifestProjector::TASK_CARD_DROPPED, 'disposition `dropped`', $resumed);

        [$finishExit, $finished] = $this->frontDoor('finish');
        self::assertSame(2, $finishExit);
        self::assertFalse($finished['complete']);
        $this->assertDecisionNames(RunManifestProjector::TASK_CARD_DROPPED, 'disposition `dropped`', $finished);
    }

    public function testAMissingCardRoutesToAHumanDecision(): void
    {
        $this->frontDoor('enter');
        unlink($this->cardPath());

        [$exit, $payload] = $this->frontDoor('enter');

        self::assertSame(2, $exit);
        self::assertFalse($payload['mutation_ready']);
        self::assertSame('missing', $payload['manifest']['references']['board']['state']);
        $this->assertDecisionNames(RunManifestProjector::TASK_CARD_MISSING, 'neither active nor archived', $payload);

        [, $finished] = $this->frontDoor('finish');
        self::assertFalse($finished['complete']);
        self::assertSame('decision_required', $finished['next_action_kind']);
    }

    public function testCardsArchivedAsCompletedOrWithoutADispositionKeepTodaysBehaviour(): void
    {
        $this->frontDoor('enter');
        $card = (string) file_get_contents($this->cardPath());
        foreach ([['--disposition=completed'], []] as $options) {
            $this->archive($options);

            [, $payload] = $this->frontDoor('enter');

            self::assertSame('not_linked', $payload['manifest']['references']['board']['state']);
            self::assertSame([], $payload['manifest']['disagreements']);
            self::assertTrue($payload['mutation_ready']);

            unlink($this->root . '/.agent-loop/todo/archive/' . self::TASK . '.md');
            file_put_contents($this->cardPath(), $card);
        }
    }

    public function testTaskIdsThatAreNoCardIdsAndBoardlessTasksKeepTodaysBehaviour(): void
    {
        $this->planAndApprove('adhoc-task');
        $adHoc = (new RunManifestProjector($this->root))->project('adhoc-task');
        self::assertSame('ad_hoc_task', $adHoc->references['board']['state']);
        self::assertSame([], $adHoc->disagreements);

        // A card id of no configured board is no card of this board: not asked about.
        $this->planAndApprove('OTHER-1478');
        $foreign = (new RunManifestProjector($this->root))->project('OTHER-1478');
        self::assertSame('not_linked', $foreign->references['board']['state']);
        self::assertSame([], $foreign->disagreements);

        unlink($this->root . '/.agent-loop/todo/kanban.config.json');
        $this->removeDirectory($this->root . '/.agent-loop/todo');
        $boardless = (new RunManifestProjector($this->root))->project(self::TASK);
        self::assertSame('not_configured', $boardless->references['board']['state']);
        self::assertSame([], $boardless->disagreements);
    }

    public function testAnIssueNoLongerActiveRemotelyRoutesToAHumanDecisionOnlyWithAProvider(): void
    {
        [, $active] = $this->frontDoor('enter', provider: self::provider([self::TASK]));
        self::assertTrue($active['mutation_ready'], 'an issue the provider still reports active changes nothing');
        self::assertSame([], $active['manifest']['disagreements']);

        [$exit, $inactive] = $this->frontDoor('enter', provider: self::provider([]));
        self::assertSame(2, $exit);
        self::assertFalse($inactive['mutation_ready']);
        $this->assertDecisionNames(RunManifestProjector::TASK_ISSUE_INACTIVE_REMOTELY, 'no longer active remotely', $inactive);

        [, $finished] = $this->frontDoor('finish', provider: self::provider([]));
        self::assertFalse($finished['complete']);
        self::assertSame('decision_required', $finished['next_action_kind']);

        [, $withoutProvider] = $this->frontDoor('enter');
        self::assertTrue($withoutProvider['mutation_ready'], 'without a provider nothing is fetched and nothing changes');
    }

    /** @param array<string, mixed> $payload */
    private function assertDecisionNames(string $code, string $phrase, array $payload): void
    {
        self::assertSame('decision_required', $payload['next_action_kind']);
        self::assertNull($payload['next_action_invocation']);
        self::assertStringContainsString($phrase, $payload['next_action']);
        self::assertSame($code, $payload['blockers'][0]['code'] ?? null);
        self::assertSame('human_authority', $payload['human_decision']['type'] ?? null);
        $subject = $payload['human_decision']['subject'] ?? [];
        self::assertIsArray($subject);
        self::assertSame($code, $subject['blockers'][0]['code'] ?? null);
        self::assertStringContainsString($phrase, (string) ($subject['blockers'][0]['message'] ?? ''));
    }

    /** @param list<string> $activeKeys */
    private static function provider(array $activeKeys): ExternalIssueProvider
    {
        return new readonly class ($activeKeys) implements ExternalIssueProvider {
            /** @param list<string> $activeKeys */
            public function __construct(private array $activeKeys)
            {
            }

            public function systemName(): string
            {
                return 'tracker';
            }

            public function fetchActiveIssues(string $query): array
            {
                return array_map(
                    static fn (string $key): ExternalIssueRecord => new ExternalIssueRecord($key, '', 'Selected', null),
                    $this->activeKeys,
                );
            }
        };
    }

    private function planAndApprove(string $taskId): void
    {
        self::assertSame(0, $this->dispatch([
            'agent-loop', 'workflow', 'plan', $taskId, '--by', 'lars', '--file', 'src/Greeter.php',
            '--goal', 'Keep the task valid.', '--validation', 'php -l src/Greeter.php',
        ]), 'plan');
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'approve', $taskId, '--revision', '1', '--by', 'lars']), 'approve');
    }

    /** @param list<string> $options */
    private function archive(array $options = []): void
    {
        self::assertSame(0, $this->dispatch(['agent-loop', 'board', 'card', 'archive', self::TASK, ...$options]), 'archive');
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function frontDoor(string $command, ?ExternalIssueProvider $provider = null): array
    {
        if ($command === 'enter') {
            ManualProfileLifecycleFixture::beforeEnter($this->root, self::TASK);
        }
        $cwd = getcwd();
        chdir($this->root);
        ob_start();
        try {
            $exit = (new HostFrontDoorApplication($this->root, $provider))->run($command, [self::TASK, '--format=json']);
        } finally {
            $output = (string) ob_get_clean();
            if (is_string($cwd)) {
                chdir($cwd);
            }
        }
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return [$exit, $payload];
    }

    /** @param list<string> $argv */
    private function dispatch(array $argv): int
    {
        $cwd = getcwd();
        chdir($this->root);
        ob_start();
        try {
            return (new Dispatcher($this->root))->run($argv);
        } finally {
            ob_end_clean();
            if (is_string($cwd)) {
                chdir($cwd);
            }
        }
    }

    private function cardPath(): string
    {
        return $this->root . '/.agent-loop/todo/cards/' . self::TASK . '.md';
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
