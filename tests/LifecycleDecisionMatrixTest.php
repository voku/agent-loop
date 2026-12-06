<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Tests\Support\LifecycleMatrixFixture;

/**
 * #1482: Run state x Contract revision state, one row per reachable cell. Each row is built only through owner
 * commands (LifecycleMatrixFixture) and asserts what the read-only `workflow status` and the mutating `enter` return.
 *
 * Who decides (inventory for #1482):
 * - state and next action: RunPolicyEvaluator::nextStep, read by `workflow status`, `enter` and `finish`;
 * - whether `enter` prepares a Run: HostFrontDoorCommand::needsPreparation, guarded again by WorkflowRunPreparer;
 * - whether a revision may be retired: TaskContractStore::retireRejected;
 * - an approved follow-up revision on an open or ready-to-close Run: enter prepares a successor Run that replaces
 *   the superseded one (GovernedRunStore::replaceSupersededRun), it does not retire it.
 *
 * Combinations the owners refuse to create are asserted in unreachableCells(), e.g. a changes request or rejection
 * on a revision whose Run was retired under it.
 *
 * The two entry points differ on purpose: `workflow status` never writes and carries no human decision card, while
 * `enter` prepares a Run where the policy names `enter` and attaches the card for a decision. Every row asserts that
 * both name the same next action and kind (the decision identity) unless `enter` itself prepared the Run.
 */
#[Group('slow')]
final class LifecycleDecisionMatrixTest extends TestCase
{
    private const string TASK = LifecycleMatrixFixture::TASK;

    private const string HOST_WORK = 'perform the approved host-native implementation for MAT-1482 before calling agent-loop finish MAT-1482; the approved manual execution profile requires no independent pipeline stages';

    private ?LifecycleMatrixFixture $fixture = null;

    protected function tearDown(): void
    {
        $this->fixture?->remove();
    }

