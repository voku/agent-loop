<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use DateTimeImmutable;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\RunPolicyEvaluation;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowCoordinationProjector;
use voku\AgentLoop\Workflow\WorkflowExecutionProfileCommand;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;
use voku\AgentLoop\Workflow\WorkflowStatusCommand;

/**
 * `workflow status --all` (#1406): the read-only coordination view over every task an owner knows of.
 */
final class WorkflowStatusAllCommandTest extends TestCase
{
    private const string REVISION = '0000000000000000000000000000000000000000000000000000000000000000';

    private string $root;
    private string $baseCommit;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-status-all-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/.agent-loop/todo/cards', 0o775, true);
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/\n");
        file_put_contents($this->root . '/.agent-loop/todo/kanban.config.json', json_encode([
            'projectPrefix' => 'KAN',
            'cardDirectory' => 'todo/cards',
            'lanes' => ['BACKLOG', 'READY', 'DOING', 'VERIFY', 'BLOCKED'],
            'transitions' => ['BACKLOG' => ['READY'], 'READY' => ['DOING'], 'DOING' => ['VERIFY', 'BLOCKED'], 'VERIFY' => ['DOING'], 'BLOCKED' => ['READY']],
        ], JSON_THROW_ON_ERROR));
        $git = 'git -C ' . escapeshellarg($this->root);
        exec("$git init -q && $git config user.email x@y.test && $git config user.name X && $git config commit.gpgsign false && $git add . && $git commit -qm base", $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
        $this->baseCommit = trim((string) shell_exec("$git rev-parse HEAD"));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testTheTextViewReadsGermanWhileTokensAndTheAgentLineStayEnglish(): void
    {
        $this->card('KAN-3', 'READY', 'agent-a|claimed=2026-01-01T00:00:00+00:00|expires=2026-01-02T00:00:00+00:00|rev=' . self::REVISION);
        $this->card('KAN-4', 'READY', null);
        $this->plan('KAN-4');
        $this->approveAndEnter('KAN-4');
        $this->card('KAN-4', 'DOING', 'agent-b|claimed=2026-01-01T00:00:00+00:00|expires=-|rev=' . self::REVISION);
        [, $englishJson] = $this->workflowStatus(['--all', '--format=json']);
        [, $englishText] = $this->workflowStatus(['--all']);
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode(['prompting' => ['language' => 'de']], JSON_THROW_ON_ERROR));
        $this->plan('KAN-1');

        [$exit, $text] = $this->workflowStatus(['--all']);

        self::assertSame(0, $exit, $text);
        self::assertMatchesRegularExpression('/^Koordination im Arbeitsbereich \(beobachtet \S+\)\n  Host-Laufzeit und Arbeitsbereich: unbekannt\. /', $text);
        foreach ([
            "\nMenschliche Entscheidung erforderlich (1):\n  - KAN-1 (Run task:KAN-1:planned, Revision 1)\n      nächster Schritt [decision_required]: agent-loop workflow approve KAN-1 ",
            // The question comes from the brief in its language; the line that sends the agent to the brief stays English, like the next action and every token.
            "\n      Entscheidung: Contract KAN-1 Revision 1 freigeben?\n      ask from the brief: agent-loop workflow status KAN-1 (--format=json: human_decision.brief)\n",
            "\nAusführbar oder reparierbar (2):\n",
            '  - KAN-3 (Run task:KAN-3:unplanned, Karte READY)',
            'Claim: "agent-a" seit 2026-01-01T00:00:00+00:00, läuft ab 2026-01-02T00:00:00+00:00 (abgelaufen)',
            'Claim: "agent-b" seit 2026-01-01T00:00:00+00:00, ohne Ablauf',
            "\nBlockiert (0):\n",
            "\nAbgeschlossen (0):\n",
            "\nUnbekannt (0):\n",
        ] as $german) {
            self::assertStringContainsString($german, $text);
        }
        self::assertMatchesRegularExpression('/  - KAN-4 \(Run run:KAN-4:\S+, Revision 1, Karte DOING\)\n/', $text);
        self::assertMatchesRegularExpression('/      Session \S+: active, beansprucht von "lars", aktualisiert \S+\n/', $text);
        self::assertStringNotContainsString('Human decision required', $text);
        self::assertStringNotContainsString(', no expiry', $text);

        // Without KAN-1's decision card, which carries its own language, the JSON view is the same in German.
        exec('rm -rf ' . escapeshellarg($this->root . '/.agent-loop/contracts/KAN-1'));
        [, $germanJson] = $this->workflowStatus(['--all', '--format=json']);
        $withoutTime = static fn (string $json): string => (string) preg_replace('/"observed_at":\s*"[^"]+"/', '', $json);
        self::assertSame($withoutTime($englishJson), $withoutTime($germanJson));
        self::assertStringStartsWith('Workspace coordination (observed ', $englishText);
        self::assertStringContainsString(', no expiry', $englishText);
    }

