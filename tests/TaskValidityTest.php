<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentKanban\Config\BoardConfig;
use voku\AgentKanban\Domain\ArchiveDisposition;
use voku\AgentKanban\Domain\Card;
use voku\AgentKanban\Domain\CardMove;
use voku\AgentKanban\Domain\Lane;
use voku\AgentKanban\ExternalIssue\ExternalIssueProvider;
use voku\AgentLearning\FindingCreator;
use voku\AgentLearning\RunLearningDecisionStore;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\StageArtifactObservation;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Execution\StageResult;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunRetirementStore;
use voku\AgentLoop\Run\RunVerificationReceiptStore;
use voku\AgentLoop\Tests\Support\LifecycleCellFixture;
use voku\AgentLoop\Tests\Support\ListingOnlyExternalIssueProvider;
use voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture;
use voku\AgentLoop\Tests\Support\RecordingExternalIssueProvider;
use voku\AgentLoop\Workflow\BoardArchiveSettlement;
use voku\AgentLoop\Workflow\BoardCardLinkStore;
use voku\AgentLoop\Workflow\BoardRunSync;
use voku\AgentLoop\Workflow\HostFinishFindingIdAdapter;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\ImplementationSnapshot;
use voku\AgentLoop\Workflow\KanbanLaneSynchronizer;
use voku\AgentLoop\Workflow\ReviewAcknowledgementStore;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\TaskValidity;
use voku\AgentLoop\Workflow\WorkflowDecisionBrief;
use voku\AgentLoop\Workflow\WorkflowDecisionCardFactory;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionProjection;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionProjector;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionService;
use voku\AgentLoop\Workflow\WorkflowLearningRecorder;
use voku\AgentLoop\Workflow\WorkflowLearningRoot;
use voku\AgentSession\SessionStore;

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
        self::assertSame(0, $this->dispatch(['agent-loop', 'map', 'build', '--paths=src', '--backend=structural']), 'map build');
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
            'governed_run_id' => null,
            'contract_revision' => 1,
            'contract_status' => 'approved',
            'resume_command' => null,
            'resume' => null,
            'moved' => null,
        ], $decision['subject']['task_validity']);
        self::assertSame(['restore_card', 'supersede', 'stop'], array_column($decision['card']['choices'], 'id'));
        $giveUp = TaskValidity::giveUpCommands(self::TASK, null, 1, 'approved');
        self::assertCount(3, $giveUp);
        self::assertSame(['agent-loop board card restore ' . self::TASK, $giveUp[0], null], array_column($decision['card']['choices'], 'command'));
        foreach ($giveUp as $command) {
            self::assertStringContainsString($command, $payload['next_action']);
        }
        // The blocker names every command of the sequence; the choice counts the later steps instead of repeating them.
        self::assertStringContainsString('2 more step(s) follow', $decision['card']['choices'][1]['effect']);
        self::assertStringNotContainsString('agent-loop workflow', $decision['card']['choices'][1]['effect']);
        foreach ($giveUp as $command) {
            self::assertStringContainsString($command, implode("\n", $decision['card']['why_now']['changes']));
        }
    }

    public function testWithoutARunTheDecisionStaysInFrontWithOnlyTheRemainingGiveUpSteps(): void
    {
        $this->board(['archive', self::TASK, '--disposition=dropped']);
        $expected = [
            ['approved', 1, 'supersede', 3],
            ['candidate', 2, 'reject', 2],
            ['rejected', 2, 'retire', 1],
        ];
        foreach ($expected as [$status, $revision, $choice, $steps]) {
            [$exit, $payload] = $this->frontDoor('enter');
            self::assertSame(2, $exit, $status);
            self::assertSame('decision_required', $payload['next_action_kind'], $status);
            self::assertSame([TaskValidity::CARD_DROPPED], array_column($payload['blockers'], 'code'), $status);
            $decision = $payload['human_decision'];
            self::assertSame('human_authority', $decision['type'], $status . ': no approval or rejection card for the throwaway revision');
            self::assertSame($status, $decision['subject']['task_validity']['contract_status']);
            self::assertSame($revision, $decision['subject']['task_validity']['contract_revision']);
            self::assertFalse($decision['subject']['task_validity']['governed_run']);
            $remaining = TaskValidity::giveUpCommands(self::TASK, null, $revision, $status);
            self::assertCount($steps, $remaining, $status);
            self::assertSame(['restore_card', $choice, 'stop'], array_column($decision['card']['choices'], 'id'), $status);
            self::assertSame($remaining[0], $decision['card']['choices'][1]['command'], $status);
            foreach ($remaining as $command) {
                self::assertStringContainsString($command, $payload['next_action'], $status);
            }
            self::assertNull((new GovernedRunStore($this->root))->find(self::TASK), $status);

            self::assertSame(0, $this->dispatch($this->filled($remaining[0])), $remaining[0]);
        }

        $manifest = (new RunManifestProjector($this->root))->project(self::TASK);
        self::assertSame('retired', $manifest->state);
        self::assertSame('none', $manifest->nextActionKind);
    }

    public function testTextAndHtmlEnterShowTheTaskValidityCardInsteadOfTheApprovalCardForAThrowawayRevision(): void
    {
        $this->board(['archive', self::TASK, '--disposition=dropped']);
        $supersede = TaskValidity::giveUpCommands(self::TASK, null, 1, 'approved')[0];
        self::assertSame(0, $this->dispatch($this->filled($supersede)), $supersede);

        [, $payload] = $this->frontDoor('enter');
        self::assertSame('human_authority', $payload['human_decision']['type']);
        $title = $payload['human_decision']['card']['title'];

        foreach (['cli', 'html'] as $presentation) {
            file_put_contents(
                $this->root . '/.agent-loop/init.json',
                json_encode(['interaction' => ['decision_presentation' => $presentation]], JSON_THROW_ON_ERROR) . "\n",
            );
            // Default text: the brief of the task-validity decision, not the approval of the throwaway revision.
            [$exit, $output] = $this->textFrontDoor('enter');
            self::assertSame(2, $exit, $presentation . ': ' . $output);
            self::assertStringContainsString("\n" . implode("\n", $payload['human_decision']['brief']['lines']) . "\n", $output, $presentation);
            self::assertStringContainsString("\nDecision: " . $payload['human_decision']['card']['question'], $output, $presentation);
            self::assertStringNotContainsString('Approve Contract', $output, $presentation);
            self::assertStringNotContainsString($title, $output, $presentation . ': the card title is card detail');
            self::assertStringNotContainsString('agent-ui is unavailable', $output, $presentation);

            // --details: the full task-validity card.
            [$exit, $output] = $this->textFrontDoor('enter', '--details');
            self::assertSame(2, $exit, $presentation . ': ' . $output);
            self::assertStringContainsString($title, $output, $presentation);
            self::assertStringNotContainsString('Decision required: Contract approval', $output, $presentation);
            self::assertStringNotContainsString('agent-ui is unavailable', $output, $presentation);
        }
    }

    public function testANewRevisionAfterARetiredRunPreparesNoRunForADroppedCardAndOffersOnlyContractSteps(): void
    {
        $runBefore = $this->retiredRunThenNewApprovedRevision();
        $this->board(['archive', self::TASK, '--disposition=dropped']);

        foreach ([['approved', 2, 'supersede'], ['candidate', 3, 'reject'], ['rejected', 3, 'retire']] as [$status, $revision, $choice]) {
            [$exit, $payload] = $this->frontDoor('enter');
            self::assertSame(2, $exit, $status);
            self::assertFalse($payload['mutation_ready'], $status);
            self::assertNull($payload['run_transition'] ?? null, $status . ': no successor Run is prepared');
            self::assertSame($runBefore, (new GovernedRunStore($this->root))->find(self::TASK)?->runId, $status);
            // The retired Run of revision 1 also disagrees with a candidate revision; the dropped card decides first.
            self::assertContains(TaskValidity::CARD_DROPPED, array_column($payload['blockers'], 'code'), $status);
            self::assertSame('human_authority', $payload['human_decision']['type'], $status);
            $validity = $payload['human_decision']['subject']['task_validity'];
            self::assertSame('card_dropped', $validity['reason'], $status);
            self::assertFalse($validity['governed_run'], $status . ': the retired Run is not offered for retirement again');
            self::assertSame([$status, $revision], [$validity['contract_status'], $validity['contract_revision']]);
            $remaining = TaskValidity::giveUpCommands(self::TASK, null, $revision, $status);
            $choices = array_column($payload['human_decision']['card']['choices'], 'command', 'id');
            self::assertSame($remaining[0], $choices[$choice] ?? null, $status);

            self::assertSame(0, $this->dispatch($this->filled($remaining[0])), $remaining[0]);
        }

        self::assertSame('retired', (new RunManifestProjector($this->root))->project(self::TASK)->state);
        self::assertSame($runBefore, (new GovernedRunStore($this->root))->find(self::TASK)?->runId);
    }

    public function testANewRevisionAfterARetiredRunIsAskedRemotelyBeforeARunIsPrepared(): void
    {
        $runBefore = $this->retiredRunThenNewApprovedRevision();
        $provider = new RecordingExternalIssueProvider(['KAN-9']);

        [$exit, $payload] = $this->frontDoor('enter', [], $provider);

        self::assertSame(2, $exit, json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertSame([TaskValidity::ISSUE_INACTIVE_REMOTELY], array_column($payload['blockers'], 'code'));
        self::assertSame($runBefore, (new GovernedRunStore($this->root))->find(self::TASK)?->runId, 'no successor Run is prepared');
        self::assertFalse($payload['human_decision']['subject']['task_validity']['governed_run']);
        self::assertCount(1, $provider->queries());
    }

    public function testAFollowUpRevisionAfterAClosedRunOffersOnlyContractStepsForADroppedCard(): void
    {
        $closedRunId = $this->closedRunThenFollowUpRevision(new RecordingExternalIssueProvider([self::TASK]));
        $this->board(['archive', self::TASK, '--disposition=dropped']);

        $this->assertGiveUpSequence(TaskValidity::CARD_DROPPED, 'card_dropped', null, 2, $closedRunId);
    }

    public function testAFollowUpRevisionAfterAClosedRunOffersOnlyContractStepsForAnInactiveIssue(): void
    {
        $closedRunId = $this->closedRunThenFollowUpRevision(new RecordingExternalIssueProvider([self::TASK]));

        $this->assertGiveUpSequence(TaskValidity::ISSUE_INACTIVE_REMOTELY, 'issue_inactive_remotely', new RecordingExternalIssueProvider(['KAN-9']), 2, $closedRunId);
    }

    public function testAnOpenRunOfAnEarlierRevisionIsRetiredFirstThenOnlyContractStepsRemain(): void
    {
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        $runId = (new GovernedRunStore($this->root))->find(self::TASK)?->runId;
        self::assertIsString($runId);
        self::assertSame(0, $this->dispatch([
            'agent-loop', 'workflow', 'plan', self::TASK, '--by', 'lars', '--supersede',
            '--file', 'src/Greeter.php', '--goal', 'Greet again.', '--validation', 'php -l src/Greeter.php',
        ]), 'supersede');
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'approve', self::TASK, '--revision', '2', '--by', 'lars']), 'approve 2');
        $this->board(['archive', self::TASK, '--disposition=dropped']);

        [$exit, $payload] = $this->frontDoor('enter');
        self::assertSame(2, $exit);
        self::assertNull($payload['run_transition'] ?? null, 'the open Run of revision 1 is not replaced');
        self::assertSame($runId, (new GovernedRunStore($this->root))->find(self::TASK)?->runId);
        self::assertContains(TaskValidity::CARD_DROPPED, array_column($payload['blockers'], 'code'));
        self::assertTrue($payload['human_decision']['subject']['task_validity']['governed_run']);
        $retire = array_column($payload['human_decision']['card']['choices'], 'command', 'id')['retire_run'] ?? null;
        self::assertSame(TaskValidity::giveUpCommands(self::TASK, $runId, 2, 'approved')[0], $retire);
        self::assertStringContainsString('--run ' . $runId, $retire);
        self::assertSame(0, $this->dispatch($this->filled($retire)), $retire);

        $this->assertGiveUpSequence(TaskValidity::CARD_DROPPED, 'card_dropped', null, 2, $runId);
    }

    public function testATaskIdInAnotherLetterCaseIsCheckedRemotelyAgainstItsCard(): void
    {
        $taskId = $this->lowercaseTask();
        $provider = new RecordingExternalIssueProvider([]);

        [$exit, $payload] = $this->frontDoor('enter', [], $provider, $taskId);

        self::assertSame(2, $exit, json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertFalse($payload['mutation_ready']);
        self::assertSame([TaskValidity::ISSUE_INACTIVE_REMOTELY], array_column($payload['blockers'], 'code'));
        self::assertSame('KAN-77', $payload['human_decision']['subject']['task_validity']['card_id']);
        self::assertNull((new GovernedRunStore($this->root))->find($taskId));

        $provider->activeKeys = ['KAN-77'];
        self::assertTrue($this->frontDoor('enter', [], $provider, $taskId)[1]['mutation_ready']);
    }

    public function testATaskIdInAnotherLetterCasePrintsCommandsThatRunAsPrinted(): void
    {
        $taskId = $this->lowercaseTask();
        self::assertTrue($this->frontDoor('enter', [], null, $taskId)[1]['mutation_ready']);
        $this->board(['archive', 'KAN-77', '--disposition=dropped']);

        [$exit, $payload] = $this->frontDoor('enter', [], null, $taskId);
        self::assertSame(2, $exit);
        $restore = TaskValidity::restoreCommand('KAN-77', '');
        $retire = TaskValidity::giveUpCommands($taskId, (new GovernedRunStore($this->root))->find($taskId)?->runId, 1, 'approved')[0];
        self::assertStringContainsString($restore, $payload['next_action']);
        self::assertStringContainsString($retire, $payload['next_action']);
        self::assertStringNotContainsString('workflow retire KAN-77', $payload['next_action']);
        self::assertSame(['restore_card' => $restore, 'retire_run' => $retire, 'stop' => null], array_column($payload['human_decision']['card']['choices'], 'command', 'id'));

        self::assertSame(0, $this->dispatch($this->filled($restore)), $restore);
        self::assertTrue($this->frontDoor('enter', [], null, $taskId)[1]['mutation_ready'], 'the restored card lets the task continue');

        $this->board(['archive', 'KAN-77', '--disposition=dropped']);
        self::assertSame(2, $this->frontDoor('enter', [], null, $taskId)[0]);
        self::assertSame(0, $this->dispatch($this->filled($retire)), $retire);
        self::assertSame('retired', (new RunManifestProjector($this->root))->project($taskId)->state);
    }

    public function testAnOpenRunWithoutItsIdOffersNoRetirementCommand(): void
    {
        $card = WorkflowDecisionCardFactory::forRoot($this->root)->forDecision('human_authority', self::TASK, 'Board card dropped.', ['task_validity' => [
            'code' => TaskValidity::CARD_DROPPED, 'card_id' => self::TASK, 'reason' => 'card_dropped', 'archive_disposition' => 'dropped',
            'board_selector' => '', 'governed_run' => true, 'governed_run_id' => null, 'contract_revision' => 1, 'contract_status' => 'approved',
        ]])->toArray();

        self::assertSame(['restore_card', 'stop'], array_column($card['choices'], 'id'), 'no placeholder or unbound retire command (#1483)');
        self::assertStringNotContainsString('workflow retire', (string) json_encode($card['choices'], JSON_THROW_ON_ERROR));
        self::assertStringContainsString('Which governed Run is open', implode("\n", $card['unknown']));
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
        self::assertSame(TaskValidity::giveUpCommands(self::TASK, (new GovernedRunStore($this->root))->find(self::TASK)?->runId, 1, 'approved')[0], $choices[1]['command']);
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

    public function testPlanNamesTheMissingCardBeforeAnybodyApproves(): void
    {
        foreach (['KAN-9' => true, 'OTHER-9' => false] as $taskId => $expected) {
            $output = LifecycleCellFixture::cliIn($this->root, ['workflow', 'plan', $taskId, '--by', 'lars', '--file', 'src/Greeter.php', '--goal', 'Greet.', '--validation', 'php -l src/Greeter.php', '--format=json'])[1];
            $plan = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

            self::assertSame($expected, in_array("The board has no card {$taskId}, and enter stops until it has one: agent-loop board card create {$taskId} --title=<title>", $plan['warnings'], true));
        }
    }

    public function testWithoutARunCardsArchivedAsCompletedOrWithoutDispositionRaiseNoQuestion(): void
    {
        foreach ([['--disposition=completed'], []] as $options) {
            $this->board(['archive', self::TASK, ...$options]);

            $manifest = (new RunManifestProjector($this->root))->project(self::TASK);

            self::assertSame('not_linked', $manifest->references['board']['state']);
            self::assertFalse(TaskValidity::blocks($manifest->disagreements));
            self::assertNotSame('decision_required', $manifest->nextActionKind);
            $this->board(['restore', self::TASK]);
        }
    }

    /**
     * #1406: the board wins. A card a named human archived ends the open Run at the next Loop command, without any
     * validation, review or Learning; read-only projections only name finish as the repair.
     *
     * @param list<string> $command the Loop command that settles, with the leading `agent-loop`
     */
    #[DataProvider('settlingCommands')]
    public function testANamedCompletedArchiveEndsTheOpenRunAsBoardCompletedAtTheNextLoopCommand(array $command): void
    {
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        $runId = (new GovernedRunStore($this->root))->find(self::TASK)?->runId;
        self::assertIsString($runId);
        $this->board(['archive', self::TASK, '--disposition=completed', '--by=lars']);

        $manifest = (new RunManifestProjector($this->root))->project(self::TASK);
        self::assertSame('archived_by_human', $manifest->references['board']['state']);
        self::assertSame('completed', $manifest->references['board']['archive_disposition']);
        self::assertSame('lars', $manifest->references['board']['archived_by']);
        self::assertSame([TaskValidity::CARD_ARCHIVED_BY_HUMAN], array_column($manifest->disagreements, 'code'));
        self::assertFalse(TaskValidity::blocks($manifest->disagreements), 'the named human already decided');
        self::assertSame('command', $manifest->nextActionKind);
        self::assertSame('agent-loop finish ' . self::TASK . ' --format=json', $manifest->nextAction);
        self::assertArrayNotHasKey('retirement', (new RunManifestProjector($this->root))->project(self::TASK)->references, 'a projection writes nothing');

        $this->dispatch($command);

        $retirement = (new RunRetirementStore($this->root))->find(self::TASK);
        self::assertNotNull($retirement);
        self::assertSame($runId, $retirement->runId);
        self::assertSame(RunRetirementStore::BOARD_COMPLETED, $retirement->status);
        self::assertSame('lars', $retirement->retiredBy);
        self::assertStringContainsString('archived as completed by lars', $retirement->reason);
        self::assertStringContainsString('verified nothing', $retirement->reason);
        self::assertNull((new RunVerificationReceiptStore($this->root))->find(self::TASK), 'nothing claims verification');
        $manifest = (new RunManifestProjector($this->root))->project(self::TASK);
        self::assertSame('retired', $manifest->state);
        self::assertSame('none', $manifest->nextActionKind);
        self::assertSame(RunRetirementStore::BOARD_COMPLETED, $manifest->references['retirement']['status']);
    }

    /** @return iterable<string, array{list<string>}> */
    public static function settlingCommands(): iterable
    {
        yield 'enter' => [['agent-loop', 'enter', self::TASK, '--format=json']];
        yield 'finish' => [['agent-loop', 'finish', self::TASK, '--format=json']];
    }

    /** #1406: workflow status and pipeline status stay read-only; they project the pending settlement. */
    public function testStatusCommandsOnlyProjectANamedArchiveTheyDoNotSettle(): void
    {
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        $this->board(['archive', self::TASK, '--disposition=completed', '--by=lars']);
        $before = $this->stateSnapshot();

        foreach ([['workflow', 'status'], ['pipeline', 'status']] as $command) {
            [$exit, $stdout] = LifecycleCellFixture::cliIn($this->root, [...$command, self::TASK, '--format=json']);

            self::assertSame($before, $this->stateSnapshot(), implode(' ', $command) . ' is read-only, exit ' . $exit);
            if ($command[0] === 'workflow') {
                self::assertStringContainsString(TaskValidity::CARD_ARCHIVED_BY_HUMAN, (string) $stdout, 'workflow status projects the pending settlement');
            }
        }
        self::assertNull((new RunRetirementStore($this->root))->find(self::TASK), 'nothing settled the archive');
        self::assertSame('agent-loop finish ' . self::TASK . ' --format=json', (new RunManifestProjector($this->root))->project(self::TASK)->nextAction);
    }

    /** A finish --workspace that settles the archive reports the retired Run; it compares no workspace. */
    public function testFinishWithAWorkspaceReportsTheRunTheBoardJustEnded(): void
    {
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        $this->board(['archive', self::TASK, '--disposition=completed', '--by=lars']);

        [$exit, $payload] = $this->frontDoor('finish', ['--workspace', $this->root . '/no-such-worktree']);

        self::assertSame(0, $exit, json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertSame('none', $payload['next_action_kind']);
        self::assertSame(RunRetirementStore::BOARD_COMPLETED, (new RunRetirementStore($this->root))->find(self::TASK)?->status);
    }

    /** A finish --finding that settles the archive records no Learning for the Run the board ended. */
    public function testFinishWithFindingIdsRecordsNoLearningForTheRunTheBoardJustEnded(): void
    {
        $findingId = $this->reviewedRunWithFinding();
        $run = (new GovernedRunStore($this->root))->find(self::TASK);
        self::assertNotNull($run);
        $this->board(['archive', self::TASK, '--disposition=completed', '--by=lars']);

        [$exit, $finish] = $this->frontDoor('finish', ['--finding', $findingId, '--by', 'lars']);

        self::assertSame(0, $exit, json_encode($finish, JSON_THROW_ON_ERROR));
        self::assertSame('none', $finish['next_action_kind']);
        self::assertSame(RunRetirementStore::BOARD_COMPLETED, (new RunRetirementStore($this->root))->find(self::TASK)?->status);
        self::assertNull((new RunLearningDecisionStore(WorkflowLearningRoot::forRun($this->root, $run)))->find($run->runId), 'no Learning decision');
    }

    /** The archiver and the disposition come from one archived card; a `standing:` archiver is nobody. */
    public function testAnArchiveIsReadFromOneSnapshot(): void
    {
        foreach ([
            [['--disposition=dropped', '--by=bob'], ['card_id' => self::TASK, 'disposition' => ArchiveDisposition::DROPPED, 'archived_by' => 'bob']],
            [['--disposition=completed', '--by=standing:ci'], ['card_id' => self::TASK, 'disposition' => ArchiveDisposition::COMPLETED, 'archived_by' => null]],
            [[], ['card_id' => self::TASK, 'disposition' => null, 'archived_by' => null]],
        ] as [$options, $expected]) {
            $this->board(['archive', self::TASK, ...$options]);

            self::assertSame($expected, BoardArchiveSettlement::archive($this->root, self::TASK), implode(' ', $options));
            $this->board(['restore', self::TASK]);
        }
    }

    public function testANamedDroppedArchiveRetiresTheOpenRunAsAbandonedWithoutADecision(): void
    {
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        $this->board(['archive', self::TASK, '--disposition=dropped', '--by=lars']);

        [$exit, $payload] = $this->frontDoor('finish');

        self::assertSame(0, $exit);
        self::assertSame('none', $payload['next_action_kind']);
        self::assertNull($payload['human_decision'] ?? null);
        $retirement = (new RunRetirementStore($this->root))->find(self::TASK);
        self::assertNotNull($retirement);
        self::assertSame('abandoned', $retirement->status);
        self::assertSame('lars', $retirement->retiredBy);
        self::assertStringContainsString('archived as dropped by lars', $retirement->reason);
    }

    public function testANamedArchiveBeforeTheRunExistedEndsTheRunEnterOpens(): void
    {
        $this->board(['archive', self::TASK, '--disposition=completed', '--by=lars']);

        [$exit, $payload] = $this->frontDoor('enter');

        self::assertFalse($payload['mutation_ready'], (string) $exit);
        self::assertSame('none', $payload['next_action_kind']);
        self::assertSame(RunRetirementStore::BOARD_COMPLETED, (new RunRetirementStore($this->root))->find(self::TASK)?->status);
    }

    /**
     * An archive that names no human (or no disposition) while the Run is open is a human decision: Loop ends a
     * Run on the board's word only for a named archive. Every choice is executable as printed.
     */
    public function testAnUnnamedArchiveWithAnOpenRunAsksAHumanWhoCanCloseItAsBoardCompleted(): void
    {
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        $runId = (new GovernedRunStore($this->root))->find(self::TASK)?->runId;
        self::assertIsString($runId);
        foreach ([['--disposition=completed'], ['--by=lars']] as $options) {
            $this->board(['archive', self::TASK, ...$options]);

            [$exit, $payload] = $this->frontDoor('finish');

            self::assertSame(2, $exit, implode(' ', $options));
            self::assertSame('decision_required', $payload['next_action_kind']);
            self::assertSame([TaskValidity::CARD_ARCHIVED_UNATTRIBUTED], array_column($payload['blockers'], 'code'));
            self::assertSame('archived_unattributed', $payload['manifest']['references']['board']['state']);
            self::assertNull((new RunRetirementStore($this->root))->find(self::TASK), 'nothing is settled without a named archive');
            $message = implode("\n", array_column($payload['blockers'], 'message'));
            if ($options === ['--by=lars']) {
                self::assertStringNotContainsString('--status board_completed', $message, 'no disposition, so no board_completed retirement');
            } else {
                self::assertStringContainsString('--status board_completed', $message);
            }
            $this->board(['restore', self::TASK]);
        }

        $this->board(['archive', self::TASK, '--disposition=completed']);
        [, $payload] = $this->frontDoor('finish');
        $choices = array_column($payload['human_decision']['card']['choices'], 'command', 'id');
        self::assertSame(['restore_card', 'close_board_completed', 'retire_run', 'stop'], array_keys($choices));
        self::assertSame('agent-loop board card restore ' . self::TASK, $choices['restore_card']);
        self::assertSame(TaskValidity::boardCompletedCommand(self::TASK, $runId), $choices['close_board_completed']);
        self::assertSame(TaskValidity::retireRunCommand(self::TASK, $runId), $choices['retire_run']);
        self::assertSame('completed', $payload['human_decision']['subject']['task_validity']['archive_disposition']);

        self::assertSame(0, $this->dispatch($this->filled((string) $choices['close_board_completed'])));
        $retirement = (new RunRetirementStore($this->root))->find(self::TASK);
        self::assertSame(RunRetirementStore::BOARD_COMPLETED, $retirement?->status);
        self::assertSame('lars', $retirement->retiredBy);
        self::assertStringStartsWith(self::FILLED['<reason>'], $retirement->reason, 'the human\'s reason is kept');
        self::assertStringEndsWith(BoardArchiveSettlement::UNVERIFIED, $retirement->reason);
        self::assertSame('retired', (new RunManifestProjector($this->root))->project(self::TASK)->state);
    }

    public function testWithAnOpenRunWritersRefuseWhileTheBoardHasEndedTheTask(): void
    {
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        $contract = (new TaskContractStore($this->root))->load(self::TASK);
        $this->board(['archive', self::TASK, '--disposition=completed', '--by=lars']);
        self::assertSame(TaskValidity::CARD_ARCHIVED_BY_HUMAN, TaskValidity::candidateGiveUpCode($this->root, $contract));
        $this->board(['restore', self::TASK]);
        $this->board(['archive', self::TASK, '--disposition=completed']);
        self::assertSame(TaskValidity::CARD_ARCHIVED_UNATTRIBUTED, TaskValidity::candidateGiveUpCode($this->root, $contract));
        $this->board(['restore', self::TASK]);
        $this->board(['archive', self::TASK, '--disposition=dropped', '--by=lars']);
        self::assertSame(TaskValidity::CARD_ARCHIVED_BY_HUMAN, TaskValidity::candidateGiveUpCode($this->root, $contract));
        $this->board(['restore', self::TASK]);
        $this->board(['archive', self::TASK, '--disposition=dropped']);
        self::assertSame(TaskValidity::CARD_DROPPED, TaskValidity::candidateGiveUpCode($this->root, $contract));
    }

    public function testBoardCompletedIsRefusedUnlessTheCardIsArchivedAsCompleted(): void
    {
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        $runId = (string) (new GovernedRunStore($this->root))->find(self::TASK)?->runId;
        $retire = $this->filled(TaskValidity::boardCompletedCommand(self::TASK, $runId));

        self::assertSame(1, $this->dispatch($retire), 'the card is still on its board');
        $this->board(['archive', self::TASK, '--disposition=dropped']);
        self::assertSame(1, $this->dispatch($retire), 'the card was dropped, not completed');
        self::assertNull((new RunRetirementStore($this->root))->find(self::TASK));
    }

    /**
     * #1406 Run -> board: a card that waits while its Run is open, moved there by nobody in particular, is taken back
     * to the active lane by enter and finish. workflow status stays read-only and names enter as the repair.
     */
    public function testAWaitingCardOfAnOpenRunIsMovedToWorkByEnterAndFinishButNotByStatus(): void
    {
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        self::assertSame('DOING', $this->cardLane());
        $this->board(['move', self::TASK, '--to=BLOCKED']);
        $this->board(['move', self::TASK, '--to=READY']);

        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'status', self::TASK, '--format=json']));
        self::assertSame('READY', $this->cardLane(), 'workflow status moves no card');
        $drift = array_values(array_filter(
            (new RunManifestProjector($this->root))->project(self::TASK)->disagreements,
            static fn (array $disagreement): bool => $disagreement['code'] === 'board.ready_with_governed_run',
        ));
        self::assertCount(1, $drift);
        self::assertSame('agent-loop enter ' . self::TASK, $drift[0]['repair_action'] ?? null);

        [, $payload] = $this->frontDoor('finish');

        self::assertSame('DOING', $this->cardLane());
        self::assertSame(KanbanLaneSynchronizer::ACTOR, CardMove::movedBy($this->card()));
        self::assertNotContains(TaskValidity::CARD_PAUSED, array_column($payload['blockers'] ?? [], 'code'));
    }

    /**
     * #1406: the human wins. A card a named human moved out of work while the Run is open pauses the task: no Loop
     * command moves it back, each asks the human, and the printed resume command, run in their name, continues it.
     */
    public function testACardANamedHumanMovedOutOfWorkPausesTheTaskUntilTheyMoveItOn(): void
    {
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        $runId = (new GovernedRunStore($this->root))->find(self::TASK)?->runId;
        self::assertIsString($runId);
        $this->allowDoingBackToReady();
        $this->board(['move', self::TASK, '--to=READY', '--actor=lars']);

        foreach (['finish', 'enter'] as $command) {
            [$exit, $payload] = $this->frontDoor($command);

            self::assertSame(2, $exit, $command);
            self::assertSame('READY', $this->cardLane(), $command . ' moves the paused card nowhere');
            self::assertSame('decision_required', $payload['next_action_kind'], $command);
            self::assertSame([TaskValidity::CARD_PAUSED], array_column($payload['blockers'], 'code'), $command);
        }
        $board = (new RunManifestProjector($this->root))->project(self::TASK)->references['board'];
        self::assertSame('paused', $board['state']);
        self::assertSame('lars', $board['paused_by']);
        self::assertSame('DOING', $board['moved_from']);
        $resume = 'agent-loop board card move ' . self::TASK . ' --to=DOING --actor=<named-human>';
        self::assertSame('card_paused', $payload['human_decision']['subject']['task_validity']['reason']);
        self::assertSame($resume, $payload['human_decision']['subject']['task_validity']['resume_command']);
        // The short text says who moved the card where. The commands stand with their choices, not in it.
        $brief = implode("\n", $payload['human_decision']['brief']['lines']);
        self::assertStringContainsString('lars moved board card ' . self::TASK . ' from DOING to READY while its governed Run is open', $brief);
        self::assertStringNotContainsString('Blockers', $brief);
        self::assertStringNotContainsString($runId, $brief);
        self::assertStringContainsString($runId, $payload['human_decision']['card']['why_now']['changes'][0]);
        $choices = array_column($payload['human_decision']['card']['choices'], 'command', 'id');
        self::assertSame(['restore_card', 'retire_run', 'stop'], array_keys($choices));
        self::assertSame($resume, $choices['restore_card']);
        self::assertSame(TaskValidity::retireRunCommand(self::TASK, $runId), $choices['retire_run']);
        self::assertSame(TaskValidity::CARD_PAUSED, TaskValidity::candidateGiveUpCode($this->root, (new TaskContractStore($this->root))->load(self::TASK)), 'writers refuse');

        self::assertSame(0, $this->dispatch(explode(' ', str_replace('<named-human>', 'lars', $resume))));
        [, $payload] = $this->frontDoor('finish');

        self::assertSame('DOING', $this->cardLane());
        self::assertSame('lars', CardMove::movedBy($this->card()));
        self::assertNotContains(TaskValidity::CARD_PAUSED, array_column($payload['blockers'] ?? [], 'code'));
        self::assertSame($runId, (new GovernedRunStore($this->root))->find(self::TASK)?->runId, 'the task continues its Run');
    }

    /** Only the blocker says that the board needs a change first, so the short text keeps it when no move back exists. */
    public function testTheShortTextOfAPausedTaskKeepsWhatNothingElseSays(): void
    {
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        $path = $this->root . '/.agent-loop/todo/kanban.config.json';
        $config = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        $config['boards']['main']['transitions']['BLOCKED'] = [];
        file_put_contents($path, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        $this->board(['move', self::TASK, '--to=BLOCKED', '--actor=lars']);

        $decision = $this->frontDoor('enter')[1]['human_decision'];

        self::assertSame(['by' => 'lars', 'from' => 'DOING', 'to' => 'BLOCKED'], $decision['subject']['task_validity']['moved']);
        self::assertNull($decision['subject']['task_validity']['resume_command']);
        self::assertStringContainsString('continuing needs the board changed first', preg_replace('/\s+/', ' ', implode("\n", $decision['brief']['lines'])) ?? '');

        // Another blocker beside a pause that is told elsewhere stays, too.
        $subject = $decision['subject'];
        $subject['task_validity']['resume_command'] = 'agent-loop board card move ' . self::TASK . ' --to=DOING --actor=<named-human>';
        $subject['blockers'] = [
            ['code' => 'other.blocker', 'owner' => 'agent-loop', 'message' => 'The index is locked.'],
            ['code' => TaskValidity::CARD_PAUSED, 'owner' => 'agent-loop', 'message' => 'The board paused the task.'],
        ];
        $card = WorkflowDecisionCardFactory::forRoot($this->root)->forDecision('human_authority', self::TASK, 'Board card paused.', $subject);
        $brief = implode("\n", WorkflowDecisionBrief::forCard($card, $subject)['lines']);
        self::assertStringContainsString('The index is locked.', $brief);
        self::assertStringNotContainsString('The board paused the task.', $brief);
    }

    /**
     * The default board lets DOING go to BLOCKED but not back to READY, so BLOCKED is where a human pauses a task
     * there. `workflow status` names the lane, the card revision and the Run a user interface binds its controls to.
     */
    public function testAHumanPausesAndResumesATaskOnTheDefaultBoardFromTheFactsStatusReports(): void
    {
        self::assertSame(['pause' => null, 'abandon' => null], $this->humanActions(), 'a task without a Run');
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        $runId = (new GovernedRunStore($this->root))->find(self::TASK)?->runId;
        $actions = $this->humanActions();
        self::assertSame([
            'pause' => ['card_id' => self::TASK, 'lane' => 'BLOCKED', 'card_revision' => $this->card()->revision->toString(), 'board' => null],
            'abandon' => ['run_id' => $runId],
        ], $actions);

        $this->board(['move', self::TASK, '--to=BLOCKED', '--actor=lars', '--expected-revision=' . $actions['pause']['card_revision']]);
        foreach (['finish', 'enter'] as $command) {
            [$exit, $payload] = $this->frontDoor($command);
            self::assertSame(2, $exit, $command);
            self::assertSame('BLOCKED', $this->cardLane(), $command);
            self::assertSame([TaskValidity::CARD_PAUSED], array_column($payload['blockers'], 'code'), $command);
        }
        self::assertSame(['pause' => null, 'abandon' => ['run_id' => $runId]], $this->humanActions(), 'a paused task');
        $resume = $payload['human_decision']['subject']['task_validity']['resume'];
        self::assertSame(['lane' => 'DOING', 'card_revision' => $this->card()->revision->toString(), 'board' => null], $resume);

        $this->board(['move', self::TASK, '--to=' . $resume['lane'], '--actor=lars', '--expected-revision=' . $resume['card_revision']]);
        [, $payload] = $this->frontDoor('finish');
        self::assertNotContains(TaskValidity::CARD_PAUSED, array_column($payload['blockers'] ?? [], 'code'));
        self::assertSame($runId, (new GovernedRunStore($this->root))->find(self::TASK)?->runId, 'the task continues its Run');

        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'retire', self::TASK, '--run', (string) $runId, '--status', 'abandoned', '--reason', 'not needed', '--by', 'lars']));
        self::assertSame(['pause' => null, 'abandon' => null], $this->humanActions(), 'an abandoned task');
    }

    /** Where the board lets work go back to a waiting lane, that lane pauses the task; one with no way back never does. */
    public function testThePauseLaneIsOneTheBoardLetsTheCardLeaveAgain(): void
    {
        $lanes = ['BACKLOG', 'READY', 'DOING', 'VERIFY', 'BLOCKED'];
        $lane = fn (array $transitions): ?string => KanbanLaneSynchronizer::pauseLane(
            new BoardConfig('KAN', lanes: $lanes, transitions: $transitions),
            $this->card()->withLane(Lane::fromString('DOING')),
        )?->toString();

        self::assertSame('READY', $lane(['DOING' => ['BLOCKED', 'READY'], 'READY' => ['DOING'], 'BLOCKED' => ['DOING']]));
        self::assertSame('BLOCKED', $lane(['DOING' => ['BLOCKED', 'READY'], 'BLOCKED' => ['DOING']]));
        self::assertNull($lane(['DOING' => ['BLOCKED', 'READY']]));
        self::assertNull($lane(['DOING' => ['VERIFY'], 'VERIFY' => ['DOING']]));
        self::assertNull(KanbanLaneSynchronizer::pauseLane(BoardConfig::default('KAN'), $this->card()->withLane(Lane::fromString('READY'))));
    }

    /** agent-kanban refuses a card in a lane whose required fields it lacks, so such a lane never pauses the task. */
    public function testThePauseLaneAcceptsTheCardAsItIs(): void
    {
        $board = new BoardConfig(
            'KAN',
            lanes: ['READY', 'DOING', 'BLOCKED'],
            transitions: ['DOING' => ['READY', 'BLOCKED'], 'READY' => ['DOING'], 'BLOCKED' => ['DOING']],
            requiredFieldsByLane: ['READY' => ['validation']],
        );
        $card = $this->card()->withLane(Lane::fromString('DOING'))->with(validation: '');

        self::assertSame('BLOCKED', KanbanLaneSynchronizer::pauseLane($board, $card)?->toString());
        self::assertSame('READY', KanbanLaneSynchronizer::pauseLane($board, $card->with(validation: 'composer test'))?->toString());
    }

    /**
     * A named human took the card out of work before the Run existed: `enter` prepares the Run, leaves the card where
     * it is and asks, instead of letting the agent work on a card a person blocked.
     */
    public function testACardBlockedOutOfWorkBeforeTheRunPausesTheTaskAtTheFirstEnter(): void
    {
        $this->board(['move', self::TASK, '--to=DOING', '--actor=lars']);
        $this->board(['move', self::TASK, '--to=BLOCKED', '--actor=lars']);

        [$exit, $payload] = $this->frontDoor('enter');

        self::assertSame(2, $exit);
        self::assertFalse($payload['mutation_ready']);
        self::assertSame('BLOCKED', $this->cardLane());
        self::assertSame('decision_required', $payload['next_action_kind']);
        self::assertSame([TaskValidity::CARD_PAUSED], array_column($payload['blockers'], 'code'));
        self::assertSame('DOING', $payload['human_decision']['subject']['task_validity']['resume']['lane'] ?? null);
    }

    /** The open Run can be given up while a later Contract revision waits for its approval; the pause needs an approved one. */
    public function testAbandonStaysPossibleWhileALaterRevisionIsNotApproved(): void
    {
        foreach (['open older/candidate', 'open older/rejected'] as $cell) {
            $fixture = LifecycleCellFixture::build($cell);
            try {
                [, $status] = $fixture->cli(['workflow', 'status', $fixture->contract()->taskId, '--details', '--format=json']);
                $data = json_decode($status, true, 512, JSON_THROW_ON_ERROR);
                self::assertSame(['run_id' => $fixture->run()?->runId], $data['human_actions']['abandon'], $cell);
                self::assertNull($data['human_actions']['pause'], $cell);
            } finally {
                $fixture->remove();
            }
        }
    }

    /** A named move out of BLOCKED or out of a waiting lane takes work forward: it pauses nothing. */
    public function testANamedMoveOutOfBlockedPausesNothing(): void
    {
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        $this->board(['move', self::TASK, '--to=BLOCKED', '--actor=lars']);
        $this->board(['move', self::TASK, '--to=READY', '--actor=lars']);
        self::assertNull(BoardRunSync::pausedBy($this->card()));

        [, $payload] = $this->frontDoor('finish');

        self::assertSame('DOING', $this->cardLane());
        self::assertNotContains(TaskValidity::CARD_PAUSED, array_column($payload['blockers'] ?? [], 'code'));
    }

    public function testAnActiveCardKeepsTodaysBehaviourAndAProviderIsOnlyAskedByEnterAndFinish(): void
    {
        [$exit, $payload] = $this->frontDoor('enter');
        self::assertSame(0, $exit);
        self::assertTrue($payload['mutation_ready']);
        self::assertSame('linked', $payload['manifest']['references']['board']['state']);

        $provider = new RecordingExternalIssueProvider([self::TASK]);
        self::assertTrue($this->frontDoor('enter', [], $provider)[1]['mutation_ready']);
        // A provider that answers status lookups is asked about the card's issue key, not the active query (#1479).
        self::assertSame(['status:' . self::TASK], $provider->queries());

        // Read-only projections never reach the provider: only the host's enter and finish hold it.
        foreach ([['workflow', 'status', self::TASK, '--format=json'], ['workflow', 'manifest', self::TASK, '--format=json'], ['workflow', 'context', self::TASK]] as $argv) {
            $this->dispatch(['agent-loop', ...$argv]);
        }
        (new RunManifestProjector($this->root))->projectMany([self::TASK]);
        $this->frontDoor('finish', [], $provider);
        self::assertSame(['status:' . self::TASK, 'status:' . self::TASK], $provider->queries(), 'only the second front-door command asked again');
    }

    public function testTaskIdsThatAreNoCardIdsAndTasksWithoutABoardAreNotQuestioned(): void
    {
        $this->planAndApprove('OTHER-7', null);
        $manifest = (new RunManifestProjector($this->root))->project('OTHER-7');
        self::assertSame('not_linked', $manifest->references['board']['state']);
        self::assertSame([], $manifest->disagreements);

        $this->removeDirectory($this->root . '/.agent-loop/todo');
        $manifest = (new RunManifestProjector($this->root))->project('OTHER-7');
        self::assertSame('not_configured', $manifest->references['board']['state']);
        self::assertSame([], $manifest->disagreements);
    }

    /**
     * What the task had when it began, what the board shows now, and what enter and finish do.
     *
     * @return iterable<string, array{bool, string, string, string}>
     */
    public static function boardLifecycle(): iterable
    {
        foreach (['before the Run' => false, 'with an open Run' => true] as $when => $openRun) {
            yield 'no board, still no board, ' . $when => [$openRun, 'no_board', 'none', 'continue'];
            yield 'no board, a board created later, ' . $when => [$openRun, 'no_board', 'board', 'continue'];
            yield 'card linked, card still there, ' . $when => [$openRun, 'linked', 'card', 'continue'];
            yield 'card linked, card deleted, ' . $when => [$openRun, 'linked', 'board', 'ask'];
            yield 'card linked, board not configured, ' . $when => [$openRun, 'linked', 'none', 'refuse'];
            yield 'card linked, board of another project only, ' . $when => [$openRun, 'linked', 'other_board', 'refuse'];
            yield 'card linked, board cannot be read, ' . $when => [$openRun, 'linked', 'broken', 'refuse'];
            yield 'no board, a board that cannot be read, ' . $when => [$openRun, 'no_board', 'broken', 'refuse'];
        }
    }

    #[DataProvider('boardLifecycle')]
    public function testTheBoardATaskBeganWithDecidesWhatAMissingCardMeans(bool $openRun, string $began, string $now, string $expected): void
    {
        $task = self::TASK;
        if ($began === 'no_board') {
            $task = 'KAN-5';
            $this->planWithoutABoard($task);
        }
        self::assertSame($began, $this->boardLink($task));
        if ($openRun) {
            self::assertTrue($this->frontDoor('enter', [], null, $task)[1]['mutation_ready']);
            $this->writeImplementation('Hello ', '!');
        }
        $config = $this->root . '/.agent-loop/todo/kanban.config.json';
        if ($began === 'no_board' && $now !== 'none') {
            $this->bringTheBoardBack();
        } elseif ($began === 'linked' && $now === 'none') {
            rename($this->root . '/.agent-loop/todo', $this->root . '/todo-away');
        } elseif ($began === 'linked' && $now === 'board') {
            unlink($this->cardPath());
        }
        if ($now === 'broken') {
            file_put_contents($config, '{');
        } elseif ($now === 'other_board') {
            file_put_contents($config, str_replace('"KAN"', '"ELSE"', (string) file_get_contents($config)));
        }
        $cards = glob($this->root . '/.agent-loop/todo/cards/*');
        $contract = (string) file_get_contents((new TaskContractStore($this->root))->path($task));
        $before = $this->stateSnapshot();

        // The projection says it, and reading writes nothing.
        $codes = array_column((new RunManifestProjector($this->root))->project($task)->disagreements, 'code');
        self::assertSame(['continue' => [], 'ask' => [TaskValidity::CARD_MISSING], 'refuse' => [TaskValidity::BOARD_UNREADABLE]][$expected], $codes);
        self::assertSame($before, $this->stateSnapshot());

        // Every writer asks the same guard.
        $refusal = null;
        try {
            TaskValidity::assertStillWanted($this->root, (new TaskContractStore($this->root))->load($task), 'Writer');
        } catch (RuntimeException $exception) {
            $refusal = $exception->getMessage();
        }
        if ($expected === 'continue') {
            self::assertNull($refusal);
        } else {
            self::assertStringContainsString($expected === 'ask' ? TaskValidity::CARD_MISSING : TaskValidity::BOARD_UNREADABLE, (string) $refusal);
        }

        foreach ($openRun ? ['finish', 'enter'] : ['enter'] as $command) {
            [, $payload] = $this->frontDoor($command, [], null, $task);
            $blockers = array_column($payload['blockers'] ?? [], 'code');
            if ($expected === 'continue') {
                self::assertNotContains(TaskValidity::CARD_MISSING, $blockers, $command);
                self::assertNotContains(TaskValidity::BOARD_UNREADABLE, $blockers, $command);
            } else {
                self::assertFalse($payload['mutation_ready'] ?? $payload['complete'] ?? false, $command);
                self::assertNull((new RunVerificationReceiptStore($this->root))->find($task), $command);
            }
            if ($expected === 'ask') {
                self::assertSame('decision_required', $payload['next_action_kind'], $command);
                self::assertSame([TaskValidity::CARD_MISSING], $blockers, $command);
            }
        }
        self::assertSame($expected === 'continue' || $openRun, (new GovernedRunStore($this->root))->find($task) !== null, 'a refused enter prepares no Run');
        self::assertSame($contract, file_get_contents((new TaskContractStore($this->root))->path($task)), 'the approved Contract keeps its bytes');
        self::assertSame($cards, glob($this->root . '/.agent-loop/todo/cards/*'), 'no card is created');
        self::assertSame($began, $this->boardLink($task));
    }

    public function testATaskThatBeganWithoutABoardClosesOnTheBoardCreatedLaterAndGetsNoCard(): void
    {
        $this->planWithoutABoard('KAN-5');
        self::assertTrue($this->frontDoor('enter', [], null, 'KAN-5')[1]['mutation_ready']);
        $this->writeImplementation('Hello ', '!');
        $this->bringTheBoardBack();
        $cards = glob($this->root . '/.agent-loop/todo/{cards,archive,side}/*', GLOB_BRACE);

        $this->frontDoor('finish', [], null, 'KAN-5');
        $this->frontDoor('finish', ['--reviewed-report-sha256', $this->reviewSha256('KAN-5'), '--by', 'lars'], null, 'KAN-5');
        [, $closed] = $this->frontDoor('finish', ['--learning', 'no_durable_learning', '--learning-reason', 'none', '--by', 'lars'], null, 'KAN-5');

        self::assertTrue($closed['complete'], json_encode($closed, JSON_THROW_ON_ERROR));
        self::assertSame($cards, glob($this->root . '/.agent-loop/todo/{cards,archive,side}/*', GLOB_BRACE));
    }

    public function testABoardCreatedLaterReplacesNoApproval(): void
    {
        $this->planWithoutABoard('KAN-5', approve: false);
        $this->bringTheBoardBack();

        [, $payload] = $this->frontDoor('enter', [], null, 'KAN-5');
        self::assertFalse($payload['mutation_ready']);
        self::assertSame('decision_required', $payload['next_action_kind']);
        self::assertSame('contract_approval', $payload['human_decision']['type']);
        self::assertNull((new GovernedRunStore($this->root))->find('KAN-5'));
    }

    public function testOnceACardWithTheTaskIdWasSeenItsDeletionIsAHumanDecision(): void
    {
        $this->planWithoutABoard('KAN-5');
        self::assertTrue($this->frontDoor('enter', [], null, 'KAN-5')[1]['mutation_ready']);
        $this->bringTheBoardBack();
        $card = $this->root . '/.agent-loop/todo/cards/KAN-5.md';
        file_put_contents($card, str_replace(self::TASK, 'KAN-5', (string) file_get_contents($this->cardPath())));
        self::assertTrue($this->frontDoor('enter', [], null, 'KAN-5')[1]['mutation_ready']);
        self::assertSame('linked', $this->boardLink('KAN-5'));
        unlink($card);

        [$exit, $payload] = $this->frontDoor('enter', [], null, 'KAN-5');
        self::assertSame(2, $exit);
        self::assertSame([TaskValidity::CARD_MISSING], array_column($payload['blockers'], 'code'));
        // A later revision does not forget the card, also while there is no board.
        rename($this->root . '/.agent-loop/todo', $this->root . '/todo-away');
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'plan', 'KAN-5', '--by', 'lars', '--supersede', '--file', 'src/Greeter.php', '--goal', 'Greet.', '--validation', 'php -l src/Greeter.php']));
        self::assertSame('linked', $this->boardLink('KAN-5'));
    }

    /** @return iterable<string, array{?string, string}> */
    public static function doubtfulBoardLinks(): iterable
    {
        yield 'a task of an older version' => [null, TaskValidity::CARD_MISSING];
        yield 'a damaged record' => ['{', TaskValidity::BOARD_UNREADABLE];
        yield 'an unknown state' => ['{"schema_version":"1.0","task_id":"KAN-5","state":"other"}', TaskValidity::BOARD_UNREADABLE];
        yield 'the record of another task' => ['{"schema_version":"1.0","task_id":"KAN-6","state":"no_board"}', TaskValidity::BOARD_UNREADABLE];
    }

    #[DataProvider('doubtfulBoardLinks')]
    public function testWithoutAValidRecordAMissingCardIsNeverPassedOver(?string $record, string $code): void
    {
        $this->planWithoutABoard('KAN-5');
        $path = $this->root . '/.agent-loop/contracts/KAN-5/board-link.json';
        $record === null ? unlink($path) : file_put_contents($path, $record);
        $this->bringTheBoardBack();

        [, $payload] = $this->frontDoor('enter', [], null, 'KAN-5');
        self::assertFalse($payload['mutation_ready']);
        self::assertSame([$code], array_column($payload['blockers'], 'code'));
        self::assertNull((new GovernedRunStore($this->root))->find('KAN-5'));
    }

    public function testATaskWhoseBoardIsGoneContinuesOnceTheBoardIsBackOrCanBeGivenUp(): void
    {
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        rename($this->root . '/.agent-loop/todo', $this->root . '/todo-away');
        [, $payload] = $this->frontDoor('enter');
        self::assertSame([TaskValidity::BOARD_UNREADABLE], array_column($payload['blockers'], 'code'));
        self::assertStringContainsString('is not configured any more', $payload['next_action']);
        rename($this->root . '/todo-away', $this->root . '/.agent-loop/todo');
        self::assertSame(0, $this->frontDoor('enter')[0]);

        rename($this->root . '/.agent-loop/todo', $this->root . '/todo-away');
        $run = (new GovernedRunStore($this->root))->find(self::TASK);
        self::assertNotNull($run);
        self::assertSame(0, $this->dispatch($this->filled(TaskValidity::retireRunCommand(self::TASK, $run->runId))));
        self::assertSame([], (new RunManifestProjector($this->root))->project(self::TASK)->disagreements);
    }

    public function testAClosedTaskStaysCompleteWhenItsBoardIsGone(): void
    {
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        $this->writeImplementation('Hello ', '!');
        $this->frontDoor('finish');
        $this->frontDoor('finish', ['--reviewed-report-sha256', $this->reviewSha256(), '--by', 'lars']);
        self::assertTrue($this->frontDoor('finish', ['--learning', 'no_durable_learning', '--learning-reason', 'none', '--by', 'lars'])[1]['complete']);
        rename($this->root . '/.agent-loop/todo', $this->root . '/todo-away');

        foreach (['the record names the card' => null, 'the record is damaged' => '{'] as $label => $record) {
            if ($record !== null) {
                file_put_contents($this->root . '/.agent-loop/contracts/' . self::TASK . '/board-link.json', $record);
            }
            $manifest = (new RunManifestProjector($this->root))->project(self::TASK);
            self::assertSame('complete', $manifest->state, $label);
            self::assertSame([], $manifest->disagreements, $label);
        }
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

    /**
     * #1483: task validity is enforced by every Loop-owned writer itself, not by the commands in front of it. Each
     * writer is called directly, as a new entry point would call it, and so are the two CLI side entries that wrote
     * while the card was dropped (`workflow learn`, `workflow close --accept-risk`). Each refuses and writes nothing.
     */
    public function testEveryLoopOwnedWriterRefusesWhileTheCardIsDroppedAndWritesNothing(): void
    {
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        $this->writeImplementation('Hello ', '!');
        $this->frontDoor('finish');
        $reviewSha256 = $this->reviewSha256();
        $this->frontDoor('finish', ['--reviewed-report-sha256', $reviewSha256, '--by', 'lars']);
        self::assertNotNull((new ReviewAcknowledgementStore($this->root))->find(self::TASK), 'positive control: the acknowledgement is written while the card is wanted');
        $this->board(['archive', self::TASK, '--disposition=dropped']);

        $contract = (new TaskContractStore($this->root))->load(self::TASK);
        $runs = new GovernedRunStore($this->root);
        $run = $runs->find(self::TASK);
        self::assertNotNull($run);
        $session = (new SessionStore())->load($this->root . '/.agent-loop/sessions', $run->sessionId);
        $implementation = ImplementationSnapshot::capture($this->root, $contract);
        $before = $this->stateSnapshot();

        $writers = [
            'review acknowledgement' => fn () => (new ReviewAcknowledgementStore($this->root))->record($run, $contract, $implementation, $reviewSha256, 'lars'),
            'Learning decision' => fn () => (new WorkflowLearningRecorder($this->root))->record($run, $contract, $session, 'no_durable_learning', 'lars', 'none'),
            'verification receipt' => fn () => (new RunVerificationReceiptStore($this->root))->record($run, $contract, $session, $implementation->digest, 'accepted_risk', []),
            'Run preparation check' => static fn () => $runs->assertMayPrepare($contract),
            'Run preparation' => fn () => $runs->prepare($contract, $session, $this->root . '/.agent-loop/learning'),
        ];
        foreach ($writers as $label => $write) {
            $refused = null;
            try {
                $write();
            } catch (RuntimeException $exception) {
                $refused = $exception->getMessage();
            }
            self::assertIsString($refused, $label . ' must refuse while the board no longer wants the task');
            self::assertStringContainsString('(' . TaskValidity::CARD_DROPPED . ')', $refused, $label);
            self::assertSame($before, $this->stateSnapshot(), $label . ' wrote nothing');
        }

        [$learnExit, $learnOutput] = LifecycleCellFixture::cliIn($this->root, ['workflow', 'learn', self::TASK, '--status', 'no_durable_learning', '--reason', 'none', '--by', 'lars']);
        self::assertSame(1, $learnExit, $learnOutput);
        self::assertSame($before, $this->stateSnapshot(), 'workflow learn wrote nothing');
        self::assertNull((new RunLearningDecisionStore(WorkflowLearningRoot::forRun($this->root, $run)))->find($run->runId));

        [$closeExit, $closeOutput] = LifecycleCellFixture::cliIn($this->root, ['workflow', 'close', self::TASK, '--status', 'done', '--accept-risk', 'Ship it anyway.', '--accept-risk-by', 'lars']);
        self::assertNotSame(0, $closeExit, $closeOutput);
        self::assertSame($before, $this->stateSnapshot(), 'an accepted-risk close wrote nothing');
        self::assertNull((new RunVerificationReceiptStore($this->root))->find(self::TASK));

        // Giving the task up stays legal, and a restored card lets the same writer record again.
        $this->board(['restore', self::TASK]);
        self::assertSame('lars', (new ReviewAcknowledgementStore($this->root))->record($run, $contract, $implementation, $reviewSha256, 'lars')->acknowledgedBy);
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

        // A missing execution plan is restored only once the task may go on again (#1868).
        $plan = (new ExecutionPlanStore($this->root))->path(self::TASK);
        self::assertTrue(unlink($plan));
        [, $blocked] = $this->frontDoor('enter', [], $provider);
        self::assertFalse($blocked['mutation_ready']);
        self::assertSame([TaskValidity::ISSUE_INACTIVE_REMOTELY], array_column($blocked['blockers'], 'code'));
        self::assertFileDoesNotExist($plan);

        $provider->activeKeys = [self::TASK];
        self::assertTrue($this->frontDoor('enter', [], $provider)[1]['mutation_ready']);
        self::assertFileExists($plan);
    }

    public function testAnIssueAbsentFromAListingOnlyProvidersQueryIsUnknownAndBlocksNothing(): void
    {
        $provider = new ListingOnlyExternalIssueProvider(['KAN-9']);

        [$exit, $payload] = $this->frontDoor('enter', [], $provider);
        self::assertSame(0, $exit, json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertTrue($payload['mutation_ready'], 'a filtered or paged query that omits the issue is not closure');
        self::assertSame([], array_column($payload['blockers'] ?? [], 'code'));

        $this->writeImplementation('Hello ', '!');
        [, $finish] = $this->frontDoor('finish', [], $provider);
        self::assertNotContains(TaskValidity::ISSUE_INACTIVE_REMOTELY, array_column($finish['blockers'] ?? [], 'code'));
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

    public function testWithoutARunEachPrintedGiveUpCommandKeepsTheInactiveIssueDecisionInFront(): void
    {
        $this->assertGiveUpSequence(TaskValidity::ISSUE_INACTIVE_REMOTELY, 'issue_inactive_remotely', new RecordingExternalIssueProvider(['KAN-9']));
    }

    public function testWithoutARunEachPrintedGiveUpCommandKeepsTheProviderFailureDecisionInFront(): void
    {
        $this->assertGiveUpSequence(TaskValidity::ISSUE_PROVIDER_FAILED, 'issue_provider_failed', new RecordingExternalIssueProvider([self::TASK], true));
    }

    public function testPipelineStageSubmitAndRunDoNotAdvanceWhileTheCardIsDropped(): void
    {
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        $this->writeImplementation('Hello ', '!');
        $this->board(['archive', self::TASK, '--disposition=dropped']);
        $before = $this->stateSnapshot();

        foreach ([
            ['stage', self::TASK, '--format=json'],
            ['submit', self::TASK, '--outcome', 'completed', '--summary', 'done', '--format=json'],
            ['run', self::TASK, '--workspace', $this->root, '--format=json'],
            [self::TASK, '--format=json'],
        ] as $arguments) {
            [$exit, $payload] = $this->pipeline($arguments);
            $label = implode(' ', $arguments);
            self::assertSame(2, $exit, $label);
            self::assertSame('decision_required', $payload['status'], $label);
            self::assertSame('decision_required', $payload['next_action_kind'], $label);
            self::assertStringContainsString('disposition `dropped`', $payload['next_action'], $label);
            self::assertSame('card_dropped', $payload['human_decision']['subject']['task_validity']['reason'] ?? null, $label);
        }
        self::assertSame($before, $this->stateSnapshot(), 'no stage was handed out, accepted or run');

        [$statusExit] = $this->pipeline(['status', self::TASK, '--format=json']);
        self::assertSame(0, $statusExit, 'pipeline status stays a read-only view');
    }

    /**
     * #1483: the pipeline command refuses before it calls the gateway, but an embedding host such as a runner calls
     * the gateway directly. Its writing methods check the card themselves, before the plan or state is prepared.
     */
    public function testTheExecutionGatewayWritesNoStageStateWhileTheCardIsDropped(): void
    {
        // A profile with stages needs an exact Git base.
        $git = fn (string $arguments): mixed => exec('git -C ' . escapeshellarg($this->root) . ' ' . $arguments . ' 2>&1');
        $git('init -b main');
        $git('config user.name "Test"');
        $git('config user.email "test@example.com"');
        $git('add src');
        $git('commit -m "Initial commit"');
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'execution-profile', self::TASK, '--profile', 'surgical', '--by', 'lars']));
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        $this->writeImplementation('Hello ', '!');
        $gateway = new ExecutionGateway($this->root);
        $stageId = $gateway->projection(self::TASK)->currentStageId;
        self::assertIsString($stageId);
        $bundle = $gateway->prepareStage(self::TASK, $stageId);
        $this->board(['archive', self::TASK, '--disposition=dropped']);
        $before = $this->stateSnapshot();

        $writers = [
            'prepareStage' => static fn () => $gateway->prepareStage(self::TASK, $stageId),
            'prepareStageForSubmission' => static fn () => $gateway->prepareStageForSubmission(self::TASK, $stageId),
            'runDeterministicStage' => fn () => $gateway->runDeterministicStage(self::TASK, 'verify', $this->root),
            'submitStageResult' => static fn () => $gateway->submitStageResult(new StageResult(
                'submission:dropped-card',
                $bundle->taskId,
                $bundle->runId,
                $bundle->contractRevision,
                $bundle->executionPlanDigest,
                $bundle->stageId,
                $bundle->attempt,
                StageOutcome::COMPLETED,
                $bundle->candidateRevision,
                [],
                [],
                'done',
            )),
            'recordObservedCandidate' => static fn () => $gateway->recordObservedCandidate($bundle, 'sha256:' . str_repeat('a', 64)),
            'recordStageArtifact' => static fn () => $gateway->recordStageArtifact(new StageArtifactObservation(
                $bundle->taskId,
                $bundle->runId,
                $bundle->contractRevision,
                $bundle->executionPlanDigest,
                $bundle->stageId,
                $bundle->attempt,
                $bundle->candidateRevision,
                'workspace-file:src/Greeter.php',
                'sha256:' . str_repeat('0', 64),
            )),
            'resolveAttention' => static fn () => $gateway->resolveAttention(self::TASK, 'attention-1'),
        ];
        foreach ($writers as $label => $write) {
            $refused = null;
            try {
                $write();
            } catch (RuntimeException $exception) {
                $refused = $exception->getMessage();
            }
            self::assertIsString($refused, $label . ' must refuse while the board no longer wants the task');
            self::assertStringContainsString('(' . TaskValidity::CARD_DROPPED . ')', $refused, $label);
            self::assertSame($before, $this->stateSnapshot(), $label . ' wrote nothing');
        }

        // Read projections stay available to give the task up, and a restored card lets the stage be handed out again.
        self::assertSame($stageId, $gateway->projection(self::TASK)->currentStageId);
        $this->board(['restore', self::TASK]);
        self::assertSame($stageId, $gateway->prepareStage(self::TASK, $stageId)->stageId);
    }

    /**
     * #1483: the entry check has passed once a declared validation command runs. A card dropped meanwhile records no
     * validation evidence and no stage outcome; the stage stays where it was.
     */
    public function testACardDroppedWhileTheGatewayValidatesRecordsNoEvidenceAndNoOutcome(): void
    {
        $taskId = 'KAN-82';
        file_put_contents($this->root . '/.agent-loop/todo/cards/' . $taskId . '.md', '# ' . $taskId . ": Validate\n\n- **Ticket:** " . $taskId
            . "\n- **Lane:** READY\n- **Status:** Selected\n\n## Agent Task Brief\n\nFix the greeting.\n");
        $this->dropCardScript($taskId);
        $git = fn (string $arguments): mixed => exec('git -C ' . escapeshellarg($this->root) . ' ' . $arguments . ' 2>&1');
        $git('init -b main');
        $git('config user.name "Test"');
        $git('config user.email "test@example.com"');
        $git('add src drop-card.php');
        $git('commit -m "Initial commit"');
        foreach ([
            ['workflow', 'plan', $taskId, '--by', 'lars', '--file', 'src/Greeter.php', '--goal', 'Fix the greeting.', '--validation', 'php drop-card.php'],
            ['workflow', 'approve', $taskId, '--revision', '1', '--by', 'lars'],
            ['workflow', 'execution-profile', $taskId, '--profile', 'surgical', '--by', 'lars'],
        ] as $arguments) {
            self::assertSame(0, $this->dispatch(['agent-loop', ...$arguments]), implode(' ', $arguments));
        }
        self::assertTrue($this->frontDoor('enter', [], null, $taskId)[1]['mutation_ready']);
        $this->writeImplementation('Hello ', '!');
        foreach (['investigate', 'build'] as $stage) {
            [$exit, $payload] = $this->pipeline(['submit', $taskId, '--outcome', 'completed', '--summary', $stage . ' done', '--context-id', 'ctx:' . $stage, '--workspace', $this->root, '--format=json']);
            self::assertSame(0, $exit, $stage . ': ' . json_encode($payload, JSON_THROW_ON_ERROR));
        }
        $gateway = new ExecutionGateway($this->root);
        $before = $gateway->projection($taskId);
        self::assertSame('pre-review-validation', $before->currentStageId);
        $evidence = glob($this->root . '/.agent-loop/runs/' . $taskId . '/execution-evidence/*.json') ?: [];

        $refused = null;
        try {
            $gateway->runDeterministicStage($taskId, 'pre-review-validation', $this->root);
        } catch (RuntimeException $exception) {
            $refused = $exception->getMessage();
        }

        self::assertFileExists($this->root . '/.agent-loop/todo/archive/' . $taskId . '.md', 'validation dropped the card');
        self::assertIsString($refused, 'the stage must not be accepted once the card is dropped');
        self::assertStringContainsString('(' . TaskValidity::CARD_DROPPED . ')', $refused);
        self::assertSame($evidence, glob($this->root . '/.agent-loop/runs/' . $taskId . '/execution-evidence/*.json') ?: [], 'no validation evidence is recorded');
        $after = $gateway->projection($taskId);
        self::assertSame('pre-review-validation', $after->currentStageId);
        self::assertSame($before->currentAttempt, $after->currentAttempt);
    }

    public function testTheTextPipelineRefusalGoesToStderrLikeTheOtherPipelineFailures(): void
    {
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        $this->board(['archive', self::TASK, '--disposition=dropped']);

        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', 'pipeline', 'stage', self::TASK],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame(2, proc_close($process), $stdout . $stderr);
        self::assertSame('', $stdout);
        self::assertStringContainsString('[FAIL] pipeline stage: the task waits for a human task-validity decision', $stderr);
        self::assertStringContainsString('Decision required: ', $stderr);
    }

    public function testOnceTheRunIsReadyToCloseTheRemoteCheckNoLongerBlocksFinish(): void
    {
        $provider = new RecordingExternalIssueProvider([self::TASK]);
        self::assertTrue($this->frontDoor('enter', [], $provider)[1]['mutation_ready']);
        $this->writeImplementation('Hello ', '!');
        $this->frontDoor('finish', [], $provider);
        $this->frontDoor('finish', ['--reviewed-report-sha256', $this->reviewSha256(), '--by', 'lars'], $provider);
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'learn', self::TASK, '--by', 'lars', '--status', 'no_durable_learning']), 'learn');
        self::assertSame('ready_to_close', (new RunManifestProjector($this->root))->project(self::TASK)->state);
        $asked = count($provider->queries());

        // The delivering merge closed the issue: it is no longer active remotely, and the provider is not asked.
        $provider->activeKeys = [];
        [$exit, $finish] = $this->frontDoor('finish', [], $provider);

        self::assertSame(0, $exit, json_encode($finish, JSON_THROW_ON_ERROR));
        self::assertTrue($finish['complete']);
        self::assertCount($asked, $provider->queries(), 'a Run ready to close is not checked remotely');
    }

    /** @return iterable<string, array{string, int, string}> what stops the task, the exit code and why nothing is recorded */
    public static function statesInWhichFinishRecordsNoAnswer(): iterable
    {
        $first = 'Another step comes first. Give the answer again after it if it still applies.';
        yield 'the card was dropped' => ['dropped', 2, $first];
        yield 'the next revision is not approved' => ['superseded', 2, $first];
        yield 'the Run is retired' => ['retired', 0, 'The Run is already retired.'];
        yield 'the Run is closed' => ['closed', 0, 'The Run is already closed.'];
    }

    /** An answer that `finish` cannot record is named and refused; it was dropped without a word and reported as accepted. */
    #[DataProvider('statesInWhichFinishRecordsNoAnswer')]
    public function testFinishSaysWhichAnswerItDidNotRecord(string $state, int $expectedExit, string $reason): void
    {
        $finding = $this->reviewedRunWithFinding();
        $review = $this->reviewSha256();
        match ($state) {
            'dropped' => $this->board(['archive', self::TASK, '--disposition=dropped']),
            'superseded' => $this->supersedeWithoutApproval(),
            'retired' => $this->board(['archive', self::TASK, '--disposition=completed', '--by=lars']),
            default => self::assertTrue($this->frontDoor('finish', ['--learning', 'no_durable_learning', '--by', 'lars'])[1]['complete']),
        };
        self::assertSame('accepted', $this->frontDoor('finish')[1]['mutation_status'], 'without an answer nothing is refused');
        $before = $this->stateSnapshot();

        foreach ([
            'your review acknowledgement, your Learning decision' => ['--reviewed-report-sha256', $review, '--learning', 'follow_up_required', '--follow-up-ref', 'GH-1', '--by', 'someone'],
            'your Learning decision' => ['--learning', 'no_durable_learning', '--learning-reason', 'Another reason.', '--by', 'lars'],
            // Before a new revision is approved, Recall itself takes or refuses the draft.
            ...($state === 'superseded' ? [] : ['your Recall outcomes' => ['--recall-outcome-draft', 'composer.json', '--by', 'lars', '--commit', 'HEAD']]),
            ...(in_array($state, ['dropped', 'retired'], true) ? ['your Learning decision, your Recall outcomes' => ['--finding', $finding, '--recall-outcome-draft', 'composer.json', '--by', 'lars', '--commit', 'HEAD']] : []),
            // In the other states finish --finding was refused already, with the message of the owner.
            ...(in_array($state, ['dropped', 'retired'], true) ? ['your Learning decision ' => ['--finding', $finding, '--by', 'lars']] : []),
        ] as $answers => $arguments) {
            [$exit, $finish] = $this->frontDoor('finish', $arguments);
            $message = 'Not recorded: ' . trim($answers) . '. ' . $reason;
            self::assertSame(
                [$expectedExit, 'refused', ['code' => 'finish.answer_not_recorded', 'owner' => 'agent-loop', 'message' => $message]],
                [$exit, $finish['mutation_status'], $finish['error'] ?? null],
            );
            self::assertStringContainsString($message . "\n", $this->textFrontDoor('finish', ...$arguments)[1]);
        }
        self::assertSame($before, $this->stateSnapshot());
    }

    /** @return iterable<string, array{list<string>}> */
    public static function learningAnswers(): iterable
    {
        yield 'no lesson' => [['--learning', 'no_durable_learning']];
        yield 'a new Finding' => [[
            '--finding-observation', ' The greeting had no end. ', '--finding-hypothesis', 'Nobody added it.',
            '--finding-conclusion', 'The greeting needs an end.', '--finding-confidence', 'high', '--finding-sensitivity', 'public',
        ]];
    }

    /**
     * The same answer again is recorded already, so `finish` refuses nothing, also when another question came up since.
     *
     * @param list<string> $learning
     */
    #[DataProvider('learningAnswers')]
    public function testFinishDoesNotRefuseAnAnswerThatIsRecordedAlready(array $learning): void
    {
        $this->reviewedRunWithFinding();
        $answer = ['--reviewed-report-sha256', $this->reviewSha256(), '--by', 'lars', ...$learning];
        foreach (['closes the Run', 'again'] as $call) {
            [$exit, $finish] = $this->frontDoor('finish', $answer);
            self::assertSame([0, true, 'accepted'], [$exit, $finish['complete'], $finish['mutation_status']], $call . json_encode($finish, JSON_THROW_ON_ERROR));
            self::assertArrayNotHasKey('error', $finish);
        }

        $this->supersedeWithoutApproval();
        [$exit, $finish] = $this->frontDoor('finish', $answer);
        self::assertSame([2, 'accepted'], [$exit, $finish['mutation_status']], json_encode($finish, JSON_THROW_ON_ERROR));
    }

    /** `finish --finding` stops at an acknowledgement in the same call that was not recorded, and records nothing. */
    public function testFindingFinishDoesNotLoseTheAcknowledgementOfTheSameCall(): void
    {
        $finding = $this->reviewedRunWithFinding();
        $review = ['--reviewed-report-sha256', $this->reviewSha256()];
        $other = [...$review, '--finding', $finding, '--by', 'other'];
        $before = $this->stateSnapshot();
        [$exit, $finish] = $this->frontDoor('finish', $other);
        self::assertSame([1, false, 'refused'], [$exit, $finish['complete'], $finish['mutation_status']]);
        self::assertSame('The current review report is already acknowledged by lars.', $finish['error']['message']);
        self::assertSame($before, $this->stateSnapshot());

        // A recorder names who wrote down an acknowledgement, so it is refused without one.
        // A mistyped option is refused as well, and so is one that lacks its value or takes the next option for it.
        foreach ([['--recorded-by', 'claude'], ['--reviewed-report-sha', 'claude'], ['--learning-reason'], ['--learning-reason', '--recorded-by=claude'], ['--learning='], ['--finding']] as $options) {
            [$exit, $finish] = $this->frontDoor('finish', ['--finding', $finding, '--by', 'lars', ...$options]);
            self::assertSame([1, 'refused'], [$exit, $finish['mutation_status']], json_encode([$options, $finish], JSON_THROW_ON_ERROR));
            self::assertSame($before, $this->stateSnapshot());
        }

        self::assertTrue($this->frontDoor('finish', [...$review, '--finding', $finding, '--by', 'lars'])[1]['complete']);
        $wrong = ['--reviewed-report-sha256', 'sha256:' . str_repeat('a', 64), '--finding', $finding, '--by', 'lars'];
        [$exit, $finish] = $this->frontDoor('finish', $wrong);
        self::assertSame([0, 'refused', 'Not recorded: your review acknowledgement. The Run is already closed.'], [$exit, $finish['mutation_status'], $finish['error']['message'] ?? null]);
        // Another Finding decision still fails first.
        [$exit, $finish] = $this->frontDoor('finish', ['--reviewed-report-sha256', $wrong[1], '--finding', 'finding.2026-01-01.unknown', '--by', 'lars']);
        self::assertSame([1, 'finish.closeout_failed'], [$exit, $finish['error']['code']]);
    }

    /** @return iterable<string, array{bool, string, int, string}> */
    public static function refusedFindingFinishes(): iterable
    {
        foreach (['json', 'text'] as $format) {
            yield "decision pending ($format)" => [true, $format, 2, 'decision_required'];
            yield "agent work remains ($format)" => [false, $format, 1, 'command_template'];
        }
    }

    /**
     * A refused `finish --finding` exits by the same policy as every other failed finish (#1530, #1526): 2 while a
     * human decision is the next action, 1 otherwise, in JSON and text.
     */
    #[DataProvider('refusedFindingFinishes')]
    public function testARefusedFindingFinishExitsByTheFinishFailurePolicy(bool $decisionPending, string $format, int $expectedExit, string $expectedKind): void
    {
        $this->reviewedRunWithFinding();
        if ($decisionPending) {
            $this->supersedeWithoutApproval();
        }

        $arguments = ['--finding', 'finding.2026-01-01.unknown', '--by', 'lars'];
        $textExit = null;
        if ($format === 'text') {
            // The text run goes first and must leave the state unchanged, so the JSON run below routes the very
            // state the text exit code was derived from.
            $before = $this->stateSnapshot();
            [$textExit, $stderr] = $this->textFinish($arguments);
            self::assertStringContainsString('[FAIL] finish:', $stderr);
            self::assertSame($before, $this->stateSnapshot(), 'a refused finish changes nothing');
        }

        [$jsonExit, $finish] = $this->frontDoor('finish', $arguments);
        self::assertSame('refused', $finish['mutation_status'], json_encode($finish, JSON_THROW_ON_ERROR));
        self::assertSame('finish.closeout_failed', $finish['error']['code']);
        self::assertSame($expectedKind, $finish['next_action_kind']);

        self::assertSame($expectedExit, $textExit ?? $jsonExit);
    }

    public function testAFindingFinishArgumentErrorExitsOneEvenWhileADecisionIsPending(): void
    {
        $this->reviewedRunWithFinding();
        $this->supersedeWithoutApproval();

        [$exit, $finish] = $this->frontDoor('finish', ['--finding', 'finding.2026-01-01.unknown']);

        self::assertSame('decision_required', $finish['next_action_kind'], 'the policy alone would exit 2');
        self::assertStringContainsString('requires --by', $finish['error']['message']);
        self::assertSame(1, $exit, 'a usage or argument error exits 1, as at the front door');
        [$textExit, $stderr] = $this->textFinish(['--finding', 'finding.2026-01-01.unknown']);
        self::assertSame(1, $textExit);
        self::assertStringContainsString('[FAIL] finish: A learning decision requires --by <actor>.', $stderr);
    }

    /**
     * A manifest that cannot be projected makes the adapter refuse with exit 1 instead of throwing out of run() (#1530).
     * The actual binary must preserve that refusal when its presentation layer cannot read the Contract (#1603).
     */
    public function testAFindingFinishWhoseManifestCannotBeProjectedRefusesWithExitOne(): void
    {
        $this->reviewedRunWithFinding();
        $this->supersedeWithoutApproval();
        foreach (glob($this->root . '/.agent-loop/contracts/' . self::TASK . '/*.json') ?: [] as $contractFile) {
            file_put_contents($contractFile, '{');
        }

        $cwd = getcwd();
        chdir($this->root);
        ob_start();
        try {
            $exit = (new HostFinishFindingIdAdapter($this->root))->run([self::TASK, '--finding', 'finding.2026-01-01.unknown', '--by', 'lars', '--format=json']);
        } finally {
            $output = (string) ob_get_clean();
            if (is_string($cwd)) {
                chdir($cwd);
            }
        }
        $finish = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(1, $exit, $output);
        self::assertSame('refused', $finish['mutation_status']);
        self::assertSame('finish.closeout_failed', $finish['error']['code']);
        self::assertStringContainsString('Invalid Contract JSON', $finish['error']['message']);
        self::assertSame('host_work', $finish['next_action_kind']);
        self::assertSame($finish['error']['message'], $finish['next_action']);
        self::assertArrayNotHasKey('manifest', $finish);
        $before = $this->stateSnapshot();
        $result = LifecycleCellFixture::process($this->root, [
            'finish', self::TASK, '--finding', 'finding.2026-01-01.unknown', '--by', 'lars', '--format=json',
        ]);
        self::assertSame(1, $result['exit'], $result['stdout'] . $result['stderr']);
        self::assertSame($finish, json_decode($result['stdout'], true, 512, JSON_THROW_ON_ERROR));
        self::assertSame($before, $this->stateSnapshot(), 'an undecodable Contract must not record Learning or close the Run');

        // Regression guard: through the CLI, text output already exited 1 before #1530.
        [$textExit, $stderr] = $this->textFinish(['--finding', 'finding.2026-01-01.unknown', '--by', 'lars']);
        self::assertSame(1, $textExit, $stderr);
        self::assertStringContainsString('[FAIL] finish:', $stderr);
    }

    /** A pending task-validity decision makes a --finding finish exit 2 in text as in JSON (#1530, #1526). */
    public function testFinishWithExistingFindingIdsExitsTwoInTextWhileTheCardIsDropped(): void
    {
        $findingId = $this->reviewedRunWithFinding();
        $this->board(['archive', self::TASK, '--disposition=dropped']);
        $arguments = ['--finding', $findingId, '--by', 'lars', '--learning-reason', 'Recorded before the drop.'];
        $before = $this->stateSnapshot();

        [$exit] = $this->textFinish($arguments);
        self::assertSame($before, $this->stateSnapshot(), 'finish --finding records no Learning and closes nothing');
        [$jsonExit, $finish] = $this->frontDoor('finish', $arguments);

        self::assertSame('decision_required', $finish['next_action_kind']);
        self::assertIsArray($finish['human_decision'] ?? null, 'a routed refusal still carries its human decision');
        self::assertSame(2, $jsonExit);
        self::assertSame(2, $exit);
    }

    public function testFinishWithExistingFindingIdsRecordsNoLearningWhileTheCardIsDropped(): void
    {
        $findingId = $this->reviewedRunWithFinding();
        $this->board(['archive', self::TASK, '--disposition=dropped']);
        $before = $this->stateSnapshot();

        [$exit, $finish] = $this->frontDoor('finish', ['--finding', $findingId, '--by', 'lars', '--learning-reason', 'Recorded before the drop.']);

        self::assertSame(2, $exit, json_encode($finish, JSON_THROW_ON_ERROR));
        self::assertFalse($finish['complete']);
        self::assertSame('decision_required', $finish['next_action_kind']);
        self::assertSame([TaskValidity::CARD_DROPPED], array_column($finish['blockers'], 'code'));
        self::assertSame($before, $this->stateSnapshot(), 'finish --finding records no Learning and closes nothing');
        self::assertNull((new RunVerificationReceiptStore($this->root))->find(self::TASK));
    }

    public function testFinishWithExistingFindingIdsAsksTheProviderOnceAndRecordsNoLearningWhileTheIssueIsInactive(): void
    {
        $provider = new RecordingExternalIssueProvider([self::TASK]);
        $findingId = $this->reviewedRunWithFinding($provider);
        self::assertNotSame('ready_to_close', (new RunManifestProjector($this->root))->project(self::TASK)->state);
        $arguments = ['--finding', $findingId, '--by', 'lars', '--learning-reason', 'Recorded before the issue closed.'];
        $provider->activeKeys = [];
        $asked = count($provider->queries());
        $before = $this->stateSnapshot();

        [$exit, $finish] = $this->frontDoor('finish', $arguments, $provider);

        self::assertSame(2, $exit, json_encode($finish, JSON_THROW_ON_ERROR));
        self::assertFalse($finish['complete']);
        self::assertSame('decision_required', $finish['next_action_kind']);
        self::assertSame([TaskValidity::ISSUE_INACTIVE_REMOTELY], array_column($finish['blockers'], 'code'));
        self::assertSame($before, $this->stateSnapshot(), 'finish --finding records no Learning and closes nothing');
        self::assertNull((new RunVerificationReceiptStore($this->root))->find(self::TASK));
        self::assertCount($asked + 1, $provider->queries(), 'the command asks the provider once');

        $provider->activeKeys = [self::TASK];
        $provider->fail = true;
        [$exit, $finish] = $this->frontDoor('finish', $arguments, $provider);

        self::assertSame(2, $exit, json_encode($finish, JSON_THROW_ON_ERROR));
        self::assertSame([TaskValidity::ISSUE_PROVIDER_FAILED], array_column($finish['blockers'], 'code'));
        self::assertStringContainsString(RecordingExternalIssueProvider::class, $finish['next_action'], 'the host\'s provider is named, not a wrapper');
        self::assertStringNotContainsString('AnswerOnce', json_encode($finish, JSON_THROW_ON_ERROR));
        self::assertSame($before, $this->stateSnapshot(), 'a provider failure records no Learning either');
        self::assertCount($asked + 2, $provider->queries(), 'the failure is not asked again within the command');

        $provider->fail = false;
        [$exit, $finish] = $this->frontDoor('finish', $arguments, $provider);

        self::assertSame(0, $exit, json_encode($finish, JSON_THROW_ON_ERROR));
        self::assertTrue($finish['complete']);
        self::assertCount($asked + 3, $provider->queries(), 'its preparing finish, Learning and final finish share one answer');
    }

    public function testTheDecisionServiceOffersAndRecordsNoReviewAcknowledgementWhileTheCardIsDropped(): void
    {
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        $this->writeImplementation('Hello ', '!');
        $this->frontDoor('finish');
        $sha256 = $this->reviewSha256();
        $service = new WorkflowHumanDecisionService($this->root);
        self::assertTrue($service->availableActions(self::TASK)->allows(WorkflowHumanDecisionProjection::ACKNOWLEDGE_REVIEW), 'the fixture awaits acknowledgement');

        $this->board(['archive', self::TASK, '--disposition=dropped']);
        $acknowledgement = (new ReviewAcknowledgementStore($this->root))->path(self::TASK);
        self::assertFileDoesNotExist($acknowledgement);
        $before = $this->stateSnapshot();

        $available = $service->availableActions(self::TASK);
        self::assertSame([], $available->actions, 'no judgment is offered while the card is dropped');
        self::assertNull($available->reviewReportSha256);
        try {
            $service->acknowledgeReview(self::TASK, $sha256, 'lars');
            self::fail('A direct acknowledgement must be refused while the card is dropped.');
        } catch (RuntimeException $exception) {
            self::assertSame('Review acknowledgement is not available for that exact current report.', $exception->getMessage());
        }

        self::assertFileDoesNotExist($acknowledgement, 'no review acknowledgement is recorded');
        self::assertSame($before, $this->stateSnapshot(), 'the refused call writes nothing');
    }

    public function testTheDecisionServiceOffersAndRecordsNoLearningWhileTheCardIsDropped(): void
    {
        $findingId = $this->reviewedRunWithFinding();
        $run = (new GovernedRunStore($this->root))->find(self::TASK);
        self::assertNotNull($run);
        $service = new WorkflowHumanDecisionService($this->root);
        self::assertTrue($service->availableActions(self::TASK)->allows(WorkflowHumanDecisionProjection::RECORD_LEARNING), 'the fixture awaits Learning');

        $this->board(['archive', self::TASK, '--disposition=dropped']);
        $acknowledgement = (new ReviewAcknowledgementStore($this->root))->path(self::TASK);
        $acknowledgementBytes = (string) file_get_contents($acknowledgement);
        $learning = (new RunLearningDecisionStore(WorkflowLearningRoot::forRun($this->root, $run)))->path($run->runId);
        self::assertFileDoesNotExist($learning);
        $before = $this->stateSnapshot();

        self::assertSame([], $service->availableActions(self::TASK)->actions, 'no judgment is offered while the card is dropped');
        foreach ([
            'no_durable_learning' => static fn (): mixed => $service->recordLearning(self::TASK, 'no_durable_learning', 'lars', null),
            'finding ids' => static fn (): mixed => $service->recordLearning(self::TASK, 'findings_recorded', 'lars', null, findingIds: [$findingId]),
        ] as $label => $record) {
            try {
                $record();
                self::fail($label . ': a direct Learning decision must be refused while the card is dropped.');
            } catch (RuntimeException $exception) {
                self::assertSame('Learning disposition is not a currently available human action.', $exception->getMessage(), $label);
            }
        }

        self::assertFileDoesNotExist($learning, 'no Learning decision is recorded');
        self::assertSame($acknowledgementBytes, file_get_contents($acknowledgement), 'the acknowledgement stays byte-identical');
        self::assertSame($before, $this->stateSnapshot(), 'the refused calls write nothing');
    }

    public function testACardDroppedWhileFinishValidatesRecordsNoAcknowledgementAndNoLearning(): void
    {
        // #1479 item 16: the fast path acknowledges and decides Learning in the very finish that validates. A
        // validation command that drops the card stands for a human dropping it while validation runs.
        $taskId = 'KAN-80';
        file_put_contents($this->root . '/.agent-loop/todo/cards/' . $taskId . '.md', '# ' . $taskId . ": Quick fix\n\n- **Ticket:** " . $taskId
            . "\n- **Lane:** READY\n- **Status:** Selected\n\n## Agent Task Brief\n\nFix the greeting.\n");
        $dropScript = $this->dropCardScript($taskId);
        $git = fn (string $arguments): mixed => exec('git -C ' . escapeshellarg($this->root) . ' ' . $arguments . ' 2>&1');
        $git('init -b main');
        $git('config user.name "Test"');
        $git('config user.email "test@example.com"');
        $git('add src drop-card.php');
        $git('commit -m "Initial commit"');

        [$exit, $quick] = $this->frontDoor('quick', ['Fix greeting', '--file=src/Greeter.php', '--verify=php ' . $dropScript, '--by', 'lars'], null, $taskId);
        self::assertSame(0, $exit, json_encode($quick, JSON_THROW_ON_ERROR));
        self::assertContains('fast_path', (new TaskContractStore($this->root))->load($taskId)->tags);
        $this->writeImplementation('Hello ', '!');
        $run = (new GovernedRunStore($this->root))->find($taskId);
        self::assertNotNull($run);

        [$exit, $finish] = $this->frontDoor('finish', [], null, $taskId);

        self::assertSame(2, $exit, json_encode($finish, JSON_THROW_ON_ERROR));
        self::assertFileExists($this->root . '/.agent-loop/todo/archive/' . $taskId . '.md', 'validation dropped the card');
        self::assertFalse($finish['complete']);
        self::assertSame('decision_required', $finish['next_action_kind']);
        self::assertSame([TaskValidity::CARD_DROPPED], array_column($finish['blockers'], 'code'));
        self::assertSame('card_dropped', $finish['human_decision']['subject']['task_validity']['reason'] ?? null);
        self::assertFileDoesNotExist((new ReviewAcknowledgementStore($this->root))->path($taskId), 'no review acknowledgement is recorded');
        self::assertNull((new RunLearningDecisionStore(WorkflowLearningRoot::forRun($this->root, $run)))->find($run->runId), 'no Learning decision is recorded');
        self::assertNull((new RunVerificationReceiptStore($this->root))->find($taskId));
    }

    public function testQuickRefusesACardIdWhoseCardIsMissingOrDroppedAndLeavesNothingBehind(): void
    {
        $cards = $this->root . '/.agent-loop/todo/cards';
        foreach (['KAN-78', 'KAN-79'] as $cardId) {
            file_put_contents($cards . '/' . $cardId . '.md', '# ' . $cardId . ": Quick fix\n\n- **Ticket:** " . $cardId
                . "\n- **Lane:** READY\n- **Status:** Selected\n\n## Agent Task Brief\n\nFix the greeting.\n");
        }
        $this->board(['archive', 'KAN-78', '--disposition=dropped']);
        exec('cd ' . escapeshellarg($this->root) . ' && git init -q -b main && git add -A && git -c user.name=Test -c user.email=test@example.com commit -qm base', result_code: $git);
        self::assertSame(0, $git);
        $before = $this->stateSnapshot();

        foreach (['KAN-77' => TaskValidity::CARD_MISSING, 'KAN-78' => TaskValidity::CARD_DROPPED] as $taskId => $code) {
            [$exit, $payload] = $this->frontDoor('quick', ['Fix greeting', '--file=src/Greeter.php', '--by', 'lars'], null, $taskId);
            self::assertSame(1, $exit, $taskId);
            self::assertSame('refused', $payload['mutation_status'], $taskId);
            self::assertStringContainsString($code, $payload['error']['message'], $taskId);
            self::assertArrayNotHasKey('mutation_ready', $payload, $taskId . ': no host work is offered');
            self::assertNull((new TaskContractStore($this->root))->find($taskId), $taskId . ': a refused quick leaves no Contract');
            self::assertNull((new GovernedRunStore($this->root))->find($taskId), $taskId);
        }
        self::assertSame($before, $this->stateSnapshot(), 'a refused quick leaves nothing behind');

        [$exit, $payload] = $this->frontDoor('quick', ['Fix greeting', '--file=src/Greeter.php', '--by', 'lars'], null, 'KAN-79');
        self::assertSame(0, $exit, json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertTrue($payload['mutation_ready'], 'an active card keeps today\'s quick');
        self::assertSame('host_work', $payload['next_action_kind']);
    }

    /** @return iterable<string, array{0: string}> */
    public static function localTaskValidityBlockers(): iterable
    {
        yield 'dropped card' => [TaskValidity::CARD_DROPPED];
        yield 'missing card' => [TaskValidity::CARD_MISSING];
    }

    /**
     * #1482: while task validity blocks, the candidate of the give-up sequence is a throwaway step. Whether an
     * action is legal now is checked apart from who may act: the owner API, `workflow approve` and `workflow
     * request-changes` refuse to approve it or to take a change request before writing anything, the front door
     * offers neither, and plain rejection, the printed step, still gives the task up.
     */
    #[DataProvider('localTaskValidityBlockers')]
    public function testACandidateThatGivesTheTaskUpTakesNoApprovalAndNoChangeRequest(string $code): void
    {
        $this->blockTaskValidity($code);
        (new TaskContractStore($this->root))->revise(self::TASK, 'Give the dropped work up.', ['src/Greeter.php'], [], ['php -l src/Greeter.php'], 'lars');
        $service = new WorkflowHumanDecisionService($this->root);
        self::assertSame([WorkflowHumanDecisionProjection::REJECT_CONTRACT], $service->availableActions(self::TASK)->actions);
        self::assertNull(
            (new WorkflowHumanDecisionProjector($this->root))->projectContractApprovalPresentation(self::TASK, 'agent-loop workflow approve ' . self::TASK . ' --revision 2 --by <named-actor>', 'decision_required'),
            'no approval card is presented for the throwaway candidate',
        );

        $before = $this->stateSnapshot();
        foreach ([
            'approve' => static fn (WorkflowHumanDecisionService $service): TaskContract => $service->approveContract(self::TASK, 'lars', 2),
            'request changes' => static fn (WorkflowHumanDecisionService $service): TaskContract => $service->requestContractChanges(self::TASK, 'lars', 2, 'Narrow it.'),
        ] as $label => $call) {
            $this->assertRefused($call, '(task validity)', $label);
            self::assertSame($before, $this->stateSnapshot(), $label . ' writes nothing');
        }
        foreach ([
            ['agent-loop', 'workflow', 'approve', self::TASK, '--revision', '2', '--by', 'lars'],
            ['agent-loop', 'workflow', 'request-changes', self::TASK, '--revision', '2', '--by', 'lars', '--reason', 'Narrow it.'],
        ] as $argv) {
            self::assertSame(1, $this->dispatch($argv), implode(' ', $argv));
            self::assertSame($before, $this->stateSnapshot(), implode(' ', $argv) . ' writes nothing');
        }
        self::assertSame(TaskContract::CANDIDATE, (new TaskContractStore($this->root))->load(self::TASK)->status);

        [$exit, $payload] = $this->frontDoor('enter');
        self::assertSame(2, $exit);
        self::assertSame([$code], array_column($payload['blockers'], 'code'));
        self::assertSame('human_authority', $payload['human_decision']['type']);
        $remaining = TaskValidity::giveUpCommands(self::TASK, null, 2, TaskContract::CANDIDATE);
        $choices = array_column($payload['human_decision']['card']['choices'], 'command', 'id');
        self::assertSame(['restore_card', 'reject', 'stop'], array_keys($choices));
        self::assertSame($remaining[0], $choices['reject']);

        foreach ($remaining as $command) {
            self::assertSame(0, $this->dispatch($this->filled($command)), $command);
        }
        self::assertSame('retired', (new RunManifestProjector($this->root))->project(self::TASK)->state);
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function changeRequestEntryPoints(): iterable
    {
        foreach (['dropped card' => TaskValidity::CARD_DROPPED, 'missing card' => TaskValidity::CARD_MISSING] as $label => $code) {
            yield $label . ' through the owner API' => [$code, 'service'];
            yield $label . ' through workflow request-changes' => [$code, 'cli'];
        }
    }

    /**
     * #1482: a change request asks for a revised candidate to approve, so it is refused before anything is written
     * while task validity blocks, at the owner boundary every entry point passes through. On 585c255 both entry
     * points recorded it, because they checked only that rejection was available.
     */
    #[DataProvider('changeRequestEntryPoints')]
    public function testAChangeRequestOnACandidateThatGivesTheTaskUpIsRefusedBeforeWriting(string $code, string $entryPoint): void
    {
        $this->blockTaskValidity($code);
        (new TaskContractStore($this->root))->revise(self::TASK, 'Give the dropped work up.', ['src/Greeter.php'], [], ['php -l src/Greeter.php'], 'lars');
        $before = $this->stateSnapshot();

        if ($entryPoint === 'cli') {
            self::assertSame(1, $this->dispatch(['agent-loop', 'workflow', 'request-changes', self::TASK, '--revision', '2', '--by', 'lars', '--reason', 'Narrow it.']));
        } else {
            $this->assertRefused(
                static fn (WorkflowHumanDecisionService $service): TaskContract => $service->requestContractChanges(self::TASK, 'lars', 2, 'Narrow it.'),
                'A change request is not a currently available human action',
            );
        }

        self::assertSame($before, $this->stateSnapshot(), 'the refused change request writes nothing');
        $contract = (new TaskContractStore($this->root))->load(self::TASK);
        self::assertSame([TaskContract::CANDIDATE, null], [$contract->status, $contract->rejectionKind]);
    }

    /** @return iterable<string, array{0: bool}> */
    public static function planFormats(): iterable
    {
        yield 'json' => [true];
        yield 'text' => [false];
    }

    /**
     * #1482: `workflow plan --supersede`, the first printed give-up step, presents the task-validity decision with
     * the remaining steps for the throwaway candidate and succeeds; it presents no approval for it.
     */
    #[DataProvider('planFormats')]
    public function testPlanningTheThrowawayCandidatePresentsTheTaskValidityDecisionNotAnApproval(bool $json): void
    {
        $this->board(['archive', self::TASK, '--disposition=dropped']);
        $argv = $this->filled(TaskValidity::giveUpCommands(self::TASK, null, 1, TaskContract::APPROVED)[0]);
        $remaining = TaskValidity::giveUpCommands(self::TASK, null, 2, TaskContract::CANDIDATE);
        $cwd = getcwd();
        chdir($this->root);
        ob_start();
        try {
            $exit = (new Dispatcher($this->root))->run($json ? [...$argv, '--details', '--format=json'] : $argv);
        } finally {
            $output = (string) ob_get_clean();
            if (is_string($cwd)) {
                chdir($cwd);
            }
        }

        self::assertSame(0, $exit, $output);
        self::assertSame(TaskContract::CANDIDATE, (new TaskContractStore($this->root))->load(self::TASK)->status);
        self::assertStringNotContainsString('workflow approve', $output);
        self::assertStringNotContainsString('request-changes', $output);
        foreach ($remaining as $command) {
            self::assertStringContainsString($command, $output);
        }
        if (!$json) {
            return;
        }
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame([2, 'decision_required', 'human_authority'], [$payload['revision'], $payload['next_action_kind'], $payload['human_decision']['type']]);
        self::assertSame(['card_dropped', TaskContract::CANDIDATE, 2], [
            $payload['human_decision']['subject']['task_validity']['reason'],
            $payload['human_decision']['subject']['task_validity']['contract_status'],
            $payload['human_decision']['subject']['task_validity']['contract_revision'],
        ]);
        self::assertSame($remaining[0], array_column($payload['human_decision']['card']['choices'], 'command', 'id')['reject']);
    }

    /** #1482: outside a blocked give-up sequence a candidate stays approvable and open to a change request. */
    public function testACandidateOfATaskTheBoardStillWantsKeepsApprovalAndChangeRequest(): void
    {
        $contracts = new TaskContractStore($this->root);
        $contracts->revise(self::TASK, 'Greet again.', ['src/Greeter.php'], [], ['php -l src/Greeter.php'], 'lars');
        $service = new WorkflowHumanDecisionService($this->root);
        self::assertSame([WorkflowHumanDecisionProjection::APPROVE_CONTRACT, WorkflowHumanDecisionProjection::REJECT_CONTRACT], $service->availableActions(self::TASK)->actions);
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'request-changes', self::TASK, '--revision', '2', '--by', 'lars', '--reason', 'Narrow it.']));
        self::assertSame(TaskContract::CHANGE_REQUEST, $contracts->load(self::TASK)->rejectionKind);

        $contracts->revise(self::TASK, 'Greet once more.', ['src/Greeter.php'], [], ['php -l src/Greeter.php'], 'lars');
        self::assertSame(TaskContract::APPROVED, $service->approveContract(self::TASK, 'lars', 3)->status);
    }

    /**
     * #1482: the Contract store itself refuses to approve, or to take a change request on, a candidate that gives the
     * task up, before writing anything, for a caller that bypasses WorkflowHumanDecisionService. Plain rejection,
     * the printed give-up step, still records. On ebf6429 the store recorded both.
     */
    #[DataProvider('localTaskValidityBlockers')]
    public function testTheContractStoreRefusesApprovalAndAChangeRequestOnACandidateThatGivesTheTaskUp(string $code): void
    {
        $this->blockTaskValidity($code);
        $contracts = new TaskContractStore($this->root);
        $contracts->revise(self::TASK, 'Give the dropped work up.', ['src/Greeter.php'], [], ['php -l src/Greeter.php'], 'lars');
        $before = $this->stateSnapshot();

        foreach ([
            'approve' => static fn (): TaskContract => $contracts->approve(self::TASK, 'lars', 2),
            'change request' => static fn (): TaskContract => $contracts->reject(self::TASK, 'lars', 2, 'Narrow it.', kind: TaskContract::CHANGE_REQUEST),
        ] as $label => $call) {
            $refused = false;
            try {
                $call();
            } catch (RuntimeException $exception) {
                $refused = true;
                self::assertStringContainsString('(' . $code . ')', $exception->getMessage(), $label);
                self::assertStringContainsString('(task validity), so candidate revision 2 is only a step of giving the task up', $exception->getMessage(), $label);
            }
            self::assertTrue($refused, $label . ': the store must refuse it while task validity blocks');
            self::assertSame($before, $this->stateSnapshot(), $label . ' writes nothing');
        }
        self::assertSame(TaskContract::CANDIDATE, $contracts->load(self::TASK)->status);

        $rejected = $contracts->reject(self::TASK, 'lars', 2, 'The board dropped this work.');
        self::assertSame([TaskContract::REJECTED, TaskContract::REJECTION], [$rejected->status, $rejected->rejectionKind]);
    }

    /** #1482: the store guard leaves a candidate the board still wants approvable and open to a change request. */
    public function testTheContractStoreKeepsApprovalAndChangeRequestForACandidateTheBoardStillWants(): void
    {
        $contracts = new TaskContractStore($this->root);
        $contracts->revise(self::TASK, 'Greet again.', ['src/Greeter.php'], [], ['php -l src/Greeter.php'], 'lars');
        self::assertSame(TaskContract::CHANGE_REQUEST, $contracts->reject(self::TASK, 'lars', 2, 'Narrow it.', kind: TaskContract::CHANGE_REQUEST)->rejectionKind);

        $contracts->revise(self::TASK, 'Greet once more.', ['src/Greeter.php'], [], ['php -l src/Greeter.php'], 'lars');
        self::assertSame(TaskContract::APPROVED, $contracts->approve(self::TASK, 'lars', 3)->status);
    }

    /**
     * #1482 item 9: the store and the service fail closed when the task's card cannot be read. A candidate that
     * follows an approved revision while no Run is open takes no approval and no change request, the refusal names
     * the read error, nothing is written, and plain rejection still records. On 51872dd both approvals were taken.
     */
    public function testAnUnreadableCardRefusesApprovalAndAChangeRequestOnACandidateAfterAnApprovedRevision(): void
    {
        $this->makeTheCardUnreadable(self::TASK);
        (new TaskContractStore($this->root))->revise(self::TASK, 'Give the dropped work up.', ['src/Greeter.php'], [], ['php -l src/Greeter.php'], 'lars');
        $before = $this->stateSnapshot();
        $readError = 'Unsupported archive disposition "bogus"';

        self::assertSame(
            [WorkflowHumanDecisionProjection::REJECT_CONTRACT],
            (new WorkflowHumanDecisionService($this->root))->availableActions(self::TASK)->actions,
            'only plain rejection is offered while the card cannot be read',
        );
        foreach ([
            'store approval' => fn (): TaskContract => (new TaskContractStore($this->root))->approve(self::TASK, 'lars', 2),
            'store change request' => fn (): TaskContract => (new TaskContractStore($this->root))->reject(self::TASK, 'lars', 2, 'Narrow it.', kind: TaskContract::CHANGE_REQUEST),
            'service approval' => fn (): TaskContract => (new WorkflowHumanDecisionService($this->root))->approveContract(self::TASK, 'lars', 2),
            'service change request' => fn (): TaskContract => (new WorkflowHumanDecisionService($this->root))->requestContractChanges(self::TASK, 'lars', 2, 'Narrow it.'),
        ] as $label => $call) {
            $refused = false;
            try {
                $call();
            } catch (RuntimeException $exception) {
                $refused = true;
                self::assertStringContainsString(TaskValidity::BOARD_UNREADABLE . ': ' . $readError, $exception->getMessage(), $label);
                self::assertStringContainsString('could not be read', $exception->getMessage(), $label);
            }
            self::assertTrue($refused, $label . ': refused while the card cannot be read');
            self::assertSame($before, $this->stateSnapshot(), $label . ' writes nothing');
        }

        $rejected = (new WorkflowHumanDecisionService($this->root))->rejectContract(self::TASK, 'lars', 2, 'The board cannot be read.');
        self::assertSame([TaskContract::REJECTED, TaskContract::REJECTION], [$rejected->status, $rejected->rejectionKind]);
    }

    /**
     * #1482 item 10: a revision-1 candidate follows no approved revision, so it is no step of giving the task up.
     * The store approves it although its card is dropped, or cannot be read.
     */
    public function testTheContractStoreApprovesARevisionOneCandidateWhoseCardIsDroppedOrUnreadable(): void
    {
        foreach (['KAN-2001' => 'dropped', 'KAN-2002' => 'unreadable'] as $taskId => $state) {
            file_put_contents($this->root . '/.agent-loop/todo/cards/' . $taskId . '.md', '# ' . $taskId . ": Check task validity\n\n- **Ticket:** " . $taskId
                . "\n- **Lane:** READY\n- **Status:** Selected\n\n## Agent Task Brief\n\nStop on abandoned work.\n");
            $contracts = new TaskContractStore($this->root);
            $contracts->create($taskId, 'Greet anew.', ['src/Greeter.php'], [], ['php -l src/Greeter.php'], 'lars');
            $state === 'dropped'
                ? $this->board(['archive', $taskId, '--disposition=dropped'])
                : $this->makeTheCardUnreadable($taskId);

            self::assertSame(TaskContract::APPROVED, $contracts->approve($taskId, 'lars', 1)->status, $state);
        }
    }

    /**
     * #1482: the change-request refusal prints the reject command for the candidate as it is now, not the revision
     * a stale caller passed. On ebf6429 it printed the caller's revision.
     */
    #[DataProvider('localTaskValidityBlockers')]
    public function testTheChangeRequestRefusalNamesTheCurrentRevision(string $code): void
    {
        $this->blockTaskValidity($code);
        (new TaskContractStore($this->root))->revise(self::TASK, 'Give the dropped work up.', ['src/Greeter.php'], [], ['php -l src/Greeter.php'], 'lars');
        $before = $this->stateSnapshot();

        foreach ([1, 2, 7] as $passed) {
            $refused = false;
            try {
                (new WorkflowHumanDecisionService($this->root))->requestContractChanges(self::TASK, 'lars', $passed, 'Narrow it.');
            } catch (RuntimeException $exception) {
                $refused = true;
                self::assertStringContainsString('agent-loop workflow reject ' . self::TASK . ' --revision 2 ...', $exception->getMessage(), 'passed revision ' . $passed);
            }
            self::assertTrue($refused, 'passed revision ' . $passed);
            self::assertSame($before, $this->stateSnapshot());
        }
    }

    public function testOtherHumanAuthoritySubjectsKeepTheirShape(): void
    {
        $decision = (new WorkflowHumanDecisionProjector($this->root))->project('OTHER-9', 'agent-loop do-something OTHER-9', 'decision_required', [
            ['code' => 'other.gate', 'owner' => 'agent-loop', 'message' => 'Another owner gate.'],
        ]);

        self::assertIsArray($decision);
        self::assertSame('human_authority', $decision['type']);
        self::assertArrayNotHasKey('task_validity', $decision['subject']);
    }

    public function testAnUnreadableArchiveDispositionReportsTheBoardAsUnreadable(): void
    {
        $this->board(['archive', self::TASK, '--disposition=dropped']);
        $archived = $this->root . '/.agent-loop/todo/archive/' . self::TASK . '.md';
        $content = (string) file_get_contents($archived);
        $changed = preg_replace('/(\*\*' . preg_quote(ArchiveDisposition::FIELD_LABEL, '/') . ':\*\*\s*)dropped/', '${1}bogus', $content);
        self::assertIsString($changed);
        self::assertNotSame($content, $changed, 'the fixture rewrites the disposition');
        file_put_contents($archived, $changed);

        $manifest = (new RunManifestProjector($this->root))->project(self::TASK);

        self::assertSame('invalid', $manifest->references['board']['state']);
        self::assertContains('board.unreadable', array_column($manifest->disagreements, 'code'));
    }

    /**
     * @param list<string> $arguments
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function pipeline(array $arguments): array
    {
        $cwd = getcwd();
        chdir($this->root);
        ob_start();
        try {
            $exit = (new Dispatcher($this->root))->run(['agent-loop', 'pipeline', ...$arguments]);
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

    /**
     * Executes each printed give-up command of an approved revision without an open Run (supersede, reject, retire)
     * and checks after each step that the task-validity decision is still in front with only the remaining steps.
     * With a provider, each enter asks it exactly once. $endedRunId names an ended Run of an earlier revision,
     * which stays as it is.
     */
    private function assertGiveUpSequence(string $code, string $reason, ?RecordingExternalIssueProvider $provider, int $approved = 1, ?string $endedRunId = null): void
    {
        $enters = 0;
        foreach ([
            ['approved', $approved, 'supersede', 3],
            ['candidate', $approved + 1, 'reject', 2],
            ['rejected', $approved + 1, 'retire', 1],
        ] as [$status, $revision, $choice, $steps]) {
            $label = $code . ' ' . $status;
            [$exit, $payload] = $this->frontDoor('enter', [], $provider);
            ++$enters;
            self::assertSame(2, $exit, $label);
            self::assertSame('decision_required', $payload['next_action_kind'], $label);
            self::assertFalse($payload['mutation_ready'], $label);
            self::assertNull($payload['run_transition'] ?? null, $label . ': no Run is prepared');
            if ($endedRunId === null) {
                self::assertSame([$code], array_column($payload['blockers'], 'code'), $label);
            } else {
                // The ended Run of an earlier revision may also disagree with a candidate revision; validity decides first.
                self::assertContains($code, array_column($payload['blockers'], 'code'), $label);
            }
            $decision = $payload['human_decision'];
            self::assertSame('human_authority', $decision['type'], $label . ': no approval or rejection card for the throwaway revision');
            self::assertSame($reason, $decision['subject']['task_validity']['reason'], $label);
            self::assertSame($status, $decision['subject']['task_validity']['contract_status'], $label);
            self::assertSame($revision, $decision['subject']['task_validity']['contract_revision'], $label);
            self::assertFalse($decision['subject']['task_validity']['governed_run'], $label);
            $remaining = TaskValidity::giveUpCommands(self::TASK, null, $revision, $status);
            self::assertCount($steps, $remaining, $label);
            $choices = array_column($decision['card']['choices'], 'command', 'id');
            self::assertSame($remaining[0], $choices[$choice] ?? null, $label);
            foreach ($remaining as $command) {
                self::assertStringContainsString($command, $payload['next_action'], $label);
            }
            self::assertSame($endedRunId, (new GovernedRunStore($this->root))->find(self::TASK)?->runId, $label);
            if ($provider !== null) {
                self::assertCount($enters, $provider->queries(), $label . ': each enter asks the provider exactly once');
            }

            self::assertSame(0, $this->dispatch($this->filled($remaining[0])), $remaining[0]);
        }

        $manifest = (new RunManifestProjector($this->root))->project(self::TASK);
        self::assertSame('retired', $manifest->state, $code);
        self::assertSame('none', $manifest->nextActionKind, $code);
        [$exit] = $this->frontDoor('enter', [], $provider);
        self::assertNotSame(2, $exit, $code . ': a retired task is no longer questioned');
        if ($provider !== null) {
            self::assertCount($enters, $provider->queries(), $code . ': a retired task does not reach the provider');
        }
    }

    /**
     * Closes the Run of revision 1 (close archives its card as completed), approves follow-up revision 2, which has
     * no Run yet, and restores the card for it; returns the closed Run's id.
     */
    private function closedRunThenFollowUpRevision(RecordingExternalIssueProvider $provider): string
    {
        self::assertTrue($this->frontDoor('enter', [], $provider)[1]['mutation_ready']);
        $this->writeImplementation('Hello ', '!');
        $this->frontDoor('finish', [], $provider);
        $this->frontDoor('finish', ['--reviewed-report-sha256', $this->reviewSha256(), '--by', 'lars'], $provider);
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'learn', self::TASK, '--by', 'lars', '--status', 'no_durable_learning']), 'learn');
        [$exit, $finish] = $this->frontDoor('finish', [], $provider);
        self::assertSame(0, $exit, json_encode($finish, JSON_THROW_ON_ERROR));
        self::assertSame('complete', (new RunManifestProjector($this->root))->project(self::TASK)->state);
        $runId = (new GovernedRunStore($this->root))->find(self::TASK)?->runId;
        self::assertIsString($runId);
        self::assertSame(0, $this->dispatch([
            'agent-loop', 'workflow', 'plan', self::TASK, '--by', 'lars', '--supersede',
            '--file', 'src/Greeter.php', '--goal', 'Greet again.', '--validation', 'php -l src/Greeter.php',
        ]), 'supersede');
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'approve', self::TASK, '--revision', '2', '--by', 'lars']), 'approve 2');
        $this->board(['restore', self::TASK]);

        return $runId;
    }

    /** An approved task `kan-77` whose card is `KAN-77`: agent-kanban reads card ids in upper case. */
    private function lowercaseTask(): string
    {
        file_put_contents($this->root . '/.agent-loop/todo/cards/KAN-77.md', "# KAN-77: Check task validity\n\n- **Ticket:** KAN-77"
            . "\n- **Lane:** READY\n- **Status:** Selected\n\n## Agent Task Brief\n\nStop on abandoned work.\n");
        $this->planAndApprove('kan-77', null);

        return 'kan-77';
    }

    /** Retires the prepared Run of revision 1 and approves revision 2, which has no Run yet; returns the retired Run's id. */
    private function retiredRunThenNewApprovedRevision(): string
    {
        self::assertTrue($this->frontDoor('enter')[1]['mutation_ready']);
        $runId = (new GovernedRunStore($this->root))->find(self::TASK)?->runId;
        self::assertIsString($runId);
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'retire', self::TASK, '--status', 'abandoned', '--reason', 'Planned again.', '--by', 'lars']), 'retire Run');
        self::assertSame(0, $this->dispatch([
            'agent-loop', 'workflow', 'plan', self::TASK, '--by', 'lars', '--supersede',
            '--file', 'src/Greeter.php', '--goal', 'Greet again.', '--validation', 'php -l src/Greeter.php',
        ]), 'supersede');
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'approve', self::TASK, '--revision', '2', '--by', 'lars']), 'approve 2');

        return $runId;
    }

    /** A prepared, validated and review-acknowledged Run with one validated Finding, its Learning still open. */
    private function reviewedRunWithFinding(?RecordingExternalIssueProvider $provider = null): string
    {
        self::assertTrue($this->frontDoor('enter', [], $provider)[1]['mutation_ready']);
        $this->writeImplementation('Hello ', '!');
        $this->frontDoor('finish', [], $provider);
        $this->frontDoor('finish', ['--reviewed-report-sha256', $this->reviewSha256(), '--by', 'lars'], $provider);
        $run = (new GovernedRunStore($this->root))->find(self::TASK);
        self::assertNotNull($run);

        return (new FindingCreator())->createValidated(
            root: $this->root . '/.agent-loop/learning',
            taskId: self::TASK,
            session: $run->sessionId,
            createdBy: 'fixture-agent',
            scope: ['src/Greeter.php'],
            observation: 'The greeting lacked punctuation.',
            evidence: [['type' => 'runtime_observation', 'summary' => 'The greeting printed without an exclamation mark.']],
            hypothesis: 'The suffix was never appended.',
            validatedConclusion: 'Greeter appends the suffix.',
            confidence: 'high',
            sensitivity: 'public',
        )->finding->id;
    }

    /** Plans the task while the project has no board; {@see self::bringTheBoardBack()} then creates one. */
    private function planWithoutABoard(string $taskId, bool $approve = true): void
    {
        rename($this->root . '/.agent-loop/todo', $this->root . '/todo-away');
        if ($approve) {
            $this->planAndApprove($taskId, null);

            return;
        }
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'plan', $taskId, '--by', 'lars', '--file', 'src/Greeter.php', '--goal', 'Greet.', '--validation', 'php -l src/Greeter.php']));
    }

    private function bringTheBoardBack(): void
    {
        rename($this->root . '/todo-away', $this->root . '/.agent-loop/todo');
    }

    private function boardLink(string $taskId): string
    {
        return (new BoardCardLinkStore($this->root))->state($taskId);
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
        return LifecycleCellFixture::snapshotOf($this->root);
    }

    /**
     * Asserts that the owner refuses the call with a message containing $needle.
     *
     * @param callable(WorkflowHumanDecisionService): TaskContract $call
     */
    private function assertRefused(callable $call, string $needle, string $label = ''): void
    {
        $refused = false;
        try {
            $call(new WorkflowHumanDecisionService($this->root));
        } catch (RuntimeException $exception) {
            $refused = true;
            self::assertStringContainsString($needle, $exception->getMessage(), $label);
        }
        self::assertTrue($refused, $label . ': the owner must refuse this human action while task validity blocks.');
    }

    /** Archives the card as dropped, then rewrites its disposition to one agent-kanban refuses to read. */
    private function makeTheCardUnreadable(string $taskId): void
    {
        $this->board(['archive', $taskId, '--disposition=dropped']);
        $archived = $this->root . '/.agent-loop/todo/archive/' . $taskId . '.md';
        $content = (string) file_get_contents($archived);
        $changed = preg_replace('/(\*\*' . preg_quote(ArchiveDisposition::FIELD_LABEL, '/') . ':\*\*\s*)dropped/', '${1}bogus', $content);
        self::assertIsString($changed);
        self::assertNotSame($content, $changed, 'the fixture rewrites the disposition');
        file_put_contents($archived, $changed);
    }

    /** Makes the board stop wanting the task through agent-kanban: the card is archived as dropped, or vanishes. */
    private function blockTaskValidity(string $code): void
    {
        if ($code === TaskValidity::CARD_DROPPED) {
            $this->board(['archive', self::TASK, '--disposition=dropped']);

            return;
        }
        unlink($this->cardPath());
    }

    private function card(): Card
    {
        $listed = BoardRunSync::listedCard($this->root, self::TASK);
        self::assertNotNull($listed, 'the card is on its board');

        return $listed['card'];
    }

    /** @return array<string, mixed> `human_actions` of `workflow status`, with and without --details */
    private function humanActions(): array
    {
        [, $short] = LifecycleCellFixture::cliIn($this->root, ['workflow', 'status', self::TASK, '--format=json']);
        [, $full] = LifecycleCellFixture::cliIn($this->root, ['workflow', 'status', self::TASK, '--details', '--format=json']);
        $actions = json_decode($full, true, 512, JSON_THROW_ON_ERROR)['human_actions'];
        self::assertSame($actions, json_decode($short, true, 512, JSON_THROW_ON_ERROR)['human_actions']);
        self::assertIsArray($actions);
        ksort($actions);

        return ['pause' => is_array($actions['pause']) ? array_replace(array_flip(['card_id', 'lane', 'card_revision', 'board']), $actions['pause']) : null, 'abandon' => $actions['abandon']];
    }

    private function cardLane(): string
    {
        return $this->card()->lane->toString();
    }

    /** The fixture board lets DOING go back to READY, so a human can take a card out of work in one move. */
    private function allowDoingBackToReady(): void
    {
        $path = $this->root . '/.agent-loop/todo/kanban.config.json';
        $config = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        $config['boards']['main']['transitions']['DOING'][] = 'READY';
        file_put_contents($path, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }

    private function cardPath(): string
    {
        return $this->root . '/.agent-loop/todo/cards/' . self::TASK . '.md';
    }

    /** A validation command that drops the card stands for a human dropping it while validation runs. */
    private function dropCardScript(string $taskId): string
    {
        $dropScript = $this->root . '/drop-card.php';
        file_put_contents($dropScript, "<?php\n\ndeclare(strict_types=1);\n\nrequire " . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ";\n"
            . 'chdir(' . var_export($this->root, true) . ");\nob_start();\n"
            . '$exit = (new voku\\AgentLoop\\Dispatcher(' . var_export($this->root, true) . "))->run(['agent-loop', 'board', 'card', 'archive', "
            . var_export($taskId, true) . ", '--disposition=dropped']);\nob_end_clean();\nexit(\$exit);\n");

        return $dropScript;
    }

    private function writeImplementation(string $greeting, string $suffix = ''): void
    {
        file_put_contents(
            $this->root . '/src/Greeter.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace Consumer;\n\nfinal class Greeter\n{\n    public function greet(string \$name): string\n    {\n        return '" . $greeting . "' . \$name . '" . $suffix . "';\n    }\n}\n",
        );
    }

    private function reviewSha256(string $taskId = self::TASK): string
    {
        ob_start();
        (new Dispatcher($this->root))->run(['agent-loop', 'workflow', 'status', $taskId, '--details', '--format=json']);
        $status = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($status);
        $sha = $status['manifest']['references']['review']['source']['sha256'] ?? null;
        self::assertIsString($sha);

        return $sha;
    }

    private function supersedeWithoutApproval(): void
    {
        self::assertSame(0, $this->dispatch([
            'agent-loop', 'workflow', 'plan', self::TASK, '--by', 'lars', '--supersede',
            '--file', 'src/Greeter.php', '--goal', 'Greet again.', '--validation', 'php -l src/Greeter.php',
        ]), 'supersede');
    }

    /**
     * Runs `finish` in text mode as the CLI does, capturing STDERR so the refusal's [FAIL] line is asserted, not printed.
     *
     * @param list<string> $rest
     * @return array{0: int, 1: string}
     */
    private function textFinish(array $rest): array
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', 'finish', self::TASK, ...$rest],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
        );
        self::assertIsResource($process);
        stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stderr];
    }

    /**
     * @param list<string> $rest
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function frontDoor(string $command, array $rest = [], ?ExternalIssueProvider $provider = null, string $taskId = self::TASK): array
    {
        if ($command === 'enter') {
            ManualProfileLifecycleFixture::beforeEnter($this->root, $taskId);
        }
        $cwd = getcwd();
        chdir($this->root);
        ob_start();
        try {
            $exit = (new HostFrontDoorApplication($this->root, $provider, 'status = open'))->run($command, [$taskId, ...$rest, '--details', '--format=json']);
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

    /** @return array{0: int, 1: string} */
    private function textFrontDoor(string $command, string ...$options): array
    {
        $cwd = getcwd();
        chdir($this->root);
        ob_start();
        try {
            $exit = (new HostFrontDoorApplication($this->root, null, 'status = open'))->run($command, [self::TASK, ...array_values($options)]);
        } finally {
            $output = (string) ob_get_clean();
            if (is_string($cwd)) {
                chdir($cwd);
            }
        }

        return [$exit, $output];
    }

    /** @param list<string> $argv with the leading `agent-loop` */
    private function dispatch(array $argv): int
    {
        return LifecycleCellFixture::cliIn($this->root, array_slice($argv, 1))[0];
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
