<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Throwable;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Workflow\Transparency\ApprovedScope;
use voku\AgentMap\Discovery\ImpactAnalyzer;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\IndexReader;

/**
 * Which files outside the scope of a Contract can notice a change inside it.
 *
 * agent-map answers what depends on a file, ApprovedScope what is inside. This is an observation about the code, never a
 * verdict on the Contract: the map is bounded, can be behind the files, and knows no path that does not exist yet.
 *
 * @phpstan-type ReachEntry array{path: string, files: int, analysed: int, inside: int, outside: list<string>, uncertain: bool, truncated: bool}
 */
final readonly class ContractReach
{
    /** Files whose dependents are looked up for one Contract; each costs a walk through the whole map. */
    public const int MAXIMUM_FILES = 40;

    private const int DEPTH = 2;

    private const int MAXIMUM_NODES = 60;

    public function __construct(private string $rootPath)
    {
    }

    /**
     * `map` is `current`, `stale` (files changed since it was built), `missing` or `unreadable`. Only the first two have
     * entries. `mapped` counts the files the map covers; no other file can be named. An entry with `files: 0` is a path the
     * map does not know, which does not mean that nothing depends on it.
     *
     * @param list<string> $scope
     *
     * @return array{map: 'current'|'stale'|'missing'|'unreadable', mapped: int, entries: list<ReachEntry>, outside: list<string>, truncated: bool}
     */
    public function of(array $scope): array
    {
        $none = ['mapped' => 0, 'entries' => [], 'outside' => [], 'truncated' => false];
        try {
            $path = (new ProjectLayout($this->rootPath))->mapIndex();
            if (!is_file($path)) {
                return ['map' => 'missing', ...$none];
            }
            $index = (new IndexReader())->readForRoot($path, $this->rootPath);
            $entries = $this->entries($index, $scope);

            return [
                'map' => $index->staleEntries() === [] ? 'current' : 'stale',
                'mapped' => count($index->files),
                'entries' => $entries,
                'outside' => self::sorted(array_merge(...array_column($entries, 'outside'))),
                'truncated' => in_array(true, array_column($entries, 'truncated'), true),
            ];
        } catch (Throwable) {
            return ['map' => 'unreadable', ...$none];
        }
    }

    /**
     * @param list<string> $scope
     *
     * @return list<ReachEntry>
     */
    private function entries(AgentMapIndex $index, array $scope): array
    {
        $approved = ApprovedScope::fromEntries($scope);
        $analyzer = new ImpactAnalyzer();
        $left = self::MAXIMUM_FILES;
        $entries = [];
        foreach ($scope as $path) {
            $own = ApprovedScope::fromEntries([$path]);
            $files = [];
            foreach ($index->files as $file) {
                if ($own->contains($file->path)) {
                    $files[] = $file->path;
                }
            }
            $analysed = array_slice($files, 0, $left);
            $left -= count($analysed);
            $reached = [];
            $uncertain = false;
            $truncated = count($analysed) < count($files);
            foreach ($analysed as $file) {
                $report = $analyzer->forFile($index, $file, self::DEPTH, self::MAXIMUM_NODES);
                $truncated = $truncated || $report->truncated;
                foreach ($report->impacts as $impact) {
                    $reached[] = $impact->node->file;
                    $uncertain = $uncertain || $impact->uncertain;
                }
            }
            $parts = $approved->partition(self::sorted($reached));
            $entries[] = [
                'path' => $path,
                'files' => count($files),
                'analysed' => count($analysed),
                'inside' => count($parts['inside']),
                'outside' => $parts['outside'],
                'uncertain' => $uncertain,
                'truncated' => $truncated,
            ];
        }

        return $entries;
    }

    /**
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private static function sorted(array $paths): array
    {
        $paths = array_values(array_unique($paths));
        sort($paths, SORT_STRING);

        return $paths;
    }
}
