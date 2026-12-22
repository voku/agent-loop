<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Cli\CommandId;
use voku\AgentLoop\Cli\RemovedCommands;

/** A removed command fails and names what to run instead; it never runs the old or the new command. */
final class RemovedCommandsTest extends TestCase
{
    /** @param list<string> $arguments */
    #[DataProvider('removedCommands')]
    public function testARemovedCommandFailsAndNamesItsReplacement(array $arguments, string $message): void
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            sys_get_temp_dir(),
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame(1, proc_close($process));
        self::assertSame('', $stdout);
        self::assertSame('[FAIL] ' . $message . "\n", $stderr);
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function removedCommands(): iterable
    {
        $installAssets = 'Run agent-loop setup install-assets --agent=<agent> instead.';

        yield 'init' => [['init'], 'agent-loop init was removed. Run agent-loop setup instead.'];
        yield 'init with a subcommand' => [['init', 'scaffold', '--demo'], 'agent-loop init was removed. Run agent-loop setup scaffold instead.'];
        yield 'init with a removed subcommand' => [['init', 'sync-skills'], 'agent-loop init sync-skills was removed. ' . $installAssets];
        yield 'init help' => [['init', '--help'], 'agent-loop init was removed. Run agent-loop setup --help instead.'];
        yield 'board:verify' => [['board:verify'], 'agent-loop board:verify was removed. Run agent-loop board verify instead.'];
        yield 'board:verify with options' => [['board:verify', '--json'], 'agent-loop board:verify was removed. Run agent-loop board verify instead.'];
        yield 'prompt' => [['prompt', 'list'], 'agent-loop prompt was removed. Run agent-loop recall prompt list instead.'];
        yield 'setup install-plan' => [['setup', 'install-plan'], 'agent-loop setup install-plan was removed. Run agent-loop setup install-assets --agent=<agent> --dry-run instead.'];
        yield 'setup sync-skills' => [['setup', 'sync-skills', '--agent=codex'], 'agent-loop setup sync-skills was removed. ' . $installAssets];
        yield 'setup sync-subagents' => [['setup', 'sync-subagents'], 'agent-loop setup sync-subagents was removed. ' . $installAssets];
        yield 'setup sync-instructions' => [['setup', 'sync-instructions'], 'agent-loop setup sync-instructions was removed. ' . $installAssets];
        yield 'workflow retention' => [['workflow', 'retention', 'report'], 'agent-loop workflow retention was removed. It has no replacement.'];
        yield 'workflow transparency' => [['workflow', 'transparency', 'DEMO-1'], 'agent-loop workflow transparency was removed. The task page of agent-ui shows the same facts.'];
    }

    public function testNoCurrentCommandIsListedAsRemoved(): void
    {
        foreach (CommandId::cases() as $command) {
            self::assertNull(RemovedCommands::message($command->value, null), $command->value);
        }
        self::assertNull(RemovedCommands::message('setup', 'install-assets'));
        self::assertNull(RemovedCommands::message('workflow', 'status'));
        self::assertNull(RemovedCommands::message('no-such-command', null));
    }
}
