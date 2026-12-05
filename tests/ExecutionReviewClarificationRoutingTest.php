<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use voku\AgentLoop\Execution\AttentionKind;
use voku\AgentLoop\Execution\AttentionResolutionStore;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionProjection;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowExecutionProfileCommand;
use voku\AgentLoop\Workflow\WorkflowPipelineCommand;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;

/**
 * A reviewer who finds that the candidate cannot meet an approved acceptance
 * criterion, or that a product decision is missing, returns needs_clarification.
 * These tests pin the routing only: that such a result reaches a human before any
 * mutating stage, and that the answer does not change the approved Contract. They
 * do not show that reviewers follow the instruction.
 */
final class ExecutionReviewClarificationRoutingTest extends TestCase
{
    private const string AC1 = 'AC1: Foo exposes x as a public property.';

    private const string INSTRUCTION = 'If a finding would require changing an approved acceptance criterion or the approved scope';

    private string $root;
    private string $workspace;

    protected function tearDown(): void
    {
        exec('git -C ' . escapeshellarg($this->root) . ' worktree remove --force ' . escapeshellarg($this->workspace) . ' 2>/dev/null');
        exec('rm -rf ' . escapeshellarg($this->root) . ' ' . escapeshellarg($this->workspace));
    }

    public function testEveryReviewStagePromptCarriesTheInstructionAndMutatingStagesDoNot(): void
    {
        $this->setUpRun('hardened');
        self::assertStringNotContainsString(self::INSTRUCTION, $this->prompt('build'));
        file_put_contents($this->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$x = 1; }\n");
        [$exit] = $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build-1', '--auto-verify']);
        self::assertSame(0, $exit);

        $seen = [];
        foreach (['correctness-review', 'architecture-review'] as $review) {
            self::assertSame($review, $this->projection()->currentStageId);
            $prompt = $this->prompt($review);
            self::assertStringContainsString(self::INSTRUCTION, $prompt);
            self::assertStringContainsString('A human answer does not change the approved Contract', $prompt);
            self::assertStringContainsString('needs a new Contract revision and its approval', $prompt);
            $seen[] = $review;
            [$exit] = $this->submit(['--outcome', 'pass', '--artifact', 'src/Foo.php', '--context-id', 'ctx:' . $review]);
            self::assertSame(0, $exit);
        }
        self::assertSame('hardening', $this->projection()->currentStageId);
        self::assertStringNotContainsString(self::INSTRUCTION, $this->prompt('hardening'));
        [$exit] = $this->submit(['--outcome', 'completed', '--context-id', 'ctx:hardening-1', '--auto-verify']);
        self::assertSame(0, $exit);
        // independent-verification's role verifies but records no observations, so it
        // is outside the review stages this instruction is scoped to.
        self::assertSame('independent-verification', $this->projection()->currentStageId);
        self::assertStringNotContainsString(self::INSTRUCTION, $this->prompt('independent-verification'));
        [$exit] = $this->submit(['--outcome', 'pass', '--artifact', 'src/Foo.php', '--context-id', 'ctx:independent-verification']);
        self::assertSame(0, $exit);
        self::assertSame('blindspot-review', $this->projection()->currentStageId);
        self::assertStringContainsString(self::INSTRUCTION, $this->prompt('blindspot-review'));
        $seen[] = 'blindspot-review';
        self::assertSame(['correctness-review', 'architecture-review', 'blindspot-review'], $seen);
    }

    public function testSurgicalReviewStagePromptCarriesTheInstruction(): void
    {
        $this->setUpRun('surgical');
        file_put_contents($this->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$x = 1; }\n");
        [$exit] = $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build-1', '--auto-verify']);
        self::assertSame(0, $exit);
        self::assertSame('review', $this->projection()->currentStageId);
        $prompt = $this->prompt('review');
        self::assertStringContainsString(self::INSTRUCTION, $prompt);
        self::assertStringContainsString('A human answer does not change the approved Contract', $prompt);
    }

    public function testInvestigatorPromptDoesNotCarryTheReviewInstruction(): void
    {
        $this->setUpRun('surgical', submitInvestigation: false);
        self::assertSame('investigate', $this->projection()->currentStageId);
        self::assertStringNotContainsString(self::INSTRUCTION, $this->prompt('investigate'));
    }

