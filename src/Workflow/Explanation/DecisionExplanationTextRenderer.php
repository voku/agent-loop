<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow\Explanation;

use voku\AgentLoop\Cli\PrintedCommands;
use voku\AgentLoop\Presentation\Mermaid\MermaidDiagram;
use voku\AgentLoop\Presentation\Mermaid\NodeMermaidAsciiRenderer;
use voku\AgentLoop\Presentation\TerminalText;

/**
 * Terminal view of one decision explanation, in the same order and wording as
 * the HTML view. It needs no Node.js: a diagram is drawn only when Node.js is
 * available and the drawing fits the width; its text outline is always shown.
 * Every untrusted string is stripped of control and escape sequences.
 */
final class DecisionExplanationTextRenderer
{
    /** Drawing is a nicety: once this many seconds are spent, no new drawing starts (a running one may take its own timeout). */
    public const float DRAWING_BUDGET_SECONDS = 8.0;

    private const string ITEM = '  ';
    private const string HANG = '    ';

    private float $drawingSeconds = 0.0;

    public function __construct(private readonly ?NodeMermaidAsciiRenderer $drawer = null)
    {
    }

    public function render(string $taskId, DecisionExplanation $explanation, DecisionBinding $binding, int $width = 80, bool $snapshot = false): string
    {
        $width = max(40, min(200, $width));
        $w = ExplanationWording::for($explanation);
        // Fixed wording first: agent text appears only after the explanation's non-authoritative label.
        $out = [mb_strtoupper($w->text('eyebrow'), 'UTF-8') . ' · ' . TerminalText::line($taskId)];
        $out[] = str_repeat('=', min($width, 60));
        $out[] = '';
        array_push($out, ...$this->banner($w, $binding, $taskId, $width));
        $out[] = '';
        array_push($out, ...$this->authority($w, $binding, $width));
        $out[] = '';

        array_push($out, ...$this->rule($w->text($snapshot ? 'snapshot.label' : 'explanation.label'), $width));
        if ($binding->status === DecisionBinding::STALE) {
            array_push($out, ...TerminalText::wrap('[' . $w->text('stale.title') . ']', $width));
        }
        $title = TerminalText::line($explanation->title);
        array_push($out, ...TerminalText::wrap($title, $width));
        $out[] = str_repeat('~', min($width, TerminalText::width($title)));
        if ($explanation->summary !== null) {
            array_push($out, ...TerminalText::wrap($explanation->summary, $width));
        }
        foreach ($explanation->views() as $index => $block) {
            $out[] = '';
            array_push($out, ...$this->block($w, $explanation, $binding, $block, $explanation->diagrams[$index] ?? null, $width));
        }
        $out[] = '';
        if (!$binding->isCurrent()) {
            array_push($out, ...$this->banner($w, $binding, $taskId, $width));
            $out[] = '';
        }
        array_push($out, ...TerminalText::wrap($w->text('foot'), $width));
        // Over-wide, the digest moves below its label and splits only by width, so its lines join back to it.
        array_push($out, ...TerminalText::wrap($w->text('explanation.digest') . ': ' . $explanation->digest(), $width));

        return implode("\n", array_map(rtrim(...), $out)) . "\n";
    }

    /** @return list<string> */
    private function banner(ExplanationWording $w, DecisionBinding $binding, string $taskId, int $width): array
    {
        $mark = match ($binding->status) {
            DecisionBinding::CURRENT => '[ok]',
            DecisionBinding::STALE => '[!!]',
            default => '[??]',
        };
        $lines = TerminalText::wrap($mark . ' ' . $w->text($binding->status . '.title'), $width);
        array_push($lines, ...TerminalText::wrap($w->text('cause.' . $binding->cause) . ' ' . $w->text($binding->status . '.body'), $width, '     '));
        array_push($lines, ...TerminalText::wrap($w->text('recheck') . ' ' . PrintedCommands::own('agent-loop enter ' . TerminalText::line($taskId)), $width, '     '));

        return $lines;
    }

