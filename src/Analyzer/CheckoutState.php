<?php

declare(strict_types=1);

namespace voku\AgentLoop\Analyzer;

use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\ProjectLayout;

/** Tells whether the files of a checkout are still the ones an analyzer read. */
final class CheckoutState
{
    /** @var array<string, array{digest: string, newest: int}|null> */
    private array $now = [];

    /**
     * What to compare with later, from before an analyzer starts. Times of files are whole seconds: when one was saved
     * in this second, the next one is awaited, so that a file saved from now on always has a time of its own.
     *
     * @return array{string|null, int} a digest of the files, null without Git, and the first second in which a saved
     *     file is a later one
     */
    public static function before(string $workspace): array
    {
        $state = self::read($workspace);
        if ($state === null) {
            // Without the files nobody knows what to wait for.
            return [null, time() + 1];
        }
        while ($state['newest'] === time()) {
            usleep(20_000);
        }

        return [$state['digest'], time()];
    }

    /** Whether a file was changed, added or removed since. Null when nobody can say. A commit changes no file. */
    public function changedSince(string $workspace, int $started, ?string $files): ?bool
    {
        if (!array_key_exists($workspace, $this->now)) {
            $this->now[$workspace] = self::read($workspace);
        }
        $now = $this->now[$workspace];

        return $now === null || $files === null ? null : $now['digest'] !== $files || $now['newest'] >= $started;
    }

    /** @return array{digest: string, newest: int}|null */
    private static function read(string $workspace): ?array
    {
        $files = GitWorkTree::files($workspace);
        if ($files === null) {
            return null;
        }
        $newest = 0;
        $present = [];
        foreach ($files as $file) {
            if (str_starts_with($file, dirname(ProjectLayout::CONFIG_RELATIVE) . '/') || !file_exists($workspace . '/' . $file)) {
                continue;
            }
            $path = $workspace . '/' . $file;
            $present[] = $file . "\0" . filesize($path) . "\0" . filemtime($path);
            $newest = max($newest, (int) filemtime($path));
        }
        sort($present, SORT_STRING);

        return ['digest' => hash('sha256', implode("\0", $present)), 'newest' => $newest];
    }
}
