<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Edit\EditCommand;
use voku\AgentLoop\Edit\Refactor\RefactorEditCommand;
use voku\AgentLoop\Workflow\WorkflowCli;

/** @internal */
final class CliErgonomicsTest extends TestCase
{
    public function testMapHelpPrintsDiscoveryOverviewOnce(): void
    {
        foreach ([['map', 'help'], ['map', '--help'], ['map', '-h']] as $arguments) {
            [$exit, $stdout, $stderr] = $this->runBinary($arguments, dirname(__DIR__));

            self::assertSame(0, $exit, implode(' ', $arguments) . "\n" . $stderr);
            self::assertSame(1, substr_count($stdout, 'Architecture discovery:'), implode(' ', $arguments));
        }
    }

    public function testConfiguredMapRootStillServesDiscoverWithoutIndexFlag(): void
    {
        $root = sys_get_temp_dir() . '/agent-loop-cli-ergonomics-' . bin2hex(random_bytes(6));
        mkdir($root . '/.agent-loop', 0o775, true);
        mkdir($root . '/src', 0o775, true);
        file_put_contents($root . '/.agent-loop/init.json', json_encode([
            'version' => 1,
            'paths' => ['map_root' => '.agent-map'],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($root . '/src/Service.php', "<?php\n\nfinal class Service\n{\n    public function run(): void {}\n}\n");

        try {
            [$buildExit, , $buildStderr] = $this->runBinary(
                ['map', 'build', '--root=.', '--paths=src', '--out=.agent-map/php-symbols.json'],
                $root,
            );
            self::assertSame(0, $buildExit, $buildStderr);

            [$exit, $stdout, $stderr] = $this->runBinary(['map', 'discover', '--limit=10', '--format=json'], $root);
            self::assertSame(0, $exit, $stderr);
            self::assertStringContainsString('"type": "discover"', $stdout);
            self::assertFileDoesNotExist($root . '/.agent-loop/map/php-symbols.json');
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testEditHelpNamesTheUmbrellaMapIndexDefault(): void
    {
        ob_start();
        $exit = (new EditCommand(sys_get_temp_dir()))->run(['help']);
        $editHelp = (string) ob_get_clean();
        self::assertSame(0, $exit);
        self::assertStringContainsString('ProjectLayout::mapIndex()', $editHelp);
        self::assertStringContainsString('.agent-loop/map', $editHelp);
        self::assertStringContainsString('paths.map_root', $editHelp);
        self::assertStringNotContainsString('Default: the agent-map project index.', $editHelp);

        ob_start();
        $refactorExit = (new RefactorEditCommand(sys_get_temp_dir()))->run(['help']);
        $refactorHelp = (string) ob_get_clean();
        self::assertSame(0, $refactorExit);
        self::assertStringContainsString('ProjectLayout::mapIndex()', $refactorHelp);
        self::assertStringContainsString('.agent-loop/map', $refactorHelp);
        self::assertStringContainsString('paths.map_root', $refactorHelp);
        self::assertStringNotContainsString('Default: the agent-map project index.', $refactorHelp);
        self::assertStringNotContainsString('php-symbols.json', $refactorHelp);
        // The limits stand where the command is used, because the project instructions no longer name it.
        self::assertStringContainsString('Never override a `blocked` or `review_required` plan.', $refactorHelp);
        self::assertStringContainsString("Never move a governed task's work to a local label.", $refactorHelp);
    }

    public function testWorkflowHelpDescribesInteractionHistoryAndProcessReview(): void
    {
        ob_start();
        $exit = (new WorkflowCli(sys_get_temp_dir()))->run(['help']);
        $help = (string) ob_get_clean();

        self::assertSame(0, $exit);
        self::assertMatchesRegularExpression('/^  interaction {2,}\S/m', $help);
        self::assertMatchesRegularExpression('/^  history {2,}\S/m', $help);
        self::assertMatchesRegularExpression('/^  process-review {2,}\S/m', $help);
    }

    public function testDispatcherMapDiscoverUsesProjectLayoutWithoutBinaryIntercept(): void
    {
        $dispatcher = new Dispatcher(dirname(__DIR__));
        ob_start();
        $exit = $dispatcher->run(['agent-loop', 'map', 'help']);
        $help = (string) ob_get_clean();

        self::assertSame(0, $exit);
        self::assertSame(1, substr_count($help, 'Architecture discovery:'));
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string, string}
     */
    private function runBinary(array $arguments, string $cwd): array
    {
        $command = array_merge([PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop'], $arguments);
        $pipes = [];
        $process = proc_open(
            $command,
            [
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ],
            $pipes,
            $cwd,
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start agent-loop binary.');
        }

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        if (!is_string($stdout) || !is_string($stderr)) {
            throw new RuntimeException('Unable to read agent-loop binary output.');
        }

        return [$exit, $stdout, $stderr];
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
