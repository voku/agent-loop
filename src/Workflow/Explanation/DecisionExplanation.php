<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow\Explanation;

use voku\AgentLoop\Presentation\Mermaid\MermaidDiagram;
use voku\AgentLoop\Presentation\Mermaid\MermaidSubsetValidator;
use voku\AgentLoop\Workflow\WorkflowTaskId;

/**
 * An agent-written explanation of one pending decision. Presentation only.
 *
 * The document never carries authority: available actions come from the
 * decision projector at render time, not from here. It keeps verified facts,
 * assumptions and unknowns apart, and a preference is only an advisory pointer
 * at one declared alternative, with evidence. Every string is untrusted text.
 */
final readonly class DecisionExplanation
{
    public const string SCHEMA = 'agent-loop.decision-explanation/1';
    public const int MAX_BYTES = 262144;
    public const int MAX_BLOCKS = 40;
    public const int MAX_DIAGRAMS = 8;
    public const int MAX_TEXT = 8000;
    public const int MAX_SHORT = 300;
    public const int MAX_ITEMS = 30;
    public const int MAX_EVIDENCE = 20;
    public const array FACT_BASES = ['reproduced', 'code', 'history', 'reported'];
    public const array KINDS = ['text', 'facts', 'assumptions', 'unknowns', 'diagram', 'alternatives', 'table', 'preference'];

    /**
     * @param array{task_id: string, type: string, subject_digest: string}|null $decision
     * @param list<array<string, mixed>> $blocks normalized blocks
     * @param array<int, MermaidDiagram> $diagrams block index => validated diagram
     */
    private function __construct(
        public string $language,
        public string $title,
        public ?string $summary,
        public ?array $decision,
        public array $blocks,
        public array $diagrams,
    ) {
    }

    /** @throws DecisionExplanationInvalid */
    public static function fromJson(string $json): self
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw new DecisionExplanationInvalid(['document is larger than ' . self::MAX_BYTES . ' bytes']);
        }
        try {
            $document = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new DecisionExplanationInvalid(['document is not valid JSON: ' . $exception->getMessage()], previous: $exception);
        }
        // json_decode() turns {} and [] into the same empty array; only the source tells the object apart.
        if (!is_array($document) || ($document === [] ? !str_starts_with(ltrim($json), '{') : array_is_list($document))) {
            throw new DecisionExplanationInvalid(['document must be a JSON object']);
        }

        /** @var array<string, mixed> $document */
        return self::fromArray($document);
    }

    /**
     * @param array<string, mixed> $data
     * @throws DecisionExplanationInvalid
     */
    public static function fromArray(array $data): self
    {
        $errors = [];
        $reader = new ExplanationReader($errors);
        $reader->onlyKeys($data, ['schema', 'language', 'title', 'summary', 'decision', 'blocks'], '');

        if (($data['schema'] ?? null) !== self::SCHEMA) {
            $errors[] = 'schema: must be "' . self::SCHEMA . '"';
        }
        $language = $reader->string($data, 'language', '', 35, false) ?? 'en';
        if (preg_match('/\A[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*\z/', $language) !== 1) {
            $errors[] = 'language: must be a BCP 47 tag such as en or de-DE';
            $language = 'en';
        }
        $title = $reader->string($data, 'title', '', 200, true) ?? '';
        $summary = $reader->string($data, 'summary', '', self::MAX_TEXT, false, true);
        $decision = self::decision($data['decision'] ?? null, $errors);

        $rawBlocks = $data['blocks'] ?? null;
        if (!is_array($rawBlocks) || !array_is_list($rawBlocks) || $rawBlocks === []) {
            $errors[] = 'blocks: must be a non-empty list';
            $rawBlocks = [];
        }
        if (count($rawBlocks) > self::MAX_BLOCKS) {
            $errors[] = 'blocks: at most ' . self::MAX_BLOCKS . ' blocks are allowed';
            $rawBlocks = array_slice($rawBlocks, 0, self::MAX_BLOCKS);
        }

        $blocks = [];
        $diagrams = [];
        $validator = new MermaidSubsetValidator();
        foreach ($rawBlocks as $index => $raw) {
            $path = 'blocks[' . $index . ']';
            if (!is_array($raw) || array_is_list($raw)) {
                $errors[] = $path . ': must be an object';
                continue;
            }
            /** @var array<string, mixed> $raw */
            $kind = $raw['kind'] ?? null;
            if (!is_string($kind) || !in_array($kind, self::KINDS, true)) {
                $errors[] = $path . '.kind: must be one of ' . implode(', ', self::KINDS);
                continue;
            }
            $block = $reader->block($kind, $raw, $path);
            if ($block === null) {
                continue;
            }
            if ($kind === 'diagram') {
                $diagrams[count($blocks)] = $validator->validate((new ExplanationBlock($block))->text('mermaid'));
            }
            $blocks[] = $block;
        }

        self::crossCheck($blocks, $diagrams, $errors);
        if ($errors !== []) {
            throw new DecisionExplanationInvalid(array_values(array_unique($errors)));
        }

        return new self($language, $title, $summary, $decision, $blocks, $diagrams);
    }

    public function isGerman(): bool
    {
        return str_starts_with(strtolower($this->language), 'de');
    }

    /** @return array<string, mixed>|null the preference block, if any */
    public function preference(): ?array
    {
        foreach ($this->blocks as $block) {
            if ($block['kind'] === 'preference') {
                return $block;
            }
        }

        return null;
    }

    /** @return list<ExplanationBlock> read access to the blocks, in order */
    public function views(): array
    {
        return array_map(static fn (array $block): ExplanationBlock => new ExplanationBlock($block), $this->blocks);
    }

    /** "Label (id)" of a declared alternative, or the id alone */
    public function alternativeLabel(string $id): string
    {
        foreach ($this->views() as $block) {
            foreach ($block->kind() === 'alternatives' ? $block->items() : [] as $item) {
                if ($item->text('id') === $id) {
                    return $item->text('label') . ' (' . $id . ')';
                }
            }
        }

        return $id;
    }

    /**
     * @param bool $withPreference false drops the advisory preference (stale or unbound explanations)
     * @return array<string, mixed>
     */
    public function toArray(bool $withPreference = true): array
    {
        return [
            'schema' => self::SCHEMA,
            'language' => $this->language,
            'title' => $this->title,
            'summary' => $this->summary,
            'decision' => $this->decision,
            'blocks' => array_values(array_filter(
                $this->blocks,
                static fn (array $block): bool => $withPreference || $block['kind'] !== 'preference',
            )),
        ];
    }

    public function digest(): string
    {
        return 'sha256:' . hash('sha256', json_encode($this->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<array-key, mixed>|string|int|float|bool|null $raw the decoded "decision" value
     * @param list<string> $errors
     * @return array{task_id: string, type: string, subject_digest: string}|null
     */
    private static function decision(array|string|int|float|bool|null $raw, array &$errors): ?array
    {
        if ($raw === null) {
            return null;
        }
        if (!is_array($raw)
            || !is_string($raw['task_id'] ?? null)
            || !WorkflowTaskId::isValid($raw['task_id'])
            || !is_string($raw['type'] ?? null)
            || !is_string($raw['subject_digest'] ?? null)
            || preg_match('/\Asha256:[0-9a-f]{64}\z/', $raw['subject_digest']) !== 1
            || preg_match('/\A[a-z_]{1,64}\z/', $raw['type']) !== 1
            || count(array_diff(array_keys($raw), ['task_id', 'type', 'subject_digest'])) > 0
        ) {
            $errors[] = 'decision: must be null or {task_id, type, subject_digest} as printed by "workflow explain <task> --template"';

            return null;
        }

        return ['task_id' => $raw['task_id'], 'type' => $raw['type'], 'subject_digest' => $raw['subject_digest']];
    }

    /**
     * @param list<array<string, mixed>> $blocks
     * @param array<int, MermaidDiagram> $diagrams
     * @param list<string> $errors
     */
    private static function crossCheck(array $blocks, array $diagrams, array &$errors): void
    {
        if (count($diagrams) > self::MAX_DIAGRAMS) {
            $errors[] = 'blocks: at most ' . self::MAX_DIAGRAMS . ' diagrams are allowed';
        }
        $alternatives = array_values(array_filter($blocks, static fn (array $block): bool => $block['kind'] === 'alternatives'));
        $preferences = array_values(array_filter($blocks, static fn (array $block): bool => $block['kind'] === 'preference'));
        if (count($alternatives) > 1) {
            $errors[] = 'blocks: at most one "alternatives" block is allowed';
        }
        if (count($preferences) > 1) {
            $errors[] = 'blocks: at most one "preference" block is allowed';
        }
        if ($preferences !== []) {
            /** @var list<array{id: string}> $items */
            $items = $alternatives[0]['items'] ?? [];
            $ids = array_map(static fn (array $item): string => $item['id'], $items);
            if (!in_array($preferences[0]['alternative'], $ids, true)) {
                $errors[] = 'preference.alternative: must name the id of a declared alternative (' . ($ids === [] ? 'no valid alternatives block' : implode(', ', $ids)) . ')';
            }
        }
    }
}
