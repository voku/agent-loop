<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunPolicyEvaluation;
use voku\AgentLoop\Run\RunPolicyEvaluator;
use voku\AgentLoop\Workflow\ContractInterviewEvidence;
use voku\AgentLoop\Workflow\ContractInterviewGate;
use voku\AgentLoop\Workflow\ContractInterviewStore;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowCli;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionProjection;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionProjector;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionService;

/**
 * The developer interview round (`contract.interview` = `required`): before a candidate Contract can be approved,
 * the agent records evidence-grounded questions and a named human answers or waives each one. The answers are
 * bound to the Contract and shown on the approval card; the policy is read as committed at the Contract base.
 * The round runs both ways: a developer may ask the agent, which responds with the evidence it read.
 */
final class ContractInterviewTest extends TestCase
{
    private const string TASK = 'T-1';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-interview-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src/Billing', 0o775, true);
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/src/Billing/InvoiceRounding.php', "<?php\nfinal class InvoiceRounding {}\n");
        file_put_contents($this->root . '/MEMORY.md', "# Memory\n\nUnrelated note.\nBilling: invoices round half-up per line, never on the total.\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/*\n!/.agent-loop/init.json\n");
        $this->git('init', '-q');
        $this->git('config', 'user.email', 'fixture@example.invalid');
        $this->git('config', 'user.name', 'fixture');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testWithoutThePolicyApprovalIsUnchanged(): void
    {
        $this->commitAndPlan(null);

        self::assertSame(
            [WorkflowHumanDecisionProjection::APPROVE_CONTRACT, WorkflowHumanDecisionProjection::REJECT_CONTRACT],
            (new WorkflowHumanDecisionService($this->root))->availableActions(self::TASK)->actions,
        );
        self::assertArrayNotHasKey('interview', $this->manifestReferences(), 'a project without the policy sees no interview reference');
        self::assertStringStartsWith('agent-loop workflow approve T-1 --revision 1', $this->policy()->nextAction);

        [$exit, $output] = $this->cli(['approve', self::TASK, '--revision', '1', '--by', 'lars']);
        self::assertSame(0, $exit, $output);
    }

