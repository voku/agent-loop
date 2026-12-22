<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunPolicyEvaluator;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentSession\SessionStore;

/**
 * GH-1156: a card that already reached VERIFY without any Contract or Run in
 * this checkout (anti-xss `ANTIXSS-1`) used to route `enter` to a fresh PLAN, so a
 * host following `next_action` literally re-planned finished work. Routing now
 * separates new work, completed work whose governance evidence is unavailable,
 * and work a human reopens explicitly, without manufacturing any evidence.
 * The VERIFY case is the default topology's only post-DOING lane.
 */
final class CompletedCardWithoutContractRoutingTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-completed-card-' . bin2hex(random_bytes(4));
        mkdir($this->root . '/.agent-loop/todo/cards', 0o775, true);
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\n\nfinal class Foo {}\n");
        mkdir($this->root . '/.agent-loop/todo/archive', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/todo/kanban.config.json', "{\"projectPrefix\": \"ABC\", \"archiveDirectory\": \"todo/archive\"}\n");
    }

    protected function tearDown(): void
    {
        $this->rm($this->root);
    }

    public function testNewWorkWithoutContractStillRoutesToPlan(): void
    {
        $this->writeCard('BACKLOG', 'Backlog');

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertSame([], $manifest->disagreements);
        self::assertSame('incomplete', $manifest->state);
        self::assertSame('command_template', $manifest->nextActionKind);
        self::assertSame(['workflow', 'plan', 'ABC-123'], array_slice($manifest->nextActionInvocation->arguments ?? [], 0, 3));
    }

    public function testVerifiedCardWithoutGovernanceEvidenceIsReportedMissingInsteadOfPlanned(): void
    {
        $this->writeCard('VERIFY', 'Verified');

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertSame('legacy_inferred', $manifest->mode);
        self::assertSame('blocked', $manifest->state);
        self::assertSame('missing', $manifest->references['contract']['state']);
        self::assertCount(1, $manifest->disagreements);
        self::assertSame(RunManifestProjector::COMPLETED_WITHOUT_GOVERNANCE_EVIDENCE, $manifest->disagreements[0]['code']);
        self::assertArrayNotHasKey('repair_action', $manifest->disagreements[0]);
        self::assertStringContainsString('no Contract, governed Run or verification receipt', $manifest->disagreements[0]['message']);
        self::assertStringContainsString('not reconstructed', $manifest->disagreements[0]['message']);
        self::assertSame('decision_required', $manifest->nextActionKind);
        self::assertNull($manifest->nextActionInvocation);
        self::assertStringNotContainsString('workflow plan ABC-123 --by', $manifest->nextAction);
    }

    public function testEnterOnAVerifiedCardWritesNoEvidenceAndPresentsTheHumanDecision(): void
    {
        $this->writeCard('VERIFY', 'Verified');

        [$exit, $payload] = $this->enter();

        self::assertSame(2, $exit);
        self::assertFalse($payload['mutation_ready']);
        self::assertSame('decision_required', $payload['next_action_kind']);
        self::assertNull($payload['next_action_invocation']);
        self::assertSame('human_authority', $payload['human_decision']['type'] ?? null);
        self::assertSame($payload['next_action'], $payload['human_decision']['card']['subject']['action'] ?? null);
        self::assertStringContainsString('not reconstructed', $payload['next_action']);
        self::assertSame(
            RunManifestProjector::COMPLETED_WITHOUT_GOVERNANCE_EVIDENCE,
            $payload['manifest']['disagreements'][0]['code'] ?? null,
        );
        // Nothing was manufactured: no Contract, Run, Session or receipt.
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/contracts');
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/runs');
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/sessions');
    }

    public function testExplicitReopeningLeavesTheCompletedRouteAndPlanningClearsIt(): void
    {
        $this->writeCard('VERIFY', 'Verified');
        self::assertSame('decision_required', (new RunManifestProjector($this->root))->project('ABC-123')->nextActionKind);

        // A human reopens the work through the board owner. Default topology only allows VERIFY -> DOING.
        self::assertSame(0, $this->cli(['agent-loop', 'board', 'card', 'move', 'ABC-123', '--to=DOING']));
        $reopened = (new RunManifestProjector($this->root))->project('ABC-123');
        self::assertSame(['board.active_without_governed_lifecycle'], array_column($reopened->disagreements, 'code'));

        // Planning the reopened work writes a candidate Contract; nothing is approved by it.
        self::assertSame(0, $this->cli([
            'agent-loop', 'workflow', 'plan', 'ABC-123', '--by', 'test-planner',
            '--goal', 'Reopen the earlier work.', '--file', 'src/Foo.php', '--validation', 'php -l src/Foo.php',
        ]));
        $planned = (new RunManifestProjector($this->root))->project('ABC-123');
        self::assertSame([], $planned->disagreements);
        self::assertSame('decision_required', $planned->nextActionKind);
        self::assertSame(['workflow', 'approve', 'ABC-123'], array_slice($planned->nextActionInvocation->arguments ?? [], 0, 3));
    }

    public function testCompletedDecisionWinsRegardlessOfOrderAndNamesTheBlockersItOutranks(): void
    {
        // GH-1325: the decision used to be found only at index 0 of the code-sorted list.
        $completed = [
            'code' => RunManifestProjector::COMPLETED_WITHOUT_GOVERNANCE_EVIDENCE,
            'owner' => 'agent-loop',
            'message' => 'Card ABC-123 is in VERIFY without governance evidence.',
        ];
        $multipleSessions = [
            'code' => 'session.multiple_active',
            'owner' => 'agent-session',
            'message' => 'Two governed sessions are active.',
            'repair_action' => 'agent-loop session close ABC-123 --status dropped',
        ];

        foreach ([[$completed, $multipleSessions], [$multipleSessions, $completed]] as $disagreements) {
            $evaluation = (new RunPolicyEvaluator())->evaluate(
                'ABC-123',
                'legacy_inferred',
                ['contract' => ['owner' => 'agent-loop', 'state' => 'missing']],
                $disagreements,
            );

            self::assertSame('decision_required', $evaluation->nextActionKind);
            self::assertNull($evaluation->nextActionInvocation);
            self::assertSame(
                'Card ABC-123 is in VERIFY without governance evidence. Also blocked by: session.multiple_active.',
                $evaluation->nextAction,
            );
        }
    }

    public function testEphemeralSessionOnAVerifiedCardGetsTheHumanDecisionInsteadOfASessionClose(): void
    {
        $this->writeCard('VERIFY', 'Verified');
        (new SessionStore())->create($this->root . '/.agent-loop/sessions', 'ABC-123', slug: 'experiment', by: 'tester', ephemeral: true);

        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');

        self::assertSame([RunManifestProjector::COMPLETED_WITHOUT_GOVERNANCE_EVIDENCE], array_column($manifest->disagreements, 'code'));
        self::assertSame('decision_required', $manifest->nextActionKind);
        self::assertNull($manifest->nextActionInvocation);
        self::assertStringNotContainsString('session close', $manifest->nextAction);
    }

    public function testDecisionCardOffersKeepAndReopenWithTheirCommands(): void
    {
        $this->writeCard('VERIFY', 'Verified');

        [, $payload] = $this->enter();

        // enter reports the same blockers as finish, so both build the same card (GH-1325 item 2).
        self::assertSame(RunManifestProjector::COMPLETED_WITHOUT_GOVERNANCE_EVIDENCE, $payload['blockers'][0]['code'] ?? null);
        $choices = $payload['human_decision']['card']['choices'] ?? [];
        self::assertSame(['keep_completed', 'reopen'], array_column($choices, 'id'));
        self::assertSame(
            ['agent-loop board card archive ABC-123 --disposition=completed', 'agent-loop board card move ABC-123 --to=DOING'],
            array_column($choices, 'command'),
        );
    }

    public function testArchivingAsCompletedStopsTheQuestionWithoutWritingEvidence(): void
    {
        $this->writeCard('VERIFY', 'Verified');
        self::assertSame(0, $this->cli(['agent-loop', 'board', 'card', 'archive', 'ABC-123', '--disposition=completed']));

        foreach ([1, 2] as $attempt) {
            $manifest = (new RunManifestProjector($this->root))->project('ABC-123');
            self::assertSame(RunManifestProjector::ARCHIVED_COMPLETED, $manifest->references['board']['state'], (string) $attempt);
            self::assertSame('completed', $manifest->references['board']['archive_disposition']);
            self::assertSame([], $manifest->disagreements);
            self::assertSame('none', $manifest->nextAction);
            self::assertSame('none', $manifest->nextActionKind);
            self::assertNull($manifest->nextActionInvocation);
        }
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/contracts');
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/runs');

        // Restoring the card brings the question back; nothing was decided for Loop.
        self::assertSame(0, $this->cli(['agent-loop', 'board', 'card', 'restore', 'ABC-123']));
        self::assertSame(
            [RunManifestProjector::COMPLETED_WITHOUT_GOVERNANCE_EVIDENCE],
            array_column((new RunManifestProjector($this->root))->project('ABC-123')->disagreements, 'code'),
        );
    }

    public function testDroppedOrUnspecifiedArchiveIsNotReadAsCompleted(): void
    {
        foreach ([['--disposition=dropped'], []] as $options) {
            $this->writeCard('VERIFY', 'Verified');
            self::assertSame(0, $this->cli(['agent-loop', 'board', 'card', 'archive', 'ABC-123', ...$options]));

            $manifest = (new RunManifestProjector($this->root))->project('ABC-123');
            self::assertSame('not_linked', $manifest->references['board']['state']);
            self::assertNotSame('none', $manifest->nextActionKind);

            unlink($this->root . '/.agent-loop/todo/archive/ABC-123.md');
        }
    }

    /** @param list<string> $argv */
    private function cli(array $argv): int
    {
        $cwd = getcwd();
        chdir($this->root);
        ob_start();
        try {
            return (new Dispatcher($this->root))->run($argv);
        } finally {
            ob_end_clean();
            if (is_string($cwd)) {
                chdir($cwd);
            }
        }
    }

    /** @return array{0: int, 1: array<string, mixed>} */
    private function enter(): array
    {
        $cwd = getcwd();
        chdir($this->root);
        ob_start();
        try {
            $exit = (new HostFrontDoorApplication($this->root))->run('enter', ['ABC-123', '--details', '--format=json']);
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

    private function writeCard(string $lane, string $status): void
    {
        file_put_contents(
            $this->root . '/.agent-loop/todo/cards/ABC-123.md',
            "# ABC-123: Earlier work\n\n- **Ticket:** ABC-123\n- **Lane:** {$lane}\n- **Status:** {$status}\n\n## Agent Task Brief\n\nWork recorded on the board only.\n",
        );
    }

    private function rm(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
