<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Execution\AttentionKind;
use voku\AgentLoop\Execution\AttentionResolution;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionProjection;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\StageCandidateObservation;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\CanonicalJson;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionService;

/**
 * A repair that keeps failing the same deterministic validation must stop for a
 * human: without a bound an unattended host loops build and validation forever.
 */
final class ExecutionValidationRepairCapTest extends TestCase
{
    private const string VALID = "<?php\nfinal class Foo { public const int X = 1; }\n";
    private const string RESPONSE = 'The missing semicolon is in the constant.';
    private const string VALUE_CHECK = 'php -r "\$f = file_get_contents(\'src/Foo.php\'); if (str_contains(\$f, \'MUTATE\')) { file_put_contents(\'src/Foo.php\', \'changed\'); } exit(str_contains(\$f, \'X = 1\') ? 0 : 5);"';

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

    public function testThirdConsecutiveFailureStopsForAHumanAndResumesTheMutationStage(): void
    {
        $this->fixture->reachPreReviewWith("<?php\nbroken 1\n");
        self::assertSame(3, ExecutionStateStore::MAX_VALIDATION_FAILURES);
        foreach ([2, 3] as $next) {
            $failed = $this->validate();
            self::assertNull($failed->attention);
            self::assertSame('build', $failed->currentStageId);
            $this->build('build', "<?php\nbroken $next\n", 'ctx:broken-' . $next);
        }

        $capped = $this->validate();
        $attention = $capped->attention;
        self::assertNotNull($attention);
        self::assertSame(AttentionKind::VALIDATION_CONFLICT, $attention->kind);
        self::assertSame('pre-review-validation', $attention->stageId);
        self::assertSame('pre-review-validation', $capped->currentStageId);
        self::assertStringContainsString('pre-review-validation failed the same way 3 times in a row', $attention->message);
        self::assertStringContainsString('[FAIL] php -l src/Foo.php', $attention->message);

        $resumed = $this->resolve($attention->id);
        self::assertSame('build', $resumed->currentStageId);
        self::assertNull($resumed->attention);
        $repair = $this->gateway->prepareStage('VER-1', 'build');
        self::assertSame(self::RESPONSE, $repair->attentionResolution?->response);
        self::assertStringContainsString(self::RESPONSE, $repair->prompt);
        self::assertStringContainsString('[FAIL] php -l src/Foo.php', $repair->prompt);

        $this->build('build', self::VALID, 'ctx:fixed');
        self::assertSame('review', $this->validate()->currentStageId);
        self::assertNull($this->gateway->prepareStage('VER-1', 'review')->attentionResolution);
    }

    public function testOnlyThreeFurtherFailuresStopAgainAfterAResolution(): void
    {
        $this->fixture->reachPreReviewWith("<?php\nbroken 1\n");
        $this->failUntilCap(2);
        for ($failure = 4; $failure <= 6; ++$failure) {
            $this->build('build', "<?php\nbroken $failure\n", 'ctx:broken-' . $failure);
            $projection = $this->validate();
            self::assertSame($failure === 6, $projection->attention !== null, 'failure ' . $failure);
        }
        self::assertStringContainsString('failed the same way 6 times in a row', (string) $projection->attention?->message);
    }

    /**
     * UI-242 (#1518): an environment fix exposes the next failure, then a candidate defect fails the same command
     * twice. The failing command changed, so the repair is converging and no human is asked.
     */
    public function testAChangedFailingCommandKeepsRepairingWithoutAHuman(): void
    {
        $this->fixture->reachPreReviewWith("<?php\nbroken 1\n", ['php -l src/Foo.php', self::VALUE_CHECK]);
        foreach (["<?php\nfinal class Foo { public const int X = 2; }\n", "<?php\nfinal class Foo { public const int X = 3; }\n"] as $round => $source) {
            $failed = $this->validate();
            self::assertNull($failed->attention, 'failure ' . ($round + 1));
            self::assertSame('build', $failed->currentStageId);
            $this->build('build', $source, 'ctx:repair-' . $round);
        }
        $third = $this->validate();
        self::assertNull($third->attention, 'the third failure repeats the second command only once');
        self::assertSame('build', $third->currentStageId);

        $this->build('build', self::VALID, 'ctx:fixed');
        self::assertSame('review', $this->validate()->currentStageId);
    }

