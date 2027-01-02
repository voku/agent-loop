<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Dogfood\ProcessRunner;
use voku\AgentLoop\Init\ProjectedCliPaths;
use voku\AgentLoop\Init\RepositoryActivation;
use voku\AgentLoop\PackageResources;

/**
 * @internal
 */
final class RepositoryActivationTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-activation-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testConsumerRepositoryResolvesTheVendorBinary(): void
    {
        $this->writeComposerName('acme/app');

        self::assertSame('vendor/bin/agent-loop', (new RepositoryActivation($this->root))->cliPath());
    }

    public function testPackageCheckoutResolvesItsOwnBinaryBecauseComposerNeverLinksTheRootPackage(): void
    {
        $this->writeComposerName('voku/agent-loop');

        self::assertSame('bin/agent-loop', (new RepositoryActivation($this->root))->cliPath());
    }

    public function testStandaloneInstallProjectsTheCommandOnPath(): void
    {
        $this->writeComposerName('acme/app');
        $activation = new RepositoryActivation($this->root, 'agent-loop');

        self::assertSame('agent-loop', $activation->cliPath());
        self::assertTrue($activation->cliAvailable());
        self::assertSame('[OK] CLI: agent-loop', $activation->cliCheck()->render());
    }

    /** An application starts its standalone by path, while the files of the project call `agent-loop`. */
    public function testAStandaloneOutsidePathSaysHowToLinkIt(): void
    {
        $this->writeComposerName('acme/app');
        $activation = new RepositoryActivation($this->root, 'agent-loop');

        $launcher = '/opt/My App/agent-loop';
        $command = ", for example: mkdir -p ~/.local/bin && ln -sf '/opt/My App/agent-loop' ~/.local/bin/agent-loop";
        $before = ['HOME' => (string) getenv('HOME'), 'PATH' => (string) getenv('PATH')];
        $bin = $this->root . '/.local/bin';
        try {
            putenv('HOME=' . $this->root);
            self::assertNull($activation->linkInstruction(null));
            self::assertStringEndsWith('into a directory on PATH (~/.local/bin is not on PATH yet)' . $command, (string) $activation->linkInstruction($launcher));

            putenv('PATH=' . $bin . PATH_SEPARATOR . $before['PATH']);
            self::assertStringEndsWith('into a directory on PATH' . $command, (string) $activation->linkInstruction($launcher));

            // The link is there, and only PATH is missing: the same command again would change nothing.
            putenv('PATH=' . $before['PATH']);
            mkdir($bin, 0o777, true);
            file_put_contents($bin . '/agent-loop', "#!/bin/sh\n");
            chmod($bin . '/agent-loop', 0o755);
            $said = (string) $activation->linkInstruction($launcher);
            self::assertStringNotContainsString('ln -s', $said);
            self::assertStringEndsWith('export PATH="$HOME/.local/bin:$PATH"', $said);
        } finally {
            foreach ($before as $name => $value) {
                putenv($name . '=' . $value);
            }
        }
    }

    /** The files of a project that installs agent-loop with Composer name that path, so nothing has to be linked. */
    public function testAStandaloneOutsidePathIsNotLinkedForAComposerInstall(): void
    {
        file_put_contents($this->root . '/composer.json', '{"name":"acme/app","require-dev":{"voku/agent-loop":"*"}}');

        self::assertNull((new RepositoryActivation($this->root, 'agent-loop'))->linkInstruction('/opt/app/agent-loop'));
    }

    /** #1562: a standalone run before `composer install` projects the path that install will provide, not the bare command. */
    public function testAStandaloneRunProjectsTheComposerPathOfAProjectThatRequiresAgentLoop(): void
    {
        foreach (['require', 'require-dev'] as $section) {
            file_put_contents($this->root . '/composer.json', json_encode(['name' => 'acme/app', $section => ['voku/agent-loop' => '^0.21']], JSON_THROW_ON_ERROR));
            $activation = new RepositoryActivation($this->root, 'agent-loop');

            self::assertSame('agent-loop', $activation->cliPath(), 'the standalone binary still runs the commands');
            self::assertSame('vendor/bin/agent-loop', $activation->projectedCliPath(), $section);
            self::assertSame(
                "vendor/bin/agent-loop enter\nvendor/bin/agent-recall-compiler compile\n",
                ProjectedCliPaths::of($activation)->apply("vendor/bin/agent-loop enter\nvendor/bin/agent-recall-compiler compile\n"),
            );
        }
    }

    /** A standalone run in a clone without the tool's vendor directory rewrote the tracked files to the bare command. */
    public function testAStandaloneRunProjectsThePathOfAnIsolatedInstall(): void
    {
        file_put_contents($this->root . '/composer.json', '{"name": "acme/legacy"}');
        mkdir($this->root . '/tools/agent-loop', 0o775, true);
        file_put_contents($this->root . '/tools/agent-loop/composer.json', '{"require-dev": {"voku/agent-loop": "^0.29"}}');
        $activation = new RepositoryActivation($this->root, 'agent-loop');

        self::assertSame('agent-loop', $activation->cliPath());
        self::assertSame('tools/agent-loop/vendor/bin/agent-loop', $activation->projectedCliPath());
        self::assertSame('run `composer install --working-dir=tools/agent-loop`', $activation->installInstruction());
        self::assertSame('composer require --dev voku/agent-edit --working-dir=tools/agent-loop', $activation->composerRequireDev('voku/agent-edit'));
        self::assertSame(
            "tools/agent-loop/vendor/bin/agent-learning prepare\ntools/agent-loop/vendor/bin/agent-learning-note publish\n",
            ProjectedCliPaths::of($activation)->apply("vendor/bin/agent-learning prepare\nvendor/bin/agent-learning-note publish\n"),
        );

        mkdir($this->root . '/tools/other', 0o775, true);
        file_put_contents($this->root . '/tools/other/composer.json', '{"require": {"voku/agent-loop": "^0.29"}}');
        self::assertSame('agent-loop', $activation->projectedCliPath(), 'two candidates are no answer');
    }

    public function testAStandaloneOnlyProjectProjectsCommandsThatTheStandaloneHas(): void
    {
        $this->writeComposerName('acme/app');
        $activation = new RepositoryActivation($this->root, 'agent-loop');

        self::assertSame('agent-loop', $activation->projectedCliPath());
        self::assertSame(
            "agent-loop enter\nagent-loop recall compile\nagent-loop learn prepare\nagent-loop learn note publish\nvendor/voku/agent-recall-compiler/resources\n",
            ProjectedCliPaths::of($activation)->apply("vendor/bin/agent-loop enter\nvendor/bin/agent-recall-compiler compile\nvendor/bin/agent-learning prepare\nvendor/bin/agent-learning-note publish\nvendor/voku/agent-recall-compiler/resources\n"),
            'a standalone install has no vendor directory, so a file in one stays as it is written',
        );
    }

    public function testThePackageCheckoutProjectsItsOwnBinaryAndTheVendorRecallCompiler(): void
    {
        $this->writeComposerName('voku/agent-loop');

        foreach ([null, 'agent-loop'] as $standalone) {
            $activation = new RepositoryActivation($this->root, $standalone);
            self::assertSame('bin/agent-loop', $activation->projectedCliPath());
            self::assertSame(
                "bin/agent-loop enter\nvendor/bin/agent-recall-compiler compile\n",
                ProjectedCliPaths::of($activation)->apply("vendor/bin/agent-loop enter\nvendor/bin/agent-recall-compiler compile\n"),
            );
        }
    }

    public function testRepositoryLocalCliWinsOverAStandaloneInstall(): void
    {
        $this->writeComposerName('acme/app');
        mkdir($this->root . '/vendor/bin', 0o775, true);
        file_put_contents($this->root . '/vendor/bin/agent-loop', "#!/usr/bin/env php\n");

        self::assertSame('vendor/bin/agent-loop', (new RepositoryActivation($this->root, 'agent-loop'))->cliPath());
    }

    public function testMissingCliIsReportedAsTheFirstThingToFix(): void
    {
        $this->writeComposerName('acme/app');
        $activation = new RepositoryActivation($this->root);

        self::assertFalse($activation->cliAvailable());
        self::assertStringContainsString(
            '[WARN] CLI: vendor/bin/agent-loop is missing',
            $activation->cliCheck()->render(),
        );

        mkdir($this->root . '/vendor/bin', 0o775, true);
        file_put_contents($this->root . '/vendor/bin/agent-loop', "#!/usr/bin/env php\n");

        $activation = new RepositoryActivation($this->root);
        self::assertTrue($activation->cliAvailable());
        self::assertSame('[OK] CLI: vendor/bin/agent-loop', $activation->cliCheck()->render());
    }

    public function testHookDirectoryDefaultsToTheConsumerConvention(): void
    {
        $activation = new RepositoryActivation($this->root);

        self::assertSame('.githooks', $activation->gitHooksDirectory());
        self::assertSame(
            'vendor/bin/agent-loop setup sync-githooks --hooks-dir=.githooks',
            $activation->syncGitHooksCommand(),
        );
    }

    public function testExistingPackageOwnedHookDirectoryIsMaintainedInsteadOfDuplicated(): void
    {
        $this->writeComposerName('voku/agent-loop');
        $this->writePackageHooks(PackageResources::GIT_HOOKS);
        file_put_contents($this->root . '/.gitmessage', "# template\n");

        $activation = new RepositoryActivation($this->root);

        self::assertSame(PackageResources::GIT_HOOKS, $activation->gitHooksDirectory());
        self::assertSame(
            'bin/agent-loop setup sync-githooks --hooks-dir=' . PackageResources::GIT_HOOKS . ' --commit-template=.gitmessage --adopt-existing',
            $activation->syncGitHooksCommand(),
        );
    }

    public function testAdoptExistingIsDroppedOnceTheHookDirectoryIsManaged(): void
    {
        $this->writePackageHooks('.githooks');
        file_put_contents(
            $this->root . '/.githooks/.agent-loop-manifest.json',
            json_encode(['version' => 1, 'kind' => 'githooks', 'agent' => 'git', 'entries' => []]),
        );

        self::assertSame(
            'vendor/bin/agent-loop setup sync-githooks --hooks-dir=.githooks',
            (new RepositoryActivation($this->root))->syncGitHooksCommand(),
        );
    }

    public function testConfiguredHookPathMustContainCurrentPackageHooks(): void
    {
        $runner = $this->gitRepositoryWithHookPolicy();
        $runner->mustRun(['git', 'config', 'core.hooksPath', '.githooks']);

        self::assertStringContainsString(
            '[WARN] Git hooks: core.hooksPath=.githooks points at a missing directory',
            $this->renderedChecks(new RepositoryActivation($this->root)),
        );

        mkdir($this->root . '/.githooks', 0o775, true);
        file_put_contents($this->root . '/.githooks/pre-commit', "#!/bin/sh\nexit 0\n");
        file_put_contents($this->root . '/.githooks/commit-msg', "#!/bin/sh\nexit 0\n");
        if (DIRECTORY_SEPARATOR === '/') {
            chmod($this->root . '/.githooks/pre-commit', 0o755);
            chmod($this->root . '/.githooks/commit-msg', 0o755);
        }

        self::assertStringContainsString(
            'does not point to executable current agent-loop pre-commit/commit-msg hooks',
            $this->renderedChecks(new RepositoryActivation($this->root)),
        );

        $this->writeCurrentPackageHooks('.githooks');

        self::assertStringContainsString(
            '[OK] Git hooks: active via core.hooksPath=.githooks',
            $this->renderedChecks(new RepositoryActivation($this->root)),
        );
    }

    public function testCurrentPackageHookMustRemainExecutableOnPosix(): void
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            self::markTestSkipped('POSIX execute bits are not used on this platform.');
        }

        $runner = $this->gitRepositoryWithHookPolicy();
        $runner->mustRun(['git', 'config', 'core.hooksPath', '.githooks']);
        $this->writeCurrentPackageHooks('.githooks');
        self::assertTrue(chmod($this->root . '/.githooks/pre-commit', 0o644));

        self::assertStringContainsString(
            'does not point to executable current agent-loop pre-commit/commit-msg hooks',
            $this->renderedChecks(new RepositoryActivation($this->root)),
        );

        self::assertTrue(chmod($this->root . '/.githooks/pre-commit', 0o755));
        self::assertStringContainsString(
            '[OK] Git hooks: active via core.hooksPath=.githooks',
            $this->renderedChecks(new RepositoryActivation($this->root)),
        );
    }

    public function testCommitTemplateMustPointToRepositoryGitmessage(): void
    {
        $runner = $this->gitRepositoryWithHookPolicy();
        file_put_contents($this->root . '/.gitmessage', "# expected\n");
        file_put_contents($this->root . '/other-message', "# other\n");
        $runner->mustRun(['git', 'config', 'commit.template', 'other-message']);

        self::assertStringContainsString(
            '[WARN] Commit template: commit.template=other-message does not point to .gitmessage',
            $this->renderedChecks(new RepositoryActivation($this->root)),
        );

        $runner->mustRun(['git', 'config', 'commit.template', '.gitmessage']);
        self::assertStringContainsString(
            '[OK] Commit template: active via commit.template=.gitmessage',
            $this->renderedChecks(new RepositoryActivation($this->root)),
        );
    }

    public function testPackageCheckoutRemediationNamesItsRealCliAndTrackedHookDirectory(): void
    {
        $this->writeComposerName('voku/agent-loop');
        $runner = $this->gitRepositoryWithHookPolicy();
        $this->writePackageHooks(PackageResources::GIT_HOOKS);
        file_put_contents($this->root . '/.gitmessage', "# template\n");

        $rendered = $this->renderedChecks(new RepositoryActivation($this->root));
        self::assertStringContainsString(
            'run bin/agent-loop setup sync-githooks --hooks-dir=' . PackageResources::GIT_HOOKS . ' --commit-template=.gitmessage --adopt-existing',
            $rendered,
        );
        self::assertStringNotContainsString('vendor/bin/agent-loop setup sync-githooks', $rendered);
    }

    public function testRepositoryWithoutGitHookPolicyReportsNoGitIntegration(): void
    {
        $runner = new ProcessRunner($this->root);
        if ($runner->run(['git', '--version'])['exit_code'] !== 0) {
            self::markTestSkipped('git is not available.');
        }

        $runner->mustRun(['git', 'init', '--quiet']);

        self::assertSame('', $this->renderedChecks(new RepositoryActivation($this->root)));
    }

    public function testCommitRuleExamplesThatBehaveAsDeclaredAreReportedAsOk(): void
    {
        $this->gitRepositoryWithHookPolicy();
        $this->writeCommitRules(['Fixed things'], ["fix: add a check\n\nWHY:\n- A concrete reason for the change.\n"]);

        self::assertStringContainsString(
            '[OK] Git hook rules: 1 pass and 1 fail example(s) behave as declared',
            $this->renderedChecks(new RepositoryActivation($this->root)),
        );
    }

    public function testCommitRuleExamplesThatDriftAreReportedWithTheVerifyCommand(): void
    {
        $this->gitRepositoryWithHookPolicy();
        // A valid message listed as one the rules must reject: the rules and their example disagree.
        $this->writeCommitRules(["fix: add a check\n\nWHY:\n- A concrete reason for the change.\n"], []);

        $rendered = $this->renderedChecks(new RepositoryActivation($this->root));

        self::assertStringContainsString('[WARN] Git hook rules: 1 example(s) do not behave as declared', $rendered);
        self::assertStringContainsString('fail example #1 is accepted: "fix: add a check"', $rendered);
        self::assertStringContainsString('vendor/bin/agent-loop githooks verify', $rendered);
    }

    public function testCommitRulesWithoutExamplesAddNoRuleLine(): void
    {
        $this->gitRepositoryWithHookPolicy();

        self::assertStringNotContainsString('Git hook rules:', $this->renderedChecks(new RepositoryActivation($this->root)));
    }

    public function testDeclaredPostCommitChecksWarnUntilTheManagedHookIsInstalled(): void
    {
        $this->gitRepositoryWithHookPolicy();
        file_put_contents($this->root . '/.agent-loop/githooks.json', (string) json_encode([
            'post_commit' => ['checks' => [['name' => 'objects', 'command' => 'true']]],
        ], \JSON_THROW_ON_ERROR));
        $activation = new RepositoryActivation($this->root);

        // An install from before the wrapper existed: nothing at the hook path.
        self::assertStringContainsString('post_commit checks are declared but .githooks/post-commit is not installed, so they never run', $this->renderedChecks($activation));

        // A project's own kept hook: the advice must converge, not just repeat sync.
        mkdir($this->root . '/.githooks', 0o775, true);
        file_put_contents($this->root . '/.githooks/post-commit', "#!/usr/bin/env bash\necho hand-written\n");
        $kept = $this->renderedChecks($activation);
        self::assertStringContainsString('is not the managed hook, so they never run; move its commands to post_commit.checks, delete it, then run', $kept);

        copy(\voku\AgentLoop\PackageResources::gitHooksRoot() . '/post-commit', $this->root . '/.githooks/post-commit');
        self::assertStringContainsString('Git hooks: post-commit runs 1 post_commit check(s)', $this->renderedChecks($activation));
    }

    public function testAProjectWithoutPostCommitChecksIsNeverFlaggedForItsOwnHook(): void
    {
        $this->gitRepositoryWithHookPolicy();
        mkdir($this->root . '/.githooks', 0o775, true);
        file_put_contents($this->root . '/.githooks/post-commit', "#!/usr/bin/env bash\necho hand-written\n");

        self::assertStringNotContainsString('post_commit', $this->renderedChecks(new RepositoryActivation($this->root)));
    }

    public function testAnInvalidPostCommitEntryIsShownInStatus(): void
    {
        $this->gitRepositoryWithHookPolicy();
        file_put_contents($this->root . '/.agent-loop/githooks.json', (string) json_encode([
            'post_commit' => ['checks' => [['name' => 'lint', 'type' => 'php-lint']]],
        ], \JSON_THROW_ON_ERROR));

        self::assertStringContainsString('post_commit is invalid, so no post_commit check runs', $this->renderedChecks(new RepositoryActivation($this->root)));
    }

    /**
     * @param list<string> $fail messages the rules must reject
     * @param list<string> $pass messages the rules must accept
     */
    private function writeCommitRules(array $fail, array $pass): void
    {
        file_put_contents(
            $this->root . '/.agent-loop/githooks.json',
            json_encode([
                'commit_msg' => [
                    'header_pattern' => '/^(feat|fix): .+$/',
                    'required_section' => 'WHY',
                    'examples' => ['pass' => $pass, 'fail' => $fail],
                ],
            ], \JSON_THROW_ON_ERROR),
        );
    }

    private function gitRepositoryWithHookPolicy(): ProcessRunner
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

        return $runner;
    }

    private function renderedChecks(RepositoryActivation $activation): string
    {
        $lines = [];
        foreach ($activation->localGitIntegrationChecks() as $check) {
            $lines[] = $check->render();
        }

        return implode("\n", $lines);
    }

    private function writeComposerName(string $name): void
    {
        file_put_contents(
            $this->root . '/composer.json',
            json_encode(['name' => $name], \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES),
        );
    }

    private function writePackageHooks(string $directory): void
    {
        if (!is_dir($this->root . '/' . $directory . '/lib')) {
            mkdir($this->root . '/' . $directory . '/lib', 0o775, true);
        }
        file_put_contents($this->root . '/' . $directory . '/lib/agent-loop-hooks.sh', "#!/usr/bin/env bash\n");
        file_put_contents($this->root . '/' . $directory . '/pre-commit', "#!/usr/bin/env bash\n");
    }

    private function writeCurrentPackageHooks(string $directory): void
    {
        $target = $this->root . '/' . $directory;
        if (!is_dir($target . '/lib')) {
            mkdir($target . '/lib', 0o775, true);
        }

        $source = PackageResources::gitHooksRoot();
        self::assertTrue(copy($source . '/lib/agent-loop-hooks.sh', $target . '/lib/agent-loop-hooks.sh'));
        foreach (['pre-commit', 'commit-msg'] as $hook) {
            self::assertTrue(copy($source . '/' . $hook, $target . '/' . $hook));
            if (DIRECTORY_SEPARATOR === '/') {
                self::assertTrue(chmod($target . '/' . $hook, 0o755));
            }
        }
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

                continue;
            }

            unlink($item->getPathname());
        }

        rmdir($path);
    }
}