    public function testTheRoundGatesApprovalUntilEveryQuestionIsAnswered(): void
    {
        [$exit, $output] = $this->commitAndPlan('required');
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('approval waits for the developer interview round', $output);
        self::assertStringContainsString('agent-loop workflow interview T-1 --questions-file <questions-file> --by <actor>', $output);

        // Nothing asked yet: approval waits, the agent records questions first.
        self::assertSame([WorkflowHumanDecisionProjection::REJECT_CONTRACT], (new WorkflowHumanDecisionService($this->root))->availableActions(self::TASK)->actions);
        $policy = $this->policy();
        self::assertSame('agent-loop workflow interview T-1 --questions-file <questions-file> --by <actor>', $policy->nextAction);
        self::assertSame(RunPolicyEvaluation::KIND_COMMAND_TEMPLATE, $policy->nextActionKind);
        [$exit] = $this->cli(['approve', self::TASK, '--revision', '1', '--by', 'lars']);
        self::assertSame(1, $exit, 'approval waits for the interview round');
        self::assertSame(TaskContract::CANDIDATE, $this->contract()->status);

        $this->ask([
            ['question' => 'Do invoices round per line or on the total?', 'why' => 'The goal says totals, MEMORY.md says per line.', 'evidence' => ['MEMORY.md:4', 'gap:no_acceptance_criteria']],
            ['question' => 'Which currencies are in scope?', 'why' => 'No document names them.', 'evidence' => ['gap:scope_not_documented']],
        ]);

        // Questions asked: the developer answers, approval still waits.
        $policy = $this->policy();
        self::assertSame('agent-loop workflow interview T-1 --answer q1 --text <answer> --by <named-actor>', $policy->nextAction);
        self::assertSame(RunPolicyEvaluation::KIND_DECISION_REQUIRED, $policy->nextActionKind);
        $decision = (new WorkflowHumanDecisionProjector($this->root))->projectManifest((new RunManifestProjector($this->root))->project(self::TASK));
        self::assertIsArray($decision);
        self::assertSame('contract_interview', $decision['type']);
        self::assertSame('Do invoices round per line or on the total?', $decision['subject']['question']);
        self::assertSame(['q1', 'q2'], $decision['subject']['open_question_ids']);
        self::assertSame(['answer_question', 'ask_agent', 'waive_question', 'request_changes', 'reject'], array_column($decision['card']['choices'], 'id'));
        self::assertSame('agent-loop workflow interview T-1 --ask-agent <question> --by <named-actor>', $decision['card']['choices'][1]['command']);
        self::assertSame('agent-loop workflow interview T-1 --waive q1 --reason <reason> --by <named-actor>', $decision['card']['choices'][2]['command']);
        self::assertStringContainsString('Do invoices round per line or on the total?', $decision['card']['question']);
        self::assertSame(
            [WorkflowHumanDecisionProjection::REJECT_CONTRACT, WorkflowHumanDecisionProjection::ANSWER_INTERVIEW],
            (new WorkflowHumanDecisionService($this->root))->availableActions(self::TASK)->actions,
        );

        [$exit, $output] = $this->cli(['interview', self::TASK, '--answer', 'q1', '--text', 'Per line, half-up.', '--by', 'lars']);
        self::assertSame(0, $exit, $output);
        [$exit, $output] = $this->cli(['interview', self::TASK, '--answer', 'q1', '--text', 'Changed my mind.', '--by', 'lars']);
        self::assertSame(1, $exit, 'an answered question is not answered again');
        self::assertStringContainsString('--answer q2 ', $this->policy()->nextAction);
        [$exit, $output] = $this->cli(['interview', self::TASK, '--waive', 'q2', '--reason', 'EUR only for now; out of this task.', '--by', 'lars']);
        self::assertSame(0, $exit, $output);

        // Complete: approval is available again and its card carries the Q&A.
        self::assertStringStartsWith('agent-loop workflow approve T-1 --revision 1', $this->policy()->nextAction);
        $approval = (new WorkflowHumanDecisionProjector($this->root))->projectManifest((new RunManifestProjector($this->root))->project(self::TASK));
        self::assertIsArray($approval);
        self::assertSame('contract_approval', $approval['type']);
        $questions = $approval['card']['subject']['developer_interview']['questions'];
        self::assertSame('Per line, half-up.', $questions[0]['answer']['text']);
        self::assertSame('lars', $questions[0]['answer']['by']);
        self::assertSame(1, $questions[0]['answer']['on_revision']);
        self::assertSame('waived', $questions[1]['status']);
        self::assertSame('EUR only for now; out of this task.', $questions[1]['waiver']['reason']);

        [$exit, $output] = $this->cli(['context', self::TASK]);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('answer by lars: Per line, half-up.', $output, 'the answers reach the agent context');

        [$exit, $output] = $this->cli(['approve', self::TASK, '--revision', '1', '--by', 'lars']);
        self::assertSame(0, $exit, $output);
        self::assertSame(TaskContract::APPROVED, $this->contract()->status);

        [$exit] = $this->cli(['interview', self::TASK, '--questions-file', $this->questionsFile([['question' => 'Late?', 'why' => 'late', 'evidence' => ['gap:x']]]), '--by', 'agent']);
        self::assertSame(1, $exit, 'the round is recorded only while the Contract awaits approval');
    }