    /**
     * @return iterable<string, array{0: list<string>, 1: array{state: string, exit: int, kind: string, action: string}, 2: array{exit: int, ready: bool, prepares: bool, decision: ?string}}>
     */
    public static function cells(): iterable
    {
        $approve = static fn (int $revision): string => 'agent-loop workflow approve MAT-1482 --revision ' . $revision . ' --by <named-actor>';
        $replanRejected = static fn (int $revision): string => 'a human (lars) rejected Contract revision ' . $revision . ' of MAT-1482; the task stays blocked until a human decides to re-plan it with agent-loop workflow plan MAT-1482 --supersede --replan-rejected ' . $revision . ' --by <named-human> ... (the new revision still needs its own approval)';
        $replan = 'agent-loop workflow plan MAT-1482 --supersede --by <actor> --file <path> --goal <goal> --validation <validation>';
        $none = ['state' => 'retired', 'exit' => 0, 'kind' => 'none', 'action' => 'none'];

        yield 'no Run x candidate' => [
            ['plan'],
            ['state' => 'incomplete', 'exit' => 0, 'kind' => 'decision_required', 'action' => $approve(1)],
            ['exit' => 1, 'ready' => false, 'prepares' => false, 'decision' => 'contract_approval'],
        ];
        yield 'no Run x approved' => [
            ['plan', 'approve:1'],
            ['state' => 'incomplete', 'exit' => 0, 'kind' => 'command', 'action' => 'agent-loop enter MAT-1482'],
            ['exit' => 0, 'ready' => true, 'prepares' => true, 'decision' => null],
        ];
        yield 'no Run x changes requested' => [
            ['plan', 'request-changes:1'],
            ['state' => 'incomplete', 'exit' => 0, 'kind' => 'command_template', 'action' => $replan],
            ['exit' => 1, 'ready' => false, 'prepares' => false, 'decision' => null],
        ];
        yield 'no Run x rejected' => [
            ['plan', 'reject:1'],
            ['state' => 'incomplete', 'exit' => 0, 'kind' => 'decision_required', 'action' => $replanRejected(1)],
            ['exit' => 1, 'ready' => false, 'prepares' => false, 'decision' => 'contract_rejection'],
        ];
        yield 'no Run x retired revision' => [
            ['plan', 'reject:1', 'retire-revision:1'],
            $none,
            ['exit' => 0, 'ready' => false, 'prepares' => false, 'decision' => null],
        ];
        yield 'open Run x approved' => [
            ['plan', 'approve:1', 'enter'],
            ['state' => 'incomplete', 'exit' => 0, 'kind' => 'host_work', 'action' => self::HOST_WORK],
            ['exit' => 0, 'ready' => true, 'prepares' => false, 'decision' => null],
        ];
        yield 'open Run x candidate after approved' => [
            ['plan', 'approve:1', 'enter', 'supersede'],
            ['state' => 'blocked', 'exit' => 2, 'kind' => 'decision_required', 'action' => $approve(2)],
            ['exit' => 2, 'ready' => false, 'prepares' => false, 'decision' => 'contract_approval'],
        ];
        yield 'open Run x rejected follow-up revision' => [
            ['plan', 'approve:1', 'enter', 'supersede', 'reject:2'],
            ['state' => 'blocked', 'exit' => 2, 'kind' => 'decision_required', 'action' => $replanRejected(2)],
            ['exit' => 2, 'ready' => false, 'prepares' => false, 'decision' => 'contract_rejection'],
        ];
        yield 'ready-to-close Run x approved' => [
            ['plan', 'approve:1', 'ready-to-close'],
            ['state' => 'ready_to_close', 'exit' => 0, 'kind' => 'command', 'action' => 'agent-loop finish MAT-1482'],
            ['exit' => 0, 'ready' => false, 'prepares' => false, 'decision' => null],
        ];
        yield 'closed Run x approved' => [
            ['plan', 'approve:1', 'closed'],
            ['state' => 'complete', 'exit' => 0, 'kind' => 'none', 'action' => 'none'],
            ['exit' => 0, 'ready' => false, 'prepares' => false, 'decision' => null],
        ];
        yield 'open Run x changes requested on the follow-up revision' => [
            ['plan', 'approve:1', 'enter', 'supersede', 'request-changes:2'],
            ['state' => 'blocked', 'exit' => 2, 'kind' => 'command_template', 'action' => $replan],
            ['exit' => 2, 'ready' => false, 'prepares' => false, 'decision' => null],
        ];
        yield 'open Run x approved follow-up revision (the successor replaces the superseded Run)' => [
            ['plan', 'approve:1', 'enter', 'supersede', 'approve:2'],
            ['state' => 'incomplete', 'exit' => 0, 'kind' => 'command', 'action' => 'agent-loop enter MAT-1482'],
            ['exit' => 0, 'ready' => true, 'prepares' => true, 'decision' => null],
        ];
        yield 'open Run x retired follow-up revision' => [
            ['plan', 'approve:1', 'enter', 'supersede', 'reject:2', 'retire-revision:2'],
            $none,
            ['exit' => 0, 'ready' => false, 'prepares' => false, 'decision' => null],
        ];
        yield 'ready-to-close Run x approved follow-up revision (the successor replaces the superseded Run)' => [
            ['plan', 'approve:1', 'ready-to-close', 'supersede', 'approve:2'],
            ['state' => 'incomplete', 'exit' => 0, 'kind' => 'command', 'action' => 'agent-loop enter MAT-1482'],
            ['exit' => 0, 'ready' => true, 'prepares' => true, 'decision' => null],
        ];
        yield 'ready-to-close Run x changes requested on the follow-up revision' => [
            ['plan', 'approve:1', 'ready-to-close', 'supersede', 'request-changes:2'],
            ['state' => 'blocked', 'exit' => 2, 'kind' => 'command_template', 'action' => $replan],
            ['exit' => 2, 'ready' => false, 'prepares' => false, 'decision' => null],
        ];
        yield 'ready-to-close Run x retired follow-up revision' => [
            ['plan', 'approve:1', 'ready-to-close', 'supersede', 'reject:2', 'retire-revision:2'],
            $none,
            ['exit' => 0, 'ready' => false, 'prepares' => false, 'decision' => null],
        ];
        yield 'closed Run x retired follow-up revision' => [
            ['plan', 'approve:1', 'closed', 'supersede', 'reject:2', 'retire-revision:2'],
            $none,
            ['exit' => 0, 'ready' => false, 'prepares' => false, 'decision' => null],
        ];
        yield 'Run retired under an older revision x retired revision' => [
            ['plan', 'approve:1', 'enter', 'retire-run', 'supersede', 'reject:2', 'retire-revision:2'],
            $none,
            ['exit' => 0, 'ready' => false, 'prepares' => false, 'decision' => null],
        ];
        yield 'ready-to-close Run x candidate' => [
            ['plan', 'approve:1', 'ready-to-close', 'supersede'],
            ['state' => 'blocked', 'exit' => 2, 'kind' => 'decision_required', 'action' => $approve(2)],
            ['exit' => 2, 'ready' => false, 'prepares' => false, 'decision' => 'contract_approval'],
        ];
        yield 'ready-to-close Run x rejected follow-up revision' => [
            ['plan', 'approve:1', 'ready-to-close', 'supersede', 'reject:2'],
            ['state' => 'blocked', 'exit' => 2, 'kind' => 'decision_required', 'action' => $replanRejected(2)],
            ['exit' => 2, 'ready' => false, 'prepares' => false, 'decision' => 'contract_rejection'],
        ];
        yield 'closed Run x candidate' => [
            ['plan', 'approve:1', 'closed', 'supersede'],
            ['state' => 'blocked', 'exit' => 2, 'kind' => 'decision_required', 'action' => $approve(2)],
            ['exit' => 2, 'ready' => false, 'prepares' => false, 'decision' => 'contract_approval'],
        ];
        yield 'closed Run x changes requested on the follow-up revision' => [
            ['plan', 'approve:1', 'closed', 'supersede', 'request-changes:2'],
            ['state' => 'blocked', 'exit' => 2, 'kind' => 'command_template', 'action' => $replan],
            ['exit' => 2, 'ready' => false, 'prepares' => false, 'decision' => null],
        ];
        yield 'closed Run x rejected follow-up revision' => [
            ['plan', 'approve:1', 'closed', 'supersede', 'reject:2'],
            ['state' => 'blocked', 'exit' => 2, 'kind' => 'decision_required', 'action' => $replanRejected(2)],
            ['exit' => 2, 'ready' => false, 'prepares' => false, 'decision' => 'contract_rejection'],
        ];
        yield 'closed Run x approved follow-up revision' => [
            ['plan', 'approve:1', 'closed', 'supersede', 'approve:2'],
            ['state' => 'incomplete', 'exit' => 0, 'kind' => 'command', 'action' => 'agent-loop enter MAT-1482'],
            ['exit' => 0, 'ready' => true, 'prepares' => true, 'decision' => null],
        ];
        yield 'Run retired under the current revision x approved' => [
            ['plan', 'approve:1', 'enter', 'retire-run'],
            $none,
            ['exit' => 0, 'ready' => false, 'prepares' => false, 'decision' => null],
        ];
        yield 'Run retired under an older revision x approved' => [
            ['plan', 'approve:1', 'enter', 'retire-run', 'supersede', 'approve:2'],
            ['state' => 'incomplete', 'exit' => 0, 'kind' => 'command', 'action' => 'agent-loop enter MAT-1482'],
            ['exit' => 0, 'ready' => true, 'prepares' => true, 'decision' => null],
        ];
        yield 'Run retired under an older revision x changes requested' => [
            ['plan', 'approve:1', 'enter', 'retire-run', 'supersede', 'request-changes:2'],
            ['state' => 'blocked', 'exit' => 2, 'kind' => 'command_template', 'action' => $replan],
            ['exit' => 2, 'ready' => false, 'prepares' => false, 'decision' => null],
        ];
        yield 'Run retired under an older revision x rejected' => [
            ['plan', 'approve:1', 'enter', 'retire-run', 'supersede', 'reject:2'],
            ['state' => 'blocked', 'exit' => 2, 'kind' => 'decision_required', 'action' => $replanRejected(2)],
            ['exit' => 2, 'ready' => false, 'prepares' => false, 'decision' => 'contract_rejection'],
        ];
        yield 'Run retired under an older revision x candidate' => [
            ['plan', 'approve:1', 'enter', 'retire-run', 'supersede'],
            ['state' => 'blocked', 'exit' => 2, 'kind' => 'decision_required', 'action' => $approve(2)],
            ['exit' => 2, 'ready' => false, 'prepares' => false, 'decision' => 'contract_approval'],
        ];
    }

