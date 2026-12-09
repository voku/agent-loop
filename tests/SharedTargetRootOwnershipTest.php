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
use voku\AgentLoop\Init\InitSyncSkillsCommand;
use voku\AgentLoop\Init\InitSyncSubagentsCommand;
use voku\AgentLoop\Init\InitUninstallAssetsCommand;
use voku\AgentLoop\Init\ManagedAssetOperationKind;
use voku\AgentLoop\Init\ManagedAssetSource;
use voku\AgentLoop\Init\ManagedTargetOwnership;
use voku\AgentLoop\Init\RepositorySetupNextActionKind;
use voku\AgentLoop\Init\RepositorySetupIntegrationState;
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
 * asset came from, not who uses it: only vacant targets are installed, identical ones are left alone, and nothing is
 * replaced or removed.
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

    public function testTwoProjectsSharingOneCodexHomeKeepEachOthersEntries(): void
    {
        self::assertSame(0, $this->silently(fn (): int => (new InitInstallAssetsCommand($this->alpha))->run(['--agent=codex'])));
        self::assertSame(0, $this->silently(fn (): int => (new InitInstallAssetsCommand($this->beta))->run(['--agent=codex'])));
        self::assertSame(0, $this->silently(fn (): int => (new InitInstallAssetsCommand($this->alpha))->run(['--agent=codex'])));

        self::assertSame("# alpha v1\n", $this->skillBody('alpha-only'));
        self::assertSame("# beta v1\n", $this->skillBody('beta-only'));
        $managed = $this->manifestTargets($this->shared . '/skills');
        self::assertContains('alpha-only', $managed);
        self::assertContains('beta-only', $managed);
        self::assertContains('agent-loop-discipline', $managed);
        self::assertNotSame([], $this->manifestTargets($this->shared . '/agents'));

        $before = $this->snapshot($this->shared);
        foreach ([$this->alpha, $this->beta] as $project) {
            self::assertSame(0, $this->silently(fn (): int => (new InitInstallAssetsCommand($project))->run(['--agent=codex'])));
            self::assertSame(0, $this->silently(fn (): int => (new InitSyncSkillsCommand($project))->run(['--agent=codex', '--skills-root', 'local-skills'])));
            self::assertSame(0, $this->silently(fn (): int => (new InitSyncSubagentsCommand($project))->run(['--agent=codex'])));
        }
        self::assertSame($before, $this->snapshot($this->shared), 'A second run changes no file and no manifest byte.');
    }

    public function testRecordedButUndesiredEntriesDoNotAskForAnotherInstall(): void
    {
        $this->silently(fn (): int => (new InitInstallAssetsCommand($this->alpha))->run(['--agent=codex']));
        $this->silently(fn (): int => (new InitInstallAssetsCommand($this->beta))->run(['--agent=codex']));

        $status = $this->hostStatus($this->beta);
        self::assertNotNull($status->integration);
        self::assertSame(RepositorySetupIntegrationState::READY, $status->integration->skills, 'alpha-only is an extra, not drift');
        self::assertSame(RepositorySetupIntegrationState::READY, $status->integration->subagents);
        self::assertStringNotContainsString('install-assets', (string) $status->nextAction);
        self::assertSame([], (new RepositorySetupService($this->beta))->projectedHostSetup());
    }

    public function testAnotherVersionOfADesiredEntryIsKeptAndNamedAsAHumanDecision(): void
    {
        $this->silently(fn (): int => (new InitInstallAssetsCommand($this->alpha))->run(['--agent=codex']));
        self::assertSame(RepositorySetupIntegrationState::READY, $this->hostStatus($this->alpha)->integration?->skills, 'identical projection is ready');

        // Same provenance, another version: the project source moved on while the shared root holds the old one.
        file_put_contents($this->alpha . '/local-skills/alpha-only/SKILL.md', $this->skill('alpha-only', '# alpha v2'));
        $before = $this->snapshot($this->shared);

        $dryRun = $this->captured(fn (): int => (new InitInstallAssetsCommand($this->alpha))->run(['--agent=codex', '--dry-run']));
        $real = $this->captured(fn (): int => (new InitInstallAssetsCommand($this->alpha))->run(['--agent=codex']));
        $forced = $this->captured(fn (): int => (new InitInstallAssetsCommand($this->alpha))->run(['--agent=codex', '--force']));

        self::assertSame($before, $this->snapshot($this->shared));
        self::assertSame("# alpha v1\n", $this->skillBody('alpha-only'));
        foreach ([$dryRun, $real, $forced] as $output) {
            self::assertStringContainsString('[BLOCKED] sync skills: ' . $this->shared . '/skills/alpha-only differs from what this project would project', $output);
        }
        self::assertSame($this->decisionLines($dryRun), $this->decisionLines($real), 'dry-run and real run decide alike');

        $status = $this->hostStatus($this->alpha);
        self::assertSame(RepositorySetupIntegrationState::MISSING, $status->integration?->skills);
        self::assertSame(RepositorySetupNextActionKind::DECISION_REQUIRED, $status->nextActionKind);
        self::assertStringContainsString('skills/alpha-only in ' . $this->shared . '/skills differ', (string) $status->nextAction);
        self::assertStringNotContainsString('install-assets --agent', (string) $status->nextAction);

        $this->approvedContract($this->alpha);
        foreach (['enter' => $this->enter($this->alpha), 'quick' => $this->quick($this->alpha)] as $command => $payload) {
            self::assertSame([], $this->warnings($payload, $command . '.host_setup_drift'));
            $decision = $this->warnings($payload, $command . '.host_setup_decision_required');
            self::assertCount(1, $decision, $command);
            self::assertStringContainsString('skills/alpha-only', $decision[0]['message']);
            self::assertStringNotContainsString('run `', $decision[0]['message']);
        }
    }

    public function testTheTypedInstallPlanReplacesNothingOutsideTheProject(): void
    {
        $this->silently(fn (): int => (new InitInstallAssetsCommand($this->alpha))->run(['--agent=codex']));
        file_put_contents($this->alpha . '/local-skills/alpha-only/SKILL.md', $this->skill('alpha-only', '# alpha v2'));
        $before = $this->snapshot($this->shared);

        $service = new RepositorySetupService($this->alpha);
        $plan = $service->planInstall('codex');
        $shared = $this->shared;

        self::assertSame([], array_values(array_filter(
            $plan->operations,
            static fn ($operation): bool => $operation->operation === ManagedAssetOperationKind::UPDATE
                && str_starts_with($operation->targetPath, $shared),
        )), 'identical entries are no-ops, a differing one is not an update');
        $blocked = array_values(array_filter($plan->blocked, static fn ($operation): bool => $operation->entry === 'alpha-only'));
        self::assertCount(1, $blocked);
        self::assertStringContainsString('Not replaced: ownership of ' . $this->shared . '/skills is not established', (string) $blocked[0]->reason);

        self::assertFalse($service->install($plan, $plan->expectedState->value)->succeeded);
        self::assertSame($before, $this->snapshot($this->shared));
        self::assertSame("# alpha v1\n", $this->skillBody('alpha-only'));
    }

    public function testTheTypedInstallRecordsOnlyWhatItAppliedOutsideTheProject(): void
    {
        $this->silently(fn (): int => (new InitInstallAssetsCommand($this->alpha))->run(['--agent=codex']));

        // Another project recorded an identical alpha-only from its own source: the typed install keeps that entry as
        // a no-op and must not re-record it under this project's source.
        mkdir($this->beta . '/local-skills/alpha-only', 0o775, true);
        copy($this->alpha . '/local-skills/alpha-only/SKILL.md', $this->beta . '/local-skills/alpha-only/SKILL.md');
        $manifestPath = $this->shared . '/skills/' . InitSyncManifest::fileName();
        $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        self::assertIsArray($manifest['entries']);
        $found = false;
        foreach ($manifest['entries'] as $index => $entry) {
            self::assertIsArray($entry);
            if (($entry['target'] ?? null) === 'alpha-only') {
                self::assertIsString($entry['source_path'] ?? null);
                $manifest['entries'][$index]['source_path'] = str_replace($this->alpha, $this->beta, $entry['source_path']);
                $found = true;
            }
        }
        self::assertTrue($found);
        file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        $foreignRecord = $this->manifestRecord($this->shared . '/skills', 'alpha-only');

        mkdir($this->alpha . '/local-skills/alpha-two', 0o775, true);
        file_put_contents($this->alpha . '/local-skills/alpha-two/SKILL.md', $this->skill('alpha-two', '# alpha two'));

        $service = new RepositorySetupService($this->alpha);
        $plan = $service->planInstall('codex');
        self::assertSame([], $plan->blocked);
        $result = $service->install($plan, $plan->expectedState->value);

        self::assertTrue($result->succeeded);
        self::assertSame("# alpha two\n", $this->skillBody('alpha-two'));
        self::assertContains('alpha-two', $this->manifestTargets($this->shared . '/skills'));
        self::assertSame($foreignRecord, $this->manifestRecord($this->shared . '/skills', 'alpha-only'), 'the kept entry stays recorded exactly as before');

        $before = $this->snapshot($this->shared);
        $again = $service->planInstall('codex');
        self::assertTrue($service->install($again, $again->expectedState->value)->succeeded);
        self::assertSame($before, $this->snapshot($this->shared), 'a second typed install changes no file and no manifest byte');
    }

    /** #1440 slice 2: another project's record in the shared root is left alone, not a blocker of this install. */
    public function testTheTypedInstallIsNotBlockedByAnotherProjectsRecords(): void
    {
        $this->silently(fn (): int => (new InitInstallAssetsCommand($this->alpha))->run(['--agent=codex']));
        mkdir($this->beta . '/local-skills/beta-two', 0o775, true);
        file_put_contents($this->beta . '/local-skills/beta-two/SKILL.md', $this->skill('beta-two', '# beta two'));
        $alphaRecord = $this->manifestRecord($this->shared . '/skills', 'alpha-only');

        $service = new RepositorySetupService($this->beta);
        $plan = $service->planInstall('codex');

        self::assertSame([], array_values(array_filter($plan->blocked, static fn ($operation): bool => $operation->entry === 'alpha-only')), 'alpha-only is another project\'s entry, not stale for beta');
        self::assertTrue($service->install($plan, $plan->expectedState->value)->succeeded);
        self::assertSame("# beta two\n", $this->skillBody('beta-two'));
        self::assertSame("# alpha v1\n", $this->skillBody('alpha-only'));
        self::assertSame($alphaRecord, $this->manifestRecord($this->shared . '/skills', 'alpha-only'), 'the other project\'s record stays exactly as it was');
    }

    /** #1440 slice 2: an entry that already holds this project's projection is a no-op, even against another digest. */
    public function testAnIdenticalTargetWithAnotherRecordedDigestIsNotBlockedAsLocallyModified(): void
    {
        $this->silently(fn (): int => (new InitInstallAssetsCommand($this->alpha))->run(['--agent=codex']));
        // The shared entry and the project source both moved to v2 outside agent-loop; the record still holds v1.
        file_put_contents($this->alpha . '/local-skills/alpha-only/SKILL.md', $this->skill('alpha-only', '# alpha v2'));
        file_put_contents($this->shared . '/skills/alpha-only/SKILL.md', $this->skill('alpha-only', '# alpha v2'));
        $before = $this->snapshot($this->shared);

        $service = new RepositorySetupService($this->alpha);
        $plan = $service->planInstall('codex');

        self::assertSame([], array_values(array_filter($plan->blocked, static fn ($operation): bool => $operation->entry === 'alpha-only')));
        self::assertSame([], array_values(array_filter($plan->operations, static fn ($operation): bool => $operation->entry === 'alpha-only')), 'identical bytes need no write');
        self::assertTrue($service->install($plan, $plan->expectedState->value)->succeeded);
        self::assertSame($before, $this->snapshot($this->shared));
    }

    public function testUninstallAndCodexHookSyncRemoveNothingFromTheSharedRoot(): void
    {
        $this->silently(fn (): int => (new InitInstallAssetsCommand($this->alpha))->run(['--agent=codex']));
        $this->silently(fn (): int => (new InitInstallAssetsCommand($this->beta))->run(['--agent=codex']));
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
            if (str_starts_with($operation->targetPath, $this->shared . '/')) {
                self::assertStringContainsString('is not established', (string) $operation->reason);
                $blockedEntries[] = $operation->entry;
            }
        }
        self::assertContains('beta-only', $blockedEntries);
        self::assertContains('hooks/other-project.php', $blockedEntries);

        $before = $this->snapshot($this->shared);
        $this->silently(fn (): int => (new InitUninstallAssetsCommand($this->alpha))->run(['--agent=codex', '--with-hooks', '--yes']));
        self::assertSame(0, $this->silently(fn (): int => (new InitSyncHooksCommand($this->alpha))->run(['--agent=codex'])));
        self::assertSame(0, $this->silently(fn (): int => (new InitSyncHooksCommand($this->alpha))->run(['--agent=codex', '--force'])));
        self::assertSame($before, $this->snapshot($this->shared));
    }

    public function testForceAndAdoptGrantNoReplaceOrRemoveOutsideTheProject(): void
    {
        mkdir($this->shared . '/skills/alpha-only', 0o775, true);
        file_put_contents($this->shared . '/skills/alpha-only/SKILL.md', "# copied by hand\n");

        self::assertNotSame(0, $this->silently(fn (): int => (new InitInstallAssetsCommand($this->alpha))->run(['--agent=codex'])), 'plain install still stops at an unmanaged target');
        self::assertSame(0, $this->silently(fn (): int => (new InitInstallAssetsCommand($this->alpha))->run(['--agent=codex', '--force'])));
        self::assertSame("# copied by hand\n", (string) file_get_contents($this->shared . '/skills/alpha-only/SKILL.md'));
        self::assertNotContains('alpha-only', $this->manifestTargets($this->shared . '/skills'), '--force neither overwrites nor claims it');

        self::assertSame(0, $this->silently(fn (): int => (new InitInstallAssetsCommand($this->alpha))->run(['--agent=codex', '--adopt-existing'])));
        self::assertSame("# copied by hand\n", (string) file_get_contents($this->shared . '/skills/alpha-only/SKILL.md'));
        self::assertContains('alpha-only', $this->manifestTargets($this->shared . '/skills'));

        $before = $this->snapshot($this->shared);
        self::assertSame(0, $this->silently(fn (): int => (new InitInstallAssetsCommand($this->alpha))->run(['--agent=codex'])));
        self::assertSame(0, $this->silently(fn (): int => (new InitInstallAssetsCommand($this->alpha))->run(['--agent=codex', '--force'])));
        self::assertSame($before, $this->snapshot($this->shared), 'adopting granted no later replace');
    }

    public function testALegacyManifestOutsideTheProjectFailsClosedUntouched(): void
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
            self::assertStringContainsString('carries no drift evidence', $output);
        }

        self::assertSame($before, $this->snapshot($this->shared));
        $status = $this->hostStatus($this->alpha);
        self::assertSame(RepositorySetupIntegrationState::MISSING, $status->integration?->skills);
        self::assertSame(RepositorySetupNextActionKind::DECISION_REQUIRED, $status->nextActionKind, 'install-assets would stop there again');
        self::assertStringContainsString('carries no drift evidence', (string) $status->nextAction);
        $setup = (new RepositorySetupService($this->alpha))->projectedHostSetup();
        self::assertCount(1, $setup);
        self::assertFalse($setup[0]['installable'], 'install-assets cannot fix it, so it is not advised');
        self::assertStringContainsString('carries no drift evidence', (string) $setup[0]['decision']);
    }

    /** #1440: another project's recorded requirement survives this project's write into the shared root. */
    public function testTheTypedInstallKeepsAnotherProjectsRequiredCapabilities(): void
    {
        $this->silently(fn (): int => (new InitInstallAssetsCommand($this->alpha))->run(['--agent=codex']));
        $manifestPath = $this->shared . '/skills/' . InitSyncManifest::fileName();
        $manifest = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        $manifest['required_capabilities'] = [HostCapability::PolicyProjection->value, HostCapability::SkillProjection->value];
        file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        mkdir($this->beta . '/local-skills/beta-two', 0o775, true);
        file_put_contents($this->beta . '/local-skills/beta-two/SKILL.md', $this->skill('beta-two', '# beta two'));

        $service = new RepositorySetupService($this->beta);
        $plan = $service->planInstall('codex');
        self::assertTrue($service->install($plan, $plan->expectedState->value)->succeeded);

        self::assertContains('beta-two', $this->manifestTargets($this->shared . '/skills'));
        self::assertSame(
            [HostCapability::PolicyProjection->value, HostCapability::SkillProjection->value],
            InitSyncManifest::load($this->shared . '/skills', 'skills', 'codex')->requiredCapabilities(),
        );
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

    private function skillBody(string $name): string
    {
        $content = (string) file_get_contents($this->shared . '/skills/' . $name . '/SKILL.md');

        return substr($content, (int) strrpos($content, "---\n") + 4);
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

    /** @return array<mixed> */
    private function manifestRecord(string $root, string $target): array
    {
        $manifest = json_decode((string) file_get_contents($root . '/' . InitSyncManifest::fileName()), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        self::assertIsArray($manifest['entries']);
        foreach ($manifest['entries'] as $entry) {
            if (is_array($entry) && ($entry['target'] ?? null) === $target) {
                return $entry;
            }
        }
        self::fail('No manifest record for ' . $target);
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

    /** @return list<string> the per-entry decisions, without the mode prefix */
    private function decisionLines(string $output): array
    {
        $lines = [];
        foreach (explode("\n", $output) as $line) {
            if (preg_match('/^\[(BLOCKED|KEEP)\] /', $line) === 1) {
                $lines[] = $line;
            } elseif (preg_match('/^\[DRY-RUN\] sync (skills|subagents): install (\S+) -> /', $line, $match) === 1) {
                $lines[] = 'install ' . $match[1] . ' ' . $match[2];
            } elseif (preg_match('/^\[OK\] sync (skills|subagents): installed (\S+) -> /', $line, $match) === 1) {
                $lines[] = 'install ' . $match[1] . ' ' . $match[2];
            }
        }

        return $lines;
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
