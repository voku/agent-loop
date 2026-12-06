<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Execution\ReviewerCatalog;
use voku\AgentLoop\Init\AgentAssetSourcePaths;
use voku\AgentLoop\Init\FirstPartyPackageCatalog;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\Init\InitDoctorCommand;
use voku\AgentLoop\Init\InitInstallAssetsCommand;
use voku\AgentLoop\Init\InitStatusCommand;
use voku\AgentLoop\Init\InitWizardCommand;
use voku\AgentLoop\Init\ManagedSkillSourceResolver;
use voku\AgentLoop\ProjectLayout;

/**
 * @internal
 */
final class AgentSkillsFirstPartyExportTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-agent-skills-export-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);
        file_put_contents($this->root . '/composer.json', '{"name":"example/consumer"}' . "\n");
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testEveryAllowlistedSkillExistsInTheInstalledPackage(): void
    {
        $packageRoot = $this->agentSkillsRoot();

        foreach (FirstPartyPackageCatalog::AGENT_SKILLS_EXPORTS as $id) {
            self::assertFileExists($packageRoot . '/skills/' . $id . '/SKILL.md', $id);
        }
    }

    public function testEverySelectableReviewerSkillShipsWithLoopOrAsADefaultAgentSkillsExport(): void
    {
        $packageRoot = $this->agentSkillsRoot();
        foreach (ReviewerCatalog::availableIds() as $id) {
            $skill = ReviewerCatalog::skill($id);
            if ($skill === null) {
                continue;
            }
            if (is_file(dirname(__DIR__) . '/resources/skills/' . $skill . '/SKILL.md')) {
                continue;
            }
            self::assertContains($skill, FirstPartyPackageCatalog::AGENT_SKILLS_EXPORTS, $id);
            self::assertFileExists($packageRoot . '/skills/' . $skill . '/SKILL.md', $id);
        }
        self::assertSame('simulated-user-testing', ReviewerCatalog::skill('simulated-user'));
    }

    public function testConsumerExportsExactlyTheAllowlistWithAgentSkillsOwner(): void
    {
        $exported = array_filter(
            FirstPartyPackageCatalog::exportableSkills($this->root),
            static fn (array $metadata): bool => $metadata['owner'] === 'voku/agent-skills',
        );

        $expected = FirstPartyPackageCatalog::AGENT_SKILLS_EXPORTS;
        sort($expected);
        self::assertSame($expected, array_keys($exported));
        self::assertArrayNotHasKey('linux-strace', $exported);
        self::assertArrayNotHasKey('php-static-analysis', $exported);
    }

    public function testLoopResourcesReferenceOnlyAllowlistedAgentSkills(): void
    {
        $catalog = [];
        foreach (scandir($this->agentSkillsRoot() . '/skills') ?: [] as $entry) {
            if (is_file($this->agentSkillsRoot() . '/skills/' . $entry . '/SKILL.md')) {
                $catalog[] = $entry;
            }
        }
        self::assertContains('developer-communication', $catalog);

        $resources = '';
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator(dirname(__DIR__) . '/resources', RecursiveDirectoryIterator::SKIP_DOTS),
        );
        foreach ($iterator as $file) {
            if ($file->isFile() && in_array($file->getExtension(), ['md', 'json', 'php', 'toml', 'yaml', 'yml'], true)) {
                $resources .= (string) file_get_contents($file->getPathname()) . "\n";
            }
        }

        $referenced = [];
        foreach ($catalog as $id) {
            if (preg_match('/(?<![\w-])' . preg_quote($id, '/') . '(?![\w-])/', $resources) === 1) {
                $referenced[] = $id;
            }
        }
        if (str_contains($resources, 'code-review-*')) {
            foreach ($catalog as $id) {
                if (str_starts_with($id, 'code-review-')) {
                    $referenced[] = $id;
                }
            }
        }

        $referenced = array_values(array_unique($referenced));
        sort($referenced);
        self::assertNotSame([], $referenced);
        self::assertSame(
            [],
            array_values(array_diff($referenced, FirstPartyPackageCatalog::AGENT_SKILLS_EXPORTS)),
            'Loop resources reference agent-skills skills that install-assets does not project.',
        );
    }

    public function testExtraRootAtTheInstalledPackageResolvesWithoutDuplicateSource(): void
    {
        $sources = (new ManagedSkillSourceResolver($this->root))->resolve(
            AgentAssetSourcePaths::fromSources($this->root),
            true,
            [$this->agentSkillsRoot() . '/skills'],
        );

        self::assertSame('voku/agent-skills', $sources['developer-communication']->owner);
        self::assertSame('voku/agent-skills', $sources['linux-strace']->owner);
    }

    public function testDifferentPathForAnAllowlistedSkillStaysFailClosed(): void
    {
        mkdir($this->root . '/team-skills/developer-communication', 0o775, true);
        file_put_contents($this->root . '/team-skills/developer-communication/SKILL.md', "# Local copy\n");

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Multiple skill sources own the same entry: developer-communication');

        (new ManagedSkillSourceResolver($this->root))->resolve(
            AgentAssetSourcePaths::fromSources($this->root),
            true,
            [$this->root . '/team-skills'],
        );
    }

    public function testOptionalSkillsAreTheInstalledCatalogMinusTheDefaultExports(): void
    {
        $catalog = [];
        foreach (scandir($this->agentSkillsRoot() . '/skills') ?: [] as $entry) {
            if (is_file($this->agentSkillsRoot() . '/skills/' . $entry . '/SKILL.md')) {
                $catalog[] = $entry;
            }
        }

        $optional = FirstPartyPackageCatalog::optionalAgentSkills($this->root);

        self::assertContains('linux-strace', $optional);
        self::assertSame([], array_values(array_intersect($optional, FirstPartyPackageCatalog::AGENT_SKILLS_EXPORTS)));
        $expected = array_values(array_diff($catalog, FirstPartyPackageCatalog::AGENT_SKILLS_EXPORTS));
        sort($expected);
        self::assertSame($expected, $optional, 'Read from the installed package, not from a list in Loop.');
    }

    public function testWizardOffersOptionalSkillsAndProposesAManualReviewFragment(): void
    {
        $wizard = new InitWizardCommand($this->root);

        $question = array_column($wizard->inspect()['questions'], null, 'id')['agent_skills.optional'];
        self::assertSame(FirstPartyPackageCatalog::optionalAgentSkills($this->root), $question['options']);
        self::assertFalse($question['required']);
        self::assertSame([], $question['default'], 'Opt-in.');
        self::assertNull($question['current']);

        $result = $wizard->inspect(['agent_skills.optional' => ['linux-strace']]);
        $change = array_column($result['changes'], null, 'id')['agent_skills.optional'];
        self::assertSame(['status' => 'manual_review', 'fragment' => ['agent_skills' => ['linux-strace']]], $change['apply']);
        self::assertTrue($change['requires_confirmation']);
        $next = array_column($result['next_actions'], null, 'id')['agent_skills.optional'];
        self::assertSame('vendor/bin/agent-loop setup install-assets --agent=<agent>', $next['then']);
        self::assertTrue($next['requires_confirmation']);
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop', 'The wizard writes nothing.');

        $skipped = $wizard->inspect(['agent_skills.optional' => ['action' => 'skip']]);
        self::assertNotContains('agent_skills.optional', array_column($skipped['changes'], 'id'));

        $this->expectException(InvalidArgumentException::class);
        $wizard->inspect(['agent_skills.optional' => ['developer-communication']]);
    }

    public function testConfiguredAgentSkillsAreProjectedAndInvalidEntriesWarn(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'version' => 1,
            'agent_skills' => ['linux-strace', 'developer-communication', 'no-such-skill', 42],
        ], JSON_THROW_ON_ERROR));

        $config = (new InitConfigLoader($this->root))->load('.agent-loop/init.json');

        self::assertSame(['linux-strace'], $config['agent_skills']);
        $ignored = implode("\n", $config['agent_skills_ignored']);
        self::assertStringContainsString('agent_skills entry developer-communication is installed by default', $ignored);
        self::assertStringContainsString('agent_skills entry no-such-skill is not a skill in the installed voku/agent-skills package', $ignored);
        self::assertSame(['[WARN] setup config: agent_skills must contain only non-empty strings'], $config['warnings'], 'Only the shape error is a config warning.');

        $sources = (new ManagedSkillSourceResolver($this->root))->resolve(AgentAssetSourcePaths::fromConfig($this->root, $config));
        self::assertSame('voku/agent-skills', $sources['linux-strace']->owner);
        self::assertSame('voku/agent-skills', $sources['developer-communication']->owner);
        self::assertArrayNotHasKey('php-static-analysis', $sources);

        $alternate = $this->root . '/team-config.json';
        file_put_contents($alternate, json_encode(['version' => 1, 'agent_skills' => ['php-static-analysis']], JSON_THROW_ON_ERROR));
        $alternateConfig = (new InitConfigLoader($this->root))->load($alternate);
        $alternateSources = (new ManagedSkillSourceResolver($this->root))->resolve(AgentAssetSourcePaths::fromConfig($this->root, $alternateConfig));
        self::assertArrayHasKey('php-static-analysis', $alternateSources, 'A --config=PATH file selects too.');
        self::assertArrayNotHasKey('linux-strace', $alternateSources);
    }

    public function testInstallDependentAgentSkillsEntriesDoNotBlockAGovernedRun(): void
    {
        // A later Loop release may add a selected id to the default exports, and an agent-skills release may
        // drop one; neither may stop Run preparation in a project that did not touch init.json.
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'version' => 1,
            'agent_skills' => ['developer-communication', 'removed-in-a-later-release'],
        ], JSON_THROW_ON_ERROR));

        // Throws when a config warning would refuse the Run.
        (new ProjectLayout($this->root))->recallDocumentManifests();

        ob_start();
        $exit = (new InitInstallAssetsCommand($this->root))->run(['--agent=codex', '--skip-git-config']);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('[INFO] setup config: agent_skills entry removed-in-a-later-release is not a skill in the installed voku/agent-skills package; ignored', $output);

        $question = array_column((new InitWizardCommand($this->root))->inspect()['questions'], null, 'id')['agent_skills.optional'];
        self::assertCount(2, $question['ignored']);
    }

    public function testADefaultExportMissingFromThePackageIsReportedNotSkippedSilently(): void
    {
        $package = $this->root . '/agent-skills';
        foreach (FirstPartyPackageCatalog::AGENT_SKILLS_EXPORTS as $id) {
            if ($id !== 'requirements-interview') {
                mkdir($package . '/skills/' . $id, 0o775, true);
                file_put_contents($package . '/skills/' . $id . '/SKILL.md', "---\nname: {$id}\n---\n");
            }
        }

        self::assertSame(['requirements-interview'], FirstPartyPackageCatalog::exportsMissingFrom($package));
        self::assertSame(FirstPartyPackageCatalog::AGENT_SKILLS_EXPORTS, FirstPartyPackageCatalog::exportsMissingFrom(null));

        // Loop's locked agent-skills release ships every default export, so nothing is reported here.
        self::assertSame([], FirstPartyPackageCatalog::missingAgentSkillsExports($this->root));
        self::assertSame([], (new InitConfigLoader($this->root))->load(null)['agent_skills_missing']);
    }

    public function testInitStatusAndDoctorShowIgnoredAgentSkillsEntries(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'version' => 1,
            'agent_skills' => ['removed-in-a-later-release'],
        ], JSON_THROW_ON_ERROR));
        $notice = '[INFO] setup config: agent_skills entry removed-in-a-later-release is not a skill in the installed voku/agent-skills package; ignored';

        foreach (['status' => new InitStatusCommand($this->root), 'doctor' => new InitDoctorCommand($this->root)] as $name => $command) {
            ob_start();
            $output = '';
            try {
                $command->run([]);
            } finally {
                $output = (string) ob_get_clean();
            }
            self::assertStringContainsString($notice, $output, $name);
        }
    }

    public function testMalformedAgentSkillsStillBlocksLikeOtherShapeErrors(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode(['version' => 1, 'agent_skills' => 'linux-strace'], JSON_THROW_ON_ERROR));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('agent_skills must be a list');
        (new ProjectLayout($this->root))->recallDocumentManifests();
    }

    private function agentSkillsRoot(): string
    {
        $root = FirstPartyPackageCatalog::packageRoot('voku/agent-skills');
        self::assertNotNull($root, 'voku/agent-skills must be installed as a dependency.');

        return $root;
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
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
