<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Execution\AttentionKind;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionProjection;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\StageCandidateObservation;
use voku\AgentLoop\Execution\StageExecutionBundle;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\CanonicalJson;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionService;

/**
 * A human answer to validation_conflict Attention is the only thing that breaks
 * a non-converging repair loop. It must reach every repair prompt until the
 * failed validation passes, even when a later Attention replaces the last
 * Attention id, and it must never leak into another Run or Contract revision.
 */
final class ExecutionValidationAttentionResponseTest extends TestCase
{
    private const string VALID = "<?php\nfinal class Foo { public const int X = 1; }\n";
    private const string RESPONSE = 'Human decision: keep the constant, fix only the syntax.';

    private VerifyStageRunFixture $fixture;
    private ExecutionGateway $gateway;

    protected function setUp(): void
    {
        $this->fixture = new VerifyStageRunFixture();
        $this->gateway = new ExecutionGateway($this->fixture->root);
    }

    protected function tearDown(): void
    {
        $this->fixture->remove();
    }

    public function testResponseSurvivesClarificationAndALaterOrdinaryValidationFailure(): void
    {
        $this->reachResolvedValidationConflict();

        $repair = $this->gateway->prepareStage('VER-1', 'build');
        $this->fixture->submit($this->gateway, $repair, StageOutcome::NEEDS_CLARIFICATION, $repair->candidateRevision, 'ctx:clarify');
        $clarification = $this->gateway->projection('VER-1')->attention;
        self::assertNotNull($clarification);
        self::assertSame(AttentionKind::CLARIFICATION_REQUIRED, $clarification->kind);
        $this->resolve($clarification->id, 'Clarified: the file stays in place.');

        $this->build("<?php\nbroken 4\n", 'ctx:broken-4');
        $failed = $this->validate();
        self::assertNull($failed->attention);
        self::assertSame('build', $failed->currentStageId);

        $this->assertResponseInRepairPrompt($this->gateway->prepareStage('VER-1', 'build'));
    }

    public function testResponseSurvivesRepeatedClarificationsOfTheRepairBuild(): void
    {
        $this->reachResolvedValidationConflict();

        foreach (['first', 'second'] as $round) {
            $repair = $this->gateway->prepareStage('VER-1', 'build');
            $this->assertResponseInRepairPrompt($repair);
            $this->fixture->submit($this->gateway, $repair, StageOutcome::NEEDS_CLARIFICATION, $repair->candidateRevision, 'ctx:clarify-' . $round);
            $attention = $this->gateway->projection('VER-1')->attention;
            self::assertNotNull($attention);
            $this->resolve($attention->id, 'Clarification ' . $round . '.');
        }

        $this->assertResponseInRepairPrompt($this->gateway->prepareStage('VER-1', 'build'));
    }

    public function testResponseSurvivesOrdinaryValidationFailuresWithoutAnotherAttention(): void
    {
        $this->reachResolvedValidationConflict();

        foreach ([4, 5] as $failure) {
            $this->build("<?php\nbroken $failure\n", 'ctx:broken-' . $failure);
            $failed = $this->validate();
            self::assertNull($failed->attention, 'failure ' . $failure);
            $this->assertResponseInRepairPrompt($this->gateway->prepareStage('VER-1', 'build'));
        }
    }

    public function testHardeningRepairKeepsResponseAcrossClarification(): void
    {
        $validation = 'php -r "exit(str_contains(file_get_contents(\'src/Foo.php\'), \'X = 1\') ? 0 : 5);"';
        $this->fixture->reachPreReviewWith(self::VALID, [$validation], profile: ExecutionProfileName::HARDENED);
        $this->validate();
        $candidate = $this->gateway->projection('VER-1')->candidateRevision;
        foreach (['correctness-review', 'architecture-review'] as $review) {
            $this->fixture->submit($this->gateway, $this->gateway->prepareStage('VER-1', $review), StageOutcome::PASS, $candidate, 'ctx:' . $review);
        }
        for ($failure = 1; $failure <= ExecutionStateStore::MAX_VALIDATION_FAILURES; ++$failure) {
            $this->build("<?php\nfinal class Foo { public const int X = " . ($failure + 1) . "; }\n", 'ctx:hardening-' . $failure, 'hardening');
            $projection = $this->validate('pre-independent-validation');
        }
        self::assertNotNull($projection->attention);
        $this->resolve($projection->attention->id);

        $repair = $this->gateway->prepareStage('VER-1', 'hardening');
        $this->fixture->submit($this->gateway, $repair, StageOutcome::NEEDS_CLARIFICATION, $repair->candidateRevision, 'ctx:hardening-clarify');
        $clarification = $this->gateway->projection('VER-1')->attention;
        self::assertNotNull($clarification);
        $this->resolve($clarification->id, 'Clarified hardening scope.');

        $this->assertResponseInRepairPrompt($this->gateway->prepareStage('VER-1', 'hardening'));
    }

