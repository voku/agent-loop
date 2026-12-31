<?php

declare(strict_types=1);

namespace voku\AgentLoop\Presentation\Mermaid;

/**
 * Accepts only the Mermaid constructs the vendored renderer draws faithfully.
 *
 * The renderer (beautiful-mermaid) and terminal Mermaid tools silently draw
 * wrong pictures for syntax they do not understand: style/click lines become
 * nodes, invalid edges vanish, autonumber is dropped. A wrong picture of a
 * decision is worse than none, so everything outside this allowlist is
 * rejected with a line-numbered reason and shown as source instead.
 *
 * Every accepted construct was checked against the renderer's SVG and ASCII
 * output (#1491). Statements must be one per line, arrows need surrounding
 * spaces, and labels are short plain text.
 */
final class MermaidSubsetValidator
{
    public const int MAX_BYTES = 4096;
    public const int MAX_LINES = 150;
    public const int MAX_NODES = 60;
    public const int MAX_EDGES = 120;
    public const int MAX_LABEL = 80;
    public const int MAX_CATEGORIES = 24;
    public const int MAX_SERIES = 4;

    private const string ID = '[A-Za-z_][A-Za-z0-9_]*';
    private const array RESERVED_IDS = ['end', 'subgraph', 'graph', 'flowchart', 'style', 'class', 'classDef', 'click', 'default', 'direction', 'linkStyle'];
    private const array FLOW_SHAPES = [
        ['([', '])'], ['[(', ')]'], ['((', '))'], ['[', ']'], ['(', ')'], ['{', '}'],
    ];
    /** Outline notation per arrow: [unlabelled, labelled prefix, labelled suffix]. */
    private const array FLOW_ARROWS = [
        '-->' => ['-->', '--', '-->'],
        '---' => ['---', '--', '--'],
        '-.->' => ['-.->', '-.', '.->'],
        '==>' => ['==>', '==', '==>'],
    ];

    /** @var list<array{line: int, reason: string}> */
    private array $errors = [];

    private ?string $terminalCaveat = null;

