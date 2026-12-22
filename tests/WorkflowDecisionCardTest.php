<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowDecisionCardFactory;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionTextRenderer;
use voku\AgentLoop\Workflow\WorkflowInteractionCommand;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;

/**
 * A real host once asked for approval without the decision card because the
 * skill that describes it was not loaded (#1114). The owner now projects the
 * card itself, from owner state only, for every decision_required gate.
 *
 * @internal
 */
final class WorkflowDecisionCardTest extends TestCase
{
    private string $root;

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        // A host session language must not leak into these English assertions.
        foreach (['AGENT_LOOP_INTERACTION_DIR', 'AGENT_LOOP_HOST_SESSION_ID'] as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
        $this->root = sys_get_temp_dir() . '/agent-loop-card-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/\n");
        $git = 'git -C ' . escapeshellarg($this->root);
        exec("$git init -q && $git config user.email tests@example.test && $git config user.name Tests && $git add -A && $git commit -qm base", $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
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

    public function testContractApprovalCardComesFromOwnerStateAndClaimsNoProof(): void
    {
        $this->plan(['--file', 'src/Foo.php']);
        $card = $this->enterJson()['human_decision']['card'];

        self::assertSame('contract_approval', $card['type']);
        // #1185: the decision-first owner facts; the subject keeps its own goal unchanged.
        self::assertSame('Approve Contract DEMO-1 revision 1?', $card['question']);
        self::assertSame('Add a bar() method to Foo.', $card['goal']);
        self::assertSame($card['goal'], $card['subject']['goal']);
        self::assertSame('All work on DEMO-1: nothing is edited until a revision is approved.', $card['blocked']);
        self::assertSame(['schema_version', 'type', 'language', 'requested_language', 'title', 'question', 'goal', 'blocked', 'subject', 'why_now', 'may_change', 'out_of_scope', 'proof', 'authorizes', 'choices', 'unknown', 'proposed_outcomes'], array_keys($card));
        self::assertSame('DEMO-1', $card['subject']['task_id']);
        self::assertSame(1, $card['subject']['contract_revision']);
        self::assertSame('first_revision', $card['why_now']['kind']);
        self::assertSame(['state' => 'proposed', 'behavior_anchors' => [], 'acceptance_criteria' => []], $card['proposed_outcomes']);
        self::assertStringContainsString('Change motivation: no separately recorded rationale', implode("\n", $card['unknown']));
        self::assertSame(['src/Foo.php'], $card['may_change']);
        self::assertSame(['No other class changes.'], $card['out_of_scope']);
        self::assertSame(WorkflowDecisionCardFactory::NOT_RUN, $card['proof']['validation']['state']);
        self::assertSame(['php -l src/Foo.php'], $card['proof']['validation']['planned']);
        self::assertSame(WorkflowDecisionCardFactory::NOT_RUN, $card['proof']['review']['state']);
        self::assertSame(['approve', 'request_changes', 'pause', 'reject', 'abandon'], array_column($card['choices'], 'id'));
        self::assertSame('agent-loop workflow approve DEMO-1 --revision 1 --by <named-actor>' . ApprovalCommandDigest::suffix($this->root, 'DEMO-1'), $card['choices'][0]['command']);
        self::assertSame('Work may begin within the described scope. The review profile is standard (independent correctness and blindspot reviews; surgical has one fresh review) unless another is selected with `agent-loop workflow execution-profile` before the first enter.', $card['choices'][0]['effect']);
        self::assertSame('agent-loop workflow request-changes DEMO-1 --revision 1 --by <actor> --reason <reason>', $card['choices'][1]['command']);
        self::assertNotSame([], $card['unknown']);
        self::assertStringNotContainsString('passed', (string) json_encode($card['proof']));
    }

    public function testDeclaredOutcomesAppearBeforeScopeInBothLanguages(): void
    {
        $anchor = 'Today: no bar method. Proposed: a public bar method.';
        $criterion = 'Foo::bar returns a string.';
        $text = $this->plan(['--file', 'src/Foo.php', '--behavior-anchor', $anchor, '--acceptance', $criterion, '--details']);
        $card = $this->enterJson()['human_decision']['card'];
        self::assertSame([
            'state' => 'proposed',
            'behavior_anchors' => [$anchor],
            'acceptance_criteria' => [$criterion],
        ], $card['proposed_outcomes']);
        self::assertSame('not_run', $card['proof']['validation']['state']);
        self::assertStringContainsString('Current behavior: no independently recorded baseline observation', implode("\n", $card['unknown']));
        $expected = "Proposed outcomes (not verified):\nDeclared behavior anchors:\n  - $anchor\nAcceptance criteria:\n  - $criterion\nMay change:";
        self::assertStringContainsString($expected, $text);
        // The brief states the criterion once; the card that --details adds states anchor and criterion once.
        [$briefText, $cardText] = explode('Decision required:', $text, 2);
        self::assertSame(1, substr_count($briefText, 'Acceptance criteria: ' . $criterion));
        self::assertSame(1, substr_count($cardText, $anchor));
        self::assertSame(1, substr_count($cardText, $criterion));

        putenv('AGENT_LOOP_INTERACTION_DIR=' . $this->root . '/interaction');
        putenv('AGENT_LOOP_HOST_SESSION_ID=sess-de');
        ob_start();
        (new WorkflowInteractionCommand())->run(['sess-de', 'collaborative']);
        (new WorkflowInteractionCommand())->run(['sess-de', '--language=de-DE']);
        ob_end_clean();
        $localized = $this->enterJson()['human_decision']['card'];
        self::assertSame('de', $localized['language']);
        self::assertSame($card['proposed_outcomes'], $localized['proposed_outcomes']);
        self::assertSame($card['choices'][0]['command'], $localized['choices'][0]['command']);
        self::assertStringContainsString('Änderungsmotivation:', implode("\n", $localized['unknown']));
        ob_start();
        (new HostFrontDoorCommand($this->root))->run('enter', ['DEMO-1', '--details']);
        $german = (string) ob_get_clean();
        self::assertStringContainsString("Vorgeschlagene Ergebnisse (nicht nachgewiesen):\nDeklarierte Verhaltensanker:\n  - $anchor\nAbnahmekriterien:\n  - $criterion\nDarf ändern:", $german);
        // With --details the brief comes first and states the criterion once; the card follows and states both once.
        $decisionText = explode("\nContext:\n", $german, 2)[0];
        self::assertStringContainsString('Entscheidung erforderlich:', $decisionText);
        $cardText = substr($decisionText, (int) strpos($decisionText, 'Entscheidung erforderlich:'));
        self::assertSame(1, substr_count($cardText, $anchor));
        self::assertSame(1, substr_count($cardText, $criterion));
    }

    public function testSupersededRevisionCardNamesTheMechanicalChange(): void
    {
        $this->plan(['--file', 'src/Foo.php']);
        $this->plan(['--supersede', '--file', 'src/Foo.php', '--file', 'src/Bar.php']);
        $card = $this->enterJson()['human_decision']['card'];

        self::assertSame('supersedes_draft', $card['why_now']['kind']);
        self::assertSame(['Scope: + src/Bar.php'], $card['why_now']['changes']);
        self::assertSame(2, $card['subject']['contract_revision']);
    }

    public function testInheritedBaseCommitIsShownNextToHeadInBothLanguages(): void
    {
        $git = 'git -C ' . escapeshellarg($this->root);
        $base = trim((string) shell_exec("$git rev-parse HEAD"));
        $first = $this->plan(['--file', 'src/Foo.php', '--details']);
        self::assertStringContainsString("\nBase commit: $base\nWhy now: ", $first);
        self::assertStringNotContainsString('HEAD is', $first);

        file_put_contents($this->root . '/README.md', "later\n");
        exec("$git add README.md && $git commit -qm later", $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
        $head = trim((string) shell_exec("$git rev-parse HEAD"));
        self::assertNotSame($base, $head);

        $this->plan(['--supersede', '--file', 'src/Foo.php', '--file', 'src/Bar.php']);
        $decision = $this->enterJson()['human_decision'];
        $card = $decision['card'];
        self::assertSame($base, $card['subject']['base_commit']);
        self::assertSame($head, $card['subject']['head_commit']);
        self::assertSame($base, $decision['subject']['base_commit']);
        // The inherited base is no revision change (#1279), so only the base line names it.
        self::assertSame(['Scope: + src/Bar.php'], $card['why_now']['changes']);
        self::assertSame('agent-loop workflow approve DEMO-1 --revision 2 --by <named-actor>' . ApprovalCommandDigest::suffix($this->root, 'DEMO-1'), $card['choices'][0]['command']);
        self::assertSame('What approval authorizes: work only within the Contract scope. It does not approve the implementation, validation results, or Learning.', $card['authorizes']);

        ob_start();
        (new HostFrontDoorCommand($this->root))->run('enter', ['DEMO-1', '--details']);
        $text = (string) ob_get_clean();
        self::assertStringContainsString("\nBase commit: $base (HEAD is $head; exported validation starts from the base commit)\nWhy now: ", $text);
        self::assertSame(1, substr_count($text, 'Base commit: ' . $base . ' ('));

        putenv('AGENT_LOOP_INTERACTION_DIR=' . $this->root . '/interaction');
        putenv('AGENT_LOOP_HOST_SESSION_ID=sess-de');
        ob_start();
        (new WorkflowInteractionCommand())->run(['sess-de', 'collaborative']);
        (new WorkflowInteractionCommand())->run(['sess-de', '--language=de-DE']);
        (new HostFrontDoorCommand($this->root))->run('enter', ['DEMO-1', '--details']);
        $german = (string) ob_get_clean();
        self::assertStringContainsString("\nBasis-Commit: $base (HEAD ist $head; die exportierte Validierung geht vom Basis-Commit aus)\nWarum jetzt: ", $german);
        self::assertStringContainsString('agent-loop workflow approve DEMO-1 --revision 2 --by <named-actor>', $german);
    }

    public function testRevisedCardShowsExactDeclarationsAndSelfAssertedAttributionForHumanClarification(): void
    {
        // Frozen voku/AmysEcho NG-55 at 88a1b280: the note and criterion are
        // taken verbatim from the approved revision-2 Contract artifact.
        $criterion = 'While listening, the camera stops and the view closes after RECOGNISE_IDLE_MS without a hand seen; a hand seen restarts the wait';
        $this->plan([
            '--file', 'src/Foo.php',
            '--acceptance', $criterion,
        ]);
        (new TaskContractStore($this->root))->approve('DEMO-1', 'Lars Moelleken', 1);

        $ownerNote = "Lars Moelleken (owner decisions in session, 2026-11-25: tiles stay on idle, board's voice lines)";
        $this->plan([
            '--supersede',
            '--file', 'src/Foo.php',
            '--acceptance', $criterion,
            '--by', $ownerNote,
        ]);

        $card = $this->enterJson()['human_decision']['card'];
        $outcomes = $card['proposed_outcomes'];

        self::assertSame([
            'revision' => 1,
            'recorded_as_approved' => true,
            'behavior_anchors' => [],
            'acceptance_criteria' => [$criterion],
        ], $outcomes['previous_contract_declaration']);
        self::assertSame([], $outcomes['behavior_anchors']);
        self::assertSame([$criterion], $outcomes['acceptance_criteria']);
        self::assertTrue($outcomes['criteria_unchanged_since_previous_revision']);
        self::assertSame('host_must_assess', $outcomes['owner_note_review']['state']);
        self::assertSame('not_performed', $outcomes['owner_note_review']['conflict_detection']);
        self::assertContains([
            'revision' => 2,
            'source' => 'planned_by',
            'value' => $ownerNote,
            'status' => 'self_asserted',
        ], $card['subject']['owner_attributions']);
        self::assertSame(['approve', 'request_changes', 'pause', 'reject', 'abandon'], array_column($card['choices'], 'id'));

        $text = $this->plan([
            '--supersede',
            '--file', 'src/Foo.php',
            '--acceptance', $criterion,
            '--by', $ownerNote,
            '--details',
        ]);
        self::assertStringContainsString('Previous acceptance criteria:', $text);
        self::assertStringContainsString('Acceptance criteria unchanged since revision 1: yes', $text);
        self::assertStringContainsString($criterion, $text);
        self::assertStringContainsString('Contract attribution text (self-asserted; identity and intent are not authenticated):', $text);
        self::assertStringContainsString($ownerNote, $text);
        self::assertStringContainsString('pause before approval and ask what behavior is intended', $text);
        self::assertStringContainsString('record it in a revised Contract before approval', $text);
    }

    public function testTextOutputPrintsTheCardBeforeTheContractDetails(): void
    {
        $this->plan(['--file', 'src/Foo.php']);
        ob_start();
        (new HostFrontDoorCommand($this->root))->run('enter', ['DEMO-1']);
        $short = (string) ob_get_clean();
        self::assertStringContainsString("\nDecision: Approve Contract DEMO-1 revision 1?\n", $short);
        foreach (['Decision required: Contract approval', 'Available choices:', 'Contract details:'] as $detail) {
            self::assertStringNotContainsString($detail, $short, 'the default text is the brief; the card needs --details');
        }

        ob_start();
        (new HostFrontDoorCommand($this->root))->run('enter', ['DEMO-1', '--details']);
        $text = (string) ob_get_clean();

        $brief = strpos($text, "\nDecision: Approve Contract DEMO-1 revision 1?\n");
        $card = strpos($text, 'Decision required: Contract approval');
        self::assertNotFalse($brief);
        self::assertLessThan($card, $brief, 'the brief stays first; the card follows it');
        $proof = strpos($text, 'Proof:', (int) $card);
        $choices = strpos($text, 'Available choices:');
        $details = strpos($text, 'Contract details:');
        self::assertNotFalse($card);
        self::assertNotFalse($proof);
        self::assertNotFalse($choices);
        self::assertNotFalse($details);
        self::assertLessThan($proof, $card);
        self::assertLessThan($choices, $proof);
        self::assertLessThan($details, $choices);
        self::assertStringContainsString('What approval authorizes', $text);
        self::assertStringContainsString('Work may begin within the described scope.', $text);
    }

    public function testEveryOtherDecisionTypeGetsACardWithoutInventedProof(): void
    {
        $this->plan(['--file', 'src/Foo.php']);
        $factory = WorkflowDecisionCardFactory::forRoot($this->root);
        $subjects = [
            'review_acknowledgement' => ['report_status' => 'ok', 'findings' => []],
            'learning_disposition' => ['allowed_dispositions' => ['findings_recorded', 'follow_up_required'], 'review_observations' => ['Budget 0 admits a target.']],
            'risk_acceptance' => ['blockers' => [['code' => 'x', 'owner' => 'agent-loop', 'message' => 'Validation is stale.']]],
            'contract_supersession' => ['reason' => null, 'scope' => ['src/Foo.php'], 'blockers' => []],
            'human_authority' => ['blockers' => []],
        ];
        foreach ($subjects as $type => $subject) {
            $card = $factory->forDecision($type, 'DEMO-1', 'agent-loop do-something DEMO-1', $subject)->toArray();
            self::assertSame($type, $card['type']);
            self::assertArrayNotHasKey('proposed_outcomes', $card);
            self::assertNotSame('', $card['why_now']['summary'], $type);
            self::assertNotSame([], $card['choices'], $type);
            self::assertNotSame('passed', $card['proof']['validation']['state'], $type);
            // Only a Contract approval names the Contract base commit.
            $text = (new WorkflowHumanDecisionTextRenderer($this->root))->renderCard($factory->forDecision($type, 'DEMO-1', 'agent-loop do-something DEMO-1', $subject), MessageCatalog::forLanguage('en'));
            self::assertStringNotContainsString('Base commit:', $text, $type);
        }

        // The gate action here is prose from another owner; it is never offered as a command.
        $gate = 'revise the approved Contract, then run agent-loop workflow plan DEMO-1 --supersede';
        $learning = $factory->forDecision('learning_disposition', 'DEMO-1', $gate, $subjects['learning_disposition'])->toArray();
        self::assertSame(['findings_recorded', 'follow_up_required', 'gate_action'], array_column($learning['choices'], 'id'));
        self::assertSame('agent-loop finish DEMO-1 --learning findings_recorded --by <actor> --finding <finding-id>', $learning['choices'][0]['command']);
        self::assertSame('agent-loop finish DEMO-1 --by <actor> --follow-up-ref <follow-up-ref>', $learning['choices'][1]['command']);
        self::assertNull($learning['choices'][2]['command']);
        self::assertNotSame([], $learning['unknown']);
        self::assertSame(['Budget 0 admits a target.'], $learning['why_now']['changes']);

        // #1556: with review observations a reasoned no_durable_learning stays allowed; its command requires the reason.
        $reasoned = $factory->forDecision('learning_disposition', 'DEMO-1', $gate, ['allowed_dispositions' => ['no_durable_learning', 'findings_recorded', 'follow_up_required'], 'review_observations' => ['Budget 0 admits a target.']])->toArray();
        self::assertSame(['no_durable_learning', 'findings_recorded', 'follow_up_required', 'gate_action'], array_column($reasoned['choices'], 'id'));
        self::assertSame('agent-loop finish DEMO-1 --learning no_durable_learning --by <actor> --learning-reason <why-the-review-observations-need-no-durable-learning>', $reasoned['choices'][0]['command']);

        $review = $factory->forDecision('review_acknowledgement', 'DEMO-1', $gate, ['review_sha256' => 'sha256:' . str_repeat('a', 64), 'report_status' => 'ok', 'findings' => []])->toArray();
        self::assertSame('agent-loop finish DEMO-1 --reviewed-report-sha256 sha256:' . str_repeat('a', 64) . ' --by <actor>', $review['choices'][0]['command']);
        self::assertSame('agent-loop workflow review DEMO-1', $review['choices'][1]['command']);

        $risk = $factory->forDecision('risk_acceptance', 'DEMO-1', 'agent-loop workflow close DEMO-1 --accept-risk', $subjects['risk_acceptance'])->toArray();
        self::assertSame(['Validation is stale.'], $risk['why_now']['changes']);

        $supersession = $factory->forDecision('contract_supersession', 'DEMO-1', 'agent-loop workflow plan DEMO-1 --supersede', $subjects['contract_supersession'])->toArray();
        self::assertNotSame([], $supersession['unknown'], 'A missing owner reason is reported as unknown.');
    }

    /** GH-1241: the rejection card offers the exact Contract retirement until it is recorded. */
    public function testRejectionCardOffersTheExactRetirementCommandOnlyWhileRetirable(): void
    {
        $this->plan(['--file', 'src/Foo.php']);
        $factory = WorkflowDecisionCardFactory::forRoot($this->root);
        $subject = ['rejected_revision' => 3, 'rejected_by' => 'Lars', 'rejection_reason' => 'No.', 'contract_retirable' => true, 'governed_run_retirable' => false];

        $card = $factory->forDecision('contract_rejection', 'DEMO-1', 'gate', $subject)->toArray();
        $choices = array_column($card['choices'], 'command', 'id');
        self::assertSame(['replan', 'keep_blocked', 'retire'], array_keys($choices));
        self::assertSame('agent-loop workflow retire DEMO-1 --revision 3 --status abandoned --reason <reason> --by <named-human>', $choices['retire']);
        $descriptions = array_column($card['choices'], 'effect', 'id');
        self::assertStringNotContainsString('Run', (string) $descriptions['retire']);

        $withRun = $factory->forDecision('contract_rejection', 'DEMO-1', 'gate', ['governed_run_retirable' => true] + $subject)->toArray();
        self::assertStringContainsString('open governed Run is retired too', (string) array_column($withRun['choices'], 'effect', 'id')['retire']);

        $retired = $factory->forDecision('contract_rejection', 'DEMO-1', 'gate', ['contract_retirable' => false] + $subject)->toArray();
        self::assertSame(['replan', 'keep_blocked'], array_column($retired['choices'], 'id'));
    }

    public function testAnUnreadableRunDoesNotBreakPlanningOrTheCard(): void
    {
        $this->plan(['--file', 'src/Foo.php']);
        mkdir($this->root . '/.agent-loop/runs/DEMO-1', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/runs/DEMO-1/run.json', '{"schema_version":"0.1"}');

        $text = $this->plan(['--supersede', '--file', 'src/Foo.php', '--file', 'src/Bar.php', '--details']);
        self::assertStringContainsString('Validation: not_run', $text);
        self::assertStringContainsString('Decision required: Contract approval', $text);
        self::assertStringContainsString("\nDecision: Approve Contract DEMO-1 revision 3?\n", $this->plan(['--supersede', '--file', 'src/Foo.php']), 'the default text is the brief');
    }

    public function testCardReportsTheLanguageItIsWrittenInNotOnlyTheRequestedOne(): void
    {
        $this->plan(['--file', 'src/Foo.php']);
        putenv('AGENT_LOOP_INTERACTION_DIR=' . $this->root . '/interaction');
        putenv('AGENT_LOOP_HOST_SESSION_ID=sess-fr');
        ob_start();
        (new WorkflowInteractionCommand())->run(['sess-fr', 'collaborative']);
        (new WorkflowInteractionCommand())->run(['sess-fr', '--language=fr-FR']);
        ob_end_clean();

        $card = $this->enterJson()['human_decision']['card'];

        self::assertSame('en', $card['language']);
        self::assertSame('fr-fr', $card['requested_language']);
        self::assertSame('Decision required: Contract approval', $card['title']);
        self::assertStringContainsString('fr-fr was requested', implode("\n", $card['unknown']));
    }

    /** @param list<string> $arguments */
    private function plan(array $arguments): string
    {
        ob_start();
        $exit = (new WorkflowPlanCommand($this->root))->run([
            'DEMO-1', '--by', 'lars', ...$arguments,
            '--goal', 'Add a bar() method to Foo.',
            '--non-goal', 'No other class changes.',
            '--validation', 'php -l src/Foo.php',
        ]);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);

        return $output;
    }

    /** @return array<string, mixed> */
    private function enterJson(): array
    {
        ob_start();
        (new HostFrontDoorApplication($this->root))->run('enter', ['DEMO-1', '--details', '--format=json']);
        $decoded = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
