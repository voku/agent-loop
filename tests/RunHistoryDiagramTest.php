<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Execution\AcceptedStageResult;
use voku\AgentLoop\Execution\AttentionKind;
use voku\AgentLoop\Execution\AttentionRequest;
use voku\AgentLoop\Execution\ExecutionPlan;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionProfile;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionState;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\HandoffEnvelope;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Execution\StageResult;
use voku\AgentLoop\Presentation\Mermaid\MermaidDiagram;
use voku\AgentLoop\Presentation\Mermaid\MermaidSubsetValidator;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\Run\CanonicalJson;
use voku\AgentLoop\Workflow\RunHistory;
use voku\AgentLoop\Workflow\RunHistoryDiagram;

/**
 * The review page's diagram is derived from the frozen execution plan and the Run's execution history, so there is
 * no second, hand-kept picture of a Run: the same state gives the same Mermaid source, and a state the builder
 * cannot explain gives none.
 *
 * @internal
 */
final class RunHistoryDiagramTest extends TestCase
{
    private const string SECRET = 'MODEL-WRITTEN-TEXT';

    public function testColumnsFollowThePlanAndArrowsFollowTheHistoryThroughARepairLoop(): void
    {
        $plan = self::plan();
        $state = self::state($plan, null, 0, [
            ['investigate', 1, StageOutcome::COMPLETED],
            ['build', 1, StageOutcome::COMPLETED],
            ['pre-review-validation', 1, StageOutcome::PASS],
            ['correctness-review', 1, StageOutcome::PASS],
            ['blindspot-review', 1, StageOutcome::CHANGES_REQUIRED],
            ['build', 2, StageOutcome::COMPLETED],
            ['pre-review-validation', 2, StageOutcome::PASS],
            ['correctness-review', 2, StageOutcome::PASS],
            ['blindspot-review', 2, StageOutcome::PASS],
            ['verify', 1, StageOutcome::PASS],
        ]);

        $diagram = self::english()->diagram($plan, $state);

        self::assertInstanceOf(MermaidDiagram::class, $diagram);
        self::assertSame(<<<'MERMAID'
            sequenceDiagram
                participant s1 as investigate
                participant s2 as build
                participant s3 as pre-review-validation
                participant s4 as correctness-review
                participant s5 as blindspot-review
                participant s6 as verify
                participant done as end of the plan
                s1 ->> s2: completed
                s2 ->> s3: completed
                s3 ->> s4: pass
                s4 ->> s5: pass
                s5 ->> s2: changes_required
                s2 ->> s3: completed
                s3 ->> s4: pass
                s4 ->> s5: pass
                s5 ->> s6: pass
                s6 ->> done: pass
                Note over done: Run is here: the plan is complete

            MERMAID, $diagram->source);
        self::assertSame(MermaidDiagram::SEQUENCE, $diagram->type);
        self::assertTrue((new MermaidSubsetValidator())->validate($diagram->source)->isValid());
        // The text version a page shows without JavaScript says the same, with the stage ids as recorded.
        self::assertContains('5. blindspot-review -> build: changes_required', $diagram->outline);
        self::assertContains('Note over end of the plan: Run is here: the plan is complete', $diagram->outline);
        // The same plan and state give the same bytes; nothing model-written and no time is in them.
        self::assertSame($diagram->source, self::english()->diagram($plan, $state)?->source);
        self::assertStringNotContainsString(self::SECRET, $diagram->source);
        self::assertStringNotContainsString('2026', $diagram->source);
    }

