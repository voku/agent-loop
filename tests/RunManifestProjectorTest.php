<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PDO;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLearning\RunLearningDecisionStatus;
use voku\AgentLearning\RunLearningDecisionStore;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunCommandInvocation;
use voku\AgentLoop\Run\RunManifest;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunVerificationReceiptStore;
use voku\AgentLoop\Workflow\ImplementationSnapshot;
use voku\AgentLoop\Workflow\ReviewAcknowledgementStore;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowReviewReportReader;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\AnalysisFingerprint;
use voku\AgentMap\Index\FileEntry;
use voku\AgentMap\Index\IndexWriter;
use voku\AgentMap\Search\ChunkPolicy;
use voku\AgentSession\Session;
use voku\AgentSession\SessionStatus;
use voku\AgentSession\SessionStore;
use voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture;

final class RunManifestProjectorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-run-projector-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0o775, true);
    }

    protected function tearDown(): void
    {
        $this->rm($this->root);
    }

    public function testManifestSerializesTypedNextActionInvocation(): void
    {
        $manifest = new RunManifest('ABC-123', 'task:ABC-123:legacy', 'legacy_inferred', 'incomplete', [], [], 'agent-loop enter ABC-123', 'command', new RunCommandInvocation('agent-loop', ['enter', 'ABC-123']));

        self::assertSame(['executable' => 'agent-loop', 'arguments' => ['enter', 'ABC-123'], 'template' => false], $manifest->toArray()['next_action_invocation']);
    }

    public function testOwnerReviewRepairCarriesTypedInvocationWithoutParsingActionText(): void
    {
        mkdir($this->root . '/.agent-loop/recall/ABC-123/reviews', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/recall/ABC-123/reviews/ABC-123.blindspots.json', '{');

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertSame('agent-loop review blindspots ABC-123', $manifest->nextAction);
        self::assertSame(['executable' => 'agent-loop', 'arguments' => ['review', 'blindspots', 'ABC-123'], 'template' => false], $manifest->toArray()['next_action_invocation']);
    }

    public function testIncompleteLegacyRunDoesNotInventMissingIdentity(): void
    {
        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertSame('task:ABC-123:legacy', $manifest->runId);
        self::assertSame('legacy_inferred', $manifest->mode);
        self::assertSame('incomplete', $manifest->state);
        self::assertSame('missing', $manifest->references['session']['state']);
        self::assertSame('missing', $manifest->references['contract']['state']);
        self::assertSame('missing', $manifest->references['recall']['state']);
        self::assertSame([], $manifest->disagreements);
        self::assertStringContainsString('workflow plan ABC-123', $manifest->nextAction);
    }

    public function testGovernedSessionWinsWhenEphemeralExperimentAlsoExists(): void
    {
        $store = new SessionStore();
        $sessionsRoot = $this->root . '/.agent-loop/sessions';
        $store->create($sessionsRoot, 'ABC-123', slug: 'experiment', by: 'lars', ephemeral: true);
        $governed = $store->create($sessionsRoot, 'ABC-123', slug: 'governed', by: 'lars');

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertSame('active', $manifest->references['session']['state']);
        self::assertSame($governed->id, $manifest->references['session']['session_id']);
        self::assertFalse($manifest->references['session']['ephemeral']);
        self::assertSame([], $manifest->disagreements);
    }

    public function testMapAndSearchReadinessAreProjectedFromAgentMapOwnerFacts(): void
    {
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/.agent-loop/map', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        $hash = hash_file('sha256', $this->root . '/src/Foo.php');
        self::assertIsString($hash);
        (new IndexWriter())->write(
            new AgentMapIndex(
                schemaVersion: '2.0',
                root: $this->root,
                backend: 'test',
                files: [new FileEntry('src/Foo.php', 'sha256:' . $hash, '', [])],
                fingerprint: new AnalysisFingerprint('2.2.0', 'sha256:config', 'sha256:lock', 'sha256:current'),
            ),
            $this->root . '/.agent-loop/map/php-symbols.json',
        );
        $pdo = new PDO(
            'sqlite:' . $this->root . '/.agent-loop/map/search.sqlite',
            null,
            null,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $pdo->exec('CREATE TABLE search_meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)');
        $pdo->exec("INSERT INTO search_meta (key, value) VALUES ('map_snapshot', 'sha256:older')");
        $pdo->exec("INSERT INTO search_meta (key, value) VALUES ('chunk_policy_version', '" . ChunkPolicy::VERSION . "')");
        $pdo->exec('CREATE TABLE code_chunks (chunk_id TEXT PRIMARY KEY)');
        unset($pdo);

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertSame('ready', $manifest->references['map']['state']);
        self::assertSame('sha256:current', $manifest->references['map']['snapshot']);
        self::assertSame('stale', $manifest->references['search_index']['state']);
        self::assertSame('sha256:older', $manifest->references['search_index']['snapshot']);
        self::assertSame('.agent-loop/map/search.sqlite', $manifest->references['search_index']['path']);
        self::assertArrayNotHasKey('source', $manifest->references['search_index'], 'A read must not hash the whole search index (#2010).');
        self::assertSame(
            ['path' => '.agent-loop/map/php-symbols.json', 'sha256' => 'sha256:' . hash_file('sha256', $this->root . '/.agent-loop/map/php-symbols.json')],
            $manifest->references['map']['source'],
            'The map reference keeps its digest.',
        );

        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class ChangedFoo {}\n");
        $stale = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertSame('stale', $stale->references['map']['state']);
        self::assertSame('src/Foo.php', $stale->references['map']['stale_entries'][0]['path']);
        self::assertSame('unavailable', $stale->references['search_index']['state']);
    }

    public function testMetadataOnlyScaffoldBoardIsLinkedThroughAgentKanbanResolution(): void
    {
        mkdir($this->root . '/.agent-loop/todo/cards', 0o775, true);
        file_put_contents(
            $this->root . '/.agent-loop/todo/board.md',
            "# Board Metadata\n\n- **Project prefix:** ABC\n",
        );
        file_put_contents($this->root . '/.agent-loop/todo/cards/ABC-123.md', <<<'MD'
# ABC-123: Metadata-only board

- **Ticket:** ABC-123
- **Lane:** READY
- **Status:** Selected

## Agent Task Brief

Prove that agent-loop uses agent-kanban's canonical board resolution.
MD
            . "\n");

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertSame('linked', $manifest->references['board']['state']);
        self::assertSame('READY', $manifest->references['board']['lane']);
        self::assertSame('Selected', $manifest->references['board']['status']);
        self::assertSame('.agent-loop/todo/cards/ABC-123.md', $manifest->references['board']['source']['path']);
        self::assertSame('metadata', $manifest->references['board']['configuration']['mode']);
        self::assertSame(
            '.agent-loop/todo/board.md',
            $manifest->references['board']['configuration']['source']['path'],
        );
    }

    public function testDefaultDoingCardWithoutGovernedLifecycleIsExplicitlyBlocked(): void
    {
        $this->writeActiveBoardCard(['projectPrefix' => 'ABC']);

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertSame('legacy_inferred', $manifest->mode);
        self::assertSame('blocked', $manifest->state);
        self::assertSame('linked', $manifest->references['board']['state']);
        self::assertSame('DOING', $manifest->references['board']['lane']);
        self::assertCount(1, $manifest->disagreements);
        self::assertSame('board.active_without_governed_lifecycle', $manifest->disagreements[0]['code']);
        self::assertSame('agent-loop', $manifest->disagreements[0]['owner']);
        self::assertStringContainsString('DOING', $manifest->disagreements[0]['message']);
        self::assertStringContainsString('no Contract or governed Run', $manifest->disagreements[0]['message']);
        self::assertStringContainsString('Create and approve a Contract', $manifest->disagreements[0]['message']);
        self::assertStringContainsString('board.active_without_governed_lifecycle', $manifest->nextAction);
        self::assertSame('host_work', $manifest->nextActionKind);
    }

    public function testCustomDoingLaneIsNotInterpretedAsLoopLifecycleAuthority(): void
    {
        $this->writeActiveBoardCard([
            'projectPrefix' => 'ABC',
            'lanes' => ['BACKLOG', 'DOING'],
            'transitions' => [
                'BACKLOG' => ['DOING'],
                'DOING' => ['BACKLOG'],
            ],
        ]);

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertSame('legacy_inferred', $manifest->mode);
        self::assertSame('incomplete', $manifest->state);
        self::assertSame('DOING', $manifest->references['board']['lane']);
        self::assertSame([], $manifest->disagreements);
    }

    public function testCompletedRunIsTraceableThroughDurableOwningArtifacts(): void
    {
        [$sessions, $session, $runId] = $this->preparedRun('ok', withReceipt: true);
        $sessions->setStatus($session, SessionStatus::DONE);

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertSame($runId, $manifest->runId);
        self::assertSame('governed', $manifest->mode);
        self::assertSame('complete', $manifest->state);
        self::assertSame('approved', $manifest->references['contract']['state']);
        self::assertSame('current', $manifest->references['approval']['state']);
        self::assertSame('compiled', $manifest->references['recall']['state']);
        self::assertSame('ok', $manifest->references['review']['state']);
        self::assertSame('decided', $manifest->references['learning']['state']);
        self::assertSame('passed', $manifest->references['verification']['state']);
        self::assertSame('none', $manifest->nextAction);
        self::assertSame([], $manifest->disagreements);
    }

    public function testCompletedRunLeavesActiveDefaultCardSurfacedForReconciliationWithoutWeakeningRunCompletion(): void
    {
        $this->writeActiveBoardCard(['projectPrefix' => 'ABC']);
        [$sessions, $session, $runId] = $this->preparedRun('ok', withReceipt: true);
        $sessions->setStatus($session, SessionStatus::DONE);

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertSame($runId, $manifest->runId);
        self::assertSame('governed', $manifest->mode);
        self::assertSame('complete', $manifest->state, 'Completed Run must remain complete.');
        self::assertSame('linked', $manifest->references['board']['state']);
        self::assertSame('DOING', $manifest->references['board']['lane']);
        self::assertCount(1, $manifest->disagreements);
        self::assertSame('board.active_after_run_complete', $manifest->disagreements[0]['code']);
        self::assertSame('agent-kanban', $manifest->disagreements[0]['owner']);
        self::assertStringContainsString('DOING', $manifest->disagreements[0]['message']);
        self::assertStringContainsString('governed Run is complete', $manifest->disagreements[0]['message']);
        self::assertStringContainsString('board.active_after_run_complete', $manifest->nextAction);
        self::assertStringContainsString('agent-kanban', $manifest->nextAction);
        self::assertSame('host_work', $manifest->nextActionKind);
    }

    /** #1406: AmysEcho NG-76/NG-77 ran from approval to close with their cards in READY, and nothing said so. */
    public function testCompletedRunWithCardStillInReadyIsReportedReadOnly(): void
    {
        $this->writeActiveBoardCard(['projectPrefix' => 'ABC'], 'READY');
        [$sessions, $session, $runId] = $this->preparedRun('ok', withReceipt: true);
        $sessions->setStatus($session, SessionStatus::DONE);
        $card = $this->root . '/.agent-loop/todo/cards/ABC-123.md';
        $before = file_get_contents($card);

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertSame($runId, $manifest->runId);
        self::assertSame('complete', $manifest->state, 'Completed Run must remain complete.');
        self::assertSame('READY', $manifest->references['board']['lane']);
        self::assertCount(1, $manifest->disagreements);
        self::assertSame($this->completedCardDisagreement('READY'), $manifest->disagreements[0]);
        self::assertSame($before, file_get_contents($card), 'the projection changes nothing');
    }

    /** #1408: a held card of a Run close would not reconcile names the release, never a close that refuses. */
    public function testAHeldCardOfARunWithoutCloseRecordNamesNoClose(): void
    {
        $this->writeActiveBoardCard(['projectPrefix' => 'ABC'], 'READY');
        $card = $this->root . '/.agent-loop/todo/cards/ABC-123.md';
        file_put_contents($card, str_replace(
            "- **Lane:** READY\n",
            "- **Lane:** READY\n- **Claim:** jane doe|claimed=2026-12-01T12:00:00+00:00|expires=-|rev=" . str_repeat('0', 64) . "\n",
            (string) file_get_contents($card),
        ));
        [$sessions, $session] = $this->preparedRun('ok', withReceipt: true);
        $sessions->setStatus($session, SessionStatus::DONE);

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertSame('complete', $manifest->state);
        self::assertCount(1, $manifest->disagreements);
        $message = $manifest->disagreements[0]['message'];
        self::assertStringContainsString("agent-loop board card release ABC-123 --by='jane doe'", $message, 'the holder is quoted for the shell');
        self::assertStringNotContainsString('workflow close', $message, 'close refuses a Run without a close record');
        self::assertArrayNotHasKey('repair_action', $manifest->disagreements[0]);
    }

    /** #1408: the release command for a held card on a second board names that board. */
    public function testAHeldCardOnASecondBoardNamesTheBoardInTheRelease(): void
    {
        mkdir($this->root . '/.agent-loop/todo/cards', 0o775, true);
        mkdir($this->root . '/.agent-loop/todo/side', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/todo/kanban.config.json', json_encode(['boards' => [
            'main' => ['projectPrefix' => 'MAI', 'cardDirectory' => 'todo/cards'],
            'side' => ['projectPrefix' => 'ABC', 'cardDirectory' => 'todo/side'],
        ]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        file_put_contents($this->root . '/.agent-loop/todo/side/ABC-123.md', "# ABC-123: Held\n\n- **Ticket:** ABC-123\n- **Lane:** DOING\n- **Status:** Selected\n"
            . '- **Claim:** jane|claimed=2026-12-01T12:00:00+00:00|expires=-|rev=' . str_repeat('0', 64) . "\n\n## Agent Task Brief\nBrief.\n");
        [$sessions, $session] = $this->preparedRun('ok', withReceipt: true);
        $sessions->setStatus($session, SessionStatus::DONE);

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertCount(1, $manifest->disagreements, json_encode($manifest->disagreements, JSON_THROW_ON_ERROR));
        self::assertStringContainsString("agent-loop board card release ABC-123 --board='side' --by='jane'", $manifest->disagreements[0]['message']);
    }

    public function testCompletedRunLeavesBlockedDefaultCardSurfacedForReconciliationWithoutWeakeningRunCompletion(): void
    {
        $this->writeActiveBoardCard(['projectPrefix' => 'ABC'], 'BLOCKED');
        [$sessions, $session, $runId] = $this->preparedRun('ok', withReceipt: true);
        $sessions->setStatus($session, SessionStatus::DONE);

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertSame($runId, $manifest->runId);
        self::assertSame('governed', $manifest->mode);
        self::assertSame('complete', $manifest->state, 'Completed Run must remain complete.');
        self::assertSame('linked', $manifest->references['board']['state']);
        self::assertSame('BLOCKED', $manifest->references['board']['lane']);
        self::assertCount(1, $manifest->disagreements);
        self::assertSame('board.active_after_run_complete', $manifest->disagreements[0]['code']);
        self::assertSame('agent-kanban', $manifest->disagreements[0]['owner']);
        self::assertStringContainsString('BLOCKED', $manifest->disagreements[0]['message']);
        self::assertStringContainsString('governed Run is complete', $manifest->disagreements[0]['message']);
        self::assertStringContainsString('board.active_after_run_complete', $manifest->nextAction);
        self::assertStringContainsString('agent-kanban', $manifest->nextAction);
        self::assertSame('host_work', $manifest->nextActionKind);
    }

    /** On a board without an archive, VERIFY is where a completed Run's card belongs (#1406): nothing to report. */
    public function testCompletedRunWithCardInVerifyLaneConvergesToNone(): void
    {
        $this->writeActiveBoardCard(['projectPrefix' => 'ABC']);
        file_put_contents(
            $this->root . '/.agent-loop/todo/cards/ABC-123.md',
            <<<'MD'
# ABC-123: Verified task

- **Ticket:** ABC-123
- **Lane:** VERIFY
- **Status:** In Review

## Agent Task Brief
Testing non-active lane convergence.
MD,
        );
        [$sessions, $session, $runId] = $this->preparedRun('ok', withReceipt: true);
        $sessions->setStatus($session, SessionStatus::DONE);

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertSame($runId, $manifest->runId);
        self::assertSame('complete', $manifest->state);
        self::assertSame('VERIFY', $manifest->references['board']['lane']);
        self::assertSame([], $manifest->disagreements);
        self::assertSame('none', $manifest->nextAction);
        self::assertSame('none', $manifest->nextActionKind);
    }

    public function testCompletedRunWithCustomDoingLaneDoesNotEmitDefaultReconciliationDisagreement(): void
    {
        $this->writeActiveBoardCard([
            'projectPrefix' => 'ABC',
            'lanes' => ['BACKLOG', 'DOING'],
            'transitions' => [
                'BACKLOG' => ['DOING'],
                'DOING' => ['BACKLOG'],
            ],
        ]);
        [$sessions, $session, $runId] = $this->preparedRun('ok', withReceipt: true);
        $sessions->setStatus($session, SessionStatus::DONE);

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertSame($runId, $manifest->runId);
        self::assertSame('complete', $manifest->state);
        self::assertSame('DOING', $manifest->references['board']['lane']);
        self::assertSame([], $manifest->disagreements);
        self::assertSame('none', $manifest->nextAction);
        self::assertSame('none', $manifest->nextActionKind);
    }

    public function testCompletedRunWithCustomBlockedLaneDoesNotInferDefaultReconciliationSemantics(): void
    {
        $this->writeActiveBoardCard([
            'projectPrefix' => 'ABC',
            'lanes' => ['BACKLOG', 'BLOCKED'],
            'transitions' => [
                'BACKLOG' => ['BLOCKED'],
                'BLOCKED' => ['BACKLOG'],
            ],
        ], 'BLOCKED');
        [$sessions, $session, $runId] = $this->preparedRun('ok', withReceipt: true);
        $sessions->setStatus($session, SessionStatus::DONE);

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertSame($runId, $manifest->runId);
        self::assertSame('complete', $manifest->state);
        self::assertSame('BLOCKED', $manifest->references['board']['lane']);
        self::assertSame([], $manifest->disagreements);
        self::assertSame('none', $manifest->nextAction);
        self::assertSame('none', $manifest->nextActionKind);
    }

    public function testLegacyReservedContractApprovalCannotAuthorizeACompletedRunAndCanBeRecovered(): void
    {
        [$sessions, $session] = $this->preparedRun('ok', withReceipt: true);
        $sessions->setStatus($session, SessionStatus::DONE);

        $contracts = new TaskContractStore($this->root);
        $path = $contracts->path('ABC-123');
        $persisted = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($persisted);
        $persisted['approved_by'] = 'standing:spoofed';
        self::assertNotFalse(file_put_contents(
            $path,
            json_encode($persisted, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        ));

        $legacy = $contracts->load('ABC-123');
        self::assertSame(TaskContract::SUPERSEDED, $legacy->status);
        self::assertSame('approved', $persisted['status'], 'The original persisted artifact must not be rewritten.');
        self::assertSame('standing:spoofed', $legacy->approvedBy);
        self::assertFalse($legacy->hasNonReservedApproval());

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');
        self::assertSame('invalid', $manifest->references['contract']['state']);
        self::assertSame('invalid', $manifest->references['approval']['state']);
        self::assertNotSame('complete', $manifest->state);
        self::assertNotSame('ready_to_close', $manifest->state);
        self::assertStringContainsString('standing:', (string) ($manifest->references['approval']['reason'] ?? ''));

        try {
            $contracts->approve('ABC-123', 'named-reviewer', $legacy->revision);
            self::fail('A named approval must not reuse the legacy forged approval.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('revise', $exception->getMessage());
        }

        $revised = $contracts->revise(
            'ABC-123',
            $legacy->goal,
            $legacy->scope,
            $legacy->nonGoals,
            $legacy->validation,
            'named-reviewer',
        );
        self::assertSame(TaskContract::CANDIDATE, $revised->status);
        self::assertSame($legacy->revision + 1, $revised->revision);
        self::assertSame('standing:spoofed', $contracts->supersededRevisions('ABC-123')[0]->approvedBy);

        $approved = $contracts->approve('ABC-123', 'named-reviewer', $revised->revision);
        self::assertTrue($approved->hasNonReservedApproval());
        self::assertSame('current', (new RunManifestProjector($this->root))->project('ABC-123')->references['approval']['state']);
    }

    public function testLegacyReservedContractRecoveryOffersRevisionInsteadOfUnusableApproval(): void
    {
        $this->preparedRun('ok', withReceipt: false);

        $contracts = new TaskContractStore($this->root);
        $contractPath = $contracts->path('ABC-123');
        $contract = json_decode((string) file_get_contents($contractPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($contract);
        $contract['approved_by'] = 'standing:spoofed';
        self::assertNotFalse(file_put_contents(
            $contractPath,
            json_encode($contract, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        ));

        // Model an existing Run originally bound to this exact, pre-upgrade
        // pseudo-actor approval. A stale digest would hide the recovery defect.
        $runPath = (new GovernedRunStore($this->root))->path('ABC-123');
        $run = json_decode((string) file_get_contents($runPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($run);
        self::assertIsArray($run['contract_source'] ?? null);
        $digest = hash_file('sha256', $contractPath);
        self::assertIsString($digest);
        $run['contract_source']['sha256'] = 'sha256:' . $digest;
        self::assertNotFalse(file_put_contents(
            $runPath,
            json_encode($run, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        ));

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertSame([], $manifest->disagreements);
        self::assertSame('invalid', $manifest->references['contract']['state']);
        self::assertSame('invalid', $manifest->references['approval']['state']);
        self::assertSame('incomplete', $manifest->state);
        self::assertSame('host_work', $manifest->nextActionKind);
        self::assertStringContainsString('workflow plan ABC-123', $manifest->nextAction);
        self::assertStringContainsString('--scope <scope-entry-1> --scope <scope-entry-2>', $manifest->nextAction);
        self::assertStringContainsString('preserving every current Contract scope entry', $manifest->nextAction);
        self::assertStringContainsString('--supersede', $manifest->nextAction);
        self::assertStringNotContainsString('workflow approve', $manifest->nextAction);
    }

    public function testLegacyReservedContractCannotPassGovernedRunPreparation(): void
    {
        [, $session] = $this->preparedRun('ok', withReceipt: false);

        $contracts = new TaskContractStore($this->root);
        $path = $contracts->path('ABC-123');
        $persisted = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($persisted);
        $persisted['approved_by'] = 'standing:spoofed';
        self::assertNotFalse(file_put_contents(
            $path,
            json_encode($persisted, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        ));

        $legacy = $contracts->load('ABC-123');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('non-reserved approved Contract');
        ManualProfileLifecycleFixture::run($this->root, $legacy, $session, $this->root . '/.agent-loop/learning');
    }

    public function testFailedReviewCannotProduceCompletedRunOrCloseAction(): void
    {
        [, , $runId] = $this->preparedRun('fail', withReceipt: true);

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertSame($runId, $manifest->runId);
        self::assertSame('blocked', $manifest->state);
        self::assertSame('fail', $manifest->references['review']['state']);
        self::assertSame('agent-loop review blindspots ABC-123', $manifest->nextAction);
    }

    public function testContractRevisionDisagreementBlocksFalseGreenProjection(): void
    {
        $this->preparedRun('ok', withReceipt: false);
        $contracts = new TaskContractStore($this->root);
        $current = $contracts->load('ABC-123');
        $contracts->revise(
            'ABC-123',
            'Changed after Run preparation.',
            $current->scope,
            $current->nonGoals,
            $current->validation,
            'lars',
        );

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertSame('blocked', $manifest->state);
        self::assertSame('candidate', $manifest->references['contract']['state']);
        self::assertSame('run.contract_revision_mismatch', $manifest->disagreements[0]['code']);
        // Fails closed with the same observable blocker. The unapproved newer revision is the pending
        // supersession itself, so the canonical step is its human approval; telling the host to "repair"
        // the mismatch named work it can never do (finding.2026-09-15.dd4221).
        self::assertStringNotContainsString('workflow manifest', $manifest->nextAction);
        self::assertStringContainsString('workflow approve ABC-123', $manifest->nextAction);
        self::assertSame('decision_required', $manifest->nextActionKind);
    }

    public function testRunNewerThanTheContractStillRoutesToRepairNotApproval(): void
    {
        $this->preparedRun('ok', withReceipt: false);
        $contracts = new TaskContractStore($this->root);
        $current = $contracts->load('ABC-123');
        $contracts->revise('ABC-123', 'Changed after Run preparation.', $current->scope, $current->nonGoals, $current->validation, 'lars');
        $runPath = (new GovernedRunStore($this->root))->path('ABC-123');
        $run = json_decode((string) file_get_contents($runPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($run);
        $run['contract_revision'] = 9;
        file_put_contents($runPath, json_encode($run, JSON_THROW_ON_ERROR));

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertSame('run.contract_revision_mismatch', $manifest->disagreements[0]['code']);
        self::assertSame('host_work', $manifest->nextActionKind, 'A Run ahead of its Contract is corruption, not a pending approval.');
    }

    /**
     * @return array<string, mixed> #1406: what a completed Run's card in a board lane is reported as when the
     * Run has no ClosedRunRecord (here: no Learning decision), so workflow close would not reconcile it.
     */
    private function completedCardDisagreement(string $lane): array
    {
        return [
            'code' => 'board.active_after_run_complete',
            'owner' => 'agent-kanban',
            'message' => 'Default Kanban card ABC-123 is still in ' . $lane . ' while governed Run is complete. '
                . 'Reconcile cross-owner task state through agent-kanban by moving or archiving the card.',
        ];
    }

    /** @param array<string, mixed> $config */
    private function writeActiveBoardCard(array $config, string $lane = 'DOING'): void
    {
        mkdir($this->root . '/.agent-loop/todo/cards', 0o775, true);
        file_put_contents(
            $this->root . '/.agent-loop/todo/kanban.config.json',
            json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        );
        file_put_contents(
            $this->root . '/.agent-loop/todo/cards/ABC-123.md',
            sprintf(
                <<<'MD'
# ABC-123: Active without governance

- **Ticket:** ABC-123
- **Lane:** %s
- **Status:** In Progress

## Agent Task Brief

Prove that cross-owner lifecycle disagreement is explicit without inventing Kanban authority.
MD,
                $lane,
            ) . "\n",
        );
    }

    /** @return array{0: SessionStore, 1: Session, 2: string} */
    private function preparedRun(string $reviewStatus, bool $withReceipt): array
    {
        if (!is_dir($this->root . '/src')) {
            mkdir($this->root . '/src', 0o775, true);
        }
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");

        $contracts = new TaskContractStore($this->root);
        $contracts->create(
            'ABC-123',
            'Prove the completed projection.',
            ['src/Foo.php'],
            [],
            ['vendor/bin/phpunit'],
            'lars',
        );
        $contract = $contracts->approve('ABC-123', 'lars', $contracts->load('ABC-123')->revision);
        $snapshot = ImplementationSnapshot::capture($this->root, $contract);

        $sessions = new SessionStore();
        $session = $sessions->create($this->root . '/.agent-loop/sessions', 'ABC-123', by: 'lars');
        $run = ManualProfileLifecycleFixture::run($this->root, $contract, $session, $this->root . '/.agent-loop/learning');

        mkdir($this->root . '/.agent-loop/recall/ABC-123/reviews', 0o775, true);
        file_put_contents(
            $this->root . '/.agent-loop/recall/ABC-123/meta.json',
            json_encode([
                'schema_version' => '1.0',
                'task_id' => 'ABC-123',
                'compilation_id' => 'ABC-123-001',
                'bundle_sha256' => str_repeat('a', 64),
                'selected_guidance' => [],
                'selected_constraints' => [],
                'output_hashes' => [],
            ], JSON_THROW_ON_ERROR),
        );
        $findings = $reviewStatus === 'fail'
            ? [[
                'id' => 'fixture_failure',
                'severity' => 'FAIL',
                'message' => 'Fixture failure.',
                'evidence' => ['Projector fixture evidence.'],
            ]]
            : [];
        file_put_contents(
            $this->root . '/.agent-loop/recall/ABC-123/reviews/ABC-123.blindspots.json',
            json_encode([
                'version' => 2,
                'task_id' => 'ABC-123',
                'status' => $reviewStatus,
                'contract_revision' => $contract->revision,
                'implementation_snapshot' => $snapshot->digest,
                'findings' => $findings,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        );
        if ($reviewStatus === 'ok') {
            $review = (new WorkflowReviewReportReader($this->root))->read('ABC-123');
            self::assertSame('unacknowledged', $review['status']);
            self::assertNotNull($review['sha256']);
            (new ReviewAcknowledgementStore($this->root))->record(
                $run,
                $contract,
                $snapshot,
                $review['sha256'],
                'lars',
            );
        }
        (new RunLearningDecisionStore($this->root . '/.agent-loop/learning'))->record(
            $run->runId,
            RunLearningDecisionStatus::NO_DURABLE_LEARNING,
            'lars',
            'No durable learning from projector fixture.',
        );

        if ($withReceipt) {
            (new RunVerificationReceiptStore($this->root))->record(
                $run,
                $contract,
                $session,
                $snapshot->digest,
                'satisfied',
                [[
                    'command' => 'vendor/bin/phpunit',
                    'status' => 'passed',
                    'exit_code' => 0,
                    'executed_at' => '2026-08-10T20:00:00+00:00',
                    'recorded_by' => 'lars',
                    'duration_ms' => 10,
                ]],
            );
        }

        return [$sessions, $session, $run->runId];
    }

    private function rm(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
    }
}
