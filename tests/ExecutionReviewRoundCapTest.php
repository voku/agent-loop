<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use voku\AgentLoop\Execution\AttentionKind;
use voku\AgentLoop\Execution\AttentionResolution;
use voku\AgentLoop\Execution\AttentionResolutionStore;
use voku\AgentLoop\Execution\ExecutionFlowProjector;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\CanonicalJson;
use voku\AgentLoop\Run\RunVerificationReceipt;
use voku\AgentLoop\Workflow\DecisionHistory;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\ProcessReviewCommand;
use voku\AgentLoop\Workflow\ReviewAcknowledgement;
use voku\AgentLoop\Workflow\TaskTimeline;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowExecutionProfileCommand;
use voku\AgentLoop\Workflow\WorkflowHistoryCommand;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionService;
use voku\AgentLoop\Workflow\WorkflowPipelineCommand;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;

/**
 * A governed Run may send at most two review rounds back to build; every third `changes_required` opens human Attention.
 */
final class ExecutionReviewRoundCapTest extends TestCase
{
    private string $root;
    private string $workspace;
    private string $base;
    private string $enterOutput = '';
    /** @var list<int> */
    private array $enterExits = [];

    protected function setUp(): void
    {
        $this->bootstrap(null);
        self::assertSame([0, 0, 0, 0], $this->enterExits, $this->enterOutput);
    }

    /** @param string|null $initJson `.agent-loop/init.json` committed in the Contract base commit, or none */
    private function bootstrap(?string $initJson): void
    {
        $suffix = bin2hex(random_bytes(5));
        $this->root = sys_get_temp_dir() . '/agent-loop-review-cap-' . $suffix;
        $this->workspace = sys_get_temp_dir() . '/agent-loop-review-cap-ws-' . $suffix;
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
        $this->base = $this->git($this->root, 'rev-parse', 'HEAD');
        $this->git($this->root, 'worktree', 'add', '-q', '--detach', $this->workspace, $this->base);

        ob_start();
        try {
            $planned = (new WorkflowPlanCommand($this->root))->run([
                'SUB-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Change Foo.',
                '--validation', 'php -l src/Foo.php', '--base-commit', $this->base,
            ]);
            if ($initJson !== null && trim($initJson) === '') {
                // An empty committed init.json fails closed to the developer interview round; a human waives it so the
                // Run reaches the plan preparation this test is about.
                (new WorkflowHumanDecisionService($this->root))->waiveInterviewQuestion('SUB-1', 'all', 'Fixture: no business rule is in question.', 'approver');
            }
            $exits = [
                $planned,
                (new WorkflowApproveCommand($this->root))->run(['SUB-1', '--revision', '1', '--by', 'approver']),
                (new WorkflowExecutionProfileCommand($this->root))->run(['SUB-1', '--profile', 'surgical', '--by', 'approver']),
                (new HostFrontDoorCommand($this->root))->run('enter', ['SUB-1', '--format=json']),
            ];
        } finally {
            $output = (string) ob_get_clean();
        }
        $this->enterOutput = $output;
        $this->enterExits = $exits;
        if ($exits !== [0, 0, 0, 0]) {
            return;
        }

        [$exit] = $this->submit(['--outcome', 'completed']);
        self::assertSame(0, $exit);
        self::assertSame('build', $this->projection()->currentStageId);
    }

    private function restartWith(?string $initJson): void
    {
        $this->tearDown();
        $this->bootstrap($initJson);
    }

    protected function tearDown(): void
    {
        exec('git -C ' . escapeshellarg($this->root) . ' worktree remove --force ' . escapeshellarg($this->workspace) . ' 2>/dev/null');
        exec('rm -rf ' . escapeshellarg($this->root) . ' ' . escapeshellarg($this->workspace));
    }

    public function testReviewRequestingChangesSendsTheRunBackToBuildUntilTheCap(): void
    {
        $this->changeWorkspace();
        for ($round = 1; $round < ExecutionStateStore::MAX_REVIEW_ROUNDS; ++$round) {
            $this->buildAndRequestChanges($round);
            self::assertSame('build', $this->projection()->currentStageId, 'round ' . $round);
            self::assertNull($this->projection()->attention);
        }
    }

    public function testTheCappedRoundOpensHumanAttentionInsteadOfReopeningBuild(): void
    {
        $this->changeWorkspace();
        for ($round = 1; $round <= ExecutionStateStore::MAX_REVIEW_ROUNDS; ++$round) {
            $this->buildAndRequestChanges($round);
        }

        $projection = $this->projection();
        self::assertNotNull($projection->attention);
        self::assertSame(AttentionKind::REVIEW_CHANGES_REQUIRED, $projection->attention->kind);
        self::assertSame('review', $projection->currentStageId, 'The Run must not silently continue past the cap.');
        self::assertStringContainsString('human decides', $projection->attention->message);
    }