    public function testTheDeveloperAsksTheAgentAndApprovalWaitsForItsResponse(): void
    {
        // Without the policy too: the developer asked because they want the response before they decide.
        $this->commitAndPlan(null);

        [$exit, $output] = $this->cli(['interview', self::TASK, '--ask-agent', 'Are credit notes rounded the same way?', '--why', 'Refunds went wrong last quarter.', '--by', 'lars']);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('question q1 to the agent asked by lars', $output);

        self::assertSame(
            [WorkflowHumanDecisionProjection::REJECT_CONTRACT, WorkflowHumanDecisionProjection::ANSWER_INTERVIEW],
            (new WorkflowHumanDecisionService($this->root))->availableActions(self::TASK)->actions,
        );
        self::assertSame(ContractInterviewGate::AWAITING_AGENT, $this->manifestReferences()['interview']['state']);
        self::assertSame(['q1'], $this->manifestReferences()['interview']['open_developer_question_ids']);
        self::assertSame([], $this->manifestReferences()['interview']['open_question_ids']);
        $policy = $this->policy();
        self::assertSame('agent-loop workflow interview T-1 --respond q1 --text <response> --evidence <evidence-ref> --by <actor>', $policy->nextAction);
        self::assertSame(RunPolicyEvaluation::KIND_COMMAND_TEMPLATE, $policy->nextActionKind, 'responding is agent work, not a human decision');
        [$exit] = $this->cli(['approve', self::TASK, '--revision', '1', '--by', 'lars']);
        self::assertSame(1, $exit, 'approval waits for the agent response');

        [$exit] = $this->cli(['interview', self::TASK, '--answer', 'q1', '--text', 'Yes.', '--by', 'lars']);
        self::assertSame(1, $exit, 'the developer does not answer their own question to the agent');
        [$exit] = $this->cli(['interview', self::TASK, '--respond', 'q1', '--text', 'Yes.', '--by', 'agent']);
        self::assertSame(1, $exit, 'a response names its evidence');

        [$exit, $output] = $this->cli([
            'interview', self::TASK, '--respond', 'q1', '--text', 'Only invoices are documented; nothing I read covers credit notes.',
            '--evidence', 'MEMORY.md:4', '--evidence', 'unknown', '--by', 'agent', '--format=json',
        ]);
        self::assertSame(0, $exit, $output);
        $shown = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('developer', $shown['interview']['questions'][0]['asked_by_role']);
        self::assertSame(['MEMORY.md:4', 'unknown'], $shown['interview']['questions'][0]['answer']['evidence']);
        self::assertSame('none', $shown['interview']['questions'][0]['answer']['authority']);

        self::assertStringStartsWith('agent-loop workflow approve T-1 --revision 1', $this->policy()->nextAction);
        $approval = (new WorkflowHumanDecisionProjector($this->root))->projectManifest((new RunManifestProjector($this->root))->project(self::TASK));
        self::assertIsArray($approval);
        self::assertSame('contract_approval', $approval['type']);
        self::assertSame('Only invoices are documented; nothing I read covers credit notes.', $approval['card']['subject']['developer_interview']['questions'][0]['answer']['text']);

        [$exit, $output] = $this->cli(['context', self::TASK]);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('q1 (lars asks the agent): Are credit notes rounded the same way?', $output);
        self::assertStringContainsString('agent response by agent (evidence, not authority; MEMORY.md:4, unknown)', $output);

        [$exit, $output] = $this->cli(['approve', self::TASK, '--revision', '1', '--by', 'lars']);
        self::assertSame(0, $exit, $output);
    }

    public function testADeveloperQuestionDoesNotStandInForTheAgentQuestions(): void
    {
        $this->commitAndPlan('required');

        [$exit, $output] = $this->cli(['interview', self::TASK, '--ask-agent', 'Which rounding mode does the code use today?', '--by', 'lars']);
        self::assertSame(0, $exit, $output);
        [$exit, $output] = $this->cli(['interview', self::TASK, '--respond', 'q1', '--text', 'Half-up.', '--evidence', 'src/Billing/InvoiceRounding.php', '--by', 'agent']);
        self::assertSame(0, $exit, $output);
        self::assertSame(ContractInterviewGate::QUESTIONS_PENDING, (new ContractInterviewGate($this->root))->evaluate($this->contract())['state'], 'the agent still owes its own questions');

        [$exit, $output] = $this->cli(['interview', self::TASK, '--ask-agent', 'Never mind?', '--by', 'lars']);
        self::assertSame(0, $exit, $output);
        [$exit, $output] = $this->cli(['interview', self::TASK, '--waive', 'q2', '--reason', 'Found it myself.', '--by', 'lars']);
        self::assertSame(0, $exit, $output . ' (the developer withdraws their own question)');
        self::assertSame(ContractInterviewGate::QUESTIONS_PENDING, (new ContractInterviewGate($this->root))->evaluate($this->contract())['state']);

        $this->ask([['question' => 'Per line or on the total?', 'why' => 'The goal says totals.', 'evidence' => ['MEMORY.md:4']]]);
        [$exit] = $this->cli(['interview', self::TASK, '--respond', 'q3', '--text', 'Per line.', '--evidence', 'MEMORY.md:4', '--by', 'agent']);
        self::assertSame(1, $exit, 'the agent does not answer its own question');
        [$exit, $output] = $this->cli(['interview', self::TASK, '--answer', 'q3', '--text', 'Per line.', '--by', 'lars']);
        self::assertSame(0, $exit, $output);
        self::assertSame(ContractInterviewGate::COMPLETE, (new ContractInterviewGate($this->root))->evaluate($this->contract())['state']);
    }