    public function testEveryKnownTaskLandsInOneGroupAgreeingWithItsTaskViewAndNothingIsWritten(): void
    {
        // KAN-1: planned, not approved: the human decides.
        $this->plan('KAN-1');
        // KAN-2: approved and entered: runnable, while KAN-1's decision is pending.
        $this->card('KAN-2', 'READY', null);
        $this->plan('KAN-2');
        $this->approveAndEnter('KAN-2');
        // KAN-3: a board card nobody has planned yet, with an expired claim.
        $this->card('KAN-3', 'READY', 'agent-a|claimed=2026-01-01T00:00:00+00:00|expires=2026-01-02T00:00:00+00:00|rev=' . self::REVISION);
        // KAN-4: an entered Run whose card holds a claim without expiry.
        $this->card('KAN-4', 'READY', null);
        $this->plan('KAN-4');
        $this->approveAndEnter('KAN-4');
        $this->card('KAN-4', 'DOING', 'agent-b|claimed=2026-01-01T00:00:00+00:00|expires=-|rev=' . self::REVISION);
        // KAN-5: a Run whose Contract no longer parses: listed, as unknown, with the owner's error.
        $this->card('KAN-5', 'READY', null);
        $this->plan('KAN-5');
        $this->approveAndEnter('KAN-5');
        foreach (glob($this->root . '/.agent-loop/contracts/KAN-5/*.json') ?: [] as $contractFile) {
            file_put_contents($contractFile, '{');
        }
        // A Contract directory whose name is no task id: unknown, never skipped.
        mkdir($this->root . '/.agent-loop/contracts/bad id');

        $before = $this->agentLoopFiles();
        [$exit, $first] = $this->workflowStatus(['--all', '--details', '--format=json']);
        [, $second] = $this->workflowStatus(['--all', '--details', '--format', 'json']);
        [$textExit, $text] = $this->workflowStatus(['--all']);
        self::assertSame($before, $this->agentLoopFiles(), 'workflow status --all must not write anything');

        self::assertSame(0, $exit, $first);
        self::assertSame(0, $textExit, $text);
        $view = json_decode($first, true, 512, JSON_THROW_ON_ERROR);
        $again = json_decode($second, true, 512, JSON_THROW_ON_ERROR);
        unset($view['observed_at'], $again['observed_at']);
        self::assertSame($view, $again, 'Two runs agree apart from observed_at.');

        self::assertSame(['unknown', 'unknown'], [$view['host_runtime'], $view['workspace_attribution']]);
        $groupOf = [];
        $entries = [];
        foreach ($view['groups'] as $group => $list) {
            foreach ($list as $entry) {
                self::assertArrayNotHasKey($entry['task_id'], $groupOf, $entry['task_id'] . ' appears once');
                $groupOf[$entry['task_id']] = $group;
                $entries[$entry['task_id']] = $entry;
            }
        }
        ksort($groupOf);
        self::assertSame([
            'KAN-1' => WorkflowCoordinationProjector::HUMAN_DECISION,
            'KAN-2' => WorkflowCoordinationProjector::RUNNABLE_OR_REPAIRABLE,
            'KAN-3' => WorkflowCoordinationProjector::RUNNABLE_OR_REPAIRABLE,
            'KAN-4' => WorkflowCoordinationProjector::RUNNABLE_OR_REPAIRABLE,
            'KAN-5' => WorkflowCoordinationProjector::UNKNOWN,
            'bad id' => WorkflowCoordinationProjector::UNKNOWN,
        ], $groupOf);

        foreach (['KAN-1', 'KAN-2', 'KAN-3', 'KAN-4'] as $taskId) {
            [, $single] = $this->workflowStatus([$taskId, '--details', '--format=json']);
            $single = json_decode($single, true, 512, JSON_THROW_ON_ERROR);
            $policy = $single['policy'];
            self::assertSame(
                [$policy['state'], $policy['next_action_kind'], $policy['next_action'], $policy['blockers']],
                [$entries[$taskId]['state'], $entries[$taskId]['next_action_kind'], $entries[$taskId]['next_action'], $entries[$taskId]['blockers']],
                $taskId . ': the project view repeats the task view',
            );
            self::assertSame($single['human_decision'] ?? null, $entries[$taskId]['human_decision'], $taskId . ': both views carry the same decision, or none');
        }
        self::assertSame($before, $this->agentLoopFiles(), 'workflow status <task-id> must not write anything either');

        $decision = $entries['KAN-1']['human_decision'];
        self::assertSame('contract_approval', $decision['type']);
        self::assertSame('Decision: Approve Contract KAN-1 revision 1?', $decision['brief']['lines'][0], 'An app shows every decision without another call.');
        [, $short] = $this->workflowStatus(['--all', '--format=json']);
        $listed = $this->entries(json_decode($short, true, 512, JSON_THROW_ON_ERROR));
        self::assertSame(['brief' => ['question' => 'Approve Contract KAN-1 revision 1?'], 'type' => 'contract_approval'], $listed['KAN-1']['human_decision'], 'An agent reads the list for what waits, not each brief.');
        self::assertSame(array_diff_key($entries['KAN-1'], ['human_decision' => 1]), array_diff_key($listed['KAN-1'], ['human_decision' => 1]));
        self::assertSame($entries['KAN-3'], $listed['KAN-3']);
        self::assertContains('Goal: Coordinate KAN-1.', $decision['brief']['lines']);
        self::assertStringContainsString('it grants no authority', $view['note']);
        self::assertStringContainsString('read its brief with `workflow status <task-id>` first', $view['note']);
        self::assertContains('approve', array_column($decision['card']['choices'], 'id'));
        self::assertSame(1, $decision['subject']['contract_revision'], 'The decision subject is shown, not only its commands.');
        self::assertSame(1, $entries['KAN-1']['contract_revision']);
        self::assertSame('Coordinate KAN-1.', $entries['KAN-1']['title'], 'Without a card the goal of the Contract names the task.');
        self::assertSame(['Coordinate', 'Coordinate', null], [$entries['KAN-3']['title'], $entries['KAN-4']['title'], $entries['bad id']['title']]);

        self::assertSame(['card_id' => 'KAN-3', 'lane' => 'READY'], array_intersect_key($entries['KAN-3']['board'], ['card_id' => 1, 'lane' => 1]));
        self::assertSame(['agent-a', true], [$entries['KAN-3']['claim']['actor'], $entries['KAN-3']['claim']['expired']]);
        self::assertSame([], $entries['KAN-3']['sessions'], 'No Session is a fact of its own, not a stopped agent.');
        self::assertSame(['agent-b', null, false], [$entries['KAN-4']['claim']['actor'], $entries['KAN-4']['claim']['expires_at'], $entries['KAN-4']['claim']['expired']]);
        self::assertNotSame([], $entries['KAN-4']['sessions']);
        foreach ($entries as $taskId => $entry) {
            self::assertStringNotContainsString('takeover', (string) $entry['next_action'], $taskId);
            self::assertStringNotContainsString(' claim ', (string) $entry['next_action'], $taskId);
        }

        self::assertIsString($entries['KAN-5']['error']);
        self::assertNull($entries['KAN-5']['next_action']);
        self::assertStringContainsString('Invalid workflow task id', (string) $entries['bad id']['error']);

        self::assertStringContainsString("Human decision required (1):\n  - KAN-1", $text);
        self::assertStringContainsString('claim: "agent-a" since 2026-01-01T00:00:00+00:00, expires 2026-01-02T00:00:00+00:00 (expired)', $text);
        self::assertStringContainsString('claim: "agent-b" since 2026-01-01T00:00:00+00:00, no expiry', $text);
        self::assertStringContainsString('Host runtime and workspace: unknown.', $text);
        self::assertStringContainsString(
            "      Decision: Approve Contract KAN-1 revision 1?\n      ask from the brief: agent-loop workflow status KAN-1 (--format=json: human_decision.brief)\n",
            $text,
        );
        self::assertStringNotContainsString('Coordinate KAN-1.', $text, 'The list names the question; the rest of the brief is not repeated per task.');
        self::assertStringNotContainsString('Approve: ', $text, 'Choices are only shown with the rest of the brief.');
    }

