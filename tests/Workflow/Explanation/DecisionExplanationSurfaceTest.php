<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Workflow\Explanation;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Workflow\DecisionHistory;
use voku\AgentLoop\Workflow\DecisionTrace;
use voku\AgentLoop\Workflow\ProcessReviewCommand;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\WorkflowHistoryCommand;
use voku\AgentLoop\Workflow\Explanation\DecisionBinding;
use voku\AgentLoop\Workflow\Explanation\DecisionExplanationSurface;
use voku\AgentLoop\Workflow\Explanation\WorkflowExplainCommand;
use voku\AgentLoop\Workflow\TaskContractStore;

final class DecisionExplanationSurfaceTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-explain-surface-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0o775, true);
        (new TaskContractStore($this->root))->create(
            taskId: 'EXPLAIN-1',
            goal: 'Pick the ownership model for shared asset roots.',
            scope: ['src/Init'],
            nonGoals: [],
            validation: ['composer ci'],
            plannedBy: 'codex',
        );
    }

    protected function tearDown(): void
    {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    public function testDisplayedVersionSurvivesReplacementAndApprovalReplay(): void
    {
        $file = $this->explanation($this->boundDecision());
        [, $out] = $this->explain(['EXPLAIN-1', '--from', $file, '--save', '--format', 'text']);
        $surface = DecisionExplanationSurface::forTask($this->root, 'EXPLAIN-1');
        self::assertNotNull($surface);
        $a = $surface->explanation->digest();
        self::assertStringContainsString('--explanation ' . $a, $out);
        file_put_contents($file, str_replace('Copy or share?', 'Replacement', (string) file_get_contents($file)));
        $this->explain(['EXPLAIN-1', '--from', $file, '--save']);
        $current = DecisionExplanationSurface::forTask($this->root, 'EXPLAIN-1');
        self::assertNotNull($current);
        self::assertSame('Replacement', $current->explanation->title);
        self::assertSame('Copy or share?', DecisionExplanationSurface::forTask($this->root, 'EXPLAIN-1', $a)?->explanation->title);
        $service = new \voku\AgentLoop\Workflow\WorkflowHumanDecisionService($this->root);
        $service->approveContract('EXPLAIN-1', 'developer', 1, explanation: $a);
        $service->approveContract('EXPLAIN-1', 'developer', 1, explanation: $current->explanation->digest());
        self::assertSame($a, (new TaskContractStore($this->root))->load('EXPLAIN-1')->explanationDigest);
    }

    public function testHistorySurvivesCorruptEvidenceAndShowsRevisions(): void
    {
        $file = $this->explanation($this->boundDecision());
        $this->explain(['EXPLAIN-1', '--from', $file, '--save']);
        $surface = DecisionExplanationSurface::forTask($this->root, 'EXPLAIN-1');
        self::assertNotNull($surface);
        $digest = $surface->explanation->digest();
        $store = new TaskContractStore($this->root);
        $store->reject('EXPLAIN-1', 'developer', 1, 'Change <scope>', kind: TaskContract::CHANGE_REQUEST, explanation: $digest);
        $store->revise('EXPLAIN-1', 'Revised <goal>', ['src/Init', 'tests'], [], ['composer test'], 'planner');
        $store->approve('EXPLAIN-1', 'developer', 2, explanation: $digest);
        $history = new DecisionHistory($this->root);
        $rows = $history->revisions('EXPLAIN-1');
        self::assertSame(['associated', 'unverified'], array_column($rows, 'association'));
        self::assertSame(['change_request', 'approved'], array_column($rows, 'outcome'));
        self::assertSame(['tests'], $rows[1]['delta']['scope']['added']);
        self::assertNull($rows[1]['reason']);
        $command = new WorkflowHistoryCommand($this->root);
        ob_start();
        $exit = $command->run(['EXPLAIN-1', '--format', 'html']);
        $html = (string) ob_get_clean();
        self::assertSame(0, $exit);
        self::assertStringContainsString('Change &lt;scope&gt;', $html);
        self::assertStringNotContainsString('<goal>', $html);
        ob_start();
        $command->run(['EXPLAIN-1', '--format', 'bundle']);
        $bundle = (string) ob_get_clean();
        self::assertStringNotContainsString('developer', $bundle);
        self::assertStringNotContainsString('Change <scope>', $bundle);
        file_put_contents($file, $bundle);
        ob_start();
        $result = $command->run(['--verify', $file]);
        ob_end_clean();
        self::assertSame(0, $result);
        file_put_contents($file, str_replace('approved', 'other', $bundle));
        self::assertSame(1, $command->run(['--verify', $file]));
        $path = (new ProjectLayout($this->root))->explanationArchivePath('EXPLAIN-1', $digest);
        file_put_contents($path, '{');
        self::assertSame('unavailable', $history->revisions('EXPLAIN-1')[0]['association']);
        self::assertSame('approved', $store->load('EXPLAIN-1')->status);
    }

    public function testMissingReferenceDoesNotBlockLegacyOutcome(): void
    {
        $store = new TaskContractStore($this->root);
        $approved = $store->approve('EXPLAIN-1', 'developer', 1, explanation: '../../invalid');
        self::assertNull($approved->explanationDigest);
        self::assertSame(TaskContract::APPROVED, $approved->status);
        self::assertStringContainsString('EXPLAIN-1 r1', (new DecisionTrace($this->root))->lookup('--file', 'src/Init/Test.php'));
    }

    public function testProcessReviewCountsOnlyExactStageRepeatsAndExcludesCarriedApprovals(): void
    {
        $stage = ['stage' => 'verify', 'outcome' => 'pass', 'candidate' => 'a'];
        $counts = ProcessReviewCommand::summarize([
            ['outcome' => 'approved', 'association' => 'unverified', 'delta' => null, 'execution' => null],
            ['outcome' => 'carried', 'delta' => ['scope' => ['added' => ['tests']]], 'execution' => [
                'stages' => [$stage, $stage, ['candidate' => 'b'] + $stage, ['stage' => 'pre-review-validation'] + $stage],
            ]],
        ]);
        self::assertSame(1, $counts['revisions_adding_scope_entries']);
        self::assertSame(1, $counts['recorded_contract_decisions']);
        self::assertSame(0, $counts['decisions_with_available_explanation']);
        self::assertSame(1, $counts['current_run_same_stage_candidate_validation_repeats']);
    }

    /** `quick` approves its own Contract, so the count of human decisions, and of their explanations, leaves it out. */
    public function testProcessReviewCountsNoAutomaticApprovalAsADecision(): void
    {
        $row = static fn (string $outcome, string $actor): array => ['outcome' => $outcome, 'actor' => $actor, 'association' => 'associated', 'delta' => null, 'execution' => null];
        $quick = $row('approved', TaskContract::FAST_PATH_APPROVER);
        $count = static fn (array ...$rows): array => array_values(array_intersect_key(
            ProcessReviewCommand::summarize(array_values($rows)),
            ['contract_revisions' => 0, 'recorded_contract_decisions' => 0, 'decisions_with_available_explanation' => 0],
        ));

        self::assertSame([1, 0, 0], $count($quick));
        self::assertSame([2, 0, 0], $count($quick, $row('carried', TaskContract::FAST_PATH_APPROVER)));
        self::assertSame([2, 1, 1], $count($quick, $row('approved', 'lars')));
        self::assertSame([4, 3, 3], $count($quick, $row('rejection', 'lars'), $row('change_request', 'lars'), $row('approved', 'lars')));
        self::assertSame([1, 0, 0], $count($row('delegated', 'claude')));
    }

    public function testProcessReviewReportsStageTimesAndReworkRoundsOfTheCurrentRunFromAcceptedTimesOnly(): void
    {
        $at = static fn (string $stage, string $time, string $outcome = 'pass'): array => ['stage' => $stage, 'outcome' => $outcome, 'accepted_at' => '2026-12-18T' . $time . '+00:00', 'candidate' => 'a'];
        $current = ['outcome' => 'approved', 'association' => 'unverified', 'delta' => null, 'execution' => ['stages' => [
            $at('investigate', '01:00:00', 'completed'),
            $at('build', '01:05:00', 'completed'),
            $at('review', '01:15:00', 'changes_required'),
            $at('build', '01:16:00', 'completed'),
            $at('review', '01:18:30'),
            $at('verify', '01:20:00'),
        ]]];
        $earlier = ['outcome' => 'superseded', 'delta' => null, 'execution' => ['stages' => [$at('investigate', '00:00:00', 'completed'), $at('build', '00:30:00', 'completed')]]];

        self::assertSame([
            'seconds_first_to_last_accepted_result' => 1200,
            'stages' => [
                // The Run's first result has no earlier one to measure from.
                ['stage' => 'investigate', 'accepted_results' => 1, 'seconds' => null, 'changes_required' => 0],
                ['stage' => 'build', 'accepted_results' => 2, 'seconds' => 360, 'changes_required' => 0],
                ['stage' => 'review', 'accepted_results' => 2, 'seconds' => 750, 'changes_required' => 1],
                ['stage' => 'verify', 'accepted_results' => 1, 'seconds' => 90, 'changes_required' => 0],
            ],
            'not_recorded' => ['reviewer_tokens', 'reviewer_turns'],
        ], ProcessReviewCommand::cost([$earlier, $current]));

        // A time that cannot be read is unknown, not zero, in every sum it belongs to.
        $current['execution']['stages'][3]['accepted_at'] = 'not a time';
        $cost = ProcessReviewCommand::cost([$current]);
        self::assertNotNull($cost);
        self::assertNull($cost['seconds_first_to_last_accepted_result']);
        self::assertSame([null, null, null, 90], array_column($cost['stages'], 'seconds'));
        self::assertSame([1, 2, 2, 1], array_column($cost['stages'], 'accepted_results'));

        self::assertNull(ProcessReviewCommand::cost([['outcome' => 'approved', 'delta' => null, 'execution' => null]]));
        // The existing counts are untouched by the cost report.
        self::assertSame(1, ProcessReviewCommand::summarize([$earlier, $current])['current_run_changes_required']);
    }

    public function testNothingSavedMeansNoSurface(): void
    {
        self::assertNull(DecisionExplanationSurface::forTask($this->root, 'EXPLAIN-1'));
    }

    public function testSaveThenReadRoundTripsTheDocumentBoundToThePendingDecision(): void
    {
        $file = $this->explanation($this->boundDecision());

        [$exit, $out] = $this->explain(['EXPLAIN-1', '--from', $file, '--save', '--format', 'json']);
        $payload = json_decode($out, true);

        self::assertSame(0, $exit, $out);
        self::assertIsArray($payload);
        self::assertSame('.agent-loop/explanations/EXPLAIN-1/current.json', $payload['saved']);
        $path = (new ProjectLayout($this->root))->decisionExplanationPath('EXPLAIN-1');
        self::assertSame(file_get_contents($file), file_get_contents($path), 'the document is stored as written');

        $surface = DecisionExplanationSurface::forTask($this->root, 'EXPLAIN-1');
        self::assertNotNull($surface);
        self::assertSame('EXPLAIN-1', $surface->taskId);
        self::assertSame($payload['explanation_digest'], $surface->explanation->digest());
        self::assertSame(DecisionBinding::CURRENT, $surface->binding->status);
    }

    public function testHtmlAndTextSavesConfirmOnStandardOutput(): void
    {
        [$exit, $out] = $this->explain(['EXPLAIN-1', '--from', $this->explanation(null), '--save', '--format', 'text', '--diagrams', 'text']);

        self::assertSame(0, $exit, $out);
        self::assertStringStartsWith('[OK] workflow explain: saved .agent-loop/explanations/EXPLAIN-1/current.json as the current explanation of EXPLAIN-1', $out);
    }

    public function testWithoutSaveNothingIsStored(): void
    {
        [$exit] = $this->explain(['EXPLAIN-1', '--from', $this->explanation(null), '--format', 'json']);

        self::assertSame(0, $exit);
        self::assertNull(DecisionExplanationSurface::forTask($this->root, 'EXPLAIN-1'));
    }

    public function testInvalidDocumentIsNotSavedAndKeepsTheEarlierOne(): void
    {
        $this->explain(['EXPLAIN-1', '--from', $this->explanation(null), '--save', '--format', 'json']);
        $path = (new ProjectLayout($this->root))->decisionExplanationPath('EXPLAIN-1');
        $before = file_get_contents($path);

        $bad = $this->root . '/bad.json';
        file_put_contents($bad, json_encode(['schema' => 'nope', 'blocks' => [['kind' => 'magic']]]));
        [$exit] = $this->explain(['EXPLAIN-1', '--from', $bad, '--save', '--format', 'json']);
        self::assertSame(2, $exit);

        [$exit] = $this->explain(['EXPLAIN-1', '--from', $this->explanation(['task_id' => 'OTHER-2'] + $this->boundDecision()), '--save']);
        self::assertSame(1, $exit);

        self::assertSame($before, file_get_contents($path));
    }

    public function testInvalidDocumentOnAFreshTaskStoresNothing(): void
    {
        $bad = $this->root . '/bad.json';
        file_put_contents($bad, '{"schema":"agent-loop.decision-explanation/1"}');

        [$exit] = $this->explain(['EXPLAIN-1', '--from', $bad, '--save', '--format', 'json']);

        self::assertSame(2, $exit);
        self::assertFileDoesNotExist((new ProjectLayout($this->root))->decisionExplanationPath('EXPLAIN-1'));
    }

    public function testSaveNeedsAFilledInDocument(): void
    {
        [$exit] = $this->explain(['EXPLAIN-1', '--template', '--save']);

        self::assertSame(1, $exit);
    }

    public function testCorruptSavedExplanationThrows(): void
    {
        $path = (new ProjectLayout($this->root))->decisionExplanationPath('EXPLAIN-1');
        mkdir(dirname($path), 0o775, true);
        file_put_contents($path, '{"schema": "agent-loop.decision-explanation/1", "title": ');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The saved explanation for EXPLAIN-1 is invalid');
        DecisionExplanationSurface::forTask($this->root, 'EXPLAIN-1');
    }

    public function testBindingBecomesStaleWhenThePendingDecisionChanges(): void
    {
        $this->explain(['EXPLAIN-1', '--from', $this->explanation($this->boundDecision()), '--save']);
        self::assertTrue(DecisionExplanationSurface::forTask($this->root, 'EXPLAIN-1')?->binding->isCurrent());

        (new TaskContractStore($this->root))->revise(
            taskId: 'EXPLAIN-1',
            goal: 'Pick the ownership model for shared asset roots, now with a manifest.',
            scope: ['src/Init'],
            nonGoals: [],
            validation: ['composer ci'],
            plannedBy: 'codex',
        );

        $surface = DecisionExplanationSurface::forTask($this->root, 'EXPLAIN-1');
        self::assertNotNull($surface);
        self::assertSame(DecisionBinding::STALE, $surface->binding->status);
        $html = $surface->html();
        self::assertStringContainsString('<details class="stale-explanation">', $html);
        self::assertStringNotContainsString('Because it is cheap', $html, 'the stale preference is withheld on the page');
    }

    public function testHtmlIsThePageWorkflowExplainWrites(): void
    {
        $file = $this->explanation($this->boundDecision());
        [, $out] = $this->explain(['EXPLAIN-1', '--from', $file, '--save']);
        if (preg_match('#wrote (\S+\.html)#', $out, $match) !== 1) {
            self::fail('No HTML path in: ' . $out);
        }
        $written = (string) file_get_contents($this->root . '/' . $match[1]);
        if (preg_match('#<code>(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ)</code>#', $written, $generatedAt) !== 1) {
            self::fail('No generated-at time in the page.');
        }

        $surface = DecisionExplanationSurface::forTask($this->root, 'EXPLAIN-1');
        self::assertNotNull($surface);
        self::assertSame($written, $surface->html($generatedAt[1]));
    }

    /** @return array{task_id: string, type: string, subject_digest: string} */
    private function boundDecision(): array
    {
        [, $out] = $this->explain(['EXPLAIN-1', '--template']);
        $template = json_decode($out, true);
        self::assertIsArray($template);

        return $template['decision'];
    }

    /** @param array<string, mixed>|null $decision */
    private function explanation(?array $decision): string
    {
        $file = $this->root . '/explanation-' . bin2hex(random_bytes(3)) . '.json';
        file_put_contents($file, json_encode([
            'schema' => 'agent-loop.decision-explanation/1',
            'title' => 'Copy or share?',
            'decision' => $decision,
            'blocks' => [
                ['kind' => 'facts', 'items' => [['statement' => 'Two projects remove each other\'s files.', 'basis' => 'reproduced', 'evidence' => ['#1440']]]],
                ['kind' => 'diagram', 'title' => 'Flow', 'mermaid' => "flowchart LR\n  a[Old] -->|copy| b[New]"],
                ['kind' => 'alternatives', 'items' => [
                    ['id' => 'keep', 'label' => 'Keep it', 'summary' => 'No change.'],
                    ['id' => 'share', 'label' => 'Share it', 'summary' => 'One manifest.'],
                ]],
                ['kind' => 'preference', 'alternative' => 'keep', 'reason' => 'Because it is cheap.', 'evidence' => ['#1440']],
            ],
        ], JSON_PRETTY_PRINT));

        return $file;
    }

    /**
     * @param list<string> $args
     * @return array{int, string}
     */
    private function explain(array $args): array
    {
        ob_start();
        $exit = (new WorkflowExplainCommand($this->root, null))->run($args);

        return [$exit, (string) ob_get_clean()];
    }
}
