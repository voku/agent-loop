<?php

declare(strict_types=1);

namespace voku\AgentLoop\Checkout;

use RuntimeException;
use voku\AgentLoop\Run\CanonicalJson;

/** JSON files of one developer in a state directory that ignores itself in Git, because they are no part of a change. */
final readonly class LocalRecords
{
    public function __construct(private string $directory)
    {
    }

    /** @return list<string> the names of all records, without `.json` */
    public function names(): array
    {
        $names = [];
        foreach (is_dir($this->directory) ? (scandir($this->directory) ?: []) : [] as $name) {
            if (str_ends_with($name, '.json')) {
                $names[] = substr($name, 0, -strlen('.json'));
            }
        }

        return $names;
    }

    /** @return array<string, mixed>|null null when there is no such file */
    public function read(string $path): ?array
    {
        if (!is_file($path)) {
            return null;
        }
        $decoded = json_decode((string) file_get_contents($path), true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new RuntimeException($path . ' is no readable JSON object.');
        }
        $record = [];
        foreach ($decoded as $key => $value) {
            $record[(string) $key] = $value;
        }

        return $record;
    }

    /** @param array<string, mixed> $data */
    public function write(string $path, array $data): void
    {
        if (!is_dir($this->directory) && !mkdir($this->directory, 0o775, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Unable to create ' . $this->directory);
        }
        $ignore = $this->directory . '/.gitignore';
        if (!is_file($ignore) && file_put_contents($ignore, "*\n") === false) {
            throw new RuntimeException('Unable to write ' . $ignore);
        }
        $temporary = $path . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($temporary, CanonicalJson::pretty($data)) === false || !rename($temporary, $path)) {
            if (is_file($temporary)) {
                unlink($temporary);
            }

            throw new RuntimeException('Unable to write ' . $path);
        }
    }

    public function remove(string $path): void
    {
        if (is_file($path) && !unlink($path)) {
            throw new RuntimeException('Unable to remove ' . $path);
        }
    }
}
