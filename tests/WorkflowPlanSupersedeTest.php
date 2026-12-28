<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;
use voku\AgentSession\SessionStatus;
use voku\AgentSession\SessionStore;

final class WorkflowPlanSupersedeTest extends TestCase
{
    private const array NON_GOALS_OF_QUICK = ['No architectural refactoring', 'No modifications outside declared fast-path scope', 'No breaking changes'];
    private const array CRITERIA_OF_QUICK = ['Surgical change applied within declared fast-path scope', 'Required verification passes'];

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-plan-supersede-' . bin2hex(random_bytes(5));
        if (!mkdir($this->root, 0o775, true) && !is_dir($this->root)) {
            throw new RuntimeException('Unable to create supersession fixture root.');
        }
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testPlanRefusesToReviseAnActiveGovernedSessionWithoutExplicitSupersession(): void
    {
        $contracts = $this->approvedContract();
        $sessions = new SessionStore();
        $session = $sessions->create((new ProjectLayout($this->root))->sessionsRoot(), 'SUPERSEDE-1', by: 'agent');

        ob_start();
        try {
            $exit = (new WorkflowPlanCommand($this->root))->run(self::revisionArguments());
        } finally {
            ob_end_clean();
        }

        self::assertSame(1, $exit);
        self::assertSame(SessionStatus::ACTIVE, $sessions->load(dirname($session->path), $session->id)->status);
        $contract = $contracts->load('SUPERSEDE-1');
        self::assertSame(1, $contract->revision);
        self::assertSame(TaskContract::APPROVED, $contract->status);
    }

    public function testExplicitSupersessionRetiresWorkingSessionAndCreatesUnapprovedCandidateRevisionWithoutDroppingGovernance(): void
    {
        $contracts = $this->approvedContract();
        $sessions = new SessionStore();
        $session = $sessions->create((new ProjectLayout($this->root))->sessionsRoot(), 'SUPERSEDE-1', by: 'agent');

        ob_start();
        try {
            $exit = (new WorkflowPlanCommand($this->root))->run([
                ...self::revisionArguments(),
                '--supersede',
            ]);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertSame(0, $exit);
        self::assertSame(SessionStatus::DROPPED, $sessions->load(dirname($session->path), $session->id)->status);

        $candidate = $contracts->load('SUPERSEDE-1');
        self::assertSame(2, $candidate->revision);
        self::assertSame(TaskContract::CANDIDATE, $candidate->status);
        self::assertSame('Revised intent after L2 rejection.', $candidate->goal);
        self::assertSame(['src/Foo.php'], $candidate->scope);
        self::assertSame(['composer ci'], $candidate->validation);
        self::assertSame(['Do not remove the selected policy.'], $candidate->nonGoals);
        self::assertSame('base-sha', $candidate->baseCommit);
        self::assertSame(['risk:high'], $candidate->tags);
        self::assertSame(['Parser::parse'], $candidate->behaviorAnchors);
        self::assertSame('skills/operational-prompting/operating-prompts.json', $candidate->operatingPromptManifest);
        self::assertSame([[
            'id' => 'coverage-mutation',
            'arguments' => ['minimum_percentage_points' => 10],
        ]], $candidate->operatingPrompts);
        self::assertSame(['Preserve the selected L2 policy.'], $candidate->acceptanceCriteria);
        self::assertNull($candidate->approvedBy);
        self::assertNull($candidate->approvedAt);
        self::assertStringContainsString('candidate Contract superseded', $output);
        self::assertStringContainsString('agent-loop workflow approve SUPERSEDE-1 --revision 2 --by <named-actor>', $output);
        self::assertSame('planner', $candidate->plannedBy);
    }

    public function testSupersedeCannotCreateAFirstContract(): void
    {
        ob_start();
        try {
            $exit = (new WorkflowPlanCommand($this->root))->run([
                ...self::revisionArguments(),
                '--supersede',
            ]);
        } finally {
            ob_end_clean();
        }

        self::assertSame(1, $exit);
        self::assertNull((new TaskContractStore($this->root))->find('SUPERSEDE-1'));
    }

    public function testScopeOnlySupersessionPreservesApprovedIntentAndStillRequiresHumanApproval(): void
    {
        $contracts = $this->approvedContract();
        $sessions = new SessionStore();
        $session = $sessions->create((new ProjectLayout($this->root))->sessionsRoot(), 'SUPERSEDE-1', by: 'agent');

        ob_start();
        $exit = (new WorkflowPlanCommand($this->root))->run([
            'SUPERSEDE-1', '--by', 'planner', '--supersede',
            '--add-scope', 'tests/FooTest.php',
            '--add-scope', 'src/Helpers.php',
            '--format=json',
        ]);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exit);
        self::assertSame(SessionStatus::DROPPED, $sessions->load(dirname($session->path), $session->id)->status);

        $candidate = $contracts->load('SUPERSEDE-1');
        self::assertSame(2, $candidate->revision);
        self::assertSame(TaskContract::CANDIDATE, $candidate->status);
        self::assertSame(['src/Foo.php', 'tests/FooTest.php', 'src/Helpers.php'], $candidate->scope);
        self::assertSame('Original approved intent.', $candidate->goal);
        self::assertSame(['composer ci'], $candidate->validation);
        self::assertSame(['Do not remove the selected policy.'], $candidate->nonGoals);
        self::assertSame('base-sha', $candidate->baseCommit);
        self::assertSame(['risk:high'], $candidate->tags);
        self::assertSame(['Parser::parse'], $candidate->behaviorAnchors);
        self::assertSame('skills/operational-prompting/operating-prompts.json', $candidate->operatingPromptManifest);
        self::assertSame([['id' => 'coverage-mutation', 'arguments' => ['minimum_percentage_points' => 10]]], $candidate->operatingPrompts);
        self::assertSame(['Preserve the selected L2 policy.'], $candidate->acceptanceCriteria);
        self::assertNull($candidate->approvedBy);
        self::assertNull($candidate->approvedAt);

        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertSame('superseded', $result['action']);
        self::assertSame('decision_required', $result['next_action_kind']);
        self::assertSame('agent-loop workflow approve SUPERSEDE-1 --revision 2 --by <named-actor>' . ApprovalCommandDigest::suffix($this->root, 'SUPERSEDE-1'), $result['next_action']);
    }

