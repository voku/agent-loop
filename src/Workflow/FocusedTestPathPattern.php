<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use InvalidArgumentException;

/**
 * One project-declared glob for focused test files (`contract.focused_test_paths`).
 *
 * The syntax is deliberately small: `*` matches any run of characters inside one
 * path segment, and a segment that is exactly `**` matches zero or more whole
 * segments; neither ever stands for an empty, `.` or `..` segment. Every other
 * character is literal. There are no regexes, character classes or `?`: a pattern
 * decides which files may join an approved Contract without a new human approval,
 * so a reviewer must be able to read it at a glance.
 */
final readonly class FocusedTestPathPattern
{
    /** Placed before every segment: no wildcard may stand for an empty, `.` or `..` segment. */
    private const string ORDINARY_SEGMENT = '(?!\\.{0,2}(?:/|\\z))';

    private string $regex;

    private function __construct(public string $pattern)
    {
        $parts = [];
        $segments = explode('/', $pattern);
        $last = count($segments) - 1;
        foreach ($segments as $index => $segment) {
            if ($segment === '**') {
                // Zero or more whole segments, each with its separator. fromString() refuses a
                // final `**`, so this is never the last segment.
                $parts[] = '(?:' . self::ORDINARY_SEGMENT . '[^/]+/)*';

                continue;
            }
            $literal = self::ORDINARY_SEGMENT . implode('[^/]*', array_map(
                static fn (string $piece): string => preg_quote($piece, '~'),
                explode('*', $segment),
            ));
            $parts[] = $index === $last ? $literal : $literal . '/';
        }
        $this->regex = '~\A' . implode('', $parts) . '\z~';
    }

    /**
     * @throws InvalidArgumentException when the value is not a usable focused-test glob
     */
    public static function fromString(string $pattern): self
    {
        $pattern = str_replace('\\', '/', trim($pattern));
        if (str_starts_with($pattern, './')) {
            $pattern = substr($pattern, 2);
        }
        if ($pattern === '') {
            throw new InvalidArgumentException('a focused test path pattern must not be empty');
        }
        if (str_starts_with($pattern, '/') || preg_match('/^[A-Za-z]:/', $pattern) === 1) {
            throw new InvalidArgumentException('a focused test path pattern must be repository-relative: ' . $pattern);
        }
        $segments = explode('/', $pattern);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new InvalidArgumentException('a focused test path pattern must not contain empty, "." or ".." segments: ' . $pattern);
            }
            if ($segment !== '**' && str_contains($segment, '**')) {
                throw new InvalidArgumentException('"**" must be a whole path segment: ' . $pattern);
            }
        }
        if (trim($segments[count($segments) - 1], '*.') === '') {
            // `**`, `tests/*`, `src/**` or `**/*.*`: that names every file below a directory, not test files.
            throw new InvalidArgumentException('a focused test path pattern must name test files, not every file: ' . $pattern);
        }

        return new self($pattern);
    }

    /**
     * Parse the configured list; unusable entries become warnings and are skipped.
     *
     * @param list<string> $warnings
     *
     * @return list<self>
     */
    public static function listFromConfig(mixed $value, array &$warnings): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            $warnings[] = '[WARN] init config: contract.focused_test_paths must be a list of glob strings';

            return [];
        }

        $patterns = [];
        foreach ($value as $entry) {
            if (!is_string($entry)) {
                $warnings[] = '[WARN] init config: contract.focused_test_paths entries must be strings';

                continue;
            }
            try {
                $pattern = self::fromString($entry);
            } catch (InvalidArgumentException $exception) {
                $warnings[] = '[WARN] init config: contract.focused_test_paths: ' . $exception->getMessage() . '; ignored';

                continue;
            }
            if ($pattern->namesAnyFileWithExtension()) {
                $warnings[] = '[WARN] init config: contract.focused_test_paths: ' . $pattern->pattern
                    . ' matches every file with that extension, not only test files; name the test suffix, for example *Test.php';
            }
            $patterns[$pattern->pattern] = $pattern;
        }
        ksort($patterns, SORT_STRING);

        return array_values($patterns);
    }

    /** Whether the file-name segment is only a wildcard and an extension, such as `*.php` or `*.*`. */
    public function namesAnyFileWithExtension(): bool
    {
        $segments = explode('/', $this->pattern);

        return preg_match('~\A\*+\.[^/]*\z~', $segments[count($segments) - 1]) === 1;
    }

    /** Whether a normalized repository-relative file path matches this pattern. */
    public function matches(string $path): bool
    {
        return preg_match($this->regex, $path) === 1;
    }

    /**
     * The patterns that match a path; empty when none does.
     *
     * @param list<self> $patterns
     *
     * @return list<string>
     */
    public static function matching(array $patterns, string $path): array
    {
        $matched = [];
        foreach ($patterns as $pattern) {
            if ($pattern->matches($path)) {
                $matched[] = $pattern->pattern;
            }
        }

        return $matched;
    }
}
