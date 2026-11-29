<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use JsonException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\Dogfood\ProcessRunner;
use voku\AgentLoop\Init\HostRuntimeProbe;
use voku\AgentLoop\Init\InitHostStatusCommand;
use voku\AgentLoop\Init\InitInstallAssetsCommand;
use voku\AgentLoop\Init\InitSyncGitHooksCommand;
use voku\AgentLoop\Init\InitSyncInstructionsCommand;
use voku\AgentLoop\Init\InitSyncPolicyCommand;
use voku\AgentLoop\Init\RepositorySetupOperation;
use voku\AgentLoop\Init\RepositorySetupService;

final class InitHostStatusCommandTest extends TestCase
{
    private string $root;

    private string $binRoot;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-host-status-' . bin2hex(random_bytes(6));
        $this->binRoot = $this->root . '/bin';
        if (!mkdir($this->binRoot, 0o775, true) && !is_dir($this->binRoot)) {
            throw new RuntimeException('Unable to create host-status fixture root.');
        }
        $this->createExecutable('opencode');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testOpenCodeSelfDiscoveryConvergesThroughCanonicalRepositoryActions(): void
    {
        $initial = $this->hostStatus();
        self::assertSame('opencode', $initial['host']);
        self::assertSame('auto', $initial['selection']);
        self::assertSame('available', $initial['runtime']['status'] ?? null);
        self::assertSame([
            'instructions' => 'missing',
            'skills' => 'missing',
            'subagents' => 'missing',
            'policy' => 'missing',
            'git_integration' => 'not_declared',
        ], $initial['integration']);
        self::assertSame('command', $initial['next_action_kind']);
        self::assertSame('vendor/bin/agent-loop init install-assets --agent=opencode', $initial['next_action']);

        $this->installAssets('opencode');

        $afterAssets = $this->hostStatus();
        self::assertSame([
            'instructions' => 'ready',
            'skills' => 'ready',
            'subagents' => 'ready',
            'policy' => 'missing',
            'git_integration' => 'not_declared',
        ], $afterAssets['integration']);
        self::assertSame('command', $afterAssets['next_action_kind']);
        self::assertSame('vendor/bin/agent-loop init sync-policy --agent=opencode', $afterAssets['next_action']);

        $policy = $this->capture(fn (): int => (new InitSyncPolicyCommand($this->root))->run(['--agent=opencode']));
        self::assertSame(0, $policy['exit'], $policy['output']);
        self::assertFileExists($this->root . '/opencode.json');

        $ready = $this->hostStatus();
        self::assertSame('ready', $ready['integration']['policy'] ?? null);
        self::assertSame('none', $ready['next_action_kind']);
        self::assertNull($ready['next_action']);
        self::assertIsString($ready['runtime_boundary']);
        self::assertStringContainsString('--auto', $ready['runtime_boundary']);
    }

    public function testPublicationWaiverInvertsTheEvidenceOnlyPr1220SyncLoopProbe(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'host_policy' => [
                'publication' => ['git_push' => 'host_managed', 'pr_create' => 'host_managed', 'pr_merge' => 'host_managed'],
                'reason' => 'The project host manages publication.',
            ],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $this->installAssets('opencode');

        $status = $this->hostStatus(['--agent=opencode', '--format=json']);
        self::assertSame('waived', $status['integration']['policy'] ?? null);
        self::assertSame('none', $status['next_action_kind']);
        self::assertNull($status['next_action']);
        self::assertStringContainsString('No agent-loop publication deny rules are projected', (string) $status['runtime_boundary']);

        $policy = $this->capture(fn (): int => (new InitSyncPolicyCommand($this->root))->run(['--agent=all', '--force']));
        self::assertSame(0, $policy['exit'], $policy['output']);
        self::assertStringContainsString('waived by project configuration', $policy['output']);
        self::assertStringContainsString('host_managed operations have no agent-loop publication rule', $policy['output']);
        foreach ([
            '.claude/settings.json',
            '.codex/rules/agent-loop.rules',
            'opencode.json',
            '.cursor/hooks.json',
        ] as $relative) {
            self::assertFileDoesNotExist($this->root . '/' . $relative, $relative);
        }

        $operations = (new RepositorySetupService(
            $this->root,
            new HostRuntimeProbe($this->binRoot, self::pathExt()),
        ))->legalOperations('opencode');
        self::assertNotContains(RepositorySetupOperation::SYNC_POLICY, $operations);
    }

