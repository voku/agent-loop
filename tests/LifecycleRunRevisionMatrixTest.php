<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionProfileSelectionStore;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\ClosedRunRecord;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunManifestStore;
use voku\AgentLoop\Run\RunPolicyEvaluator;
use voku\AgentLoop\Run\RunRetirementStore;
use voku\AgentLoop\Run\RunVerificationReceiptStore;
use voku\AgentLoop\Tests\Support\LifecycleCellFixture;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\ImplementationSnapshot;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\TaskValidity;
use voku\AgentLoop\Workflow\WorkflowCloseCommand;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionProjection;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionProjector;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionService;
use voku\AgentLoop\Workflow\WorkflowReviewReportReader;
use voku\AgentSession\SessionStatus;
use voku\AgentSession\SessionStore;

/**
 * The Run x Contract-revision lifecycle matrix (#1482). Each reachable cell of the inventory is built through the
 * owners ({@see LifecycleCellFixture}), and four tables are checked for it:
 *
 * (a) whether the Run has ended, as each decider answers it: A = TaskValidity::hasOpenRun() (retired, or holding its
 *     own verification receipt, ends it), B = TaskContractStore::runStillOpenFor(), C = ClosedRunRecord (strictly
 *     frozen), D = the projected policy state. Expected divergences are part of the row, with their reason.
 * (b) every human action the owners offer runs successfully through the CLI or the owner API, every other action
 *     of {approve, reject, request-changes, acknowledge, record Learning, retire} is refused with the durable state
 *     unchanged; with the card dropped, the give-up commands run as printed.
 * (c) whether the front door's `enter` prepares, keeps or replaces the Run, or writes nothing;
 * (d) whether `finish` closes the Run, or writes nothing.
 *
 * Cells the owners refuse to create are rows that assert the refusal writes nothing. Items 2-4 of #1482 that
 * the probes showed not to be defects or unreachable are documented as tests with their reason.
 */
#[Group('slow')]
final class LifecycleRunRevisionMatrixTest extends TestCase
{
    private const string TASK = LifecycleCellFixture::TASK;

    private const array ACTIONS = ['approve', 'reject', 'request-changes', 'acknowledge', 'learning', 'retire'];

    /** Values a human fills into the printed placeholders. */
    private const array FILLED = [
        '<named-human>' => 'lars',
        '<reason>' => 'The board dropped this work.',
        '<path>' => 'src/Greeter.php',
        '<text>' => 'Give the dropped work up.',
        '<command>' => 'php -l src/Greeter.php',
    ];

    /** The owner's refusal of each human action that perform() calls through WorkflowHumanDecisionService. */
    private const array REFUSALS = [
        'acknowledge' => 'Review acknowledgement is not available for that exact current report.',
        'learning' => 'Learning disposition is not a currently available human action.',
    ];

    /** @var list<LifecycleCellFixture> */
    private array $fixtures = [];

    protected function tearDown(): void
    {
        foreach ($this->fixtures as $fixture) {
            $fixture->remove();
        }
    }

    /**
     * One row per reachable cell:
     * - table a: [A Run open, B work open, C closed record, D projected state, why the deciders diverge or null];
     * - table b: the actions offered with the card active, the actions offered with the card dropped, and whether the
     *   dropped card puts the give-up decision in front.
     *
     * `retire` is the Run retirement on an open Run (a standing human action, not an availableActions() entry;
     * the inventory's disagreement 8), or the retirement of a rejected revision where availableActions() offers it.
     *
     * @return iterable<string, array{0: string, 1: array{0: bool, 1: bool, 2: bool, 3: string, 4: ?string}, 2: list<string>, 3: list<string>, 4: bool}>
     */
    public static function cells(): iterable
    {
        $candidate = ['approve', 'reject', 'request-changes'];
        $noRun = 'B answers whether governed work is still open: with no Run yet and none retired it is, while A asks for an open Run and finds none. retireRejected() and the projector only use B together with an existing Run.';
        $notFrozen = 'C is strictly frozen: the current Contract revision is no longer the closed Run\'s, so the record does not exist although A and B see the Run ended.';

        yield 'none/approved' => ['none/approved', [false, true, false, 'incomplete', $noRun], [], [], true];
        yield 'none/candidate after approved' => ['none/candidate after approved', [false, true, false, 'incomplete', $noRun], $candidate, ['reject'], true];
        yield 'none/rejected' => ['none/rejected', [false, true, false, 'incomplete', $noRun], ['retire'], ['retire'], true];
        yield 'none/retired' => ['none/retired', [false, true, false, 'retired', $noRun], [], [], false];
        yield 'open/approved' => ['open/approved', [true, true, false, 'incomplete', null], ['retire'], ['retire'], true];
        // The Session is working memory: marked done without the close that writes the Run's receipt, it ends no Run.
        yield 'open (Session done)/approved' => ['open (Session done)/approved', [true, true, false, 'incomplete', null], ['retire'], ['retire'], true];
        // A candidate or rejection over an open Run of an earlier revision is no give-up step: task validity is not asked.
        yield 'open older/candidate' => ['open older/candidate', [true, true, false, 'blocked', null], [...$candidate, 'retire'], [...$candidate, 'retire'], false];
        yield 'open older/change request' => ['open older/change request', [true, true, false, 'blocked', null], ['retire'], ['retire'], false];
        yield 'open older/rejected' => ['open older/rejected', [true, true, false, 'blocked', null], ['retire'], ['retire'], false];
        yield 'ready_to_close/approved' => ['ready_to_close/approved', [true, true, false, 'ready_to_close', null], ['retire'], ['retire'], true];
        yield 'closed/approved' => ['closed/approved', [false, false, true, 'complete', null], [], [], false];
        yield 'closed older/candidate' => ['closed older/candidate', [false, false, false, 'blocked', $notFrozen], $candidate, ['reject'], true];
        yield 'closed older/rejected' => ['closed older/rejected', [false, false, false, 'blocked', $notFrozen], ['retire'], ['retire'], true];
        yield 'closed older/retired' => ['closed older/retired', [false, false, false, 'retired', $notFrozen], [], [], false];
        yield 'closed older/approved follow-up' => ['closed older/approved follow-up', [false, false, false, 'incomplete', $notFrozen], [], [], true];
        yield 'retired/approved' => ['retired/approved', [false, false, false, 'retired', null], [], [], false];
        yield 'retired older/approved' => ['retired older/approved', [false, false, false, 'incomplete', null], [], [], true];
        yield 'retired older/candidate' => ['retired older/candidate', [false, false, false, 'blocked', null], $candidate, ['reject'], true];
        yield 'retired older/rejected' => ['retired older/rejected', [false, false, false, 'blocked', null], ['retire'], ['retire'], true];
    }

