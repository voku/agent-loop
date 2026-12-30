<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Dogfood\ProcessRunner;
use voku\AgentLoop\Init\FirstPartySkillRoots;
use voku\AgentLoop\Init\InitInstallAssetsCommand;
use voku\AgentLoop\Init\ManagedAssetGitignore;
use voku\AgentLoop\Init\ManagedAssetSource;

/** @internal */
final class InitInstallAssetsCommandTest extends TestCase
{
    private string $root;

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-install-assets-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);
        foreach ([
            'CODEX_HOME',
            'CODEX_SKILLS_DIR',
            'CODEX_AGENTS_DIR',
            'CLAUDE_CONFIG_DIR',
            'CLAUDE_SKILLS_DIR',
            'COPILOT_SKILLS_DIR',
            'ANTIGRAVITY_SKILLS_DIR',
            'CURSOR_SKILLS_DIR',
            'COPILOT_AGENTS_DIR',
            'ANTIGRAVITY_AGENTS_DIR',
            'CURSOR_AGENTS_DIR',
        ] as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            $value === false ? putenv($name) : putenv($name . '=' . $value);
        }
        $this->removeDirectory($this->root);
    }

    public function testGeneratedAssetIgnoreRulesArePreciseIdempotentAndDoNotUntrackFiles(): void
    {
        $runner = new ProcessRunner($this->root);
        if ($runner->run(['git', '--version'])['exit_code'] !== 0) {
            self::markTestSkipped('git is not available.');
        }
        $runner->mustRun(['git', 'init', '--quiet']);
        mkdir($this->root . '/.cursor/skills', 0o775, true);
        $ignore = $this->root . '/.cursor/skills/.gitignore';
        $userRules = "/user-ignored\n!/agent-loop-workflow/SKILL.md\n";
        file_put_contents($ignore, $userRules);

        $dryRun = $this->runCommand(['--agent=cursor', '--dry-run']);
        self::assertSame(0, $dryRun['exit'], $dryRun['output']);
        self::assertStringContainsString('[DRY-RUN] generated assets: update', $dryRun['output']);
        self::assertStringEqualsFile($ignore, $userRules);
        self::assertFileDoesNotExist($this->root . '/.cursor/skills/agent-loop-discipline/SKILL.md');
        self::assertDirectoryDoesNotExist($this->root . '/.cursor/agents');

        $installed = $this->runCommand(['--agent=cursor']);
        self::assertSame(0, $installed['exit'], $installed['output']);
        $skillPath = '.cursor/skills/agent-loop-discipline/SKILL.md';
        $agentPath = '.cursor/agents/agent-loop-investigator.md';
        foreach ([$skillPath, $agentPath, '.cursor/skills/.agent-loop-manifest.json', '.cursor/agents/.agent-loop-manifest.json'] as $path) {
            self::assertFileExists($this->root . '/' . $path);
            self::assertSame(0, $runner->run(['git', 'check-ignore', '--quiet', '--no-index', '--', $path])['exit_code'], $path);
        }
        self::assertSame(1, $runner->run(['git', 'check-ignore', '--quiet', '--no-index', '--', '.cursor/skills/agent-loop-workflow/SKILL.md'])['exit_code']);
        $before = (string) file_get_contents($ignore);
        self::assertStringEndsWith($userRules, $before);

        $runner->mustRun(['git', 'add', '-f', '--', $skillPath]);
        $again = $this->runCommand(['--agent=cursor']);
        self::assertSame(0, $again['exit'], $again['output']);
        self::assertStringEqualsFile($ignore, $before);
        self::assertSame(0, $runner->run(['git', 'ls-files', '--error-unmatch', '--', $skillPath])['exit_code']);

        $customPath = '.cursor/skills/agent-loop-discipline/custom-notes.md';
        file_put_contents($this->root . '/' . $customPath, "local\n");
        self::assertSame(1, $runner->run(['git', 'check-ignore', '--quiet', '--no-index', '--', $customPath])['exit_code']);

        // The installer already prunes stale projections on a deliberate selection change.
        $disabled = $this->runCommand(['--agent=cursor', '--no-package-skills', '--no-package-subagents']);
        self::assertSame(0, $disabled['exit'], $disabled['output']);
        self::assertFileDoesNotExist($this->root . '/' . $skillPath);
        self::assertSame(1, $runner->run(['git', 'check-ignore', '--quiet', '--no-index', '--', $skillPath])['exit_code']);
        self::assertStringEndsWith($userRules, (string) file_get_contents($ignore));
        self::assertSame(0, $runner->run(['git', 'ls-files', '--error-unmatch', '--', $skillPath])['exit_code']);
    }

    public function testMixedAndAdoptedAssetsKeepTheirOwnershipVisible(): void
    {
        $runner = new ProcessRunner($this->root);
        if ($runner->run(['git', '--version'])['exit_code'] !== 0) {
            self::markTestSkipped('git is not available.');
        }
        $runner->mustRun(['git', 'init', '--quiet']);
        mkdir($this->root . '/.cursor/skills/agent-loop-discipline', 0o775, true);
        mkdir($this->root . '/.cursor/agents', 0o775, true);
        mkdir($this->root . '/custom-skills/my-local-skill', 0o775, true);
        $localSkill = "---\nname: my-local-skill\ndescription: Local skill.\n---\n\nLocal content.\n";
        file_put_contents($this->root . '/custom-skills/my-local-skill/SKILL.md', $localSkill);
        $adoptedSkill = '.cursor/skills/agent-loop-discipline/SKILL.md';
        $adoptedAgent = '.cursor/agents/agent-loop-investigator.md';
        file_put_contents($this->root . '/' . $adoptedSkill, "My own skill.\n");
        file_put_contents($this->root . '/' . $adoptedAgent, "My own reviewer.\n");

        $result = $this->runCommand(['--agent=cursor', '--extra-skills-root=custom-skills', '--adopt-existing']);
        self::assertSame(0, $result['exit'], $result['output']);
        self::assertStringEqualsFile($this->root . '/' . $adoptedSkill, "My own skill.\n");
        self::assertStringEqualsFile($this->root . '/' . $adoptedAgent, "My own reviewer.\n");
        foreach ([$adoptedSkill, $adoptedAgent, '.cursor/skills/my-local-skill/SKILL.md', '.cursor/skills/.agent-loop-manifest.json', '.cursor/agents/.agent-loop-manifest.json'] as $path) {
            self::assertFileExists($this->root . '/' . $path);
            self::assertSame(1, $runner->run(['git', 'check-ignore', '--quiet', '--no-index', '--', $path])['exit_code'], $path);
        }
        self::assertSame(0, $runner->run(['git', 'check-ignore', '--quiet', '--no-index', '--', '.cursor/skills/agent-loop-investigate/SKILL.md'])['exit_code']);
        self::assertSame(0, $runner->run(['git', 'check-ignore', '--quiet', '--no-index', '--', '.cursor/agents/agent-loop-code-reviewer.md'])['exit_code']);
    }

    public function testGeneratedIgnoreUpdatePreservesExistingUserFileMode(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('POSIX mode bits are not portable to Windows.');
        }
        mkdir($this->root . '/.cursor/skills', 0o775, true);
        $path = $this->root . '/.cursor/skills/.gitignore';
        $userRules = "# private rules\n/custom\n";
        $originalUmask = umask(0o022);
        try {
            foreach ([0o600, 0o700] as $mode) {
                file_put_contents($path, $userRules);
                self::assertTrue(chmod($path, $mode));
                clearstatcache(true, $path);
                $before = fileperms($path);
                self::assertIsInt($before);
                self::assertSame($mode, $before & 0o777);

                $result = $this->runCommand(['--agent=cursor']);
                self::assertSame(0, $result['exit'], $result['output']);
                self::assertStringContainsString('# agent-loop:generated-assets:begin', (string) file_get_contents($path));
                self::assertStringEndsWith($userRules, (string) file_get_contents($path));
                clearstatcache(true, $path);
                $after = fileperms($path);
                self::assertIsInt($after);
                self::assertSame($mode, $after & 0o777);
            }
        } finally {
            umask($originalUmask);
        }
    }

    public function testMalformedIgnoreBlockStopsBeforeWritingToThatTargetInDryRunAndInstall(): void
    {
        mkdir($this->root . '/.cursor/skills', 0o775, true);
        $path = $this->root . '/.cursor/skills/.gitignore';
        $content = "# agent-loop:generated-assets:begin\n/old\n";
        file_put_contents($path, $content);
        foreach ([['--agent=cursor', '--dry-run'], ['--agent=cursor']] as $tokens) {
            $result = $this->runCommand($tokens);
            self::assertSame(1, $result['exit'], $result['output']);
            self::assertStringContainsString('Malformed generated asset ignore markers', $result['output']);
            self::assertStringEqualsFile($path, $content);
            self::assertFileDoesNotExist($this->root . '/.cursor/skills/agent-loop-discipline/SKILL.md');
        }
    }

    public function testLinkedIgnoreFileStopsBeforeWritingToThatTarget(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Symlink creation needs platform-specific privileges.');
        }
        mkdir($this->root . '/.cursor/agents', 0o775, true);
        $sentinel = $this->root . '/sentinel.txt';
        file_put_contents($sentinel, "preserve\n");
        self::assertTrue(symlink($sentinel, $this->root . '/.cursor/agents/.gitignore'));

        $result = $this->runCommand(['--agent=cursor']);
        self::assertSame(1, $result['exit'], $result['output']);
        self::assertStringContainsString('Refusing non-regular generated asset ignore file', $result['output']);
        self::assertStringEqualsFile($sentinel, "preserve\n");
        self::assertFileDoesNotExist($this->root . '/.cursor/agents/agent-loop-investigator.md');
        self::assertTrue(is_link($this->root . '/.cursor/agents/.gitignore'));
    }

    /**
     * PHP looks for chmod() and link() in the namespace of the caller first. chmod() runs after the last comparison of the
     * ignore file, and the first link() publishes the new one.
     */
    #[DataProvider('editsDuringTheIgnoreUpdate')]
    #[RunInSeparateProcess]
    public function testAnEditDuringTheIgnoreUpdateIsNotLost(?string $before, string $moment, bool $savesByRename): void
    {
        eval('namespace voku\AgentLoop\Init;
            function chmod(string $path, int $mode): bool { \voku\AgentLoop\Tests\InitInstallAssetsCommandTest::editAt("chmod"); return \chmod($path, $mode); }
            function link(string $from, string $to): bool { \voku\AgentLoop\Tests\InitInstallAssetsCommandTest::editAt("link"); return \link($from, $to); }');
        $target = $this->root . '/skills';
        self::assertTrue(mkdir($target));
        $path = $target . '/.gitignore';
        if ($before !== null) {
            file_put_contents($path, $before);
        }
        self::$editAt = [$moment => static function () use ($path, $savesByRename): void {
            file_put_contents($savesByRename ? $path . '.new' : $path, "/keep-mine\n");
            if ($savesByRename) {
                rename($path . '.new', $path);
            }
        }];

        try {
            ManagedAssetGitignore::plan($target, [], [], true)->apply(false);
            self::fail('The edit was replaced.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('changed while projecting assets', $exception->getMessage());
        }

        self::assertStringEqualsFile($path, "/keep-mine\n");
        // The content from before is only left over if the edit made a new file in its place.
        $left = array_values(array_diff((array) scandir($target), ['.', '..', '.gitignore']));
        self::assertCount($before !== null && $moment === 'link' ? 1 : 0, $left);
        if ($left !== []) {
            self::assertStringEqualsFile($target . '/' . $left[0], (string) $before);
            self::assertStringContainsString((string) $left[0], $exception->getMessage());
        }
    }

    /** PHP looks for unlink() in the namespace of the caller first. */
    #[RunInSeparateProcess]
    public function testAFailedCleanupStillRemovesTheOtherFileAndNamesWhatIsLeft(): void
    {
        eval('namespace voku\AgentLoop\Init;
            function unlink(string $path): bool { return str_ends_with($path, ".previous") && \unlink($path); }');
        $target = $this->root . '/skills';
        self::assertTrue(mkdir($target));
        file_put_contents($target . '/.gitignore', "/mine\n");

        try {
            ManagedAssetGitignore::plan($target, [], [], true)->apply(false);
            self::fail('A file that is left over is not named.');
        } catch (\InvalidArgumentException $exception) {
            $left = array_values(array_diff((array) scandir($target), ['.', '..', '.gitignore']));
            self::assertCount(1, $left);
            self::assertStringEndsWith('/' . $left[0], $exception->getMessage());
            self::assertStringEndsNotWith('.previous', $exception->getMessage());
        }
    }

    /** @return iterable<string, array{?string, string, bool}> */
    public static function editsDuringTheIgnoreUpdate(): iterable
    {
        yield 'saved in place' => ["/mine\n", 'chmod', false];
        yield 'saved as a new file' => ["/mine\n", 'chmod', true];
        yield 'saved while the file is away' => ["/mine\n", 'link', false];
        yield 'created after the comparison' => [null, 'chmod', false];
    }

    /** @var array<string, \Closure(): void> */
    private static array $editAt = [];

    public static function editAt(string $moment): void
    {
        $edit = self::$editAt[$moment] ?? null;
        unset(self::$editAt[$moment]);
        $edit !== null && $edit();
    }

    public function testLiteralRulesOnlyIgnoreExactPackageFilenamesWithGitPatternCharacters(): void
    {
        if (\PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('These filenames are not valid on Windows.');
        }
        $runner = new ProcessRunner($this->root);
        if ($runner->run(['git', '--version'])['exit_code'] !== 0) {
            self::markTestSkipped('git is not available.');
        }
        $runner->mustRun(['git', 'init', '--quiet']);
        file_put_contents($this->root . '/composer.json', '{"name":"voku/agent-loop"}');
        $source = $this->root . '/resources/skills/fixture';
        $target = $this->root . '/.cursor/skills';
        mkdir($source, 0o775, true);
        mkdir($target . '/fixture', 0o775, true);
        $names = ['wild[?]*!# .md', 'back\\slash.md', 'trailing ', "tab\t"];
        foreach ($names as $name) {
            file_put_contents($source . '/' . $name, "package file\n");
            file_put_contents($target . '/fixture/' . $name, "package file\n");
        }
        $asset = ManagedAssetSource::fromFirstPartyExport('voku/agent-loop', $source, 'skill:fixture', $this->root);
        ManagedAssetGitignore::plan($target, ['fixture' => $asset], [], true)->apply(false);
        foreach ($names as $name) {
            self::assertSame(0, $runner->run(['git', 'check-ignore', '--quiet', '--no-index', '--', '.cursor/skills/fixture/' . $name])['exit_code'], $name);
        }
        foreach (['wildXn.md', 'trailing', 'tab'] as $name) {
            self::assertSame(1, $runner->run(['git', 'check-ignore', '--quiet', '--no-index', '--', '.cursor/skills/fixture/' . $name])['exit_code'], $name);
        }
        $before = (string) file_get_contents($target . '/.gitignore');
        file_put_contents($source . "/line\nbreak.md", "unsupported path\n");
        try {
            ManagedAssetGitignore::plan($target, ['fixture' => $asset], [], true);
            self::fail('A generated filename containing a line break is not representable in .gitignore.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('line break', $exception->getMessage());
        }
        self::assertStringEqualsFile($target . '/.gitignore', $before);
    }

    public function testCodexDryRunUsesBundledAssetsWithoutWriting(): void
    {
        $result = $this->runCommand(['--agent=codex', '--dry-run']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString('[DRY-RUN] sync skills: install agent-loop-discipline', $result['output']);
        self::assertStringContainsString('[DRY-RUN] sync skills: install agent-loop-investigate', $result['output']);
        self::assertStringContainsString('[DRY-RUN] sync skills: install agent-loop-php-setup', $result['output']);
        self::assertStringContainsString('[DRY-RUN] sync skills: install agent-recall-consumer', $result['output']);
        self::assertStringContainsString(
            'from ' . count(FirstPartySkillRoots::resolve(dirname(__DIR__))) . ' source root(s)',
            $result['output'],
        );
        self::assertStringContainsString('[DRY-RUN] sync subagents: install agent-loop-investigator.toml', $result['output']);
        self::assertStringNotContainsString('[DRY-RUN] sync hooks:', $result['output']);
        self::assertStringContainsString('executable host hooks were not registered', $result['output']);
        self::assertStringContainsString('first-party package guidance validated; no files written', $result['output']);
        self::assertDirectoryDoesNotExist($this->root . '/.codex');
        self::assertDirectoryDoesNotExist($this->root . '/.github/agents');
        self::assertStringNotContainsString('raw.githubusercontent.com', $result['output']);
        self::assertStringNotContainsString('plugin marketplace', strtolower($result['output']));
    }

    public function testCodexWithHooksDryRunShowsExactHookTargetsWithoutWriting(): void
    {
        $result = $this->runCommand(['--agent=codex', '--with-hooks', '--dry-run']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString('[DRY-RUN] sync hooks: install hooks.json', $result['output']);
        self::assertStringContainsString('[DRY-RUN] sync hooks: install context.php', $result['output']);
        self::assertStringContainsString('executable host hooks were explicitly requested with --with-hooks', $result['output']);
        self::assertDirectoryDoesNotExist($this->root . '/.codex');
    }

    public function testCodexInstallsBundledSkillsAndRolesWithoutExecutableHooks(): void
    {
        $result = $this->runCommand(['--agent=codex']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertFileExists($this->root . '/.codex/skills/agent-loop-discipline/SKILL.md');
        self::assertFileExists($this->root . '/.codex/skills/agent-loop-investigate/SKILL.md');
        self::assertFileExists($this->root . '/.codex/skills/agent-loop-php-setup/SKILL.md');
        self::assertFileExists($this->root . '/.codex/skills/agent-loop-surgical-edit/SKILL.md');
        self::assertFileExists($this->root . '/.codex/skills/agent-loop-code-review/SKILL.md');
        self::assertFileExists($this->root . '/.codex/skills/agent-loop-simplify-review/SKILL.md');
        self::assertFileExists($this->root . '/.codex/skills/agent-loop-simplify-audit/SKILL.md');
        self::assertFileDoesNotExist($this->root . '/.codex/skills/agent-loop-dogfood/SKILL.md');
        self::assertFileDoesNotExist($this->root . '/.codex/skills/agent-guidance-maintenance/SKILL.md');
        self::assertFileDoesNotExist($this->root . '/.codex/skills/agent-learning/SKILL.md');
        self::assertFileExists($this->root . '/.codex/skills/agent-recall-consumer/SKILL.md');
        self::assertFileExists($this->root . '/.codex/skills/agent-recall-consumer/operating-prompts.json');
        self::assertFileExists($this->root . '/.codex/agents/agent-loop-investigator.toml');
        self::assertFileExists($this->root . '/.codex/agents/agent-loop-surgical-builder.toml');
        self::assertFileExists($this->root . '/.codex/agents/agent-loop-code-reviewer.toml');
        self::assertFileDoesNotExist($this->root . '/.codex/hooks.json');
        self::assertFileDoesNotExist($this->root . '/.codex/hooks/context.php');
        self::assertFileDoesNotExist($this->root . '/.codex/hooks/pre_tool_use_policy.php');
        self::assertDirectoryDoesNotExist($this->root . '/.github/agents');
        self::assertStringContainsString('executable host hooks were not registered', $result['output']);
        self::assertStringContainsString('without downloading remote code', $result['output']);
    }

    public function testCodexInstallNamesTheSettingThatShowsSkillDescriptionsWithoutWritingIt(): void
    {
        $result = $this->runCommand(['--agent=codex']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString('set `omit_skill_descriptions = false` under `[features]`', $result['output']);
        self::assertFileDoesNotExist($this->root . '/.codex/config.toml');
    }

    public function testCodexInstallStaysSilentOnceTheProjectDecidedAboutSkillDescriptions(): void
    {
        mkdir($this->root . '/.codex', 0o775, true);
        foreach (['true', 'false'] as $value) {
            $config = "[features]\nomit_skill_descriptions = " . $value . "\n";
            file_put_contents($this->root . '/.codex/config.toml', $config);

            $result = $this->runCommand(['--agent=codex']);

            self::assertSame(0, $result['exit'], $result['output']);
            self::assertStringNotContainsString('omit_skill_descriptions', $result['output']);
            self::assertStringEqualsFile($this->root . '/.codex/config.toml', $config);
        }
    }

    public function testSkillDescriptionNoteIsLimitedToCodex(): void
    {
        $claude = $this->runCommand(['--agent=claude', '--dry-run']);
        $all = $this->runCommand(['--agent=all', '--dry-run']);

        self::assertStringNotContainsString('omit_skill_descriptions', $claude['output']);
        self::assertSame(1, substr_count($all['output'], 'omit_skill_descriptions'), $all['output']);
    }

    public function testConfigIncludesRepositoryConfiguredSkillsAndSubagents(): void
    {
        mkdir($this->root . '/custom-skills/my-custom-skill', 0o775, true);
        file_put_contents(
            $this->root . '/custom-skills/my-custom-skill/SKILL.md',
            "---\nname: my-custom-skill\ndescription: Custom skill.\n---\n\nSkill content.\n",
        );
        mkdir($this->root . '/custom-subagents', 0o775, true);
        file_put_contents(
            $this->root . '/custom-subagents/my-custom-subagent.md',
            "---\nname: my-custom-subagent\ndescription: Custom subagent.\n---\n\nSubagent prompt.\n",
        );
        file_put_contents(
            $this->root . '/custom-init.json',
            json_encode([
                'version' => 1,
                'paths' => [
                    'skills_root' => 'custom-skills',
                    'subagents_root' => 'custom-subagents',
                ],
            ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n",
        );

        $result = $this->runCommand(['--agent=codex', '--config=custom-init.json']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertFileExists($this->root . '/.codex/skills/agent-loop-discipline/SKILL.md');
        self::assertFileExists($this->root . '/.codex/skills/my-custom-skill/SKILL.md');
        self::assertFileExists($this->root . '/.codex/agents/agent-loop-investigator.toml');
        self::assertFileExists($this->root . '/.codex/agents/my-custom-subagent.toml');
    }

    public function testOwnerRepositoryInstallsItsLocalRecallSkillWithoutTheInstalledCopy(): void
    {
        file_put_contents(
            $this->root . '/composer.json',
            json_encode(['name' => 'voku/agent-recall-compiler'], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n",
        );
        mkdir($this->root . '/resources/skills/agent-recall-consumer', 0o775, true);
        file_put_contents(
            $this->root . '/resources/skills/agent-recall-consumer/SKILL.md',
            "---\nname: agent-recall-consumer\ndescription: Local Recall skill.\n---\n\n# Local Recall skill\n",
        );

        $result = $this->runCommand(['--agent=codex']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertStringNotContainsString('duplicate skill id agent-recall-consumer', $result['output']);
        self::assertSame(
            "---\nname: agent-recall-consumer\ndescription: Local Recall skill.\n---\n\n# Local Recall skill\n",
            file_get_contents($this->root . '/.codex/skills/agent-recall-consumer/SKILL.md'),
        );
    }

    public function testClaudePreservesExistingSettingsAndDoesNotRegisterExecutableHooks(): void
    {
        mkdir($this->root . '/.claude', 0o775, true);
        file_put_contents($this->root . '/.claude/settings.json', json_encode([
            'model' => 'opus',
            'theme' => 'auto',
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $result = $this->runCommand(['--agent=claude']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertFileExists($this->root . '/.claude/skills/agent-loop-discipline/SKILL.md');
        self::assertFileExists($this->root . '/.claude/skills/agent-recall-consumer/SKILL.md');
        self::assertFileExists($this->root . '/.claude/agents/agent-loop-investigator.md');
        self::assertFileExists($this->root . '/.claude/agents/agent-loop-surgical-builder.md');
        self::assertFileDoesNotExist($this->root . '/.claude/hooks/context.php');
        self::assertFileDoesNotExist($this->root . '/.claude/hooks/pre_tool_use_policy.php');
        self::assertFileDoesNotExist($this->root . '/.codex/hooks.json');
        self::assertDirectoryDoesNotExist($this->root . '/.codex/agents');
        self::assertDirectoryDoesNotExist($this->root . '/.github/agents');
        self::assertStringContainsString('executable host hooks were not registered', $result['output']);
        self::assertStringContainsString('rerun with --with-hooks to opt in', $result['output']);

        $settings = json_decode((string) file_get_contents($this->root . '/.claude/settings.json'), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame([
            'model' => 'opus',
            'theme' => 'auto',
        ], $settings);
    }

    public function testClaudeDryRunInstallsNothing(): void
    {
        $result = $this->runCommand(['--agent=claude', '--dry-run']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertStringNotContainsString('[DRY-RUN] sync hooks:', $result['output']);
        self::assertStringContainsString('executable host hooks were not registered', $result['output']);
        self::assertFileDoesNotExist($this->root . '/.claude/settings.json');
        self::assertDirectoryDoesNotExist($this->root . '/.claude/hooks');
    }

    public function testCopilotInstallsPortableSkillsAndSubagentRoles(): void
    {
        $result = $this->runCommand(['--agent=copilot']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertFileExists($this->root . '/.github/skills/agent-loop-discipline/SKILL.md');
        self::assertFileExists($this->root . '/.github/skills/agent-recall-consumer/SKILL.md');
        self::assertFileExists($this->root . '/.github/agents/agent-loop-investigator.agent.md');
        self::assertFileExists($this->root . '/.github/agents/agent-loop-surgical-builder.agent.md');
        self::assertFileExists($this->root . '/.github/agents/agent-loop-code-reviewer.agent.md');
        self::assertFileDoesNotExist($this->root . '/.codex/hooks.json');
        self::assertStringContainsString('executable host hooks were not registered', $result['output']);
    }

    public function testCursorInstallsNativeSkillsAndReadOnlySubagentRoles(): void
    {
        $result = $this->runCommand(['--agent=cursor']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertFileExists($this->root . '/.cursor/skills/agent-loop-discipline/SKILL.md');
        self::assertFileExists($this->root . '/.cursor/skills/agent-recall-consumer/SKILL.md');
        self::assertFileExists($this->root . '/.cursor/agents/agent-loop-investigator.md');
        self::assertFileExists($this->root . '/.cursor/agents/agent-loop-surgical-builder.md');
        self::assertFileExists($this->root . '/.cursor/agents/agent-loop-code-reviewer.md');

        $investigator = file_get_contents($this->root . '/.cursor/agents/agent-loop-investigator.md');
        self::assertIsString($investigator);
        self::assertStringContainsString('readonly: true', $investigator);

        $builder = file_get_contents($this->root . '/.cursor/agents/agent-loop-surgical-builder.md');
        self::assertIsString($builder);
        self::assertStringNotContainsString('readonly: true', $builder);
        self::assertStringNotContainsString('sandbox_mode', $investigator);
    }

    public function testUnsupportedHostRejectsWithHooksBeforeWriting(): void
    {
        $result = $this->runCommand(['--agent=copilot', '--with-hooks']);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('--with-hooks is only supported for codex, claude, or all', $result['output']);
        self::assertDirectoryDoesNotExist($this->root . '/.github');
    }

    public function testAllInstallsSkillsAndSubagentRolesWithoutExecutableHooks(): void
    {
        $result = $this->runCommand(['--agent=all']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertFileExists($this->root . '/.codex/skills/agent-loop-discipline/SKILL.md');
        self::assertFileExists($this->root . '/.claude/skills/agent-loop-discipline/SKILL.md');
        self::assertFileExists($this->root . '/.github/skills/agent-loop-discipline/SKILL.md');
        self::assertFileExists($this->root . '/.agents/skills/agent-loop-discipline/SKILL.md');
        self::assertFileExists($this->root . '/.cursor/skills/agent-loop-discipline/SKILL.md');
        self::assertFileExists($this->root . '/.codex/skills/agent-recall-consumer/SKILL.md');
        self::assertFileExists($this->root . '/.claude/skills/agent-recall-consumer/SKILL.md');
        self::assertFileExists($this->root . '/.github/skills/agent-recall-consumer/SKILL.md');
        self::assertFileExists($this->root . '/.agents/skills/agent-recall-consumer/SKILL.md');
        self::assertFileExists($this->root . '/.cursor/skills/agent-recall-consumer/SKILL.md');
        self::assertFileExists($this->root . '/.codex/agents/agent-loop-investigator.toml');
        self::assertFileExists($this->root . '/.codex/agents/agent-loop-surgical-builder.toml');
        self::assertFileExists($this->root . '/.codex/agents/agent-loop-code-reviewer.toml');
        self::assertFileExists($this->root . '/.github/agents/agent-loop-investigator.agent.md');
        self::assertFileExists($this->root . '/.github/agents/agent-loop-surgical-builder.agent.md');
        self::assertFileExists($this->root . '/.github/agents/agent-loop-code-reviewer.agent.md');
        self::assertFileExists($this->root . '/.agents/agents/agent-loop-investigator.md');
        self::assertFileExists($this->root . '/.agents/agents/agent-loop-surgical-builder.md');
        self::assertFileExists($this->root . '/.agents/agents/agent-loop-code-reviewer.md');
        self::assertFileExists($this->root . '/.cursor/agents/agent-loop-investigator.md');
        self::assertFileExists($this->root . '/.cursor/agents/agent-loop-surgical-builder.md');
        self::assertFileExists($this->root . '/.cursor/agents/agent-loop-code-reviewer.md');
        self::assertFileDoesNotExist($this->root . '/.codex/hooks.json');
        self::assertFileDoesNotExist($this->root . '/.codex/hooks/context.php');
        self::assertFileDoesNotExist($this->root . '/.claude/hooks/context.php');
        self::assertFileDoesNotExist($this->root . '/.claude/settings.json');
        self::assertStringContainsString('executable host hooks were not registered', $result['output']);
    }

    public function testAllWithHooksExplicitlyInstallsCodexAndClaudeHooks(): void
    {
        $result = $this->runCommand(['--agent=all', '--with-hooks']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertFileExists($this->root . '/.codex/hooks.json');
        self::assertFileExists($this->root . '/.codex/hooks/context.php');
        self::assertFileExists($this->root . '/.claude/hooks/context.php');
        self::assertFileExists($this->root . '/.claude/settings.json');
        self::assertStringContainsString('executable host hooks were explicitly requested with --with-hooks', $result['output']);
    }

    public function testUnknownAgentFails(): void
    {
        self::assertSame(1, $this->runCommand(['--agent=nope'])['exit']);
    }

    public function testUnknownOptionFails(): void
    {
        self::assertSame(1, $this->runCommand(['--agent=codex', '--download'])['exit']);
    }

    public function testExtraSubagentsRootMergesSubagents(): void
    {
        mkdir($this->root . '/extra-subagents', 0o775, true);
        file_put_contents(
            $this->root . '/extra-subagents/extra-worker.md',
            "---\nname: extra-worker\ndescription: Extra worker.\n---\n\nWorker prompt.\n",
        );

        $result = $this->runCommand(['--agent=codex', '--extra-subagents-root=extra-subagents']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertFileExists($this->root . '/.codex/agents/agent-loop-investigator.toml');
        self::assertFileExists($this->root . '/.codex/agents/extra-worker.toml');
    }

    public function testDeclaredGitHookPolicyIsActivatedInTheSameRun(): void
    {
        $runner = new ProcessRunner($this->root);
        if ($runner->run(['git', '--version'])['exit_code'] !== 0) {
            self::markTestSkipped('git is not available.');
        }

        $runner->mustRun(['git', 'init', '--quiet']);
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/githooks.json', "{}\n");
        file_put_contents($this->root . '/.gitmessage', "# template\n");

        $result = $this->runCommand(['--agent=codex']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertFileExists($this->root . '/.githooks/pre-commit');
        self::assertSame('.githooks', trim($runner->mustRun(['git', 'config', '--get', 'core.hooksPath'])['stdout']));
        self::assertSame('.gitmessage', trim($runner->mustRun(['git', 'config', '--get', 'commit.template'])['stdout']));
    }

    public function testGitConfigIsLeftAloneWhenTheRepositoryDeclaresNoHookPolicy(): void
    {
        $runner = new ProcessRunner($this->root);
        if ($runner->run(['git', '--version'])['exit_code'] !== 0) {
            self::markTestSkipped('git is not available.');
        }

        $runner->mustRun(['git', 'init', '--quiet']);

        $result = $this->runCommand(['--agent=codex']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertDirectoryDoesNotExist($this->root . '/.githooks');
        self::assertSame(1, $runner->run(['git', 'config', '--get', 'core.hooksPath'])['exit_code']);
    }

    public function testSkipGitConfigInstallsHookFilesWithoutPointingGitAtThem(): void
    {
        $runner = new ProcessRunner($this->root);
        if ($runner->run(['git', '--version'])['exit_code'] !== 0) {
            self::markTestSkipped('git is not available.');
        }

        $runner->mustRun(['git', 'init', '--quiet']);
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/githooks.json', "{}\n");

        $result = $this->runCommand(['--agent=codex', '--skip-git-config']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertFileExists($this->root . '/.githooks/pre-commit');
        self::assertSame(1, $runner->run(['git', 'config', '--get', 'core.hooksPath'])['exit_code']);
    }

    public function testSkipGitConfigLeavesHooksThatGitAlreadyRunsUntouched(): void
    {
        $runner = new ProcessRunner($this->root);
        if ($runner->run(['git', '--version'])['exit_code'] !== 0) {
            self::markTestSkipped('git is not available.');
        }

        $runner->mustRun(['git', 'init', '--quiet']);
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/githooks.json', "{}\n");
        self::assertSame(0, $this->runCommand(['--agent=codex'])['exit']);
        self::assertSame(".githooks\n", $runner->mustRun(['git', 'config', '--get', 'core.hooksPath'])['stdout']);

        // Git runs these files now; an asset install that defers Git integration must not change them.
        file_put_contents($this->root . '/.githooks/pre-commit', "# locally pinned\n", FILE_APPEND);
        $before = (string) file_get_contents($this->root . '/.githooks/pre-commit');

        $result = $this->runCommand(['--agent=codex', '--skip-git-config']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertSame($before, (string) file_get_contents($this->root . '/.githooks/pre-commit'));
        self::assertStringContainsString('left the active Git hooks in .githooks untouched', $result['output']);
        self::assertStringContainsString('setup sync-githooks --hooks-dir=.githooks', $result['output']);
    }

    public function testInstallLeavesAHooksPathThatRunsOtherHooksToTheOwner(): void
    {
        $runner = new ProcessRunner($this->root);
        if ($runner->run(['git', '--version'])['exit_code'] !== 0) {
            self::markTestSkipped('git is not available.');
        }

        $runner->mustRun(['git', 'init', '--quiet']);
        $runner->mustRun(['git', 'config', 'core.hooksPath', '.husky']);
        mkdir($this->root . '/.husky', 0o775, true);
        file_put_contents($this->root . '/.husky/pre-commit', "#!/bin/sh\necho husky\n");
        chmod($this->root . '/.husky/pre-commit', 0o755);
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/githooks.json', "{}\n");

        $result = $this->runCommand(['--agent=codex']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString('left Git hooks untouched: core.hooksPath=.husky runs other executable hooks', $result['output']);
        self::assertSame(".husky\n", $runner->mustRun(['git', 'config', '--get', 'core.hooksPath'])['stdout']);
        self::assertFileDoesNotExist($this->root . '/.githooks/pre-commit');
    }

    public function testDisabledPackageSkillsAndSubagentsViaConfig(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        mkdir($this->root . '/custom-skills/my-skill', 0o775, true);
        file_put_contents(
            $this->root . '/custom-skills/my-skill/SKILL.md',
            "---\nname: my-skill\ndescription: Custom skill.\n---\n\nSkill body.\n",
        );
        mkdir($this->root . '/custom-subagents', 0o775, true);
        file_put_contents(
            $this->root . '/custom-subagents/my-worker.md',
            "---\nname: my-worker\ndescription: Custom worker.\n---\n\nWorker prompt.\n",
        );

        file_put_contents(
            $this->root . '/.agent-loop/init.json',
            json_encode([
                'package_skills' => false,
                'package_subagents' => false,
                'paths' => [
                    'skills_root' => 'custom-skills',
                    'subagents_root' => 'custom-subagents',
                ],
            ], JSON_PRETTY_PRINT),
        );

        $result = $this->runCommand(['--agent=codex']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertFileExists($this->root . '/.codex/skills/my-skill/SKILL.md');
        self::assertFileDoesNotExist($this->root . '/.codex/skills/agent-loop-workflow/SKILL.md');
        self::assertFileExists($this->root . '/.codex/agents/my-worker.toml');
        self::assertFileDoesNotExist($this->root . '/.codex/agents/agent-loop-investigator.toml');
    }

    public function testDisabledPackageSkillsAndSubagentsViaCliFlags(): void
    {
        mkdir($this->root . '/custom-skills/my-skill', 0o775, true);
        file_put_contents(
            $this->root . '/custom-skills/my-skill/SKILL.md',
            "---\nname: my-skill\ndescription: Custom skill.\n---\n\nSkill body.\n",
        );
        mkdir($this->root . '/custom-subagents', 0o775, true);
        file_put_contents(
            $this->root . '/custom-subagents/my-worker.md',
            "---\nname: my-worker\ndescription: Custom worker.\n---\n\nWorker prompt.\n",
        );

        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents(
            $this->root . '/.agent-loop/init.json',
            json_encode([
                'paths' => [
                    'skills_root' => 'custom-skills',
                    'subagents_root' => 'custom-subagents',
                ],
            ], JSON_PRETTY_PRINT),
        );

        $result = $this->runCommand(['--agent=claude', '--no-package-skills', '--no-package-subagents']);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertFileExists($this->root . '/.claude/skills/my-skill/SKILL.md');
        self::assertFileDoesNotExist($this->root . '/.claude/skills/agent-loop-workflow/SKILL.md');
        self::assertFileExists($this->root . '/.claude/agents/my-worker.md');
        self::assertFileDoesNotExist($this->root . '/.claude/agents/agent-loop-investigator.md');
    }

    /**
     * @param list<string> $tokens
     * @return array{exit: int, output: string}
     */
    private function runCommand(array $tokens): array
    {
        ob_start();
        $exit = (new InitInstallAssetsCommand($this->root))->run($tokens);
        $output = (string) ob_get_clean();

        return ['exit' => $exit, 'output' => $output];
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
