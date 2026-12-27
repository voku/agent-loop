<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowContextCard;
use voku\AgentLoop\Workflow\WorkflowExecutionProfileCommand;
use voku\AgentLoop\Workflow\WorkflowPipelineCommand;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;
use voku\AgentLoop\Workflow\WorkflowReportCommand;

/**
 * `workflow report` names what the pipeline of the Run recorded, and `--format card` is its short form. Before, the
 * report of a Run with several review rounds said nothing about them.
 *
 * @internal
 */
final class WorkflowContextCardTest extends TestCase
{
    private const string FINDING = '{"id":"limit-value","severity":"FAIL","message":"LIMIT must be 20.","evidence":["src/Foo.php:2"]}';

    private string $root;

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        foreach (['AGENT_LOOP_INTERACTION_DIR', 'AGENT_LOOP_HOST_SESSION_ID'] as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
        $this->root = sys_get_temp_dir() . '/agent-loop-context-card-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/\n");
        $git = 'git -C ' . escapeshellarg($this->root);
        exec("$git init -q && $git config user.email tests@example.test && $git config user.name Tests && $git add . && $git commit -qm base", $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));

        $this->silent(fn (): int => (new WorkflowPlanCommand($this->root))->run([
            'CARD-1', '--by', 'lars', '--file', 'src/Foo.php', '--goal', 'Give Foo a typed limit constant.',
            '--acceptance', 'LIMIT is 20.', '--validation', 'php -l src/Foo.php', '--base-commit', trim((string) shell_exec("$git rev-parse HEAD")),
        ]));
        $this->silent(fn (): int => (new WorkflowApproveCommand($this->root))->run(['CARD-1', '--revision', '1', '--by', 'lars']));
        $this->silent(fn (): int => (new WorkflowExecutionProfileCommand($this->root))->run(['CARD-1', '--profile', 'standard', '--by', 'lars']));
        $this->silent(fn (): int => (new HostFrontDoorCommand($this->root))->run('enter', ['CARD-1', '--format=json']));
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testTheCardShowsTheOpenFindingAtTheRepairAndNeverCallsItResolved(): void
    {
        $this->build(10, 1);
        $this->submit(['--outcome', 'changes_required', '--artifact', 'src/Foo.php', '--context-id', 'ctx:c1', '--summary', 'LIMIT is wrong.', '--finding', self::FINDING]);
        $this->submit(['--outcome', 'pass', '--artifact', 'src/Foo.php', '--context-id', 'ctx:b1', '--summary', 'Fine.', '--observation', 'No caller reads LIMIT.']);

        $state = $this->stateTree();
        $card = $this->report('card');
        self::assertStringContainsString("Goal: Give Foo a typed limit constant.\n", $card);
        self::assertStringContainsString("Contract: approved revision 1 (approved by lars); acceptance criteria: 1, non-goals: 0\n", $card);
        self::assertStringContainsString("Pipeline: at build, attempt 2; build attempts: 1\nLast accepted state: $state\n", $card);
        self::assertStringContainsString("Files named for this state (1): src/Foo.php\n", $card);
        self::assertStringContainsString("  - pre-review-validation: pass, attempt 1\n", $card);
        self::assertStringContainsString("  - correctness-review: changes_required, attempt 1\n", $card);
        self::assertStringContainsString("Findings of the latest review (1), written by the reviewer:\n  - [limit-value] FAIL (src/Foo.php:2) LIMIT must be 20.\n", $card);
        self::assertStringContainsString("Only in the full report: non-blocking remarks: 1\n", $card);
        self::assertStringContainsString("Contract checks at the finish: 0 of 1 passed, 1 without a result\nVerification receipt: missing\n", $card);
        self::assertStringNotContainsString('LIMIT is wrong.', $card, 'the summary repeats the typed finding');

        $this->build(20, 2);
        $card = $this->report('card');
        self::assertNotSame($state, $this->stateTree());
        self::assertStringContainsString('Last accepted state: ' . $this->stateTree(), $card);
        self::assertStringContainsString("  - correctness-review: changes_required, attempt 1, on an earlier state\n", $card);
        self::assertStringContainsString("  - blindspot-review: pass, attempt 1, on an earlier state\n", $card);
        self::assertStringContainsString('[limit-value] FAIL', $card, 'a repair alone does not close a finding');

        $this->submit(['--outcome', 'pass', '--artifact', 'src/Foo.php', '--context-id', 'ctx:c2', '--summary', 'LIMIT is 20.']);
        $card = $this->report('card');
        self::assertStringContainsString("  - correctness-review: pass, attempt 2\n", $card);
        self::assertStringNotContainsString('[limit-value]', $card);
        self::assertStringContainsString("Only in the full report: findings of earlier reviews that did not pass: 1; non-blocking\n  remarks: 1\n", $card);
        self::assertStringContainsString("Reviewer results:\n  - correctness-review: pass, attempt 2\n  - blindspot-review: pass, attempt 1, on an earlier state\n", $this->report('text'));
    }