    public function validate(string $source): MermaidDiagram
    {
        $this->errors = [];
        $source = str_replace(["\r\n", "\r"], "\n", $source);

        if (strlen($source) > self::MAX_BYTES) {
            return $this->result(null, $source, [], 0, 'diagram source is larger than ' . self::MAX_BYTES . ' bytes');
        }
        if (!mb_check_encoding($source, 'UTF-8')) {
            return $this->result(null, $source, [], 0, 'diagram source is not valid UTF-8');
        }
        if (preg_match('/[\x{0000}-\x{0008}\x{000B}-\x{001F}\x{007F}-\x{009F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $source) === 1) {
            return $this->result(null, $source, [], 0, 'diagram source contains control or bidirectional-override characters');
        }

        /** @var list<array{int, string}> $lines line number => trimmed statement */
        $lines = [];
        foreach (explode("\n", $source) as $index => $raw) {
            $line = trim(str_replace("\t", ' ', $raw));
            if ($line === '') {
                continue;
            }
            if (str_starts_with($line, '%%{')) {
                $this->error($index + 1, 'init directives (%%{...}%%) are not allowed');
                continue;
            }
            if (str_starts_with($line, '%%')) {
                continue;
            }
            $lines[] = [$index + 1, $line];
        }
        if (count($lines) > self::MAX_LINES) {
            return $this->result(null, $source, [], 0, 'diagram has more than ' . self::MAX_LINES . ' statements');
        }
        if ($lines === []) {
            return $this->result(null, $source, [], 0, 'diagram is empty');
        }

        [$headerLine, $header] = array_shift($lines);
        // A rejected line is reported once, by its construct, and not parsed again.
        $body = array_values(array_filter(
            $lines,
            fn (array $entry): bool => !$this->rejectUnsupportedConstructs($entry[0], $entry[1]),
        ));
        if (preg_match('/^(flowchart|graph)\s+(TD|TB|BT|LR|RL)$/', $header) === 1) {
            [$outline, $nodes] = $this->flowchart($body);

            return $this->result(MermaidDiagram::FLOWCHART, $source, $outline, $nodes);
        }
        if ($header === 'stateDiagram-v2') {
            [$outline, $nodes] = $this->state($body);

            return $this->result(MermaidDiagram::STATE, $source, $outline, $nodes);
        }
        if ($header === 'sequenceDiagram') {
            [$outline, $nodes] = $this->sequence($body);

            return $this->result(MermaidDiagram::SEQUENCE, $source, $outline, $nodes);
        }
        if ($header === 'xychart-beta') {
            [$outline, $nodes] = $this->xychart($body);

            return $this->result(MermaidDiagram::XYCHART, $source, $outline, $nodes);
        }

        $this->error($headerLine, 'unsupported diagram header "' . self::excerpt($header) . '"; supported: flowchart/graph with a direction (TD, TB, BT, LR, RL), stateDiagram-v2, sequenceDiagram, xychart-beta');

        return $this->result(null, $source, [], 0);
    }

    private function rejectUnsupportedConstructs(int $number, string $line): bool
    {
        $before = count($this->errors);
        if (preg_match('/^(click|style|classDef|class|linkStyle|callback|href|accTitle|accDescr)\b/', $line, $match) === 1) {
            $this->error($number, '"' . $match[1] . '" statements are not rendered and are not allowed');
        }
        if (str_contains($line, '@{')) {
            $this->error($number, '@{...} shape syntax is not rendered faithfully; use [label], (label), {label}, ([label]), [(label)] or ((label))');
        }
        if (str_contains($line, ':::')) {
            $this->error($number, 'class shorthand ":::" is not allowed');
        }
        if (str_contains($line, '`')) {
            $this->error($number, 'markdown labels (backticks) are not allowed; use plain text');
        }
        if (str_contains($line, ';')) {
            $this->error($number, '";" is not allowed; write one statement per line');
        }
        if (preg_match('/<\/?[A-Za-z!]/', $line) === 1 || str_contains($line, '<<')) {
            $this->error($number, 'HTML or annotation markup ("<...>") is not allowed in diagrams');
        }

        return count($this->errors) > $before;
    }

    /**
     * @param list<array{int, string}> $body
     * @return array{list<string>, int}
     */
    private function flowchart(array $body): array
    {
        /** @var array<string, string> $labels */
        $labels = [];
        /** @var list<array{string, string, string, ?string}> $edges from, arrow, to, label */
        $edges = [];
        /** @var list<string> $groups group titles */
        $groups = [];
        /** @var array<int, list<string>> $members node ids per group */
        $members = [];
        /** @var list<int> $groupStack */
        $groupStack = [];
        $mentioned = [];

        foreach ($body as [$number, $line]) {
            if (preg_match('/^subgraph\s+(' . self::ID . ')(?:\s*\[(.*)\])?$/', $line, $match) === 1) {
                $title = isset($match[2]) ? $this->label($number, $match[2], true) : $match[1];
                $groups[] = $title ?? $match[1];
                $groupStack[] = array_key_last($groups);
                $members[array_key_last($groups)] = [];
                continue;
            }
            if ($line === 'end') {
                if (array_pop($groupStack) === null) {
                    $this->error($number, '"end" without an open subgraph');
                }
                continue;
            }
            if (preg_match('/^direction\s+(TD|TB|BT|LR|RL)$/', $line) === 1) {
                if ($groupStack === []) {
                    $this->error($number, '"direction" is only allowed inside a subgraph; set the direction in the header');
                }
                continue;
            }

            $nodes = $this->flowStatement($number, $line, $labels, $edges);
            foreach ($nodes as $id) {
                if (!isset($mentioned[$id])) {
                    $mentioned[$id] = true;
                    $current = end($groupStack);
                    if ($current !== false) {
                        $members[$current][] = $id;
                    }
                }
            }
        }
        if ($groupStack !== []) {
            $this->error(0, 'a subgraph is not closed with "end"');
        }
        foreach ($groups as $index => $title) {
            if (($members[$index] ?? []) === []) {
                // The renderer drops a group whose nodes were first used elsewhere; Mermaid would move them in.
                $this->error(0, 'group "' . $title . '" has no node of its own; a node belongs to the group where it is first used, so declare it there');
            }
        }

        $this->bound(count($labels), self::MAX_NODES, 'nodes');
        $this->bound(count($edges), self::MAX_EDGES, 'edges');

        $name = static fn (string $id): string => $labels[$id] ?? $id;
        $outline = [];
        $connected = [];
        foreach ($edges as [$from, $arrow, $to, $label]) {
            $connected[$from] = $connected[$to] = true;
            [$plain, $prefix, $suffix] = self::FLOW_ARROWS[$arrow];
            $link = $label === null ? $plain : $prefix . ' ' . $label . ' ' . $suffix;
            $outline[] = $name($from) . ' ' . $link . ' ' . $name($to);
        }
        foreach (array_keys($labels) as $id) {
            if (!isset($connected[$id])) {
                $outline[] = $name($id) . ' (no connections)';
            }
        }
        foreach ($groups as $index => $title) {
            $ids = $members[$index] ?? [];
            $outline[] = 'Group "' . $title . '": ' . implode(', ', array_map($name, $ids));
        }

        $this->terminalCaveat = $groups === [] ? null : 'groups (subgraphs) are not drawn faithfully in a terminal';

        return [$outline, count($labels)];
    }

    /**
     * @param array<string, string> $labels
     * @param list<array{string, string, string, ?string}> $edges
     * @return list<string> node ids in this statement
     */
    private function flowStatement(int $number, string $line, array &$labels, array &$edges): array
    {
        $offset = 0;
        $ids = [];
        $node = $this->flowNode($number, $line, $offset, $labels);
        if ($node === null) {
            $this->error($number, 'cannot read a node at "' . self::excerpt($line) . '"; expected id, id[label], id(label) or another supported shape');

            return [];
        }
        $ids[] = $node;

        while ($offset < strlen($line)) {
            $rest = substr($line, $offset);
            if (preg_match('/^\s+(-\.->|-->|---|==>)(?:\|([^|]*)\|)?\s+/', $rest, $match) !== 1) {
                $this->error($number, 'cannot read an edge at "' . self::excerpt($rest) . '"; use " --> ", " --- ", " -.-> " or " ==> " with spaces, and an optional |label| directly after the arrow');

                return $ids;
            }
            $offset += strlen($match[0]);
            $edgeLabel = isset($match[2]) ? $this->label($number, $match[2], false) : null;
            $target = $this->flowNode($number, $line, $offset, $labels);
            if ($target === null) {
                $this->error($number, 'edge has no valid target node at "' . self::excerpt(substr($line, $offset)) . '"');

                return $ids;
            }
            $edges[] = [$ids[count($ids) - 1], $match[1], $target, $edgeLabel];
            $ids[] = $target;
        }

        return $ids;
    }

    /** @param array<string, string> $labels */
    private function flowNode(int $number, string $line, int &$offset, array &$labels): ?string
    {
        $rest = substr($line, $offset);
        if (preg_match('/^(' . self::ID . ')/', $rest, $match) !== 1) {
            return null;
        }
        $id = $match[1];
        if (in_array($id, self::RESERVED_IDS, true)) {
            $this->error($number, 'node id "' . $id . '" is a Mermaid keyword; choose another id');
        }
        $position = strlen($id);
        $label = null;
        foreach (self::FLOW_SHAPES as [$open, $close]) {
            if (substr($rest, $position, strlen($open)) !== $open) {
                continue;
            }
            $end = strpos($rest, $close, $position + strlen($open));
            if ($end === false) {
                $this->error($number, 'node "' . $id . '" opens "' . $open . '" without a matching "' . $close . '"');

                return null;
            }
            $label = $this->label($number, substr($rest, $position + strlen($open), $end - $position - strlen($open)), true);
            $position = $end + strlen($close);
            break;
        }
        if (isset($rest[$position]) && !ctype_space($rest[$position])) {
            $this->error($number, 'unexpected text after node "' . $id . '": "' . self::excerpt(substr($rest, $position)) . '"');

            return null;
        }
        if ($label !== null) {
            if (isset($labels[$id]) && $labels[$id] !== $label && $labels[$id] !== $id) {
                $this->error($number, 'node "' . $id . '" is labelled twice with different text');
            }
            $labels[$id] = $label;
        } elseif (!isset($labels[$id])) {
            $labels[$id] = $id;
        }
        $offset += $position;

        return $id;
    }

    /**
     * @param list<array{int, string}> $body
     * @return array{list<string>, int}
     */
    private function state(array $body): array
    {
        $names = [];
        $states = [];
        /** @var list<array{string, string, ?string}> $transitions */
        $transitions = [];
        foreach ($body as [$number, $line]) {
            if (preg_match('/^direction\s+(TB|BT|LR|RL)$/', $line) === 1) {
                continue;
            }
            if (preg_match('/^state\s+"([^"]*)"\s+as\s+(' . self::ID . ')$/', $line, $match) === 1) {
                $label = $this->label($number, $match[1], false);
                $names[$match[2]] = $label ?? $match[2];
                $states[$match[2]] = true;
                continue;
            }
            $state = '(\[\*\]|' . self::ID . ')';
            if (preg_match('/^' . $state . '\s+-->\s+' . $state . '(?:\s*:\s*(.*))?$/', $line, $match) === 1) {
                $label = isset($match[3]) ? $this->label($number, $match[3], false) : null;
                foreach ([$match[1], $match[2]] as $id) {
                    if ($id !== '[*]') {
                        $states[$id] = true;
                    }
                }
                $transitions[] = [$match[1], $match[2], $label];
                continue;
            }
            if (str_contains($line, '{') || str_starts_with($line, 'note')) {
                $this->error($number, 'composite states and notes are not supported; draw flat states');
                continue;
            }
            $this->error($number, 'cannot read "' . self::excerpt($line) . '"; expected "a --> b", "a --> b: label", "[*] --> a" or state "Label" as id');
        }
        $this->bound(count($states), self::MAX_NODES, 'states');
        $this->bound(count($transitions), self::MAX_EDGES, 'transitions');

        // Mermaid applies a "state ... as" label wherever it is declared, so name states after reading every line.
        $outline = [];
        foreach ($transitions as [$from, $to, $label]) {
            $outline[] = ($from === '[*]' ? '(start)' : ($names[$from] ?? $from))
                . ' -> ' . ($to === '[*]' ? '(end)' : ($names[$to] ?? $to))
                . ($label === null ? '' : ': ' . $label);
        }

        return [$outline, count($states)];
    }

    /**
     * @param list<array{int, string}> $body
     * @return array{list<string>, int}
     */
    private function sequence(array $body): array
    {
        $names = [];
        $outline = [];
        $stack = [];
        $messages = 0;
        $indent = static fn (array $stack): string => str_repeat('  ', count($stack));
        foreach ($body as [$number, $line]) {
            if (preg_match('/^(participant|actor)\s+(' . self::ID . ')(?:\s+as\s+(.+))?$/', $line, $match) === 1) {
                $names[$match[2]] = isset($match[3]) ? ($this->label($number, $match[3], false) ?? $match[2]) : $match[2];
                continue;
            }
            if (preg_match('/^(' . self::ID . ')\s*(-->>|->>)\s*(' . self::ID . ')\s*:\s*(.+)$/', $line, $match) === 1) {
                $names[$match[1]] ??= $match[1];
                $names[$match[3]] ??= $match[3];
                $text = $this->label($number, $match[4], false);
                ++$messages;
                $outline[] = $indent($stack) . $messages . '. ' . $names[$match[1]] . ($match[2] === '->>' ? ' -> ' : ' --> ') . $names[$match[3]] . ': ' . $text . ($match[2] === '-->>' ? ' (reply)' : '');
                continue;
            }
            if (preg_match('/^Note\s+(over|left of|right of)\s+(' . self::ID . ')(?:\s*,\s*(' . self::ID . '))?\s*:\s*(.+)$/', $line, $match) === 1) {
                $who = [$match[2]];
                if ($match[3] !== '') {
                    $who[] = $match[3];
                }
                $text = $this->label($number, $match[4], false);
                $outline[] = $indent($stack) . 'Note ' . $match[1] . ' ' . implode(', ', array_map(static fn (string $id): string => $names[$id] ?? $id, $who)) . ': ' . $text;
                continue;
            }
            if (preg_match('/^(loop|alt|opt|par)(?:\s+(.+))?$/', $line, $match) === 1) {
                $text = isset($match[2]) ? $this->label($number, $match[2], false) : null;
                $outline[] = $indent($stack) . $match[1] . ($text === null ? '' : ' ' . $text) . ':';
                $stack[] = $match[1];
                continue;
            }
            if (preg_match('/^(else|and)(?:\s+(.+))?$/', $line, $match) === 1) {
                $open = end($stack);
                if (($match[1] === 'else' && $open !== 'alt') || ($match[1] === 'and' && $open !== 'par')) {
                    $this->error($number, '"' . $match[1] . '" is only allowed inside ' . ($match[1] === 'else' ? '"alt"' : '"par"'));
                    continue;
                }
                $text = isset($match[2]) ? $this->label($number, $match[2], false) : null;
                $outline[] = str_repeat('  ', count($stack) - 1) . $match[1] . ($text === null ? '' : ' ' . $text) . ':';
                continue;
            }
            if ($line === 'end') {
                if (array_pop($stack) === null) {
                    $this->error($number, '"end" without an open block');
                }
                continue;
            }
            if (preg_match('/^(autonumber|activate|deactivate|rect|box|critical|break|create|destroy|links?|properties|details)\b/', $line, $match) === 1) {
                $this->error($number, '"' . $match[1] . '" is not rendered faithfully and is not allowed');
                continue;
            }
            $this->error($number, 'cannot read "' . self::excerpt($line) . '"; expected participant/actor, "A ->> B: text", "A -->> B: text", Note, loop/alt/else/opt/par/and/end');
        }
        if ($stack !== []) {
            $this->error(0, 'a "' . end($stack) . '" block is not closed with "end"');
        }
        $this->bound(count($names), self::MAX_NODES, 'participants');
        $this->bound($messages, self::MAX_EDGES, 'messages');

        $cast = [];
        foreach ($names as $id => $name) {
            $cast[] = $name === $id ? $id : $name . ' (' . $id . ')';
        }
        array_unshift($outline, 'Participants: ' . implode(', ', $cast));

        return [$outline, count($names)];
    }

    /**
     * @param list<array{int, string}> $body
     * @return array{list<string>, int}
     */
    private function xychart(array $body): array
    {
        $title = null;
        $categories = null;
        $range = null;
        $axisLabel = null;
        /** @var list<array{string, list<float>, int}> $series */
        $series = [];
        foreach ($body as [$number, $line]) {
            if (preg_match('/^title\s+"([^"]*)"$/', $line, $match) === 1) {
                $title = $this->label($number, $match[1], false);
                continue;
            }
            if (preg_match('/^x-axis(?:\s+"([^"]*)")?\s+\[(.*)\]$/', $line, $match) === 1) {
                $categories = [];
                foreach (explode(',', $match[2]) as $item) {
                    $item = trim($item);
                    $categories[] = $this->label($number, $item, false) ?? $item;
                }
                if (count($categories) > self::MAX_CATEGORIES) {
                    $this->error($number, 'more than ' . self::MAX_CATEGORIES . ' x-axis categories');
                }
                continue;
            }
            if (preg_match('/^y-axis(?:\s+"([^"]*)")?\s+(-?\d+(?:\.\d+)?)\s+-->\s+(-?\d+(?:\.\d+)?)$/', $line, $match) === 1) {
                $axisLabel = $match[1] === '' ? null : $this->label($number, $match[1], false);
                $range = [(float) $match[2], (float) $match[3]];
                if ($range[0] >= $range[1]) {
                    $this->error($number, 'y-axis minimum must be lower than its maximum');
                }
                continue;
            }
            if (preg_match('/^(bar|line)\s+\[(.*)\]$/', $line, $match) === 1) {
                $values = [];
                foreach (explode(',', $match[2]) as $value) {
                    if (preg_match('/^\s*-?\d+(?:\.\d+)?\s*$/', $value) !== 1) {
                        $this->error($number, 'series values must be numbers');
                        continue 2;
                    }
                    $values[] = (float) $value;
                }
                $series[] = [$match[1], $values, $number];
                continue;
            }
            if (str_starts_with($line, 'y-axis')) {
                $this->error($number, 'y-axis needs an explicit range ("y-axis \"label\" 0 --> 100"): without it the axis starts at the smallest value and bars look misleadingly small');
                continue;
            }
            $this->error($number, 'cannot read "' . self::excerpt($line) . '"; expected title "...", x-axis [a, b], y-axis "label" min --> max, bar [..] or line [..] (horizontal charts are not supported)');
        }

        if ($categories === null) {
            $this->error(0, 'xychart needs "x-axis [category, ...]"');
        }
        if ($range === null) {
            $this->error(0, 'xychart needs an explicit "y-axis min --> max" range');
        }
        if ($series === [] || count($series) > self::MAX_SERIES) {
            $this->error(0, 'xychart needs 1 to ' . self::MAX_SERIES . ' bar or line series');
        }
        foreach ($series as [$kind, $values, $number]) {
            if ($categories !== null && count($values) !== count($categories)) {
                $this->error($number, $kind . ' has ' . count($values) . ' values for ' . count($categories) . ' categories');
            }
            if ($range !== null && ($values !== [] && (min($values) < $range[0] || max($values) > $range[1]))) {
                $this->error($number, $kind . ' values lie outside the y-axis range');
            }
            if ($kind === 'bar' && $range !== null && $range[0] > 0) {
                $this->error($number, 'bar charts need a y-axis starting at 0 or below, or bars misstate their size');
            }
        }

        $outline = [];
        if ($title !== null) {
            $outline[] = 'Chart: ' . $title;
        }
        if ($range !== null) {
            $outline[] = 'y-axis' . ($axisLabel === null ? '' : ' "' . $axisLabel . '"') . ': ' . self::number($range[0]) . ' to ' . self::number($range[1]);
        }
        foreach ($series as [$kind, $values]) {
            $pairs = [];
            foreach ($values as $index => $value) {
                $pairs[] = ($categories[$index] ?? '#' . ($index + 1)) . ' = ' . self::number($value);
            }
            $outline[] = $kind . ': ' . implode(', ', $pairs);
        }

        return [$outline, count($categories ?? [])];
    }

    /** Validate a label; quoted labels may contain brackets, unquoted ones may not. */
    private function label(int $number, string $raw, bool $bracketed): ?string
    {
        $label = trim($raw);
        if ($bracketed && strlen($label) >= 2 && $label[0] === '"' && str_ends_with($label, '"')) {
            $label = substr($label, 1, -1);
            $forbidden = '/["|]/';
        } else {
            $forbidden = $bracketed ? '/["|\[\](){}]/' : '/["|]/';
        }
        $label = trim($label);
        if ($label === '') {
            $this->error($number, 'empty label');

            return null;
        }
        if (preg_match($forbidden, $label) === 1) {
            $this->error($number, 'label "' . self::excerpt($label) . '" ' . ($bracketed ? 'contains brackets, quotes or "|"; quote the label ("...") or rephrase it' : 'contains a quote or "|"; write it without'));

            return null;
        }
        if (mb_strlen($label, 'UTF-8') > self::MAX_LABEL) {
            $this->error($number, 'label is longer than ' . self::MAX_LABEL . ' characters; shorten it and put the detail in the text');

            return null;
        }

        return $label;
    }

    private function bound(int $count, int $max, string $what): void
    {
        if ($count > $max) {
            $this->error(0, 'diagram has ' . $count . ' ' . $what . '; the limit is ' . $max);
        }
    }

    private function error(int $line, string $reason): void
    {
        $this->errors[] = ['line' => $line, 'reason' => $reason];
    }

    /** @param list<string> $outline */
    private function result(?string $type, string $source, array $outline, int $nodes, ?string $error = null): MermaidDiagram
    {
        if ($error !== null) {
            $this->error(0, $error);
        }
        $errors = $this->errors;
        $caveat = $type === MermaidDiagram::FLOWCHART ? $this->terminalCaveat : null;
        $this->errors = [];
        $this->terminalCaveat = null;

        return new MermaidDiagram($type, $source, $errors, $errors === [] ? $outline : [], $nodes, $caveat);
    }

    private static function excerpt(string $text): string
    {
        return mb_strimwidth(trim($text), 0, 40, '…', 'UTF-8');
    }

    private static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.');
    }
}
