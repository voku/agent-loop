<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Workflow\WorkflowCli;

final class WorkflowPlanHelpTest extends TestCase
{
    public function testPlanHelpUsesWorkflowUsageInsteadOfParsingHelpAsTaskId(): void
    {
        $cli = new WorkflowCli(sys_get_temp_dir());

        ob_start();
        $exit = $cli->run(['plan', '--help']);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exit);
        self::assertStringContainsString('agent-loop workflow plan <task-id>', $output);
        self::assertStringContainsString('--acceptance <text>', $output);
        self::assertStringContainsString('--acceptance-observation <json>', $output);
        self::assertStringContainsString('[--supersede]', $output);
        self::assertStringContainsString('[--replan-rejected <rejected-revision>]', $output);
    }

    public function testEveryWorkflowCommandAnswersHelpInsteadOfReadingItAsATaskId(): void
    {
        $cli = new WorkflowCli(sys_get_temp_dir());

        foreach (['approve', 'execution-profile', 'status', 'attention', 'explain', 'close'] as $command) {
            foreach (['--help', '-h'] as $flag) {
                ob_start();
                $exit = $cli->run([$command, $flag]);
                $output = (string) ob_get_clean();

                self::assertSame(0, $exit, $command . ' ' . $flag);
                self::assertStringContainsString('agent-loop workflow ' . $command . ' ', $output, $command . ' ' . $flag);
            }
        }

        // A command with its own help keeps it.
        ob_start();
        $exit = $cli->run(['pipeline', '--help']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit);
        self::assertStringContainsString('agent-loop pipeline status <task-id>', $output);
        self::assertStringNotContainsString('agent-loop workflow plan <task-id>', $output);
    }
}