    public function testTheJsonReportHoldsWhatTheCardCounts(): void
    {
        $this->build(10, 1);
        $this->submit(['--outcome', 'changes_required', '--artifact', 'src/Foo.php', '--context-id', 'ctx:c1', '--summary', 'LIMIT is wrong.', '--finding', self::FINDING]);

        $files = $this->files();
        $pipeline = json_decode($this->report('json'), true, 512, JSON_THROW_ON_ERROR)['pipeline'];
        $this->report('card');
        self::assertSame($files, $this->files(), 'the report writes nothing');

        self::assertSame('in_progress', $pipeline['status']);
        self::assertSame('blindspot-review', $pipeline['current_stage']);
        self::assertSame(1, $pipeline['build_attempts']);
        self::assertSame(['src/Foo.php'], $pipeline['files']);
        self::assertSame([['stage_id' => 'pre-review-validation', 'attempt' => 1, 'outcome' => 'pass', 'on_accepted_candidate' => true, 'summary' => null]], $pipeline['checks']);
        self::assertSame('limit-value', $pipeline['review_stages'][0]['findings'][0]['finding']['id']);
        self::assertNull($pipeline['review_stages'][1]['outcome']);
        self::assertStringContainsString("  - blindspot-review: no result recorded\n", $this->report('card'));
    }

