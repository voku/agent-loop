<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowRejectCommand;
use voku\AgentLoop\Workflow\WorkflowStatusCommand;

/**
 * `workflow status` can end by asking for an approval, so it has to say what is
 * being approved.
 *
 * The manifest already carries the goal and the acceptance criteria; the text
 * renderer used to drop both and show only `revision N (<path>)`. A human told
 * `Next: agent-loop workflow approve ... --revision <current-revision> --by <named-actor>` was then given the
 * command and not the decision. Reported as #413.
 *
 * A pending human decision is now shown as the owner's brief (`human_decision.brief`), the lines every other
 * command carries; the Contract section stays for every state whose brief does not already state it.
 */
final class WorkflowStatusShowsTheDecisionSubjectTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-status-subject-' . bin2hex(random_bytes(6));
        if (!mkdir($this->root, 0o700, true)) {
            throw new RuntimeException('Unable to create fixture root.');
        }
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testTheGoalBeingApprovedIsShown(): void
    {
        $this->planContract();

        $output = $this->render();

        self::assertStringContainsString('Render the decision subject in status output.', $output);
    }

    public function testTheAcceptanceCriteriaBeingApprovedAreShown(): void
    {
        $this->planContract();

        $output = $this->render();

        self::assertStringContainsString('The goal is visible without a second command.', $output);
        self::assertStringContainsString('A contract-less task still renders.', $output);
    }

    public function testTheSubjectIsShownAboveTheActionThatAsksForIt(): void
    {
        $this->planContract();

        $output = $this->render();

        $goal = strpos($output, 'Render the decision subject in status output.');
        $next = strpos($output, 'workflow approve');
        self::assertIsInt($goal);
        self::assertIsInt($next);
        self::assertLessThan(
            $next,
            $goal,
            'The goal must be readable before the line telling a human to approve it.',
        );
    }

    public function testATaskWithNoContractRendersWithoutAContractSection(): void
    {
        $output = $this->render();

        self::assertStringContainsString('Task ABC-404', $output);
        self::assertStringNotContainsString('Goal:', $output);
        self::assertStringNotContainsString('Acceptance criteria:', $output);
    }

    public function testAContractWithNoAcceptanceCriteriaStillShowsItsGoal(): void
    {
        (new TaskContractStore($this->root))->create(
            'ABC-404',
            'Render the decision subject in status output.',
            ['src/Workflow/WorkflowStatusCommand.php'],
            [],
            ['composer ci'],
            'claude',
        );

        $pending = $this->render();
        ob_start();
        (new WorkflowApproveCommand($this->root))->run(['ABC-404', '--revision', '1', '--by', 'lars']);
        ob_end_clean();
        $approved = $this->render();

        self::assertStringContainsString('Goal: Render the decision subject in status output.', $pending);
        self::assertStringContainsString("\nAcceptance criteria: none stated\n", $pending, 'The approval being asked for says that the Contract states none.');
        self::assertStringContainsString("  Goal:\n    Render the decision subject in status output.\n", $approved);
        self::assertStringNotContainsString('Acceptance criteria', $approved);
    }

    public function testAPendingDecisionIsShownAsTheOwnersBriefInEveryFormat(): void
    {
        $this->planContract();

        $text = $this->render();
        $status = json_decode($this->render('json'), true, 512, JSON_THROW_ON_ERROR);
        $toon = $this->render('toon');

        self::assertSame('incomplete', $status['state']);
        $decision = $status['human_decision'];
        self::assertSame(['contract_approval', 'ABC-404', $status['policy']['next_action']], [$decision['type'], $decision['task_id'], $decision['action']]);
        $lines = json_decode($this->render('json', true), true, 512, JSON_THROW_ON_ERROR)['human_decision']['brief']['human']['lines'];
        self::assertSame('Decision: Approve Contract ABC-404 revision 1?', $lines[0]);
        self::assertContains('  The goal is visible without a second command.', $lines);
        self::assertStringContainsString(
            "  Manifest:           missing                .agent-loop/runs/ABC-404/manifest.json\n\n" . implode("\n", $lines) . "\n\nPolicy:\n",
            $text,
            'The text view prints what a person reads unchanged, in place of the Contract section it would repeat.',
        );
        self::assertSame(1, substr_count($text, 'Render the decision subject in status output.'), 'The goal is stated once.');
        self::assertStringContainsString("\nhuman_decision:\n", $toon);
        self::assertStringContainsString('question: Approve Contract ABC-404 revision 1?', $toon);
    }

    public function testADecisionThatIsNotAnApprovalKeepsTheContractSectionBelowItsBrief(): void
    {
        $this->planContract();
        ob_start();
        (new WorkflowRejectCommand($this->root))->run(['ABC-404', '--revision', '1', '--by', 'lars', '--reason', 'Not wanted.']);
        ob_end_clean();

        $text = $this->render();
        $decision = json_decode($this->render('json', true), true, 512, JSON_THROW_ON_ERROR)['human_decision'];

        self::assertSame('contract_rejection', $decision['type']);
        self::assertStringStartsWith('Decision: Contract ABC-404 was rejected', $decision['brief']['lines'][0]);
        // This brief names no acceptance criterion, so the Contract section still does.
        self::assertStringContainsString(
            implode("\n", $decision['brief']['lines']) . "\n\nContract:\n  Goal:\n    Render the decision subject in status output.\n  Acceptance criteria:\n",
            $text,
        );
    }

    public function testNoDecisionIsShownWhenNoHumanDecidesNext(): void
    {
        $this->planContract();
        ob_start();
        (new WorkflowApproveCommand($this->root))->run(['ABC-404', '--revision', '1', '--by', 'lars']);
        ob_end_clean();

        $status = json_decode($this->render('json'), true, 512, JSON_THROW_ON_ERROR);

        self::assertNotSame('decision_required', $status['policy']['next_action_kind']);
        self::assertArrayNotHasKey('human_decision', $status);
        self::assertStringNotContainsString('Decision:', $this->render());
    }

    public function testADecisionThatCannotBeReadIsNamedAndTheStatusStillPrints(): void
    {
        $this->planContract();
        // The approval's delta reads the archived revisions; the lifecycle state does not.
        mkdir($this->root . '/.agent-loop/contracts/ABC-404/history');
        file_put_contents($this->root . '/.agent-loop/contracts/ABC-404/history/contract.001.json', '{');

        ob_start();
        $exit = (new WorkflowStatusCommand($this->root))->run(['ABC-404']);
        $text = (string) ob_get_clean();
        $status = json_decode($this->render('json'), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(0, $exit, $text);
        self::assertSame('decision_required', $status['policy']['next_action_kind']);
        self::assertArrayNotHasKey('human_decision', $status, 'An unreadable decision is not guessed.');
        self::assertStringContainsString('Invalid Contract JSON', $status['human_decision_error']);
        self::assertStringContainsString("\nThe pending decision could not be read: " . $status['human_decision_error'] . "\n", $text);
        self::assertStringContainsString("  Goal:\n    Render the decision subject in status output.\n", $text, 'The Contract section still names the subject.');
        self::assertStringContainsString('agent-loop workflow approve ABC-404', $text);
    }

    private function planContract(): void
    {
        (new TaskContractStore($this->root))->create(
            'ABC-404',
            'Render the decision subject in status output.',
            ['src/Workflow/WorkflowStatusCommand.php'],
            [],
            ['composer ci'],
            'claude',
            acceptanceCriteria: [
                'The goal is visible without a second command.',
                'A contract-less task still renders.',
            ],
        );
    }

    private function render(string $format = 'text', bool $details = false): string
    {
        ob_start();
        (new WorkflowStatusCommand($this->root))->run(['ABC-404', '--format=' . $format, ...($details ? ['--details'] : [])]);

        return (string) ob_get_clean();
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($path);
    }
}