    public function testAQuestionThatWrapsIsListedWithAllItsRows(): void
    {
        $taskId = 'KAN-' . str_repeat('long-', 13) . 'id';
        $this->plan($taskId);

        $lines = $this->entries($this->statusView())[$taskId]['human_decision']['brief']['lines'];
        [, $text] = $this->workflowStatus(['--all']);

        self::assertSame(['Decision: Approve Contract', '  ' . $taskId . ' revision 1?'], array_slice($lines, 0, 2));
        self::assertStringContainsString(
            "      Decision: Approve Contract\n        " . $taskId . " revision 1?\n      ask from the brief: agent-loop workflow status " . $taskId . ' (--format=json',
            $text,
        );
    }

    public function testATaskWhoseDecisionCannotBeReadIsUnknownInTheListAndNamedInItsOwnView(): void
    {
        // Without a board, only the approval's delta reads the archived revisions; the lifecycle state does not.
        unlink($this->root . '/.agent-loop/todo/kanban.config.json');
        $this->plan('KAN-1');
        mkdir($this->root . '/.agent-loop/contracts/KAN-1/history');
        file_put_contents($this->root . '/.agent-loop/contracts/KAN-1/history/contract.001.json', '{');

        $view = $this->statusView();
        [$exit, $single] = $this->workflowStatus(['KAN-1', '--details', '--format=json']);

        self::assertSame(['KAN-1'], array_column($view['groups'][WorkflowCoordinationProjector::UNKNOWN], 'task_id'));
        $entry = $view['groups'][WorkflowCoordinationProjector::UNKNOWN][0];
        self::assertNull($entry['human_decision']);
        self::assertSame(0, $exit, $single);
        self::assertSame($entry['error'], 'The pending decision could not be read: ' . json_decode($single, true, 512, JSON_THROW_ON_ERROR)['human_decision_error']);
    }