    public function testEveryReachableCellOfTheInventoryHasARow(): void
    {
        self::assertSame(LifecycleCellFixture::CELLS, array_keys(iterator_to_array(self::cells())));
    }

    /**
     * Table a.
     *
     * @param array{0: bool, 1: bool, 2: bool, 3: string, 4: ?string} $ended
     * @param list<string> $offered
     * @param list<string> $offeredDropped
     */
    #[DataProvider('cells')]
    public function testEachDeciderAnswersWhetherTheRunEnded(string $cell, array $ended, array $offered, array $offeredDropped, bool $giveUp): void
    {
        $fixture = $this->cell($cell);
        $contract = $fixture->contract();
        $manifest = (new RunManifestProjector($fixture->root))->project(self::TASK);
        $answers = [
            TaskValidity::hasOpenRun($fixture->root, self::TASK),
            (new TaskContractStore($fixture->root))->runStillOpenFor($contract),
            ClosedRunRecord::find($fixture->root, self::TASK) !== null,
            (new RunPolicyEvaluator())->evaluateManifest($manifest)->state,
        ];

        self::assertSame(array_slice($ended, 0, 4), $answers, $cell);
        self::assertSame($manifest->state, $answers[3], $cell . ': the manifest and the policy evaluation agree');
        $run = $fixture->run();
        if ($run !== null) {
            // A and B decide by the same rule (#1482): an existing Run is open exactly when it is neither retired nor closed.
            self::assertSame($answers[0], $answers[1], $cell);
            self::assertSame(
                !$answers[0],
                (new RunRetirementStore($fixture->root))->findForRun($run) !== null
                    || (new RunVerificationReceiptStore($fixture->root))->find(self::TASK)?->runId === $run->runId,
                $cell . ': the retirement and receipt stores are the rule',
            );
        }
        // The deciders diverge where A and B differ, or where C does not record a Run that its own receipt closed.
        $closedByReceipt = $run !== null && (new RunVerificationReceiptStore($fixture->root))->find(self::TASK)?->runId === $run->runId;
        self::assertSame($ended[4] !== null, $answers[0] !== $answers[1] || $closedByReceipt !== $answers[2], $cell . ': ' . ($ended[4] ?? 'no divergence expected'));
    }

    /**
     * Table b with the card active.
     *
     * @param array{0: bool, 1: bool, 2: bool, 3: string, 4: ?string} $ended
     * @param list<string> $offered
     * @param list<string> $offeredDropped
     */
    #[DataProvider('cells')]
    public function testOfferedActionsRunAndOthersAreRefusedWithoutWriting(string $cell, array $ended, array $offered, array $offeredDropped, bool $giveUp): void
    {
        $this->assertOfferedActions($cell, $offered, false);
    }

    /**
     * Table b with the card dropped: the offered actions and the printed give-up commands run, nothing else.
     *
     * @param array{0: bool, 1: bool, 2: bool, 3: string, 4: ?string} $ended
     * @param list<string> $offered
     * @param list<string> $offeredDropped
     */
    #[DataProvider('cells')]
    public function testWithTheCardDroppedOnlyTheOfferedActionsAndTheGiveUpCommandsRun(string $cell, array $ended, array $offered, array $offeredDropped, bool $giveUp): void
    {
        $this->assertOfferedActions($cell, $offeredDropped, true);

        $fixture = $this->cell($cell, true);
        $manifest = (new RunManifestProjector($fixture->root))->project(self::TASK);
        self::assertSame($giveUp, TaskValidity::blocks($manifest->disagreements), $cell);
        if (!$giveUp) {
            return;
        }
        $policy = (new RunPolicyEvaluator())->evaluateManifest($manifest);
        $decision = (new WorkflowHumanDecisionProjector($fixture->root))->project(self::TASK, $policy->nextAction, $policy->nextActionKind, $policy->blockers);
        self::assertIsArray($decision);
        self::assertSame('human_authority', $decision['type'], $cell);
        $validity = $decision['subject']['task_validity'];
        $commands = TaskValidity::giveUpCommands(self::TASK, $validity['governed_run'] ? $validity['governed_run_id'] : null, $validity['contract_revision'], $validity['contract_status']);
        $printed = array_values(array_filter(
            array_column($decision['card']['choices'], 'command', 'id'),
            static fn (?string $command, string $id): bool => in_array($id, ['retire_run', 'supersede', 'reject', 'retire'], true),
            ARRAY_FILTER_USE_BOTH,
        ));
        self::assertSame([$commands[0]], $printed, $cell . ': the card prints the first give-up step');
        foreach ($commands as $command) {
            self::assertStringContainsString($command, $policy->nextAction, $cell);
            [$exit, $output] = $fixture->cli($this->filled($command));
            self::assertSame(0, $exit, $cell . ': ' . $command . "\n" . $output);
        }
        self::assertSame('retired', (new RunManifestProjector($fixture->root))->project(self::TASK)->state, $cell);
    }