    /** @return list<string> */
    private function authority(ExplanationWording $w, DecisionBinding $binding, int $width): array
    {
        $lines = $this->rule($w->text('authority.label'), $width);
        $pending = $binding->pendingView();
        if ($pending === null) {
            array_push($lines, ...TerminalText::wrap($w->text('authority.none'), $width));

            return $lines;
        }
        $card = $binding->cardView();
        if ($card === null) {
            array_push($lines, ...TerminalText::wrap($w->text('authority.action') . ': ' . TerminalText::line($pending->text('action')), $width));

            return $lines;
        }
        array_push($lines, ...TerminalText::wrap(TerminalText::line($card->text('title')), $width));
        $authorizes = $card->optional('authorizes');
        if ($authorizes !== null) {
            array_push($lines, ...TerminalText::wrap($authorizes, $width));
        }
        $choices = $card->items('choices');
        if ($choices !== []) {
            $lines[] = $w->text('authority.choices') . ':';
        }
        foreach ($choices as $choice) {
            array_push($lines, ...$this->item(TerminalText::line($choice->text('label')) . ': ' . TerminalText::line($choice->text('effect')), $width));
            $command = $choice->optional('command');
            if ($command !== null) {
                // Commands stay on one line so they can be copied verbatim.
                $lines[] = self::HANG . '$ ' . TerminalText::line($command);
            }
        }

        return $lines;
    }

    /** @return list<string> */
    private function block(ExplanationWording $w, DecisionExplanation $explanation, DecisionBinding $binding, ExplanationBlock $block, ?MermaidDiagram $diagram, int $width): array
    {
        $kind = $block->kind();
        $title = $block->optional('title') ?? (in_array($kind, ['facts', 'assumptions', 'unknowns', 'alternatives'], true) ? $w->heading($kind) : null);
        $lines = [];
        if ($title !== null) {
            $title = TerminalText::line($title);
            $lines = [$title, str_repeat('-', min($width, TerminalText::width($title)))];
        }

        $body = match ($kind) {
            'text' => TerminalText::wrap($block->text('body'), $width),
            'facts', 'assumptions', 'unknowns' => $this->statements($w, $block, $width),
            'diagram' => $this->diagramBlock($w, $block, $diagram, $width),
            'alternatives' => $this->alternatives($w, $block, $width),
            'table' => $this->table($block, $width),
            'preference' => $this->preference($w, $explanation, $binding, $block, $width),
            default => [],
        };

        return [...$lines, ...$body];
    }

    /** @return list<string> */
    private function statements(ExplanationWording $w, ExplanationBlock $block, int $width): array
    {
        $lines = [];
        foreach ($block->items() as $item) {
            $tag = match (true) {
                $block->kind() === 'facts' => '[' . $item->text('basis') . '] ',
                $item->flag('blocking') => '[' . $w->text('blocking') . '] ',
                default => '',
            };
            array_push($lines, ...$this->item($tag . TerminalText::line($item->text('statement')), $width));
            array_push($lines, ...$this->evidence($w, $item, $width, self::HANG));
        }

        return $lines;
    }

    /** @return list<string> */
    private function diagramBlock(ExplanationWording $w, ExplanationBlock $block, ?MermaidDiagram $diagram, int $width): array
    {
        $lines = $diagram === null ? [] : $this->diagram($w, $diagram, $width);
        $caption = $block->optional('caption');
        if ($caption !== null) {
            array_push($lines, ...TerminalText::wrap($caption, $width));
        }

        return [...$lines, ...$this->evidence($w, $block, $width, '')];
    }

    /** @return list<string> */
    private function alternatives(ExplanationWording $w, ExplanationBlock $block, int $width): array
    {
        $lines = [];
        foreach ($block->items() as $item) {
            array_push($lines, ...TerminalText::wrap('* ' . TerminalText::line($item->text('label')) . ' (' . $item->text('id') . ')', $width, '', self::ITEM));
            array_push($lines, ...TerminalText::wrap($item->text('summary'), $width, self::ITEM));
            foreach ($item->strings('consequences') as $consequence) {
                array_push($lines, ...TerminalText::wrap('- ' . TerminalText::line($consequence), $width, self::HANG, self::HANG . self::ITEM));
            }
            array_push($lines, ...$this->evidence($w, $item, $width, self::ITEM));
        }

        return $lines;
    }

    /** @return list<string> */
    private function table(ExplanationBlock $block, int $width): array
    {
        $lines = [];
        foreach (ExplanationTable::of($block)->stacked() as $row) {
            array_push($lines, ...$this->item(TerminalText::line(array_shift($row)), $width));
            foreach ($row as $cell) {
                array_push($lines, ...TerminalText::wrap(TerminalText::line($cell), $width, self::HANG, self::HANG . '  '));
            }
        }

        return $lines;
    }