    public function testTheViewAsksGitForHeadOnceForAllPendingApprovals(): void
    {
        // voku/agent-ui#256: every pending Contract approval names HEAD, and asking git once per approval made the view
        // start one subprocess per task. The view now asks once; each approval still names the same HEAD.
        foreach (['KAN-1', 'KAN-2', 'KAN-3'] as $taskId) {
            $this->card($taskId, 'READY', null);
            $this->plan($taskId);
        }
        $reads = 0;
        $reader = function () use (&$reads): ?string {
            ++$reads;

            return GitWorkTree::headCommit($this->root);
        };
        $now = new DateTimeImmutable('2026-12-10T12:00:00+00:00');

        $view = (new WorkflowCoordinationProjector($this->root, $reader))->project($now);

        self::assertSame(1, $reads, 'One HEAD read for the whole view, not one per approval.');
        $decisions = $view['groups'][WorkflowCoordinationProjector::HUMAN_DECISION];
        self::assertSame(['KAN-1', 'KAN-2', 'KAN-3'], array_column($decisions, 'task_id'));
        foreach ($decisions as $entry) {
            self::assertSame('contract_approval', $entry['human_decision']['type'], $entry['task_id']);
            self::assertSame($this->baseCommit, $entry['human_decision']['subject']['head_commit'], $entry['task_id']);
        }
        self::assertSame((new WorkflowCoordinationProjector($this->root))->project($now), $view, 'The view is the one that asks git per approval.');
    }

