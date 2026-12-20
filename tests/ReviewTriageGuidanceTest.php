<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Execution\ReviewTriageGuidance;

/**
 * The review triage rule has one source (#345). A governed review stage renders it from ReviewTriageGuidance; a
 * review a host runs outside the pipeline reads it from the review skills and reviewer subagents, which quote it
 * verbatim. This test fails as soon as a copy drifts from the source.
 */
final class ReviewTriageGuidanceTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function reviewGuidanceFiles(): iterable
    {
        foreach ([
            'resources/skills/agent-loop-code-review/SKILL.md',
            'resources/skills/agent-loop-blindspot-review/SKILL.md',
            'resources/subagents/agent-loop-code-reviewer.md',
            'resources/subagents/agent-loop-blindspot-reviewer.md',
        ] as $path) {
            yield $path => [$path];
        }
    }

    #[DataProvider('reviewGuidanceFiles')]
    public function testEveryReviewGuidanceFileQuotesTheTriageRuleVerbatim(string $path): void
    {
        $text = file_get_contents(dirname(__DIR__) . '/' . $path);
        self::assertIsString($text);

        $expected = implode("\n", array_map(static fn (string $line): string => '- ' . $line, ReviewTriageGuidance::REVIEW));
        self::assertStringContainsString("## Triage Before Blocking\n", $text);
        self::assertStringContainsString($expected . "\n", $text, $path . ' must quote ReviewTriageGuidance::REVIEW unchanged.');
        self::assertStringContainsString('needs_clarification', $text, $path . ' must name the pipeline outcome for a question.');
    }

    public function testTheRuleSeparatesBlockingFromObservationAndUnknown(): void
    {
        $rule = implode("\n", ReviewTriageGuidance::REVIEW);

        self::assertStringContainsString('A finding is not an implementation order.', $rule);
        self::assertStringContainsString('A risk that existed before this diff still blocks when it breaks a binding requirement or security rule.', $rule);
        self::assertStringContainsString('Missing evidence is unknown, not a pass.', $rule);
        self::assertStringContainsString('ask the developer that one question', $rule);
        self::assertStringContainsString('Your analysis may cross module boundaries; a change you ask for must fit the approved change scope.', $rule);
    }

    public function testThePremiseCheckKeepsTheBoundedOutcomesOf345WithoutANewPhase(): void
    {
        $check = implode("\n", ReviewTriageGuidance::PREMISE_CHECK);

        self::assertSame(2, ReviewTriageGuidance::PREMISE_CHECK_FROM_ROUND, 'The second review round of a Run triggers the check.');
        self::assertStringContainsString('only when concrete evidence calls for it', ReviewTriageGuidance::PREMISE_CHECK_FIRST_ROUND);
        self::assertStringContainsString('continue fixing', $check);
        self::assertStringContainsString('use the simpler route within this Run and the approved scope', $check);
        self::assertStringContainsString('dispute a finding that is not a defect against the Contract', $check);
        self::assertStringContainsString('return needs_clarification when the better route would change the goal, the acceptance criteria or the scope', $check);
        self::assertStringContainsString('Do not widen the scope or add infrastructure only to keep the current approach viable.', $check);
        self::assertStringContainsString('This check is not a new phase and needs no separate record', $check);
    }
}