    public function testFailuresWhoseCommandChangesEveryTimeStopAtTheAbsoluteBound(): void
    {
        self::assertSame(2 * ExecutionStateStore::MAX_VALIDATION_FAILURES, ExecutionStateStore::MAX_CONSECUTIVE_VALIDATION_FAILURES);
        $this->fixture->reachPreReviewWith("<?php\nbroken 1\n", ['php -l src/Foo.php', self::VALUE_CHECK]);
        for ($failure = 1; $failure <= ExecutionStateStore::MAX_CONSECUTIVE_VALIDATION_FAILURES; ++$failure) {
            $projection = $this->validate();
            if ($failure === ExecutionStateStore::MAX_CONSECUTIVE_VALIDATION_FAILURES) {
                break;
            }
            self::assertNull($projection->attention, 'failure ' . $failure);
            // Alternate between a syntax error and a valid file with the wrong value: the failing command alternates.
            $this->build('build', $failure % 2 === 1
                ? "<?php\nfinal class Foo { public const int X = " . ($failure + 1) . "; }\n"
                : "<?php\nbroken $failure\n", 'ctx:repair-' . $failure);
        }
        $attention = $projection->attention;
        self::assertNotNull($attention);
        self::assertSame(AttentionKind::VALIDATION_CONFLICT, $attention->kind);
        self::assertStringContainsString('pre-review-validation failed 6 times in a row', $attention->message);
    }

    public function testAValidationThatCouldNotCompleteIsItsOwnFailure(): void
    {
        $this->fixture->reachPreReviewWith("<?php\nbroken 1\n", ['php -l src/Foo.php', self::VALUE_CHECK]);
        self::assertNull($this->validate()->attention);
        // The value check rewrites a file marked MUTATE, so the candidate changes and the run cannot complete.
        $this->build('build', "<?php\n// MUTATE\nfinal class Foo { public const int X = 2; }\n", 'ctx:mutate');
        $incomplete = $this->validate();
        self::assertNull($incomplete->attention);
        self::assertSame('build', $incomplete->currentStageId);
        self::assertStringContainsString('Candidate validation could not complete', (string) $this->gateway->prepareStage('VER-1', 'build')->prompt);
        $this->build('build', "<?php\nbroken 3\n", 'ctx:broken-3');
        self::assertNull($this->validate()->attention, 'the syntax error streak was broken by the incomplete run');
    }

    public function testUnreadableValidationEvidenceDoesNotDelayTheSameCommandBound(): void
    {
        // #1586: the second failure's evidence becomes unreadable after it was accepted; its signature was recorded then.
        $this->fixture->reachPreReviewWith("<?php\nbroken 1\n");
        self::assertNull($this->validate()->attention);
        $this->build('build', "<?php\nbroken 2\n", 'ctx:broken-2');
        self::assertNull($this->validate()->attention);
        $this->makeLastValidationEvidenceUnreadable();
        $this->build('build', "<?php\nbroken 3\n", 'ctx:broken-3');

        $attention = $this->validate()->attention;
        self::assertNotNull($attention, 'an unreadable failure in the middle must not push the bound past the third failure');
        self::assertSame(AttentionKind::VALIDATION_CONFLICT, $attention->kind);
        self::assertStringContainsString('pre-review-validation failed the same way 3 times in a row', $attention->message);
    }