    /**
     * Tables c and d, one row per reachable cell: what the front door's `enter` does with the Run, and whether
     * `finish` closes it, each run on its own copy of the cell, with exit code and next-action kind.
     * - enter: `prepares` a Run where none exists, `keeps` the Run of the current revision, `replaces` an ended Run
     *   of an earlier revision with one for the current revision, or leaves the durable state `unchanged`.
     * - finish: closes (true) or leaves the durable state unchanged (false).
     *
     * The cells are Git repositories here, so `enter` binds the standard execution profile to a base commit.
     *
     * @return iterable<string, array{0: string, 1: array{0: int, 1: string, 2: string}, 2: array{0: int, 1: string, 2: bool}, 3: ?string}>
     */
    public static function frontDoorCells(): iterable
    {
        // A pending human decision exits 2 with or without a Run (#1482), although the policy state is incomplete
        // without one and blocked with one.
        $retiredFinish = 'a retired task exits 0 from enter and finish, but finish closes nothing: it stays retired, never complete.';
        $decision = [2, 'decision_required', 'unchanged'];
        $decisionFinish = [2, 'decision_required', false];

        yield 'none/approved' => ['none/approved', [0, 'command', 'prepares'], [1, 'command', false], null];
        yield 'none/candidate after approved' => ['none/candidate after approved', $decision, $decisionFinish, null];
        yield 'none/rejected' => ['none/rejected', $decision, $decisionFinish, null];
        yield 'none/retired' => ['none/retired', [0, 'none', 'unchanged'], [0, 'none', false], $retiredFinish];
        yield 'open/approved' => ['open/approved', [0, 'host_work', 'keeps'], [1, 'command', false], null];
        // enter reopens the Session marked done and keeps the Run: the Session decided nothing about it.
        yield 'open (Session done)/approved' => ['open (Session done)/approved', [0, 'host_work', 'keeps'], [1, 'command', false], null];
        yield 'open older/candidate' => ['open older/candidate', $decision, $decisionFinish, null];
        yield 'open older/change request' => ['open older/change request', [2, 'command_template', 'unchanged'], [2, 'command_template', false], null];
        yield 'open older/rejected' => ['open older/rejected', $decision, $decisionFinish, null];
        yield 'ready_to_close/approved' => ['ready_to_close/approved', [0, 'command', 'unchanged'], [0, 'none', true], null];
        yield 'closed/approved' => ['closed/approved', [0, 'none', 'unchanged'], [0, 'none', false], null];
        yield 'closed older/candidate' => ['closed older/candidate', $decision, $decisionFinish, null];
        yield 'closed older/rejected' => ['closed older/rejected', $decision, $decisionFinish, null];
        yield 'closed older/retired' => ['closed older/retired', [0, 'none', 'unchanged'], [0, 'none', false], $retiredFinish];
        yield 'closed older/approved follow-up' => ['closed older/approved follow-up', [0, 'command', 'replaces'], [1, 'command', false], null];
        yield 'retired/approved' => ['retired/approved', [0, 'none', 'unchanged'], [0, 'none', false], $retiredFinish];
        yield 'retired older/approved' => ['retired older/approved', [0, 'command', 'replaces'], [1, 'command', false], null];
        yield 'retired older/candidate' => ['retired older/candidate', $decision, $decisionFinish, null];
        yield 'retired older/rejected' => ['retired older/rejected', $decision, $decisionFinish, null];
    }

    public function testEveryReachableCellHasAFrontDoorRow(): void
    {
        self::assertSame(LifecycleCellFixture::CELLS, array_keys(iterator_to_array(self::frontDoorCells())));
    }

    /**
     * Table c: whether `enter` prepares, keeps or replaces a Run, or writes nothing.
     *
     * @param array{0: int, 1: string, 2: string} $enter
     * @param array{0: int, 1: string, 2: bool} $finish
     * @param ?string $why the reason for an exit code that differs between cells asking the same thing
     */
    #[DataProvider('frontDoorCells')]
    public function testEnterPreparesARunOnlyForTheCurrentApprovedRevision(string $cell, array $enter, array $finish, ?string $why): void
    {
        $fixture = $this->cell($cell);
        $fixture->commitToGit();
        $run = $fixture->run()?->runId;
        $before = $this->withoutDerivedMap($fixture->snapshot());

        [$exit, $payload] = $this->frontDoor($fixture, 'enter');

        $label = $cell . ($why === null ? '' : ' (' . $why . ')');
        self::assertSame([$enter[0], $enter[1]], [$exit, $payload['next_action_kind'] ?? null], $label . "\n" . json_encode($payload));
        $current = $fixture->run();
        $after = $current?->runId;
        $sessionId = (string) $current?->sessionId;
        match ($enter[2]) {
            'prepares' => self::assertTrue($run === null && $after !== null, $label . ': a Run is prepared'),
            'keeps' => self::assertTrue($run !== null && $after === $run, $label . ': the Run is kept'),
            'replaces' => self::assertTrue($run !== null && $after !== null && $after !== $run && $current->contractRevision === $fixture->contract()->revision, $label . ': a Run for the current revision replaces the ended one'),
            'unchanged' => $this->assertOnlyAWaitingCardMovedToWork($fixture, $before, $label . ': enter writes nothing'),
            default => self::fail('Unknown enter expectation ' . $enter[2]),
        };
        if ($enter[2] === 'keeps' && str_contains($cell, 'Session done')) {
            $session = (new SessionStore())->load((new ProjectLayout($fixture->root))->sessionsRoot(), $sessionId);
            self::assertSame(SessionStatus::ACTIVE, $session->status, $label . ': enter reopens the Session the Run is bound to');
        }
    }

