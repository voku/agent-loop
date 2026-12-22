<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Workflow\ContractInterviewStore;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowCli;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionProjector;
use voku\AgentLoop\Workflow\WorkflowReviewPreparer;

/**
 * How an approved developer-interview decision reaches execution and review (#1649), end to end with the real Recall
 * compiler: a human answer binds only through the approved Contract. When a revised revision adopts it as an
 * acceptance criterion, the compiled briefing, the runner prompt and the review prompt carry it. An answer the
 * approved revision does not adopt, a waiver, an agent response and a superseded answer stay in the interview
 * record, which the Run manifest references, and never become instructions.
 */
final class InterviewDecisionHandoffTest extends TestCase
{
    private const string TASK = 'T-1';
    private const string GOAL = 'Round invoice totals in `InvoiceRounding`.';
    private const string QUESTION = 'Which currencies are in scope?';
    private const string ANSWER = 'EUR only, per the finance team.';
    private const string CRITERION = 'Only EUR invoices are rounded.';
    private const string NOTICE = 'Interview answers in this Contract: nothing checks that its goal, scope or acceptance criteria state each answer listed under the developer interview. Only what the approved Contract states binds; an answer it leaves out stays non-binding and does not reach execution or review. To adopt one, request changes.';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-interview-handoff-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src/Billing', 0o775, true);
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        file_put_contents($this->root . '/src/Billing/InvoiceRounding.php', "<?php\nfinal class InvoiceRounding {}\n");
        file_put_contents($this->root . '/MEMORY.md', "# Memory\n\nBilling: invoice notes.\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/*\n!/.agent-loop/init.json\n");
        file_put_contents($this->root . '/' . ProjectLayout::CONFIG_RELATIVE, json_encode(['contract' => ['interview' => 'required']], JSON_THROW_ON_ERROR));
        $this->git('init', '-q');
        $this->git('config', 'user.email', 'fixture@example.invalid');
        $this->git('config', 'user.name', 'fixture');
        $this->git('add', '-A');
        $this->git('commit', '-qm', 'base');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testAnAdoptedDecisionReachesTheBriefingTheRunnerAndTheReviewers(): void
    {
        $this->planRevisionOneWithAnsweredQuestion();
        $this->ok(['request-changes', self::TASK, '--revision', '1', '--by', 'lars', '--reason', 'Adopt the currency decision.']);
        $this->ok($this->planArguments(['--supersede', '--acceptance', self::CRITERION]));
        $this->ok(['approve', self::TASK, '--revision', '2', '--by', 'lars']);
        $this->ok(['execution-profile', self::TASK, '--profile', 'surgical', '--by', 'lars']);
        $this->enter();

        $briefing = $this->briefing();
        self::assertStringContainsString("## Acceptance Criteria\nThese are required task outcomes, not evidence that they are satisfied.\n- " . self::CRITERION, $briefing);
        self::assertStringContainsString(self::CRITERION, (new ExecutionGateway($this->root))->prepareStage(self::TASK, 'investigate')->prompt);
        self::assertStringContainsString(self::CRITERION, $this->blindSpotReviewPrompt());

        // The Run is bound to the approved revision 2 and the exact bytes approved.
        $run = (new GovernedRunStore($this->root))->find(self::TASK);
        self::assertNotNull($run);
        self::assertSame(2, $run->contractRevision);
        $contract = (new TaskContractStore($this->root))->load(self::TASK);
        self::assertSame('sha256:' . hash_file('sha256', $contract->path), $run->contractSource['sha256']);
        $snapshot = dirname($run->path) . '/contract.json';
        self::assertSame($run->contractSource['sha256'], 'sha256:' . hash_file('sha256', $snapshot));
        self::assertSame([self::CRITERION], json_decode((string) file_get_contents($snapshot), true, 512, JSON_THROW_ON_ERROR)['acceptance_criteria']);
        $input = json_decode((string) file_get_contents(dirname($run->path) . '/recall-input.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['path' => 'contract.json', 'revision' => 2, 'sha256' => $run->contractSource['sha256']], $input['contract']);

        // The answer binds only through the criterion: its own wording is not copied into execution context.
        self::assertStringNotContainsString(self::ANSWER, $briefing);
    }

    public function testAnAnswerTheApprovedRevisionDoesNotAdoptStaysOutOfExecutionContext(): void
    {
        $this->planRevisionOneWithAnsweredQuestion();

        // Before approval the card says that only what the Contract states binds, and that nothing checks adoption.
        $card = $this->approvalCard();
        self::assertSame(self::ANSWER, $card['subject']['developer_interview']['questions'][0]['answer']['text']);
        self::assertContains(self::NOTICE, $card['unknown']);
        [$exit, $context] = $this->cli(['context', self::TASK]);
        self::assertSame(0, $exit, $context);
        self::assertStringContainsString('Developer interview (recorded human answers: binding only where the approved Contract states them; not proof)', $context);
        self::assertStringContainsString('answer by lars: ' . self::ANSWER, $context);

        $this->ok(['approve', self::TASK, '--revision', '1', '--by', 'lars']);
        $this->ok(['execution-profile', self::TASK, '--profile', 'surgical', '--by', 'lars']);
        $this->enter();

        // Current behavior: the approved Contract is the authority, so an answer it does not adopt is not an instruction.
        self::assertStringNotContainsString(self::ANSWER, $this->briefing());
        self::assertStringNotContainsString('## Acceptance Criteria', $this->briefing());
        self::assertStringNotContainsString(self::ANSWER, (new ExecutionGateway($this->root))->prepareStage(self::TASK, 'investigate')->prompt);
        self::assertStringNotContainsString(self::ANSWER, $this->blindSpotReviewPrompt());

        // It stays visible as the record the approval rested on, with its revision and source hash.
        $status = $this->workflowStatus();
        $interview = $status['manifest']['references']['interview'];
        self::assertSame(self::ANSWER, $interview['questions'][0]['answer']['text']);
        self::assertSame(1, $interview['questions'][0]['answer']['on_revision']);
        self::assertSame('sha256:' . hash_file('sha256', $this->interviewPath()), $interview['source']['sha256']);
    }

    public function testWithoutAHumanAnswerTheApprovalCardCarriesNoAdoptionNotice(): void
    {
        $this->ok($this->planArguments(['--base-commit', $this->git('rev-parse', 'HEAD')]));
        $this->ok(['interview', self::TASK, '--waive', 'all', '--reason', 'MEMORY.md settles the rules.', '--by', 'lars']);

        self::assertNotContains(self::NOTICE, $this->approvalCard()['unknown']);
    }

    public function testTheRecordIsFrozenOnceTheRevisionIsApproved(): void
    {
        $this->planRevisionOneWithAnsweredQuestion();
        $this->ok(['approve', self::TASK, '--revision', '1', '--by', 'lars']);
        $before = (string) file_get_contents($this->interviewPath());

        // Each refusal names the approved revision on STDERR; the record keeps its exact bytes.
        self::assertSame(1, $this->cli(['interview', self::TASK, '--answer', 'q1', '--text', 'EUR and CHF.', '--by', 'lars'])[0]);
        self::assertSame(1, $this->cli(['interview', self::TASK, '--ask-agent', 'Is CHF in scope?', '--by', 'lars'])[0]);
        self::assertSame(1, $this->cli(['interview', self::TASK, '--waive', 'all', '--reason', 'Late.', '--by', 'lars'])[0]);
        self::assertSame($before, (string) file_get_contents($this->interviewPath()));
    }

    public function testASupersededAnswerWaiverAndAgentResponseNeverBecomeInstructions(): void
    {
        $this->planRevisionOneWithAnsweredQuestion();
        $this->ok(['interview', self::TASK, '--questions-file', $this->questionsFile([
            ['question' => 'Round half-up or half-even?', 'why' => 'No document says.', 'evidence' => ['gap:scope_not_documented']],
        ]), '--by', 'agent']);
        $this->ok(['interview', self::TASK, '--waive', 'q2', '--reason', 'Decided by the existing round() call.', '--by', 'lars']);
        $this->ok(['interview', self::TASK, '--ask-agent', 'Does any test pin the rounding mode?', '--by', 'lars']);
        $this->ok(['interview', self::TASK, '--respond', 'q3', '--text', 'No test pins it.', '--evidence', 'unknown', '--by', 'agent']);
        $this->ok(['request-changes', self::TASK, '--revision', '1', '--by', 'lars', '--reason', 'Currency scope changed.']);
        $this->ok($this->planArguments(['--supersede']));
        // Revision 2 asks again; the new answer supersedes the revision-1 answer and is the one adopted.
        $this->ok(['interview', self::TASK, '--questions-file', $this->questionsFile([
            ['question' => 'Is CHF in scope now?', 'why' => 'The change request names a currency change.', 'evidence' => ['gap:scope_not_documented']],
        ]), '--by', 'agent']);
        $this->ok(['interview', self::TASK, '--answer', 'q4', '--text', 'EUR and CHF.', '--by', 'lars']);
        $this->ok(['request-changes', self::TASK, '--revision', '2', '--by', 'lars', '--reason', 'Adopt the currency decision.']);
        $this->ok($this->planArguments(['--supersede', '--acceptance', 'EUR and CHF invoices are rounded.']));
        $this->ok(['approve', self::TASK, '--revision', '3', '--by', 'lars']);
        $this->enter();

        $briefing = $this->briefing();
        self::assertStringContainsString('- EUR and CHF invoices are rounded.', $briefing);
        foreach ([self::ANSWER, 'EUR and CHF.', 'Decided by the existing round() call.', 'No test pins it.', 'half-even', 'Is CHF in scope now?'] as $recorded) {
            self::assertStringNotContainsString($recorded, $briefing, $recorded);
        }

        // Scope is unchanged by the interview: only the planned file is in the approved Contract and the Run.
        self::assertSame(['src/Billing/InvoiceRounding.php'], (new TaskContractStore($this->root))->load(self::TASK)->scope);

        // Each entry keeps the revision it was given on, so the record of an earlier revision stays readable.
        $interview = (new ContractInterviewStore($this->root))->find(self::TASK);
        self::assertNotNull($interview);
        $questions = $interview->questions;
        self::assertSame(['q1' => 1, 'q2' => 1, 'q3' => 1, 'q4' => 2], array_combine(
            array_map(static fn ($question): string => $question->id, $questions),
            array_map(static fn ($question): int => $question->askedOnRevision, $questions),
        ));
    }

    private function planRevisionOneWithAnsweredQuestion(): void
    {
        $this->ok($this->planArguments(['--base-commit', $this->git('rev-parse', 'HEAD')]));
        $this->ok(['interview', self::TASK, '--questions-file', $this->questionsFile([
            ['question' => self::QUESTION, 'why' => 'No document names them.', 'evidence' => ['gap:scope_not_documented']],
        ]), '--by', 'agent']);
        $this->ok(['interview', self::TASK, '--answer', 'q1', '--text', self::ANSWER, '--by', 'lars']);
    }

    /**
     * @param list<string> $extra
     * @return list<string>
     */
    private function planArguments(array $extra): array
    {
        return [
            'plan', self::TASK, '--by', 'planner', '--file', 'src/Billing/InvoiceRounding.php', '--goal', self::GOAL,
            '--validation', 'php -l src/Billing/InvoiceRounding.php', ...$extra,
        ];
    }

    /** @return array<string, mixed> */
    private function approvalCard(): array
    {
        $approval = (new WorkflowHumanDecisionProjector($this->root))->projectManifest((new RunManifestProjector($this->root))->project(self::TASK));
        self::assertIsArray($approval);
        self::assertSame('contract_approval', $approval['type']);

        return $approval['card'];
    }

    private function enter(): void
    {
        $level = ob_get_level();
        ob_start();
        try {
            $exit = (new HostFrontDoorCommand($this->root))->run('enter', [self::TASK, '--details', '--format=json']);
            $output = (string) ob_get_clean();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
        self::assertSame(0, $exit, $output);
    }

    private function briefing(): string
    {
        $path = (new ProjectLayout($this->root))->recallTaskDirectory(self::TASK) . '/system.md';
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    private function blindSpotReviewPrompt(): string
    {
        (new WorkflowReviewPreparer($this->root))->prepare((new TaskContractStore($this->root))->load(self::TASK));

        return (string) file_get_contents((new ProjectLayout($this->root))->recallTaskDirectory(self::TASK) . '/reviews/' . self::TASK . '.blindspots.prompt.md');
    }

    /** @return array<string, mixed> */
    private function workflowStatus(): array
    {
        [$exit, $output] = $this->cli(['status', self::TASK, '--details', '--format=json']);
        self::assertSame(0, $exit, $output);
        $status = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($status);

        return $status;
    }

    private function interviewPath(): string
    {
        return (new ContractInterviewStore($this->root))->path(self::TASK);
    }

    /** @param list<array{question: string, why: string, evidence: list<string>}> $questions */
    private function questionsFile(array $questions): string
    {
        $path = $this->root . '/.agent-loop/questions-' . bin2hex(random_bytes(3)) . '.json';
        file_put_contents($path, json_encode(['questions' => $questions], JSON_THROW_ON_ERROR));

        return $path;
    }

    /** @param list<string> $arguments */
    private function ok(array $arguments): void
    {
        [$exit, $output] = $this->cli($arguments);
        self::assertSame(0, $exit, implode(' ', $arguments) . "\n" . $output);
    }

    /**
     * @param list<string> $arguments
     * @return array{0: int, 1: string}
     */
    private function cli(array $arguments): array
    {
        $level = ob_get_level();
        ob_start();
        try {
            $exit = (new WorkflowCli($this->root))->run($arguments);
            $output = (string) ob_get_clean();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        return [$exit, $output];
    }

    private function git(string ...$arguments): string
    {
        exec('git -C ' . escapeshellarg($this->root) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));

        return trim(implode("\n", $output));
    }
}