    public function testAHumanMayWaiveTheWholeRoundAndAChangeRequestStaysOpen(): void
    {
        $this->commitAndPlan('required');

        [$exit, $output] = $this->cli(['request-changes', self::TASK, '--revision', '1', '--by', 'lars', '--reason', 'Name the currencies first.']);
        self::assertSame(0, $exit, $output . ' (a change request does not wait for the interview)');

        [$exit, $output] = $this->cli([
            'plan', self::TASK, '--supersede', '--by', 'planner', '--file', 'src/Billing/InvoiceRounding.php',
            '--goal', 'Round invoice totals in `InvoiceRounding`.', '--validation', 'php -l src/Billing/InvoiceRounding.php',
        ]);
        self::assertSame(0, $exit, $output);
        self::assertSame(2, $this->contract()->revision);

        [$exit, $output] = $this->cli(['interview', self::TASK, '--waive', 'all', '--reason', 'A pure refactoring; no business rule changes.', '--by', 'lars']);
        self::assertSame(0, $exit, $output);
        $interview = (new ContractInterviewStore($this->root))->find(self::TASK);
        self::assertNotNull($interview);
        self::assertSame(2, $interview->roundWaiver['on_revision'] ?? null);
        self::assertTrue($interview->isComplete());
        self::assertContains(WorkflowHumanDecisionProjection::APPROVE_CONTRACT, (new WorkflowHumanDecisionService($this->root))->availableActions(self::TASK)->actions);

        [$exit] = $this->cli(['interview', self::TASK, '--questions-file', $this->questionsFile([['question' => 'More?', 'why' => 'w', 'evidence' => ['gap:x']]]), '--by', 'agent']);
        self::assertSame(1, $exit, 'no question is added after a human waived the round');
    }

    public function testTheCommittedPolicyDecidesNotTheWorkingTree(): void
    {
        $this->commitAndPlan('required');
        // An agent switching the policy off in the working tree does not lift the gate on this Contract.
        file_put_contents($this->root . '/' . ProjectLayout::CONFIG_RELATIVE, json_encode(['contract' => ['interview' => 'off']], JSON_THROW_ON_ERROR));

        self::assertSame(ContractInterviewGate::QUESTIONS_PENDING, (new ContractInterviewGate($this->root))->evaluate($this->contract())['state']);
        [$exit] = $this->cli(['approve', self::TASK, '--revision', '1', '--by', 'lars']);
        self::assertSame(1, $exit);
    }

    public function testAnUnknownPolicyValueFailsClosed(): void
    {
        $this->commitAndPlan('sometimes');

        $evaluation = (new ContractInterviewGate($this->root))->evaluate($this->contract());
        self::assertSame('required', $evaluation['policy']);
        self::assertSame(ContractInterviewGate::QUESTIONS_PENDING, $evaluation['state']);
        self::assertStringContainsString('contract.interview must be "off" or "required"', implode("\n", $evaluation['policy_warnings']));
    }

    public function testAQuestionWithoutEvidenceIsRefusedWithoutWriting(): void
    {
        $this->commitAndPlan('required');

        [$exit, $output] = $this->cli(['interview', self::TASK, '--questions-file', $this->questionsFile([['question' => 'Why?', 'why' => 'Because.', 'evidence' => []]]), '--by', 'agent', '--format=json']);

        self::assertSame(1, $exit);
        self::assertStringContainsString('must name the evidence it rests on', $output);
        self::assertFileDoesNotExist((new ContractInterviewStore($this->root))->path(self::TASK));
    }

    public function testAnUnreadableRecordBlocksApproval(): void
    {
        $this->commitAndPlan('required');
        file_put_contents((new ContractInterviewStore($this->root))->path(self::TASK), '{"schema_version":"9"}');

        self::assertSame(ContractInterviewGate::UNREADABLE, (new ContractInterviewGate($this->root))->evaluate($this->contract())['state']);
        self::assertSame(RunPolicyEvaluation::KIND_HOST_WORK, $this->policy()->nextActionKind);
        [$exit] = $this->cli(['approve', self::TASK, '--revision', '1', '--by', 'lars']);
        self::assertSame(1, $exit);
    }

