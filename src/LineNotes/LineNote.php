<?php

declare(strict_types=1);

namespace voku\AgentLoop\LineNotes;

use voku\AgentLoop\Checkout\LineAnchor;
use voku\AgentLoop\Run\PersistedJson;

/** What a developer wrote about one line of code, and what the agent answered. */
final readonly class LineNote
{
    public const string SIDE_NEW = 'new';
    /** The line was removed by the change the developer looked at; it is in no file any more. */
    public const string SIDE_OLD = 'old';

    public const string OPEN = 'open';
    public const string DONE = 'done';

    /**
     * @param string $file path below $workspace
     * @param array{by: string, text: string, at: string}|null $answer null while the note is open
     */
    public function __construct(
        public string $id,
        public ?string $task,
        public string $workspace,
        public string $file,
        public string $side,
        public LineAnchor $anchor,
        public string $text,
        public string $by,
        public string $at,
        public ?array $answer = null,
    ) {
    }

    public function status(): string
    {
        return $this->answer === null ? self::OPEN : self::DONE;
    }

    /** @param array{by: string, text: string, at: string} $answer */
    public function answered(array $answer): self
    {
        return new self($this->id, $this->task, $this->workspace, $this->file, $this->side, $this->anchor, $this->text, $this->by, $this->at, $answer);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'schema_version' => '1.0',
            'id' => $this->id,
            'task' => $this->task,
            'workspace' => $this->workspace,
            'file' => $this->file,
            'side' => $this->side,
            ...$this->anchor->toArray(),
            'text' => $this->text,
            'by' => $this->by,
            'at' => $this->at,
            'answer' => $this->answer,
        ];
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data, string $path): self
    {
        $anchor = LineAnchor::fromArray($data);
        $side = $data['side'] ?? null;
        if (($data['schema_version'] ?? null) !== '1.0' || $anchor === null || !in_array($side, [self::SIDE_NEW, self::SIDE_OLD], true)) {
            throw new \RuntimeException($path . ' is no line note this version can read.');
        }
        $answer = is_array($data['answer'] ?? null) ? $data['answer'] : null;

        return new self(
            PersistedJson::requiredString($data, 'id', $path),
            is_string($data['task'] ?? null) ? $data['task'] : null,
            PersistedJson::requiredString($data, 'workspace', $path),
            PersistedJson::requiredString($data, 'file', $path),
            $side,
            $anchor,
            PersistedJson::requiredString($data, 'text', $path),
            PersistedJson::requiredString($data, 'by', $path),
            PersistedJson::requiredString($data, 'at', $path),
            $answer === null ? null : [
                'by' => PersistedJson::requiredString($answer, 'by', $path),
                'text' => is_string($answer['text'] ?? null) ? $answer['text'] : '',
                'at' => PersistedJson::requiredString($answer, 'at', $path),
            ],
        );
    }
}