    /**
     * Table d: whether `finish` closes the Run; everywhere else it writes nothing.
     *
     * @param array{0: int, 1: string, 2: string} $enter
     * @param array{0: int, 1: string, 2: bool} $finish
     * @param ?string $why the reason for an exit code that differs between cells asking the same thing
     */
    #[DataProvider('frontDoorCells')]
    public function testFinishClosesOnlyARunReadyToClose(string $cell, array $enter, array $finish, ?string $why): void
    {
        $fixture = $this->cell($cell);
        $fixture->commitToGit();
        $run = $fixture->run();
        $closedBefore = ClosedRunRecord::find($fixture->root, self::TASK) !== null;
        $before = $this->withoutDerivedMap($fixture->snapshot());

        [$exit, $payload] = $this->frontDoor($fixture, 'finish');

        $label = $cell . ($why === null ? '' : ' (' . $why . ')');
        self::assertSame([$finish[0], $finish[1]], [$exit, $payload['next_action_kind'] ?? null], $label . "\n" . json_encode($payload));
        self::assertSame($run?->runId, $fixture->run()?->runId, $label . ': finish prepares and replaces no Run');
        if ($finish[2]) {
            self::assertFalse($closedBefore, $label);
            self::assertNotNull(ClosedRunRecord::find($fixture->root, self::TASK), $label . ': finish closes the Run');
            self::assertSame($run?->runId, (new RunVerificationReceiptStore($fixture->root))->find(self::TASK)?->runId, $label);
            self::assertSame('complete', (new RunManifestProjector($fixture->root))->project(self::TASK)->state, $label);

            return;
        }
        // Finish on a complete Run reconciles discovery, which may rebuild the derived map index; nothing else changes.
        $this->assertOnlyAWaitingCardMovedToWork($fixture, $before, $label . ': finish writes nothing');
    }

    /**
     * Nothing changed, except that the card of an open Run that waited in READY moved to the active lane: every Loop
     * command takes it there (#1406).
     *
     * @param array<string, string> $before
     */
    private function assertOnlyAWaitingCardMovedToWork(LifecycleCellFixture $fixture, array $before, string $label): void
    {
        $after = $this->withoutDerivedMap($fixture->snapshot());
        $card = '.agent-loop/todo/cards/' . self::TASK . '.md';
        if (($before[$card] ?? null) !== ($after[$card] ?? null)) {
            self::assertNotNull(TaskValidity::openRunId($fixture->root, self::TASK), $label . ': only the card of an open Run moves');
            self::assertStringContainsString('- **Lane:** DOING', (string) file_get_contents($fixture->root . '/' . $card), $label);
            unset($before[$card], $after[$card]);
        }
        self::assertSame($before, $after, $label);
    }

    /**
     * Text output exits like JSON in every cell (#1482): the exit code comes from the same policy in both formats.
     *
     * @param array{0: int, 1: string, 2: string} $enter
     * @param array{0: int, 1: string, 2: bool} $finish
     */
    #[DataProvider('frontDoorCells')]
    public function testTextEnterAndFinishExitAsTheirJsonDoes(string $cell, array $enter, array $finish, ?string $why): void
    {
        foreach (['enter' => $enter[0], 'finish' => $finish[0]] as $command => $expected) {
            $fixture = $this->cell($cell);
            $fixture->commitToGit();

            [$exit, $output] = $this->frontDoorText($fixture, $command);

            self::assertSame($expected, $exit, $cell . ' ' . $command . "\n" . $output);
        }
    }

    /**
     * #1482 item 7: finish on a retired Run that still sits at its finish boundary (Session active, Recall compiled,
     * declared validation pending for a changed implementation) exits 0 with next action none, stays retired and
     * never complete, and writes nothing: no validation, no review draft, no Learning. Repeating it changes nothing.
     * On 51872dd it exited 1, ran the validation and drafted the review reports.
     */
    public function testFinishOnARetiredRunAtItsFinishBoundaryExitsZeroAndWritesNothing(): void
    {
        $fixture = $this->cell('none/approved');
        (new ExecutionProfileSelectionStore($fixture->root))->select(self::TASK, ExecutionProfileName::MANUAL, 'lars');
        $fixture->commitToGit();
        self::assertSame(0, $this->frontDoor($fixture, 'enter')[0], 'enter prepares the manual Run');
        file_put_contents($fixture->root . '/src/Greeter.php', "<?php\n\ndeclare(strict_types=1);\n\nfinal class Greeter\n{\n    public const HELLO = 'Hello';\n}\n");
        (new WorkflowHumanDecisionService($fixture->root))->retireRun(self::TASK, 'abandoned', 'Given up at the finish boundary.', 'lars');
        $references = (new RunManifestProjector($fixture->root))->project(self::TASK)->references;
        self::assertSame(
            ['active', 'compiled', 'blocked', 'validation', false],
            [
                $references['session']['state'] ?? null,
                $references['recall']['state'] ?? null,
                $references['verification']['state'] ?? null,
                $references['verification']['gate'] ?? null,
                $references['verification']['validation_failed'] ?? null,
            ],
            'the retired Run still sits at its finish boundary with validation to reconcile',
        );
        $before = $fixture->snapshot();

        foreach (['first', 'repeated'] as $round) {
            [$exit, $payload] = $this->frontDoor($fixture, 'finish');
            self::assertSame(
                [0, 'none', 'none', 'retired', false],
                [$exit, $payload['next_action_kind'], $payload['next_action'], $payload['manifest']['state'], $payload['complete']],
                $round . ' finish',
            );
            self::assertSame($before, $fixture->snapshot(), $round . ' finish writes nothing');
        }
        [$exit, $output] = $this->frontDoorText($fixture, 'finish');
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString("State: retired\nComplete: no", $output);
        self::assertSame($before, $fixture->snapshot(), 'text finish writes nothing');
    }

