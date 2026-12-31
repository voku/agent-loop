<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\AgentGuidance\AgentDisciplineHook;

/** @internal */
final class PromptPrimitiveSkillSurfaceTest extends TestCase
{
    public function testBundledDisciplineLeavesConditionalPromptControlsToFocusedOwners(): void
    {
        $output = (new AgentDisciplineHook(dirname(__DIR__)))->contextOutput(
            'SessionStart',
            json_encode(['hook_event_name' => 'SessionStart'], JSON_THROW_ON_ERROR),
        );
        $context = $output['hookSpecificOutput']['additionalContext'];

        self::assertStringContainsString('## Governed Workflow', $context);
        self::assertStringContainsString('## Workflow Evidence Integrity', $context);
        self::assertStringContainsString('## Workflow Output', $context);
        self::assertStringNotContainsString('checkpoint-autonomy', $context);
        self::assertStringNotContainsString('momentum', $context);
        self::assertStringNotContainsString('workflow reflect <task-id> --scope task', $context);
        self::assertStringNotContainsString('workflow reflect <task-id> --scope project', $context);
    }

    public function testWorkflowReviewAndReflectionSkillsKeepPromptPrimitivesRoutable(): void
    {
        $root = dirname(__DIR__) . '/resources/skills';
        $workflow = (string) file_get_contents($root . '/agent-loop-workflow/references/reflection-and-handoff.md');
        $reviewClose = (string) file_get_contents($root . '/agent-loop-review-close/SKILL.md');
        $codeReview = (string) file_get_contents($root . '/agent-loop-code-review/SKILL.md');
        $promptPrimitives = (string) file_get_contents(dirname(__DIR__) . '/docs/reference/prompt-primitives.md');

        self::assertStringContainsString('checkpoint-autonomy', $workflow);
        self::assertStringContainsString('momentum', $workflow);
        self::assertStringContainsString('RETURN_TO_REVIEW', $workflow);
        self::assertStringContainsString('Reflection is deliberately **not** another lifecycle phase.', $workflow);
        self::assertStringContainsString('## Reflection Eligibility and Post-completion Future Work', $workflow);
        self::assertStringContainsString('`task` reflection is allowed at `ready_to_close` or `complete`', $workflow);
        self::assertStringContainsString('`project` reflection is allowed only after the current task is `complete`', $workflow);
        self::assertStringContainsString('`focus` — stop.', $workflow);
        self::assertStringContainsString('`discover` — run one bounded project reflection', $workflow);
        self::assertStringContainsString('`invest` — run the same bounded project reflection', $workflow);
        self::assertStringContainsString('no worthwhile', $workflow);
        self::assertStringContainsString('investment direction was found', $workflow);
        self::assertStringContainsString('Follow-up execution requires its own normal', $workflow);
        self::assertStringContainsString('governance/approval.', $workflow);

        self::assertStringContainsString('RETURN_TO_REVIEW', $reviewClose);
        self::assertStringContainsString('Reflection is not one', $reviewClose);
        self::assertStringContainsString('workflow reflect <task-id> --scope project', $reviewClose);
        self::assertStringContainsString('workflow reflect <task-id> --scope task', $reviewClose);
        self::assertStringContainsString('When there is no valid governed task id, route directly', $reviewClose);
        self::assertStringContainsString('For a governed task, resolve current state first:', $reviewClose);

        $l2Context = (string) file_get_contents($root . '/agent-loop-l2-context/SKILL.md');
        self::assertStringContainsString('when every pipeline review stage passed on the accepted candidate, that is the review', $reviewClose);
        self::assertStringContainsString('Skip both when every pipeline review stage passed on the accepted candidate', $l2Context);

        self::assertStringContainsString('agent-loop review code <task-id>', $codeReview);
        self::assertStringContainsString('agent-loop review first-draft', $codeReview);
        self::assertStringContainsString('STATUS: clean', $codeReview);
        self::assertStringContainsString('no evidence-backed defect', $codeReview);

        self::assertStringContainsString('adversarial-review', $promptPrimitives);
        self::assertStringContainsString('minimum_failure_modes', $promptPrimitives);
        self::assertStringContainsString('not** a quota of defects', $promptPrimitives);
        self::assertStringContainsString('review first-draft', $promptPrimitives);
        self::assertStringContainsString('review code TASK-1', $promptPrimitives);
        self::assertStringContainsString('agent-loop recall prompt guidance-gaps', $promptPrimitives);
        self::assertStringContainsString('not** a default workflow stage', $promptPrimitives);
        self::assertStringContainsString('implementation-notes.html', $promptPrimitives);
        self::assertStringContainsString('HUMAN_DECISION_REQUIRED', $promptPrimitives);
        self::assertStringContainsString('does not automatically edit docs or skills', $promptPrimitives);
        self::assertStringContainsString('agent-loop recall prompt future-work --scope project', $promptPrimitives);
        self::assertStringContainsString('Inside a governed Run, prefer `workflow reflect`', $promptPrimitives);
    }
}