    public function testDamageToEarlierEvidenceDoesNotChangeTheRecordedStreak(): void
    {
        // #1586 reproduction: lint, value, lint, lint; then the value failure's evidence is damaged. Re-reading it made
        // the streak jump from 2 to 5 and skip the bound; the recorded signatures keep it at 3.
        $this->fixture->reachPreReviewWith("<?php\nbroken 1\n", ['php -l src/Foo.php', self::VALUE_CHECK]);
        self::assertNull($this->validate()->attention);
        foreach (["<?php\nfinal class Foo { public const int X = 2; }\n", "<?php\nbroken 3\n", "<?php\nbroken 4\n"] as $round => $source) {
            $this->build('build', $source, 'ctx:round-' . $round);
            self::assertNull($this->validate()->attention, 'failure ' . ($round + 2));
        }
        $this->makeValidationEvidenceUnreadable(1);
        $reloaded = (new ExecutionStateStore($this->fixture->root))->find('VER-1');
        self::assertNotNull($reloaded);
        $signatures = array_map(
            static fn ($accepted): ?string => $accepted->failureSignature,
            array_values(array_filter($reloaded->history, static fn ($accepted): bool => $accepted->failureSignatureRecorded)),
        );
        self::assertCount(4, $signatures);
        self::assertSame($signatures[0], $signatures[2]);
        self::assertNotSame($signatures[0], $signatures[1]);
        self::assertNotNull($signatures[1], 'the damaged evidence keeps the signature recorded at acceptance');

        $this->build('build', "<?php\nbroken 5\n", 'ctx:broken-5');
        $attention = $this->validate()->attention;
        self::assertNotNull($attention, 'the third lint failure in a row reaches the bound although earlier evidence is damaged');
        self::assertSame(AttentionKind::VALIDATION_CONFLICT, $attention->kind);
        self::assertStringContainsString('pre-review-validation failed the same way 3 times in a row', $attention->message);
    }

    public function testHistoryWithoutRecordedSignaturesNeverCountsAsTheSameFailure(): void
    {
        // State written before #1586 has no failure_signature: it loads, is written back unchanged and matches nothing.
        $this->fixture->reachPreReviewWith("<?php\nbroken 1\n");
        self::assertNull($this->validate()->attention);
        $this->build('build', "<?php\nbroken 2\n", 'ctx:broken-2');
        self::assertNull($this->validate()->attention);
        $path = (new ProjectLayout($this->fixture->root))->executionStatePath('VER-1');
        $state = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($state);
        self::assertIsArray($state['history']);
        $legacy = 0;
        foreach ($state['history'] as $index => $entry) {
            self::assertIsArray($entry);
            if (array_key_exists('failure_signature', $entry)) {
                unset($state['history'][$index]['failure_signature']);
                ++$legacy;
            }
        }
        self::assertSame(2, $legacy);
        file_put_contents($path, CanonicalJson::pretty($state));
        $loaded = (new ExecutionStateStore($this->fixture->root))->find('VER-1');
        self::assertNotNull($loaded);
        self::assertSame(CanonicalJson::pretty($state), CanonicalJson::pretty($loaded->toArray()), 'legacy history round-trips unchanged');

        foreach ([3, 4] as $next) {
            $this->build('build', "<?php\nbroken $next\n", 'ctx:broken-' . $next);
            self::assertNull($this->validate()->attention, 'failure ' . $next . ' does not match a legacy failure');
        }
        $this->build('build', "<?php\nbroken 5\n", 'ctx:broken-5');
        $attention = $this->validate()->attention;
        self::assertNotNull($attention);
        self::assertStringContainsString('pre-review-validation failed the same way 3 times in a row', $attention->message);
        $written = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($written);
        self::assertIsArray($written['history']);
        $recorded = array_map(static fn (mixed $entry): bool => is_array($entry) && array_key_exists('failure_signature', $entry), $written['history']);
        self::assertSame(3, count(array_filter($recorded)), 'only the new failures carry a recorded signature');
    }

