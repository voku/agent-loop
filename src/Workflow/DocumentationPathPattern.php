<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use InvalidArgumentException;

/**
 * One project-declared glob for documentation files (`review.documentation_paths`, #1868 decision 9).
 *
 * The syntax follows {@see FocusedTestPathPattern}: `*` matches any run of characters inside one path segment, a
 * segment that is exactly `**` matches whole segments, every other character is literal. Unlike a focused-test glob,
 * a final `**` is allowed (`docs/**`: every file below `docs/`), because a documentation directory is meant whole.
 *
 * Agent instruction files steer agents like code does, so they are never documentation, whatever the list says.
 */
final readonly class DocumentationPathPattern
{
    /** @var list<string> file names, compared case-insensitively, that are agent instructions and keep full review */
    public const array INSTRUCTION_FILE_NAMES = ['AGENTS.md', 'CLAUDE.md', 'GEMINI.md', 'SKILL.md', 'copilot-instructions.md'];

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
                $parts[] = $index === $last
                    ? '(?:' . self::ORDINARY_SEGMENT . '[^/]+/)*' . self::ORDINARY_SEGMENT . '[^/]+'
                    : '(?:' . self::ORDINARY_SEGMENT . '[^/]+/)*';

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
     * @throws InvalidArgumentException when the value is not a usable documentation glob
     */
    public static function fromString(string $pattern): self
    {
        $pattern = self::normalize($pattern);
        if ($pattern === '') {
            throw new InvalidArgumentException('a documentation path pattern must not be empty');
        }
        if (str_starts_with($pattern, '/') || preg_match('/^[A-Za-z]:/', $pattern) === 1) {
            throw new InvalidArgumentException('a documentation path pattern must be repository-relative: ' . $pattern);
        }
        $segments = explode('/', $pattern);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new InvalidArgumentException('a documentation path pattern must not contain empty, "." or ".." segments: ' . $pattern);
            }
            if ($segment !== '**' && str_contains($segment, '**')) {
                throw new InvalidArgumentException('"**" must be a whole path segment: ' . $pattern);
            }
        }
        if (count($segments) === 1 && trim($segments[0], '*') === '') {
            throw new InvalidArgumentException('a documentation path pattern must not name every file: ' . $pattern);
        }

        return new self($pattern);
    }

    /** Whether a repository-relative file path matches this pattern. */
    public function matches(string $path): bool
    {
        return preg_match($this->regex, self::normalize($path)) === 1;
    }

    /** Whether the file is an agent instruction file, which is never documentation. */
    public static function isInstructionFile(string $path): bool
    {
        $name = basename(self::normalize($path));
        foreach (self::INSTRUCTION_FILE_NAMES as $instruction) {
            if (strcasecmp($name, $instruction) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether every path is documentation: matched by a pattern and not an agent instruction file. An empty path list
     * or pattern list is never documentation-only, so the default review applies.
     *
     * @param list<self>   $patterns
     * @param list<string> $paths
     */
    public static function coversOnlyDocumentation(array $patterns, array $paths): bool
    {
        if ($patterns === [] || $paths === []) {
            return false;
        }
        foreach ($paths as $path) {
            if (self::isInstructionFile($path)) {
                return false;
            }
            $matched = false;
            foreach ($patterns as $pattern) {
                if ($pattern->matches($path)) {
                    $matched = true;

                    break;
                }
            }
            if (!$matched) {
                return false;
            }
        }

        return true;
    }

    private static function normalize(string $path): string
    {
        $path = str_replace('\\', '/', trim($path));

        return str_starts_with($path, './') ? substr($path, 2) : $path;
    }
}