    public function testTheEvidencePackNamesDocumentedRulesAndContractGaps(): void
    {
        $this->commitAndPlan('required');

        $pack = (new ContractInterviewEvidence($this->root))->project($this->contract(), ['MEMORY.md', 'docs/adr']);

        self::assertSame('none', $pack['authority']);
        self::assertSame(['MEMORY.md'], $pack['documented_rules']['searched']);
        self::assertSame(['docs/adr'], $pack['documented_rules']['missing']);
        self::assertSame('MEMORY.md:4', $pack['documented_rules']['passages'][0]['ref']);
        self::assertContains('billing', $pack['documented_rules']['passages'][0]['matched']);
        $gaps = array_column($pack['gaps'], 'code');
        self::assertContains('no_acceptance_criteria', $gaps);
        self::assertContains('no_non_goals', $gaps);
        self::assertNotContains('scope_not_documented', $gaps, 'MEMORY.md documents the billing scope');
        self::assertArrayNotHasKey('source_rule_hints', $pack, 'itp-context is a development dependency, not a run-time owner API');
        // Recall owns the clarification recipe; Loop renders it through the typed catalog and wraps it in its envelope.
        self::assertSame('agent-recall-compiler', $pack['clarification_prompt']['owner']);
        self::assertSame('developer-interview', $pack['clarification_prompt']['recipe']);
        self::assertSame(2, $pack['clarification_prompt']['level']);
        self::assertNull($pack['clarification_prompt']['error']);
        // The real recipe from agent-recall-compiler 0.29.24, rendered through its typed catalog.
        $content = (string) $pack['clarification_prompt']['content'];
        self::assertStringContainsString('Ask at most 5 questions in one batch', $content);
        self::assertStringContainsString('Then give the developer a turn to ask back', $content);
        self::assertStringContainsString('ask no filler questions', $content);
        self::assertStringContainsString('--waive all', $pack['clarification_prompt']['envelope']);
        self::assertStringContainsString('--ask-agent', $pack['clarification_prompt']['envelope']);

        [$exit, $output] = $this->cli(['interview', self::TASK, '--format=json']);
        self::assertSame(0, $exit, $output);
        $shown = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('questions_pending', $shown['interview']['state']);
        self::assertSame('MEMORY.md:4', $shown['evidence']['documented_rules']['passages'][0]['ref']);
        self::assertSame('command_template', $shown['next_action_kind']);
    }

    public function testAnEmptyCommittedConfigFailsClosed(): void
    {
        file_put_contents($this->root . '/' . ProjectLayout::CONFIG_RELATIVE, "  \n");
        $this->commitAndPlan(null);

        $evaluation = (new ContractInterviewGate($this->root))->evaluate($this->contract());
        self::assertSame('required', $evaluation['policy'], 'an empty committed init.json is unreadable policy, not an absent one');
        self::assertSame(ContractInterviewGate::QUESTIONS_PENDING, $evaluation['state']);
        self::assertStringContainsString('invalid JSON', implode("\n", $evaluation['policy_warnings']));
    }

    public function testAnAbsoluteContextPathIsRefusedNotReadAsRelative(): void
    {
        mkdir($this->root . '/docs');
        file_put_contents($this->root . '/docs/rules.md', "Billing rule.\n");
        file_put_contents($this->root . '/' . ProjectLayout::CONFIG_RELATIVE, json_encode(['contract' => ['interview' => 'required', 'interview_context' => ['/docs/rules.md', 'C:/rules.md', 'MEMORY.md']]], JSON_THROW_ON_ERROR));
        $this->commitAndPlan(null);

        $evaluation = (new ContractInterviewGate($this->root))->evaluate($this->contract());
        self::assertSame(['MEMORY.md'], $evaluation['context']);
        self::assertCount(2, array_filter($evaluation['policy_warnings'], static fn (string $warning): bool => str_contains($warning, 'without a leading /')));
    }

