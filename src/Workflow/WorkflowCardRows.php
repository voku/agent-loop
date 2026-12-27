<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use voku\AgentLoop\Presentation\MessageCatalog;

/**
 * The rows of a card in one language, wrapped at the common width. The rows after the first of a line are indented by
 * four columns more, so wrapped text never starts where the card starts its own rows.
 */
final class WorkflowCardRows
{
    private const string HANG = '    ';

    /** @var list<string> */
    private array $lines = [];

    public function __construct(private readonly MessageCatalog $catalog)
    {
    }

    /** @param int|null $limit the most rows the line may take; the mark of a cut names the characters left out */
    public function add(string $line, ?int $limit = null): void
    {
        $indent = substr($line, 0, strspn($line, ' '));
        array_push($this->lines, ...WorkflowTextRows::wrap(
            $indent . WorkflowTextRows::clean($line),
            $limit !== null,
            $limit,
            fn (int $hidden): string => ' ' . sprintf($this->text('… (+%d characters)'), $hidden),
            hang: self::HANG,
        ));
    }

    public function text(string $english): string
    {
        return $this->catalog->text($english);
    }

    /** @return list<string> */
    public function lines(): array
    {
        return $this->lines;
    }
}
