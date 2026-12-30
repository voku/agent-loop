<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** A project-local ignore projection. The Git index and rules outside the managed block are not owned here. */
final readonly class ManagedAssetGitignore
{
    private const string BEGIN = '# agent-loop:generated-assets:begin';
    private const string END = '# agent-loop:generated-assets:end';

    private function __construct(
        private string $path,
        private ?string $before,
        private string $after,
    ) {
    }

    /**
     * @param array<string, ManagedAssetSource> $sources target entry => source
     * @param array<string, true> $adopted
     */
    public static function plan(string $targetRoot, array $sources, array $adopted, bool $directories): self
    {
        $path = $targetRoot . '/.gitignore';
        $before = self::read($path);
        $paths = [];
        $allReproducible = true;
        foreach ($sources as $entry => $source) {
            if ($source->reference === null || !FirstPartyPackageCatalog::isFirstPartyOwner($source->owner) || isset($adopted[$entry])) {
                $allReproducible = false;
                continue;
            }

            if (!$directories) {
                $paths[] = $entry;
                continue;
            }

            // Ignore only package files, not unrelated additions within an installed skill directory.
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($source->path, RecursiveDirectoryIterator::SKIP_DOTS),
            );
            foreach ($files as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile()) {
                    $relative = substr($file->getPathname(), strlen($source->path) + 1);
                    $paths[] = $entry . '/' . (\DIRECTORY_SEPARATOR === '\\' ? str_replace('\\', '/', $relative) : $relative);
                }
            }
        }
        // A mixed manifest records local or adopted ownership, and remains visible.
        if ($allReproducible) {
            $paths[] = InitSyncManifest::fileName();
        }
        sort($paths, SORT_STRING);

        $rules = array_map(self::literalRule(...), $paths);
        $after = self::merge($before ?? '', $rules, $path);

        return new self($path, $before, $after);
    }

    public function apply(bool $dryRun): void
    {
        if (($this->before ?? '') === $this->after) {
            return;
        }
        if ($dryRun) {
            echo '[DRY-RUN] generated assets: update ' . $this->path . "\n";

            return;
        }
        $directory = realpath(dirname($this->path));
        if ($directory === false) {
            throw new InvalidArgumentException('Unable to resolve generated asset ignore directory: ' . $this->path);
        }
        // tempnam starts with a private file, even when existing user rules are private and the umask is permissive.
        $temporary = tempnam($directory, '.agent-loop-ignore-');
        if ($temporary === false) {
            throw new InvalidArgumentException('Unable to create temporary generated asset ignore file: ' . $this->path);
        }
        $previous = $temporary . '.previous';
        $published = false;
        try {
            if (dirname($temporary) !== $directory) {
                throw new InvalidArgumentException('Temporary generated asset ignore file escaped its target directory: ' . $temporary);
            }
            if (file_put_contents($temporary, $this->after, LOCK_EX) !== strlen($this->after)) {
                throw new InvalidArgumentException('Unable to write generated asset ignore rules: ' . $temporary);
            }
            if (realpath(dirname($this->path)) !== $directory || self::read($this->path) !== $this->before) {
                throw new InvalidArgumentException('Ignore file changed while projecting assets: ' . $this->path);
            }
            $permissions = $this->before === null ? 0o666 & ~umask() : fileperms($this->path);
            if ($permissions === false || !chmod($temporary, $permissions & 0o777)) {
                throw new InvalidArgumentException('Unable to preserve generated asset ignore permissions: ' . $this->path);
            }
            // An editor can save after the comparison above. So the file is moved away and compared again, and the new one is
            // only put there if no other file has appeared.
            if ($this->before !== null && !rename($this->path, $previous)) {
                throw new InvalidArgumentException('Unable to publish generated asset ignore rules: ' . $this->path);
            }
            $published = ($this->before === null || self::read($previous) === $this->before) && self::putIfAbsent($temporary, $this->path);
            if (!$published) {
                throw new InvalidArgumentException('Ignore file changed while projecting assets: ' . $this->path);
            }
        } finally {
            $isAway = file_exists($previous) || is_link($previous);
            if ($isAway && !$published && !self::putIfAbsent($previous, $this->path)) {
                unlink($temporary);
                throw new InvalidArgumentException('Ignore file changed while projecting assets: ' . $this->path . '. Its earlier content is in ' . $previous);
            }
            $leftover = array_filter([$temporary, $previous], static fn (string $file): bool => is_file($file) && !unlink($file));
            if ($leftover !== []) {
                throw new InvalidArgumentException('Unable to remove temporary generated asset ignore rules: ' . implode(', ', $leftover));
            }
        }
        echo '[OK] generated assets: updated ' . $this->path . "\n";
    }

    /** Unlike rename(), link() does not replace a file. Where the file system has no links, a small gap after the check remains. */
    private static function putIfAbsent(string $from, string $to): bool
    {
        if (@link($from, $to)) {
            return true;
        }
        clearstatcache(true, $to);

        return !file_exists($to) && !is_link($to) && rename($from, $to);
    }

    private static function literalRule(string $path): string
    {
        if (str_contains($path, "\n") || str_contains($path, "\r")) {
            throw new InvalidArgumentException('Generated asset path contains a line break.');
        }

        return '/' . strtr($path, [
            '\\' => '\\\\',
            '*' => '\\*',
            '?' => '\\?',
            '[' => '\\[',
            ']' => '\\]',
            '#' => '\\#',
            '!' => '\\!',
            ' ' => '\\ ',
            "\t" => "\\\t",
        ]);
    }

    private static function read(string $path): ?string
    {
        clearstatcache(true, $path);
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new InvalidArgumentException('Refusing non-regular generated asset ignore file: ' . $path);
        }
        if (!is_file($path)) {
            return null;
        }
        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            throw new InvalidArgumentException('Unable to read generated asset ignore file: ' . $path);
        }

        return $contents;
    }

    /** @param list<string> $rules */
    private static function merge(string $before, array $rules, string $path): string
    {
        $prefix = str_starts_with($before, "\xEF\xBB\xBF") ? "\xEF\xBB\xBF" : '';
        $before = substr($before, strlen($prefix));
        $begin = substr_count($before, self::BEGIN);
        $end = substr_count($before, self::END);
        $pattern = '/^' . preg_quote(self::BEGIN, '/') . '\r?\n.*?^' . preg_quote(self::END, '/') . '(?:\r?\n|\z)/ms';
        if ($begin !== $end || $begin > 1 || ($begin === 1 && preg_match($pattern, $before) !== 1)) {
            throw new InvalidArgumentException('Malformed generated asset ignore markers: ' . $path);
        }
        $block = $rules === [] ? '' : implode("\n", [
            self::BEGIN,
            '# Regenerate with agent-loop setup install-assets --agent=<host>.',
            ...$rules,
            self::END,
            '',
        ]);
        if ($begin === 0) {
            // Existing explicit rules follow the defaults and can override them.
            return $prefix . $block . $before;
        }
        $after = preg_replace_callback($pattern, static fn (): string => $block, $before, 1);
        if ($after === null) {
            throw new InvalidArgumentException('Unable to replace generated asset ignore markers: ' . $path);
        }

        return $prefix . $after;
    }
}
