<?php

declare(strict_types=1);

namespace voku\AgentLoop\LineNotes;

use InvalidArgumentException;
use voku\AgentLoop\Checkout\LocalRecords;
use voku\AgentLoop\ProjectLayout;

/** One file per note below the state root of the owner checkout. */
final readonly class LineNoteStore
{
    private const string ID = '/\An-[a-f0-9]{8}\z/';

    private ProjectLayout $layout;
    private LocalRecords $records;

    public function __construct(string $rootPath)
    {
        $this->layout = new ProjectLayout($rootPath);
        $this->records = new LocalRecords($this->layout->lineNotesRoot());
    }

    public static function newId(): string
    {
        return 'n-' . bin2hex(random_bytes(4));
    }

    /** @return list<LineNote> the oldest first */
    public function all(): array
    {
        $notes = [];
        foreach ($this->records->names() as $name) {
            if (preg_match(self::ID, $name) === 1) {
                $notes[] = $this->read($name);
            }
        }
        usort($notes, static fn (LineNote $a, LineNote $b): int => [$a->at, $a->id] <=> [$b->at, $b->id]);

        return $notes;
    }

    /** @return list<LineNote> */
    public function openForTask(string $taskId): array
    {
        return array_values(array_filter($this->all(), static fn (LineNote $note): bool => $note->task === $taskId && $note->answer === null));
    }

    public function read(string $id): LineNote
    {
        if (preg_match(self::ID, $id) !== 1) {
            throw new InvalidArgumentException('There is no line note ' . $id . '.');
        }
        $path = $this->layout->lineNotePath($id);

        return LineNote::fromArray($this->records->read($path) ?? throw new InvalidArgumentException('There is no line note ' . $id . '.'), $path);
    }

    public function save(LineNote $note): void
    {
        $this->records->write($this->layout->lineNotePath($note->id), $note->toArray());
    }

    public function remove(string $id): void
    {
        $this->read($id);
        $this->records->remove($this->layout->lineNotePath($id));
    }
}
