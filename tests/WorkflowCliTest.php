<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowCli;
use voku\AgentSession\SessionStore;

final class WorkflowCliTest extends TestCase
{
    /** @var list<string> */
    private array $temporaryRoots = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryRoots as $root) {
            self::removeDirectory($root);
        }
        $this->temporaryRoots = [];
    }

    public function testHelpExposesGovernedLifecycleWithoutStartShortcut(): void
    {
        $result = $this->runCli(['help']);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('agent-loop workflow plan', $result['output']);
        self::assertStringContainsString('--acceptance <text>', $result['output']);
        self::assertStringContainsString('agent-loop workflow approve', $result['output']);
        self::assertStringContainsString('agent-loop workflow reflect', $result['output']);
        self::assertStringContainsString('agent-loop workflow handoff', $result['output']);
        self::assertStringContainsString('agent-loop workflow learn', $result['output']);
        self::assertStringContainsString('agent-loop workflow close', $result['output']);
        self::assertStringContainsString(
            'task scope requires ready_to_close or complete, project scope requires complete',
            $result['output'],
        );
        self::assertStringContainsString('EXECUTION PROFILE (optional; default standard)', $result['output']);
        self::assertStringContainsString('checkpoint-autonomy', $result['output']);
        self::assertStringContainsString('momentum', $result['output']);
        self::assertStringNotContainsString('agent-loop workflow start', $result['output']);
        self::assertStringContainsString('session start --ephemeral', $result['output']);
        self::assertStringNotContainsString('--learning-root', $result['output']);
    }

    public function testHelpAliasesExitZero(): void
    {
        self::assertSame(0, $this->runCli(['--help'])['exit']);
        self::assertSame(0, $this->runCli(['-h'])['exit']);
    }

    /** Who adds `--help` to a command wants to read about it: it is not refused, and above all it does nothing. */
    public function testHelpAfterATaskIdShowsTheHelpOfTheCommand(): void
    {
        preg_match_all('/^  ([a-z-]+) {2,}/m', explode('Built-in', explode("\nCommands:\n", $this->runCli(['help'])['output'])[1])[0], $commands);
        self::assertContains('plan', $commands[1]);

        foreach ([...$commands[1], 'quick', 'repair', 'pipeline'] as $command) {
            foreach ([[], ['--format', 'json']] as $options) {
                $result = $this->runCli([$command, 'ABC-123', ...$options, '--help']);
                self::assertSame(0, $result['exit'], $command);
                self::assertStringStartsWith('Usage:', $result['output'], $command);
            }
        }
        self::assertStringStartsWith('Usage:', $this->runCli(['pipeline', 'run', 'ABC-123', '-h'])['output']);
    }

    public function testRemovedStartIsUnknownInsteadOfCompatibilityPath(): void
    {
        $result = $this->runCli(['start', 'ABC-123']);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('Usage:', $result['output']);
        self::assertStringNotContainsString('agent-loop workflow start', $result['output']);
    }

    public function testAnOptionValueMayFollowAnEqualsSign(): void
    {
        $root = sys_get_temp_dir() . '/agent-loop-workflow-cli-' . bin2hex(random_bytes(6));
        $this->temporaryRoots[] = $root;
        mkdir($root . '/src', 0o775, true);
        file_put_contents($root . '/src/A.php', "<?php\n");

        ob_start();
        $exit = (new WorkflowCli($root))->run(['plan', 'KAN-1', '--by=me', '--goal=Set a=b with --c=d', '--file=src/A.php', '--validation=true --x=1', '--format=json']);
        $answer = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(0, $exit);
        self::assertIsArray($answer);
        self::assertSame(['Set a=b with --c=d', ['src/A.php'], ['true --x=1']], [$answer['goal'], $answer['scope'], $answer['validation']]);

        ob_start();
        $rejected = (new WorkflowCli($root))->run(['reject', 'KAN-1', '--revision=1', '--by=me', '--reason=No.']);
        ob_end_clean();
        self::assertSame(0, $rejected);

        foreach (['report', 'history'] as $command) {
            ob_start();
            $exit = (new WorkflowCli($root))->run([$command, 'KAN-1', '--format=json']);
            self::assertJson((string) ob_get_clean());
            self::assertSame(0, $exit);
        }

        ob_start();
        $refused = (new WorkflowCli($root))->run(['interview', 'KAN-1', '--unknown', '--format=json']);
        self::assertJson((string) ob_get_clean());
        self::assertSame(1, $refused);
    }

    public function testEveryOptionThatTheHelpGivesATextIsKnownToTakeOne(): void
    {
        $known = (new ReflectionClassConstant(WorkflowCli::class, 'TAKES_FREE_TEXT'))->getValue();
        self::assertIsArray($known);
        preg_match_all('/(--[a-z-]+) <(?:text|reason|answer|question|response|why|command|ref)>/', $this->runCli(['help'])['output'], $matches);

        self::assertNotSame([], $matches[1]);
        self::assertSame([], array_values(array_diff(array_unique($matches[1]), $known)));
    }

    public function testUnknownCommandExitsOne(): void
    {
        self::assertSame(1, $this->runCli(['nope'])['exit']);
    }

    public function testWorkflowCommandsRejectProjectLearningRootOverrides(): void
    {
        $commands = [
            ['plan', 'ABC-123', '--by', 'planner', '--learning-root', 'alternate'],
            ['approve', 'ABC-123', '--revision', '1', '--by', 'reviewer', '--learning-root', 'alternate'],
            ['context', 'ABC-123', '--learning-root', 'alternate'],
            ['report', 'ABC-123', '--learning-root', 'alternate'],
            ['learn', 'ABC-123', '--status', 'no_durable_learning', '--by', 'planner', '--reason', 'none', '--learning-root', 'alternate'],
            ['close', 'ABC-123', '--status', 'done', '--learning-root', 'alternate'],
            ['plan', 'ABC-123', '--by', 'planner', '--root', 'alternate'],
        ];

        foreach ($commands as $command) {
            self::assertSame(1, $this->runCli($command)['exit'], implode(' ', $command));
        }
    }

    public function testGovernedCommandsWithoutTaskIdFail(): void
    {
        foreach (['plan', 'approve', 'contract', 'status', 'manifest', 'context', 'report', 'reflect', 'handoff', 'learn', 'close'] as $command) {
            self::assertSame(1, $this->runCli([$command])['exit'], $command);
        }
    }

    public function testReportIsRoutedThroughWorkflowCli(): void
    {
        $result = $this->runCli(['report', 'ABC-123', '--format', 'json']);

        self::assertSame(0, $result['exit']);
        self::assertSame('ABC-123', json_decode($result['output'], true, 512, JSON_THROW_ON_ERROR)['task_id']);
    }

    public function testHandoffIsRoutedThroughWorkflowCliUsingTypedRecallCompile(): void
    {
        $root = $this->temporaryRoot('agent-loop-workflow-cli-handoff');
        $layout = new ProjectLayout($root);
        $contractStore = new TaskContractStore($root);
        $contractStore->create('HANDOFF-1', 'Persist current handoff.', ['README.md'], [], ['composer test'], 'planner');
        $contract = $contractStore->approve('HANDOFF-1', 'reviewer', $contractStore->load('HANDOFF-1')->revision);
        $sessionStore = new SessionStore();
        $session = $sessionStore->create($layout->sessionsRoot(), 'HANDOFF-1', by: 'agent');
        self::assertTrue(is_dir($layout->learningRoot()) || mkdir($layout->learningRoot(), 0777, true));
        (new GovernedRunStore($root))->prepare($contract, $session, $layout->learningRoot());

        $cli = new WorkflowCli($root);

        ob_start();
        $exit = $cli->run(['handoff', 'HANDOFF-1', '--context', 'Verified current state; next agent should continue the existing card.']);
        ob_end_clean();

        self::assertSame(0, $exit);
        self::assertFileExists($layout->recallRoot() . '/HANDOFF-1/handoff/system.md');
    }

    public function testInvalidTaskIdExitsOne(): void
    {
        self::assertSame(1, $this->runCli(['status', '../bad'])['exit']);
    }

    /**
     * @param list<string> $args
     * @return array{exit: int, output: string}
     */
    private function runCli(array $args): array
    {
        $cli = new WorkflowCli(sys_get_temp_dir());

        ob_start();
        $exit = $cli->run($args);
        $output = (string) ob_get_clean();

        return ['exit' => $exit, 'output' => $output];
    }

    /** A fresh directory below the temp dir, removed again in tearDown. */
    private function temporaryRoot(string $prefix): string
    {
        $root = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($root, 0o777, true));
        $this->temporaryRoots[] = $root;

        return $root;
    }

    /** Removes a directory this test allocated; nothing else is ever deleted (#1486). */
    private static function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($directory);
    }
}