    public function testAReviewRoundVerdictIsDrawnToTheStageTheRunMovedTo(): void
    {
        // The plan of a review round keeps the chain's transitions (blindspot-review: pass -> verify), but a round
        // with a finding leads to build. The recorded handoff says where the Run moved, in either submission order.
        $plan = self::plan();
        self::assertSame(['correctness-review', 'blindspot-review'], $plan->reviewRound());
        $state = self::state($plan, 'build', 2, [
            ['build', 1, StageOutcome::COMPLETED, 'pre-review-validation'],
            ['pre-review-validation', 1, StageOutcome::PASS, 'correctness-review'],
            ['correctness-review', 1, StageOutcome::CHANGES_REQUIRED, 'blindspot-review'],
            ['blindspot-review', 1, StageOutcome::PASS, 'build'],
        ]);
        $source = (string) self::english()->diagram($plan, $state)?->source;
        self::assertStringContainsString("    s3 ->> s4: pass
    s4 ->> s5: changes_required
    s5 ->> s2: pass
    Note over s2: Run is here, attempt 2
", $source);

        $reversed = self::state($plan, 'build', 2, [
            ['pre-review-validation', 1, StageOutcome::PASS, 'correctness-review'],
            ['blindspot-review', 1, StageOutcome::PASS, 'correctness-review'],
            ['correctness-review', 1, StageOutcome::CHANGES_REQUIRED, 'build'],
        ]);
        self::assertStringContainsString("    s5 ->> s4: pass
    s4 ->> s2: changes_required
", (string) self::english()->diagram($plan, $reversed)?->source);

        // At the review budget the round's last pass carries the finding's handoff (correctness-review -> build), but
        // the Run waits at that review for the human: the pass is drawn to where the Run stands, not to a rework
        // that has not started.
        $capped = self::state($plan, 'correctness-review', 1, [
            ['correctness-review', 1, StageOutcome::CHANGES_REQUIRED, 'blindspot-review'],
            ['blindspot-review', 1, StageOutcome::PASS, 'build', 'correctness-review'],
        ], new AttentionRequest('attention:1', $plan->taskId, $plan->runId, AttentionKind::REVIEW_CHANGES_REQUIRED, self::SECRET, 'correctness-review', '2026-12-14T10:00:00+00:00'));
        self::assertStringContainsString("    s4 ->> s5: changes_required
    s5 ->> s4: pass
    Note over s4: ", (string) self::english()->diagram($plan, $capped)?->source);

        // Only a round verdict follows its handoff: another outcome of a round stage, and every other stage, is
        // drawn by the plan as before, whatever a handoff names.
        $other = self::state($plan, 'blindspot-review', 2, [
            ['build', 1, StageOutcome::COMPLETED, 'verify'],
            ['blindspot-review', 1, StageOutcome::NEEDS_CLARIFICATION, 'build'],
        ]);
        self::assertStringContainsString("    s2 ->> s3: completed
    s5 ->> s5: needs_clarification
", (string) self::english()->diagram($plan, $other)?->source);
    }

    public function testARunInProgressIsMarkedAtItsCurrentStageAndHasNoEndColumnYet(): void
    {
        $plan = self::plan();
        $state = self::state($plan, 'build', 1, [['investigate', 1, StageOutcome::COMPLETED]]);

        $source = (string) self::english()->diagram($plan, $state)?->source;

        self::assertStringContainsString("    participant s6 as verify\n    s1 ->> s2: completed\n    Note over s2: Run is here, attempt 1\n", $source);
        self::assertStringNotContainsString('participant done', $source);
    }

    public function testTheHistoryGivesTheDrawingItsColumnsArrowsAndNoteAsTheMermaidSourceNamesThem(): void
    {
        $plan = self::plan();
        $attention = new AttentionRequest('attention:1', $plan->taskId, $plan->runId, AttentionKind::RUNNER_FAILED, self::SECRET, 'build', '2026-12-14T10:00:00+00:00');
        $waiting = self::english()->history($plan, self::state($plan, 'build', 1, [
            ['investigate', 1, StageOutcome::COMPLETED],
            ['build', 1, StageOutcome::FAILED],
        ], $attention));

        self::assertInstanceOf(RunHistory::class, $waiting);
        self::assertSame(['investigate', 'build', 'pre-review-validation', 'correctness-review', 'blindspot-review', 'verify'], $waiting->columns);
        self::assertSame([['from' => 0, 'to' => 1, 'label' => 'completed'], ['from' => 1, 'to' => 1, 'label' => 'failed']], $waiting->arrows);
        self::assertSame(1, $waiting->noteColumn);
        self::assertSame('Run waits here for a human: runner_failed', $waiting->note);
        self::assertSame($waiting->diagram->source, self::english()->diagram($plan, self::state($plan, 'build', 1, [
            ['investigate', 1, StageOutcome::COMPLETED],
            ['build', 1, StageOutcome::FAILED],
        ], $attention))?->source);

        // The end of the plan is a column of its own, after the stages, once an arrow or the note points there.
        $complete = self::english()->history($plan, self::state($plan, null, 0, [['verify', 1, StageOutcome::PASS]]));
        self::assertInstanceOf(RunHistory::class, $complete);
        self::assertSame('end of the plan', $complete->columns[6]);
        self::assertCount(7, $complete->columns);
        self::assertSame([['from' => 5, 'to' => 6, 'label' => 'pass']], $complete->arrows);
        self::assertSame(6, $complete->noteColumn);
        self::assertSame('Run is here: the plan is complete', $complete->note);
    }

    public function testAFailedStageWithoutARouteStaysAtItsStageAndTheNoteNamesTheAttentionKind(): void
    {
        $plan = self::plan();
        $attention = new AttentionRequest('attention:1', $plan->taskId, $plan->runId, AttentionKind::RUNNER_FAILED, self::SECRET, 'build', '2026-12-14T10:00:00+00:00');
        $state = self::state($plan, 'build', 1, [
            ['investigate', 1, StageOutcome::COMPLETED],
            ['build', 1, StageOutcome::FAILED],
        ], $attention);

        $diagram = self::english()->diagram($plan, $state);

        self::assertInstanceOf(MermaidDiagram::class, $diagram);
        // The standard plan routes a failed build nowhere: the arrow returns to its own column.
        self::assertStringEndsWith("    s1 ->> s2: completed\n    s2 ->> s2: failed\n    Note over s2: Run waits here for a human: runner_failed\n", $diagram->source);
        self::assertStringNotContainsString(self::SECRET, $diagram->source);

        // A failed validation the plan does route points at the stage that repairs it.
        $repair = self::state($plan, 'build', 2, [
            ['investigate', 1, StageOutcome::COMPLETED],
            ['build', 1, StageOutcome::COMPLETED],
            ['pre-review-validation', 1, StageOutcome::FAILED],
        ]);
        self::assertStringEndsWith("    s3 ->> s2: failed\n    Note over s2: Run is here, attempt 2\n", (string) self::english()->diagram($plan, $repair)?->source);
    }

    /** No outcome has a notation of its own: a token the builder knows nothing about draws like every other. */
    #[DataProvider('outcomes')]
    public function testEveryOutcomeTokenIsShownAsRecordedInTheSameNotation(StageOutcome $outcome): void
    {
        $plan = self::plan();
        $route = $plan->stage('investigate')->transitions[$outcome->value] ?? 'investigate';
        $target = ['investigate' => 's1', 'build' => 's2'][$route];

        $diagram = self::english()->diagram($plan, self::state($plan, 'investigate', 2, [['investigate', 1, $outcome]]));

        self::assertInstanceOf(MermaidDiagram::class, $diagram);
        self::assertStringEndsWith("    s1 ->> {$target}: {$outcome->value}\n    Note over s1: Run is here, attempt 2\n", $diagram->source);
        self::assertContains("1. investigate -> {$route}: {$outcome->value}", $diagram->outline);
    }

    /** @return iterable<string, array{StageOutcome}> */
    public static function outcomes(): iterable
    {
        foreach (StageOutcome::cases() as $outcome) {
            yield $outcome->value => [$outcome];
        }
    }

    public function testThereIsNoDiagramRatherThanAGuess(): void
    {
        $plan = self::plan();
        $builder = self::english();
        $history = [['investigate', 1, StageOutcome::COMPLETED]];

        self::assertNull($builder->diagram($plan, self::state($plan, 'investigate', 1, [])), 'A Run without an accepted result has no history to draw.');
        self::assertNull($builder->diagram(self::plan(ExecutionProfileName::SURGICAL), self::state($plan, 'build', 1, $history)), 'The state is bound to another plan.');
        self::assertNull($builder->diagram($plan, self::state($plan, 'deploy', 1, $history)), 'The plan does not name the current stage.');
        self::assertNull($builder->diagram($plan, self::state($plan, 'build', 1, [['deploy', 1, StageOutcome::COMPLETED]])), 'The plan does not name the stage of a result.');

        // The renderer's subset bounds a diagram at 120 arrows; a longer history is not cut to fit.
        $rounds = [];
        for ($attempt = 1; $attempt <= MermaidSubsetValidator::MAX_EDGES / 2 + 1; ++$attempt) {
            $rounds[] = ['build', $attempt, StageOutcome::COMPLETED];
            $rounds[] = ['pre-review-validation', $attempt, StageOutcome::FAILED];
        }
        self::assertNull($builder->diagram($plan, self::state($plan, 'build', $attempt, $rounds)));
        self::assertInstanceOf(MermaidDiagram::class, $builder->diagram($plan, self::state($plan, 'build', $attempt, array_slice($rounds, 0, MermaidSubsetValidator::MAX_EDGES))));
    }

    public function testAGermanCatalogTranslatesTheFixedWordsAndKeepsStageIdsAndTokens(): void
    {
        $plan = self::plan();
        $german = new RunHistoryDiagram(MessageCatalog::forLanguage('de-DE'));
        $attention = new AttentionRequest('attention:1', $plan->taskId, $plan->runId, AttentionKind::REVIEW_CHANGES_REQUIRED, self::SECRET, 'correctness-review', '2026-12-14T10:00:00+00:00');

        $complete = $german->diagram($plan, self::state($plan, null, 0, [['verify', 1, StageOutcome::PASS]]));
        self::assertInstanceOf(MermaidDiagram::class, $complete);
        self::assertStringEndsWith("    participant done as Ende des Plans\n    s6 ->> done: pass\n    Note over done: Run steht hier: Der Plan ist abgeschlossen\n", $complete->source);

        $waiting = $german->diagram($plan, self::state($plan, 'correctness-review', 3, [['correctness-review', 3, StageOutcome::CHANGES_REQUIRED]], $attention));
        self::assertInstanceOf(MermaidDiagram::class, $waiting);
        self::assertStringEndsWith("    s4 ->> s2: changes_required\n    Note over s4: Run wartet hier auf einen Menschen: review_changes_required\n", $waiting->source);

        $running = $german->diagram($plan, self::state($plan, 'build', 2, [['investigate', 1, StageOutcome::COMPLETED]]));
        self::assertStringEndsWith("    Note over s2: Run steht hier, Versuch 2\n", (string) $running?->source);
    }

    /** ReviewResultSummaryTest reads the diagram of a real Run from the page; here is what gives none. */
    public function testForTaskGivesNothingWithoutAPlanAStateOrTheRunOfTheCurrentContractRevision(): void
    {
        $root = sys_get_temp_dir() . '/agent-loop-run-history-' . bin2hex(random_bytes(5));
        try {
            $plan = self::plan();
            self::assertNull(self::english()->forTask($root, $plan->taskId));

            self::writeJson((new ExecutionPlanStore($root))->path($plan->taskId), $plan->toArray());
            self::assertNull(self::english()->forTask($root, $plan->taskId), 'A plan without execution state has no history.');

            $state = self::state($plan, 'build', 1, [['investigate', 1, StageOutcome::COMPLETED]]);
            self::writeJson((new ExecutionStateStore($root))->path($plan->taskId), $state->toArray());
            self::assertInstanceOf(MermaidDiagram::class, self::english()->diagram($plan, $state));
            self::assertNull(self::english()->forTask($root, $plan->taskId), 'A history is drawn only for the governed Run of the current Contract revision.');
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    private static function english(): RunHistoryDiagram
    {
        return new RunHistoryDiagram(MessageCatalog::forLanguage(MessageCatalog::SOURCE_LANGUAGE));
    }

    private static function plan(ExecutionProfileName $profile = ExecutionProfileName::STANDARD): ExecutionPlan
    {
        return ExecutionPlan::resolve(
            ExecutionProfile::firstParty($profile),
            'RUN-1',
            'run:RUN-1:1',
            1,
            ['path' => '.agent-loop/contracts/RUN-1/contract.json', 'sha256' => 'sha256:' . str_repeat('a', 64)],
            str_repeat('b', 40),
            '2026-12-14T09:00:00+00:00',
        );
    }

    /**
     * @param list<array{0: string, 1: int, 2: StageOutcome, 3?: string, 4?: string}> $history stage id, attempt and outcome of each accepted result, in order, the stage its recorded handoff names when it has one, and the stage that handoff comes from when it is not the result's own
     */
    private static function state(ExecutionPlan $plan, ?string $currentStageId, int $currentAttempt, array $history, ?AttentionRequest $attention = null): ExecutionState
    {
        $accepted = [];
        foreach ($history as $index => $entry) {
            [$stageId, $attempt, $outcome] = $entry;
            $accepted[] = new AcceptedStageResult(
                new StageResult(
                    'submission:' . $index,
                    $plan->taskId,
                    $plan->runId,
                    $plan->contractRevision,
                    $plan->digest(),
                    $stageId,
                    $attempt,
                    $outcome,
                    'candidate:1',
                    [],
                    [],
                    self::SECRET . ' summary',
                    null,
                    [],
                    [self::SECRET . ' observation'],
                ),
                isset($entry[3])
                    ? new HandoffEnvelope($plan->taskId, $plan->runId, $plan->contractRevision, $entry[4] ?? $stageId, $entry[3], 'candidate:1', $plan->digest(), [], [], '2026-12-14T10:00:00+00:00')
                    : null,
                '2026-12-14T10:00:00+00:00',
            );
        }

        return new ExecutionState($plan->taskId, $plan->runId, $plan->contractRevision, $plan->digest(), $currentStageId, $currentAttempt, 'candidate:1', $attention, $accepted);
    }

    /** @param array<string, mixed> $value */
    private static function writeJson(string $path, array $value): void
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o775, true);
        }
        file_put_contents($path, CanonicalJson::pretty($value));
    }
}
