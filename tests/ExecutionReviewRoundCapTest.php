<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use stdClass;
use voku\AgentLoop\Execution\AttentionKind;
use voku\AgentLoop\Execution\AttentionResolution;
use voku\AgentLoop\Execution\AttentionResolutionStore;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowExecutionProfileCommand;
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

    protected function setUp(): void
    {
        $suffix = bin2hex(random_bytes(5));
        $this->root = sys_get_temp_dir() . '/agent-loop-review-cap-' . $suffix;
        $this->workspace = sys_get_temp_dir() . '/agent-loop-review-cap-ws-' . $suffix;
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/\n/vendor/\n");
        $this->git($this->root, 'init', '-q');
        $this->git($this->root, 'config', 'user.email', 'x@y.test');
        $this->git($this->root, 'config', 'user.name', 'X');
        $this->git($this->root, 'add', '.');
        $this->git($this->root, 'commit', '-qm', 'base');
        $this->base = $this->git($this->root, 'rev-parse', 'HEAD');
        $this->git($this->root, 'worktree', 'add', '-q', '--detach', $this->workspace, $this->base);

        ob_start();
        try {
            $exits = [
                (new WorkflowPlanCommand($this->root))->run([
                    'SUB-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Change Foo.',
                    '--validation', 'php -l src/Foo.php', '--base-commit', $this->base,
                ]),
                (new WorkflowApproveCommand($this->root))->run(['SUB-1', '--revision', '1', '--by', 'approver']),
                (new WorkflowExecutionProfileCommand($this->root))->run(['SUB-1', '--profile', 'surgical', '--by', 'approver']),
                (new HostFrontDoorCommand($this->root))->run('enter', ['SUB-1', '--format=json']),
            ];
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame([0, 0, 0, 0], $exits, $output);

        [$exit] = $this->submit(['--outcome', 'completed']);
        self::assertSame(0, $exit);
        self::assertSame('build', $this->projection()->currentStageId);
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

        // Simulate a Run state written by the earlier schema, before routed
        // review response ids were persisted.
        $statePath = (new ExecutionStateStore($this->root))->path('SUB-1');
        $stateJson = file_get_contents($statePath);
        self::assertNotFalse($stateJson);
        $legacyState = json_decode($stateJson, true, 512, JSON_THROW_ON_ERROR);
        unset($legacyState['routed_review_attention_ids']);
        self::assertNotFalse(file_put_contents($statePath, json_encode($legacyState, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)));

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

    private function buildAndRequestChanges(int $round): void
    {
        // Each round is a real repair: a rework that keeps the rejected candidate
        // without rebuttal evidence is refused (see ExecutionReworkProgressTest).
        file_put_contents($this->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$x = " . $round . "; }\n");
        [$exit, $payload] = $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build-' . $round, '--auto-verify']);
        self::assertSame(0, $exit, (string) json_encode($payload));
        [$exit, $payload] = $this->submit(['--outcome', 'changes_required', '--artifact', 'src/Foo.php', '--context-id', 'ctx:review-' . $round]);
        // A round that opens human Attention is a pending decision, not a plain success.
        self::assertSame($round % ExecutionStateStore::MAX_REVIEW_ROUNDS === 0 ? 1 : 0, $exit, (string) json_encode($payload));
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
