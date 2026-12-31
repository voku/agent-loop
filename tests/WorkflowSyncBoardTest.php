<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use voku\AgentKanban\Domain\CardMove;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunRetirementStore;
use voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture;
use voku\AgentLoop\Workflow\BoardRunSync;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\KanbanLaneSynchronizer;
use voku\AgentLoop\Workflow\TaskValidity;

/** `workflow sync-board`: what nobody has to decide is settled for every task at once, and a person's move never. */
#[Group('slow')]
final class WorkflowSyncBoardTest extends TestCase
{
    private const string FIRST = 'KAN-1';
    private const string SECOND = 'KAN-2';
    private const string THIRD = 'KAN-3';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-sync-board-' . bin2hex(random_bytes(6));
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
        ], JSON_THROW_ON_ERROR));
        $this->writeGreeter('Hello');
        foreach ([self::FIRST, self::SECOND, self::THIRD] as $taskId) {
            file_put_contents($this->cardPath($taskId), "# {$taskId}: Greet {$taskId}\n\n- **Ticket:** {$taskId}\n- **Lane:** READY\n- **Status:** Selected\n\n## Agent Task Brief\n\nGreet.\n");
        }
        $this->ok(['map', 'build', '--paths=src', '--backend=structural']);
    }

    protected function tearDown(): void
    {
        (new \Symfony\Component\Filesystem\Filesystem())->remove($this->root);
    }

    public function testABoardThatAgreesHasNoStep(): void
    {
        $this->start(self::FIRST);

        [$exit, $plan] = $this->sync();

        self::assertSame(0, $exit);
        self::assertSame(['planned', [], [], null], [$plan['status'], $plan['steps'], $plan['conflicts'], $plan['results']]);
    }

    public function testWaitingAndLeftOverCardsFollowTheirRunsAndAPersonsMoveIsOnlyListed(): void
    {
        $this->start(self::FIRST);
        $this->close(self::FIRST);
        // As if the close had stopped before it archived the card.
        rename($this->root . '/.agent-loop/todo/archive/KAN-1.md', $this->cardPath(self::FIRST));
        $this->start(self::SECOND);
        $this->sendBack(self::SECOND);
        $this->start(self::THIRD);
        $this->ok(['board', 'card', 'move', self::THIRD, '--to=BLOCKED', '--actor=lars']);
        $cards = $this->cards();

        [$exit, $plan] = $this->sync();

        self::assertSame(0, $exit);
        self::assertSame($cards, $this->cards(), 'the plan writes nothing');
        self::assertSame(
            [[self::FIRST, 'complete', 'VERIFY', 'VERIFY', true], [self::SECOND, 'start', 'READY', 'DOING', false]],
            array_map(static fn (array $step): array => [$step['task_id'], $step['action'], $step['from'], $step['to'], $step['archives']], $plan['steps']),
        );
        self::assertSame('Greet KAN-1', $plan['steps'][0]['title']);
        self::assertSame(
            [[self::THIRD, TaskValidity::CARD_PAUSED, 'BLOCKED', true]],
            array_map(static fn (array $conflict): array => [$conflict['task_id'], $conflict['code'], $conflict['lane'], $conflict['needs_decision']], $plan['conflicts']),
        );

        self::assertSame('lars moved the card from DOING to BLOCKED while its Run is open. Continue the work, or give it up.', $plan['conflicts'][0]['summary']);

        [$exit, $applied] = $this->sync('--apply', $plan['plan_sha256']);

        self::assertSame(0, $exit);
        self::assertSame('applied', $applied['status']);
        self::assertSame(['done', 'done'], array_column($applied['results'], 'status'));
        self::assertFileExists($this->root . '/.agent-loop/todo/archive/KAN-1.md');
        $second = BoardRunSync::listedCard($this->root, self::SECOND)['card'] ?? null;
        self::assertSame('DOING', $second?->lane->toString());
        self::assertSame(KanbanLaneSynchronizer::ACTOR, CardMove::movedBy($second));
        self::assertSame($cards['KAN-3.md'], $this->cards()['KAN-3.md'], 'the person moved it, so it stays');
        [, $again] = $this->sync();
        self::assertSame([], $again['steps']);
        self::assertCount(1, $again['conflicts']);
    }

    public function testAnotherPlanThanTheShownOneChangesNothing(): void
    {
        $this->start(self::FIRST);
        $this->sendBack(self::FIRST);
        [, $plan] = $this->sync();
        $this->start(self::SECOND);
        $this->sendBack(self::SECOND);
        $cards = $this->cards();

        [$exit, $refused] = $this->sync('--apply', $plan['plan_sha256']);

        self::assertSame(1, $exit);
        self::assertSame('error', $refused['status']);
        self::assertStringContainsString('changed since this plan was shown', $refused['error']);
        self::assertSame($cards, $this->cards());
    }

    public function testACardAPersonArchivedEndsItsRunAsTheyDecided(): void
    {
        $this->start(self::FIRST);
        $this->ok(['board', 'card', 'archive', self::FIRST, '--disposition=dropped', '--by=lars']);

        [, $plan] = $this->sync();

        self::assertSame(['end_run', 'abandoned', 'lars'], [$plan['steps'][0]['action'], $plan['steps'][0]['run_status'], $plan['steps'][0]['decided_by']]);
        self::assertNull((new RunRetirementStore($this->root))->find(self::FIRST));

        [$exit] = $this->sync('--apply', $plan['plan_sha256']);

        self::assertSame(0, $exit);
        self::assertSame('lars', (new RunRetirementStore($this->root))->find(self::FIRST)?->retiredBy);
    }

    public function testACardSomeoneHoldsIsListedAndStays(): void
    {
        $this->start(self::FIRST);
        $this->sendBack(self::FIRST);
        $this->ok(['board', 'card', 'claim', self::FIRST, '--by=other-agent']);

        [, $plan] = $this->sync();

        self::assertSame([], $plan['steps']);
        self::assertStringContainsString('"other-agent" holds it', $plan['conflicts'][0]['message']);
        self::assertSame('other-agent holds the card. It can move once they release it.', $plan['conflicts'][0]['summary']);
        self::assertFalse($plan['conflicts'][0]['needs_decision']);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function ungovernedCards(): iterable
    {
        yield 'in work' => ['DOING', 'board.active_without_governed_lifecycle', 'in the lane of work'];
        yield 'finished' => ['VERIFY', RunManifestProjector::COMPLETED_WITHOUT_GOVERNANCE_EVIDENCE, 'Archive the card as completed'];
    }

    #[DataProvider('ungovernedCards')]
    public function testACardWithoutAnyRunIsListedAndStays(string $lane, string $code, string $summary): void
    {
        file_put_contents($this->cardPath(self::FIRST), str_replace('**Lane:** READY', '**Lane:** ' . $lane, (string) file_get_contents($this->cardPath(self::FIRST))));

        [, $plan] = $this->sync();

        self::assertSame([], $plan['steps']);
        self::assertSame([$code], array_column($plan['conflicts'], 'code'));
        self::assertStringContainsString($summary, $plan['conflicts'][0]['summary']);
    }

    public function testTheTextNamesTheCommandThatRunsThePlan(): void
    {
        $this->start(self::FIRST);
        $this->sendBack(self::FIRST);

        $text = $this->run_(['workflow', 'sync-board'])[1];

        self::assertStringContainsString("[PLAN] KAN-1 READY -> DOING\n", $text);
        self::assertSame(1, preg_match('/agent-loop workflow sync-board --apply ([0-9a-f]{64})\n/', $text, $match));
        self::assertStringContainsString("[OK] KAN-1 READY -> DOING\n", $this->run_(['workflow', 'sync-board', '--apply=' . ($match[1] ?? '')])[1]);
        self::assertStringContainsString('[OK] The board and the workflow agree.', $this->run_(['workflow', 'sync-board'])[1]);
    }

    private function start(string $taskId): void
    {
        $this->ok(['workflow', 'plan', $taskId, '--by', 'lars', '--file', 'src/Greeter.php', '--goal', 'Greet.', '--validation', 'php -l src/Greeter.php']);
        $this->ok(['workflow', 'approve', $taskId, '--revision', '1', '--by', 'lars']);
        ManualProfileLifecycleFixture::beforeEnter($this->root, $taskId);
        $this->frontDoor('enter', $taskId);
        self::assertStringContainsString('- **Lane:** DOING', (string) file_get_contents($this->cardPath($taskId)));
    }

    /** The card waits again, and nobody is named for it. */
    private function sendBack(string $taskId): void
    {
        $this->ok(['board', 'card', 'move', $taskId, '--to=BLOCKED']);
        $this->ok(['board', 'card', 'move', $taskId, '--to=READY']);
    }

    private function close(string $taskId): void
    {
        $this->writeGreeter('Good morning');
        $this->frontDoor('finish', $taskId);
        $status = json_decode($this->run_(['workflow', 'status', $taskId, '--details', '--format=json'])[1], true, 512, JSON_THROW_ON_ERROR);
        $this->frontDoor('finish', $taskId, '--reviewed-report-sha256', $status['manifest']['references']['review']['source']['sha256'], '--by', 'lars');
        $this->frontDoor('finish', $taskId, '--learning', 'no_durable_learning', '--learning-reason', 'none', '--by', 'lars');
        self::assertFileDoesNotExist($this->cardPath($taskId));
    }

    private function frontDoor(string $command, string $taskId, string ...$rest): void
    {
        ob_start();
        (new HostFrontDoorCommand($this->root))->run($command, [$taskId, ...array_values($rest)]);
        ob_end_clean();
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function sync(string ...$options): array
    {
        [$exit, $text] = $this->run_(['workflow', 'sync-board', ...array_values($options), '--format=json']);
        $payload = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return [$exit, $payload];
    }

    /** @param list<string> $args */
    private function ok(array $args): void
    {
        [$exit, $text] = $this->run_($args);
        self::assertSame(0, $exit, implode(' ', $args) . "\n" . $text);
    }

    /**
     * @param list<string> $args
     * @return array{0: int, 1: string}
     */
    private function run_(array $args): array
    {
        ob_start();
        $exit = (new Dispatcher($this->root))->run(['agent-loop', ...$args]);

        return [$exit, (string) ob_get_clean()];
    }

    /** @return array<string, string> */
    private function cards(): array
    {
        $cards = [];
        foreach (glob($this->root . '/.agent-loop/todo/{cards,archive}/*.md', GLOB_BRACE) ?: [] as $file) {
            $cards[basename($file)] = (string) file_get_contents($file);
        }

        return $cards;
    }

    private function cardPath(string $taskId): string
    {
        return $this->root . '/.agent-loop/todo/cards/' . $taskId . '.md';
    }

    private function writeGreeter(string $greeting): void
    {
        file_put_contents($this->root . '/src/Greeter.php', "<?php\n\nfinal class Greeter\n{\n    public function greet(): string\n    {\n        return '{$greeting}';\n    }\n}\n");
    }
}
