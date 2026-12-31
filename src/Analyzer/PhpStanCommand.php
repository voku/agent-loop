<?php

declare(strict_types=1);

namespace voku\AgentLoop\Analyzer;

/**
 * The project's own PHPStan call, asked for JSON, so that its configuration, level and memory limit apply. A Composer
 * script counts when it is one plain call. A call that cannot be asked for JSON is named instead of replaced: another
 * analysis with other settings could find nothing where the project's own finds errors.
 */
final readonly class PhpStanCommand
{
    private const string BINARY = 'vendor/bin/phpstan';

    /** A plain call: no quotes, no variables and nothing else in the same line. The rest is what stands after PHPStan. */
    private const string PLAIN_CALL = '~\A(?<php>@?php(?:\s+-d\s*[\w.]+=[\w.-]+)*\s+)?(?<binary>(?:[^\s@]*/)?phpstan(?:\.phar)?)(?<rest>(?:\s+[\w./:=,@%+-]+)*)\z~';

    /** An analysis anywhere in a longer line. */
    private const string ANY_CALL = '~(?:\A|[\s/;&|("\'])phpstan(?:\.phar)?["\']?\s+analy[sz]e\b~';

    private const string NO_ANALYSIS = '~\A(?:--(?:generate-baseline|allow-empty-baseline|help|version|fix|pro|watch|debug)\b|-[bhV])~';

    /** @return Analyzer|null null when the project has no PHPStan */
    public static function detect(string $directory, string $name, string $below): ?Analyzer
    {
        $unread = null;
        $calls = [];
        foreach (self::composerScripts($directory) as $title => $scripts) {
            foreach ($scripts as $script) {
                $command = self::plainCall($script);
                if ($command !== null) {
                    $calls[implode(' ', $command)] = ['script' => (string) $title, 'command' => $command];
                } elseif (preg_match(self::ANY_CALL, $script) === 1 && preg_match('~\s(?:--generate-baseline|-b)~', $script) !== 1) {
                    $unread ??= $script;
                }
            }
        }
        // Of several calls, the one that is named after the tool is the project's analysis.
        $named = array_filter($calls, static fn (array $call): bool => $call['script'] === 'phpstan');
        $chosen = count($calls) > 1 && count($named) === 1 ? $named : $calls;
        if ($chosen !== []) {
            return new Analyzer($name, reset($chosen)['command'], $below, AnalyzerFormat::PhpStanJson, Analyzer::DETECTED, count($chosen) === 1
                ? null
                : 'composer.json calls PHPStan in ' . count($chosen) . ' ways: ' . implode('; ', array_column($chosen, 'script')) . '. Name the commands in "analyzers" of .agent-loop/init.json.');
        }
        $installed = is_file($directory . '/' . self::BINARY);
        $configured = array_filter(['phpstan.neon', 'phpstan.neon.dist', 'phpstan.dist.neon'], static fn (string $file): bool => is_file($directory . '/' . $file));
        if (!$installed && $unread === null && $configured === []) {
            return null;
        }

        return new Analyzer($name, self::withJson([self::BINARY], []), $below, AnalyzerFormat::PhpStanJson, Analyzer::DETECTED, $unread === null
            ? null
            : 'composer.json calls PHPStan in a way that cannot be asked for JSON: ' . $unread . '. Name the command in "analyzers" of .agent-loop/init.json.');
    }

    /** @return non-empty-list<string>|null null when the script is not one plain analysis */
    private static function plainCall(string $script): ?array
    {
        if (preg_match(self::PLAIN_CALL, trim($script), $match) !== 1) {
            return null;
        }
        $rest = preg_split('/\s+/', trim($match['rest']), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (in_array($rest[0] ?? '', ['analyse', 'analyze'], true)) {
            array_shift($rest);
        } elseif ($rest !== [] && !str_starts_with($rest[0], '-')) {
            return null;
        }
        if (preg_grep(self::NO_ANALYSIS, $rest) !== []) {
            return null;
        }
        $php = preg_split('/\s+/', ltrim(trim($match['php']), '@'), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        // Composer runs its scripts with vendor/bin on the PATH.
        return self::withJson([...$php, $match['binary'] === 'phpstan' ? self::BINARY : $match['binary']], $rest);
    }

    /**
     * @param non-empty-list<string> $call
     * @param list<string> $rest
     *
     * @return non-empty-list<string>
     */
    private static function withJson(array $call, array $rest): array
    {
        $kept = [];
        foreach ($rest as $index => $word) {
            if (!str_starts_with($word, '--error-format') && $word !== '--no-progress' && ($rest[$index - 1] ?? '') !== '--error-format') {
                $kept[] = $word;
            }
        }

        return [...$call, 'analyse', '--error-format=json', '--no-progress', ...$kept];
    }

    /** @return array<array-key, list<string>> the commands of each script */
    private static function composerScripts(string $directory): array
    {
        $composer = is_file($directory . '/composer.json') ? json_decode((string) file_get_contents($directory . '/composer.json'), true) : null;

        return array_map(
            static fn (mixed $script): array => array_values(array_filter((array) $script, is_string(...))),
            is_array($composer) && is_array($composer['scripts'] ?? null) ? $composer['scripts'] : [],
        );
    }
}
