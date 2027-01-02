<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use stdClass;
use voku\AgentLoop\FutureWorkMode;
use voku\AgentLoop\HumanExplanationPolicy;
use voku\AgentLoop\PathResolver;
use voku\AgentLoop\ExternalIssue\IssueTransfer;
use voku\AgentLoop\ProjectLayout;

/**
 * @phpstan-import-type AnalyzerSetting from InitAnalyzerSettings
 * @phpstan-type InitConfig array{
 *     warnings: list<string>,
 *     paths: array<string, string>,
 *     agents: array<string, array<string, string>>,
 *     package_skills: bool,
 *     package_subagents: bool,
 *     extra_skills_roots: list<string>,
 *     agent_skills: list<string>,
 *     agent_skills_ignored: list<string>,
 *     agent_skills_missing: list<string>,
 *     recall: array{document_manifests: list<string>},
 *     map: array{languages: list<string>|null, languages_error: string|null, readers: list<array{name: string, files: non-empty-list<string>, command?: non-empty-list<string>, server?: non-empty-list<string>, tool?: non-empty-list<string>}>, paths: list<string>|null, paths_error: string|null, phpstan_config: string|null},
 *     analyzers: list<AnalyzerSetting>|null,
 *     contract: array{focused_test_paths: list<string>, validation: array{prepare: list<string>, checks: list<string>}},
 *     prompting: array{language: string, blindspots: array{tone: 'measured'|'direct'|'unflinching'}},
 *     interaction: array{
 *         human_explanations: 'ask'|'always'|'never',
 *         decision_presentation: 'cli'|'html',
 *         control_plane: array{enabled: bool, host: string, port: int}
 *     },
 *     workflow: array{future_work: array{mode: 'focus'|'discover'|'invest', max_follow_up_slices: int}},
 *     runtime: array{container: array<'service'|'image'|'workdir'|'user', non-empty-string>},
 *     host_policy: array{publication: 'projected'|'host_managed', reason: non-empty-string|null},
 *     git_actions: array<'commit'|'push'|'pull_request'|'merge', 'denied'|'ask'|'permitted'>,
 *     external_issues: array{persistence: 'none'|'local'|'tracked', tracked_sources: list<string>, tracked_destinations: list<string>}
 * }
 */