    /**
     * #1482 item 8: without Git, the standard profile has no base commit. enter refuses with enter.preparation_failed
     * before any Run, Session or Recall input exists, in JSON and text; only the derived map index may change. On
     * 51872dd it wrote the Run and Session first.
     */
    public function testEnterWithoutGitRefusesBeforeWritingARunOrSession(): void
    {
        foreach (['json', 'text'] as $format) {
            $fixture = $this->cell('none/approved');
            $before = $this->withoutDerivedMap($fixture->snapshot());

            if ($format === 'json') {
                [$exit, $payload] = $this->frontDoor($fixture, 'enter');
                self::assertSame('enter.preparation_failed', $payload['blockers'][0]['code'] ?? null, json_encode($payload, JSON_THROW_ON_ERROR));
                self::assertStringContainsString('is not in a Git repository. Run git init, then make a first commit.', (string) ($payload['blockers'][0]['message'] ?? ''));
            } else {
                [$exit] = $this->frontDoorText($fixture, 'enter');
            }

            self::assertSame(1, $exit, $format);
            self::assertNull($fixture->run(), $format . ': no Run');
            self::assertSame($before, $this->withoutDerivedMap($fixture->snapshot()), $format . ': no Run, Session or Recall input is written');
        }
    }

    /**
     * A usage or argument error exits 1 even while a human decision is pending (#1482): it is rejected before the
     * task's policy is projected, so the pending decision's exit 2 does not apply, in JSON and text alike.
     */
    public function testAUsageErrorOnATaskAwaitingADecisionExitsOne(): void
    {
        $fixture = $this->cell('none/candidate after approved');
        $before = $fixture->snapshot();
        foreach ([['enter', ['--bogus']], ['finish', ['--bogus']], ['enter', ['--max-lines=3']], ['finish', ['--learning=bogus']]] as [$command, $extra]) {
            $label = $command . ' ' . implode(' ', $extra);
            [$exit, $payload] = $this->frontDoor($fixture, $command, $extra);
            self::assertSame(1, $exit, $label . ' (json): ' . json_encode($payload, JSON_THROW_ON_ERROR));
            self::assertSame('error', $payload['status'] ?? null, $label);
            [$exit] = $this->frontDoorText($fixture, $command, $extra);
            self::assertSame(1, $exit, $label . ' (text)');
        }
        self::assertSame($before, $fixture->snapshot(), 'a usage error writes nothing');
    }

    /** @return iterable<string, array{0: Closure(self): array{0: LifecycleCellFixture, 1: Closure(): mixed}, 1: string}> */
    public static function unreachableCells(): iterable
    {
        yield 'a Run bound to a candidate revision' => [static function (self $test): array {
            $fixture = $test->cell('none/candidate after approved');
            $session = (new SessionStore())->create((new ProjectLayout($fixture->root))->sessionsRoot(), self::TASK, by: 'lars');

            return [$fixture, static fn (): mixed => (new GovernedRunStore($fixture->root))->prepare($fixture->contract(), $session, (new ProjectLayout($fixture->root))->learningRoot())];
        }, 'A governed Run requires a non-reserved approved Contract.'];
        // A Run exists only for an approved revision, so a candidate's receipt cannot bind to its Run.
        yield 'a receipt bound to a candidate revision' => [static function (self $test): array {
            $fixture = $test->cell('open older/candidate');
            $run = $fixture->run() ?? throw new RuntimeException('no Run');
            $session = (new SessionStore())->load((new ProjectLayout($fixture->root))->sessionsRoot(), $run->sessionId);

            return [$fixture, static fn (): mixed => (new RunVerificationReceiptStore($fixture->root))->record(
                $run,
                $fixture->contract(),
                $session,
                ImplementationSnapshot::capture($fixture->root, $fixture->contract())->digest,
                'satisfied',
                [['command' => 'php -l src/Greeter.php', 'status' => 'passed', 'exit_code' => 0, 'executed_at' => '2026-12-05T09:00:00+00:00', 'recorded_by' => 'lars', 'duration_ms' => 10]],
            )];
        }, 'Verification receipt Contract revision does not match governed Run.'];
        yield 'a Run for a revision below the existing Run' => [static function (self $test): array {
            $fixture = $test->cell('none/approved');
            $older = $fixture->contract();
            $fixture->supersedeAndApprove();
            $run = $fixture->prepareRun();
            self::assertSame([1, 2], [$older->revision, $run->contractRevision]);
            $session = (new SessionStore())->load((new ProjectLayout($fixture->root))->sessionsRoot(), $run->sessionId);

            return [$fixture, static fn (): mixed => (new GovernedRunStore($fixture->root))->prepare($older, $session, (new ProjectLayout($fixture->root))->learningRoot())];
        }, 'is bound to Contract revision 2; current approved revision is 1.'];
        yield 'retiring a closed Run' => [static function (self $test): array {
            $fixture = $test->cell('closed/approved');

            return [$fixture, static fn (): mixed => (new RunRetirementStore($fixture->root))->record($fixture->run() ?? throw new RuntimeException('no Run'), 'abandoned', 'Too late.', 'lars')];
        }, 'Governed Run already has final verification evidence; close it instead of retiring it.'];
        yield 'closing a retired Run' => [static function (self $test): array {
            $fixture = $test->cell('retired/approved');

            return [$fixture, static fn (): mixed => (new WorkflowCloseCommand($fixture->root))->close(self::TASK, null, null, static function (string $line): void {
            })];
        }, 'Successful close refused: governed Run is retired.'];
    }

