<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;

/** @internal */
final class TaskStartLearningPrecedentReviewTest extends TestCase
{
    public function testPlanningAgentWeighsPrecedentsBeforeReturningToApproval(): void
    {
        $content = (string) file_get_contents(dirname(__DIR__) . '/resources/skills/agent-loop-task-start/SKILL.md');
        $heading = strpos($content, '## After PLAN');
        self::assertNotFalse($heading, 'the task-start skill must keep its After PLAN section');
        $afterPlan = substr($content, $heading);

        self::assertStringContainsString('learning_precedents', $afterPlan);
        self::assertStringContainsString('workflow plan --supersede', $afterPlan);
        self::assertStringContainsString('only where that evidence justifies it', $afterPlan);
        self::assertStringContainsString('no acknowledgement step', $afterPlan);
        self::assertStringContainsString('relay its `message`', $afterPlan);
        self::assertLessThan(
            (int) strpos($afterPlan, 'Return to:'),
            (int) strpos($afterPlan, 'learning_precedents'),
            'precedents must be weighed before the agent returns to enter and its approval card',
        );
    }

    public function testApprovalPresentationKeepsPrecedentAdvisoryCompactAndHistorical(): void
    {
        $content = (string) file_get_contents(dirname(__DIR__) . '/resources/skills/agent-loop-workflow/SKILL.md');

        self::assertStringContainsString('Required notes, one line each, labelled as yours', $content);
        self::assertStringContainsString('the first `learning_precedents.precedents[]` entry (title, root cause, how the plan handled it)', $content);
        self::assertStringContainsString('or its `message` when `status` is `blocked` or `unavailable`', $content);
        self::assertStringContainsString('historical evidence of the earlier case, not a required change', $content);
    }
}