    public function testAnUnreadableRecordBlocksApprovalWithoutThePolicyToo(): void
    {
        $this->commitAndPlan(null);
        [$exit, $output] = $this->cli(['interview', self::TASK, '--ask-agent', 'Is VAT included?', '--by', 'lars']);
        self::assertSame(0, $exit, $output);
        // The record now holds a developer question; corrupting it must not let approval pass that question.
        file_put_contents((new ContractInterviewStore($this->root))->path(self::TASK), '{not json');

        self::assertSame(ContractInterviewGate::UNREADABLE, (new ContractInterviewGate($this->root))->evaluate($this->contract())['state']);
        self::assertSame([WorkflowHumanDecisionProjection::REJECT_CONTRACT], (new WorkflowHumanDecisionService($this->root))->availableActions(self::TASK)->actions);
        self::assertSame(RunPolicyEvaluation::KIND_HOST_WORK, $this->policy()->nextActionKind);
        [$exit] = $this->cli(['approve', self::TASK, '--revision', '1', '--by', 'lars']);
        self::assertSame(1, $exit);
        self::assertSame(TaskContract::CANDIDATE, $this->contract()->status);
    }

    public function testARecordedWriteSurvivesABrokenRunProjection(): void
    {
        $this->commitAndPlan('required');
        $run = (new GovernedRunStore($this->root))->path(self::TASK);
        mkdir(dirname($run), 0o775, true);
        file_put_contents($run, '{broken');

        [$exit, $output] = $this->cli(['interview', self::TASK, '--questions-file', $this->questionsFile([['question' => 'Per line?', 'why' => 'Open.', 'evidence' => ['gap:x']]]), '--by', 'agent', '--format=json']);

        self::assertSame(0, $exit, $output);
        $shown = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('recorded', $shown['status'], 'the write is reported as recorded, so nobody retries it');
        self::assertSame('failed', $shown['run_projection']['status']);
        self::assertSame(RunPolicyEvaluation::KIND_HOST_WORK, $shown['next_action_kind']);
        self::assertStringContainsString('do not record it again', $shown['next_action']);
        $interview = (new ContractInterviewStore($this->root))->find(self::TASK);
        self::assertNotNull($interview);
        self::assertCount(1, $interview->questions, 'the questions were written once');

        [$exit, $output] = $this->cli(['interview', self::TASK, '--format=json']);
        self::assertSame(0, $exit, $output);
        self::assertArrayHasKey('evidence', json_decode($output, true, 512, JSON_THROW_ON_ERROR), 'the evidence pack stays readable');
        [$exit] = $this->cli(['approve', self::TASK, '--revision', '1', '--by', 'lars']);
        self::assertSame(1, $exit, 'a broken Run projection grants no approval');
    }

    public function testASkippedDocumentIsNeitherSearchedNorEvidenceOfMissingRules(): void
    {
        // Larger than the read limit, and the only document that mentions billing.
        file_put_contents($this->root . '/MEMORY.md', "Billing: per line.\n" . str_repeat("filler line\n", 30000));
        $this->commitAndPlan('required');

        $pack = (new ContractInterviewEvidence($this->root))->project($this->contract(), ['MEMORY.md']);

        self::assertSame([], $pack['documented_rules']['searched']);
        self::assertSame([['path' => 'MEMORY.md', 'reason' => 'too_large']], $pack['documented_rules']['skipped']);
        $gaps = array_column($pack['gaps'], 'code');
        self::assertContains('rule_documents_skipped', $gaps);
        self::assertNotContains('scope_not_documented', $gaps, 'an unread document may document the scope');
        self::assertNotContains('no_rule_documents', $gaps, 'the document exists; it was only not read');
    }

    public function testAnUnreadableFolderIsSkippedWithoutAbortingThePack(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root lists every directory, so an unreadable one cannot be set up.');
        }
        mkdir($this->root . '/docs/adr/locked', 0777, true);
        file_put_contents($this->root . '/docs/adr/0001-billing.md', "Billing: invoices round per line.\n");
        file_put_contents($this->root . '/docs/adr/locked/0002-billing.md', "Billing: invoices round on the total.\n");
        $this->commitAndPlan('required');
        self::assertTrue(chmod($this->root . '/docs/adr/locked', 0000));

        try {
            $pack = (new ContractInterviewEvidence($this->root))->project($this->contract(), ['docs/adr']);
        } finally {
            chmod($this->root . '/docs/adr/locked', 0755);
        }

