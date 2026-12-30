<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use voku\AgentLoop\Init\HostCapability;
use voku\AgentLoop\Init\InitSyncManifest;
use voku\AgentLoop\Init\ManagedAssetDriftInspector;
use voku\AgentLoop\Init\ManagedAssetSource;
use voku\AgentLoop\Init\ProjectMigration;

/**
 * @internal
 * @SuppressWarnings("PHPMD.StaticAccess")
 */
final class ManagedAssetPortableProvenanceTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-portable-provenance-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testFirstPartyProjectionPersistsPortableReferenceAndSurvivesPathRelocation(): void
    {
        $sourcePath = dirname(__DIR__) . '/src/Init/ManagedAssetSource.php';
        $targetRoot = $this->root . '/.claude/skills';
        $target = 'managed-source.php';
        mkdir($targetRoot, 0o775, true);
        copy($sourcePath, $targetRoot . '/' . $target);

        $source = ManagedAssetSource::fromPath($this->root, $sourcePath, 'skill:managed-source');
        $manifest = InitSyncManifest::load($targetRoot, 'skills', 'claude');
        $manifest->writeProjections([$target => $source], [HostCapability::SkillProjection]);

        $payload = json_decode(
            (string) file_get_contents($targetRoot . '/' . InitSyncManifest::fileName()),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        self::assertSame(3, $payload['version']);
        self::assertNull($payload['entries'][0]['source_path']);
        self::assertSame('src/Init/ManagedAssetSource.php', $payload['entries'][0]['source_reference']);
        self::assertStringNotContainsString(dirname(__DIR__), json_encode($payload['entries'][0], JSON_THROW_ON_ERROR));

        $reloaded = InitSyncManifest::load($targetRoot, 'skills', 'claude');
        $record = $reloaded->entry($target);
        self::assertNotNull($record);
        self::assertSame(
            realpath($sourcePath),
            ManagedAssetSource::resolvePersistedPath((string) $record['semantic_owner'], $record['source_reference'], $record['source_path']),
        );

        $states = ManagedAssetDriftInspector::inspect($reloaded, $targetRoot, 'claude', [$target]);
        self::assertSame([$target], $states['current']);
        self::assertSame([], $states['stale']);
        self::assertSame([], $states['unverifiable']);
    }

    public function testPackageRootProjectionUsesExplicitPortableRootReference(): void
    {
        $packageRoot = dirname(__DIR__);
        $source = ManagedAssetSource::fromPath($this->root, $packageRoot, 'skill:package-root');

        self::assertSame('voku/agent-loop', $source->owner);
        self::assertSame('.', $source->reference);
        self::assertSame(
            realpath($packageRoot),
            ManagedAssetSource::resolvePersistedPath($source->owner, $source->reference, null),
        );
    }

    public function testPortableReferenceStillDetectsSourceDigestDrift(): void
    {
        $sourcePath = dirname(__DIR__) . '/src/Init/ManagedAssetSource.php';
        $targetRoot = $this->root . '/.claude/skills';
        $target = 'managed-source.php';
        mkdir($targetRoot, 0o775, true);
        copy($sourcePath, $targetRoot . '/' . $target);

        $source = ManagedAssetSource::fromPath($this->root, $sourcePath, 'skill:managed-source');
        $manifest = InitSyncManifest::load($targetRoot, 'skills', 'claude');
        $manifest->writeProjections([$target => $source], [HostCapability::SkillProjection]);

        $manifestPath = $targetRoot . '/' . InitSyncManifest::fileName();
        $payload = json_decode((string) file_get_contents($manifestPath), true, 512, JSON_THROW_ON_ERROR);
        $payload['entries'][0]['source_sha256'] = 'sha256:' . str_repeat('0', 64);
        file_put_contents($manifestPath, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

        $reloaded = InitSyncManifest::load($targetRoot, 'skills', 'claude');
        $states = ManagedAssetDriftInspector::inspect($reloaded, $targetRoot, 'claude', [$target]);

        self::assertSame([], $states['current']);
        self::assertSame([$target], $states['stale']);
    }

    public function testVersionTwoIsRefusedUntilItIsMigratedAndThenKeepsItsRecord(): void
    {
        $sourcePath = dirname(__DIR__) . '/src/Init/ManagedAssetSource.php';
        $targetRoot = $this->root . '/.claude/skills';
        $target = 'managed-source.php';
        mkdir($targetRoot, 0o775, true);
        copy($sourcePath, $targetRoot . '/' . $target);

        $sourceDigest = InitSyncManifest::digestPath($sourcePath);
        $representationDigest = InitSyncManifest::representationDigest($targetRoot, $target);
        self::assertNotNull($sourceDigest);
        self::assertNotNull($representationDigest);

        file_put_contents(
            $targetRoot . '/' . InitSyncManifest::fileName(),
            json_encode([
                'version' => 2,
                'kind' => 'skills',
                'agent' => 'claude',
                'required_capabilities' => ['skill-projection'],
                'entries' => [[
                    'target' => $target,
                    'source_id' => 'voku/agent-loop:skill:managed-source',
                    'semantic_owner' => 'voku/agent-loop',
                    'source_path' => $sourcePath,
                    'source_sha256' => $sourceDigest,
                    'representation_sha256' => $representationDigest,
                    'adopted' => false,
                ]],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        );

        try {
            InitSyncManifest::load($targetRoot, 'skills', 'claude');
            self::fail('A manifest of an earlier version must not be read.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('Run agent-loop setup migrate.', $exception->getMessage());
        }

        self::assertCount(1, (new ProjectMigration($this->root))->apply()->steps);
        self::assertFalse((new ProjectMigration($this->root))->plan()->isNeeded());
        $manifest = InitSyncManifest::load($targetRoot, 'skills', 'claude');
        self::assertSame(['skill-projection'], $manifest->requiredCapabilities());
        self::assertNull($manifest->entry($target)['source_reference'] ?? null);
        self::assertSame([$target], ManagedAssetDriftInspector::inspect($manifest, $targetRoot, 'claude', [$target])['current']);

        $source = ManagedAssetSource::fromPath($this->root, $sourcePath, 'skill:managed-source');
        $manifest->writeProjections([$target => $source], [HostCapability::SkillProjection]);
        $migrated = json_decode(
            (string) file_get_contents($targetRoot . '/' . InitSyncManifest::fileName()),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        self::assertSame(3, $migrated['version']);
        self::assertSame('src/Init/ManagedAssetSource.php', $migrated['entries'][0]['source_reference']);
        self::assertNull($migrated['entries'][0]['source_path']);
    }

    public function testUnsafePortableReferencesFailClosed(): void
    {
        self::assertNull(ManagedAssetSource::resolvePersistedPath('voku/agent-loop', '../src/Init/ManagedAssetSource.php', null));
        self::assertNull(ManagedAssetSource::resolvePersistedPath('voku/agent-loop', '/tmp/ManagedAssetSource.php', null));
        self::assertNull(ManagedAssetSource::resolvePersistedPath('project', 'src/Init/ManagedAssetSource.php', null));
    }

    #[DataProvider('malformedDigestProvider')]
    public function testManagedProjectionRejectsMalformedDigest(string $field, string $invalidDigest): void
    {
        $targetRoot = $this->root . '/.claude/skills';
        self::assertTrue(mkdir($targetRoot, 0o775, true));

        $record = [
            'target' => 'managed-source.php',
            'source_id' => 'voku/agent-loop:skill:managed-source',
            'semantic_owner' => 'voku/agent-loop',
            'source_path' => null,
            'source_reference' => 'src/Init/ManagedAssetSource.php',
            'source_sha256' => 'sha256:' . str_repeat('0', 64),
            'representation_sha256' => 'sha256:' . str_repeat('a', 64),
            'adopted' => false,
        ];
        $record[$field] = $invalidDigest;

        $manifestPath = $targetRoot . '/' . InitSyncManifest::fileName();
        $written = file_put_contents($manifestPath, json_encode([
            'version' => 3,
            'kind' => 'skills',
            'agent' => 'claude',
            'required_capabilities' => ['skill-projection'],
            'entries' => [$record],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        self::assertNotFalse($written);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Sync manifest projection digests must use sha256: identities');
        InitSyncManifest::load($targetRoot, 'skills', 'claude');
    }

    public function testProjectSourceIsRecordedRelativeToTheManifestAndSurvivesARelocatedCheckout(): void
    {
        $project = $this->root . '/checkout';
        $sourcePath = $project . '/resources/skills/demo';
        $targetRoot = $project . '/.claude/skills';
        mkdir($sourcePath, 0o775, true);
        mkdir($targetRoot . '/demo', 0o775, true);
        file_put_contents($sourcePath . '/SKILL.md', "demo\n");
        file_put_contents($targetRoot . '/demo/SKILL.md', "demo\n");

        InitSyncManifest::load($targetRoot, 'skills', 'claude')->writeProjections(
            ['demo' => ManagedAssetSource::fromPath($project, $sourcePath, 'skill:demo')],
            [HostCapability::SkillProjection],
        );

        $payload = json_decode(
            (string) file_get_contents($targetRoot . '/' . InitSyncManifest::fileName()),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        self::assertSame('../../resources/skills/demo', $payload['entries'][0]['source_path']);

        rename($project, $this->root . '/moved');
        $movedTarget = $this->root . '/moved/.claude/skills';
        $manifest = InitSyncManifest::load($movedTarget, 'skills', 'claude');

        self::assertSame(
            realpath($this->root . '/moved/resources/skills/demo'),
            realpath((string) ($manifest->entry('demo')['source_path'] ?? '')),
        );
        self::assertSame(['demo'], ManagedAssetDriftInspector::inspect($manifest, $movedTarget, 'claude', ['demo'])['current']);
    }

    public function testProjectSourceStaysAbsoluteInATargetRootOutsideTheProject(): void
    {
        $sourcePath = $this->root . '/checkout/resources/skills/demo';
        $targetRoot = $this->root . '/home/.claude/skills';
        mkdir($sourcePath, 0o775, true);
        mkdir($targetRoot . '/demo', 0o775, true);
        file_put_contents($sourcePath . '/SKILL.md', "demo\n");
        file_put_contents($targetRoot . '/demo/SKILL.md', "demo\n");

        InitSyncManifest::load($targetRoot, 'skills', 'claude')->writeProjections(
            ['demo' => ManagedAssetSource::fromPath($this->root . '/checkout', $sourcePath, 'skill:demo')],
            [HostCapability::SkillProjection],
        );

        $record = InitSyncManifest::load($targetRoot, 'skills', 'claude')->entry('demo');
        self::assertSame(realpath($sourcePath), $record['source_path'] ?? null);
    }

    /** @return iterable<string, array{string, string}> */
    public static function malformedDigestProvider(): iterable
    {
        foreach (['source_sha256', 'representation_sha256'] as $field) {
            yield $field . ': missing hash' => [$field, 'sha256:'];
            yield $field . ': truncated hash' => [$field, 'sha256:' . str_repeat('f', 63)];
            yield $field . ': non-hex hash' => [$field, 'sha256:' . str_repeat('g', 64)];
            yield $field . ': uppercase hash' => [$field, 'sha256:' . str_repeat('A', 64)];
        }
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            if (!$item instanceof SplFileInfo) {
                continue;
            }
            if ($item->isDir()) {
                rmdir($item->getPathname());

                continue;
            }
            unlink($item->getPathname());
        }
        rmdir($directory);
    }
}