    /**
     * @param list<string> $steps
     * @param array{state: string, exit: int, kind: string, action: string} $status
     * @param array{exit: int, ready: bool, prepares: bool, decision: ?string} $enter
     */
    #[DataProvider('cells')]
    public function testStatusAndEnterNameTheOwnerDecisionOfEachCell(array $steps, array $status, array $enter): void
    {
        $fixture = $this->build($steps);
        $runBefore = $fixture->runId();
        $before = $fixture->snapshot();

        [$statusExit, $statusPayload] = $fixture->status();

        self::assertSame($before, $fixture->snapshot(), 'workflow status is read-only');
        self::assertSame($status['exit'], $statusExit);
        self::assertSame($status['state'], $statusPayload['manifest']['state']);
        self::assertSame($status['kind'], $statusPayload['policy']['next_action_kind']);
        self::assertSame($status['action'], $statusPayload['manifest']['next_action']);
        self::assertSame($status['action'], $statusPayload['policy']['next_action'], 'manifest and policy name one next action');
        self::assertArrayNotHasKey('human_decision', $statusPayload, 'workflow status attaches no decision card');

        [$enterExit, $enterPayload] = $fixture->frontDoor('enter');
        $runAfter = $fixture->runId();

        self::assertSame($enter['exit'], $enterExit);
        self::assertSame($enter['ready'], $enterPayload['mutation_ready']);
        self::assertSame($enter['decision'], $enterPayload['human_decision']['type'] ?? null);
        if ($enter['prepares']) {
            self::assertNotNull($runAfter);
            self::assertNotSame($runBefore, $runAfter, 'enter prepared a new Run for the approved revision');
            self::assertSame('host_work', $enterPayload['next_action_kind']);
            self::assertSame(self::HOST_WORK, $enterPayload['next_action']);
            self::assertSame($runAfter, $fixture->runId());

            return;
        }
        self::assertSame($runBefore, $runAfter, 'enter prepared no Run');
        self::assertSame($before, $fixture->snapshot(), 'enter changed no durable state when it prepared nothing');
        self::assertSame($status['kind'], $enterPayload['next_action_kind'], 'status and enter converge on one kind');
        self::assertSame($status['action'], $enterPayload['next_action'], 'status and enter converge on one decision');
    }

