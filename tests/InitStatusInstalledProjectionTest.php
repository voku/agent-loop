<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Init\AgentAssetSourcePaths;
use voku\AgentLoop\Init\InitAgent;
use voku\AgentLoop\Init\InitDoctorCommand;
use voku\AgentLoop\Init\InitInstallAssetsCommand;
use voku\AgentLoop\Init\InitStatusCommand;
use voku\AgentLoop\Init\InitSyncManifest;
use voku\AgentLoop\Init\ManagedAssetTargetCatalog;
use voku\AgentLoop\Init\RepositorySetupService;
use voku\AgentLoop\Tests\Support\InstalledProjectionFixture;

/** @internal */
final class InitStatusInstalledProjectionTest extends TestCase
{
    private string $root;

    private const string NAME_CONFLICT = 'Multiple subagent sources own the same entry: agent-loop-code-reviewer';

    /** @var array<string, string|false> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-installed-status-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);

        foreach (['CLAUDE_SKILLS_DIR', 'CLAUDE_AGENTS_DIR', 'CLAUDE_CONFIG_DIR'] as $name) {
            $this->envBackup[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->envBackup as $name => $value) {
            $value === false ? putenv($name) : putenv($name . '=' . $value);
        }

        if (!is_dir($this->root)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    public function testInstalledFirstPartyProjectionIsCurrentWithoutHostSourceTree(): void
    {
        ob_start();
        $installExit = (new InitInstallAssetsCommand($this->root))->run([
            '--agent=claude',
            '--skip-git-config',
        ]);
        $installOutput = (string) ob_get_clean();

        self::assertSame(0, $installExit, $installOutput);

        ob_start();
        $statusExit = (new InitStatusCommand($this->root))->run([]);
        $statusOutput = (string) ob_get_clean();

        self::assertSame(0, $statusExit, $statusOutput);
        self::assertStringContainsString('[OK] claude skills: current:', $statusOutput);
        self::assertStringContainsString('agent-loop-task-start', $statusOutput);
        self::assertStringContainsString('[OK] claude subagents: current:', $statusOutput);
        self::assertStringContainsString('agent-loop-code-reviewer.md', $statusOutput);
        self::assertStringContainsString('[INFO] claude hooks: no manifest at ', $statusOutput);
        self::assertFileDoesNotExist($this->root . '/.claude/.agent-loop-manifest.json');
        self::assertStringNotContainsString('[OK] claude hooks: current:', $statusOutput);
        self::assertStringNotContainsString('hooks/runtime.php', $statusOutput);
        self::assertStringNotContainsString('[WARN] claude skills: stale managed entries', $statusOutput);
        self::assertStringNotContainsString('[WARN] claude subagents: stale managed entries', $statusOutput);
        self::assertStringNotContainsString('[WARN] claude hooks: stale managed entries', $statusOutput);
    }

    public function testAProjectionOnlyAnOlderAgentLoopRenderedIsStaleUntilTheNextInstall(): void
    {
        $this->install();
        $current = $this->statusOutput();
        $skills = self::line($current, '[OK] claude skills: current: ');
        self::assertStringNotContainsString('claude subagents: stale: ', $current);

        // As an upgrade from 0.21.63 leaves the role: file and source as the last install recorded them.
        InstalledProjectionFixture::withoutClaudeToolsLine($this->root . '/.claude/agents', 'agent-loop-code-reviewer.md');

        $outdated = $this->statusOutput();
        self::assertStringContainsString("[WARN] claude subagents: stale: agent-loop-code-reviewer.md\n", $outdated);
        self::assertStringNotContainsString('agent-loop-code-reviewer.md', self::line($outdated, '[OK] claude subagents: current: '));
        self::assertStringContainsString('agent-loop-surgical-builder.md', self::line($outdated, '[OK] claude subagents: current: '));
        self::assertSame($skills, self::line($outdated, '[OK] claude skills: current: '), 'Another asset kind reports what it reported before.');
        self::assertStringNotContainsString('locally modified', $outdated);
        // `setup doctor` counts the same entry as stale, not as current.
        self::assertSame(1, preg_match('/^\[WARN\] Managed assets \[claude subagents\]: current=\d+, stale=1$/m', $this->doctorOutput()));

        $this->install();

        $installed = $this->statusOutput();
        self::assertStringNotContainsString('claude subagents: stale: ', $installed);
        self::assertStringContainsString('agent-loop-code-reviewer.md', self::line($installed, '[OK] claude subagents: current: '));
        self::assertSame(1, preg_match('/^\[OK\] Managed assets \[claude subagents\]: current=\d+$/m', $this->doctorOutput()));
    }

    public function testALocalEditKeepsItsOwnStateAndIsNotCalledStale(): void
    {
        $this->install();
        $role = $this->root . '/.claude/agents/agent-loop-code-reviewer.md';
        file_put_contents($role, preg_replace('/^tools: .*\n/m', '', (string) file_get_contents($role)));

        $status = $this->statusOutput();

        self::assertStringContainsString("[WARN] claude subagents: locally modified: agent-loop-code-reviewer.md\n", $status);
        self::assertStringNotContainsString('claude subagents: stale: ', $status);
    }

    public function testStatusReportsAnInvalidDefinitionInTheSelectedSubagentRootOnItsTargetOnly(): void
    {
        $selected = $this->fooInstalledAndAnotherSubagentRootSelected();
        $withoutTheFile = $this->statusOutput([$selected]);
        file_put_contents($this->root . '/selected-subagents/foo.md', "Not a subagent definition.\n");

        $status = $this->statusOutput([$selected]);

        // #1868: the comparison with what the project would project now raised here and ended the report.
        self::assertSame([
            '[OK] claude subagents: manifest found (1 managed entrie(s))',
            '[OK] claude subagents: no stale managed entries',
            '[WARN] claude subagents: Invalid subagent foo.md: No YAML frontmatter found',
        ], array_values(array_filter(explode("\n", $status), static fn (string $line): bool => str_contains($line, ' claude subagents: '))));
        self::assertStringContainsString('[OK] claude skills: current: ', $status);
        self::assertSame(self::otherLines($withoutTheFile), self::otherLines($status), 'Every other line is the one a run without the file reports.');
    }

    public function testDoctorReportsAnInvalidDefinitionInTheSelectedSubagentRootOnItsTargetOnly(): void
    {
        $selected = $this->fooInstalledAndAnotherSubagentRootSelected();
        $withoutTheFile = $this->doctorOutput([$selected]);
        file_put_contents($this->root . '/selected-subagents/foo.md', "Not a subagent definition.\n");

        $doctor = $this->doctorOutput([$selected]);

        self::assertSame('[WARN] Managed assets [claude subagents]: Invalid subagent foo.md: No YAML frontmatter found', self::line($doctor, '[WARN] Managed assets [claude subagents]: '));
        self::assertSame(1, preg_match('/^\[OK\] Managed assets \[claude skills\]: current=\d+$/m', $doctor));
        self::assertSame(self::otherLines($withoutTheFile), self::otherLines($doctor), 'Every other line is the one a run without the file reports.');
    }

    public function testStatusReportsANameTwoSubagentSourcesOwnOnTheSubagentTargetsOnly(): void
    {
        $selected = $this->fooInstalledAndAnotherSubagentRootSelected();
        $withoutTheFile = $this->statusOutput([$selected]);
        $this->selectedRootRepeatsAPackagedSubagentName();

        $status = $this->statusOutput([$selected]);

        // #1868: resolving the subagent sources raised here and ended the report under `Target manifests`.
        self::assertSame([
            '[OK] claude subagents: manifest found (1 managed entrie(s))',
            '[INFO] claude subagents: stale entries not checked (source invalid)',
            '[WARN] claude subagents: ' . self::NAME_CONFLICT,
        ], self::linesContaining($status, ' claude subagents: '));
        foreach ($this->subagentManifestPathsOfHostsWithoutOne() as $host => $manifestPath) {
            self::assertSame(
                ['[INFO] ' . $host . ' subagents: no manifest at ' . $manifestPath . '; source invalid: ' . self::NAME_CONFLICT],
                self::linesContaining($status, ' ' . $host . ' subagents: '),
            );
        }
        self::assertStringContainsString('[OK] claude skills: current: ', $status);
        self::assertSame(
            self::otherLines($withoutTheFile, '\w+ subagents'),
            self::otherLines($status, '\w+ subagents'),
            'Every line outside the subagent targets is the one a run without the file reports.',
        );
    }

    public function testDoctorReportsANameTwoSubagentSourcesOwnOnTheSubagentTargetsOnly(): void
    {
        $selected = $this->fooInstalledAndAnotherSubagentRootSelected();
        $withoutTheFile = $this->doctorOutput([$selected]);
        $this->selectedRootRepeatsAPackagedSubagentName();

        $doctor = $this->doctorOutput([$selected]);

        // #1868: resolving the subagent sources raised here, so the doctor printed only its heading.
        self::assertSame(
            ['[WARN] Managed assets [claude subagents]: ' . self::NAME_CONFLICT],
            self::linesContaining($doctor, ' Managed assets [claude subagents]: '),
        );
        foreach ($this->subagentManifestPathsOfHostsWithoutOne() as $host => $manifestPath) {
            self::assertSame(
                ['[INFO] Managed assets [' . $host . ' subagents]: no manifest at ' . $manifestPath . '; source invalid: ' . self::NAME_CONFLICT],
                self::linesContaining($doctor, ' Managed assets [' . $host . ' subagents]: '),
            );
        }
        self::assertSame(1, preg_match('/^\[OK\] Managed assets \[claude skills\]: current=\d+$/m', $doctor));
        self::assertSame(
            self::otherLines($withoutTheFile, '\w+ subagents'),
            self::otherLines($doctor, '\w+ subagents'),
            'Every line outside the subagent targets is the one a run without the file reports.',
        );
    }

    public function testSetupPlansAndTheDriftTheyReadStillRefuseANameTwoSubagentSourcesOwn(): void
    {
        $this->fooInstalledAndAnotherSubagentRootSelected();
        $this->selectedRootRepeatsAPackagedSubagentName();
        $paths = AgentAssetSourcePaths::fromSources($this->root, [], ['subagents-root' => 'selected-subagents']);
        $setup = new RepositorySetupService($this->root);

        // Only the two reports turn the conflict into a line. What an install or a removal is planned from, and what
        // the setup state token is derived from, keeps failing closed.
        foreach ([
            'install plan' => static fn (): mixed => $setup->planInstall('claude', false, $paths),
            'uninstall plan' => static fn (): mixed => $setup->planUninstall('claude', false, $paths),
            'managed asset drift' => static fn (): mixed => $setup->managedAssetDrift($paths),
        ] as $name => $read) {
            try {
                $read();
                self::fail('The ' . $name . ' did not refuse the name conflict.');
            } catch (\InvalidArgumentException $exception) {
                self::assertSame(self::NAME_CONFLICT, $exception->getMessage(), $name);
            }
        }
    }

    private function install(): void
    {
        ob_start();
        $exit = (new InitInstallAssetsCommand($this->root))->run(['--agent=claude', '--skip-git-config']);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exit, $output);
    }

    /**
     * Installs foo.md for Claude from one subagent root and creates a second root that holds no file yet.
     *
     * @return string the option that selects the second root
     */
    private function fooInstalledAndAnotherSubagentRootSelected(): string
    {
        $this->install();
        mkdir($this->root . '/installed-subagents');
        mkdir($this->root . '/selected-subagents');
        file_put_contents($this->root . '/installed-subagents/foo.md', "---\nname: foo\ndescription: Foo agent.\n---\n\nAgent body.\n");

        ob_start();
        $exit = (new InitInstallAssetsCommand($this->root))->run(['--agent=claude', '--no-package-subagents', '--extra-subagents-root=installed-subagents', '--skip-git-config']);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exit, $output);

