<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\HumanReviewDiff;
use voku\AgentLoop\Workflow\ReviewResultSummary;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowExecutionProfileCommand;
use voku\AgentLoop\Workflow\WorkflowHumanReviewCommand;
use voku\AgentLoop\Workflow\WorkflowPipelineCommand;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;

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
        self::assertSame(
            ['correctness-review' => null, 'blindspot-review' => null],
            array_column($summary->reviewStages('RVW-1'), 'outcome', 'stage_id'),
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
            ],
            [
                'stage_id' => 'blindspot-review',
                'attempt' => 1,
                'outcome' => 'changes_required',
                'on_accepted_candidate' => false,
                'summary' => 'LIMIT must be 20.',
                'observations' => [],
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
        self::assertSame(['declared' => 1, 'run' => 1, 'passed' => 1, 'reused' => 1, 'failed' => [], 'not_run' => []], $summary['validation']);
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
            'Validation: 1 of 1 commands that ran passed (1 reused, not executed again)',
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

        // The finish that closes the Run prints the block once more, now naming who acknowledged.
        [$exit, $text] = $this->finish(['--learning', 'no_durable_learning', '--learning-reason', 'The observation is local to this fixture.', '--by', 'claude']);
        self::assertSame(0, $exit, $text);
        $closed = ['Review of RVW-1: acknowledged by claude.', ...array_slice($summary['lines'], 1)];
        self::assertStringContainsString("Complete: yes\n\n" . implode("\n", $closed) . "\n\nNext: none\n", $text);
        self::assertStringNotContainsString('No decision needed', $text);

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

        $projected = $summary->project($report, $diff, $stages, true);
        self::assertSame('human_decision_pending', $projected['acknowledgement']);
        self::assertSame(['declared' => 4, 'run' => 2, 'passed' => 1, 'reused' => 0, 'failed' => ['composer phpstan'], 'not_run' => ['composer ci', 'php tools/check.php --strict']], $projected['validation']);

        $lines = $summary->lines('RVW-1', $projected);
        self::assertSame('Review of RVW-1: not acknowledged yet; an open human decision comes first.', $lines[0]);
        self::assertStringNotContainsString('No decision needed', implode("\n", $lines));
        self::assertSame([
            'blindspot-review: no result recorded',
            'Validation: 1 of 2 commands that ran passed',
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
            self::assertLessThanOrEqual(ReviewResultSummary::WIDTH, mb_strlen($line), $line);
        }
    }

    public function testTheTextBlockFollowsTheCatalogAndReportsARunWithoutReviewStages(): void
    {
        $summary = new ReviewResultSummary($this->root, MessageCatalog::forLanguage('de-DE'));
        $report = [
            'review' => ['status' => 'ok', 'report_status' => 'ok', 'acknowledged_by' => 'lars'],
            'scope' => ['outside_approved_scope' => []],
            'validation' => [],
        ];

        $projected = $summary->project($report, HumanReviewDiff::unavailable(null, 'Project root is unavailable.'), [], false);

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
        self::assertSame('not_recorded', $summary->project($report, HumanReviewDiff::unavailable(null, 'x'), [], false)['acknowledgement']);
    }

    public function testAnUnreadableRunHistoryIsAFailureNotAnEmptyReviewerList(): void
    {
        $this->reachSecondCorrectnessPass();
        file_put_contents($this->root . '/.agent-loop/runs/RVW-1/execution-state.json', '{');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid execution state JSON');
        (new ReviewResultSummary($this->root))->forFinish('RVW-1', false);
    }

    public function testATaskWithoutAContractHasNoSummary(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot summarize a review without a durable Contract.');
        (new ReviewResultSummary($this->root))->forFinish('RVW-2', false);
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