final readonly class InitConfigLoader
{
    public const array BLINDSPOT_TONES = ['measured', 'direct', 'unflinching'];

    /** The longest host_policy.reason kept; longer reasons are cut with a marker. */
    private const int MAX_REASON_LENGTH = 300;

    /** The longest untrusted value echoed into a message; longer values are cut with a marker. */
    private const int MAX_UNTRUSTED_VALUE_LENGTH = 160;

    public static function validFollowUpLimit(int $value): bool
    {
        return $value >= 1 && $value <= self::MAX_FOLLOW_UP_SLICES;
    }

    public static function futureWorkMode(string $value): ?FutureWorkMode
    {
        return FutureWorkMode::tryFrom(strtolower(trim($value)));
    }

    /** Whether this warning says the whole config was unreadable, so every reader must ignore its values. */
    public static function isUnreadableWarning(string $warning): bool
    {
        return $warning === self::INVALID_JSON_WARNING || $warning === self::NOT_A_FILE_WARNING;
    }

    /**
     * Whether the warnings say the whole config was unreadable.
     *
     * @param list<string> $warnings
     */
    public static function isUnreadable(array $warnings): bool
    {
        return array_filter($warnings, self::isUnreadableWarning(...)) !== [];
    }

    /**
     * An untrusted configuration value as it may appear inside a one-line message: control, line-separator and
     * format characters are escaped visibly (`\n`, `\u202e`), invalid UTF-8 is replaced, and the value is capped,
     * so a configured path can never start a forged `[WARN]` line or reorder what a reader sees.
     */
    public static function untrustedValue(string $value): string
    {
        $value = mb_scrub($value, 'UTF-8');
        $capped = mb_strlen($value, 'UTF-8') > self::MAX_UNTRUSTED_VALUE_LENGTH;
        if ($capped) {
            $value = mb_substr($value, 0, self::MAX_UNTRUSTED_VALUE_LENGTH, 'UTF-8');
        }
        $escaped = self::oneLine($value);

        return $capped ? $escaped . '…' : $escaped;
    }

    /**
     * Escapes control, line-separator and format characters visibly without capping, so a message that interpolates
     * a configured value stays exactly one line. Literal text is returned unchanged and escaping is idempotent.
     */
    public static function oneLine(string $value): string
    {
        $value = mb_scrub($value, 'UTF-8');
        $escaped = preg_replace_callback(
            '/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u',
            static fn (array $match): string => match ($match[0]) {
                "\n" => '\\n',
                "\r" => '\\r',
                "\t" => '\\t',
                default => sprintf('\\u%04x', mb_ord($match[0], 'UTF-8')),
            },
            $value,
        );
        // Unreachable after mb_scrub(); never echo the raw value if PCRE still refuses it.
        return $escaped ?? '[unprintable value]';
    }

    /**
     * @return list<string>
     */
    public static function missingExportNotices(string $rootPath): array
    {
        return array_map(
            static fn (string $id): string => '[WARN] setup assets: the installed voku/agent-skills package does not ship default export ' . $id . '; it is not projected',
            FirstPartyPackageCatalog::missingAgentSkillsExports($rootPath),
        );
    }

    public const array DECISION_PRESENTATIONS = ['cli', 'html'];
    public const string DEFAULT_DECISION_PRESENTATION = 'cli';

    /** The config file exists but is not valid JSON, or could not be read. */
    public const string INVALID_JSON_WARNING = '[WARN] setup config: invalid JSON';

    /** Something exists at the config path but is not a readable regular file (a directory, a dangling symlink). */
    public const string NOT_A_FILE_WARNING = '[WARN] setup config: the config path exists but is not a readable regular file';

    /** The keys runtime.container accepts; any other key is diagnosed. */
    public const array RUNTIME_CONTAINER_KEYS = ['service', 'image', 'workdir', 'user'];

    public const string PUBLICATION_PROJECTED = 'projected';
    public const string PUBLICATION_HOST_MANAGED = 'host_managed';

    /** The warning prefix of every external_issues diagnostic. */
    public const string EXTERNAL_ISSUES_WARNING_PREFIX = '[WARN] setup config: external_issues';

    /** Nothing a tracker returned may be kept in the project: the default, and what any invalid setting reads as. */
    private const array NO_ISSUE_PERSISTENCE = ['persistence' => 'none', 'tracked_sources' => [], 'tracked_destinations' => []];

    public const int DEFAULT_FOLLOW_UP_SLICES = 1;
    public const int MAX_FOLLOW_UP_SLICES = 10;

    /**
     * The leaves a developer may override in `.agent-loop/init.local.json` (#1845, #1868 decision 10): presentation
     * only, so a local file can never change approval, validation, Git or review policy. Extend this list one key at a
     * time; any other leaf in the local file is ignored with a warning.
     */
    public const array LOCAL_OVERRIDE_KEYS = ['prompting.language', 'prompting.blindspots.tone'];

    public function __construct(private string $rootPath)
    {
    }

    /**
     * The project's prompting settings with the developer's local overrides applied: what prompts and presentation
     * use. Setup, the wizard and Contract evidence read the project file alone.
     *
     * @return array{language: string, blindspots: array{tone: 'measured'|'direct'|'unflinching'}}
     */
    public function effectivePrompting(): array
    {
        return $this->localOverrides($this->load((new ProjectLayout($this->rootPath))->configPath())['prompting'])['prompting'];
    }

    /**
     * Applies `.agent-loop/init.local.json` to the project's prompting settings. Only LOCAL_OVERRIDE_KEYS are read, by
     * the same rules as the project file; an invalid value keeps the project's value and is reported.
     *
     * @param array{language: string, blindspots: array{tone: 'measured'|'direct'|'unflinching'}} $prompting
     *
     * @return array{prompting: array{language: string, blindspots: array{tone: 'measured'|'direct'|'unflinching'}}, overridden: array<string, string>, warnings: list<string>, present: bool}
     */
    public function localOverrides(array $prompting): array
    {
        $path = (new ProjectLayout($this->rootPath))->localConfigPath();
        if (!is_file($path)) {
            return ['prompting' => $prompting, 'overridden' => [], 'warnings' => [], 'present' => false];
        }
        $content = file_get_contents($path);
        $shape = is_string($content) ? json_decode($content) : null;
        $decoded = is_string($content) ? json_decode($content, true) : null;
        if (!$shape instanceof stdClass || !is_array($decoded)) {
            return ['prompting' => $prompting, 'overridden' => [], 'warnings' => ['[WARN] local config: ' . ProjectLayout::LOCAL_CONFIG_RELATIVE . ' must be a JSON object; ignored'], 'present' => true];
        }

        $warnings = [];
        foreach (self::leaves($shape) as $leaf) {
            if (!in_array($leaf, self::LOCAL_OVERRIDE_KEYS, true)) {
                $warnings[] = '[WARN] local config: ' . self::untrustedValue($leaf) . ' cannot be overridden locally (only ' . implode(', ', self::LOCAL_OVERRIDE_KEYS) . '); ignored';
            }
        }
        $promptingWarnings = [];
        $result = self::prompting($shape, $decoded, $prompting, $promptingWarnings);
        foreach ($promptingWarnings as $warning) {
            $warnings[] = str_replace('[WARN] setup config:', '[WARN] local config:', $warning) . '; the project value applies';
        }
        $values = ['prompting.language' => $result['language'], 'prompting.blindspots.tone' => $result['blindspots']['tone']];
        $overridden = [];
        foreach (array_intersect(self::leaves($shape), self::LOCAL_OVERRIDE_KEYS) as $key) {
            $rejected = array_filter($promptingWarnings, static fn (string $warning): bool => str_contains($warning, ' ' . $key . ' '));
            if ($rejected === []) {
                $overridden[$key] = $values[$key];
            }
        }

        return ['prompting' => $result, 'overridden' => $overridden, 'warnings' => $warnings, 'present' => true];
    }

    /** @return list<string> the dotted paths of every non-object value below $node */
    private static function leaves(stdClass $node, string $prefix = ''): array
    {
        $leaves = [];
        foreach (get_object_vars($node) as $key => $value) {
            $path = $prefix . $key;
            if ($value instanceof stdClass && get_object_vars($value) !== []) {
                array_push($leaves, ...self::leaves($value, $path . '.'));
            } else {
                $leaves[] = $path;
            }
        }

        return $leaves;
    }

    /**
     * @return InitConfig
     *
     * Optional already-read content lets security-conscious callers inspect a
     * bounded repository file once, without a second unbounded filesystem read.
     */
    public function load(?string $configPath, ?string $contentOverride = null): array
    {
        $result = $this->read($configPath, $contentOverride);
        // Every config sub-reader interpolates configured values into its warnings; escaping them here keeps one
        // warning one line for every current and future reader, so no configured value can forge an [OK]/[WARN] line.
        $result['warnings'] = array_map(self::oneLine(...), $result['warnings']);

        return $result;
    }

    /**
     * @return InitConfig
     */
    private function read(?string $configPath, ?string $contentOverride): array
    {
        $result = [
            'warnings' => [],
            'paths' => [],
            'agents' => [],
            'package_skills' => true,
            'package_subagents' => true,
            'extra_skills_roots' => [],
            'agent_skills' => [],
            // Install-dependent, so advisory: never added to the warnings that make ProjectLayout refuse a Run.
            'agent_skills_ignored' => [],
            // Install-dependent too: a default export the installed voku/agent-skills package does not ship (#1429).
            'agent_skills_missing' => self::missingExportNotices($this->rootPath),
            'recall' => ['document_manifests' => []],
            'map' => ['languages' => null, 'languages_error' => null, 'readers' => [], 'paths' => null, 'paths_error' => null, 'phpstan_config' => null],
            // Empty: the tools the project has set up are used. Null: the setting is invalid and none is.
            'analyzers' => [],
            'contract' => ['focused_test_paths' => [], 'validation' => ['prepare' => [], 'checks' => []]],
            'prompting' => [
                'language' => 'en',
                'blindspots' => ['tone' => self::BLINDSPOT_TONES[0]],
            ],
            'interaction' => [
                'human_explanations' => HumanExplanationPolicy::ASK->value,
                'decision_presentation' => self::DEFAULT_DECISION_PRESENTATION,
                'control_plane' => [
                    'enabled' => false,
                    'host' => '127.0.0.1',
                    'port' => 8088,
                ],
            ],
            'workflow' => [
                'future_work' => [
                    'mode' => FutureWorkMode::FOCUS->value,
                    'max_follow_up_slices' => self::DEFAULT_FOLLOW_UP_SLICES,
                ],
            ],
            'runtime' => ['container' => []],
            'host_policy' => ['publication' => self::PUBLICATION_PROJECTED, 'reason' => null],
            // Only explicitly configured, valid actions; GitActionPolicy derives every effective value (#1656).
            'git_actions' => [],
            'external_issues' => self::NO_ISSUE_PERSISTENCE,
        ];

        if ($configPath === null || trim($configPath) === '') {
            return $result;
        }

        $absoluteConfigPath = $this->resolvePath($configPath);
        if ($contentOverride === null && !is_file($absoluteConfigPath)) {
            // Absent is no config; anything else at that path is an unreadable one, never silently absent.
            if (file_exists($absoluteConfigPath) || is_link($absoluteConfigPath)) {
                $result['warnings'][] = self::NOT_A_FILE_WARNING;
            }

            return $result;
        }

        $content = $contentOverride ?? file_get_contents($absoluteConfigPath);
        if (!is_string($content)) {
            $result['warnings'][] = self::INVALID_JSON_WARNING;

            return $result;
        }

        // Only a JSON object is a config. Decoded associatively, a top-level list such as
        // [] or [{...}] would also be an array and read as an empty config without a warning.
        $decoded = json_decode($content, true);
        $decodedShape = json_decode($content);
        if (!is_array($decoded) || !$decodedShape instanceof stdClass) {
            $result['warnings'][] = self::INVALID_JSON_WARNING;

            return $result;
        }

        $result['paths'] = InitWorkflowPaths::fromDecoded($decoded['paths'] ?? null);

        $result['agents'] = self::agents($decoded);
        $result['package_skills'] = self::packageToggle($decoded, 'package_skills', $result['package_skills'], $result['warnings']);
        $result['package_subagents'] = self::packageToggle($decoded, 'package_subagents', $result['package_subagents'], $result['warnings']);
        $result['extra_skills_roots'] = self::extraSkillsRoots($decoded, $result['warnings']);
        $result['agent_skills'] = $this->agentSkills($decoded, $result['warnings'], $result['agent_skills_ignored']);
        $result['recall'] = self::recall($decoded, $result['recall'], $result['warnings']);

        if (property_exists($decodedShape, 'map')) {
            $result['map'] = (new InitMapSettings($this->rootPath))->read($decodedShape->map, $result['warnings']);
        }
        if (property_exists($decodedShape, 'analyzers')) {
            $result['analyzers'] = InitAnalyzerSettings::read($decodedShape->analyzers, $result['warnings']);
        }
        if (property_exists($decodedShape, 'contract')) {
            $result['contract'] = (new InitContractSettings($this->rootPath))->read($decodedShape->contract, $result['warnings']);
        }
        $result['prompting'] = self::prompting($decodedShape, $decoded, $result['prompting'], $result['warnings']);
        $result['interaction'] = self::interaction($decodedShape, $decoded, $result['interaction'], $result['warnings']);
        $result['workflow'] = self::workflow($decodedShape, $decoded, $result['workflow'], $result['warnings']);

        $result['host_policy'] = self::hostPolicy($decodedShape, $result['host_policy'], $result['warnings']);
        $result['git_actions'] = self::gitActions($decodedShape, $result['git_actions'], $result['warnings']);
        self::checkPlanning($decodedShape, $result['warnings']);
        $result['external_issues'] = self::externalIssues($decodedShape, $result['warnings']);
        $result['runtime'] = self::runtime($decodedShape, $decoded, $result['runtime'], $result['warnings']);

        return $result;
    }

    /**
     * Agent overrides keyed by lower-case agent name; entries without a non-empty status or maps_to are dropped.
     *
     * @param array<mixed> $decoded
     *
     * @return array<string, array<string, string>>
     */
    private static function agents(array $decoded): array
    {
        $result = [];
        $agents = $decoded['agents'] ?? null;
        if (!is_array($agents)) {
            return $result;
        }

        foreach ($agents as $agentName => $agentConfig) {
            if (!is_string($agentName) || !is_array($agentConfig)) {
                continue;
            }

            $normalizedAgentConfig = [];
            foreach (['status', 'maps_to'] as $key) {
                $value = $agentConfig[$key] ?? null;
                if (is_string($value) && $value !== '') {
                    $normalizedAgentConfig[$key] = $value;
                }
            }

            if ($normalizedAgentConfig !== []) {
                $result[strtolower($agentName)] = $normalizedAgentConfig;
            }
        }

        return $result;
    }

    /**
     * package_skills or package_subagents: a boolean, else the default with a warning.
     *
     * @param array<mixed> $decoded
     * @param list<string> $warnings
     */
    private static function packageToggle(array $decoded, string $key, bool $default, array &$warnings): bool
    {
        if (!array_key_exists($key, $decoded)) {
            return $default;
        }
        $value = $decoded[$key];
        if (!is_bool($value)) {
            $warnings[] = '[WARN] setup config: ' . $key . ' must be a boolean';

            return $default;
        }

        return $value;
    }

    /**
     * @param array<mixed> $decoded
     * @param list<string> $warnings
     *
     * @return list<string>
     */
    private static function extraSkillsRoots(array $decoded, array &$warnings): array
    {
        $result = [];
        if (!array_key_exists('extra_skills_roots', $decoded)) {
            return $result;
        }
        $extraSkillRoots = $decoded['extra_skills_roots'];
        if (!is_array($extraSkillRoots)) {
            $warnings[] = '[WARN] setup config: extra_skills_roots must be an array';

            return $result;
        }

        foreach ($extraSkillRoots as $extraSkillRoot) {
            if (!is_string($extraSkillRoot) || trim($extraSkillRoot) === '') {
                $warnings[] = '[WARN] setup config: extra_skills_roots must contain only non-empty strings';

                continue;
            }

            $extraSkillRoot = trim($extraSkillRoot);
            if (preg_match('/[\x00-\x1F\x7F]/', $extraSkillRoot) === 1) {
                $warnings[] = '[WARN] setup config: extra_skills_roots must not contain control characters';

                continue;
            }

            $result[] = $extraSkillRoot;
        }

        return array_values(array_unique($result));
    }

    /**
     * Optional voku/agent-skills skills to install. An entry that is installed by default or not shipped by the
     * installed package goes to $ignored, which is install-dependent and so never a warning.
     *
     * @param array<mixed> $decoded
     * @param list<string> $warnings
     * @param list<string> $ignored
     *
     * @return list<string>
     */
    private function agentSkills(array $decoded, array &$warnings, array &$ignored): array
    {
        $result = [];
        if (!array_key_exists('agent_skills', $decoded)) {
            return $result;
        }
        $agentSkills = $decoded['agent_skills'];
        if (!is_array($agentSkills) || !array_is_list($agentSkills)) {
            $warnings[] = '[WARN] setup config: agent_skills must be a list of voku/agent-skills skill ids';

            return $result;
        }

        $optional = FirstPartyPackageCatalog::optionalAgentSkills($this->rootPath);
        foreach ($agentSkills as $agentSkill) {
            if (!is_string($agentSkill) || trim($agentSkill) === '') {
                $warnings[] = '[WARN] setup config: agent_skills must contain only non-empty strings';

                continue;
            }
            $agentSkill = trim($agentSkill);
            if (in_array($agentSkill, FirstPartyPackageCatalog::AGENT_SKILLS_EXPORTS, true)) {
                $ignored[] = '[INFO] setup config: agent_skills entry ' . self::untrustedValue($agentSkill) . ' is installed by default; ignored, remove it';

                continue;
            }
            if (!in_array($agentSkill, $optional, true)) {
                $ignored[] = '[INFO] setup config: agent_skills entry ' . self::untrustedValue($agentSkill) . ' is not a skill in the installed voku/agent-skills package; ignored';

                continue;
            }
            $result[] = $agentSkill;
        }

        return array_values(array_unique($result));
    }

    /**
     * @param array<mixed> $decoded
     * @param array{document_manifests: list<string>} $default
     * @param list<string> $warnings
     *
     * @return array{document_manifests: list<string>}
     */
    private static function recall(array $decoded, array $default, array &$warnings): array
    {
        $recall = $decoded['recall'] ?? null;
        if ($recall !== null && !is_array($recall)) {
            $warnings[] = '[WARN] setup config: recall must be an object';

            return $default;
        }
        if (!is_array($recall) || !array_key_exists('document_manifests', $recall)) {
            return $default;
        }

        $manifests = $recall['document_manifests'];
        if (!is_array($manifests)) {
            $warnings[] = '[WARN] setup config: recall.document_manifests must be an array';

            return $default;
        }

        $result = $default;
        foreach ($manifests as $manifest) {
            if (!is_string($manifest) || trim($manifest) === '') {
                $warnings[] = '[WARN] setup config: recall.document_manifests must contain only non-empty strings';

                continue;
            }

            $manifest = str_replace('\\', '/', trim($manifest));
            if (PathResolver::isAbsolute($manifest) || in_array('..', explode('/', $manifest), true)) {
                $warnings[] = '[WARN] setup config: recall document manifest must stay inside the project: ' . self::untrustedValue($manifest);

                continue;
            }

            $result['document_manifests'][] = $manifest;
        }
        $result['document_manifests'] = array_values(array_unique($result['document_manifests']));
        sort($result['document_manifests'], SORT_STRING);

        return $result;
    }

    /**
     * @param array<mixed> $decoded
     * @param array{language: string, blindspots: array{tone: 'measured'|'direct'|'unflinching'}} $default
     * @param list<string> $warnings
     *
     * @return array{language: string, blindspots: array{tone: 'measured'|'direct'|'unflinching'}}
     */
    private static function prompting(stdClass $decodedShape, array $decoded, array $default, array &$warnings): array
    {
        if (!property_exists($decodedShape, 'prompting')) {
            return $default;
        }
        $promptingShape = $decodedShape->prompting;
        $prompting = $decoded['prompting'] ?? null;
        if (!$promptingShape instanceof stdClass) {
            $warnings[] = '[WARN] setup config: prompting must be an object';

            return $default;
        }

        $result = $default;
        if (property_exists($promptingShape, 'language')) {
            $language = $prompting['language'] ?? null;
            if (!is_string($language) || preg_match('/\A[a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,8})*\z/', $language) !== 1 || strlen($language) > 35) {
                $warnings[] = '[WARN] setup config: prompting.language must be a BCP 47 language tag';
            } else {
                $result['language'] = strtolower($language);
            }
        }
        if (property_exists($promptingShape, 'blindspots')) {
            $blindspotsShape = $promptingShape->blindspots;
            if (!$blindspotsShape instanceof stdClass) {
                $warnings[] = '[WARN] setup config: prompting.blindspots must be an object';
            } else {
                $blindspots = $prompting['blindspots'];
                foreach (['tone' => self::BLINDSPOT_TONES] as $key => $allowed) {
                    if (!property_exists($blindspotsShape, $key)) {
                        continue;
                    }
                    $value = $blindspots[$key] ?? null;
                    if (!is_string($value) || !in_array($value, $allowed, true)) {
                        $warnings[] = '[WARN] setup config: prompting.blindspots.' . $key . ' must be ' . implode(' or ', $allowed);
                    } else {
                        $result['blindspots'][$key] = $value;
                    }
                }
            }
        }

        return $result;
    }

    /**
     * @param array<mixed> $decoded
     * @param array{human_explanations: 'ask'|'always'|'never', decision_presentation: 'cli'|'html', control_plane: array{enabled: bool, host: string, port: int}} $default
     * @param list<string> $warnings
     *
     * @return array{human_explanations: 'ask'|'always'|'never', decision_presentation: 'cli'|'html', control_plane: array{enabled: bool, host: string, port: int}}
     */
    private static function interaction(stdClass $decodedShape, array $decoded, array $default, array &$warnings): array
    {
        if (!property_exists($decodedShape, 'interaction')) {
            return $default;
        }
        $interactionShape = $decodedShape->interaction;
        $interaction = $decoded['interaction'] ?? null;
        if (!$interactionShape instanceof stdClass) {
            $warnings[] = '[WARN] setup config: interaction must be an object';

            return $default;
        }
        if (!is_array($interaction)) {
            return $default;
        }

        $result = $default;
        if (array_key_exists('human_explanations', $interaction)) {
            $configured = $interaction['human_explanations'];
            $policy = is_string($configured)
                ? HumanExplanationPolicy::tryFrom(strtolower(trim($configured)))
                : null;
            if ($policy === null) {
                $warnings[] = '[WARN] setup config: interaction.human_explanations must be ask, always, or never';
            } else {
                $result['human_explanations'] = $policy->value;
            }
        }

        if (array_key_exists('decision_presentation', $interaction)) {
            $configured = $interaction['decision_presentation'];
            $presentation = is_string($configured) ? strtolower(trim($configured)) : null;
            if ($presentation === null || !in_array($presentation, self::DECISION_PRESENTATIONS, true)) {
                $warnings[] = '[WARN] setup config: interaction.decision_presentation must be cli or html';
            } else {
                $result['decision_presentation'] = $presentation;
            }
        }

        $controlPlane = self::controlPlane($interactionShape, $interaction, $default['control_plane'], $warnings);
        if ($controlPlane !== null) {
            $result['control_plane'] = $controlPlane;
        }

        return $result;
    }

    /**
     * The loopback control plane, or null (keep the default) when it is not configured or any of its values is
     * invalid.
     *
     * @param array<mixed> $interaction
     * @param array{enabled: bool, host: string, port: int} $default
     * @param list<string> $warnings
     *
     * @return array{enabled: bool, host: string, port: int}|null
     */
    private static function controlPlane(stdClass $interactionShape, array $interaction, array $default, array &$warnings): ?array
    {
        if (!property_exists($interactionShape, 'control_plane')) {
            return null;
        }
        $controlPlaneShape = $interactionShape->control_plane;
        $controlPlane = $interaction['control_plane'] ?? null;
        if (!$controlPlaneShape instanceof stdClass || !is_array($controlPlane)) {
            $warnings[] = '[WARN] setup config: interaction.control_plane must be an object';

            return null;
        }

        $enabled = $controlPlane['enabled'] ?? $default['enabled'];
        $host = $controlPlane['host'] ?? $default['host'];
        $port = $controlPlane['port'] ?? $default['port'];
        $valid = true;

        if (!is_bool($enabled)) {
            $warnings[] = '[WARN] setup config: interaction.control_plane.enabled must be a boolean';
            $valid = false;
        }

        if (!is_string($host) || !in_array(strtolower(trim($host)), ['127.0.0.1', 'localhost', '::1'], true)) {
            $warnings[] = '[WARN] setup config: interaction.control_plane.host must be a loopback host';
            $valid = false;
        } else {
            $host = strtolower(trim($host));
        }

        if (!is_int($port) || $port < 1 || $port > 65535) {
            $warnings[] = '[WARN] setup config: interaction.control_plane.port must be an integer from 1 to 65535';
            $valid = false;
        }

        if (!$valid) {
            return null;
        }

        return [
            'enabled' => $enabled,
            'host' => $host,
            'port' => $port,
        ];
    }

    /**
     * @param array<mixed> $decoded
     * @param array{future_work: array{mode: 'focus'|'discover'|'invest', max_follow_up_slices: int}} $default
     * @param list<string> $warnings
     *
     * @return array{future_work: array{mode: 'focus'|'discover'|'invest', max_follow_up_slices: int}}
     */
    private static function workflow(stdClass $decodedShape, array $decoded, array $default, array &$warnings): array
    {
        if (!property_exists($decodedShape, 'workflow')) {
            return $default;
        }
        $workflowShape = $decodedShape->workflow;
        $workflow = $decoded['workflow'] ?? null;
        if (!$workflowShape instanceof stdClass) {
            $warnings[] = '[WARN] setup config: workflow must be an object';

            return $default;
        }
        if (!is_array($workflow) || !property_exists($workflowShape, 'future_work')) {
            return $default;
        }

        $futureWorkShape = $workflowShape->future_work;
        $futureWork = $workflow['future_work'] ?? null;
        if (!$futureWorkShape instanceof stdClass || !is_array($futureWork)) {
            $warnings[] = '[WARN] setup config: workflow.future_work must be an object';

            return $default;
        }

        $result = $default;
        if (array_key_exists('mode', $futureWork)) {
            $configuredMode = $futureWork['mode'];
            $mode = is_string($configuredMode)
                ? self::futureWorkMode($configuredMode)
                : null;
            if ($mode === null) {
                $warnings[] = '[WARN] setup config: workflow.future_work.mode must be focus, discover, or invest';
            } else {
                $result['future_work']['mode'] = $mode->value;
            }
        }

        if (array_key_exists('max_follow_up_slices', $futureWork)) {
            $maximum = $futureWork['max_follow_up_slices'];
            if (!is_int($maximum) || !self::validFollowUpLimit($maximum)) {
                $warnings[] = '[WARN] setup config: workflow.future_work.max_follow_up_slices must be an integer from 1 to ' . self::MAX_FOLLOW_UP_SLICES;
            } else {
                $result['future_work']['max_follow_up_slices'] = $maximum;
            }
        }

        return $result;
    }

    /**
     * A project may record that it does not adopt the projected publication deny
     * rules (direct git push / gh pr create / gh pr merge). The record is
     * attribution, not authenticated permission, and anything malformed keeps the
     * default projection.
     *
     * @param array{publication: 'projected'|'host_managed', reason: non-empty-string|null} $default
     * @param list<string> $warnings
     *
     * @return array{publication: 'projected'|'host_managed', reason: non-empty-string|null}
     */
    private static function hostPolicy(stdClass $decodedShape, array $default, array &$warnings): array
    {
        if (!property_exists($decodedShape, 'host_policy')) {
            return $default;
        }
        $shape = $decodedShape->host_policy;
        if (!$shape instanceof stdClass) {
            $warnings[] = '[WARN] setup config: host_policy must be an object';

            return $default;
        }
        $publication = property_exists($shape, 'publication') ? $shape->publication : self::PUBLICATION_PROJECTED;
        if ($publication === self::PUBLICATION_PROJECTED) {
            return $default;
        }
        if ($publication !== self::PUBLICATION_HOST_MANAGED) {
            $warnings[] = '[WARN] setup config: host_policy.publication must be projected or host_managed';

            return $default;
        }
        // One line: the reason is echoed into line-oriented command output. Format characters (a U+202E bidi
        // override) would reorder what a reader sees, so they go too, and the length is capped.
        $reason = property_exists($shape, 'reason') && is_string($shape->reason)
            ? trim(preg_replace('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]+/u', ' ', mb_scrub($shape->reason, 'UTF-8')) ?? '')
            : '';
        if (mb_strlen($reason, 'UTF-8') > self::MAX_REASON_LENGTH) {
            $reason = rtrim(mb_substr($reason, 0, self::MAX_REASON_LENGTH, 'UTF-8')) . '…';
        }
        if ($reason === '') {
            $warnings[] = '[WARN] setup config: host_policy.publication host_managed requires a non-empty reason';

            return $default;
        }

        return ['publication' => self::PUBLICATION_HOST_MANAGED, 'reason' => $reason];
    }

    /**
     * Report a malformed planning section. The planner reads the committed choices itself, so nothing is loaded here.
     *
     * @param list<string> $warnings
     */
    private static function checkPlanning(stdClass $decodedShape, array &$warnings): void
    {
        if (!property_exists($decodedShape, 'planning')) {
            return;
        }
        if (!$decodedShape->planning instanceof stdClass) {
            $warnings[] = '[WARN] setup config: planning must be an object';

            return;
        }
        foreach (get_object_vars($decodedShape->planning) as $key => $value) {
            $allowed = InitReviewPolicySettings::PLANNING_VALUES[$key] ?? null;
            if ($allowed === null) {
                $warnings[] = '[WARN] setup config: planning has unknown setting ' . self::untrustedValue(sprintf('%s', $key)) . '; expected ' . implode(', ', InitReviewPolicySettings::PLANNING_KEYS);
            } elseif (!in_array($value, $allowed, true)) {
                $warnings[] = '[WARN] setup config: planning.' . $key . ' must be ' . implode(', ', array_slice($allowed, 0, -1)) . ' or ' . $allowed[count($allowed) - 1];
            }
        }
    }

    /**
     * The project's git action preferences (#1656). Only valid, explicitly configured actions are kept; a malformed
     * one is diagnosed and GitActionPolicy reads it as denied, never as permitted.
     *
     * @param array<'commit'|'push'|'pull_request'|'merge', 'denied'|'ask'|'permitted'> $default
     * @param list<string> $warnings
     *
     * @return array<'commit'|'push'|'pull_request'|'merge', 'denied'|'ask'|'permitted'>
     */
    private static function gitActions(stdClass $decodedShape, array $default, array &$warnings): array
    {
        if (!property_exists($decodedShape, 'git_actions')) {
            return $default;
        }
        $shape = $decodedShape->git_actions;
        if (!$shape instanceof stdClass) {
            $warnings[] = GitActionPolicy::SECTION_WARNING;

            return $default;
        }

        $actions = [];
        // get_object_vars() turns a numeric name such as "0" into an int key.
        foreach (get_object_vars($shape) as $action => $value) {
            if (!in_array($action, GitActionPolicy::ACTIONS, true)) {
                $warnings[] = GitActionPolicy::WARNING_PREFIX . ' has unknown action ' . self::untrustedValue(sprintf('%s', $action)) . '; expected ' . implode(', ', GitActionPolicy::ACTIONS);

                continue;
            }
            if (!is_string($value) || !in_array($value, GitActionPolicy::VALUES, true)) {
                $warnings[] = GitActionPolicy::WARNING_PREFIX . '.' . $action . ' must be ' . implode(', ', array_slice(GitActionPolicy::VALUES, 0, -1)) . ' or ' . GitActionPolicy::PERMITTED;

                continue;
            }
            $actions[$action] = $value;
        }

        return $actions;
    }

    /**
     * Whether tracker text and files may be kept in the project, from which sources and where. One invalid or unknown
     * part makes the whole section read as none, so a mistake never allows a copy.
     *
     * @param list<string> $warnings
     *
     * @return array{persistence: 'none'|'local'|'tracked', tracked_sources: list<string>, tracked_destinations: list<string>}
     */
    private static function externalIssues(stdClass $decodedShape, array &$warnings): array
    {
        if (!property_exists($decodedShape, 'external_issues')) {
            return self::NO_ISSUE_PERSISTENCE;
        }
        $shape = $decodedShape->external_issues;
        if (!$shape instanceof stdClass) {
            $warnings[] = self::EXTERNAL_ISSUES_WARNING_PREFIX . ' must be an object';

            return self::NO_ISSUE_PERSISTENCE;
        }

        $persistence = 'none';
        $lists = ['tracked_sources' => [], 'tracked_destinations' => []];
        $errors = [];
        foreach (get_object_vars($shape) as $key => $value) {
            if ($key === 'persistence') {
                if (in_array($value, ['none', 'local', 'tracked'], true)) {
                    $persistence = $value;
                } else {
                    $errors[] = '.persistence must be none, local or tracked';
                }
            } elseif (isset($lists[$key])) {
                $pattern = $key === 'tracked_sources' ? IssueTransfer::SOURCE_PATTERN : IssueTransfer::DESTINATION_PATTERN;
                $entries = is_array($value) ? array_filter($value, static fn (mixed $entry): bool => is_string($entry) && preg_match($pattern, $entry) === 1) : [];
                if (!is_array($value) || count($entries) !== count($value)) {
                    $errors[] = '.' . $key . ($key === 'tracked_sources'
                        ? ' must be a list of systems or GitHub repositories, such as "jira" or "github:owner/repo"'
                        : ' must be a list of repositories as host/path, such as "git.example.com/team/project" (lower-case host, no scheme, no .git)');
                } else {
                    $lists[$key] = array_values($entries);
                }
            } else {
                $errors[] = ' has unknown setting ' . self::untrustedValue(sprintf('%s', $key)) . '; expected persistence, tracked_sources, tracked_destinations';
            }
        }
        foreach ($errors as $error) {
            $warnings[] = self::EXTERNAL_ISSUES_WARNING_PREFIX . $error;
        }

        return $errors === [] ? ['persistence' => $persistence, ...$lists] : self::NO_ISSUE_PERSISTENCE;
    }

    /**
     * @param array<mixed> $decoded
     * @param array{container: array<'service'|'image'|'workdir'|'user', non-empty-string>} $default
     * @param list<string> $warnings
     *
     * @return array{container: array<'service'|'image'|'workdir'|'user', non-empty-string>}
     */
    private static function runtime(stdClass $decodedShape, array $decoded, array $default, array &$warnings): array
    {
        if (!property_exists($decodedShape, 'runtime')) {
            return $default;
        }
        $runtimeShape = $decodedShape->runtime;
        $runtime = $decoded['runtime'] ?? null;
        if (!$runtimeShape instanceof stdClass) {
            $warnings[] = '[WARN] setup config: runtime must be an object';

            return $default;
        }
        if (!is_array($runtime) || !property_exists($runtimeShape, 'container')) {
            return $default;
        }

        $result = $default;
        $result['container'] = self::runtimeContainer($runtimeShape->container, $runtime['container'] ?? null, $warnings);

        return $result;
    }

    /** @return array<'service'|'image'|'workdir'|'user', non-empty-string> */
    public static function runtimePatch(string $json): array
    {
        $warnings = [];
        $patch = self::runtimeContainer(json_decode($json), json_decode($json, true), $warnings);
        if ($warnings !== []) {
            throw new \InvalidArgumentException(implode(' ', $warnings));
        }

        return $patch;
    }

    /**
     * The container the project's tooling runs in. Declared once here so every
     * generated integration (Git hooks today) targets the same runtime instead of
     * depending on which command happened to pass the right flags last.
     *
     * @param list<string> $warnings
     *
     * @return array<'service'|'image'|'workdir'|'user', non-empty-string>
     */
    private static function runtimeContainer(mixed $shape, mixed $container, array &$warnings): array
    {
        if (!$shape instanceof stdClass || !is_array($container)) {
            $warnings[] = '[WARN] setup config: runtime.container must be an object';

            return [];
        }

        $result = [];
        foreach ($container as $key => $value) {
            if (!in_array($key, self::RUNTIME_CONTAINER_KEYS, true)) {
                $warnings[] = '[WARN] setup config: runtime.container.' . self::untrustedValue(sprintf('%s', $key)) . ' is not supported (' . implode(', ', self::RUNTIME_CONTAINER_KEYS) . ')';

                continue;
            }
            $value = is_string($value) ? trim($value) : '';
            if ($value === '') {
                $warnings[] = '[WARN] setup config: runtime.container.' . $key . ' must be a non-empty string';

                continue;
            }
            if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                $warnings[] = '[WARN] setup config: runtime.container.' . $key . ' must not contain control characters';

                continue;
            }
            if ($key === 'workdir' && !str_starts_with($value, '/')) {
                $warnings[] = '[WARN] setup config: runtime.container.workdir must be an absolute path inside the container';

                continue;
            }

            $result[$key] = $value;
        }

        return $result;
    }

    private function resolvePath(string $path): string
    {
        // Recognise Windows/UNC absolute paths without rewriting literal
        // backslashes, which are valid characters in Unix filenames.
        if (
            PathResolver::isAbsolute($path)
            && (
                DIRECTORY_SEPARATOR === '\\'
                || (
                    !str_starts_with($path, '\\\\')
                    && preg_match('/^[a-zA-Z]:[\\\\\\/]/', $path) !== 1
                )
            )
        ) {
            return $path;
        }

        return rtrim($this->rootPath, '/') . '/' . ltrim($path, '/');
    }
}