        return '--subagents-root=selected-subagents';
    }

    /** Puts a file named like a subagent the package ships into the second root, so two sources own that name. */
    private function selectedRootRepeatsAPackagedSubagentName(): void
    {
        file_put_contents(
            $this->root . '/selected-subagents/agent-loop-code-reviewer.md',
            "---\nname: agent-loop-code-reviewer\ndescription: Project copy.\n---\n\nAgent body.\n",
        );
    }

    /**
     * The subagent manifest path of every host nothing was installed for.
     *
     * @return array<string, string> host => absolute manifest path
     */
    private function subagentManifestPathsOfHostsWithoutOne(): array
    {
        $catalog = new ManagedAssetTargetCatalog($this->root);
        $paths = [];
        foreach (InitAgent::canonicalNames() as $host) {
            if ($host !== 'claude') {
                $paths[$host] = rtrim($catalog->subagentsTargetRoot($host), '/') . '/' . InitSyncManifest::fileName();
            }
        }
        self::assertCount(6, $paths);

        return $paths;
    }

    /** @param list<string> $tokens */
    private function statusOutput(array $tokens = []): string
    {
        ob_start();
        try {
            $exit = (new InitStatusCommand($this->root))->run($tokens);
        } finally {
            $output = (string) ob_get_clean();
        }

        self::assertSame(0, $exit, $output);

        return $output;
    }

    /** @param list<string> $tokens */
    private function doctorOutput(array $tokens = []): string
    {
        ob_start();
        try {
            $exit = (new InitDoctorCommand($this->root))->run($tokens);
        } finally {
            $output = (string) ob_get_clean();
        }

        self::assertSame(0, $exit, $output);

        return $output;
    }

    /**
     * The output without the lines of the Claude subagents target (or of the targets $targets matches) and of the
     * subagent source that feeds it.
     *
     * @return list<string>
     */
    private static function otherLines(string $output, string $targets = 'claude subagents'): array
    {
        return array_values(array_filter(
            explode("\n", $output),
            static fn (string $line): bool => preg_match('/' . $targets . '\b|subagents-root: |^\[\w+\] Subagents: /', $line) !== 1,
        ));
    }

    /** @return list<string> */
    private static function linesContaining(string $output, string $needle): array
    {
        return array_values(array_filter(explode("\n", $output), static fn (string $line): bool => str_contains($line, $needle)));
    }

    /** The one output line that starts with $prefix. */
    private static function line(string $output, string $prefix): string
    {
        $lines = array_values(array_filter(explode("\n", $output), static fn (string $line): bool => str_starts_with($line, $prefix)));
        self::assertCount(1, $lines, $prefix);

        return $lines[0];
    }
}
