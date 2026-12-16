<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Workflow\WorkflowContextCommand;
use voku\AgentLoop\Workflow\WorkflowContractCommand;

/** Binding warns about an L1 that `enter` would refuse at its default budget; it never refuses (#1868, decision 8). */
final class WorkflowContractBudgetWarningTest extends TestCase
{
    public function testAContractWithinTheDefaultBudgetBindsWithoutWarning(): void
    {
        self::assertNull(WorkflowContractCommand::budgetWarning(str_repeat("line\n", 40)));
    }

    public function testAContractLongerThanTheDefaultLineBudgetWarnsWithItsSize(): void
    {
        // The #457 experiment bound a 168-line L1 that `enter` then refused.
        $warning = WorkflowContractCommand::budgetWarning(str_repeat("line\n", 168));

        self::assertIsString($warning);
        self::assertStringStartsWith('[WARN] workflow contract:', $warning);
        self::assertStringContainsString('about 170 lines', $warning);
        self::assertStringContainsString('default budget of ' . WorkflowContextCommand::DEFAULT_MAX_LINES . ' lines', $warning);
        self::assertStringContainsString('--max-lines/--max-bytes', $warning);
    }

    public function testAContractLongerThanTheDefaultByteBudgetWarnsEvenOnFewLines(): void
    {
        self::assertIsString(WorkflowContractCommand::budgetWarning(str_repeat('x', WorkflowContextCommand::DEFAULT_MAX_BYTES + 1)));
    }
}