    /**
     * The owners refuse to create these cells and write nothing.
     *
     * @param Closure(self): array{0: LifecycleCellFixture, 1: Closure(): mixed} $arrange
     * @param string $because the owner's refusal
     */
    #[DataProvider('unreachableCells')]
    public function testTheOwnersRefuseUnreachableCellsWithoutWriting(Closure $arrange, string $because): void
    {
        [$fixture, $act] = $arrange($this);
        $before = $fixture->snapshot();

        $refused = false;
        try {
            $act();
        } catch (RuntimeException $exception) {
            $refused = true;
            self::assertStringContainsString($because, $exception->getMessage());
        }

        self::assertTrue($refused, 'the owner refuses');
        self::assertSame($before, $fixture->snapshot(), 'the refusal writes nothing');
    }

    /** Open Run x retired revision is not reachable: retiring the rejected revision retires the open Run with it. */
    public function testAnOpenRunUnderARetiredRevisionIsNotReachable(): void
    {
        $fixture = $this->cell('open older/rejected');
        $run = $fixture->run();
        self::assertNotNull($run);
        $fixture->retireCurrentRejection();

        self::assertTrue($fixture->contract()->isRetired());
        self::assertNotNull((new RunRetirementStore($fixture->root))->findForRun($run));
        self::assertFalse(TaskValidity::hasOpenRun($fixture->root, self::TASK));
    }

    /**
     * Item 2 of #1482 (inventory disagreement 3), not a defect: finish on a closed Run that projects as blocked (here its Contract artifact no
     * longer matches the Run's digest) routes to the repair and records no acknowledgement, Learning or receipt.
     */
    public function testFinishOnAClosedRunProjectedBlockedWritesNothing(): void
    {
        $fixture = $this->cell('closed/approved');
        $receipt = (new RunVerificationReceiptStore($fixture->root))->find(self::TASK);
        $path = $fixture->contract()->path;
        file_put_contents($path, file_get_contents($path) . "\n");
        self::assertSame('blocked', (new RunManifestProjector($fixture->root))->project(self::TASK)->state);
        self::assertSame([], (new WorkflowHumanDecisionService($fixture->root))->availableActions(self::TASK)->actions);

        foreach ([[], ['--reviewed-report-sha256', (string) (new WorkflowReviewReportReader($fixture->root))->read(self::TASK)['sha256'], '--by', 'lars'], ['--learning', 'no_durable_learning', '--by', 'mallory']] as $options) {
            $before = $fixture->snapshot();
            self::assertSame(2, $this->finishQuietly($fixture->root, self::TASK, $options), implode(' ', $options));
            self::assertSame($before, $fixture->snapshot(), 'finish ' . implode(' ', $options) . ' writes nothing');
        }
        self::assertEquals($receipt, (new RunVerificationReceiptStore($fixture->root))->find(self::TASK));
    }

    /**
     * Item 3 of #1482 (inventory disagreement 5), not a defect: ExecutionGateway on a closed Run is stopped by the completed execution plan and,
     * for recovery, by the recorded Learning decision; nothing is written.
     */
    public function testTheExecutionGatewayOnAClosedRunIsBlockedAndWritesNothing(): void
    {
        $run = new VerifyStageRunFixture();
        try {
            $run->reachVerifyWith("<?php\nfinal class Foo { public const int VALUE = 1; }\n");
            $gateway = new ExecutionGateway($run->root);
            self::assertTrue($gateway->runDeterministicStage('VER-1', 'verify', $run->workspace)->complete());
            file_put_contents($run->root . '/src/Foo.php', (string) file_get_contents($run->workspace . '/src/Foo.php'));
            $this->finishQuietly($run->root, 'VER-1', []);
            $this->finishQuietly($run->root, 'VER-1', ['--reviewed-report-sha256', (string) (new WorkflowReviewReportReader($run->root))->read('VER-1')['sha256'], '--by', 'fixture-reviewer']);
            $this->finishQuietly($run->root, 'VER-1', ['--learning', 'no_durable_learning', '--by', 'fixture-reviewer']);
            self::assertNotNull(ClosedRunRecord::find($run->root, 'VER-1'));

            $calls = ['runDeterministicStage' => static fn (): mixed => $gateway->runDeterministicStage('VER-1', 'verify', $run->workspace)];
            foreach ((new ExecutionPlanStore($run->root))->load('VER-1')->stages as $stage) {
                $calls['prepareStage ' . $stage->id] = static fn (): mixed => $gateway->prepareStage('VER-1', $stage->id);
            }
            $calls['recoverCompletedPipeline'] = static fn (): mixed => $gateway->recoverCompletedPipeline('VER-1', 'sha256:' . str_repeat('b', 64), $run->workspace);
            foreach ($calls as $label => $call) {
                $before = $this->durableFiles($run->root);
                $refused = false;
                try {
                    $call();
                } catch (RuntimeException $exception) {
                    $refused = true;
                    self::assertStringContainsString($label === 'recoverCompletedPipeline' ? 'already recorded its Learning decision' : 'Execution plan is already complete', $exception->getMessage(), $label);
                }
                self::assertTrue($refused, $label);
                self::assertSame($before, $this->durableFiles($run->root), $label . ' writes nothing');
            }
        } finally {
            $run->remove();
        }
    }

