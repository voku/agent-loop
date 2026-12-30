<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\TaskTimeline;
use voku\AgentLoop\Workflow\WorkflowHistoryCommand;

/**
 * The parts of the timeline that need no Run. ExecutionReviewRoundCapTest covers the Runs of two revisions.
 *
 * @internal
 */
final class TaskTimelineTest extends TestCase
{
    private const string TASK = 'KAN-1';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-timeline-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/.agent-loop/todo/cards', 0o775, true);
        mkdir($this->root . '/.agent-loop/todo/archive');
        file_put_contents($this->root . '/.agent-loop/todo/kanban.config.json', json_encode([
            'projectPrefix' => 'KAN', 'cardDirectory' => 'todo/cards', 'archiveDirectory' => 'todo/archive',
        ], JSON_THROW_ON_ERROR));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testACardWithoutAContractHasAHistory(): void
    {
        $this->card('cards', "- **Created:** 2026-01-02T10:00:00+02:00\n");

        [$exit, $facts] = $this->history();
        self::assertSame(0, $exit);
        self::assertSame([], $facts['revisions']);
        self::assertNull($facts['flow']);
        self::assertSame([[
            'at' => '2026-01-02T10:00:00+02:00', 'owner' => 'agent-kanban', 'kind' => 'card_created', 'title' => 'Card created',
            'by' => null, 'detail' => 'Add login', 'revision' => null,
        ]], $facts['events']);
    }

    public function testAnEventWithoutARecordedTimeStandsAtTheEndAndSaysSo(): void
    {
        $this->card('archive', "- **Archive disposition:** dropped\n- **Archived by:** Ann\n");
        $contract = $this->plan();

        self::assertSame([
            [$contract, 'contract_planned', 'planner', 'Change Foo.'],
            [null, 'card_archived', 'Ann', null],
            [null, 'card_created', null, 'Add login'],
        ], $this->events());
    }

    public function testACardThatNamesOnlyTheDayGetsNoTime(): void
    {
        $this->card('cards', "- **Created:** 2026-01-02\n");

        self::assertSame([[null, 'card_created', null, 'Recorded as 2026-01-02. Add login']], $this->events());
    }

    public function testADecisionAboutTheContractNamesWhoMadeItAndWhy(): void
    {
        $this->plan();
        (new TaskContractStore($this->root))->reject(self::TASK, 'Ann', 1, 'Too large.');

        self::assertSame(['contract_rejected', 'Ann', 'Too large.'], array_slice($this->events()[0], 1));
    }

    /** The events of the same second keep the order of work, and another notation of a moment does not move it. */
    public function testTheOrderIsThatOfTheMoments(): void
    {
        $contract = $this->plan();
        $moment = (new \DateTimeImmutable($contract))->setTimezone(new \DateTimeZone('+05:00'))->format(DATE_ATOM);
        $this->card('cards', '- **Created:** ' . $moment . "\n");

        self::assertSame(['contract_planned', 'card_created'], array_column($this->events(), 1));
    }

    public function testAnUnreadablePartIsNamedAndHidesNoOther(): void
    {
        $this->card('cards', "- **Created:** 2026-01-02T10:00:00+00:00\n");
        $this->plan();
        file_put_contents($this->root . '/.agent-loop/todo/kanban.config.json', '{');

        $timeline = (new TaskTimeline($this->root))->forTask(self::TASK);
        self::assertSame(['card'], $timeline['unreadable']);
        self::assertSame(['contract_planned'], array_column($timeline['events'], 'kind'));
    }

    public function testADamagedContractHidesNeitherTheOtherRevisionNorTheCard(): void
    {
        $this->card('cards', "- **Created:** 2026-01-02T10:00:00+00:00\n");
        $this->plan();
        $contracts = new TaskContractStore($this->root);
        $contracts->reject(self::TASK, 'Ann', 1, 'Too large.');
        self::assertSame(2, $contracts->revise(self::TASK, 'Change less of Foo.', ['src/Foo.php'], [], ['true'], 'planner', replanRejectedRevision: 1)->revision);
        $archived = (new ProjectLayout($this->root))->contractHistoryFile(self::TASK, 'contract.001.json');

        foreach ([[$archived, ['earlier contracts', 'revisions'], [2]], [$contracts->path(self::TASK), ['contract', 'revisions', 'execution_plan'], [1, 1]]] as [$path, $gaps, $left]) {
            $contents = (string) file_get_contents($path);
            file_put_contents($path, '{');
            [$exit, $facts] = $this->history();
            file_put_contents($path, $contents);
            self::assertSame([0, $gaps, []], [$exit, $facts['unreadable'], $facts['revisions']]);
            self::assertSame([...$left, null], array_column($facts['events'], 'revision'));
        }
        self::assertSame([], $this->history()[1]['unreadable']);
    }

    public function testATaskNobodyKnowsIsAnErrorInJson(): void
    {
        [$exit, $facts] = $this->history();

        self::assertSame(1, $exit);
        self::assertSame(['1.0', 'workflow history', self::TASK, 'error'], [$facts['schema_version'], $facts['command'], $facts['task'], $facts['status']]);
        self::assertStringContainsString('No Contract, card or Learning record', $facts['error']);
    }

    private function plan(): string
    {
        return (new TaskContractStore($this->root))->create(self::TASK, 'Change Foo.', ['src/Foo.php'], [], ['true'], 'planner')->createdAt;
    }

    private function card(string $directory, string $fields): void
    {
        file_put_contents($this->root . '/.agent-loop/todo/' . $directory . '/KAN-1.md', "# KAN-1: Add login\n\n- **Ticket:** KAN-1\n- **Status:** todo\n- **Lane:** BACKLOG\n" . $fields);
    }

    /** @return list<array{string|null, string, string|null, string|null}> */
    private function events(): array
    {
        return array_map(
            static fn (array $event): array => [$event['at'], $event['kind'], $event['by'], $event['detail']],
            (new TaskTimeline($this->root))->forTask(self::TASK)['events'],
        );
    }

    /** @return array{int, array<string, mixed>} */
    private function history(): array
    {
        ob_start();
        try {
            $exit = (new WorkflowHistoryCommand($this->root))->run([self::TASK, '--format', 'json']);
        } finally {
            $output = (string) ob_get_clean();
        }
        $facts = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($facts);

        return [$exit, $facts];
    }
}
