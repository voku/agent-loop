<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentKanban\Domain\CardId;
use voku\AgentKanban\Repository\BoardContextResolver;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Tests\Support\LifecycleCellFixture;

final class InitScaffoldOwnerBoundaryTest extends TestCase
{
    private ?string $root = null;

    protected function tearDown(): void
    {
        if ($this->root !== null && is_dir($this->root)) {
            $items = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($items as $item) {
                $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($this->root);
        }
    }

    public function testScaffoldDelegatesBoardBootstrapAndAvoidsOwnerPrivatePaths(): void
    {
        $source = file_get_contents(dirname(__DIR__) . '/src/Init/InitScaffoldCommand.php');

        self::assertIsString($source);
        self::assertStringContainsString('BoardConfigurationWriter', $source);
        self::assertStringContainsString('bootstrapConventional', $source);
        self::assertStringContainsString('BoardContextResolver', $source);
        self::assertStringContainsString('repository->exists', $source);
        self::assertStringNotContainsString('/todo/kanban.config.json', $source);
        self::assertStringNotContainsString('/todo/board.md', $source);
        self::assertStringNotContainsString('/todo/cards', $source);
        self::assertStringNotContainsString('/todo/archive', $source);
        self::assertStringNotContainsString('/todo/jira/', $source);
        self::assertStringNotContainsString('/findings/validated', $source);
        self::assertStringNotContainsString('json_encode(', $source);
        // The demo card goes through the owner's typed mutation API, not through its CLI argv (#1607).
        self::assertStringContainsString('CardMutationService', $source);
        self::assertStringNotContainsString('CliApplication', $source);
    }

    /** The demo card keeps its fields through the typed API, and a second run skips the existing card (#1607). */
    public function testDemoCardIsCreatedWithItsFieldsAndSkippedWhenItExists(): void
    {
        $first = $this->scaffoldDemo();
        self::assertSame(0, $first['exit'], $first['output']);
        self::assertStringContainsString('[CREATE] demo board card DEMO-1', $first['output']);
        $ignore = $this->root . '/.agent-loop/.gitignore';
        $policy = (string) file_get_contents($ignore);
        self::assertStringContainsString("/init.local.json\n", $policy);
        $customPolicy = $policy . "!/init.local.json\n";
        file_put_contents($ignore, $customPolicy);

        $card = (new BoardContextResolver())->resolve($this->root . '/.agent-loop')->repository->load(CardId::fromString('DEMO-1'));
        self::assertSame('Add a small validated change', $card->title);
        self::assertSame('READY', $card->lane->toString());
        self::assertSame('Selected', $card->status->toString());
        self::assertSame('Generated example task for your first governed workflow.', $card->summary);
        self::assertSame('Choose one small real change, then record the validation that proves it.', $card->taskBrief);

        $second = $this->scaffoldDemo();
        self::assertSame(0, $second['exit'], $second['output']);
        self::assertStringContainsString('[SKIP] demo board card DEMO-1 already exists', $second['output']);
        self::assertStringEqualsFile($ignore, $customPolicy);
    }

    /** An archived DEMO-1 is not an active card, but its identity is taken: the owner refuses, and setup fails closed. */
    public function testDemoCardCreationRefusedByTheOwnerFailsWithoutCreatingACard(): void
    {
        self::assertSame(0, $this->scaffoldDemo()['exit']);
        $archive = $this->dispatch(['agent-loop', 'board', 'card', 'archive', 'DEMO-1']);
        self::assertSame(0, $archive['exit'], $archive['output']);

        // A subprocess, so the refusal's STDERR is asserted instead of leaking into PHPUnit output.
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', 'setup', 'scaffold', '--demo'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
        );
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        // 1, Loop's failure exit code; the kanban CLI used to pass through its own conflict code 3 (#1607).
        self::assertSame(1, proc_close($process), $stdout . $stderr);
        self::assertStringContainsString('ERROR: Card ID DEMO-1 is already taken by an active or archived card.', $stderr);
        self::assertStringContainsString('[FAIL] setup scaffold: could not create the example board card.', $stderr);
        self::assertStringNotContainsString('[CREATE] demo board card', $stdout);
        self::assertFileDoesNotExist($this->root . '/.agent-loop/todo/cards/DEMO-1.md');
        self::assertFileExists($this->root . '/.agent-loop/todo/archive/DEMO-1.md');
    }

    /** The owner names a refused symlink path; its untrusted bytes must not reach STDERR (#1622). */
    public function testDemoCardRefusalSanitizesTerminalControlCharactersInOwnerMessage(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-scaffold-owner-' . bin2hex(random_bytes(6)) . "\x1b[31m";
        self::assertSame(0, $this->scaffoldDemo()['exit']);

        $cardPath = $this->root . '/.agent-loop/todo/cards/DEMO-1.md';
        $target = $this->root . '/preserve.txt';
        self::assertTrue(unlink($cardPath));
        self::assertSame(9, file_put_contents($target, 'unchanged'));
        self::assertTrue(symlink($target, $cardPath));

        $result = LifecycleCellFixture::process($this->root, ['setup', 'scaffold', '--demo']);

        self::assertSame(1, $result['exit'], $result['stdout'] . $result['stderr']);
        self::assertStringContainsString('ERROR: Refusing to follow symlinked path:', $result['stderr']);
        self::assertStringContainsString('DEMO-1.md', $result['stderr']);
        self::assertStringNotContainsString("\x1b", $result['stderr']);
        self::assertTrue(is_link($cardPath));
        self::assertSame('unchanged', file_get_contents($target));
    }

    /** @return array{exit: int, output: string} */
    private function scaffoldDemo(): array
    {
        $this->root ??= sys_get_temp_dir() . '/agent-loop-scaffold-owner-' . bin2hex(random_bytes(6));
        if (!is_dir($this->root)) {
            mkdir($this->root, 0o775, true);
        }

        return $this->dispatch(['agent-loop', 'setup', 'scaffold', '--demo']);
    }

    /**
     * @param list<string> $argv
     * @return array{exit: int, output: string}
     */
    private function dispatch(array $argv): array
    {
        ob_start();
        $exit = (new Dispatcher((string) $this->root))->run($argv);

        return ['exit' => $exit, 'output' => (string) ob_get_clean()];
    }
}