    public function testThreeValidationsThatCouldNotCompleteReachTheSameFailureBound(): void
    {
        // A run that could not complete names no command (signature ''); three in a row share it.
        $mutating = static fn (int $value): string => "<?php\n// MUTATE\nfinal class Foo { public const int X = $value; }\n";
        $this->fixture->reachPreReviewWith($mutating(2), ['php -l src/Foo.php', self::VALUE_CHECK]);
        self::assertNull($this->validate()->attention);
        $this->build('build', $mutating(3), 'ctx:mutate-3');
        self::assertNull($this->validate()->attention);
        $this->build('build', $mutating(4), 'ctx:mutate-4');

        $attention = $this->validate()->attention;
        self::assertNotNull($attention);
        self::assertSame(AttentionKind::VALIDATION_CONFLICT, $attention->kind);
        self::assertStringContainsString('failed the same way 3 times in a row', $attention->message);
    }

    public function testAPassEndsTheCount(): void
    {
        $this->fixture->reachPreReviewWith("<?php\nbroken 1\n");
        self::assertSame('build', $this->validate()->currentStageId);
        $this->build('build', "<?php\nbroken 2\n", 'ctx:broken-2');
        self::assertSame('build', $this->validate()->currentStageId);
        $this->build('build', self::VALID, 'ctx:fixed');
        $passed = $this->validate();
        self::assertSame('review', $passed->currentStageId);

        $this->fixture->submit($this->gateway, $this->gateway->prepareStage('VER-1', 'review'), StageOutcome::CHANGES_REQUIRED, $passed->candidateRevision, 'ctx:review');
        foreach ([3, 4] as $round) {
            $this->build('build', "<?php\nbroken $round\n", 'ctx:broken-' . $round);
            $failed = $this->validate();
            self::assertSame('build', $failed->currentStageId);
            self::assertNull($failed->attention);
        }
    }

    public function testHardenedValidationStageHasItsOwnBoundAndResumesHardening(): void
    {
        $validation = 'php -r "exit(str_contains(file_get_contents(\'src/Foo.php\'), \'X = 1\') ? 0 : 5);"';
        $this->fixture->reachPreReviewWith(self::VALID, [$validation], profile: ExecutionProfileName::HARDENED);
        $this->validate();
        $candidate = $this->gateway->projection('VER-1')->candidateRevision;
        foreach (['correctness-review', 'architecture-review'] as $review) {
            $this->fixture->submit($this->gateway, $this->gateway->prepareStage('VER-1', $review), StageOutcome::PASS, $candidate, 'ctx:' . $review);
        }
        for ($failure = 1; $failure <= 3; ++$failure) {
            $this->build('hardening', "<?php\nfinal class Foo { public const int X = " . ($failure + 1) . "; }\n", 'ctx:hardening-' . $failure);
            $projection = $this->validate('pre-independent-validation');
        }
        self::assertNotNull($projection->attention);
        self::assertSame(AttentionKind::VALIDATION_CONFLICT, $projection->attention->kind);
        self::assertSame('hardening', $this->resolve($projection->attention->id)->currentStageId);
        self::assertSame(self::RESPONSE, $this->gateway->prepareStage('VER-1', 'hardening')->attentionResolution?->response);
    }

