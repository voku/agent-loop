<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Throwable;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Workflow\Transparency\ApprovedScope;
use voku\AgentMap\Discovery\ImpactAnalyzer;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\Language\PhpLanguage;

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

    /** Steps from a changed file to its users. Who uses those is not named, only reported as `truncated`. */
    private const int DEPTH = 2;

    private const int MAXIMUM_NODES = 60;

    public function __construct(private string $rootPath)
    {
    }

    /**
     * `map` is `current`, `stale` (files changed since it was built), `missing` or `unreadable`. Only the first two have
     * entries. `mapped` counts the files the map covers; no other file can be named. `files` counts those the map can answer
     * for: who uses a file it holds only for PHP and when built with types, of others who extends or implements a type in it.
     * With `files: 0` nothing is known about the path. An answer for some files of a path only is `uncertain`.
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
            [$entries, $truncated] = $this->entries($index, $scope);

            return [
                'map' => $index->staleEntries() === [] ? 'current' : 'stale',
                'mapped' => count($index->files),
                'entries' => $entries,
                'outside' => self::sorted(array_merge(...array_column($entries, 'outside'))),
                'truncated' => $truncated,
            ];
        } catch (Throwable) {
            return ['map' => 'unreadable', ...$none];
        }
    }

    /**
     * @param list<string> $scope
     *
     * @return array{list<ReachEntry>, bool} the second one tells whether all entries together can miss a file
     */
    private function entries(AgentMapIndex $index, array $scope): array
    {
        $approved = ApprovedScope::fromEntries($scope);
        $analyzer = new ImpactAnalyzer();
        $typed = !str_ends_with($index->backend, '+structural-only');
        $left = self::MAXIMUM_FILES;
        $entries = $near = $beyond = [];
        $limited = false;
        foreach ($scope as $path) {
            $own = ApprovedScope::fromEntries([$path]);
            $answers = [];
            foreach ($index->files as $file) {
                if ($own->contains($file->path)) {
                    $answers[$file->path] = $typed && $file->language === PhpLanguage::NAME;
                }
            }
            $looked = array_slice($answers, 0, $left, true);
            $left -= count($looked);
            $reached = $found = $further = [];
            $uncertain = in_array(false, $answers, true);
            $truncated = count($looked) < count($answers);
            foreach (array_keys($looked) as $file) {
                foreach ($analyzer->forFile($index, $file, self::DEPTH, self::MAXIMUM_NODES)->impacts as $impact) {
                    $reached[] = $impact->node->file;
                    $uncertain = $uncertain || $impact->uncertain;
                    $answers[$file] = true;
                    $found[$impact->node->id] = true;
                }
                $deeper = $analyzer->forFile($index, $file, self::DEPTH + 1, self::MAXIMUM_NODES);
                $truncated = $truncated || $deeper->truncated;
                foreach ($deeper->impacts as $impact) {
                    // A file of the scope is looked up itself, so its users are not missed.
                    if ($impact->depth > self::DEPTH && !$approved->contains($impact->node->file)) {
                        $further[$impact->node->id] = true;
                    }
                }
            }
            $limited = $limited || $truncated;
            $near += $found;
            $beyond += $further;
            $parts = $approved->partition(self::sorted($reached));
            $entries[] = [
                'path' => $path,
                'files' => count(array_filter($answers)),
                'analysed' => count(array_filter(array_intersect_key($answers, $looked))),
                'inside' => count($parts['inside']),
                'outside' => $parts['outside'],
                'uncertain' => $uncertain && in_array(true, $answers, true),
                'truncated' => $truncated || array_diff_key($further, $found) !== [],
            ];
        }

        return [$entries, $limited || array_diff_key($beyond, $near) !== []];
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
