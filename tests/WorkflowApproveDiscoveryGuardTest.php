<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;

/** @internal */
final class WorkflowApproveDiscoveryGuardTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-approve-discovery-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testExistingPhpScopeApprovesWithoutAnyHostRunDiscovery(): void
    {
        $source = $this->root . '/src/Foo.php';
        file_put_contents($source, $this->phpFixture('Foo'));

        $contracts = new TaskContractStore($this->root);
        $contracts->create(
            'ABC-123',
            'Change existing PHP code with governed discovery.',
            ['src/Foo.php'],
            [],
            ['vendor/bin/phpunit'],
            'planner',
        );

        // No map exists, and none is built first. Requiring the host to run
        // agent-map before approval was deterministic preparation dressed as a
        // governance precondition; `enter` reconciles it instead.
        self::assertSame(0, $this->approve(new WorkflowApproveCommand($this->root)));
        self::assertSame(TaskContract::APPROVED, $contracts->load('ABC-123')->status);

        // Approval remains authority only: no map, no Run, no Recall.
        self::assertFileDoesNotExist($this->root . '/.agent-loop/map/php-symbols.json');
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/runs/ABC-123');
        self::assertFileDoesNotExist($this->root . '/.agent-loop/recall/ABC-123/meta.json');
    }

    public function testStaleMapDoesNotBlockApprovalEither(): void
    {
        $source = $this->root . '/src/Foo.php';
        file_put_contents($source, $this->phpFixture('Foo'));

        $contracts = new TaskContractStore($this->root);
        $contracts->create(
            'ABC-123',
            'Change existing PHP code with governed discovery.',
            ['src/Foo.php'],
            [],
            ['vendor/bin/phpunit'],
            'planner',
        );

        self::assertSame(0, $this->dispatch(['agent-loop', 'map', 'build', '--paths=src', '--backend=structural']));
        file_put_contents($source, $this->phpFixture('FooChanged'));

        self::assertSame(0, $this->approve(new WorkflowApproveCommand($this->root)));
        self::assertSame(TaskContract::APPROVED, $contracts->load('ABC-123')->status);
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/runs/ABC-123');
    }

    public function testNonPhpAndNotYetExistingPhpScopeDoNotInventDiscoveryRequirements(): void
    {
        file_put_contents($this->root . '/README.md', "# Demo\n");
        $contracts = new TaskContractStore($this->root);
        $contracts->create(
            'DOC-1',
            'Update documentation.',
            ['README.md'],
            [],
            ['php -r "exit(0);"'],
            'planner',
        );
        $contracts->create(
            'NEW-1',
            'Add a new PHP file.',
            ['src/NewThing.php'],
            [],
            ['php -r "exit(0);"'],
            'planner',
        );

        self::assertSame(0, $this->approve(new WorkflowApproveCommand($this->root), 'DOC-1'));
        self::assertSame(TaskContract::APPROVED, $contracts->load('DOC-1')->status);

        self::assertSame(0, $this->approve(new WorkflowApproveCommand($this->root), 'NEW-1'));
        self::assertSame(TaskContract::APPROVED, $contracts->load('NEW-1')->status);
    }

    private function approve(WorkflowApproveCommand $command, string $taskId = 'ABC-123'): int
    {
        ob_start();
        try {
            $revision = (new TaskContractStore($this->root))->load($taskId)->revision;

            return $command->run([$taskId, '--revision', (string) $revision, '--by', 'approver']);
        } finally {
            ob_end_clean();
        }
    }

    /** @param list<string> $argv */
    private function dispatch(array $argv): int
    {
        ob_start();
        try {
            return (new Dispatcher($this->root))->run($argv);
        } finally {
            ob_end_clean();
        }
    }

    private function phpFixture(string $class): string
    {
        return <<<PHP
        <?php

        declare(strict_types=1);

        final class {$class}
        {
        }
        PHP;
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($path);
    }
}
