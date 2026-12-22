<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Run\ClosedRunRecord;
use voku\AgentLoop\Run\RunVerificationReceiptStore;
use voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;

/**
 * #1406: `finish` performs the ordinary close, so it reports what the board did on that close as
 * `workflow close` does. A board warning never changes the closed Run; its repair is the next step
 * only when the lifecycle has none. Before, finish discarded the close's output and a refused card
 * was silent until someone ran `workflow close` again.
 */
#[Group('slow')]
final class WorkflowFinishBoardReportTest extends TestCase
{
    private const TASK = 'KAN-1406';

    private const ARCHIVE_REPAIR = 'agent-loop board card archive KAN-1406 --disposition=completed';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-finish-board-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/.agent-loop/todo/cards', 0o775, true);
        // A custom topology (a REVIEW lane between DOING and VERIFY, no DONE lane, an archive): the Run
        // manifest reports board disagreements only on the default topology, so here only the close can.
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
        file_put_contents($this->cardPath(), '# ' . self::TASK . ": Report the board on finish\n\n- **Ticket:** " . self::TASK
            . "\n- **Lane:** READY\n- **Status:** Selected\n\n## Agent Task Brief\n\nReport what the board did.\n");
        $this->writeImplementation('Hello ');
        self::assertSame(0, $this->dispatch([
            'agent-loop', 'workflow', 'plan', self::TASK,
            '--by', 'lars',
            '--file', 'src/Greeter.php',
            '--goal', 'Report the board result of the close that finish performs.',
            '--validation', 'php -l src/Greeter.php',
        ]));
        self::assertSame(0, $this->dispatch(['agent-loop', 'map', 'build', '--paths=src', '--backend=structural']), 'map build');
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'approve', self::TASK, '--revision', '1', '--by', 'lars']), 'approve');
        self::assertSame(0, $this->frontDoor('enter')[0], 'enter');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testAForeignClaimIsReportedAndItsRepairIsTheNextStepOfTheClosedRun(): void
    {
        $this->claimCardFor('someone-else');
        $card = (string) file_get_contents($this->cardPath());

        $payload = $this->finishJson();

        self::assertTrue($payload['complete'], 'a board warning never changes the closed Run');
        self::assertNotNull(ClosedRunRecord::find($this->root, self::TASK));
        self::assertSame('complete', $payload['manifest']['state']);
        self::assertIsArray($payload['board']);
        self::assertFalse($payload['board']['mutated']);
        self::assertFalse($payload['board']['archived']);
        self::assertStringContainsString('someone-else', (string) $payload['board']['warning']);
        self::assertSame(self::ARCHIVE_REPAIR, $payload['board']['repair_action']);
        self::assertSame(self::ARCHIVE_REPAIR, $payload['next_action'], 'the lifecycle has no step left, so the board repair is named');
        self::assertSame('command', $payload['next_action_kind']);
        self::assertNull($payload['next_action_invocation']);
        self::assertSame([], $payload['manifest']['disagreements'], 'the manifest does not report this board');
        self::assertSame($card, file_get_contents($this->cardPath()), 'the claim is left exactly as it was');
    }

    public function testAForeignClaimPrintsTheSameLinesAsWorkflowClose(): void
    {
        $this->claimCardFor('someone-else');

        $text = $this->finishText();

        self::assertStringContainsString("Complete: yes\n", $text);
        self::assertStringContainsString('[WARN] workflow close: ', $text);
        self::assertStringContainsString('someone-else', $text);
        self::assertStringContainsString('[ACTION REQUIRED] ' . self::ARCHIVE_REPAIR . "\n", $text);
        self::assertStringContainsString('Next: ' . self::ARCHIVE_REPAIR . "\n", $text);
    }

    /** A refusal with no command that could repair it: reported, and no command is invented. */
    public function testABoardRefusalWithoutARepairIsReportedAndNamesNoCommand(): void
    {
        $configPath = $this->root . '/.agent-loop/todo/kanban.config.json';
        $config = json_decode((string) file_get_contents($configPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        $config['requiredFieldsByLane'] = ['READY' => ['taskBrief'], 'VERIFY' => ['validation']];
        file_put_contents($configPath, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

        $payload = $this->finishJson();

        self::assertTrue($payload['complete']);
        self::assertIsArray($payload['board']);
        self::assertFalse($payload['board']['archived']);
        self::assertStringContainsString('validation', (string) $payload['board']['warning']);
        self::assertNull($payload['board']['repair_action']);
        self::assertSame([], $payload['manifest']['disagreements'], 'the manifest does not report this board');
        self::assertSame('none', $payload['next_action'], 'no command is invented');
        self::assertSame('none', $payload['next_action_kind']);
        self::assertFileExists($this->cardPath(), 'the card stays on the board');
    }

    public function testACleanCloseReportsTheArchivedCardWithoutAWarning(): void
    {
        $payload = $this->finishJson();

        self::assertTrue($payload['complete']);
        self::assertSame([
            'previous_lane' => 'DOING',
            'current_lane' => 'VERIFY',
            'mutated' => true,
            'archived' => true,
            'warning' => null,
            'repair_action' => null,
        ], $payload['board']);
        self::assertSame('none', $payload['next_action']);
        self::assertSame('none', $payload['next_action_kind']);
        self::assertFileExists($this->archivePath());
    }

    public function testACleanCloseInTextPrintsTheArchivedCard(): void
    {
        $text = $this->finishText();

        self::assertStringContainsString('[OK] workflow close: Kanban card ' . self::TASK . " archived as completed\n", $text);
        self::assertStringNotContainsString('[WARN]', $text);
        self::assertStringContainsString("Next: none\n", $text);
    }

    public function testFinishOnAnAlreadyClosedRunClosesNothingAndReportsNoBoard(): void
    {
        $this->claimCardFor('someone-else');
        $this->finishJson();
        $receipt = (new RunVerificationReceiptStore($this->root))->find(self::TASK);
        self::assertNotNull($receipt);
        $receiptBytes = (string) file_get_contents($receipt->path);
        $card = (string) file_get_contents($this->cardPath());

        [$exit, $output] = $this->frontDoor('finish', ['--format=json']);
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        self::assertSame(0, $exit);
        self::assertTrue($payload['complete']);
        self::assertArrayHasKey('board', $payload);
        self::assertNull($payload['board'], 'no close, so no board result');
        self::assertSame('none', $payload['next_action'], 'only the close that met the board names its repair');
        self::assertSame($receiptBytes, file_get_contents($receipt->path));
        self::assertSame($card, file_get_contents($this->cardPath()));
    }

    /** @return array<string, mixed> */
    private function finishJson(): array
    {
        $this->prepareClose();
        [, $output] = $this->frontDoor('finish', ['--learning', 'no_durable_learning', '--learning-reason', 'none', '--by', 'lars', '--format=json']);
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return $payload;
    }

    private function finishText(): string
    {
        $this->prepareClose();
        [$exit, $output] = $this->frontDoor('finish', ['--learning', 'no_durable_learning', '--learning-reason', 'none', '--by', 'lars']);
        self::assertSame(0, $exit, $output);

        return $output;
    }

    /** Everything finish needs before the step that closes the Run. */
    private function prepareClose(): void
    {
        $this->writeImplementation('Hello ', '!');
        $this->frontDoor('finish');
        $this->frontDoor('finish', ['--reviewed-report-sha256', $this->reviewSha256(), '--by', 'lars']);
        self::assertNull((new RunVerificationReceiptStore($this->root))->find(self::TASK), 'the Run is not closed yet');
    }

    private function claimCardFor(string $holder): void
    {
        file_put_contents($this->cardPath(), str_replace(
            "- **Status:** Selected\n",
            "- **Status:** Selected\n- **Claim:** {$holder}|claimed=2026-12-01T12:00:00+00:00|expires=-|rev=" . str_repeat('0', 64) . "\n",
            (string) file_get_contents($this->cardPath()),
        ));
    }

    private function cardPath(): string
    {
        return $this->root . '/.agent-loop/todo/cards/' . self::TASK . '.md';
    }

    private function archivePath(): string
    {
        return $this->root . '/.agent-loop/todo/archive/' . self::TASK . '.md';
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
        (new Dispatcher($this->root))->run(['agent-loop', 'workflow', 'status', self::TASK, '--details', '--format=json']);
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
        ob_start();
        $exit = (new HostFrontDoorCommand($this->root))->run($command, [self::TASK, ...$rest]);

        return [$exit, (string) ob_get_clean()];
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
