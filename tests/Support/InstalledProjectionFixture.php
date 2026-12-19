<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Support;

use RuntimeException;
use voku\AgentLoop\Init\InitSyncManifest;

/**
 * Leaves one installed managed file and its manifest record as an install by another agent-loop version would have:
 * the file holds the given content, and the manifest records that content as what the install wrote. The recorded
 * source stays, so the entry differs from today's install only in how it was rendered.
 */
final class InstalledProjectionFixture
{
    /** @param string|null $file the file inside an entry that is a directory (a skill); null for an entry that is a file */
    public static function installedAs(string $targetRoot, string $entry, string $content, ?string $file = null): void
    {
        if (file_put_contents($targetRoot . '/' . $entry . ($file === null ? '' : '/' . $file), $content) === false) {
            throw new RuntimeException('Unable to rewrite installed entry ' . $entry);
        }

        $manifestPath = $targetRoot . '/' . InitSyncManifest::fileName();
        $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || !is_array($manifest['entries'] ?? null)) {
            throw new RuntimeException('Unexpected manifest shape: ' . $manifestPath);
        }
        $recorded = false;
        foreach ($manifest['entries'] as $index => $record) {
            if (is_array($record) && ($record['target'] ?? null) === $entry) {
                $manifest['entries'][$index]['representation_sha256'] = InitSyncManifest::representationDigest($targetRoot, $entry);
                $recorded = true;
            }
        }
        if (!$recorded) {
            throw new RuntimeException('No manifest record for ' . $entry);
        }
        file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
    }

    /** The installed Claude role file without its `tools:` frontmatter line, as agent-loop 0.21.63 rendered it. */
    public static function withoutClaudeToolsLine(string $targetRoot, string $entry): void
    {
        $content = (string) file_get_contents($targetRoot . '/' . $entry);
        $older = (string) preg_replace('/^tools: .*\n/m', '', $content, 1);
        if ($older === $content) {
            throw new RuntimeException($entry . ' carries no tools line to remove.');
        }
        self::installedAs($targetRoot, $entry, $older);
    }
}
