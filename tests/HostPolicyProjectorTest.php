<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\Init\HostPolicyProjector;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\Init\InitSyncPolicyCommand;

final class HostPolicyProjectorTest extends TestCase
{
    /** @var array{claude: array{git_push: string, pr_create: string, pr_merge: string}, codex: array{git_push: string, pr_create: string, pr_merge: string}, opencode: array{git_push: string, pr_create: string, pr_merge: string}} */
    private const array EXPECTED_PATTERNS = [
        'claude' => [
            'git_push' => 'Bash(git push *)',
            'pr_create' => 'Bash(gh pr create *)',
            'pr_merge' => 'Bash(gh pr merge *)',
        ],
        'codex' => [
            'git_push' => 'pattern = ["git", "push"]',
            'pr_create' => 'pattern = ["gh", "pr", "create"]',
            'pr_merge' => 'pattern = ["gh", "pr", "merge"]',
        ],
        'opencode' => [
            'git_push' => 'git push *',
            'pr_create' => 'gh pr create *',
            'pr_merge' => 'gh pr merge *',
        ],
    ];

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-host-policy-' . bin2hex(random_bytes(6));
        if (!mkdir($this->root, 0o775, true) && !is_dir($this->root)) {
            throw new RuntimeException('Unable to create host-policy fixture root.');
        }
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testClaudeMergePreservesProjectSettingsAndUsesDirectFormHardDenyWithoutWritingAutoMode(): void
    {
        mkdir($this->root . '/.claude', 0o775, true);
        file_put_contents($this->root . '/.claude/settings.json', json_encode([
            'hooks' => ['SessionStart' => []],
            'permissions' => [
                'allow' => ['Read(*)'],
                'deny' => ['Bash(git push *)'],
                'ask' => ['Bash(existing *)'],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $projector = new HostPolicyProjector($this->root);
        $first = $projector->sync('claude');
        $second = $projector->sync('claude');

        self::assertTrue($first['changed']);
        self::assertFalse($second['changed']);

        $inspection = $projector->inspect('claude');
        self::assertSame('ready', $inspection['status']);
        self::assertStringContainsString('direct-form', $inspection['detail']);
        self::assertStringContainsString('remain separate and unclaimed', $inspection['detail']);

        $boundary = HostPolicyProjector::claudeUserScopeAction();
        self::assertStringContainsString('direct command forms configured as deny are hard', $boundary);
        self::assertStringContainsString('git option/config', $boundary);
        self::assertStringContainsString('MCP', $boundary);
        self::assertStringContainsString('remain separate and unclaimed', $boundary);

        $settings = $this->decodeJson($this->root . '/.claude/settings.json');
        self::assertSame(['SessionStart' => []], $settings['hooks'] ?? null);
        self::assertSame(['Read(*)'], $settings['permissions']['allow'] ?? null);
        self::assertSame(['Bash(existing *)'], $settings['permissions']['ask'] ?? null);
        self::assertContains('Bash(git push *)', $settings['permissions']['deny'] ?? []);
        self::assertContains('Bash(gh pr create *)', $settings['permissions']['deny'] ?? []);
        self::assertContains('Bash(gh pr merge *)', $settings['permissions']['deny'] ?? []);
        self::assertArrayNotHasKey('autoMode', $settings);
    }

    public function testClaudeConflictingAskRequiresReviewedForceBeforeBecomingDeny(): void
    {
        mkdir($this->root . '/.claude', 0o775, true);
        file_put_contents($this->root . '/.claude/settings.json', json_encode([
            'permissions' => [
                'ask' => ['Bash(git push *)'],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $projector = new HostPolicyProjector($this->root);
        self::assertSame('conflict', $projector->inspect('claude')['status']);

        try {
            $projector->sync('claude');
            self::fail('Expected conflicting Claude permission to fail closed.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('use --force only after reviewing', $exception->getMessage());
        }

        self::assertTrue($projector->sync('claude', false, true)['changed']);
        self::assertSame('ready', $projector->inspect('claude')['status']);

        $settings = $this->decodeJson($this->root . '/.claude/settings.json');
        self::assertNotContains('Bash(git push *)', $settings['permissions']['ask'] ?? []);
        self::assertContains('Bash(git push *)', $settings['permissions']['deny'] ?? []);
    }

    public function testClaudeRejectsNonStringPermissionEntriesAtTheJsonBoundary(): void
    {
        mkdir($this->root . '/.claude', 0o775, true);
        file_put_contents($this->root . '/.claude/settings.json', json_encode([
            'permissions' => [
                'allow' => ['Read(*)', 42],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $projector = new HostPolicyProjector($this->root);
        $status = $projector->inspect('claude');
        self::assertSame('conflict', $status['status']);
        self::assertStringContainsString('must contain only non-empty strings', $status['detail']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must contain only non-empty strings');
        $projector->sync('claude');
    }

    public function testCodexUsesDedicatedManagedRuleFileAndFailsClosedOnConflict(): void
    {
        $projector = new HostPolicyProjector($this->root);

        $first = $projector->sync('codex');
        self::assertTrue($first['changed']);

        $status = $projector->inspect('codex');
        self::assertSame('ready', $status['status']);
        self::assertStringContainsString('does not project mcp_servers or MCP-specific policy', $status['detail']);
        self::assertStringContainsString('PreToolUse matcher covers Bash only', $status['detail']);
        self::assertFalse($projector->sync('codex')['changed']);

        $path = $this->root . '/.codex/rules/agent-loop.rules';
        $content = file_get_contents($path);
        self::assertIsString($content);
        self::assertStringContainsString('pattern = ["git", "push"]', $content);
        self::assertStringContainsString('pattern = ["gh", "pr", "create"]', $content);
        self::assertStringContainsString('pattern = ["gh", "pr", "merge"]', $content);
        self::assertSame(3, substr_count($content, 'decision = "forbidden"'));
        self::assertStringNotContainsString('decision = "prompt"', $content);

        file_put_contents($path, "# project-owned\n");
        self::assertSame('conflict', $projector->inspect('codex')['status']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('use --force only after reviewing the diff');
        $projector->sync('codex');
    }

    public function testCursorMergePreservesUnrelatedHooksAndIsIdempotent(): void
    {
        $cursorRoot = $this->root . '/.cursor';
        mkdir($cursorRoot, 0o775, true);
        file_put_contents($cursorRoot . '/hooks.json', json_encode([
            'version' => 1,
            'projectSetting' => 'preserve-me',
            'hooks' => [
                'beforeShellExecution' => [
                    [
                        'command' => 'php .cursor/hooks/project-owned.php',
                        'timeout' => 5,
                        'failClosed' => false,
                    ],
                ],
                'afterShellExecution' => [
                    ['command' => 'php .cursor/hooks/audit.php'],
                ],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $projector = new HostPolicyProjector($this->root);
        $first = $projector->sync('cursor');
        $second = $projector->sync('cursor');

        self::assertTrue($first['changed']);
        self::assertFalse($second['changed']);
        self::assertSame('ready', $projector->inspect('cursor')['status']);
        self::assertFileExists($cursorRoot . '/hooks/authority_policy.php');

        $config = $this->decodeJson($cursorRoot . '/hooks.json');
        self::assertSame(1, $config['version'] ?? null);
        self::assertSame('preserve-me', $config['projectSetting'] ?? null);
        self::assertSame(
            [['command' => 'php .cursor/hooks/audit.php']],
            $config['hooks']['afterShellExecution'] ?? null,
        );

        $before = $config['hooks']['beforeShellExecution'] ?? null;
        self::assertIsArray($before);
        self::assertCount(2, $before);
        self::assertSame('php .cursor/hooks/project-owned.php', $before[0]['command'] ?? null);
        self::assertSame([
            'command' => 'php .cursor/hooks/authority_policy.php',
            'timeout' => 10,
            'failClosed' => true,
        ], $before[1]);
    }

    public function testAllWaivedCursorRestoresMissingScriptReferencedByExistingGuardWithoutRewritingHooks(): void
    {
        $this->writePolicy($this->root, [
            'git_push' => 'host_managed',
            'pr_create' => 'host_managed',
            'pr_merge' => 'host_managed',
        ]);
        $cursorRoot = $this->root . '/.cursor';
        mkdir($cursorRoot . '/hooks', 0o775, true);
        $hooksPath = $cursorRoot . '/hooks.json';
        $originalHooks = json_encode([
            'ownerSetting' => ['preserve' => true],
            'hooks' => [
                'beforeShellExecution' => [[
                    'command' => 'php .cursor/hooks/authority_policy.php',
                    'timeout' => 10,
                    'failClosed' => true,
                ]],
                'afterShellExecution' => [['command' => 'php .cursor/hooks/audit.php']],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        file_put_contents($hooksPath, $originalHooks);

        $projector = new HostPolicyProjector($this->root);
        self::assertSame('missing', $projector->inspect('cursor')['status']);

        $first = $projector->sync('cursor');

        self::assertTrue($first['changed']);
        self::assertFileExists($cursorRoot . '/hooks/authority_policy.php');
        self::assertSame($originalHooks, file_get_contents($hooksPath), 'Repairing the missing script preserves the owner hooks JSON bytes.');
        self::assertSame('waived', $projector->inspect('cursor')['status']);
        self::assertFalse($projector->sync('cursor')['changed']);
    }

    public function testCursorManagedHookConflictRequiresReviewedForce(): void
    {
        $cursorRoot = $this->root . '/.cursor';
        mkdir($cursorRoot, 0o775, true);
        file_put_contents($cursorRoot . '/hooks.json', json_encode([
            'version' => 1,
            'hooks' => [
                'beforeShellExecution' => [[
                    'command' => 'php .cursor/hooks/authority_policy.php',
                    'timeout' => 10,
                    'failClosed' => false,
                ]],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $projector = new HostPolicyProjector($this->root);
        self::assertSame('conflict', $projector->inspect('cursor')['status']);

        try {
            $projector->sync('cursor');
            self::fail('A weakened Cursor authority guard must not be overwritten silently.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('use --force only after reviewing', $exception->getMessage());
        }

        self::assertTrue($projector->sync('cursor', false, true)['changed']);
        self::assertSame('ready', $projector->inspect('cursor')['status']);

        $config = $this->decodeJson($cursorRoot . '/hooks.json');
        self::assertTrue($config['hooks']['beforeShellExecution'][0]['failClosed'] ?? false);
    }

    public function testCursorUnknownHooksSchemaVersionFailsClosedEvenWithForce(): void
    {
        $cursorRoot = $this->root . '/.cursor';
        mkdir($cursorRoot, 0o775, true);
        file_put_contents($cursorRoot . '/hooks.json', '{"version":2,"hooks":{}}');

        $projector = new HostPolicyProjector($this->root);
        self::assertSame('conflict', $projector->inspect('cursor')['status']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('version must be 1');
        $projector->sync('cursor', false, true);
    }

    public function testOpenCodeMergePreservesUnrelatedConfigurationAndUsesDenyForAutoModeSafety(): void
    {
        file_put_contents($this->root . '/opencode.json', json_encode([
            '$schema' => 'https://opencode.ai/config.json',
            'model' => 'example/provider-model',
            'permission' => [
                'read' => 'allow',
                'bash' => [
                    'composer test' => 'allow',
                ],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $projector = new HostPolicyProjector($this->root);
        self::assertTrue($projector->sync('opencode')['changed']);
        self::assertSame('ready', $projector->inspect('opencode')['status']);
        self::assertFalse($projector->sync('opencode')['changed']);

        $config = $this->decodeJson($this->root . '/opencode.json');
        self::assertSame('example/provider-model', $config['model'] ?? null);
        self::assertSame('allow', $config['permission']['read'] ?? null);
        self::assertSame('allow', $config['permission']['bash']['composer test'] ?? null);
        self::assertSame('deny', $config['permission']['bash']['git push *'] ?? null);
        self::assertSame('deny', $config['permission']['bash']['gh pr create *'] ?? null);
        self::assertSame('deny', $config['permission']['bash']['gh pr merge *'] ?? null);
    }

    public function testAllWaivedOpenCodePreservesConfigsWithoutRequiredPermissionSections(): void
    {
        $this->writePolicy($this->root, [
            'git_push' => 'host_managed',
            'pr_create' => 'host_managed',
            'pr_merge' => 'host_managed',
        ]);
        $projector = new HostPolicyProjector($this->root);

        foreach ([
            ['$schema' => 'https://opencode.ai/config.json', 'model' => 'example/provider-model'],
            ['$schema' => 'https://opencode.ai/config.json', 'model' => 'example/provider-model', 'permission' => ['read' => 'allow']],
        ] as $config) {
            $path = $this->root . '/opencode.json';
            $content = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            file_put_contents($path, $content);

            self::assertSame('waived', $projector->inspect('opencode')['status']);
            self::assertSame(['changed' => false, 'path' => $path, 'detail' => 'OpenCode publication policy is waived by project configuration; existing project rules are preserved'], $projector->sync('opencode', false, true));
            self::assertSame($content, file_get_contents($path));
        }
    }

    public function testOpenCodeMalformedExistingDecisionFailsClosedWithoutStringCasting(): void
    {
        file_put_contents($this->root . '/opencode.json', json_encode([
            'permission' => [
                'bash' => [
                    'git push *' => ['unexpected'],
                ],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $projector = new HostPolicyProjector($this->root);
        self::assertSame('conflict', $projector->inspect('opencode')['status']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('with decision type/value array/<non-scalar>');
        $projector->sync('opencode');
    }

    public function testClaudeDenyRuleAlsoListedAsAllowIsReportedAndCleanedRatherThanAcceptedAsReady(): void
    {
        mkdir($this->root . '/.claude', 0o775, true);
        file_put_contents($this->root . '/.claude/settings.json', json_encode([
            'permissions' => [
                'allow' => ['Bash(git push *)', 'Read(*)'],
                'ask' => [],
                'deny' => ['Bash(git push *)', 'Bash(gh pr create *)', 'Bash(gh pr merge *)'],
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $projector = new HostPolicyProjector($this->root);

        // Every required rule is already denied, so a deny-first check would
        // call this ready and leave the contradicting allow entry in place.
        self::assertSame('conflict', $projector->inspect('claude')['status']);

        try {
            $projector->sync('claude');
            self::fail('Synchronisation must not silently keep a permissive entry for a deny boundary.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('use --force only after reviewing', $exception->getMessage());
        }

        self::assertTrue($projector->sync('claude', false, true)['changed']);

        $settings = $this->decodeJson($this->root . '/.claude/settings.json');
        self::assertSame(['Read(*)'], $settings['permissions']['allow'] ?? null);
        self::assertContains('Bash(git push *)', $settings['permissions']['deny'] ?? []);
        self::assertSame('ready', $projector->inspect('claude')['status']);
    }

    public function testJsonArraysAreRefusedWhereAnObjectIsRequiredInsteadOfBeingRewritten(): void
    {
        $projector = new HostPolicyProjector($this->root);
        $path = $this->root . '/opencode.json';

        foreach (
            [
                '[1,2,3]' => 'JSON configuration must contain an object',
                '{"permission":["git push *"]}' => 'permission is not a JSON object',
                '{"permission":{"bash":["git push *"]}}' => 'permission.bash is not a JSON object',
                // An empty JSON array is still an array. Normalising it into an
                // object would rewrite the document into a different JSON type.
                '[]' => 'JSON configuration must contain an object',
                '{"permission":[]}' => 'permission is not a JSON object',
                '{"permission":{"bash":[]}}' => 'permission.bash is not a JSON object',
            ] as $document => $expected
        ) {
            file_put_contents($path, $document);

            $inspection = $projector->inspect('opencode');

            // Reporting these as missing would advertise a repair command that
            // deterministically refuses the same state.
            self::assertSame('conflict', $inspection['status'], $document);
            self::assertStringContainsString($expected, $inspection['detail'], $document);

            try {
                $projector->sync('opencode');
                self::fail('Synchronisation must refuse a JSON array where an object is required: ' . $document);
            } catch (InvalidArgumentException) {
                // expected
            }

            self::assertSame($document, file_get_contents($path), 'refused input must stay untouched');
        }
    }

    public function testEmptyClaudePermissionArrayIsRefusedRatherThanRewrittenAsAnObject(): void
    {
        $projector = new HostPolicyProjector($this->root);
        $path = $this->root . '/.claude/settings.json';
        mkdir(dirname($path), 0o777, true);

        foreach (['[]', '{"permissions":[]}'] as $document) {
            file_put_contents($path, $document);

            $inspection = $projector->inspect('claude');
            self::assertSame('conflict', $inspection['status'], $document);

            try {
                $projector->sync('claude');
                self::fail('Synchronisation must refuse a JSON array where an object is required: ' . $document);
            } catch (InvalidArgumentException) {
                // expected
            }

            self::assertSame($document, file_get_contents($path), 'refused input must stay untouched');
        }
    }

    public function testEmptyJsonObjectsStayRepairableSoTheBoundaryDoesNotOvercorrect(): void
    {
        $projector = new HostPolicyProjector($this->root);
        $claudePath = $this->root . '/.claude/settings.json';
        mkdir(dirname($claudePath), 0o777, true);

        file_put_contents($claudePath, '{"permissions":{}}');
        self::assertSame('missing', $projector->inspect('claude')['status']);
        self::assertTrue($projector->sync('claude')['changed']);
        self::assertSame('ready', $projector->inspect('claude')['status']);

        file_put_contents($this->root . '/opencode.json', '{"permission":{"bash":{}}}');
        self::assertSame('missing', $projector->inspect('opencode')['status']);
        self::assertTrue($projector->sync('opencode')['changed']);
        self::assertSame('ready', $projector->inspect('opencode')['status']);
    }

    public function testUnrelatedEmptyObjectsKeepTheirJsonTypeAcrossSynchronisation(): void
    {
        $path = $this->root . '/.claude/settings.json';
        mkdir(dirname($path), 0o777, true);
        file_put_contents($path, '{"env":{},"hooks":{"PreToolUse":[]},"permissions":{}}');

        (new HostPolicyProjector($this->root))->sync('claude');

        $raw = file_get_contents($path);
        self::assertIsString($raw);
        // Associative decoding would round-trip project-owned {} back out as [].
        self::assertStringContainsString('"env": {}', $raw);
        self::assertStringContainsString('"PreToolUse": []', $raw);
    }

    public function testExplicitNullAtAnObjectBoundaryIsAConflictRatherThanARepairableAbsence(): void
    {
        $projector = new HostPolicyProjector($this->root);
        $claudePath = $this->root . '/.claude/settings.json';
        mkdir(dirname($claudePath), 0o777, true);
        $openCodePath = $this->root . '/opencode.json';

        foreach (
            [
                ['claude', $claudePath, '{"permissions":null}'],
                ['opencode', $openCodePath, '{"permission":null}'],
                ['opencode', $openCodePath, '{"permission":{"bash":null}}'],
            ] as [$agent, $path, $document]
        ) {
            file_put_contents($path, $document);

            // A present null is not an absent key: reporting it as a repairable
            // absence would let sync overwrite what inspection calls a conflict.
            self::assertSame('conflict', $projector->inspect($agent)['status'], $document);

            try {
                $projector->sync($agent);
                self::fail('Synchronisation must refuse an explicit null boundary: ' . $document);
            } catch (InvalidArgumentException) {
                // expected
            }

            self::assertSame($document, file_get_contents($path), 'refused input must stay untouched');
            unlink($path);
        }
    }

    public function testOpenCodeJsoncIsReportedAsManualInsteadOfDestroyingComments(): void
    {
        file_put_contents($this->root . '/opencode.jsonc', "{\n  // project comment\n  \"permission\": {}\n}\n");
        $projector = new HostPolicyProjector($this->root);

        $status = $projector->inspect('opencode');
        self::assertSame('manual', $status['status']);
        self::assertStringContainsString('cannot safely inspect retained publication restrictions', $status['detail']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('refusing to rewrite comment-bearing JSONC');
        $projector->sync('opencode');
    }

    public function testWaivedOpenCodeJsoncRemainsManualBecauseItsRestrictionsCannotBeInspected(): void
    {
        $this->writePolicy($this->root, ['git_push' => 'host_managed', 'pr_create' => 'host_managed', 'pr_merge' => 'host_managed']);
        file_put_contents($this->root . '/opencode.jsonc', "{\n  // owner settings\n  \"permission\": { \"bash\": { \"gh pr merge *\": \"deny\" } }\n}\n");

        $status = (new HostPolicyProjector($this->root))->inspect('opencode');

        self::assertSame('manual', $status['status']);
        self::assertStringContainsString('cannot safely inspect retained publication restrictions', $status['detail']);
        self::assertSame([], $status['residual_restrictions']);
    }

    public function testFreshPolicyProjectionSupportsEveryPerOperationCombination(): void
    {
        foreach (range(0, 7) as $mask) {
            $root = $this->root . '/combination-' . $mask;
            mkdir($root, 0o775, true);
            $modes = [];
            foreach (['git_push', 'pr_create', 'pr_merge'] as $index => $operation) {
                $modes[$operation] = ($mask & (1 << $index)) === 0 ? 'deny' : 'host_managed';
            }
            $this->writePolicy($root, $modes);
            $expectedDenied = array_keys(array_filter($modes, static fn (string $mode): bool => $mode === 'deny'));

            foreach (HostPolicyProjector::supportedAgents() as $agent) {
                $projector = new HostPolicyProjector($root);
                $projector->sync($agent);
                self::assertFalse($projector->sync($agent)['changed'], $agent . ' idempotence at mode combination ' . $mask);
                $status = $projector->inspect($agent);
                self::assertSame($expectedDenied === [] ? 'waived' : 'ready', $status['status'], $agent . ' at mode combination ' . $mask);
                self::assertSame($modes, $status['publication']);

                if ($agent === 'claude' && $expectedDenied !== []) {
                    $settings = $this->decodeJson($root . '/.claude/settings.json');
                    self::assertSame(array_map(static fn (string $operation): string => self::expectedPattern('claude', $operation), $expectedDenied), $settings['permissions']['deny']);
                }
                if ($agent === 'codex' && $expectedDenied !== []) {
                    $content = (string) file_get_contents($root . '/.codex/rules/agent-loop.rules');
                    self::assertSame(count($expectedDenied), substr_count($content, 'decision = "forbidden"'));
                    foreach ($expectedDenied as $operation) {
                        self::assertStringContainsString(self::expectedPattern('codex', $operation), $content);
                    }
                }
                if ($agent === 'opencode' && $expectedDenied !== []) {
                    $config = $this->decodeJson($root . '/opencode.json');
                    self::assertSame(array_fill_keys(array_map(static fn (string $operation): string => self::expectedPattern('opencode', $operation), $expectedDenied), 'deny'), $config['permission']['bash']);
                }
                if ($agent === 'cursor' && $expectedDenied !== []) {
                    self::assertFileExists($root . '/.cursor/hooks/authority_policy.php');
                    self::assertStringContainsString('host_policy', (string) file_get_contents($root . '/.cursor/hooks/authority_policy.php'));
                }
            }
        }
    }

    public function testAllWaivedSyncDoesNotWriteOrRemoveExistingProjectPublicationRules(): void
    {
        $projector = new HostPolicyProjector($this->root);
        foreach (HostPolicyProjector::supportedAgents() as $agent) {
            $projector->sync($agent);
        }
        $before = [];
        foreach ([
            '.claude/settings.json',
            '.codex/rules/agent-loop.rules',
            'opencode.json',
            '.cursor/hooks.json',
            '.cursor/hooks/authority_policy.php',
        ] as $relative) {
            $before[$relative] = file_get_contents($this->root . '/' . $relative);
        }
        $this->writePolicy($this->root, ['git_push' => 'host_managed', 'pr_create' => 'host_managed', 'pr_merge' => 'host_managed']);

        ob_start();
        try {
            $exit = (new InitSyncPolicyCommand($this->root))->run(['--agent=all', '--force']);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('waived by project configuration', $output);
        foreach ($before as $relative => $content) {
            self::assertSame($content, file_get_contents($this->root . '/' . $relative), $relative . ' is preserved');
        }
        foreach (HostPolicyProjector::supportedAgents() as $agent) {
            $status = $projector->inspect($agent);
            self::assertSame('waived', $status['status']);
            self::assertSame($agent === 'cursor' ? 0 : 3, count($status['residual_restrictions']));
        }
    }

    public function testClaudeBroadDenyOverlapRequiresManualReviewUnderPublicationWaiver(): void
    {
        $this->writePolicy($this->root, [
            'git_push' => 'host_managed',
            'pr_create' => 'host_managed',
            'pr_merge' => 'host_managed',
        ]);
        $path = $this->root . '/.claude/settings.json';
        mkdir(dirname($path), 0o775, true);
        $original = json_encode([
            'permissions' => ['allow' => [], 'ask' => [], 'deny' => ['Bash(git *)']],
            'owner_setting' => ['preserve' => true],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        file_put_contents($path, $original);

        $projector = new HostPolicyProjector($this->root);
        $inspection = $projector->inspect('claude');

        self::assertSame('conflict', $inspection['status']);
        self::assertSame([
            ['operation' => 'git_push', 'path' => $path, 'rule' => 'Bash(git *)', 'proposed_action' => 'review_manually'],
        ], $inspection['residual_restrictions']);
        self::assertStringContainsString('Manual review required', $inspection['detail']);

        $sync = $projector->sync('claude', false, true);

        self::assertFalse($sync['changed']);
        self::assertStringContainsString('Manual review required', $sync['detail']);
        self::assertSame($original, file_get_contents($path), 'A broader owner rule is never removed automatically.');
    }

    public function testClaudeRuleWithCustomMergeSuffixIsReportedAsResidualUnderWaiver(): void
    {
        $this->writePolicy($this->root, [
            'git_push' => 'host_managed',
            'pr_create' => 'host_managed',
            'pr_merge' => 'host_managed',
        ]);
        $path = $this->root . '/.claude/settings.json';
        mkdir(dirname($path), 0o775, true);
        $original = json_encode([
            'permissions' => ['allow' => [], 'ask' => [], 'deny' => ['Bash(gh pr merge * --admin)']],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        file_put_contents($path, $original);

        $projector = new HostPolicyProjector($this->root);
        $inspection = $projector->inspect('claude');
        self::assertSame('conflict', $inspection['status']);
        self::assertSame([
            ['operation' => 'pr_merge', 'path' => $path, 'rule' => 'Bash(gh pr merge * --admin)', 'proposed_action' => 'review_manually'],
        ], $inspection['residual_restrictions']);
        self::assertStringContainsString('Manual review required', $inspection['detail']);

        $sync = $projector->sync('claude', false, true);
        self::assertFalse($sync['changed']);
        self::assertStringContainsString('Manual review required', $sync['detail']);
        self::assertSame($original, file_get_contents($path));
    }

    public function testCodexBroaderForbiddenPrefixIsReportedAsResidualForWaivedOperations(): void
    {
        $this->writePolicy($this->root, [
            'git_push' => 'host_managed',
            'pr_create' => 'host_managed',
            'pr_merge' => 'host_managed',
        ]);
        $path = $this->root . '/.codex/rules/agent-loop.rules';
        mkdir(dirname($path), 0o775, true);
        $original = <<<'RULES'
prefix_rule(
    pattern = ["gh", "pr"],
    decision = "forbidden",
    justification = "Preserved owner restriction.",
)
RULES;
        file_put_contents($path, $original . "\n");

        $projector = new HostPolicyProjector($this->root);
        $inspection = $projector->inspect('codex');
        self::assertSame('conflict', $inspection['status']);
        self::assertSame([
            ['operation' => 'pr_create', 'path' => $path, 'rule' => 'prefix_rule(pattern = ["gh","pr"], decision = "forbidden")', 'proposed_action' => 'review_manually'],
            ['operation' => 'pr_merge', 'path' => $path, 'rule' => 'prefix_rule(pattern = ["gh","pr"], decision = "forbidden")', 'proposed_action' => 'review_manually'],
        ], $inspection['residual_restrictions']);
        self::assertStringContainsString('Manual review required', $inspection['detail']);

        $sync = $projector->sync('codex', false, true);
        self::assertFalse($sync['changed']);
        self::assertStringContainsString('Manual review required', $sync['detail']);
        self::assertSame($original . "\n", file_get_contents($path));
    }

    public function testCodexOneLineAndNestedAlternativeForbiddenPrefixesRemainVisibleUnderWaiver(): void
    {
        $this->writePolicy($this->root, [
            'git_push' => 'host_managed',
            'pr_create' => 'host_managed',
            'pr_merge' => 'host_managed',
        ]);
        $path = $this->root . '/.codex/rules/agent-loop.rules';
        mkdir(dirname($path), 0o775, true);
        $original = <<<'RULES'
prefix_rule(pattern=["git"], decision="forbidden")
prefix_rule(
    pattern = ["gh", "pr", ["create", "merge"], "--admin"],
    decision = "forbidden",
)
RULES;
        file_put_contents($path, $original . "\n");

        $projector = new HostPolicyProjector($this->root);
        $inspection = $projector->inspect('codex');

        self::assertSame('conflict', $inspection['status']);
        self::assertSame([
            ['operation' => 'git_push', 'path' => $path, 'rule' => 'prefix_rule(pattern = ["git"], decision = "forbidden")', 'proposed_action' => 'review_manually'],
            ['operation' => 'pr_create', 'path' => $path, 'rule' => 'prefix_rule(pattern = ["gh","pr",["create","merge"],"--admin"], decision = "forbidden")', 'proposed_action' => 'review_manually'],
            ['operation' => 'pr_merge', 'path' => $path, 'rule' => 'prefix_rule(pattern = ["gh","pr",["create","merge"],"--admin"], decision = "forbidden")', 'proposed_action' => 'review_manually'],
        ], $inspection['residual_restrictions']);
        self::assertStringContainsString('Manual review required', $inspection['detail']);

        $sync = $projector->sync('codex', false, true);

        self::assertFalse($sync['changed']);
        self::assertStringContainsString('Manual review required', $sync['detail']);
        self::assertSame($original . "\n", file_get_contents($path), 'A broader owner rule is never removed automatically.');
    }

    public function testCodexSingleQuotedForbiddenPrefixRemainsVisibleUnderWaiver(): void
    {
        $this->writePolicy($this->root, [
            'git_push' => 'host_managed',
            'pr_create' => 'host_managed',
            'pr_merge' => 'host_managed',
        ]);
        $path = $this->root . '/.codex/rules/agent-loop.rules';
        mkdir(dirname($path), 0o775, true);
        $original = "prefix_rule(pattern=['gh', 'pr'], decision='forbidden')\n";
        file_put_contents($path, $original);

        $projector = new HostPolicyProjector($this->root);
        $inspection = $projector->inspect('codex');

        self::assertSame('conflict', $inspection['status']);
        self::assertSame([
            ['operation' => 'pr_create', 'path' => $path, 'rule' => 'prefix_rule(pattern = ["gh","pr"], decision = "forbidden")', 'proposed_action' => 'review_manually'],
            ['operation' => 'pr_merge', 'path' => $path, 'rule' => 'prefix_rule(pattern = ["gh","pr"], decision = "forbidden")', 'proposed_action' => 'review_manually'],
        ], $inspection['residual_restrictions']);
        self::assertStringContainsString('Manual review required', $inspection['detail']);

        $sync = $projector->sync('codex', false, true);

        self::assertFalse($sync['changed']);
        self::assertStringContainsString('Manual review required', $sync['detail']);
        self::assertSame($original, file_get_contents($path), 'A broader owner rule is never removed automatically.');
    }

    public function testCodexCombinedExactAndUnrelatedAlternativeRequiresManualReviewUnderWaiver(): void
    {
        $this->writePolicy($this->root, [
            'git_push' => 'host_managed',
            'pr_create' => 'host_managed',
            'pr_merge' => 'host_managed',
        ]);
        $path = $this->root . '/.codex/rules/agent-loop.rules';
        mkdir(dirname($path), 0o775, true);
        $original = "prefix_rule(pattern=['git', ['push', 'pull']], decision='forbidden')\n";
        file_put_contents($path, $original);

        $projector = new HostPolicyProjector($this->root);
        $inspection = $projector->inspect('codex');

        self::assertSame('conflict', $inspection['status']);
        self::assertSame([
            [
                'operation' => 'git_push',
                'path' => $path,
                'rule' => 'prefix_rule(pattern = ["git",["push","pull"]], decision = "forbidden")',
                'proposed_action' => 'review_manually',
            ],
        ], $inspection['residual_restrictions']);
        self::assertStringContainsString('Manual review required', $inspection['detail']);

        $sync = $projector->sync('codex', false, true);

        self::assertFalse($sync['changed']);
        self::assertStringContainsString('Manual review required', $sync['detail']);
        self::assertSame($original, file_get_contents($path), 'Removing the combined rule would also remove its unrelated git pull restriction.');
    }

    public function testOpenCodeBroadDenyOverlapRequiresManualReviewUnderPublicationWaiver(): void
    {
        $this->writePolicy($this->root, [
            'git_push' => 'host_managed',
            'pr_create' => 'host_managed',
            'pr_merge' => 'host_managed',
        ]);
        $path = $this->root . '/opencode.json';
        $cases = [
            [
                'rules' => ['git *' => 'deny', 'gh pr *' => 'deny'],
                'operations' => ['git_push', 'pr_create', 'pr_merge'],
            ],
            [
                'rules' => ['*' => 'deny'],
                'operations' => ['git_push', 'pr_create', 'pr_merge'],
            ],
        ];

        foreach ($cases as $case) {
            $original = json_encode(
                ['permission' => ['bash' => $case['rules']]],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            ) . "\n";
            file_put_contents($path, $original);

            $projector = new HostPolicyProjector($this->root);
            $inspection = $projector->inspect('opencode');

            self::assertSame('conflict', $inspection['status']);
            self::assertSame($case['operations'], array_column($inspection['residual_restrictions'], 'operation'));
            self::assertSame(array_fill(0, 3, 'review_manually'), array_column($inspection['residual_restrictions'], 'proposed_action'));
            self::assertStringContainsString('Manual review required', $inspection['detail']);

            $sync = $projector->sync('opencode', false, true);
            self::assertFalse($sync['changed']);
            self::assertStringContainsString('Manual review required', $sync['detail']);
            self::assertSame($original, file_get_contents($path), 'Broader owner rules are never removed automatically.');
        }
    }

    public function testOpenCodeBroadDenyForOperationsStillConfiguredAsDenyDoesNotConflict(): void
    {
        $this->writePolicy($this->root, [
            'git_push' => 'host_managed',
            'pr_create' => 'deny',
            'pr_merge' => 'deny',
        ]);
        $path = $this->root . '/opencode.json';
        $original = json_encode([
            'permission' => ['bash' => [
                'gh pr create *' => 'deny',
                'gh pr merge *' => 'deny',
                'gh pr *' => 'deny',
            ]],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        file_put_contents($path, $original);

        $projector = new HostPolicyProjector($this->root);
        $inspection = $projector->inspect('opencode');

        self::assertSame('ready', $inspection['status']);
        self::assertSame([], $inspection['residual_restrictions']);
        self::assertSame($original, file_get_contents($path));
    }

    public function testCursorLegacyResidualsAreReportedOnlyWhenTheHookIsRegistered(): void
    {
        $this->writePolicy($this->root, ['git_push' => 'host_managed', 'pr_create' => 'deny', 'pr_merge' => 'host_managed']);
        mkdir($this->root . '/.cursor/hooks', 0o775, true);
        $hookConfig = json_encode([
            'version' => 1,
            'hooks' => ['beforeShellExecution' => [[
                'command' => 'php .cursor/hooks/authority_policy.php',
                'timeout' => 10,
                'failClosed' => true,
            ]]],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
        file_put_contents($this->root . '/.cursor/hooks.json', $hookConfig);
        $legacyHook = <<<'PHP'
<?php

declare(strict_types=1);

const AGENT_LOOP_CURSOR_MAX_INPUT_BYTES = 1_048_576;

$rawPayload = stream_get_contents(STDIN, AGENT_LOOP_CURSOR_MAX_INPUT_BYTES + 1);
if (!is_string($rawPayload)) {
    fwrite(STDERR, "Unable to read Cursor hook payload.\n");
    exit(1);
}
if ($rawPayload === '' || strlen($rawPayload) > AGENT_LOOP_CURSOR_MAX_INPUT_BYTES) {
    fwrite(STDERR, "Cursor hook payload is empty or exceeds 1 MiB.\n");
    exit(1);
}

try {
    $payload = json_decode($rawPayload, false, 64, JSON_THROW_ON_ERROR);
} catch (JsonException $exception) {
    fwrite(STDERR, 'Cursor hook payload is not valid JSON: ' . $exception->getMessage() . "\n");
    exit(1);
}

if (!$payload instanceof stdClass) {
    fwrite(STDERR, "Cursor hook payload must be a JSON object.\n");
    exit(1);
}

$command = $payload->command ?? null;
if (!is_string($command) || trim($command) === '') {
    fwrite(STDERR, "Cursor beforeShellExecution payload is missing a non-empty command.\n");
    exit(1);
}

$blockedCommands = [
    '~(?<![A-Za-z0-9_-])git(?![A-Za-z0-9_-])[\\s\\S]*?(?<![A-Za-z0-9_-])push(?![A-Za-z0-9_-])~i' => 'git push',
    '~(?<![A-Za-z0-9_-])gh(?![A-Za-z0-9_-])[\\s\\S]*?(?<![A-Za-z0-9_-])pr(?![A-Za-z0-9_-])[\\s\\S]*?(?<![A-Za-z0-9_-])create(?![A-Za-z0-9_-])~i' => 'gh pr create',
    '~(?<![A-Za-z0-9_-])gh(?![A-Za-z0-9_-])[\\s\\S]*?(?<![A-Za-z0-9_-])pr(?![A-Za-z0-9_-])[\\s\\S]*?(?<![A-Za-z0-9_-])merge(?![A-Za-z0-9_-])~i' => 'gh pr merge',
];

foreach ($blockedCommands as $pattern => $label) {
    $matched = preg_match($pattern, $command);
    if ($matched === false) {
        fwrite(STDERR, "Cursor authority policy regex failed.\n");
        exit(1);
    }
    if ($matched !== 1) {
        continue;
    }

    echo json_encode([
        'permission' => 'deny',
        'user_message' => 'agent-loop blocks authority-bearing remote mutation: ' . $label . '.',
        'agent_message' => 'Remote mutation requires explicit human authority outside the autonomous Cursor path.',
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

echo json_encode(
    ['permission' => 'allow'],
    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
) . "\n";
PHP;
        file_put_contents($this->root . '/.cursor/hooks/authority_policy.php', $legacyHook);

        $projector = new HostPolicyProjector($this->root);
        $beforeHook = file_get_contents($this->root . '/.cursor/hooks/authority_policy.php');
        $beforeConfig = file_get_contents($this->root . '/.cursor/hooks.json');
        $inspection = $projector->inspect('cursor');
        self::assertSame('ready', $inspection['status'], json_encode($inspection, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        self::assertSame([
            ['operation' => 'git_push', 'path' => $this->root . '/.cursor/hooks/authority_policy.php', 'rule' => 'git push', 'proposed_action' => 'remove_exact_rule'],
            ['operation' => 'pr_merge', 'path' => $this->root . '/.cursor/hooks/authority_policy.php', 'rule' => 'gh pr merge', 'proposed_action' => 'remove_exact_rule'],
        ], $inspection['residual_restrictions']);

        $sync = $projector->sync('cursor', false, true);
        self::assertFalse($sync['changed']);
        self::assertStringContainsString('proposed_action=remove_exact_rule after separate owner confirmation', $sync['detail']);
        self::assertSame($beforeHook, file_get_contents($this->root . '/.cursor/hooks/authority_policy.php'));
        self::assertSame($beforeConfig, file_get_contents($this->root . '/.cursor/hooks.json'));

        $orphanRoot = $this->root . '/orphan-project';
        $this->writePolicy($orphanRoot, [
            'git_push' => 'host_managed',
            'pr_create' => 'host_managed',
            'pr_merge' => 'host_managed',
        ]);
        mkdir($orphanRoot . '/.cursor/hooks', 0o775, true);
        $orphanHooks = json_encode([
            'version' => 1,
            'hooks' => ['afterShellExecution' => [['command' => 'php .cursor/hooks/audit.php']]],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
        file_put_contents($orphanRoot . '/.cursor/hooks.json', $orphanHooks);
        $orphanScript = $orphanRoot . '/.cursor/hooks/authority_policy.php';
        file_put_contents($orphanScript, $legacyHook);

        $orphanProjector = new HostPolicyProjector($orphanRoot);
        $orphanInspection = $orphanProjector->inspect('cursor');
        self::assertSame('waived', $orphanInspection['status']);
        self::assertSame([], $orphanInspection['residual_restrictions']);
        self::assertStringNotContainsString('residual ', $orphanInspection['detail']);

        $orphanSync = $orphanProjector->sync('cursor', false, true);
        self::assertFalse($orphanSync['changed']);
        self::assertStringNotContainsString('remove_exact_rule', $orphanSync['detail']);
        self::assertSame($legacyHook, file_get_contents($orphanScript));
        self::assertSame($orphanHooks, file_get_contents($orphanRoot . '/.cursor/hooks.json'));

        $noncanonicalRoot = $this->root . '/noncanonical-project';
        $this->writePolicy($noncanonicalRoot, [
            'git_push' => 'host_managed',
            'pr_create' => 'host_managed',
            'pr_merge' => 'host_managed',
        ]);
        mkdir($noncanonicalRoot . '/.cursor/hooks', 0o775, true);
        $noncanonicalHooks = json_encode([
            'version' => 1,
            'hooks' => ['beforeShellExecution' => [[
                'command' => 'php .cursor/hooks/authority_policy.php --legacy',
                'timeout' => 10,
                'failClosed' => true,
            ]]],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
        file_put_contents($noncanonicalRoot . '/.cursor/hooks.json', $noncanonicalHooks);
        $noncanonicalScript = $noncanonicalRoot . '/.cursor/hooks/authority_policy.php';
        file_put_contents($noncanonicalScript, $legacyHook);

        $noncanonicalProjector = new HostPolicyProjector($noncanonicalRoot);
        $noncanonicalInspection = $noncanonicalProjector->inspect('cursor');
        self::assertSame('conflict', $noncanonicalInspection['status']);
        self::assertSame(['git_push', 'pr_create', 'pr_merge'], array_column($noncanonicalInspection['residual_restrictions'], 'operation'));
        self::assertSame(array_fill(0, 3, 'review_manually'), array_column($noncanonicalInspection['residual_restrictions'], 'proposed_action'));
        self::assertStringContainsString('Manual review required', $noncanonicalInspection['detail']);

        $noncanonicalSync = $noncanonicalProjector->sync('cursor', false, true);
        self::assertFalse($noncanonicalSync['changed']);
        self::assertSame($noncanonicalHooks, file_get_contents($noncanonicalRoot . '/.cursor/hooks.json'));
        self::assertSame($legacyHook, file_get_contents($noncanonicalScript));
    }

    public function testCursorHookContainingLegacyMarkersButNoEnforcementIsAConflict(): void
    {
        $this->writePolicy($this->root, ['git_push' => 'host_managed', 'pr_create' => 'deny', 'pr_merge' => 'host_managed']);
        mkdir($this->root . '/.cursor/hooks', 0o775, true);
        file_put_contents($this->root . '/.cursor/hooks.json', json_encode([
            'version' => 1,
            'hooks' => ['beforeShellExecution' => [[
                'command' => 'php .cursor/hooks/authority_policy.php',
                'timeout' => 10,
                'failClosed' => true,
            ]]],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
        file_put_contents($this->root . '/.cursor/hooks/authority_policy.php', <<<'PHP'
<?php
$blockedCommands = ['git push', 'gh pr create', 'gh pr merge'];
foreach ($blockedCommands as $pattern => $label) {
    // Marker strings alone do not enforce any denial.
}
PHP);

        $inspection = (new HostPolicyProjector($this->root))->inspect('cursor');

        self::assertSame('conflict', $inspection['status']);
        self::assertStringContainsString('differs from the packaged guard', $inspection['detail']);
    }

    public function testInvalidPolicyStopsSyncBeforeAnyHostWritesEvenWithAllForceAndDryRun(): void
    {
        $this->writePolicy($this->root, ['git_push' => 'allow']);
        $before = [];
        foreach (['.claude/settings.json', '.codex/rules/agent-loop.rules', 'opencode.json', '.cursor/hooks.json'] as $relative) {
            self::assertFileDoesNotExist($this->root . '/' . $relative);
            $before[$relative] = is_file($this->root . '/' . $relative) ? file_get_contents($this->root . '/' . $relative) : null;
        }

        foreach ([['--force', '--dry-run'], ['--force']] as $options) {
            $process = proc_open(
                [PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', 'init', 'sync-policy', '--agent=all', ...$options],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $this->root,
            );
            self::assertIsResource($process);
            fclose($pipes[0]);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
            self::assertSame(1, $exit);
            self::assertSame('', $stdout);
            self::assertStringContainsString('host_policy.publication.git_push', $stderr);
        }

        foreach ($before as $relative => $content) {
            self::assertSame($content, is_file($this->root . '/' . $relative) ? file_get_contents($this->root . '/' . $relative) : null);
        }
    }

    public function testUnknownPublicationOperationIsEscapedInSyncDiagnostics(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        $unknownOperation = "unknown\x1B[31m";
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'host_policy' => ['publication' => [$unknownOperation => 'deny']],
        ], JSON_THROW_ON_ERROR));

        foreach (['.claude/settings.json', '.codex/rules/agent-loop.rules', 'opencode.json', '.cursor/hooks.json'] as $relative) {
            self::assertFileDoesNotExist($this->root . '/' . $relative, $relative);
        }

        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', 'init', 'sync-policy', '--agent=all', '--dry-run', '--force'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame(1, proc_close($process));
        self::assertSame('', $stdout);
        self::assertStringNotContainsString("\x1B", $stderr);
        self::assertStringContainsString('unknown operation: "unknown\\u001b[31m"', $stderr);
        foreach (['.claude/settings.json', '.codex/rules/agent-loop.rules', 'opencode.json', '.cursor/hooks.json'] as $relative) {
            self::assertFileDoesNotExist($this->root . '/' . $relative, $relative);
        }
    }

    public function testUnicodeFormatControlsInUnknownPublicationOperationAreEscapedInSyncDiagnostics(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        $unknownOperation = "unknown\u{202E}";
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'host_policy' => ['publication' => [$unknownOperation => 'deny']],
        ], JSON_THROW_ON_ERROR));

        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', 'init', 'sync-policy', '--agent=all', '--dry-run', '--force'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        self::assertSame(1, proc_close($process));
        self::assertSame('', $stdout);
        self::assertStringNotContainsString("\u{202E}", $stderr);
        self::assertStringContainsString(
            'unknown operation: ' . json_encode($unknownOperation, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            $stderr,
        );
        foreach (['.claude/settings.json', '.codex/rules/agent-loop.rules', 'opencode.json', '.cursor/hooks.json'] as $relative) {
            self::assertFileDoesNotExist($this->root . '/' . $relative, $relative);
        }
    }

    public function testMalformedInitConfigStopsAllHostSyncBeforeAnyWrites(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        $configPath = $this->root . '/.agent-loop/init.json';
        $projector = new HostPolicyProjector($this->root);
        $hostFiles = [
            '.claude/settings.json',
            '.codex/rules/agent-loop.rules',
            'opencode.json',
            '.cursor/hooks.json',
            '.cursor/hooks/authority_policy.php',
        ];

        foreach (['{invalid', '[]'] as $invalidContent) {
            file_put_contents($configPath, $invalidContent);
            $inspection = $projector->inspect('codex');
            self::assertSame('conflict', $inspection['status']);
            self::assertNotSame([], $inspection['config_warnings']);

            foreach ([['--force', '--dry-run'], ['--force']] as $options) {
                $process = proc_open(
                    [PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', 'init', 'sync-policy', '--agent=all', ...$options],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                    $this->root,
                );
                self::assertIsResource($process);
                fclose($pipes[0]);
                $stdout = stream_get_contents($pipes[1]);
                $stderr = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);

                self::assertSame(1, proc_close($process));
                self::assertSame('', $stdout);
                self::assertStringContainsString('host_policy cannot be safely projected', $stderr);
                foreach ($hostFiles as $relative) {
                    self::assertFileDoesNotExist($this->root . '/' . $relative, $relative);
                }
            }
        }
    }

    public function testProjectionUsesValidatedPolicySnapshotIfConfigChangesAfterValidation(): void
    {
        $this->writePolicy($this->root, [
            'git_push' => 'host_managed',
            'pr_create' => 'deny',
            'pr_merge' => 'host_managed',
        ]);
        $policyConfig = (new InitConfigLoader($this->root))->load($this->root . '/.agent-loop/init.json');
        self::assertTrue($policyConfig['host_policy']['valid']);

        $this->writePolicy($this->root, ['git_push' => 'allow']);

        $projector = new HostPolicyProjector($this->root);
        $syncWithSnapshot = new \ReflectionMethod(HostPolicyProjector::class, 'syncWithPolicyConfig');
        $result = $syncWithSnapshot->invoke($projector, 'claude', false, false, $policyConfig);

        self::assertIsArray($result);
        self::assertTrue($result['changed'] ?? false);
        $settings = $this->decodeJson($this->root . '/.claude/settings.json');
        self::assertSame(['Bash(gh pr create *)'], $settings['permissions']['deny'] ?? null);
    }

    public function testCodexCommentsCannotMasqueradeAsRequiredPublicationRules(): void
    {
        $this->writePolicy($this->root, ['git_push' => 'deny', 'pr_create' => 'host_managed', 'pr_merge' => 'deny']);
        mkdir($this->root . '/.codex/rules', 0o775, true);
        $path = $this->root . '/.codex/rules/agent-loop.rules';
        file_put_contents($path, <<<'RULES'
# prefix_rule(
#     pattern = ["git", "push"],
#     decision = "forbidden",
# )
# prefix_rule(
#     pattern = ["gh", "pr", "merge"],
#     decision = "forbidden",
# )
RULES);

        $projector = new HostPolicyProjector($this->root);
        self::assertSame('conflict', $projector->inspect('codex')['status']);

        try {
            $projector->sync('codex', false, true);
            self::fail('Expected unrecognized project-owned Codex rules to require manual review.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('cannot safely merge required denials', $exception->getMessage());
        }
    }

    /** @param array<string, string> $modes */
    private function writePolicy(string $root, array $modes): void
    {
        $directory = $root . '/.agent-loop';
        if (!is_dir($directory)) {
            mkdir($directory, 0o775, true);
        }
        $document = ['host_policy' => ['publication' => $modes]];
        if (in_array('host_managed', $modes, true)) {
            $document['host_policy']['reason'] = 'The project host manages publication.';
        }
        file_put_contents($directory . '/init.json', json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /** @param 'claude'|'codex'|'opencode' $host */
    private static function expectedPattern(string $host, string $operation): string
    {
        $pattern = self::EXPECTED_PATTERNS[$host][$operation] ?? null;
        if (!is_string($pattern)) {
            throw new InvalidArgumentException('Unknown publication operation: ' . $operation);
        }

        return $pattern;
    }

    /** @return array<string, mixed> */
    private function decodeJson(string $path): array
    {
        $content = file_get_contents($path);
        self::assertIsString($content);
        $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($path);
    }
}
