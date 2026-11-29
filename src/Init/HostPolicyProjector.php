<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use InvalidArgumentException;
use JsonException;
use stdClass;
use voku\AgentLoop\PackageResources;
use voku\AgentLoop\ProjectLayout;

/**
 * Projects the small repository-level authority policy that agent-loop needs
 * into host-native configuration without taking ownership of unrelated config.
 */
final readonly class HostPolicyProjector
{
    /** @var non-empty-list<non-empty-string> */
    private const array HOSTS = ['codex', 'claude', 'opencode', 'cursor'];

    /** @var array{command: non-empty-string, timeout: positive-int, failClosed: true} */
    private const array CURSOR_AUTHORITY_HOOK = [
        'command' => 'php .cursor/hooks/authority_policy.php',
        'timeout' => 10,
        'failClosed' => true,
    ];

    private const string LEGACY_CURSOR_AUTHORITY_HOOK_SHA256 = 'd5cd57eb40f6862ead96503070f9025948de2d204c1e5251c0618bb52ef1b91f';

    /** @var list<'git_push'|'pr_create'|'pr_merge'> */
    private const array PUBLICATION_OPERATIONS = ['git_push', 'pr_create', 'pr_merge'];

    public function __construct(private string $rootPath)
    {
    }

    /** @return non-empty-list<non-empty-string> */
    public static function supportedAgents(): array
    {
        return self::HOSTS;
    }

    /**
     * @return array{
     *     status: 'ready'|'missing'|'conflict'|'manual'|'waived',
     *     path: non-empty-string,
     *     detail: non-empty-string,
     *     publication: array{git_push: 'deny'|'host_managed', pr_create: 'deny'|'host_managed', pr_merge: 'deny'|'host_managed'},
     *     reason: string|null,
     *     residual_restrictions: list<array{operation: string, path: non-empty-string, rule: string, proposed_action: 'remove_exact_rule'|'review_manually'}>,
     *     config_warnings: list<string>
     * }
     */
    public function inspect(string $agent): array
    {
        $config = $this->policyConfig();
        $inspection = match ($agent) {
            'codex' => $this->inspectCodex($config),
            'claude' => $this->inspectClaude($config),
            'opencode' => $this->inspectOpenCode($config),
            'cursor' => $this->inspectCursor($config),
            default => throw new InvalidArgumentException('Host policy projection is not supported for agent: ' . $agent),
        };
        $inspection['publication'] = $config['host_policy']['publication'];
        $inspection['reason'] = $config['host_policy']['reason'];
        $residualInspection = $this->residualRestrictions($agent, $config);
        $inspection['residual_restrictions'] = $residualInspection['restrictions'];
        if ($residualInspection['warning'] !== null) {
            $inspection['detail'] .= '; ' . $residualInspection['warning'];
        }
        $inspection['config_warnings'] = array_values(array_filter(
            $config['warnings'],
            static fn (string $warning): bool => str_contains($warning, 'host_policy'),
        ));
        if (!$config['host_policy']['valid']) {
            $inspection['status'] = 'conflict';
            $inspection['detail'] = 'Configuration warning: ' . implode('; ', $inspection['config_warnings'])
                . '; publication policy fails closed to deny. ' . $inspection['detail'];
        }
        foreach ($inspection['residual_restrictions'] as $restriction) {
            if ($restriction['proposed_action'] === 'review_manually') {
                $inspection['status'] = 'conflict';
                $inspection['detail'] .= '; broader residual ' . $restriction['operation'] . ' denial at ' . $restriction['path']
                    . ' (' . $restriction['rule'] . ') overlaps the publication command; Manual review required because a safe exact removal cannot be established';
                continue;
            }

            $inspection['detail'] .= '; residual ' . $restriction['operation'] . ' denial at ' . $restriction['path']
                . ' (' . $restriction['rule'] . ') remains; proposed_action=remove_exact_rule after separate owner confirmation';
        }

        return $inspection;
    }

    /**
     * @return array{changed: bool, path: non-empty-string, detail: non-empty-string}
     */
    public function sync(string $agent, bool $dryRun = false, bool $force = false): array
    {
        return $this->syncWithPolicyConfig($agent, $dryRun, $force, $this->validatedPolicyConfig());
    }

    /**
     * @param non-empty-list<non-empty-string> $agents
     *
     * @return array<non-empty-string, array{changed: bool, path: non-empty-string, detail: non-empty-string}>
     */
    public function syncAll(array $agents, bool $dryRun = false, bool $force = false): array
    {
        $config = $this->validatedPolicyConfig();
        $results = [];
        foreach ($agents as $agent) {
            try {
                $results[$agent] = $this->syncWithPolicyConfig($agent, $dryRun, $force, $config);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidArgumentException('[' . $agent . '] ' . $exception->getMessage(), 0, $exception);
            }
        }

        return $results;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array{changed: bool, path: non-empty-string, detail: non-empty-string}
     */
    private function syncWithPolicyConfig(string $agent, bool $dryRun, bool $force, array $config): array
    {
        $result = match ($agent) {
            'codex' => $this->syncCodex($dryRun, $force, $config),
            'claude' => $this->syncClaude($dryRun, $force, $config),
            'opencode' => $this->syncOpenCode($dryRun, $force, $config),
            'cursor' => $this->syncCursor($dryRun, $force, $config),
            default => throw new InvalidArgumentException('Host policy projection is not supported for agent: ' . $agent),
        };
        $residualInspection = $this->residualRestrictions($agent, $config);
        if ($residualInspection['warning'] !== null) {
            $result['detail'] .= '; ' . $residualInspection['warning'];
        }
        foreach ($residualInspection['restrictions'] as $restriction) {
            if ($restriction['proposed_action'] === 'review_manually') {
                $result['detail'] .= '; broader residual ' . $restriction['operation'] . ' denial at ' . $restriction['path']
                    . ' (' . $restriction['rule'] . ') overlaps the publication command; Manual review required because a safe exact removal cannot be established';
                continue;
            }

            $result['detail'] .= '; residual ' . $restriction['operation'] . ' denial at ' . $restriction['path']
                . ' (' . $restriction['rule'] . ') remains; proposed_action=remove_exact_rule after separate owner confirmation';
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function validatedPolicyConfig(): array
    {
        $config = $this->policyConfig();
        if (!$config['host_policy']['valid']) {
            throw new InvalidArgumentException(implode('; ', array_filter(
                $config['warnings'],
                static fn (string $warning): bool => str_contains($warning, 'host_policy'),
            )));
        }

        return $config;
    }

    /**
     * Auto Mode classifier configuration is not read from shared project
     * settings. Report that host-owned fact without pretending repo projection
     * can configure it.
     *
     * @return non-empty-string
     */
    public static function claudeUserScopeAction(): string
    {
        return 'Claude Auto Mode classifier configuration is user/local/managed scoped, not shared-project scoped. Agent-loop project deny rules for direct command forms configured as deny are hard; alternate executable, git option/config, quoted-subcommand, shell-wrapper, MCP, and other authority routes remain separate and unclaimed.';
    }

    /**
     * @param array<string, mixed> $policyConfig
     *
     * @return array{status: 'ready'|'missing'|'conflict'|'manual'|'waived', path: non-empty-string, detail: non-empty-string}
     */
    private function inspectCodex(array $policyConfig): array
    {
        $path = $this->codexPath();
        $required = $this->deniedOperations($policyConfig);
        if (!is_file($path)) {
            return $required === []
                ? ['status' => 'waived', 'path' => $path, 'detail' => 'Codex publication policy is waived by project configuration']
                : ['status' => 'missing', 'path' => $path, 'detail' => 'agent-loop Codex policy file is missing'];
        }

        $content = file_get_contents($path);
        if (!is_string($content)) {
            return ['status' => 'conflict', 'path' => $path, 'detail' => 'agent-loop Codex policy file is unreadable'];
        }

        $canonical = $this->canonicalCodexOperations($content, $policyConfig);
        if ($canonical === null && $this->hasHostManagedOperation($policyConfig)) {
            $present = $this->codexDeniedOperations($content);
            if (array_diff($required, $present) !== []) {
                return ['status' => 'conflict', 'path' => $path, 'detail' => 'Existing Codex rules are project-owned and preserved; required agent-loop policy cannot be safely reconciled automatically'];
            }

            return [
                'status' => $required === [] ? 'waived' : 'ready',
                'path' => $path,
                'detail' => $required === []
                    ? 'Codex publication policy is waived by project configuration; existing project rules are preserved'
                    : 'Required Codex publication denials are present; additional project-owned rules are preserved',
            ];
        }
        if ($canonical === null && $this->normalizeText($content) !== $this->normalizeText($this->codexRules($policyConfig))) {
            return ['status' => 'conflict', 'path' => $path, 'detail' => 'agent-loop Codex policy file differs from the managed policy'];
        }
        if ($canonical !== null && array_diff($required, $canonical) !== []) {
            return ['status' => 'missing', 'path' => $path, 'detail' => 'Codex forbidden publication-prefix policy is missing required operations: ' . implode(', ', array_diff($required, $canonical))];
        }

        return [
            'status' => $required === [] ? 'waived' : 'ready',
            'path' => $path,
            'detail' => ($required === [] ? 'Codex publication policy is waived by project configuration' : 'repository Codex forbidden publication-prefix policy is current')
                . '; project trust remains host-owned; agent-loop does not project mcp_servers or MCP-specific policy, and its managed PreToolUse matcher covers Bash only',
        ];
    }

    /**
     * @param array<string, mixed> $policyConfig
     *
     * @return array{status: 'ready'|'missing'|'conflict'|'manual'|'waived', path: non-empty-string, detail: non-empty-string}
     */
    private function inspectClaude(array $policyConfig): array
    {
        $path = $this->claudePath();
        if (!is_file($path)) {
            return $this->deniedOperations($policyConfig) === []
                ? ['status' => 'waived', 'path' => $path, 'detail' => 'Claude publication policy is waived by project configuration']
                : ['status' => 'missing', 'path' => $path, 'detail' => 'Claude project settings are missing the agent-loop permission policy'];
        }

        try {
            $settings = $this->readJsonObject($path);
            $permissions = $this->claudePermissionLists($settings, $path);
        } catch (InvalidArgumentException $exception) {
            return [
                'status' => 'conflict',
                'path' => $path,
                'detail' => self::failureDetail($exception->getMessage(), 'Claude project settings could not be inspected'),
            ];
        }

        foreach ($this->deniedOperations($policyConfig) as $operation) {
            $rule = self::claudeRule($operation);
            // A permissive entry is reported even when deny also lists the rule.
            // Claude resolves that contradiction in favour of deny, so this is a
            // policy-hygiene conflict rather than an open boundary, but reporting
            // it ready would leave a contradiction nothing can clean up.
            if (in_array($rule, $permissions['allow'], true) || in_array($rule, $permissions['ask'], true)) {
                return [
                    'status' => 'conflict',
                    'path' => $path,
                    'detail' => 'Claude project permission conflicts with the required deny boundary: ' . $rule,
                ];
            }
            if (in_array($rule, $permissions['deny'], true)) {
                continue;
            }

            return ['status' => 'missing', 'path' => $path, 'detail' => 'Claude project deny permission is missing: ' . $rule];
        }

        return $this->deniedOperations($policyConfig) === []
            ? ['status' => 'waived', 'path' => $path, 'detail' => 'Claude publication policy is waived by project configuration; existing project rules are preserved']
            : ['status' => 'ready', 'path' => $path, 'detail' => 'Claude direct-form project deny policy is current; alternate invocation and non-Bash authority routes remain separate and unclaimed'];
    }

    /**
     * @param array<string, mixed> $policyConfig
     *
     * @return array{status: 'ready'|'missing'|'conflict'|'manual'|'waived', path: non-empty-string, detail: non-empty-string}
     */
    private function inspectCursor(array $policyConfig): array
    {
        $path = $this->cursorHooksPath();
        if (!is_file($path)) {
            return $this->deniedOperations($policyConfig) === []
                ? ['status' => 'waived', 'path' => $path, 'detail' => 'Cursor publication policy is waived by project configuration']
                : ['status' => 'missing', 'path' => $path, 'detail' => 'Cursor project hooks are missing the agent-loop authority guard'];
        }

        try {
            $config = $this->readJsonObject($path);
            $state = $this->cursorHookState($config, $path);
        } catch (InvalidArgumentException $exception) {
            return [
                'status' => 'conflict',
                'path' => $path,
                'detail' => self::failureDetail($exception->getMessage(), 'Cursor project hooks could not be inspected'),
            ];
        }

        if ($state['index'] === null) {
            return $this->deniedOperations($policyConfig) === []
                ? ['status' => 'waived', 'path' => $path, 'detail' => 'Cursor publication policy is waived by project configuration; no publication guard is projected']
                : ['status' => 'missing', 'path' => $path, 'detail' => 'Cursor beforeShellExecution is missing the agent-loop authority guard'];
        }
        if ($state['managed'] !== self::CURSOR_AUTHORITY_HOOK) {
            return ['status' => 'conflict', 'path' => $path, 'detail' => 'Cursor agent-loop authority hook differs from the fail-closed managed definition'];
        }

        $source = file_get_contents(PackageResources::cursorAuthorityHook());
        if (!is_string($source)) {
            return ['status' => 'conflict', 'path' => $path, 'detail' => 'Packaged Cursor authority hook is unreadable'];
        }

        $target = $this->cursorAuthorityHookPath();
        if (!is_file($target)) {
            return ['status' => 'missing', 'path' => $path, 'detail' => 'Cursor authority hook script is missing: ' . $target];
        }
        $installed = file_get_contents($target);
        if (is_string($installed) && $this->hasHostManagedOperation($policyConfig) && $this->isLegacyCursorHook($installed)) {
            return [
                'status' => $this->deniedOperations($policyConfig) === [] ? 'waived' : 'ready',
                'path' => $path,
                'detail' => 'Existing Cursor hook still denies all three publication operations; it is preserved pending a separately reviewed owner edit',
            ];
        }
        if (!is_string($installed) || !hash_equals(hash('sha256', $source), hash('sha256', $installed))) {
            return ['status' => 'conflict', 'path' => $path, 'detail' => 'Cursor authority hook script differs from the packaged guard'];
        }

        return [
            'status' => $this->deniedOperations($policyConfig) === [] ? 'waived' : 'ready',
            'path' => $path,
            'detail' => ($this->deniedOperations($policyConfig) === [] ? 'Cursor publication policy is waived by project configuration' : 'Cursor beforeShellExecution shell authority guard is projected with failClosed=true')
                . '; live Cursor execution remains unverified',
        ];
    }

    /**
     * @param array<string, mixed> $policyConfig
     *
     * @return array{status: 'ready'|'missing'|'conflict'|'manual'|'waived', path: non-empty-string, detail: non-empty-string}
     */
    private function inspectOpenCode(array $policyConfig): array
    {
        $path = $this->openCodePath();
        $required = $this->deniedOperations($policyConfig);
        if (!is_file($path) && is_file($this->openCodeJsoncPath())) {
            return [
                'status' => 'manual',
                'path' => $this->openCodeJsoncPath(),
                'detail' => 'opencode.jsonc exists; agent-loop cannot safely inspect retained publication restrictions or rewrite comment-bearing JSONC automatically; review it manually',
            ];
        }
        if (!is_file($path)) {
            return $required === []
                ? ['status' => 'waived', 'path' => $path, 'detail' => 'OpenCode publication policy is waived by project configuration']
                : ['status' => 'missing', 'path' => $path, 'detail' => 'OpenCode project permission policy is missing'];
        }

        try {
            $config = $this->readJsonObject($path);
        } catch (InvalidArgumentException $exception) {
            return [
                'status' => 'conflict',
                'path' => $path,
                'detail' => self::failureDetail($exception->getMessage(), 'OpenCode project configuration could not be inspected'),
            ];
        }

        $permission = self::jsonObjectOrNull($config['permission'] ?? null);
        if ($permission === null) {
            // A JSON array is not a repairable absence: sync refuses it, so
            // reporting missing would advertise a repair that cannot succeed.
            if (array_key_exists('permission', $config)) {
                return ['status' => 'conflict', 'path' => $path, 'detail' => 'OpenCode permission is not a JSON object; agent-loop merges granular rules only into an object'];
            }

            return $required === []
                ? ['status' => 'waived', 'path' => $path, 'detail' => 'OpenCode publication policy is waived by project configuration; existing project settings are preserved']
                : ['status' => 'missing', 'path' => $path, 'detail' => 'OpenCode permission object is missing'];
        }

        $bash = self::openCodeBashRulesOrNull($permission['bash'] ?? null);
        if ($bash === null) {
            if (array_key_exists('bash', $permission)) {
                return ['status' => 'conflict', 'path' => $path, 'detail' => 'OpenCode permission.bash is not a JSON object; agent-loop merges granular rules only into an object'];
            }

            return $required === []
                ? ['status' => 'waived', 'path' => $path, 'detail' => 'OpenCode publication policy is waived by project configuration; existing project settings are preserved']
                : ['status' => 'missing', 'path' => $path, 'detail' => 'OpenCode permission.bash object is missing'];
        }
        foreach ($required as $operation) {
            $pattern = self::openCodePattern($operation);
            $decision = 'deny';
            $current = $bash[$pattern] ?? null;
            if ($current === $decision) {
                continue;
            }
            if ($current !== null) {
                return ['status' => 'conflict', 'path' => $path, 'detail' => 'OpenCode permission conflicts for pattern: ' . $pattern];
            }

            return ['status' => 'missing', 'path' => $path, 'detail' => 'OpenCode permission is missing pattern: ' . $pattern];
        }

        return $required === []
            ? ['status' => 'waived', 'path' => $path, 'detail' => 'OpenCode publication policy is waived by project configuration; existing project rules are preserved']
            : ['status' => 'ready', 'path' => $path, 'detail' => 'OpenCode deny policy is current and remains effective under --auto'];
    }

    /**
     * @param array<string, mixed> $policyConfig
     *
     * @return array{changed: bool, path: non-empty-string, detail: non-empty-string}
     */
    private function syncCodex(bool $dryRun, bool $force, array $policyConfig): array
    {
        $path = $this->codexPath();
        $required = $this->deniedOperations($policyConfig);
        $managed = $this->hasHostManagedOperation($policyConfig);
        if ($required === [] && $managed) {
            return ['changed' => false, 'path' => $path, 'detail' => 'Codex publication policy is waived by project configuration; existing project rules are preserved'];
        }

        $desired = $this->codexRules($policyConfig, $required);
        if (is_file($path)) {
            $existing = file_get_contents($path);
            if (!is_string($existing)) {
                throw new InvalidArgumentException('Unable to read Codex policy file: ' . $path);
            }
            $canonical = $this->canonicalCodexOperations($existing, $policyConfig);
            if ($canonical !== null && $managed) {
                $union = array_values(array_unique([...$canonical, ...$required]));
                $desired = $this->codexRules($policyConfig, $union);
                if ($union === $canonical) {
                    return ['changed' => false, 'path' => $path, 'detail' => 'Codex publication policy is current; existing project denials are preserved'];
                }
            } elseif ($managed && array_diff($required, $this->codexDeniedOperations($existing)) === []) {
                return ['changed' => false, 'path' => $path, 'detail' => 'Required Codex publication denials are present; existing project rules are preserved'];
            } elseif ($this->normalizeText($existing) === $this->normalizeText($desired)) {
                return ['changed' => false, 'path' => $path, 'detail' => 'Codex forbidden publication-prefix policy is current'];
            } elseif ($managed) {
                throw new InvalidArgumentException('Codex policy file contains project-owned rules; host-managed publication policy preserves it and cannot safely merge required denials: ' . $path);
            } elseif (!$force) {
                throw new InvalidArgumentException('Codex policy file already exists with different content: ' . $path . ' (use --force only after reviewing the diff)');
            }
        }

        if (!$dryRun) {
            $this->writeFile($path, $desired);
        }

        return ['changed' => true, 'path' => $path, 'detail' => 'Codex forbidden publication-prefix policy ' . ($dryRun ? 'would be written' : 'written')];
    }

    /**
     * @param array<string, mixed> $policyConfig
     *
     * @return array{changed: bool, path: non-empty-string, detail: non-empty-string}
     */
    private function syncClaude(bool $dryRun, bool $force, array $policyConfig): array
    {
        $path = $this->claudePath();
        $required = $this->deniedOperations($policyConfig);
        $managed = $this->hasHostManagedOperation($policyConfig);
        if ($required === [] && $managed) {
            return ['changed' => false, 'path' => $path, 'detail' => 'Claude publication policy is waived by project configuration; existing project rules are preserved'];
        }
        $settings = is_file($path) ? $this->readJsonObject($path) : [];
        $permissions = $this->claudePermissionLists($settings, $path);

        $allow = $permissions['allow'];
        $ask = $permissions['ask'];
        $deny = $permissions['deny'];
        $changed = false;

        foreach ($required as $operation) {
            $rule = self::claudeRule($operation);
            $conflicts = in_array($rule, $allow, true) || in_array($rule, $ask, true);
            if ($conflicts && (!$force || $managed)) {
                throw new InvalidArgumentException(
                    'Claude permission already owns ' . $rule . ' as allow/ask; '
                    . ($managed ? 'host-managed publication policy preserves project-owned rules' : 'use --force only after reviewing the change to deny'),
                );
            }

            if ($conflicts) {
                $allow = array_values(array_filter($allow, static fn (string $value): bool => $value !== $rule));
                $ask = array_values(array_filter($ask, static fn (string $value): bool => $value !== $rule));
                $changed = true;
            }

            if (!in_array($rule, $deny, true)) {
                $deny[] = $rule;
                $changed = true;
            }
        }

        if (!$changed) {
            return ['changed' => false, 'path' => $path, 'detail' => 'Claude direct-form project deny policy is current'];
        }

        $rawPermissions = self::assertJsonObject(
            self::objectBoundary($settings, 'permissions'),
            'Claude settings permissions must be an object',
            $path,
        );
        $rawPermissions['allow'] = $allow;
        $rawPermissions['ask'] = $ask;
        $rawPermissions['deny'] = array_values(array_unique($deny));
        $settings['permissions'] = $rawPermissions;

        if (!$dryRun) {
            $this->writeJson($path, $settings);
        }

        return ['changed' => true, 'path' => $path, 'detail' => 'Claude direct-form project deny policy ' . ($dryRun ? 'would be merged' : 'merged')];
    }

    /**
     * @param array<string, mixed> $policyConfig
     *
     * @return array{changed: bool, path: non-empty-string, detail: non-empty-string}
     */
    private function syncCursor(bool $dryRun, bool $force, array $policyConfig): array
    {
        $path = $this->cursorHooksPath();
        $required = $this->deniedOperations($policyConfig);
        $managed = $this->hasHostManagedOperation($policyConfig);
        $allWaived = $required === [] && $managed;
        $config = null;
        $state = null;
        $target = $this->cursorAuthorityHookPath();
        if ($allWaived) {
            if (!is_file($path)) {
                return ['changed' => false, 'path' => $path, 'detail' => 'Cursor publication policy is waived by project configuration; existing hooks are preserved'];
            }

            $config = $this->readJsonObject($path);
            $state = $this->cursorHookState($config, $path);
            if ($state['index'] === null
                || $state['managed'] !== self::CURSOR_AUTHORITY_HOOK
                || is_file($target)) {
                return ['changed' => false, 'path' => $path, 'detail' => 'Cursor publication policy is waived by project configuration; existing hooks are preserved'];
            }
        }
        $config ??= is_file($path) ? $this->readJsonObject($path) : [];
        $state ??= $this->cursorHookState($config, $path);

        $entries = $state['entries'];
        // The all-waived repair path only restores the referenced managed
        // script. Preserve the project's existing hooks.json bytes, including
        // accepted legacy shapes that omit the optional version field.
        $configChanged = !$allWaived && !array_key_exists('version', $config);

        if ($state['index'] === null) {
            $entries[] = self::cursorAuthorityHookObject();
            $configChanged = true;
        } elseif ($state['managed'] !== self::CURSOR_AUTHORITY_HOOK) {
            if (!$force || $managed) {
                throw new InvalidArgumentException(
                    'Cursor agent-loop authority hook already exists with different settings; '
                    . ($managed ? 'host-managed publication policy preserves project-owned hooks' : 'use --force only after reviewing the change to failClosed=true'),
                );
            }
            $entries[$state['index']] = self::cursorAuthorityHookObject();
            $configChanged = true;
        }

        $source = file_get_contents(PackageResources::cursorAuthorityHook());
        if (!is_string($source)) {
            throw new InvalidArgumentException('Unable to read packaged Cursor authority hook: ' . PackageResources::cursorAuthorityHook());
        }

        $targetContent = is_file($target) ? file_get_contents($target) : false;
        if (is_file($target) && !is_string($targetContent)) {
            throw new InvalidArgumentException('Unable to read existing Cursor authority hook: ' . $target);
        }
        if (is_string($targetContent) && $managed && $this->isLegacyCursorHook($targetContent)) {
            if ($allWaived) {
                return ['changed' => false, 'path' => $path, 'detail' => 'Cursor policy is waived by project configuration; existing all-operation hook is preserved for owner review'];
            }

            return ['changed' => false, 'path' => $path, 'detail' => 'Existing Cursor hook is preserved pending a separately reviewed owner edit'];
        }
        if (is_string($targetContent) && $managed && !hash_equals(hash('sha256', $source), hash('sha256', $targetContent))) {
            throw new InvalidArgumentException('Cursor hook contains project-owned content; host-managed publication policy preserves it and cannot replace it automatically: ' . $target);
        }
        $scriptChanged = false;
        if (is_string($targetContent) && !hash_equals(hash('sha256', $source), hash('sha256', $targetContent))) {
            if (!$force) {
                throw new InvalidArgumentException(
                    'Cursor authority hook script already exists with different content: ' . $target
                    . ' (use --force only after reviewing the diff)',
                );
            }
            $scriptChanged = true;
        } elseif (!is_string($targetContent)) {
            $scriptChanged = true;
        }

        if (!$configChanged && !$scriptChanged) {
            return ['changed' => false, 'path' => $path, 'detail' => 'Cursor fail-closed authority policy is current'];
        }

        if (!$dryRun) {
            if ($scriptChanged) {
                $this->writeFile($target, $source);
            }
            if ($configChanged) {
                $hooks = $state['hooks'];
                $hooks['beforeShellExecution'] = $entries;
                $config['version'] = 1;
                $config['hooks'] = $hooks;
                $this->writeJson($path, $config);
            }
        }

        return [
            'changed' => true,
            'path' => $path,
            'detail' => 'Cursor fail-closed beforeShellExecution shell authority policy ' . ($dryRun ? 'would be merged' : 'merged'),
        ];
    }

    /**
     * @param array<string, mixed> $policyConfig
     *
     * @return array{changed: bool, path: non-empty-string, detail: non-empty-string}
     */
    private function syncOpenCode(bool $dryRun, bool $force, array $policyConfig): array
    {
        $required = $this->deniedOperations($policyConfig);
        $managed = $this->hasHostManagedOperation($policyConfig);
        $path = $this->openCodePath();
        if ($required === [] && $managed) {
            return ['changed' => false, 'path' => $path, 'detail' => 'OpenCode publication policy is waived by project configuration; existing project rules are preserved'];
        }
        if (!is_file($path) && is_file($this->openCodeJsoncPath())) {
            throw new InvalidArgumentException('opencode.jsonc exists; refusing to rewrite comment-bearing JSONC automatically: ' . $this->openCodeJsoncPath());
        }

        $config = is_file($path) ? $this->readJsonObject($path) : ['$schema' => 'https://opencode.ai/config.json'];
        $permission = self::assertJsonObject(
            self::objectBoundary($config, 'permission'),
            'OpenCode permission must be an object before agent-loop can merge granular rules',
            $path,
        );
        $bash = self::assertJsonObject(
            self::objectBoundary($permission, 'bash'),
            'OpenCode permission.bash must be an object before agent-loop can merge granular rules',
            $path,
        );

        $changed = false;
        foreach ($required as $operation) {
            $pattern = self::openCodePattern($operation);
            $decision = 'deny';
            $current = $bash[$pattern] ?? null;
            if ($current === $decision) {
                continue;
            }
            if ($current !== null && (!$force || $managed)) {
                throw new InvalidArgumentException(
                    'OpenCode permission already owns pattern ' . $pattern
                    . ' with decision type/value ' . get_debug_type($current)
                    . '/' . (is_scalar($current) ? (string) $current : '<non-scalar>')
                    . ($managed ? '; host-managed publication policy preserves project-owned rules' : '; use --force only after reviewing the policy change'),
                );
            }
            $bash[$pattern] = $decision;
            $changed = true;
        }

        if (!$changed) {
            return ['changed' => false, 'path' => $path, 'detail' => 'OpenCode permission policy is current'];
        }

        $permission['bash'] = $bash;
        $config['permission'] = $permission;
        if (!$dryRun) {
            $this->writeJson($path, $config);
        }

        return ['changed' => true, 'path' => $path, 'detail' => 'OpenCode permission policy ' . ($dryRun ? 'would be merged' : 'merged')];
    }

    private static function cursorAuthorityHookObject(): stdClass
    {
        $hook = new stdClass();
        $hook->command = self::CURSOR_AUTHORITY_HOOK['command'];
        $hook->timeout = self::CURSOR_AUTHORITY_HOOK['timeout'];
        $hook->failClosed = self::CURSOR_AUTHORITY_HOOK['failClosed'];

        return $hook;
    }

    /**
     * @param array<string, mixed> $config
     * @return array{
     *     hooks: array<string, mixed>,
     *     entries: list<mixed>,
     *     index: int|null,
     *     managed: array<string, mixed>|null,
     *     noncanonical_references: list<string>
     * }
     */
    private function cursorHookState(array $config, string $path): array
    {
        if (array_key_exists('version', $config) && $config['version'] !== 1) {
            throw new InvalidArgumentException('Cursor hooks.json version must be 1 before agent-loop can merge its guard: ' . $path);
        }

        $hooks = self::assertJsonObject(
            self::objectBoundary($config, 'hooks'),
            'Cursor hooks must be a JSON object before agent-loop can merge its guard',
            $path,
        );

        $entries = $hooks['beforeShellExecution'] ?? [];
        if (!is_array($entries) || !array_is_list($entries)) {
            throw new InvalidArgumentException('Cursor hooks.beforeShellExecution must be a JSON array: ' . $path);
        }

        $managedIndex = null;
        $managed = null;
        $noncanonicalReferences = [];
        foreach ($entries as $index => $entry) {
            $hook = self::jsonObjectOrNull($entry);
            if ($hook === null) {
                throw new InvalidArgumentException('Cursor beforeShellExecution entries must be JSON objects: ' . $path);
            }
            $command = $hook['command'] ?? null;
            if ($command === self::CURSOR_AUTHORITY_HOOK['command']) {
                if ($managedIndex !== null) {
                    throw new InvalidArgumentException('Cursor hooks.json contains the agent-loop authority hook more than once: ' . $path);
                }
                $managedIndex = $index;
                $managed = $hook;
                continue;
            }

            if (is_string($command)
                && str_contains(str_replace('\\', '/', $command), '.cursor/hooks/authority_policy.php')) {
                $noncanonicalReferences[] = $command;
            }
        }

        /** @var list<mixed> $entries */
        return [
            'hooks' => $hooks,
            'entries' => $entries,
            'index' => $managedIndex,
            'managed' => $managed,
            'noncanonical_references' => $noncanonicalReferences,
        ];
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{allow: list<string>, ask: list<string>, deny: list<string>}
     */
    private function claudePermissionLists(array $settings, string $path): array
    {
        $permissions = self::assertJsonObject(
            self::objectBoundary($settings, 'permissions'),
            'Claude settings permissions must be an object',
            $path,
        );

        $allow = $permissions['allow'] ?? [];
        $ask = $permissions['ask'] ?? [];
        $deny = $permissions['deny'] ?? [];
        if (!is_array($allow) || !is_array($ask) || !is_array($deny)) {
            throw new InvalidArgumentException('Claude permissions.allow/ask/deny must be arrays: ' . $path);
        }

        return [
            'allow' => $this->stringList($allow, 'Claude permissions.allow', $path),
            'ask' => $this->stringList($ask, 'Claude permissions.ask', $path),
            'deny' => $this->stringList($deny, 'Claude permissions.deny', $path),
        ];
    }

    /**
     * @param array<array-key, mixed> $values
     * @return list<string>
     */
    private function stringList(array $values, string $label, string $path): array
    {
        $result = [];
        foreach ($values as $value) {
            if (!is_string($value) || $value === '') {
                throw new InvalidArgumentException($label . ' must contain only non-empty strings: ' . $path);
            }
            $result[] = $value;
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function readJsonObject(string $path): array
    {
        $content = file_get_contents($path);
        if (!is_string($content)) {
            throw new InvalidArgumentException('Unable to read JSON configuration: ' . $path);
        }

        try {
            $decoded = json_decode($content, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Invalid JSON configuration ' . $path . ': ' . $exception->getMessage(), previous: $exception);
        }

        return self::assertJsonObject(self::jsonObjectOrNull($decoded), 'JSON configuration must contain an object', $path);
    }

    /** @param array<string, mixed> $data */
    private function writeJson(string $path, array $data): void
    {
        try {
            $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Unable to encode JSON configuration ' . $path . ': ' . $exception->getMessage(), previous: $exception);
        }

        $this->writeFile($path, $json . "\n");
    }

    private function writeFile(string $path, string $content): void
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new InvalidArgumentException('Unable to create policy directory: ' . $directory);
        }
        if (file_put_contents($path, $content) === false) {
            throw new InvalidArgumentException('Unable to write host policy: ' . $path);
        }
    }

    /**
     * Host schemas treat a JSON object and a JSON array as different things, so
     * decoding keeps objects as stdClass instead of collapsing {} and [] onto
     * the same PHP value. Only the asserted level is converted, which also lets
     * untouched nested objects re-encode as objects rather than as arrays.
     *
     * @param array<string, mixed>|null $object
     *
     * @return array<string, mixed>
     */
    private static function assertJsonObject(?array $object, string $label, string $path): array
    {
        if ($object === null) {
            throw new InvalidArgumentException($label . ': ' . $path);
        }

        return $object;
    }

    /**
     * An absent boundary is a repairable absence, but a present one must
     * already be a JSON object. Treating an explicit null as absent would let
     * sync overwrite it while inspection reports the same value as a conflict.
     *
     * @param array<string, mixed> $parent
     *
     * @return array<string, mixed>|null
     */
    private static function objectBoundary(array $parent, string $key): ?array
    {
        if (!array_key_exists($key, $parent)) {
            return [];
        }

        return self::jsonObjectOrNull($parent[$key]);
    }

    /**
     * Single conversion boundary between a decoded JSON object and the
     * associative arrays the rest of this projector works with.
     *
     * @return array<string, mixed>|null
     */
    private static function jsonObjectOrNull(mixed $value): ?array
    {
        if (!$value instanceof stdClass) {
            return null;
        }

        return get_object_vars($value);
    }

    /**
     * JSON object keys that look numeric become integers in PHP arrays. Keep
     * that runtime possibility visible here because OpenCode rule keys are
     * strings, and malformed numeric keys must be ignored safely.
     *
     * @return array<array-key, mixed>|null
     */
    private static function openCodeBashRulesOrNull(mixed $value): ?array
    {
        if (!$value instanceof stdClass) {
            return null;
        }

        return get_object_vars($value);
    }

    /**
     * An owner exception carries no guarantee of a non-empty message, so keep a
     * host-specific fallback rather than reporting an inspection failure with
     * an empty detail.
     *
     * @param non-empty-string $fallback
     *
     * @return non-empty-string
     */
    private static function failureDetail(string $message, string $fallback): string
    {
        return $message === '' ? $fallback : $message;
    }

    /** @return array<string, mixed> */
    private function policyConfig(): array
    {
        $layout = new ProjectLayout($this->rootPath);

        return (new InitConfigLoader($this->rootPath))->load($layout->configPath());
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array{git_push: 'deny'|'host_managed', pr_create: 'deny'|'host_managed', pr_merge: 'deny'|'host_managed'}
     */
    private function publicationModes(array $config): array
    {
        return $config['host_policy']['publication'];
    }

    /**
     * @param array<string, mixed> $config
     * @return list<string>
     */
    private function deniedOperations(array $config): array
    {
        return array_keys(array_filter(
            $this->publicationModes($config),
            static fn (string $mode): bool => $mode === 'deny',
        ));
    }

    /** @param array<string, mixed> $config */
    private function hasHostManagedOperation(array $config): bool
    {
        return in_array('host_managed', $this->publicationModes($config), true);
    }

    /**
     * @param array<string, mixed> $policyConfig
     *
     * @return array{
     *     restrictions: list<array{operation: string, path: non-empty-string, rule: string, proposed_action: 'remove_exact_rule'|'review_manually'}>,
     *     warning: non-empty-string|null
     * }
     */
    private function residualRestrictions(string $agent, array $policyConfig): array
    {
        $modes = $this->publicationModes($policyConfig);
        /** @var list<'git_push'|'pr_create'|'pr_merge'> $present */
        $present = [];
        $path = match ($agent) {
            'claude' => $this->claudePath(),
            'codex' => $this->codexPath(),
            'opencode' => $this->openCodePath(),
            'cursor' => $this->cursorAuthorityHookPath(),
            default => '',
        };
        if ($path === '' || !is_file($path)) {
            return ['restrictions' => [], 'warning' => null];
        }

        $manualReview = [];
        if ($agent === 'claude') {
            try {
                $permissions = $this->claudePermissionLists($this->readJsonObject($path), $path);
                foreach (self::PUBLICATION_OPERATIONS as $operation) {
                    $exactRule = self::claudeRule($operation);
                    if (in_array($exactRule, $permissions['deny'], true)) {
                        $present[] = $operation;
                    }

                    if ($modes[$operation] !== 'host_managed') {
                        continue;
                    }

                    foreach ($permissions['deny'] as $rule) {
                        if ($rule === $exactRule) {
                            continue;
                        }
                        if (!self::claudeRuleMayMatchOperation($rule, $operation)) {
                            continue;
                        }

                        $manualReview[] = [
                            'operation' => $operation,
                            'path' => $path,
                            'rule' => $rule,
                            'proposed_action' => 'review_manually',
                        ];
                    }
                }
            } catch (InvalidArgumentException $exception) {
                return $this->residualInspectionFailure('Claude', $path, $exception);
            }
        } elseif ($agent === 'codex') {
            $content = file_get_contents($path);
            if (is_string($content)) {
                $rules = $this->codexForbiddenPrefixRules($content);
                foreach ($rules as $rule) {
                    foreach (self::PUBLICATION_OPERATIONS as $operation) {
                        if (in_array($operation, $rule['exact_operations'], true)) {
                            $present[] = $operation;
                        }
                        if ($modes[$operation] !== 'host_managed') {
                            continue;
                        }

                        $overlaps = $rule['patterns'] === [];
                        foreach ($rule['patterns'] as $pattern) {
                            if (self::codexPrefixMayMatchOperation($pattern, $operation)) {
                                $overlaps = true;
                                break;
                            }
                        }
                        if (!$overlaps || in_array($operation, $rule['exact_operations'], true)) {
                            continue;
                        }

                        $manualReview[] = [
                            'operation' => $operation,
                            'path' => $path,
                            'rule' => $rule['rule'],
                            'proposed_action' => 'review_manually',
                        ];
                    }
                }
            }
        } elseif ($agent === 'opencode') {
            try {
                $config = $this->readJsonObject($path);
                $permission = self::jsonObjectOrNull($config['permission'] ?? null) ?? [];
                $bash = self::openCodeBashRulesOrNull($permission['bash'] ?? null) ?? [];
                foreach (self::PUBLICATION_OPERATIONS as $operation) {
                    if ($modes[$operation] !== 'host_managed') {
                        continue;
                    }

                    $exactPattern = self::openCodePattern($operation);
                    if (($bash[$exactPattern] ?? null) === 'deny') {
                        $present[] = $operation;
                    }

                    foreach ($bash as $rule => $decision) {
                        // PHP may convert numeric JSON object keys such as "0" to ints;
                        // those keys cannot match any supported publication command pattern.
                        if (!is_string($rule)) {
                            continue;
                        }
                        if ($decision !== 'deny' || $rule === $exactPattern) {
                            continue;
                        }
                        if (!self::openCodePatternMayMatchOperation($rule, $operation)) {
                            continue;
                        }

                        $manualReview[] = [
                            'operation' => $operation,
                            'path' => $path,
                            'rule' => $rule,
                            'proposed_action' => 'review_manually',
                        ];
                    }
                }
            } catch (InvalidArgumentException $exception) {
                return $this->residualInspectionFailure('OpenCode', $path, $exception);
            }
        } elseif ($agent === 'cursor') {
            $hooksPath = $this->cursorHooksPath();
            if (is_file($hooksPath)) {
                try {
                    $hookState = $this->cursorHookState($this->readJsonObject($hooksPath), $hooksPath);
                } catch (InvalidArgumentException $exception) {
                    return $this->residualInspectionFailure('Cursor', $hooksPath, $exception);
                }

                $content = file_get_contents($path);
                if (is_string($content) && $this->isLegacyCursorHook($content)) {
                    if ($hookState['index'] !== null) {
                        $present = self::PUBLICATION_OPERATIONS;
                    }

                    foreach ($hookState['noncanonical_references'] as $command) {
                        foreach (self::PUBLICATION_OPERATIONS as $operation) {
                            if ($modes[$operation] !== 'host_managed') {
                                continue;
                            }

                            $manualReview[] = [
                                'operation' => $operation,
                                'path' => $hooksPath,
                                'rule' => 'noncanonical hook command: ' . $command,
                                'proposed_action' => 'review_manually',
                            ];
                        }
                    }
                }
            }
        }

        $residual = [];
        foreach ($present as $operation) {
            if ($modes[$operation] === 'host_managed') {
                $residual[] = [
                    'operation' => $operation,
                    'path' => $path,
                    'rule' => $this->ruleLabel($agent, $operation),
                    'proposed_action' => 'remove_exact_rule',
                ];
            }
        }

        return ['restrictions' => [...$residual, ...$manualReview], 'warning' => null];
    }

    /**
     * @return array{
     *     restrictions: list<array{operation: string, path: non-empty-string, rule: string, proposed_action: 'remove_exact_rule'|'review_manually'}>,
     *     warning: non-empty-string
     * }
     */
    private function residualInspectionFailure(string $host, string $path, InvalidArgumentException $exception): array
    {
        return [
            'restrictions' => [],
            'warning' => 'Unable to inspect residual ' . $host . ' publication restrictions at ' . $path . ': ' . $exception->getMessage(),
        ];
    }

    private static function claudeRule(string $operation): string
    {
        return match ($operation) {
            'git_push' => 'Bash(git push *)',
            'pr_create' => 'Bash(gh pr create *)',
            'pr_merge' => 'Bash(gh pr merge *)',
            default => throw new InvalidArgumentException('Unknown publication operation: ' . $operation),
        };
    }

    private static function claudeRuleMayMatchOperation(string $rule, string $operation): bool
    {
        $commands = match ($operation) {
            'git_push' => [
                'Bash(git push)',
                'Bash(git push origin main)',
                'Bash(git push origin main --force)',
                'Bash(git push --force-with-lease)',
            ],
            'pr_create' => [
                'Bash(gh pr create)',
                'Bash(gh pr create --title example)',
            ],
            'pr_merge' => [
                'Bash(gh pr merge 123)',
                'Bash(gh pr merge 123 --squash)',
            ],
            default => [],
        };
        $quotedRule = preg_quote($rule, '/');
        $pattern = '/^' . str_replace(['\\*', '\\?'], ['.*', '.'], $quotedRule) . '$/D';

        foreach ($commands as $command) {
            if (preg_match($pattern, $command) === 1) {
                return true;
            }
        }

        if (preg_match('/\ABash\((.*)\)\z/s', $rule, $matches) !== 1) {
            return false;
        }
        $expected = match ($operation) {
            'git_push' => ['git', 'push'],
            'pr_create' => ['gh', 'pr', 'create'],
            'pr_merge' => ['gh', 'pr', 'merge'],
            default => [],
        };
        $ruleWords = preg_split('/\s+/', trim($matches[1]));
        if (!is_array($ruleWords) || $ruleWords === [] || $expected === []) {
            return false;
        }

        foreach ($ruleWords as $start => $firstRuleWord) {
            if ($start > 0 && trim($firstRuleWord, "\"'") === '*') {
                continue;
            }
            $matched = 0;
            for ($index = $start; $index < count($ruleWords); ++$index) {
                $ruleWord = basename(trim($ruleWords[$index], "\"'"));
                $remainingCommand = implode(' ', array_slice($expected, $matched));
                if (fnmatch($ruleWord, $remainingCommand, FNM_NOESCAPE)) {
                    return true;
                }
                if (fnmatch($ruleWord, $expected[$matched], FNM_NOESCAPE)) {
                    ++$matched;
                    if ($matched === count($expected)) {
                        return true;
                    }

                    continue;
                }

                break;
            }
        }

        return false;
    }

    private static function openCodePattern(string $operation): string
    {
        return match ($operation) {
            'git_push' => 'git push *',
            'pr_create' => 'gh pr create *',
            'pr_merge' => 'gh pr merge *',
            default => throw new InvalidArgumentException('Unknown publication operation: ' . $operation),
        };
    }

    private static function openCodePatternMayMatchOperation(string $pattern, string $operation): bool
    {
        $command = match ($operation) {
            'git_push' => 'git push',
            'pr_create' => 'gh pr create',
            'pr_merge' => 'gh pr merge',
            default => throw new InvalidArgumentException('Unknown publication operation: ' . $operation),
        };
        $tokens = self::openCodeGlobTokens($pattern);

        return self::globMayMatchPrefix($tokens, $command)
            || self::globMayMatchPrefix($tokens, $command . ' ');
    }

    /** @return list<string> */
    private static function openCodeGlobTokens(string $pattern): array
    {
        $characters = str_split($pattern);
        $tokens = [];
        for ($index = 0; $index < count($characters); ++$index) {
            $character = $characters[$index];
            if ($character === '*' || $character === '?') {
                $tokens[] = $character;
                continue;
            }

            if ($character === '[') {
                $closing = null;
                for ($candidate = $index + 1; $candidate < count($characters); ++$candidate) {
                    if ($characters[$candidate] === ']') {
                        $closing = $candidate;
                        break;
                    }
                }
                if ($closing !== null && $closing > $index + 1) {
                    $tokens[] = implode('', array_slice($characters, $index, $closing - $index + 1));
                    $index = $closing;
                    continue;
                }
            }

            $tokens[] = $character;
        }

        return $tokens;
    }

    /** @param list<string> $tokens */
    private static function globMayMatchPrefix(array $tokens, string $prefix): bool
    {
        $states = self::globEpsilonClosure($tokens, [0]);
        foreach (str_split($prefix) as $character) {
            $next = [];
            foreach ($states as $state) {
                $token = $tokens[$state] ?? null;
                if ($token === '*') {
                    $next[] = $state;
                } elseif ($token === '?' || ($token !== null && str_starts_with($token, '[') && fnmatch($token, $character, FNM_NOESCAPE))) {
                    $next[] = $state + 1;
                } elseif ($token === $character) {
                    $next[] = $state + 1;
                }
            }
            $states = self::globEpsilonClosure($tokens, $next);
            if ($states === []) {
                return false;
            }
        }

        return $states !== [];
    }

    /**
     * @param list<string> $tokens
     * @param list<int> $states
     *
     * @return list<int>
     */
    private static function globEpsilonClosure(array $tokens, array $states): array
    {
        $seen = [];
        $pending = $states;
        while ($pending !== []) {
            $state = array_pop($pending);
            if (isset($seen[$state])) {
                continue;
            }
            $seen[$state] = true;
            if (($tokens[$state] ?? null) === '*') {
                $pending[] = $state + 1;
            }
        }
        $closed = array_map('intval', array_keys($seen));
        sort($closed);

        return $closed;
    }

    private static function codexPattern(string $operation): string
    {
        return match ($operation) {
            'git_push' => 'pattern = ["git", "push"]',
            'pr_create' => 'pattern = ["gh", "pr", "create"]',
            'pr_merge' => 'pattern = ["gh", "pr", "merge"]',
            default => throw new InvalidArgumentException('Unknown publication operation: ' . $operation),
        };
    }

    private function ruleLabel(string $agent, string $operation): string
    {
        return match ($agent) {
            'claude' => self::claudeRule($operation),
            'codex' => self::codexPattern($operation),
            'opencode' => self::openCodePattern($operation) . ' => deny',
            'cursor' => match ($operation) {
                'git_push' => 'git push',
                'pr_create' => 'gh pr create',
                'pr_merge' => 'gh pr merge',
                default => throw new InvalidArgumentException('Unknown publication operation: ' . $operation),
            },
            default => throw new InvalidArgumentException('Unknown host for publication rule: ' . $agent),
        };
    }

    private function isLegacyCursorHook(string $content): bool
    {
        $normalized = str_replace("\r\n", "\n", $content);

        return hash_equals(self::LEGACY_CURSOR_AUTHORITY_HOOK_SHA256, hash('sha256', rtrim($normalized, "\n")));
    }

    /** @return non-empty-string */
    private function codexPath(): string
    {
        return rtrim($this->rootPath, '/') . '/.codex/rules/agent-loop.rules';
    }

    /** @return non-empty-string */
    private function claudePath(): string
    {
        return rtrim($this->rootPath, '/') . '/.claude/settings.json';
    }

    /** @return non-empty-string */
    private function cursorHooksPath(): string
    {
        return rtrim($this->rootPath, '/') . '/.cursor/hooks.json';
    }

    /** @return non-empty-string */
    private function cursorAuthorityHookPath(): string
    {
        return rtrim($this->rootPath, '/') . '/.cursor/hooks/authority_policy.php';
    }

    /** @return non-empty-string */
    private function openCodePath(): string
    {
        return rtrim($this->rootPath, '/') . '/opencode.json';
    }

    /** @return non-empty-string */
    private function openCodeJsoncPath(): string
    {
        return rtrim($this->rootPath, '/') . '/opencode.jsonc';
    }

    private function normalizeText(string $content): string
    {
        return rtrim(str_replace(["\r\n", "\r"], "\n", $content)) . "\n";
    }

    /**
     * @param array<string, mixed> $policyConfig
     * @param list<string>|null $operations
     */
    private function codexRules(array $policyConfig, ?array $operations = null): string
    {
        $operations ??= $this->deniedOperations($policyConfig);
        $blocks = [];
        foreach ($operations as $operation) {
            $blocks[] = match ($operation) {
                'git_push' => <<<'RULE'
prefix_rule(
    pattern = ["git", "push"],
    decision = "forbidden",
    justification = "Direct git push is forbidden in Codex; publish outside the autonomous Codex path after explicit human authority.",
)
RULE,
                'pr_create' => <<<'RULE'
prefix_rule(
    pattern = ["gh", "pr", "create"],
    decision = "forbidden",
    justification = "Direct gh pr create is forbidden in Codex; create the pull request outside the autonomous Codex path after explicit human authority.",
)
RULE,
                'pr_merge' => <<<'RULE'
prefix_rule(
    pattern = ["gh", "pr", "merge"],
    decision = "forbidden",
    justification = "Direct gh pr merge is forbidden in Codex; merge outside the autonomous Codex path after explicit human authority.",
)
RULE,
                default => throw new InvalidArgumentException('Unknown publication operation: ' . $operation),
            };
        }

        return "# Managed by agent-loop: canonical remote-publication command prefixes are forbidden inside the autonomous Codex path.\n"
            . implode("\n\n", $blocks);
    }

    /**
     * @param array<string, mixed> $policyConfig
     *
     * @return list<string>|null
     */
    private function canonicalCodexOperations(string $content, array $policyConfig): ?array
    {
        $known = ['git_push', 'pr_create', 'pr_merge'];
        for ($mask = 0; $mask < 8; ++$mask) {
            $operations = [];
            foreach ($known as $index => $operation) {
                if (($mask & (1 << $index)) !== 0) {
                    $operations[] = $operation;
                }
            }
            if ($operations !== [] && $this->normalizeText($content) === $this->normalizeText($this->codexRules($policyConfig, $operations))) {
                return $operations;
            }
        }

        return null;
    }

    /** @return list<string> */
    private function codexDeniedOperations(string $content): array
    {
        $operations = [];
        foreach ($this->codexForbiddenPrefixRules($content) as $rule) {
            foreach ($rule['patterns'] as $pattern) {
                foreach (self::PUBLICATION_OPERATIONS as $operation) {
                    if ($pattern === self::codexOperationWords($operation)) {
                        $operations[] = $operation;
                    }
                }
            }
        }

        return array_values(array_unique($operations));
    }

    /**
     * @return list<array{exact_operations: list<string>, patterns: list<list<string>>, rule: non-empty-string}>
     */
    private function codexForbiddenPrefixRules(string $content): array
    {
        $rules = [];
        foreach (self::codexPrefixRuleBodies($content) as $block) {
            $arguments = self::codexRuleArguments($block);
            if ($arguments === null || !self::codexDecisionIsForbidden($arguments['decision'] ?? '')) {
                continue;
            }

            $patternTree = self::codexPatternLiteral($arguments['pattern'] ?? '');
            $patterns = $patternTree === null ? [] : self::codexPatternCombinations($patternTree);
            $encodedPattern = $patternTree === null
                ? '<unrecognized>'
                : json_encode($patternTree, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $encodedPattern = is_string($encodedPattern) ? $encodedPattern : '<unrecognized>';
            $exactOperations = [];
            foreach (self::PUBLICATION_OPERATIONS as $operation) {
                if ($patternTree === self::codexOperationWords($operation)) {
                    $exactOperations[] = $operation;
                }
            }
            $rules[] = [
                'exact_operations' => $exactOperations,
                'patterns' => $patterns,
                'rule' => 'prefix_rule(pattern = ' . $encodedPattern . ', decision = "forbidden")',
            ];
        }

        return $rules;
    }

    /** @return list<string> */
    private static function codexPrefixRuleBodies(string $content): array
    {
        $activeContent = preg_replace('/^[ \t]*#.*$/m', '', $content) ?? $content;
        preg_match_all('/^[ \t]*prefix_rule[ \t]*\(/m', $activeContent, $matches, PREG_OFFSET_CAPTURE);
        $bodies = [];
        foreach ($matches[0] as [$match, $offset]) {
            $open = $offset + strlen($match) - 1;
            $closing = self::codexMatchingParenthesis($activeContent, $open);
            if ($closing !== null) {
                $bodies[] = substr($activeContent, $open + 1, $closing - $open - 1);
            }
        }

        return $bodies;
    }

    private static function codexMatchingParenthesis(string $content, int $open): ?int
    {
        $depth = 0;
        $quote = null;
        $escaped = false;
        $comment = false;
        $length = strlen($content);
        for ($index = $open; $index < $length; ++$index) {
            $character = $content[$index];
            if ($comment) {
                if ($character === "\n") {
                    $comment = false;
                }
                continue;
            }
            if ($quote !== null) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($character === '\\') {
                    $escaped = true;
                } elseif ($character === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($character === '#') {
                $comment = true;
            } elseif ($character === '"' || $character === "'") {
                $quote = $character;
            } elseif ($character === '(') {
                ++$depth;
            } elseif ($character === ')' && --$depth === 0) {
                return $index;
            }
        }

        return null;
    }

    /** @return array<string, string>|null */
    private static function codexRuleArguments(string $body): ?array
    {
        $arguments = [];
        foreach (self::codexSplitArguments(self::codexWithoutComments($body)) as $argument) {
            if (trim($argument) === '') {
                continue;
            }
            if (preg_match('/^\s*([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*?)\s*$/s', $argument, $matches) !== 1
                || array_key_exists($matches[1], $arguments)) {
                return null;
            }
            $arguments[$matches[1]] = $matches[2];
        }

        return $arguments;
    }

    private static function codexWithoutComments(string $source): string
    {
        $result = '';
        $quote = null;
        $escaped = false;
        $comment = false;
        for ($index = 0, $length = strlen($source); $index < $length; ++$index) {
            $character = $source[$index];
            if ($comment) {
                if ($character === "\n") {
                    $comment = false;
                    $result .= $character;
                } else {
                    $result .= ' ';
                }
                continue;
            }
            if ($quote !== null) {
                $result .= $character;
                if ($escaped) {
                    $escaped = false;
                } elseif ($character === '\\') {
                    $escaped = true;
                } elseif ($character === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($character === '#') {
                $comment = true;
                $result .= ' ';
            } else {
                $result .= $character;
                if ($character === '"' || $character === "'") {
                    $quote = $character;
                }
            }
        }

        return $result;
    }

    /** @return list<string> */
    private static function codexSplitArguments(string $body): array
    {
        $parts = [];
        $start = 0;
        $square = 0;
        $round = 0;
        $curly = 0;
        $quote = null;
        $escaped = false;
        $comment = false;
        $length = strlen($body);
        for ($index = 0; $index < $length; ++$index) {
            $character = $body[$index];
            if ($comment) {
                if ($character === "\n") {
                    $comment = false;
                }
                continue;
            }
            if ($quote !== null) {
                if ($escaped) {
                    $escaped = false;
                } elseif ($character === '\\') {
                    $escaped = true;
                } elseif ($character === $quote) {
                    $quote = null;
                }
                continue;
            }
            if ($character === '#') {
                $comment = true;
            } elseif ($character === '"' || $character === "'") {
                $quote = $character;
            } elseif ($character === '[') {
                ++$square;
            } elseif ($character === ']') {
                --$square;
            } elseif ($character === '(') {
                ++$round;
            } elseif ($character === ')') {
                --$round;
            } elseif ($character === '{') {
                ++$curly;
            } elseif ($character === '}') {
                --$curly;
            } elseif ($character === ',' && $square === 0 && $round === 0 && $curly === 0) {
                $parts[] = substr($body, $start, $index - $start);
                $start = $index + 1;
            }
        }
        $parts[] = substr($body, $start);

        return $parts;
    }

    private static function codexStringLiteral(string $literal): ?string
    {
        $literal = trim($literal);
        $quote = $literal[0] ?? null;
        if (($quote !== '"' && $quote !== "'") || !str_ends_with($literal, $quote)) {
            return null;
        }
        if ($quote === '"') {
            $decoded = json_decode($literal, true);

            return is_string($decoded) ? $decoded : null;
        }

        $encoded = '"';
        $body = substr($literal, 1, -1);
        for ($index = 0, $length = strlen($body); $index < $length; ++$index) {
            $character = $body[$index];
            if ($character === '"') {
                $encoded .= '\\"';
                continue;
            }
            if ($character !== '\\') {
                $encoded .= $character;
                continue;
            }

            $escaped = $body[++$index] ?? null;
            if ($escaped === null) {
                return null;
            }
            if ($escaped === "'") {
                $encoded .= "'";
            } elseif (in_array($escaped, ['\\', '/', 'b', 'f', 'n', 'r', 't'], true)) {
                $encoded .= '\\' . $escaped;
            } elseif ($escaped === 'u') {
                $hex = substr($body, $index + 1, 4);
                if (strlen($hex) !== 4 || ctype_xdigit($hex) !== true) {
                    return null;
                }
                $encoded .= '\\u' . $hex;
                $index += 4;
            } else {
                return null;
            }
        }
        $decoded = json_decode($encoded . '"', true);

        return is_string($decoded) ? $decoded : null;
    }

    private static function codexDecisionIsForbidden(string $literal): bool
    {
        if (self::codexStringLiteral($literal) === 'forbidden') {
            return true;
        }
        $literal = trim($literal);
        if (preg_match('/^[rR](?=["\'])/', $literal) === 1) {
            $literal = substr($literal, 1);
        }

        return preg_match('/^(?:"{1,3}|\'{1,3})forbidden(?:"{1,3}|\'{1,3})$/', $literal) === 1;
    }

    /** @return list<mixed>|null */
    private static function codexPatternLiteral(string $literal): ?array
    {
        $index = 0;
        $value = self::codexParseArrayLiteral($literal, $index);
        self::codexSkipWhitespace($literal, $index);

        return $value !== null && $index === strlen($literal) ? $value : null;
    }

    /** @return list<mixed>|null */
    private static function codexParseArrayLiteral(string $literal, int &$index): ?array
    {
        self::codexSkipWhitespace($literal, $index);
        if (($literal[$index] ?? null) !== '[') {
            return null;
        }
        ++$index;
        self::codexSkipWhitespace($literal, $index);
        $values = [];
        if (($literal[$index] ?? null) === ']') {
            ++$index;

            return $values;
        }
        while ($index < strlen($literal)) {
            self::codexSkipWhitespace($literal, $index);
            $character = $literal[$index] ?? null;
            if ($character === '[') {
                $value = self::codexParseArrayLiteral($literal, $index);
                if ($value === null) {
                    return null;
                }
                $values[] = $value;
            } elseif ($character === '"' || $character === "'") {
                $value = self::codexParseQuotedString($literal, $index);
                if ($value === null) {
                    return null;
                }
                $values[] = $value;
            } else {
                return null;
            }

            self::codexSkipWhitespace($literal, $index);
            if (($literal[$index] ?? null) === ']') {
                ++$index;

                return $values;
            }
            if (($literal[$index] ?? null) !== ',') {
                return null;
            }
            ++$index;
            self::codexSkipWhitespace($literal, $index);
            if (($literal[$index] ?? null) === ']') {
                ++$index;

                return $values;
            }
        }

        return null;
    }

    private static function codexParseQuotedString(string $literal, int &$index): ?string
    {
        $start = $index;
        $quote = $literal[$index];
        $escaped = false;
        for ($index++; $index < strlen($literal); ++$index) {
            $character = $literal[$index];
            if ($escaped) {
                $escaped = false;
            } elseif ($character === '\\') {
                $escaped = true;
            } elseif ($character === $quote) {
                $decoded = self::codexStringLiteral(substr($literal, $start, $index - $start + 1));
                ++$index;

                return $decoded;
            }
        }

        return null;
    }

    private static function codexSkipWhitespace(string $literal, int &$index): void
    {
        while (isset($literal[$index]) && ctype_space($literal[$index])) {
            ++$index;
        }
    }

    /** @param list<mixed> $patternTree
     *  @return list<list<string>>
     */
    private static function codexPatternCombinations(array $patternTree): array
    {
        if ($patternTree === []) {
            return [];
        }
        $combinations = [[]];
        foreach ($patternTree as $part) {
            if (is_string($part)) {
                $choices = [$part];
            } elseif (is_array($part) && array_is_list($part) && $part !== [] && count(array_filter($part, 'is_string')) === count($part)) {
                $choices = $part;
            } else {
                return [];
            }
            if (count($combinations) * count($choices) > 256) {
                return [];
            }
            $expanded = [];
            foreach ($combinations as $prefix) {
                foreach ($choices as $choice) {
                    $expanded[] = [...$prefix, $choice];
                }
            }
            $combinations = $expanded;
        }

        return $combinations;
    }

    /** @return non-empty-list<string> */
    private static function codexOperationWords(string $operation): array
    {
        return match ($operation) {
            'git_push' => ['git', 'push'],
            'pr_create' => ['gh', 'pr', 'create'],
            'pr_merge' => ['gh', 'pr', 'merge'],
            default => throw new InvalidArgumentException('Unknown publication operation: ' . $operation),
        };
    }

    /** @param list<string> $pattern */
    private static function codexPrefixMayMatchOperation(array $pattern, string $operation): bool
    {
        $operationWords = self::codexOperationWords($operation);
        $overlapLength = min(count($pattern), count($operationWords));

        return array_slice($pattern, 0, $overlapLength) === array_slice($operationWords, 0, $overlapLength);
    }
}
