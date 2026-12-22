<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Tests\Support\LifecycleCellFixture;
use voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\TaskValidity;

/**
 * #1482: Run state x Contract revision state, one row per reachable cell. Each row is built by LifecycleCellFixture
 * through the owners and asserts what the read-only `workflow status` and the mutating `enter` return.
 *
 * Who decides (inventory for #1482):
 * - state and next action: RunPolicyEvaluator::nextStep, read by `workflow status`, `enter` and `finish`;
 * - whether `enter` prepares a Run: HostFrontDoorCommand::needsPreparation, guarded again by WorkflowRunPreparer;
 * - whether a revision may be retired: TaskContractStore::retireRejected;
 * - an approved follow-up revision on an open or ready-to-close Run: enter prepares a successor Run that replaces
 *   the superseded one (GovernedRunStore::replaceSupersededRun), it does not retire it.
 *
 * Combinations the owners refuse to create are asserted in unreachableCells(), each with the owner's reason.
 *
 * The two entry points differ on purpose: `workflow status` never writes and carries no human decision card, while
 * `enter` prepares a Run where the policy names `enter` and attaches the card for a decision. Every row asserts that
 * both name the same next action and kind (the decision identity) unless `enter` itself prepared the Run.
 */
#[Group('slow')]
final class LifecycleDecisionMatrixTest extends TestCase
{
    private const string TASK = LifecycleCellFixture::TASK;

    private const string HOST_WORK = 'perform the approved host-native implementation for KAN-1482 before calling agent-loop finish KAN-1482; the approved manual execution profile requires no independent pipeline stages';

    private ?LifecycleCellFixture $fixture = null;

    protected function tearDown(): void
    {
        $this->fixture?->remove();
    }