    /**
     * Item 4 of #1482 (inventory disagreement 6), unreachable: the close fallback for a missing Session cannot answer from an earlier Run's
     * receipt, because preparing the successor archives the Run directory with it. A forged receipt put back is
     * refused as another Run's, and close writes nothing but the refreshed derived manifest.
     */
    public function testTheCloseReceiptFallbackCannotAnswerFromAnEarlierRunAndAForgedReceiptIsRefused(): void
    {
        $fixture = $this->cell('closed older/approved follow-up');
        $receipts = new RunVerificationReceiptStore($fixture->root);
        $closedRun = (string) $receipts->find(self::TASK)?->runId;
        $forged = (string) file_get_contents($receipts->path(self::TASK));
        $successor = $fixture->prepareRun();
        self::assertNull($receipts->find(self::TASK), 'the earlier Run\'s receipt is archived with its Run directory');

        file_put_contents($receipts->path(self::TASK), $forged);
        self::assertSame($closedRun, (new RunVerificationReceiptStore($fixture->root))->find(self::TASK)?->runId, 'the forged receipt names the closed Run');
        $session = (new ProjectLayout($fixture->root))->sessionsRoot() . '/' . $successor->sessionId;
        self::assertDirectoryExists($session);
        $this->removeDirectory($session);
        $manifest = (new RunManifestStore($fixture->root))->path(self::TASK);
        $before = array_diff_key($fixture->snapshot(), [substr($manifest, strlen($fixture->root) + 1) => true]);

        try {
            (new WorkflowCloseCommand($fixture->root))->close(self::TASK, null, null, static function (string $line): void {
            });
            self::fail('close must refuse a receipt of another Run');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Refusing successful close', $exception->getMessage());
        }
        self::assertContains('verification.run_mismatch', array_column((new RunManifestProjector($fixture->root))->project(self::TASK)->disagreements, 'code'));
        self::assertSame($before, array_diff_key($fixture->snapshot(), [substr($manifest, strlen($fixture->root) + 1) => true]));
    }

    /** @internal for the data providers */
    public function cell(string $cell, bool $dropped = false): LifecycleCellFixture
    {
        $fixture = LifecycleCellFixture::build($cell);
        $this->fixtures[] = $fixture;
        if ($dropped) {
            $fixture->dropCard();
        }

        return $fixture;
    }

    /**
     * Runs the front door's `enter` or `finish` with JSON output; returns the exit code and the decoded payload.
     *
     * @param list<string> $extra
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function frontDoor(LifecycleCellFixture $fixture, string $command, array $extra = []): array
    {
        $cwd = getcwd();
        chdir($fixture->root);
        $level = ob_get_level();
        ob_start();
        try {
            $exit = (new HostFrontDoorApplication($fixture->root))->run($command, [self::TASK, '--details', '--format=json', ...$extra]);
        } finally {
            $output = '';
            while (ob_get_level() > $level) {
                $output = (string) ob_get_clean() . $output;
            }
            if (is_string($cwd)) {
                chdir($cwd);
            }
        }
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload, $command . ' prints a JSON object');

        return [$exit, $payload];
    }

    /**
     * Runs the front door's `enter` or `finish` with text output; returns the exit code and standard output.
     *
     * @param list<string> $extra
     * @return array{0: int, 1: string}
     */
    private function frontDoorText(LifecycleCellFixture $fixture, string $command, array $extra = []): array
    {
        $cwd = getcwd();
        chdir($fixture->root);
        $level = ob_get_level();
        ob_start();
        try {
            $exit = (new HostFrontDoorApplication($fixture->root))->run($command, [self::TASK, ...$extra]);
        } finally {
            $output = '';
            while (ob_get_level() > $level) {
                $output = (string) ob_get_clean() . $output;
            }
            if (is_string($cwd)) {
                chdir($cwd);
            }
        }

        return [$exit, $output];
    }

