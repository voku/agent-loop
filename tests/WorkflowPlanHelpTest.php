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

        // An unknown command gets the whole help.
        self::assertStringContainsString('agent-loop workflow plan <task-id>', $this->help('frobnicate'));

        // A command with its own help keeps it.
        ob_start();
        $exit = $cli->run(['pipeline', '--help']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit);
        self::assertStringContainsString('agent-loop pipeline status <task-id>', $output);
        self::assertStringNotContainsString('agent-loop workflow plan <task-id>', $output);
    }

    /** The whole help has about 11,000 bytes, and an agent that asks for one command pays for all of them. */
    public function testTheHelpOfOneCommandShowsOnlyThatCommand(): void
    {
        self::assertSame(<<<'TXT'
        Usage:
          agent-loop workflow close <task-id> --status done [--accept-risk <reason> --accept-risk-by <name>]

          close              Close the governed Run through safety gates and preserve durable close evidence.

        All commands: agent-loop workflow help

        TXT, $this->help('close'));

        $whole = $this->help('');
        preg_match_all('/^  agent-loop workflow ([a-z-]+) <?.*$/m', $whole, $usage, PREG_SET_ORDER);
        self::assertGreaterThan(30, count($usage));
        foreach ($usage as [$line, $command]) {
            self::assertStringContainsString($line . "\n", $this->help($command), $command);
            self::assertLessThan(3000, strlen($this->help($command)), $command);
        }

        self::assertMatchesRegularExpression('/^  interaction {2,}\S/m', $whole);
        self::assertMatchesRegularExpression('/^  history {2,}\S/m', $whole);
        self::assertMatchesRegularExpression('/^  process-review {2,}\S/m', $whole);
    }

    private function help(string $command): string
    {
        ob_start();
        (new WorkflowCli(sys_get_temp_dir()))->run($command === '' ? ['help'] : [$command, '--help']);

        return (string) ob_get_clean();
    }
}
