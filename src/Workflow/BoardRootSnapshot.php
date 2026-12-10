<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Closure;
use voku\AgentLoop\ProjectLayout;

/**
 * The board root that one read-only projection resolved, kept for that projection only (voku/agent-ui#256).
 *
 * {@see ProjectLayout::boardRoot()} walks the whole board tree, archive included, to refuse a symbolic link. The
 * coordination view's task-validity readers resolved it up to three times per pending decision, so on a board with
 * a thousand card files the walk took half of the view. A projection now builds one snapshot and hands it to those
 * readers: the walk runs once, before the first card is read.
 *
 * Only a read-only projection builds one, and only for the call that built it. A writer resolves the board root
 * itself, so its own walk runs right before it writes, and the next projection walks again. A refused board tree
 * is not kept: every read asks again and throws again.
 */
final class BoardRootSnapshot
{
    private ?string $boardRoot = null;

    /**
     * @param (Closure(): string)|null $resolver resolves the board root; defaults to {@see ProjectLayout::boardRoot()}.
     *        A test passes its own to count the walks.
     */
    public function __construct(
        private readonly string $rootPath,
        private readonly ?Closure $resolver = null,
    ) {
    }

    /** The board root of this projection, or of a fresh resolution when there is no snapshot. */
    public static function resolve(string $rootPath, ?self $snapshot): string
    {
        return $snapshot?->boardRoot() ?? (new ProjectLayout($rootPath))->boardRoot();
    }

    public function boardRoot(): string
    {
        return $this->boardRoot ??= $this->resolver === null
            ? (new ProjectLayout($this->rootPath))->boardRoot()
            : ($this->resolver)();
    }
}
