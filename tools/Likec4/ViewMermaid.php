<?php

declare(strict_types=1);

namespace voku\AgentLoop\Likec4;

use RuntimeException;
use voku\AgentLoop\Presentation\Mermaid\MermaidSubsetValidator;

/**
 * Turns one view of a LikeC4 model into Mermaid that MermaidSubsetValidator accepts.
 *
 * `likec4 gen mermaid` writes front matter, `@{}` shapes, backtick labels and
 * style statements, all of which the validator refuses, and it flattens a
 * dynamic view into an unordered flowchart. The structured export keeps what
 * the diagram needs: `likec4 export json --skip-layout` lists a view's nodes,
 * its edges, and for a dynamic view the ordered steps with their flow-control
 * blocks. This class reads that export, draws an element view as a flowchart
 * and a dynamic view as a sequence diagram, and then runs the real validator.
 * The validator is never relaxed; a view this class cannot draw faithfully is
 * refused with the reason instead of being approximated.
 *
 * It reads the export only. It does not parse LikeC4 source, and it does not
 * decide whether the model is true: the repositories remain the evidence.
 */
final readonly class ViewMermaid
{
    /** Flow-control blocks a sequence diagram can express in the accepted subset. */
    private const array LOOP_BLOCKS = ['loop' => 'loop', 'opt' => 'opt'];

    public function __construct(private MermaidSubsetValidator $validator = new MermaidSubsetValidator())
    {
    }

    /**
     * @param array<mixed> $export decoded `likec4 export json --skip-layout` document
     *
     * @throws RuntimeException when the view is missing, cannot be drawn faithfully, or fails validation
     */
    public function render(array $export, string $viewId): string
    {
        $views = $export['views'] ?? null;
        $view = is_array($views) ? ($views[$viewId] ?? null) : null;
        if (!is_array($view)) {
            throw new RuntimeException(sprintf(
                'View "%s" is not in the export. Available views: %s.',
                $viewId,
                is_array($views) ? implode(', ', array_map('strval', array_keys($views))) : 'none',
            ));
        }

        $source = match ($view['_type'] ?? null) {
            'element' => $this->flowchart($view),
            'dynamic' => $this->sequence($view),
            default => throw new RuntimeException(sprintf(
                'View "%s" is a %s view; only element and dynamic views can be drawn.',
                $viewId,
                is_string($view['_type'] ?? null) ? $view['_type'] : 'unknown',
            )),
        };

        $diagram = $this->validator->validate($source);
        if (!$diagram->isValid()) {
            throw new RuntimeException(sprintf(
                'View "%s" does not fit the Mermaid subset: %s',
                $viewId,
                implode('; ', $diagram->errorMessages()),
            ));
        }

        return $source;
    }

    /**
     * @param array<mixed> $view
     */
    private function flowchart(array $view): string
    {
        $ids = [];
        $lines = ['flowchart TB'];
        foreach ($this->records($view, 'nodes') as $node) {
            $key = $this->text($node, 'id');
            if (($node['parent'] ?? null) !== null) {
                throw new RuntimeException(sprintf(
                    'Element "%s" is nested inside another element. Include leaf elements only: the accepted subset has no faithful groups.',
                    $key,
                ));
            }
            $ids[$key] = $this->identifier($key, $ids);
            $lines[] = sprintf('  %s[%s]', $ids[$key], $this->label($this->text($node, 'title'), $key));
        }

        foreach ($this->records($view, 'edges') as $edge) {
            $from = $ids[$this->text($edge, 'source')] ?? null;
            $to = $ids[$this->text($edge, 'target')] ?? null;
            if ($from === null || $to === null) {
                throw new RuntimeException('A relationship points at an element that is not in the view.');
            }
            $label = $this->label($this->optional($edge, 'label'), '');
            $lines[] = $label === '' ? sprintf('  %s --> %s', $from, $to) : sprintf('  %s -->|%s| %s', $from, $label, $to);
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param array<mixed> $view
     */
    private function sequence(array $view): string
    {
        $steps = [];
        foreach ($this->records($view, 'edges') as $edge) {
            $steps[$this->text($edge, 'id')] = $edge;
        }
        $titles = [];
        foreach ($this->records($view, 'nodes') as $node) {
            $titles[$this->text($node, 'id')] = $this->text($node, 'title');
        }

        $flow = $view['flow'] ?? array_keys($steps);
        if (!is_array($flow)) {
            throw new RuntimeException('The dynamic view has no readable step order.');
        }

        $participants = [];
        $body = [];
        $this->items($flow, $steps, $titles, $participants, $body, 1);

        $lines = ['sequenceDiagram'];
        foreach ($participants as $key => $id) {
            $lines[] = sprintf('  participant %s as %s', $id, $this->label($titles[$key] ?? $key, $key));
        }

        return implode("\n", [...$lines, ...$body]) . "\n";
    }

    /**
     * @param array<mixed>                       $items
     * @param array<string, array<mixed>>        $steps
     * @param array<string, string>              $titles
     * @param array<string, string>              $participants
     * @param list<string>                       $body
     */
    private function items(array $items, array $steps, array $titles, array &$participants, array &$body, int $depth): void
    {
        $indent = str_repeat('  ', $depth);
        foreach ($items as $item) {
            if (is_string($item)) {
                $this->message($item, $steps, $participants, $body, $indent);
                continue;
            }
            if (!is_array($item)) {
                throw new RuntimeException('The dynamic view has an unreadable step.');
            }

            $type = $this->text($item, '_type');
            $children = $this->children($item);
            if ($type === 'par') {
                foreach ($children as $position => $child) {
                    $body[] = $indent . ($position === 0 ? 'par' : 'and');
                    $this->items([$child], $steps, $titles, $participants, $body, $depth + 1);
                }
                $body[] = $indent . 'end';
            } elseif ($type === 'alt') {
                foreach ($children as $position => $branch) {
                    if (!is_array($branch)) {
                        throw new RuntimeException('An alt block has an unreadable branch.');
                    }
                    $title = $this->label($this->optional($branch, 'title'), '');
                    $body[] = $indent . trim(($position === 0 ? 'alt ' : 'else ') . $title);
                    $this->items($this->children($branch), $steps, $titles, $participants, $body, $depth + 1);
                }
                $body[] = $indent . 'end';
            } elseif (isset(self::LOOP_BLOCKS[$type])) {
                $body[] = $indent . trim(self::LOOP_BLOCKS[$type] . ' ' . $this->label($this->optional($item, 'title'), ''));
                $this->items($children, $steps, $titles, $participants, $body, $depth + 1);
                $body[] = $indent . 'end';
            } else {
                throw new RuntimeException(sprintf(
                    'A "%s" block cannot be drawn in the accepted sequence subset. Rewrite the view without it or draw the diagram by hand.',
                    $type,
                ));
            }
        }
    }

    /**
     * @param array<string, array<mixed>> $steps
     * @param array<string, string>       $participants
     * @param list<string>                $body
     */
    private function message(string $stepId, array $steps, array &$participants, array &$body, string $indent): void
    {
        $step = $steps[$stepId] ?? null;
        if ($step === null) {
            throw new RuntimeException(sprintf('Step "%s" is listed in the flow but has no edge.', $stepId));
        }

        $ends = [];
        foreach (['source', 'target'] as $end) {
            $key = $this->text($step, $end);
            if (!isset($participants[$key])) {
                $participants[$key] = $this->identifier($key, $participants);
            }
            $ends[$end] = $participants[$key];
        }

        $body[] = sprintf(
            '%s%s%s%s: %s',
            $indent,
            $ends['source'],
            ($step['dir'] ?? null) === 'back' ? '-->>' : '->>',
            $ends['target'],
            $this->label($this->optional($step, 'label'), ''),
        );
    }

    /**
     * @param array<mixed> $block
     *
     * @return list<mixed>
     */
    private function children(array $block): array
    {
        $children = $block['flow'] ?? [];
        if (!is_array($children)) {
            throw new RuntimeException('A flow-control block has no readable steps.');
        }

        return array_values($children);
    }

    /**
     * @param array<mixed> $source
     *
     * @return list<array<mixed>>
     */
    private function records(array $source, string $key): array
    {
        $records = $source[$key] ?? [];
        if (!is_array($records)) {
            throw new RuntimeException(sprintf('The view has no readable "%s".', $key));
        }

        $list = [];
        foreach ($records as $record) {
            if (!is_array($record)) {
                throw new RuntimeException(sprintf('The view has an unreadable entry in "%s".', $key));
            }
            $list[] = $record;
        }

        return $list;
    }

    /**
     * @param array<mixed> $source
     */
    private function text(array $source, string $key): string
    {
        $value = $source[$key] ?? null;
        if (!is_string($value) || $value === '') {
            throw new RuntimeException(sprintf('The export is missing "%s".', $key));
        }

        return $value;
    }

    /**
     * @param array<mixed> $source
     */
    private function optional(array $source, string $key): string
    {
        $value = $source[$key] ?? '';

        return is_string($value) ? $value : '';
    }

    /**
     * A stable Mermaid identifier. The prefix keeps an element named like a
     * Mermaid keyword (`loop`, `end`) from being read as one.
     *
     * @param array<string, string> $taken
     */
    private function identifier(string $key, array $taken): string
    {
        $id = 'n_' . preg_replace('/[^A-Za-z0-9_]/', '_', $key);
        if (in_array($id, $taken, true)) {
            throw new RuntimeException(sprintf('Element "%s" maps to the same Mermaid identifier as another element.', $key));
        }

        return $id;
    }

    /**
     * Plain text only: the validator refuses markup in labels, so punctuation
     * outside a small safe set becomes a space. Labels are capped at the
     * validator's limit.
     */
    private function label(string $raw, string $fallback): string
    {
        $text = preg_replace('/[^\p{L}\p{N} ,.\/_-]+/u', ' ', $raw) ?? '';
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        $text = trim(mb_substr($text, 0, MermaidSubsetValidator::MAX_LABEL, 'UTF-8'));

        return $text === '' ? $fallback : $text;
    }
}