    public function testNumericOpenCodeRuleKeyDoesNotCrashStatusOrWaivedSync(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'host_policy' => [
                'publication' => ['git_push' => 'host_managed', 'pr_create' => 'host_managed', 'pr_merge' => 'host_managed'],
                'reason' => 'The project host manages publication.',
            ],
        ], JSON_THROW_ON_ERROR));
        $path = $this->root . '/opencode.json';
        $original = "{\"permission\":{\"bash\":{\"0\":\"deny\"}}}\n";
        file_put_contents($path, $original);

        $status = $this->hostStatus(['--agent=opencode', '--format=json']);
        self::assertSame('waived', $status['integration']['policy'] ?? null);
        self::assertSame([], $status['residual_restrictions']);

        $sync = $this->capture(fn (): int => (new InitSyncPolicyCommand($this->root))->run(['--agent=opencode']));
        self::assertSame(0, $sync['exit'], $sync['output']);
        self::assertStringContainsString('waived by project configuration', $sync['output']);
        self::assertSame($original, file_get_contents($path), 'An unrelated numeric JSON object key is preserved byte-for-byte.');
    }

    public function testTextStatusEscapesTerminalControlsInProjectPublicationReason(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'host_policy' => [
                'publication' => ['git_push' => 'host_managed'],
                'reason' => "Project-managed.\x1B[31m spoof\nInjected next line",
            ],
        ], JSON_THROW_ON_ERROR));

        $status = $this->capture(fn (): int => (new InitHostStatusCommand(
            $this->root,
            new HostRuntimeProbe($this->binRoot, self::pathExt()),
        ))->run(['--agent=opencode']));

        self::assertSame(0, $status['exit'], $status['output']);
        self::assertStringNotContainsString("\x1B", $status['output']);
        self::assertStringNotContainsString("\nInjected next line", $status['output']);
        self::assertStringContainsString(
            'Publication reason: Project-managed.\\u001b[31m spoof\\nInjected next line',
            $status['output'],
        );
    }

    public function testTextStatusEscapesTerminalControlsInConfigWarnings(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        $unknownSetting = "unexpected\x1B[31m";
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'host_policy' => [
                'publication' => ['git_push' => 'host_managed'],
                'reason' => 'The project host manages publication.',
                $unknownSetting => true,
            ],
        ], JSON_THROW_ON_ERROR));

        $json = $this->hostStatus(['--agent=opencode', '--format=json']);
        self::assertStringNotContainsString("\x1B", $json['policy_warnings'][0] ?? '');
        self::assertStringContainsString('unknown setting: "unexpected\\u001b[31m"', $json['policy_warnings'][0] ?? '');

        $text = $this->capture(fn (): int => (new InitHostStatusCommand(
            $this->root,
            new HostRuntimeProbe($this->binRoot, self::pathExt()),
        ))->run(['--agent=opencode']));

        self::assertSame(0, $text['exit'], $text['output']);
        self::assertStringNotContainsString("\x1B", $text['output']);
        self::assertStringContainsString('unexpected\\u001b[31m', $text['output']);
    }

    public function testHostStatusRequiresManualReviewForBroadClaudeDenialUnderWaiver(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'host_policy' => [
                'publication' => ['git_push' => 'host_managed', 'pr_create' => 'host_managed', 'pr_merge' => 'host_managed'],
                'reason' => 'The project host manages publication.',
            ],
        ], JSON_THROW_ON_ERROR));
        $this->installAssets('claude');
        file_put_contents($this->root . '/.claude/settings.json', json_encode([
            'permissions' => ['allow' => [], 'ask' => [], 'deny' => ['Bash(git *)']],
            'owner_setting' => ['preserve' => true],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

        $status = $this->hostStatus(['--agent=claude', '--format=json']);

        self::assertSame('conflict', $status['integration']['policy'] ?? null);
        self::assertSame([
            ['operation' => 'git_push', 'path' => $this->root . '/.claude/settings.json', 'rule' => 'Bash(git *)', 'proposed_action' => 'review_manually'],
        ], $status['residual_restrictions']);
        self::assertSame('host_work', $status['next_action_kind']);
        self::assertStringContainsString('Manual review required', (string) $status['next_action']);
        self::assertStringContainsString('Bash(git *)', (string) $status['next_action']);
        self::assertStringNotContainsString('remove exactly the listed rule', (string) $status['next_action']);
    }

    public function testAllWaivedOpenCodeWithExistingUnrelatedConfigDoesNotRequestSyncPolicy(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'host_policy' => [
                'publication' => ['git_push' => 'host_managed', 'pr_create' => 'host_managed', 'pr_merge' => 'host_managed'],
                'reason' => 'The project host manages publication.',
            ],
        ], JSON_THROW_ON_ERROR));
        $this->installAssets('opencode');
        $path = $this->root . '/opencode.json';
        $original = json_encode(['$schema' => 'https://opencode.ai/config.json', 'model' => 'example/provider-model'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        file_put_contents($path, $original);

        $status = $this->hostStatus(['--agent=opencode', '--format=json']);
        self::assertSame('waived', $status['integration']['policy'] ?? null);
        self::assertSame('none', $status['next_action_kind']);
        self::assertNull($status['next_action']);
        self::assertStringContainsString('No agent-loop publication deny rules are projected', (string) $status['runtime_boundary']);

        $operations = (new RepositorySetupService(
            $this->root,
            new HostRuntimeProbe($this->binRoot, self::pathExt()),
        ))->legalOperations('opencode');
        self::assertNotContains(RepositorySetupOperation::SYNC_POLICY, $operations);

        $sync = $this->capture(fn (): int => (new InitSyncPolicyCommand($this->root))->run(['--agent=opencode', '--force']));
        self::assertSame(0, $sync['exit'], $sync['output']);
        self::assertStringContainsString('host_managed operations have no agent-loop publication rule', $sync['output']);
        self::assertSame($original, file_get_contents($path));
    }

    public function testAmysEchoHistoricalPushOnlyPolicyKeepsPrDenialsUntilSeparatelyConfirmedTargetedEdit(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'host_policy' => [
                'publication' => ['git_push' => 'host_managed', 'pr_create' => 'deny', 'pr_merge' => 'deny'],
                'reason' => 'The consumer owner manages direct git push.',
            ],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $this->installAssets('claude');
        if (!is_dir($this->root . '/.claude')) {
            mkdir($this->root . '/.claude', 0o775, true);
        }
        $settingsPath = $this->root . '/.claude/settings.json';
        // AmysEcho at 70e02a2a41352df748fb350a3b790b30c8a58b88 has this
        // permission shape: push is absent while PR create/merge remain denied.
        $settings = [
            'permissions' => [
                'allow' => [],
                'ask' => [],
                'deny' => ['Bash(gh pr create *)', 'Bash(gh pr merge *)'],
            ],
            'owner_setting' => ['preserve' => true],
        ];
        file_put_contents($settingsPath, json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

        $historical = $this->hostStatus(['--agent=claude', '--format=json']);
        self::assertSame('ready', $historical['integration']['policy'] ?? null);
        self::assertSame(['git_push' => 'host_managed', 'pr_create' => 'deny', 'pr_merge' => 'deny'], $historical['publication_policy']);
        self::assertSame([], $historical['residual_restrictions']);
        self::assertSame('none', $historical['next_action_kind']);
        self::assertStringContainsString('Agent-loop publication denials cover only gh pr create, gh pr merge', (string) $historical['runtime_boundary']);

        $beforeWaiver = file_get_contents($settingsPath);
        $sync = $this->capture(fn (): int => (new InitSyncPolicyCommand($this->root))->run(['--agent=claude', '--force']));
        self::assertSame(0, $sync['exit'], $sync['output']);
        self::assertSame($beforeWaiver, file_get_contents($settingsPath), 'The historical PR create/merge denials remain in place under push-only policy.');

        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'host_policy' => [
                'publication' => ['git_push' => 'host_managed', 'pr_create' => 'host_managed', 'pr_merge' => 'host_managed'],
                'reason' => 'The current owner decision manages all three publication operations.',
            ],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $migration = $this->hostStatus(['--agent=claude', '--format=json']);
        self::assertSame('waived', $migration['integration']['policy'] ?? null);
        self::assertSame([
            ['operation' => 'pr_create', 'path' => $settingsPath, 'rule' => 'Bash(gh pr create *)', 'proposed_action' => 'remove_exact_rule'],
            ['operation' => 'pr_merge', 'path' => $settingsPath, 'rule' => 'Bash(gh pr merge *)', 'proposed_action' => 'remove_exact_rule'],
        ], $migration['residual_restrictions']);
        self::assertSame('host_work', $migration['next_action_kind']);
        self::assertStringContainsString('No agent-loop publication deny rules are projected', (string) $migration['runtime_boundary']);
        self::assertStringContainsString($settingsPath, (string) $migration['next_action']);
        self::assertStringContainsString('Bash(gh pr create *)', (string) $migration['next_action']);
        self::assertStringContainsString('Bash(gh pr merge *)', (string) $migration['next_action']);

        $beforeConfirmedEdit = file_get_contents($settingsPath);
        $sync = $this->capture(fn (): int => (new InitSyncPolicyCommand($this->root))->run(['--agent=claude', '--force']));
        self::assertSame(0, $sync['exit'], $sync['output']);
        self::assertSame($beforeConfirmedEdit, file_get_contents($settingsPath), 'Sync reports the proposal and does not apply the owner edit.');

        // This explicit fixture edit represents a separate owner-confirmed
        // targeted edit: remove only the two listed denials and retain all other
        // project-owned settings. It does not exercise a generic Loop writer.
        $confirmedSettings = json_decode((string) $beforeConfirmedEdit, true, 512, JSON_THROW_ON_ERROR);
        $confirmedSettings['permissions']['deny'] = array_values(array_diff(
            $confirmedSettings['permissions']['deny'],
            ['Bash(gh pr create *)', 'Bash(gh pr merge *)'],
        ));
        file_put_contents($settingsPath, json_encode($confirmedSettings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

        $converged = $this->hostStatus(['--agent=claude', '--format=json']);
        self::assertSame('waived', $converged['integration']['policy'] ?? null);
        self::assertSame([], $converged['residual_restrictions']);
        self::assertSame('none', $converged['next_action_kind']);
        self::assertSame(['allow' => [], 'ask' => [], 'deny' => []], $confirmedSettings['permissions']);
        self::assertSame(['preserve' => true], $confirmedSettings['owner_setting']);
    }

    public function testRepositoryDeclaredGitActivationMustConvergeBeforeHostStatusReportsNone(): void
    {
        $runner = new ProcessRunner($this->root);
        if ($runner->run(['git', '--version'])['exit_code'] !== 0) {
            self::markTestSkipped('git is not available.');
        }

        $runner->mustRun(['git', 'init', '--quiet']);
        if (!is_dir($this->root . '/.agent-loop')) {
            mkdir($this->root . '/.agent-loop', 0o775, true);
        }
        file_put_contents($this->root . '/.agent-loop/githooks.json', "{}\n");

        $this->installAssets('opencode');
        $policy = $this->capture(fn (): int => (new InitSyncPolicyCommand($this->root))->run(['--agent=opencode']));
        self::assertSame(0, $policy['exit'], $policy['output']);

        // install-assets already activates a repository-declared hook policy, so
        // host-status must not call the repository converged once it is undone.
        $runner->run(['git', 'config', '--unset', 'core.hooksPath']);

        $drifted = $this->hostStatus();
        self::assertSame('ready', $drifted['integration']['instructions'] ?? null);
        self::assertSame('ready', $drifted['integration']['policy'] ?? null);
        self::assertSame('missing', $drifted['integration']['git_integration'] ?? null);
        self::assertSame('command', $drifted['next_action_kind']);
        self::assertIsString($drifted['next_action']);
        self::assertStringContainsString('init sync-githooks', $drifted['next_action']);

        // Obeying the canonical action must advance the state, not repeat it.
        $sync = $this->capture(fn (): int => (new InitSyncGitHooksCommand($this->root))->run([]));
        self::assertSame(0, $sync['exit'], $sync['output']);

        $converged = $this->hostStatus();
        self::assertSame('ready', $converged['integration']['git_integration'] ?? null);
        self::assertSame('none', $converged['next_action_kind']);
        self::assertNull($converged['next_action']);
    }

    public function testTextOutputReportsEveryIntegrationFieldTheJsonFormatReports(): void
    {
        $json = $this->hostStatus();
        self::assertIsArray($json['integration']);

        $text = $this->capture(fn (): int => (new InitHostStatusCommand(
            $this->root,
            new HostRuntimeProbe($this->binRoot, self::pathExt()),
        ))->run([]));
        self::assertSame(0, $text['exit'], $text['output']);

        // Both advertised formats must describe the same convergence state.
        foreach ($json['integration'] as $field => $value) {
            self::assertStringContainsString($field . '=' . $value, $text['output'], $field);
        }
    }

    public function testPublicationWaiverStatusShowsModesReasonAndResidualWithoutOfferingSync(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'host_policy' => [
                'publication' => ['git_push' => 'host_managed', 'pr_create' => 'deny', 'pr_merge' => 'host_managed'],
                'reason' => 'The host manages publication after review.',
            ],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $this->installAssets('opencode');
        file_put_contents($this->root . '/opencode.json', json_encode([
            'permission' => ['bash' => ['git push *' => 'deny', 'gh pr create *' => 'deny']],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $json = $this->hostStatus(['--agent=opencode', '--format=json']);
        self::assertSame([
            'git_push' => 'host_managed',
            'pr_create' => 'deny',
            'pr_merge' => 'host_managed',
        ], $json['publication_policy']);
        self::assertSame('The host manages publication after review.', $json['publication_reason']);
        self::assertIsArray($json['integration']);
        self::assertSame('ready', $json['integration']['policy']);
        self::assertSame([
            ['operation' => 'git_push', 'path' => $this->root . '/opencode.json', 'rule' => 'git push * => deny', 'proposed_action' => 'remove_exact_rule'],
        ], $json['residual_restrictions']);
        self::assertIsString($json['policy_detail']);
        self::assertStringContainsString('proposed_action=remove_exact_rule after separate owner confirmation', $json['policy_detail']);
        self::assertSame('host_work', $json['next_action_kind']);
        self::assertStringContainsString('git push * => deny', (string) $json['next_action']);
        self::assertStringContainsString($this->root . '/opencode.json', (string) $json['next_action']);
        self::assertStringContainsString('remove exactly the listed rule', (string) $json['next_action']);

        $operations = (new RepositorySetupService(
            $this->root,
            new HostRuntimeProbe($this->binRoot, self::pathExt()),
        ))->legalOperations('opencode');
        self::assertNotContains(RepositorySetupOperation::SYNC_POLICY, $operations);

        $text = $this->capture(fn (): int => (new InitHostStatusCommand(
            $this->root,
            new HostRuntimeProbe($this->binRoot, self::pathExt()),
        ))->run(['--agent=opencode']));
        self::assertSame(0, $text['exit'], $text['output']);
        self::assertStringContainsString('git_push=host_managed', $text['output']);
        self::assertStringContainsString('pr_create=deny', $text['output']);
        self::assertStringContainsString('Publication reason: The host manages publication after review.', $text['output']);
        self::assertStringContainsString('Residual publication restriction: git_push (git push * => deny) at ' . $this->root . '/opencode.json', $text['output']);
        self::assertStringContainsString('Proposed removal after separate owner confirmation: remove_exact_rule at ' . $this->root . '/opencode.json for exact rule git push * => deny; no host rule was changed.', $text['output']);
    }

    public function testMalformedPublicationPolicyRoutesToManualReviewInsteadOfSyncLoop(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'host_policy' => ['publication' => ['git_push' => 'allow']],
        ], JSON_THROW_ON_ERROR));
        $this->installAssets('opencode');

        $status = $this->hostStatus(['--agent=opencode', '--format=json']);
        self::assertSame('conflict', $status['integration']['policy'] ?? null);
        self::assertNotSame([], $status['policy_warnings']);
        self::assertSame('host_work', $status['next_action_kind']);
        self::assertStringContainsString('Configuration warning', (string) $status['next_action']);
        self::assertStringNotContainsString('sync-policy', (string) $status['next_action']);

        $operations = (new RepositorySetupService(
            $this->root,
            new HostRuntimeProbe($this->binRoot, self::pathExt()),
        ))->legalOperations('opencode');
        self::assertNotContains(RepositorySetupOperation::SYNC_POLICY, $operations);
        self::assertContains(RepositorySetupOperation::REVIEW_CONFLICT, $operations);

        foreach (['{invalid', '[]'] as $invalidContent) {
            file_put_contents($this->root . '/.agent-loop/init.json', $invalidContent);
            $invalidStatus = $this->hostStatus(['--agent=opencode', '--format=json']);
            self::assertSame('conflict', $invalidStatus['integration']['policy'] ?? null);
            self::assertNotSame([], $invalidStatus['policy_warnings']);
            self::assertStringContainsString('host_policy cannot be safely projected', implode(' ', $invalidStatus['policy_warnings']));
            self::assertStringNotContainsString('sync-policy', (string) $invalidStatus['next_action']);
        }
    }

    public function testWaivedPolicyWithUninspectableOpenCodeJsoncRequiresManualReview(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'host_policy' => [
                'publication' => ['git_push' => 'host_managed', 'pr_create' => 'host_managed', 'pr_merge' => 'host_managed'],
                'reason' => 'The project host manages publication.',
            ],
        ], JSON_THROW_ON_ERROR));
        $this->installAssets('opencode');
        file_put_contents($this->root . '/opencode.jsonc', "{\n  // owner settings\n  \"permission\": { \"bash\": { \"gh pr merge *\": \"deny\" } }\n}\n");

        $status = $this->hostStatus(['--agent=opencode', '--format=json']);
        self::assertSame('manual', $status['integration']['policy'] ?? null);
        self::assertStringContainsString('cannot safely inspect retained publication restrictions', (string) $status['policy_detail']);
        self::assertSame('host_work', $status['next_action_kind']);
        self::assertStringNotContainsString('sync-policy', (string) $status['next_action']);

        $operations = (new RepositorySetupService(
            $this->root,
            new HostRuntimeProbe($this->binRoot, self::pathExt()),
        ))->legalOperations('opencode');
        self::assertNotContains(RepositorySetupOperation::SYNC_POLICY, $operations);
        self::assertContains(RepositorySetupOperation::REVIEW_CONFLICT, $operations);
    }

    public function testGeminiConvergesPortableAssetsWithoutInventingPolicyProjection(): void
    {
        $initial = $this->hostStatus(['--agent=gemini', '--format=json']);
        self::assertSame('gemini', $initial['host']);
        self::assertSame('explicit', $initial['selection']);
        self::assertSame('unsupported', $initial['integration']['policy'] ?? null);
        self::assertSame('command', $initial['next_action_kind']);
        self::assertSame('vendor/bin/agent-loop init install-assets --agent=gemini', $initial['next_action']);

        $this->installAssets('gemini');

        $ready = $this->hostStatus(['--agent=gemini', '--format=json']);
        self::assertSame([
            'instructions' => 'ready',
            'skills' => 'ready',
            'subagents' => 'ready',
            'policy' => 'unsupported',
            'git_integration' => 'not_declared',
        ], $ready['integration']);
        self::assertSame('none', $ready['next_action_kind']);
        self::assertNull($ready['next_action']);
        self::assertFileExists($this->root . '/GEMINI.md');
        self::assertStringContainsString('does not claim a repository-native authority policy projector', (string) $ready['runtime_boundary']);
    }

    public function testCursorConvergesNativeAssetsAndPolicyWithoutInventingRuntimeEvidence(): void
    {
        $initial = $this->hostStatus(['--agent=cursor', '--format=json']);
        self::assertSame('cursor', $initial['host']);
        self::assertSame('explicit', $initial['selection']);
        self::assertSame('unprobed', $initial['runtime']['status'] ?? null);
        self::assertNull($initial['runtime']['command'] ?? null);
        self::assertSame('missing', $initial['integration']['policy'] ?? null);
        self::assertSame('command', $initial['next_action_kind']);
        self::assertSame('vendor/bin/agent-loop init install-assets --agent=cursor', $initial['next_action']);

        $this->installAssets('cursor');

        $afterAssets = $this->hostStatus(['--agent=cursor', '--format=json']);
        self::assertSame([
            'instructions' => 'ready',
            'skills' => 'ready',
            'subagents' => 'ready',
            'policy' => 'missing',
            'git_integration' => 'not_declared',
        ], $afterAssets['integration']);
        self::assertSame('command', $afterAssets['next_action_kind']);
        self::assertSame('vendor/bin/agent-loop init sync-policy --agent=cursor', $afterAssets['next_action']);

        $policy = $this->capture(fn (): int => (new InitSyncPolicyCommand($this->root))->run(['--agent=cursor']));
        self::assertSame(0, $policy['exit'], $policy['output']);

        $ready = $this->hostStatus(['--agent=cursor', '--format=json']);
        self::assertSame([
            'instructions' => 'ready',
            'skills' => 'ready',
            'subagents' => 'ready',
            'policy' => 'ready',
            'git_integration' => 'not_declared',
        ], $ready['integration']);
        self::assertSame('none', $ready['next_action_kind']);
        self::assertNull($ready['next_action']);
        self::assertSame('unprobed', $ready['runtime']['status'] ?? null);
        self::assertFileExists($this->root . '/AGENTS.md');
        self::assertFileExists($this->root . '/.cursor/skills/agent-loop-discipline/SKILL.md');
        self::assertFileExists($this->root . '/.cursor/agents/agent-loop-investigator.md');
        self::assertFileExists($this->root . '/.cursor/hooks.json');
        self::assertFileExists($this->root . '/.cursor/hooks/authority_policy.php');

        $investigator = file_get_contents($this->root . '/.cursor/agents/agent-loop-investigator.md');
        self::assertIsString($investigator);
        self::assertStringContainsString('readonly: true', $investigator);

        $hooks = json_decode((string) file_get_contents($this->root . '/.cursor/hooks.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($hooks);
        self::assertTrue($hooks['hooks']['beforeShellExecution'][0]['failClosed'] ?? false);

        self::assertStringContainsString('Runtime auto-detection', (string) $ready['runtime_boundary']);
        self::assertStringContainsString('live hook/read-only enforcement remain unverified', (string) $ready['runtime_boundary']);
    }

    public function testConfiguredAssetsWithoutPackageAssetsConvergeThroughCanonicalRepositoryActions(): void
    {
        $this->configureRepositoryAssets();

        $initial = $this->hostStatus();
        self::assertSame('missing', $initial['integration']['skills'] ?? null);
        self::assertSame('missing', $initial['integration']['subagents'] ?? null);

        $this->installAssets('opencode', false);

        $afterAssets = $this->hostStatus();
        self::assertSame('ready', $afterAssets['integration']['skills'] ?? null);
        self::assertSame('ready', $afterAssets['integration']['subagents'] ?? null);
        self::assertSame('command', $afterAssets['next_action_kind']);
        self::assertSame('vendor/bin/agent-loop init sync-policy --agent=opencode', $afterAssets['next_action']);
    }

    public function testModifiedManagedSkillReopensAssetRepairInsteadOfClaimingReady(): void
    {
        $this->installAssets('opencode');
        $skill = $this->root . '/.opencode/skills/agent-loop-discipline/SKILL.md';
        self::assertFileExists($skill);
        self::assertNotFalse(file_put_contents($skill, "\nlocal drift\n", FILE_APPEND));

        $status = $this->hostStatus();

        self::assertSame('missing', $status['integration']['skills'] ?? null);
        self::assertSame('command', $status['next_action_kind']);
        self::assertSame('vendor/bin/agent-loop init install-assets --agent=opencode', $status['next_action']);
    }

    public function testStaleManagedRouterReopensInstructionRepairInsteadOfTrustingMarkers(): void
    {
        $this->installAssets('opencode');
        $path = $this->root . '/AGENTS.md';
        $content = file_get_contents($path);
        self::assertIsString($content);
        $stale = str_replace('init host-status --format=json', 'init status', $content);
        self::assertNotSame($content, $stale);
        self::assertNotFalse(file_put_contents($path, $stale));

        $status = $this->hostStatus();

        self::assertSame('missing', $status['integration']['instructions'] ?? null);
        self::assertSame('command', $status['next_action_kind']);
        self::assertSame('vendor/bin/agent-loop init install-assets --agent=opencode', $status['next_action']);
    }

    public function testMalformedManagedRouterIsAnInspectionFailureRatherThanMissing(): void
    {
        $this->installAssets('opencode');
        $path = $this->root . '/AGENTS.md';
        $content = file_get_contents($path);
        self::assertIsString($content);
        self::assertNotFalse(file_put_contents(
            $path,
            InitSyncInstructionsCommand::BEGIN_MARKER . "\n" . $content,
        ));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('malformed or duplicate agent-loop instruction markers');

        (new InitSyncInstructionsCommand($this->root))->isCurrentFor('opencode');
    }

    public function testCorruptManagedSkillManifestFailsHostStatusInsteadOfAdvertisingRepair(): void
    {
        $this->installAssets('opencode');
        $manifest = $this->root . '/.opencode/skills/.agent-loop-manifest.json';
        self::assertFileExists($manifest);
        self::assertNotFalse(file_put_contents($manifest, "{not-json\n"));

        $probe = new HostRuntimeProbe($this->binRoot, self::pathExt());
        ob_start();
        try {
            $exit = (new InitHostStatusCommand($this->root, $probe))->run(['--format=json']);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertSame(1, $exit);
        self::assertSame('', $output, 'Inspection failure must not emit a normal host-status repair contract.');
    }

    public function testDeclaredHookPolicyKeepsAssetInstallAndGitRegistrationSeparateSteps(): void
    {
        $runner = new ProcessRunner($this->root);
        if ($runner->run(['git', '--version'])['exit_code'] !== 0) {
            self::markTestSkipped('git is not available.');
        }
        $runner->mustRun(['git', 'init', '--quiet']);
        if (!is_dir($this->root . '/.agent-loop')) {
            mkdir($this->root . '/.agent-loop', 0o775, true);
        }
        file_put_contents($this->root . '/.agent-loop/githooks.json', "{}\n");

        $initial = $this->hostStatus();
        self::assertSame('vendor/bin/agent-loop init install-assets --agent=opencode --skip-git-config', $initial['next_action']);

        // Obeying the asset action registers nothing with Git.
        $install = $this->capture(fn (): int => (new InitInstallAssetsCommand($this->root))->run(['--agent=opencode', '--skip-git-config']));
        self::assertSame(0, $install['exit'], $install['output']);
        self::assertSame(1, $runner->run(['git', 'config', '--get', 'core.hooksPath'])['exit_code']);
        $policy = $this->capture(fn (): int => (new InitSyncPolicyCommand($this->root))->run(['--agent=opencode']));
        self::assertSame(0, $policy['exit'], $policy['output']);

        // The Git step is then named on its own, with the detected arguments.
        $gitStep = $this->hostStatus();
        self::assertSame('missing', $gitStep['integration']['git_integration'] ?? null);
        self::assertSame('vendor/bin/agent-loop init sync-githooks --hooks-dir=.githooks', $gitStep['next_action']);
    }

    public function testHooksPathThatRunsOtherHooksIsAnOwnerDecisionNotACommand(): void
    {
        $runner = new ProcessRunner($this->root);
        if ($runner->run(['git', '--version'])['exit_code'] !== 0) {
            self::markTestSkipped('git is not available.');
        }
        $runner->mustRun(['git', 'init', '--quiet']);
        if (!is_dir($this->root . '/.agent-loop')) {
            mkdir($this->root . '/.agent-loop', 0o775, true);
        }
        file_put_contents($this->root . '/.agent-loop/githooks.json', "{}\n");
        mkdir($this->root . '/.husky', 0o775, true);
        file_put_contents($this->root . '/.husky/pre-commit', "#!/bin/sh\nexit 0\n");
        chmod($this->root . '/.husky/pre-commit', 0o755);
        $runner->mustRun(['git', 'config', 'core.hooksPath', '.husky']);

        $this->installAssets('opencode');
        $policy = $this->capture(fn (): int => (new InitSyncPolicyCommand($this->root))->run(['--agent=opencode']));
        self::assertSame(0, $policy['exit'], $policy['output']);

        $status = $this->hostStatus();
        self::assertSame('missing', $status['integration']['git_integration'] ?? null);
        self::assertSame('decision_required', $status['next_action_kind']);
        self::assertStringContainsString('core.hooksPath=.husky runs other executable hooks', (string) $status['next_action']);
        self::assertSame(".husky\n", $runner->mustRun(['git', 'config', '--get', 'core.hooksPath'])['stdout']);

        // Answering "keep them" through the named exit converges instead of asking again.
        unlink($this->root . '/.agent-loop/githooks.json');
        $kept = $this->hostStatus();
        self::assertSame('not_declared', $kept['integration']['git_integration'] ?? null);
        self::assertNotSame('decision_required', $kept['next_action_kind']);
    }

    public function testUnsetHooksPathWithHooksInTheGitDirectoryIsAnOwnerDecision(): void
    {
        $runner = new ProcessRunner($this->root);
        if ($runner->run(['git', '--version'])['exit_code'] !== 0) {
            self::markTestSkipped('git is not available.');
        }
        $runner->mustRun(['git', 'init', '--quiet']);
        if (!is_dir($this->root . '/.agent-loop')) {
            mkdir($this->root . '/.agent-loop', 0o775, true);
        }
        file_put_contents($this->root . '/.agent-loop/githooks.json', "{}\n");
        // Where CaptainHook or GrumPHP install their hook.
        file_put_contents($this->root . '/.git/hooks/pre-commit', "#!/bin/sh\nexit 0\n");
        chmod($this->root . '/.git/hooks/pre-commit', 0o755);

        $this->installAssets('opencode');
        $policy = $this->capture(fn (): int => (new InitSyncPolicyCommand($this->root))->run(['--agent=opencode']));
        self::assertSame(0, $policy['exit'], $policy['output']);

        self::assertSame(1, $runner->run(['git', 'config', '--get', 'core.hooksPath'])['exit_code']);
        $status = $this->hostStatus();
        self::assertSame('decision_required', $status['next_action_kind']);
        self::assertStringContainsString('core.hooksPath is unset, so Git runs the executable hooks in .git/hooks', (string) $status['next_action']);
    }

    public function testTemplateOnlyRepairConvergesWhileOtherHooksRun(): void
    {
        $runner = new ProcessRunner($this->root);
        if ($runner->run(['git', '--version'])['exit_code'] !== 0) {
            self::markTestSkipped('git is not available.');
        }
        $runner->mustRun(['git', 'init', '--quiet']);
        // No hook policy: only the commit template is agent-loop's to set.
        file_put_contents($this->root . '/.gitmessage', "type: subject\n");
        mkdir($this->root . '/.husky', 0o775, true);
        file_put_contents($this->root . '/.husky/pre-commit', "#!/bin/sh\nexit 0\n");
        chmod($this->root . '/.husky/pre-commit', 0o755);
        $runner->mustRun(['git', 'config', 'core.hooksPath', '.husky']);

        $this->installAssets('opencode');
        $policy = $this->capture(fn (): int => (new InitSyncPolicyCommand($this->root))->run(['--agent=opencode']));
        self::assertSame(0, $policy['exit'], $policy['output']);

        $status = $this->hostStatus();
        self::assertSame('command', $status['next_action_kind']);
        self::assertSame('git config commit.template .gitmessage', $status['next_action']);

        $runner->mustRun(['git', 'config', 'commit.template', '.gitmessage']);
        $converged = $this->hostStatus();
        self::assertNotSame('missing', $converged['integration']['git_integration'] ?? null);
        self::assertSame(".husky\n", $runner->mustRun(['git', 'config', '--get', 'core.hooksPath'])['stdout']);
    }

    public function testMultipleVisibleHostsRequireExplicitSelection(): void
    {
        $this->createExecutable('claude');

        $status = $this->hostStatus();

        self::assertNull($status['host']);
        self::assertSame('ambiguous', $status['selection']);
        self::assertSame('decision_required', $status['next_action_kind']);
        self::assertStringContainsString('--agent=<claude|opencode>', (string) $status['next_action']);
    }

    private function installAssets(string $agent, bool $expectsPackageAssets = true): void
    {
        $install = $this->capture(fn (): int => (new InitInstallAssetsCommand($this->root))->run(['--agent=' . $agent]));
        self::assertSame(0, $install['exit'], $install['output']);
        self::assertFileExists($this->root . '/AGENTS.md');

        if ($agent === 'opencode') {
            self::assertFileExists($this->root . '/.opencode/skills/.agent-loop-manifest.json');
            self::assertFileExists($this->root . '/.opencode/agents/.agent-loop-manifest.json');
            if ($expectsPackageAssets) {
                self::assertFileExists($this->root . '/.opencode/agents/agent-loop-investigator.md');
            }
        }
    }

    private function configureRepositoryAssets(): void
    {
        $skillsRoot = $this->root . '/custom-skills/repository-skill';
        if (!mkdir($skillsRoot, 0o775, true) && !is_dir($skillsRoot)) {
            throw new RuntimeException('Unable to create configured skills root.');
        }
        if (file_put_contents(
            $skillsRoot . '/SKILL.md',
            "---\nname: repository-skill\ndescription: Repository skill.\n---\n\nSkill body.\n",
        ) === false) {
            throw new RuntimeException('Unable to create configured skill.');
        }

        $subagentsRoot = $this->root . '/custom-subagents';
        if (!mkdir($subagentsRoot, 0o775, true) && !is_dir($subagentsRoot)) {
            throw new RuntimeException('Unable to create configured subagents root.');
        }
        if (file_put_contents(
            $subagentsRoot . '/repository-agent.md',
            "---\nname: repository-agent\ndescription: Repository agent.\n---\n\nAgent body.\n",
        ) === false) {
            throw new RuntimeException('Unable to create configured subagent.');
        }

        $configRoot = $this->root . '/.agent-loop';
        if (!mkdir($configRoot, 0o775, true) && !is_dir($configRoot)) {
            throw new RuntimeException('Unable to create configured asset directory.');
        }
        $config = json_encode([
            'package_skills' => false,
            'package_subagents' => false,
            'paths' => [
                'skills_root' => 'custom-skills',
                'subagents_root' => 'custom-subagents',
            ],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        if (file_put_contents($configRoot . '/init.json', $config) === false) {
            throw new RuntimeException('Unable to create configured asset manifest.');
        }
    }

    /**
     * @param list<string> $tokens
     * @return array{
     *     schema_version: int,
     *     host: string|null,
     *     selection: string,
     *     runtime: array<string, mixed>|null,
     *     integration: array<string, mixed>|null,
     *     policy_detail: string|null,
     *     policy_path: string|null,
     *     publication_policy: array{git_push: 'deny'|'host_managed', pr_create: 'deny'|'host_managed', pr_merge: 'deny'|'host_managed'},
     *     publication_reason: string|null,
     *     residual_restrictions: list<array{operation: string, path: non-empty-string, rule: string, proposed_action: 'remove_exact_rule'|'review_manually'}>,
     *     policy_warnings: list<string>,
     *     runtime_boundary: string|null,
     *     next_action_kind: string,
     *     next_action: string|null
     * }
     */
    private function hostStatus(array $tokens = ['--format=json']): array
    {
        $probe = new HostRuntimeProbe($this->binRoot, self::pathExt());
        ob_start();
        try {
            $exit = (new InitHostStatusCommand($this->root, $probe))->run($tokens);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertSame(0, $exit, $output);

        try {
            $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            self::fail('Host status did not return valid JSON: ' . $exception->getMessage() . "\n" . $output);
        }
        self::assertIsArray($decoded);

        /** @var array{schema_version:int,host:string|null,selection:string,runtime:array<string,mixed>|null,integration:array<string,mixed>|null,policy_detail:string|null,policy_path:string|null,publication_policy:array{git_push:'deny'|'host_managed',pr_create:'deny'|'host_managed',pr_merge:'deny'|'host_managed'},publication_reason:string|null,residual_restrictions:list<array{operation:string,path:non-empty-string,rule:string,proposed_action:'remove_exact_rule'|'review_manually'}>,policy_warnings:list<string>,runtime_boundary:string|null,next_action_kind:string,next_action:string|null} $decoded */
        return $decoded;
    }

    /** @return array{exit: int, output: string} */
    private function capture(callable $callback): array
    {
        ob_start();
        try {
            $exit = $callback();
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return ['exit' => $exit, 'output' => $output];
    }

    private function createExecutable(string $name): void
    {
        $path = $this->binRoot . DIRECTORY_SEPARATOR . self::executableFileName($name);
        if (file_put_contents($path, "#!/bin/sh\nexit 0\n") === false) {
            throw new RuntimeException('Unable to create fake host executable: ' . $path);
        }
        if (DIRECTORY_SEPARATOR === '/' && !chmod($path, 0o755)) {
            throw new RuntimeException('Unable to make fake host executable executable: ' . $path);
        }
    }

    private static function executableFileName(string $name): string
    {
        return DIRECTORY_SEPARATOR === '\\' ? $name . '.EXE' : $name;
    }

    private static function pathExt(): ?string
    {
        return DIRECTORY_SEPARATOR === '\\' ? '.EXE' : null;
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
