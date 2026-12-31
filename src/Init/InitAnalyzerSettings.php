<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use stdClass;
use voku\AgentLoop\Analyzer\AnalyzerFormat;

/**
 * The `analyzers` list of init config: the tools of the project that find problems in code. Every language uses the same
 * four fields. One entry that cannot be read makes the whole list invalid, so that no tool is left out silently.
 *
 * @phpstan-type AnalyzerSetting array{name: non-empty-string, command: non-empty-list<non-empty-string>, directory?: non-empty-string, format?: string}
 */
final readonly class InitAnalyzerSettings
{
    private const string NAME = '~\A[a-z0-9](?:[a-z0-9._/-]{0,60}[a-z0-9])?\z~';

    /**
     * @param list<string> $warnings
     *
     * @return list<AnalyzerSetting>|null null when the setting is invalid
     */
    public static function read(mixed $shape, array &$warnings): ?array
    {
        $analyzers = [];
        $entries = is_array($shape) ? $shape : [];
        $error = $entries === [] ? 'analyzers must be a non-empty list' : null;
        foreach ($entries as $entry) {
            $analyzer = self::entry($entry);
            if (is_string($analyzer)) {
                $error = $analyzer;
            } elseif (isset($analyzers[$analyzer['name']])) {
                $error = 'two entries of analyzers are named ' . $analyzer['name'];
            } else {
                $analyzers[$analyzer['name']] = $analyzer;
                continue;
            }

            break;
        }
        if ($error !== null) {
            $warnings[] = '[WARN] setup config: ' . $error;

            return null;
        }

        return array_values($analyzers);
    }

    /** @return AnalyzerSetting|string the entry, or what is wrong with it */
    private static function entry(mixed $entry): array|string
    {
        if (!$entry instanceof stdClass) {
            return 'every entry of analyzers must be an object';
        }
        $values = get_object_vars($entry);
        $name = $values['name'] ?? null;
        if (!is_string($name) || $name === '' || preg_match(self::NAME, $name) !== 1) {
            return 'every entry of analyzers needs a name of lower case letters, digits and . _ / -';
        }
        $unknown = array_diff(array_keys($values), ['name', 'command', 'directory', 'format']);
        if ($unknown !== []) {
            return 'analyzers.' . $name . ' has an unknown setting ' . reset($unknown) . '; expected name, command, directory, format';
        }
        $command = [];
        foreach (is_array($values['command'] ?? null) ? $values['command'] : [] as $word) {
            if (!is_string($word) || $word === '' || str_contains($word, "\0")) {
                return 'analyzers.' . $name . '.command must be a list of its words, for example ["npx", "tsc", "--noEmit"]';
            }
            $command[] = $word;
        }
        if ($command === []) {
            return 'analyzers.' . $name . '.command must be a list of its words, for example ["npx", "tsc", "--noEmit"]';
        }
        $analyzer = ['name' => $name, 'command' => $command];
        if (array_key_exists('directory', $values)) {
            $directory = $values['directory'];
            if (!is_string($directory) || $directory === '' || preg_match('~\A/|\A[A-Za-z]:|\\\\|[\x00-\x1f]|/\z~', $directory) === 1 || in_array('..', explode('/', $directory), true)) {
                return 'analyzers.' . $name . '.directory must be a plain project-relative directory';
            }
            $analyzer['directory'] = $directory;
        }
        if (array_key_exists('format', $values)) {
            $format = $values['format'];
            if (!is_string($format) || AnalyzerFormat::tryFrom($format) === null) {
                return 'analyzers.' . $name . '.format must be one of ' . implode(', ', AnalyzerFormat::names());
            }
            $analyzer['format'] = $format;
        }

        return $analyzer;
    }
}