    public function testNoFurtherResultIsAcceptedWhileTheCapAttentionIsPending(): void
    {
        $this->changeWorkspace();
        for ($round = 1; $round <= ExecutionStateStore::MAX_REVIEW_ROUNDS; ++$round) {
            $this->buildAndRequestChanges($round);
        }

        [$exit, $payload] = $this->submit(['--outcome', 'pass', '--artifact', 'src/Foo.php', '--context-id', 'ctx:review-late']);

        self::assertNotSame(0, $exit);
        self::assertStringContainsString('waiting for attention', json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertSame('review', $this->projection()->currentStageId);
    }

    public function testResolvingTheCapAttentionLetsLaterRoundsReachBuildUntilTheNextCap(): void
    {
        $this->changeWorkspace();
        for ($round = 1; $round <= ExecutionStateStore::MAX_REVIEW_ROUNDS; ++$round) {
            $this->buildAndRequestChanges($round);
        }
        $attention = $this->projection()->attention;
        self::assertNotNull($attention);
        $plan = (new ExecutionPlanStore($this->root))->load('SUB-1');
        (new AttentionResolutionStore($this->root))->record($plan, $attention, $this->projection()->currentAttempt, 'lars');
        (new ExecutionGateway($this->root))->resolveAttention('SUB-1', $attention->id);
        self::assertNull($this->projection()->attention);
        // The review requested changes; once a human resolves the cap, the Run
        // follows that request back to build instead of re-judging the old candidate.
        self::assertSame('build', $this->projection()->currentStageId, 'After a human decision the Run must reach build to take the fix.');
        self::assertSame(ExecutionStateStore::MAX_REVIEW_ROUNDS + 1, $this->projection()->currentAttempt);

        // A fix made after the Attention becomes the next candidate.
        file_put_contents($this->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$y = 2; }\n");
        [$exit, $payload] = $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build-after', '--auto-verify']);
        self::assertSame(0, $exit, (string) json_encode($payload));
        self::assertSame('review', $this->projection()->currentStageId);
    }

    public function testTheHumanResponseReachesTheBuildStageTheResolutionRoutesTo(): void
    {
        $this->changeWorkspace();
        for ($round = 1; $round <= ExecutionStateStore::MAX_REVIEW_ROUNDS; ++$round) {
            $this->buildAndRequestChanges($round);
        }
        $attention = $this->projection()->attention;
        self::assertNotNull($attention);

        $resumed = (new WorkflowHumanDecisionService($this->root))
            ->resolveAttention('SUB-1', $attention->id, 'lars', 'Split Foo into two classes before the next review.');
        self::assertSame('build', $resumed->currentStageId);

        $gateway = new ExecutionGateway($this->root);
        $bundle = $gateway->prepareStage('SUB-1', 'build');
        self::assertSame('Split Foo into two classes before the next review.', $bundle->attentionResolution?->response);
        self::assertStringContainsString('Split Foo into two classes before the next review.', $bundle->prompt);
        // The capped review's own findings are the build's prior handoff, not an older round's.
        self::assertNotNull($bundle->priorHandoff);
        self::assertSame('review', $bundle->priorHandoff->fromStage);
        self::assertSame($this->projection()->candidateRevision, $bundle->priorHandoff->candidateRevision);
        self::assertSame(ExecutionStateStore::MAX_REVIEW_ROUNDS, $this->reviewHandoffCount());

        // The same human decision also reaches the next review (e.g. "accept as out of scope"), once.
        [$exit, $payload] = $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build-after-cap', '--auto-verify']);
        self::assertSame(0, $exit, (string) json_encode($payload));
        $review = $gateway->prepareStage('SUB-1', 'review');
        self::assertSame('Split Foo into two classes before the next review.', $review->attentionResolution?->response);
        [$exit, $payload] = $this->submit(['--outcome', 'changes_required', '--artifact', 'src/Foo.php', '--context-id', 'ctx:review-after-cap']);
        self::assertSame(0, $exit, (string) json_encode($payload));
        self::assertNull($gateway->prepareStage('SUB-1', 'build')->attentionResolution, 'The response is not carried beyond the next review.');
    }

    public function testCappedReviewResponseSurvivesASeparateBuildClarification(): void
    {
        $this->changeWorkspace();
        for ($round = 1; $round <= ExecutionStateStore::MAX_REVIEW_ROUNDS; ++$round) {
            $this->buildAndRequestChanges($round);
        }
        $reviewAttention = $this->projection()->attention;
        self::assertNotNull($reviewAttention);
        (new WorkflowHumanDecisionService($this->root))->resolveAttention(
            'SUB-1',
            $reviewAttention->id,
            'lars',
            'Keep the requested change in scope.',
        );

        [$exit, $payload] = $this->submit([
            '--outcome', 'needs_clarification', '--summary', 'Clarify the implementation choice.', '--context-id', 'ctx:build-clarification',
        ]);
        self::assertSame(1, $exit, (string) json_encode($payload));
        $buildAttention = $this->projection()->attention;
        self::assertNotNull($buildAttention);
        (new WorkflowHumanDecisionService($this->root))->resolveAttention(
            'SUB-1',
            $buildAttention->id,
            'lars',
            'Implement Foo::X as 4.',
        );

        $bundle = (new ExecutionGateway($this->root))->prepareStage('SUB-1', 'build');
        self::assertSame('Implement Foo::X as 4.', $bundle->attentionResolution?->response);
        self::assertSame(['Keep the requested change in scope.'], array_map(
            static fn (AttentionResolution $resolution): ?string => $resolution->response,
            $bundle->routedReviewAttentionResolutions,
        ));
        self::assertStringContainsString('Implement Foo::X as 4.', $bundle->prompt);
        self::assertStringContainsString("# Pending human response for capped review review (review_changes_required Attention)\nThis response remains pending until that review runs.", $bundle->prompt);
        self::assertStringContainsString('Keep the requested change in scope.', $bundle->prompt);

        [$exit, $payload] = $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build-after-clarification', '--auto-verify']);
        self::assertSame(0, $exit, (string) json_encode($payload));
        $reviewBundle = (new ExecutionGateway($this->root))->prepareStage('SUB-1', 'review');
        self::assertSame('Keep the requested change in scope.', $reviewBundle->attentionResolution?->response);
        self::assertStringContainsString('Keep the requested change in scope.', $reviewBundle->prompt);
    }

    public function testRoutedReviewResponseIsHeadedByTheRecordedAttentionKind(): void
    {
        $this->changeWorkspace();
        for ($round = 1; $round <= ExecutionStateStore::MAX_REVIEW_ROUNDS; ++$round) {
            $this->buildAndRequestChanges($round);
        }
        $reviewAttention = $this->projection()->attention;
        self::assertNotNull($reviewAttention);
        (new WorkflowHumanDecisionService($this->root))->resolveAttention('SUB-1', $reviewAttention->id, 'lars', 'Keep the requested change in scope.');
        // A build clarification routes the review's response past the build that answers it.
        [$exit, $payload] = $this->submit([
            '--outcome', 'needs_clarification', '--summary', 'Clarify the implementation choice.', '--context-id', 'ctx:build-clarification',
        ]);
        self::assertSame(1, $exit, (string) json_encode($payload));
        $buildAttention = $this->projection()->attention;
        self::assertNotNull($buildAttention);
        (new WorkflowHumanDecisionService($this->root))->resolveAttention('SUB-1', $buildAttention->id, 'lars', 'Implement Foo::X as 4.');

        $bundle = (new ExecutionGateway($this->root))->prepareStage('SUB-1', 'build');
        self::assertSame([AttentionKind::REVIEW_CHANGES_REQUIRED], array_map(
            static fn (AttentionResolution $resolution): ?AttentionKind => $resolution->attentionKind,
            $bundle->routedReviewAttentionResolutions,
        ));
        self::assertStringContainsString('# Pending human response for capped review review (review_changes_required Attention)', $bundle->prompt);

        $path = $this->root . '/.agent-loop/runs/SUB-1/attention-resolutions/' . hash('sha256', $reviewAttention->id) . '.json';
        self::assertFileExists($path);
        $record = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($record);
        self::assertSame('review_changes_required', $record['attention_kind'] ?? null);

        // A resolution recorded before the kind was kept still loads and is
        // headed from the accepted review result, as before.
        unset($record['attention_kind']);
        self::assertNotFalse(file_put_contents($path, json_encode($record, JSON_THROW_ON_ERROR)));
        $legacy = (new ExecutionGateway($this->root))->prepareStage('SUB-1', 'build');
        self::assertCount(1, $legacy->routedReviewAttentionResolutions);
        self::assertNull($legacy->routedReviewAttentionResolutions[0]->attentionKind);
        self::assertStringContainsString('# Pending human response for capped review review (review_changes_required Attention)', $legacy->prompt);

        // The recorded kind, not the review history, names the heading.
        $record['attention_kind'] = AttentionKind::CLARIFICATION_REQUIRED->value;
        self::assertNotFalse(file_put_contents($path, json_encode($record, JSON_THROW_ON_ERROR)));
        $recorded = (new ExecutionGateway($this->root))->prepareStage('SUB-1', 'build');
        self::assertStringContainsString('# Pending human response for review review (clarification_required Attention)', $recorded->prompt);
        self::assertStringNotContainsString('capped review', $recorded->prompt);

        $record['attention_kind'] = 'not_a_kind';
        self::assertNotFalse(file_put_contents($path, json_encode($record, JSON_THROW_ON_ERROR)));
        try {
            (new ExecutionGateway($this->root))->prepareStage('SUB-1', 'build');
            self::fail('An unknown recorded Attention kind must not load.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('ATTENTION_RESOLUTION_STALE: invalid Attention kind.', $exception->getMessage());
        }
    }

    public function testHumanResponseSurvivesFailedValidationRepairAndReachesTheNextReview(): void
    {
        $this->changeWorkspace();
        for ($round = 1; $round <= ExecutionStateStore::MAX_REVIEW_ROUNDS; ++$round) {
            $this->buildAndRequestChanges($round);
        }
        $attention = $this->projection()->attention;
        self::assertNotNull($attention);
        $resumed = (new WorkflowHumanDecisionService($this->root))
            ->resolveAttention('SUB-1', $attention->id, 'lars', 'Keep the requested change in scope.');
        self::assertSame('build', $resumed->currentStageId);

        // A failed lint after the capped response returns to the ordinary build
        // stage and keeps the human decision available to that repair.
        file_put_contents($this->workspace . '/src/Foo.php', "<?php\nthis is broken\n");
        [$exit, $payload] = $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build-invalid', '--auto-verify']);
        self::assertNotSame(0, $exit, (string) json_encode($payload));
        self::assertSame('build', $this->projection()->currentStageId);
        $gateway = new ExecutionGateway($this->root);
        self::assertSame('Keep the requested change in scope.', $gateway->prepareStage('SUB-1', 'build')->attentionResolution?->response);

        file_put_contents($this->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$y = 2; }\n");
        [$exit, $payload] = $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build-repaired', '--auto-verify']);
        self::assertSame(0, $exit, (string) json_encode($payload));
        self::assertSame('review', $this->projection()->currentStageId);
        self::assertSame('Keep the requested change in scope.', $gateway->prepareStage('SUB-1', 'review')->attentionResolution?->response);

        [$exit, $payload] = $this->submit(['--outcome', 'changes_required', '--artifact', 'src/Foo.php', '--context-id', 'ctx:review-after-repair']);
        self::assertSame(0, $exit, (string) json_encode($payload));
        self::assertNull($gateway->prepareStage('SUB-1', 'build')->attentionResolution, 'The response is consumed by the next review even when validation failed once.');
    }

    public function testAnUnconfiguredPlanKeepsThePayloadItHadBeforeTheBudgetBecameConfigurable(): void
    {
        $plan = (new ExecutionPlanStore($this->root))->load('SUB-1');
        $persisted = json_decode((string) file_get_contents((new ExecutionPlanStore($this->root))->path('SUB-1')), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($persisted);

        self::assertNull($plan->reviewAttentionInterval);
        self::assertSame(ExecutionStateStore::MAX_REVIEW_ROUNDS, $plan->reviewAttentionEvery());
        $keys = array_keys($persisted);
        sort($keys);
        self::assertSame(
            ['base_commit', 'contract_revision', 'contract_source', 'digest', 'kind', 'prepared_at', 'profile', 'roles', 'run_id', 'schema_version', 'stages', 'task_id'],
            $keys,
            'A plan without a configured budget must not gain a field: its bytes and digest stay as before.',
        );
        $payload = $persisted;
        unset($payload['digest']);
        self::assertSame('sha256:' . hash('sha256', CanonicalJson::pretty($payload)), $persisted['digest']);
    }

    #[DataProvider('budgets')]
    public function testAConfiguredBudgetOpensAttentionAtEveryConfiguredCount(int $every): void
    {
        $this->restartWith(self::budgetConfig($every));
        $plan = (new ExecutionPlanStore($this->root))->load('SUB-1');
        self::assertSame($every, $plan->reviewAttentionEvery());
        $persisted = json_decode((string) file_get_contents((new ExecutionPlanStore($this->root))->path('SUB-1')), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($persisted);
        self::assertSame(['attention_every_changes_required' => $every], $persisted['review_policy']);

        $this->changeWorkspace();
        for ($set = 1; $set <= 2; ++$set) {
            for ($inSet = 1; $inSet <= $every; ++$inSet) {
                $round = ($set - 1) * $every + $inSet;
                $this->buildAndRequestChanges($round);
                if ($inSet < $every) {
                    self::assertNull($this->projection()->attention, 'round ' . $round);
                    self::assertSame('build', $this->projection()->currentStageId, 'round ' . $round);
                }
            }

            $attention = $this->projection()->attention;
            self::assertNotNull($attention, 'The budget is exhausted at round ' . ($set * $every) . '; the Run must stop for a human.');
            self::assertSame(AttentionKind::REVIEW_CHANGES_REQUIRED, $attention->kind);
            self::assertSame('review', $this->projection()->currentStageId, 'An exhausted budget never passes review.');

            (new AttentionResolutionStore($this->root))->record($plan, $attention, $this->projection()->currentAttempt, 'lars');
            (new ExecutionGateway($this->root))->resolveAttention('SUB-1', $attention->id);
            self::assertNull($this->projection()->attention);
            self::assertSame('build', $this->projection()->currentStageId, 'Resolution follows the review\'s changes-required route.');
        }
    }

    /** @return iterable<string, array{int}> */
    public static function budgets(): iterable
    {
        foreach ([1, 2, 5, 10] as $every) {
            yield 'every ' . $every => [$every];
        }
    }

    public function testChangingTheConfigAfterThePlanExistsLeavesTheRunsBudgetUnchanged(): void
    {
        $this->restartWith(self::budgetConfig(2));
        $store = new ExecutionPlanStore($this->root);
        $digest = $store->load('SUB-1')->digest();

        // A later commit (and the working tree) now ask for a different budget.
        file_put_contents($this->root . '/.agent-loop/init.json', self::budgetConfig(1));
        $this->git($this->root, 'add', '.agent-loop/init.json');
        $this->git($this->root, 'commit', '-qm', 'tighten review budget');
        ob_start();
        try {
            $exit = (new HostFrontDoorCommand($this->root))->run('enter', ['SUB-1', '--format=json']);
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame(0, $exit, $output);

        $plan = $store->load('SUB-1');
        self::assertSame($digest, $plan->digest(), 'Re-entering the Run must not re-plan it.');
        self::assertSame(2, $plan->reviewAttentionEvery());

        $this->changeWorkspace();
        $this->buildAndRequestChanges(1);
        self::assertNull($this->projection()->attention, 'The frozen budget of 2 still applies after the config changed to 1.');
        $this->buildAndRequestChanges(2);
        self::assertNotNull($this->projection()->attention);
    }

    #[DataProvider('invalidConfigs')]
    public function testAnInvalidCommittedBudgetRefusesPlanPreparation(string $initJson): void
    {
        $this->restartWith($initJson);

        self::assertNotSame(0, $this->enterExits[3], $this->enterOutput);
        self::assertStringContainsString('REVIEW_POLICY_INVALID', $this->enterOutput);
        self::assertFileDoesNotExist((new ExecutionPlanStore($this->root))->path('SUB-1'), 'No plan may be written from an invalid budget.');
    }

    /** @return iterable<string, array{string}> */
    public static function invalidConfigs(): iterable
    {
        yield 'zero' => ['{"review":{"attention_every_changes_required":0}}'];
        yield 'above the maximum' => ['{"review":{"attention_every_changes_required":11}}'];
        yield 'string' => ['{"review":{"attention_every_changes_required":"3"}}'];
        yield 'float' => ['{"review":{"attention_every_changes_required":2.5}}'];
        yield 'unknown key' => ['{"review":{"attention_every_changes_required":3,"unlimited":true}}'];
        yield 'empty section' => ['{"review":{}}'];
        yield 'not an object' => ['{"review":3}'];
        yield 'empty file' => [''];
        yield 'whitespace-only file' => ["  \n\n"];
    }

    public function testAPersistedPlanWithAnOutOfRangeBudgetIsRefused(): void
    {
        $this->restartWith(self::budgetConfig(2));
        $path = (new ExecutionPlanStore($this->root))->path('SUB-1');
        $persisted = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($persisted);
        $persisted['review_policy'] = ['attention_every_changes_required' => 1000];
        file_put_contents($path, json_encode($persisted, JSON_THROW_ON_ERROR));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('review_policy');
        (new ExecutionPlanStore($this->root))->load('SUB-1');
    }

    private static function budgetConfig(int $every): string
    {
        return '{"version":1,"review":{"attention_every_changes_required":' . $every . '}}' . "\n";
    }

    private function reviewHandoffCount(): int
    {
        $count = 0;
        foreach ($this->projection()->handoffs as $handoff) {
            if ($handoff->fromStage === 'review' && $handoff->toStage === 'build') {
                ++$count;
            }
        }

        return $count;
    }

    public function testTheCapRecursAfterAnotherSetOfRoundsAndNamesTheRealCount(): void
    {
        $this->changeWorkspace();
        for ($round = 1; $round <= ExecutionStateStore::MAX_REVIEW_ROUNDS; ++$round) {
            $this->buildAndRequestChanges($round);
        }
        $attention = $this->projection()->attention;
        self::assertNotNull($attention);
        $plan = (new ExecutionPlanStore($this->root))->load('SUB-1');
        (new AttentionResolutionStore($this->root))->record($plan, $attention, $this->projection()->currentAttempt, 'lars');
        (new ExecutionGateway($this->root))->resolveAttention('SUB-1', $attention->id);

        // The resolution routes to build; rounds 4 and 5 return to build, round 6 opens Attention again.
        self::assertSame('build', $this->projection()->currentStageId);
        $this->buildAndRequestChanges(4);
        self::assertNull($this->projection()->attention);
        $this->buildAndRequestChanges(5);
        self::assertNull($this->projection()->attention);
        $this->buildAndRequestChanges(6);

        $second = $this->projection()->attention;
        self::assertNotNull($second);
        self::assertStringContainsString('6 rounds', $second->message);
    }

    public function testIllegalThirdChangesRequiredDoesNotWriteHistoryOrAttention(): void
    {
        $this->changeWorkspace();
        $this->buildAndRequestChanges(1);
        $this->buildAndRequestChanges(2);

        $store = new ExecutionStateStore($this->root);
        $before = $store->find('SUB-1');
        self::assertNotNull($before);
        self::assertSame('build', $this->projection()->currentStageId);

        [$exit, $payload] = $this->submit([
            '--outcome', 'changes_required', '--context-id', 'ctx:invalid-third',
        ]);

        self::assertNotSame(0, $exit);
        self::assertStringContainsString('not legal for execution stage build', json_encode($payload, JSON_THROW_ON_ERROR));
        $after = $store->find('SUB-1');
        self::assertNotNull($after);
        self::assertCount(count($before->history), $after->history);
        self::assertNull($this->projection()->attention);
        self::assertSame('build', $this->projection()->currentStageId);
    }

    /**
     * #1991: a task whose first revision needed three review rounds and a human decision read as if it had passed at
     * once, because the history showed the Run of the current revision only.
     */
    public function testTheHistoryKeepsTheReviewRoundsOfAReplacedRevision(): void
    {
        $this->changeWorkspace();
        for ($round = 1; $round <= ExecutionStateStore::MAX_REVIEW_ROUNDS; ++$round) {
            $this->buildAndRequestChanges($round);
        }
        $attention = $this->projection()->attention;
        self::assertNotNull($attention);
        $resolution = (new AttentionResolutionStore($this->root))->record(
            (new ExecutionPlanStore($this->root))->load('SUB-1'),
            $attention,
            $this->projection()->currentAttempt,
            'lars',
            'Split the change.',
        );
        (new ExecutionGateway($this->root))->resolveAttention('SUB-1', $attention->id);

        $history = new DecisionHistory($this->root);
        $asCurrent = $history->revisions('SUB-1')[0]['execution'];
        self::assertIsArray($asCurrent);
        self::assertSame(3, $asCurrent['changes_requested']);
        self::assertSame([[
            'stage' => 'review',
            'attempt' => $resolution->attempt,
            'kind' => 'review_changes_required',
            'route' => null,
            'resolved_by' => 'lars',
            'resolved_at' => $resolution->resolvedAt,
        ]], $asCurrent['attention_resolutions']);

        ob_start();
        try {
            $planned = (new WorkflowPlanCommand($this->root))->run([
                'SUB-1', '--supersede', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Change less of Foo.',
                '--validation', 'php -l src/Foo.php', '--base-commit', $this->base,
            ]);
            $approved = (new WorkflowApproveCommand($this->root))->run(['SUB-1', '--revision', '2', '--by', 'approver']);
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame([0, 0], [$planned, $approved], $output);
        // The replaced Run stays in place until the new revision is entered.
        self::assertSame([$asCurrent, null], array_column($history->revisions('SUB-1'), 'execution'));

        ob_start();
        try {
            (new WorkflowExecutionProfileCommand($this->root))->run(['SUB-1', '--profile', 'surgical', '--by', 'approver']);
            $entered = (new HostFrontDoorCommand($this->root))->run('enter', ['SUB-1', '--format=json']);
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame(0, $entered, $output);
        $archives = glob((new ProjectLayout($this->root))->runHistoryRoot('SUB-1') . '/*', GLOB_ONLYDIR) ?: [];
        self::assertCount(1, $archives);

        $rows = $history->revisions('SUB-1');
        self::assertSame($asCurrent, $rows[0]['execution'], 'Archiving a Run must not change what its revision shows.');
        self::assertIsArray($rows[1]['execution']);
        self::assertSame([], $rows[1]['execution']['stages']);
        // The numbers of the current Run stay those of the current Run.
        self::assertNull(ProcessReviewCommand::summarize($rows)['current_run_changes_required']);
        self::assertNull(ProcessReviewCommand::cost($rows));

        $text = $this->history();
        self::assertSame(3, substr_count($text, '|   review · changes_required'));
        self::assertStringContainsString('|   review · Attention resolved by lars at ' . $resolution->resolvedAt, $text);
        self::assertStringNotContainsString('Split the change.', $text);
        $bundle = $this->history('bundle');
        self::assertStringContainsString('changes_required', $bundle);
        self::assertStringNotContainsString('lars', $bundle);
        self::assertStringNotContainsString('attention_resolutions', $bundle);

        $facts = (new TaskTimeline($this->root))->forTask('SUB-1');
        self::assertSame([], $facts['unreadable']);
        self::assertSame([
            '2 run_started', '2 contract_approved approver', '2 contract_planned planner',
            '1 attention_resolved lars',
            '1 stage_changes_required', '1 stage_completed', '1 stage_changes_required', '1 stage_completed',
            '1 stage_changes_required', '1 stage_completed', '1 stage_completed',
            '1 run_started', '1 contract_approved approver', '1 contract_planned planner',
        ], array_values(array_filter(
            array_map(static fn (array $event): string => trim($event['revision'] . ' ' . $event['kind'] . ' ' . $event['by']), $facts['events']),
            // The checks before a review are stages too; how many there are is not the subject here.
            static fn (string $event): bool => $event !== '1 stage_pass',
        )));
        self::assertSame('Split the change.', array_column($facts['events'], 'detail', 'kind')['attention_resolved']);
        $flow = (new ExecutionFlowProjector())->forTask($this->root, 'SUB-1');
        self::assertNotNull($flow);
        self::assertSame('current', $flow->toArray()['stages'][0]['status'], 'The flow is that of the current Run.');
        self::assertSame(
            ['schema_version' => '1.0', 'command' => 'workflow history', 'task' => 'SUB-1', 'authority' => 'none', 'revisions' => $rows, 'events' => $facts['events'], 'flow' => $flow->toArray(), 'unreadable' => []],
            json_decode($this->history('json'), true, 512, JSON_THROW_ON_ERROR),
        );

        $record = $archives[0] . '/attention-resolutions/' . hash('sha256', $attention->id) . '.json';
        $this->whileDamaged($record, function () use ($history, $asCurrent): void {
            $unavailable = ['status' => 'unavailable'];
            self::assertSame(array_replace($asCurrent, ['attention_resolutions' => $unavailable]), $history->revisions('SUB-1')[0]['execution']);
            self::assertStringContainsString('"attention_resolutions": { "status": "unavailable" }', $this->history());
        });
        foreach (['run.json', 'execution-state.json'] as $name) {
            $this->whileDamaged($archives[0] . '/' . $name, function () use ($history, $rows, $facts): void {
                $gap = (new TaskTimeline($this->root))->forTask('SUB-1');
                self::assertSame(['run of revision 1'], $gap['unreadable']);
                self::assertSame(
                    array_values(array_filter($facts['events'], static fn (array $event): bool => $event['revision'] === 2 || str_starts_with($event['kind'], 'contract_'))),
                    $gap['events'],
                );
                $damaged = $history->revisions('SUB-1');
                self::assertSame(['status' => 'unavailable'], $damaged[0]['execution']);
                self::assertSame($rows[1], $damaged[1], 'A damaged archive must not hide another revision.');
            });
        }
        // A stage record that is lost or belongs to another Run must not read as "no changes requested".
        $statePath = $archives[0] . '/execution-state.json';
        $state = (string) file_get_contents($statePath);
        file_put_contents($statePath, str_replace($rows[0]['execution']['run'], 'run:other', $state));
        $ofAnotherRun = $history->revisions('SUB-1')[0]['execution'];
        unlink($statePath);
        $lost = $history->revisions('SUB-1')[0]['execution'];
        self::assertSame([['status' => 'unavailable'], ['status' => 'unavailable']], [$ofAnotherRun, $lost]);
        file_put_contents($statePath, $state);
        self::assertSame($rows, $history->revisions('SUB-1'));

        // Work can go on after a verification or an acknowledgement. The earlier one stays an event of the Run.
        $runId = $rows[0]['execution']['run'];
        $digest = 'sha256:' . str_repeat('a', 64);
        $verification = $archives[0] . '/verification.json';
        file_put_contents($verification, CanonicalJson::pretty((new RunVerificationReceipt(
            $runId,
            'SUB-1',
            1,
            $digest,
            'satisfied',
            [['command' => 'true', 'status' => 'passed', 'exit_code' => 0, 'executed_at' => null, 'recorded_by' => null, 'duration_ms' => null]],
            'session',
            '2100-01-03T00:00:00+00:00',
            $verification,
            $digest,
            [['implementation_snapshot' => null, 'verdict' => 'unsatisfied', 'source_session_id' => 'session', 'verified_at' => '2100-01-01T00:00:00+00:00']],
        ))->toArray()));
        mkdir($archives[0] . '/review-acknowledgements/archive', 0o775, true);
        foreach ([['ann', 2, 'review-acknowledgements/archive/' . str_repeat('b', 64) . '.json'], ['bob', 4, 'review-acknowledgement.json']] as [$by, $day, $file]) {
            $path = $archives[0] . '/' . $file;
            file_put_contents($path, CanonicalJson::pretty((new ReviewAcknowledgement($runId, 'SUB-1', 1, $digest, $digest, $by, '2100-01-0' . $day . 'T00:00:00+00:00', $path))->toArray()));
        }
        $timeline = (new TaskTimeline($this->root))->forTask('SUB-1');
        self::assertSame([], $timeline['unreadable']);
        self::assertSame([
            ['review_acknowledged', 'bob', null],
            ['verification_satisfied', null, 'true'],
            ['review_acknowledged', 'ann', null],
            ['verification_unsatisfied', null, 'Of an earlier implementation.'],
        ], array_map(static fn (array $event): array => [$event['kind'], $event['by'], $event['detail']], array_slice($timeline['events'], 0, 4)));
        $this->whileDamaged($archives[0] . '/review-acknowledgements/archive/' . str_repeat('b', 64) . '.json', function (): void {
            self::assertSame(['run of revision 1'], (new TaskTimeline($this->root))->forTask('SUB-1')['unreadable']);
        });

        // An archive that must not be read is not the same as a revision that never had a Run.
        $archive = dirname($archives[0]);
        rename($archive, $archive . '-moved');
        symlink($archive . '-moved', $archive);
        self::assertSame([['status' => 'unavailable'], $rows[1]['execution']], array_column($history->revisions('SUB-1'), 'execution'));
    }

    private function history(string $format = 'text'): string
    {
        ob_start();
        try {
            $exit = (new WorkflowHistoryCommand($this->root))->run(['SUB-1', '--format', $format]);
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame(0, $exit, $output);

        return $output;
    }

    /** @param callable(): void $check */
    private function whileDamaged(string $path, callable $check): void
    {
        $contents = file_get_contents($path);
        self::assertIsString($contents);
        file_put_contents($path, '{');
        $check();
        file_put_contents($path, $contents);
    }

    private function buildAndRequestChanges(int $round): void
    {
        // Each round is a real repair: a rework that keeps the rejected candidate
        // without rebuttal evidence is refused (see ExecutionReworkProgressTest).
        file_put_contents($this->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$x = " . $round . "; }\n");
        [$exit, $payload] = $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build-' . $round, '--auto-verify']);
        self::assertSame(0, $exit, (string) json_encode($payload));
        [$exit, $payload] = $this->submit(['--outcome', 'changes_required', '--artifact', 'src/Foo.php', '--context-id', 'ctx:review-' . $round]);
        // A round that opens human Attention is a pending decision, not a plain success.
        $every = (new ExecutionPlanStore($this->root))->load('SUB-1')->reviewAttentionEvery();
        self::assertSame($round % $every === 0 ? 1 : 0, $exit, (string) json_encode($payload));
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
            $exit = $this->runSubmit($arguments);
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

    /** @param list<string> $arguments */
    private function runSubmit(array $arguments): int
    {
        return (new WorkflowPipelineCommand($this->root))->run([
            'submit', 'SUB-1', ...$arguments, '--workspace', $this->workspace, '--format=json',
        ]);
    }

    private function projection(): \voku\AgentLoop\Execution\ExecutionProjection
    {
        return (new ExecutionGateway($this->root))->projection('SUB-1');
    }

    private function changeWorkspace(): void
    {
        file_put_contents($this->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$x = 1; }\n");
    }

    private function git(string $directory, string ...$arguments): string
    {
        exec('git -C ' . escapeshellarg($directory) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));

        return trim(implode("\n", $output));
    }
}