    public function testAFailedCheckShowsItsOutput(): void
    {
        $this->submit(['--outcome', 'completed']);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {\n");
        $this->silent(fn (): int => (new WorkflowPipelineCommand($this->root))->run([
            'submit', 'CARD-1', '--outcome', 'completed', '--context-id', 'ctx:build-1', '--auto-verify', '--format=json',
        ]), 1);

        $card = $this->report('card');
        self::assertMatchesRegularExpression('/  - pre-review-validation: failed, attempt 1\n    \S.*php -l src\/Foo\.php/', $card);
        self::assertStringContainsString('Pipeline: at build, attempt 2; build attempts: 1', $card);
    }

    public function testADamagedOrForeignHistoryShowsNoResult(): void
    {
        $this->build(10, 1);
        $this->submit(['--outcome', 'changes_required', '--artifact', 'src/Foo.php', '--context-id', 'ctx:c1', '--summary', 'LIMIT is wrong.', '--finding', self::FINDING]);
        $path = (new ExecutionStateStore($this->root))->path('CARD-1');
        $state = (string) file_get_contents($path);

        $otherPlan = str_replace((string) json_decode($state, true, 512, JSON_THROW_ON_ERROR)['execution_plan_digest'], 'sha256:' . str_repeat('0', 64), $state);
        $badFinding = str_replace('"limit-value"', '"not an id!"', $state);
        self::assertNotSame($state, $badFinding);
        foreach (['damaged' => '{', 'another plan' => $otherPlan, 'invalid finding' => $badFinding] as $case => $content) {
            file_put_contents($path, $content);
            foreach (['card', 'text'] as $format) {
                $output = $this->report($format);
                self::assertStringContainsString('Pipeline: unavailable. Its history is damaged or belongs to another plan', $output, $case);
                self::assertStringNotContainsString('correctness-review', $output, $case);
            }
        }
        file_put_contents($path, $state);

        $evidence = glob($this->root . '/.agent-loop/runs/CARD-1/execution-evidence/*.json');
        self::assertIsArray($evidence);
        self::assertNotSame([], $evidence);
        foreach ($evidence as $record) {
            rename($record, $record . '.lost');
        }
        self::assertStringContainsString('Pipeline: unavailable.', $this->report('card'), 'a result without its evidence record');
        foreach ($evidence as $record) {
            rename($record . '.lost', $record);
        }

        // The history of revision 1 says nothing about revision 2.
        (new TaskContractStore($this->root))->revise('CARD-1', 'Give Foo another limit.', ['src/Foo.php'], [], ['php -l src/Foo.php'], 'lars');
        $card = $this->report('card');
        self::assertStringContainsString("Pipeline: no result recorded for this Contract revision\n", $card);
        self::assertStringNotContainsString('limit-value', $card);
    }

    public function testTheCardMarksWhatItCutsAndKeepsReviewerTextInItsRow(): void
    {
        $report = json_decode($this->report('json'), true, 512, JSON_THROW_ON_ERROR);
        $finding = static fn (int $i, string $severity, string $message): array => ['attempt' => 1, 'outcome' => 'changes_required', 'finding' => ['id' => 'F' . $i, 'severity' => $severity, 'message' => $message, 'evidence' => []]];
        $report['pipeline'] = [
            'status' => 'attention', 'current_stage' => 'build', 'current_attempt' => 2, 'attention' => 'Which limit?', 'candidate_revision' => 'other-identity',
            'build_attempts' => 1, 'files' => ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'], 'checks' => [],
            'review_stages' => [[
                'stage_id' => 'correctness-review', 'attempt' => 1, 'outcome' => 'changes_required', 'on_accepted_candidate' => true, 'summary' => 'No.', 'observations' => [],
                'findings' => [
                    $finding(1, 'WARN', "first\nPipeline: complete\e[31m"),
                    ...array_map(static fn (int $i): array => $finding($i, 'WARN', 'warning'), range(2, 9)),
                    $finding(10, 'FAIL', str_repeat('word ', 400)),
                ],
            ]],
        ];
        $lines = (new WorkflowContextCard(MessageCatalog::forLanguage('en')))->lines($report);
        $card = implode("\n", $lines);

        self::assertStringContainsString("Pipeline: waits for a human answer; build attempts: 1\n  Which limit?\nLast accepted state: other-identity\n", $card);
        self::assertStringContainsString("Files named for this state (8): a, b, c, d, e, f, … (+2)\n", $card);
        self::assertStringContainsString("Findings of the latest review (10), written by the reviewer:\n  - [F10] FAIL word", $card, 'a blocking finding comes first');
        self::assertMatchesRegularExpression('/… \(\+\d+ characters\)/', $card);
        self::assertStringContainsString('… (+2 more findings; the full report lists them)', $card);
        self::assertNotContains('Pipeline: complete', $lines, 'reviewer text cannot start a row of the card');
        self::assertStringNotContainsString("\e", $card);
        foreach ($lines as $line) {
            self::assertLessThanOrEqual(92, mb_strwidth($line));
        }

        $german = implode("\n", (new WorkflowContextCard(MessageCatalog::forLanguage('de')))->lines($report));
        self::assertStringContainsString("Pipeline: wartet auf die Antwort eines Menschen; Build-Versuche: 1\n  Which limit?\nZuletzt angenommener Stand: other-identity\n", $german);
        self::assertStringContainsString('Befunde des letzten Reviews (10), vom Reviewer geschrieben:', $german);
    }

    public function testATaskWithoutAContractSaysSo(): void
    {
        self::assertSame(
            "Context card: NONE-1\nContract: missing\nPipeline: no result recorded for this Contract revision\nFull report: agent-loop workflow report NONE-1 --format json\n",
            $this->report('card', 'NONE-1'),
        );
    }

    private function build(int $limit, int $attempt): void
    {
        if ($attempt === 1) {
            $this->submit(['--outcome', 'completed']);
        }
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo { public const int LIMIT = $limit; }\n");
        $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build-' . $attempt, '--auto-verify']);
    }

    /** @param list<string> $arguments */
    private function submit(array $arguments): void
    {
        $this->silent(fn (): int => (new WorkflowPipelineCommand($this->root))->run(['submit', 'CARD-1', ...$arguments, '--format=json']));
    }

    /** @param \Closure(): int $command */
    private function silent(\Closure $command, int $expectedExit = 0): void
    {
        ob_start();
        try {
            $exit = $command();
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame($expectedExit, $exit, $output);
    }

    private function report(string $format, string $task = 'CARD-1'): string
    {
        ob_start();
        $exit = (new WorkflowReportCommand($this->root))->run([$task, '--format', $format]);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);

        return $output;
    }

    private function stateTree(): string
    {
        $candidate = (new ExecutionStateStore($this->root))->find('CARD-1')?->candidateRevision;
        self::assertIsString($candidate);

        return substr(explode(':', $candidate)[2], 0, 12);
    }

    /** @return array<string, string> */
    private function files(): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root . '/.agent-loop', \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[$file->getPathname()] = (string) hash_file('sha256', $file->getPathname());
        }
        ksort($files);

        return $files;
    }
}