    public function testACappedReviewResponseStaysPendingAcrossACappedValidation(): void
    {
        $this->fixture->reachPreReviewWith(self::VALID, profile: ExecutionProfileName::STANDARD);
        $this->validate();
        for ($round = 1; $round <= ExecutionStateStore::MAX_REVIEW_ROUNDS; ++$round) {
            $candidate = $this->gateway->projection('VER-1')->candidateRevision;
            $this->fixture->submit($this->gateway, $this->gateway->prepareStage('VER-1', 'correctness-review'), StageOutcome::PASS, $candidate, 'ctx:correctness-' . $round);
            $this->fixture->submit($this->gateway, $this->gateway->prepareStage('VER-1', 'blindspot-review'), StageOutcome::CHANGES_REQUIRED, $candidate, 'ctx:blindspot-' . $round);
            if ($round < ExecutionStateStore::MAX_REVIEW_ROUNDS) {
                $this->build('build', "<?php\nfinal class Foo { public int \$round = $round; }\n", 'ctx:build-' . $round);
                $this->validate();
            }
        }
        $reviewAttention = $this->gateway->projection('VER-1')->attention;
        self::assertNotNull($reviewAttention);
        $this->resolve($reviewAttention->id, 'Keep the reviewed behavior.');

        for ($failure = 1; $failure <= 3; ++$failure) {
            $this->build('build', "<?php\nbroken $failure\n", 'ctx:broken-' . $failure);
            $projection = $this->validate();
        }
        self::assertNotNull($projection->attention);
        $this->resolve($projection->attention->id);
        $repair = $this->gateway->prepareStage('VER-1', 'build');
        self::assertStringContainsString(self::RESPONSE, $repair->prompt);
        self::assertStringContainsString('Keep the reviewed behavior.', $repair->prompt);

        $this->build('build', "<?php\nfinal class Foo { public int \$round = 9; }\n", 'ctx:fixed');
        $candidate = $this->validate()->candidateRevision;
        self::assertNull($this->gateway->prepareStage('VER-1', 'correctness-review')->attentionResolution);
        $this->fixture->submit($this->gateway, $this->gateway->prepareStage('VER-1', 'correctness-review'), StageOutcome::PASS, $candidate, 'ctx:correctness-last');
        self::assertSame('Keep the reviewed behavior.', $this->gateway->prepareStage('VER-1', 'blindspot-review')->attentionResolution?->response);
    }

    public function testValidationDecisionSurvivesNestedBuildClarificationUntilValidationPasses(): void
    {
        $this->fixture->reachPreReviewWith("<?php\nbroken 1\n");
        $this->failUntilCap(2);

        $firstRepair = $this->gateway->prepareStage('VER-1', 'build');
        self::assertSame(self::RESPONSE, $firstRepair->attentionResolution?->response);

        // Reviewer-observed regression #1167: the resumed build itself needs
        // clarification. Resolving it must not discard the earlier answer.
        $this->fixture->submit(
            $this->gateway,
            $firstRepair,
            StageOutcome::NEEDS_CLARIFICATION,
            $firstRepair->candidateRevision,
            'ctx:needs-clarification',
        );
        $attention = $this->gateway->projection('VER-1')->attention;
        self::assertNotNull($attention);
        self::assertSame(AttentionKind::CLARIFICATION_REQUIRED, $attention->kind);
        $this->resolve($attention->id, 'Proceed with the isolated repair.');

        $resumed = $this->gateway->prepareStage('VER-1', 'build');
        self::assertSame('Proceed with the isolated repair.', $resumed->attentionResolution?->response);
        self::assertCount(1, $resumed->routedValidationAttentionResolutions);
        self::assertSame(self::RESPONSE, $resumed->routedValidationAttentionResolutions[0]->response);
        self::assertStringContainsString(self::RESPONSE, $resumed->prompt);

        $state = (new ExecutionStateStore($this->fixture->root))->find('VER-1');
        self::assertNotNull($state);
        self::assertCount(1, $state->routedValidationAttentionIds);

        $this->build('build', self::VALID, 'ctx:repair-complete');
        self::assertSame('review', $this->validate()->currentStageId);
        $state = (new ExecutionStateStore($this->fixture->root))->find('VER-1');
        self::assertNotNull($state);
        self::assertSame([], $state->routedValidationAttentionIds);
    }

    /** @return iterable<string, array{string, int|string}> */
    public static function foreignResolutionLineage(): iterable
    {
        yield 'another Run' => ['run_id', 'run:VER-1:0000000000000000'];
        yield 'another Contract revision' => ['contract_revision', 99];
    }

