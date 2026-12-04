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
use voku\AgentLoop\Tests\Support\RecordingExternalIssueProvider;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\TaskValidity;

/**
 * #1478 (task validity): an approved Contract whose linked board card was dropped or vanished, or whose issue an
 * injected provider no longer reports as active (or cannot report at all), stops enter and finish at a human
 * decision whose every command is executable as printed.
 */
#[Group('slow')]
final class TaskValidityTest extends TestCase
{
    private const string TASK = 'KAN-1478';

    private const string SIDE_TASK = 'SID-1478';

    /** Values a human fills into the printed placeholders. */
    private const array FILLED = [
        '<named-human>' => 'lars',
        '<reason>' => 'The board dropped this work.',
        '<path>' => 'src/Greeter.php',
        '<text>' => 'Give the dropped work up.',
        '<command>' => 'php -l src/Greeter.php',
    ];

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-task-validity-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/.agent-loop/todo/cards', 0o775, true);
        mkdir($this->root . '/.agent-loop/todo/side', 0o775, true);
        $board = static fn (string $prefix, string $cards, string $archive): array => [
            'projectPrefix' => $prefix,
            'cardDirectory' => $cards,
            'archiveDirectory' => $archive,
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
        ];
        file_put_contents($this->root . '/.agent-loop/todo/kanban.config.json', json_encode(['boards' => [
            'main' => $board('KAN', 'todo/cards', 'todo/archive'),
            'side' => $board('SID', 'todo/side', 'todo/side-archive'),
        ]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        $this->writeImplementation('Hello ');
        $this->planAndApprove(self::TASK, $this->root . '/.agent-loop/todo/cards');
        self::assertSame(0, $this->dispatch(['agent-loop', 'map', 'build', '--paths=src']), 'map build');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testEnterOnADroppedCardPreparesNoRunAndRoutesToTheDroppedDecision(): void
    {
        $this->board(['archive', self::TASK, '--disposition=dropped']);

        [$exit, $payload] = $this->frontDoor('enter');

        self::assertSame(2, $exit);
        self::assertFalse($payload['mutation_ready']);
        self::assertNull((new GovernedRunStore($this->root))->find(self::TASK), 'no Run is prepared for dropped work');
        self::assertSame('decision_required', $payload['next_action_kind']);
        self::assertNull($payload['next_action_invocation']);
        self::assertStringContainsString('disposition `dropped`', $payload['next_action']);
        self::assertSame([TaskValidity::CARD_DROPPED], array_column($payload['blockers'], 'code'));
        self::assertSame('archived_dropped', $payload['manifest']['references']['board']['state']);
        self::assertSame('dropped', $payload['manifest']['references']['board']['archive_disposition']);
        $decision = $payload['human_decision'];
        self::assertSame('human_authority', $decision['type']);
        self::assertSame([
            'code' => TaskValidity::CARD_DROPPED,
            'card_id' => self::TASK,
            'reason' => 'card_dropped',
            'archive_disposition' => 'dropped',
            'board_selector' => '',
            'governed_run' => false,
            'contract_revision' => 1,
        ], $decision['subject']['task_validity']);
        self::assertSame(['restore_card', 'supersede', 'stop'], array_column($decision['card']['choices'], 'id'));
        $giveUp = TaskValidity::giveUpCommands(self::TASK, false, 1);
        self::assertSame(['agent-loop board card restore ' . self::TASK, $giveUp[0], null], array_column($decision['card']['choices'], 'command'));
        foreach ($giveUp as $command) {
            self::assertStringContainsString($command, $payload['next_action']);
        }
        self::assertStringContainsString($giveUp[1], $decision['card']['choices'][1]['effect']);
        self::assertStringContainsString($giveUp[2], $decision['card']['choices'][1]['effect']);
    }

    public function testWithoutARunTheGiveUpCommandsRunAsPrintedAndRetireTheTask(): void
    {
        $this->board(['archive', self::TASK, '--disposition=dropped']);
        $giveUp = $this->frontDoor('enter')[1]['human_decision']['subject']['task_validity'];
        self::assertFalse($giveUp['governed_run']);

        foreach (TaskValidity::giveUpCommands(self::TASK, false, 1) as $command) {
            self::assertSame(0, $this->dispatch($this->filled($command)), $command);
        }

        $manifest = (new RunManifestProjector($this->root))->project(self::TASK);
        self::assertSame('retired', $manifest->state);
        self::assertSame('none', $manifest->nextActionKind);
    }

    public function testRestoringTheDroppedCardAsPrintedLetsEnterContinue(): void
    {
        $this->board(['archive', self::TASK, '--disposition=dropped']);
        $restore = $this->frontDoor('enter')[1]['human_decision']['card']['choices'][0]['command'];

        self::assertSame(0, $this->dispatch($this->filled($restore)), $restore);

        [$exit, $payload] = $this->frontDoor('enter');
        self::assertSame(0, $exit, json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertTrue($payload['mutation_ready']);
        self::assertNotNull((new GovernedRunStore($this->root))->find(self::TASK));
    }

    public function testACardDroppedAfterPreparationStopsResumeAndFinishWithoutAnyCloseOut(): void
    {
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        $this->writeImplementation('Hello ', '!');
        $this->board(['archive', self::TASK, '--disposition=dropped']);

        [$enterExit, $enter] = $this->frontDoor('enter');
        self::assertSame(2, $enterExit);
        self::assertFalse($enter['mutation_ready']);
        self::assertSame('decision_required', $enter['next_action_kind']);
        self::assertStringContainsString('disposition `dropped`', $enter['next_action']);
        self::assertTrue($enter['human_decision']['subject']['task_validity']['governed_run']);

        $before = $this->stateSnapshot();
        [$finishExit, $finish] = $this->frontDoor('finish', ['--learning', 'no_durable_learning', '--learning-reason', 'none', '--by', 'lars']);
        self::assertSame(2, $finishExit);
        self::assertFalse($finish['complete']);
        self::assertSame('blocked', $finish['manifest']['state']);
        self::assertSame('decision_required', $finish['next_action_kind']);
        self::assertSame([TaskValidity::CARD_DROPPED], array_column($finish['blockers'], 'code'));
        self::assertSame('human_authority', $finish['human_decision']['type']);
        self::assertSame($before, $this->stateSnapshot(), 'finish validates, prepares, acknowledges, records and closes nothing');
        self::assertNull((new RunVerificationReceiptStore($this->root))->find(self::TASK));

        // With a Run, giving up is the complete Run retirement, executable as printed.
        $choices = $finish['human_decision']['card']['choices'];
        self::assertSame(['restore_card', 'retire_run', 'stop'], array_column($choices, 'id'));
        self::assertSame(TaskValidity::giveUpCommands(self::TASK, true, 1)[0], $choices[1]['command']);
        self::assertStringContainsString($choices[1]['command'], $finish['next_action']);
        self::assertSame(0, $this->dispatch($this->filled($choices[1]['command'])), $choices[1]['command']);
        self::assertSame('retired', (new RunManifestProjector($this->root))->project(self::TASK)->state);
    }

    public function testAMissingCardRoutesToADecisionAtEnterAndAfterPreparation(): void
    {
        rename($this->cardPath(), $this->root . '/KAN-1478.md');

        [$exit, $payload] = $this->frontDoor('enter');
        self::assertSame(2, $exit);
        self::assertFalse($payload['mutation_ready']);
        self::assertNull((new GovernedRunStore($this->root))->find(self::TASK));
        self::assertSame('decision_required', $payload['next_action_kind']);
        self::assertSame([TaskValidity::CARD_MISSING], array_column($payload['blockers'], 'code'));
        self::assertSame('missing', $payload['manifest']['references']['board']['state']);
        self::assertSame('card_missing', $payload['human_decision']['subject']['task_validity']['reason']);
        self::assertNull($payload['human_decision']['card']['choices'][0]['command'], 'no command can recreate a card');

        rename($this->root . '/KAN-1478.md', $this->cardPath());
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        unlink($this->cardPath());

        foreach (['enter', 'finish'] as $command) {
            [$exitAfter, $after] = $this->frontDoor($command);
            self::assertSame(2, $exitAfter, $command);
            self::assertFalse($after['mutation_ready'] ?? $after['complete'], $command);
            self::assertSame([TaskValidity::CARD_MISSING], array_column($after['blockers'], 'code'), $command);
        }
    }

    public function testCardsArchivedAsCompletedOrWithoutDispositionKeepTodaysBehaviour(): void
    {
        foreach ([['--disposition=completed'], []] as $options) {
            $this->board(['archive', self::TASK, ...$options]);

            $manifest = (new RunManifestProjector($this->root))->project(self::TASK);

            self::assertSame('not_linked', $manifest->references['board']['state']);
            self::assertFalse(TaskValidity::blocks($manifest->disagreements));
            self::assertNotSame('decision_required', $manifest->nextActionKind);
            $this->board(['restore', self::TASK]);
        }

        $this->board(['archive', self::TASK, '--disposition=completed']);
        [$exit, $payload] = $this->frontDoor('enter');
        self::assertSame(0, $exit);
        self::assertTrue($payload['mutation_ready']);
    }

    public function testAnActiveCardKeepsTodaysBehaviourAndAProviderIsOnlyAskedByEnterAndFinish(): void
    {
        [$exit, $payload] = $this->frontDoor('enter');
        self::assertSame(0, $exit);
        self::assertTrue($payload['mutation_ready']);
        self::assertSame('linked', $payload['manifest']['references']['board']['state']);

        $provider = new RecordingExternalIssueProvider([self::TASK]);
        self::assertTrue($this->frontDoor('enter', [], $provider)[1]['mutation_ready']);
        self::assertSame(['status = open'], $provider->queries());

        // Read-only projections never reach the provider: only the host's enter and finish hold it.
        foreach ([['workflow', 'status', self::TASK, '--format=json'], ['workflow', 'manifest', self::TASK, '--format=json'], ['workflow', 'context', self::TASK]] as $argv) {
            $this->dispatch(['agent-loop', ...$argv]);
        }
        (new RunManifestProjector($this->root))->projectMany([self::TASK]);
        $this->frontDoor('finish', [], $provider);
        self::assertSame(['status = open', 'status = open'], $provider->queries(), 'only the second front-door command asked again');
    }

    public function testTaskIdsThatAreNoCardIdsAndTasksWithoutABoardAreNotQuestioned(): void
    {
        $this->planAndApprove('OTHER-7', null);
        $manifest = (new RunManifestProjector($this->root))->project('OTHER-7');
        self::assertSame('not_linked', $manifest->references['board']['state']);
        self::assertSame([], $manifest->disagreements);

        $this->removeDirectory($this->root . '/.agent-loop/todo');
        $manifest = (new RunManifestProjector($this->root))->project(self::TASK);
        self::assertSame('not_configured', $manifest->references['board']['state']);
        self::assertSame([], $manifest->disagreements);
    }

    public function testADroppedCardOfAClosedRunIsNotQuestioned(): void
    {
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        $this->writeImplementation('Hello ', '!');
        $this->frontDoor('finish');
        $this->frontDoor('finish', ['--reviewed-report-sha256', $this->reviewSha256(), '--by', 'lars']);
        [, $closed] = $this->frontDoor('finish', ['--learning', 'no_durable_learning', '--learning-reason', 'none', '--by', 'lars']);
        self::assertTrue($closed['complete'], json_encode($closed, JSON_THROW_ON_ERROR));
        if (!is_file($this->root . '/.agent-loop/todo/archive/' . self::TASK . '.md')) {
            $this->board(['archive', self::TASK, '--disposition=completed']);
        }
        $this->board(['restore', self::TASK]);
        $this->board(['archive', self::TASK, '--disposition=dropped']);

        $manifest = (new RunManifestProjector($this->root))->project(self::TASK);

        self::assertSame('complete', $manifest->state);
        self::assertFalse(TaskValidity::blocks($manifest->disagreements));
    }

    public function testADroppedCardOnASecondBoardIsRestoredWithItsBoardAsPrinted(): void
    {
        $this->planAndApprove(self::SIDE_TASK, $this->root . '/.agent-loop/todo/side');
        $this->board(['archive', self::SIDE_TASK, '--board=side', '--disposition=dropped']);

        [$exit, $payload] = $this->frontDoor('enter', [], null, self::SIDE_TASK);
        self::assertSame(2, $exit);
        self::assertFalse($payload['mutation_ready']);
        self::assertSame([TaskValidity::CARD_DROPPED], array_column($payload['blockers'], 'code'));
        self::assertSame(" --board='side'", $payload['human_decision']['subject']['task_validity']['board_selector']);
        $restore = $payload['human_decision']['card']['choices'][0]['command'];
        self::assertSame("agent-loop board card restore SID-1478 --board='side'", $restore);
        self::assertStringContainsString($restore, $payload['next_action']);

        self::assertSame(0, $this->dispatch($this->filled($restore)), $restore);
        self::assertTrue($this->frontDoor('enter', [], null, self::SIDE_TASK)[1]['mutation_ready']);
    }

    public function testAnIssueNoLongerActiveRemotelyStopsEnterAndFinish(): void
    {
        $provider = new RecordingExternalIssueProvider(['KAN-9']);

        [$exit, $payload] = $this->frontDoor('enter', [], $provider);
        self::assertSame(2, $exit);
        self::assertFalse($payload['mutation_ready']);
        self::assertNull((new GovernedRunStore($this->root))->find(self::TASK));
        self::assertSame([TaskValidity::ISSUE_INACTIVE_REMOTELY], array_column($payload['blockers'], 'code'));
        self::assertSame('issue_inactive_remotely', $payload['human_decision']['subject']['task_validity']['reason']);

        $provider->activeKeys = [self::TASK];
        self::assertTrue($this->frontDoor('enter', [], $provider)[1]['mutation_ready']);
        $provider->activeKeys = [];
        $before = $this->stateSnapshot();

        [, $finish] = $this->frontDoor('finish', [], $provider);
        self::assertFalse($finish['complete']);
        self::assertSame('decision_required', $finish['next_action_kind']);
        self::assertSame([TaskValidity::ISSUE_INACTIVE_REMOTELY], array_column($finish['blockers'], 'code'));
        self::assertSame($before, $this->stateSnapshot(), 'finish does no close-out while the issue is inactive');
    }

    public function testAFailingProviderBlocksAsATaskValidityConditionAndNamesTheProvider(): void
    {
        $provider = new RecordingExternalIssueProvider([self::TASK], true);
        [$enterExit] = $this->frontDoor('enter', [], $provider);
        self::assertSame(2, $enterExit);
        self::assertNull((new GovernedRunStore($this->root))->find(self::TASK), 'no Run is prepared while the provider fails');

        $provider->fail = false;
        self::assertTrue($this->frontDoor('enter', [], $provider)[1]['mutation_ready']);
        $this->writeImplementation('Hello ', '!');
        $provider->fail = true;
        foreach (['enter', 'finish'] as $command) {
            $before = $this->stateSnapshot();
            [$exit, $payload] = $this->frontDoor($command, [], $provider);
            self::assertSame(2, $exit, $command);
            self::assertSame('decision_required', $payload['next_action_kind'], $command);
            self::assertSame([TaskValidity::ISSUE_PROVIDER_FAILED], array_column($payload['blockers'], 'code'), $command);
            self::assertStringContainsString(RecordingExternalIssueProvider::class, $payload['next_action']);
            self::assertStringContainsString('RuntimeException', $payload['next_action'], 'the failure kind is named');
            self::assertStringNotContainsString('tracker unreachable', json_encode($payload, JSON_THROW_ON_ERROR), 'the raw provider message is never reported');
            self::assertStringNotContainsString('init.json', $payload['next_action']);
            self::assertSame('issue_provider_failed', $payload['human_decision']['subject']['task_validity']['reason'], $command);
            if ($command === 'finish') {
                self::assertSame($before, $this->stateSnapshot(), 'finish does no close-out after a provider failure');
            }
        }
        self::assertNull((new RunVerificationReceiptStore($this->root))->find(self::TASK));
        self::assertCount(4, $provider->queries(), 'each enter and finish asks the provider exactly once');
    }

    private function planAndApprove(string $taskId, ?string $cardDirectory): void
    {
        if ($cardDirectory !== null) {
            file_put_contents($cardDirectory . '/' . $taskId . '.md', '# ' . $taskId . ": Check task validity\n\n- **Ticket:** " . $taskId
                . "\n- **Lane:** READY\n- **Status:** Selected\n\n## Agent Task Brief\n\nStop on abandoned work.\n");
        }
        self::assertSame(0, $this->dispatch([
            'agent-loop', 'workflow', 'plan', $taskId,
            '--by', 'lars',
            '--file', 'src/Greeter.php',
            '--goal', 'Stop on a dropped board card.',
            '--validation', 'php -l src/Greeter.php',
        ]), 'plan ' . $taskId);
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'approve', $taskId, '--revision', '1', '--by', 'lars']), 'approve ' . $taskId);
    }

    /**
     * A printed command with its placeholders filled, split as a POSIX shell would split it.
     *
     * @return list<string>
     */
    private function filled(string $command): array
    {
        self::assertStringStartsWith('agent-loop ', $command);
        preg_match_all("/(?:[^\\s']+|'[^']*')+/", $command, $matches);

        return array_map(
            static fn (string $token): string => self::FILLED[$token] ?? str_replace("'", '', $token),
            $matches[0],
        );
    }

    /** @param list<string> $arguments */
    private function board(array $arguments): void
    {
        self::assertSame(0, $this->dispatch(['agent-loop', 'board', 'card', ...$arguments]), 'board card ' . implode(' ', $arguments));
    }

    /** @return array<string, string> every file below .agent-loop except the card board, with its content hash */
    private function stateSnapshot(): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root . '/.agent-loop', RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            $path = substr($file->getPathname(), strlen($this->root) + 1);
            if (!str_starts_with($path, '.agent-loop/todo/')) {
                $files[$path] = (string) hash_file('sha256', $file->getPathname());
            }
        }
        ksort($files);

        return $files;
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
    private function frontDoor(string $command, array $rest = [], ?RecordingExternalIssueProvider $provider = null, string $taskId = self::TASK): array
    {
        if ($command === 'enter') {
            ManualProfileLifecycleFixture::beforeEnter($this->root, $taskId);
        }
        $cwd = getcwd();
        chdir($this->root);
        ob_start();
        try {
            $exit = (new HostFrontDoorApplication($this->root, $provider, 'status = open'))->run($command, [$taskId, ...$rest, '--format=json']);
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