    public function testOneViewWalksTheBoardTreeOnceForItsBoardAndEveryPendingDecision(): void
    {
        // voku/agent-ui#256: the view's own board read and the task-validity reads behind every pending decision walked
        // the board tree up to three times per task. One view now walks once, and the next view walks again.
        foreach (['KAN-1', 'KAN-2', 'KAN-3'] as $taskId) {
            $this->card($taskId, 'READY', null);
            $this->plan($taskId);
        }
        $walks = 0;
        $resolver = function () use (&$walks): string {
            ++$walks;

            return (new ProjectLayout($this->root))->boardRoot();
        };
        $now = new DateTimeImmutable('2026-12-10T12:00:00+00:00');
        $projector = new WorkflowCoordinationProjector($this->root, null, $resolver);

        $view = $projector->project($now);

        self::assertSame(1, $walks, 'One walk for the board and three pending decisions.');
        self::assertSame(['KAN-1', 'KAN-2', 'KAN-3'], array_column($view['groups'][WorkflowCoordinationProjector::HUMAN_DECISION], 'task_id'));
        self::assertSame((new WorkflowCoordinationProjector($this->root))->project($now), $view, 'The view is the one without a counting resolver.');

        $projector->project($now);
        self::assertSame(2, $walks, 'The next view walks again.');
    }

    public function testEachViewWalksTheBoardTreeAgainAndRefusesALink(): void
    {
        // voku/agent-ui#256: a view resolves the board root once for all its pending decisions, and only for itself.
        // A link added between two views is refused by the second one, as before.
        $this->card('KAN-1', 'READY', null);
        $this->plan('KAN-1');
        $now = new DateTimeImmutable('2026-12-10T12:00:00+00:00');
        $first = (new WorkflowCoordinationProjector($this->root))->project($now);
        self::assertSame(['KAN-1'], array_column($first['groups'][WorkflowCoordinationProjector::HUMAN_DECISION], 'task_id'));
        self::assertSame([], $first['unreadable_sources']);

        $outside = $this->root . '-outside.md';
        file_put_contents($outside, "# Not a card\n");
        try {
            self::assertTrue(symlink($outside, $this->root . '/.agent-loop/todo/cards/KAN-2.md'));
            $second = (new WorkflowCoordinationProjector($this->root))->project($now);
        } finally {
            unlink($outside);
        }

        self::assertSame([['source' => 'board', 'error' => 'Board tree must not contain symbolic links.']], $second['unreadable_sources']);
        self::assertSame([], $second['groups'][WorkflowCoordinationProjector::HUMAN_DECISION], 'No decision is presented from a refused board.');
        self::assertStringContainsString('symbolic links', (string) $second['groups'][WorkflowCoordinationProjector::UNKNOWN][0]['error']);
    }