    #[DataProvider('foreignResolutionLineage')]
    public function testARoutedValidationResponseFromAnotherRunOrRevisionIsRefused(string $field, int|string $value): void
    {
        $this->fixture->reachPreReviewWith("<?php\nbroken 1\n");
        $this->failUntilCap(2);
        $firstRepair = $this->gateway->prepareStage('VER-1', 'build');
        $validationAttentionId = $firstRepair->attentionResolution?->attentionId;
        self::assertNotNull($validationAttentionId);

        // Route the validation response past a nested clarification, as in #1167.
        $this->fixture->submit($this->gateway, $firstRepair, StageOutcome::NEEDS_CLARIFICATION, $firstRepair->candidateRevision, 'ctx:needs-clarification');
        $attention = $this->gateway->projection('VER-1')->attention;
        self::assertNotNull($attention);
        $this->resolve($attention->id, 'Proceed with the isolated repair.');
        $state = (new ExecutionStateStore($this->fixture->root))->find('VER-1');
        self::assertNotNull($state);
        self::assertSame([$validationAttentionId], $state->routedValidationAttentionIds);

        // The stored response now claims a different lineage than the current attempt.
        $path = (new ProjectLayout($this->fixture->root))->runChildFile(
            'VER-1',
            'attention-resolutions/' . hash('sha256', $validationAttentionId) . '.json',
        );
        $record = json_decode((string) file_get_contents($path), true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($record);
        self::assertNotSame($value, $record[$field]);
        $record[$field] = $value;
        file_put_contents($path, json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ATTENTION_RESOLUTION_STALE: routed validation response does not match the current execution attempt.');
        $this->gateway->prepareStage('VER-1', 'build');
    }

    public function testOlderExecutionStateRecoversValidationResponseAcrossClarification(): void
    {
        $this->fixture->reachPreReviewWith("<?php\nbroken 1\n");
        $this->failUntilCap(2);

        // Simulate a persisted state written before routed validation answers
        // were introduced. A later human clarification must not lose the reply.
        $statePath = (new ExecutionStateStore($this->fixture->root))->path('VER-1');
        $encodedState = file_get_contents($statePath);
        self::assertIsString($encodedState);
        $oldState = json_decode($encodedState, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($oldState);
        unset($oldState['routed_validation_attention_ids']);
        self::assertNotFalse(file_put_contents($statePath, json_encode($oldState, JSON_THROW_ON_ERROR)));

        $repair = $this->gateway->prepareStage('VER-1', 'build');
        self::assertSame(self::RESPONSE, $repair->attentionResolution?->response);
        $this->fixture->submit(
            $this->gateway,
            $repair,
            StageOutcome::NEEDS_CLARIFICATION,
            $repair->candidateRevision,
            'ctx:legacy-clarification',
        );
        $attention = $this->gateway->projection('VER-1')->attention;
        self::assertNotNull($attention);
        $this->resolve($attention->id, 'Continue after clarification.');

        $resumed = $this->gateway->prepareStage('VER-1', 'build');
        self::assertSame('Continue after clarification.', $resumed->attentionResolution?->response);
        self::assertCount(1, $resumed->routedValidationAttentionResolutions);
        self::assertSame(self::RESPONSE, $resumed->routedValidationAttentionResolutions[0]->response);
    }

    public function testLegacyValidationReplySurvivesOrdinaryRepairWithAnotherFailure(): void
    {
        $this->fixture->reachPreReviewWith("<?php\nbroken 1\n");
        $this->failUntilCap(2);

        // Model an old execution state with only last_attention_id.
        // Normal build completion must restore the reply before advancing to validation.
        $statePath = (new ExecutionStateStore($this->fixture->root))->path('VER-1');
        $encoded = file_get_contents($statePath);
        self::assertIsString($encoded);
        $oldState = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($oldState);
        unset($oldState['routed_validation_attention_ids']);
        self::assertNotFalse(file_put_contents($statePath, json_encode($oldState, JSON_THROW_ON_ERROR)));

        $this->build('build', "<?php\nbroken 4\n", 'ctx:legacy-repair-failed');
        $afterBuild = (new ExecutionStateStore($this->fixture->root))->find('VER-1');
        self::assertNotNull($afterBuild);
        self::assertCount(1, $afterBuild->routedValidationAttentionIds);

        $failed = $this->validate();
        self::assertSame('build', $failed->currentStageId);
        self::assertNull($failed->attention);
        $nextRepair = $this->gateway->prepareStage('VER-1', 'build');
        self::assertCount(1, $nextRepair->routedValidationAttentionResolutions);
        self::assertSame(self::RESPONSE, $nextRepair->routedValidationAttentionResolutions[0]->response);
        self::assertStringContainsString(self::RESPONSE, $nextRepair->prompt);

        $this->build('build', self::VALID, 'ctx:legacy-repaired');
        self::assertSame('review', $this->validate()->currentStageId);
        $passedState = (new ExecutionStateStore($this->fixture->root))->find('VER-1');
        self::assertNotNull($passedState);
        self::assertSame([], $passedState->routedValidationAttentionIds);
    }

    public function testPreviousValidationResponseSurvivesAnotherCappedFailure(): void
    {
        $this->fixture->reachPreReviewWith("<?php\nbroken 1\n");
        $this->failUntilCap(2);
        $firstState = (new ExecutionStateStore($this->fixture->root))->find('VER-1');
        self::assertNotNull($firstState);
        self::assertCount(1, $firstState->routedValidationAttentionIds);

        foreach ([4, 5, 6] as $failure) {
            $this->build('build', "<?php\nbroken $failure\n", 'ctx:broken-' . $failure);
            $projection = $this->validate();
        }
        self::assertNotNull($projection->attention);
        self::assertSame(AttentionKind::VALIDATION_CONFLICT, $projection->attention->kind);
        $this->resolve($projection->attention->id, 'Try a different repair, preserving the original decision.');

        $repair = $this->gateway->prepareStage('VER-1', 'build');
        self::assertCount(1, $repair->routedValidationAttentionResolutions);
        self::assertSame(self::RESPONSE, $repair->routedValidationAttentionResolutions[0]->response);
        self::assertSame('Try a different repair, preserving the original decision.', $repair->attentionResolution?->response);
        self::assertStringContainsString(self::RESPONSE, $repair->prompt);

        $this->build('build', self::VALID, 'ctx:validated');
        self::assertSame('review', $this->validate()->currentStageId);
        $finalState = (new ExecutionStateStore($this->fixture->root))->find('VER-1');
        self::assertNotNull($finalState);
        self::assertSame([], $finalState->routedValidationAttentionIds);
    }

    public function testEveryFailedPolicyVerifyStopsForAHumanAndOnlyAnAuthorizedRepairReturnsToBuild(): void
    {
        $fixture = new VerifyStageRunFixture(inPlace: true);
        try {
            $mode = ExecutionVerifyCandidateValidationTest::modeFile(3);
            $base = ExecutionVerifyCandidateValidationTest::enterPolicyRun($fixture, ['php -l src/Foo.php'], [ExecutionVerifyCandidateValidationTest::exitFromFile($mode)]);
            ExecutionVerifyCandidateValidationTest::reachPolicyPreReview($fixture, $base, "<?php\nfinal class Foo { public const int X = 1; }\n");

            // #1528: a failed verify never repairs on its own, so it has no automatic repair cap either: each failure,
            // in every round, stops at Attention even though pre-review validation passes between them.
            for ($round = 1; $round <= ExecutionStateStore::MAX_VALIDATION_FAILURES; ++$round) {
                $preReview = ExecutionVerifyCandidateValidationTest::validate($fixture, 'pre-review-validation');
                self::assertSame('review', $preReview->currentStageId, 'round ' . $round);
                ExecutionVerifyCandidateValidationTest::passPolicyReview($fixture, 'ctx:review-' . $round);
                $verify = ExecutionVerifyCandidateValidationTest::validate($fixture, 'verify');
                self::assertFalse($verify->complete(), 'a failed verify never completes the pipeline');
                $attention = $verify->attention;
                self::assertNotNull($attention, 'round ' . $round);
                self::assertSame(AttentionKind::RUNNER_FAILED, $attention->kind);
                self::assertSame('verify', $verify->currentStageId);

                $resumed = (new WorkflowHumanDecisionService($fixture->root))->resolveAttention('VER-1', $attention->id, 'lars', self::RESPONSE, route: AttentionResolution::ROUTE_REPAIR);
                self::assertNull($resumed->attention);
                self::assertSame('build', $resumed->currentStageId);
                ExecutionVerifyCandidateValidationTest::buildPolicyCandidate($fixture, $base, 'build', "<?php\nfinal class Foo { public const int X = " . ($round + 1) . "; }\n", 'ctx:build-' . ($round + 1));
            }

            // A repaired candidate passes the whole chain again before verify can complete the pipeline.
            file_put_contents($mode, '0');
            self::assertSame('review', ExecutionVerifyCandidateValidationTest::validate($fixture, 'pre-review-validation')->currentStageId);
            ExecutionVerifyCandidateValidationTest::passPolicyReview($fixture, 'ctx:review-fixed');
            self::assertTrue(ExecutionVerifyCandidateValidationTest::validate($fixture, 'verify')->complete());
        } finally {
            ExecutionVerifyCandidateValidationTest::removeModeFiles();
            $fixture->remove();
        }
    }

    private function failUntilCap(int $firstNext): void
    {
        for ($next = $firstNext; $next <= 3; ++$next) {
            $this->validate();
            $this->build('build', "<?php\nbroken $next\n", 'ctx:broken-' . $next);
        }
        $attention = $this->validate()->attention;
        self::assertNotNull($attention);
        $this->resolve($attention->id);
    }

    private function makeLastValidationEvidenceUnreadable(): void
    {
        $this->makeValidationEvidenceUnreadable(-1);
    }

    /** @param int $failure index among the accepted pre-review-validation results; -1 for the last one */
    private function makeValidationEvidenceUnreadable(int $failure): void
    {
        $state = (new ExecutionStateStore($this->fixture->root))->find('VER-1');
        self::assertNotNull($state);
        $validations = array_values(array_filter(
            $state->history,
            static fn ($accepted): bool => $accepted->result->stageId === 'pre-review-validation',
        ));
        $accepted = $validations[$failure < 0 ? count($validations) + $failure : $failure] ?? null;
        self::assertNotNull($accepted);
        $references = $accepted->result->validationReferences;
        $reference = end($references);
        self::assertIsString($reference);
        self::assertSame(1, preg_match('/^execution-evidence:sha256:([a-f0-9]{64})$/', $reference, $matches));
        $path = (new ProjectLayout($this->fixture->root))->runChildFile('VER-1', 'execution-evidence/' . ($matches[1] ?? '') . '.json');
        self::assertFileExists($path);
        file_put_contents($path, '{');
    }

    private function validate(string $stage = 'pre-review-validation'): ExecutionProjection
    {
        return $this->gateway->runDeterministicStage('VER-1', $stage, $this->fixture->workspace);
    }

    private function resolve(string $attentionId, string $response = self::RESPONSE): ExecutionProjection
    {
        return (new WorkflowHumanDecisionService($this->fixture->root))->resolveAttention('VER-1', $attentionId, 'lars', $response);
    }

    private function build(string $stageId, string $source, string $context): void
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
