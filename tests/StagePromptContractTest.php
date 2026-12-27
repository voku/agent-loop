<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Workflow\ExecutionContractStore;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowExecutionProfileCommand;
use voku\AgentLoop\Workflow\WorkflowPipelineCommand;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;

/**
 * What one stage prompt tells its agent must not contradict itself: the approved criteria are instructions and not only
 * untrusted Recall data, and a read-only stage is told which steps of the execution contract are its own.
 *
 * @internal
 */
final class StagePromptContractTest extends TestCase
{
    private const string BUILD_STEP = 'RED first: add the failing check to src/Foo.php.';

    private string $root;
    private string $workspace;

    protected function setUp(): void
    {
        $suffix = bin2hex(random_bytes(5));
        $this->root = sys_get_temp_dir() . '/agent-loop-stage-prompt-' . $suffix;
        $this->workspace = sys_get_temp_dir() . '/agent-loop-stage-prompt-ws-' . $suffix;
    }

    protected function tearDown(): void
    {
        foreach ([$this->workspace, $this->root] as $path) {
            if (!is_dir($path)) {
                continue;
            }
            foreach (new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            ) as $item) {
                $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($path);
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function recipes(): iterable
    {
        yield 'Recall data' => [false];
        yield 'execution contract' => [true];
    }

    #[DataProvider('recipes')]
    public function testEveryStageOfOneTaskGetsConsistentInstructions(bool $recipe): void
    {
        $this->enterTask($recipe);

        $investigate = $this->prompt('investigate');
        $this->assertStatesTheApprovedContract($investigate);
        self::assertStringContainsString('This stage is read-only: do not commit, push or merge, and do not change any project file.', $investigate);
        $this->submit(['--outcome', 'completed']);

        $build = $this->prompt('build');
        $this->assertStatesTheApprovedContract($build);
        self::assertStringNotContainsString('This stage is read-only', $build);
        self::assertStringNotContainsString('This contract was written for the whole task', $build);
        file_put_contents($this->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$x = 1; }\n");
        $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build', '--auto-verify']);

        $review = $this->prompt('review');
        $this->assertStatesTheApprovedContract($review);
        self::assertStringContainsString('This stage is read-only', $review);

        foreach ([$investigate, $build, $review] as $prompt) {
            self::assertSame($recipe, str_contains($prompt, self::BUILD_STEP));
        }
        if ($recipe) {
            $this->assertLabelsTheExecutionContract($investigate);
            $this->assertLabelsTheExecutionContract($review);
        }
    }

    private function assertStatesTheApprovedContract(string $prompt): void
    {
        self::assertStringContainsString("\nAllowed scope: src/Foo.php\nThis code has architecture rules. Read them before you change or review it: vendor/bin/itp-context-summarize src/Foo.php\n", $prompt);
        // Everything before the completion protocol is the owner's text; the Recall data or the execution contract follows it.
        $trusted = strstr($prompt, '# Completion protocol', true);
        self::assertIsString($trusted);
        self::assertStringContainsString("Acceptance criteria (required outcomes, not evidence that they are met):\n- Foo has the property x.\n- Foo stays final.\nNon-goals:\n- No new class.\n  - No new interface.\nBehavior anchors (inspect these seams first):\n- The declaration of Foo.\n", $trusted);
    }

    /** The contract can also be a review method (recipe adversarial-review), so the label must not tell a reviewer to skip it. */
    private function assertLabelsTheExecutionContract(string $prompt): void
    {
        $contract = strstr($prompt, "# Governed execution contract\n");
        self::assertIsString($contract);
        self::assertStringStartsWith("# Governed execution contract\nThis contract was written for the whole task. This stage is read-only: follow its steps that investigate or review, and carry out no step that changes project files.", $contract);
        self::assertStringContainsString(self::BUILD_STEP, $contract);
    }

    private function prompt(string $stage): string
    {
        return (new ExecutionGateway($this->root))->prepareStage('PROMPT-1', $stage)->prompt;
    }

    private function enterTask(bool $recipe): void
    {
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/vendor/bin', 0o775, true);
        file_put_contents($this->root . '/vendor/bin/itp-context-summarize', "#!/usr/bin/env php\n");
        file_put_contents($this->root . '/src/Foo.php', "<?php\nuse ItpContext\\Attribute\\Rule;\n#[Rule(Rules::Foo)]\nfinal class Foo {}\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/\n");
        file_put_contents($this->root . '/operating-prompts.json', json_encode([
            'schema_version' => '1.0',
            'prompts' => [['id' => 'test-l2', 'level' => 2, 'template' => 'Create a project-specific L1 execution contract.']],
        ], JSON_THROW_ON_ERROR));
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
                    'PROMPT-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Change Foo.',
                    '--acceptance', 'Foo has the property x.', '--acceptance', 'Foo stays final.',
                    '--non-goal', "No new class.\n- No new interface.", '--behavior-anchor', 'The declaration of Foo.',
                    '--validation', 'php -l src/Foo.php', '--base-commit', $base,
                    ...($recipe ? ['--operating-prompt-manifest', 'operating-prompts.json', '--operating-prompt', '{"id":"test-l2","arguments":{}}'] : []),
                ]),
                (new WorkflowApproveCommand($this->root))->run(['PROMPT-1', '--revision', '1', '--by', 'approver']),
                (new WorkflowExecutionProfileCommand($this->root))->run(['PROMPT-1', '--profile', 'surgical', '--by', 'approver']),
                (new HostFrontDoorCommand($this->root))->run('enter', ['PROMPT-1', '--format=json']),
            ];
        } finally {
            $output = (string) ob_get_clean();
        }
        // With a recipe, enter stops once so that the host writes the execution contract.
        self::assertSame([0, 0, 0, $recipe ? 1 : 0], $exits, $output);
        if ($recipe) {
            (new ExecutionContractStore($this->root))->writeReady(
                'PROMPT-1',
                'constructor',
                "## Goal\nAdd x.\n\n## Context\nsrc/Foo.php\n\n## Constraints\nOnly src/Foo.php.\n\n## Verification\n" . self::BUILD_STEP . "\n\n## Done When\nThe check passes.\n",
            );
        }
    }

    /** @param list<string> $arguments */
    private function submit(array $arguments): void
    {
        ob_start();
        try {
            $exit = (new WorkflowPipelineCommand($this->root))->run(['submit', 'PROMPT-1', ...$arguments, '--workspace', $this->workspace, '--format=json']);
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame(0, $exit, $output);
    }

    private function git(string $directory, string ...$arguments): string
    {
        exec('git -C ' . escapeshellarg($directory) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));

        return trim(implode("\n", $output));
    }
}