    /**
     * Each row: the LifecycleCellFixture cell, whether `enter` prepared its open Run (instead of the owner store), what
     * `workflow status` returns and what `enter` returns.
     *
     * @return iterable<string, array{0: string, 1: bool, 2: array{state: string, exit: int, kind: string, action: string}, 3: array{exit: int, ready: bool, prepares: bool, decision: ?string}}>
     */
    public static function cells(): iterable
    {
        $approve = static fn (int $revision): string => 'agent-loop workflow approve KAN-1482 --revision ' . $revision . ' --by <named-actor>';
        $replanRejected = static fn (int $revision): string => 'a human (lars) rejected Contract revision ' . $revision . ' of KAN-1482; the task stays blocked until a human decides to re-plan it with agent-loop workflow plan KAN-1482 --supersede --replan-rejected ' . $revision . ' --by <named-human> ... (the new revision still needs its own approval)';
        $replan = 'agent-loop workflow plan KAN-1482 --supersede --by <actor> --file <path> --goal <goal> --validation <validation>';
        $enter = 'agent-loop enter KAN-1482';
        $none = ['state' => 'retired', 'exit' => 0, 'kind' => 'none', 'action' => 'none'];
        $nothing = ['exit' => 0, 'ready' => false, 'prepares' => false, 'decision' => null];
        $prepares = ['exit' => 0, 'ready' => true, 'prepares' => true, 'decision' => null];
        $blockedApproval = [['state' => 'blocked', 'exit' => 2, 'kind' => 'decision_required', 'action' => $approve(2)], ['exit' => 2, 'ready' => false, 'prepares' => false, 'decision' => 'contract_approval']];
        $blockedRejection = [['state' => 'blocked', 'exit' => 2, 'kind' => 'decision_required', 'action' => $replanRejected(2)], ['exit' => 2, 'ready' => false, 'prepares' => false, 'decision' => 'contract_rejection']];
        $blockedChanges = [['state' => 'blocked', 'exit' => 2, 'kind' => 'command_template', 'action' => $replan], ['exit' => 2, 'ready' => false, 'prepares' => false, 'decision' => null]];
        $successor = [['state' => 'incomplete', 'exit' => 0, 'kind' => 'command', 'action' => $enter], $prepares];

        yield 'no Run x candidate' => ['none/first candidate', false, ['state' => 'incomplete', 'exit' => 0, 'kind' => 'decision_required', 'action' => $approve(1)], ['exit' => 2, 'ready' => false, 'prepares' => false, 'decision' => 'contract_approval']];
        yield 'no Run x approved' => ['none/approved', false, ['state' => 'incomplete', 'exit' => 0, 'kind' => 'command', 'action' => $enter], $prepares];
        yield 'no Run x changes requested' => ['none/first change request', false, ['state' => 'incomplete', 'exit' => 0, 'kind' => 'command_template', 'action' => $replan], ['exit' => 1, 'ready' => false, 'prepares' => false, 'decision' => null]];
        yield 'no Run x rejected' => ['none/first rejected', false, ['state' => 'incomplete', 'exit' => 0, 'kind' => 'decision_required', 'action' => $replanRejected(1)], ['exit' => 2, 'ready' => false, 'prepares' => false, 'decision' => 'contract_rejection']];
        yield 'no Run x retired revision' => ['none/first retired', false, $none, $nothing];
        yield 'open Run x approved' => ['none/approved', true, ['state' => 'incomplete', 'exit' => 0, 'kind' => 'host_work', 'action' => self::HOST_WORK], ['exit' => 0, 'ready' => true, 'prepares' => false, 'decision' => null]];
        yield 'open Run x candidate after approved' => ['open older/candidate', false, ...$blockedApproval];
        yield 'open Run x rejected follow-up revision' => ['open older/rejected', false, ...$blockedRejection];
        yield 'ready-to-close Run x approved' => ['ready_to_close/approved', false, ['state' => 'ready_to_close', 'exit' => 0, 'kind' => 'command', 'action' => 'agent-loop finish KAN-1482'], $nothing];
        yield 'closed Run x approved' => ['closed (card archived)/approved', false, ['state' => 'complete', 'exit' => 0, 'kind' => 'none', 'action' => 'none'], $nothing];
        yield 'open Run x changes requested on the follow-up revision' => ['open older/change request', false, ...$blockedChanges];
        yield 'open Run x approved follow-up revision (the successor replaces the superseded Run)' => ['open older/approved', false, ...$successor];
        yield 'open Run x retired follow-up revision' => ['open older/retired', false, $none, $nothing];
        yield 'ready-to-close Run x approved follow-up revision (the successor replaces the superseded Run)' => ['ready_to_close older/approved', false, ...$successor];
        yield 'ready-to-close Run x changes requested on the follow-up revision' => ['ready_to_close older/change request', false, ...$blockedChanges];
        yield 'ready-to-close Run x retired follow-up revision' => ['ready_to_close older/retired', false, $none, $nothing];
        yield 'closed Run x retired follow-up revision' => ['closed older/retired', false, $none, $nothing];
        yield 'Run retired under an older revision x retired revision' => ['retired older/retired', false, $none, $nothing];
        yield 'ready-to-close Run x candidate' => ['ready_to_close older/candidate', false, ...$blockedApproval];
        yield 'ready-to-close Run x rejected follow-up revision' => ['ready_to_close older/rejected', false, ...$blockedRejection];
        yield 'closed Run x candidate' => ['closed older/candidate', false, ...$blockedApproval];
        yield 'closed Run x changes requested on the follow-up revision' => ['closed older/change request', false, ...$blockedChanges];
        yield 'closed Run x rejected follow-up revision' => ['closed older/rejected', false, ...$blockedRejection];
        yield 'closed Run x approved follow-up revision' => ['closed older/approved follow-up', false, ...$successor];
        yield 'Run retired under the current revision x approved' => ['retired/approved', false, $none, $nothing];
        yield 'Run retired under an older revision x approved' => ['retired older/approved', false, ...$successor];
        yield 'Run retired under an older revision x changes requested' => ['retired older/change request', false, ...$blockedChanges];
        yield 'Run retired under an older revision x rejected' => ['retired older/rejected', false, ...$blockedRejection];
        yield 'Run retired under an older revision x candidate' => ['retired older/candidate', false, ...$blockedApproval];
    }

