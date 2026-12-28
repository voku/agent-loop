<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Execution\AcceptedStageResult;
use voku\AgentLoop\Execution\AttentionKind;
use voku\AgentLoop\Execution\AttentionRequest;
use voku\AgentLoop\Execution\ExecutionFlow;
use voku\AgentLoop\Execution\ExecutionFlowProjector;
use voku\AgentLoop\Execution\ExecutionPlan;
use voku\AgentLoop\Execution\ExecutionProfile;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionState;
use voku\AgentLoop\Execution\HandoffEnvelope;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Execution\StageResult;

/**
 * The flow shows the frozen plan and the accepted results and nothing else. ExecutionReviewRoundTest compares it with
 * ExecutionStateStore after every result of a real Run.
 *
 * @internal
 */
final class ExecutionFlowProjectorTest extends TestCase
{
    /** @var list<array{0: string, 1: int, 2: StageOutcome, 3?: string|null}> */
    private const array TO_ROUND = [
        ['investigate', 1, StageOutcome::COMPLETED, 'build'],
        ['build', 1, StageOutcome::COMPLETED, 'pre-review-validation'],
        ['pre-review-validation', 1, StageOutcome::PASS, 'correctness-review'],
    ];

    public function testAReviewRoundIsNoSequence(): void
    {
        $flow = (new ExecutionFlowProjector())->project(self::plan(), null);

        self::assertSame([
            'investigate completed build',
            'build completed pre-review-validation',
            'pre-review-validation pass correctness-review',
            'pre-review-validation pass blindspot-review',
            'pre-review-validation failed build',
            'correctness-review pass verify',
            'correctness-review changes_required build',
            'blindspot-review pass verify',
            'blindspot-review changes_required build',
            'verify pass end',
        ], self::routes($flow));
        self::assertSame(['investigate' => 'current', 'build' => 'pending', 'pre-review-validation' => 'pending', 'correctness-review' => 'pending', 'blindspot-review' => 'pending', 'verify' => 'pending'], self::statuses($flow));
        self::assertSame([], $flow->transitions);
        self::assertFalse($flow->complete);
    }

    /** Outside a round the routes are the transitions of the plan, one by one. */
    #[DataProvider('plansWithoutARound')]
    public function testAPlanWithoutARoundKeepsItsTransitions(ExecutionProfileName $profile): void
    {
        $plan = self::plan($profile);
        $expected = [];
        foreach ($plan->stages as $stage) {
            foreach ($stage->transitions as $outcome => $next) {
                $expected[] = $stage->id . ' ' . $outcome . ' ' . ($next ?? 'end');
            }
        }

        self::assertSame([], $plan->reviewRound());
        self::assertSame($expected, self::routes((new ExecutionFlowProjector())->project($plan, null)));
    }

    /** @return iterable<string, array{ExecutionProfileName}> */
    public static function plansWithoutARound(): iterable
    {
        yield 'one review' => [ExecutionProfileName::SURGICAL];
        yield 'hardened' => [ExecutionProfileName::HARDENED];
    }

    public function testAReviewAppendedAfterTheRoundIsWhereTheRoundLeads(): void
    {
        $profile = ExecutionProfile::firstParty(ExecutionProfileName::STANDARD)->withRequiredReviewers(['security']);
        $routes = self::routes((new ExecutionFlowProjector())->project(self::plan(profile: $profile, required: ['security']), null));

        self::assertContains('correctness-review pass security-review', $routes);
        self::assertContains('blindspot-review pass security-review', $routes);
        self::assertContains('security-review pass verify', $routes);
        self::assertNotContains('pre-review-validation pass security-review', $routes);
    }

    public function testAnOpenRoundHasTakenNoRouteAndShowsTheReviewsThatCanStillAnswer(): void
    {
        $open = self::project([...self::TO_ROUND], 'correctness-review', 1);
        self::assertSame(['pre-review-validation pass correctness-review', 'pre-review-validation pass blindspot-review'], self::taken($open, 2));
        self::assertSame('current', self::statuses($open)['correctness-review']);
        self::assertSame('current', self::statuses($open)['blindspot-review']);
        self::assertSame('done', self::statuses($open)['pre-review-validation']);

        $half = self::project([...self::TO_ROUND, ['blindspot-review', 1, StageOutcome::PASS, 'correctness-review']], 'correctness-review', 1);
        self::assertSame([], self::taken($half, 3), 'The handoff names the other open review, but that is no route.');
        self::assertSame('current', self::statuses($half)['correctness-review']);
        self::assertSame('done', self::statuses($half)['blindspot-review']);
        self::assertSame('pending', self::statuses($half)['verify']);
    }

    public function testTheCompleteRoundTakesTheRoutesOfTheVerdictsThatDecidedIt(): void
    {
        $passed = self::project([
            ...self::TO_ROUND,
            ['blindspot-review', 1, StageOutcome::PASS, 'correctness-review'],
            ['correctness-review', 1, StageOutcome::PASS, 'verify'],
            ['verify', 1, StageOutcome::PASS, null],
        ], null, 0);
        self::assertSame(['correctness-review pass verify', 'blindspot-review pass verify'], self::taken($passed, 4));
        self::assertSame(['verify pass end'], self::taken($passed, 5));
        self::assertTrue($passed->complete);
        self::assertSame(['done'], array_values(array_unique(self::statuses($passed))));

        // A pass that completes the round after a finding leads to the rework by the finding's route, not by its own.
        $rejected = self::project([
            ...self::TO_ROUND,
            ['correctness-review', 1, StageOutcome::CHANGES_REQUIRED, 'blindspot-review'],
            ['blindspot-review', 1, StageOutcome::PASS, 'build'],
        ], 'build', 2);
        self::assertSame(['correctness-review changes_required build'], self::taken($rejected, 4));
        self::assertSame(['investigate' => 'done', 'build' => 'current', 'pre-review-validation' => 'pending', 'correctness-review' => 'pending', 'blindspot-review' => 'pending', 'verify' => 'pending'], self::statuses($rejected));
        self::assertSame(2, $rejected->stages[1]->attempt);
        self::assertNull($rejected->stages[0]->attempt);
    }

