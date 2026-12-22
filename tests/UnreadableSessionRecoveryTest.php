<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\UnreadableSessionRecovery;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;
use voku\AgentLoop\Workflow\WorkflowReviewReportReader;
use voku\AgentSession\SessionStore;
use voku\AgentSession\UnreadableSessionEntry;
use voku\AgentSession\UnreadableSessionMetadata;
use voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture;

/**
 * #1263: a command that fails because agent-session cannot read Session metadata names the repair and the
 * rerun, instead of no next action (workflow plan) or the healthy manifest's next command (enter, finish).
 */
final class UnreadableSessionRecoveryTest extends TestCase
{
    private const string TASK = 'SESS-1';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-unreadable-session-' . bin2hex(random_bytes(5));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testPlanNamesTheRepairOfTheRunsUnreadableSession(): void
    {
        $this->entered();
        $metadata = $this->corrupt($this->runSessionId());

        [$exit, $result] = $this->json(fn (): int => (new WorkflowPlanCommand($this->root))->run([
            self::TASK, '--by', 'claude', '--supersede', '--add-scope', 'tests/FooTest.php', '--format=json',
        ]));

        self::assertSame(1, $exit);
        self::assertSame('error', $result['status']);
        self::assertSame('session.unreadable', $result['error_code']);
        self::assertSame('host_work', $result['next_action_kind']);
        self::assertStringContainsString($metadata, $result['next_action']);
        self::assertStringContainsString(
            'Then rerun: agent-loop workflow plan ' . self::TASK . ' --by claude --supersede --add-scope tests/FooTest.php --format=json',
            $result['next_action'],
        );
        self::assertSame([[
            'id' => $this->runSessionId(),
            'path' => dirname($metadata),
            'metadata_path' => $metadata,
            'reason' => 'Syntax error',
        ]], $result['unreadable_sessions']);
    }

    public function testEnterNamesTheRepairOfAnotherTasksUnreadableSessionInsteadOfAPipelineCommand(): void
    {
        $this->entered();
        $foreign = (new SessionStore())->create($this->sessionsRoot(), 'OTHER-1', by: 'agent');
        $metadata = $this->corrupt($foreign->id);

        [$exit, $result] = $this->json(fn (): int => (new HostFrontDoorCommand($this->root))->run('enter', [self::TASK, '--format=json']));

        self::assertSame(1, $exit);
        self::assertSame('session.unreadable', $result['error']['code']);
        self::assertSame('agent-session', $result['error']['owner']);
        self::assertSame([$result['error']], $result['blockers']);
        self::assertSame('host_work', $result['next_action_kind']);
        self::assertNull($result['next_action_invocation']);
        self::assertStringNotContainsString('pipeline status', $result['next_action']);
        self::assertStringContainsString($metadata, $result['next_action']);
        self::assertStringContainsString('Then rerun: agent-loop enter ' . self::TASK . ' --format=json', $result['next_action']);
        self::assertSame([$foreign->id], array_column($result['unreadable_sessions'], 'id'));
    }

    public function testEnterBeforeTheRunExistsNamesTheRepair(): void
    {
        $this->approved();
        $foreign = (new SessionStore())->create($this->sessionsRoot(), 'OTHER-1', by: 'agent');
        $metadata = $this->corrupt($foreign->id);

        [$exit, $result] = $this->json(fn (): int => (new HostFrontDoorCommand($this->root))->run('enter', [self::TASK, '--format=json']));

        self::assertNull((new GovernedRunStore($this->root))->find(self::TASK));
        self::assertSame('host_work', $result['next_action_kind'], json_encode($result, JSON_THROW_ON_ERROR));
        self::assertStringContainsString($metadata, $result['next_action']);
        self::assertStringContainsString('Then rerun: agent-loop enter ' . self::TASK . ' --format=json', $result['next_action']);
        self::assertSame([$foreign->id], array_column($result['unreadable_sessions'], 'id'));
        self::assertNotSame(0, $exit);
    }