    /**
     * @param array<string, string> $snapshot
     * @return array<string, string> the snapshot without the derived map index, which `enter` and `finish` may rebuild
     */
    private function withoutDerivedMap(array $snapshot): array
    {
        return array_filter($snapshot, static fn (string $path): bool => !str_starts_with($path, '.agent-loop/map/'), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Runs the front door's finish with JSON output and discards it; returns the exit code.
     *
     * @param list<string> $options
     */
    private function finishQuietly(string $root, string $taskId, array $options): int
    {
        $cwd = getcwd();
        chdir($root);
        $level = ob_get_level();
        ob_start();
        try {
            return (new HostFrontDoorApplication($root))->run('finish', [$taskId, ...$options, '--format=json']);
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            if (is_string($cwd)) {
                chdir($cwd);
            }
        }
    }

    /** @param list<string> $offered */
    private function assertOfferedActions(string $cell, array $offered, bool $dropped): void
    {
        $label = $cell . ($dropped ? ' (card dropped)' : '');
        $fixture = $this->cell($cell, $dropped);
        self::assertSame($offered, $this->ownerOffers($fixture), $label . ': what the owners offer');

        $before = $fixture->snapshot();
        foreach (array_diff(self::ACTIONS, $offered) as $action) {
            [$succeeded, $output] = $this->perform($fixture, $action);
            // A repeated approval of the approved revision records nothing and reports it as already approved.
            $repeat = $action === 'approve' && $fixture->contract()->status === TaskContract::APPROVED;
            self::assertSame($repeat, $succeeded, $label . ': ' . $action . ' is not offered' . "\n" . $output);
            self::assertSame($before, $fixture->snapshot(), $label . ': refused ' . $action . ' writes nothing');
        }
        foreach ($offered as $action) {
            [$succeeded, $output] = $this->perform($this->cell($cell, $dropped), $action);
            self::assertTrue($succeeded, $label . ': offered ' . $action . "\n" . $output);
        }
    }

    /**
     * The actions the owners offer: availableActions(), where a change request needs both rejection and approval,
     * and the Run retirement while TaskValidity sees an open Run.
     *
     * @return list<string>
     */
    private function ownerOffers(LifecycleCellFixture $fixture): array
    {
        $available = (new WorkflowHumanDecisionService($fixture->root))->availableActions(self::TASK);
        $offers = [
            'approve' => $available->allows(WorkflowHumanDecisionProjection::APPROVE_CONTRACT),
            'reject' => $available->allows(WorkflowHumanDecisionProjection::REJECT_CONTRACT),
            'request-changes' => $available->allows(WorkflowHumanDecisionProjection::REJECT_CONTRACT) && $available->allows(WorkflowHumanDecisionProjection::APPROVE_CONTRACT),
            'acknowledge' => $available->allows(WorkflowHumanDecisionProjection::ACKNOWLEDGE_REVIEW),
            'learning' => $available->allows(WorkflowHumanDecisionProjection::RECORD_LEARNING),
            'retire' => $available->allows(WorkflowHumanDecisionProjection::RETIRE_REJECTED_CONTRACT) || TaskValidity::hasOpenRun($fixture->root, self::TASK),
        ];

        return array_keys(array_filter($offers));
    }

    /**
     * Approve, reject, request-changes and retire run through the CLI. Acknowledgement and Learning run through the
     * owner, WorkflowHumanDecisionService, which `finish --reviewed-report-sha256` and `finish --learning` call; the
     * front door would also run validation first.
     *
     * @return array{0: bool, 1: string}
     */
    private function perform(LifecycleCellFixture $fixture, string $action): array
    {
        $revision = (string) $fixture->contract()->revision;
        $argv = match ($action) {
            'approve' => ['workflow', 'approve', self::TASK, '--revision', $revision, '--by', 'lars'],
            'reject' => ['workflow', 'reject', self::TASK, '--revision', $revision, '--by', 'lars', '--reason', 'Not this.'],
            'request-changes' => ['workflow', 'request-changes', self::TASK, '--revision', $revision, '--by', 'lars', '--reason', 'Narrow it.'],
            'retire' => $fixture->contract()->isRetirableRejection()
                ? ['workflow', 'retire', self::TASK, '--revision', $revision, '--status', 'abandoned', '--reason', 'Ends here.', '--by', 'lars']
                : ['workflow', 'retire', self::TASK, '--status', 'abandoned', '--reason', 'Ends here.', '--by', 'lars'],
            default => null,
        };
        if ($argv !== null) {
            [$exit, $output] = $fixture->cli($argv);

            return [$exit === 0, $output];
        }
        $service = new WorkflowHumanDecisionService($fixture->root);
        try {
            $action === 'acknowledge'
                ? $service->acknowledgeReview(self::TASK, $fixture->reviewSha256() ?? 'sha256:' . str_repeat('0', 64), 'lars')
                : $service->recordLearning(self::TASK, 'no_durable_learning', 'lars', 'Nothing reusable.');
        } catch (RuntimeException $exception) {
            // Only the owner's refusal counts as one; any other error fails the test instead of passing as a refusal.
            self::assertSame(self::REFUSALS[$action], $exception->getMessage(), $action);

            return [false, $exception->getMessage()];
        }

        return [true, ''];
    }

    /**
     * A printed command with its placeholders filled, split as a POSIX shell would split it, without `agent-loop`.
     *
     * @return list<string>
     */
    private function filled(string $command): array
    {
        self::assertStringStartsWith('agent-loop ', $command);
        preg_match_all("/(?:[^\\s']+|'[^']*')+/", substr($command, strlen('agent-loop ')), $matches);

        return array_map(
            static fn (string $token): string => self::FILLED[$token] ?? str_replace("'", '', $token),
            $matches[0],
        );
    }

    /** @return array<string, string> */
    private function durableFiles(string $root): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/.agent-loop', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = substr((string) $file, strlen($root) + 1);
            if (!str_starts_with($path, '.agent-loop/map/')) {
                $files[$path] = (string) hash_file('sha256', (string) $file);
            }
        }
        ksort($files);

        return $files;
    }

    private function removeDirectory(string $directory): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() && !$file->isLink() ? rmdir((string) $file) : unlink((string) $file);
        }
        rmdir($directory);
    }
}
