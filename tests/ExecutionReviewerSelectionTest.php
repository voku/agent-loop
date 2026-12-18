<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use voku\AgentLoop\Execution\ExecutionContextPolicy;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionProfile;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionStage;
use voku\AgentLoop\Execution\ReviewerCatalog;
use voku\AgentLoop\Run\CanonicalJson;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowExecutionProfileCommand;
use voku\AgentLoop\Workflow\WorkflowPipelineCommand;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;

/**
 * `review.reviewers` (#1511 slice 2): a project selects and orders the reviewers of surgical and standard plans; the
 * plan compiles them into read-only, fresh-context review stages and freezes the selection.
 */
final class ExecutionReviewerSelectionTest extends TestCase
{
    private string $root = '';
    private string $workspace = '';
    private string $enterOutput = '';
    /** @var list<int> */
    private array $enterExits = [];

    protected function tearDown(): void
    {
        if ($this->root === '') {
            return;
        }
        exec('git -C ' . escapeshellarg($this->root) . ' worktree remove --force ' . escapeshellarg($this->workspace) . ' 2>/dev/null');
        exec('rm -rf ' . escapeshellarg($this->root) . ' ' . escapeshellarg($this->workspace));
    }

    public function testSelectingTheStandardReviewersReproducesTheStandardProfile(): void
    {
        $standard = ExecutionProfile::firstParty(ExecutionProfileName::STANDARD);

        self::assertEquals($standard, $standard->withReviewers(['correctness', 'blindspot']));
    }

    public function testReviewersCompileIntoOrderedFreshReadOnlyStagesThatReturnToBuild(): void
    {
        $profile = ExecutionProfile::firstParty(ExecutionProfileName::SURGICAL)->withReviewers(['security', 'correctness', 'performance']);

        self::assertSame(
            ['investigate', 'build', 'pre-review-validation', 'security-review', 'correctness-review', 'performance-review', 'verify'],
            array_map(static fn (ExecutionStage $stage): string => $stage->id, $profile->stages),
        );
        self::assertSame('security-review', $profile->stages[2]->transitions['pass']);
        $next = ['security-review' => 'correctness-review', 'correctness-review' => 'performance-review', 'performance-review' => 'verify'];
        foreach (array_slice($profile->stages, 3, 3) as $stage) {
            self::assertFalse($stage->mayMutate, $stage->id);
            self::assertSame(ExecutionContextPolicy::FRESH_REQUIRED, $stage->contextPolicy, $stage->id);
            self::assertSame(['pass' => $next[$stage->id], 'changes_required' => 'build'], $stage->transitions, $stage->id);
        }
        self::assertSame(['performance-review'], $profile->stages[6]->requires);
        self::assertSame(ExecutionProfileName::SURGICAL, $profile->name);
    }

    #[DataProvider('profilesWithoutAReviewerChain')]
    public function testOnlySurgicalAndStandardTakeAReviewerSelection(ExecutionProfileName $name): void
    {
        $this->expectException(InvalidArgumentException::class);
        ExecutionProfile::firstParty($name)->withReviewers(['correctness']);
    }

    /** @return iterable<string, array{ExecutionProfileName}> */
    public static function profilesWithoutAReviewerChain(): iterable
    {
        yield 'hardened' => [ExecutionProfileName::HARDENED];
        yield 'manual' => [ExecutionProfileName::MANUAL];
    }

