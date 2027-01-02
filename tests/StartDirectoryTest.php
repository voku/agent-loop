<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/** A command that starts below the project must neither answer for that folder nor write a second workflow there. */
final class StartDirectoryTest extends TestCase
{
    private const string TOOL = 'tools/agent-loop/vendor/bin/agent-loop';

    private string $root;

    protected function setUp(): void
    {
        $directory = sys_get_temp_dir() . '/agent-loop start ' . bin2hex(random_bytes(6));
        mkdir($directory . '/src/Price', 0o775, true);
        mkdir($directory . '/.agent-loop');
        $root = realpath($directory);
        self::assertIsString($root);
        $this->root = $root;
        file_put_contents($root . '/src/Price/Total.php', "<?php\n");
        mkdir(dirname($root . '/' . self::TOOL), 0o775, true);
        file_put_contents($root . '/' . self::TOOL, "<?php\nrequire " . var_export(dirname(__DIR__) . '/bin/agent-loop', true) . ";\n");
        (new Process(['git', 'init', '-q'], $root))->mustRun();
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    /** @param list<string> $arguments */
    #[DataProvider('commands')]
    public function testACommandBelowTheProjectNamesTheOneThatRunsInIt(array $arguments, string $printed): void
    {
        $refused = $this->agentLoop('src/Price', $arguments);

        self::assertSame(1, $refused->getExitCode());
        self::assertStringContainsString('belong in ' . $this->root, $refused->getErrorOutput());
        self::assertStringEndsWith("\nRun: cd '" . $this->root . "' && " . self::TOOL . ' ' . $printed . "\n", $refused->getErrorOutput());
        self::assertDirectoryDoesNotExist($this->root . '/src/Price/.agent-loop');
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function commands(): iterable
    {
        yield 'enter' => [['enter', 'A-1'], 'enter A-1'];
        yield 'quick' => [['quick', 'Fix the total', '--file=Total.php', '--verify=true'], "quick 'Fix the total' --file=Total.php --verify=true"];
        yield 'plan' => [['workflow', 'plan', 'A-1', '--by', 'agent'], 'workflow plan A-1 --by agent'];
        yield 'setup' => [['setup', 'host-status'], 'setup host-status'];
        yield 'map' => [['map', 'build'], 'map build'];
        yield 'board' => [['board', 'summary'], 'board summary'];
    }

    public function testTheNamedCommandRunsInTheProject(): void
    {
        $refused = $this->agentLoop('src', ['workflow', 'status', '--all', '--format=json']);
        $answer = json_decode($refused->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        self::assertSame(['error', 'command'], [$answer['status'] ?? null, $answer['next_action_kind'] ?? null]);
        $command = $answer['next_action'] ?? null;
        self::assertIsString($command);

        $run = Process::fromShellCommandline(str_replace(' ' . self::TOOL, ' ' . escapeshellarg(PHP_BINARY) . ' ' . self::TOOL, $command), $this->root . '/src');
        self::assertSame(0, $run->run(), $run->getErrorOutput());
    }

    public function testWhatNeedsNoProjectStillWorksEverywhere(): void
    {
        foreach ([['--version'], ['help'], ['enter', '--help'], ['workflow', 'help'], ['commands']] as $arguments) {
            self::assertSame(0, $this->agentLoop('src', $arguments)->getExitCode(), implode(' ', $arguments));
        }
    }

    public function testAFolderBecomesAProjectOnlyOnPurpose(): void
    {
        self::assertSame(0, $this->agentLoop('src', ['setup', 'scaffold'])->getExitCode());
        self::assertDirectoryExists($this->root . '/src/.agent-loop');
        self::assertSame(0, $this->agentLoop('src', ['workflow', 'status', '--all'])->getExitCode());

        (new Filesystem())->remove($this->root . '/.agent-loop');
        $tool = $this->agentLoop('tools/agent-loop', ['setup', 'scaffold']);
        self::assertSame(1, $tool->getExitCode());
        self::assertStringContainsString("Run: cd '" . $this->root . "' && " . self::TOOL . ' setup scaffold', $tool->getErrorOutput());
        self::assertDirectoryDoesNotExist($this->root . '/tools/agent-loop/.agent-loop');
    }

    public function testAWorktreeInsideTheProjectIsNotAFolderOfIt(): void
    {
        mkdir($this->root . '/trees/one', 0o775, true);
        (new Process(['git', 'init', '-q'], $this->root . '/trees/one'))->mustRun();

        self::assertStringContainsString('Mode: unplanned', $this->agentLoop('trees/one', ['enter', 'A-1'])->getOutput());
    }

    /** @param list<string> $arguments */
    private function agentLoop(string $directory, array $arguments): Process
    {
        $process = new Process([PHP_BINARY, $this->root . '/' . self::TOOL, ...$arguments], $this->root . '/' . $directory);
        $process->run();

        return $process;
    }
}
