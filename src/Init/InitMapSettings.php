<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use InvalidArgumentException;
use stdClass;
use voku\AgentMap\Language\CtagsLanguage;
use voku\AgentMap\Language\Languages;

/**
 * The `map` section of init config: the source languages, who reads a language that agent-map does
 * not know, project-relative map scope and the PHPStan configuration selected for the map.
 *
 * The allowed values and their meaning are agent-map's (`Languages`); nothing is listed
 * here. An invalid language declaration or path scope is recorded as an error and refused by the
 * ProjectLayout accessors, so a typo cannot silently index less than the project asked for.
 *
 * An invalid `map.phpstan_config` is only warned about and ignored instead: without a selected
 * configuration agent-map and Loop refuse to rebuild a map built with an explicit configuration,
 * so ignoring it can never replace such a map with a default-configuration one.
 *
 * The config loader also runs inside dependency-free host hooks, which stage `src/` without
 * `vendor/`. There the owner cannot be asked; the declared names are passed on unjudged and
 * `ProjectLayout::mapLanguages()`, which always asks the owner, stays the authority.
 */
final readonly class InitMapSettings
{
    public function __construct(private string $rootPath)
    {
    }

    /** Compare resolved paths using the separator and case rules of the target filesystem. */
    public static function isWithinProjectRoot(string $root, string $candidate, ?bool $caseInsensitive = null): bool
    {
        $caseInsensitive ??= PHP_OS_FAMILY === 'Windows';
        if ($caseInsensitive) {
            $root = str_replace('\\', '/', $root);
            $candidate = str_replace('\\', '/', $candidate);
        }
        $root = rtrim($root, '/');
        $candidate = rtrim($candidate, '/');
        $root = $root === '' ? '/' : $root;

        if ($caseInsensitive ? strcasecmp($candidate, $root) === 0 : $candidate === $root) {
            return true;
        }

        $prefix = $root === '/' ? '/' : $root . '/';

        return $caseInsensitive
            ? strncasecmp($candidate, $prefix, strlen($prefix)) === 0
            : str_starts_with($candidate, $prefix);
    }

    /**
     * Whether agent-map's PhpFileFinder default exclusions suppress this scope.
     *
     * Keep this aligned with the owner defaults: `vendor`, `.git`, `node_modules` and `var/cache`.
     */
    public static function isAgentMapDefaultExcludedScope(string $path): bool
    {
        $normalized = PHP_OS_FAMILY === 'Windows' ? str_replace('\\', '/', $path) : $path;
        $segments = explode('/', trim($normalized, '/'));
        foreach ($segments as $index => $segment) {
            if (in_array($segment, ['vendor', '.git', 'node_modules'], true)) {
                return true;
            }
            if ($segment === 'cache' && ($segments[$index - 1] ?? null) === 'var') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param mixed $shape the decoded `map` value, objects kept as objects
     * @param list<string> $warnings
     *
     * @return array{
     *   languages: list<string>|null,
     *   languages_error: string|null,
     *   readers: list<array{name: string, files: non-empty-list<string>, command?: non-empty-list<string>}>,
     *   paths: list<string>|null,
     *   paths_error: string|null,
     *   phpstan_config: string|null
     * }
     */
    public function read(mixed $shape, array &$warnings): array
    {
        $paths = null;
        $pathsError = null;
        $phpStanConfig = null;
        $phpStanConfigError = null;
        $languages = [];
        $languagesError = null;
        $readers = [];
        if (!$shape instanceof stdClass) {
            $languagesError = 'map must be an object';
            $pathsError = 'map must be an object';
        } else {
            if (property_exists($shape, 'languages')) {
                if (!is_array($shape->languages) || $shape->languages === []) {
                    $languagesError = 'map.languages must be a non-empty array of language names';
                } else {
                    foreach ($shape->languages as $language) {
                        if (!is_string($language)) {
                            $languagesError = 'map.languages must contain only strings';

                            break;
                        }
                        $languages[] = $language;
                    }
                }
            }

            if (property_exists($shape, 'readers')) {
                [$readers, $readersError] = self::readers($shape->readers);
                $languagesError ??= $readersError;
            }

            if (property_exists($shape, 'paths')) {
                [$paths, $pathsError] = $this->paths($shape->paths);
            }

            if (property_exists($shape, 'phpstan_config')) {
                $phpStanConfig = is_string($shape->phpstan_config) ? $this->phpStanConfig($shape->phpstan_config) : null;
                if ($phpStanConfig === null) {
                    $phpStanConfigError = 'map.phpstan_config must be a plain project-relative path to an existing file'
                        . ' inside the project; the setting is ignored';
                }
            }
        }

        if ($languagesError === null && ($languages !== [] || $readers !== []) && class_exists(Languages::class)) {
            try {
                $known = self::known($readers);
                $languages = $languages === [] ? [] : $known->only($languages)->names();
            } catch (InvalidArgumentException $exception) {
                $languagesError = (isset($known) ? 'map.languages' : 'map.readers') . ' is invalid. ' . InitConfigLoader::oneLine($exception->getMessage());
            }
        }

        if ($languagesError !== null) {
            $warnings[] = '[WARN] setup config: ' . $languagesError;
        }
        if ($pathsError !== null) {
            $warnings[] = '[WARN] setup config: ' . $pathsError;
        }
        if ($phpStanConfigError !== null) {
            $warnings[] = '[WARN] setup config: ' . $phpStanConfigError;
        }

        return [
            'languages' => $languagesError === null && $languages !== [] ? $languages : null,
            'languages_error' => $languagesError,
            'readers' => $languagesError === null ? $readers : [],
            'paths' => $pathsError === null ? $paths : null,
            'paths_error' => $pathsError,
            'phpstan_config' => $phpStanConfig,
        ];
    }

    /**
     * All languages a map of this project can have: those of agent-map and the ones that `map.readers` adds.
     *
     * @param list<array{name: string, files: non-empty-list<string>, command?: non-empty-list<string>}> $readers
     */
    public static function known(array $readers): Languages
    {
        return Languages::known()->with(...array_map(
            static fn (array $reader): CtagsLanguage => new CtagsLanguage($reader['name'], $reader['files'], $reader['command'] ?? null),
            $readers,
        ));
    }

    /**
     * An entry that cannot be read makes the whole setting invalid, so that no language is left out unnoticed.
     *
     * @return array{list<array{name: string, files: non-empty-list<string>, command?: non-empty-list<string>}>, string|null}
     */
    private static function readers(mixed $setting): array
    {
        $shape = 'map.readers must be a list of objects with "name", "files" (a list like [".rb"]) and, for another program than ctags, "command" (the program and its arguments as a list)';
        if (!is_array($setting) || !array_is_list($setting)) {
            return [[], $shape];
        }
        $readers = [];
        foreach ($setting as $entry) {
            $fields = $entry instanceof stdClass ? get_object_vars($entry) : [];
            $name = $fields['name'] ?? null;
            $files = self::words($fields['files'] ?? null);
            $command = self::words($fields['command'] ?? null);
            if (!is_string($name) || isset($readers[$name]) || $files === null || (isset($fields['command']) && $command === null)
                || array_diff(array_keys($fields), ['name', 'files', 'command']) !== []) {
                return [[], $shape . (is_string($name) && isset($readers[$name]) ? '; "' . InitConfigLoader::oneLine($name) . '" is there twice' : '')];
            }
            $readers[$name] = ['name' => $name, 'files' => $files] + ($command === null ? [] : ['command' => $command]);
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

    /**
     * The PHPStan configuration file selected for map builds, as written, or null when the value is
     * not a plain project-relative path (no absolute path, `..` segment or backslash) to an existing
     * file inside the project. Loop only names it to agent-map; it never reads or executes it.
     */
    private function phpStanConfig(string $value): ?string
    {
        if ($value === '' || str_starts_with($value, '/') || str_contains($value, '\\')
            || preg_match('/[\x00-\x1F\x7F]/', $value) === 1
            || in_array('..', explode('/', $value), true)) {
            return null;
        }

        $root = realpath($this->rootPath);
        $resolved = realpath(rtrim($this->rootPath, '/') . '/' . $value);
        if ($root === false || $resolved === false || !is_file($resolved) || !self::isWithinProjectRoot($root, $resolved)) {
            return null;
        }

        return $value;
    }

    /**
     * @param array<mixed>|stdClass|string|int|float|bool|null $value JSON value from a setup answer
     * @return array{list<string>|null, string|null}
     */
    public function validatePaths(array|stdClass|string|int|float|bool|null $value): array
    {
        return $this->paths($value);
    }

    /** @return array{list<string>|null, string|null} */
    private function paths(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value) || $value === []) {
            return [null, 'map.paths must be a non-empty array of project-relative directories'];
        }

        $root = realpath($this->rootPath);
        if ($root === false) {
            return [null, 'map.paths cannot be validated because the project root cannot be resolved'];
        }

        $paths = [];
        foreach ($value as $path) {
            if (!is_string($path) || !$this->isPlainRelativeDirectory($path)) {
                return [null, 'map.paths entries must be plain project-relative directories'];
            }

            $resolved = $this->resolveProjectDirectory($root, $path);
            if ($resolved === null) {
                return [null, 'map.paths entry ' . json_encode($path) . ' is not an existing project-relative directory'];
            }
            $resolvedRelativePath = $this->resolvedRelativePath($root, $resolved);
            if (self::isAgentMapDefaultExcludedScope($path) || self::isAgentMapDefaultExcludedScope($resolvedRelativePath)) {
                return [null, 'map.paths entry ' . json_encode($path) . ' is excluded by agent-map default source exclusions'];
            }

            $paths[] = $path === '.' ? '.' : rtrim($path, '/');
        }

        return [array_values(array_unique($paths)), null];
    }

    private function isPlainRelativeDirectory(string $path): bool
    {
        if ($path === '.') {
            return true;
        }
        if (preg_match('#\A[A-Za-z0-9_.][A-Za-z0-9._/-]*\z#', $path) !== 1) {
            return false;
        }

        return !in_array('.', explode('/', rtrim($path, '/')), true)
            && !in_array('..', explode('/', $path), true);
    }

    private function resolveProjectDirectory(string $root, string $path): ?string
    {
        $rootPrefix = PHP_OS_FAMILY === 'Windows'
            ? rtrim($this->rootPath, '/\\')
            : rtrim($this->rootPath, '/');
        $resolved = realpath($rootPrefix . '/' . $path);
        if ($resolved === false || !is_dir($resolved) || !self::isWithinProjectRoot($root, $resolved)) {
            return null;
        }

        return $resolved;
    }

    private function resolvedRelativePath(string $root, string $resolved): string
    {
        $normalizedRoot = rtrim(PHP_OS_FAMILY === 'Windows' ? str_replace('\\', '/', $root) : $root, '/');
        $normalizedResolved = PHP_OS_FAMILY === 'Windows' ? str_replace('\\', '/', $resolved) : $resolved;
        $relative = substr($normalizedResolved, strlen($normalizedRoot) + 1);

        return $relative === '' ? '.' : $relative;
    }
}
