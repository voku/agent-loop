<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunRetirementStore;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowAttentionCommand;
use voku\AgentLoop\Workflow\WorkflowCardRows;
use voku\AgentLoop\Workflow\WorkflowContextCard;
use voku\AgentLoop\Workflow\WorkflowExecutionProfileCommand;
use voku\AgentLoop\Workflow\WorkflowPipelineCommand;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;
use voku\AgentLoop\Workflow\WorkflowReportCommand;
use voku\AgentLoop\Workflow\WorkflowReportHtmlRenderer;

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
        file_put_contents($this->root . '/src/Bar.php', "<?php\nfinal class Bar {}\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/\n");
        $git = 'git -C ' . escapeshellarg($this->root);
        exec("$git init -q && $git config user.email tests@example.test && $git config user.name Tests && $git add . && $git commit -qm base", $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));

        $this->silent(fn (): int => (new WorkflowPlanCommand($this->root))->run([
            'CARD-1', '--by', 'lars', '--file', 'src/Foo.php', '--file', 'src/Bar.php', '--goal', 'Give Foo a typed limit constant.',
            '--acceptance', 'LIMIT is 20.', '--validation', 'php -l src/Foo.php', '--base-commit', trim((string) shell_exec("$git rev-parse HEAD")),
        ]));
        $this->silent(fn (): int => (new WorkflowApproveCommand($this->root))->run(['CARD-1', '--revision', '1', '--by', 'lars']));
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
        $this->enter();
        self::assertStringNotContainsString('Last accepted state', $this->report('card'), 'the base commit is no accepted state');
        $this->build(10, 1);
        $this->review('correctness-review', 'changes_required', 'LIMIT is wrong.', ['--finding', self::FINDING]);
        $this->review('blindspot-review', 'pass', 'Fine.', ['--observation', 'No caller reads LIMIT.']);

        $state = $this->stateTree();
        $card = $this->report('card');
        self::assertStringContainsString("Goal: Give Foo a typed limit constant.\n", $card);
        self::assertStringContainsString("Contract: approved revision 1 (approved by lars)\nAcceptance criteria: 1, non-goals: 0\n", $card);
        self::assertStringContainsString("Pipeline: at build, attempt 2\nLast accepted state: $state\nFiles named for this state (1): src/Foo.php\n", $card);
        self::assertStringContainsString(
            "  - pre-review-validation: pass, attempt 1\n"
            . "  - correctness-review: changes_required, attempt 1\n    [limit-value] FAIL LIMIT must be 20. (src/Foo.php:2)\n"
            . "  - blindspot-review: pass, attempt 1\n"
            . "Text below a result or a question is stage output, not verified by agent-loop.\n"
            . "Only in the full report: non-blocking remarks: 1\n",
            $card,
        );
        self::assertStringContainsString("Contract checks recorded for this revision: 0 of 1 passed, 1 without a result\nVerification receipt: missing\n", $card);
        self::assertStringNotContainsString('LIMIT is wrong.', $card, 'a blocking finding says it already');

        $this->build(20, 2);
        $card = $this->report('card');
        self::assertNotSame($state, $this->stateTree());
        self::assertStringContainsString('Last accepted state: ' . $this->stateTree(), $card);
        self::assertStringNotContainsString('Files named', $card, 'files of an earlier state');
        self::assertStringContainsString("  - correctness-review: changes_required, attempt 1, from an earlier round\n    [limit-value] FAIL", $card, 'a repair alone does not close a finding');
        self::assertStringContainsString("  - blindspot-review: pass, attempt 1, from an earlier round\n", $card);

        $this->review('correctness-review', 'pass', 'LIMIT is 20.');
        $card = $this->report('card');
        self::assertStringContainsString("  - correctness-review: pass, attempt 2\n", $card);
        self::assertStringNotContainsString('[limit-value]', $card);
        self::assertStringContainsString("Only in the full report: earlier results that did not pass: 1 (findings: 1); non-blocking\n    remarks: 1\n", $card);
        self::assertStringContainsString("Reviewer results:\n  - correctness-review: pass, attempt 2\n  - blindspot-review: pass, attempt 1, from an earlier round\n", $this->report('text'));

        $this->review('blindspot-review', 'pass', 'Fine.', ['--auto-verify']);
        $card = $this->report('card');
        self::assertStringContainsString("Pipeline: complete\n", $card);
        self::assertStringContainsString("  - verify: pass, attempt 1\n", $card);
    }

    /** The page showed the Contract, the checks and the history, and nowhere which finding is open now. */
    public function testThePageShowsWhereTheRunStandsWithTheRowsOfTheCard(): void
    {
        $this->enter();
        $this->build(10, 1);
        $this->review('correctness-review', 'changes_required', 'LIMIT is wrong.', ['--finding', self::FINDING]);
        $this->review('blindspot-review', 'pass', 'Fine.');

        $before = $this->files();
        $page = $this->report('html');

        self::assertSame($before, $this->files(), 'a report writes nothing');
        $section = self::section($page);
        self::assertStringContainsString('<p>Pipeline: at build, attempt 2</p><p>Last accepted state: ' . $this->stateTree() . '</p>', $section);
        self::assertStringContainsString(
            '<li><strong>correctness-review: changes_required, attempt 1</strong><p>[limit-value] FAIL LIMIT must be 20. (src/Foo.php:2)</p></li><li><strong>blindspot-review: pass, attempt 1</strong></li></ul>',
            $section,
        );
        self::assertStringContainsString('<code>agent-loop workflow report CARD-1 --format json</code>', $section);
        self::assertStringNotContainsString('Goal: ', $section, 'the page has it already');
        self::assertStringNotContainsString('Contract checks', $section, 'the page has a table of them');
        $card = preg_replace('/\s+/', ' ', $this->report('card'));
        foreach (preg_split('/<[^>]+>/', $section, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $text) {
            if ($text !== 'Where the Run stands') {
                self::assertStringContainsString(trim(html_entity_decode($text, ENT_QUOTES)), (string) $card, 'the page says nothing that the card does not');
            }
        }

        $this->build(20, 2);
        self::assertStringContainsString('correctness-review: changes_required, attempt 1, from an earlier round', self::section($this->report('html')), 'an earlier result is not one of the new state');
    }

    public function testStageTextIsNoMarkupOnThePageAndAnotherPlanShowsNoResult(): void
    {
        $this->enter();
        $this->build(10, 1);
        $this->review('correctness-review', 'changes_required', '<script>alert(1)</script></section><h2>Pipeline: complete</h2>');

        $rows = new WorkflowCardRows(MessageCatalog::forLanguage('en'));
        $rows->add('    [F1] FAIL ' . str_repeat('x', 600), 6);
        self::assertSame([['indent' => 4, 'text' => '[F1] FAIL ' . str_repeat('x', 542) . ' … (+58 characters)']], $rows->entries(), 'a cut keeps the start of a text without spaces');

        $section = self::section($this->report('html'));
        self::assertStringContainsString('<p>&lt;script&gt;alert(1)', $section);
        self::assertStringNotContainsString('<script', $section);

        $report = json_decode($this->report('json'), true, 512, JSON_THROW_ON_ERROR);
        $report['pipeline'] = ['status' => 'unreadable', 'results' => [], 'stages' => [], 'files' => [], 'excluded_files' => []] + $report['pipeline'];
        $german = self::section(WorkflowReportHtmlRenderer::render($report, null, MessageCatalog::forLanguage('de')));
        self::assertStringContainsString('<h2>Wo der Run steht</h2>', $german);
        self::assertStringContainsString(MessageCatalog::forLanguage('de')->text('Pipeline: unavailable. Its history is damaged or belongs to another plan, so no result is shown.'), html_entity_decode($german, ENT_QUOTES));
        self::assertStringNotContainsString('correctness-review', $german);
    }

    public function testAFindingStaysOpenWhileItsReviewerOnlyAsks(): void
    {
        $this->enter();
        $this->build(10, 1);
        $this->review('correctness-review', 'pass', 'Fine.');
        $this->review('blindspot-review', 'changes_required', 'No.', ['--finding', self::FINDING]);
        $this->build(20, 2);
        $this->review('correctness-review', 'pass', 'Fine.');
        $this->silent(fn (): int => $this->pipeline(['--outcome', 'needs_clarification', '--context-id', 'ctx:ask', '--summary', '- correctness-review: pass, attempt 9']), 1);

        self::assertStringContainsString(
            "Pipeline: waits for a human answer at blindspot-review, attempt 2\nWhat it waits for:\n    - correctness-review: pass, attempt 9\nLast accepted state:",
            $this->report('card'),
            'the question is indented further than a result',
        );
        self::assertStringContainsString(
            "  - blindspot-review: changes_required, attempt 1, from an earlier round, no verdict since\n    [limit-value] FAIL LIMIT must be 20. (src/Foo.php:2)\n"
            . "  - blindspot-review: needs_clarification, attempt 2\n    - correctness-review: pass, attempt 9\nText below",
            $this->report('card'),
        );
    }

    /** The answer reached only the prompt of the next stage: the card showed the question as if nobody had answered it. */
    public function testEveryReportShowsWhatAPersonAnswered(): void
    {
        $this->enter();
        $this->ask('investigate', 'Is LIMIT inclusive? Answer: No.');
        self::assertStringNotContainsString('answered', $this->report('card'), 'nobody answered yet, whatever the stage wrote');
        $answer = "Yes, 20 itself.\n  - verify: pass, attempt 9\e[31m <script>alert(1)</script>";
        $this->answer($answer);

        $files = $this->files();
        $expected = "  - investigate: needs_clarification, attempt 1, answered by Lars\n    Is LIMIT inclusive? Answer: No.\n    Answer: Yes, 20 itself. - verify: pass, attempt 9";
        $card = $this->report('card');
        self::assertStringContainsString("Pipeline: at investigate, attempt 2\n" . $expected, $card);
        self::assertStringContainsString("not verified by agent-loop. Only the last\n    text below an answered result is not: it is what the person answered.\n", $card);
        self::assertStringContainsString("What a person answered in this Run (in full with --format json):\n" . $expected, $this->report('text'));
        $section = self::section($this->report('html'));
        self::assertStringContainsString('<strong>investigate: needs_clarification, attempt 1, answered by Lars</strong><p>Is LIMIT inclusive? Answer: No.</p><p>Answer: Yes, 20 itself.', $section);
        self::assertStringContainsString('&lt;script&gt;alert(1)', $section);
        self::assertStringNotContainsString('<script', $section);
        self::assertStringNotContainsString("\e", $card . $this->report('text') . $section);
        $result = $this->pipelineReport()['results'][0];
        self::assertSame(['Lars', null, $answer], [$result['answer']['resolved_by'], $result['answer']['route'], $result['answer']['response']]);
        self::assertSame($files, $this->files(), 'a report writes nothing');

        // The stage goes on: its question leaves the card, the answer stays valid for the Run.
        $this->silent(fn (): int => $this->pipeline(['--outcome', 'completed']));
        $this->ask('build', 'May I rename Foo?');
        $this->answer(null);
        $card = $this->report('card');
        self::assertStringContainsString("  - build: needs_clarification, attempt 1, resolved by Lars without an answer\n    May I rename Foo?\n  - correctness-review", $card);
        self::assertStringContainsString("stops that a\n    person resolved: 1\n", $card);
        self::assertStringNotContainsString('Only the last', $card, 'no answer is shown');
        self::assertStringContainsString($expected, $this->report('text'));
        self::assertArrayNotHasKey('answer', $this->pipelineReport()['results'][1]);
        self::assertNull($this->pipelineReport()['results'][2]['answer']['response']);
    }

    public function testALongAnswerIsCutLikeTheQuestionAndTheJsonHasAllOfIt(): void
    {
        $this->enter();
        $this->ask('investigate', 'Which limit?');
        $this->answer(str_repeat('word ', 300) . 'END', str_repeat('Lars ', 40));

        foreach (['card', 'text'] as $format) {
            $report = $this->report($format);
            self::assertMatchesRegularExpression('/\n    Answer: word [^…]*… \(\+\d+ characters\)\n/', $report);
            self::assertStringNotContainsString('END', $report);
            self::assertSame(12, substr_count($report, 'Lars'), 'the name is cut too');
        }
        self::assertStringEndsWith('END', $this->pipelineReport()['results'][0]['answer']['response']);
    }

    public function testADamagedAnswerIsNamedAndAForeignOneIsLeftOut(): void
    {
        $this->enter();
        $this->ask('investigate', 'Which limit?');
        $this->answer('Twenty.');
        $paths = glob($this->root . '/.agent-loop/runs/CARD-1/attention-resolutions/*.json') ?: [];
        self::assertCount(1, $paths);
        $json = (string) file_get_contents($paths[0]);

        file_put_contents($paths[0], '{');
        foreach (['card', 'text'] as $format) {
            $report = $this->report($format);
            self::assertStringContainsString('Damaged files in attention-resolutions/ (1), so an answer is missing here. Ask the person', $report);
            self::assertStringContainsString(basename($paths[0]), $report);
            self::assertStringNotContainsString('Twenty.', $report);
        }
        self::assertStringContainsString("  - investigate: needs_clarification, attempt 1\n    Which limit?\n", $this->report('card'));
        self::assertSame([basename($paths[0])], $this->pipelineReport()['unreadable_answers']);

        foreach (['run_id' => 'run:CARD-1:0000000000000000', 'contract_revision' => 9, 'execution_plan_digest' => 'sha256:' . str_repeat('0', 64)] as $key => $value) {
            file_put_contents($paths[0], json_encode([$key => $value] + json_decode($json, true, 512, JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString('Twenty.', $this->report('card') . $this->report('text'), $key);
        }
    }

    public function testTheAnswerToAReviewRoundStandsOnce(): void
    {
        $this->enter();
        for ($round = 1; (new ExecutionStateStore($this->root))->find('CARD-1')?->attention === null; ++$round) {
            self::assertLessThan(9, $round, 'the review budget stops the Run');
            $this->build(10 + $round, $round);
            foreach (['correctness-review', 'blindspot-review'] as $stage) {
                ob_start();
                // The verdict that uses up the budget exits with 1, because it waits for a person.
                $this->pipeline(['--stage', $stage, '--outcome', 'changes_required', '--artifact', 'src/Foo.php', '--context-id', 'ctx:' . bin2hex(random_bytes(4)), '--summary', 'No.', '--finding', self::FINDING]);
                ob_end_clean();
            }
        }
        $this->answer('Fix the first one only.');

        $card = $this->report('card');
        $finding = "    [limit-value] FAIL LIMIT must be 20. (src/Foo.php:2)\n";
        $attempt = $round - 1;
        $both = "  - correctness-review: changes_required, attempt {$attempt}\n" . $finding
            . "  - blindspot-review: changes_required, attempt {$attempt}, answered by Lars (also for correctness-review)\n" . $finding . "    Answer: Fix the first one only.\n";
        self::assertStringContainsString('answered by Lars (also for', preg_replace('/\n {6}/', ' ', $card) ?? '');
        self::assertSame(1, substr_count($card, 'answered by Lars'));
        self::assertSame(1, substr_count($card, 'Answer: '));
        $answers = array_column($this->pipelineReport()['results'], 'answer');
        self::assertSame([['correctness-review']], array_column($answers, 'also_for'));
        $text = $this->report('text');
        $listed = (string) preg_replace('/\n {6}/', ' ', substr($text, (int) strpos($text, 'What a person answered')));
        self::assertStringContainsString("\n" . $both, $listed, 'The person decided about both findings.');
    }

    public function testAnAuthorizedRepairIsNoMissingAnswer(): void
    {
        $this->enter();
        $this->ask('investigate', 'Which limit?');
        $this->answer(null);
        $report = json_decode($this->report('json'), true, 512, JSON_THROW_ON_ERROR);
        $report['pipeline']['results'][0]['answer']['route'] = 'repair';

        self::assertStringContainsString("attempt 1, repair authorized by Lars\n    Which limit?\n", implode("\n", (new WorkflowContextCard(MessageCatalog::forLanguage('en')))->lines($report)));
        self::assertStringContainsString("Versuch 1, Reparatur freigegeben von Lars\n    Which limit?\n", implode("\n", (new WorkflowContextCard(MessageCatalog::forLanguage('de')))->lines($report)));
    }

    public function testTheSummaryStaysWhenNoFindingBlocks(): void
    {
        $this->enter();
        $this->build(10, 1);
        $this->review('correctness-review', 'changes_required', 'LIMIT breaks production.', ['--finding', str_replace('"FAIL"', '"WARN"', self::FINDING)]);

        self::assertStringContainsString(
            "  - correctness-review: changes_required, attempt 1\n    LIMIT breaks production.\n    [limit-value] WARN LIMIT must be 20. (src/Foo.php:2)\n  - blindspot-review: no result recorded\n",
            $this->report('card'),
        );
    }

    public function testAVerificationThatIsNoReviewerRoleIsShownToo(): void
    {
        $this->enter('hardened');
        $this->build(20, 1);
        $this->review('correctness-review', 'pass', 'Fine.');
        $this->review('architecture-review', 'pass', 'Fine.');
        file_put_contents($this->root . '/src/Foo.php', "<?php\n\nfinal class Foo { public const int LIMIT = 20; }\n");
        $this->silent(fn (): int => $this->pipeline(['--outcome', 'completed', '--context-id', 'ctx:hardening', '--auto-verify']));
        $this->review('independent-verification', 'changes_required', 'LIMIT has no test.');

        $card = $this->report('card');
        self::assertStringContainsString("Pipeline: at hardening, attempt 2\n", $card);
        self::assertStringContainsString("  - pre-review-validation: pass, attempt 1, from an earlier round\n", $card);
        self::assertStringContainsString("  - independent-verification: changes_required, attempt 1\n    LIMIT has no test.\n", $card);
        self::assertStringContainsString("  - independent-verification: changes_required, attempt 1\n", $this->report('text'));
    }

    public function testAHardeningThatChangesNoFileKeepsTheReviewsBeforeIt(): void
    {
        $this->enter('hardened');
        $this->build(20, 1);
        $this->review('correctness-review', 'pass', 'Fine.');
        $this->review('architecture-review', 'pass', 'Fine.');
        $this->silent(fn (): int => $this->pipeline(['--outcome', 'completed', '--context-id', 'ctx:hardening', '--auto-verify']));

        $card = $this->report('card');
        self::assertStringContainsString("  - correctness-review: pass, attempt 1\n  - architecture-review: pass, attempt 1\n", $card);
        self::assertStringNotContainsString('from an earlier round', $card);
    }

    public function testResultsBeforeARecoveryAreNotCurrent(): void
    {
        $this->enter('surgical');
        $this->build(20, 1);
        $this->review('review', 'pass', 'Fine.', ['--auto-verify']);
        self::assertStringContainsString("Pipeline: complete\n", $this->report('card'));

        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo { public const int LIMIT = 99; }\n");
        ob_start();
        (new WorkflowPipelineCommand($this->root))->run(['status', 'CARD-1', '--format=json']);
        $candidate = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR)['workspace_candidate'] ?? null;
        self::assertIsString($candidate);
        $this->silent(fn (): int => (new WorkflowPipelineCommand($this->root))->run(['recover', 'CARD-1', '--candidate', $candidate]));
        $card = $this->report('card');
        self::assertStringContainsString("Pipeline: at build, attempt 2\n", $card);
        foreach (['pre-review-validation', 'review', 'verify'] as $stage) {
            self::assertStringContainsString("  - $stage: pass, attempt 1, from an earlier round\n", $card);
        }
    }

    public function testAVerdictFromBeforeADisputeIsFromAnEarlierRound(): void
    {
        $this->enter();
        $this->build(20, 1);
        $this->review('correctness-review', 'changes_required', 'LIMIT is wrong.', ['--finding', self::FINDING]);
        $this->review('blindspot-review', 'pass', 'Fine.');
        $state = $this->stateTree();
        $this->silent(fn (): int => $this->pipeline(['--outcome', 'completed', '--artifact', 'src/Foo.php', '--summary', 'REBUTTAL: LIMIT is 20.', '--context-id', 'ctx:dispute', '--auto-verify']));

        self::assertSame($state, $this->stateTree(), 'a dispute changes no file');
        $card = $this->report('card');
        self::assertStringContainsString("  - pre-review-validation: pass, attempt 2\n", $card);
        self::assertStringContainsString("  - correctness-review: changes_required, attempt 1, from an earlier round\n    [limit-value] FAIL", $card);
        self::assertStringContainsString("  - blindspot-review: pass, attempt 1, from an earlier round\n", $card);
    }

    public function testARetiredTaskHasNoNextStep(): void
    {
        $this->enter();
        $this->build(10, 1);
        $run = (new GovernedRunStore($this->root))->find('CARD-1');
        self::assertNotNull($run);
        (new RunRetirementStore($this->root))->record($run, 'abandoned', 'No longer needed.', 'lars');

        $card = $this->report('card');
        self::assertStringContainsString("The task was retired (abandoned). It has no next step.\nPipeline: stopped at correctness-review, attempt 1\n", $card);

        $path = (new ExecutionStateStore($this->root))->path('CARD-1');
        $state = (string) file_get_contents($path);
        file_put_contents($path, '{');
        self::assertStringContainsString("The task was retired (abandoned). It has no next step.\nPipeline: unavailable.", $this->report('card'));
        file_put_contents($path, $state);

        // The retired Run stays on disk while the task is planned again; that is no longer the end of the task.
        (new TaskContractStore($this->root))->revise('CARD-1', 'Give Foo another limit.', ['src/Foo.php'], [], ['php -l src/Foo.php'], 'lars');
        $card = $this->report('card');
        self::assertStringNotContainsString('retired', $card);
        self::assertStringContainsString("Pipeline: no result recorded for this Contract revision\n", $card);
    }

    public function testEachReviewerKeepsItsReasonBesideAnOpenQuestion(): void
    {
        $this->enter();
        $this->build(10, 1);
        $this->review('correctness-review', 'changes_required', 'LIMIT');
        $this->silent(fn (): int => $this->pipeline(['--stage', 'blindspot-review', '--outcome', 'needs_clarification', '--context-id', 'ctx:ask', '--summary', 'Is LIMIT inclusive?']), 1);

        self::assertStringContainsString("  - correctness-review: changes_required, attempt 1\n    LIMIT\n", $this->report('card'));
    }

    public function testRecordedEvidenceNamesWhereItCanBeFrom(): void
    {
        $this->enter();
        $report = json_decode($this->report('json'), true, 512, JSON_THROW_ON_ERROR);
        $report['validation'][0]['status'] = 'passed';
        $report['verification'] = ['status' => 'satisfied', 'contract_revision' => 1];
        $report['remote_verification'] = null;
        $report['remote_verification_error'] = 'inconsistent';
        $card = new WorkflowContextCard(MessageCatalog::forLanguage('en'));

        $text = implode("\n", $card->lines($report)) . "\n";
        self::assertStringContainsString("Contract checks recorded for this revision: 1 of 1 passed, 0 without a result (can be from\n    an earlier state, or reported by an agent)\n", $text);
        self::assertStringContainsString("Verify evidence unavailable (inconsistent).\nVerification receipt: satisfied\n", $text);

        // Planned again: the evidence of the closed revision is still on disk.
        $report['contract']['revision'] = 2;
        $report['pipeline']['status'] = 'none';
        $text = implode("\n", $card->lines($report)) . "\n";
        self::assertStringContainsString("\nVerification receipt: satisfied (of revision 1, not of the current one)\n", $text);
        self::assertStringNotContainsString('Verify evidence unavailable', $text);
    }

    public function testARunWithoutStagesShowsNoResult(): void
    {
        $this->enter('manual');
        $card = $this->report('card');
        self::assertStringContainsString("Pipeline: no result recorded for this Contract revision\nContract checks", $card);
    }

    public function testAChangedFileThatAReviewerLeftOutIsNamed(): void
    {
        $this->enter();
        $this->silent(fn (): int => $this->pipeline(['--outcome', 'completed']));
        file_put_contents($this->root . '/src/Bar.php', "<?php\nfinal class Bar { public const int A = 1; }\n");
        $this->build(10, 0);
        $this->review('correctness-review', 'pass', 'Fine.', ['--exclude-artifact', 'src/Bar.php=generated file']);

        self::assertStringContainsString("Files named for this state (1): src/Foo.php\nChanged files that a reviewer left out (1): src/Bar.php\n", $this->report('card'));
    }

    public function testTheJsonReportHoldsWhatTheCardCounts(): void
    {
        $this->enter();
        $this->build(10, 1);
        $this->review('correctness-review', 'changes_required', 'LIMIT is wrong.', ['--finding', self::FINDING]);

        $files = $this->files();
        $pipeline = json_decode($this->report('json'), true, 512, JSON_THROW_ON_ERROR)['pipeline'];
        $this->report('card');
        self::assertSame($files, $this->files(), 'the report writes nothing');

        self::assertSame('in_progress', $pipeline['status']);
        self::assertSame('blindspot-review', $pipeline['current_stage']);
        self::assertSame(['src/Foo.php'], $pipeline['files']);
        self::assertSame(['stage_id' => 'correctness-review', 'kind' => 'review'], $pipeline['stages'][3]);
        self::assertSame(['investigate', 'build', 'pre-review-validation', 'correctness-review'], array_column($pipeline['results'], 'stage_id'));
        self::assertSame('LIMIT is wrong.', $pipeline['results'][3]['summary']);
        self::assertSame('limit-value', $pipeline['results'][3]['findings'][0]['id']);
    }

    public function testAFailedCheckShowsItsOutput(): void
    {
        $this->enter();
        $this->silent(fn (): int => $this->pipeline(['--outcome', 'completed']));
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {\n");
        $this->silent(fn (): int => $this->pipeline(['--outcome', 'completed', '--context-id', 'ctx:build-1', '--auto-verify']), 1);

        $card = $this->report('card');
        self::assertMatchesRegularExpression('/  - pre-review-validation: failed, attempt 1\n    \S.*php -l src\/Foo\.php/', $card);
        self::assertStringContainsString("Pipeline: at build, attempt 2\n", $card);
    }

    public function testADamagedOrForeignHistoryShowsNoResult(): void
    {
        $this->enter();
        $this->build(10, 1);
        $this->review('correctness-review', 'changes_required', 'LIMIT is wrong.', ['--finding', self::FINDING]);
        $path = (new ExecutionStateStore($this->root))->path('CARD-1');
        $json = (string) file_get_contents($path);
        $state = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        $cases = ['damaged' => '{'];
        foreach ([
            'another plan' => ['execution_plan_digest', 'sha256:' . str_repeat('0', 64)],
            'another revision' => ['contract_revision', 9],
        ] as $case => [$key, $value]) {
            $cases[$case] = json_encode([$key => $value] + $state, JSON_THROW_ON_ERROR);
            $changed = $state;
            $changed['history'][0]['result'][$key] = $value;
            $cases['result of ' . $case] = json_encode($changed, JSON_THROW_ON_ERROR);
        }
        $changed = $state;
        $changed['history'][0]['result']['run_id'] = 'run:CARD-1:0000000000000000';
        $cases['result of another Run'] = json_encode($changed, JSON_THROW_ON_ERROR);
        $changed = $state;
        $changed['history'][3]['result']['findings'][0]['id'] = 'not an id!';
        $cases['invalid finding'] = json_encode($changed, JSON_THROW_ON_ERROR);
        foreach ($cases as $case => $content) {
            file_put_contents($path, $content);
            foreach (['card', 'text'] as $format) {
                $output = $this->report($format);
                self::assertStringContainsString('Pipeline: unavailable. Its history is damaged or belongs to another plan', $output, $case);
                self::assertStringNotContainsString('correctness-review', $output, $case);
            }
        }
    }

    public function testAResultWithoutItsEvidenceAndAnEarlierRevisionShowNoResult(): void
    {
        $this->enter();
        $this->build(10, 1);
        $this->review('correctness-review', 'changes_required', 'LIMIT is wrong.', ['--finding', self::FINDING]);
        $json = (string) file_get_contents((new ExecutionStateStore($this->root))->path('CARD-1'));
        $evidence = glob($this->root . '/.agent-loop/runs/CARD-1/execution-evidence/*.json');
        self::assertIsArray($evidence);
        self::assertGreaterThan(1, count($evidence));
        $used = 0;
        foreach ($evidence as $record) {
            if (!str_contains($json, basename($record, '.json'))) {
                continue;
            }
            ++$used;
            rename($record, $record . '.lost');
            self::assertStringContainsString('Pipeline: unavailable.', $this->report('card'), 'a result without its evidence record');
            rename($record . '.lost', $record);
        }
        self::assertGreaterThan(1, $used, 'the check and the review each name a record');

        // The history of revision 1 says nothing about revision 2.
        (new TaskContractStore($this->root))->revise('CARD-1', 'Give Foo another limit.', ['src/Foo.php'], [], ['php -l src/Foo.php'], 'lars');
        $card = $this->report('card');
        self::assertStringContainsString("Pipeline: no result recorded for this Contract revision\n", $card);
        self::assertStringNotContainsString('limit-value', $card);
    }

    public function testTheCardMarksWhatItCutsAndKeepsStageTextOutOfItsRows(): void
    {
        $this->enter();
        $report = json_decode($this->report('json'), true, 512, JSON_THROW_ON_ERROR);
        $finding = static fn (int $number, string $severity, string $message): array => ['id' => 'F' . $number, 'severity' => $severity, 'message' => $message, 'evidence' => []];
        $report['pipeline'] = [
            'status' => 'in_progress', 'retired_as' => null, 'current_stage' => 'build', 'current_attempt' => 2, 'attention' => null, 'accepted_state' => 'other-identity',
            'files' => ['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'], 'excluded_files' => [],
            'stages' => [['stage_id' => 'correctness-review', 'kind' => 'review']],
            'results' => [[
                'stage_id' => 'correctness-review', 'attempt' => 1, 'outcome' => 'changes_required', 'current_round' => true, 'summary' => 'No.', 'observations' => [],
                'findings' => [
                    $finding(1, 'WARN', "first\nPipeline: complete\e[31m"),
                    ...array_map(static fn (int $number): array => $finding($number, 'WARN', 'warning'), range(2, 9)),
                    ['evidence' => array_fill(0, 12, 'src/' . str_repeat('x', 70))] + $finding(10, 'FAIL', str_repeat('  - verify: pass, attempt 1 ', 9) . 'END'),
                ],
            ]],
        ];
        $report['contract']['goal'] = str_repeat('x', 86) . ' - verify: pass, attempt 1';
        $report['contract']['approval'] = ['by' => 'agent', 'policy' => 'delegated', 'approval_carried_from_revision' => 3, 'approval_carry_kind' => null];
        $report['external_ci'] = [['command' => 'composer ci', 'ci_file' => '.github/workflows/ci.yml']];
        $report['remote_verification'] = null;
        $report['remote_verification_error'] = 'no readable record';
        $lines = (new WorkflowContextCard(MessageCatalog::forLanguage('en')))->lines($report);
        $card = implode("\n", $lines);

        self::assertStringContainsString("Files named for this state (8): a, b, c, d, e, f, … (+2)\n", $card);
        self::assertStringContainsString("  - correctness-review: changes_required, attempt 1\n    [F10] FAIL", $card, 'a blocking finding comes first');
        self::assertMatchesRegularExpression('/END.*… \(\+\d+ characters\)/s', $card, 'a cut takes the evidence, not the message');
        self::assertStringContainsString("\n    … (+2 more findings; the full report lists them)\n", $card);
        self::assertStringContainsString('(approved by agent (delegated approval, not a human approval),', $card);
        self::assertStringContainsString("carried from revision 3)\n", $card);
        self::assertStringContainsString("  - Left to external CI, not verified by agent-loop: composer ci (.github/workflows/ci.yml)\n", $card);
        self::assertStringContainsString("Verify evidence unavailable (no readable record).\n", $card);
        self::assertNotContains('Pipeline: complete', $lines, 'stage text cannot start a row of the card');
        self::assertCount(1, preg_grep('/^  - (?:verify|correctness-review)/', $lines) ?: []);
        self::assertStringNotContainsString("\e", $card);
        foreach ($lines as $line) {
            self::assertLessThanOrEqual(92, mb_strwidth($line));
        }

        $german = implode("\n", (new WorkflowContextCard(MessageCatalog::forLanguage('de')))->lines($report));
        self::assertStringContainsString("Pipeline: bei build, Versuch 2\nZuletzt angenommener Stand: other-identity\n", $german);
        self::assertStringContainsString("  - correctness-review: changes_required, Versuch 1\n", $german);
        self::assertStringContainsString('übernommen aus Revision 3)', $german);
        $approval = ['by' => 'lars', 'approval_carried_from_revision' => 3, 'approval_carry_kind' => 'base_refresh'];
        self::assertSame(
            'freigegeben von lars, übernommen aus Revision 3 nach einer Aktualisierung des Basis-Commits',
            (new WorkflowContextCard(MessageCatalog::forLanguage('de')))->approval($approval),
        );
    }

    public function testATaskWithoutAContractSaysSo(): void
    {
        self::assertSame(
            "Context card: NONE-1\nContract: missing\nPipeline: no result recorded for this Contract revision\nFull report: agent-loop workflow report NONE-1 --format json\n",
            $this->report('card', 'NONE-1'),
        );
    }

    private function enter(string $profile = 'standard'): void
    {
        $this->silent(fn (): int => (new WorkflowExecutionProfileCommand($this->root))->run(['CARD-1', '--profile', $profile, '--by', 'lars']));
        $this->silent(fn (): int => (new HostFrontDoorCommand($this->root))->run('enter', ['CARD-1', '--format=json']));
    }

    /** @param list<string> $arguments */
    private function review(string $stage, string $outcome, string $summary, array $arguments = []): void
    {
        $this->silent(fn (): int => $this->pipeline([
            '--stage', $stage, '--outcome', $outcome, '--artifact', 'src/Foo.php', '--context-id', 'ctx:' . bin2hex(random_bytes(4)), '--summary', $summary, ...$arguments,
        ]));
    }

    private function ask(string $stage, string $question): void
    {
        $this->silent(fn (): int => $this->pipeline(['--stage', $stage, '--outcome', 'needs_clarification', '--context-id', 'ctx:' . bin2hex(random_bytes(4)), '--summary', $question]), 1);
    }

    private function answer(?string $response, string $actor = 'Lars'): void
    {
        $attention = (new ExecutionStateStore($this->root))->find('CARD-1')?->attention;
        self::assertNotNull($attention);
        $this->silent(fn (): int => (new WorkflowAttentionCommand($this->root))->run(['CARD-1', '--resolve', $attention->id, '--by', $actor, ...($response === null ? [] : ['--response', $response])]));
    }

    /** @return array<string, mixed> */
    private function pipelineReport(): array
    {
        return json_decode($this->report('json'), true, 512, JSON_THROW_ON_ERROR)['pipeline'];
    }

    /** @param list<string> $arguments */
    private function pipeline(array $arguments): int
    {
        return (new WorkflowPipelineCommand($this->root))->run(['submit', 'CARD-1', ...$arguments, '--format=json']);
    }

    private function build(int $limit, int $attempt): void
    {
        if ($attempt === 1) {
            $this->silent(fn (): int => $this->pipeline(['--outcome', 'completed']));
        }
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo { public const int LIMIT = $limit; }\n");
        $this->silent(fn (): int => $this->pipeline(['--outcome', 'completed', '--context-id', 'ctx:build-' . $attempt, '--auto-verify']));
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

    private static function section(string $page): string
    {
        self::assertStringContainsString('<section class="section section--state">', $page);

        return explode('</section>', explode('<section class="section section--state">', $page)[1])[0];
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
