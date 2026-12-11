<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use voku\AgentKanban\Domain\CardId;
use voku\AgentKanban\Domain\CardRevision;
use voku\AgentKanban\Domain\Claim;
use voku\AgentKanban\Domain\Lane;
use voku\AgentKanban\Mutation\CardMutationService;
use voku\AgentKanban\Repository\BoardContextResolver;
use voku\AgentLoop\Workflow\KanbanLaneSynchronizer;
use voku\AgentLoop\Workflow\TaskContract;

final class WorkflowKanbanLaneSynchronizerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-kanban-sync-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/.agent-loop/todo/cards', 0o775, true);
        file_put_contents(
            $this->root . '/.agent-loop/todo/kanban.config.json',
            json_encode([
                'projectPrefix' => 'ABC',
                'cardDirectory' => 'todo/cards',
                'lanes' => ['BACKLOG', 'READY', 'DOING', 'VERIFY', 'BLOCKED', 'DONE'],
                'transitions' => [
                    'BACKLOG' => ['READY'],
                    'READY' => ['DOING', 'BLOCKED'],
                    'DOING' => ['VERIFY', 'BLOCKED', 'DONE'],
                    'VERIFY' => ['DOING', 'DONE'],
                    'BLOCKED' => ['READY', 'DOING', 'BACKLOG'],
                ],
                'requiredFieldsByLane' => [
                    'READY' => ['taskBrief'],
                ],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        );
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    /** #1406: approved work starts, so the card goes through READY on to DOING (it stopped in READY before). */
    public function testSynchronizesBacklogThroughReadyToDoingOnWorkStart(): void
    {
        $cardFile = $this->root . '/.agent-loop/todo/cards/ABC-1.md';
        file_put_contents($cardFile, <<<'CARD'
# ABC-1: Test task

- **Ticket:** ABC-1
- **Lane:** BACKLOG
- **Status:** Selected
- **Summary:** Summary of test task
CARD
            . "\n");

        $contract = new TaskContract(
            taskId: 'ABC-1',
            goal: 'Implement automated kanban sync',
            scope: ['src/Workflow/KanbanLaneSynchronizer.php'],
            nonGoals: [],
            validation: ['composer test'],
            status: TaskContract::APPROVED,
            revision: 1,
            createdAt: '2026-11-11T12:00:00Z',
            updatedAt: '2026-11-11T12:00:00Z',
            path: '.agent-loop/contracts/ABC-1/contract-1.json',
            plannedBy: 'test-planner',
            approvedBy: 'test-approver',
            approvedAt: '2026-11-11T12:05:00Z',
        );

        $synchronizer = new KanbanLaneSynchronizer($this->root);
        $result = $synchronizer->synchronizeWorkStart($contract);

        self::assertNotNull($result);
        self::assertTrue($result->mutated);
        self::assertSame('BACKLOG', $result->previousLane);
        self::assertSame('DOING', $result->currentLane);
        self::assertNull($result->warning);

        $cardContent = file_get_contents($cardFile);
        self::assertIsString($cardContent);
        self::assertStringContainsString('- **Lane:** DOING', $cardContent);
        self::assertStringContainsString('Implement automated kanban sync', $cardContent);
        self::assertStringNotContainsString('Claim', $cardContent, 'the synchronisation creates no claim');
    }

    public function testSynchronizesBacklogToDoingWhenDirectTransitionAllowed(): void
    {
        $customRoot = sys_get_temp_dir() . '/agent-loop-direct-doing-' . bin2hex(random_bytes(8));
        mkdir($customRoot . '/.agent-loop/todo/cards', 0o775, true);
        file_put_contents(
            $customRoot . '/.agent-loop/todo/kanban.config.json',
            json_encode([
                'projectPrefix' => 'DIR',
                'cardDirectory' => 'todo/cards',
                'lanes' => ['BACKLOG', 'DOING'],
                'transitions' => [
                    'BACKLOG' => ['DOING'],
                    'DOING' => ['BACKLOG'],
                ],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        );

        $cardFile = $customRoot . '/.agent-loop/todo/cards/DIR-1.md';
        file_put_contents($cardFile, <<<'CARD'
# DIR-1: Direct move task

- **Ticket:** DIR-1
- **Lane:** BACKLOG
- **Status:** To Do
- **Summary:** Direct transition test
CARD
            . "\n");

        $contract = new TaskContract(
            taskId: 'DIR-1',
            goal: 'Direct goal',
            scope: [],
            nonGoals: [],
            validation: [],
            status: TaskContract::APPROVED,
            revision: 1,
            createdAt: '2026-11-11T12:00:00Z',
            updatedAt: '2026-11-11T12:00:00Z',
            path: '.agent-loop/contracts/DIR-1/contract-1.json',
            plannedBy: 'test-planner',
            approvedBy: 'test-approver',
            approvedAt: '2026-11-11T12:05:00Z',
        );

        $synchronizer = new KanbanLaneSynchronizer($customRoot);
        $result = $synchronizer->synchronizeWorkStart($contract);

        self::assertNotNull($result);
        self::assertTrue($result->mutated);
        self::assertSame('BACKLOG', $result->previousLane);
        self::assertSame('DOING', $result->currentLane);

        $this->removeDirectory($customRoot);
    }

    public function testIdempotentWhenAlreadyInDoing(): void
    {
        $cardFile = $this->root . '/.agent-loop/todo/cards/ABC-2.md';
        file_put_contents($cardFile, <<<'CARD'
# ABC-2: Already doing

- **Ticket:** ABC-2
- **Lane:** DOING
- **Status:** Selected

## Agent Task Brief

Already has brief.
CARD
            . "\n");

        $contract = new TaskContract(
            taskId: 'ABC-2',
            goal: 'Already doing goal',
            scope: [],
            nonGoals: [],
            validation: [],
            status: TaskContract::APPROVED,
            revision: 1,
            createdAt: '2026-11-11T12:00:00Z',
            updatedAt: '2026-11-11T12:00:00Z',
            path: '.agent-loop/contracts/ABC-2/contract-1.json',
            plannedBy: 'test-planner',
            approvedBy: 'test-approver',
            approvedAt: '2026-11-11T12:05:00Z',
        );

        $synchronizer = new KanbanLaneSynchronizer($this->root);
        $result = $synchronizer->synchronizeWorkStart($contract);

        self::assertNotNull($result);
        self::assertFalse($result->mutated);
        self::assertSame('DOING', $result->previousLane);
        self::assertSame('DOING', $result->currentLane);
        self::assertNull($result->warning);
    }

    public function testDoesNotMoveCardBackwardsWhenInVerify(): void
    {
        $cardFile = $this->root . '/.agent-loop/todo/cards/ABC-3.md';
        file_put_contents($cardFile, <<<'CARD'
# ABC-3: In verify

- **Ticket:** ABC-3
- **Lane:** VERIFY
- **Status:** Selected

## Agent Task Brief

Already verified.
CARD
            . "\n");

        $contract = new TaskContract(
            taskId: 'ABC-3',
            goal: 'Verify goal',
            scope: [],
            nonGoals: [],
            validation: [],
            status: TaskContract::APPROVED,
            revision: 1,
            createdAt: '2026-11-11T12:00:00Z',
            updatedAt: '2026-11-11T12:00:00Z',
            path: '.agent-loop/contracts/ABC-3/contract-1.json',
            plannedBy: 'test-planner',
            approvedBy: 'test-approver',
            approvedAt: '2026-11-11T12:05:00Z',
        );

        $synchronizer = new KanbanLaneSynchronizer($this->root);
        $result = $synchronizer->synchronizeWorkStart($contract);

        self::assertNotNull($result);
        self::assertFalse($result->mutated);
        self::assertSame('VERIFY', $result->currentLane);
    }

    public function testClaimConflictRetainsSourceLane(): void
    {
        $cardFile = $this->root . '/.agent-loop/todo/cards/ABC-4.md';
        file_put_contents($cardFile, <<<'CARD'
# ABC-4: Claimed by another

- **Ticket:** ABC-4
- **Lane:** BACKLOG
- **Status:** Selected
- **Claim:** other-agent|claimed=2026-11-11T12:00:00+00:00|expires=-|rev=0000000000000000000000000000000000000000000000000000000000000000

## Agent Task Brief

Brief here.
CARD
            . "\n");

        $contract = new TaskContract(
            taskId: 'ABC-4',
            goal: 'Claimed goal',
            scope: [],
            nonGoals: [],
            validation: [],
            status: TaskContract::APPROVED,
            revision: 1,
            createdAt: '2026-11-11T12:00:00Z',
            updatedAt: '2026-11-11T12:00:00Z',
            path: '.agent-loop/contracts/ABC-4/contract-1.json',
            plannedBy: 'test-planner',
            approvedBy: 'test-approver',
            approvedAt: '2026-11-11T12:05:00Z',
        );

        $synchronizer = new KanbanLaneSynchronizer($this->root);
        $result = $synchronizer->synchronizeWorkStart($contract, executingActor: 'my-agent');

        self::assertNotNull($result);
        self::assertFalse($result->mutated);
        self::assertSame('BACKLOG', $result->currentLane);
        self::assertNotNull($result->warning);
        self::assertStringContainsString('is already claimed by "other-agent"', $result->warning);
    }

    /**
     * #1686: before 0.21.10 the synchronisation claimed the card in the approver's name, with no expiry, so a later
     * executing agent is held back for good. agent-loop leaves the claim alone and names the holder's release and the
     * enter that moves the card on; only the holder can release it, so no repair command is set.
     */
    public function testALegacyApproverClaimAtWorkStartNamesTheReleaseAndTheEnterThatMovesTheCardOn(): void
    {
        $cardFile = $this->root . '/.agent-loop/todo/cards/ABC-14.md';
        file_put_contents($cardFile, <<<'CARD'
# ABC-14: Claimed by the approver

- **Ticket:** ABC-14
- **Lane:** READY
- **Status:** Selected
- **Claim:** test-approver|claimed=2026-11-11T12:00:00+00:00|expires=-|rev=0000000000000000000000000000000000000000000000000000000000000000

## Agent Task Brief

Brief here.
CARD
            . "\n");

        $contract = new TaskContract(
            taskId: 'ABC-14',
            goal: 'Legacy approver claim',
            scope: [],
            nonGoals: [],
            validation: [],
            status: TaskContract::APPROVED,
            revision: 1,
            createdAt: '2026-11-11T12:00:00Z',
            updatedAt: '2026-11-11T12:00:00Z',
            path: '.agent-loop/contracts/ABC-14/contract-1.json',
            plannedBy: 'test-planner',
            approvedBy: 'test-approver',
            approvedAt: '2026-11-11T12:05:00Z',
        );
        $before = (string) file_get_contents($cardFile);

        $result = (new KanbanLaneSynchronizer($this->root))->synchronizeWorkStart($contract, executingActor: 'executing-agent');

        self::assertNotNull($result);
        self::assertFalse($result->mutated);
        self::assertSame('READY', $result->currentLane);
        self::assertNull($result->repairAction);
        self::assertNotNull($result->warning);
        self::assertStringContainsString('is already claimed by "test-approver"', $result->warning);
        self::assertStringContainsString('agent-loop board card release ABC-14 --by=<holder>', $result->warning);
        self::assertStringContainsString('agent-loop enter ABC-14', $result->warning);
        self::assertSame($before, (string) file_get_contents($cardFile), 'the claim and the card stay exactly as they were');
    }

    public function testUnpermittedTransitionRetainsSourceLaneWithWarning(): void
    {
        // Custom board where BACKLOG has no transition to READY or DOING
        $customRoot = sys_get_temp_dir() . '/agent-loop-blocked-trans-' . bin2hex(random_bytes(8));
        mkdir($customRoot . '/.agent-loop/todo/cards', 0o775, true);
        file_put_contents(
            $customRoot . '/.agent-loop/todo/kanban.config.json',
            json_encode([
                'projectPrefix' => 'ISO',
                'cardDirectory' => 'todo/cards',
                'lanes' => ['BACKLOG', 'DOING'],
                'transitions' => [
                    'BACKLOG' => [], // Dead end!
                    'DOING' => [],
                ],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        );
        file_put_contents($customRoot . '/.agent-loop/todo/cards/ISO-1.md', <<<'CARD'
# ISO-1: Isolated card

- **Ticket:** ISO-1
- **Lane:** BACKLOG
- **Status:** Selected
CARD
            . "\n");

        $contract = new TaskContract(
            taskId: 'ISO-1',
            goal: 'Isolated goal',
            scope: [],
            nonGoals: [],
            validation: [],
            status: TaskContract::APPROVED,
            revision: 1,
            createdAt: '2026-11-11T12:00:00Z',
            updatedAt: '2026-11-11T12:00:00Z',
            path: '.agent-loop/contracts/ISO-1/contract-1.json',
            plannedBy: 'test-planner',
            approvedBy: 'test-approver',
            approvedAt: '2026-11-11T12:05:00Z',
        );

        try {
            $synchronizer = new KanbanLaneSynchronizer($customRoot);
            $result = $synchronizer->synchronizeWorkStart($contract);

            self::assertNotNull($result);
            self::assertFalse($result->mutated);
            self::assertSame('BACKLOG', $result->currentLane);
            self::assertNotNull($result->warning);
            self::assertStringContainsString('no permitted transition path', $result->warning);
        } finally {
            $this->removeDirectory($customRoot);
        }
    }

    public function testNoCardOrUnconfiguredBoardReturnsNullCleanly(): void
    {
        $contract = new TaskContract(
            taskId: 'adhoc-task-123',
            goal: 'Adhoc goal',
            scope: [],
            nonGoals: [],
            validation: [],
            status: TaskContract::APPROVED,
            revision: 1,
            createdAt: '2026-11-11T12:00:00Z',
            updatedAt: '2026-11-11T12:00:00Z',
            path: '.agent-loop/contracts/adhoc-task-123/contract-1.json',
            plannedBy: 'test-planner',
            approvedBy: 'test-approver',
            approvedAt: '2026-11-11T12:05:00Z',
        );

        $synchronizer = new KanbanLaneSynchronizer($this->root);
        $result = $synchronizer->synchronizeWorkStart($contract);
        self::assertNull($result);
    }

    /**
     * A task id shaped like a card id that the owner's CardId still rejects (the number exceeds PHP_INT_MAX) has no
     * card identity: both synchronisations return null instead of throwing (#1607).
     */
    public function testATaskIdTheOwnerRejectsAsACardIdIsNotSynchronised(): void
    {
        $synchronizer = new KanbanLaneSynchronizer($this->root);

        self::assertNull($synchronizer->synchronizeWorkStart($this->contract('ABC-99999999999999999999')));
        self::assertNull($synchronizer->synchronizeCompletion($this->contract('ABC-99999999999999999999')));
    }

    /** #1406: a card waiting in READY starts with the Run; no claim appears, a repeated enter changes nothing. */
    public function testReadyCardReachesDoingWithoutAClaimAndARepeatIsIdempotent(): void
    {
        $cardFile = $this->writeCard('ABC-20', 'READY');
        $synchronizer = new KanbanLaneSynchronizer($this->root);

        $result = $synchronizer->synchronizeWorkStart($this->contract('ABC-20'));

        self::assertNotNull($result);
        self::assertTrue($result->mutated);
        self::assertSame('READY', $result->previousLane);
        self::assertSame('DOING', $result->currentLane);
        self::assertNull($result->warning);
        $card = $this->load('ABC-20');
        self::assertNull($card->claim, 'agent-loop moves the card but claims nothing');
        $content = (string) file_get_contents($cardFile);
        self::assertStringNotContainsString('test-approver', $content, 'the approver is not the synchronisation actor');
        self::assertStringNotContainsString('test-planner', $content);
        self::assertSame('agent-loop', KanbanLaneSynchronizer::ACTOR);

        $again = $synchronizer->synchronizeWorkStart($this->contract('ABC-20'));
        self::assertNotNull($again);
        self::assertFalse($again->mutated);
        self::assertSame($result->newRevision, $again->newRevision, 'a repeated enter keeps the card revision');
        self::assertSame($content, file_get_contents($cardFile));
    }

    /** #1406: a claim is never created, changed or released; only another actor's live claim holds the card. */
    public function testExistingClaimsAreRespectedAndKeptThroughTheMove(): void
    {
        $this->writeCard('ABC-21', 'READY', 'executing-agent');
        $foreign = $this->writeCard('ABC-22', 'READY', 'someone-else');
        $synchronizer = new KanbanLaneSynchronizer($this->root);

        $own = $synchronizer->synchronizeWorkStart($this->contract('ABC-21'), executingActor: 'executing-agent');
        self::assertNotNull($own);
        self::assertSame('DOING', $own->currentLane);
        self::assertSame('executing-agent', $this->load('ABC-21')->claim?->actor, 'the executing agent keeps its claim');

        $before = (string) file_get_contents($foreign);
        foreach ([null, 'executing-agent'] as $executing) {
            $held = $synchronizer->synchronizeWorkStart($this->contract('ABC-22'), executingActor: $executing);
            self::assertNotNull($held);
            self::assertFalse($held->mutated);
            self::assertSame('READY', $held->currentLane);
            self::assertStringContainsString('someone-else', (string) $held->warning);
        }
        self::assertSame($before, file_get_contents($foreign), 'the claimed card is left exactly as it was');

        // Unknown executing agent: any live claim holds the card, also a claim of the would-be executor.
        $unknown = $synchronizer->synchronizeWorkStart($this->contract('ABC-21'));
        self::assertNotNull($unknown);
        self::assertFalse($unknown->mutated);
    }

    /** #1406: a board with a DONE lane gets the completed card there, along its own transitions; nothing is archived. */
    public function testCompletionMovesACustomBoardsCardToDoneIdempotently(): void
    {
        $this->writeCard('ABC-23', 'DOING');
        $synchronizer = new KanbanLaneSynchronizer($this->root);

        $result = $synchronizer->synchronizeCompletion($this->contract('ABC-23'));

        self::assertNotNull($result);
        self::assertTrue($result->mutated);
        self::assertFalse($result->archived);
        self::assertSame('DONE', $result->currentLane);
        self::assertNull($result->repairAction);
        self::assertNull($this->load('ABC-23')->claim);

        $again = $synchronizer->synchronizeCompletion($this->contract('ABC-23'));
        self::assertNotNull($again);
        self::assertFalse($again->mutated);
        self::assertSame($result->newRevision, $again->newRevision);
    }

    /** #1406: the default board has no DONE lane; a completed card goes to VERIFY and into the archive as completed. */
    public function testCompletionArchivesADefaultBoardsCardAsCompletedViaVerify(): void
    {
        $root = $this->defaultBoard();
        try {
            $this->writeCard('DEF-1', 'READY', null, $root);
            $synchronizer = new KanbanLaneSynchronizer($root);

            $result = $synchronizer->synchronizeCompletion($this->contract('DEF-1'));

            self::assertNotNull($result);
            self::assertTrue($result->mutated);
            self::assertTrue($result->archived);
            self::assertSame('READY', $result->previousLane);
            self::assertSame('VERIFY', $result->currentLane);
            self::assertFileDoesNotExist($root . '/.agent-loop/todo/cards/DEF-1.md');
            $archived = (string) file_get_contents($root . '/.agent-loop/todo/archive/DEF-1.md');
            self::assertStringContainsString('- **Lane:** VERIFY', $archived);
            self::assertMatchesRegularExpression('/completed/', $archived);
            self::assertStringNotContainsString('Claim', $archived);

            self::assertNull($synchronizer->synchronizeCompletion($this->contract('DEF-1')), 'an archived card is left alone');
        } finally {
            $this->removeDirectory($root);
        }
    }

    /**
     * #1406: a failure after a persisted step reports that step: the card moved to VERIFY, then the
     * archive refused. The result is a change (mutated), names the lane the board holds and the command
     * that repeats the reconciliation.
     */
    public function testAPartialSynchronisationReportsWhatWasPersistedAndTheRepairRoute(): void
    {
        $root = $this->defaultBoard();
        try {
            $this->writeCard('DEF-2', 'DOING', null, $root);
            // The archive directory is a file: archiving fails after the move to VERIFY was written.
            file_put_contents($root . '/.agent-loop/todo/archive', "not a directory\n");

            $result = (new KanbanLaneSynchronizer($root))->synchronizeCompletion($this->contract('DEF-2'));

            self::assertNotNull($result);
            self::assertTrue($result->mutated, 'the move to VERIFY was persisted');
            self::assertFalse($result->archived);
            self::assertSame('DOING', $result->previousLane);
            self::assertSame('VERIFY', $result->currentLane);
            self::assertStringContainsString('- **Lane:** VERIFY', (string) file_get_contents($root . '/.agent-loop/todo/cards/DEF-2.md'));
            self::assertNotNull($result->warning);
            // Closing again fails the same way until a human fixes the board: no command (#1408).
            self::assertNull($result->repairAction);
        } finally {
            $this->removeDirectory($root);
        }
    }

    /** #1408: a lane field agent-loop does not fill refuses every close the same way: no retry command, no write. */
    public function testARequiredFieldTheSyncDoesNotFillOffersNoRetry(): void
    {
        $root = $this->defaultBoard();
        try {
            $configPath = $root . '/.agent-loop/todo/kanban.config.json';
            $config = json_decode((string) file_get_contents($configPath), true, 512, JSON_THROW_ON_ERROR);
            $config['requiredFieldsByLane'] = ['READY' => ['taskBrief'], 'VERIFY' => ['validation']];
            file_put_contents($configPath, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
            $file = $this->writeCard('DEF-9', 'DOING', null, $root);
            $before = (string) file_get_contents($file);

            $result = (new KanbanLaneSynchronizer($root))->synchronizeCompletion($this->contract('DEF-9'));

            self::assertNotNull($result);
            self::assertFalse($result->mutated);
            self::assertStringContainsString('validation', (string) $result->warning);
            self::assertStringNotContainsString('..', (string) $result->warning);
            self::assertNull($result->repairAction);
            self::assertSame($before, file_get_contents($file));
        } finally {
            $this->removeDirectory($root);
        }
    }

    /** The check judges the card as each move writes it, with a fresh Updated timestamp, not the one it had. */
    public function testCompletionRefusalJudgesTheCardAsTheMoveWritesIt(): void
    {
        $root = $this->defaultBoard();
        $previous = $this->root;
        $this->root = $root;
        try {
            $file = $this->writeCard('DEF-8', 'DOING', null, $root);
            file_put_contents($file, str_replace("- **Status:** Selected\n", "- **Status:** Selected\n- **Updated:** not a date\n", (string) file_get_contents($file)));
            $card = $this->load('DEF-8');
            self::assertNull($card->updatedAt, 'the parser keeps an unparseable Updated bullet');
            $config = (new BoardContextResolver())->resolveOptional($root . '/.agent-loop')?->config;
            self::assertNotNull($config);

            self::assertNull(KanbanLaneSynchronizer::completionRefusal($config, $card), 'move() writes a fresh timestamp');
            $result = (new KanbanLaneSynchronizer($root))->synchronizeCompletion($this->contract('DEF-8'));
            self::assertNotNull($result);
            self::assertTrue($result->archived, 'and close does complete the card');
        } finally {
            $this->root = $previous;
            $this->removeDirectory($root);
        }
    }

    /** #1406: a completed card someone else holds is not archived; the result names the claim and the human step. */
    public function testCompletionLeavesAForeignClaimAndNamesTheHumanStep(): void
    {
        $root = $this->defaultBoard();
        try {
            $file = $this->writeCard('DEF-3', 'DOING', 'someone-else', $root);
            $before = (string) file_get_contents($file);

            $result = (new KanbanLaneSynchronizer($root))->synchronizeCompletion($this->contract('DEF-3'));

            self::assertNotNull($result);
            self::assertFalse($result->mutated);
            self::assertStringContainsString('someone-else', (string) $result->warning);
            self::assertSame('agent-loop board card archive DEF-3 --disposition=completed', $result->repairAction);
            self::assertSame($before, file_get_contents($file));
        } finally {
            $this->removeDirectory($root);
        }
    }

    /** #1406: without an archive, VERIFY is the completed state; repeating it changes nothing. */
    public function testCompletionWithoutAnArchiveEndsInVerify(): void
    {
        $root = $this->defaultBoard(archive: false);
        try {
            $this->writeCard('DEF-4', 'DOING', null, $root);
            $synchronizer = new KanbanLaneSynchronizer($root);

            $result = $synchronizer->synchronizeCompletion($this->contract('DEF-4'));
            self::assertNotNull($result);
            self::assertTrue($result->mutated);
            self::assertFalse($result->archived);
            self::assertSame('VERIFY', $result->currentLane);
            self::assertNull($result->warning);
            self::assertNull($result->repairAction);

            $again = $synchronizer->synchronizeCompletion($this->contract('DEF-4'));
            self::assertNotNull($again);
            self::assertFalse($again->mutated);
            self::assertNull($again->warning);
            self::assertSame($result->newRevision, $again->newRevision);
        } finally {
            $this->removeDirectory($root);
        }
    }

    /** #1406: a board with no completed state keeps the card and offers no invented command. */
    public function testCompletionOnABoardWithoutACompletedStateOffersNoCommand(): void
    {
        $root = sys_get_temp_dir() . '/agent-loop-kanban-none-' . bin2hex(random_bytes(8));
        mkdir($root . '/.agent-loop/todo/cards', 0o775, true);
        file_put_contents($root . '/.agent-loop/todo/kanban.config.json', json_encode([
            'projectPrefix' => 'NON',
            'cardDirectory' => 'todo/cards',
            'lanes' => ['TODO', 'DOING'],
            'transitions' => ['TODO' => ['DOING'], 'DOING' => ['TODO']],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        try {
            $file = $this->writeCard('NON-1', 'DOING', null, $root);
            $before = (string) file_get_contents($file);

            $result = (new KanbanLaneSynchronizer($root))->synchronizeCompletion($this->contract('NON-1'));

            self::assertNotNull($result);
            self::assertFalse($result->mutated);
            self::assertNotNull($result->warning);
            self::assertNull($result->repairAction, 'only a human can say what completed means here');
            self::assertSame($before, file_get_contents($file));
        } finally {
            $this->removeDirectory($root);
        }
    }

    /**
     * #1406: without an archive no archive command can help a held card: the result names the release
     * and the close, offers no command, and a held card already in its completed lane is simply done.
     */
    public function testAHeldCardOnABoardWithoutAnArchiveGetsNoUnusableCommand(): void
    {
        $root = $this->defaultBoard(archive: false);
        try {
            $doing = $this->writeCard('DEF-5', 'DOING', 'someone-else', $root);
            $before = (string) file_get_contents($doing);
            $synchronizer = new KanbanLaneSynchronizer($root);

            $held = $synchronizer->synchronizeCompletion($this->contract('DEF-5'));
            self::assertNotNull($held);
            self::assertFalse($held->mutated);
            self::assertNull($held->repairAction, 'board card archive fails without an archive');
            self::assertStringContainsString('agent-loop board card release DEF-5', (string) $held->warning);
            self::assertStringContainsString('agent-loop workflow close DEF-5 --status done', (string) $held->warning);
            self::assertSame($before, file_get_contents($doing));

            $this->writeCard('DEF-6', 'VERIFY', 'someone-else', $root);
            $done = $synchronizer->synchronizeCompletion($this->contract('DEF-6'));
            self::assertNotNull($done);
            self::assertFalse($done->mutated);
            self::assertNull($done->warning, 'a held card already in VERIFY is where it belongs');
            self::assertNull($done->repairAction);
        } finally {
            $this->removeDirectory($root);
        }
    }

    /** #1408: the human archive step names the card's board when it is not the default one. */
    public function testTheArchiveRepairNamesASecondBoard(): void
    {
        $root = sys_get_temp_dir() . '/agent-loop-kanban-multi-' . bin2hex(random_bytes(8));
        mkdir($root . '/.agent-loop/todo/cards', 0o775, true);
        mkdir($root . '/.agent-loop/todo/side', 0o775, true);
        $board = static fn (string $prefix, string $cards, string $archive): array => [
            'projectPrefix' => $prefix,
            'cardDirectory' => $cards,
            'archiveDirectory' => $archive,
            'lanes' => ['BACKLOG', 'READY', 'DOING', 'VERIFY', 'BLOCKED'],
            'transitions' => [
                'BACKLOG' => ['READY'], 'READY' => ['DOING', 'BLOCKED'], 'DOING' => ['VERIFY', 'BLOCKED'],
                'VERIFY' => ['DOING'], 'BLOCKED' => ['READY', 'DOING', 'BACKLOG'],
            ],
        ];
        file_put_contents($root . '/.agent-loop/todo/kanban.config.json', json_encode(['boards' => [
            'main' => $board('MAI', 'todo/cards', 'todo/archive'),
            'side' => $board('SID', 'todo/side', 'todo/side-archive'),
        ]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        try {
            file_put_contents($root . '/.agent-loop/todo/side/SID-1.md', "# SID-1: Side task\n\n- **Ticket:** SID-1\n- **Lane:** DOING\n- **Status:** Selected\n"
                . '- **Claim:** someone-else|claimed=2026-12-01T12:00:00+00:00|expires=-|rev=' . str_repeat('0', 64) . "\n\n## Agent Task Brief\n\nBrief here.\n");
            file_put_contents($root . '/.agent-loop/todo/cards/MAI-1.md', "# MAI-1: Main task\n\n- **Ticket:** MAI-1\n- **Lane:** DOING\n- **Status:** Selected\n"
                . '- **Claim:** someone-else|claimed=2026-12-01T12:00:00+00:00|expires=-|rev=' . str_repeat('0', 64) . "\n\n## Agent Task Brief\n\nBrief here.\n");
            $synchronizer = new KanbanLaneSynchronizer($root);

            $side = $synchronizer->synchronizeCompletion($this->contract('SID-1'));
            self::assertNotNull($side);
            self::assertSame("agent-loop board card archive SID-1 --board='side' --disposition=completed", $side->repairAction);

            $main = $synchronizer->synchronizeCompletion($this->contract('MAI-1'));
            self::assertNotNull($main);
            self::assertSame('agent-loop board card archive MAI-1 --disposition=completed', $main->repairAction, 'the default board needs no selector');
        } finally {
            $this->removeDirectory($root);
        }
    }

    /** #1408 blindspot review: a READY card with no way to the active lane is left alone, with a warning, every time. */
    public function testAReadyCardWithoutAPathToTheActiveLaneIsNotRewritten(): void
    {
        $root = sys_get_temp_dir() . '/agent-loop-kanban-noway-' . bin2hex(random_bytes(8));
        mkdir($root . '/.agent-loop/todo/cards', 0o775, true);
        file_put_contents($root . '/.agent-loop/todo/kanban.config.json', json_encode([
            'projectPrefix' => 'NOW', 'cardDirectory' => 'todo/cards',
            'lanes' => ['BACKLOG', 'READY', 'DOING', 'VERIFY'],
            'transitions' => ['BACKLOG' => ['READY'], 'READY' => ['BACKLOG'], 'DOING' => ['VERIFY'], 'VERIFY' => ['DOING']],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        try {
            $file = $this->writeCard('NOW-1', 'READY', null, $root);
            $before = (string) file_get_contents($file);
            $synchronizer = new KanbanLaneSynchronizer($root);
            foreach ([1, 2] as $attempt) {
                $result = $synchronizer->synchronizeWorkStart($this->contract('NOW-1'));
                self::assertNotNull($result);
                self::assertFalse($result->mutated, "enter {$attempt} does not rewrite the card");
                self::assertSame('READY', $result->currentLane);
                self::assertStringContainsString('no permitted transition path', (string) $result->warning);
            }
            self::assertSame($before, file_get_contents($file));
        } finally {
            $this->removeDirectory($root);
        }
    }

    /** #1408: DONE out of reach but an archive configured: the archive command can still finish the card. */
    public function testAnUnreachableDoneLaneStillOffersTheArchive(): void
    {
        $root = sys_get_temp_dir() . '/agent-loop-kanban-done-' . bin2hex(random_bytes(8));
        mkdir($root . '/.agent-loop/todo/cards', 0o775, true);
        file_put_contents($root . '/.agent-loop/todo/kanban.config.json', json_encode([
            'projectPrefix' => 'DNE', 'cardDirectory' => 'todo/cards', 'archiveDirectory' => 'todo/archive',
            'lanes' => ['DOING', 'DONE'], 'transitions' => ['DOING' => [], 'DONE' => []],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        try {
            $this->writeCard('DNE-1', 'DOING', null, $root);
            $result = (new KanbanLaneSynchronizer($root))->synchronizeCompletion($this->contract('DNE-1'));
            self::assertNotNull($result);
            self::assertFalse($result->mutated);
            self::assertSame('agent-loop board card archive DNE-1 --disposition=completed', $result->repairAction);
        } finally {
            $this->removeDirectory($root);
        }
    }

    /** With no path and an archived card of the same id, the archive by hand would fail too: no command, nothing written. */
    public function testNoPathAndAnArchivedDuplicateOfferNoArchive(): void
    {
        $root = sys_get_temp_dir() . '/agent-loop-kanban-done-' . bin2hex(random_bytes(8));
        mkdir($root . '/.agent-loop/todo/archive', 0o775, true);
        mkdir($root . '/.agent-loop/todo/cards', 0o775, true);
        file_put_contents($root . '/.agent-loop/todo/kanban.config.json', json_encode([
            'projectPrefix' => 'DNE', 'cardDirectory' => 'todo/cards', 'archiveDirectory' => 'todo/archive',
            'lanes' => ['DOING', 'VERIFY'], 'transitions' => ['DOING' => [], 'VERIFY' => []],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        try {
            $file = $this->writeCard('DNE-1', 'DOING', null, $root);
            file_put_contents($root . '/.agent-loop/todo/archive/DNE-1.md', "# DNE-1: older card\n");
            $before = (string) file_get_contents($file);

            $result = (new KanbanLaneSynchronizer($root))->synchronizeCompletion($this->contract('DNE-1'));

            self::assertNotNull($result);
            self::assertFalse($result->mutated);
            self::assertNull($result->repairAction, 'board card archive would refuse the duplicate');
            self::assertSame($before, file_get_contents($file));
        } finally {
            $this->removeDirectory($root);
        }
    }

    /** #1408: an archived card with the same id makes every archive refuse; no retry command is offered and nothing is written. */
    public function testAnExistingArchiveFileStopsBeforeAnyWriteAndOffersNoRetry(): void
    {
        $root = $this->defaultBoard();
        try {
            $file = $this->writeCard('DEF-7', 'DOING', null, $root);
            mkdir($root . '/.agent-loop/todo/archive', 0o775, true);
            file_put_contents($root . '/.agent-loop/todo/archive/DEF-7.md', "# DEF-7: older card\n");
            $before = (string) file_get_contents($file);

            $result = (new KanbanLaneSynchronizer($root))->synchronizeCompletion($this->contract('DEF-7'));

            self::assertNotNull($result);
            self::assertFalse($result->mutated);
            self::assertNull($result->repairAction, 'closing again would refuse the same way');
            self::assertStringContainsString('already exists', (string) $result->warning);
            self::assertSame($before, file_get_contents($file), 'not even moved to VERIFY');
        } finally {
            $this->removeDirectory($root);
        }
    }

    /**
     * #1406: the board wins over a judgement made a moment earlier. A named human who pauses the card between
     * BoardRunSync's checks and the move keeps the pause: the move only acts on the revision that was judged.
     */
    public function testACardPausedAfterItWasJudgedIsNotMovedBack(): void
    {
        $file = $this->writeCard('ABC-30', 'READY');
        $judged = $this->load('ABC-30')->revision;
        // What `board card move ABC-30 --to=READY --actor=lars` leaves after the card was moved to work in between.
        $paused = str_replace("- **Status:** Selected\n", "- **Status:** Selected\n- **Moved by:** lars\n- **Moved from:** DOING\n", (string) file_get_contents($file));
        file_put_contents($file, $paused);
        self::assertSame('lars', \voku\AgentLoop\Workflow\BoardRunSync::pausedBy($this->load('ABC-30')));

        $result = (new KanbanLaneSynchronizer($this->root))->synchronizeWorkStart($this->contract('ABC-30'), judgedRevision: $judged);

        self::assertNotNull($result);
        self::assertFalse($result->mutated);
        self::assertSame('READY', $result->currentLane);
        self::assertSame($paused, file_get_contents($this->root . '/.agent-loop/todo/cards/ABC-30.md'), 'the pause stands, Moved by lars');
    }

    /** The judged revision is the card as it is: the waiting card is moved as before. */
    public function testACardStillAsJudgedIsMoved(): void
    {
        $this->writeCard('ABC-31', 'READY');

        $result = (new KanbanLaneSynchronizer($this->root))->synchronizeWorkStart($this->contract('ABC-31'), judgedRevision: $this->load('ABC-31')->revision);

        self::assertNotNull($result);
        self::assertTrue($result->mutated);
        self::assertSame('DOING', $result->currentLane);
    }

    private function contract(string $taskId): TaskContract
    {
        return new TaskContract(
            taskId: $taskId,
            goal: 'Synchronise the lifecycle',
            scope: [],
            nonGoals: [],
            validation: [],
            status: TaskContract::APPROVED,
            revision: 1,
            createdAt: '2026-12-01T12:00:00Z',
            updatedAt: '2026-12-01T12:00:00Z',
            path: '.agent-loop/contracts/' . $taskId . '/contract-1.json',
            plannedBy: 'test-planner',
            approvedBy: 'test-approver',
            approvedAt: '2026-12-01T12:05:00Z',
        );
    }

    private function writeCard(string $id, string $lane, ?string $claimedBy = null, ?string $root = null): string
    {
        $file = ($root ?? $this->root) . '/.agent-loop/todo/cards/' . $id . '.md';
        $claim = $claimedBy === null ? '' : '- **Claim:** ' . $claimedBy . '|claimed=2026-12-01T12:00:00+00:00|expires=-|rev=' . str_repeat('0', 64) . "\n";
        file_put_contents($file, "# {$id}: Lifecycle task\n\n- **Ticket:** {$id}\n- **Lane:** {$lane}\n- **Status:** Selected\n{$claim}\n## Agent Task Brief\n\nBrief here.\n");

        return $file;
    }

    private function load(string $id): \voku\AgentKanban\Domain\Card
    {
        $context = (new BoardContextResolver())->resolveOptional($this->root . '/.agent-loop');
        self::assertNotNull($context);

        return $context->repository->load(CardId::fromString($id));
    }

    /** The default topology: no DONE lane, completed cards go to the archive. */
    private function defaultBoard(bool $archive = true): string
    {
        $root = sys_get_temp_dir() . '/agent-loop-kanban-default-' . bin2hex(random_bytes(8));
        mkdir($root . '/.agent-loop/todo/cards', 0o775, true);
        file_put_contents($root . '/.agent-loop/todo/kanban.config.json', json_encode([
            'projectPrefix' => 'DEF',
            'cardDirectory' => 'todo/cards',
            ...($archive ? ['archiveDirectory' => 'todo/archive'] : []),
            'lanes' => ['BACKLOG', 'READY', 'DOING', 'VERIFY', 'BLOCKED'],
            'transitions' => [
                'BACKLOG' => ['READY'],
                'READY' => ['DOING', 'BLOCKED'],
                'DOING' => ['VERIFY', 'BLOCKED'],
                'VERIFY' => ['DOING'],
                'BLOCKED' => ['READY', 'DOING', 'BACKLOG'],
            ],
            'requiredFieldsByLane' => ['READY' => ['taskBrief']],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

        return $root;
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $items = scandir($path);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $target = $path . '/' . $item;
            if (is_dir($target)) {
                $this->removeDirectory($target);
            } else {
                unlink($target);
            }
        }

        rmdir($path);
    }
}