    /**
     * Combinations the owners refuse to create. Each refusal leaves every durable file unchanged.
     *
     * @return iterable<string, array{0: list<string>, 1: list<string>}>
     */
    public static function unreachableCells(): iterable
    {
        yield 'retired approved revision (only a rejected revision can be retired)' => [
            ['plan', 'approve:1'],
            ['agent-loop', 'workflow', 'retire', self::TASK, '--revision', '1', '--status', 'abandoned', '--reason', 'Given up.', '--by', 'lars'],
        ];
        yield 'approved revision that a human rejected' => [
            ['plan', 'reject:1'],
            ['agent-loop', 'workflow', 'approve', self::TASK, '--revision', '1', '--by', 'lars'],
        ];
        yield 'approved revision that is not the current one' => [
            ['plan', 'approve:1', 'enter', 'supersede'],
            ['agent-loop', 'workflow', 'approve', self::TASK, '--revision', '1', '--by', 'lars'],
        ];
        yield 'changes requested on a revision whose Run was retired under it' => [
            ['plan', 'approve:1', 'enter', 'retire-run'],
            ['agent-loop', 'workflow', 'request-changes', self::TASK, '--revision', '1', '--by', 'lars', '--reason', 'Narrow the goal.'],
        ];
        yield 'rejected revision whose Run was retired under it' => [
            ['plan', 'approve:1', 'enter', 'retire-run'],
            ['agent-loop', 'workflow', 'reject', self::TASK, '--revision', '1', '--by', 'lars', '--reason', 'Not this work.'],
        ];
        yield 'Run retired under a candidate revision' => [
            ['plan'],
            ['agent-loop', 'workflow', 'retire', self::TASK, '--status', 'abandoned', '--reason', 'Given up.', '--by', 'lars'],
        ];
        yield 'Run retirement named for a Run that is not current' => [
            ['plan', 'approve:1', 'enter'],
            ['agent-loop', 'workflow', 'retire', self::TASK, '--run', 'run:MAT-1482:0000000000000000', '--status', 'abandoned', '--reason', 'Given up.', '--by', 'lars'],
        ];
    }

    /**
     * @param list<string> $steps
     * @param list<string> $command
     */
    #[DataProvider('unreachableCells')]
    public function testTheOwnerRefusesAnUnreachableCellWithoutWriting(array $steps, array $command): void
    {
        $fixture = $this->build($steps);
        $runBefore = $fixture->runId();
        $before = $fixture->snapshot();

        self::assertNotSame(0, $fixture->dispatch($command), 'the owner refuses: ' . implode(' ', $command));

        self::assertSame($before, $fixture->snapshot());
        self::assertSame($runBefore, $fixture->runId());
    }

    /** @param list<string> $steps */
    private function build(array $steps): LifecycleMatrixFixture
    {
        $fixture = $this->fixture = new LifecycleMatrixFixture();
        foreach ($steps as $step) {
            [$name, $revision] = explode(':', $step . ':0');
            match ($name) {
                'plan' => $fixture->plan(),
                'supersede' => $fixture->plan(true),
                'approve' => $fixture->approve((int) $revision),
                'request-changes' => $fixture->requestChanges((int) $revision),
                'reject' => $fixture->reject((int) $revision),
                'retire-revision' => $fixture->retireRevision((int) $revision),
                'enter' => $fixture->enter(),
                'retire-run' => $fixture->retireRun(),
                'ready-to-close' => $fixture->readyToClose(),
                'closed' => $fixture->closed(),
                default => self::fail('Unknown step ' . $step),
            };
        }

        return $fixture;
    }
}
