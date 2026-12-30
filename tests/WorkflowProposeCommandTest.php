<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowCli;
use voku\AgentSession\SessionStatus;
use voku\AgentSession\SessionStore;

/** @internal */
final class WorkflowProposeCommandTest extends TestCase
{
    private const string TASK = 'KAN-1';

    private const array FORM = ['--by', 'Ann', '--goal', 'Add a login.', '--scope', 'src/Login.php', '--validation', 'true'];

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-propose-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/.agent-loop/todo/cards', 0o775, true);
        mkdir($this->root . '/.agent-loop/todo/archive');
        file_put_contents($this->root . '/.agent-loop/todo/kanban.config.json', json_encode([
            'projectPrefix' => 'KAN', 'cardDirectory' => 'todo/cards', 'archiveDirectory' => 'todo/archive',
        ], JSON_THROW_ON_ERROR));
        file_put_contents($this->root . '/.agent-loop/todo/cards/KAN-1.md', "# KAN-1: Add login\n\n- **Ticket:** KAN-1\n- **Status:** todo\n- **Lane:** BACKLOG\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testTheFirstContractStartsWithTheTitleOfTheCard(): void
    {
        [$exit, $draft] = $this->propose('--draft');
        self::assertSame([0, null, 1, 'Add login', []], [$exit, $draft['replaces'], $draft['revision'], $draft['goal'], $draft['scope']]);

        [$exit, $answer] = $this->propose('--replaces', 'none', ...self::FORM, ...['--non-goal', '--no reset']);
        self::assertSame([0, 'workflow propose', 'created', 1, 'candidate'], [$exit, $answer['command'], $answer['action'], $answer['revision'], $answer['status']]);
        self::assertSame([['src/Login.php'], ['--no reset'], 'Ann', null], [$this->stored()->scope, $this->stored()->nonGoals, $this->stored()->plannedBy, $this->stored()->approvedBy]);

        // Somebody else was faster: this form knew no Contract.
        [$exit, $answer] = $this->propose('--replaces', 'none', ...self::FORM);
        self::assertSame([1, 'error', 1], [$exit, $answer['status'], $this->stored()->revision]);
    }

    public function testARevisionTakesTheListsAsTheyAreAndKeepsWhatAFormDoesNotShow(): void
    {
        (new TaskContractStore($this->root))->create(self::TASK, 'Old.', ['src/Login.php'], ['No reset.'], ['true'], 'planner', tags: ['security'], behaviorAnchors: ['LoginTest'], acceptanceCriteria: ['It works.']);
        $session = (new SessionStore())->create($this->root . '/.agent-loop/sessions', self::TASK, by: 'agent');
        [, $draft] = $this->propose('--draft');
        self::assertSame([1, 2, ['No reset.'], ['It works.'], null, $session->id], [$draft['replaces'], $draft['revision'], $draft['non_goals'], $draft['acceptance_criteria'], $draft['rejected'], $draft['ends_session']]);

        [$exit, $answer] = $this->propose('--replaces', '1', ...self::FORM);
        self::assertSame([0, 'revised', 2], [$exit, $answer['action'], $answer['revision']]);
        $contract = $this->stored();
        self::assertSame([[], [], ['security'], ['LoginTest'], TaskContract::CANDIDATE], [$contract->nonGoals, $contract->acceptanceCriteria, $contract->tags, $contract->behaviorAnchors, $contract->status]);
        self::assertSame(SessionStatus::DROPPED, (new SessionStore())->load($this->root . '/.agent-loop/sessions', $session->id)->status);

        [$exit, $answer] = $this->propose('--replaces', '1', ...self::FORM);
        self::assertSame([1, 2], [$exit, $this->stored()->revision]);
        self::assertStringContainsString('changed since it was shown', $answer['error']);
    }

    public function testAfterARejectionOnlyAnExplicitDecisionPlansTheTaskAgain(): void
    {
        $contracts = new TaskContractStore($this->root);
        $contracts->create(self::TASK, 'Old.', ['src/Login.php'], [], ['true'], 'planner');
        $contracts->reject(self::TASK, 'Bob', 1, 'Not now.');

        self::assertSame(['revision' => 1, 'by' => 'Bob', 'reason' => 'Not now.'], $this->propose('--draft')[1]['rejected']);
        self::assertSame([1, 1], [$this->propose('--replaces', '1', ...self::FORM)[0], $this->stored()->revision]);
        self::assertSame([0, 2], [$this->propose('--replaces', '1', '--replan-rejected', '1', ...self::FORM)[0], $this->stored()->revision]);
    }

    public function testAnIncompleteFormWritesNothing(): void
    {
        foreach ([
            '--replaces is required' => self::FORM,
            '--replaces needs a Contract revision or none' => ['--replaces', '0', ...self::FORM],
            '--scope is required' => ['--replaces', 'none', '--by', 'Ann', '--goal', 'x', '--validation', 'true'],
            '--validation is required' => ['--replaces', 'none', '--by', 'Ann', '--goal', 'x', '--scope', 'src'],
            '--goal needs a value' => ['--replaces', 'none', '--goal', ' ', ...self::FORM],
            'may be given only once' => ['--replaces', 'none', '--by', 'Bob', ...self::FORM],
            'Unknown option: --supersede' => ['--replaces', 'none', '--supersede', ...self::FORM],
            'escapes or ambiguously' => ['--replaces', 'none', '--scope', '../x', ...self::FORM],
        ] as $error => $form) {
            [$exit, $answer] = $this->propose(...$form);
            self::assertSame(1, $exit, $error);
            self::assertStringContainsString($error, $answer['error']);
        }
        self::assertNull((new TaskContractStore($this->root))->find(self::TASK));
    }

    private function stored(): TaskContract
    {
        $contract = (new TaskContractStore($this->root))->find(self::TASK);
        self::assertNotNull($contract);

        return $contract;
    }

    /** @return array{int, array<string, mixed>} */
    private function propose(string ...$options): array
    {
        ob_start();
        try {
            $exit = (new WorkflowCli($this->root))->run(['propose', self::TASK, ...array_values($options), '--format=json']);
        } finally {
            $output = (string) ob_get_clean();
        }
        $answer = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);

        return [$exit, $answer];
    }
}
