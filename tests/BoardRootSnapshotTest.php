<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Workflow\BoardRootSnapshot;

/**
 * A read-only projection resolves the board root once (voku/agent-ui#256). The snapshot keeps it for that projection
 * only: a new snapshot, or a caller without one, walks the board tree again and refuses a symbolic link, and a
 * refused tree is never kept.
 */
final class BoardRootSnapshotTest extends TestCase
{
    private string $root;
    private string $outside;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-board-root-' . bin2hex(random_bytes(5));
        $this->outside = $this->root . '-outside';
        mkdir($this->root . '/.agent-loop/todo/cards', 0o775, true);
        mkdir($this->outside, 0o775, true);
        file_put_contents($this->outside . '/elsewhere.md', "# Not a card\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root) . ' ' . escapeshellarg($this->outside));
    }

    public function testOneSnapshotWalksOnceAndANewOneWalksAgain(): void
    {
        $snapshot = new BoardRootSnapshot($this->root);
        $boardRoot = $snapshot->boardRoot();
        self::assertSame($this->root . '/.agent-loop', $boardRoot);

        $this->link();

        // The projection that resolved the root keeps it: its walk ran before it read the first card.
        self::assertSame($boardRoot, $snapshot->boardRoot());
        self::assertSame($boardRoot, BoardRootSnapshot::resolve($this->root, $snapshot));
        // The next projection, and every caller without a snapshot (every writer), walks again.
        $this->assertRefused(static fn (string $root): string => (new BoardRootSnapshot($root))->boardRoot());
        $this->assertRefused(static fn (string $root): string => BoardRootSnapshot::resolve($root, null));
    }

    public function testARefusedBoardTreeIsNotKept(): void
    {
        $this->link();
        $snapshot = new BoardRootSnapshot($this->root);
        $this->assertRefused(static fn (): string => $snapshot->boardRoot());
        $this->assertRefused(static fn (): string => $snapshot->boardRoot());

        unlink($this->root . '/.agent-loop/todo/cards/LINK-1.md');

        self::assertSame($this->root . '/.agent-loop', $snapshot->boardRoot(), 'A refusal is asked again, not remembered.');
    }

    private function link(): void
    {
        self::assertTrue(symlink($this->outside . '/elsewhere.md', $this->root . '/.agent-loop/todo/cards/LINK-1.md'));
    }

    /** @param callable(string): string $resolve */
    private function assertRefused(callable $resolve): void
    {
        try {
            $resolve($this->root);
            self::fail('A board tree with a symbolic link must be refused.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('symbolic link', $exception->getMessage());
        }
    }
}
