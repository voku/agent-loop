<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;

/** Loop keeps governance around `edit refactor`; plan decoding, apply and verify belong to voku/agent-edit. */
final class EditRefactorOwnerBoundaryTest extends TestCase
{
    public function testRefactorDirectoryHoldsOnlyTheTwoGovernanceFacades(): void
    {
        $files = array_map('basename', glob(dirname(__DIR__) . '/src/Edit/Refactor/*.php') ?: []);
        sort($files);

        self::assertSame(['RefactorEditCommand.php', 'RefactorVerifyDispatchCommand.php'], $files);
    }

    public function testFacadesCarryNoPlanSemanticsOrMutationPrimitives(): void
    {
        foreach (['src/Edit/Refactor/RefactorEditCommand.php', 'src/Edit/Refactor/RefactorVerifyDispatchCommand.php', 'src/Edit/MethodRenameEditRunner.php'] as $path) {
            $source = (string) file_get_contents(dirname(__DIR__) . '/' . $path);

            self::assertDoesNotMatchRegularExpression("/'[a-z_]+_plan'/", $source, $path . ' must not list plan types; agent-edit capabilities own them.');
            foreach (['rename(', 'unlink(', 'file_put_contents(', 'proc_open(', 'hash_file('] as $primitive) {
                self::assertStringNotContainsString($primitive, $source, $path . ' must not mutate or hash source itself.');
            }
        }
    }

    public function testRefactorFacadesRouteThroughAgentEditPublicApi(): void
    {
        $edit = (string) file_get_contents(dirname(__DIR__) . '/src/Edit/Refactor/RefactorEditCommand.php');
        self::assertStringContainsString('voku\\AgentEdit\\Cli\\ApplyCommand', $edit);
        self::assertStringContainsString('voku\\AgentEdit\\EditEngine', $edit);
        self::assertStringContainsString('ExecutionContractStore', $edit);

        $verify = (string) file_get_contents(dirname(__DIR__) . '/src/Edit/Refactor/RefactorVerifyDispatchCommand.php');
        self::assertStringContainsString('voku\\AgentEdit\\Cli\\VerifyCommand', $verify);
    }

    public function testComposerSuggestsAgentEditAndAgentEditDoesNotRequireLoop(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        self::assertArrayNotHasKey('voku/agent-edit', $composer['require']);
        self::assertArrayHasKey('voku/agent-edit', $composer['suggest']);

        $installed = dirname(__DIR__) . '/vendor/voku/agent-edit/composer.json';
        if (is_file($installed)) {
            $edit = json_decode((string) file_get_contents($installed), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($edit);
            self::assertArrayNotHasKey('voku/agent-loop', $edit['require'] ?? []);
        }
    }

    public function testAgentEditUsesAStableReleasedVersionWithoutRepositoryOverrides(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);

        // The package-owned library uses a stable Packagist version. Development VCS
        // overrides must not become part of the host project's dependency boundary.
        self::assertMatchesRegularExpression('/\A\^\d+\.\d+\.\d+\z/', (string) $composer['require-dev']['voku/agent-edit']);
        self::assertArrayNotHasKey('repositories', $composer);
    }

    /**
     * The decision-advice integration was removed unproven (#646, agent-decision#4); agent-decision
     * stays a standalone package, but Loop must not depend on it at runtime again by accident.
     */
    public function testLoopHasNoRuntimeDependencyOnAgentDecision(): void
    {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        self::assertArrayNotHasKey('voku/agent-decision', $composer['require']);

        $lock = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.lock'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($lock);
        self::assertSame([], array_values(array_filter(
            [...$lock['packages'], ...$lock['packages-dev']],
            static fn (array $package): bool => ($package['name'] ?? null) === 'voku/agent-decision',
        )));

        $references = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__) . '/src', \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && str_contains((string) file_get_contents($file->getPathname()), 'voku\\AgentDecision\\')) {
                $references[] = $file->getPathname();
            }
        }
        self::assertSame([], $references);
    }

    public function testLoopDoesNotCarryItsOwnCopyOfTheWorkingTreeSnapshotter(): void
    {
        // Observed changed files are agent-edit's evidence primitive; a private copy drifted once (it reported Git
        // top-level paths for projects in a subdirectory of a work tree).
        self::assertFileDoesNotExist(dirname(__DIR__) . '/src/Edit/WorkingTreeSnapshotter.php');
        self::assertFileDoesNotExist(dirname(__DIR__) . '/src/Edit/WorkingTreeSnapshot.php');
    }
}
