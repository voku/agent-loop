<?php

declare(strict_types=1);

namespace voku\AgentLoop\Map;

use RuntimeException;
use Throwable;
use voku\AgentLoop\Init\InitMapSettings;
use voku\AgentLoop\ProjectLayout;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Build\StructuralOnlySemanticAnalyzer;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\Index\IndexWriter;
use voku\AgentMap\Index\SemanticScope;
use voku\AgentMap\IO\PhpFileFinder;
use voku\AgentMap\IO\SourceLanguage;
use voku\AgentMap\MapArtifactPaths;
use voku\AgentMap\Prepare\MapPreparationService;

/**
 * Loop's map preparation using a project's declared languages and `map.paths` scope.
 *
 * agent-map owns what a language is, which files belong to it, how they are parsed and when a
 * map is stale. Its incremental `prepare`/`refresh` cover PHP-only maps and refuse every other
 * one, so wherever Loop would refresh such a map it asks the owner for a full build instead,
 * through `AgentMapBuilder::forLanguages()`. Nothing here parses source or decides currentness.
 *
 * A PHPStan map built on an explicit configuration is rebuilt only with the configuration the
 * project selected (`map.phpstan_config`); without one the build refuses instead of replacing it
 * with a map built on PHPStan's default configuration. Loop never selects a configuration itself.
 */