    /** @return list<string> */
    private function preference(ExplanationWording $w, DecisionExplanation $explanation, DecisionBinding $binding, ExplanationBlock $block, int $width): array
    {
        if (!$binding->isCurrent()) {
            return TerminalText::wrap($w->text('preference.withheld'), $width);
        }

        return [
            ...TerminalText::wrap($w->text('preference.label'), $width),
            ...TerminalText::wrap('> ' . $explanation->alternativeLabel($block->text('alternative')), $width, '', self::ITEM),
            ...TerminalText::wrap($block->text('reason'), $width, self::ITEM),
            ...$this->evidence($w, $block, $width, self::ITEM),
        ];
    }

    /** @return list<string> */
    private function diagram(ExplanationWording $w, MermaidDiagram $diagram, int $width): array
    {
        if (!$diagram->isValid()) {
            $lines = TerminalText::wrap($w->text('diagram.rejected'), $width);
            foreach ($diagram->errorMessages() as $message) {
                array_push($lines, ...$this->item($message, $width));
            }
            $lines[] = $w->text('diagram.source') . ':';
            foreach (explode("\n", TerminalText::sanitize($diagram->source)) as $line) {
                array_push($lines, ...$this->sourceLine($line, $width));
            }

            return $lines;
        }

        $lines = $this->drawing($w, $diagram, $width);
        $lines[] = $w->text('diagram.text') . ':';
        foreach ($diagram->outline as $line) {
            array_push($lines, ...TerminalText::wrap($line, $width, self::ITEM, self::HANG));
        }

        return $lines;
    }

    /** @return list<string> the Unicode drawing, or one line saying why there is none */
    private function drawing(ExplanationWording $w, MermaidDiagram $diagram, int $width): array
    {
        if ($this->drawer === null) {
            return [];
        }
        if ($this->drawingSeconds >= self::DRAWING_BUDGET_SECONDS) {
            return $this->notDrawn($w, sprintf($w->text('diagram.budget'), self::DRAWING_BUDGET_SECONDS), $width);
        }
        $started = microtime(true);
        $drawn = $this->drawer->render($diagram);
        $this->drawingSeconds += microtime(true) - $started;
        if ($drawn['text'] === null) {
            return $this->notDrawn($w, $drawn['reason'] ?? '', $width);
        }
        if (TerminalText::width($drawn['text']) > $width) {
            return $this->notDrawn($w, sprintf($w->text('diagram.toowide'), $width), $width);
        }

        return [...explode("\n", $drawn['text']), ''];
    }

    /** @return list<string> */
    private function notDrawn(ExplanationWording $w, string $reason, int $width): array
    {
        return TerminalText::wrap('(' . $w->text('diagram.notdrawn') . ': ' . TerminalText::line($reason) . ')', $width);
    }

    /** @return list<string> */
    private function evidence(ExplanationWording $w, ExplanationBlock $block, int $width, string $indent): array
    {
        $evidence = $block->strings('evidence');
        if ($evidence === []) {
            return [];
        }

        return TerminalText::wrap($w->text('evidence') . ': ' . implode(', ', array_map(TerminalText::line(...), $evidence)), $width, $indent);
    }

    /** @return list<string> one "- " list item with a hanging indent */
    private function item(string $text, int $width): array
    {
        return TerminalText::wrap('- ' . $text, $width, self::ITEM, self::HANG);
    }

    /** @return list<string> a source line as written; only an over-wide one is wrapped, keeping its indent */
    private function sourceLine(string $line, int $width): array
    {
        if (TerminalText::width(self::ITEM . $line) <= $width) {
            return [self::ITEM . $line];
        }
        $indent = self::ITEM . str_repeat(' ', strlen($line) - strlen(ltrim($line, ' ')));
        // A deep indent is capped so the hanging lines keep the 10 columns TerminalText::wrap needs for text.
        $indent = substr($indent, 0, $width - 10 - strlen(self::ITEM));

        return TerminalText::wrap(ltrim($line, ' '), $width, $indent, $indent . self::ITEM);
    }

    /** @return list<string> */
    private function rule(string $label, int $width): array
    {
        $rule = '-- ' . $label . ' ';
        $fill = $width - TerminalText::width($rule);

        return $fill > 0 ? [$rule . str_repeat('-', min($fill, 20))] : TerminalText::wrap('-- ' . $label, $width, '', '   ');
    }
}
