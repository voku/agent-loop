<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowHistoryCommand;
use voku\AgentLoop\Workflow\WorkflowInteractionCommand;
use voku\AgentLoop\Workflow\WorkflowReportCommand;
use voku\AgentLoop\Workflow\WorkflowReportHtmlRenderer;
use voku\AgentSession\SessionStore;
use voku\AgentSession\ValidationEvidenceStore;
use voku\AgentSession\ValidationStatus;

final class WorkflowReportCommandTest extends TestCase
{
    private string $root;
    private string $sessionPath;

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        foreach (['AGENT_LOOP_INTERACTION_DIR', 'AGENT_LOOP_HOST_SESSION_ID'] as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
        $this->root = sys_get_temp_dir() . '/agent-loop-report-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        $this->removeDirectory($this->root);
    }

    public function testTextReportProjectsCurrentTaskArtifacts(): void
    {
        $this->writeApprovedContract();
        $this->writeValidation(1, 'vendor/bin/phpunit tests/FooTest.php', ValidationStatus::PASSED, 0);
        $this->write('.agent-loop/recall/ABC-123/meta.json', json_encode(['task_id' => 'ABC-123', 'task_files' => ['src/Foo.php']], JSON_THROW_ON_ERROR));
        $this->write('.agent-loop/recall/ABC-123/recall-log.draft.json', '{}');
        $this->write('.agent-loop/recall/ABC-123/reviews/ABC-123.blindspots.json', json_encode([
            'version' => 2,
            'task_id' => 'ABC-123',
            'status' => 'warn',
            'contract_revision' => null,
            'implementation_snapshot' => null,
            'findings' => [[
                'id' => 'fixture_warning',
                'severity' => 'WARN',
                'message' => 'Fixture warning.',
                'evidence' => ['Report command projection fixture.'],
            ]],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        $this->write('.agent-loop/risks/ABC-123.accepted-risk.md', "# Accepted risk\n");

        $result = $this->runReport(['ABC-123', '--changed-file', 'src/Foo.php', '--changed-file', 'docs/Outside.md']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('Workflow report: ABC-123', $result['output']);
        self::assertStringContainsString('Contract: approved revision 1 (approved by lars)', $result['output']);
        self::assertStringContainsString('Behavior anchors: request -> FooService -> persisted state', $result['output']);
        self::assertStringContainsString('Changed files outside Contract scope: docs/Outside.md', $result['output']);
        self::assertStringContainsString('[passed] vendor/bin/phpunit tests/FooTest.php via session (exit 0', $result['output']);
        self::assertStringContainsString('Verification receipt: missing', $result['output']);
        self::assertStringContainsString('Recall: present, outcome draft present', $result['output']);
        self::assertStringContainsString('Review: warn', $result['output']);
        self::assertStringContainsString('Accepted risk: recorded at .agent-loop/risks/ABC-123.accepted-risk.md', $result['output']);
    }

    public function testJsonReportSeparatesMissingAndCurrentEvidence(): void
    {
        $this->writeApprovedContract();
        $this->writeValidation(1, 'vendor/bin/phpunit tests/FooTest.php', ValidationStatus::PASSED, 0);

        $result = $this->runReport(['ABC-123', '--format', 'json']);

        self::assertSame(0, $result['exit']);
        $report = json_decode($result['output'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('2.0', $report['schema_version']);
        self::assertSame('ABC-123', $report['task_id']);
        self::assertSame('approved', $report['contract']['status']);
        self::assertSame(['request -> FooService -> persisted state'], $report['contract']['behavior_anchors']);
        self::assertSame('passed', $report['validation'][0]['status']);
        self::assertSame(1, $report['validation'][0]['contract_revision']);
        self::assertSame('session', $report['validation'][0]['source']);
        self::assertSame('missing', $report['validation'][1]['status']);
        self::assertFalse($report['scope']['changed_files_supplied']);
        self::assertSame('missing', $report['verification']['status']);
        self::assertSame('missing', $report['recall']['status']);
        self::assertSame('unavailable', $report['learning']['status']);
        self::assertArrayNotHasKey('work_brief', $report);
    }

    public function testJsonReportFindsAcceptedRiskBelowAnApprovedExternalStateRoot(): void
    {
        $previousTrustedPaths = getenv('AGENT_LOOP_TRUSTED_EXTERNAL_STATE_PATHS');
        $externalStateRoot = $this->root . '-external-state';
        mkdir($externalStateRoot . '/risks', 0o775, true);
        $riskPath = $externalStateRoot . '/risks/ABC-123.accepted-risk.md';
        file_put_contents($riskPath, "# Accepted risk\n");
        $this->write('.agent-loop/init.json', json_encode([
            'paths' => ['state_root' => $externalStateRoot],
        ], JSON_THROW_ON_ERROR));
        putenv('AGENT_LOOP_TRUSTED_EXTERNAL_STATE_PATHS=' . json_encode([$externalStateRoot], JSON_THROW_ON_ERROR));

        try {
            $result = $this->runReport(['ABC-123', '--format', 'json']);

            self::assertSame(0, $result['exit']);
            $report = json_decode($result['output'], true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue($report['accepted_risk']['recorded']);
            self::assertSame($riskPath, $report['accepted_risk']['path']);
        } finally {
            putenv($previousTrustedPaths === false
                ? 'AGENT_LOOP_TRUSTED_EXTERNAL_STATE_PATHS'
                : 'AGENT_LOOP_TRUSTED_EXTERNAL_STATE_PATHS=' . $previousTrustedPaths);
            $this->removeDirectory($externalStateRoot);
        }
    }

    public function testJsonReportMarksEvidenceForSupersededContractAsStale(): void
    {
        $this->writeApprovedContract();
        $this->writeValidation(1, 'vendor/bin/phpunit tests/FooTest.php', ValidationStatus::PASSED, 0);
        $contracts = new TaskContractStore($this->root);
        $contracts->revise(
            'ABC-123',
            'Keep the task scope reviewable.',
            ['src/Foo.php'],
            [],
            ['vendor/bin/phpunit tests/FooTest.php', 'vendor/bin/phpstan analyse src/Foo.php'],
            'lars',
            behaviorAnchors: ['request -> FooService -> persisted state'],
        );

        $result = $this->runReport(['ABC-123', '--format', 'json']);
        $report = json_decode($result['output'], true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('stale', $report['validation'][0]['status']);
        self::assertSame(2, $report['validation'][0]['contract_revision']);
        self::assertArrayNotHasKey('work_brief_revision', $report['validation'][0]);
        self::assertSame('candidate', $report['contract']['status']);
        $html = $this->runReport(['ABC-123', '--format', 'html']);
        self::assertSame(0, $html['exit']);
        self::assertStringContainsString('stale', $html['output']);
        self::assertStringContainsString('Changed field', $html['output']);
        self::assertStringContainsString('Do not add a memory layer.', $html['output']);
        self::assertStringNotContainsString('10 ms', $html['output']);
    }

    public function testContractRemainsInspectableWithoutSessionWorkingMemory(): void
    {
        $contracts = new TaskContractStore($this->root);
        $contracts->create('ABC-123', 'Durable intent.', ['src/Foo.php'], [], ['composer ci'], 'lars');
        $contracts->approve('ABC-123', 'lars', $contracts->load('ABC-123')->revision);

        $result = $this->runReport(['ABC-123', '--format', 'json']);
        $report = json_decode($result['output'], true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(0, $result['exit']);
        self::assertSame('missing', $report['session']['status']);
        self::assertSame('approved', $report['contract']['status']);
        self::assertSame('Durable intent.', $report['contract']['goal']);
        self::assertSame('missing', $report['validation'][0]['status']);
    }

    public function testJsonReportMarksLinkedRecallOutputInvalidWithoutAborting(): void
    {
        $recallRoot = $this->root . '/.agent-loop/recall';
        $outside = $this->root . '-outside-recall';
        mkdir($recallRoot, 0o775, true);
        mkdir($outside, 0o775, true);
        if (!@symlink($outside, $recallRoot . '/ABC-123')) {
            rmdir($outside);
            self::markTestSkipped('symlink() is not available.');
        }

        try {
            $result = $this->runReport(['ABC-123', '--format', 'json']);
            $report = json_decode($result['output'], true, 512, JSON_THROW_ON_ERROR);

            self::assertSame(0, $result['exit']);
            self::assertSame('invalid', $report['recall']['status'] ?? null);
            self::assertTrue($report['review']['invalid'] ?? false);
        } finally {
            unlink($recallRoot . '/ABC-123');
            rmdir($outside);
        }
    }

    public function testOfflineReportIncludesOnlyRecordedDurationsAndDoesNotMutateState(): void
    {
        $this->writeApprovedContract();
        $this->writeValidation(1, 'vendor/bin/phpunit tests/FooTest.php', ValidationStatus::PASSED, 0);
        $before = $this->files();
        $result = $this->runReport(['ABC-123', '--format', 'html', '--changed-file', 'src/Foo.php']);
        self::assertSame(0, $result['exit']);
        self::assertSame($before, $this->files());
        foreach (['Content-Security-Policy', '10 ms', 'unknown', 'r1 · approved', 'unverified', 'src/Foo.php', 'Process observations', 'token usage and cost are unknown'] as $fragment) {
            self::assertStringContainsString($fragment, $result['output']);
        }
        self::assertStringNotContainsString('<script', $result['output']);
        self::assertStringNotContainsString('workflow approve', $result['output']);
    }

    public function testReportEscapesContractTextAndHandlesMissingHistory(): void
    {
        $args = ['ABC-123', '--format', 'html'];
        self::assertStringContainsString('History unavailable.', $this->runReport($args)['output']);
        (new TaskContractStore($this->root))->create('ABC-123', 'Check <img src=x>', ['src'], [], ['php -v'], 'planner');
        $report = $this->runReport($args);
        self::assertSame(0, $report['exit']);
        self::assertStringNotContainsString('<img src=x>', $report['output']);
        self::assertStringContainsString('&lt;img src=x&gt;', $report['output']);
    }

    public function testReportAndHistoryFollowTheSessionLanguageInHtmlAndText(): void
    {
        $this->writeApprovedContract();
        $this->writeValidation(1, 'vendor/bin/phpunit tests/FooTest.php', ValidationStatus::PASSED, 0);
        putenv('AGENT_LOOP_INTERACTION_DIR=' . $this->root . '/interaction');
        putenv('AGENT_LOOP_HOST_SESSION_ID=sess-de');
        ob_start();
        (new WorkflowInteractionCommand())->run(['sess-de', 'collaborative']);
        (new WorkflowInteractionCommand())->run(['sess-de', '--language=de-DE']);
        ob_end_clean();

        $report = $this->runReport(['ABC-123', '--format', 'html'])['output'];
        self::assertStringContainsString('<html lang="de">', $report);
        foreach (['<title>Run-Bericht · ABC-123</title>', '<h2>Contract und Run</h2>', 'Prozessbeobachtungen', 'Token-Verbrauch und Kosten sind unbekannt', 'Lokale Momentaufnahme'] as $german) {
            self::assertStringContainsString($german, $report);
        }
        // Owner tokens and the Contract's own text stay as recorded.
        self::assertStringContainsString('Keep the task scope reviewable.', $report);
        self::assertStringContainsString('r1 · approved', $report);
        self::assertStringNotContainsString('Process observations', $report);

        $html = $this->runHistory(['ABC-123', '--format', 'html']);
        self::assertStringContainsString('<html lang="de">', $html);
        self::assertStringContainsString('<h1>Entscheidungsverlauf · ABC-123</h1>', $html);
        self::assertStringContainsString('Nur historische Belege.', $html);
        self::assertStringContainsString('<small>Akteur</small> lars', $html);
        self::assertStringNotContainsString('<small>Actor</small>', $html);

        // The text output a person reads in a terminal follows the same language; recorded values stay as recorded.
        $text = $this->runHistory(['ABC-123']);
        self::assertStringStartsWith('Entscheidungsverlauf · ABC-123', $text);
        self::assertStringContainsString('Nur historische Belege.', $text);
        self::assertStringContainsString('+ r1 · approved · Keep the task scope reviewable.', $text);
        self::assertStringContainsString('| Akteur: lars', $text);
        self::assertStringNotContainsString('| Actor:', $text);

        $this->write('.agent-loop/risks/ABC-123.accepted-risk.md', "# Accepted risk\n");
        $report = $this->runReport(['ABC-123', '--changed-file', 'src/Foo.php', '--changed-file', 'docs/Outside.md']);
        self::assertSame(0, $report['exit']);
        foreach ([
            "Workflow-Bericht: ABC-123\n\nRun: fehlt\n",
            'Contract: approved, Revision 1 (freigegeben von lars)',
            'Verhaltensanker: request -> FooService -> persisted state',
            'Contract-Scope: src/Foo.php',
            'Geänderte Dateien außerhalb des Contract-Scope: docs/Outside.md',
            "Validierungsbelege:\n  - [passed] vendor/bin/phpunit tests/FooTest.php über session (Exit 0, ausgeführt ",
            'Verifikationsbeleg: missing',
            'Recall: missing, Outcome-Entwurf fehlt, 0 protokollierte(s) Outcome(s)',
            'Review: fehlt',
            'Akzeptiertes Risiko: festgehalten unter .agent-loop/risks/ABC-123.accepted-risk.md',
        ] as $german) {
            self::assertStringContainsString($german, $report['output']);
        }
        self::assertMatchesRegularExpression('/^Learning: \S+, 0 Finding\(s\), 0 Proposal\(s\), 0 Outcome\(s\), Run-Entscheidung fehlt$/m', $report['output']);
        self::assertStringNotContainsString('Workflow report', $report['output']);

        // JSON stays the same in every language.
        $json = $this->runReport(['ABC-123', '--format', 'json'])['output'];
        putenv('AGENT_LOOP_HOST_SESSION_ID');
        self::assertSame($json, $this->runReport(['ABC-123', '--format', 'json'])['output']);
    }

    /** The receipt of another Run of the same task and revision counted as this Run's own successful check. */
    public function testAReceiptOfAnotherRunCountsForNothing(): void
    {
        $this->finishQuickFix();
        // Without the Session, the receipt is the only record of the checks.
        rename($this->root . '/.agent-loop/sessions', $this->root . '/sessions-aside');
        $path = $this->root . '/.agent-loop/runs/ABC-123/verification.json';
        $own = (string) file_get_contents($path);
        $report = fn (string $format): string => $this->runReport(['ABC-123', '--format', $format])['output'];
        $json = static fn (string $output): array => json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        $note = ' (does not belong to this Run, its checks do not count here)';

        $data = $json($report('json'));
        self::assertSame(['passed', 'verification_receipt', true], [$data['validation'][0]['status'], $data['validation'][0]['source'], $data['verification']['belongs_to_run']]);
        self::assertStringContainsString('1 of 1 passed', $report('card'));
        foreach (['text', 'card', 'html'] as $format) {
            self::assertStringNotContainsString($note, $report($format), $format);
        }

        foreach (['run_id' => 'run:ABC-123:0123456789abcdef', 'contract_sha256' => 'sha256:' . str_repeat('a', 64)] as $field => $foreign) {
            file_put_contents($path, json_encode([$field => $foreign] + $json($own), JSON_THROW_ON_ERROR));
            $before = $this->files();
            $data = $json($report('json'));
            self::assertSame('missing', $data['validation'][0]['status'], $field);
            self::assertNull($data['validation'][0]['exit_code'], $field);
            // What the receipt says stays readable.
            self::assertSame(['satisfied', 1, false], [$data['verification']['status'], $data['verification']['contract_revision'], $data['verification']['belongs_to_run']], $field);
            self::assertStringContainsString('0 of 1 passed', $report('card'), $field);
            foreach (['text' => "Verification receipt: satisfied$note\n", 'card' => 'Verification receipt: satisfied (does not belong to this Run', 'html' => '<td>Verification receipt</td><td>satisfied' . $note . '</td>'] as $format => $expected) {
                self::assertStringContainsString($expected, $report($format), $field . ' ' . $format);
            }
            self::assertSame($before, $this->files(), 'a report changes nothing');
        }

        unlink($path);
        $data = $json($report('json'));
        self::assertSame(['missing', 'missing', null], [$data['validation'][0]['status'], $data['verification']['status'], $data['verification']['belongs_to_run']]);

        // What the Session recorded counts, whatever the receipt says.
        rename($this->root . '/sessions-aside', $this->root . '/.agent-loop/sessions');
        file_put_contents($path, json_encode(['run_id' => 'run:ABC-123:0123456789abcdef'] + $json($own), JSON_THROW_ON_ERROR));
        $data = $json($report('json'));
        self::assertSame(['passed', 'session'], [$data['validation'][0]['status'], $data['validation'][0]['source']]);
    }

    /** The page showed `fast-path-preapproval` and `warn`, which reads like a decision and a review. */
    public function testThePageSaysThatNobodyApprovedOrReviewedAQuickFix(): void
    {
        $this->finishQuickFix();
        $page = $this->runReport(['ABC-123', '--format', 'html'])['output'];
        foreach ([
            '<td>Approval</td><td>approved by fast-path-preapproval (quick, no human approval)</td>',
            '<td>Review status</td><td>warn (quick, nobody reviewed the change)</td>',
            '<td>Review acknowledged by</td><td>fast-path-auto-review (automatic, no person)</td>',
            'r1 · approved (quick, no human approval)',
        ] as $row) {
            self::assertStringContainsString($row, $page);
        }

        $report = (new WorkflowReportCommand($this->root))->buildReport('ABC-123');
        $german = WorkflowReportHtmlRenderer::render($report, null, MessageCatalog::forLanguage('de'));
        self::assertStringContainsString('<td>Review-Status</td><td>warn (quick, niemand hat die Änderung geprüft)</td>', $german);
        self::assertStringContainsString('fast-path-auto-review (automatisch, keine Person)', $german);

        // A person, a reviewer and a record that cannot be read are no automatic review.
        $report['contract']['approval']['by'] = 'lars';
        $report['review']['acknowledged_by'] = '<b>lars</b>';
        $page = WorkflowReportHtmlRenderer::render($report, null);
        self::assertStringContainsString('<td>Approval</td><td>approved by lars</td>', $page);
        self::assertStringContainsString('<td>Review status</td><td>warn</td>', $page);
        self::assertStringContainsString('<td>&lt;b&gt;lars&lt;/b&gt;</td>', $page);
        $report['review']['acknowledged_by'] = 'fast-path-auto-review';
        $reviewed = ['kind' => 'review', 'stage_id' => 'correctness-review'];
        foreach ([['stages' => [$reviewed]] + $report['pipeline'], ['status' => 'unreadable'] + $report['pipeline']] as $pipeline) {
            $page = WorkflowReportHtmlRenderer::render(['pipeline' => $pipeline] + $report, null);
            self::assertStringContainsString('<td>Review status</td><td>warn</td>', $page);
            self::assertStringContainsString('fast-path-auto-review (automatic, no person)', $page);
        }
        $report['review']['acknowledged_by'] = null;
        self::assertStringContainsString('<td>Review acknowledged by</td><td>nobody</td>', WorkflowReportHtmlRenderer::render($report, null));
    }

    /** ABC-123 as a `quick` task that is finished: its Run is closed, and nobody approved or reviewed it. */
    private function finishQuickFix(): void
    {
        $this->write('.gitignore', "/.agent-loop/\n/sessions-aside/\n");
        $this->write('src/Foo.php', "<?php\n");
        $git = 'git -C ' . escapeshellarg($this->root) . ' -c user.email=x@y.test -c user.name=X ';
        exec('git init -q ' . escapeshellarg($this->root) . ' && ' . $git . 'add -A && ' . $git . 'commit -qm base 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
        ob_start();
        try {
            (new HostFrontDoorCommand($this->root))->run('quick', ['ABC-123', 'Fix Foo', '--file=src/Foo.php', '--format=json']);
            $this->write('src/Foo.php', "<?php\n// fixed\n");
            $exit = (new HostFrontDoorCommand($this->root))->run('finish', ['ABC-123', '--format=json']);
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame(0, $exit, $output);
    }

    public function testInvalidInputDoesNotWriteArtifacts(): void
    {
        $before = $this->files();

        $result = $this->runReport(['ABC-123', '--format', 'yaml']);

        self::assertSame(1, $result['exit']);
        self::assertSame($before, $this->files());
    }

    /**
     * @param list<string> $args
     * @return array{exit: int, output: string}
     */
    private function runReport(array $args): array
    {
        ob_start();
        $exit = (new WorkflowReportCommand($this->root))->run($args);
        $output = (string) ob_get_clean();

        return ['exit' => $exit, 'output' => $output];
    }

    /** @param list<string> $args */
    private function runHistory(array $args): string
    {
        ob_start();
        $exit = (new WorkflowHistoryCommand($this->root))->run($args);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);

        return $output;
    }

    private function writeApprovedContract(): void
    {
        $contracts = new TaskContractStore($this->root);
        $contracts->create(
            'ABC-123',
            'Keep the task scope reviewable.',
            ['src/Foo.php'],
            ['Do not add a memory layer.'],
            ['vendor/bin/phpunit tests/FooTest.php', 'vendor/bin/phpstan analyse src/Foo.php'],
            'lars',
            behaviorAnchors: ['request -> FooService -> persisted state'],
        );
        $contracts->approve('ABC-123', 'lars', $contracts->load('ABC-123')->revision);

        $session = (new SessionStore())->create($this->root . '/.agent-loop/sessions', 'ABC-123', by: 'lars');
        $this->sessionPath = $session->path;
    }

    private function write(string $relative, string $content): void
    {
        $path = $this->root . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o775, true);
        }
        file_put_contents($path, $content);
    }

    private function writeValidation(int $revision, string $command, ValidationStatus $status, int $exitCode): void
    {
        $session = (new SessionStore())->load($this->root . '/.agent-loop/sessions', basename($this->sessionPath));
        (new ValidationEvidenceStore())->record($session, $revision, $command, $status, $exitCode, 10, 'lars');
    }

    /** @return list<string> */
    private function files(): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
        ) as $file) {
            $files[] = $file->getPathname();
        }
        sort($files);

        return $files;
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
