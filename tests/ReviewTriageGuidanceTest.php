<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Execution\ReviewTriageGuidance;

/**
 * The review triage rule has one source (#345). A governed review stage renders it from ReviewTriageGuidance; a
 * review a host runs outside the pipeline reads it from references/triage.md of the review skill, which quotes it
 * verbatim. This test fails as soon as a copy drifts from the source, and when a stage reviewer would read it twice:
 * the stage prompt names the skill, and the subagent loads it.
 */
final class ReviewTriageGuidanceTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function reviewers(): iterable
    {
        yield 'code review' => ['agent-loop-code-review', 'agent-loop-code-reviewer'];
        yield 'blind-spot review' => ['agent-loop-blindspot-review', 'agent-loop-blindspot-reviewer'];
    }

    #[DataProvider('reviewers')]
    public function testOneReviewReadsTheTriageRuleOnce(string $skill, string $subagent): void
    {
        $resources = dirname(__DIR__) . '/resources';
        $reference = file_get_contents($resources . '/skills/' . $skill . '/references/triage.md');
        $skillText = file_get_contents($resources . '/skills/' . $skill . '/SKILL.md');
        $subagentText = file_get_contents($resources . '/subagents/' . $subagent . '.md');
        self::assertIsString($reference);
        self::assertIsString($skillText);
        self::assertIsString($subagentText);

        $expected = implode("\n", array_map(static fn (string $line): string => '- ' . $line, ReviewTriageGuidance::REVIEW));
        self::assertStringEndsWith("\n\n" . $expected . "\n", $reference, $skill . ' must quote ReviewTriageGuidance::REVIEW unchanged.');
        self::assertStringContainsString('[references/triage.md](references/triage.md)', $skillText);
        self::assertStringContainsString('Load the installed `' . $skill . '` skill', $subagentText);
        foreach (ReviewTriageGuidance::REVIEW as $line) {
            self::assertStringNotContainsString($line, $skillText . $subagentText);
        }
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

    /** The shared rule judges a finished candidate; for a plan the skill names its own reasons to block. */
    public function testAPlanBlocksForItsOwnReasonsBeforeApproval(): void
    {
        $skill = file_get_contents(dirname(__DIR__) . '/resources/skills/agent-loop-blindspot-review/SKILL.md');
        self::assertIsString($skill);
        $plans = explode("\n## ", explode("\n## Plans Before Approval\n", $skill, 2)[1] ?? '', 2)[0];

        self::assertStringContainsString('replaces the rule in `references/triage.md` for when a finding blocks', $plans);
        foreach (['**Missing file:**', '**Undecided requirement:**', '**Contradiction:**', '**Goal missed:**'] as $reason) {
            self::assertStringContainsString($reason, $plans);
        }
        self::assertStringContainsString('they are never a finding on their own', $plans);
        self::assertStringContainsString('Without such a counterexample an undecided requirement does not block.', $plans);
    }

    public function testPlanningOffersThePlanReviewBeforeTheApprovalAndOnlyAsAdvice(): void
    {
        $skill = file_get_contents(dirname(__DIR__) . '/resources/skills/agent-loop-task-start/SKILL.md');
        self::assertIsString($skill);
        $advice = explode('When `enter` returned `references.project_planning`', explode('Before you ask for the approval, look for what a build could misunderstand and for what it could harm by doing exactly what the plan says.', $skill, 2)[1] ?? '', 2)[0];

        foreach (['an ambiguous input domain', 'undefined expected behavior', 'conflicting constraints', 'insufficient verification', 'significant consequences'] as $reason) {
            self::assertStringContainsString('- ' . $reason, $advice);
        }
        self::assertStringContainsString('never justify a review on their own', $advice);
        self::assertStringContainsString('A deterministic check or a clearly defined invariant may already settle an open question', $advice);
        self::assertStringContainsString('Have a fresh agent review the plan first when a material requirement', $skill);
        self::assertStringContainsString('gives or restores access, shows personal data, moves money, deletes something', $advice);
        self::assertStringContainsString('This counts for a clear requirement too', $advice);
        self::assertStringContainsString('`agent-loop-blindspot-reviewer` subagent', $advice);
        self::assertStringContainsString('ask once for the approval of that revision', $advice);
        self::assertStringContainsString('This is advice, not a lifecycle stage', $advice);
        self::assertStringContainsString('never count it as one of the independent reviews of the finished change', $advice);
    }

    public function testTheWorkflowSkillLeadsToThePlanReviewAdviceBeforeAContractIsWritten(): void
    {
        $skill = file_get_contents(dirname(__DIR__) . '/resources/skills/agent-loop-workflow/SKILL.md');
        self::assertIsString($skill);

        self::assertMatchesRegularExpression('/before you write a Contract with `workflow plan`, load the installed `agent-loop-task-start` skill.*when a fresh agent should review the plan/', $skill, 'Agents often load only this skill; without the pointer six of six skipped the review of a risky plan.');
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
