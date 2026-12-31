<?php

declare(strict_types=1);

namespace voku\AgentLoop\Checkout;

use InvalidArgumentException;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\PathResolver;
use voku\AgentLoop\Presentation\TerminalText;

/** Reads the lines of files in one checkout, each file once. */
final class CheckoutLines
{
    private const int MAX_BYTES = 4_000_000;

    /** @var array<string, list<string>|null> */
    private array $files = [];

    /** @var array<string, list<string>|null> */
    private array $hashed = [];

    /**
     * The real path of the checkout that $named means: the project itself, or the same directory in another worktree of
     * its repository.
     */
    public static function workspace(string $project, ?string $named): string
    {
        $root = str_replace('\\', '/', (string) realpath($project));
        if ($named === null) {
            return $root;
        }
        $workspace = realpath(PathResolver::join($root, $named));
        if ($workspace === false || !is_dir($workspace)) {
            throw new InvalidArgumentException('There is no directory ' . $named . '.');
        }
        $workspace = str_replace('\\', '/', $workspace);
        if ($workspace !== $root && !GitWorkTree::sameDirectoryInWorktrees($workspace, $root)) {
            throw new InvalidArgumentException($workspace . ' is no worktree of the repository in ' . $root . '.');
        }

        return $workspace;
    }

    /** The path of $file below the checkout, with `/`. It need not exist, but it may not lead out of the checkout. */
    public static function relative(string $checkout, string $file): string
    {
        $file = str_replace('\\', '/', $file);
        $root = str_replace('\\', '/', (string) realpath($checkout));
        $path = $file;
        if (PathResolver::isAbsolute($file)) {
            // The project may be named through a link.
            $directory = realpath(dirname($file));
            $path = PathResolver::relativeTo($root, $directory === false ? $file : str_replace('\\', '/', $directory) . '/' . basename($file));
        }
        while (str_starts_with($path, './')) {
            $path = substr($path, 2);
        }
        $real = realpath($checkout . '/' . $path);
        if ($path === '' || PathResolver::isAbsolute($path) || preg_match('/[\x00-\x1f\x7f]/', $path) === 1
            || in_array('..', explode('/', $path), true)
            || ($real !== false && !str_starts_with(str_replace('\\', '/', $real), $root . '/'))) {
            throw new InvalidArgumentException('The file must be inside ' . $checkout . ': ' . $file);
        }

        return $path;
    }

    /** @return list<string>|null null when there is no such file, or none that a person can have read as lines */
    public function of(string $checkout, string $file): ?array
    {
        $path = $checkout . '/' . $file;
        if (!array_key_exists($path, $this->files)) {
            $size = is_file($path) ? filesize($path) : false;
            $content = $size === false || $size > self::MAX_BYTES ? false : file_get_contents($path);
            $this->files[$path] = $content === false
                ? null
                : array_map(static fn (string $line): string => rtrim($line, "\r"), explode("\n", mb_scrub($content, 'UTF-8')));
        }

        return $this->files[$path];
    }

    /**
     * The same lines for a record that only has to know a line again. It must not hold their text: a line that an
     * analyzer names may be a password. A line without a letter or digit stays as it is, because it says nothing.
     *
     * @return list<string>|null
     */
    public function hashed(string $checkout, string $file): ?array
    {
        $path = $checkout . '/' . $file;
        if (!array_key_exists($path, $this->hashed)) {
            $lines = $this->of($checkout, $file);
            $this->hashed[$path] = $lines === null ? null : array_map(static fn (string $line): string => preg_match('/[\pL\pM\pN_]/u', $line) === 1 ? hash('sha256', $line) : $line, $lines);
        }

        return $this->hashed[$path];
    }

    /**
     * "file:line" for a person, with what happened to the line since.
     *
     * @param array<string, mixed> $row with file, line, current_line and place
     */
    public static function placeText(array $row): string
    {
        return TerminalText::line((string) $row['file']) . ':' . ($row['current_line'] ?? $row['line'] ?? '?') . match ($row['place']) {
            LineAnchor::MOVED => ' (was line ' . $row['line'] . ')',
            LineAnchor::CHANGED => ' (this line was changed or removed since)',
            LineAnchor::MISSING => ' (the file is gone)',
            'removed' => ' (old number of a line the change removed)',
            default => '',
        };
    }
}
