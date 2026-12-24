<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use stdClass;

/**
 * The `paths` section of the init config: the single key list and a content-keyed read.
 *
 * ProjectLayout resolves a configured path for every state location it answers, and a
 * read projection over a few hundred tasks asks it thousands of times. The section is a
 * pure function of the file bytes, so it is parsed once per distinct content: an edited
 * file has different bytes and is parsed again, so no reader ever sees a stale answer.
 */
final class InitWorkflowPaths
{
    /** @var list<string> */
    public const array KEYS = [
        'skills_root',
        'subagents_root',
        'codex_hooks_root',
        'claude_hooks_root',
        'tools_root',
        // Workflow state locations. state_root moves the whole state tree
        // at once, not the configuration files in `.agent-loop/`; the rest
        // override one branch of it independently, which is what a project
        // that grew its own conventions actually needs.
        'state_root',
        'board_root',
        'sessions_root',
        'learning_root',
        'recall_root',
        'map_root',
    ];

    private const int MAX_CACHED_CONTENTS = 16;

    /** @var array<string, array<string, string>> */
    private static array $parsed = [];

    /** @return array<string, string> */
    public static function fromDecoded(mixed $paths): array
    {
        $result = [];
        if (!is_array($paths)) {
            return $result;
        }
        foreach (self::KEYS as $key) {
            $value = $paths[$key] ?? null;
            if (is_string($value) && $value !== '') {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * The configured paths of one config file; empty when it is absent or not a JSON object,
     * exactly as InitConfigLoader::load() reports them.
     *
     * @return array<string, string>
     */
    public static function read(string $absoluteConfigPath): array
    {
        if (!is_file($absoluteConfigPath)) {
            return [];
        }
        $content = file_get_contents($absoluteConfigPath);
        if (!is_string($content)) {
            return [];
        }

        $key = $absoluteConfigPath . "\0" . hash('xxh128', $content);
        if (array_key_exists($key, self::$parsed)) {
            return self::$parsed[$key];
        }

        $shape = json_decode($content);
        $decoded = json_decode($content, true);
        $paths = $shape instanceof stdClass && is_array($decoded) ? self::fromDecoded($decoded['paths'] ?? null) : [];
        if (count(self::$parsed) >= self::MAX_CACHED_CONTENTS) {
            self::$parsed = [];
        }
        self::$parsed[$key] = $paths;

        return $paths;
    }
}