        self::assertSame(['docs/adr/0001-billing.md'], $pack['documented_rules']['searched'], 'readable documents are still searched');
        self::assertSame([['path' => 'docs/adr/locked', 'reason' => 'unreadable']], $pack['documented_rules']['skipped']);
        self::assertContains('rule_documents_skipped', array_column($pack['gaps'], 'code'));
    }

    public function testPassagesAreBoundedWhileScanningAndKeepTheirRank(): void
    {
        $lines = ["Invoice rounding in billing: per line.\n"];
        for ($i = 0; $i < 400; ++$i) {
            $lines[] = "billing note {$i}\n";
        }
        file_put_contents($this->root . '/MEMORY.md', implode('', array_reverse($lines)));
        $this->commitAndPlan('required');

        $rules = (new ContractInterviewEvidence($this->root))->project($this->contract(), ['MEMORY.md'])['documented_rules'];

        self::assertCount(12, $rules['passages']);
        self::assertSame(401 - 12, $rules['omitted_passages']);
        self::assertSame('MEMORY.md:401', $rules['passages'][0]['ref'], 'the passage naming most terms ranks first, even when it comes last');
        self::assertSame('MEMORY.md:1', $rules['passages'][1]['ref'], 'equal passages keep document order');
    }

    public function testThePackCarriesRecordedAnswersAndNoFillerQuestionIsAccepted(): void
    {
        $this->commitAndPlan('required');
        [$exit, $output] = $this->cli(['interview', self::TASK, '--questions-file', $this->questionsFile([]), '--by', 'agent', '--format=json']);
        self::assertSame(1, $exit);
        self::assertStringContainsString('--waive all --reason <reason> --by <named-actor>', $output, 'with nothing to ask, the round ends by a human waiver');

        $this->ask([['question' => 'Per line or on the total?', 'why' => 'Open.', 'evidence' => ['MEMORY.md:4']]]);
        [$exit, $output] = $this->cli(['interview', self::TASK, '--answer', 'q1', '--text', 'Per line.', '--by', 'lars']);
        self::assertSame(0, $exit, $output);

        $pack = (new ContractInterviewEvidence($this->root))->project($this->contract(), ['MEMORY.md'], (new ContractInterviewStore($this->root))->find(self::TASK));
        self::assertSame('human_decision', $pack['recorded_interview'][0]['settled_as']);
        self::assertSame('Per line.', $pack['recorded_interview'][0]['text']);
        self::assertSame('lars', $pack['recorded_interview'][0]['by']);
        self::assertStringContainsString('A recorded human answer settles its rule', $pack['guidance']);
        self::assertStringContainsString('record no filler question', $pack['guidance']);
    }

    /** @return array{0: int, 1: string} */
    private function commitAndPlan(?string $interview): array
    {
        if ($interview !== null) {
            file_put_contents($this->root . '/' . ProjectLayout::CONFIG_RELATIVE, json_encode(['contract' => ['interview' => $interview]], JSON_THROW_ON_ERROR));
        }
        $this->git('add', '-A');
        $this->git('commit', '-qm', 'base');

        return $this->cli([
            'plan', self::TASK, '--by', 'planner', '--file', 'src/Billing/InvoiceRounding.php',
            '--goal', 'Round invoice totals in `InvoiceRounding`.', '--validation', 'php -l src/Billing/InvoiceRounding.php',
            '--base-commit', $this->git('rev-parse', 'HEAD'),
        ]);
    }

    /** @param list<array{question: string, why: string, evidence: list<string>}> $questions */
    private function ask(array $questions): void
    {
        [$exit, $output] = $this->cli(['interview', self::TASK, '--questions-file', $this->questionsFile($questions), '--by', 'agent']);
        self::assertSame(0, $exit, $output);
    }

    /** @param list<array{question: string, why: string, evidence: list<string>}> $questions */
    private function questionsFile(array $questions): string
    {
        $path = $this->root . '/.agent-loop/questions-' . bin2hex(random_bytes(3)) . '.json';
        file_put_contents($path, json_encode(['questions' => $questions], JSON_THROW_ON_ERROR));

        return $path;
    }

    private function policy(): RunPolicyEvaluation
    {
        return (new RunPolicyEvaluator())->evaluateManifest((new RunManifestProjector($this->root))->project(self::TASK));
    }

    /** @return array<string, array<string, mixed>> */
    private function manifestReferences(): array
    {
        return (new RunManifestProjector($this->root))->project(self::TASK)->references;
    }

    /** The task's current Contract revision, which every test here plans first. */
    private function contract(): TaskContract
    {
        $contract = (new TaskContractStore($this->root))->find(self::TASK);
        self::assertNotNull($contract, 'the fixture plans the Contract first');

        return $contract;
    }

    /**
     * @param list<string> $arguments
     *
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
