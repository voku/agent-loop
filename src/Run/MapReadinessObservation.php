<?php

declare(strict_types=1);

namespace voku\AgentLoop\Run;

use voku\AgentLoop\ProjectLayout;
use voku\AgentMap\Inspect\MapReadiness;
use voku\AgentMap\Inspect\MapReadinessInspector;
use voku\AgentMap\MapArtifactPaths;

/**
 * The code map state that one `enter` or `finish` call reports (agent-map#257).
 *
 * An observation compares every indexed file with the map. One front-door call projects the Run manifest many
 * times, through several owners, while nothing changes the files in between; inside during() those projections
 * share one observation. A step that may change files or the map calls forget() or observe(). Outside during()
 * every reading is fresh, and nothing outlives the call.
 */
final class MapReadinessObservation
{
    /** @var array<string, MapReadiness|null> root path of a running call => its current observation */
    private static array $shared = [];

    /**
     * @param callable(): int $operation
     */
    public static function during(string $rootPath, callable $operation): int
    {
        if (array_key_exists($rootPath, self::$shared)) {
            return $operation();
        }
        self::$shared[$rootPath] = null;
        try {
            return $operation();
        } finally {
            unset(self::$shared[$rootPath]);
        }
    }

    /** The observation of the running call; a fresh one when there is none. For reports, never for a gate. */
    public static function current(string $rootPath): MapReadiness
    {
        return self::$shared[$rootPath] ?? self::observe($rootPath);
    }

    /** Always compares the files again; the running call then reports this state. */
    public static function observe(string $rootPath): MapReadiness
    {
        $readiness = (new MapReadinessInspector())->inspect(
            MapArtifactPaths::forProject($rootPath, (new ProjectLayout($rootPath))->mapRoot()),
            false,
        );
        if (array_key_exists($rootPath, self::$shared)) {
            self::$shared[$rootPath] = $readiness;
        }

        return $readiness;
    }

    /** After a step that may have changed files or the map: the next reading compares again. */
    public static function forget(string $rootPath): void
    {
        if (array_key_exists($rootPath, self::$shared)) {
            self::$shared[$rootPath] = null;
        }
    }
}