    /**
     * @param array{state: string, exit: int, kind: string, action: string} $status
     * @param array{exit: int, ready: bool, prepares: bool, decision: ?string} $enter
     */
    #[DataProvider('cells')]
    public function testStatusAndEnterNameTheOwnerDecisionOfEachCell(string $cell, bool $entered, array $status, array $enter): void
    {
        $fixture = $this->build($cell, $entered);
        $runBefore = $fixture->run()?->runId;
        $before = $fixture->snapshot();

        [$statusExit, $statusPayload] = $this->json(['agent-loop', 'workflow', 'status', self::TASK, '--details', '--format=json']);
        if (str_starts_with($status['action'], 'agent-loop workflow approve ')) {
            // The approval binds the candidate's content, which the fixture's base commit makes unique to each run.
            $status['action'] .= ApprovalCommandDigest::suffix($fixture->root, self::TASK);
        }

        self::assertSame($before, $fixture->snapshot(), 'workflow status is read-only');
        self::assertSame($status['exit'], $statusExit);
        self::assertSame($status['state'], $statusPayload['manifest']['state']);
        self::assertSame($status['kind'], $statusPayload['policy']['next_action_kind']);
        self::assertSame($status['action'], $statusPayload['manifest']['next_action']);
        self::assertSame($status['action'], $statusPayload['policy']['next_action'], 'manifest and policy name one next action');
        self::assertSame($enter['decision'], $statusPayload['human_decision']['type'] ?? null, 'workflow status carries the pending decision, and only that');

        [$enterExit, $enterPayload] = $this->enter();
        $runAfter = $fixture->run()?->runId;

        self::assertSame($enter['exit'], $enterExit);
        self::assertSame($enter['ready'], $enterPayload['mutation_ready']);
        self::assertSame($enter['decision'], $enterPayload['human_decision']['type'] ?? null);
        // workflow status writes its JSON with sorted keys: the same brief, its rows in the same order.
        self::assertEquals($enterPayload['human_decision']['brief'] ?? null, $statusPayload['human_decision']['brief'] ?? null, 'status and enter carry one brief');
        if ($enter['prepares']) {
            self::assertNotNull($runAfter);
            self::assertNotSame($runBefore, $runAfter, 'enter prepared a new Run for the approved revision');
            self::assertSame('host_work', $enterPayload['next_action_kind']);
            self::assertSame(self::HOST_WORK, $enterPayload['next_action']);

            return;
        }
        self::assertSame($runBefore, $runAfter, 'enter prepared no Run');
        // #1406: enter takes the card of an open Run that still waits on the board to work, and changes nothing else.
        $after = $fixture->snapshot();
        $card = '.agent-loop/todo/cards/' . self::TASK . '.md';
        if (($before[$card] ?? null) !== ($after[$card] ?? null)) {
            self::assertNotNull(TaskValidity::openRunId($fixture->root, self::TASK), 'only the card of an open Run moves');
            self::assertStringContainsString('- **Lane:** DOING', (string) file_get_contents($fixture->root . '/' . $card));
            unset($before[$card], $after[$card]);
        }
        self::assertSame($before, $after, 'enter changed no other durable state when it prepared nothing');
        self::assertSame($status['kind'], $enterPayload['next_action_kind'], 'status and enter converge on one kind');
        self::assertSame($status['action'], $enterPayload['next_action'], 'status and enter converge on one decision');
    }

