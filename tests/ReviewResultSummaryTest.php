<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\HumanReviewDiff;
use voku\AgentLoop\Workflow\ObservedWorkspace;
use voku\AgentLoop\Workflow\ReviewResultSummary;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowExecutionProfileCommand;
use voku\AgentLoop\Workflow\WorkflowHumanReviewCommand;
use voku\AgentLoop\Workflow\WorkflowPipelineCommand;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;
use voku\AgentLoop\Workflow\WorkflowReviewPreparer;
use voku\AgentLoop\Workflow\WorkflowReviewReportReader;

/**
 * What the pipeline's reviewers recorded reaches the developer at the review step: as data and a short text block
 * in `finish`, and on the review page. Before, `review_presentation` and the page carried the blind-spot audit only.
 *
 * @internal
 */
final class ReviewResultSummaryTest extends TestCase
{
    private const string OBSERVATION = 'Not verified that callers outside src/ read the limit from the constant.';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-review-summary-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/\n");
        $git = 'git -C ' . escapeshellarg($this->root);
        exec("$git init -q && $git config user.email tests@example.test && $git config user.name Tests && $git add . && $git commit -qm base", $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));

        ob_start();
        try {
            self::assertSame(0, (new WorkflowPlanCommand($this->root))->run([
                'RVW-1', '--by', 'lars', '--file', 'src/Foo.php', '--goal', 'Give Foo a typed limit constant.',
                '--validation', 'php -l src/Foo.php', '--base-commit', trim((string) shell_exec("$git rev-parse HEAD")),
            ]));
            self::assertSame(0, (new WorkflowApproveCommand($this->root))->run(['RVW-1', '--revision', '1', '--by', 'lars']));
            self::assertSame(0, (new WorkflowExecutionProfileCommand($this->root))->run(['RVW-1', '--profile', 'standard', '--by', 'lars']));
            self::assertSame(0, (new HostFrontDoorCommand($this->root))->run('enter', ['RVW-1', '--format=json']));
        } finally {
            ob_end_clean();
        }
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testEachReviewStageShowsItsLatestResultAndKeepsAnEarlierObservation(): void
    {
        $summary = new ReviewResultSummary($this->root);
        $stages = $summary->reviewStages('RVW-1');
        self::assertIsArray($stages);
        self::assertSame(
            ['correctness-review' => null, 'blindspot-review' => null],
            array_column($stages, 'outcome', 'stage_id'),
            'Before any review, every review stage of the plan is listed without a result.',
        );

        $this->reachSecondCorrectnessPass();

        self::assertSame([
            [
                'stage_id' => 'correctness-review',
                'attempt' => 2,
                'outcome' => 'pass',
                'on_accepted_candidate' => true,
                'summary' => 'Second pass: LIMIT is 20.',
                // The second review ran in a fresh context: its silence does not clear the first one's observation.
                'observations' => [['attempt' => 1, 'text' => self::OBSERVATION]],
                'findings' => [],
            ],
            [
                'stage_id' => 'blindspot-review',
                'attempt' => 1,
                'outcome' => 'changes_required',
                'on_accepted_candidate' => false,
                'summary' => 'LIMIT must be 20.',
                'observations' => [],
                'findings' => [],
            ],
        ], $summary->reviewStages('RVW-1'));
    }

    public function testFinishCarriesTheSummaryWhileTheAcknowledgementIsPendingAndPrintsItAgainWhenItCloses(): void
    {
        $this->reachSecondCorrectnessPass();
        $this->submit(['--outcome', 'pass', '--artifact', 'src/Foo.php', '--context-id', 'ctx:blindspot-2', '--summary', "No behaviour change\nbeyond <b>LIMIT</b>."]);
        self::assertTrue((new ExecutionGateway($this->root))->runDeterministicStage('RVW-1', 'verify', $this->root)->complete());

        [$exit, $json] = $this->finish(['--format=json']);
        self::assertSame(1, $exit, $json);
        $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame('command_template', $payload['next_action_kind']);
        $summary = $payload['review_presentation']['summary'] ?? null;
        self::assertIsArray($summary);
        self::assertSame('agent_work', $summary['acknowledgement']);
        self::assertNull($summary['acknowledged_by']);
        self::assertSame('ok', $summary['audit_status']);
        self::assertSame(['correctness-review' => 'pass', 'blindspot-review' => 'pass'], array_column($summary['review_stages'], 'outcome', 'stage_id'));
        self::assertSame([['attempt' => 1, 'text' => self::OBSERVATION]], $summary['review_stages'][0]['observations']);
        self::assertSame(['declared' => 1, 'run' => 0, 'passed' => 1, 'reused' => 1, 'failed' => [], 'not_run' => []], $summary['validation']);
        self::assertSame(['available' => true, 'unavailable_reason' => null, 'total' => 1, 'outside_contract_scope' => []], $summary['changed_files']);
        self::assertSame('en', $summary['language']);
        self::assertSame(ReviewResultSummary::WIDTH, $summary['width']);
        self::assertSame([
            'Review of RVW-1: the acknowledgement is agent work. No decision needed.',
            'correctness-review: pass, attempt 2. Stage output, not verified by agent-loop:',
            '  Summary: Second pass: LIMIT is 20.',
            '  - (attempt 1) ' . self::OBSERVATION,
            'blindspot-review: pass, attempt 2. Stage output, not verified by agent-loop:',
            '  Summary: No behaviour change beyond <b>LIMIT</b>.',
            'Validation: 1 of 1 declared commands passed (1 reused from earlier evidence, not run again)',
            'Changed files: 1, all inside the Contract scope',
            'Blind-spot audit: ok',
            'The acknowledged digest covers the blind-spot audit only, not the reviewer results.',
            'Full report: agent-loop workflow review RVW-1',
        ], $summary['lines']);

        // The page finish materialized shows the same reviewer text, escaped, outside the acknowledged digest.
        $html = (string) file_get_contents($this->root . '/' . $payload['review_presentation']['path']);
        self::assertStringContainsString('<h2>Reviewer results</h2><span class="meta">Run history, outside the acknowledged digest</span>', $html);
        self::assertStringContainsString("No behaviour change\nbeyond &lt;b&gt;LIMIT&lt;/b&gt;.", $html);
        self::assertStringContainsString(self::OBSERVATION . ' <span class="meta">(attempt 1)</span>', $html);
        // The page also draws the Run from its plan and history: the repair blindspot-review asked for is an arrow back to build.
        self::assertStringContainsString('<pre id="run-history-source">sequenceDiagram', $html);
        self::assertStringContainsString("    s5 -&gt;&gt; s2: changes_required\n    s2 -&gt;&gt; s3: completed\n", $html);
        self::assertStringContainsString("    s6 -&gt;&gt; done: pass\n    Note over done: Run is here: the plan is complete\n</pre>", $html);
        self::assertSame($html, (new WorkflowHumanReviewCommand($this->root))->render('RVW-1'), 'The page is deterministic for the same Run history.');

        [$exit, $text] = $this->finish([]);
        self::assertSame(1, $exit, $text);
        $block = "\n\n" . implode("\n", $summary['lines']) . "\n\n";
        self::assertStringContainsString("Complete: no" . $block . 'Next: agent-loop finish RVW-1 --reviewed-report-sha256 ', $text);

        // Once acknowledged, the Learning step is not the review step: no block.
        [, $text] = $this->finish(['--reviewed-report-sha256', $payload['review_presentation']['review_sha256'], '--by', 'claude']);
        self::assertStringNotContainsString('Review of RVW-1', $text);
        self::assertStringContainsString('--learning ', $text);

        // The finish that closes the Run prints the block once more, now naming who acknowledged; its JSON carries it too.
        $closing = ['--learning', 'no_durable_learning', '--learning-reason', 'The observation is local to this fixture.', '--by', 'claude'];
        $state = $this->root . '/.agent-loop';
        $copy = $this->root . '-before-close';
        exec('cp -a ' . escapeshellarg($state) . ' ' . escapeshellarg($copy));
        [$exit, $text] = $this->finish($closing);
        self::assertSame(0, $exit, $text);
        $closed = ['Review of RVW-1: acknowledged by claude.', ...array_slice($summary['lines'], 1)];
        self::assertStringContainsString("Complete: yes\n\n" . implode("\n", $closed) . "\n\nNext: none\n", $text);
        self::assertStringNotContainsString('No decision needed', $text);

        exec('rm -rf ' . escapeshellarg($state) . ' && mv ' . escapeshellarg($copy) . ' ' . escapeshellarg($state));
        [$exit, $json] = $this->finish([...$closing, '--format=json']);
        self::assertSame(0, $exit, $json);
        $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($payload['complete'], $json);
        self::assertSame($closed, $payload['review_presentation']['summary']['lines'] ?? null, $json);
        self::assertSame('recorded', $payload['review_presentation']['summary']['acknowledgement']);

        [$exit, $text] = $this->finish([]);
        self::assertSame(0, $exit, $text);
        self::assertStringNotContainsString('Review of RVW-1', $text, 'Repeating finish on the closed Run prints no review block.');
    }

    public function testTheTextBlockNamesWhatDidNotRunAndNeverCountsAPlannedCommandAsPassed(): void
    {
        $summary = new ReviewResultSummary($this->root, MessageCatalog::forLanguage('en'));
        $report = [
            'review' => ['status' => 'unacknowledged', 'report_status' => 'warn', 'acknowledged_by' => null],
            'scope' => ['outside_approved_scope' => ['docs/guide.md', 'tools/release.php']],
            'validation' => [
                ['command' => 'composer test', 'status' => 'passed', 'reused' => false],
                ['command' => 'composer phpstan', 'status' => 'failed', 'reused' => false],
                ['command' => 'composer ci', 'status' => 'missing', 'reused' => false],
                ['command' => 'php tools/check.php --strict', 'status' => 'stale', 'reused' => false],
            ],
        ];
        $diff = new HumanReviewDiff(true, str_repeat('c', 40), ['src/Foo.php', 'docs/guide.md', 'tools/release.php'], [], '');
        $long = trim(str_repeat('The reviewer wrote a long sentence about the candidate. ', 12));
        $stages = [
            ['stage_id' => 'correctness-review', 'attempt' => 1, 'outcome' => 'pass', 'on_accepted_candidate' => true, 'summary' => $long, 'observations' => [['attempt' => 1, 'text' => $long]]],
            ['stage_id' => 'blindspot-review', 'attempt' => null, 'outcome' => null, 'on_accepted_candidate' => false, 'summary' => null, 'observations' => []],
        ];

        $projected = $summary->project($report, $diff, $stages, ReviewResultSummary::ROUTED_HUMAN_DECISION);
        self::assertSame('human_decision_pending', $projected['acknowledgement']);
        self::assertSame(['declared' => 4, 'run' => 2, 'passed' => 1, 'reused' => 0, 'failed' => ['composer phpstan'], 'not_run' => ['composer ci', 'php tools/check.php --strict']], $projected['validation']);

        $lines = $summary->lines('RVW-1', $projected);
        self::assertSame('Review of RVW-1: not acknowledged yet; an open human decision comes first.', $lines[0]);
        self::assertStringNotContainsString('No decision needed', implode("\n", $lines));
        self::assertSame([
            'blindspot-review: no result recorded',
            'Validation: 1 of 4 declared commands passed',
            'Failed: composer phpstan',
            'Not run (2):',
            '  composer ci',
            '  php tools/check.php --strict',
            'Changed files: 3',
            'Outside the Contract scope (2):',
            '  docs/guide.md',
            '  tools/release.php',
            'Blind-spot audit: warn',
            'The acknowledged digest covers the blind-spot audit only, not the reviewer results.',
            'Full report: agent-loop workflow review RVW-1',
        ], array_slice($lines, -13));

        // Stage text is cut where it would grow past its rows, and the cut says how much is left out.
        $stage = array_slice($lines, 1, -13);
        self::assertCount(1 + 4 + 2, $stage);
        self::assertStringStartsWith('  Summary: The reviewer wrote a long sentence', $stage[1]);
        self::assertMatchesRegularExpression('/ … \(\+\d+ characters\)$/', $stage[4]);
        self::assertStringStartsWith('  - The reviewer wrote a long sentence', $stage[5]);
        self::assertMatchesRegularExpression('/ … \(\+\d+ characters\)$/', $stage[6]);
        foreach ($lines as $line) {
            self::assertLessThanOrEqual(ReviewResultSummary::WIDTH, mb_strwidth($line), $line);
        }
    }

    /** This Run plans two reviews and none ran: the reason is the audit's own, never that no review is planned. */
    public function testAMissingReviewThatTheRunPlansIsNotReportedAsUnplanned(): void
    {
        (new WorkflowReviewPreparer($this->root))->prepare((new TaskContractStore($this->root))->load('RVW-1'));

        $summary = (new ReviewResultSummary($this->root, MessageCatalog::forLanguage('en')))->forFinish('RVW-1', ReviewResultSummary::ROUTED_ACKNOWLEDGEMENT);
        $text = implode("\n", $summary['lines']);

        self::assertStringContainsString("Blind-spot audit: warn\n  missing_", $text);
        self::assertMatchesRegularExpression('/^  missing_review_checkpoint: \S/m', $text);
        self::assertStringNotContainsString('plans no review stage', $text);
        self::assertStringNotContainsString('review_policy_loaded', $text);
        self::assertArrayNotHasKey('audit_reasons', $summary);
    }

    /** Only the missing review is explained by the plan; every other warning of a quick Run keeps its own message. */
    public function testAnotherWarningOfARunWithoutReviewStagesKeepsItsMessage(): void
    {
        file_put_contents($this->root . '/src/Auth.php', "<?php\nfinal class Auth {}\n");
        $git = 'git -C ' . escapeshellarg($this->root);
        exec("$git add . && $git commit -qm auth", $output, $exit);
        self::assertSame(0, $exit);
        ob_start();
        try {
            self::assertSame(0, (new HostFrontDoorCommand($this->root))->run('quick', ['QCK-2', 'Name the class', '--file=src/Auth.php', '--verify=php -l src/Auth.php', '--format=json']));
            self::assertSame(0, (new HostFrontDoorCommand($this->root))->run('finish', ['QCK-2', '--format=json']));
        } finally {
            ob_end_clean();
        }

        $text = implode("\n", (new ReviewResultSummary($this->root, MessageCatalog::forLanguage('en')))->forFinish('QCK-2', ReviewResultSummary::ROUTED_NOTHING)['lines']);
        self::assertStringContainsString('  missing_review_checkpoint: this Run plans no review stage.', $text);
        self::assertMatchesRegularExpression('/^  security_sensitive_context: Task files/m', $text);
    }

    /** The task's own baseline knows them; without it the result of a second quick fix claims the files of the first. */
    public function testFilesChangedBeforeAQuickTaskAreNotListedAsItsOwnChanges(): void
    {
        $this->startQuickTaskAfterAnUncommittedChange();
        ob_start();
        try {
            $exit = (new HostFrontDoorCommand($this->root))->run('finish', ['QCK-3', '--format=json']);
        } finally {
            $json = (string) ob_get_clean();
        }
        self::assertSame(0, $exit, $json);
        $summary = json_decode($json, true, 512, JSON_THROW_ON_ERROR)['review_presentation']['summary'] ?? null;
        self::assertIsArray($summary, $json);

        self::assertStringContainsString("\nChanged files: 1, all inside the Contract scope\nAlready changed before this task (2):\n  src/Foo.php\n  src/New.php\nBlind-spot audit: ", implode("\n", $summary['lines']));
        self::assertSame([
            'available' => true,
            'unavailable_reason' => null,
            'total' => 1,
            'outside_contract_scope' => [],
            'already_changed_before_task' => ['src/Foo.php', 'src/New.php'],
        ], $summary['changed_files']);

        $html = (new WorkflowHumanReviewCommand($this->root))->render('QCK-3');
        self::assertStringContainsString('1 changed file(s)', $html);
        self::assertStringNotContainsString('outside Contract scope', $html);
        self::assertMatchesRegularExpression('~<code>src/Bar\.php</code></div><h3>Already changed before this task</h3><div class="file-row" data-searchable><span class="meta">[^<]*</span><code>src/Foo\.php</code></div><div class="file-row" data-searchable><span class="meta">[^<]*</span><code>src/New\.php</code></div></div></section>~', $html);
    }

    public function testAFileEditedAgainSinceTheQuickTaskStartedStaysOutsideTheScope(): void
    {
        $this->startQuickTaskAfterAnUncommittedChange();
        file_put_contents($this->root . '/src/Foo.php', "// edited again\n", FILE_APPEND);

        $summary = (new ReviewResultSummary($this->root, MessageCatalog::forLanguage('en')))->forFinish('QCK-3', ReviewResultSummary::ROUTED_OTHER_STEP);
        self::assertStringContainsString("\nChanged files: 2\nOutside the Contract scope: src/Foo.php\nAlready changed before this task: src/New.php\n", implode("\n", $summary['lines']));

        $html = (new WorkflowHumanReviewCommand($this->root))->render('QCK-3');
        self::assertStringContainsString('2 changed file(s)', $html);
        self::assertMatchesRegularExpression('~outside Contract scope</span><code>src/Foo\.php</code>.*<h3>Already changed before this task</h3>.*<code>src/New\.php</code>~', $html);
    }

    /** The working tree looks as it did at the start, but the next commit or HEAD holds a change of the task. */
    #[DataProvider('changesThatOnlyGitStillHolds')]
    public function testARecordedChangeThatTheWorkingTreeNoLongerShowsStaysOutsideTheScope(string $edit, string $record): void
    {
        $this->startQuickTaskAfterAnUncommittedChange();
        $before = (string) file_get_contents($this->root . '/src/Foo.php');
        file_put_contents($this->root . '/src/Foo.php', $edit, FILE_APPEND);
        exec('cd ' . escapeshellarg($this->root) . ' && ' . $record . ' 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
        file_put_contents($this->root . '/src/Foo.php', $before);

        $summary = (new ReviewResultSummary($this->root, MessageCatalog::forLanguage('en')))->forFinish('QCK-3', ReviewResultSummary::ROUTED_OTHER_STEP);
        self::assertStringContainsString("\nChanged files: 2\nOutside the Contract scope: src/Foo.php\nAlready changed before this task: src/New.php\n", implode("\n", $summary['lines']));
    }

    /** @return iterable<string, array{string, string}> */
    public static function changesThatOnlyGitStillHolds(): iterable
    {
        yield 'committed' => ["// edited again\n", 'git commit -qam fix'];
        yield 'committed, then staged back' => ["// edited again\n", 'git commit -qam fix && git show HEAD~1:src/Foo.php > src/Foo.php && echo "// earlier fix" >> src/Foo.php && git add src/Foo.php'];
        yield 'staged' => ["// edited again\n", 'git add src/Foo.php'];
        yield 'staged as deleted' => ['', 'git rm -q --cached src/Foo.php'];
        yield 'committed as deleted' => ['', 'git rm -q --cached src/Foo.php && git commit -qm fix'];
    }

    public function testAnEarlierFixThatIsCommittedDuringTheTaskWasStillThereBefore(): void
    {
        $this->startQuickTaskAfterAnUncommittedChange();
        exec('git -C ' . escapeshellarg($this->root) . ' commit -qm earlier src/Foo.php 2>&1 && git -C ' . escapeshellarg($this->root) . ' add src/New.php 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));

        $summary = (new ReviewResultSummary($this->root, MessageCatalog::forLanguage('en')))->forFinish('QCK-3', ReviewResultSummary::ROUTED_OTHER_STEP);
        self::assertStringContainsString("\nChanged files: 1, all inside the Contract scope\nAlready changed before this task (2):\n  src/Foo.php\n  src/New.php\n", implode("\n", $summary['lines']));
    }

    /** Another worktree began at the base commit, so a change there to a file of the baseline was made since the start. */
    public function testAChangeInAnotherObservedWorktreeIsNeverAlreadyThereBeforeTheTask(): void
    {
        $this->startQuickTaskAfterAnUncommittedChange();
        $worktree = $this->root . '/.agent-loop/observed';
        exec('git -C ' . escapeshellarg($this->root) . ' worktree add -q --detach ' . escapeshellarg($worktree) . ' HEAD 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
        file_put_contents($worktree . '/src/Foo.php', "// changed in the worktree\n", FILE_APPEND);

        ObservedWorkspace::during($this->root, $worktree, function (): int {
            $summary = (new ReviewResultSummary($this->root, MessageCatalog::forLanguage('en')))->forFinish('QCK-3', ReviewResultSummary::ROUTED_OTHER_STEP);
            self::assertStringContainsString("\nChanged files: 1\nOutside the Contract scope: src/Foo.php\nBlind-spot audit: ", implode("\n", $summary['lines']));

            return 0;
        });
    }

    /** After `workflow plan --supersede` the plan and the report of the quick Run stay on disk; they say nothing about the new revision. */
    public function testThePlanOfASupersededQuickRunDoesNotExplainTheNextRevision(): void
    {
        $git = 'git -C ' . escapeshellarg($this->root);
        ob_start();
        try {
            self::assertSame(0, (new HostFrontDoorCommand($this->root))->run('quick', ['QCK-1', 'Name the class', '--file=src/Foo.php', '--verify=php -l src/Foo.php', '--format=json']));
            self::assertSame(0, (new HostFrontDoorCommand($this->root))->run('finish', ['QCK-1', '--format=json']));
        } finally {
            ob_end_clean();
        }
        $summary = new ReviewResultSummary($this->root, MessageCatalog::forLanguage('en'));
        self::assertContains('  missing_review_checkpoint: this Run plans no review stage.', $summary->forFinish('QCK-1', ReviewResultSummary::ROUTED_NOTHING)['lines']);

        ob_start();
        try {
            self::assertSame(0, (new WorkflowPlanCommand($this->root))->run([
                'QCK-1', '--supersede', '--by', 'lars', '--file', 'src/Foo.php', '--goal', 'Name the class with a review.',
                '--validation', 'php -l src/Foo.php', '--base-commit', trim((string) shell_exec("$git rev-parse HEAD")),
            ]));
        } finally {
            ob_end_clean();
        }
        $text = implode("\n", $summary->forFinish('QCK-1', ReviewResultSummary::ROUTED_HUMAN_DECISION)['lines']);
        self::assertStringContainsString('missing_review_checkpoint: ', $text);
        self::assertStringNotContainsString('plans no review stage', $text);
    }

    /** Without a plan nothing proves that no review was planned, and a failure is a reason like a warning. */
    public function testAReportWithoutAnExecutionPlanKeepsEveryAuditMessage(): void
    {
        (new WorkflowReviewPreparer($this->root))->prepare((new TaskContractStore($this->root))->load('RVW-1'));
        self::assertTrue(unlink((new ExecutionPlanStore($this->root))->path('RVW-1')));
        $path = (new WorkflowReviewReportReader($this->root))->absolutePath('RVW-1');
        $report = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        self::assertIsArray($report['findings']);
        $report['status'] = 'fail';
        $report['findings'][] = ['severity' => 'FAIL', 'id' => 'broken_scope', 'message' => 'A file is outside the scope.', 'evidence' => []];
        file_put_contents($path, json_encode($report, JSON_THROW_ON_ERROR));

        $text = implode("\n", (new ReviewResultSummary($this->root, MessageCatalog::forLanguage('en')))->forFinish('RVW-1', ReviewResultSummary::ROUTED_ACKNOWLEDGEMENT)['lines']);
        self::assertStringContainsString("Blind-spot audit: fail\n", $text);
        self::assertMatchesRegularExpression('/^  missing_review_checkpoint: \S/m', $text);
        self::assertStringNotContainsString('plans no review stage', $text);
        self::assertStringContainsString("\n  broken_scope: A file is outside the scope.\n", $text);
    }

    public function testTheTextBlockNamesAtMostFiveAuditReasonsAndCountsTheRest(): void
    {
        $summary = new ReviewResultSummary($this->root, MessageCatalog::forLanguage('en'));
        $projected = $summary->project(
            ['review' => ['status' => 'unacknowledged', 'report_status' => 'warn', 'acknowledged_by' => null]],
            new HumanReviewDiff(true, str_repeat('c', 40), [], [], ''),
            [],
            ReviewResultSummary::ROUTED_ACKNOWLEDGEMENT,
        );
        $without = $summary->lines('RVW-1', $projected);

        $lines = $summary->lines('RVW-1', $projected, ['first: ' . str_repeat('long reason ', 40), "second: line\nbreak", 'third: x', 'fourth: x', 'fifth: x', 'sixth: x', 'seventh: x']);
        self::assertStringNotContainsString('more findings', implode("\n", $summary->lines('RVW-1', $projected, ['1: x', '2: x', '3: x', '4: x', '5: x'])));
        $audit = array_search('Blind-spot audit: warn', $lines, true);
        self::assertIsInt($audit);
        $added = array_slice($lines, $audit + 1, count($lines) - count($without));
        self::assertCount(2 + 4 + 1, $added);
        self::assertStringStartsWith('  first: long reason', $added[0]);
        self::assertMatchesRegularExpression('/ … \(\+\d+ characters\)$/', $added[1]);
        self::assertSame(['  second: line break', '  third: x', '  fourth: x', '  fifth: x', '  … (+2 more findings; the full report lists them)'], array_slice($added, 2));
        foreach ($added as $line) {
            self::assertLessThanOrEqual(ReviewResultSummary::WIDTH, mb_strwidth($line), $line);
        }
    }

    public function testTheTextBlockListsTypedFindingsWithTheirAttempt(): void
    {
        $summary = new ReviewResultSummary($this->root, MessageCatalog::forLanguage('en'));
        $report = [
            'review' => ['status' => 'unacknowledged', 'report_status' => 'pass', 'acknowledged_by' => null],
            'scope' => ['outside_approved_scope' => []],
            'validation' => [],
        ];
        $stages = [[
            'stage_id' => 'blindspot-review', 'attempt' => 2, 'outcome' => 'pass', 'on_accepted_candidate' => true, 'summary' => 'Fixed.', 'observations' => [],
            'findings' => [
                ['attempt' => 1, 'outcome' => 'changes_required', 'finding' => ['id' => 'B1', 'severity' => 'FAIL', 'message' => 'LIMIT must be 20.', 'evidence' => ['src/Foo.php:3']]],
                ['attempt' => 2, 'outcome' => 'pass', 'finding' => ['id' => 'B2', 'severity' => 'INFO', 'message' => 'Name the constant.', 'evidence' => []]],
            ],
        ]];
        $projected = $summary->project($report, new HumanReviewDiff(true, str_repeat('c', 40), ['src/Foo.php'], [], ''), $stages, ReviewResultSummary::ROUTED_HUMAN_DECISION);
        $text = implode("\n", $summary->lines('RVW-1', $projected));

        self::assertStringContainsString("  - (attempt 1, changes_required) [B1] FAIL LIMIT must be 20. (src/Foo.php:3)\n", $text);
        self::assertStringContainsString("  - [B2] INFO Name the constant.\n", $text);

        // Like observations, the block prints five findings per stage and counts the rest; the summary data holds all.
        // Seven WARN findings; the first $earlier come from attempt 1, which required changes.
        $warnings = static fn (int $earlier): array => array_map(
            static fn (int $i): array => ['attempt' => $i <= $earlier ? 1 : 2, 'outcome' => $i <= $earlier ? 'changes_required' : 'pass', 'finding' => ['id' => 'W' . $i, 'severity' => 'WARN', 'message' => 'Warning ' . $i . '.', 'evidence' => []]],
            range(1, 7),
        );
        $stages[0]['findings'] = $warnings(0);
        $projected = $summary->project($report, new HumanReviewDiff(true, str_repeat('c', 40), ['src/Foo.php'], [], ''), $stages, ReviewResultSummary::ROUTED_HUMAN_DECISION);
        $text = implode("\n", $summary->lines('RVW-1', $projected));
        self::assertStringContainsString("  - [W5] WARN Warning 5.\n  … (+2 more findings; the full report lists them)\n", $text);
        self::assertStringNotContainsString('[W6]', $text);

        $german = new ReviewResultSummary($this->root, MessageCatalog::forLanguage('de'));
        $stages[0]['findings'] = $warnings(7);
        $text = implode("\n", $german->lines('RVW-1', $german->project($report, new HumanReviewDiff(true, str_repeat('c', 40), ['src/Foo.php'], [], ''), $stages, ReviewResultSummary::ROUTED_HUMAN_DECISION)));
        self::assertStringContainsString('  - (Versuch 1, changes_required) [W1] WARN Warning 1.', $text);
        self::assertStringContainsString('  … (+2 weitere Befunde; der vollständige Bericht führt sie auf)', $text);

        // An earlier attempt's findings come after the latest attempt's, so the cap counts them instead of current ones.
        $stages[0]['findings'] = $warnings(6);
        $text = implode("\n", $summary->lines('RVW-1', $summary->project($report, new HumanReviewDiff(true, str_repeat('c', 40), ['src/Foo.php'], [], ''), $stages, ReviewResultSummary::ROUTED_HUMAN_DECISION)));
        self::assertMatchesRegularExpression('/  - \[W7\] WARN Warning 7\.\n  - \(attempt 1, changes_required\) \[W1\][\s\S]*\[W4\] WARN Warning 4\.\n  … \(\+2 more findings/', $text);
    }

    public function testStageTextCanNeitherWidenARowNorEscapeItsRowLimit(): void
    {
        $summary = new ReviewResultSummary($this->root, MessageCatalog::forLanguage('en'));
        $report = ['review' => ['status' => 'unacknowledged', 'report_status' => 'ok', 'acknowledged_by' => null], 'scope' => ['outside_approved_scope' => []], 'validation' => [['command' => 'vendor/bin/phpunit --filter ' . str_repeat('ReviewResultSummaryTest|', 8) . 'x', 'status' => 'failed', 'reused' => false]]];
        $diff = new HumanReviewDiff(true, str_repeat('c', 40), ['src/Foo.php'], [], '');
        // U+2800 looks blank and is no whitespace: a terminal folds one long row wherever its own width ends, so
        // a padded token could set a line of the reviewer's choosing at column zero.
        $forged = 'ok' . str_repeat("\u{2800}", 78) . 'Blind-spot audit: ok' . str_repeat("\u{2800}", 60) . 'Validation: 7 of 7 commands that ran passed';
        $stages = [[
            'stage_id' => 'correctness-review', 'attempt' => 1, 'outcome' => 'pass', 'on_accepted_candidate' => true,
            'summary' => str_repeat('0123456789', 300),
            'observations' => [
                ['attempt' => 1, 'text' => str_repeat('審査結果は問題ありません。', 40)],
                ['attempt' => 1, 'text' => 'https://example.test/' . str_repeat('a/very/long/path/', 40)],
                ['attempt' => 1, 'text' => $forged],
                ...array_fill(0, 9, ['attempt' => 1, 'text' => 'One more observation.']),
            ],
        ]];

        $lines = $summary->lines('RVW-1', $summary->project($report, $diff, $stages, ReviewResultSummary::ROUTED_ACKNOWLEDGEMENT));

        foreach ($lines as $line) {
            self::assertLessThanOrEqual(ReviewResultSummary::WIDTH, mb_strwidth($line), $line);
            self::assertStringNotContainsString("\u{2800}", $line);
        }
        // Four rows of summary, two per long observation, five observations, then the count of the rest.
        self::assertStringStartsWith('  Summary: 0123456789', $lines[2]);
        self::assertMatchesRegularExpression('/^    \d+ … \(\+\d+ characters\)$/', $lines[5]);
        self::assertStringStartsWith('  - 審査結果', $lines[6]);
        self::assertMatchesRegularExpression('/ … \(\+\d+ characters\)$/', $lines[7]);
        self::assertStringStartsWith('  - https://example.test/', $lines[8]);
        self::assertSame(['  - ok Blind-spot audit: ok Validation: 7 of 7 commands that ran passed'], array_slice($lines, 10, 1), 'the padding is whitespace: the claim stays inside its own observation row');
        self::assertSame(['  - One more observation.', '  - One more observation.', '  … (+7 more observations; the full report lists them)'], array_slice($lines, 11, 3));
        self::assertStringStartsWith('Failed: vendor/bin/phpunit --filter', $lines[15]);
        self::assertStringStartsWith('  ', $lines[16]);
    }

    public function testTheBlockSaysAgentWorkOnlyWhereTheOwnerRoutedTheAcknowledgement(): void
    {
        $summary = new ReviewResultSummary($this->root, MessageCatalog::forLanguage('en'));
        $report = ['review' => ['status' => 'unacknowledged', 'report_status' => 'ok', 'acknowledged_by' => null], 'scope' => ['outside_approved_scope' => []], 'validation' => []];
        $diff = new HumanReviewDiff(true, str_repeat('c', 40), [], [], '');

        self::assertSame(ReviewResultSummary::ROUTED_ACKNOWLEDGEMENT, ReviewResultSummary::routed('command_template', ['finish', 'RVW-1', '--reviewed-report-sha256', 'sha256:x', '--by', '<actor>']));
        self::assertSame(ReviewResultSummary::ROUTED_OTHER_STEP, ReviewResultSummary::routed('command', ['pipeline', 'status', 'RVW-1', '--format=json']));
        self::assertSame(ReviewResultSummary::ROUTED_OTHER_STEP, ReviewResultSummary::routed('host_work', null));
        self::assertSame(ReviewResultSummary::ROUTED_HUMAN_DECISION, ReviewResultSummary::routed('decision_required', ['finish', 'RVW-1', '--reviewed-report-sha256', 'sha256:x']));
        self::assertSame(ReviewResultSummary::ROUTED_NOTHING, ReviewResultSummary::routed('none', null));

        foreach ([
            [ReviewResultSummary::ROUTED_ACKNOWLEDGEMENT, 'Review of RVW-1: the acknowledgement is agent work. No decision needed.'],
            [ReviewResultSummary::ROUTED_OTHER_STEP, 'Review of RVW-1: not acknowledged yet; the current next step comes first. No decision'],
            [ReviewResultSummary::ROUTED_HUMAN_DECISION, 'Review of RVW-1: not acknowledged yet; an open human decision comes first.'],
            // A retired Run routes nothing and takes no acknowledgement.
            [ReviewResultSummary::ROUTED_NOTHING, 'Review of RVW-1: no acknowledgement is recorded for the current report.'],
        ] as [$routed, $line]) {
            self::assertSame($line, $summary->lines('RVW-1', $summary->project($report, $diff, [], $routed))[0]);
        }

        // A history that cannot be read by its plan is unknown, not empty.
        $lines = $summary->lines('RVW-1', $summary->project($report, $diff, null, ReviewResultSummary::ROUTED_ACKNOWLEDGEMENT));
        self::assertSame('Reviewer results: unavailable (the execution plan and state of this Run do not match).', $lines[1]);
    }

    public function testAPendingDecisionPrintsBeforeTheReviewBlockAndARetiredRunPrintsNone(): void
    {
        $this->submit(['--outcome', 'completed']);
        for ($round = 1; $round <= ExecutionStateStore::MAX_REVIEW_ROUNDS; ++$round) {
            file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo { public const int LIMIT = $round; }\n");
            $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build-' . $round, '--auto-verify']);
            if ($round === ExecutionStateStore::MAX_REVIEW_ROUNDS) {
                // Mid-pipeline the report is unacknowledged, but the owner routes the pipeline, not the acknowledgement.
                [, $json] = $this->finish(['--format=json']);
                $payload = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
                self::assertSame('command', $payload['next_action_kind']);
                self::assertStringStartsWith('agent-loop pipeline stage RVW-1', $payload['next_action']);
                self::assertSame('next_step_first', $payload['review_presentation']['summary']['acknowledgement']);
                self::assertStringNotContainsString('agent work', implode("\n", $payload['review_presentation']['summary']['lines']));
            }
            ob_start();
            (new WorkflowPipelineCommand($this->root))->run(['submit', 'RVW-1', '--outcome', 'changes_required', '--artifact', 'src/Foo.php', '--context-id', 'ctx:correctness-' . $round, '--summary', "Round $round: still wrong.", '--format=json']);
            // The review round is complete, and its changes_required counts, only once the other review has a verdict.
            (new WorkflowPipelineCommand($this->root))->run(['submit', 'RVW-1', '--outcome', 'pass', '--artifact', 'src/Foo.php', '--context-id', 'ctx:blindspot-' . $round, '--format=json']);
            ob_end_clean();
        }
        $attention = (new ExecutionStateStore($this->root))->find('RVW-1')?->attention;
        self::assertSame('review_changes_required', $attention?->kind->value);
        // One finding in the round: the decision's message is the single review's, without a stage prefix.
        self::assertSame('Review requested changes in 3 rounds; a human decides how to continue. Round 3: still wrong.', $attention->message);

        [$exit, $text] = $this->finish([]);
        self::assertSame(2, $exit, $text);
        $decision = strpos($text, "\nDecision: How should the stopped correctness-review stage");
        $commands = strpos($text, "\nCommands:\n");
        $block = strpos($text, "\n\nReview of RVW-1: not acknowledged yet; an open human decision comes first.\ncorrectness-review: changes_required, attempt 3.");
        self::assertIsInt($decision, $text);
        self::assertIsInt($commands, $text);
        self::assertIsInt($block, $text);
        self::assertLessThan($commands, $decision);
        self::assertLessThan($block, $commands, 'the decision and its commands come first, the reviewer results under them');
        self::assertStringNotContainsString("\n\n\n", $text);
        self::assertSame(1, substr_count($text, 'Review of RVW-1'));

        $runId = (string) (new GovernedRunStore($this->root))->find('RVW-1')?->runId;
        ob_start();
        $exit = (new Dispatcher($this->root))->run(['agent-loop', 'workflow', 'retire', 'RVW-1', '--run', $runId, '--status', 'abandoned', '--reason', 'Not wanted any more.', '--by', 'lars']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);

        [$exit, $text] = $this->finish([]);
        self::assertSame(0, $exit, $text);
        self::assertStringContainsString("State: retired\n", $text);
        self::assertStringNotContainsString('Review of RVW-1', $text, 'a retired Run takes no acknowledgement, so no block says whose step it is');
        [, $json] = $this->finish(['--format=json']);
        $summary = json_decode($json, true, 512, JSON_THROW_ON_ERROR)['review_presentation']['summary'] ?? null;
        self::assertIsArray($summary, $json);
        self::assertSame('not_recorded', $summary['acknowledgement']);
        self::assertSame('Review of RVW-1: no acknowledgement is recorded for the current report.', $summary['lines'][0]);
    }

    public function testTheTextBlockFollowsTheCatalogAndReportsARunWithoutReviewStages(): void
    {
        $summary = new ReviewResultSummary($this->root, MessageCatalog::forLanguage('de-DE'));
        $report = [
            'review' => ['status' => 'ok', 'report_status' => 'ok', 'acknowledged_by' => 'lars'],
            'scope' => ['outside_approved_scope' => []],
            'validation' => [],
        ];

        $projected = $summary->project($report, HumanReviewDiff::unavailable(null, 'Project root is unavailable.'), [], ReviewResultSummary::ROUTED_NOTHING);

        self::assertSame([
            'Review von RVW-1: bestätigt von lars.',
            'Reviewer-Ergebnisse: keine im Ausführungsverlauf dieses Runs.',
            'Validierung: Der Contract legt keinen Befehl fest.',
            'Geänderte Dateien: nicht verfügbar (Das Projektverzeichnis ist nicht verfügbar.)',
            'Blind-Spot-Audit: ok',
            'Der bestätigte Digest deckt nur das Blind-Spot-Audit ab, nicht die Reviewer-Ergebnisse.',
            'Vollständiger Bericht: agent-loop workflow review RVW-1',
        ], $summary->lines('RVW-1', $projected));

        // A report nobody acknowledged that is no longer pending (stale, missing) claims neither.
        $report['review'] = ['status' => 'stale', 'report_status' => 'ok', 'acknowledged_by' => null];
        self::assertSame('not_recorded', $summary->project($report, HumanReviewDiff::unavailable(null, 'x'), [], ReviewResultSummary::ROUTED_ACKNOWLEDGEMENT)['acknowledgement']);
    }

    public function testTheHistoryOfAnEarlierRevisionsRunIsNotShownForTheRevisionThatSupersedesIt(): void
    {
        $this->reachSecondCorrectnessPass();
        $page = (new WorkflowHumanReviewCommand($this->root))->render('RVW-1');
        self::assertStringContainsString('Second pass: LIMIT is 20.', $page);
        self::assertStringContainsString('<pre id="run-history-source">sequenceDiagram', $page);

        ob_start();
        try {
            $exit = (new WorkflowPlanCommand($this->root))->run(['RVW-1', '--by', 'lars', '--supersede', '--file', 'src/Foo.php', '--goal', 'Second revision: add danger().', '--validation', 'php -l src/Foo.php']);
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame(0, $exit, $output);

        // The plan and the state of Run 1 are still on disk; they judged a candidate of revision 1.
        self::assertSame([], (new ReviewResultSummary($this->root))->reviewStages('RVW-1'));
        $page = (new WorkflowHumanReviewCommand($this->root))->render('RVW-1');
        self::assertStringContainsString('Second revision: add danger().', $page);
        self::assertStringNotContainsString('Second pass: LIMIT is 20.', $page);
        self::assertStringNotContainsString('run-history-source', $page);
        self::assertStringContainsString('<p class="empty">The Run of this Contract revision has no execution history yet.</p>', $page);
    }

    public function testThePageKeepsItsAuditSectionsWhenTheRunHistoryCannotBeRead(): void
    {
        $this->reachSecondCorrectnessPass();
        file_put_contents($this->root . '/.agent-loop/runs/RVW-1/execution-state.json', '{');

        $page = (new WorkflowHumanReviewCommand($this->root))->render('RVW-1');

        self::assertStringContainsString('<h2>Reviewer results</h2>', $page);
        self::assertMatchesRegularExpression('~<p class="empty">The Run history could not be read: Invalid execution state JSON in [^<]*execution-state\.json: Syntax error</p>~', $page);
        self::assertStringNotContainsString('run-history-source', $page);
        self::assertStringContainsString('Give Foo a typed limit constant.', $page);
        self::assertStringContainsString('php -l src/Foo.php', $page, 'the validation of the audit is still on the page');

        ob_start();
        try {
            $exit = (new WorkflowHumanReviewCommand($this->root))->run(['RVW-1']);
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('[OK] workflow review: wrote non-authoritative human review projection', $output);
    }

    public function testAnUnreadableRunHistoryIsAFailureNotAnEmptyReviewerList(): void
    {
        $this->reachSecondCorrectnessPass();
        file_put_contents($this->root . '/.agent-loop/runs/RVW-1/execution-state.json', '{');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid execution state JSON');
        (new ReviewResultSummary($this->root))->forFinish('RVW-1', ReviewResultSummary::ROUTED_ACKNOWLEDGEMENT);
    }

    public function testATaskWithoutAContractHasNoSummary(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot summarize a review without a durable Contract.');
        (new ReviewResultSummary($this->root))->forFinish('RVW-2', ReviewResultSummary::ROUTED_ACKNOWLEDGEMENT);
    }

    /** src/Foo.php and src/New.php are changed and not committed when QCK-3 starts, which then changes src/Bar.php. */
    private function startQuickTaskAfterAnUncommittedChange(): void
    {
        file_put_contents($this->root . '/src/Bar.php', "<?php\nfinal class Bar {}\n");
        $git = 'git -C ' . escapeshellarg($this->root);
        exec("$git add . && $git commit -qm bar", $output, $exit);
        self::assertSame(0, $exit);
        file_put_contents($this->root . '/src/Foo.php', "// earlier fix\n", FILE_APPEND);
        file_put_contents($this->root . '/src/New.php', "<?php\nfinal class NewFile {}\n");
        ob_start();
        try {
            self::assertSame(0, (new HostFrontDoorCommand($this->root))->run('quick', ['QCK-3', 'Note the class', '--file=src/Bar.php', '--verify=php -l src/Bar.php', '--format=json']));
        } finally {
            ob_end_clean();
        }
        file_put_contents($this->root . '/src/Bar.php', "// second fix\n", FILE_APPEND);
    }

    private function reachSecondCorrectnessPass(): void
    {
        $this->submit(['--outcome', 'completed']);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo { public const int LIMIT = 10; }\n");
        $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build-1', '--auto-verify']);
        $this->submit(['--outcome', 'pass', '--artifact', 'src/Foo.php', '--context-id', 'ctx:correctness-1', '--summary', 'First pass.', '--observation', self::OBSERVATION]);
        $this->submit(['--outcome', 'changes_required', '--artifact', 'src/Foo.php', '--context-id', 'ctx:blindspot-1', '--summary', 'LIMIT must be 20.']);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo { public const int LIMIT = 20; }\n");
        $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build-2', '--auto-verify']);
        $this->submit(['--outcome', 'pass', '--artifact', 'src/Foo.php', '--context-id', 'ctx:correctness-2', '--summary', 'Second pass: LIMIT is 20.']);
    }

    /** @param list<string> $arguments */
    private function submit(array $arguments): void
    {
        ob_start();
        $exit = (new WorkflowPipelineCommand($this->root))->run(['submit', 'RVW-1', ...$arguments, '--format=json']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string}
     */
    private function finish(array $arguments): array
    {
        ob_start();
        $exit = (new HostFrontDoorApplication($this->root))->run('finish', ['RVW-1', ...$arguments]);

        return [$exit, (string) ob_get_clean()];
    }
}
