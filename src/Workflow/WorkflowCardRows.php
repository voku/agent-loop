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

    /** @var list<array{indent: int, text: string}> */
    private array $entries = [];

    public function __construct(private readonly MessageCatalog $catalog)
    {
    }

    /** @param int|null $limit the most rows the line may take; the mark of a cut names the characters left out */
    public function add(string $line, ?int $limit = null): void
    {
        $indent = substr($line, 0, strspn($line, ' '));
        $text = WorkflowTextRows::clean($line);
        $more = fn (int $hidden): string => ' ' . sprintf($this->text('… (+%d characters)'), $hidden);
        array_push($this->lines, ...WorkflowTextRows::wrap($indent . $text, $limit !== null, $limit, $more, hang: self::HANG));
        $kept = $limit === null ? $text : mb_strimwidth($text, 0, $limit * WorkflowTextRows::WIDTH, '', 'UTF-8');
        $hidden = mb_strlen($text) - mb_strlen($kept);
        $this->entries[] = ['indent' => strlen($indent), 'text' => $kept . ($hidden === 0 ? '' : $more($hidden))];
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

    /**
     * The same rows before they are wrapped, for a page that wraps by itself. A cut leaves about as much as in lines().
     *
     * @return list<array{indent: int, text: string}>
     */
    public function entries(): array
    {
        return $this->entries;
    }
}
