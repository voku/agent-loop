<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use JsonException;
use RuntimeException;
use stdClass;
use voku\AgentLoop\Execution\ReviewerCatalog;
use voku\AgentLoop\GitWorkTree;
use voku\AgentMap\Language\Languages;
use voku\AgentMap\Language\PhpLanguage;
use voku\AgentMap\Language\TypeScriptLanguage;

/**
 * Read-only setup evidence for a coding host or LLM to review.
 *
 * Configurations are input data, never PHP to execute. A path that is
 * excluded by PHPStan is NOT automatically excluded from slop-scan or
 * agent-map: the three tools intentionally use different semantics.
 */
final readonly class InitRecommendCommand
{
    public const string TYPESCRIPT_TRUST = 'The TypeScript/JavaScript map needs Node.js and the `typescript` npm package, and loading the project\'s own copy executes it (set AGENT_MAP_TYPESCRIPT_PATH to a trusted compiler otherwise).';

    private const int MAX_CONFIG_BYTES = 1048576;

    public function __construct(private string $rootPath)
    {
    }

    /** @param list<string> $tokens */
    public function run(array $tokens): int
    {
        if ($tokens !== [] && $tokens !== ['--format=json']) {
            fwrite(STDERR, "[FAIL] setup recommend: supported option is --format=json\n");

            return 1;
        }

        try {
            $report = $this->inspect();
            echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

            return 0;
        } catch (JsonException | RuntimeException $exception) {
            fwrite(STDERR, '[FAIL] setup recommend: ' . $exception->getMessage() . "\n");

            return 1;
        }
    }

    /**
     * The review budget and reviewer selection a plan prepared from the current HEAD would freeze, read like the plan reads it.
     *
     * @return array{human_attention_every_changes_required: int|null, configurable_by_setup: true, key: string, source: string, allowed: array{min: int, max: int}, default: int, applies_to_profiles: list<string>, reviewers: list<string>|null, reviewers_key: string, reviewers_source: string, reviewers_apply_to_profiles: list<string>, required_reviewers: list<string>|null, required_reviewers_key: string, required_reviewers_source: string, required_reviewers_apply_to_profiles: list<string>, available_reviewers: list<string>, commit: string|null, error: string|null, note: string}
     */
    private function review(): array
    {
        $commit = GitWorkTree::headCommit($this->rootPath);
        $effective = (new InitReviewPolicySettings($this->rootPath))->effective($commit);

        return [
            'human_attention_every_changes_required' => $effective['attention_every_changes_required'],
            'configurable_by_setup' => true,
            'key' => InitReviewPolicySettings::KEY,
            'source' => $effective['source'],
            'allowed' => $effective['allowed'],
            'default' => $effective['default'],
            'applies_to_profiles' => $effective['applies_to_profiles'],
            'reviewers' => $effective['reviewers'],
            'reviewers_key' => InitReviewPolicySettings::REVIEWERS_KEY,
            'reviewers_source' => $effective['reviewers_source'],
            'reviewers_apply_to_profiles' => $effective['reviewers_apply_to_profiles'],
            'required_reviewers' => $effective['required_reviewers'],
            'required_reviewers_key' => InitReviewPolicySettings::REQUIRED_REVIEWERS_KEY,
            'required_reviewers_source' => $effective['required_reviewers_source'],
            'required_reviewers_apply_to_profiles' => $effective['required_reviewers_apply_to_profiles'],
            'available_reviewers' => $effective['available_reviewers'],
            'commit' => $commit,
            'error' => $effective['error'],
            'note' => 'Read from .agent-loop/init.json as committed (HEAD here; the Contract base commit for a Run). Uncommitted edits do not apply. Each surgical, standard or hardened execution plan freezes its budget; exhausting it opens human Attention, never an automatic pass. review.reviewers, an ordered non-empty list, replaces the review stages of surgical and standard plans; absent keeps each profile\'s reviewers, and hardened keeps its fixed chain. review.required_reviewers names reviewers every surgical, standard or hardened plan must run on its final candidate (appended before verify where missing); while it is set, manual is refused and a reviewer selection that omits one is refused. Manual plans read only that key.',
        ];
    }

    /**
     * @return array{
     *   schema_version: int,
     *   sources: array{phpstan: string|null, php_cs_fixer: string|null, composer: string|null, slop: string|null, agent_loop: string|null, package_json?: string, tsconfig?: string|null},
     *   map: array{paths: list<string>, source: string|null, command: string|null, requires_confirmation: true, current_paths: list<string>|null, current_paths_source: string, languages?: list<string>, languages_source?: string|null, typescript_paths?: list<string>, typescript_paths_source?: string|null, missing?: array<string, string>, init_config?: array{map: array{paths?: list<string>, languages?: list<string>}}, current_languages?: list<string>},
     *   quality: array{source: string|null, composer_scripts: list<string>, requires_confirmation: true, note: string, project_checks: list<array{command: string, source: string, languages: list<string>}>, package_source?: string, package_scripts?: list<string>, package_note?: string},
     *   exclusions: array{phpstan: list<string>, slop: list<string>, note: string},
     *   slop_policy: array{source: string|null, path_filters: list<string>, rule_ids: list<string>, override_count: int|null, ignore_error_count: int|null, requires_confirmation: true, note: string},
     *   languages: list<array{language: string, directories: list<string>}>,
     *   prompting: array{language: string, source: string},
     *   review: array{human_attention_every_changes_required: int|null, configurable_by_setup: true, key: string, source: string, allowed: array{min: int, max: int}, default: int, applies_to_profiles: list<string>, reviewers: list<string>|null, reviewers_key: string, reviewers_source: string, reviewers_apply_to_profiles: list<string>, required_reviewers: list<string>|null, required_reviewers_key: string, required_reviewers_source: string, required_reviewers_apply_to_profiles: list<string>, available_reviewers: list<string>, commit: string|null, error: string|null, note: string},
     *   next_actions: list<string>,
     *   questions: list<string>,
     *   warnings: list<string>
     * }
     */
    public function inspect(): array
    {
        $root = rtrim($this->rootPath, '/');
        $phpstanPath = $this->firstExisting(['phpstan.neon', 'phpstan.neon.dist']);
        $fixerPath = $this->firstExisting(['.php-cs-fixer.php', '.php-cs-fixer.dist.php']);
        $slopPath = $this->firstExisting(['slop-scan.config.json', 'repo-slop.config.json']);
        $composerPath = $this->firstExisting(['composer.json']);
        $initPath = $this->firstExisting(['.agent-loop/init.json']);
        $composer = $composerPath === null ? null : $this->readJson($composerPath);
        $phpstanLists = $this->phpstanLists($phpstanPath);
        [$paths, $source] = $this->mapPaths($phpstanLists['paths'], $phpstanPath, $composerPath, $composer);
        $slop = $this->slopEvidence($slopPath);

        $phpstanExcludes = $phpstanLists['excludes'];
        $slopIgnores = $slop['ignores'];
        $warnings = [...$phpstanLists['warnings'], ...$slop['warnings']];

        // Validate and read exactly once: InitConfigLoader owns interpretation,
        // while this command owns bounded input and repository confinement.
        $initContent = $initPath === null ? null : $this->readBounded($initPath);
        $config = (new InitConfigLoader($root))->load($initPath, $initContent);
        array_push($warnings, ...$config['warnings']);
        $language = $config['prompting']['language'];

        $known = $config['map']['languages_error'] === null ? InitMapSettings::known($config['map']['readers']) : Languages::known();
        $project = (new InitProjectLanguages($root, $known))->inspect();
        $languages = array_column($project['languages'], 'directories', 'language');
        $declaredPhpScope = $source !== null && $source !== 'directory-presence';
        if (!$declaredPhpScope && $languages !== [] && !isset($languages[PhpLanguage::NAME])) {
            // Rust has its `src` as well: a directory without PHP is no PHP scope.
            [$paths, $source] = [[], null];
        }

        // Without a file that agent-map reads as TypeScript the report has the PHP proposal only.
        $packagePath = $this->firstExisting(['package.json']);
        $node = $packagePath === null && !isset($languages[TypeScriptLanguage::NAME])
            ? null
            : $this->nodeEvidence($packagePath, $paths, $declaredPhpScope, $languages);
        if ($node !== null) {
            $paths = $node['paths'];
            $source ??= $node['typescript_paths'] === [] ? null : 'directory-presence';
        }
        $mapLanguages = $node['languages'] ?? [PhpLanguage::NAME];
        $hasPhp = $declaredPhpScope || isset($languages[PhpLanguage::NAME]);
        $missing = [];
        $others = [];
        $own = array_column($config['map']['readers'], 'name');
        foreach ($known->all() as $mapLanguage) {
            $name = $mapLanguage->name();
            // PHP and TypeScript have evidence of their own, above. Next to PHP a language without a check is a few
            // scripts, and they are no reason for a larger map.
            if (in_array($name, [PhpLanguage::NAME, TypeScriptLanguage::NAME], true)
                || ($hasPhp && !in_array($name, $own, true) && in_array($name, $project['unchecked'], true))) {
                continue;
            }
            $directories = $this->mapDirectories($languages[$name] ?? [], $hasPhp);
            $needed = $directories === [] ? null : $mapLanguage->missing($root);
            if ($needed !== null) {
                $missing[$name] = $needed;
            } elseif ($directories !== []) {
                $others[$name] = $directories;
            }
        }
        if ($others !== []) {
            $mapLanguages = $known->only([...($node === null && !$hasPhp ? [] : $mapLanguages), ...array_keys($others)])->names();
            $paths = array_values(array_unique([...$paths, ...array_merge(...array_values($others))]));
            $paths = in_array('.', $paths, true) ? ['.'] : $paths;
            $source ??= 'directory-presence';
        }
        $declaresLanguages = $mapLanguages !== [PhpLanguage::NAME];

        $cliPath = (new RepositoryActivation($root))->cliPath();
        $mapCommand = $paths === [] ? null : $cliPath . ' map build --paths=' . implode(',', $paths)
            . ($declaresLanguages ? ' --languages=' . implode(',', $mapLanguages) : '');
        $actions = [$cliPath . ' setup sync-tools --dry-run'];
        if ($mapCommand !== null) {
            $actions[] = $mapCommand;
        }

        $report = [
            'schema_version' => 1,
            'sources' => [
                'phpstan' => $phpstanPath,
                'php_cs_fixer' => $fixerPath,
                'composer' => $composerPath,
                'slop' => $slopPath,
                'agent_loop' => $initPath,
            ],
            'map' => [
                'paths' => $paths,
                'source' => $source,
                'command' => $mapCommand,
                'requires_confirmation' => true,
                'current_paths' => $config['map']['paths'],
                'current_paths_source' => $config['map']['paths'] !== null
                    ? ($initPath ?? 'not_configured')
                    : ($config['map']['paths_error'] === null ? 'not_configured' : 'invalid_config'),
            ],
            'quality' => [
                'source' => $composerPath,
                'composer_scripts' => $composer === null ? [] : (new InitComposerQualityEvidence())->scriptNames($composer),
                'requires_confirmation' => true,
                'note' => 'Composer script names are declarations, not verified safe commands. Inspect script bodies and CI before executing them; never run scripts during discovery.',
                'project_checks' => $project['checks'],
            ],
            'exclusions' => [
                'phpstan' => $phpstanExcludes,
                'slop' => $slopIgnores,
                'note' => 'PHPStan excludePaths, PHP-CS-Fixer Finder excludes, slop globs and agent-map regexes are not interchangeable. Never copy excludes automatically. PHP-CS-Fixer config is detected, not executed.',
            ],
            'slop_policy' => [
                'source' => $slopPath,
                'path_filters' => $slop['path_filters'],
                'rule_ids' => $slop['rule_ids'],
                'override_count' => $slop['override_count'],
                'ignore_error_count' => $slop['ignore_error_count'],
                'requires_confirmation' => true,
                'note' => 'Existing Slop Scan policy is evidence, not permission to change it. Inspect the owner config for rule bodies and exceptions. Path filters and ignores are not interchangeable with PHPStan or Agent Map scope.',
            ],
            'languages' => $project['languages'],
            'prompting' => [
                'language' => $language,
                'source' => $initPath === null ? 'default' : $initPath,
            ],
            'review' => $this->review(),
            'next_actions' => $actions,
            'questions' => [
                InitProjectLanguages::withoutMap($project['languages'], $known, $missing) ?? 'Confirm the agent-map indexed paths and any additional scan-only dependency paths.',
                'Review PHPStan / PHP-CS-Fixer exclusions before proposing slop-scan ignores; keep security findings visible.',
                'Confirm the preferred prompt language; a default is not a detected human preference.',
                'Confirm the review budget (review.attention_every_changes_required, 1-10, default 3); it is separate from the number of reviewers, and exhausting it always stops for a human. Optionally select and order the reviewers of surgical and standard plans in review.reviewers (' . implode(', ', ReviewerCatalog::availableIds()) . '); omit it to keep each profile\'s reviewers. List any reviewer that must never be skipped in review.required_reviewers; that also forbids manual.',
            ],
            'warnings' => $warnings,
        ];

        $mapFragment = $paths === [] ? [] : ['paths' => $paths];
        if ($declaresLanguages) {
            $mapFragment['languages'] = $mapLanguages;
            $report['map']['languages'] = $mapLanguages;
            $report['map']['languages_source'] = $node['languages_source'] ?? 'directory-presence';
            $report['map']['current_languages'] = $config['map']['languages'] ?? [PhpLanguage::NAME];
        }
        if ($mapFragment !== []) {
            $report['map']['init_config'] = ['map' => $mapFragment];
        }

        if ($missing !== []) {
            $report['map']['missing'] = $missing;
            $report['questions'][] = InitProjectLanguages::needs($missing) . '. Ask whether to install it, before map.languages names them.';
        }
        if ($project['unchecked'] !== []) {
            $report['questions'][] = 'No check was found for ' . implode(', ', array_map(InitProjectLanguages::title(...), $project['unchecked'])) . '. Ask how the project checks these files before a Contract names its validation commands.';
        }

        if ($node === null) {
            return $report;
        }

        $declaresTypeScript = in_array(TypeScriptLanguage::NAME, $mapLanguages, true);
        if ($packagePath !== null || $declaresTypeScript) {
            $report['sources']['tsconfig'] = $node['tsconfig'];
        }
        if ($packagePath !== null) {
            $report['sources']['package_json'] = $packagePath;
            $report['quality']['package_source'] = $packagePath;
            $report['quality']['package_scripts'] = (new InitNodeProjectEvidence())->scriptNames($this->readJson($packagePath));
            $report['quality']['package_note'] = 'package.json script names are declarations, not verified safe commands. Inspect script bodies before proposing `npm run <name>` (or the project\'s package manager) as a Contract validation command; never run scripts during discovery.';
        }
        if ($declaresTypeScript) {
            $report['map']['typescript_paths'] = $node['typescript_paths'];
            $report['map']['typescript_paths_source'] = $node['typescript_paths'] === [] ? null : 'directory-presence';
            $report['questions'][] = 'Confirm `map.languages` for .agent-loop/init.json: ' . lcfirst(self::TYPESCRIPT_TRUST);
        }

        return $report;
    }

    /**
     * The paths for a language from the directories in the root that hold it, as Git lists them.
     *
     * Files in the root need the whole project as path. That also takes in other directories with PHP than the declared
     * ones, so next to PHP they do not count.
     *
     * @param list<string> $directories
     *
     * @return list<string>
     */
    private function mapDirectories(array $directories, bool $hasPhp): array
    {
        if (!$hasPhp && in_array('.', $directories, true)) {
            return ['.'];
        }

        // The paths stand in a command, so a name that a shell or the list would split is not proposed.
        return array_values(preg_grep('/\A\w[\w.-]*\z/', $directories) ?: []);
    }

    /**
     * TypeScript/JavaScript next to the PHP evidence: which languages agent-map could index here and where their files
     * live, in the root and in the directories right below it that have a manifest of their own.
     *
     * `typescript` (agent-map's language for TypeScript and JavaScript) is proposed when a tsconfig.json exists or a
     * conventional source directory holds files agent-map indexes as that language, and in a project without PHP also
     * for any other directory that holds them. `php` stays in the proposal only with PHP evidence.
     *
     * @param list<string> $phpPaths
     * @param array<string, list<string>> $found language => the directories in the root that hold it, as Git lists them
     *
     * @return array{
     *   tsconfig: string|null,
     *   languages: list<string>,
     *   languages_source: string|null,
     *   paths: list<string>,
     *   typescript_paths: list<string>
     * }
     */
    private function nodeEvidence(?string $packagePath, array $phpPaths, bool $declaredPhpScope, array $found): array
    {
        $evidence = new InitNodeProjectEvidence();
        $directories = $evidence->sourceDirectories($this->rootPath);
        $hasPhp = $declaredPhpScope || isset($found[PhpLanguage::NAME]) || ($directories[PhpLanguage::NAME] ?? []) !== [];
        $tsconfig = $packagePath === null ? null : $this->firstExisting(['tsconfig.json']);
        $typeScriptPaths = $packagePath === null ? [] : $directories[TypeScriptLanguage::NAME] ?? [];
        if ($tsconfig !== null) {
            array_push($typeScriptPaths, ...$evidence->laravelFrontend($this->rootPath));
            array_push($typeScriptPaths, ...$evidence->includedDirectories($this->rootPath, $this->readBounded($tsconfig), $typeScriptPaths));
        }
        // The paths stand in a command, so a name that a shell or the list would split is not proposed.
        $elsewhere = array_values(array_diff(preg_grep('/\A\w[\w.-]*\z/', $found[TypeScriptLanguage::NAME] ?? []) ?: [], $typeScriptPaths));
        foreach ($elsewhere as $directory) {
            $own = $this->firstExisting([$directory . '/tsconfig.json']);
            if ($own === null && $this->firstExisting([$directory . '/package.json']) === null) {
                continue;
            }
            $tsconfig ??= $own;
            $below = $evidence->sourceDirectories($this->rootPath . '/' . $directory)[TypeScriptLanguage::NAME] ?? [];
            array_push($typeScriptPaths, ...array_diff($below === [] ? [$directory] : array_map(static fn (string $path): string => $directory . '/' . $path, $below), $typeScriptPaths));
        }
        if ($typeScriptPaths === [] && !$hasPhp) {
            $typeScriptPaths = $elsewhere;
        }

        if ($tsconfig === null && $typeScriptPaths === []) {
            // Nothing to add to the map: keep the PHP proposal untouched.
            return ['tsconfig' => null, 'languages' => [PhpLanguage::NAME], 'languages_source' => null, 'paths' => $phpPaths, 'typescript_paths' => []];
        }

        return [
            'tsconfig' => $tsconfig,
            'languages' => $hasPhp ? [PhpLanguage::NAME, TypeScriptLanguage::NAME] : [TypeScriptLanguage::NAME],
            'languages_source' => $tsconfig ?? 'directory-presence',
            // Without PHP the directory-presence fallback guessed a PHP scope that holds none.
            'paths' => $hasPhp ? array_values(array_unique([...$phpPaths, ...$typeScriptPaths])) : $typeScriptPaths,
            'typescript_paths' => $typeScriptPaths,
        ];
    }

    /**
     * Keep unsupported PHPStan expressions visible instead of silently treating
     * their paths or exclusions as authoritative.
     *
     * @return array{paths: list<string>, excludes: list<string>, warnings: list<string>}
     */
    private function phpstanLists(?string $configPath): array
    {
        if ($configPath === null) {
            return ['paths' => [], 'excludes' => [], 'warnings' => []];
        }

        $content = $this->readBounded($configPath);
        $paths = $this->neonList($content, 'paths');
        $excludes = $this->neonList($content, 'excludePaths');
        $warnings = [];
        if ($paths === null) {
            $warnings[] = 'PHPStan parameters.paths could not be read as a literal list; falling back to Composer or directory scope.';
        }
        if ($excludes === null) {
            $warnings[] = 'PHPStan parameters.excludePaths could not be read as a literal list; no excludes are reported.';
        }

        return ['paths' => $paths ?? [], 'excludes' => $excludes ?? [], 'warnings' => $warnings];
    }

    /**
     * Prefer the verified PHPStan scope, then Composer production autoload.
     * A development-only project may use its separately declared autoload-dev
     * directories when no production scope is available.
     *
     * @param list<string> $phpstanPaths
     * @param array<string, mixed>|null $composer
     * @return array{list<string>, string|null}
     */
    private function mapPaths(array $phpstanPaths, ?string $phpstanPath, ?string $composerPath, ?array $composer): array
    {
        $paths = $this->existingPaths($phpstanPaths);
        if ($paths !== []) {
            return [$paths, $phpstanPath];
        }

        if ($composer !== null && $composerPath !== null) {
            foreach (['autoload', 'autoload-dev'] as $section) {
                $paths = $this->composerPsr4Paths($composer, $section);
                if ($paths !== []) {
                    $source = $section === 'autoload' ? $composerPath : $composerPath . ':autoload-dev';

                    return [$paths, $source];
                }
            }
        }

        $paths = $this->existingPaths(['src', 'tests']);

        return [$paths, $paths !== [] ? 'directory-presence' : null];
    }

    /**
     * @param array<string, mixed> $composer
     * @return list<string>
     */
    private function composerPsr4Paths(array $composer, string $section): array
    {
        $autoload = $composer[$section] ?? null;
        $psr4 = is_array($autoload) ? ($autoload['psr-4'] ?? null) : null;
        $candidates = [];

        foreach (is_array($psr4) ? $psr4 : [] as $directories) {
            foreach (is_array($directories) ? $directories : [$directories] as $directory) {
                if (is_string($directory)) {
                    $candidates[] = $directory;
                }
            }
        }

        return $this->existingPaths($candidates);
    }

    /**
     * Preserve Slop Scan policy provenance without interpreting it as Agent
     * Map or PHPStan authority. Malformed fields are reported, not adopted.
     *
     * @return array{ignores: list<string>, path_filters: list<string>, rule_ids: list<string>, override_count: int|null, ignore_error_count: int|null, warnings: list<string>}
     */
    private function slopEvidence(?string $configPath): array
    {
        $empty = [
            'ignores' => [],
            'path_filters' => [],
            'rule_ids' => [],
            'override_count' => 0,
            'ignore_error_count' => 0,
            'warnings' => [],
        ];
        if ($configPath === null) {
            return $empty;
        }

        // Decode as objects: associative arrays erase the JSON distinction
        // between {} and [], especially for empty policy containers.
        $slop = json_decode($this->readBounded($configPath), false, 512, JSON_THROW_ON_ERROR);
        if (!$slop instanceof stdClass) {
            throw new RuntimeException('Config must be a JSON object: ' . $configPath);
        }

        $warnings = [];

        $ignoresInput = property_exists($slop, 'ignores') ? $slop->ignores : [];
        $ignores = is_array($ignoresInput) ? $this->stringList($ignoresInput) : null;
        if ($ignores === null) {
            $warnings[] = 'slop-scan ignores are not a list of strings; no excludes were adopted.';
        }

        $scanInput = property_exists($slop, 'scan') ? $slop->scan : new stdClass();
        $pathFilters = $scanInput instanceof stdClass ? $this->slopPathFilters($scanInput) : null;
        if ($pathFilters === null) {
            $warnings[] = 'slop-scan scan.pathFilters are not a list of strings; no scan scope was inferred.';
        }

        $rulesInput = property_exists($slop, 'rules') ? $slop->rules : new stdClass();
        $ruleIds = $rulesInput instanceof stdClass ? $this->slopRuleIds($rulesInput) : null;
        if ($ruleIds === null) {
            $warnings[] = 'slop-scan rules contain invalid declarations; rule IDs were not inferred.';
        }

        $overridesInput = property_exists($slop, 'overrides') ? $slop->overrides : [];
        $overrideCount = is_array($overridesInput) ? $this->objectListCount($overridesInput) : null;
        if ($overrideCount === null) {
            $warnings[] = 'slop-scan overrides are not a list of objects; override count is unknown.';
        }

        $ignoreErrorsInput = property_exists($slop, 'ignoreErrors') ? $slop->ignoreErrors : [];
        $ignoreErrorCount = is_array($ignoreErrorsInput) ? $this->objectListCount($ignoreErrorsInput) : null;
        if ($ignoreErrorCount === null) {
            $warnings[] = 'slop-scan ignoreErrors are not a list of objects; exception count is unknown.';
        }

        return [
            'ignores' => $ignores ?? [],
            'path_filters' => $pathFilters ?? [],
            'rule_ids' => $ruleIds ?? [],
            'override_count' => $overrideCount,
            'ignore_error_count' => $ignoreErrorCount,
            'warnings' => $warnings,
        ];
    }

    /**
     * @return list<string>|null
     */
    private function slopPathFilters(stdClass $scan): ?array
    {
        $filters = property_exists($scan, 'pathFilters') ? $scan->pathFilters : [];

        return is_array($filters) ? $this->stringList($filters) : null;
    }

    /**
     * @return list<string>|null
     */
    private function slopRuleIds(stdClass $rules): ?array
    {
        $ids = [];
        foreach (get_object_vars($rules) as $id => $definition) {
            if (!is_string($id) || !$definition instanceof stdClass) {
                return null;
            }
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * @param array<array-key, mixed> $value
     * @return list<string>|null
     */
    private function stringList(array $value): ?array
    {
        if (!array_is_list($value)) {
            return null;
        }

        $result = [];
        foreach ($value as $entry) {
            if (!is_string($entry)) {
                return null;
            }
            $result[] = $entry;
        }

        return $result;
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private function objectListCount(array $value): ?int
    {
        if (!array_is_list($value)) {
            return null;
        }

        foreach ($value as $entry) {
            if (!$entry instanceof stdClass) {
                return null;
            }
        }

        return count($value);
    }

    /** @param list<string> $candidates */
    private function firstExisting(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            $absolute = rtrim($this->rootPath, '/') . '/' . $candidate;
            if (is_link($absolute)) {
                throw new RuntimeException('Symlinked project config is not supported: ' . $candidate);
            }
            if (!file_exists($absolute)) {
                continue;
            }
            // Keep a colliding directory from silently selecting a fallback.
            $this->safeConfigPath($candidate);

            return $candidate;
        }

        return null;
    }

    /**
     * Resolve repository-owned evidence only. This also rejects parent-directory
     * symlinks (for example .agent-loop -> /outside) and dangling inputs.
     */
    private function safeConfigPath(string $path): string
    {
        $root = realpath($this->rootPath);
        if ($root === false) {
            throw new RuntimeException('Project root does not exist.');
        }

        $absolute = rtrim($root, '/') . '/' . $path;
        $resolved = realpath($absolute);
        if ($resolved === false || !is_file($resolved) || !str_starts_with($resolved, rtrim($root, '/') . '/')) {
            throw new RuntimeException('Config must be a readable repository file: ' . $path);
        }

        return $resolved;
    }

    private function readBounded(string $path): string
    {
        $absolute = $this->safeConfigPath($path);
        clearstatcache(true, $absolute);
        $size = filesize($absolute);
        if ($size === false || $size > self::MAX_CONFIG_BYTES) {
            throw new RuntimeException('Config is unreadable or too large: ' . $path);
        }

        $content = file_get_contents($absolute);
        if (!is_string($content) || strlen($content) > self::MAX_CONFIG_BYTES) {
            throw new RuntimeException('Config is unreadable or too large: ' . $path);
        }

        return $content;
    }

    /** @return array<string, mixed> */
    private function readJson(string $path): array
    {
        $content = $this->readBounded($path);
        $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded) || !str_starts_with(ltrim($content), '{')) {
            throw new RuntimeException('Config must be a JSON object: ' . $path);
        }

        return $decoded;
    }

    /**
     * Extract only literal PHPStan list entries without evaluating NEON includes,
     * parameters or expressions. Null means the requested key was present but
     * could not be interpreted safely; an absent or empty key returns [].
     *
     * @return list<string>|null
     */
    private function neonList(string $content, string $key): ?array
    {
        $lines = preg_split('/(*BSR_ANYCRLF)\R/', $content);
        if ($lines === false) {
            return null;
        }

        $inParameters = false;
        $parameterChildIndent = null;
        $seen = false;
        $keyIndent = 0;
        $itemIndent = null;
        $subkeyIndent = null;
        $values = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            if ($line === 'parameters:') {
                $inParameters = true;
                $parameterChildIndent = null;
                continue;
            }
            if (preg_match('/^\S/', $line) === 1) {
                if ($seen) {
                    break;
                }
                $inParameters = false;
            }
            if (!$inParameters) {
                continue;
            }
            if (str_contains($line, "\t")) {
                return null;
            }

            if (!$seen) {
                // A nested `paths:` is not `parameters.paths`. Establish the
                // direct-child indent from the first actual parameter entry.
                $indent = strspn($line, ' ');
                if ($parameterChildIndent === null) {
                    if ($indent !== 2 && $indent !== 4) {
                        return null;
                    }
                    $parameterChildIndent = $indent;
                }
                if ($indent !== $parameterChildIndent) {
                    continue;
                }
                if (preg_match('/^( {2}| {4})' . preg_quote($key, '/') . ':(.*)$/', $line, $field) !== 1) {
                    continue;
                }
                $seen = true;
                $keyIndent = strlen($field[1]);
                $inline = trim($field[2]);
                if ($inline === '[]') {
                    return [];
                }
                if ($inline !== '' && !str_starts_with($inline, '#')) {
                    return null;
                }
                continue;
            }

            $indent = strspn($line, ' ');
            if ($indent <= $keyIndent) {
                break;
            }

            if ($key === 'excludePaths'
                && preg_match('/^(?:analyse|analyseAndScan):\s*(?:#.*)?$/', $trimmed) === 1
                && $indent === $keyIndent + 2
            ) {
                $subkeyIndent = $indent;
                $itemIndent = null;
                continue;
            }

            $minimumIndent = ($subkeyIndent ?? $keyIndent) + 2;
            if ($indent < $minimumIndent || preg_match('/^-\s+(.+)$/', $trimmed, $entry) !== 1) {
                return null;
            }
            if ($itemIndent !== null && $indent !== $itemIndent) {
                return null;
            }
            $itemIndent = $indent;

            $literalEntry = $entry[1];
            if ($key === 'paths' && str_starts_with($literalEntry, '%currentWorkingDirectory%/')) {
                $literalEntry = substr($literalEntry, strlen('%currentWorkingDirectory%/'));
            }

            if (preg_match('/\A(?:([a-zA-Z0-9_.*\/-]+)|"([a-zA-Z0-9_.*\/-]+)"|\'([a-zA-Z0-9_.*\/-]+)\')(?:\s+#.*)?\z/', $literalEntry, $literal) !== 1) {
                return null;
            }
            $values[] = $literal[1] ?: (($literal[2] ?? '') ?: ($literal[3] ?? ''));
        }

        return array_values(array_unique($values));
    }

    /**
     * @param list<string> $candidates
     * @return list<string>
     */
    private function existingPaths(array $candidates): array
    {
        $paths = [];
        $settings = new InitMapSettings($this->rootPath);

        foreach ($candidates as $candidate) {
            $path = rtrim(PHP_OS_FAMILY === 'Windows' ? str_replace('\\', '/', $candidate) : $candidate, '/');
            while (str_starts_with($path, './')) {
                $path = substr($path, 2);
            }
            if ($path === '.') {
                // A literal project-root scope is valid, but should not be expanded to
                // a guessed list of directories. The caller must confirm it.
                return ['.'];
            }
            if (preg_match('#\A[A-Za-z0-9_.][A-Za-z0-9._/-]*\z#', $path) !== 1
                || in_array('.', explode('/', $path), true) || in_array('..', explode('/', $path), true)) {
                continue;
            }
            [$validated, $error] = $settings->validatePaths([$path]);
            if ($error !== null || $validated === null) {
                continue;
            }
            array_push($paths, ...$validated);
        }

        return array_values(array_unique($paths));
    }
}
