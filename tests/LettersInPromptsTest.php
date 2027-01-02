<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Without the mode for Unicode, `\R` also matches the byte 0x85. It is a part of letters such as "Å", "х" and "ą",
 * so a prompt tore them apart and put a line break between the halves.
 */
final class LettersInPromptsTest extends TestCase
{
    private const string NAMES = 'Åberg, х and ą';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-letters-' . bin2hex(random_bytes(6));
        mkdir($this->root);
        file_put_contents($this->root . '/a.txt', "a\n");
        foreach ([['init', '-q'], ['add', '-A'], ['-c', 'user.name=t', '-c', 'user.email=t@example.invalid', 'commit', '-qm', 'a']] as $arguments) {
            (new Process(['git', ...$arguments], $this->root))->mustRun();
        }
    }

    protected function tearDown(): void
    {
        (new Process(['rm', '-rf', $this->root]))->run();
    }

    public function testThePersonAndTheAgentReadTheLettersOfTheContract(): void
    {
        $this->agentLoop('workflow', 'plan', 'A-1', '--by', 'claude', '--file', 'a.txt', '--goal', 'Sort ' . self::NAMES, '--acceptance', 'Find ' . self::NAMES, '--validation', 'true');
        $card = $this->agentLoop('enter', 'A-1', '--details');
        self::assertStringContainsString("Goal:\n  Sort " . self::NAMES . "\n", $card);

        $this->agentLoop('workflow', 'approve', 'A-1', '--revision', '1', '--by', 'tester');
        $this->agentLoop('enter', 'A-1');
        $prompt = $this->agentLoop('pipeline', 'stage', 'A-1');
        self::assertStringContainsString("\n- Find " . self::NAMES . "\n", $prompt);
        self::assertTrue(mb_check_encoding($prompt, 'UTF-8'));
    }

    private function agentLoop(string ...$arguments): string
    {
        $process = new Process([PHP_BINARY, __DIR__ . '/../bin/agent-loop', ...$arguments], $this->root, ['AGENT_LOOP_LANGUAGE' => 'en']);
        $process->run();

        return $process->getOutput() . $process->getErrorOutput();
    }
}
