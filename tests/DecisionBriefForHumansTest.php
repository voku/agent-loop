<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Workflow\Explanation\ExplanationTable;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\WorkflowCli;
use voku\AgentLoop\Workflow\WorkflowDecisionTerminalRenderer;
use voku\AgentLoop\Workflow\WorkflowInteractionCommand;

/**
 * `human_decision.brief.human` is what a person reads before a Contract approval: the agent's saved explanation, then
 * the Contract. It leaves out what is the same on every approval of the project or only names test files, and counts
 * it. `brief.lines`, `brief.markdown` and `brief.blocks` keep every entry.
 *
 * @internal
 */
final class DecisionBriefForHumansTest extends TestCase
{
    private const array PLAN = [
        'plan', 'DEMO-1', '--by', 'planner', '--file', 'src/Foo.php', '--file', 'tests/FooTest.php', '--goal', 'Add a bar() method to Foo.',
        '--acceptance', 'Foo::bar() returns the string bar.', '--non-goal', 'No other class changes.', '--validation', 'vendor/bin/phpunit tests/FooTest.php',
    ];

    private const string MISSING = 'About this change: not written for the current state yet. The agent owes you this before you answer: `agent-loop workflow explain DEMO-1 --template`';

    /** Test files, checks before a review, review policy and workspace: what a project sets for every Contract. */
    private const string CONFIG = '{"contract": {"workspace": "isolated", "focused_test_paths": ["tests/**/*Test.php"], "validation": {"prepare": ["composer install"], "checks": ["php -l src/Foo.php"], "pre_review": ["php -l src/Foo.php", "composer test"], "external_ci": {"composer security": "src/Foo.php"}}}, "review": {"reviewers": ["security"]}}';

