<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\Init\HostCapability;
use voku\AgentLoop\Init\HostRuntimeProbe;
use voku\AgentLoop\Init\InitInstallAssetsCommand;
use voku\AgentLoop\Init\InitSyncHooksCommand;
use voku\AgentLoop\Init\InitSyncManifest;
use voku\AgentLoop\Init\InitUninstallAssetsCommand;
use voku\AgentLoop\Init\ManagedAssetOperationKind;
use voku\AgentLoop\Init\ManagedAssetSource;
use voku\AgentLoop\Init\ManagedAssetUninstaller;
use voku\AgentLoop\Init\ManagedTargetOwnership;
use voku\AgentLoop\Init\ProjectMigration;
use voku\AgentLoop\Init\RepositorySetupIntegrationState;
use voku\AgentLoop\Init\RepositorySetupNextActionKind;
use voku\AgentLoop\Init\RepositorySetupProjection;
use voku\AgentLoop\Init\RepositorySetupService;
use voku\AgentLoop\RecallOutputRoot;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentRecallCompiler\CompileRequest;
use voku\AgentRecallCompiler\CompileResult;

/**
 * Two independent projects that share one CODEX_HOME used to delete each other's managed assets as stale, and an
 * uninstall in one removed what the other still used (#1431, #1440). Outside a project the manifest proves where an
 * asset came from, not who uses it: skill writes are refused. Subagents and hooks retain their create-only policy.
 *
 * @internal
 */
final class SharedTargetRootOwnershipTest extends TestCase
{
    private const array TARGET_ROOT_ENV = [
        'CODEX_HOME', 'CODEX_SKILLS_DIR', 'CODEX_AGENTS_DIR', 'CLAUDE_SKILLS_DIR', 'CLAUDE_AGENTS_DIR',
        'OPENCODE_SKILLS_DIR', 'OPENCODE_AGENTS_DIR', 'COPILOT_SKILLS_DIR', 'COPILOT_AGENTS_DIR',
        'GEMINI_SKILLS_DIR', 'GEMINI_AGENTS_DIR', 'ANTIGRAVITY_SKILLS_DIR', 'ANTIGRAVITY_AGENTS_DIR',
        'CURSOR_SKILLS_DIR', 'CURSOR_AGENTS_DIR',
    ];

    private string $base;

    private string $shared;

    private string $alpha;

