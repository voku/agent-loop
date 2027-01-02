<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use voku\AgentLoop\Cli\PrintedCommands;

/**
 * What agent-loop prints as a command has to run when it is copied (found in six real projects on 0.29.11: none of
 * them has an `agent-loop` on PATH).
 */
final class PrintedCommandsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-printed-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->root);
    }

    #[DataProvider('texts')]
    public function testACommandGetsThePathOfTheProjectAndASentenceKeepsItsWords(string $text, string $printed): void
    {
        self::assertSame($printed, (new PrintedCommands('vendor/bin/agent-loop'))->inOwnText($text));
    }

    /** @return iterable<string, array{string, string}> */
    public static function texts(): iterable
    {
        yield 'alone' => ['agent-loop enter A-1', 'vendor/bin/agent-loop enter A-1'];
        yield 'after a label' => ['Next: agent-loop setup migrate', 'Next: vendor/bin/agent-loop setup migrate'];
        yield 'on every line of a list' => ["Next:\n  agent-loop board verify\n  |-- agent-loop enter A-1", "Next:\n  vendor/bin/agent-loop board verify\n  |-- vendor/bin/agent-loop enter A-1"];
        yield 'in quotes' => ['Run "agent-kanban migrate", or "agent-loop setup migrate".', 'Run "agent-kanban migrate", or "vendor/bin/agent-loop setup migrate".'];
        yield 'with its environment' => ['`AGENT_LOOP_HOST_SESSION_ID=x agent-loop workflow context A-1`', '`AGENT_LOOP_HOST_SESSION_ID=x vendor/bin/agent-loop workflow context A-1`'];
        yield 'after a sentence' => ['Nothing is recorded. agent-loop enter A-1 shows it again.', 'Nothing is recorded. vendor/bin/agent-loop enter A-1 shows it again.'];
        yield 'a name in a sentence' => ["Use this repository's agent-loop workflow.", "Use this repository's agent-loop workflow."];
        yield 'no command follows' => ['Run agent-loop outside the repository', 'Run agent-loop outside the repository'];
        yield 'a path already' => ['Run vendor/bin/agent-loop enter A-1', 'Run vendor/bin/agent-loop enter A-1'];
        yield 'a longer word' => ['agent-loop map-tools', 'agent-loop map-tools'];
    }

    /** In the output of a workflow stand lines of agent-loop next to what people wrote and what tests printed. */
    #[DataProvider('lines')]
    public function testOnlyALineOfAgentLoopIsChanged(string $line, ?string $printed = null): void
    {
        self::assertSame("a\n" . ($printed ?? $line) . "\nb", (new PrintedCommands('vendor/bin/agent-loop'))->inText("a\n" . $line . "\nb"));
    }

    /** @return iterable<string, array{0: string, 1?: string}> */
    public static function lines(): iterable
    {
        yield 'the next step' => ['Next: agent-loop enter A-1', 'Next: vendor/bin/agent-loop enter A-1'];
        yield 'the next step in German' => ['Nächster Schritt: agent-loop enter A-1', 'Nächster Schritt: vendor/bin/agent-loop enter A-1'];
        yield 'the next step of a task in a list' => ['    next [command]: agent-loop enter A-1', '    next [command]: vendor/bin/agent-loop enter A-1'];
        yield 'several steps' => ["Next:\n  agent-loop session show S-1\n  agent-loop enter A-1", "Next:\n  vendor/bin/agent-loop session show S-1\n  vendor/bin/agent-loop enter A-1"];
        yield 'a note' => ['[NOTE] To choose another, run first: agent-loop workflow status A-1', '[NOTE] To choose another, run first: vendor/bin/agent-loop workflow status A-1'];
        yield 'a step in words' => ['Next (your change): Apply the edit and run agent-loop finish A-1', 'Next (your change): Apply the edit and run vendor/bin/agent-loop finish A-1'];
        yield 'where to read more' => ['More: agent-loop workflow context A-1', 'More: vendor/bin/agent-loop workflow context A-1'];
        yield 'a warning about a validation command' => ["[WARN] workflow plan: validation #1 does not start with a runnable command (agent-loop is not on this machine's PATH or a shell builtin): agent-loop verify --all"];
        yield 'a goal' => ['Goal: Then agent-loop enter A-1 and describe it. Then agent-loop enter A-1 …'];
        yield 'a criterion' => ['  No `agent-loop finish` without vendor/bin is left; run agent-loop board verify'];
        yield 'a validation command' => ['  agent-loop verify --all'];
        yield 'a planned validation command' => ['    planned: agent-loop verify --all'];
        yield 'a question' => ['  1. Should the page say "agent-loop enter" or: agent-loop finish?'];
        yield 'the next step of a stopped stage' => ['Next: agent-loop workflow attention A-1 --resolve attention:12ab', 'Next: vendor/bin/agent-loop workflow attention A-1 --resolve attention:12ab'];
        yield 'a stopped stage' => ['[WARN] attention:12ab: run agent-loop enter A-1 or agent-loop finish A-1?'];
        yield 'a failed test' => ["[FAIL] Expected: agent-loop enter A-1\n  Actual: agent-loop enter A-1"];
        yield 'a finding' => ['  [major] docs/a.md:3 The page tells to run agent-loop enter A-1.'];
    }

    public function testJsonChangesOnlyTheFieldsThatHoldACommandOfAgentLoop(): void
    {
        $answer = [
            'next_action' => 'agent-loop enter A-1',
            'next_action_invocation' => ['executable' => 'agent-loop', 'arguments' => ['enter', 'agent-loop setup']],
            'repair_action' => "Fix the check, then run \"agent-loop finish A-1\". It printed: -'agent-loop board verify' +'vendor/bin/agent-loop board verify'",
            'effect' => 'Nothing is recorded. agent-loop enter A-1 shows it again.',
            'choices' => [['command' => 'agent-loop workflow approve A-1 --revision 1'], ['command' => 'agent-loop workflow attention A-1 --resolve attention:12ab']],
            'message' => 'Run agent-loop enter A-1, as the reviewer wrote',
            'command' => 'agent-loop verify --all',
            'goal' => 'agent-loop enter A-1 stays as the developer wrote it: "next_action": "agent-loop enter A-1"',
            'owner' => 'agent-loop',
        ];
        $printed = new PrintedCommands('tools/a "b"/vendor/bin/agent-loop');

        foreach ([JSON_PRETTY_PRINT, 0] as $flags) {
            $decoded = json_decode($printed->inJson(json_encode($answer, $flags | JSON_THROW_ON_ERROR)), true, 512, JSON_THROW_ON_ERROR);

            self::assertSame([
                'next_action' => '\'tools/a "b"/vendor/bin/agent-loop\' enter A-1',
                'next_action_invocation' => ['executable' => 'tools/a "b"/vendor/bin/agent-loop', 'arguments' => ['enter', 'agent-loop setup']],
                'repair_action' => "Fix the check, then run \"'tools/a \"b\"/vendor/bin/agent-loop' finish A-1\". It printed: -'agent-loop board verify' +'vendor/bin/agent-loop board verify'",
                'effect' => 'Nothing is recorded. \'tools/a "b"/vendor/bin/agent-loop\' enter A-1 shows it again.',
                'choices' => [['command' => '\'tools/a "b"/vendor/bin/agent-loop\' workflow approve A-1 --revision 1'], ['command' => '\'tools/a "b"/vendor/bin/agent-loop\' workflow attention A-1 --resolve attention:12ab']],
                'message' => $answer['message'],
                'command' => $answer['command'],
                'goal' => $answer['goal'],
                'owner' => 'agent-loop',
            ], $decoded);
        }
    }

    #[DataProvider('installs')]
    public function testTheNextActionRunsAsItIsPrinted(string $cli): void
    {
        $this->install($cli);
        $word = PrintedCommands::shellWord($cli);

        $answer = $this->agentLoop($cli, ['enter', 'A-1', '--format=json']);
        $payload = json_decode($answer->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertIsArray($payload['next_action_invocation'] ?? null);
        self::assertSame($cli, $payload['next_action_invocation']['executable'] ?? null);
        self::assertSame(0, (new Process([$cli, '--version'], $this->root))->run(), 'The executable starts without a shell.');
        self::assertIsString($payload['next_action'] ?? null);
        self::assertStringStartsWith($word . ' workflow plan A-1 ', $payload['next_action']);

        $text = $this->agentLoop($cli, ['enter', 'A-1'])->getOutput();
        self::assertStringContainsString("\nNext: " . $word . ' workflow plan A-1 ', $text);
    }

    public function testAProjectWithoutItsOwnInstallKeepsThePlainName(): void
    {
        $outside = new Process([PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', 'enter', 'A-1'], $this->root);
        $outside->run();

        self::assertStringContainsString("\nNext: agent-loop workflow plan A-1 ", $outside->getOutput());
    }

    #[DataProvider('installs')]
    public function testARefusalNamesACommandThatExists(string $cli): void
    {
        $this->install($cli);
        $word = PrintedCommands::shellWord($cli);
        mkdir($this->root . '/.agent-loop/todo', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/todo/kanban.config.json', '{"projectPrefix":"A","legacyCardDirectory":"cards"}');

        $refusal = $this->agentLoop($cli, ['enter', 'A-1'])->getErrorOutput();
        self::assertStringContainsString('Next: ' . $word . ' setup migrate ', $refusal);
        self::assertStringContainsString('"' . $word . ' setup migrate"', $this->agentLoop($cli, ['board', 'summary'])->getErrorOutput());

        self::assertSame(0, Process::fromShellCommandline($word . ' setup migrate', $this->root)->run(), 'The printed command runs in a shell.');
        self::assertSame(0, $this->agentLoop($cli, ['board', 'summary'])->getExitCode());
    }

    #[DataProvider('installs')]
    public function testASetupCommandBuiltFromThePathRunsInAShell(string $cli): void
    {
        $this->install($cli);
        (new Process(['git', 'init', '-q'], $this->root))->mustRun();

        $status = json_decode($this->agentLoop($cli, ['setup', 'host-status', '--agent=claude', '--format=json'])->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($status);
        self::assertIsString($status['next_action'] ?? null);
        self::assertStringStartsWith(PrintedCommands::shellWord($cli) . ' setup ', $status['next_action']);
        $setup = Process::fromShellCommandline($status['next_action'] . ' --dry-run', $this->root);
        self::assertNotSame(127, $setup->run(), $setup->getErrorOutput());
    }

    public function testTheFormatIsReadAsTheCommandReadsIt(): void
    {
        $cli = 'vendor/bin/agent-loop';
        $this->install($cli);

        $lower = $this->agentLoop($cli, ['workflow', 'status', 'A-1', '--details', '--format=json'])->getOutput();

        self::assertStringContainsString('"executable":"vendor/bin/agent-loop"', str_replace(' ', '', $lower));
        self::assertSame($lower, $this->agentLoop($cli, ['workflow', 'status', 'A-1', '--details', '--format=text', '--format=JSON'])->getOutput());
    }

    public function testADecisionInATerminalNamesCommandsThatExist(): void
    {
        if (!Process::isPtySupported()) {
            self::markTestSkipped('This system has no pseudo terminal.');
        }
        $cli = 'vendor/bin/agent-loop';
        $this->project($cli);

        foreach (['A-1' => ['TERM' => 'xterm-256color', 'NO_COLOR' => false], 'A-2' => ['TERM' => 'xterm-256color', 'NO_COLOR' => '1']] as $task => $environment) {
            $plan = new Process([PHP_BINARY, $cli, 'workflow', 'plan', $task, '--by', 'claude', '--file', 'a.txt', '--goal', 'Change a', '--validation', 'true'], $this->root, $environment);
            $plan->setPty(true);
            $plan->run();
            $card = $plan->getOutput();

            self::assertStringContainsString('› Choices', $card);
            self::assertStringContainsString('vendor/bin/agent-loop workflow approve ' . $task, $card);
            self::assertDoesNotMatchRegularExpression('~(?<!vendor/bin/)agent-loop (?:workflow|enter) ~', $card);
        }
    }

    /** The two ways out of a quick task: its change grew too large, or it is done. */
    public function testAQuickTaskNamesCommandsThatExist(): void
    {
        $cli = 'tools/agent-loop/vendor/bin/agent-loop';
        $this->project($cli);
        file_put_contents($this->root . '/.git/info/exclude', "/tools/\n");
        $quick = $this->agentLoop($cli, ['quick', 'Q-1', 'Say b', '--file=a.txt', '--verify=true']);
        self::assertSame(0, $quick->getExitCode(), $quick->getErrorOutput());

        file_put_contents($this->root . '/a.txt', str_repeat("b\n", 70));
        $refusal = $this->agentLoop($cli, ['finish', 'Q-1']);
        self::assertStringContainsString('escalate to standard contract: ' . $cli . ' workflow plan Q-1 --supersede ', $refusal->getErrorOutput() . $refusal->getOutput());

        file_put_contents($this->root . '/a.txt', "b\n");
        $done = $this->agentLoop($cli, ['finish', 'Q-1']);
        self::assertSame(0, $done->getExitCode(), $done->getErrorOutput());
        self::assertStringContainsString("\n  " . $cli . ' learn capture --task Q-1 ', $done->getOutput());
    }

    /** The person approves the sentence that is saved, and the next agent works on it. */
    public function testWhatAPersonWroteIsPrintedAsItWasWritten(): void
    {
        $cli = 'vendor/bin/agent-loop';
        $this->project($cli);
        $goal = 'In docs/guide.md and in every other page below docs/ replace "agent-loop enter" by "vendor/bin/agent-loop enter" — run agent-loop board verify afterwards';
        $criterion = 'No `agent-loop finish` without vendor/bin is left in docs/guide.md, docs/workflow.md and README.md';
        $read = static fn (Process $process): string => (string) preg_replace('/\s+/', ' ', (string) preg_replace('/\e\[[0-9;]*m/', '', $process->getOutput()));

        $plan = ['workflow', 'plan', 'A-1', '--by', 'claude', '--file', 'a.txt', '--goal', $goal, '--acceptance', $criterion, '--validation', 'true'];
        $printed = [$read($this->agentLoop($cli, $plan))];
        $printed[] = $read($this->agentLoop($cli, ['enter', 'A-1']));
        $printed[] = $read($this->agentLoop($cli, ['workflow', 'propose', 'A-1', '--draft']));
        if (Process::isPtySupported()) {
            $terminal = new Process([PHP_BINARY, $cli, 'enter', 'A-1'], $this->root, ['TERM' => 'xterm-256color', 'NO_COLOR' => false]);
            $terminal->setPty(true);
            $terminal->run();
            $printed[] = $read($terminal);
        }
        foreach ($printed as $text) {
            self::assertStringContainsString($goal, $text);
            self::assertStringContainsString($criterion, $text);
            self::assertStringNotContainsString("\x1A", $text);
        }
        self::assertStringContainsString('vendor/bin/agent-loop workflow approve A-1', $printed[0]);

        $json = json_decode($this->agentLoop($cli, ['enter', 'A-1', '--format=json'])->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $markdown = is_array($json) && is_array($json['human_decision'] ?? null) && is_array($json['human_decision']['brief'] ?? null) ? $json['human_decision']['brief']['markdown'] ?? null : null;
        self::assertIsString($markdown);
        self::assertStringContainsString($goal, $markdown);
        self::assertStringContainsString('vendor/bin/agent-loop workflow explain A-1', $markdown);
    }

    public function testTheSavedDecisionPageNamesCommandsThatExist(): void
    {
        $cli = 'vendor/bin/agent-loop';
        $this->project($cli);
        $this->agentLoop($cli, ['workflow', 'plan', 'A-1', '--by', 'claude', '--file', 'a.txt', '--goal', 'Change a', '--validation', 'true']);
        $template = json_decode($this->agentLoop($cli, ['workflow', 'explain', 'A-1', '--template'])->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($template);
        self::assertIsString($template['_guide'] ?? null);
        self::assertStringContainsString('run: vendor/bin/agent-loop workflow explain A-1', $template['_guide']);
        $explanation = ['schema' => $template['schema'] ?? null, 'language' => 'en', 'title' => 'A', 'summary' => 'It names agent-loop enter.', 'decision' => $template['decision'] ?? null, 'blocks' => [['kind' => 'facts', 'items' => [['statement' => 'a.txt holds one line.', 'basis' => 'code', 'evidence' => ['a.txt:1']]]]]];
        file_put_contents($this->root . '/explanation.json', json_encode($explanation, JSON_THROW_ON_ERROR));

        $save = $this->agentLoop($cli, ['workflow', 'explain', 'A-1', '--from', 'explanation.json', '--format=html']);

        self::assertSame(0, $save->getExitCode(), $save->getOutput() . $save->getErrorOutput());
        $pages = glob($this->root . '/.agent-loop/explanations/A-1/*.html');
        self::assertIsArray($pages);
        self::assertCount(1, $pages);
        $page = (string) file_get_contents($pages[0]);
        self::assertStringContainsString('<code>vendor/bin/agent-loop workflow approve A-1', $page);
        self::assertStringNotContainsString('<code>agent-loop ', $page);
        self::assertStringContainsString('It names agent-loop enter.', $page);
    }

    public function testTheHelpNamesTheProgramThatWasCalled(): void
    {
        $this->install('vendor/bin/agent-loop');

        foreach ([['help'], ['--help'], [], ['commands']] as $arguments) {
            self::assertStringContainsString('vendor/bin/agent-loop enter ', $this->agentLoop('vendor/bin/agent-loop', $arguments)->getOutput());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function installs(): iterable
    {
        yield 'with Composer' => ['vendor/bin/agent-loop'];
        yield 'as a tool of its own' => ['tools/agent-loop/vendor/bin/agent-loop'];
        yield 'together with other tools' => ['tools/vendor/bin/agent-loop'];
        yield 'in a folder with a space' => ['tools/agent loop/vendor/bin/agent-loop'];
        yield 'in the project itself' => ['./agent-loop'];
        yield 'with a Composer bin plugin' => ['vendor-bin/agent-loop/vendor/bin/agent-loop'];
    }

    private function project(string $cli): void
    {
        $this->install($cli);
        file_put_contents($this->root . '/a.txt', "a\n");
        foreach ([['git', 'init', '-q'], ['git', 'add', 'a.txt'], ['git', '-c', 'user.name=t', '-c', 'user.email=t@example.com', 'commit', '-qm', 'a']] as $command) {
            (new Process($command, $this->root))->mustRun();
        }
    }

    /** What Composer puts there: a file that runs the program of the package. */
    private function install(string $cli): void
    {
        (new Filesystem())->mkdir(dirname($this->root . '/' . $cli));
        file_put_contents($this->root . '/' . $cli, "#!/usr/bin/env php\n<?php\nreturn require " . var_export(dirname(__DIR__) . '/bin/agent-loop', true) . ";\n");
        chmod($this->root . '/' . $cli, 0o775);
    }

    /** @param list<string> $arguments */
    private function agentLoop(string $cli, array $arguments): Process
    {
        $process = new Process([PHP_BINARY, $cli, ...$arguments], $this->root);
        $process->run();

        return $process;
    }
}
