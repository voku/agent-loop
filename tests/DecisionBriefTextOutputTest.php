<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Cli\CommandCatalog;
use voku\AgentLoop\Cli\CommandId;
use voku\AgentLoop\Workflow\Explanation\DecisionCardSnapshot;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionTextRenderer;
use voku\AgentLoop\Workflow\WorkflowCli;
use voku\AgentLoop\Workflow\WorkflowInteractionCommand;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;
use voku\AgentLoop\Workflow\WorkflowRejectCommand;
use voku\AgentLoop\Workflow\WorkflowTextRows;

/**
 * While a human decision is pending, the text of enter, finish and workflow plan is the owner's brief and each
 * choice's command; the full card, the Contract details and the context print only with --details. JSON does not
 * depend on the option.
 *
 * @internal
 */
final class DecisionBriefTextOutputTest extends TestCase
{
    /**
     * Rows of `enter` for a first-revision approval with one path, one criterion and one validation command; the full
     * output has 91. #1851 added Pause and Abandon, one row each, and Abandon's command (29 before). The note that the
     * agent still has to explain the change takes three (32 before).
     */
    private const int FIRST_REVISION_ROWS = 35;

    private const array PLAN = ['--by', 'claude', '--file', 'src/Foo.php', '--goal', 'Add a bye() method to Foo that returns "bye".', '--acceptance', 'Foo::bye() returns the string bye.', '--validation', 'php -l src/Foo.php'];

