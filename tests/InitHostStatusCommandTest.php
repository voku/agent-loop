<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use Composer\InstalledVersions;
use JsonException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\Dogfood\ProcessRunner;
use voku\AgentLoop\Init\HostRuntimeProbe;
use Symfony\Component\Process\Process;
use voku\AgentLoop\Init\InitAgent;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\Init\InitHostStatusCommand;
use voku\AgentLoop\Init\InitInstallAssetsCommand;
use voku\AgentLoop\Init\InitSyncGitHooksCommand;
use voku\AgentLoop\Init\InitSyncInstructionsCommand;
use voku\AgentLoop\Init\InitSyncPolicyCommand;
use voku\AgentLoop\Init\RepositorySetupOperation;
use voku\AgentLoop\Init\RepositorySetupService;
use voku\AgentLoop\Tests\Support\InstalledProjectionFixture;

final class InitHostStatusCommandTest extends TestCase
{
    /** The four package roles whose Claude projection carries a tools line since #1951. */
    private const array CLAUDE_READ_ONLY_ROLES = [
        'agent-loop-blindspot-reviewer.md',
        'agent-loop-code-reviewer.md',
        'agent-loop-investigator.md',
        'agent-loop-solution-triager.md',
    ];

    private string $root;

    private string $binRoot;

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        // A host root set in the developer's shell must not move a fixture's target roots out of its directory.
        foreach (InitAgent::canonicalNames() as $agent) {
            foreach (['_SKILLS_DIR', '_AGENTS_DIR'] as $suffix) {
                $this->environment[strtoupper($agent) . $suffix] = getenv(strtoupper($agent) . $suffix);
            }
        }
        $this->environment['CODEX_HOME'] = getenv('CODEX_HOME');
        foreach (array_keys($this->environment) as $name) {
            putenv($name);
        }
        $this->root = sys_get_temp_dir() . '/agent-loop-host-status-' . bin2hex(random_bytes(6));
        $this->binRoot = $this->root . '/bin';
        if (!mkdir($this->binRoot, 0o775, true) && !is_dir($this->binRoot)) {
            throw new RuntimeException('Unable to create host-status fixture root.');
        }
        $this->createExecutable('opencode');
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        $this->removeDirectory($this->root);
    }

    public function testInstallGuidanceNamesTheManagedInstructionChange(): void
    {
        $original = "# Project instructions\nKeep our own guidance.\n";
        file_put_contents($this->root . '/AGENTS.md', $original);
        $status = $this->hostStatus();
        self::assertSame('vendor/bin/agent-loop setup install-assets --agent=opencode', $status['next_action']);
        self::assertSame(['version' => InstalledVersions::getPrettyVersion('voku/agent-loop'), 'link' => null], $status['agent_loop']);
        self::assertIsString($status['next_action_effects']);
        self::assertStringContainsString('AGENTS.md', $status['next_action_effects']);
        self::assertStringContainsString('--dry-run', $status['next_action_effects']);
        self::assertSame($original, file_get_contents($this->root . '/AGENTS.md'));
        $text = $this->capture(fn (): int => (new InitHostStatusCommand($this->root, new HostRuntimeProbe($this->binRoot, self::pathExt())))->run([]));
        self::assertStringContainsString($status['next_action_effects'], $text['output']);
        $dryRun = $this->capture(fn (): int => (new InitInstallAssetsCommand($this->root))->run(['--agent=opencode', '--dry-run']));
        self::assertSame(0, $dryRun['exit'], $dryRun['output']);
        self::assertStringContainsString('AGENTS.md', $dryRun['output']);
        self::assertSame($original, file_get_contents($this->root . '/AGENTS.md'));
        $this->installAssets('opencode');
        $updated = file_get_contents($this->root . '/AGENTS.md');
        self::assertIsString($updated);
        self::assertStringContainsString('Keep our own guidance.', $updated);
        self::assertStringContainsString('agent-loop:project-instructions:begin', $updated);
        self::assertStringNotContainsString('AGENTS.md', (string) $this->hostStatus()['next_action_effects']);
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['claude', '.claude/settings.json'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['cursor', '.cursor/hooks.json', '.cursor/hooks/authority_policy.php'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['codex', '.codex/rules/agent-loop.rules'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['opencode', 'opencode.json'])]
    public function testThePolicyStepSaysWhatItBlocksAndWhere(string $host, string ...$files): void
    {
        $this->installAssets($host);

        $status = $this->hostStatus(['--agent=' . $host, '--format=json']);

        $command = 'vendor/bin/agent-loop setup sync-policy --agent=' . $host;
        self::assertSame($command, $status['next_action']);
        self::assertSame(
            'This writes rules that block the direct commands git push, gh pr create and gh pr merge for this host. They go to '
            . implode(' and the script ', $files) . ($host === 'cursor' ? ', which also refuses other commands with these words, such as git stash push' : '')
            . '. It grants no permission. Tasks also work without it. Inspect the proposed changes with ' . $command . ' --dry-run.',
            $status['next_action_effects'],
        );

        $this->capture(fn (): int => (new InitSyncPolicyCommand($this->root))->run(['--agent=' . $host]));
        foreach ($files as $file) {
            self::assertFileExists($this->root . '/' . $file);
        }
        self::assertNull($this->hostStatus(['--agent=' . $host, '--format=json'])['next_action_effects']);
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
        self::assertSame('vendor/bin/agent-loop setup install-assets --agent=opencode', $initial['next_action']);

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
        self::assertSame('vendor/bin/agent-loop setup sync-policy --agent=opencode', $afterAssets['next_action']);

        $policy = $this->capture(fn (): int => (new InitSyncPolicyCommand($this->root))->run(['--agent=opencode']));
        self::assertSame(0, $policy['exit'], $policy['output']);
        self::assertFileExists($this->root . '/opencode.json');

        $this->commitProject();
        $ready = $this->hostStatus();
        self::assertSame('ready', $ready['integration']['policy'] ?? null);
        self::assertSame('none', $ready['next_action_kind']);
        self::assertNull($ready['next_action']);
        self::assertIsString($ready['runtime_boundary']);
        self::assertStringContainsString('--auto', $ready['runtime_boundary']);
    }

    public function testARecordedPublicationWaiverEndsThePolicyStepWithoutProjectingRules(): void
    {
        $this->writeInitConfig(['host_policy' => ['publication' => 'host_managed', 'reason' => 'Cloud sessions push and merge after green exact-head CI.']]);
        $this->installAssets('opencode');

        $this->commitProject();
        $status = $this->hostStatus();
        self::assertSame('waived', $status['integration']['policy'] ?? null);
        self::assertSame('none', $status['next_action_kind']);
        self::assertNull($status['next_action']);
        self::assertStringContainsString('Cloud sessions push and merge after green exact-head CI.', (string) $status['policy_detail']);
        self::assertStringContainsString('does not project git push', (string) $status['runtime_boundary']);
        self::assertStringNotContainsString('deny because deny remains effective', (string) $status['runtime_boundary']);

        $this->createExecutable('cursor-agent');
        $cursor = $this->hostStatus(['--agent=cursor', '--format=json']);
        self::assertStringContainsString('does not project git push', (string) $cursor['runtime_boundary']);
        self::assertStringContainsString('MCP authority coverage are separate and unclaimed', (string) $cursor['runtime_boundary'], 'Host caveats that do not depend on the rules stay.');

        foreach ([['--agent=opencode'], ['--agent=opencode', '--force']] as $arguments) {
            $sync = $this->capture(fn (): int => (new InitSyncPolicyCommand($this->root))->run($arguments));
            self::assertSame(0, $sync['exit'], $sync['output']);
            self::assertStringContainsString('publication deny rules not projected', $sync['output']);
            self::assertStringContainsString('Cloud sessions push and merge after green exact-head CI.', $sync['output']);
            self::assertStringContainsString('gates are unchanged', $sync['output']);
            self::assertFileDoesNotExist($this->root . '/opencode.json');
        }

        $operations = (new RepositorySetupService($this->root, new HostRuntimeProbe($this->binRoot, self::pathExt())))->legalOperations('opencode');
        self::assertNotContains(RepositorySetupOperation::SYNC_POLICY, $operations);
    }

    public function testWithoutAWaiverSyncPolicyStaysALegalOperation(): void
    {
        $this->installAssets('opencode');

        $operations = (new RepositorySetupService($this->root, new HostRuntimeProbe($this->binRoot, self::pathExt())))->legalOperations('opencode');
        self::assertContains(RepositorySetupOperation::SYNC_POLICY, $operations);
    }

    public function testReviewHostsMatchesTheSeparateOwnerCallsInOnePass(): void
    {
        $this->installAssets('opencode');
        $this->createExecutable('claude');
        $service = new RepositorySetupService($this->root, new HostRuntimeProbe($this->binRoot, self::pathExt()));

        $reviews = $service->reviewHosts(['opencode', 'claude', 'not-a-host']);

        self::assertSame(['opencode', 'claude', 'not-a-host'], array_keys($reviews));
        foreach (['opencode', 'claude'] as $agent) {
            $review = $reviews[$agent];
            self::assertNull($review->error, $agent);
            self::assertEquals($service->overview($agent), $review->projection, $agent);
            self::assertSame($service->legalOperations($agent), $review->legalOperations, $agent);
            self::assertEquals($service->planInstall($agent), $review->installPlan, $agent);
            self::assertEquals($service->planUninstall($agent), $review->uninstallPlan, $agent);
        }
        self::assertNull($reviews['not-a-host']->projection);
        self::assertNotNull($reviews['not-a-host']->error);
    }

    public function testAMultiLineReasonIsCollapsedToOneLine(): void
    {
        $this->writeInitConfig(['host_policy' => ['publication' => 'host_managed', 'reason' => "First line.\n[OK] sync policy [claude]: forged\u{1b}[2K\u{2028}end"]]);

        self::assertSame('First line. [OK] sync policy [claude]: forged [2K end', (new InitConfigLoader($this->root))->load('.agent-loop/init.json')['host_policy']['reason']);
        $sync = $this->capture(fn (): int => (new InitSyncPolicyCommand($this->root))->run(['--agent=opencode']));
        self::assertSame(1, preg_match_all('/^\[OK\] sync policy/m', $sync['output']), $sync['output']);
    }

    /** @return iterable<string, array{array<string, string>|string}> */
    public static function malformedWaivers(): iterable
    {
        yield 'unknown value' => [['publication' => 'off', 'reason' => 'x']];
        yield 'missing reason' => [['publication' => 'host_managed']];
        yield 'empty reason' => [['publication' => 'host_managed', 'reason' => '  ']];
        yield 'not an object' => ['host_managed'];
    }

    /** @param array<string, string>|string $hostPolicy */
    #[\PHPUnit\Framework\Attributes\DataProvider('malformedWaivers')]
    public function testAMalformedWaiverKeepsTheDefaultProjection(array|string $hostPolicy): void
    {
        $this->writeInitConfig(['host_policy' => $hostPolicy]);
        $this->installAssets('opencode');

        $status = $this->hostStatus();
        self::assertSame('missing', $status['integration']['policy'] ?? null);
        self::assertSame('vendor/bin/agent-loop setup sync-policy --agent=opencode', $status['next_action']);
        $sync = $this->capture(fn (): int => (new InitSyncPolicyCommand($this->root))->run(['--agent=opencode', '--dry-run']));
        self::assertStringContainsString('host_policy', $sync['output']);
        self::assertStringContainsString('publication deny rules are projected as usual', $sync['output']);
        $warnings = (new InitConfigLoader($this->root))->load('.agent-loop/init.json')['warnings'];
        self::assertNotEmpty(array_filter($warnings, static fn (string $warning): bool => str_contains($warning, 'host_policy')), implode("\n", $warnings));
    }

    /**
     * An init.json the loader cannot read hides any waiver it meant to record. Sync
     * still projects the default deny rules (fail-closed) but says why (adapted from
     * the superseded codex/gh-1213-publication-progress branch).
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['{invalid'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['"host_managed"'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['[]'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['[{"host_policy":{"publication":"host_managed","reason":"wrapped in a list"}}]'])]
    public function testAnUnreadableInitConfigIsReportedWhileTheDefaultProjectionApplies(string $content): void
    {
        if (!is_dir($this->root . '/.agent-loop') && !mkdir($this->root . '/.agent-loop', 0o775, true)) {
            throw new RuntimeException('Unable to create the init config directory.');
        }
        file_put_contents($this->root . '/.agent-loop/init.json', $content);
        $this->installAssets('opencode');

        $sync = $this->capture(fn (): int => (new InitSyncPolicyCommand($this->root))->run(['--agent=opencode', '--dry-run']));
        self::assertStringContainsString('[WARN] setup config: invalid JSON', $sync['output']);
        self::assertStringNotContainsString('waived by project configuration', $sync['output']);
        self::assertSame('missing', $this->hostStatus()['integration']['policy'] ?? null, 'The default deny projection still applies.');
    }

    public function testAnUnrelatedWarningThatMentionsHostPolicyIsNotReportedAsAnIgnoredWaiver(): void
    {
        $this->writeInitConfig([
            'host_policy' => ['publication' => 'host_managed', 'reason' => 'CI-gated cloud sessions publish.'],
            'recall' => ['document_manifests' => ['../host_policy']],
        ]);
        $this->installAssets('opencode');

        $sync = $this->capture(fn (): int => (new InitSyncPolicyCommand($this->root))->run(['--agent=opencode', '--dry-run']));
        self::assertStringNotContainsString('publication deny rules are projected as usual', $sync['output']);
        self::assertStringContainsString('waived by project configuration', $sync['output']);
    }

    /** @param array<string, mixed> $data */
    private function writeInitConfig(array $data): void
    {
        if (!is_dir($this->root . '/.agent-loop') && !mkdir($this->root . '/.agent-loop', 0o775, true)) {
            throw new RuntimeException('Unable to create the init config directory.');
        }
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode(['version' => 1, ...$data], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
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
        self::assertStringContainsString('setup sync-githooks', $drifted['next_action']);

        // Obeying the canonical action must advance the state, not repeat it.
        $sync = $this->capture(fn (): int => (new InitSyncGitHooksCommand($this->root))->run([]));
        self::assertSame(0, $sync['exit'], $sync['output']);

        $this->commitProject();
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

    public function testGeminiConvergesPortableAssetsWithoutInventingPolicyProjection(): void
    {
        $initial = $this->hostStatus(['--agent=gemini', '--format=json']);
        self::assertSame('gemini', $initial['host']);
        self::assertSame('explicit', $initial['selection']);
        self::assertSame('unsupported', $initial['integration']['policy'] ?? null);
        self::assertSame('command', $initial['next_action_kind']);
        self::assertSame('vendor/bin/agent-loop setup install-assets --agent=gemini', $initial['next_action']);

        $this->installAssets('gemini');

        $this->commitProject();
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
        self::assertSame('vendor/bin/agent-loop setup install-assets --agent=cursor', $initial['next_action']);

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
        self::assertSame('vendor/bin/agent-loop setup sync-policy --agent=cursor', $afterAssets['next_action']);

        $policy = $this->capture(fn (): int => (new InitSyncPolicyCommand($this->root))->run(['--agent=cursor']));
        self::assertSame(0, $policy['exit'], $policy['output']);

        $this->commitProject();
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
        self::assertSame('vendor/bin/agent-loop setup sync-policy --agent=opencode', $afterAssets['next_action']);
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
        self::assertSame('vendor/bin/agent-loop setup install-assets --agent=opencode', $status['next_action']);
    }

    public function testAProjectionOnlyAnOlderAgentLoopRenderedIsOutdatedUntilInstallAssetsRan(): void
    {
        $this->installAssets('claude');
        $agents = $this->root . '/.claude/agents';
        $current = $this->hostStatus(['--agent=claude', '--format=json']);
        self::assertSame('ready', $current['integration']['subagents'] ?? null, 'An unchanged projection is ready.');
        self::assertSame([], $current['outdated']);

        // What an upgrade from 0.21.63 leaves: files and sources as the last install recorded them, no tools line.
        foreach (self::CLAUDE_READ_ONLY_ROLES as $role) {
            InstalledProjectionFixture::withoutClaudeToolsLine($agents, $role);
        }

        $status = $this->hostStatus(['--agent=claude', '--format=json']);
        self::assertSame('missing', $status['integration']['subagents'] ?? null);
        self::assertSame('ready', $status['integration']['skills'] ?? null, 'The skills of the same host are not affected.');
        self::assertSame(array_map(static fn (string $role): string => 'subagents/' . $role, self::CLAUDE_READ_ONLY_ROLES), $status['outdated']);
        self::assertSame('command', $status['next_action_kind']);
        self::assertSame('vendor/bin/agent-loop setup install-assets --agent=claude', $status['next_action']);

        $text = $this->capture(fn (): int => (new InitHostStatusCommand($this->root, new HostRuntimeProbe($this->binRoot, self::pathExt())))->run(['--agent=claude']));
        self::assertStringContainsString("\nOutdated: subagents/agent-loop-blindspot-reviewer.md, subagents/agent-loop-code-reviewer.md, subagents/agent-loop-investigator.md, subagents/agent-loop-solution-triager.md\n", $text['output']);

        // The next action is the command whose dry run lists exactly these updates.
        $dryRun = $this->capture(fn (): int => (new InitInstallAssetsCommand($this->root))->run(['--agent=claude', '--dry-run']));
        self::assertSame(0, $dryRun['exit'], $dryRun['output']);
        self::assertSame(count(self::CLAUDE_READ_ONLY_ROLES), substr_count($dryRun['output'], '[DRY-RUN] sync subagents: update '));
        foreach (self::CLAUDE_READ_ONLY_ROLES as $role) {
            self::assertStringContainsString('[DRY-RUN] sync subagents: update ' . $role . ' -> ', $dryRun['output']);
        }

        $this->installAssets('claude');

        $installed = $this->hostStatus(['--agent=claude', '--format=json']);
        self::assertSame('ready', $installed['integration']['subagents'] ?? null);
        self::assertSame([], $installed['outdated']);
        self::assertNotSame('vendor/bin/agent-loop setup install-assets --agent=claude', $installed['next_action']);
        foreach (self::CLAUDE_READ_ONLY_ROLES as $role) {
            self::assertStringContainsString("\ntools: Read, Grep, Glob, Bash, Skill\n", (string) file_get_contents($agents . '/' . $role));
        }
    }

    public function testASkillOnlyAnOlderAgentLoopRenderedIsOutdatedLikeASubagent(): void
    {
        $this->installAssets('claude');
        $skills = $this->root . '/.claude/skills';
        $installed = (string) file_get_contents($skills . '/agent-loop-discipline/SKILL.md');
        // Stands in for another rendering of the same source: the manifest records this content as installed.
        InstalledProjectionFixture::installedAs($skills, 'agent-loop-discipline', $installed . "\nRendered by an older agent-loop.\n", 'SKILL.md');

        $status = $this->hostStatus(['--agent=claude', '--format=json']);
        self::assertSame('missing', $status['integration']['skills'] ?? null);
        self::assertSame('ready', $status['integration']['subagents'] ?? null);
        self::assertSame(['skills/agent-loop-discipline'], $status['outdated']);
        self::assertSame('vendor/bin/agent-loop setup install-assets --agent=claude', $status['next_action']);

        $this->installAssets('claude');

        $after = $this->hostStatus(['--agent=claude', '--format=json']);
        self::assertSame('ready', $after['integration']['skills'] ?? null);
        self::assertSame([], $after['outdated']);
        self::assertSame($installed, file_get_contents($skills . '/agent-loop-discipline/SKILL.md'));
    }

    public function testALocallyModifiedOrAdoptedFileIsNeverCalledOutdated(): void
    {
        $agents = $this->root . '/.claude/agents';
        self::assertTrue(mkdir($agents, 0o775, true));
        // A file the project wrote itself before the first install: adopted, never replaced.
        self::assertNotFalse(file_put_contents($agents . '/agent-loop-investigator.md', "---\nname: agent-loop-investigator\ndescription: The project's own.\n---\n\nOwn body.\n"));
        $install = $this->capture(fn (): int => (new InitInstallAssetsCommand($this->root))->run(['--agent=claude', '--adopt-existing']));
        self::assertSame(0, $install['exit'], $install['output']);
        $adopted = $this->hostStatus(['--agent=claude', '--format=json']);
        self::assertSame('ready', $adopted['integration']['subagents'] ?? null);
        self::assertSame([], $adopted['outdated'], 'An adopted file differs from the projection and stays project-owned.');

        // A local edit that also removes the tools line: the installed file differs from what the install recorded.
        $role = $agents . '/agent-loop-code-reviewer.md';
        $edited = preg_replace('/^tools: .*\n/m', '', (string) file_get_contents($role)) . "\nLocal note.\n";
        self::assertNotFalse(file_put_contents($role, $edited));

        $status = $this->hostStatus(['--agent=claude', '--format=json']);
        self::assertSame('missing', $status['integration']['subagents'] ?? null);
        self::assertSame([], $status['outdated']);
        self::assertSame('vendor/bin/agent-loop setup install-assets --agent=claude', $status['next_action']);
        self::assertSame($edited, file_get_contents($role), 'Reporting never writes.');
        self::assertStringContainsString("Own body.\n", (string) file_get_contents($agents . '/agent-loop-investigator.md'));
    }

    public function testAnOutdatedClaudeProjectionChangesNothingForAnotherHostOrAnotherAssetKind(): void
    {
        $this->installAssets('opencode');
        $this->installAssets('claude');
        $before = [
            'opencode' => $this->hostStatus(['--agent=opencode', '--format=json']),
            'claude' => $this->hostStatus(['--agent=claude', '--format=json']),
        ];
        self::assertSame('ready', $before['opencode']['integration']['subagents'] ?? null);
        self::assertSame([], $before['opencode']['outdated']);

        foreach (self::CLAUDE_READ_ONLY_ROLES as $role) {
            InstalledProjectionFixture::withoutClaudeToolsLine($this->root . '/.claude/agents', $role);
        }

        self::assertSame($before['opencode'], $this->hostStatus(['--agent=opencode', '--format=json']), 'Another host reports what it reported before.');
        $claude = $this->hostStatus(['--agent=claude', '--format=json']);
        self::assertSame($before['claude']['integration']['skills'] ?? null, $claude['integration']['skills'] ?? null);
        self::assertSame($before['claude']['integration']['instructions'] ?? null, $claude['integration']['instructions'] ?? null);
        self::assertCount(count(self::CLAUDE_READ_ONLY_ROLES), $claude['outdated']);
        foreach ($claude['outdated'] as $entry) {
            self::assertStringStartsWith('subagents/', $entry, 'No skill is outdated.');
        }
    }

    /** @return iterable<string, array{string}> */
    public static function hosts(): iterable
    {
        foreach (InitAgent::canonicalNames() as $agent) {
            yield $agent => [$agent];
        }
    }

    #[DataProvider('hosts')]
    public function testRightAfterAnInstallNoHostReportsAnOutdatedSkillOrSubagent(string $agent): void
    {
        $this->installAssets($agent);

        $status = $this->hostStatus(['--agent=' . $agent, '--format=json']);

        self::assertSame('ready', $status['integration']['skills'] ?? null);
        self::assertSame('ready', $status['integration']['subagents'] ?? null);
        self::assertSame([], $status['outdated']);
        self::assertNotSame('vendor/bin/agent-loop setup install-assets --agent=' . $agent, $status['next_action']);
    }

    public function testStaleManagedRouterReopensInstructionRepairInsteadOfTrustingMarkers(): void
    {
        $this->installAssets('opencode');
        $path = $this->root . '/AGENTS.md';
        $content = file_get_contents($path);
        self::assertIsString($content);
        $stale = str_replace('setup host-status --agent=<host> --format=json', 'setup status', $content);
        self::assertNotSame($content, $stale);
        self::assertNotFalse(file_put_contents($path, $stale));

        $status = $this->hostStatus();

        self::assertSame('missing', $status['integration']['instructions'] ?? null);
        self::assertSame('command', $status['next_action_kind']);
        self::assertSame('vendor/bin/agent-loop setup install-assets --agent=opencode', $status['next_action']);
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

    public function testCorruptManagedSkillManifestIsHostWorkAndAdvertisesNoCommand(): void
    {
        $this->installAssets('opencode');
        $manifest = $this->root . '/.opencode/skills/.agent-loop-manifest.json';
        self::assertFileExists($manifest);
        self::assertNotFalse(file_put_contents($manifest, "{not-json\n"));

        $status = $this->hostStatus();

        self::assertSame('host_work', $status['next_action_kind']);
        self::assertNull($status['integration'], 'What is installed is not known, so nothing is said about it.');
        self::assertStringContainsString('.opencode/skills/.agent-loop-manifest.json is not valid JSON. Repair or delete this file.', (string) $status['next_action']);
        self::assertStringNotContainsString('setup ', (string) $status['next_action'], 'No command repairs it.');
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
        self::assertSame('vendor/bin/agent-loop setup install-assets --agent=opencode --skip-git-config', $initial['next_action']);

        // Obeying the asset action registers nothing with Git.
        $install = $this->capture(fn (): int => (new InitInstallAssetsCommand($this->root))->run(['--agent=opencode', '--skip-git-config']));
        self::assertSame(0, $install['exit'], $install['output']);
        self::assertSame(1, $runner->run(['git', 'config', '--get', 'core.hooksPath'])['exit_code']);
        $policy = $this->capture(fn (): int => (new InitSyncPolicyCommand($this->root))->run(['--agent=opencode']));
        self::assertSame(0, $policy['exit'], $policy['output']);

        // The Git step is then named on its own, with the detected arguments.
        $gitStep = $this->hostStatus();
        self::assertSame('missing', $gitStep['integration']['git_integration'] ?? null);
        self::assertSame('vendor/bin/agent-loop setup sync-githooks --hooks-dir=.githooks', $gitStep['next_action']);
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

    /** host-status ends with a committed setup, because a task is compared with a commit. */
    private function commitProject(): void
    {
        if (!is_file($this->root . '/.agent-loop/init.json')) {
            $this->writeInitConfig([]);
        }
        foreach ([['init', '-q'], ['add', '-A'], ['-c', 'user.name=Test', '-c', 'user.email=test@example.com', 'commit', '-qm', 'Project', '--no-verify']] as $arguments) {
            (new Process(['git', ...$arguments], $this->root))->mustRun();
        }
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
     *     runtime_boundary: string|null,
     *     next_action_kind: string,
     *     next_action: string|null,
     *     next_action_effects: string|null,
     *     agent_loop: array{version: string|null, link: string|null},
     *     outdated: list<string>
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

        /** @var array{schema_version:int,host:string|null,selection:string,runtime:array<string,mixed>|null,integration:array<string,mixed>|null,policy_detail:string|null,policy_path:string|null,runtime_boundary:string|null,next_action_kind:string,next_action:string|null,next_action_effects:string|null,agent_loop:array{version:string|null,link:string|null},outdated:list<string>} $decoded */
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