    public function testScopeOnlyNoopRefusesToReviseOrDropActiveSession(): void
    {
        $contracts = $this->approvedContract();
        $sessions = new SessionStore();
        $session = $sessions->create((new ProjectLayout($this->root))->sessionsRoot(), 'SUPERSEDE-1', by: 'agent');

        ob_start();
        $exit = (new WorkflowPlanCommand($this->root))->run([
            'SUPERSEDE-1', '--by', 'planner', '--supersede', '--add-scope', 'src/Foo.php',
        ]);
        ob_end_clean();

        self::assertSame(1, $exit);
        self::assertSame(SessionStatus::ACTIVE, $sessions->load(dirname($session->path), $session->id)->status);
        self::assertSame(1, $contracts->load('SUPERSEDE-1')->revision);
        self::assertSame(TaskContract::APPROVED, $contracts->load('SUPERSEDE-1')->status);
    }

    public function testScopeOnlyRejectsMissingSupersedeMixedInputsAndTraversalWithoutRevising(): void
    {
        $contracts = $this->approvedContract();
        $cases = [
            ['SUPERSEDE-1', '--by', 'planner', '--add-scope', 'tests/FooTest.php'],
            ['SUPERSEDE-1', '--by', 'planner', '--supersede', '--add-scope', '../private/secrets.php'],
            ['SUPERSEDE-1', '--by', 'planner', '--supersede', '--add-scope', 'tests/FooTest.php', '--scope', 'src/'],
            ['SUPERSEDE-1', '--by', 'planner', '--supersede', '--add-scope', 'tests/FooTest.php', '--goal', 'Different goal'],
        ];

        foreach ($cases as $args) {
            ob_start();
            $exit = (new WorkflowPlanCommand($this->root))->run($args);
            ob_end_clean();
            self::assertSame(1, $exit);
            self::assertSame(1, $contracts->load('SUPERSEDE-1')->revision);
            self::assertSame(TaskContract::APPROVED, $contracts->load('SUPERSEDE-1')->status);
        }
    }

    public function testScopeOnlyCannotInventFirstContract(): void
    {
        ob_start();
        $exit = (new WorkflowPlanCommand($this->root))->run([
            'SUPERSEDE-1', '--by', 'planner', '--supersede', '--add-scope', 'tests/FooTest.php',
        ]);
        ob_end_clean();

        self::assertSame(1, $exit);
        self::assertNull((new TaskContractStore($this->root))->find('SUPERSEDE-1'));
    }

    public function testSupersedeWithoutTagsLeavesTheFastPathButKeepsOtherTags(): void
    {
        $contracts = $this->approvedContract(['fast_path', 'micro_task', 'surgical', 'risk:high']);

        ob_start();
        try {
            $exit = (new WorkflowPlanCommand($this->root))->run([...self::revisionArguments(), '--supersede']);
        } finally {
            ob_end_clean();
        }

        self::assertSame(0, $exit);
        self::assertSame(['risk:high'], $contracts->load('SUPERSEDE-1')->tags);
    }

    public function testSupersedeThatRestatesTheFastPathTagKeepsIt(): void
    {
        $contracts = $this->approvedContract(['fast_path', 'micro_task', 'surgical']);

        ob_start();
        try {
            $exit = (new WorkflowPlanCommand($this->root))->run([...self::revisionArguments(), '--supersede', '--tag', 'fast_path']);
        } finally {
            ob_end_clean();
        }

        self::assertSame(0, $exit);
        self::assertSame(['fast_path'], $contracts->load('SUPERSEDE-1')->tags);
    }