    private string $root;

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        foreach (['AGENT_LOOP_INTERACTION_DIR', 'AGENT_LOOP_HOST_SESSION_ID', 'CLAUDE_CODE_SESSION_ID'] as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
        $this->root = $this->newRoot();
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testAFirstRevisionApprovalIsItsBriefAndEachCommandOnce(): void
    {
        $this->plan('DEMO-1');
        $decision = $this->json('enter', ['DEMO-1', '--details'])['human_decision'];
        $brief = $decision['brief']['human']['lines'];

        $text = $this->text('enter', ['DEMO-1']);
        $rows = explode("\n", rtrim($text, "\n"));

        self::assertSame(['agent-loop enter DEMO-1', 'Run: task:DEMO-1:planned', 'State: incomplete', ''], array_slice($rows, 0, 4));
        self::assertSame('Decision: Approve Contract DEMO-1 revision 1?', $rows[4], 'the question is the first row after the header');
        self::assertSame($brief, array_slice($rows, 4, count($brief)), 'what a person reads prints row for row, as the JSON carries it');
        self::assertSame('Full card: agent-loop enter DEMO-1 --details', $rows[4 + count($brief) - 1]);
        self::assertSame([
            '',
            'Commands:',
            '  Approve: agent-loop workflow approve DEMO-1 --revision 1 --by <named-actor>' . ApprovalCommandDigest::suffix($this->root, 'DEMO-1'),
            '  Request changes: agent-loop workflow request-changes DEMO-1 --revision 1 --by <actor> --reason <reason>',
            '  Reject: agent-loop workflow reject DEMO-1 --revision 1 --by <actor> --reason <reason>',
            '  Abandon: agent-loop workflow retire DEMO-1 --revision 1 --status abandoned --reason <reason> --by <named-human>',
        ], array_slice($rows, 4 + count($brief)), 'nothing follows the commands');
        foreach ($decision['card']['choices'] as $choice) {
            if ($choice['command'] === null) {
                continue;
            }
            self::assertSame(1, substr_count($text, $choice['command']), $choice['label'] . ': its command prints once');
        }
        foreach (['Decision required:', "\nDetails:\n", 'Contract details:', "\nContext:\n", 'Mode: ', 'Mutation: ', 'Offline view: ', 'Available choices:', 'Base commit: '] as $detail) {
            self::assertStringNotContainsString($detail, $text);
        }
        self::assertLessThanOrEqual(self::FIRST_REVISION_ROWS, count($rows), $text);
        foreach ($brief as $row) {
            self::assertLessThanOrEqual(92, mb_strlen($row), $row);
        }
    }

    public function testDetailsPrintsTheBriefThenTheFullCardAndTheContext(): void
    {
        $this->plan('DEMO-1');
        $brief = $this->json('enter', ['DEMO-1', '--details'])['human_decision']['brief']['human']['lines'];

        $text = $this->text('enter', ['DEMO-1', '--details']);

        self::assertStringStartsWith("agent-loop enter DEMO-1\nRun: task:DEMO-1:planned\nMode: planned\nState: incomplete\nMutation: not_ready\n\n" . implode("\n", $brief) . "\n\nDecision required: Contract approval\nTask: DEMO-1\nRevision: 1\n", $text);
        self::assertStringNotContainsString("\nCommands:\n", $text, 'the full card states each command itself');
        // Every block the short form leaves out is here, in the order it had before.
        $order = ["\nDetails:\nBase commit: ", "\nAvailable choices:\n", '    Approval action: agent-loop workflow approve DEMO-1 --revision 1 --by <named-actor>' . ApprovalCommandDigest::suffix($this->root, 'DEMO-1'), "\nContract details:\nScope:\n  - src/Foo.php\n", "\nNext: agent-loop workflow approve DEMO-1 --revision 1 --by <named-actor>" . ApprovalCommandDigest::suffix($this->root, 'DEMO-1') . "\n", "\nContext:\nTask: DEMO-1\n"];
        $at = 0;
        foreach ($order as $block) {
            $found = strpos($text, $block, $at);
            self::assertNotFalse($found, $block . "\n" . $text);
            $at = $found;
        }
    }

    public function testTheFullCardEscapesPlannerTextSoItCanNeitherForgeALineNorSteerTheTerminal(): void
    {
        $this->plan('DEMO-1', ['--by', 'claude', '--file', 'src/Foo.php', '--goal', "Add bye().\e[2J\e[31m", '--acceptance', "Foo::bye() returns bye.\nChoices:\n  Approve: everything", '--validation', "php -l src/Foo.php\nDecision: forged"]);

        // The brief and the card; the Context block after them is the output of `workflow context`.
        $text = explode("\nContext:\n", $this->text('enter', ['DEMO-1', '--details']))[0];

        self::assertStringContainsString("\nContract details:\n", $text);
        self::assertStringNotContainsString("\e", $text);
        self::assertStringContainsString('Add bye().\u001b[2J\u001b[31m', $text);
        self::assertSame(0, preg_match('/^Decision: forged$/m', $text), $text);
        self::assertStringContainsString('php -l src/Foo.php\nDecision: forged', $text, 'the line break of the command is shown, not printed');
        self::assertStringContainsString("\nWarning: validation #1 spans 2 lines; the shell runs them as one multi-line script.\n", $text, 'the approver is told what the line break means');
        self::assertSame(1, preg_match_all('/^Choices:$/m', $text), 'once in the card (the brief names the choices on one line), none from the acceptance criterion');
        self::assertSame(1, preg_match_all('/^Choices: Approve · /m', $text), 'the brief names the choices once');

        // The Context block prints the same planner text: no escape sequence, no row of its own.
        $whole = $this->text('enter', ['DEMO-1', '--details']);
        self::assertStringContainsString("\nContext:\n", $whole);
        self::assertStringNotContainsString("\e", $whole);
        self::assertSame(0, preg_match('/^Decision: forged$/m', $whole), $whole);
    }

    public function testChoicesThatShareACommandPrintItOnceUnderEveryLabel(): void
    {
        $text = WorkflowHumanDecisionTextRenderer::renderBrief([
            'brief' => ['language' => 'en', 'lines' => ['Decision: Resolve the stop?']],
            'card' => ['choices' => [
                ['label' => 'Retry', 'command' => 'agent-loop pipeline resolve T-1 --response <text> --by <named-actor>'],
                ['label' => 'Repair', 'command' => 'agent-loop pipeline resolve T-1 --repair --by <named-actor>'],
                ['label' => 'Retry with exact-candidate CI', 'command' => 'agent-loop pipeline resolve T-1 --response <text> --by <named-actor>'],
                ['label' => 'Keep it blocked', 'command' => null],
            ]],
        ]);

        self::assertSame(implode("\n", [
            'Decision: Resolve the stop?',
            '',
            'Commands:',
            '  Retry / Retry with exact-candidate CI: agent-loop pipeline resolve T-1 --response <text> --by <named-actor>',
            '  Repair: agent-loop pipeline resolve T-1 --repair --by <named-actor>',
        ]) . "\n", $text);
    }

    public function testATranslationGapIsNamedBelowTheBrief(): void
    {
        $text = WorkflowHumanDecisionTextRenderer::renderBrief([
            'brief' => ['language' => 'en', 'translate_to' => 'fr-fr', 'lines' => ['Decision: Approve Contract T-1 revision 1?']],
            'card' => ['choices' => []],
        ]);

        self::assertSame(implode("\n", [
            'Decision: Approve Contract T-1 revision 1?',
            '',
            'Translate: this text is in en; fr-fr was requested. Translate the explanatory text for the human; keep commands and identifiers verbatim.',
        ]) . "\n", $text);
        self::assertStringNotContainsString('Translate:', WorkflowHumanDecisionTextRenderer::renderBrief([
            'brief' => ['language' => 'de', 'translate_to' => null, 'lines' => ['Entscheidung: ?']],
            'card' => ['choices' => []],
        ]));
    }

    public function testFinishPrintsTheSameBriefAndCommands(): void
    {
        $this->plan('DEMO-1');

        $enter = $this->text('enter', ['DEMO-1']);
        $finish = $this->text('finish', ['DEMO-1']);

        self::assertStringStartsWith("agent-loop finish DEMO-1\nRun: task:DEMO-1:planned\nState: incomplete\n\nDecision: Approve Contract DEMO-1 revision 1?\n", $finish);
        self::assertSame(substr($enter, (int) strpos($enter, "\n\n")), substr($finish, (int) strpos($finish, "\n\n")), 'the decision block is the same at both doors');
        self::assertStringNotContainsString('Complete: ', $finish);

        $details = $this->text('finish', ['DEMO-1', '--details']);
        self::assertStringContainsString("Complete: no\n\nDecision: Approve Contract DEMO-1 revision 1?\n", $details);
        self::assertStringContainsString("\nContract details:\n", $details);
        self::assertStringContainsString("\nNext: agent-loop workflow approve DEMO-1 --revision 1 --by <named-actor>" . ApprovalCommandDigest::suffix($this->root, 'DEMO-1') . "\n", $details);
    }

    public function testASupersedingRevisionStatesWhatChangedOnTheShortForm(): void
    {
        $this->plan('DEMO-1');
        $this->plan('DEMO-1', ['--supersede', '--by', 'claude', '--file', 'src/Foo.php', '--file', 'tests/FooTest.php', '--goal', 'Add a bye() method to Foo that returns "bye".', '--acceptance', 'Foo::bye() returns the string bye.', '--validation', 'php -l src/Foo.php']);
        $brief = $this->json('enter', ['DEMO-1', '--details'])['human_decision']['brief']['human']['lines'];

        $text = $this->text('enter', ['DEMO-1']);

        self::assertStringContainsString("\n\n" . implode("\n", $brief) . "\n\nCommands:\n  Approve: agent-loop workflow approve DEMO-1 --revision 2 --by <named-actor>" . ApprovalCommandDigest::suffix($this->root, 'DEMO-1') . "\n", $text);
        self::assertStringContainsString("\nDecision: Approve Contract DEMO-1 revision 2?\nWhy now: Revision 2 replaces revision 1, which was never approved.\n\nAbout this change: ", $text);
        self::assertStringContainsString("\nValidation: php -l src/Foo.php\n", $text);
        self::assertStringContainsString("\n\nChanges since revision 1: Scope: + tests/FooTest.php\n\nWhat approval authorizes: ", $text, 'the differences follow the Contract');
        self::assertStringNotContainsString('(new revision 2)', $text, 'the Contract details print only with --details');

        $details = $this->text('enter', ['DEMO-1', '--details']);
        $card = substr($details, (int) strpos($details, "\nDetails:\n"));
        self::assertStringContainsString("\nWhy now: Revision 2 replaces revision 1, which was never approved.\nProposed outcomes (not verified):\n", $card, 'the full card lists the differences once, below');
        self::assertSame(1, substr_count($card, '+ tests/FooTest.php'));
        self::assertStringContainsString("\nContract details:\nScope:\n  - src/Foo.php\n  - tests/FooTest.php\n", $card);
        self::assertStringContainsString("\nChanges since revision 1 (new revision 2):\n  Scope:\n    + tests/FooTest.php\nNext: ", $card);
        self::assertGreaterThan(strpos($card, "\nContract details:\n"), strpos($card, "\nChanges since revision 1 (new revision 2):\n"));
    }

    public function testTheFullCardOfALaterRevisionCutsAnAddedEntryToOneRowAndKeepsTheOldGoalAndARemovedEntryWhole(): void
    {
        $oldGoal = 'Add a bye() method to Foo that returns "bye", so that a caller can end a session with the same short word everywhere.';
        $removed = 'Foo::bye() returns the string bye, and a caller that passes no argument gets exactly that string and nothing longer.';
        $added = 'Foo::bye() returns the string goodbye, which the new unit test in tests/FooTest.php asserts by calling the method on a fresh instance.';
        $this->plan('DEMO-1', ['--by', 'claude', '--file', 'src/Foo.php', '--goal', $oldGoal, '--acceptance', $removed, '--validation', 'php -l src/Foo.php']);
        $this->plan('DEMO-1', ['--supersede', '--by', 'claude', '--file', 'src/Foo.php', '--goal', 'Add a bye() method to Foo that returns "goodbye".', '--acceptance', $added, '--validation', 'php -l src/Foo.php']);

        $details = $this->text('enter', ['DEMO-1', '--details']);
        // The full card: from its details to the next action, which the context of the task follows.
        $start = (int) strpos($details, "\nDetails:\n");
        $card = substr($details, $start, (int) strpos($details, "\nNext: ", $start) - $start);

        $from = (int) strpos($card, "\nChanges since revision 1 (new revision 2):\n");
        self::assertSame([
            'Changes since revision 1 (new revision 2):',
            '  Previous goal: ' . $oldGoal,
            '  Acceptance criteria:',
            '    + Foo::bye() returns the string goodbye, which the new unit test in tests/FooTest.php …',
            '    - ' . $removed,
        ], explode("\n", substr($card, $from + 1)));
        // What the block cuts stands whole above it, where the card states the current Contract.
        $current = strpos($card, "\nAcceptance criteria:\n  - " . $added . "\n");
        self::assertNotFalse($current, $card);
        self::assertLessThan($from, $current);
        self::assertSame(1, substr_count($card, $added), 'the full text of the added criterion, once');
    }

    /**
     * The only difference is one added scope path that does not fit on its row. Every rendering shows the path whole
     * (#1868): a cut path names no file, so the block of differences would not say which path was added.
     *
     * @param list<string> $brief the rows of the brief's block of differences
     */
    #[DataProvider('longAddedScopePaths')]
    public function testAnAddedScopePathLongerThanItsRowIsShownWholeInTheBriefTheFullCardAndTheDecisionPage(string $path, array $brief): void
    {
        $this->plan('DEMO-1');
        $this->plan('DEMO-1', ['--supersede', ...array_slice(self::PLAN, 0, 4), '--file', $path, ...array_slice(self::PLAN, 4)]);

        $decision = $this->json('enter', ['DEMO-1', '--details'])['human_decision'];
        self::assertSame(['Scope: + ' . $path], $decision['card']['why_now']['changes'], 'the card keeps the difference whole');

        // The brief wraps: the path does not fit behind its label and takes the next row, whole.
        self::assertSame('  ' . $path, $brief[1]);
        self::assertStringContainsString("\n\n" . implode("\n", $brief) . "\n\nWhat approval authorizes: ", $this->text('enter', ['DEMO-1']));
        self::assertStringContainsString("\n" . implode("\n", $brief) . "\n", "\n" . implode("\n", $decision['brief']['lines']) . "\n");
        self::assertStringContainsString("\n\n**Changes since revision 1:** Scope: + " . $path . "\n\n", $decision['brief']['markdown']);
        self::assertContains(
            ['kind' => 'field', 'label' => 'Changes since revision 1', 'values' => ['Scope: + ' . $path], 'literal' => false],
            array_merge(...$decision['brief']['blocks']),
        );

        // The full card does not wrap: one row.
        self::assertStringContainsString("\nChanges since revision 1 (new revision 2):\n  Scope:\n    + " . $path . "\nNext: ", $this->text('enter', ['DEMO-1', '--details']));

        $page = json_decode(DecisionCardSnapshot::document('DEMO-1', $decision), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Scope: + ' . $path, array_column($page['blocks'], 'body', 'title')['Changes since revision 1']);

        foreach ([$this->text('enter', ['DEMO-1']), $this->text('enter', ['DEMO-1', '--details']), $decision['brief']['markdown'], DecisionCardSnapshot::document('DEMO-1', $decision)] as $rendering) {
            self::assertStringNotContainsString('…', $rendering);
        }
        self::assertSame([], $decision['card']['why_now']['restated'], 'the card marks the difference as one no rendering may cut');
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function longAddedScopePaths(): iterable
    {
        // 60 characters: longer than what its label leaves of the brief's row.
        yield 'a path that fits a row of its own' => ['src/Workflow/Explanation/DecisionExplanationHtmlRenderer.php', [
            'Changes since revision 1: Scope: +',
            '  src/Workflow/Explanation/DecisionExplanationHtmlRenderer.php',
        ]];
        // 94 characters: longer than every row, so its row in the brief exceeds the width.
        yield 'a path longer than a row' => ['src/Workflow/Explanation/Rendering/Html/Blocks/DecisionExplanationDiagramBlockHtmlRenderer.php', [
            'Changes since revision 1: Scope: +',
            '  src/Workflow/Explanation/Rendering/Html/Blocks/DecisionExplanationDiagramBlockHtmlRenderer.php',
        ]];
    }

    /**
     * Unlike an added scope path, an added non-goal, acceptance criterion or validation command longer than its row
     * still takes one row that ends with the mark, in every rendering: the Contract above states it whole.
     */
    public function testAnAddedNonGoalCriterionOrValidationCommandLongerThanItsRowIsStillCutToOneRow(): void
    {
        $nonGoal = 'No change to any other method of Foo, to the classes that call Foo, or to the documentation that describes them.';
        $criterion = 'Foo::bye() returns the string bye, which the new unit test in tests/FooTest.php asserts by calling the method on a fresh instance.';
        $validation = 'vendor/bin/phpunit --fail-on-warning tests/FooTest.php tests/BarTest.php tests/BazTest.php tests/QuxTest.php tests/QuuxTest.php';
        $this->plan('DEMO-1');
        $this->plan('DEMO-1', ['--supersede', ...self::PLAN, '--non-goal', $nonGoal, '--acceptance', $criterion, '--validation', $validation]);

        $decision = $this->json('enter', ['DEMO-1', '--details'])['human_decision'];
        self::assertSame(['Validation: + ' . $validation, 'Non-goals: + ' . $nonGoal, 'Acceptance criteria: + ' . $criterion], $decision['card']['why_now']['changes']);
        self::assertSame([0, 1, 2], $decision['card']['why_now']['restated']);

        $brief = $this->text('enter', ['DEMO-1']);
        $card = $this->text('enter', ['DEMO-1', '--details']);
        $page = array_column(json_decode(DecisionCardSnapshot::document('DEMO-1', $decision), true, 512, JSON_THROW_ON_ERROR)['blocks'], 'body', 'title')['Changes since revision 1'];
        foreach (['Non-goals' => $nonGoal, 'Acceptance criteria' => $criterion, 'Validation' => $validation] as $label => $entry) {
            foreach ([
                'brief' => [$brief, '  ' . $label . ': + '],
                'card' => [substr($card, (int) strpos($card, "\nChanges since revision 1 (new revision 2):\n")), '    + '],
                'page' => ["\n" . $page . "\n", $label . ': + '],
            ] as $rendering => [$text, $lead]) {
                $rows = array_values(array_filter(explode("\n", $text), static fn (string $row): bool => str_starts_with($row, $lead . substr($entry, 0, 40))));
                self::assertCount(1, $rows, $rendering . ': ' . $label);
                self::assertStringEndsWith(' …', $rows[0]);
                self::assertLessThanOrEqual(WorkflowTextRows::WIDTH, mb_strwidth($rows[0], 'UTF-8'), $rows[0]);
                self::assertStringNotContainsString(substr($entry, -20), $rows[0]);
            }
        }
    }

    public function testADecisionThatIsNoApprovalListsOnlyTheChoicesThatHaveACommand(): void
    {
        $this->plan('DEMO-1');
        ob_start();
        self::assertSame(0, (new WorkflowRejectCommand($this->root))->run(['DEMO-1', '--revision', '1', '--by', 'lars', '--reason', 'Not wanted.']));
        ob_end_clean();
        $decision = $this->json('enter', ['DEMO-1', '--details'])['human_decision'];
        self::assertSame('contract_rejection', $decision['type']);

        foreach (['enter', 'finish'] as $command) {
            $text = $this->text($command, ['DEMO-1']);

            self::assertStringContainsString("State: incomplete\n\n" . implode("\n", $decision['brief']['lines']) . "\n\nCommands:\n", $text, $command);
            self::assertStringContainsString("\n  Keep it blocked: Record nothing; the task stays blocked and no agent continues it.\n", $text, 'a choice without a command keeps its effect in the brief');
            self::assertSame(
                "Commands:\n  Re-plan: agent-loop workflow plan DEMO-1 --supersede --replan-rejected 1 --by <named-human> --file <path> --goal <goal> --validation <validation>\n"
                . "  Retire the task: agent-loop workflow retire DEMO-1 --revision 1 --status abandoned --reason <reason> --by <named-human>\n",
                substr($text, (int) strpos($text, "Commands:\n")),
                $command,
            );
            self::assertStringNotContainsString("\nDetails:\n", $text, $command);
            self::assertStringNotContainsString("\nContext:\n", $text, $command);
        }
        self::assertStringContainsString("\nDetails:\nWhy now: lars rejected revision 1: Not wanted.\n", $this->text('enter', ['DEMO-1', '--details']));
    }

    /** @param list<string> $args */
    #[DataProvider('jsonDoors')]
    public function testJsonHasTheSameBriefWithAndWithoutTheCardBehindDetails(string $command, array $args): void
    {
        $this->plan('DEMO-1');

        $plain = $this->frontDoor($command, [...$args, '--format=json']);
        $details = $this->frontDoor($command, [...$args, '--format=json', '--details']);

        self::assertSame($plain['exit'], $details['exit']);
        $short = json_decode($plain['stdout'], true, 512, JSON_THROW_ON_ERROR);
        $full = json_decode($details['stdout'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([], array_diff_key($short, $full), '--details adds only');
        self::assertArrayNotHasKey('card', $short['human_decision']);
        self::assertArrayHasKey('card', $full['human_decision']);
        self::assertSame($this->shortDecision($full['human_decision']), $short['human_decision']);
    }

    /**
     * What the short answer keeps of a decision: everything but the card, with the text for the developer once.
     *
     * @param array<string, mixed> $decision the decision with --details
     * @return array<string, mixed>
     */
    private function shortDecision(array $decision): array
    {
        $brief = $decision['brief'];
        self::assertIsArray($brief);
        self::assertIsArray($brief['human']);
        self::assertNotSame('', $brief['human']['markdown']);
        $brief['markdown'] = $brief['human']['markdown'];
        unset($decision['card'], $brief['width'], $brief['lines'], $brief['render'], $brief['blocks'], $brief['human']);
        $decision['brief'] = $brief;

        return $decision;
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function jsonDoors(): iterable
    {
        yield 'enter' => ['enter', ['DEMO-1']];
        yield 'finish' => ['finish', ['DEMO-1']];
    }

    public function testWorkflowPlanPrintsTheBriefAndKeepsTheCardBehindDetails(): void
    {
        $text = $this->plan('DEMO-1');
        $brief = $this->json('enter', ['DEMO-1', '--details'])['human_decision']['brief']['human']['lines'];

        self::assertStringStartsWith("[OK] workflow plan: candidate Contract created for DEMO-1 revision 1\n[OK] workflow plan: durable source ", $text);
        self::assertStringEndsWith(
            "\n\n" . implode("\n", $brief) . "\n\nCommands:\n"
            . "  Approve: agent-loop workflow approve DEMO-1 --revision 1 --by <named-actor>" . ApprovalCommandDigest::suffix($this->root, 'DEMO-1') . "\n"
            . "  Request changes: agent-loop workflow request-changes DEMO-1 --revision 1 --by <actor> --reason <reason>\n"
            . "  Reject: agent-loop workflow reject DEMO-1 --revision 1 --by <actor> --reason <reason>\n"
            . "  Abandon: agent-loop workflow retire DEMO-1 --revision 1 --status abandoned --reason <reason> --by <named-human>\n",
            $text,
        );
        self::assertSame(1, substr_count($text, 'agent-loop workflow approve DEMO-1 --revision 1 --by <named-actor>' . ApprovalCommandDigest::suffix($this->root, 'DEMO-1')));
        self::assertStringNotContainsString('Contract details:', $text);

        $other = $this->newRoot();
        try {
            $details = $this->plan('DEMO-1', [...self::PLAN, '--details'], $other);
            self::assertStringContainsString("\n\n" . implode("\n", $brief) . "\n\nDecision required: Contract approval\n", $details);
            self::assertStringContainsString("\nContract details:\nScope:\n  - src/Foo.php\n", $details);
            self::assertStringEndsWith("Next:\n  agent-loop workflow approve DEMO-1 --revision 1 --by <named-actor>" . ApprovalCommandDigest::suffix($this->root, 'DEMO-1') . "\n", $details);
            self::assertStringNotContainsString("\nCommands:\n", $details);

            // The JSON of the same plan in two fresh projects differs only in where the project is and in the card.
            $third = $this->newRoot();
            try {
                $short = json_decode(str_replace($other, '<root>', $this->plan('DEMO-2', [...self::PLAN, '--format=json'], $other)), true, 512, JSON_THROW_ON_ERROR);
                $full = json_decode(str_replace($third, '<root>', $this->plan('DEMO-2', [...self::PLAN, '--format=json', '--details'], $third)), true, 512, JSON_THROW_ON_ERROR);
                self::assertArrayHasKey('card', $full['human_decision']);
                $full['human_decision'] = $this->shortDecision($full['human_decision']);
                self::assertSame($full, $short);
            } finally {
                exec('rm -rf ' . escapeshellarg($third));
            }
        } finally {
            exec('rm -rf ' . escapeshellarg($other));
        }
    }

    /**
     * #1851: at a Contract approval the card's approve_and_continue choice asks how the session continues; the JSON
     * keeps the session question for hosts that read it, and the short text asks nothing twice.
     */
    public function testTheApprovalCardAsksTheSessionQuestionAndTheJsonKeepsIt(): void
    {
        $this->plan('DEMO-1');
        // A bound host session without a saved preference: enter has one question for the developer.
        putenv('AGENT_LOOP_INTERACTION_DIR=' . $this->root . '/interaction');
        putenv('AGENT_LOOP_HOST_SESSION_ID=sess-new');

        $payload = $this->json('enter', ['DEMO-1']);
        self::assertSame('interaction_mode', $payload['session_question']['id'] ?? null);
        $continue = array_values(array_filter($payload['human_decision']['brief']['choices'], static fn (array $choice): bool => $choice['id'] === 'approve_and_continue'));
        self::assertSame('agent-loop workflow approve DEMO-1 --revision 1 --by <named-actor>' . ApprovalCommandDigest::suffix($this->root, 'DEMO-1') . ' --continue-autonomously sess-new', $continue[0]['command'] ?? null);
        self::assertStringNotContainsString('Ask the developer once', $this->text('enter', ['DEMO-1']));
        self::assertStringContainsString("\nAsk the developer once, before host work", $this->text('enter', ['DEMO-1', '--details']));
    }

    public function testTheShortFormFollowsTheResolvedLanguage(): void
    {
        $this->plan('DEMO-1');
        putenv('AGENT_LOOP_INTERACTION_DIR=' . $this->root . '/interaction');
        putenv('AGENT_LOOP_HOST_SESSION_ID=sess-de');
        ob_start();
        (new WorkflowInteractionCommand())->run(['sess-de', 'collaborative']);
        (new WorkflowInteractionCommand())->run(['sess-de', '--language=de-DE']);
        ob_end_clean();
        $brief = $this->json('enter', ['DEMO-1', '--details'])['human_decision']['brief'];
        self::assertSame('de', $brief['language']);

        $text = $this->text('enter', ['DEMO-1']);

        self::assertSame(
            "agent-loop enter DEMO-1\nRun: task:DEMO-1:planned\nZustand: incomplete\n\n" . implode("\n", $brief['human']['lines']) . "\n\nBefehle:\n"
            . "  Freigeben: agent-loop workflow approve DEMO-1 --revision 1 --by <named-actor>" . ApprovalCommandDigest::suffix($this->root, 'DEMO-1') . "\n"
            . "  Freigeben und selbstständig weiterarbeiten: agent-loop workflow approve DEMO-1 --revision 1 --by <named-actor>" . ApprovalCommandDigest::suffix($this->root, 'DEMO-1') . " --continue-autonomously sess-de\n"
            . "  Änderungen anfordern: agent-loop workflow request-changes DEMO-1 --revision 1 --by <actor> --reason <reason>\n"
            . "  Ablehnen: agent-loop workflow reject DEMO-1 --revision 1 --by <actor> --reason <reason>\n"
            . "  Aufgeben: agent-loop workflow retire DEMO-1 --revision 1 --status abandoned --reason <reason> --by <named-human>\n",
            $text,
        );
        self::assertStringContainsString("\nGanze Karte: agent-loop enter DEMO-1 --details\n", $text);
    }

    public function testDetailsIsADocumentedFlagThatTakesNoValue(): void
    {
        $this->plan('DEMO-1');

        foreach (['enter', 'finish'] as $command) {
            $help = $this->frontDoor($command, ['--help'])['stdout'];
            self::assertStringContainsString('agent-loop ' . $command . ' <task-id> [--details]', $help);
            self::assertStringContainsString('--details: while a human decision is pending, the text output is the decision brief', $help);
            self::assertStringContainsString('[--details]', (string) CommandCatalog::get(CommandId::from($command))->usage);
        }
        ob_start();
        (new WorkflowCli($this->root))->run(['help']);
        $workflowHelp = (string) ob_get_clean();
        self::assertMatchesRegularExpression('/^  agent-loop workflow plan <task-id> --by <actor> --file <path> .* \[--details\] \[--format text\|json\]$/m', $workflowHelp);
        self::assertStringContainsString('--details adds the full decision card', $workflowHelp);

        // A value is refused before anything is read, as for --visual.
        $refused = $this->frontDoor('enter', ['DEMO-1', '--details=1', '--format=json']);
        self::assertSame(1, $refused['exit']);
        self::assertSame('--details takes no value.', json_decode($refused['stdout'], true, 512, JSON_THROW_ON_ERROR)['error']['message']);
    }

    /**
     * @param list<string>|null $args
     */
    private function plan(string $taskId, ?array $args = null, ?string $root = null): string
    {
        ob_start();
        $exit = (new WorkflowPlanCommand($root ?? $this->root))->run([$taskId, ...($args ?? self::PLAN)]);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);

        return $output;
    }

    /** @param list<string> $args */
    private function text(string $command, array $args): string
    {
        return $this->frontDoor($command, $args)['stdout'];
    }

    /**
     * @param list<string> $args
     * @return array<string, mixed>
     */
    private function json(string $command, array $args): array
    {
        $decoded = json_decode($this->frontDoor($command, [...$args, '--format=json'])['stdout'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * @param list<string> $args
     * @return array{exit: int, stdout: string}
     */
    private function frontDoor(string $command, array $args): array
    {
        ob_start();
        $exit = (new HostFrontDoorApplication($this->root))->run($command, $args);

        return ['exit' => $exit, 'stdout' => (string) ob_get_clean()];
    }

    private function newRoot(): string
    {
        $root = sys_get_temp_dir() . '/agent-loop-brief-text-' . bin2hex(random_bytes(5));
        mkdir($root . '/src', 0o775, true);
        file_put_contents($root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($root . '/.gitignore', "/.agent-loop/\n");
        $git = 'git -C ' . escapeshellarg($root);
        // A fixed date: two fresh projects must share the commit id, also when a second passes between them.
        $commit = "GIT_AUTHOR_DATE='2026-01-01T00:00:00Z' GIT_COMMITTER_DATE='2026-01-01T00:00:00Z' $git commit -qm base";
        exec("$git init -q && $git config user.email tests@example.test && $git config user.name Tests && $git add -A && $commit", $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));

        return $root;
    }
}
