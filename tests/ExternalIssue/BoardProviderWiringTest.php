<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\ExternalIssue;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\ExternalIssue\JiraIssueProvider;

/** Runs the real binary, with a fake `gh` first in PATH. */
final class BoardProviderWiringTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('The fake gh is a shell script.');
        }
        $this->root = sys_get_temp_dir() . '/agent_loop_wiring_' . bin2hex(random_bytes(6));
        mkdir($this->root . '/todo/cards', 0o777, true);
        mkdir($this->root . '/bin');
        file_put_contents($this->root . '/todo/board.md', "# Board Metadata\n\n- **Project prefix:** `ABC`\n- **Done count:** 0\n");
        foreach (['ABC-1' => 'github:acme/shop#7', 'ABC-2' => 'jira:ABC-2'] as $id => $reference) {
            file_put_contents($this->root . '/todo/cards/' . $id . '.md', sprintf("# %s: Card\n\n- **Ticket:** %s\n- **Lane:** BACKLOG\n- **Status:** Open\n- **External issue:** %s\n", $id, $id, $reference));
        }
        file_put_contents($this->root . '/bin/gh', <<<'SH'
            #!/bin/sh
            for endpoint; do :; done
            case "$endpoint" in
              repos/acme/shop/issues/7) echo '{"title":"Checkout broken","state":"open","comments":0,"body":"Steps"}' ;;
              *) echo '[]' ;;
            esac
            SH);
        chmod($this->root . '/bin/gh', 0o755);
    }

    protected function tearDown(): void
    {
        if ($this->root === '') {
            return;
        }
        foreach (['/todo/cards/ABC-1.md', '/todo/cards/ABC-2.md', '/todo/board.md', '/bin/gh'] as $file) {
            unlink($this->root . $file);
        }
        foreach (['/todo/cards', '/todo', '/bin', ''] as $directory) {
            rmdir($this->root . $directory);
        }
    }

    public function testTheCardsSystemSelectsTheProvider(): void
    {
        [$exit, $output] = $this->board('ABC-1');
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('github:acme/shop#7: Checkout broken', $output);

        [$exit, $output] = $this->board('ABC-2');
        self::assertSame(6, $exit, $output);
        self::assertStringContainsString('JIRA_URL must name the Jira server', $output);
    }

    public function testAProviderClassOfTheHostWins(): void
    {
        [$exit, $output] = $this->board('ABC-1', '--provider-class=' . JiraIssueProvider::class);

        self::assertSame(6, $exit, $output);
        self::assertStringContainsString('JIRA_URL must name the Jira server', $output);
    }

    /** @return array{int, string} */
    private function board(string $card, string ...$options): array
    {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/bin/agent-loop', 'board', 'card', 'context', $card, ...array_values($options)],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
            ['PATH' => $this->root . '/bin:' . getenv('PATH'), 'HOME' => $this->root],
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }
}
