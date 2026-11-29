<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use stdClass;
use voku\AgentLoop\FutureWorkMode;
use voku\AgentLoop\HumanExplanationPolicy;
use voku\AgentLoop\PathResolver;

final readonly class InitConfigLoader
{
    private const int MAX_FOLLOW_UP_SLICES = 10;

    public function __construct(private string $rootPath)
    {
    }

    /**
     * @return array{
     *     warnings: list<string>,
     *     paths: array<string, string>,
     *     agents: array<string, array<string, string>>,
     *     package_skills: bool,
     *     package_subagents: bool,
     *     extra_skills_roots: list<string>,
     *     recall: array{document_manifests: list<string>},
     *     map: array{languages: list<string>|null, languages_error: string|null},
     *     prompting: array{language: string, blindspots: array{tone: 'measured'|'direct'|'unflinching'}},
     *     interaction: array{
     *         human_explanations: 'ask'|'always'|'never',
     *         decision_presentation: 'cli'|'html',
     *         decision_advice: array{
     *             mode: 'off'|'rules'|'shadow'|'assist',
     *             provider: 'system_one',
     *             endpoint: string|null,
     *             model: string|null,
     *             token_env: string|null,
     *             data_classification: 'unclassified'|'public_metadata',
     *             timeout_ms: int<100, 10000>,
     *             allow_loopback: bool
     *         },
     *         control_plane: array{enabled: bool, host: string, port: int}
     *     },
     *     workflow: array{future_work: array{mode: 'focus'|'discover'|'invest', max_follow_up_slices: int}},
     *     runtime: array{container: array<'service'|'image'|'workdir'|'user', non-empty-string>},
     *     host_policy: array{present: bool, valid: bool, publication: array{git_push: 'deny'|'host_managed', pr_create: 'deny'|'host_managed', pr_merge: 'deny'|'host_managed'}, reason: string|null}
     * }
     *
     * Optional already-read content lets security-conscious callers inspect a
     * bounded repository file once, without a second unbounded filesystem read.
     */
    public function load(?string $configPath, ?string $contentOverride = null): array
    {
        $result = [
            'warnings' => [],
            'paths' => [],
            'agents' => [],
            'package_skills' => true,
            'package_subagents' => true,
            'extra_skills_roots' => [],
            'recall' => ['document_manifests' => []],
            'map' => ['languages' => null, 'languages_error' => null],
            'prompting' => [
                'language' => 'en',
                'blindspots' => ['tone' => 'measured'],
            ],
            'interaction' => [
                'human_explanations' => HumanExplanationPolicy::ASK->value,
                'decision_presentation' => 'cli',
                'decision_advice' => [
                    'mode' => 'off',
                    'provider' => 'system_one',
                    'endpoint' => null,
                    'model' => null,
                    'token_env' => null,
                    'data_classification' => 'unclassified',
                    'timeout_ms' => 1000,
                    'allow_loopback' => false,
                ],
                'control_plane' => [
                    'enabled' => false,
                    'host' => '127.0.0.1',
                    'port' => 8088,
                ],
            ],
            'workflow' => [
                'future_work' => [
                    'mode' => FutureWorkMode::FOCUS->value,
                    'max_follow_up_slices' => 1,
                ],
            ],
            'runtime' => ['container' => []],
            'host_policy' => [
                'present' => false,
                'valid' => true,
                'publication' => ['git_push' => 'deny', 'pr_create' => 'deny', 'pr_merge' => 'deny'],
                'reason' => null,
            ],
        ];

        if ($configPath === null || trim($configPath) === '') {
            return $result;
        }

        $absoluteConfigPath = $this->resolvePath($configPath);
        if ($contentOverride === null && !file_exists($absoluteConfigPath) && !is_link($absoluteConfigPath)) {
            return $result;
        }

        if ($contentOverride === null && (!is_file($absoluteConfigPath) || !is_readable($absoluteConfigPath))) {
            $result['host_policy'] = $this->invalidHostPolicy(
                $result['warnings'],
                '[WARN] init config: init.json is not a readable file',
            );

            return $result;
        }

        $content = $contentOverride ?? @file_get_contents($absoluteConfigPath);
        if (!is_string($content)) {
            $result['host_policy'] = $this->invalidHostPolicy($result['warnings'], '[WARN] init config: invalid JSON');

            return $result;
        }

        $decodedShape = json_decode($content);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $result['host_policy'] = $this->invalidHostPolicy($result['warnings'], '[WARN] init config: invalid JSON');

            return $result;
        }
        if (!$decodedShape instanceof stdClass) {
            $result['host_policy'] = $this->invalidHostPolicy($result['warnings'], '[WARN] init config: root must be a JSON object');

            return $result;
        }

        $decoded = json_decode($content, true);
        if (!is_array($decoded)) {
            $result['host_policy'] = $this->invalidHostPolicy($result['warnings'], '[WARN] init config: invalid JSON');

            return $result;
        }

        $paths = $decoded['paths'] ?? null;
        if (is_array($paths)) {
            foreach ([
                'skills_root',
                'subagents_root',
                'codex_hooks_root',
                'claude_hooks_root',
                'tools_root',
                // Workflow state locations. state_root moves the whole tree at
                // once; the rest override one branch of it independently, which
                // is what a project that grew its own conventions actually needs.
                'state_root',
                'board_root',
                'sessions_root',
                'learning_root',
                'recall_root',
                'map_root',
            ] as $key) {
                $value = $paths[$key] ?? null;
                if (is_string($value) && $value !== '') {
                    $result['paths'][$key] = $value;
                }
            }
        }

        $agents = $decoded['agents'] ?? null;
        if (is_array($agents)) {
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
                    $result['agents'][strtolower($agentName)] = $normalizedAgentConfig;
                }
            }
        }

        if (array_key_exists('package_skills', $decoded)) {
            if (!is_bool($decoded['package_skills'])) {
                $result['warnings'][] = '[WARN] init config: package_skills must be a boolean';
            } else {
                $result['package_skills'] = $decoded['package_skills'];
            }
        }

        if (array_key_exists('package_subagents', $decoded)) {
            if (!is_bool($decoded['package_subagents'])) {
                $result['warnings'][] = '[WARN] init config: package_subagents must be a boolean';
            } else {
                $result['package_subagents'] = $decoded['package_subagents'];
            }
        }

        if (array_key_exists('extra_skills_roots', $decoded)) {
            $extraSkillRoots = $decoded['extra_skills_roots'];
            if (!is_array($extraSkillRoots)) {
                $result['warnings'][] = '[WARN] init config: extra_skills_roots must be an array';
            } else {
                foreach ($extraSkillRoots as $extraSkillRoot) {
                    if (!is_string($extraSkillRoot) || trim($extraSkillRoot) === '') {
                        $result['warnings'][] = '[WARN] init config: extra_skills_roots must contain only non-empty strings';

                        continue;
                    }

                    $extraSkillRoot = trim($extraSkillRoot);
                    if (preg_match('/[\x00-\x1F\x7F]/', $extraSkillRoot) === 1) {
                        $result['warnings'][] = '[WARN] init config: extra_skills_roots must not contain control characters';

                        continue;
                    }

                    $result['extra_skills_roots'][] = $extraSkillRoot;
                }
                $result['extra_skills_roots'] = array_values(array_unique($result['extra_skills_roots']));
            }
        }

        $recall = $decoded['recall'] ?? null;
        if ($recall !== null && !is_array($recall)) {
            $result['warnings'][] = '[WARN] init config: recall must be an object';
        } elseif (is_array($recall) && array_key_exists('document_manifests', $recall)) {
            $manifests = $recall['document_manifests'];
            if (!is_array($manifests)) {
                $result['warnings'][] = '[WARN] init config: recall.document_manifests must be an array';
            } else {
                foreach ($manifests as $manifest) {
                    if (!is_string($manifest) || trim($manifest) === '') {
                        $result['warnings'][] = '[WARN] init config: recall.document_manifests must contain only non-empty strings';

                        continue;
                    }

                    $manifest = str_replace('\\', '/', trim($manifest));
                    if (PathResolver::isAbsolute($manifest) || in_array('..', explode('/', $manifest), true)) {
                        $result['warnings'][] = '[WARN] init config: recall document manifest must stay inside the project: ' . $manifest;

                        continue;
                    }

                    $result['recall']['document_manifests'][] = $manifest;
                }
                $result['recall']['document_manifests'] = array_values(array_unique($result['recall']['document_manifests']));
                sort($result['recall']['document_manifests'], SORT_STRING);
            }
        }

        $result['host_policy'] = $this->readHostPolicy($decodedShape, $result['warnings']);
        if (property_exists($decodedShape, 'map')) {
            $result['map'] = (new InitMapSettings())->read($decodedShape->map, $result['warnings']);
        }

        $promptingShape = $decodedShape->prompting ?? null;
        if (property_exists($decodedShape, 'prompting')) {
            if (!$promptingShape instanceof stdClass) {
                $result['warnings'][] = '[WARN] init config: prompting must be an object';
            } else {
                $prompting = $decoded['prompting'];
                if (property_exists($promptingShape, 'language')) {
                    $language = $prompting['language'] ?? null;
                    if (!is_string($language) || preg_match('/\A[a-zA-Z]{2,3}(?:-[a-zA-Z0-9]{2,8})*\z/', $language) !== 1 || strlen($language) > 35) {
                        $result['warnings'][] = '[WARN] init config: prompting.language must be a BCP 47 language tag';
                    } else {
                        $result['prompting']['language'] = strtolower($language);
                    }
                }
                if (property_exists($promptingShape, 'blindspots')) {
                    $blindspotsShape = $promptingShape->blindspots;
                    if (!$blindspotsShape instanceof stdClass) {
                        $result['warnings'][] = '[WARN] init config: prompting.blindspots must be an object';
                    } else {
                        $blindspots = $prompting['blindspots'];
                        foreach (['tone' => ['measured', 'direct', 'unflinching']] as $key => $allowed) {
                            if (!property_exists($blindspotsShape, $key)) {
                                continue;
                            }
                            $value = $blindspots[$key] ?? null;
                            if (!is_string($value) || !in_array($value, $allowed, true)) {
                                $result['warnings'][] = '[WARN] init config: prompting.blindspots.' . $key . ' must be ' . implode(' or ', $allowed);
                            } else {
                                $result['prompting']['blindspots'][$key] = $value;
                            }
                        }
                    }
                }
            }
        }
        $hasInteraction = property_exists($decodedShape, 'interaction');
        $interactionShape = $hasInteraction ? $decodedShape->interaction : null;
        $interaction = $decoded['interaction'] ?? null;
        if ($hasInteraction && !$interactionShape instanceof stdClass) {
            $result['warnings'][] = '[WARN] init config: interaction must be an object';
        } elseif ($interactionShape instanceof stdClass && is_array($interaction)) {
            if (array_key_exists('human_explanations', $interaction)) {
                $configured = $interaction['human_explanations'];
                $policy = is_string($configured)
                    ? HumanExplanationPolicy::tryFrom(strtolower(trim($configured)))
                    : null;
                if ($policy === null) {
                    $result['warnings'][] = '[WARN] init config: interaction.human_explanations must be ask, always, or never';
                } else {
                    $result['interaction']['human_explanations'] = $policy->value;
                }
            }

            if (array_key_exists('decision_presentation', $interaction)) {
                $configured = $interaction['decision_presentation'];
                $presentation = is_string($configured) ? strtolower(trim($configured)) : null;
                if ($presentation === null || !in_array($presentation, ['cli', 'html'], true)) {
                    $result['warnings'][] = '[WARN] init config: interaction.decision_presentation must be cli or html';
                } else {
                    $result['interaction']['decision_presentation'] = $presentation;
                }
            }

            if (property_exists($interactionShape, 'decision_advice')) {
                $advisorShape = $interactionShape->decision_advice;
                $advisor = $interaction['decision_advice'] ?? null;
                if (!$advisorShape instanceof stdClass || !is_array($advisor)) {
                    $result['warnings'][] = '[WARN] init config: interaction.decision_advice must be an object';
                } else {
                    $allowedModes = ['off', 'rules', 'shadow', 'assist'];
                    $configuredMode = $advisor['mode'] ?? 'off';
                    $provider = $advisor['provider'] ?? 'system_one';
                    $classification = $advisor['data_classification'] ?? 'unclassified';
                    $endpoint = $advisor['endpoint'] ?? null;
                    $model = $advisor['model'] ?? null;
                    $tokenEnvironment = $advisor['token_env'] ?? null;
                    $timeout = $advisor['timeout_ms'] ?? 1000;
                    $allowLoopback = $advisor['allow_loopback'] ?? false;
                    $valid = is_string($configuredMode) && in_array($configuredMode, $allowedModes, true)
                        && $provider === 'system_one'
                        && in_array($classification, ['unclassified', 'public_metadata'], true)
                        && ($endpoint === null || (is_string($endpoint) && $endpoint !== ''))
                        && ($model === null || (is_string($model) && preg_match('/\\A[A-Za-z0-9._-]{1,80}\\z/', $model) === 1))
                        && ($tokenEnvironment === null || (is_string($tokenEnvironment) && preg_match('/\\A[A-Z_][A-Z0-9_]*\\z/', $tokenEnvironment) === 1))
                        && is_int($timeout) && $timeout >= 100 && $timeout <= 10000
                        && is_bool($allowLoopback);
                    if (
                        $valid
                        && in_array($configuredMode, ['assist', 'shadow'], true)
                        && ($classification !== 'public_metadata' || $endpoint === null)
                    ) {
                        $valid = false;
                    }

                    if (!$valid) {
                        $result['warnings'][] = '[WARN] init config: interaction.decision_advice is invalid or remote inference lacks an explicitly classified public endpoint';
                    } else {
                        $result['interaction']['decision_advice'] = [
                            'mode' => $configuredMode,
                            'provider' => 'system_one',
                            'endpoint' => $endpoint,
                            'model' => $model,
                            'token_env' => $tokenEnvironment,
                            'data_classification' => $classification,
                            'timeout_ms' => $timeout,
                            'allow_loopback' => $allowLoopback,
                        ];
                    }
                }
            }

            if (property_exists($interactionShape, 'control_plane')) {
                $controlPlaneShape = $interactionShape->control_plane;
                $controlPlane = $interaction['control_plane'] ?? null;
                if (!$controlPlaneShape instanceof stdClass || !is_array($controlPlane)) {
                    $result['warnings'][] = '[WARN] init config: interaction.control_plane must be an object';
                } else {
                    $enabled = $controlPlane['enabled'] ?? false;
                    $host = $controlPlane['host'] ?? '127.0.0.1';
                    $port = $controlPlane['port'] ?? 8088;
                    $valid = true;

                    if (!is_bool($enabled)) {
                        $result['warnings'][] = '[WARN] init config: interaction.control_plane.enabled must be a boolean';
                        $valid = false;
                    }

                    if (!is_string($host) || !in_array(strtolower(trim($host)), ['127.0.0.1', 'localhost', '::1'], true)) {
                        $result['warnings'][] = '[WARN] init config: interaction.control_plane.host must be a loopback host';
                        $valid = false;
                    } else {
                        $host = strtolower(trim($host));
                    }

                    if (!is_int($port) || $port < 1 || $port > 65535) {
                        $result['warnings'][] = '[WARN] init config: interaction.control_plane.port must be an integer from 1 to 65535';
                        $valid = false;
                    }

                    if ($valid) {
                        $result['interaction']['control_plane'] = [
                            'enabled' => $enabled,
                            'host' => $host,
                            'port' => $port,
                        ];
                    }
                }
            }
        }

        $hasWorkflow = property_exists($decodedShape, 'workflow');
        $workflowShape = $hasWorkflow ? $decodedShape->workflow : null;
        $workflow = $decoded['workflow'] ?? null;
        if ($hasWorkflow && !$workflowShape instanceof stdClass) {
            $result['warnings'][] = '[WARN] init config: workflow must be an object';
        } elseif ($workflowShape instanceof stdClass && is_array($workflow) && property_exists($workflowShape, 'future_work')) {
            $futureWorkShape = $workflowShape->future_work;
            $futureWork = $workflow['future_work'] ?? null;
            if (!$futureWorkShape instanceof stdClass || !is_array($futureWork)) {
                $result['warnings'][] = '[WARN] init config: workflow.future_work must be an object';
            } else {
                if (array_key_exists('mode', $futureWork)) {
                    $configuredMode = $futureWork['mode'];
                    $mode = is_string($configuredMode)
                        ? FutureWorkMode::tryFrom(strtolower(trim($configuredMode)))
                        : null;
                    if ($mode === null) {
                        $result['warnings'][] = '[WARN] init config: workflow.future_work.mode must be focus, discover, or invest';
                    } else {
                        $result['workflow']['future_work']['mode'] = $mode->value;
                    }
                }

                if (array_key_exists('max_follow_up_slices', $futureWork)) {
                    $maximum = $futureWork['max_follow_up_slices'];
                    if (!is_int($maximum) || $maximum < 1 || $maximum > self::MAX_FOLLOW_UP_SLICES) {
                        $result['warnings'][] = '[WARN] init config: workflow.future_work.max_follow_up_slices must be an integer from 1 to ' . self::MAX_FOLLOW_UP_SLICES;
                    } else {
                        $result['workflow']['future_work']['max_follow_up_slices'] = $maximum;
                    }
                }
            }
        }

        $hasRuntime = property_exists($decodedShape, 'runtime');
        $runtimeShape = $hasRuntime ? $decodedShape->runtime : null;
        $runtime = $decoded['runtime'] ?? null;
        if ($hasRuntime && !$runtimeShape instanceof stdClass) {
            $result['warnings'][] = '[WARN] init config: runtime must be an object';
        } elseif ($runtimeShape instanceof stdClass && is_array($runtime) && property_exists($runtimeShape, 'container')) {
            $result['runtime']['container'] = $this->runtimeContainer(
                $runtimeShape->container,
                $runtime['container'] ?? null,
                $result['warnings'],
            );
        }

        return $result;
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
    private function runtimeContainer(mixed $shape, mixed $container, array &$warnings): array
    {
        if (!$shape instanceof stdClass || !is_array($container)) {
            $warnings[] = '[WARN] init config: runtime.container must be an object';

            return [];
        }

        $result = [];
        foreach ($container as $key => $value) {
            if (!in_array($key, ['service', 'image', 'workdir', 'user'], true)) {
                $warnings[] = '[WARN] init config: runtime.container.' . $key . ' is not supported (service, image, workdir, user)';

                continue;
            }
            $value = is_string($value) ? trim($value) : '';
            if ($value === '') {
                $warnings[] = '[WARN] init config: runtime.container.' . $key . ' must be a non-empty string';

                continue;
            }
            if (preg_match('/[\x00-\x1F\x7F]/', $value) === 1) {
                $warnings[] = '[WARN] init config: runtime.container.' . $key . ' must not contain control characters';

                continue;
            }
            if ($key === 'workdir' && !str_starts_with($value, '/')) {
                $warnings[] = '[WARN] init config: runtime.container.workdir must be an absolute path inside the container';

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

    /**
     * @param list<string> $warnings
     *
     * @return array{present: true, valid: false, publication: array{git_push: 'deny', pr_create: 'deny', pr_merge: 'deny'}, reason: null}
     */
    private function invalidHostPolicy(array &$warnings, string $warning): array
    {
        $warnings[] = $warning;
        $warnings[] = '[WARN] init config: host_policy cannot be safely projected from an invalid config';

        return [
            'present' => true,
            'valid' => false,
            'publication' => ['git_push' => 'deny', 'pr_create' => 'deny', 'pr_merge' => 'deny'],
            'reason' => null,
        ];
    }

    /** @param list<string> $warnings
     *  @return array{present: bool, valid: bool, publication: array{git_push: 'deny'|'host_managed', pr_create: 'deny'|'host_managed', pr_merge: 'deny'|'host_managed'}, reason: string|null}
     */
    private function readHostPolicy(?stdClass $root, array &$warnings): array
    {
        $defaults = [
            'present' => false,
            'valid' => true,
            'publication' => ['git_push' => 'deny', 'pr_create' => 'deny', 'pr_merge' => 'deny'],
            'reason' => null,
        ];
        if ($root === null || !property_exists($root, 'host_policy')) {
            return $defaults;
        }

        $defaults['present'] = true;
        $invalid = static function (string $message) use (&$warnings, &$defaults): array {
            $warnings[] = '[WARN] init config: ' . $message;
            $defaults['valid'] = false;
            $defaults['publication'] = ['git_push' => 'deny', 'pr_create' => 'deny', 'pr_merge' => 'deny'];
            $defaults['reason'] = null;

            return $defaults;
        };

        $policy = $root->host_policy;
        if (!$policy instanceof stdClass) {
            return $invalid('host_policy must be an object');
        }
        foreach (array_keys(get_object_vars($policy)) as $key) {
            if (!in_array($key, ['publication', 'reason'], true)) {
                return $invalid('host_policy contains an unknown setting: ' . self::quotedConfigKey($key));
            }
        }
        if (!property_exists($policy, 'publication') || !$policy->publication instanceof stdClass) {
            return $invalid('host_policy.publication must be an object');
        }

        $publication = $policy->publication;
        foreach (array_keys(get_object_vars($publication)) as $key) {
            if (!in_array($key, ['git_push', 'pr_create', 'pr_merge'], true)) {
                return $invalid('host_policy.publication contains an unknown operation: ' . self::quotedConfigKey($key));
            }
        }
        foreach (['git_push', 'pr_create', 'pr_merge'] as $operation) {
            if (!property_exists($publication, $operation)) {
                continue;
            }
            $value = $publication->{$operation};
            if (!is_string($value) || !in_array($value, ['deny', 'host_managed'], true)) {
                return $invalid('host_policy.publication.' . $operation . ' must be deny or host_managed');
            }
            $defaults['publication'][$operation] = $value;
        }

        $hasWaiver = in_array('host_managed', $defaults['publication'], true);
        if (property_exists($policy, 'reason')) {
            if (!is_string($policy->reason) || trim($policy->reason) === '') {
                return $invalid('host_policy.reason must be a non-empty string');
            }
            $defaults['reason'] = trim($policy->reason);
        }
        if ($hasWaiver && $defaults['reason'] === null) {
            return $invalid('host_policy.reason is required when a publication operation is host_managed');
        }

        return $defaults;
    }

    private static function quotedConfigKey(string|int $key): string
    {
        return json_encode($key, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
