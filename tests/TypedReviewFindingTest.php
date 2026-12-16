<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Execution\StageResult;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\ReviewResultSummary;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowExecutionProfileCommand;
use voku\AgentLoop\Workflow\WorkflowLearningRecorder;
use voku\AgentLoop\Workflow\WorkflowPipelineCommand;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;
use voku\AgentRecallCompiler\Review\BlindSpotFinding;
use voku\AgentRecallCompiler\Review\ReviewSeverity;

/**
 * Typed review findings (#1844 W5) reuse Recall's BlindSpotFinding shape. They are
 * validated at the CLI and by the owner authority, round-trip through stored
 * state into the review summary, and a pass's findings reach the Learning gate
 * like observations.
 *
 * @internal
 */
final class TypedReviewFindingTest extends TestCase
{
    private const string DIGEST = 'sha256:aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private string $root;

    private string $baseCommit = '';

    private ?string $workspace = null;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-findings-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/\n");
        $git = 'git -C ' . escapeshellarg($this->root);
        exec("$git init -q && $git config user.email tests@example.test && $git config user.name Tests && $git add src/Foo.php .gitignore && $git commit -qm base", $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
        $this->baseCommit = trim((string) shell_exec("$git rev-parse HEAD"));
    }

    protected function tearDown(): void
    {
        if ($this->workspace !== null) {
            exec('git -C ' . escapeshellarg($this->root) . ' worktree remove --force ' . escapeshellarg($this->workspace) . ' 2>/dev/null');
        }
        if (!is_dir($this->root)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    public function testFindingDecodesFromTheBlindSpotFindingShapeAndSerializesOnlyWhenPresent(): void
    {
        $finding = StageResult::findingFromArray(['id' => ' F1 ', 'severity' => 'WARN', 'message' => ' Budget 0 admits one target. ', 'evidence' => [' src/Foo.php:2 ']]);
        self::assertSame(['id' => 'F1', 'severity' => 'WARN', 'message' => 'Budget 0 admits one target.', 'evidence' => ['src/Foo.php:2']], $finding->toArray());

        $plain = new StageResult('s', 'T', 'r', 1, self::DIGEST, 'review', 1, StageOutcome::PASS, 'c', [], [], 'ok');
        self::assertArrayNotHasKey('findings', $plain->toArray());
        $typed = new StageResult('s', 'T', 'r', 1, self::DIGEST, 'review', 1, StageOutcome::PASS, 'c', [], [], 'ok', findings: [$finding]);
        self::assertSame([$finding->toArray()], $typed->toArray()['findings']);
        self::assertSame('[F1] WARN Budget 0 admits one target. (evidence: src/Foo.php:2)', StageResult::findingLine($finding));
    }

    /** @return iterable<string, array{array<array-key, array<array-key, int|string>|int|string>|string, string}> */
    public static function malformedFindings(): iterable
    {
        $valid = ['id' => 'F1', 'severity' => 'WARN', 'message' => 'm', 'evidence' => []];
        yield 'list' => [['F1', 'WARN'], 'must be a JSON object'];
        yield 'string' => ['F1 WARN m', 'must be a JSON object'];
        yield 'missing key' => [['id' => 'F1', 'severity' => 'WARN', 'message' => 'm'], 'exactly the keys'];
        yield 'extra key' => [[...$valid, 'fix' => 'x'], 'exactly the keys'];
        yield 'lowercase severity' => [[...$valid, 'severity' => 'warn'], 'INFO, WARN or FAIL'];
        yield 'unknown severity' => [[...$valid, 'severity' => 'BLOCKER'], 'INFO, WARN or FAIL'];
        yield 'id not a string' => [[...$valid, 'id' => 1], 'are strings'];
        yield 'id with spaces' => [[...$valid, 'id' => 'F 1'], 'review finding id'];
        yield 'empty message' => [[...$valid, 'message' => '  '], 'non-empty'];
        yield 'long message' => [[...$valid, 'message' => str_repeat('x', StageResult::MAX_OBSERVATION_BYTES + 1)], 'exceeds'];
        yield 'evidence string' => [[...$valid, 'evidence' => 'src/Foo.php:2'], 'list of strings'];
        yield 'evidence map' => [[...$valid, 'evidence' => ['a' => 'src/Foo.php:2']], 'list of strings'];
        yield 'evidence number' => [[...$valid, 'evidence' => [2]], 'list of strings'];
        yield 'empty evidence entry' => [[...$valid, 'evidence' => [' ']], 'evidence entry'];
        yield 'too much evidence' => [[...$valid, 'evidence' => array_fill(0, StageResult::MAX_FINDING_EVIDENCE + 1, 'a:1')], 'evidence entries'];
    }

    /** @param array<array-key, array<array-key, int|string>|int|string>|string $data */
    #[DataProvider('malformedFindings')]
    public function testMalformedFindingsAreRefused(array|string $data, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        StageResult::findingFromArray($data);
    }

    public function testStageResultRefusesDuplicateIdsAndTooManyFindings(): void
    {
        $finding = new BlindSpotFinding('F1', ReviewSeverity::INFO, 'm', []);
        try {
            new StageResult('s', 'T', 'r', 1, self::DIGEST, 'review', 1, StageOutcome::PASS, 'c', [], [], 'ok', findings: [$finding, $finding]);
            self::fail('Duplicate finding ids must be refused.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('is not unique', $exception->getMessage());
        }

        $many = [];
        for ($i = 0; $i <= StageResult::MAX_FINDINGS; ++$i) {
            $many[] = new BlindSpotFinding('F' . $i, ReviewSeverity::INFO, 'm', []);
        }
        $this->expectExceptionMessage('more than ' . StageResult::MAX_FINDINGS . ' review findings');
        new StageResult('s', 'T', 'r', 1, self::DIGEST, 'review', 1, StageOutcome::PASS, 'c', [], [], 'ok', findings: $many);
    }

    public function testReviewPromptAndSubmitHelpStateTheFindingFormat(): void
    {
        $this->start();
        $investigate = (new ExecutionGateway($this->root))->prepareStage('ABC-123', 'investigate');
        self::assertStringNotContainsString('"findings"', $investigate->prompt);

        $this->advanceToReview();
        $review = (new ExecutionGateway($this->root))->prepareStage('ABC-123', 'review');
        self::assertStringContainsString(StageResult::FINDING_FORMAT, $review->prompt);
        self::assertStringContainsString(',"observations":[],"findings":[]}', $review->prompt);

        ob_start();
        (new WorkflowPipelineCommand($this->root))->run(['help']);
        $help = (string) ob_get_clean();
        self::assertStringContainsString("[--finding '<json>' ...]", $help);
        self::assertStringContainsString(StageResult::FINDING_FORMAT, $help);
    }

    public function testCliRefusesMalformedAndMisplacedFindingsBeforeAnythingIsStored(): void
    {
        $this->start();
        $warn = '{"id":"F1","severity":"WARN","message":"m","evidence":["src/Foo.php:2"]}';
        self::assertStringContainsString('only accepted on review stages', $this->submitFailing(['--outcome', 'completed', '--finding', $warn]));

        $candidate = $this->advanceToReview();
        $base = ['--candidate', $candidate, '--context-id', 'ctx:review'];
        self::assertStringContainsString('expects one JSON object', $this->submitFailing(['--outcome', 'pass', ...$base, '--finding', 'F1 WARN m']));
        self::assertStringContainsString('expects one JSON object', $this->submitFailing(['--outcome', 'pass', ...$base, '--finding']));
        self::assertStringContainsString('INFO, WARN or FAIL', $this->submitFailing(['--outcome', 'pass', ...$base, '--finding={"id":"F1","severity":"high","message":"m","evidence":[]}']));
        self::assertStringContainsString('use --outcome changes_required', $this->submitFailing(['--outcome', 'pass', ...$base, '--finding', '{"id":"F1","severity":"FAIL","message":"m","evidence":[]}']));
        self::assertStringContainsString('pass or changes_required', $this->submitFailing(['--outcome', 'blocked', ...$base, '--finding', $warn]));
        self::assertStringContainsString('Unknown option for pipeline submit: --findings', $this->submitFailing(['--outcome', 'pass', ...$base, '--findings', $warn]));

        self::assertSame('review', (new ExecutionGateway($this->root))->projection('ABC-123')->currentStageId);
        $state = (new ExecutionStateStore($this->root))->find('ABC-123');
        self::assertNotNull($state);
        foreach ($state->history as $accepted) {
            self::assertSame([], $accepted->result->findings);
        }
    }

    public function testOwnerAuthorityRefusesMisplacedFindingsFromTypedCallers(): void
    {
        $this->start();
        $gateway = new ExecutionGateway($this->root);
        $warn = new BlindSpotFinding('F1', ReviewSeverity::WARN, 'm', ['src/Foo.php:2']);
        $investigate = $gateway->prepareStage('ABC-123', 'investigate');
        try {
            $gateway->submitStageResult(new StageResult(
                'submission:investigate-finding',
                $investigate->taskId,
                $investigate->runId,
                $investigate->contractRevision,
                $investigate->executionPlanDigest,
                $investigate->stageId,
                $investigate->attempt,
                StageOutcome::COMPLETED,
                $investigate->candidateRevision,
                [],
                [],
                'Investigation complete.',
                findings: [$warn],
            ));
            self::fail('A non-review stage must not record findings through the typed API.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('only review stages may record review findings', $exception->getMessage());
        }

        $candidate = $this->advanceToReview();
        $review = $gateway->prepareStage('ABC-123', 'review');
        try {
            $gateway->submitStageResult(new StageResult(
                'submission:review-fail-on-pass',
                $review->taskId,
                $review->runId,
                $review->contractRevision,
                $review->executionPlanDigest,
                $review->stageId,
                $review->attempt,
                StageOutcome::PASS,
                $candidate,
                [],
                [],
                'Pass.',
                'ctx:review',
                findings: [new BlindSpotFinding('F2', ReviewSeverity::FAIL, 'blocking', ['src/Foo.php:2'])],
            ));
            self::fail('A FAIL finding must not stand on a pass.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('review finding F2 is FAIL', $exception->getMessage());
        }
    }

    public function testFindingsRoundTripThroughStorageReviewOutputAndTheLearningGate(): void
    {
        $this->start('standard');
        $this->workspace = $this->root . '-ws';
        exec('git -C ' . escapeshellarg($this->root) . ' worktree add -q --detach ' . escapeshellarg($this->workspace) . ' ' . $this->baseCommit, $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));

        $this->submit(['--outcome', 'completed']);
        file_put_contents($this->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$x = 1; }\n");
        $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build-1', '--auto-verify']);
        $this->submit([
            '--outcome', 'pass', '--artifact', 'src/Foo.php', '--context-id', 'ctx:correctness-1',
            '--observation', 'Legacy observation stays a string.',
            '--finding', '{"id":"C1","severity":"WARN","message":"Budget 0 still admits one target.","evidence":["src/Foo.php:2"]}',
        ]);
        $this->submit([
            '--outcome', 'changes_required', '--artifact', 'src/Foo.php', '--context-id', 'ctx:blindspot-1',
            '--finding', '{"id":"B1","severity":"FAIL","message":"x must be 2.","evidence":["src/Foo.php:2"]}',
            '--finding', '{"id":"B0","severity":"WARN","message":"The cache key ignores the locale.","evidence":["src/Foo.php:1"]}',
        ]);
        // The repair stage receives the blocking typed finding, not only the review summary.
        $repair = (new ExecutionGateway($this->root))->prepareStage('ABC-123', 'build')->prompt;
        self::assertStringContainsString('"findings":[{"id":"B1","severity":"FAIL","message":"x must be 2.","evidence":["src/Foo.php:2"]},{"id":"B0","severity":"WARN","message":"The cache key ignores the locale.","evidence":["src/Foo.php:1"]}],"findings_omitted":0', $repair);
        file_put_contents($this->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$x = 2; }\n");
        $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build-2', '--auto-verify']);
        $this->submit(['--outcome', 'pass', '--artifact', 'src/Foo.php', '--context-id', 'ctx:correctness-2']);
        $this->submit([
            '--outcome', 'pass', '--artifact', 'src/Foo.php', '--context-id', 'ctx:blindspot-2',
            '--finding={"id":"B2","severity":"INFO","message":"Consider a named constant.","evidence":[]}',
        ]);
        self::assertSame('verify', (new ExecutionGateway($this->root))->projection('ABC-123')->currentStageId);

        // Storage: a fresh store reads typed findings back, outcomes unchanged.
        $state = (new ExecutionStateStore($this->root))->find('ABC-123');
        self::assertNotNull($state);
        $stored = [];
        foreach ($state->history as $accepted) {
            foreach ($accepted->result->findings as $finding) {
                $stored[] = [$accepted->result->stageId, $accepted->result->outcome->value, $finding->toArray()];
            }
        }
        self::assertSame([
            ['correctness-review', 'pass', ['id' => 'C1', 'severity' => 'WARN', 'message' => 'Budget 0 still admits one target.', 'evidence' => ['src/Foo.php:2']]],
            ['blindspot-review', 'changes_required', ['id' => 'B1', 'severity' => 'FAIL', 'message' => 'x must be 2.', 'evidence' => ['src/Foo.php:2']]],
            ['blindspot-review', 'changes_required', ['id' => 'B0', 'severity' => 'WARN', 'message' => 'The cache key ignores the locale.', 'evidence' => ['src/Foo.php:1']]],
            ['blindspot-review', 'pass', ['id' => 'B2', 'severity' => 'INFO', 'message' => 'Consider a named constant.', 'evidence' => []]],
        ], $stored);

        // Learning gate: the legacy observation and every non-blocking finding, also the WARN of the
        // changes_required attempt that the fresh re-review never saw; the FAIL finding was resolved by the rework.
        $run = (new GovernedRunStore($this->root))->find('ABC-123');
        self::assertNotNull($run);
        self::assertSame([
            'Legacy observation stays a string.',
            '[C1] WARN Budget 0 still admits one target. (evidence: src/Foo.php:2)',
            '[B0] WARN The cache key ignores the locale. (evidence: src/Foo.php:1)',
            '[B2] INFO Consider a named constant.',
        ], (new WorkflowLearningRecorder($this->root))->reviewObservations($run));

        // Review output: each stage lists its typed findings with attempt and outcome.
        $stages = (new ReviewResultSummary($this->root))->reviewStages('ABC-123');
        self::assertNotNull($stages);
        $byStage = [];
        foreach ($stages as $stage) {
            $byStage[$stage['stage_id']] = $stage;
        }
        self::assertSame([['attempt' => 1, 'outcome' => 'pass', 'finding' => ['id' => 'C1', 'severity' => 'WARN', 'message' => 'Budget 0 still admits one target.', 'evidence' => ['src/Foo.php:2']]]], $byStage['correctness-review']['findings'] ?? null);
        self::assertSame(['B1', 'B0', 'B2'], array_map(static fn (array $entry): string => $entry['finding']['id'], $byStage['blindspot-review']['findings'] ?? []));
        self::assertSame([['attempt' => 1, 'text' => 'Legacy observation stays a string.']], $byStage['correctness-review']['observations']);
    }

    public function testAnOversizedFindingIsShortenedForTheRepairAndADisputeShowsTheTypedFindings(): void
    {
        $this->start('standard');
        $this->workspace = $this->root . '-ws';
        exec('git -C ' . escapeshellarg($this->root) . ' worktree add -q --detach ' . escapeshellarg($this->workspace) . ' ' . $this->baseCommit, $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));

        $this->submit(['--outcome', 'completed']);
        file_put_contents($this->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$x = 1; }\n");
        $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build-1', '--auto-verify']);
        $this->submit(['--outcome', 'pass', '--artifact', 'src/Foo.php', '--context-id', 'ctx:correctness-1']);
        // Quotes expand six times under the prompt's escape flags: this finding alone exceeds the 4096-byte budget.
        $oversized = json_encode(['id' => 'B1', 'severity' => 'FAIL', 'message' => 'x must be 2 ' . str_repeat('"', 1500), 'evidence' => array_fill(0, 16, 'src/Foo.php:2 ' . str_repeat('"', 400))], JSON_THROW_ON_ERROR);
        $this->submit(['--outcome', 'changes_required', '--artifact', 'src/Foo.php', '--context-id', 'ctx:blindspot-1', '--summary', 'Blind spot: x must be 2.',
            '--finding', $oversized, '--finding', '{"id":"B2","severity":"WARN","message":"Name the constant.","evidence":[]}']);

        $repair = (new ExecutionGateway($this->root))->prepareStage('ABC-123', 'build')->prompt;
        self::assertMatchesRegularExpression('/"findings":\[\{"id":"B1","severity":"FAIL","message":"x must be 2 [^}]*"truncated":true\}\],"findings_omitted":1/', $repair);

        // The repair disputes the finding instead of changing the candidate.
        $this->submit(['--outcome', 'completed', '--artifact', 'src/Foo.php', '--context-id', 'ctx:build-dispute', '--auto-verify', '--summary', 'Disputed: x = 1 is the documented default.']);
        $this->submit(['--outcome', 'pass', '--artifact', 'src/Foo.php', '--context-id', 'ctx:correctness-2']);

        $rereview = (new ExecutionGateway($this->root))->prepareStage('ABC-123', 'blindspot-review')->prompt;
        self::assertStringContainsString('Disputed review finding', $rereview);
        // The same budget applies: the shortened FAIL finding arrives, the WARN one is counted as left out.
        self::assertMatchesRegularExpression('/"disputed_finding":\{[^{]*"findings":\[\{"id":"B1","severity":"FAIL",[^}]*"truncated":true\}\],"findings_omitted":1\}/', $rereview);
    }

    public function testStoredFindingsFailClosedWhenCorrupt(): void
    {
        $this->start();
        $candidate = $this->advanceToReview();
        ob_start();
        $exit = (new WorkflowPipelineCommand($this->root))->run([
            'submit', 'ABC-123', '--outcome', 'pass', '--candidate', $candidate, '--context-id', 'ctx:review', '--format=json',
            '--finding', '{"id":"F1","severity":"WARN","message":"m","evidence":[]}',
        ]);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);

        $corrupted = 0;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root . '/.agent-loop', RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            $content = (string) file_get_contents($file->getPathname());
            $changed = preg_replace('/"severity":\s*"WARN"/', '"severity": "BLOCKER"', $content);
            if (is_string($changed) && $changed !== $content) {
                file_put_contents($file->getPathname(), $changed);
                ++$corrupted;
            }
        }
        self::assertGreaterThan(0, $corrupted, 'The accepted finding must be stored in owner state.');

        try {
            (new ExecutionStateStore($this->root))->find('ABC-123');
            self::fail('A corrupt stored finding must fail closed.');
        } catch (RuntimeException $exception) {
            self::assertMatchesRegularExpression('/finding|digest|integrity|hash/i', $exception->getMessage());
        }
    }

    private function start(string $profile = 'surgical'): void
    {
        ob_start();
        self::assertSame(0, (new WorkflowPlanCommand($this->root))->run([
            'ABC-123', '--by', 'lars', '--file', 'src/Foo.php',
            '--goal', 'Prove typed review findings are validated and kept.',
            '--validation', 'php -l src/Foo.php', '--base-commit', $this->baseCommit,
        ]));
        $revision = (new TaskContractStore($this->root))->load('ABC-123')->revision;
        self::assertSame(0, (new WorkflowApproveCommand($this->root))->run(['ABC-123', '--revision', (string) $revision, '--by', 'lars']));
        self::assertSame(0, (new WorkflowExecutionProfileCommand($this->root))->run(['ABC-123', '--profile', $profile, '--by', 'lars']));
        self::assertSame(0, (new HostFrontDoorCommand($this->root))->run('enter', ['ABC-123', '--format=json']));
        ob_end_clean();
    }

    /** @param list<string> $arguments */
    private function submit(array $arguments): void
    {
        self::assertNotNull($this->workspace);
        ob_start();
        $exit = (new WorkflowPipelineCommand($this->root))->run(['submit', 'ABC-123', ...$arguments, '--workspace', $this->workspace, '--format=json']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);
    }

    /** @param list<string> $arguments */
    private function submitFailing(array $arguments): string
    {
        ob_start();
        $exit = (new WorkflowPipelineCommand($this->root))->run(['submit', 'ABC-123', ...$arguments, '--format=json']);
        $output = (string) ob_get_clean();
        self::assertNotSame(0, $exit, $output);

        return $output;
    }

    private function advanceToReview(): string
    {
        $gateway = new ExecutionGateway($this->root);
        $investigate = $gateway->prepareStage('ABC-123', 'investigate');
        $gateway->submitStageResult(new StageResult(
            'submission:investigate',
            $investigate->taskId,
            $investigate->runId,
            $investigate->contractRevision,
            $investigate->executionPlanDigest,
            $investigate->stageId,
            $investigate->attempt,
            StageOutcome::COMPLETED,
            $investigate->candidateRevision,
            [],
            [],
            'Investigation complete.',
        ));
        $build = $gateway->prepareStage('ABC-123', 'build');
        $gateway->submitStageResult(new StageResult(
            'submission:build',
            $build->taskId,
            $build->runId,
            $build->contractRevision,
            $build->executionPlanDigest,
            $build->stageId,
            $build->attempt,
            StageOutcome::COMPLETED,
            $build->candidateRevision,
            [],
            [],
            'Build complete.',
            'ctx:build',
        ));
        $gateway->runDeterministicStage('ABC-123', 'pre-review-validation', $this->root);
        self::assertSame('review', $gateway->projection('ABC-123')->currentStageId);

        return $build->candidateRevision;
    }
}