    public function testTheProfileRefusesDuplicateAndUnknownReviewers(): void
    {
        $standard = ExecutionProfile::firstParty(ExecutionProfileName::STANDARD);
        foreach ([['correctness', 'correctness'], ['nobody']] as $reviewers) {
            try {
                $standard->withReviewers($reviewers);
                self::fail('Accepted ' . implode(', ', $reviewers));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAConfiguredStandardRunFreezesAndWalksTheSelectedReviewersInOrder(): void
    {
        $this->bootstrap('{"review":{"reviewers":["security","correctness"]}}', 'standard');
        self::assertSame([0, 0, 0, 0], $this->enterExits, $this->enterOutput);

        $plan = (new ExecutionPlanStore($this->root))->load('SUB-1');
        self::assertSame(['security', 'correctness'], $plan->reviewers);
        self::assertNull($plan->reviewAttentionInterval);
        $persisted = $this->persistedPlan();
        self::assertSame(['reviewers' => ['security', 'correctness']], $persisted['review_policy']);

        $this->submit(['--outcome', 'completed']);
        file_put_contents($this->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$x = 1; }\n");
        [$exit, $payload] = $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build', '--auto-verify']);
        self::assertSame(0, $exit, (string) json_encode($payload));
        self::assertSame('security-review', $this->projection()->currentStageId);

        $prompt = (new ExecutionGateway($this->root))->prepareStage('SUB-1', 'security-review')->prompt;
        self::assertStringContainsString('Reviewer: security. ', $prompt);
        self::assertStringContainsString('Use the `code-review-security` skill for this lens', $prompt);

        [$exit, $payload] = $this->submit(['--outcome', 'pass', '--artifact', 'src/Foo.php', '--context-id', 'ctx:security']);
        self::assertSame(0, $exit, (string) json_encode($payload));
        self::assertSame('correctness-review', $this->projection()->currentStageId);
        self::assertStringContainsString('Reviewer: correctness. ', (new ExecutionGateway($this->root))->prepareStage('SUB-1', 'correctness-review')->prompt);
    }

    public function testAReviewerRequestingChangesSendsTheRunBackToBuild(): void
    {
        $this->bootstrap('{"review":{"reviewers":["performance"]}}', 'surgical');
        self::assertSame([0, 0, 0, 0], $this->enterExits, $this->enterOutput);

        $this->submit(['--outcome', 'completed']);
        file_put_contents($this->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$x = 1; }\n");
        $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build', '--auto-verify']);
        self::assertSame('performance-review', $this->projection()->currentStageId);

        [$exit, $payload] = $this->submit(['--outcome', 'changes_required', '--artifact', 'src/Foo.php', '--context-id', 'ctx:performance']);
        self::assertSame(0, $exit, (string) json_encode($payload));
        self::assertSame('build', $this->projection()->currentStageId);
    }

    public function testAnUnconfiguredRunKeepsItsStagesAndGivesEachReviewerItsLens(): void
    {
        $this->bootstrap(null, 'standard');
        self::assertSame([0, 0, 0, 0], $this->enterExits, $this->enterOutput);

        $plan = (new ExecutionPlanStore($this->root))->load('SUB-1');
        self::assertNull($plan->reviewers);
        // A new plan has the preset's stages, with its two reviews as one review round (#1868).
        self::assertEquals(ExecutionProfile::firstParty(ExecutionProfileName::STANDARD)->withReviewRound()->stages, $plan->stages);
        self::assertSame(['correctness-review', 'blindspot-review'], $plan->reviewRound());
        self::assertNotContains('simulated-user-review', array_map(static fn (ExecutionStage $stage): string => $stage->id, $plan->stages), 'simulated-user runs only when selected.');
        self::assertArrayNotHasKey('review_policy', $this->persistedPlan());

        $this->submit(['--outcome', 'completed']);
        self::assertStringNotContainsString('Reviewer: ', (new ExecutionGateway($this->root))->prepareStage('SUB-1', 'build')->prompt, 'A stage outside the catalog gets no lens.');
        file_put_contents($this->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$x = 1; }\n");
        $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build', '--auto-verify']);
        $gateway = new ExecutionGateway($this->root);
        $correctness = $gateway->prepareStage('SUB-1', 'correctness-review')->prompt;
        self::assertStringContainsString('Reviewer: correctness. ' . ReviewerCatalog::focus('correctness'), $correctness);
        self::assertStringContainsString('Use the `agent-loop-code-review` skill', $correctness);
        self::assertStringNotContainsString('Reviewer: blindspot. ', $correctness);

        $this->submit(['--outcome', 'pass', '--context-id', 'ctx:correctness', '--artifact', 'src/Foo.php']);
        $blindspot = $gateway->prepareStage('SUB-1', 'blindspot-review')->prompt;
        self::assertStringContainsString('Reviewer: blindspot. ' . ReviewerCatalog::focus('blindspot'), $blindspot);
        self::assertStringContainsString('Use the `agent-loop-blindspot-review` skill', $blindspot);
    }

    public function testAHardenedRunKeepsItsFixedChainAndFreezesOnlyTheBudget(): void
    {
        $this->bootstrap('{"review":{"attention_every_changes_required":4,"reviewers":["security"]}}', 'hardened');
        self::assertSame([0, 0, 0, 0], $this->enterExits, $this->enterOutput);

        $plan = (new ExecutionPlanStore($this->root))->load('SUB-1');
        self::assertNull($plan->reviewers, 'Hardened is not flattened into a reviewer list.');
        self::assertSame(4, $plan->reviewAttentionInterval);
        self::assertEquals(ExecutionProfile::firstParty(ExecutionProfileName::HARDENED)->stages, $plan->stages);
        self::assertSame(['attention_every_changes_required' => 4], $this->persistedPlan()['review_policy']);
    }

    public function testAManualRunReadsNoReviewers(): void
    {
        $this->bootstrap('{"review":{"reviewers":[]}}', 'manual');

        self::assertSame([0, 0, 0, 0], $this->enterExits, $this->enterOutput);
        self::assertNull((new ExecutionPlanStore($this->root))->load('SUB-1')->reviewers);
    }

    #[DataProvider('invalidReviewers')]
    public function testAnInvalidReviewerSelectionRefusesPlanPreparation(string $reviewers, string $reason): void
    {
        $this->bootstrap('{"review":{"reviewers":' . $reviewers . '}}', 'standard');

        self::assertNotSame(0, $this->enterExits[3], $this->enterOutput);
        self::assertStringContainsString('REVIEW_POLICY_INVALID', $this->enterOutput);
        self::assertStringContainsString($reason, $this->enterOutput);
        self::assertFileDoesNotExist((new ExecutionPlanStore($this->root))->path('SUB-1'), 'No plan may be written from an invalid selection.');
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidReviewers(): iterable
    {
        yield 'explicitly empty' => ['[]', 'select the manual profile'];
        yield 'unknown' => ['["correctness","nobody"]', 'unknown reviewer nobody'];
        yield 'duplicate' => ['["security","security"]', 'reviewer security more than once'];
        yield 'not a string' => ['["correctness",3]', 'review.reviewers[1] must be a reviewer id string'];
        yield 'object' => ['{"first":"correctness"}', 'must be a list of reviewer ids'];
        yield 'string' => ['"correctness"', 'must be a list of reviewer ids'];
    }

    public function testAPersistedPlanWhoseReviewersDisagreeWithItsStagesIsRefused(): void
    {
        $this->bootstrap('{"review":{"reviewers":["security","correctness"]}}', 'standard');
        self::assertSame([0, 0, 0, 0], $this->enterExits, $this->enterOutput);
        $persisted = $this->persistedPlan();
        $persisted['review_policy'] = ['reviewers' => ['correctness', 'security']];
        unset($persisted['digest']);
        $persisted['digest'] = 'sha256:' . hash('sha256', CanonicalJson::pretty($persisted));
        file_put_contents((new ExecutionPlanStore($this->root))->path('SUB-1'), json_encode($persisted, JSON_THROW_ON_ERROR));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('reviewers must match its review stages');
        (new ExecutionPlanStore($this->root))->load('SUB-1');
    }

    public function testAPersistedPlanNamingAnUnknownReviewerIsRefused(): void
    {
        $this->bootstrap('{"review":{"reviewers":["security"]}}', 'standard');
        self::assertSame([0, 0, 0, 0], $this->enterExits, $this->enterOutput);
        $persisted = $this->persistedPlan();
        $persisted['review_policy'] = ['reviewers' => ['nobody']];
        file_put_contents((new ExecutionPlanStore($this->root))->path('SUB-1'), json_encode($persisted, JSON_THROW_ON_ERROR));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('review_policy');
        (new ExecutionPlanStore($this->root))->load('SUB-1');
    }

    public function testTheSelectableIndependentVerificationIsAReviewStageDistinctFromHardeneds(): void
    {
        $profile = ExecutionProfile::firstParty(ExecutionProfileName::STANDARD)->withReviewers(['independent-verification']);
        $hardened = ExecutionProfile::firstParty(ExecutionProfileName::HARDENED);

        self::assertSame('independent-verification-review', $profile->stages[3]->id);
        self::assertContains('review', ReviewerCatalog::role('independent-verification')->requiredCapabilities);
        self::assertNotContains('independent-verification-review', array_map(static fn ($role): string => $role->id, $hardened->roles));
    }

    public function testASelectedSimulatedUserCompilesOneReadOnlyStageWhosePromptNamesItsSkillAndLimits(): void
    {
        $this->bootstrap('{"review":{"reviewers":["correctness","simulated-user"]}}', 'standard');
        self::assertSame([0, 0, 0, 0], $this->enterExits, $this->enterOutput);

        $plan = (new ExecutionPlanStore($this->root))->load('SUB-1');
        self::assertSame(['correctness', 'simulated-user'], $plan->reviewers);
        $stages = array_values(array_filter($plan->stages, static fn (ExecutionStage $stage): bool => $stage->id === 'simulated-user-review'));
        self::assertCount(1, $stages);
        self::assertFalse($stages[0]->mayMutate);
        self::assertSame(ExecutionContextPolicy::FRESH_REQUIRED, $stages[0]->contextPolicy);
        self::assertEquals(['pass' => 'verify', 'changes_required' => 'build'], $stages[0]->transitions);

        $this->submit(['--outcome', 'completed']);
        file_put_contents($this->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$x = 1; }\n");
        $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build', '--auto-verify']);
        $this->submit(['--outcome', 'pass', '--artifact', 'src/Foo.php', '--context-id', 'ctx:correctness']);
        self::assertSame('simulated-user-review', $this->projection()->currentStageId);

        $prompt = (new ExecutionGateway($this->root))->prepareStage('SUB-1', 'simulated-user-review')->prompt;
        // The generic read-only line is still there; the lens must override it explicitly, not silently contradict it.
        self::assertStringContainsString('Do not return blocked or fail only because you could not run it here.', $prompt);
        self::assertStringContainsString('Reviewer: simulated-user. ', $prompt);
        self::assertStringContainsString('Use the `simulated-user-testing` skill for this lens', $prompt);
        foreach (['goal-only brief', 'isolated environment with synthetic data', 'changing nothing in the candidate', 'Submit `blocked` when this host cannot run or reach the software or the simulation is inconclusive, never `pass`', '`changes_required` only for a Contract defect', 'advisory usability notes as observations of a `pass`', 'does not apply to this lens: a simulation that exercised nothing is `blocked`', 'LLM-simulated', 'does not replace acceptance validation'] as $limit) {
            self::assertStringContainsString($limit, $prompt);
        }
    }

    public function testASelectedEngineeringLensCompilesOneReadOnlyStageWhosePromptNamesItsFocusAndSkill(): void
    {
        $this->bootstrap('{"review":{"reviewers":["type-safety"]}}', 'surgical');
        self::assertSame([0, 0, 0, 0], $this->enterExits, $this->enterOutput);

        $plan = (new ExecutionPlanStore($this->root))->load('SUB-1');
        self::assertSame(['type-safety'], $plan->reviewers);
        $stages = array_values(array_filter($plan->stages, static fn (ExecutionStage $stage): bool => $stage->id === 'type-safety-review'));
        self::assertCount(1, $stages);
        self::assertFalse($stages[0]->mayMutate);
        self::assertSame(ExecutionContextPolicy::FRESH_REQUIRED, $stages[0]->contextPolicy);

        $this->submit(['--outcome', 'completed']);
        file_put_contents($this->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$x = 1; }\n");
        $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build', '--auto-verify']);
        self::assertSame('type-safety-review', $this->projection()->currentStageId);

        $prompt = (new ExecutionGateway($this->root))->prepareStage('SUB-1', 'type-safety-review')->prompt;
        self::assertStringContainsString('Reviewer: type-safety. ' . ReviewerCatalog::focus('type-safety'), $prompt);
        self::assertStringContainsString('Use the `code-review-type-safety` skill for this lens', $prompt);
    }

    public function testATaskOverrideCanSelectAnEngineeringLens(): void
    {
        $this->bootstrap(null, 'standard', ['--reviewers', 'correctness,simplicity']);
        self::assertSame([0, 0, 0, 0], $this->enterExits, $this->enterOutput);

        $plan = (new ExecutionPlanStore($this->root))->load('SUB-1');
        self::assertSame(['correctness', 'simplicity'], $plan->reviewers);
        $stages = array_values(array_filter($plan->stages, static fn (ExecutionStage $stage): bool => $stage->id === 'simplicity-review'));
        self::assertCount(1, $stages);
        self::assertFalse($stages[0]->mayMutate);
        self::assertSame(ExecutionContextPolicy::FRESH_REQUIRED, $stages[0]->contextPolicy);
    }

    /** @return iterable<string, array{string, string}> */
    public static function engineeringLenses(): iterable
    {
        yield 'error-handling' => ['error-handling', 'code-review-error-handling'];
        yield 'simplicity' => ['simplicity', 'code-review-simplicity'];
        yield 'type-safety' => ['type-safety', 'code-review-type-safety'];
    }

    #[DataProvider('engineeringLenses')]
    public function testShippedEngineeringLensesAreSelectableRequirableReadOnlyReviewers(string $id, string $skill): void
    {
        self::assertContains($id, ReviewerCatalog::availableIds());
        self::assertTrue(ReviewerCatalog::isRequirable($id));
        self::assertSame($skill, ReviewerCatalog::skill($id));
        $role = ReviewerCatalog::role($id);
        self::assertSame($id . '-review', $role->id);
        self::assertFalse($role->mayMutate);
        self::assertSame(['inspect', 'review'], $role->requiredCapabilities);
        self::assertSame($id, ReviewerCatalog::idForRole($id . '-review'));
        self::assertStringContainsString('changes_required only for a Contract defect', ReviewerCatalog::focus($id), 'A lens never turns a preference into a blocker.');
    }

    public function testAHardenedPlanCannotCarryAReviewerSelection(): void
    {
        $this->bootstrap('{"review":{"attention_every_changes_required":4}}', 'hardened');
        self::assertSame([0, 0, 0, 0], $this->enterExits, $this->enterOutput);
        $persisted = $this->persistedPlan();
        $persisted['review_policy'] = ['attention_every_changes_required' => 4, 'reviewers' => ['correctness', 'blindspot']];
        unset($persisted['digest']);
        $persisted['digest'] = 'sha256:' . hash('sha256', CanonicalJson::pretty($persisted));
        file_put_contents((new ExecutionPlanStore($this->root))->path('SUB-1'), json_encode($persisted, JSON_THROW_ON_ERROR));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Only surgical and standard');
        (new ExecutionPlanStore($this->root))->load('SUB-1');
    }

    public function testSimulatedUserIsASelectableReadOnlyReviewerWithItsShippedSkill(): void
    {
        self::assertContains('simulated-user', ReviewerCatalog::availableIds());
        self::assertSame('simulated-user-testing', ReviewerCatalog::skill('simulated-user'));
        $role = ReviewerCatalog::role('simulated-user');
        self::assertSame('simulated-user-review', $role->id);
        self::assertFalse($role->mayMutate, 'verify is a declared capability, not mutation authority.');
        self::assertSame(['inspect', 'review', 'verify'], $role->requiredCapabilities);
        self::assertFalse(ReviewerCatalog::isRequirable('simulated-user'), 'Advisory: selectable, never required.');
        self::assertSame(array_values(array_diff(ReviewerCatalog::availableIds(), ['simulated-user'])), ReviewerCatalog::requirableIds());
        self::assertSame([], ReviewerCatalog::promptLines('builder'));
    }

    /** @param list<string> $profileOptions */
    private function bootstrap(?string $initJson, string $profile, array $profileOptions = []): void
    {
        $suffix = bin2hex(random_bytes(5));
        $this->root = sys_get_temp_dir() . '/agent-loop-reviewers-' . $suffix;
        $this->workspace = sys_get_temp_dir() . '/agent-loop-reviewers-ws-' . $suffix;
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . '/.gitignore', $initJson === null ? "/.agent-loop/\n/vendor/\n" : "/.agent-loop/*\n!/.agent-loop/init.json\n/vendor/\n");
        if ($initJson !== null) {
            file_put_contents($this->root . '/.agent-loop/init.json', $initJson);
        }
        $this->git($this->root, 'init', '-q');
        $this->git($this->root, 'config', 'user.email', 'x@y.test');
        $this->git($this->root, 'config', 'user.name', 'X');
        $this->git($this->root, 'add', '.');
        $this->git($this->root, 'commit', '-qm', 'base');
        $base = $this->git($this->root, 'rev-parse', 'HEAD');
        $this->git($this->root, 'worktree', 'add', '-q', '--detach', $this->workspace, $base);

        ob_start();
        try {
            $this->enterExits = [
                (new WorkflowPlanCommand($this->root))->run([
                    'SUB-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Change Foo.',
                    '--validation', 'php -l src/Foo.php', '--base-commit', $base,
                ]),
                (new WorkflowApproveCommand($this->root))->run(['SUB-1', '--revision', '1', '--by', 'approver']),
                (new WorkflowExecutionProfileCommand($this->root))->run(['SUB-1', '--profile', $profile, ...$profileOptions, '--by', 'approver']),
                (new HostFrontDoorCommand($this->root))->run('enter', ['SUB-1', '--format=json']),
            ];
        } finally {
            $this->enterOutput = (string) ob_get_clean();
        }
    }

    /** @return array<string, mixed> */
    private function persistedPlan(): array
    {
        $persisted = json_decode((string) file_get_contents((new ExecutionPlanStore($this->root))->path('SUB-1')), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($persisted);

        /** @var array<string, mixed> $persisted */
        return $persisted;
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{0: int, 1: stdClass}
     */
    private function submit(array $arguments): array
    {
        $level = ob_get_level();
        ob_start();
        try {
            $exit = (new WorkflowPipelineCommand($this->root))->run([
                'submit', 'SUB-1', ...$arguments, '--workspace', $this->workspace, '--format=json',
            ]);
            $output = (string) ob_get_clean();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
        $decoded = json_decode($output, false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $decoded);

        return [$exit, $decoded];
    }

    private function projection(): \voku\AgentLoop\Execution\ExecutionProjection
    {
        return (new ExecutionGateway($this->root))->projection('SUB-1');
    }

    private function git(string $directory, string ...$arguments): string
    {
        exec('git -C ' . escapeshellarg($directory) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));

        return trim(implode("\n", $output));
    }
}