    /**
     * `quick` writes three non-goals that nobody stated. A revision that leaves the fast path must not show them to
     * the person who approves it; what the caller wrote stays.
     *
     * @param list<string> $extra
     * @param list<string> $expected
     */
    #[DataProvider('revisionsOfAQuickContract')]
    public function testOnlyTheNonGoalsOfQuickStayBehindOnTheFastPath(array $extra, array $expected): void
    {
        $contracts = $this->approvedContract(TaskContract::FAST_PATH_TAGS, [...self::NON_GOALS_OF_QUICK, 'Keep the CLI.']);

        ob_start();
        try {
            $exit = (new WorkflowPlanCommand($this->root))->run([...self::revisionArguments(), '--supersede', ...$extra]);
        } finally {
            ob_end_clean();
        }

        self::assertSame(0, $exit);
        self::assertSame($expected, $contracts->load('SUPERSEDE-1')->nonGoals);
    }

    /** @return iterable<string, array{list<string>, list<string>}> */
    public static function revisionsOfAQuickContract(): iterable
    {
        yield 'leaves the fast path' => [[], ['Keep the CLI.']];
        yield 'the caller states one again' => [['--non-goal', 'No breaking changes'], ['No breaking changes']];
        yield 'stays on the fast path' => [['--tag', 'fast_path'], [...self::NON_GOALS_OF_QUICK, 'Keep the CLI.']];
    }

    /**
     * `quick` also writes two acceptance criteria. The first is not true without the fast path, and neither says
     * anything about the goal. An observation cannot stay without its criterion.
     *
     * @param list<string> $arguments
     * @param list<string> $expectedCriteria
     * @param list<string> $expectedObserved
     */
    #[DataProvider('criteriaOfARevisedQuickContract')]
    public function testOnlyTheCriteriaOfQuickStayBehindOnTheFastPath(array $arguments, array $expectedCriteria, array $expectedObserved): void
    {
        $contracts = $this->approvedContract(
            TaskContract::FAST_PATH_TAGS,
            acceptanceCriteria: [...self::CRITERIA_OF_QUICK, 'Foo is fixed.'],
            acceptanceObservations: [
                ['acceptance' => 'Required verification passes', 'validations' => ['composer ci']],
                ['acceptance' => 'Foo is fixed.', 'validations' => ['composer ci']],
            ],
        );

        ob_start();
        try {
            $exit = (new WorkflowPlanCommand($this->root))->run($arguments);
        } finally {
            ob_end_clean();
        }

        self::assertSame(0, $exit);
        $revised = $contracts->load('SUPERSEDE-1');
        self::assertSame(2, $revised->revision);
        self::assertSame($expectedCriteria, $revised->acceptanceCriteria);
        self::assertSame($expectedObserved, array_column($revised->acceptanceObservations, 'acceptance'));
    }

    /** @return iterable<string, array{list<string>, list<string>, list<string>}> */
    public static function criteriaOfARevisedQuickContract(): iterable
    {
        $replan = [...self::revisionArguments(), '--supersede'];

        yield 'leaves the fast path' => [$replan, ['Foo is fixed.'], ['Foo is fixed.']];
        yield 'leaves the fast path through --add-scope' => [
            ['SUPERSEDE-1', '--by', 'planner', '--supersede', '--add-scope', 'src/Bar.php'],
            ['Foo is fixed.'],
            ['Foo is fixed.'],
        ];
        yield 'the caller states one again' => [[...$replan, '--acceptance', 'Required verification passes'], ['Required verification passes'], []];
        yield 'stays on the fast path' => [
            [...$replan, '--tag', 'fast_path'],
            [...self::CRITERIA_OF_QUICK, 'Foo is fixed.'],
            ['Required verification passes', 'Foo is fixed.'],
        ];
    }

    /**
     * @param list<string> $tags
     * @param list<string> $nonGoals
     * @param list<string> $acceptanceCriteria
     * @param list<array{acceptance: string, validations: list<string>}> $acceptanceObservations
     */
    private function approvedContract(
        array $tags = ['risk:high'],
        array $nonGoals = ['Do not remove the selected policy.'],
        array $acceptanceCriteria = ['Preserve the selected L2 policy.'],
        array $acceptanceObservations = [],
    ): TaskContractStore {
        $contracts = new TaskContractStore($this->root);
        $contracts->create(
            'SUPERSEDE-1',
            'Original approved intent.',
            ['src/Foo.php'],
            $nonGoals,
            ['composer ci'],
            'planner',
            baseCommit: 'base-sha',
            tags: $tags,
            behaviorAnchors: ['Parser::parse'],
            operatingPromptManifest: 'skills/operational-prompting/operating-prompts.json',
            operatingPrompts: [[
                'id' => 'coverage-mutation',
                'arguments' => ['minimum_percentage_points' => 10],
            ]],
            acceptanceCriteria: $acceptanceCriteria,
            acceptanceObservations: $acceptanceObservations,
        );
        $contracts->approve('SUPERSEDE-1', 'approver', $contracts->load('SUPERSEDE-1')->revision);

        return $contracts;
    }

    /** @return list<string> */
    private static function revisionArguments(): array
    {
        return [
            'SUPERSEDE-1',
            '--by', 'planner',
            '--file', 'src/Foo.php',
            '--goal', 'Revised intent after L2 rejection.',
            '--validation', 'composer ci',
        ];
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