    public function testCardsOnEveryBoardAppearAndUnreadableSessionsOrNamesAreListedWithoutHidingThem(): void
    {
        mkdir($this->root . '/.agent-loop/todo/ops', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/todo/kanban.config.json', json_encode(['boards' => [
            'main' => ['projectPrefix' => 'KAN', 'cardDirectory' => 'todo/cards'],
            'ops' => ['projectPrefix' => 'OPS', 'cardDirectory' => 'todo/ops'],
        ]], JSON_THROW_ON_ERROR));
        $this->card('KAN-1', 'READY', null);
        file_put_contents(
            $this->root . '/.agent-loop/todo/ops/OPS-1.md',
            "# OPS-1: Coordinate\n\n- **Ticket:** OPS-1\n- **Lane:** DOING\n- **Status:** Selected\n- **Claim:** agent-c|claimed=2026-01-01T00:00:00+00:00|expires=-|rev="
            . self::REVISION . "\n\n## Agent Task Brief\n\nCoordinate the work.\n",
        );
        mkdir($this->root . '/.agent-loop/contracts/bad' . "\xFF", 0o775, true);
        mkdir($this->root . '/.agent-loop/sessions/broken', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/sessions/broken/session.json', '{');

        [$exit, $json] = $this->workflowStatus(['--format=json', '--all']);

        self::assertSame(0, $exit, $json);
        $view = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $entries = [];
        foreach ($view['groups'] as $list) {
            foreach ($list as $entry) {
                $entries[$entry['task_id']] = $entry;
            }
        }
        self::assertSame(['KAN-1', 'OPS-1'], array_keys($entries));
        self::assertSame('DOING', $entries['OPS-1']['board']['lane']);
        self::assertSame('agent-c', $entries['OPS-1']['claim']['actor']);
        self::assertContains('sessions', array_column($view['unreadable_sources'], 'source'));
        self::assertContains('Contract directory name is not valid UTF-8: bad\\xFF', array_column($view['unreadable_sources'], 'error'));
        self::assertStringStartsWith('broken: ', $view['unreadable_sources'][array_search('sessions', array_column($view['unreadable_sources'], 'source'), true)]['error']);
    }

    public function testASessionOfAnUnsupportedSchemaVersionIsListedWithoutHidingTheOthers(): void
    {
        $this->card('KAN-4', 'READY', null);
        $this->plan('KAN-4');
        $this->approveAndEnter('KAN-4');
        mkdir($this->root . '/.agent-loop/sessions/future', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/sessions/future/session.json', '{"schema_version":"99.0"}');

        $view = $this->statusView();

        self::assertNotSame([], $this->entries($view)['KAN-4']['sessions'], 'The readable Session still shows.');
        self::assertContains(
            ['error' => 'future: schema version 99.0 is not one this agent-session reads', 'source' => 'sessions'],
            $view['unreadable_sources'],
        );
    }

    public function testTheSameCardIdOnTwoBoardsIsReportedNotSilentlyDropped(): void
    {
        $this->twoBoards();
        $this->card('KAN-1', 'READY', null);
        $this->boardCard('ops', 'KAN-1', 'DOING');

        $view = $this->statusView();

        self::assertContains('Card id KAN-1 exists on boards main and ops; the task shows the card from ops.', array_column($view['unreadable_sources'], 'error'));
        self::assertSame('DOING', $this->entries($view)['KAN-1']['board']['lane']);
    }

    public function testATaskWhoseOnlyTraceIsAnUnparseableCardIsListedAsUnknown(): void
    {
        $this->card('KAN-1', 'READY', null);
        $this->card('KAN-2', 'NOT-A-LANE', null);

        $view = $this->statusView();

        $entries = $this->entries($view);
        self::assertSame(['KAN-1', 'KAN-2'], array_keys($entries));
        self::assertStringStartsWith('The card of this task could not be read: ', (string) $entries['KAN-2']['error']);
        self::assertSame(['KAN-2'], array_column($view['groups']['unknown'], 'task_id'));
        self::assertNotContains('KAN-1', array_column($view['groups']['unknown'], 'task_id'));
        self::assertNotSame([], $view['unreadable_sources']);
    }

    public function testAWholeUnreadableSourceIsListedAndTheOtherSourcesStillShow(): void
    {
        $this->card('KAN-1', 'READY', null);
        // A file where the Contract directory belongs: the whole source fails, not one entry of it.
        file_put_contents($this->root . '/.agent-loop/contracts', 'not a directory');

        $view = $this->statusView();

        self::assertSame(['KAN-1'], array_keys($this->entries($view)));
        self::assertContains('contracts', array_column($view['unreadable_sources'], 'source'));
    }

    public function testOwnerTextWithInvalidBytesIsolatesOnlyItsTask(): void
    {
        // KAN-1's card holds an invalid byte that its owner repeats in the task's blocker and next action.
        $this->card('KAN-1', 'DO' . "\xFF" . 'ING', null);
        $this->plan('KAN-1');
        $this->card('KAN-2', 'READY', null);
        $this->plan('KAN-2');

        [$exit, $json] = $this->workflowStatus(['--all', '--format=json']);
        [$textExit, $text] = $this->workflowStatus(['--all']);

        self::assertSame(0, $exit, $json);
        self::assertSame(0, $textExit, $text);
        self::assertTrue(mb_check_encoding($text, 'UTF-8'), 'The text view prints valid UTF-8.');
        $view = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['KAN-2'], array_column($view['groups'][WorkflowCoordinationProjector::HUMAN_DECISION], 'task_id'), 'The healthy task keeps its group.');
        self::assertSame(['KAN-1'], array_column($view['groups'][WorkflowCoordinationProjector::UNKNOWN], 'task_id'));
        $isolated = $view['groups'][WorkflowCoordinationProjector::UNKNOWN][0];
        self::assertStringContainsString('not valid UTF-8', (string) $isolated['error']);
        self::assertStringContainsString('workflow status KAN-1', (string) $isolated['error']);
        self::assertNull($isolated['next_action']);
        self::assertSame([], $isolated['blockers']);
    }

    public function testADigitsOnlyTaskIdStaysAStringNextToAnOrdinaryOne(): void
    {
        // #1406: PHP turns the array key "123" into int 123; the JSON task_id must stay the string the owner uses.
        $this->plan('123');
        $this->plan('KAN-7');
        $before = $this->agentLoopFiles();

        [$exit, $json] = $this->workflowStatus(['--all', '--format=json']);

        self::assertSame(0, $exit, $json);
        $view = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $entries = array_merge(...array_values($view['groups']));
        $ids = array_column($entries, 'task_id');
        sort($ids, SORT_STRING);
        self::assertSame(['123', 'KAN-7'], $ids);
        $digits = array_values(array_filter($entries, static fn (array $entry): bool => $entry['task_id'] === '123'))[0];
        self::assertSame('decision_required', $digits['next_action_kind']);
        self::assertNotNull($digits['human_decision']);
        self::assertSame($before, $this->agentLoopFiles());
    }

    public function testAnEmptyWorkspaceListsNothingAndSucceeds(): void
    {
        [$exit, $json] = $this->workflowStatus(['--all', '--format=json']);

        self::assertSame(0, $exit, $json);
        $view = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertEquals(array_fill_keys(WorkflowCoordinationProjector::GROUPS, 0), $view['counts']);
        self::assertSame([], $view['unreadable_sources']);
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function refusedOptions(): iterable
    {
        yield 'expect' => [['--all', '--expect', 'complete', '--format=json'], 'cannot be combined with --all'];
        yield 'unknown option' => [['--all', '--workspace', '/tmp', '--format=json'], 'Unknown option: --workspace'];
        // An argument that is not valid UTF-8 still gets the JSON error object, not an uncaught JsonException (#1406).
        yield 'option that is not UTF-8' => [['--all', "--x\xff", '--format=json'], "Unknown option: --x\u{FFFD}"];
    }

    /** @param list<string> $args */
    #[DataProvider('refusedOptions')]
    public function testOptionsThatDoNotFitAProjectViewAreRefused(array $args, string $message): void
    {
        [$exit, $json] = $this->workflowStatus($args);

        self::assertSame(1, $exit);
        $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['error', 'project'], [$payload['status'], $payload['scope']]);
        self::assertStringContainsString($message, $payload['error']);
    }

    public function testToonIsRefusedWithAFailureAndNoView(): void
    {
        [$exit, $output] = $this->workflowStatus(['--all', '--format=toon']);

        self::assertSame(1, $exit);
        self::assertSame('', $output, 'The refusal goes to STDERR; no view is printed.');
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function policies(): iterable
    {
        yield 'decision outranks the state' => ['blocked', RunPolicyEvaluation::KIND_DECISION_REQUIRED, WorkflowCoordinationProjector::HUMAN_DECISION];
        yield 'blocked' => ['blocked', RunPolicyEvaluation::KIND_COMMAND, WorkflowCoordinationProjector::BLOCKED];
        yield 'incomplete' => ['incomplete', RunPolicyEvaluation::KIND_HOST_WORK, WorkflowCoordinationProjector::RUNNABLE_OR_REPAIRABLE];
        yield 'experiment' => ['experiment', RunPolicyEvaluation::KIND_COMMAND, WorkflowCoordinationProjector::RUNNABLE_OR_REPAIRABLE];
        yield 'ready to close' => ['ready_to_close', RunPolicyEvaluation::KIND_COMMAND_TEMPLATE, WorkflowCoordinationProjector::RUNNABLE_OR_REPAIRABLE];
        yield 'complete' => ['complete', RunPolicyEvaluation::KIND_NONE, WorkflowCoordinationProjector::COMPLETED];
        yield 'retired' => ['retired', RunPolicyEvaluation::KIND_NONE, WorkflowCoordinationProjector::COMPLETED];
        yield 'a new state is unknown, not guessed' => ['paused', RunPolicyEvaluation::KIND_COMMAND, WorkflowCoordinationProjector::UNKNOWN];
    }

    #[DataProvider('policies')]
    public function testTheGroupFollowsOnlyThePolicy(string $state, string $kind, string $group): void
    {
        self::assertSame($group, WorkflowCoordinationProjector::group(new RunPolicyEvaluation($state, false, false, [], 'x', $kind)));
    }

    private function plan(string $taskId): void
    {
        ob_start();
        try {
            (new WorkflowPlanCommand($this->root))->run([
                $taskId, '--by', 'lars', '--file', 'src/Foo.php', '--goal', 'Coordinate ' . $taskId . '.',
                '--validation', 'php -l src/Foo.php', '--base-commit', $this->baseCommit,
            ]);
        } finally {
            ob_end_clean();
        }
    }

    private function approveAndEnter(string $taskId): void
    {
        ob_start();
        try {
            $revision = (new TaskContractStore($this->root))->load($taskId)->revision;
            (new WorkflowApproveCommand($this->root))->run([$taskId, '--revision', (string) $revision, '--by', 'lars']);
            (new WorkflowExecutionProfileCommand($this->root))->run([$taskId, '--profile', 'surgical', '--by', 'lars']);
            (new HostFrontDoorCommand($this->root))->run('enter', [$taskId, '--format=json']);
        } finally {
            ob_end_clean();
        }
    }

    private function twoBoards(): void
    {
        mkdir($this->root . '/.agent-loop/todo/ops', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/todo/kanban.config.json', json_encode(['boards' => [
            'main' => ['projectPrefix' => 'KAN', 'cardDirectory' => 'todo/cards'],
            'ops' => ['projectPrefix' => 'KAN', 'cardDirectory' => 'todo/ops'],
        ]], JSON_THROW_ON_ERROR));
    }

    private function boardCard(string $directory, string $taskId, string $lane): void
    {
        file_put_contents(
            $this->root . '/.agent-loop/todo/' . $directory . '/' . $taskId . '.md',
            '# ' . $taskId . ": Coordinate\n\n- **Ticket:** " . $taskId . "\n- **Lane:** " . $lane . "\n- **Status:** Selected\n\n## Agent Task Brief\n\nCoordinate the work.\n",
        );
    }

    /** @return array<string, mixed> */
    private function statusView(): array
    {
        [$exit, $json] = $this->workflowStatus(['--format=json', '--all', '--details']);
        self::assertSame(0, $exit, $json);

        return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, mixed> $view
     * @return array<string, array<string, mixed>>
     */
    private function entries(array $view): array
    {
        $entries = [];
        foreach ($view['groups'] as $list) {
            foreach ($list as $entry) {
                $entries[$entry['task_id']] = $entry;
            }
        }
        ksort($entries);

        return $entries;
    }

    private function card(string $taskId, string $lane, ?string $claim): void
    {
        file_put_contents(
            $this->root . '/.agent-loop/todo/cards/' . $taskId . '.md',
            '# ' . $taskId . ": Coordinate\n\n- **Ticket:** " . $taskId . "\n- **Lane:** " . $lane . "\n- **Status:** Selected" . ($claim === null ? '' : "\n- **Claim:** " . $claim)
            . "\n\n## Agent Task Brief\n\nCoordinate the work.\n",
        );
    }

    /**
     * @param list<string> $args
     * @return array{int, string}
     */
    private function workflowStatus(array $args): array
    {
        ob_start();
        try {
            $exit = (new WorkflowStatusCommand($this->root))->run($args);
        } finally {
            $output = (string) ob_get_clean();
        }

        return [$exit, $output];
    }

    /** @return array<string, string> */
    private function agentLoopFiles(): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root . '/.agent-loop', RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            $files[substr((string) $file, strlen($this->root))] = hash_file('sha256', (string) $file) . '@' . filemtime((string) $file);
        }
        ksort($files);

        return $files;
    }
}