    public function testARunThatWaitsForAHumanHasNotMoved(): void
    {
        $history = [
            ...self::TO_ROUND,
            ['correctness-review', 1, StageOutcome::PASS, 'blindspot-review'],
            ['blindspot-review', 1, StageOutcome::PASS, 'verify'],
            ['verify', 1, StageOutcome::FAILED],
        ];
        $plan = self::plan(validationPolicy: ['pre_review' => ['composer test'], 'acceptance' => ['composer ci']]);
        $attention = new AttentionRequest('attention:1', $plan->taskId, $plan->runId, AttentionKind::RUNNER_FAILED, 'verify failed', 'verify', '2026-12-14T10:00:00+00:00');

        $waiting = self::project($history, 'verify', 1, $plan, $attention);
        self::assertSame([], self::taken($waiting, 5));
        self::assertSame('waiting', self::statuses($waiting)['verify']);
        self::assertNull($waiting->stages[5]->attempt);
        self::assertSame(AttentionKind::RUNNER_FAILED, $waiting->attention);
        self::assertFalse($waiting->complete);

        // The human sent it to the repair, or let verify run again.
        $repaired = self::project($history, 'build', 2, $plan);
        self::assertSame(['verify failed build'], self::taken($repaired, 5));
        self::assertTrue($repaired->routes[$repaired->transitions[5]->routes[0]]->humanOnly);
        self::assertSame([], self::taken(self::project($history, 'verify', 2, $plan), 5));
        self::assertSame(1, count(array_filter($repaired->routes, static fn ($route): bool => $route->humanOnly)));
    }

    public function testAStateOfAnotherPlanIsRefused(): void
    {
        $state = self::state(self::plan(ExecutionProfileName::SURGICAL), [], 'build', 1);

        $this->expectException(InvalidArgumentException::class);
        (new ExecutionFlowProjector())->project(self::plan(), $state);
    }

    public function testForTaskGivesNothingWithoutAPlan(): void
    {
        self::assertNull((new ExecutionFlowProjector())->forTask(sys_get_temp_dir() . '/agent-loop-no-flow-' . bin2hex(random_bytes(5)), 'RUN-1'));
    }

    /** @return list<string> */
    private static function routes(ExecutionFlow $flow): array
    {
        return array_map(static fn ($route): string => $route->from . ' ' . $route->outcome->value . ' ' . ($route->to ?? 'end'), $flow->routes);
    }

    /** @return list<string> */
    private static function taken(ExecutionFlow $flow, int $transition): array
    {
        $routes = self::routes($flow);

        return array_map(static fn (int $route): string => $routes[$route], $flow->transitions[$transition]->routes);
    }

    /** @return array<string, string> */
    private static function statuses(ExecutionFlow $flow): array
    {
        $statuses = [];
        foreach ($flow->stages as $stage) {
            $statuses[$stage->id] = $stage->status->value;
        }

        return $statuses;
    }

    /**
     * @param non-empty-list<string>|null $required
     * @param array{pre_review: non-empty-list<string>, acceptance: non-empty-list<string>}|null $validationPolicy
     */
    private static function plan(
        ExecutionProfileName $name = ExecutionProfileName::STANDARD,
        ?ExecutionProfile $profile = null,
        ?array $required = null,
        ?array $validationPolicy = null,
    ): ExecutionPlan {
        return ExecutionPlan::resolve(
            $profile ?? ExecutionProfile::firstParty($name),
            'RUN-1',
            'run:RUN-1:1',
            1,
            ['path' => '.agent-loop/contracts/RUN-1/contract.json', 'sha256' => 'sha256:' . str_repeat('a', 64)],
            str_repeat('b', 40),
            '2026-12-14T09:00:00+00:00',
            requiredReviewers: $required,
            validationPolicy: $validationPolicy,
        );
    }

    /** @param list<array{0: string, 1: int, 2: StageOutcome, 3?: string|null}> $history */
    private static function project(array $history, ?string $current, int $attempt, ?ExecutionPlan $plan = null, ?AttentionRequest $attention = null): ExecutionFlow
    {
        $plan ??= self::plan();

        return (new ExecutionFlowProjector())->project($plan, self::state($plan, $history, $current, $attempt, $attention));
    }

    /** @param list<array{0: string, 1: int, 2: StageOutcome, 3?: string|null}> $history stage, attempt, outcome and the stage of its handoff, when it has one */
    private static function state(ExecutionPlan $plan, array $history, ?string $current, int $attempt, ?AttentionRequest $attention = null): ExecutionState
    {
        $accepted = [];
        foreach ($history as $index => $entry) {
            $accepted[] = new AcceptedStageResult(
                new StageResult('submission:' . $index, $plan->taskId, $plan->runId, $plan->contractRevision, $plan->digest(), $entry[0], $entry[1], $entry[2], 'candidate:1', [], [], 'summary'),
                array_key_exists(3, $entry)
                    ? new HandoffEnvelope($plan->taskId, $plan->runId, $plan->contractRevision, $entry[0], $entry[3], 'candidate:1', $plan->digest(), [], [], '2026-12-14T10:00:00+00:00')
                    : null,
                '2026-12-14T10:00:00+00:00',
            );
        }

        return new ExecutionState($plan->taskId, $plan->runId, $plan->contractRevision, $plan->digest(), $current, $attempt, 'candidate:1', $attention, $accepted);
    }
}