    private string $beta;

    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/agent-loop-shared-root-' . bin2hex(random_bytes(6));
        $this->shared = $this->base . '/codex-home';
        mkdir($this->shared, 0o775, true);
        foreach (self::TARGET_ROOT_ENV as $name) {
            $this->envBackup[$name] = getenv($name);
            putenv($name);
        }
        putenv('CODEX_HOME=' . $this->shared);
        $this->alpha = $this->project('alpha');
        $this->beta = $this->project('beta');
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        $this->rm($this->base);
    }

    public function testVacantExternalSkillsAreRefusedByCliAndTypedSetup(): void
    {
        foreach ([[], ['--dry-run'], ['--force'], ['--adopt-existing']] as $options) {
            $output = $this->captured(fn (): int => (new InitInstallAssetsCommand($this->alpha))->run(['--agent=codex', ...$options]), 1);
            self::assertStringContainsString('project-local', $output);
            self::assertStringContainsString('CODEX_SKILLS_DIR', $output);
        }
        $this->assertSkillWritesBlocked();
        self::assertDirectoryDoesNotExist($this->shared . '/skills');

        $status = $this->hostStatus($this->alpha);
        self::assertSame(RepositorySetupIntegrationState::MISSING, $status->integration?->skills);
        self::assertSame(RepositorySetupNextActionKind::DECISION_REQUIRED, $status->nextActionKind);
        self::assertStringContainsString('project-local', (string) $status->nextAction);
        self::assertStringNotContainsString('install-assets --agent', (string) $status->nextAction);

        // A projected host is identified by an existing manifest. Keep the skills
        // local for installation, then switch to the unsupported override.
        $this->installWithLocalSkills($this->alpha);
        $this->approvedContract($this->alpha);
        foreach (['enter' => $this->enter($this->alpha), 'quick' => $this->quick($this->alpha)] as $command => $payload) {
            self::assertSame([], $this->warnings($payload, $command . '.host_setup_drift'));
            $decision = $this->warnings($payload, $command . '.host_setup_decision_required');
            self::assertCount(1, $decision, $command);
            self::assertStringContainsString('project-local', $decision[0]['message']);
            self::assertStringNotContainsString('run `', $decision[0]['message']);
        }
    }

    private function installWithLocalSkills(string $project): void
    {
        putenv('CODEX_SKILLS_DIR=' . $project . '/.codex/skills');
        try {
            self::assertSame(0, $this->silently(fn (): int => (new InitInstallAssetsCommand($project))->run(['--agent=codex'])));
        } finally {
            putenv('CODEX_SKILLS_DIR');
        }
    }

    private function assertSkillWritesBlocked(): void
    {
        $before = $this->snapshot($this->shared);
        $output = $this->captured(fn (): int => (new InitInstallAssetsCommand($this->alpha))->run(['--agent=codex', '--no-package-skills', '--extra-skills-root', 'local-skills', '--force']), 1);
        self::assertStringContainsString('project-local', $output);
        $service = new RepositorySetupService($this->alpha);
        $plan = $service->planInstall('codex');
        self::assertSame([], array_filter($plan->operations, static fn ($operation): bool => $operation->kind->value === 'skills'));
        $blocked = array_values(array_filter($plan->blocked, static fn ($operation): bool => $operation->kind->value === 'skills'));
        self::assertCount(1, $blocked);
        self::assertStringContainsString('project-local', (string) $blocked[0]->reason);
        self::assertFalse($service->install($plan, $plan->expectedState->value)->succeeded);
        self::assertSame($before, $this->snapshot($this->shared));
    }

    public function testAnEscapingLinkCannotCreateAnExternalSkillsDirectory(): void
    {
        putenv('CODEX_HOME=' . $this->alpha . '/alias');
        if (!@symlink($this->shared, $this->alpha . '/alias')) {
            self::markTestSkipped('Directory links unavailable.');
        }
        $this->assertSkillWritesBlocked();
        self::assertDirectoryDoesNotExist($this->shared . '/skills');
    }

    public function testLocalDirectoryWithLinkedManifestCannotWriteOutsideTheProject(): void
    {
        putenv('CODEX_SKILLS_DIR=' . $this->alpha . '/local-target');
        mkdir($this->alpha . '/local-target');
        if (!@symlink($this->shared . '/missing', $this->alpha . '/local-target/' . InitSyncManifest::fileName())) {
            self::markTestSkipped('File links unavailable.');
        }
        $this->assertSkillWritesBlocked();
        self::assertFileDoesNotExist($this->shared . '/missing');
    }

    public function testAnUninstallPlanCannotFollowARedirectedSkillsDirectory(): void
    {
        $this->installWithLocalSkills($this->alpha);
        $local = $this->alpha . '/.codex/skills';
        putenv('CODEX_SKILLS_DIR=' . $local);
        $plan = (new RepositorySetupService($this->alpha))->planUninstall('codex');
        self::assertTrue(rename($local, $this->shared . '/skills'));
        if (!@symlink($this->shared . '/skills', $local)) {
            self::markTestSkipped('Directory links unavailable.');
        }
        $before = $this->snapshot($this->shared);
        $blocked = (new ManagedAssetUninstaller($this->alpha))->preflight($plan);
        self::assertNotEmpty(array_filter($blocked, static fn ($operation): bool => $operation->kind->value === 'skills' && str_contains((string) $operation->reason, 'project-local')));
        self::assertSame($before, $this->snapshot($this->shared));
    }

    public function testUninstallAndCodexHookSyncRemoveNothingFromTheSharedRoot(): void
    {
        foreach ([$this->alpha, $this->beta] as $project) {
            $this->installWithLocalSkills($project);
        }
        $this->writeCodexHookBundle($this->alpha . '/resources/hooks/codex');
        self::assertSame(0, $this->silently(fn (): int => (new InitSyncHooksCommand($this->alpha))->run(['--agent=codex'])));
        $hooksManifest = $this->shared . '/' . InitSyncManifest::fileName();
        self::assertNotSame([], $this->manifestTargets($this->shared));

        // A hook another project recorded, which alpha does not ship.
        file_put_contents($this->shared . '/hooks/other-project.php', "<?php\n");
        $manifest = json_decode((string) file_get_contents($hooksManifest), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        $record = $manifest['entries'][0];
        $record['target'] = 'hooks/other-project.php';
        $record['representation_sha256'] = InitSyncManifest::digestPath($this->shared . '/hooks/other-project.php');
        $manifest['entries'][] = $record;
        file_put_contents($hooksManifest, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");

        $plan = (new RepositorySetupService($this->alpha))->planUninstall('codex', true);
        $assetOperations = array_filter($plan->operations, static fn ($operation): bool => $operation->kind->value !== 'instructions');
        self::assertSame([], array_values($assetOperations), 'nothing in CODEX_HOME is planned for removal');
        $blockedEntries = [];
        foreach ($plan->blocked as $operation) {
            self::assertSame(ManagedAssetOperationKind::BLOCKED, $operation->operation);
            if ($operation->kind->value !== 'skills' && str_starts_with($operation->targetPath, $this->shared . '/')) {
                self::assertStringContainsString('is not established', (string) $operation->reason);
                $blockedEntries[] = $operation->entry;
            }
        }
        self::assertNotSame([], $this->manifestTargets($this->shared . '/agents'));
        self::assertContains('hooks/other-project.php', $blockedEntries);

        $before = $this->snapshot($this->shared);
        $this->silently(fn (): int => (new InitUninstallAssetsCommand($this->alpha))->run(['--agent=codex', '--with-hooks', '--yes']));
        self::assertSame(0, $this->silently(fn (): int => (new InitSyncHooksCommand($this->alpha))->run(['--agent=codex'])));
        self::assertSame(0, $this->silently(fn (): int => (new InitSyncHooksCommand($this->alpha))->run(['--agent=codex', '--force'])));
        self::assertSame($before, $this->snapshot($this->shared));
    }

    public function testAManifestOfAnEarlierVersionOutsideTheProjectNeedsAHumanAndStaysUntouched(): void
    {
        mkdir($this->shared . '/skills/alpha-only', 0o775, true);
        file_put_contents($this->shared . '/skills/alpha-only/SKILL.md', "# legacy\n");
        file_put_contents(
            $this->shared . '/skills/' . InitSyncManifest::fileName(),
            json_encode(['version' => 1, 'kind' => 'skills', 'agent' => 'codex', 'entries' => ['alpha-only', 'other-project-skill']], JSON_THROW_ON_ERROR) . "\n",
        );
        $before = $this->snapshot($this->shared);

        foreach ([['--agent=codex'], ['--agent=codex', '--force'], ['--agent=codex', '--adopt-existing']] as $arguments) {
            $output = $this->captured(fn (): int => (new InitInstallAssetsCommand($this->alpha))->run($arguments), 1);
            self::assertStringContainsString('project-local', $output);
        }

        self::assertSame($before, $this->snapshot($this->shared));
        $status = $this->hostStatus($this->alpha);
        self::assertSame(RepositorySetupNextActionKind::HOST_WORK, $status->nextActionKind);
        self::assertStringContainsString('lies outside this project', (string) $status->nextAction);
        $migration = new ProjectMigration($this->alpha);
        self::assertSame([], $migration->plan()->steps);
        try {
            $migration->apply();
            self::fail('A manifest that other projects may use must not be removed.');
        } catch (RuntimeException $exception) {
            self::assertStringStartsWith('Nothing was changed:', $exception->getMessage());
        }
        self::assertSame($before, $this->snapshot($this->shared));
        $setup = (new RepositorySetupService($this->alpha))->projectedHostSetup();
        self::assertCount(1, $setup);
        self::assertFalse($setup[0]['installable'], 'install-assets cannot fix it, so it is not advised');
        self::assertStringContainsString('project-local', (string) $setup[0]['decision']);
    }

    public function testASharedWriteMergesRecordedCapabilitiesInsteadOfReplacing(): void
    {
        mkdir($this->shared . '/skills/alpha-only', 0o775, true);
        file_put_contents($this->shared . '/skills/alpha-only/SKILL.md', $this->skill('alpha-only', '# alpha v1'));
        mkdir($this->shared . '/skills/beta-only', 0o775, true);
        file_put_contents($this->shared . '/skills/beta-only/SKILL.md', $this->skill('beta-only', '# beta v1'));
        InitSyncManifest::load($this->shared . '/skills', 'skills', 'codex')->writeProjections(
            ['alpha-only' => ManagedAssetSource::fromPath($this->alpha, $this->alpha . '/local-skills/alpha-only', 'skill:alpha-only')],
            [HostCapability::PolicyProjection],
        );
        $betaSource = ['beta-only' => ManagedAssetSource::fromPath($this->beta, $this->beta . '/local-skills/beta-only', 'skill:beta-only')];

        $merged = InitSyncManifest::load($this->shared . '/skills', 'skills', 'codex');
        $merged->writeSharedProjections($betaSource, [HostCapability::SkillProjection], [], ['alpha-only']);
        self::assertSame(['policy-projection', 'skill-projection'], InitSyncManifest::load($this->shared . '/skills', 'skills', 'codex')->requiredCapabilities());

        $replaced = InitSyncManifest::load($this->shared . '/skills', 'skills', 'codex');
        $replaced->writeProjections($betaSource, [HostCapability::SkillProjection]);
        self::assertSame(['skill-projection'], InitSyncManifest::load($this->shared . '/skills', 'skills', 'codex')->requiredCapabilities(), 'a project-local write still replaces the list');
    }

    public function testAManifestChangedBetweenLoadAndWriteIsNotOverwritten(): void
    {
        mkdir($this->shared . '/skills/alpha-only', 0o775, true);
        file_put_contents($this->shared . '/skills/alpha-only/SKILL.md', $this->skill('alpha-only', '# alpha v1'));
        $manifest = InitSyncManifest::load($this->shared . '/skills', 'skills', 'codex');
        $concurrent = json_encode(['version' => 3, 'kind' => 'skills', 'agent' => 'codex', 'required_capabilities' => [], 'entries' => []], JSON_THROW_ON_ERROR) . "\n";
        file_put_contents($this->shared . '/skills/' . InitSyncManifest::fileName(), $concurrent);

        try {
            $manifest->writeProjections(
                ['alpha-only' => ManagedAssetSource::fromPath($this->alpha, $this->alpha . '/local-skills/alpha-only', 'skill:alpha-only')],
                [HostCapability::SkillProjection],
            );
            self::fail('A manifest changed since load must not be overwritten.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('changed since it was loaded', $exception->getMessage());
        }
        self::assertSame($concurrent, file_get_contents($this->shared . '/skills/' . InitSyncManifest::fileName()));
    }

    public function testOnlyACanonicalPathInsideTheProjectIsProjectLocal(): void
    {
        $project = $this->alpha;
        mkdir($this->base . '/alpha-other', 0o775, true);
        mkdir($this->base . '/outside', 0o775, true);
        symlink($this->base . '/outside', $project . '/linked-out');
        symlink($project, $this->base . '/alias-in');

        self::assertTrue(ManagedTargetOwnership::of($project, $project . '/.codex/skills')->projectLocal, 'not yet existing, inside');
        self::assertFalse(ManagedTargetOwnership::of($project, $this->base . '/alpha-other/skills')->projectLocal, 'sibling prefix');
        self::assertFalse(ManagedTargetOwnership::of($project, $project . '/linked-out/skills')->projectLocal, 'symlink alias pointing outside');
        self::assertTrue(ManagedTargetOwnership::of($project, $this->base . '/alias-in/.codex/skills')->projectLocal, 'symlink alias pointing inside');
        self::assertFalse(ManagedTargetOwnership::of($project, $project . '/missing/../../outside/skills')->projectLocal, 'unresolvable remainder');
        self::assertFalse(ManagedTargetOwnership::of($project, 'relative/skills')->projectLocal, 'unresolvable relative root');
        self::assertFalse(ManagedTargetOwnership::of($project, $this->shared . '/skills')->projectLocal);
    }

    public function testADriveLetterPathIsAbsoluteOnlyOnWindows(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Covered by testADriveLetterRootInsideTheProjectIsProjectLocalOnWindows.');
        }

        // Elsewhere `C:/p` is a path relative to the working directory, so its ownership is not established.
        self::assertFalse(ManagedTargetOwnership::of('C:/p', 'C:/p/.codex/skills')->projectLocal);
        self::assertFalse(ManagedTargetOwnership::of('C:\\p', 'C:\\p\\.codex\\skills')->projectLocal);
    }

    #[RequiresOperatingSystemFamily('Windows')]
    public function testADriveLetterRootInsideTheProjectIsProjectLocalOnWindows(): void
    {
        $project = str_replace('/', '\\', (string) realpath($this->alpha));
        self::assertMatchesRegularExpression('#\A[A-Za-z]:\\\\#', $project);

        self::assertTrue(ManagedTargetOwnership::of($project, $project . '\\.codex\\skills')->projectLocal, 'backslashes, not yet existing');
        self::assertTrue(ManagedTargetOwnership::of($project, str_replace('\\', '/', $project) . '/.codex/skills')->projectLocal, 'forward slashes');
        self::assertTrue(ManagedTargetOwnership::of(strtolower($project), strtoupper($project) . '\\.codex\\skills')->projectLocal, 'case-insensitive');
        self::assertFalse(ManagedTargetOwnership::of($project, $project . '-other\\skills')->projectLocal, 'sibling prefix');
        self::assertFalse(ManagedTargetOwnership::of($project, $this->shared . '/skills')->projectLocal, 'outside');
    }

    public function testAProjectLocalRootKeepsReplacingAndPruning(): void
    {
        putenv('CODEX_HOME=' . $this->alpha . '/.codex-local');
        $this->silently(fn (): int => (new InitInstallAssetsCommand($this->alpha))->run(['--agent=codex']));
        file_put_contents($this->alpha . '/local-skills/alpha-only/SKILL.md', $this->skill('alpha-only', '# alpha v2'));

        self::assertSame(0, $this->silently(fn (): int => (new InitInstallAssetsCommand($this->alpha))->run(['--agent=codex'])));

        self::assertStringContainsString('# alpha v2', (string) file_get_contents($this->alpha . '/.codex-local/skills/alpha-only/SKILL.md'));
    }

    private function project(string $name): string
    {
        $root = $this->base . '/' . $name;
        mkdir($root . '/local-skills/' . $name . '-only', 0o775, true);
        file_put_contents($root . '/local-skills/' . $name . '-only/SKILL.md', $this->skill($name . '-only', '# ' . $name . ' v1'));
        mkdir($root . '/.agent-loop', 0o775, true);
        file_put_contents($root . '/.agent-loop/init.json', json_encode(['version' => 1, 'extra_skills_roots' => ['local-skills']], JSON_THROW_ON_ERROR));

        return $root;
    }

    private function writeCodexHookBundle(string $root): void
    {
        mkdir($root . '/hooks', 0o775, true);
        $hooks = [];
        foreach (['SessionStart' => 'session_context', 'SubagentStart' => 'subagent_context', 'PreToolUse' => 'pre_tool_use_policy'] as $event => $script) {
            file_put_contents($root . '/hooks/' . $script . '.php', "<?php\n\nreturn;\n");
            $hooks[$event] = [['hooks' => [['type' => 'command', 'command' => 'php $(git rev-parse --show-toplevel)/.codex/hooks/' . $script . '.php']]]];
        }
        file_put_contents($root . '/hooks.json', json_encode(['hooks' => $hooks], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function skill(string $name, string $body): string
    {
        return "---\nname: " . $name . "\ndescription: shared root fixture\n---\n" . $body . "\n";
    }

    /** @return list<string> */
    private function manifestTargets(string $root): array
    {
        $path = $root . '/' . InitSyncManifest::fileName();
        if (!is_file($path)) {
            return [];
        }
        $manifest = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        self::assertIsArray($manifest['entries']);

        $targets = [];
        foreach ($manifest['entries'] as $entry) {
            self::assertIsArray($entry);
            self::assertIsString($entry['target'] ?? null);
            $targets[] = $entry['target'];
        }

        return $targets;
    }

    /** @return array<string, string> relative path => sha256 */
    private function snapshot(string $root): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)) as $item) {
            if ($item instanceof \SplFileInfo && $item->isFile()) {
                $files[substr($item->getPathname(), strlen($root) + 1)] = (string) hash_file('sha256', $item->getPathname());
            }
        }
        ksort($files);

        return $files;
    }

    /** @param callable(): int $command */
    private function silently(callable $command): int
    {
        ob_start();
        try {
            return $command();
        } finally {
            ob_end_clean();
        }
    }

    /** @param callable(): int $command */
    private function captured(callable $command, int $expectedExit = 0): string
    {
        ob_start();
        try {
            $exit = $command();
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertSame($expectedExit, $exit, $output);

        return $output;
    }

    private function hostStatus(string $project): RepositorySetupProjection
    {
        return (new RepositorySetupService($project, new HostRuntimeProbe($project . '/no-bin', '')))->overview('codex');
    }

    private function approvedContract(string $project): void
    {
        (new TaskContractStore($project))->create('ABC-123', 'Keep scope reviewable.', ['src/Foo.php'], [], ['vendor/bin/phpunit'], 'lars');
        $revision = (new TaskContractStore($project))->load('ABC-123')->revision;
        self::assertSame(0, $this->silently(fn (): int => (new WorkflowApproveCommand($project))->run(['ABC-123', '--revision', (string) $revision, '--by', 'lars'])));
    }

    /** @return array<string, mixed> */
    private function enter(string $project): array
    {
        Support\ManualProfileLifecycleFixture::beforeEnter($project, 'ABC-123');

        return $this->frontDoor($project, 'enter', ['ABC-123', '--format=json']);
    }

    /** @return array<string, mixed> */
    private function quick(string $project): array
    {
        mkdir($project . '/src', 0o775, true);
        file_put_contents($project . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($project . '/.gitignore', "/.agent-loop/\n");
        foreach ([['init', '-q'], ['config', 'user.email', 'x@y.test'], ['config', 'user.name', 'X'], ['add', '.'], ['commit', '-qm', 'base']] as $arguments) {
            exec('git -C ' . escapeshellarg($project) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $gitOutput, $gitExit);
            self::assertSame(0, $gitExit, implode("\n", $gitOutput));
        }

        return $this->frontDoor($project, 'quick', ['ABC-124', 'Edit Foo', '--file=src/Foo.php', '--actor=lars', '--format=json']);
    }

    /**
     * @param list<string> $arguments
     * @return array<string, mixed>
     */
    private function frontDoor(string $project, string $command, array $arguments): array
    {
        $taskId = $arguments[0];
        $compiler = function (CompileRequest $request) use ($project, $taskId): CompileResult {
            $directory = RecallOutputRoot::resolve($project) . '/' . $taskId;
            if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
                throw new RuntimeException('Unable to create Recall fixture directory.');
            }
            file_put_contents($directory . '/meta.json', json_encode([
                'schema_version' => '1.0',
                'task_id' => $taskId,
                'compilation_id' => $taskId . '-001',
                'bundle_sha256' => str_repeat('a', 64),
                'selected_guidance' => [],
                'selected_constraints' => [],
                'output_hashes' => [],
            ], JSON_THROW_ON_ERROR));

            return new CompileResult($request->outputDirectory, $taskId . '-001', str_repeat('a', 64));
        };

        $output = $this->captured(fn (): int => (new HostFrontDoorCommand($project, recallCompiler: $compiler))->run($command, $arguments));
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        /** @var array<string, mixed> $payload */

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<array{code: string, owner: string, message: string}>
     */
    private function warnings(array $payload, string $code): array
    {
        $warnings = is_array($payload['warnings'] ?? null) ? $payload['warnings'] : [];

        /** @var list<array{code: string, owner: string, message: string}> */
        return array_values(array_filter($warnings, static fn (mixed $warning): bool => is_array($warning) && ($warning['code'] ?? null) === $code));
    }

    private function rm(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->rm($path . '/' . $entry);
            }
        }
        rmdir($path);
    }
}