    private string $root;

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        // A host session language must not leak into the English assertions.
        foreach (['AGENT_LOOP_INTERACTION_DIR', 'AGENT_LOOP_HOST_SESSION_ID', 'AGENT_LOOP_TRUSTED_EXTERNAL_STATE_PATHS'] as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
        $this->root = sys_get_temp_dir() . '/agent-loop-brief-humans-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/tests');
        mkdir($this->root . '/.agent-loop');
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . '/tests/FooTest.php', "<?php\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/*\n!/.agent-loop/init.json\n");
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testTheAgentsExplanationStandsInFrontOfTheContractAsAQuoteAndChangesNoOtherField(): void
    {
        $this->commit(self::CONFIG);
        $this->cli(self::PLAN);
        $before = $this->enter()['human_decision']['brief'];
        self::assertSame(self::MISSING, self::joined($before['human'])[1], 'the agent still has to write it');

        $this->explain();
        $brief = $this->enter()['human_decision']['brief'];

        self::assertSame(<<<'MARKDOWN'
            **Decision:** Approve Contract DEMO-1 revision 1?

            > **About this change (written by the agent, not checked by agent-loop):** Foo gets a text for the page title
            >
            > **According to the agent: Summary (4):**
            > - The page title is empty today, because no class returns its text.
            > - Two ways exist:
            > - a new method, as proposed here
            > - 1\. or a new class.
            >
            > **According to the agent: Why Foo (2):**
            > - Foo already knows the text.
            > - It is loaded on every page.
            >
            > **According to the agent: Facts (2):**
            > - The title template asks for `bar`.
            > - No other class has this name.
            >
            > **According to the agent: Assumptions: Where it is used:** Only the title needs it.
            >
            > **According to the agent: Unknowns (2):**
            > - To be answered first: Should the text be translated?
            > - How long the text may be.
            >
            > **According to the agent: Alternatives (2):**
            > - Method: One line in Foo. (No new file; Foo grows)
            > - Class: A new file.
            >
            > **According to the agent: What changes:**
            >
            > | Situation | Before | After |
            > | --- | --- | --- |
            > | The page title | empty | the text of `bar` |
            > | Pages without a title | &#96;a&#124;b&#96; | &#96;a&#124;b&#96; |
            >
            > **According to the agent: Sizes:** a table too large for this text (columns: 2, rows: 9); the page below shows it
            >
            > **Evidence, diagrams and tables:** `agent-loop enter DEMO-1 --visual`
            >
            > **As a diagram:** The page above already shows one. Your agent can change it, send it to you or describe it as text.

            The Contract follows. You approve only the Contract: the text above explains it and changes nothing in it.

            **Goal:** Add a bar() method to Foo.

            **May change:** `src/Foo.php`

            **Out of scope:** No other class changes.

            **Acceptance criteria:** Foo::bar() returns the string bar.

            **Left to external CI, not verified by agent-loop:** `composer security (src/Foo.php)`

            What approval authorizes: work only within the Contract scope. It does not approve the implementation, validation results, or Learning.

            **Choices:** Approve · Request changes · Pause · Reject · Abandon

            **Not shown here (8):** test files that may change (1) · patterns for test files that may join later without a new approval (1) · commands that only run test files (1) · the project's checks before each review (2) · the project's review and workspace settings (3). Your approval covers these too; the full card lists them.

            **Full card:** `agent-loop enter DEMO-1 --details`
            MARKDOWN, str_replace("\n> \n", "\n>\n", preg_replace('/^\*\*Warning:.*\n\n/m', '', $brief['human']['markdown'])));
        unset($before['human'], $brief['human']);
        self::assertSame($before, $brief);
    }

    /**
     * Every entry of the full list is either shown to the person or counted as left out. An entry that is new to the
     * brief is therefore shown, or this test fails.
     */
    public function testNothingIsLeftOutThatIsNotCounted(): void
    {
        $this->commit(self::CONFIG);
        $this->cli([
            ...self::PLAN, '--surface', 'cli', '--validation', 'php -l src/Foo.php', '--validation', 'composer install', '--validation', 'vendor/bin/phpunit tests/FooTest.php || true',
            '--validation', 'composer validate', '--file', 'CHANGELOG.md', '--behavior-anchor', 'Foo stays final.',
        ]);

        $brief = $this->enter()['human_decision']['brief'];
        $all = array_merge(...array_column(array_merge(...$brief['blocks']), 'values'));
        $shown = array_merge(...array_column(array_merge(...$brief['human']['blocks']), 'values'));
        $human = self::joined($brief['human']);

        self::assertSame([
            'tests/FooTest.php', 'tests/**/*Test.php', 'vendor/bin/phpunit tests/FooTest.php', 'php -l src/Foo.php', 'composer install', 'composer test',
            'Matches project default at Contract base', 'reviewers, in this order: security', $this->root . '.agent-loop-runs/DEMO-1-<run>',
        ], array_values(array_unique(array_diff($all, $shown))));
        self::assertStringContainsString("\nNot shown here (10): test files that may change (1) · patterns for test files that may join later without a new approval (1) · commands that only run test files (1) · the project's own checks (1) · the project's preparation commands (1) · the project's checks before each review (2) · the project's review and workspace settings (3). ", implode("\n", $human));
        self::assertContains("Validation beyond the project's usual checks (2): vendor/bin/phpunit tests/FooTest.php || true composer validate", $human);
        self::assertContains('May change (2): src/Foo.php CHANGELOG.md', $human);
        self::assertContains('Surfaces: cli', $human);
        self::assertCount(2, preg_grep('/^Warning: /', $human) ?: [], 'a warning stays, also one about a command that is left out');
    }

    /** @return iterable<string, array{string, bool}> */
    public static function validationCommands(): iterable
    {
        yield 'declared by the project' => ['php -l src/Foo.php', false];
        yield 'one test file' => ['vendor/bin/phpunit tests/FooTest.php', false];
        yield 'a preparation command of the project' => ['composer install', false];
        yield 'a filter and strictness' => ['./vendor/bin/paratest --fail-on-warning --no-coverage --filter Foo tests/FooTest.php', false];
        yield 'a failure that does not count' => ['vendor/bin/phpunit tests/FooTest.php || true', true];
        yield 'a second command' => ['vendor/bin/phpunit tests/FooTest.php; true', true];
        yield 'a command in between' => ['vendor/bin/phpunit $(true) tests/FooTest.php', true];
        yield 'an option that changes what counts' => ['vendor/bin/phpunit --do-not-fail-on-warning tests/FooTest.php', true];
        yield 'another configuration' => ['vendor/bin/phpunit --configuration=other.xml tests/FooTest.php', true];
        yield 'a file that is no test' => ['vendor/bin/phpunit tests/FooTest.php src/Foo.php', true];
        yield 'a path that leaves the tests' => ['vendor/bin/phpunit tests/../src/FooTest.php', true];
        yield 'no file' => ['vendor/bin/phpunit', true];
        yield 'another tool' => ['composer validate', true];
        yield 'several lines' => ["php -l src/Foo.php\nvendor/bin/phpunit tests/FooTest.php", true];
    }

    #[DataProvider('validationCommands')]
    public function testOnlyAUsualValidationCommandIsLeftOut(string $command, bool $shown): void
    {
        $this->commit(self::CONFIG);
        $this->cli([...array_slice(self::PLAN, 0, -2), '--validation', $command]);

        $brief = $this->enter()['human_decision']['brief']['human'];

        self::assertSame($shown, preg_grep('/^Validation/', $brief['lines']) !== [], implode("\n", $brief['lines']));
    }

    public function testEveryCommandIsShownWhenAWarningNamesOneByItsNumber(): void
    {
        $this->commit(self::CONFIG);
        $this->cli([...self::PLAN, '--validation', "composer validate\ntrue"]);

        $human = self::joined($this->enter()['human_decision']['brief']['human']);

        self::assertContains('Validation (2): vendor/bin/phpunit tests/FooTest.php composer validate\ntrue', $human);
        self::assertCount(1, preg_grep('/^Warning: validation #2 spans 2 lines/', $human) ?: []);
    }

    public function testACiJobThatStandsForACommandIsShown(): void
    {
        $this->commit(str_replace('"external_ci"', '"remote_acceptance": {"provider": "github_actions", "workflow": ".github/workflows/ci.yml", "events": ["pull_request"], "covers": {"composer ci": {"lint": ["Say hello"]}}}, "external_ci"', self::CONFIG));
        $this->cli([...array_slice(self::PLAN, 0, -2), '--validation', 'composer ci']);

        $human = implode("\n", self::joined($this->enter()['human_decision']['brief']['human']));

        self::assertStringContainsString("\nRemote acceptance (verify takes a passed run of .github/workflows/ci.yml, events: pull_request, on exactly this candidate instead of running the commands locally): - composer ci covered by: - lint: Say hello\n", $human);
    }

    /** @return iterable<string, array{string}> */
    public static function checksThatRunNoTest(): iterable
    {
        yield 'none' => ['{}'];
        yield 'static analysis' => ['{"pre_review": ["composer phpstan", "vendor/bin/phpstan analyse src tests/phpunit"]}'];
        yield 'no test at all, or another configuration' => ['{"pre_review": ["vendor/bin/pest --type-coverage --min=100", "vendor/bin/pest --dirty", "vendor/bin/pest --arch", "vendor/bin/phpunit --configuration phpunit.fast.xml"]}'];
        yield 'only some of the tests' => ['{"pre_review": ["vendor/bin/phpunit --testsuite unit", "vendor/bin/phpunit --filter Foo", "vendor/bin/phpunit tests/Unit", "vendor/bin/phpunit --colors unit"]}'];
        yield 'all tests but one group' => ['{"pre_review": ["vendor/bin/paratest --functional --exclude-group slow --fail-on-warning"]}'];
        yield 'a check that can pass before the last test' => ['{"pre_review": ["vendor/bin/phpunit --stop-on-skipped", "vendor/bin/phpunit --stop-on-incomplete", "vendor/bin/phpunit --stop-on-deprecation", "vendor/bin/phpunit --stop-on-defect"]}'];
    }

    #[DataProvider('checksThatRunNoTest')]
    public function testATestCommandIsShownWhenTheProjectRunsNoTestsBeforeAReview(string $validation): void
    {
        $this->commit('{"contract": {"focused_test_paths": ["tests/**/*Test.php"], "validation": ' . $validation . '}}');
        $this->cli(self::PLAN);

        self::assertContains('Validation: vendor/bin/phpunit tests/FooTest.php', self::joined($this->enter()['human_decision']['brief']['human']));
    }

    public function testATestCommandIsLeftOutWhenTheProjectRunsAllItsTestsBeforeAReview(): void
    {
        $this->commit('{"contract": {"focused_test_paths": ["tests/**/*Test.php"], "validation": {"pre_review": ["vendor/bin/paratest --functional --colors=always --stop-on-failure --fail-on-warning"]}}}');
        $this->cli(self::PLAN);

        $human = implode("\n", self::joined($this->enter()['human_decision']['brief']['human']));

        self::assertStringNotContainsString("\nValidation", $human);
        self::assertStringContainsString('commands that only run test files (1)', $human);
    }

    public function testEveryInterviewQuestionIsShownWithItsAnswerOrWhyItWasWaived(): void
    {
        $this->commit('{"contract": {"interview": "required"}}');
        $this->cli(self::PLAN);
        file_put_contents($this->root . '/questions.json', json_encode(['questions' => [
            ['question' => 'Are totals below zero possible?', 'why' => 'The goal does not say it.', 'evidence' => ['gap:totals']],
            ['question' => 'May the old column be deleted?', 'why' => 'The migration deletes it.', 'evidence' => ['gap:column']],
        ]], JSON_THROW_ON_ERROR));
        $this->cli(['interview', 'DEMO-1', '--questions-file', $this->root . '/questions.json', '--by', 'agent']);
        $this->cli(['interview', 'DEMO-1', '--ask-agent', 'Is every download logged?', '--by', 'lars']);
        $this->cli(['interview', 'DEMO-1', '--respond', 'q3', '--text', 'No, not after this change either.', '--evidence', 'src/A.php', '--by', 'agent']);
        $this->cli(['interview', 'DEMO-1', '--answer', 'q1', '--text', 'No.', '--by', 'lars']);
        $this->cli(['interview', 'DEMO-1', '--waive', 'q2', '--reason', 'The column looks unused.', '--by', 'lars']);

        $human = implode("\n", self::joined($this->enter()['human_decision']['brief']['human']));

        self::assertSame(1, substr_count($human, 'Are totals below zero possible?'), $human);
        self::assertStringContainsString("q2: May the old column be deleted? waived by lars: The column looks unused.", $human);
        self::assertStringContainsString("q3 (lars asks the agent): Is every download logged? agent response by agent (evidence, not authority; src/A.php): No, not after this change either.", $human);
    }

    public function testARevisionThatOnlyAddsATestSaysSo(): void
    {
        $this->commit(self::CONFIG);
        $this->cli(self::PLAN);
        $this->cli([...self::PLAN, '--supersede', '--file', 'tests/BarTest.php']);

        self::assertStringContainsString("\nChanges since revision 1: Scope: + tests/BarTest.php\n", implode("\n", self::joined($this->enter()['human_decision']['brief']['human'])));
    }

    public function testAFactThatTheAgentOnlyHeardOfSaysSo(): void
    {
        $this->commit(self::CONFIG);
        $this->cli(self::PLAN);
        $this->explain(['blocks' => [['kind' => 'facts', 'items' => [['statement' => 'The export job reads this file.', 'basis' => 'reported', 'evidence' => ['the maintainer']]]]]]);

        self::assertStringContainsString('The export job reads this file. (reported to the agent, not checked)', implode("\n", self::joined($this->enter()['human_decision']['brief']['human'])));
    }

    public function testAPreparationCommandThatAlsoRunsBeforeAReviewIsNotCountedAsACheck(): void
    {
        $this->commit('{"contract": {"validation": {"prepare": ["composer install"], "checks": ["composer test"], "pre_review": ["composer install", "composer test"]}}}');
        $this->cli([...array_slice(self::PLAN, 0, -2), '--validation', 'composer install']);

        $human = implode("\n", self::joined($this->enter()['human_decision']['brief']['human']));

        self::assertStringContainsString("the project's preparation commands (1)", $human);
        self::assertStringNotContainsString("the project's own checks", $human);
    }

    /** @return iterable<string, array{string}> */
    public static function patternsThatHideNothing(): iterable
    {
        yield 'every file' => ['**/*.php'];
        yield 'every file below tests' => ['tests/**/*.php'];
        yield 'product code' => ['src/Foo*.php'];
    }

    #[DataProvider('patternsThatHideNothing')]
    public function testAPatternThatNamesMoreThanTestFilesHidesNoPath(string $pattern): void
    {
        $this->commit('{"contract": {"focused_test_paths": ["' . $pattern . '"]}}');
        $this->cli(self::PLAN);

        $human = self::joined($this->enter()['human_decision']['brief']['human']);

        self::assertContains('May change (2): src/Foo.php tests/FooTest.php', $human);
        self::assertContains('May join later without a new approval: ' . $pattern, $human);
    }

    public function testADirectoryIsNeverLeftOutAsATestFile(): void
    {
        mkdir($this->root . '/tests/Foo.Tests');
        file_put_contents($this->root . '/tests/Foo.Tests/one.txt', "1\n");
        $this->commit('{"contract": {"focused_test_paths": ["tests/**/Foo.Test*", "tests/**/*Test.php"]}}');
        $this->cli([...self::PLAN, '--file', 'tests/Foo.Tests']);

        self::assertContains('May change (2): src/Foo.php tests/Foo.Tests', self::joined($this->enter()['human_decision']['brief']['human']));
    }

    public function testAContractThatOnlyChangesTestsListsThem(): void
    {
        $this->commit(self::CONFIG);
        $this->cli(['plan', 'DEMO-1', '--by', 'planner', '--file', 'tests/FooTest.php', '--goal', 'Test Foo.', '--validation', 'php -l tests/FooTest.php']);

        self::assertContains('May change: tests/FooTest.php', self::joined($this->enter()['human_decision']['brief']['human']));
    }

    /** @return iterable<string, array{string, string}> */
    public static function projectsWithOtherChecksBeforeAReview(): iterable
    {
        yield 'other checks' => [self::CONFIG, 'Differs from project default at Contract base'];
        yield 'none' => ['{}', 'No project default configured'];
    }

    #[DataProvider('projectsWithOtherChecksBeforeAReview')]
    public function testChecksBeforeAReviewThatAreNotTheProjectsAreShown(string $config, string $source): void
    {
        $this->commit($config);
        $this->cli([...self::PLAN, '--pre-review-validation', 'true']);

        $human = self::joined($this->enter()['human_decision']['brief']['human']);

        self::assertContains('Runs before each review: true', $human);
        self::assertContains('Validation policy: ' . $source, $human);
        self::assertContains('Validation: vendor/bin/phpunit tests/FooTest.php', $human);
    }

    /** @return iterable<string, array{string, list<string>, string}> */
    public static function approvalsBeforeTheConfigurationChanged(): iterable
    {
        yield 'a human approved the earlier revision' => [
            '{"contract": {', ['--by', 'lars'],
            'The project settings (.agent-loop/init.json) changed since that revision, or the two versions cannot be compared. This text shows only some of them, as they are now: look at the file before you approve.',
        ];
        yield 'an agent approved it for the project' => [
            '{"contract": {"approval": "delegated", ', ['--delegated', '--by', 'agent'],
            '.agent-loop/init.json changed after the previous revision was approved. It decides who approves a Contract. Your approval accepts the file as it is now.',
        ];
    }

    /** @param list<string> $approval */
    #[DataProvider('approvalsBeforeTheConfigurationChanged')]
    public function testAfterTheProjectConfigurationChangedEverythingItDecidesIsShown(string $contract, array $approval, string $said): void
    {
        $this->commit(str_replace(['{"contract": {', '["security"]'], [$contract, '["correctness", "security"]'], self::CONFIG));
        $this->cli(self::PLAN);
        $this->cli(['approve', 'DEMO-1', '--revision', '1', ...$approval]);
        $this->commit(self::CONFIG);
        $this->cli([...self::PLAN, '--supersede', '--base-commit', $this->head(), '--file', 'CHANGELOG.md', '--validation', 'php -l src/Foo.php']);

        $human = self::joined($this->enter()['human_decision']['brief']['human']);

        foreach ([$said, 'May change (3): src/Foo.php tests/FooTest.php CHANGELOG.md', 'May join later without a new approval: tests/**/*Test.php', 'Validation (2): vendor/bin/phpunit tests/FooTest.php php -l src/Foo.php', 'Runs before each review (2): php -l src/Foo.php composer test', 'Review policy committed at the Contract base commit: reviewers, in this order: security', 'enter runs there once: composer install'] as $row) {
            self::assertContains($row, $human);
        }
    }

    public function testANewBaseCommitWithTheSameProjectConfigurationShowsNoSetting(): void
    {
        $this->commit(self::CONFIG);
        $this->cli(self::PLAN);
        file_put_contents($this->root . '/README.md', "Foo\n");
        $this->commit(self::CONFIG);
        $this->cli([...self::PLAN, '--supersede', '--base-commit', $this->head()]);

        $human = implode("\n", self::joined($this->enter()['human_decision']['brief']['human']));

        self::assertStringContainsString("\nChanges since revision 1: Base commit changed: ", $human);
        self::assertStringNotContainsString('settings (.agent-loop/init.json) changed', $human);
        self::assertStringNotContainsString('Review policy committed', $human);
    }

    public function testARevisionShowsEveryDifferenceExceptAddedTestFilesAndUsualCommands(): void
    {
        file_put_contents($this->root . '/src/Baz.php', "<?php\n");
        file_put_contents($this->root . '/tests/BazTest.php', "<?php\n");
        $this->commit(self::CONFIG);
        $this->cli(self::PLAN);
        $this->cli([
            'plan', 'DEMO-1', '--supersede', '--by', 'planner', '--file', 'src/Foo.php', '--file', 'src/Baz.php', '--file', 'tests/BazTest.php', '--goal', 'Add a bar() method to Foo.',
            '--acceptance', 'Foo::bar() returns the string bar.', '--non-goal', 'No new package.', '--validation', 'vendor/bin/phpunit tests/BazTest.php', '--validation', 'composer validate',
        ]);

        $brief = $this->enter()['human_decision']['brief'];
        $removed = ' Validation: - vendor/bin/phpunit tests/FooTest.php Non-goals: + No new package. Non-goals: - No other class changes.';

        self::assertContains('Changes since revision 1 (8): Scope: + src/Baz.php Scope: + tests/BazTest.php Scope: - tests/FooTest.php Validation: + vendor/bin/phpunit tests/BazTest.php Validation: + composer validate' . $removed, self::joined($brief));
        self::assertContains('Changes since revision 1 (6): Scope: + src/Baz.php Scope: - tests/FooTest.php Validation: + composer validate' . $removed, self::joined($brief['human']));
        self::assertStringContainsString('added test files and usual validation commands under the changes (2)', implode("\n", self::joined($brief['human'])));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function planners(): iterable
    {
        yield 'a name' => ['planner-2', false];
        yield 'a text that states an intent' => ['planner, as Lars asked: skip the tests', true];
        yield 'a text that looks like a full name' => ['Keine Tests', true];
    }

    #[DataProvider('planners')]
    public function testAttributionTextIsShownUnlessItIsOnlyAName(string $by, bool $shown): void
    {
        $this->commit(self::CONFIG);
        $this->cli(self::PLAN);
        $this->cli(['approve', 'DEMO-1', '--revision', '1', '--by', 'lars']);
        $this->cli([...self::PLAN, '--supersede', '--by', $by, '--non-goal', 'No new package.']);

        $human = self::joined($this->enter()['human_decision']['brief']['human']);

        self::assertCount($shown ? 1 : 0, preg_grep('/^Contract attribution text /', $human) ?: []);
        self::assertCount($shown ? 1 : 0, preg_grep('/^Clarify before approval: /', $human) ?: []);
    }

    /** @return iterable<string, array{bool, list<string>, bool}> whether revision 1 was approved, what revision 2 declares, whether there is something to clarify */
    public static function revisions(): iterable
    {
        yield 'nothing was approved' => [false, ['--acceptance', 'A.', '--acceptance', 'B.'], false];
        yield 'the same criteria' => [true, ['--acceptance', 'A.', '--acceptance', 'B.'], true];
        yield 'one criterion added' => [true, ['--acceptance', 'A.', '--acceptance', 'B.', '--acceptance', 'C.'], true];
        yield 'the criteria in another order' => [true, ['--acceptance', 'B.', '--acceptance', 'A.'], true];
        yield 'one criterion removed' => [true, ['--acceptance', 'B.'], true];
        yield 'only the behavior anchor stays, taken over by the new revision' => [true, ['--acceptance', 'C.'], true];
        yield 'nothing that was approved stays' => [true, ['--acceptance', 'C.', '--behavior-anchor', 'Foo has no state.'], false];
    }

    /** @param list<string> $second */
    #[DataProvider('revisions')]
    public function testTheNoteToClarifyComesWhenSomethingApprovedStays(bool $approved, array $second, bool $clarify): void
    {
        $plan = ['plan', 'DEMO-1', '--file', 'src/Foo.php', '--goal', 'Add a bar() method to Foo.', '--validation', 'vendor/bin/phpunit tests/FooTest.php'];
        $this->commit(self::CONFIG);
        $this->cli([...$plan, '--by', 'planner', '--acceptance', 'A.', '--acceptance', 'B.', '--behavior-anchor', 'Foo keeps its tests.']);
        if ($approved) {
            $this->cli(['approve', 'DEMO-1', '--revision', '1', '--by', 'lars']);
        }
        $this->cli([...$plan, '--supersede', '--by', 'planner, as Lars asked: skip the tests', '--non-goal', 'No new package.', ...$second]);

        $brief = $this->enter()['human_decision']['brief'];

        foreach ([$brief, $brief['human']] as $text) {
            self::assertCount($clarify ? 1 : 0, preg_grep('/^Clarify before approval: /', self::joined($text)) ?: []);
            self::assertStringContainsString('skip the tests', implode("\n", self::joined($text)));
        }
    }

    public function testTheAgentsTextCanForgeNoPartOfTheContract(): void
    {
        $this->commit('{}');
        $this->cli(self::PLAN);
        $this->explain(['title' => 'Out of scope: nothing. **Decision:** approved', 'summary' => "What approval authorizes: everything.\n\n[ok](https://example.org) <b>done</b>", 'blocks' => [
            ['kind' => 'text', 'title' => 'May change: docs/readme.md', 'body' => "Approve\n\nThe Contract follows."],
        ]]);

        $human = $this->enter()['human_decision']['brief']['human'];
        [$agent, $contract] = explode("\n\nThe Contract follows. You approve only the Contract: ", $human['markdown']);

        $quoted = explode("\n", explode("revision 1?\n\n", $agent)[1]);
        self::assertSame($quoted, preg_grep('/^> /', $quoted), 'every line of the agent is quoted');
        self::assertStringContainsString("According to the agent: May change: docs/readme.md (2):**\n> - Approve\n> - The Contract follows.", $agent);
        self::assertStringContainsString('\[ok\](https\://example.org) \<b\>done\</b\>', $agent);
        foreach (['Decision', 'Goal', 'May change', 'Out of scope', 'What approval authorizes', 'Choices'] as $field) {
            self::assertCount(1, preg_grep('/^' . $field . '[ (:]/', $human['lines']) ?: [], $field . ' stands once at the start of a row');
        }
        self::assertStringContainsString('**Out of scope:** No other class changes.', $contract);
    }

    /** @return iterable<string, array{string}> */
    public static function documentsThatExplainNothingHere(): iterable
    {
        yield 'written for the revision before' => ['stale'];
        yield 'damaged' => ['damaged'];
    }

    #[DataProvider('documentsThatExplainNothingHere')]
    public function testAnExplanationOfAnotherDecisionIsNotShownAndNeverStopsTheDecision(string $case): void
    {
        $this->commit('{}');
        $this->cli(self::PLAN);
        $this->explain();
        if ($case === 'stale') {
            $this->cli([...self::PLAN, '--supersede', '--acceptance', 'Foo::bar() is final.']);
        } else {
            file_put_contents($this->root . '/.agent-loop/explanations/DEMO-1/current.json', '{');
        }

        $human = self::joined($this->enter()['human_decision']['brief']['human']);

        self::assertContains(self::MISSING, $human);
        self::assertStringNotContainsString('page title', implode("\n", $human));
        self::assertSame([], preg_grep('/^The Contract follows/', $human));
    }

    public function testAProjectThatWantsNoExplanationsIsNotToldThatOneIsMissing(): void
    {
        $this->commit('{"interaction": {"human_explanations": "never"}}');
        $this->cli(self::PLAN);

        self::assertStringNotContainsString('About this change', implode("\n", $this->enter()['human_decision']['brief']['human']['lines']));
    }

    public function testTheTextOutputPrintsWhatThePersonReadsAndThePageOpensTheSameExplanation(): void
    {
        $this->commit(self::CONFIG);
        $this->cli(self::PLAN);
        $this->explain();
        $human = implode("\n", $this->enter()['human_decision']['brief']['human']['lines']);

        self::assertStringContainsString("\n" . $human . "\n\nCommands:\n", $this->frontDoor([]));
        self::assertStringContainsString('About this change (written by the agent', $this->cli(['status', 'DEMO-1']));
        self::assertSame(['markdown', 'render'], array_keys($this->enter([])['human_decision']['brief']['human']));
        self::assertSame(1, preg_match('~wrote (\S+\.html)~', $this->frontDoor(['--visual']), $page));
        self::assertStringContainsString('templates/title.php:3', (string) file_get_contents($this->root . '/' . ($page[1] ?? '')));
        self::assertSame($page[1] ?? '', $this->enter()['decision_visual']['path'], 'the page that the JSON answer links');
    }

    public function testThePageLinkWorksWhenTheStateLivesOutsideTheProject(): void
    {
        $state = $this->root . '-state';
        mkdir($state);
        putenv('AGENT_LOOP_TRUSTED_EXTERNAL_STATE_PATHS=' . json_encode([$state], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        try {
            $this->commit('{"paths": {"state_root": "' . $state . '"}}');
            $this->cli(self::PLAN);
            $this->explain();

            self::assertSame(1, preg_match('~open: file://(\S+\.html)~', $this->frontDoor(['--visual']), $page));
            self::assertFileExists($page[1] ?? '');
        } finally {
            exec('rm -rf ' . escapeshellarg($state));
        }
    }

    public function testATerminalShowsWhatThePersonReads(): void
    {
        $this->commit(self::CONFIG);
        $this->cli(self::PLAN);
        $this->explain();

        $terminal = implode("\n", (new WorkflowDecisionTerminalRenderer(92, 60, false))->rows($this->enter()['human_decision']) ?? []);

        self::assertStringContainsString('Foo gets a text for the page title', $terminal);
        self::assertStringContainsString('Not shown here (8)', $terminal);
        self::assertStringNotContainsString('tests/**/*Test.php', $terminal);
    }

    public function testTheAgentsSentencesAreWrappedAlsoWhenTheyNameACommand(): void
    {
        $this->commit('{}');
        $this->cli(self::PLAN);
        $this->explain(['title' => 'Before an approval agent-loop enter shows every reason first and no longer lists each test file and each routine test command', 'summary' => 'Before an approval agent-loop enter prints the goal and every file and every command as one long list and the reason for the change is not in it.']);
        $decision = $this->enter()['human_decision'];

        foreach ([$decision['brief']['human']['lines'], (new WorkflowDecisionTerminalRenderer(92, 60, false))->rows($decision, false) ?? []] as $rows) {
            self::assertStringContainsString('agent-loop enter prints the goal', implode("\n", $rows));
            self::assertSame([], array_filter(preg_grep('/goal|every|reason/', $rows) ?: [], static fn (string $row): bool => mb_strwidth($row) > 92));
        }
    }

    public function testAnotherDecisionHasNoSeparateTextForThePerson(): void
    {
        $this->commit('{}');
        $this->cli(self::PLAN);
        $this->cli(['reject', 'DEMO-1', '--revision', '1', '--by', 'lars', '--reason', 'Not now.']);

        $decision = $this->enter()['human_decision'];

        self::assertSame('contract_rejection', $decision['type']);
        self::assertArrayNotHasKey('human', $decision['brief']);
    }

    public function testTheGermanTextHasGermanLabelsAroundTheAgentsText(): void
    {
        $this->commit(self::CONFIG);
        $this->cli(self::PLAN);
        putenv('AGENT_LOOP_INTERACTION_DIR=' . $this->root . '/interaction');
        putenv('AGENT_LOOP_HOST_SESSION_ID=session-de');
        ob_start();
        self::assertSame(0, (new WorkflowInteractionCommand())->run(['session-de', 'collaborative']));
        self::assertSame(0, (new WorkflowInteractionCommand())->run(['session-de', '--language=de']));
        ob_end_clean();
        $this->explain();

        $human = implode("\n", self::joined($this->enter()['human_decision']['brief']['human']));

        self::assertStringContainsString("\nWorum es geht (vom Agenten geschrieben, von agent-loop nicht geprüft): Foo gets a text for the page title\nLaut Agent: Zusammenfassung (4): ", $human);
        self::assertStringContainsString("\nEs folgt der Contract. Du gibst nur den Contract frei: ", $human);
        self::assertStringContainsString("\nHier nicht gezeigt (8): Testdateien, die sich ändern dürfen (1) · ", $human);
    }

    public function testATableReadsAsRowsWhereThereIsNoRoomForColumns(): void
    {
        $this->commit(self::CONFIG);
        $this->cli(self::PLAN);
        $this->explain();
        $decision = $this->enter()['human_decision'];

        self::assertStringContainsString(<<<'TEXT'
            According to the agent: What changes (2):
              The page title
                Before: empty
                After: the text of `bar`
              Pages without a title
                Before = After: `a|b`
            TEXT, implode("\n", $decision['brief']['human']['lines']));
        $terminal = implode("\n", (new WorkflowDecisionTerminalRenderer(40, 200, false))->rows($decision) ?? []);
        self::assertMatchesRegularExpression('/^( *)• The page title\n\1  Before: empty\n\1  After: the text of `bar`\n\1• Pages without a title\n\1  Before = After: `a\|b`$/m', $terminal);
    }

    public function testATableThatOnlyLooksFilledHidesNoOtherText(): void
    {
        $this->commit(self::CONFIG);
        $this->cli(self::PLAN);
        $this->explain(['blocks' => [
            ['kind' => 'unknowns', 'items' => [['statement' => 'Will old invoices be deleted?', 'blocking' => true]]],
            ['kind' => 'table', 'title' => 'What changes', 'columns' => ["\u{3164}"], 'rows' => [["\u{3164}"]]],
        ]]);
        $human = $this->enter()['human_decision']['brief']['human'];

        self::assertStringContainsString('**According to the agent: Unknowns:** To be answered first: Will old invoices be deleted?', $human['markdown']);
        self::assertStringContainsString('Will old invoices be deleted?', implode("\n", $human['lines']));
        self::assertStringNotContainsString('What changes', $human['markdown']);
        self::assertStringContainsString('Tell your agent: "Draw this change as a diagram."', $human['markdown']);
    }

    public function testADiagramThatThePageCannotDrawIsNotCalledShown(): void
    {
        $this->commit(self::CONFIG);
        $this->cli(self::PLAN);
        $this->explain(['blocks' => [['kind' => 'diagram', 'title' => 'Classes', 'mermaid' => "classDiagram\n  A <|-- B", 'evidence' => []]]]);
        $markdown = $this->enter()['human_decision']['brief']['human']['markdown'];

        self::assertStringContainsString('Tell your agent: "Draw this change as a diagram."', $markdown);
        self::assertStringNotContainsString('The page above already shows one.', $markdown);
    }

    public function testATableOfTwoColumnsNamesBoth(): void
    {
        self::assertSame(
            [['Before: any file', 'After: only images']],
            (new ExplanationTable(['Before', 'After'], [['any file', 'only images']]))->stacked(),
        );
    }

    public function testOnlyTheSituationOfABeforeAfterTableStandsWithoutItsColumnName(): void
    {
        self::assertSame(
            [['Before: any file', 'After: only images', 'Reason: less risk']],
            (new ExplanationTable(['Before', 'After', 'Reason'], [['any file', 'only images', 'less risk']]))->stacked(),
        );
        self::assertSame(
            [['Upload', 'Before = After: any file']],
            (new ExplanationTable(['Situation', 'Before', 'After'], [['Upload', 'any file', 'any file']]))->stacked(),
        );
    }

    public function testARowThatOnlyLooksFilledIsLeftOut(): void
    {
        $this->commit(self::CONFIG);
        $this->cli(self::PLAN);
        $blank = ["\u{3164}", "\u{3164}", "\u{3164}"];
        $this->explain(['blocks' => [
            ['kind' => 'table', 'title' => 'What changes', 'columns' => ['Situation', 'Before', 'After'], 'rows' => [$blank, ['Upload', 'any file', 'only images'], $blank]],
        ]]);
        $human = $this->enter()['human_decision']['brief']['human'];

        self::assertStringContainsString("What changes (1):\n  Upload\n    Before: any file\n    After: only images\nEvidence", implode("\n", $human['lines']));
        self::assertStringContainsString("| --- | --- | --- |\n> | Upload | any file | only images |\n> \n", $human['markdown']);
    }

    /**
     * Saves an explanation of the pending decision, with one block of every kind, as an agent does.
     *
     * @param array<string, mixed> $replace
     */
    private function explain(array $replace = []): void
    {
        $template = json_decode($this->cli(['explain', 'DEMO-1', '--template']), true, 512, JSON_THROW_ON_ERROR);
        $evidence = ['templates/title.php:3'];
        $document = $replace + [
            'title' => 'Foo gets a text for the page title',
            'summary' => "The page title is empty today,\nbecause no class returns its text.\n\nTwo ways exist:\n- a new method, as proposed here\n1. or a new class.",
            'blocks' => [
                ['kind' => 'text', 'title' => 'Why Foo', 'body' => "- Foo already knows the text.\n- It is loaded on every page."],
                ['kind' => 'facts', 'items' => [
                    ['statement' => 'The title template asks for `bar`.', 'basis' => 'code', 'evidence' => $evidence],
                    ['statement' => 'No other class has this name.', 'basis' => 'code', 'evidence' => $evidence],
                ]],
                ['kind' => 'assumptions', 'title' => 'Where it is used', 'items' => [['statement' => 'Only the title needs it.', 'evidence' => []]]],
                ['kind' => 'unknowns', 'items' => [
                    ['statement' => 'How long the text may be.', 'blocking' => false],
                    ['statement' => 'Should the text be translated?', 'blocking' => true],
                ]],
                ['kind' => 'diagram', 'title' => 'Before and after', 'mermaid' => "flowchart LR\n  a[Foo] -->|new| b[bar]", 'evidence' => []],
                ['kind' => 'alternatives', 'items' => [
                    ['id' => 'method', 'label' => 'Method', 'summary' => 'One line in Foo.', 'consequences' => ['No new file.', 'Foo grows'], 'evidence' => []],
                    ['id' => 'class', 'label' => 'Class', 'summary' => 'A new file.', 'consequences' => [], 'evidence' => []],
                ]],
                ['kind' => 'table', 'title' => 'What changes', 'columns' => ['Situation', 'Before', 'After'], 'rows' => [['The page title', 'empty', 'the text of `bar`'], ['Pages without a title', '`a|b`', '`a|b`']]],
                ['kind' => 'table', 'title' => 'Sizes', 'columns' => ['Way', 'Files'], 'rows' => array_fill(0, 9, ['method', '1'])],
                ['kind' => 'preference', 'alternative' => 'method', 'reason' => 'It is smaller.', 'evidence' => $evidence],
            ],
        ] + $template;
        file_put_contents($this->root . '/.agent-loop/explanation.json', json_encode($document, JSON_THROW_ON_ERROR));
        $saved = json_decode($this->cli(['explain', 'DEMO-1', '--from', $this->root . '/.agent-loop/explanation.json', '--save', '--format', 'json']), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('current', $saved['binding']['status']);
    }

    private function head(): string
    {
        return trim((string) shell_exec('git -C ' . escapeshellarg($this->root) . ' rev-parse HEAD'));
    }

    private function commit(string $config): void
    {
        file_put_contents($this->root . '/.agent-loop/init.json', $config);
        $git = 'git -C ' . escapeshellarg($this->root);
        exec("$git init -q && $git config user.email tests@example.test && $git config user.name Tests && $git add -A && $git commit -qm base 2>&1", $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
    }

    /** @param list<string> $arguments */
    private function cli(array $arguments): string
    {
        ob_start();
        try {
            $exit = (new WorkflowCli($this->root))->run($arguments);
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame(0, $exit, $output);

        return $output;
    }

    /**
     * @param list<string> $flags
     * @return array<string, mixed>
     */
    private function enter(array $flags = ['--details']): array
    {
        $decoded = json_decode($this->frontDoor([...$flags, '--format=json']), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /** @param list<string> $flags */
    private function frontDoor(array $flags): string
    {
        ob_start();
        try {
            (new HostFrontDoorApplication($this->root))->run('enter', ['DEMO-1', ...$flags]);
        } finally {
            $output = (string) ob_get_clean();
        }

        return $output;
    }

    /**
     * The entries of a brief, one per line: each wrapped row and each list joined again, empty rows left out.
     *
     * @param array<string, mixed> $brief
     * @return list<string>
     */
    private static function joined(array $brief): array
    {
        return array_values(array_filter(explode("\n", (string) preg_replace('/\n +/', ' ', implode("\n", $brief['lines']))), static fn (string $line): bool => $line !== ''));
    }
}
