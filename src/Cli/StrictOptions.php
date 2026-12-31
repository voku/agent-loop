<?php

declare(strict_types=1);

namespace voku\AgentLoop\Cli;

use InvalidArgumentException;

/** Reads the words and options of a command that refuses what it does not know. `--format` and `--json` always count as known. */
final readonly class StrictOptions
{
    /**
     * @param list<string> $tokens
     * @param list<string> $known names of the options; `=` at the end marks one the command cannot do without
     *
     * @return array{list<string>, array<string, string>} the words and the options
     */
    public static function parse(array $tokens, array $known): array
    {
        $names = ['format', 'json', ...array_map(static fn (string $name): string => rtrim($name, '='), $known)];
        $words = [];
        $options = [];
        for ($i = 0, $count = count($tokens); $i < $count; ++$i) {
            if (!str_starts_with($tokens[$i], '--')) {
                $words[] = $tokens[$i];
                continue;
            }
            [$name, $value] = array_pad(explode('=', substr($tokens[$i], 2), 2), 2, null);
            if (!in_array($name, $names, true) || isset($options[$name])) {
                throw new InvalidArgumentException('Unknown or repeated option: --' . $name);
            }
            if (in_array($name, ['all', 'json'], true)) {
                $value = '1';
            }
            $options[$name] = $value ?? $tokens[++$i] ?? throw new InvalidArgumentException('--' . $name . ' needs a value.');
        }
        if (!in_array($options['format'] ?? 'text', ['text', 'json'], true)) {
            throw new InvalidArgumentException('--format accepts text or json.');
        }
        foreach ($known as $name) {
            if (str_ends_with($name, '=') && trim($options[rtrim($name, '=')] ?? '') === '') {
                throw new InvalidArgumentException('--' . rtrim($name, '=') . ' is needed.');
            }
        }

        return [$words, $options];
    }
}