    /**
     * Combinations the owners refuse to create. Each refusal names its reason and leaves every durable file unchanged.
     *
     * @return iterable<string, array{0: string, 1: list<string>, 2: string}>
     */
    public static function unreachableCells(): iterable
    {
        yield 'retired approved revision (only a rejected revision can be retired)' => [
            'none/approved',
            ['workflow', 'retire', self::TASK, '--revision', '1', '--status', 'abandoned', '--reason', 'Given up.', '--by', 'lars'],
            'Only a rejected Contract revision can be retired; revision 1 of KAN-1482 is approved.',
        ];
        yield 'approved revision that a human rejected' => [
            'none/first rejected',
            ['workflow', 'approve', self::TASK, '--revision', '1', '--by', 'lars'],
            'Contract approval is not a currently available human action: revision 1 is rejected, not awaiting approval.',
        ];
        yield 'approved revision that is not the current one' => [
            'open older/candidate',
            ['workflow', 'approve', self::TASK, '--revision', '1', '--by', 'lars'],
            'Contract revision changed since it was reviewed (reviewed 1, current 2)',
        ];
        yield 'changes requested on a revision whose Run was retired under it' => [
            'retired/approved',
            ['workflow', 'request-changes', self::TASK, '--revision', '1', '--by', 'lars', '--reason', 'Narrow the goal.'],
            'A change request is not a currently available human action.',
        ];
        yield 'rejected revision whose Run was retired under it' => [
            'retired/approved',
            ['workflow', 'reject', self::TASK, '--revision', '1', '--by', 'lars', '--reason', 'Not this work.'],
            'Contract rejection is not a currently available human action.',
        ];
        yield 'Run retired under a candidate revision' => [
            'none/first candidate',
            ['workflow', 'retire', self::TASK, '--status', 'abandoned', '--reason', 'Given up.', '--by', 'lars'],
            'Only a governed Run can be retired; KAN-1482 has none.',
        ];
        yield 'Run retirement named for a Run that is not current' => [
            'open/approved',
            ['workflow', 'retire', self::TASK, '--run', 'run:KAN-1482:0000000000000000', '--status', 'abandoned', '--reason', 'Given up.', '--by', 'lars'],
            'RUN_RETIREMENT_STALE: the command names Run run:KAN-1482:0000000000000000, but the current Run of KAN-1482 is ',
        ];
    }

    /** @param list<string> $command */
    #[DataProvider('unreachableCells')]
    public function testTheOwnerRefusesAnUnreachableCellWithoutWriting(string $cell, array $command, string $reason): void
    {
        $fixture = $this->build($cell, false);
        $runBefore = $fixture->run()?->runId;
        $before = $fixture->snapshot();

        $result = LifecycleCellFixture::process($fixture->root, $command);

        self::assertNotSame(0, $result['exit'], 'the owner refuses: ' . implode(' ', $command));
        self::assertStringContainsString($reason, $result['stderr']);
        self::assertSame($before, $fixture->snapshot());
        self::assertSame($runBefore, $fixture->run()?->runId);
    }

    /** The cell; with $entered, `enter` itself prepares the open Run of the approved revision. */
    private function build(string $cell, bool $entered): LifecycleCellFixture
    {
        $fixture = $this->fixture = LifecycleCellFixture::build($cell);
        if ($entered) {
            [$exit, $payload] = $this->enter();
            self::assertSame(0, $exit);
            self::assertTrue($payload['mutation_ready'], 'enter prepared the open Run');
        }

        return $fixture;
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function enter(): array
    {
        self::assertNotNull($this->fixture);
        ManualProfileLifecycleFixture::beforeEnter($this->fixture->root, self::TASK);
        $cwd = getcwd();
        chdir($this->fixture->root);
        ob_start();
        try {
            $exit = (new HostFrontDoorApplication($this->fixture->root))->run('enter', [self::TASK, '--details', '--format=json']);
        } finally {
            $output = (string) ob_get_clean();
            if (is_string($cwd)) {
                chdir($cwd);
            }
        }

        return [$exit, $this->decode($output)];
    }

    /**
     * @param list<string> $argv
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function json(array $argv): array
    {
        self::assertNotNull($this->fixture);
        [$exit, $output] = $this->fixture->cli(array_slice($argv, 1));

        return [$exit, $this->decode($output)];
    }

    /** @return array<string, mixed> */
    private function decode(string $output): array
    {
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return $payload;
    }
}
