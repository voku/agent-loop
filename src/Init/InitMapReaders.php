<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use stdClass;

/** `map.readers` of init config: the languages a project adds to its map, as the setting has them. */
final readonly class InitMapReaders
{
    /**
     * An entry that cannot be read makes the whole setting invalid, so that no language is left out unnoticed.
     *
     * @return array{list<array{name: string, files: non-empty-list<string>, command?: non-empty-list<string>, server?: non-empty-list<string>, tool?: non-empty-list<string>}>, string|null}
     */
    public static function read(mixed $setting): array
    {
        $shape = 'map.readers must be a list of objects with "name", "files" (a list like [".rb"]) and, for another program than ctags, "command", for a language server "server" or for a program of the project "tool" (each a program and its arguments as a list, and only one of the last two)';
        if (!is_array($setting) || !array_is_list($setting)) {
            return [[], $shape];
        }
        $readers = [];
        foreach ($setting as $entry) {
            $fields = $entry instanceof stdClass ? get_object_vars($entry) : [];
            $name = $fields['name'] ?? null;
            $files = self::words($fields['files'] ?? null);
            $command = self::words($fields['command'] ?? null);
            $server = self::words($fields['server'] ?? null);
            $tool = self::words($fields['tool'] ?? null);
            if (!is_string($name) || isset($readers[$name]) || $files === null || (isset($fields['command']) && $command === null) || (isset($fields['server']) && $server === null)
                || (isset($fields['tool']) && ($tool === null || $server !== null))
                || array_diff(array_keys($fields), ['name', 'files', 'command', 'server', 'tool']) !== []) {
                return [[], $shape . (is_string($name) && isset($readers[$name]) ? '; "' . InitConfigLoader::oneLine($name) . '" is there twice' : '')];
            }
            $readers[$name] = ['name' => $name, 'files' => $files] + ($command === null ? [] : ['command' => $command]) + ($server === null ? [] : ['server' => $server]) + ($tool === null ? [] : ['tool' => $tool]);
        }

        return [array_values($readers), null];
    }

    /** @return ?non-empty-list<string> null when it is not a list of words */
    private static function words(mixed $value): ?array
    {
        $words = [];
        foreach (is_array($value) && array_is_list($value) ? $value : [] as $word) {
            if (!is_string($word) || $word === '' || str_contains($word, "\0")) {
                return null;
            }
            $words[] = $word;
        }

        return $words === [] ? null : $words;
    }
}
