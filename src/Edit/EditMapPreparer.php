<?php

declare(strict_types=1);

namespace voku\AgentLoop\Edit;

use RuntimeException;
use Throwable;
use voku\AgentLoop\Map\ProjectMapBuilder;
use voku\AgentLoop\ProjectLayout;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\Index\SemanticScope;
use voku\AgentMap\Language\Languages;
use voku\AgentMap\Language\PhpLanguage;
use voku\AgentMap\MapArtifactPaths;
use voku\AgentMap\Prepare\MapPreparationException;
use voku\AgentMap\Prepare\MapPreparationRequest;
use voku\AgentMap\Prepare\MapPreparationService;

final readonly class EditMapPreparer implements EditMapProvider
{
    public function __construct(
        private MapPreparationService $maps = new MapPreparationService(),
        private IndexReader $reader = new IndexReader(),
    ) {
    }

    public function prepare(EditRequest $request): AgentMapIndex
    {
        $this->assertPhpTarget($request->target);
        if (is_file($request->mapIndex)) {
            // Checked before any rebuild: rebuilding here is PHP-only and would replace a map
            // that indexes another language with one that silently lacks those files.
            $this->assertPhpOnlyMap($request->mapIndex);
        }

        if ($request->forceMapRebuild || !is_file($request->mapIndex)) {
            if (!$request->allowMapRebuild) {
                throw new RuntimeException('Agent map is missing and automatic rebuilding is disabled: ' . $request->mapIndex);
            }
            $map = $this->build($request);
        } else {
            $map = $this->reader->read($request->mapIndex);
        }

        $runtimeMap = $this->withRuntimeRoot($map, $request->mapRoot);
        $stale = $runtimeMap->staleEntries();
        if ($stale !== []) {
            if (!$request->allowMapRebuild) {
                throw new RuntimeException($this->staleMessage('Agent map is stale and automatic rebuilding is disabled.', $stale));
            }
            $scope = $request->mapScopeProvided ? null : ProjectMapBuilder::scopeOfDirectories($runtimeMap);
            $runtimeMap = $this->withRuntimeRoot($this->build($request, $scope), $request->mapRoot);
            $stale = $runtimeMap->staleEntries();
            if ($stale !== []) {
                throw new RuntimeException($this->staleMessage('Agent map remains stale after rebuilding.', $stale));
            }
        }

        // Resolve before publishing recall artifacts so missing, ambiguous, and
        // conflicted targets fail at the deterministic repository boundary.
        try {
            $runtimeMap->resolveMethod($request->target);

            return $runtimeMap;
        } catch (RuntimeException $exception) {
            $scope = $runtimeMap->fingerprint?->semanticScope;
            $taskFiles = ProjectMapBuilder::scopeOfSingleFiles($runtimeMap);
            if ($scope === null || $this->indexesClassOf($runtimeMap, $request->target, $taskFiles !== [])) {
                throw $exception;
            }
            $excluded = $scope->excludes === [] ? '' : "\nThe map leaves out " . implode(' and ', $scope->excludes) . '. If the class is there, use --rebuild-map without --map-exclude.';
            if ($scope->paths === [] || in_array('.', $scope->paths, true)) {
                throw new RuntimeException($exception->getMessage() . $excluded, 0, $exception);
            }
            // Preparing a task without a map indexes the files of that task only. An edit elsewhere then needs the map
            // it would have built itself. A map of directories was built on purpose, so it is not widened here.
            if (!$request->allowMapRebuild || $taskFiles === []) {
                throw new RuntimeException($exception->getMessage() . "\n" . $this->scopeHint($runtimeMap, $scope) . $excluded, 0, $exception);
            }
        }

        $runtimeMap = $this->withRuntimeRoot($this->build($request), $request->mapRoot);
        $runtimeMap->resolveMethod($request->target);

        return $runtimeMap;
    }

    /**
     * Whether the map holds the class, so that a target that does not resolve is not merely outside the map. In a map
     * of single files a short name proves nothing: the project may have another class of that name.
     */
    private function indexesClassOf(AgentMapIndex $map, string $target, bool $singleFiles): bool
    {
        $class = ltrim(explode('::', $target, 2)[0], '\\');
        $short = !str_contains($class, '\\');
        if ($short && $singleFiles) {
            return false;
        }
        foreach ($map->files as $file) {
            foreach ($file->symbols as $symbol) {
                if (in_array($symbol->kind, ['class', 'interface', 'trait', 'enum'], true)
                    && (ltrim($symbol->fqn, '\\') === $class || ($short && $symbol->name === $class))) {
                    return true;
                }
            }
        }

        return false;
    }

    /** The command replaces the map, so it repeats what the map was built with. */
    private function scopeHint(AgentMapIndex $map, SemanticScope $scope): string
    {
        $hint = 'The map covers only ' . implode(', ', $scope->paths) . '. For a class elsewhere, name its directory as well: ';
        $paths = implode(',', $scope->paths);
        if (preg_match('~^[A-Za-z0-9_./,-]+$~', $paths) !== 1 || $scope->scanDirectories !== []) {
            return $hint . 'rebuild the map with `agent-loop map build`, its present options and that directory.';
        }
        $configuration = ProjectMapBuilder::explicitPhpStanConfiguration($map);

        return $hint . '--rebuild-map --map-paths=' . $paths . ',<directory>'
            . implode('', array_map(static fn (string $exclude): string => ' --map-exclude=' . escapeshellarg($exclude), $scope->excludes))
            . ($configuration === null ? '' : ' --phpstan-config=' . escapeshellarg($configuration)) . '.';
    }

    /**
     * Full rebuild of the given scope, else of the requested one, through the Map owner; the shared
     * index is only replaced after the new map was built completely.
     *
     * Without a selected configuration (--phpstan-config or `map.phpstan_config`) a map built on an
     * explicit PHPStan configuration is refused instead of being rebuilt on the default one.
     */
    private function build(EditRequest $request, ?SemanticScope $scope = null): AgentMapIndex
    {
        if ($request->phpStanConfiguration === null) {
            $this->assertDefaultConfigurationRebuildAllowed($request->mapIndex);
        }

        try {
            return $this->maps->rebuild(new MapPreparationRequest(
                root: $request->mapRoot,
                indexPath: $request->mapIndex,
                outputPath: $request->mapIndex,
                format: str_ends_with(strtolower($request->mapIndex), '.toon') ? 'toon' : 'json',
                paths: $scope->paths ?? $request->mapPaths,
                pathsProvided: true,
                scanPaths: $scope->scanDirectories ?? [],
                scanPathsProvided: $scope !== null,
                excludes: $scope->excludes ?? $request->mapExcludes,
                excludesProvided: true,
                backend: 'auto',
                phpStanConfig: $request->phpStanConfiguration,
                phpStanMemoryLimit: $request->phpStanMemoryLimit,
                artifacts: MapArtifactPaths::forProject($request->mapRoot, (new ProjectLayout($request->projectRoot))->mapRoot()),
            ))->index;
        } catch (MapPreparationException $exception) {
            throw new RuntimeException($exception->getMessage() . ' Recovery: ' . $exception->recoveryCommand, 0, $exception);
        }
    }

    private function assertDefaultConfigurationRebuildAllowed(string $mapIndex): void
    {
        if (!is_file($mapIndex)) {
            return;
        }
        try {
            $existing = $this->reader->readSections($mapIndex, ['fingerprint']);
        } catch (Throwable) {
            return; // An unreadable map records no configuration; the rebuild reports what it can.
        }

        $configuration = ProjectMapBuilder::explicitPhpStanConfiguration($existing);
        if ($configuration === null) {
            return;
        }

        throw new RuntimeException(
            'Cannot rebuild ' . $mapIndex . ' on the default PHPStan configuration: the map was built with '
            . ($configuration === '<original-phpstan-config>'
                ? 'an explicit or unknown PHPStan configuration it does not name'
                : 'the PHPStan configuration ' . $configuration)
            . ', and Loop never selects a configuration on its own. Existing map was left untouched.'
            . ' Recovery: rerun the edit with --phpstan-config=' . escapeshellarg($configuration)
            . ' (if you trust that configuration), or set map.phpstan_config in ' . ProjectLayout::CONFIG_RELATIVE
            . ' so the edit selects it.',
        );
    }

    /**
     * Deterministic edit is a PHP method contract. agent-map names a symbol of another language
     * `<file>#<Name>`; such a target is refused here instead of failing later as "not found".
     */
    private function assertPhpTarget(string $target): void
    {
        $separator = strpos($target, '#');
        $language = $separator === false ? null : Languages::known()->ofPath(substr($target, 0, $separator))?->name();
        if ($language !== null && $language !== PhpLanguage::NAME) {
            throw new RuntimeException(
                'agent-loop edit supports PHP methods only; "' . $target . '" names a ' . $language
                . ' symbol. Edit that file directly within the governed Contract scope instead.',
            );
        }
    }

    private function assertPhpOnlyMap(string $mapIndex): void
    {
        try {
            $backend = $this->reader->readSections($mapIndex, ['files'])->backend;
        } catch (Throwable) {
            return; // An unreadable map stays the existing read/rebuild path's to report.
        }

        $languages = AgentMapBuilder::languagesForBackend($backend);
        if ($languages !== [PhpLanguage::NAME]) {
            throw new RuntimeException(
                'agent-loop edit supports PHP-only maps; ' . $mapIndex . ' indexes ' . implode(', ', $languages)
                . ' (backend "' . $backend . '"). Its map refresh and method resolution do not cover those files.'
                . ' Pass --map-index with a separate path to let the edit build its own PHP-only map,'
                . ' or edit the file directly within the governed Contract scope.',
            );
        }
    }

    private function withRuntimeRoot(AgentMapIndex $map, string $root): AgentMapIndex
    {
        if (rtrim(str_replace('\\', '/', $map->root), '/') === rtrim(str_replace('\\', '/', $root), '/')) {
            return $map;
        }

        return new AgentMapIndex(
            schemaVersion: $map->schemaVersion,
            root: rtrim(str_replace('\\', '/', $root), '/'),
            backend: $map->backend,
            files: $map->files,
            relations: $map->relations,
            diagnostics: $map->diagnostics,
            fingerprint: $map->fingerprint,
        );
    }

    /**
     * @param list<array{path: string, reason: string}> $stale
     */
    private function staleMessage(string $message, array $stale): string
    {
        $lines = [$message];
        foreach (array_slice($stale, 0, 20) as $entry) {
            $lines[] = '- ' . $entry['path'] . ' (' . $entry['reason'] . ')';
        }
        if (count($stale) > 20) {
            $lines[] = '- … and ' . (count($stale) - 20) . ' more';
        }

        return implode("\n", $lines);
    }
}