final readonly class ProjectMapBuilder
{
    /**
     * @param list<string> $languages agent-map `SourceLanguage` names
     * @param list<string> $paths project-relative paths declared in init config
     * @param string|null $phpStanConfig project-relative PHPStan configuration declared in init config
     */
    public function __construct(
        private string $rootPath,
        private array $languages,
        private array $paths = [],
        private ?string $phpStanConfig = null,
    ) {
    }

    public static function forProject(string $rootPath): self
    {
        $layout = new ProjectLayout($rootPath);

        return new self($rootPath, $layout->mapLanguages(), $layout->mapPaths(), $layout->mapPhpStanConfig());
    }

    /**
     * The configuration a recovery has to select for a PHPStan map that was not built on PHPStan's
     * default configuration: the path the map recorded while that file exists, else
     * `<original-phpstan-config>`, which the reader replaces with the original file. Null for a
     * structural map or one built on the default configuration.
     *
     * The recorded path is only named, never used: PHPStan configuration is executable project input.
     */
    public static function explicitPhpStanConfiguration(AgentMapIndex $map): ?string
    {
        if ($map->backend !== 'phpstan' && !str_ends_with($map->backend, '+phpstan')) {
            return null;
        }
        if ($map->fingerprint?->phpStanConfigSha256 === MapPreparationService::defaultConfigurationHash()) {
            return null;
        }

        $recorded = $map->fingerprint?->phpStanConfigPath;

        return $recorded !== null && MapPreparationService::recordedConfigurationHash($map) !== null
            ? $recorded
            : '<original-phpstan-config>';
    }

    /**
     * The files of a map that was built from single files alone, which is what preparing a task does when the project
     * has no map; empty for a map that covers a directory or does not record its scope. A recorded file that was
     * renamed or deleted since then is not in the map any more and makes no directory of it.
     *
     * @return list<string>
     */
    public static function scopeOfSingleFiles(AgentMapIndex $map): array
    {
        $files = [];
        foreach ($map->fingerprint->semanticScope->paths ?? [] as $path) {
            if ($map->file($path) !== null) {
                $files[] = $path;
            } elseif (SourceLanguage::ofPath($path) === null) {
                return [];
            }
        }

        return $files;
    }

    /** The paths and excludes a map of directories covers; null for a map of single files or without a recorded scope. */
    public static function scopeOfDirectories(AgentMapIndex $map): ?SemanticScope
    {
        return ($map->fingerprint->semanticScope->paths ?? []) === [] || self::scopeOfSingleFiles($map) !== []
            ? null
            : SemanticScope::ofMap($map);
    }

    /** @return list<string> */
    public function languages(): array
    {
        return $this->languages;
    }

    /** @return list<string> */
    public function paths(): array
    {
        return $this->paths;
    }

    /** Whether the declared languages need the owner's full build instead of its PHP-only refresh. */
    public function indexesBeyondPhp(): bool
    {
        return $this->languages !== [SourceLanguage::PHP];
    }

    /**
     * Whether a recorded scope covers a project-relative path.
     *
     * Agent Map intentionally omits root dist/ and build/ TypeScript output unless the scope names
     * those paths explicitly. A recorded dot scope therefore does not prove their coverage.
     */
    public function isCoveredByRecordedScope(string $recordedPath, string $path): bool
    {
        $directory = rtrim($recordedPath, '/');
        if ($directory === '.') {
            return !$this->isImplicitlyExcludedCompiledTypeScriptPath($path)
                && !$this->hasSymlinkBelowRecordedScope($directory, $path);
        }

        if ($path !== $directory && !str_starts_with($path, $directory . '/')) {
            return false;
        }

        // An explicitly recorded alias scope covers itself and its children. A symlink below a
        // broader recorded scope is not traversed by Agent Map and must be added explicitly.
        if ($this->hasSymlinkBelowRecordedScope($directory, $path)) {
            return false;
        }

        if ($this->isImplicitlyExcludedCompiledTypeScriptPath($directory)) {
            return true;
        }

        return !$this->isImplicitlyExcludedCompiledTypeScriptPath($path);
    }

    /** The `--languages` value that reproduces the declaration on the owner's command line. */
    public function languagesOption(): string
    {
        return implode(',', $this->languages);
    }

    /**
     * Whether recorded Map exclusions remove every indexable source file from a project-relative scope.
     *
     * @param list<string> $excludes
     */
    public function isExcludedBy(array $excludes, string $relativePath): bool
    {
        if (InitMapSettings::isAgentMapDefaultExcludedScope($relativePath)) {
            return true;
        }
        if ($excludes === []) {
            return false;
        }

        foreach ($excludes as $pattern) {
            if (!$this->isValidExclusionPattern($pattern)) {
                throw new RuntimeException('The existing map contains an invalid exclusion pattern: ' . $pattern);
            }
        }

        $finder = new PhpFileFinder(SourceLanguage::extensions($this->languages));
        $foundSource = false;
        foreach ($finder->find($this->rootPath, [$relativePath]) as $sourcePath) {
            $foundSource = true;
            $absolutePath = realpath($this->rootPath . DIRECTORY_SEPARATOR . $sourcePath);
            if (!is_string($absolutePath)) {
                return false;
            }
            if (PHP_OS_FAMILY === 'Windows') {
                $absolutePath = str_replace('\\', '/', $absolutePath);
            }

            $excluded = false;
            foreach ($excludes as $pattern) {
                if ($this->matchesExclusion($pattern, $sourcePath) || $this->matchesExclusion($pattern, $absolutePath)) {
                    $excluded = true;

                    break;
                }
            }
            if (!$excluded) {
                return false;
            }
        }

        return $foundSource;
    }

    /**
     * Whether an existing Contract scope file needs a current map before governed preparation.
     *
     * PHP keeps Loop's long-standing rule (`.php`, case-insensitively), so a PHP-only project is
     * judged exactly as before. Every other declared language is judged by the owner's own
     * file-to-language mapping, which also keeps TypeScript declaration files out.
     */
    public function requiresMap(string $relativePath): bool
    {
        if (in_array(SourceLanguage::PHP, $this->languages, true) && str_ends_with(strtolower($relativePath), '.php')) {
            return true;
        }

        $language = SourceLanguage::ofPath($relativePath);

        return $language !== null
            && $language !== SourceLanguage::PHP
            && in_array($language, $this->languages, true);
    }

    /**
     * Fully rebuild the map so that it covers `$scope` in the declared languages.
     *
     * A missing map is built from the scope alone, structurally - the same bound the PHP path
     * uses. An existing map is rebuilt from the scope it recorded plus `$scope`, with the
     * semantic backend it already carries, because a full build replaces the artifact and must
     * not shrink what the project built on purpose. The index is written only after the build
     * succeeded, so a failure leaves the existing artifact untouched.
     *
     * @param list<string> $scope project-relative paths that must be indexed
     */
    public function rebuild(MapArtifactPaths $artifacts, array $scope): AgentMapIndex
    {
        $indexPath = $artifacts->indexJson();
        $scope = array_values(array_unique([...$this->paths, ...$scope]));
        try {
            $existing = $this->existingMap($indexPath);
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'Cannot prepare ' . $indexPath . ': the existing map is unreadable. ' . $exception->getMessage()
                . ' Existing map was left untouched. Recovery: inspect the existing map and restore or explicitly review its recorded scope and exclusions before rebuilding.',
                0,
                $exception,
            );
        }

        $paths = $this->rebuildPaths($existing, $scope);
        foreach ($paths as $requiredPath) {
            if (InitMapSettings::isAgentMapDefaultExcludedScope($requiredPath)) {
                throw new RuntimeException(
                    'Map scope path ' . json_encode($requiredPath) . ' is excluded by agent-map default source exclusions.'
                    . ' Existing map, if any, was left untouched. Remove or replace this map scope.',
                );
            }
        }
        $recorded = $existing?->fingerprint?->semanticScope;
        $recordedExcludes = $recorded !== null ? $recorded->excludes : [];
        $recordedScanDirectories = $recorded !== null ? $recorded->scanDirectories : [];
        if ($recorded !== null) {
            foreach ($scope as $requiredPath) {
                if ($this->isExcludedBy($recorded->excludes, $requiredPath)) {
                    throw new RuntimeException(
                        'Required map scope path ' . json_encode($requiredPath) . ' is excluded by the existing map.'
                        . ' Existing map was left untouched. Review the configured map paths and exclusions together;'
                        . ' change exclusions explicitly if this path is meant to be indexed.',
                    );
                }
            }
        }
        $backend = $this->backendOption($existing);
        // PHPStan is the semantic backend of PHP files only (the owner's own CLI rule); a missing
        // map is built structurally, like the PHP path does.
        $structural = $existing === null || $backend === 'structural';
        $configuration = $this->configurationFor($existing, $backend);
        if (!$structural && !PhpStanSemanticAnalyzer::isAvailable()) {
            throw new RuntimeException(
                'Cannot prepare ' . $indexPath . ': the recorded PHPStan backend is unavailable.'
                . ' Existing map was left untouched. Recovery: ' . $this->buildCommand(
                    $paths,
                    $recordedExcludes,
                    $recordedScanDirectories,
                    $backend,
                    $configuration,
                ),
            );
        }
        if (!$structural && $this->phpStanConfig === null && $configuration !== null) {
            throw new RuntimeException(
                'Cannot prepare ' . $indexPath . ' on the default PHPStan configuration: the map was built with '
                . ($configuration === '<original-phpstan-config>'
                    ? 'an explicit or unknown PHPStan configuration it does not name'
                    : 'the PHPStan configuration ' . $configuration)
                . ', and Loop never selects a configuration on its own. Existing map was left untouched.'
                . ' Recovery: ' . $this->buildCommand($paths, $recordedExcludes, $recordedScanDirectories, $backend, $configuration)
                . ' (if you trust that configuration), or set map.phpstan_config in ' . ProjectLayout::CONFIG_RELATIVE
                . ' so preparation selects it.',
            );
        }

        try {
            $builder = AgentMapBuilder::forLanguages(
                $this->languages,
                $structural ? new StructuralOnlySemanticAnalyzer() : new PhpStanSemanticAnalyzer($artifacts),
                $artifacts,
            );
            // PHP-only automatic preparation previously refused incompatible backends.
            // Configured paths must not turn that refusal into a destructive full rebuild.
            if ($existing !== null && !$this->indexesBeyondPhp() && $existing->backend !== $builder->backend()) {
                throw new RuntimeException('Incompatible existing map backend ' . $existing->backend . '; explicit map rebuild required.');
            }
            $index = $builder->build(
                $this->rootPath,
                $paths,
                $recordedExcludes,
                $structural ? null : $this->phpStanConfig,
                null,
                null,
                $structural || $recorded === null ? [] : $recorded->scanDirectories,
            );
        } catch (Throwable $exception) {
            throw new RuntimeException(
                $this->buildFailure($exception->getMessage(), $paths, $recordedExcludes, $recordedScanDirectories, $backend, $configuration),
                0,
                $exception,
            );
        }

        (new IndexWriter())->write($index, $indexPath, 'json');

        return $index;
    }

    /**
     * The `agent-loop map build` command that covers `$scope` without shrinking an existing map:
     * the same paths `rebuild()` uses. An unreadable map contributes nothing.
     *
     * @param list<string> $scope
     */
    public function rebuildCommand(MapArtifactPaths $artifacts, array $scope): string
    {
        try {
            $existing = $this->existingMap($artifacts->indexJson());
        } catch (Throwable) {
            return 'Inspect the unreadable existing map and restore or explicitly review its recorded scope and exclusions before rebuilding.';
        }

        try {
            $backend = $this->backendOption($existing);
        } catch (RuntimeException $exception) {
            return 'Inspect the existing map before rebuilding: ' . $exception->getMessage();
        }

        $scope = array_values(array_unique([...$this->paths, ...$scope]));
        $recorded = $existing?->fingerprint?->semanticScope;

        return $this->buildCommand(
            $this->rebuildPaths($existing, $scope),
            $recorded !== null ? $recorded->excludes : [],
            $recorded !== null ? $recorded->scanDirectories : [],
            $backend,
            $this->configurationFor($existing, $backend),
        );
    }

    /**
     * The PHPStan configuration a build or its recovery selects: none for a structural build, the
     * declared `map.phpstan_config` otherwise, and for an existing map built on an explicit
     * configuration without a declaration, the configuration the recovery has to name.
     */
    private function configurationFor(?AgentMapIndex $existing, ?string $backend): ?string
    {
        if ($backend === 'structural') {
            return null;
        }
        if ($this->phpStanConfig !== null) {
            return $this->phpStanConfig;
        }

        return $existing === null ? null : self::explicitPhpStanConfiguration($existing);
    }

    private function backendOption(?AgentMapIndex $existing): ?string
    {
        if ($existing === null) {
            return null;
        }

        $recordedLanguages = AgentMapBuilder::languagesForBackend($existing->backend);
        $backend = $this->supportedBackendType($existing->backend, $recordedLanguages);
        if ($backend === null) {
            throw new RuntimeException(
                'The recorded map backend ' . json_encode($existing->backend)
                . ' is not supported by the current agent-map builder. Existing map was left untouched.',
            );
        }
        if ($recordedLanguages !== $this->languages) {
            throw new RuntimeException(
                'Incompatible existing map backend: recorded language scope (' . implode(',', $recordedLanguages)
                . ') does not match configured map.languages (' . implode(',', $this->languages)
                . '). Existing map was left untouched; review the language change and rebuild it explicitly.',
            );
        }

        return $backend;
    }

    /** Whether an existing index uses a supported backend for the project's declared languages. */
    public function isRecordedBackendCompatible(AgentMapIndex $existing): bool
    {
        $recordedLanguages = AgentMapBuilder::languagesForBackend($existing->backend);

        return $recordedLanguages === $this->languages
            && $this->supportedBackendType($existing->backend, $recordedLanguages) !== null;
    }

    /** @param list<string> $languages */
    private function supportedBackendType(string $backend, array $languages): ?string
    {
        $structuralBackend = AgentMapBuilder::forLanguages(
            $languages,
            new StructuralOnlySemanticAnalyzer(),
        )->backend();
        $phpStanBackend = in_array(SourceLanguage::PHP, $languages, true)
            ? AgentMapBuilder::forLanguages($languages, new PhpStanSemanticAnalyzer())->backend()
            : null;

        return match ($backend) {
            $structuralBackend => 'structural',
            $phpStanBackend => 'phpstan',
            default => null,
        };
    }

    private function existingMap(string $indexPath): ?AgentMapIndex
    {
        return is_file($indexPath)
            ? (new IndexReader())->readForRoot($indexPath, $this->rootPath, sections: ['files'])
            : null;
    }

    /**
     * The scope an existing map recorded (or, for a map without one, the files it indexes), plus
     * the paths that must be covered now.
     *
     * @param list<string> $scope
     *
     * @return list<string>
     */
    private function rebuildPaths(?AgentMapIndex $existing, array $scope): array
    {
        if ($existing === null) {
            return $scope;
        }

        $recorded = $existing->fingerprint?->semanticScope;
        $recordedPaths = $recorded !== null
            ? $recorded->paths
            : array_map(static fn ($file): string => $file->path, $existing->files);

        $uncovered = array_filter(
            $scope,
            fn (string $path): bool => !$this->isCoveredByRecordedPaths($recordedPaths, $path),
        );

        return array_values(array_unique([...$recordedPaths, ...$uncovered]));
    }

    /**
     * @param list<string> $recordedPaths
     */
    private function isCoveredByRecordedPaths(array $recordedPaths, string $path): bool
    {
        foreach ($recordedPaths as $recordedPath) {
            if ($this->isCoveredByRecordedScope($recordedPath, $path)) {
                return true;
            }
        }

        return false;
    }

    private function hasSymlinkBelowRecordedScope(string $recordedPath, string $path): bool
    {
        $recorded = trim(str_replace('\\', '/', $recordedPath), '/');
        $candidate = trim(str_replace('\\', '/', $path), '/');
        if ($recorded === '.') {
            $recorded = '';
        }
        if ($candidate === '' || $candidate === '.') {
            return false;
        }

        $relative = $recorded === '' ? $candidate : substr($candidate, strlen($recorded) + 1);
        if ($relative === '') {
            return false;
        }

        $absolute = rtrim($this->rootPath, '/\\');
        if ($recorded !== '') {
            $absolute .= DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $recorded);
        }
        foreach (explode('/', $relative) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            $absolute .= DIRECTORY_SEPARATOR . $segment;
            if (is_link($absolute)) {
                return true;
            }
        }

        return false;
    }

    private function isImplicitlyExcludedCompiledTypeScriptPath(string $path): bool
    {
        if (!in_array(SourceLanguage::TYPESCRIPT, $this->languages, true)) {
            return false;
        }

        $candidates = [PHP_OS_FAMILY === 'Windows' ? str_replace('\\', '/', $path) : $path];
        $root = realpath($this->rootPath);
        $rootPrefix = PHP_OS_FAMILY === 'Windows'
            ? rtrim($this->rootPath, '/\\')
            : rtrim($this->rootPath, '/');
        $resolved = realpath($rootPrefix . DIRECTORY_SEPARATOR . $path);
        if ($root !== false && $resolved !== false && InitMapSettings::isWithinProjectRoot($root, $resolved)) {
            if (PHP_OS_FAMILY === 'Windows') {
                $root = str_replace('\\', '/', $root);
                $resolved = str_replace('\\', '/', $resolved);
            }
            $candidates[] = ltrim(substr($resolved, strlen(rtrim($root, '/'))), '/');
        }

        foreach ($candidates as $candidate) {
            if (preg_match('~^(?:dist|build)(?:/|$)~', $candidate) === 1) {
                return true;
            }
        }

        return false;
    }
    /**
     * agent-map's reason, unchanged, with what Loop knows on top: which declaration asked for
     * the build and how to retry it.
     *
     * @param list<string> $paths
     * @param list<string> $excludes
     * @param list<string> $scanDirectories
     */
    private function buildFailure(
        string $reason,
        array $paths,
        array $excludes,
        array $scanDirectories,
        ?string $backend,
        ?string $configuration,
    ): string {
        $message = 'agent-map could not build the map for the declared languages (' . $this->languagesOption()
            . ', from map.languages in .agent-loop/init.json): ' . $reason;
        if (in_array(SourceLanguage::TYPESCRIPT, $this->languages, true)) {
            $message .= ' The `typescript` map language needs Node.js on PATH and the `typescript` npm package'
                . ' (the project\'s node_modules after `npm ci`, or AGENT_MAP_TYPESCRIPT_PATH);'
                . ' install them, or remove `typescript` from map.languages to work without TypeScript map evidence.';
        }

        return $message . ' Existing map was left untouched. Retry: '
            . $this->buildCommand($paths, $excludes, $scanDirectories, $backend, $configuration);
    }

    /**
     * @param list<string> $paths
     * @param list<string> $excludes
     * @param list<string> $scanDirectories
     */
    private function buildCommand(
        array $paths,
        array $excludes = [],
        array $scanDirectories = [],
        ?string $backend = null,
        ?string $configuration = null,
    ): string {
        foreach ([...$paths, ...$scanDirectories] as $path) {
            if (str_contains($path, ',')) {
                return 'Manual recovery required: the Agent Map CLI treats commas as list separators, so this recorded '
                    . 'path cannot be represented by a retry command without changing its scope.';
            }
        }

        $arguments = ['agent-loop map build --languages=' . $this->languagesOption()];
        if ($backend !== null) {
            $arguments[] = '--backend=' . $backend;
        }
        if ($paths !== []) {
            $arguments[] = '--paths=' . escapeshellarg(implode(',', $paths));
        }
        foreach ($excludes as $exclude) {
            $arguments[] = '--exclude=' . escapeshellarg($exclude);
        }
        if ($scanDirectories !== []) {
            $arguments[] = '--scan=' . escapeshellarg(implode(',', $scanDirectories));
        }
        if ($configuration !== null) {
            $arguments[] = '--phpstan-config=' . escapeshellarg($configuration);
        }

        return implode(' ', $arguments);
    }

    private function isValidExclusionPattern(string $pattern): bool
    {
        set_error_handler(static fn (): bool => true);
        try {
            return preg_match($pattern, '') !== false;
        } finally {
            restore_error_handler();
        }
    }

    private function matchesExclusion(string $pattern, string $path): bool
    {
        set_error_handler(static fn (): bool => true);
        try {
            $matches = preg_match($pattern, $path);
        } finally {
            restore_error_handler();
        }

        if ($matches === false) {
            throw new RuntimeException('The existing map contains an invalid exclusion pattern: ' . $pattern);
        }

        return $matches === 1;
    }
}