    /** The closeout reads the Run's Session to reconcile an unreadable review report; that failure names the Session repair. */
    public function testFinishCloseoutNamesTheRepairOfTheRunsUnreadableSession(): void
    {
        $this->entered();
        $this->json(fn (): int => (new HostFrontDoorCommand($this->root))->run('finish', [self::TASK, '--format=json']));
        $report = (new ProjectLayout($this->root))->recallTaskDirectory(self::TASK) . '/reviews/' . self::TASK . '.blindspots.json';
        self::assertFileExists($report);
        file_put_contents($report, '{bad');
        $metadata = $this->corrupt($this->runSessionId());

        [$exit, $result] = $this->json(fn (): int => (new HostFrontDoorCommand($this->root))->run('finish', [self::TASK, '--format=json']));

        self::assertSame(1, $exit);
        self::assertSame('session.unreadable', $result['error']['code'], json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame('host_work', $result['next_action_kind']);
        self::assertStringContainsString($metadata, $result['next_action']);
        self::assertStringContainsString('Then rerun: agent-loop finish ' . self::TASK . ' --format=json', $result['next_action']);
        self::assertSame([$this->runSessionId()], array_column($result['unreadable_sessions'], 'id'));
    }

    /** The Finding-ID finish route has its own refusal; it names the Session repair too (JSON and text). */
    public function testFindingIdFinishNamesTheRepairOfTheRunsUnreadableSession(): void
    {
        $this->entered();
        [, $first] = $this->cli('finish', self::TASK, '--format=json');
        $review = json_decode($first, true, 512, JSON_THROW_ON_ERROR);
        $sha = $review['review_presentation']['review_sha256'] ?? null;
        self::assertIsString($sha, $first);
        $this->cli('finish', self::TASK, '--reviewed-report-sha256', $sha, '--by', 'lars', '--format=json');
        $metadata = $this->corrupt($this->runSessionId());

        [$exit, $stdout] = $this->cli('finish', self::TASK, '--finding', 'finding.x', '--by', 'lars', '--format=json');
        $result = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(1, $exit);
        self::assertSame('session.unreadable', $result['error']['code'], $stdout);
        self::assertSame('host_work', $result['next_action_kind']);
        self::assertStringContainsString($metadata, $result['next_action']);
        self::assertStringContainsString('Then rerun: agent-loop finish ' . self::TASK . ' --finding finding.x --by lars --format=json', $result['next_action']);
        self::assertSame([$this->runSessionId()], array_column($result['unreadable_sessions'], 'id'));

        [$textExit, , $stderr] = $this->cli('finish', self::TASK, '--finding', 'finding.x', '--by', 'lars');
        self::assertSame(1, $textExit);
        self::assertStringContainsString("Unreadable Session metadata (session.unreadable), repair or remove it:\n  " . $metadata . ': Syntax error', $stderr);
        self::assertStringContainsString('rerun agent-loop finish ' . self::TASK . ' --finding finding.x --by lars once', $stderr);
        self::assertSame(1, substr_count($stderr, '[FAIL] finish'), 'The failure must be reported once: ' . $stderr);
        self::assertSame(1, substr_count($stderr, 'Unreadable Session metadata (session.unreadable)'), 'The repair must be listed once: ' . $stderr);
    }

    /**
     * An unreadable Session exits 1 even while a human decision is pending (#1530). The refusal here is the Learning
     * decision service's, not a Session exception, so the exit code comes from the policy: the projected manifest
     * routes the Session repair (host work) ahead of the pending decision.
     */
    public function testFindingIdFinishWithAnUnreadableSessionExitsOneWhileADecisionIsPending(): void
    {
        $this->entered();
        [, $first] = $this->cli('finish', self::TASK, '--details', '--format=json');
        $review = json_decode($first, true, 512, JSON_THROW_ON_ERROR);
        $sha = $review['review_presentation']['review_sha256'] ?? null;
        self::assertIsString($sha, $first);
        $this->cli('finish', self::TASK, '--reviewed-report-sha256', $sha, '--by', 'lars', '--details', '--format=json');
        [$planExit, , $planErr] = $this->cli(
            'workflow',
            'plan',
            self::TASK,
            '--by',
            'planner',
            '--supersede',
            '--file',
            'src/Foo.php',
            '--goal',
            'Change Foo again.',
            '--validation',
            'php -l src/Foo.php',
        );
        self::assertSame(0, $planExit, $planErr);
        [, $status] = $this->cli('workflow', 'status', self::TASK, '--format', 'json');
        self::assertSame('decision_required', json_decode($status, true, 512, JSON_THROW_ON_ERROR)['policy']['next_action_kind'] ?? null, $status);
        $this->corrupt($this->runSessionId());

        [$exit, $stdout] = $this->cli('finish', self::TASK, '--finding', 'finding.x', '--by', 'lars', '--details', '--format=json');
        $result = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        [$textExit, , $stderr] = $this->cli('finish', self::TASK, '--finding', 'finding.x', '--by', 'lars');

        // A closeout refusal, not the unreadable-Session recovery payload: the next action below is the manifest's.
        self::assertSame('finish.closeout_failed', $result['error']['code'], $stdout);
        self::assertArrayHasKey('manifest', $result);
        self::assertSame('host_work', $result['next_action_kind'], $stdout);
        self::assertStringContainsString('session.unreadable', $result['next_action']);
        self::assertSame(1, $exit);
        self::assertSame(1, $textExit, $stderr);
        self::assertStringContainsString('[FAIL] finish:', $stderr);
    }

    /** Without a Run, a Finding-ID finish reports the repair instead of crashing in the JSON post-processing. */
    public function testFindingIdFinishBeforeTheRunExistsNamesTheRepair(): void
    {
        $this->approved();
        $foreign = (new SessionStore())->create($this->sessionsRoot(), 'OTHER-1', by: 'agent');
        $metadata = $this->corrupt($foreign->id);

        [$exit, $stdout, $stderr] = $this->cli('finish', self::TASK, '--finding', 'finding.x', '--by', 'lars', '--format=json');

        self::assertSame(1, $exit, $stderr);
        $result = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('error', $result['status']);
        self::assertSame('host_work', $result['next_action_kind']);
        self::assertStringContainsString($metadata, $result['next_action']);
        self::assertStringContainsString('Then rerun: agent-loop finish ' . self::TASK . ' --finding finding.x --by lars --format=json', $result['next_action']);
        self::assertSame([$foreign->id], array_column($result['unreadable_sessions'], 'id'));

        [$textExit, $textStdout, $textStderr] = $this->cli('finish', self::TASK, '--finding', 'finding.x', '--by', 'lars');
        self::assertSame(1, $textExit, $textStderr);
        self::assertSame(1, substr_count($textStderr, '[FAIL] finish'), 'The failure must be reported once: ' . $textStderr);
        self::assertSame(1, substr_count($textStderr, 'Unreadable Session metadata (session.unreadable)'), 'The repair must be listed once: ' . $textStderr);
        self::assertStringContainsString('rerun agent-loop finish ' . self::TASK . ' --finding finding.x --by lars once', $textStderr);
        self::assertSame('', trim($textStdout));
    }

    /** A preparing finish that fails for another reason still shows that error, and the Session repair follows once. */
    public function testFindingIdFinishWhosePreparingFinishFailsForAnotherReasonStillNamesTheRepair(): void
    {
        $this->approved();
        $foreign = (new SessionStore())->create($this->sessionsRoot(), 'OTHER-1', by: 'agent');
        $metadata = $this->corrupt($foreign->id);

        foreach ([['--bogus', 'x'], ['--recorded-by', 'x']] as $extra) {
            [$exit, , $stderr] = $this->cli('finish', self::TASK, '--finding', 'finding.x', '--by', 'lars', ...$extra);

            self::assertSame(1, $exit, $stderr);
            self::assertStringContainsString($extra[0], $stderr, 'The preparing finish must still report its own error: ' . $stderr);
            self::assertSame(1, substr_count($stderr, 'Unreadable Session metadata (session.unreadable)'), 'The repair must follow once: ' . $stderr);
            self::assertStringContainsString($metadata . ': Syntax error', $stderr);
        }
    }

    /** When the preparing finish fails, its repair names the Finding-ID rerun the human typed, not the stripped one. */
    public function testFindingIdFinishWhosePreparingFinishFailsNamesTheFullRerun(): void
    {
        $this->entered();
        $this->cli('finish', self::TASK, '--format=json');
        $report = (new ProjectLayout($this->root))->recallTaskDirectory(self::TASK) . '/reviews/' . self::TASK . '.blindspots.json';
        self::assertFileExists($report);
        file_put_contents($report, '{bad');
        $this->corrupt($this->runSessionId());

        [$exit, $stdout] = $this->cli('finish', self::TASK, '--finding', 'finding.x', '--by', 'lars', '--format=json');
        $result = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(1, $exit);
        self::assertSame('session.unreadable', $result['error']['code'], $stdout);
        self::assertStringEndsWith('Then rerun: agent-loop finish ' . self::TASK . ' --finding finding.x --by lars --format=json', $result['next_action']);

        // Text mode: the adapter's own projection turns the Run's unreadable Session into a disagreement and
        // succeeds, so the preparing finish's failure is the only report and must still be printed, once.
        [$textExit, $textStdout, $textStderr] = $this->cli('finish', self::TASK, '--finding', 'finding.x', '--by', 'lars');
        self::assertSame(1, $textExit, $textStderr);
        self::assertSame(1, substr_count($textStderr, '[FAIL] finish'), 'The failure must be reported once: ' . $textStdout . $textStderr);
        self::assertSame(1, substr_count($textStderr, 'Unreadable Session metadata (session.unreadable)'), 'The repair must be listed once: ' . $textStderr);
        self::assertStringContainsString('rerun agent-loop finish ' . self::TASK . ' --finding finding.x --by lars once', $textStderr);
    }

    /** With HTML decision presentation, the presentation probe no longer crashes before enter can name the repair. */
    public function testTextEnterWithHtmlDecisionPresentationNamesTheRepair(): void
    {
        $this->approved();
        file_put_contents(
            $this->root . '/' . ProjectLayout::CONFIG_RELATIVE,
            json_encode(['contract' => ['focused_test_paths' => ['tests/**/*Test.php']], 'interaction' => ['decision_presentation' => 'html']], JSON_THROW_ON_ERROR),
        );
        $foreign = (new SessionStore())->create($this->sessionsRoot(), 'OTHER-1', by: 'agent');
        $metadata = $this->corrupt($foreign->id);

        [$exit, , $stderr] = $this->cli('enter', self::TASK);

        self::assertSame(1, $exit, $stderr);
        self::assertStringNotContainsString('Fatal error', $stderr);
        self::assertStringContainsString("Unreadable Session metadata (session.unreadable), repair or remove it:\n  " . $metadata . ': Syntax error', $stderr);
        self::assertStringContainsString('rerun agent-loop enter ' . self::TASK . ' once', $stderr);
    }

    /** finish loads the Run-bound Session by id, so another task's unreadable Session does not stop it before the close. */
    public function testFinishBeforeTheCloseIsNotBlockedByAnotherTasksUnreadableSession(): void
    {
        $this->entered();
        $foreign = (new SessionStore())->create($this->sessionsRoot(), 'OTHER-1', by: 'agent');
        $this->corrupt($foreign->id);

        [, $result] = $this->json(fn (): int => (new HostFrontDoorCommand($this->root))->run('finish', [self::TASK, '--format=json']));

        self::assertSame('agent-loop pipeline status ' . self::TASK . ' --format=json', $result['next_action']);
        self::assertArrayNotHasKey('unreadable_sessions', $result);
    }

    /** The close verify gate lists every Session: another task's unreadable one blocks it, and finish names its repair. */
    public function testTheCloseVerifyGateBlockedByAnotherTasksUnreadableSessionNamesTheRepair(): void
    {
        $this->ordinaryReviewedRun();
        $foreign = (new SessionStore())->create($this->sessionsRoot(), 'OTHER-1', by: 'agent');
        $metadata = $this->corrupt($foreign->id);

        [$exit, $result] = $this->json(fn (): int => (new HostFrontDoorCommand($this->root))->run('finish', [
            self::TASK, '--learning', 'no_durable_learning', '--learning-reason', 'Nothing durable.', '--by', 'lars', '--format=json',
        ]));

        self::assertSame(2, $exit, json_encode($result, JSON_THROW_ON_ERROR));
        self::assertFalse($result['complete']);
        self::assertSame('host_work', $result['next_action_kind']);
        self::assertNull($result['next_action_invocation']);
        self::assertStringContainsString($metadata, $result['next_action']);
        self::assertStringEndsWith('Then rerun: agent-loop finish ' . self::TASK . ' --format=json', $result['next_action']);
        self::assertSame(['session.unreadable', 'verification.verify'], array_column($result['blockers'], 'code'));
        self::assertSame([$foreign->id], array_column($result['unreadable_sessions'], 'id'));

        // Once the metadata is readable again, the plain rerun closes the Run.
        exec('rm -rf ' . escapeshellarg(dirname($metadata)));
        [$rerunExit, $rerun] = $this->json(fn (): int => (new HostFrontDoorCommand($this->root))->run('finish', [self::TASK, '--format=json']));
        self::assertSame(0, $rerunExit, json_encode($rerun, JSON_THROW_ON_ERROR));
        self::assertTrue($rerun['complete']);
    }

    /**
     * The same verify gate through the real CLI entry point (bin/agent-loop -> HostFrontDoorApplication) instead of
     * HostFrontDoorCommand in-process: JSON and text name the Session repair and a plain finish rerun.
     */
    public function testTheCloseVerifyGateThroughTheCliNamesTheRepairInJsonAndText(): void
    {
        $this->ordinaryReviewedRun();
        $foreign = (new SessionStore())->create($this->sessionsRoot(), 'OTHER-1', by: 'agent');
        $metadata = $this->corrupt($foreign->id);

        [$exit, $stdout, $stderr] = $this->cli(
            'finish',
            self::TASK,
            '--learning',
            'no_durable_learning',
            '--learning-reason',
            'Nothing durable.',
            '--by',
            'lars',
            '--format=json',
        );
        self::assertSame(2, $exit, $stdout . $stderr);
        $result = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        self::assertFalse($result['complete']);
        self::assertSame('host_work', $result['next_action_kind']);
        self::assertNull($result['next_action_invocation']);
        self::assertStringContainsString($metadata, $result['next_action']);
        self::assertStringEndsWith('Then rerun: agent-loop finish ' . self::TASK . ' --format=json', $result['next_action']);
        self::assertSame(['session.unreadable', 'verification.verify'], array_column($result['blockers'], 'code'));
        self::assertSame([$foreign->id], array_column($result['unreadable_sessions'], 'id'));

        // The Learning decision is recorded; the text rerun is a plain finish and still names the repair.
        [$textExit, $textStdout, $textStderr] = $this->cli('finish', self::TASK);
        self::assertSame(2, $textExit, $textStdout . $textStderr);
        self::assertStringNotContainsString('Fatal error', $textStdout . $textStderr);
        self::assertStringContainsString('Complete: no', $textStdout);
        self::assertSame(1, substr_count($textStdout, 'Unreadable Session metadata (session.unreadable)'), $textStdout);
        self::assertStringContainsString($metadata . ': Syntax error', $textStdout);
        self::assertStringContainsString('rerun agent-loop finish ' . self::TASK . ' once', $textStdout);
        self::assertStringNotContainsString('agent-loop verify', $textStdout, 'The gate would only fail again: name the Session repair, not verify.');

        // Once the metadata is readable again, the plain CLI rerun closes the Run.
        exec('rm -rf ' . escapeshellarg(dirname($metadata)));
        [$closeExit, $closeStdout, $closeStderr] = $this->cli('finish', self::TASK);
        self::assertSame(0, $closeExit, $closeStdout . $closeStderr);
        self::assertStringContainsString('Complete: yes', $closeStdout);
    }

    /** The Run's own unreadable Session is a manifest disagreement, not a failure: finish keeps routing its repair. */
    public function testFinishKeepsTheManifestRepairOfTheRunsOwnUnreadableSession(): void
    {
        $this->entered();
        $metadata = $this->corrupt($this->runSessionId());

        [, $result] = $this->json(fn (): int => (new HostFrontDoorCommand($this->root))->run('finish', [self::TASK, '--format=json']));

        self::assertSame('host_work', $result['next_action_kind']);
        self::assertStringStartsWith('repair the agent-session artifact this task depends on (session.unreadable)', $result['next_action']);
        self::assertStringContainsString($metadata, $result['next_action']);
    }

    public function testTextOutputNamesTheMetadataPathAndTheRerun(): void
    {
        $this->entered();
        $metadata = $this->corrupt($this->runSessionId());

        $stderr = $this->planStderr([self::TASK, '--by', 'claude', '--supersede', '--add-scope', 'tests/FooTest.php']);

        self::assertStringContainsString('[FAIL] workflow plan: Invalid session metadata', $stderr);
        self::assertStringContainsString("Unreadable Session metadata (session.unreadable), repair or remove it:\n  " . $metadata . ': Syntax error', $stderr);
        self::assertStringContainsString('rerun agent-loop workflow plan ' . self::TASK . ' --by claude --supersede --add-scope tests/FooTest.php once', $stderr);
    }

    /** quick has already created and approved its Contract when it fails here, so it names no rerun of itself. */
    public function testQuickDoesNotNameARerunOfItself(): void
    {
        $this->approved();
        $foreign = (new SessionStore())->create($this->sessionsRoot(), 'OTHER-1', by: 'agent');
        $this->corrupt($foreign->id);

        [$exit, $result] = $this->json(fn (): int => (new HostFrontDoorCommand($this->root))->run('quick', ['QK-1', 'Tweak Foo.', '--file=src/Foo.php', '--format=json']));

        self::assertSame(1, $exit);
        self::assertSame('quick.failed', $result['error']['code'] ?? null);
        self::assertArrayNotHasKey('unreadable_sessions', $result);
        self::assertStringNotContainsString('rerun: agent-loop quick', $result['next_action']);

        [$textExit, $stdout, $stderr] = $this->cli('quick', 'QK-2', 'Tweak Foo.', '--file=src/Foo.php');
        self::assertSame(1, $textExit, $stderr);
        self::assertStringContainsString('[FAIL] quick', $stderr);
        self::assertStringContainsString('unreadable Session metadata', $stderr, 'quick must fail on the unreadable Session, not for another reason.');
        // Text mode prints `rerun <command> once ...` without the JSON form's colon: forbid any quick rerun.
        self::assertStringNotContainsString('agent-loop quick', $stdout . $stderr);
    }

    public function testAHealthyEnterHasNoRecovery(): void
    {
        $this->entered();

        [$exit, $result] = $this->json(fn (): int => (new HostFrontDoorCommand($this->root))->run('enter', [self::TASK, '--format=json']));

        self::assertSame(0, $exit);
        self::assertArrayNotHasKey('unreadable_sessions', $result);
    }

    public function testAnUnrelatedFailureIsNotReportedAsAnUnreadableSession(): void
    {
        self::assertNull(UnreadableSessionRecovery::fromThrowable(new RuntimeException('board is broken'), ['agent-loop', 'enter', 'X']));
    }

    public function testAWrappedFailureIsFoundAndTheRerunIsQuotedForTheShell(): void
    {
        $failure = new UnreadableSessionMetadata([new UnreadableSessionEntry('s1', '/r/s1', '/r/s1/session.json', 'Syntax error')]);
        $recovery = UnreadableSessionRecovery::fromThrowable(
            new RuntimeException('enter failed', 0, $failure),
            ['agent-loop', 'finish', 'X-1', '--reason', "it's done"],
        );

        self::assertNotNull($recovery);
        self::assertStringEndsWith("Then rerun: agent-loop finish X-1 --reason 'it'\\''s done'", $recovery->nextAction());
        self::assertSame(['code' => 'session.unreadable', 'owner' => 'agent-session', 'message' => $failure->getMessage()], $recovery->error());
    }

    private function approved(): void
    {
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/*\n!/.agent-loop/init.json\n");
        file_put_contents(
            $this->root . '/' . ProjectLayout::CONFIG_RELATIVE,
            json_encode(['contract' => ['focused_test_paths' => ['tests/**/*Test.php']]], JSON_THROW_ON_ERROR),
        );
        $this->git('init', '-q');
        $this->git('config', 'user.email', 'fixture@example.invalid');
        $this->git('config', 'user.name', 'fixture');
        $this->git('add', '-A');
        $this->git('commit', '-qm', 'base');

        ob_start();
        try {
            $exits = [
                (new WorkflowPlanCommand($this->root))->run([
                    self::TASK, '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Change Foo.',
                    '--validation', 'php -l src/Foo.php', '--base-commit', $this->git('rev-parse', 'HEAD'),
                ]),
                (new WorkflowApproveCommand($this->root))->run([self::TASK, '--revision', '1', '--by', 'lars']),
            ];
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame([0, 0], $exits, $output);
    }

    /** An ordinary Run (no execution pipeline) whose blind-spot review is acknowledged, ready for its Learning decision. */
    private function ordinaryReviewedRun(): void
    {
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nreturn 'current';\n");
        $contracts = new TaskContractStore($this->root);
        $contracts->create(self::TASK, 'Exercise.', ['src/Foo.php'], [], ['php -r "exit(0);"'], 'planner');
        $contract = $contracts->approve(self::TASK, 'approver', $contracts->load(self::TASK)->revision);
        $session = (new SessionStore())->create($this->sessionsRoot(), self::TASK, by: 'agent');
        ManualProfileLifecycleFixture::run($this->root, $contract, $session, $this->root . '/.agent-loop/learning');
        $recall = (new ProjectLayout($this->root))->recallTaskDirectory(self::TASK);
        mkdir($recall, 0o775, true);
        file_put_contents($recall . '/meta.json', json_encode([
            'schema_version' => '1.0', 'task_id' => self::TASK, 'compilation_id' => 'fixture', 'bundle_sha256' => str_repeat('a', 64),
            'selected_guidance' => [], 'selected_constraints' => [], 'output_hashes' => [],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($recall . '/validation-plan.md', "# Validation\n");

        $this->json(fn (): int => (new HostFrontDoorCommand($this->root))->run('finish', [self::TASK, '--format=json']));
        $sha = (new WorkflowReviewReportReader($this->root))->read(self::TASK)['sha256'];
        self::assertIsString($sha);
        [, $acknowledged] = $this->json(fn (): int => (new HostFrontDoorCommand($this->root))->run('finish', [
            self::TASK, '--format=json', '--reviewed-report-sha256', $sha, '--by', 'lars',
        ]));
        self::assertStringContainsString('--learning', (string) $acknowledged['next_action']);
    }

    private function entered(): void
    {
        $this->approved();
        [$exit, $result] = $this->json(fn (): int => (new HostFrontDoorCommand($this->root))->run('enter', [self::TASK, '--format=json']));
        self::assertSame(0, $exit);
        self::assertSame('prepared', $result['run_transition']);
    }

    private function corrupt(string $sessionId): string
    {
        $metadata = $this->sessionsRoot() . '/' . $sessionId . '/session.json';
        self::assertFileExists($metadata);
        file_put_contents($metadata, '{not json');

        return $metadata;
    }

    private function runSessionId(): string
    {
        $run = (new GovernedRunStore($this->root))->find(self::TASK);
        self::assertNotNull($run);

        return $run->sessionId;
    }

    private function sessionsRoot(): string
    {
        return (new ProjectLayout($this->root))->sessionsRoot();
    }

    /**
     * @param callable(): int $command
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function json(callable $command): array
    {
        ob_start();
        try {
            $exit = $command();
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return [$exit, $decoded];
    }

    /**
     * The commands write their failure to the STDERR constant, so run the command in a child process.
     *
     * @param list<string> $args
     */
    private function planStderr(array $args): string
    {
        $file = $this->root . '/plan-stderr.php';
        file_put_contents($file, sprintf(
            "<?php\nrequire %s;\nexit((new \\voku\\AgentLoop\\Workflow\\WorkflowPlanCommand(%s))->run(%s));\n",
            var_export(dirname(__DIR__) . '/vendor/autoload.php', true),
            var_export($this->root, true),
            var_export($args, true),
        ));
        $process = proc_open([PHP_BINARY, $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(1, proc_close($process), $stderr);
        unlink($file);

        return $stderr;
    }

    /** @return array{0: int, 1: string, 2: string} exit code, stdout and stderr of the real CLI entry point */
    private function cli(string ...$args): array
    {
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', ...array_values($args)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root);
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    private function git(string ...$arguments): string
    {
        exec('git -C ' . escapeshellarg($this->root) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $output, $exit);
        if ($exit !== 0) {
            throw new RuntimeException('git ' . implode(' ', $arguments) . ' failed: ' . implode("\n", $output));
        }

        return trim(implode("\n", $output));
    }
}
