<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Run\LinkedCardValidity;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunVerificationReceiptStore;
use voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture;
use voku\AgentLoop\Tests\Support\RecordingExternalIssueProvider;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;

/**
 * #1478 task validity: an approved task whose linked board card (card id = task id) was dropped, is missing,
 * or is no longer active remotely stops at a human decision in enter and finish instead of proceeding
 * silently. Every card fact comes from agent-kanban's typed API; active, completed, undisposed, unlinked and
 * board-less tasks keep their behaviour, and without a declared provider nothing is fetched.
 */
#[Group('slow')]
final class LinkedCardTaskValidityTest extends TestCase
{
    private const TASK = 'KAN-1478';

    private string $root;

    protected function setUp(): void
    {
        RecordingExternalIssueProvider::reset();
        $this->root = sys_get_temp_dir() . '/agent-loop-task-validity-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/.agent-loop/todo/cards', 0o775, true);
        file_put_contents(
            $this->root . '/.agent-loop/todo/kanban.config.json',
            "{\"projectPrefix\": \"KAN\", \"archiveDirectory\": \"todo/archive\"}\n",
        );
        file_put_contents($this->root . '/src/Greeter.php', "<?php\n\ndeclare(strict_types=1);\n\nfinal class Greeter\n{\n}\n");
    }

    protected function tearDown(): void
    {
        RecordingExternalIssueProvider::reset();
        $this->removeDirectory($this->root);
    }

    public function testEnterOnADroppedCardPreparesNoRunAndAsksAHumanNamingTheDisposition(): void
    {
        $this->writeCard();
        $this->planAndApprove();
        $this->archive(['--disposition=dropped']);

        [$exit, $payload] = $this->enterJson();

        self::assertSame(2, $exit);
        self::assertFalse($payload['mutation_ready']);
        self::assertSame('decision_required', $payload['next_action_kind']);
        self::assertNull($payload['next_action_invocation']);
        self::assertStringContainsString('disposition dropped', $payload['next_action']);
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/runs', 'no Run was prepared');
        self::assertSame(RunManifestProjector::ARCHIVED_DROPPED, $payload['manifest']['references']['board']['state']);
        self::assertSame('dropped', $payload['manifest']['references']['board']['archive_disposition']);
        self::assertSame([LinkedCardValidity::DROPPED], array_column($payload['blockers'], 'code'));

        $decision = $payload['human_decision'];
        self::assertSame('human_authority', $decision['type']);
        self::assertSame('dropped', $decision['subject']['task_validity']['archive_disposition']);
        self::assertSame('dropped', $decision['subject']['task_validity']['reason']);
        self::assertSame(self::TASK, $decision['subject']['task_validity']['card_id']);
        self::assertSame(['restore_card', 'keep_blocked'], array_column($decision['card']['choices'], 'id'));
        self::assertSame(['agent-loop board card restore ' . self::TASK, null], array_column($decision['card']['choices'], 'command'));
    }

    public function testRestoringTheDroppedCardLetsEnterPrepareTheApprovedRun(): void
    {
        $this->writeCard();
        $this->planAndApprove();
        $this->archive(['--disposition=dropped']);
        self::assertSame('decision_required', $this->enterJson()[1]['next_action_kind']);

        self::assertSame(0, $this->dispatch(['agent-loop', 'board', 'card', 'restore', self::TASK]));

        [, $payload] = $this->enterJson();
        self::assertTrue($payload['mutation_ready']);
        self::assertSame('linked', $payload['manifest']['references']['board']['state']);
        self::assertSame([], $payload['manifest']['disagreements']);
    }

    public function testCardDroppedAfterThePreparedRunStopsResumeAndFinish(): void
    {
        $this->writeCard();
        $this->planAndApprove();
        self::assertTrue($this->enterJson()[1]['mutation_ready']);
        file_put_contents($this->root . '/src/Greeter.php', "<?php\n\ndeclare(strict_types=1);\n\nfinal class Greeter\n{\n    public function hi(): string\n    {\n        return 'hi';\n    }\n}\n");
        $this->frontDoor('finish');
        $this->frontDoor('finish', ['--reviewed-report-sha256', $this->reviewSha256(), '--by', 'lars']);
        $this->archive(['--disposition=dropped']);

        [, $resume] = $this->enterJson();
        self::assertFalse($resume['mutation_ready']);
        self::assertSame('decision_required', $resume['next_action_kind']);
        self::assertStringContainsString('disposition dropped', $resume['next_action']);
        self::assertSame('dropped', $resume['human_decision']['subject']['task_validity']['archive_disposition']);

        [, $output] = $this->frontDoor('finish', ['--learning', 'no_durable_learning', '--learning-reason', 'none', '--by', 'lars', '--format=json']);
        $finish = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($finish);
        self::assertFalse($finish['complete']);
        self::assertSame('decision_required', $finish['next_action_kind']);
        self::assertStringContainsString('disposition dropped', $finish['next_action']);
        self::assertSame('dropped', $finish['human_decision']['subject']['task_validity']['archive_disposition'] ?? null);
        self::assertNull((new RunVerificationReceiptStore($this->root))->find(self::TASK), 'the Run was not closed');
    }

    public function testAMissingLinkedCardAsksAHuman(): void
    {
        $this->planAndApprove();

        [$exit, $payload] = $this->enterJson();

        self::assertSame(2, $exit);
        self::assertFalse($payload['mutation_ready']);
        self::assertSame('decision_required', $payload['next_action_kind']);
        self::assertSame('missing', $payload['manifest']['references']['board']['state']);
        self::assertSame([LinkedCardValidity::MISSING], array_column($payload['blockers'], 'code'));
        self::assertSame('missing', $payload['human_decision']['subject']['task_validity']['reason']);
        self::assertSame(['keep_blocked'], array_column($payload['human_decision']['card']['choices'], 'id'));
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/runs');
    }

    public function testAnIssueNoLongerActiveRemotelyAsksAHuman(): void
    {
        $this->writeCard();
        $this->planAndApprove();
        $this->declareProvider('project = KAN');
        RecordingExternalIssueProvider::$activeKeys = ['KAN-1'];

        [, $payload] = $this->enterJson();

        self::assertFalse($payload['mutation_ready']);
        self::assertSame('decision_required', $payload['next_action_kind']);
        self::assertSame([LinkedCardValidity::INACTIVE_REMOTELY], array_column($payload['blockers'], 'code'));
        self::assertSame('inactive_remotely', $payload['human_decision']['subject']['task_validity']['reason']);
        self::assertContains('project = KAN', RecordingExternalIssueProvider::$queries);
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/runs');
    }

    public function testAnIssueStillActiveRemotelyProceeds(): void
    {
        $this->writeCard();
        $this->planAndApprove();
        $this->declareProvider('project = KAN');
        RecordingExternalIssueProvider::$activeKeys = [self::TASK];

        [, $payload] = $this->enterJson();

        self::assertTrue($payload['mutation_ready']);
        self::assertSame([], $payload['manifest']['disagreements']);
        self::assertNotSame([], RecordingExternalIssueProvider::$queries);
    }

    public function testAFailingProviderBlocksInsteadOfGuessing(): void
    {
        $this->writeCard();
        $this->planAndApprove();
        $this->declareProvider('');
        RecordingExternalIssueProvider::$fail = true;

        [, $payload] = $this->enterJson();

        self::assertFalse($payload['mutation_ready']);
        self::assertSame([LinkedCardValidity::PROVIDER_UNAVAILABLE], array_column($payload['blockers'], 'code'));
        self::assertSame('host_work', $payload['next_action_kind']);
        self::assertStringContainsString('tracker is unreachable', $payload['next_action']);
    }

    public function testAnActiveCardWithoutAProviderProceedsAndFetchesNothing(): void
    {
        $this->writeCard();
        $this->planAndApprove();

        [$exit, $payload] = $this->enterJson();

        self::assertSame(0, $exit);
        self::assertTrue($payload['mutation_ready']);
        self::assertSame('linked', $payload['manifest']['references']['board']['state']);
        self::assertSame([], $payload['manifest']['disagreements']);
        self::assertSame([], RecordingExternalIssueProvider::$queries, 'no provider is declared, so nothing is fetched');
    }

    public function testCardsArchivedAsCompletedOrWithoutADispositionKeepTodaysBehaviour(): void
    {
        foreach ([['--disposition=completed'], []] as $options) {
            $this->writeCard();
            $this->planAndApprove();
            $this->archive($options);

            $manifest = (new RunManifestProjector($this->root))->project(self::TASK);
            self::assertSame('not_linked', $manifest->references['board']['state']);
            self::assertSame([], $manifest->disagreements);
            self::assertNotSame('decision_required', $manifest->nextActionKind);

            $this->removeDirectory($this->root . '/.agent-loop/todo/archive');
            $this->removeDirectory($this->root . '/.agent-loop/contracts');
        }
    }

    public function testTasksWithoutABoardOrWithoutACardIdKeepTodaysBehaviour(): void
    {
        $this->planAndApprove('ad-hoc-task');
        $adHoc = (new RunManifestProjector($this->root))->project('ad-hoc-task');
        self::assertSame('ad_hoc_task', $adHoc->references['board']['state']);
        self::assertSame([], $adHoc->disagreements);

        $this->planAndApprove('OTHER-7');
        $otherPrefix = (new RunManifestProjector($this->root))->project('OTHER-7');
        self::assertSame('not_linked', $otherPrefix->references['board']['state']);
        self::assertSame([], $otherPrefix->disagreements);

        $this->removeDirectory($this->root . '/.agent-loop/todo');
        $this->planAndApprove();
        $noBoard = (new RunManifestProjector($this->root))->project(self::TASK);
        self::assertSame('not_configured', $noBoard->references['board']['state']);
        self::assertSame([], $noBoard->disagreements);
    }

    private function writeCard(): void
    {
        file_put_contents(
            $this->root . '/.agent-loop/todo/cards/' . self::TASK . '.md',
            '# ' . self::TASK . ": Check task validity\n\n- **Ticket:** " . self::TASK
            . "\n- **Lane:** READY\n- **Status:** Selected\n\n## Agent Task Brief\n\nStop when the card is dropped.\n",
        );
    }

    private function planAndApprove(string $taskId = self::TASK): void
    {
        self::assertSame(0, $this->dispatch([
            'agent-loop', 'workflow', 'plan', $taskId,
            '--by', 'lars',
            '--file', 'src/Greeter.php',
            '--goal', 'Stop when the linked card no longer names wanted work.',
            '--validation', 'php -l src/Greeter.php',
        ]), 'plan ' . $taskId);
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'approve', $taskId, '--revision', '1', '--by', 'lars']), 'approve ' . $taskId);
    }

    /** @param list<string> $options */
    private function archive(array $options = []): void
    {
        self::assertSame(0, $this->dispatch(['agent-loop', 'board', 'card', 'archive', self::TASK, ...$options]), 'archive');
    }

    private function declareProvider(string $query): void
    {
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'version' => 1,
            'board' => ['external_issue_provider' => ['class' => RecordingExternalIssueProvider::class, 'query' => $query]],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function enterJson(): array
    {
        [$exit, $output] = $this->frontDoor('enter', ['--format=json']);
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return [$exit, $payload];
    }

    private function reviewSha256(): string
    {
        ob_start();
        (new Dispatcher($this->root))->run(['agent-loop', 'workflow', 'status', self::TASK, '--format=json']);
        $status = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($status);
        $sha = $status['manifest']['references']['review']['source']['sha256'] ?? null;
        self::assertIsString($sha);

        return $sha;
    }

    /**
     * @param list<string> $rest
     * @return array{0: int, 1: string}
     */
    private function frontDoor(string $command, array $rest = []): array
    {
        if ($command === 'enter') {
            ManualProfileLifecycleFixture::beforeEnter($this->root, self::TASK);
        }
        $cwd = getcwd();
        chdir($this->root);
        ob_start();
        try {
            $exit = (new HostFrontDoorApplication($this->root))->run($command, [self::TASK, ...$rest]);
        } finally {
            $output = (string) ob_get_clean();
            if (is_string($cwd)) {
                chdir($cwd);
            }
        }

        return [$exit, $output];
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