    public function testReviewClarificationReachesAHumanBeforeAnyMutatingStageAndKeepsTheContract(): void
    {
        $this->setUpRun('standard');
        file_put_contents($this->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$x = 1; }\n");
        [$exit] = $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build-1', '--auto-verify']);
        self::assertSame(0, $exit);
        self::assertSame('correctness-review', $this->projection()->currentStageId);
        self::assertStringContainsString(self::AC1, $this->prompt('correctness-review'));
        $candidate = $this->projection()->candidateRevision;
        $historyBefore = $this->historyCount();

        [$exit, $payload] = $this->submit([
            '--outcome', 'needs_clarification', '--artifact', 'src/Foo.php', '--context-id', 'ctx:correctness-1',
            '--summary', 'AC1 says "Foo exposes x"; meeting the finding would make x private. Which is intended?',
        ]);
        self::assertSame(1, $exit, (string) json_encode($payload));
        $attention = $this->projection()->attention;
        self::assertNotNull($attention);
        self::assertSame(AttentionKind::CLARIFICATION_REQUIRED, $attention->kind);
        self::assertSame('correctness-review', $attention->stageId);
        self::assertSame($historyBefore + 1, $this->historyCount());

        foreach (['build', 'correctness-review'] as $stage) {
            try {
                (new ExecutionGateway($this->root))->prepareStage('SUB-1', $stage);
                self::fail('A stage was prepared while the clarification is pending: ' . $stage);
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('waiting for Attention', $exception->getMessage());
            }
        }
        [$exit] = $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build-early']);
        self::assertSame(1, $exit);
        self::assertSame($historyBefore + 1, $this->historyCount(), 'No stage result is accepted while the human decision is pending.');

        $plan = (new ExecutionPlanStore($this->root))->load('SUB-1');
        (new AttentionResolutionStore($this->root))->record($plan, $attention, $this->projection()->currentAttempt, 'lars', 'Keep x public as AC1 says.');
        (new ExecutionGateway($this->root))->resolveAttention('SUB-1', $attention->id);

        self::assertSame('correctness-review', $this->projection()->currentStageId);
        self::assertSame($candidate, $this->projection()->candidateRevision);
        $prompt = $this->prompt('correctness-review');
        self::assertStringContainsString('Keep x public as AC1 says.', $prompt);
        self::assertStringContainsString('It does not change the approved Contract or grant additional authority.', $prompt);
        self::assertStringContainsString('Contract revision: 1', $prompt);
        self::assertSame(1, (new ExecutionPlanStore($this->root))->load('SUB-1')->contractRevision);
    }

    private function prompt(string $stage): string
    {
        return (new ExecutionGateway($this->root))->prepareStage('SUB-1', $stage)->prompt;
    }

    private function setUpRun(string $profile, string $validation = 'php -l src/Foo.php', bool $submitInvestigation = true): void
    {
        if (isset($this->root)) {
            $this->tearDown();
        }
        $suffix = bin2hex(random_bytes(5));
        $this->root = sys_get_temp_dir() . '/agent-loop-clarify-' . $suffix;
        $this->workspace = sys_get_temp_dir() . '/agent-loop-clarify-ws-' . $suffix;
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/\n/vendor/\n");
        $this->git($this->root, 'init', '-q');
        $this->git($this->root, 'config', 'user.email', 'x@y.test');
        $this->git($this->root, 'config', 'user.name', 'X');
        $this->git($this->root, 'add', '.');
        $this->git($this->root, 'commit', '-qm', 'base');
        $base = $this->git($this->root, 'rev-parse', 'HEAD');
        $this->git($this->root, 'worktree', 'add', '-q', '--detach', $this->workspace, $base);

        ob_start();
        try {
            $exits = [
                (new WorkflowPlanCommand($this->root))->run([
                    'SUB-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Change Foo.',
                    '--acceptance', self::AC1,
                    '--validation', $validation, '--base-commit', $base,
                ]),
                (new WorkflowApproveCommand($this->root))->run(['SUB-1', '--revision', '1', '--by', 'approver']),
                (new WorkflowExecutionProfileCommand($this->root))->run(['SUB-1', '--profile', $profile, '--by', 'approver']),
                (new HostFrontDoorCommand($this->root))->run('enter', ['SUB-1', '--format=json']),
            ];
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame([0, 0, 0, 0], $exits, $output);

        if ($submitInvestigation) {
            [$exit] = $this->submit(['--outcome', 'completed']);
            self::assertSame(0, $exit);
            self::assertSame('build', $this->projection()->currentStageId);
        }
    }

    private function historyCount(): int
    {
        return count((new ExecutionStateStore($this->root))->find('SUB-1')->history ?? []);
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{0: int, 1: stdClass}
     */
    private function submit(array $arguments): array
    {
        $level = ob_get_level();
        ob_start();
        try {
            $exit = (new WorkflowPipelineCommand($this->root))->run([
                'submit', 'SUB-1', ...$arguments, '--workspace', $this->workspace, '--format=json',
            ]);
            $output = (string) ob_get_clean();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
        $decoded = json_decode($output, false, 512, JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $decoded);

        return [$exit, $decoded];
    }

    private function projection(): ExecutionProjection
    {
        return (new ExecutionGateway($this->root))->projection('SUB-1');
    }

    private function git(string $directory, string ...$arguments): string
    {
        exec('git -C ' . escapeshellarg($directory) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));

        return trim(implode("\n", $output));
    }
}