    public function testPassingValidationConsumesTheResponse(): void
    {
        $this->reachResolvedValidationConflict();
        $this->build(self::VALID, 'ctx:fixed');
        $passed = $this->validate();
        self::assertSame('review', $passed->currentStageId);

        $review = $this->gateway->prepareStage('VER-1', 'review');
        self::assertStringNotContainsString(self::RESPONSE, $review->prompt);
        $this->fixture->submit($this->gateway, $review, StageOutcome::CHANGES_REQUIRED, $passed->candidateRevision, 'ctx:review');

        $nextBuild = $this->gateway->prepareStage('VER-1', 'build');
        self::assertSame([], $nextBuild->routedValidationAttentionResolutions);
        self::assertStringNotContainsString('# Pending human response for failed validation', $nextBuild->prompt);
        self::assertSame(1, substr_count($nextBuild->prompt, self::RESPONSE), 'It is settled, but the next repair must not undo what it decided.');
        self::assertStringContainsString('"human_answer":"' . self::RESPONSE . '"', $nextBuild->prompt);
    }

    public function testResponseFromAnotherRunIsRejectedInsteadOfProjected(): void
    {
        $this->reachResolvedValidationConflict();
        $this->rewriteRoutedResolution(static function (array $resolution): array {
            $resolution['run_id'] = 'run:another';

            return $resolution;
        });

        $this->assertRepairPromptRejectsRoutedResponse();
    }

    public function testResponseFromAnotherContractRevisionIsRejectedInsteadOfProjected(): void
    {
        $this->reachResolvedValidationConflict();
        $this->rewriteRoutedResolution(static function (array $resolution): array {
            $resolution['contract_revision'] = (int) $resolution['contract_revision'] + 1;

            return $resolution;
        });

        $this->assertRepairPromptRejectsRoutedResponse();
    }

    /**
     * Drive pre-review validation to its cap, resolve the validation_conflict
     * with RESPONSE, then ask a clarification from the resumed build so the
     * validation response is no longer the last Attention.
     */
    private function reachResolvedValidationConflict(): void
    {
        $this->fixture->reachPreReviewWith("<?php\nbroken 1\n");
        for ($next = 2; $next <= ExecutionStateStore::MAX_VALIDATION_FAILURES; ++$next) {
            $this->validate();
            $this->build("<?php\nbroken $next\n", 'ctx:broken-' . $next);
        }
        $attention = $this->validate()->attention;
        self::assertNotNull($attention);
        self::assertSame(AttentionKind::VALIDATION_CONFLICT, $attention->kind);
        $this->resolve($attention->id);
    }

    private function assertResponseInRepairPrompt(StageExecutionBundle $repair): void
    {
        self::assertStringContainsString(self::RESPONSE, $repair->prompt);
        $responses = array_map(
            static fn ($resolution): ?string => $resolution->response,
            array_filter([$repair->attentionResolution, ...$repair->routedValidationAttentionResolutions]),
        );
        self::assertContains(self::RESPONSE, $responses);
    }

    /**
     * Retarget the persisted validation resolution to a foreign lineage while
     * the execution state still routes it, after a clarification has replaced
     * the last Attention id.
     *
     * @param callable(array<string, mixed>): array<string, mixed> $rewrite
     */
    private function rewriteRoutedResolution(callable $rewrite): void
    {
        $repair = $this->gateway->prepareStage('VER-1', 'build');
        $this->fixture->submit($this->gateway, $repair, StageOutcome::NEEDS_CLARIFICATION, $repair->candidateRevision, 'ctx:clarify');
        $clarification = $this->gateway->projection('VER-1')->attention;
        self::assertNotNull($clarification);
        $this->resolve($clarification->id, 'Clarified.');

        $state = (new ExecutionStateStore($this->fixture->root))->find('VER-1');
        self::assertNotNull($state);
        self::assertCount(1, $state->routedValidationAttentionIds);
        $path = (new ProjectLayout($this->fixture->root))->runChildFile(
            'VER-1',
            'attention-resolutions/' . hash('sha256', $state->routedValidationAttentionIds[0]) . '.json',
        );
        self::assertFileExists($path);
        $resolution = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($resolution);
        self::assertNotFalse(file_put_contents($path, CanonicalJson::pretty($rewrite($resolution))));
    }

    private function assertRepairPromptRejectsRoutedResponse(): void
    {
        try {
            $repair = $this->gateway->prepareStage('VER-1', 'build');
            self::fail('A foreign-lineage validation response reached the repair prompt: ' . $repair->stageId);
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('ATTENTION_RESOLUTION_STALE', $exception->getMessage());
        }
    }

    private function validate(string $stage = 'pre-review-validation'): ExecutionProjection
    {
        return $this->gateway->runDeterministicStage('VER-1', $stage, $this->fixture->workspace);
    }

    private function resolve(string $attentionId, string $response = self::RESPONSE): ExecutionProjection
    {
        return (new WorkflowHumanDecisionService($this->fixture->root))->resolveAttention('VER-1', $attentionId, 'lars', $response);
    }

    private function build(string $source, string $context, string $stageId = 'build'): void
    {
        file_put_contents($this->fixture->workspace . '/src/Foo.php', $source);
        $stage = $this->gateway->prepareStage('VER-1', $stageId);
        $candidate = $this->fixture->candidate();
        $this->gateway->recordStageCandidate(new StageCandidateObservation(
            $stage->taskId,
            $stage->runId,
            $stage->contractRevision,
            $stage->executionPlanDigest,
            $stage->stageId,
            $stage->attempt,
            $stage->candidateRevision,
            $candidate,
        ));
        $this->fixture->submit($this->gateway, $stage, StageOutcome::COMPLETED, $candidate, $context);
    }
}
