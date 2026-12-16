<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Replays the SHOP-1 trace (voku/agent-loop#1699): a host recorded review report B
 * under the name of a developer who had only seen report A. Loop already refuses a
 * stale report digest; the remaining gap is host guidance (roadmap #1868, decision 4).
 */
final class ReviewReportChangedReplayTest extends TestCase
{
    public function testWorkflowSkillLimitsADevelopersDecisionToTheReportTheySaw(): void
    {
        $skill = file_get_contents(dirname(__DIR__) . '/resources/skills/agent-loop-workflow/SKILL.md');
        self::assertIsString($skill);

        self::assertStringContainsString("use the developer's only for a step they explicitly decided in this conversation, and only on the report they saw;", $skill);
        self::assertStringContainsString('if it changed, say what is new or ask again', $skill);
    }
}
