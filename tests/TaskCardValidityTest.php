<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunVerificationReceiptStore;
use voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture;
use voku\AgentLoop\Tests\Support\StaticExternalIssueProvider;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\KanbanTaskValidity;

/**
 * #1478 (task validity): an approved Contract whose linked board card was dropped, vanished, or whose external
 * issue is no longer active stops at a human decision in enter and finish instead of proceeding silently.
 */
#[Group('slow')]
final class TaskCardValidityTest extends TestCase
{
    private const string TASK = 'KAN-1478';

    private string $root;

    protected function setUp(): void
    {
        StaticExternalIssueProvider::reset();
        $this->root = sys_get_temp_dir() . '/agent-loop-task-validity-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/.agent-loop/todo/cards', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/todo/kanban.config.json', json_encode([
            'projectPrefix' => 'KAN',
            'cardDirectory' => 'todo/cards',
            'archiveDirectory' => 'todo/archive',
            'lanes' => ['BACKLOG', 'READY', 'DOING', 'REVIEW', 'VERIFY', 'BLOCKED'],
            'transitions' => [
                'BACKLOG' => ['READY'],
                'READY' => ['DOING', 'BLOCKED'],
                'DOING' => ['REVIEW', 'BLOCKED'],
                'REVIEW' => ['VERIFY', 'DOING'],
                'VERIFY' => ['DOING'],
                'BLOCKED' => ['READY', 'DOING', 'BACKLOG'],
            ],
            'requiredFieldsByLane' => ['READY' => ['taskBrief']],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        file_put_contents($this->cardPath(), '# ' . self::TASK . ": Check task validity\n\n- **Ticket:** " . self::TASK
            . "\n- **Lane:** READY\n- **Status:** Selected\n\n## Agent Task Brief\n\nStop on abandoned work.\n");
        $this->writeImplementation('Hello ');
        self::assertSame(0, $this->dispatch([
            'agent-loop', 'workflow', 'plan', self::TASK,
            '--by', 'lars',
            '--file', 'src/Greeter.php',
            '--goal', 'Stop on a dropped board card.',
            '--validation', 'php -l src/Greeter.php',
        ]));
        self::assertSame(0, $this->dispatch(['agent-loop', 'map', 'build', '--paths=src']), 'map build');
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'approve', self::TASK, '--revision', '1', '--by', 'lars']), 'approve');
    }

    protected function tearDown(): void
    {
        StaticExternalIssueProvider::reset();
        $this->removeDirectory($this->root);
    }

    public function testEnterOnADroppedCardPreparesNoRunAndPresentsTheDroppedDecision(): void
    {
        $this->archive(['--disposition=dropped']);

        [$exit, $payload] = $this->frontDoor('enter');

        self::assertSame(2, $exit);
        self::assertFalse($payload['mutation_ready']);
        self::assertNull((new GovernedRunStore($this->root))->find(self::TASK), 'no Run is prepared for dropped work');
        self::assertSame('decision_required', $payload['next_action_kind']);
        self::assertNull($payload['next_action_invocation']);
        self::assertStringContainsString('disposition `dropped`', $payload['next_action']);
        self::assertSame([KanbanTaskValidity::CARD_DROPPED], array_column($payload['blockers'], 'code'));
        self::assertSame('archived_dropped', $payload['manifest']['references']['board']['state']);
        self::assertSame('dropped', $payload['manifest']['references']['board']['archive_disposition']);
        $decision = $payload['human_decision'] ?? null;
        self::assertIsArray($decision);
        self::assertSame('human_authority', $decision['type']);
        self::assertSame('card_dropped', $decision['subject']['task_validity']['reason']);
        self::assertSame('dropped', $decision['subject']['task_validity']['archive_disposition']);
        self::assertStringContainsString('dropped', (string) $decision['card']['title']);
        self::assertSame(['restore_card', 'stop'], array_column($decision['card']['choices'], 'id'));
        self::assertSame(['agent-loop board card restore ' . self::TASK, null], array_column($decision['card']['choices'], 'command'));
    }

    public function testRestoringTheDroppedCardLetsEnterContinue(): void
    {
        $this->archive(['--disposition=dropped']);
        self::assertSame(0, $this->dispatch(['agent-loop', 'board', 'card', 'restore', self::TASK]));

        [$exit, $payload] = $this->frontDoor('enter');

        self::assertSame(0, $exit, json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertTrue($payload['mutation_ready']);
        self::assertNotNull((new GovernedRunStore($this->root))->find(self::TASK));
    }

    public function testACardDroppedAfterPreparationStopsResumeAndFinish(): void
    {
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        $this->writeImplementation('Hello ', '!');
        $this->frontDoor('finish');
        $this->frontDoor('finish', ['--reviewed-report-sha256', $this->reviewSha256(), '--by', 'lars']);
        // The card moved on with the Run; a human now drops it from wherever it is.
        $this->archive(['--disposition=dropped']);

        [$enterExit, $enter] = $this->frontDoor('enter');
        self::assertSame(2, $enterExit);
        self::assertFalse($enter['mutation_ready']);
        self::assertSame('decision_required', $enter['next_action_kind']);
        self::assertStringContainsString('disposition `dropped`', $enter['next_action']);
        self::assertSame('dropped', $enter['human_decision']['subject']['task_validity']['archive_disposition'] ?? null);

        [$finishExit, $finish] = $this->frontDoor('finish', ['--learning', 'no_durable_learning', '--learning-reason', 'none', '--by', 'lars']);
        self::assertSame(2, $finishExit);
        self::assertFalse($finish['complete']);
        self::assertSame('blocked', $finish['manifest']['state']);
        self::assertSame('decision_required', $finish['next_action_kind']);
        self::assertStringContainsString('disposition `dropped`', $finish['next_action']);
        self::assertSame('human_authority', $finish['human_decision']['type'] ?? null, 'the dropped card outranks the Learning gate');
        self::assertSame('dropped', $finish['human_decision']['subject']['task_validity']['archive_disposition'] ?? null);
        self::assertNull((new RunVerificationReceiptStore($this->root))->find(self::TASK), 'nothing is closed');
    }

    public function testAMissingCardRoutesToADecisionInsteadOfProceeding(): void
    {
        unlink($this->cardPath());

        [$exit, $payload] = $this->frontDoor('enter');

        self::assertSame(2, $exit);
        self::assertFalse($payload['mutation_ready']);
        self::assertNull((new GovernedRunStore($this->root))->find(self::TASK));
        self::assertSame('decision_required', $payload['next_action_kind']);
        self::assertSame([KanbanTaskValidity::CARD_MISSING], array_column($payload['blockers'], 'code'));
        self::assertSame('missing', $payload['manifest']['references']['board']['state']);
        self::assertSame('card_missing', $payload['human_decision']['subject']['task_validity']['reason'] ?? null);
        self::assertSame([null, null], array_column($payload['human_decision']['card']['choices'] ?? [], 'command'));
    }

    public function testACardMissingAfterPreparationStopsFinish(): void
    {
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        unlink($this->cardPath());

        [, $payload] = $this->frontDoor('finish');

        self::assertFalse($payload['complete']);
        self::assertSame('decision_required', $payload['next_action_kind']);
        self::assertSame([KanbanTaskValidity::CARD_MISSING], array_column($payload['blockers'], 'code'));
    }

    public function testCardsArchivedAsCompletedOrWithoutDispositionKeepTodaysBehaviour(): void
    {
        foreach ([['--disposition=completed'], []] as $options) {
            $this->archive($options);

            $manifest = (new RunManifestProjector($this->root))->project(self::TASK);

            self::assertSame('not_linked', $manifest->references['board']['state']);
            self::assertSame([], array_intersect(array_column($manifest->disagreements, 'code'), KanbanTaskValidity::CODES));
            self::assertNotSame('decision_required', $manifest->nextActionKind);

            self::assertSame(0, $this->dispatch(['agent-loop', 'board', 'card', 'restore', self::TASK]));
        }

        $this->archive(['--disposition=completed']);
        [$exit, $payload] = $this->frontDoor('enter');
        self::assertSame(0, $exit);
        self::assertTrue($payload['mutation_ready']);
    }

    public function testAnActiveCardKeepsTodaysBehaviourWithoutAnyProvider(): void
    {
        [$exit, $payload] = $this->frontDoor('enter');

        self::assertSame(0, $exit);
        self::assertTrue($payload['mutation_ready']);
        self::assertSame('linked', $payload['manifest']['references']['board']['state']);
        self::assertSame([], StaticExternalIssueProvider::$queries, 'no provider configured: nothing is fetched');
    }

    public function testATaskIdThatIsNoCardOfTheBoardIsNotQuestioned(): void
    {
        self::assertSame(0, $this->dispatch([
            'agent-loop', 'workflow', 'plan', 'OTHER-7',
            '--by', 'lars', '--file', 'src/Greeter.php', '--goal', 'Unrelated work.', '--validation', 'php -l src/Greeter.php',
        ]));
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'approve', 'OTHER-7', '--revision', '1', '--by', 'lars']));

        $manifest = (new RunManifestProjector($this->root))->project('OTHER-7');

        self::assertSame('not_linked', $manifest->references['board']['state']);
        self::assertSame([], $manifest->disagreements);
    }

    public function testATaskWithoutAConfiguredBoardIsNotQuestioned(): void
    {
        $this->removeDirectory($this->root . '/.agent-loop/todo');

        $manifest = (new RunManifestProjector($this->root))->project(self::TASK);

        self::assertSame('not_configured', $manifest->references['board']['state']);
        self::assertSame([], $manifest->disagreements);
    }

    public function testAnIssueNoLongerActiveRemotelyStopsEnterAndFinish(): void
    {
        $this->configureProvider();
        StaticExternalIssueProvider::$activeKeys = ['KAN-9'];

        [$exit, $payload] = $this->frontDoor('enter');

        self::assertSame(2, $exit);
        self::assertSame(['status = open'], StaticExternalIssueProvider::$queries);
        self::assertFalse($payload['mutation_ready']);
        self::assertNull((new GovernedRunStore($this->root))->find(self::TASK));
        self::assertSame('decision_required', $payload['next_action_kind']);
        self::assertSame([KanbanTaskValidity::ISSUE_INACTIVE_REMOTELY], array_column($payload['blockers'], 'code'));
        self::assertSame('issue_inactive_remotely', $payload['human_decision']['subject']['task_validity']['reason'] ?? null);

        // Active remotely again: enter prepares the Run; the issue then closes and finish stops.
        StaticExternalIssueProvider::$activeKeys = [self::TASK];
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        StaticExternalIssueProvider::$activeKeys = [];

        [, $finish] = $this->frontDoor('finish');

        self::assertFalse($finish['complete']);
        self::assertSame('decision_required', $finish['next_action_kind']);
        self::assertSame([KanbanTaskValidity::ISSUE_INACTIVE_REMOTELY], array_column($finish['blockers'], 'code'));
    }

    public function testAnUnreachableProviderIsReportedWithoutBlocking(): void
    {
        $this->configureProvider();
        StaticExternalIssueProvider::$fail = true;

        [$exit, $payload] = $this->frontDoor('enter');

        self::assertSame(0, $exit);
        self::assertTrue($payload['mutation_ready']);
        self::assertContains('enter.external_issue_unverifiable', array_column($payload['warnings'], 'code'));
    }

    private function configureProvider(): void
    {
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'version' => 1,
            'board' => ['external_issues' => [
                'provider_class' => StaticExternalIssueProvider::class,
                'query' => 'status = open',
            ]],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }

    /** @param list<string> $options */
    private function archive(array $options): void
    {
        self::assertSame(0, $this->dispatch(['agent-loop', 'board', 'card', 'archive', self::TASK, ...$options]), 'archive');
    }

    private function cardPath(): string
    {
        return $this->root . '/.agent-loop/todo/cards/' . self::TASK . '.md';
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
     * @return array{0: int, 1: array<string, mixed>}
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
            $exit = (new HostFrontDoorApplication($this->root))->run($command, [self::TASK, ...$rest, '--format=json']);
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
