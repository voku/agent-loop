<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use InvalidArgumentException;
use voku\AgentLoop\Cli\PrintedCommands;
use voku\AgentLoop\GitHooks\CommitMessageExamples;
use voku\AgentLoop\GitHooks\GitHookConfig;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\PackageResources;
use voku\AgentLoop\PathResolver;

/**
 * Resolves how agent-loop is actually activated in this repository.
 *
 * Printed activation instructions must describe the repository in front of the
 * agent, not a hypothetical Composer consumer. The root package uses
 * bin/agent-loop and its tracked resources/githooks/ directory; consumers normally use
 * vendor/bin/agent-loop and .githooks/. Consumers whose PHP floor cannot host
 * agent-loop may install it as an isolated Composer tool below tools/.
 * The standalone distribution runs from agent-loop.phar with no repository-local
 * CLI at all; it is installed on PATH as `agent-loop`.
 */
final readonly class RepositoryActivation
{
    /** @var list<string> */
    private const array HOOK_DIRECTORY_CANDIDATES = ['.githooks', PackageResources::GIT_HOOKS];

    private const string HOOK_POLICY_FILE = '.agent-loop/githooks.json';

    private const string COMMIT_TEMPLATE_FILE = '.gitmessage';

    /** One entry that only the package-owned hook set installs. */
    private const string HOOK_MARKER_ENTRY = 'lib/agent-loop-hooks.sh';

    /** The name of the program itself: what a standalone install is called on PATH. */
    public const string STANDALONE_COMMAND = 'agent-loop';

    private ?string $standaloneCommand;

    /**
     * @param string|null $standaloneCommand the command of a standalone (PHAR) install;
     *                                       null detects whether this process runs from one
     */
    public function __construct(private string $rootPath, ?string $standaloneCommand = null)
    {
        $this->standaloneCommand = $standaloneCommand ?? self::runningStandaloneCommand();
    }

    public function cliPath(): string
    {
        $expected = $this->isRootPackage() ? 'bin/agent-loop' : 'vendor/bin/agent-loop';
        if (is_file($this->absolute($expected))) {
            return $expected;
        }

        $alternative = $expected === 'bin/agent-loop' ? 'vendor/bin/agent-loop' : 'bin/agent-loop';
        if (is_file($this->absolute($alternative))) {
            return $alternative;
        }

        // A repository-local CLI always wins, so a Composer install keeps its own paths.
        return $this->isolatedToolCliPath() ?? $this->runningCliPath() ?? $this->standaloneCommand ?? $expected;
    }

    /**
     * The CLI path written into tracked project assets (skills, subagents, the instruction router), as opposed to
     * {@see cliPath()}, the command that runs here and now (#1562). A project whose composer.json declares
     * voku/agent-loop, or that of one folder below tools/, gets the path its Composer install provides, even when that
     * install has not run yet and the standalone binary does the projecting; otherwise a standalone run in a fresh clone would rewrite tracked
     * assets to the bare command and the next Composer-side sync would rewrite them back.
     */
    public function projectedCliPath(): string
    {
        $cliPath = $this->cliPath();
        if ($cliPath !== $this->standaloneCommand) {
            return $cliPath;
        }
        if (self::declaresAgentLoop($this->composerManifest('composer.json'))) {
            return $this->isRootPackage() ? 'bin/agent-loop' : 'vendor/bin/agent-loop';
        }
        $tools = [];
        foreach (glob($this->absolute('tools/*/composer.json')) ?: [] as $manifest) {
            $manifest = PathResolver::relativeTo($this->rootPath, $manifest);
            if (self::declaresAgentLoop($this->composerManifest($manifest))) {
                $tools[] = dirname($manifest) . '/vendor/bin/agent-loop';
            }
        }

        return count($tools) === 1 ? $tools[0] : $cliPath;
    }

    public function cliAvailable(): bool
    {
        $cliPath = $this->cliPath();

        return $cliPath === $this->standaloneCommand || is_file($this->absolute($cliPath));
    }

    public function cliCheck(): InitCheckResult
    {
        if ($this->cliAvailable()) {
            $link = $this->linkInstruction(self::launcherOutsidePath());

            return $link === null ? InitCheckResult::ok('CLI: ' . $this->cliPath()) : InitCheckResult::warn('CLI: ' . $link);
        }

        return InitCheckResult::warn(
            'CLI: ' . $this->cliPath() . ' is missing; install the Composer dependencies before running any other setup command',
        );
    }

    public function declaresGitHookPolicy(): bool
    {
        return is_file($this->absolute(self::HOOK_POLICY_FILE));
    }

    public function declaresCommitTemplate(): bool
    {
        return is_file($this->absolute(self::COMMIT_TEMPLATE_FILE));
    }

    public function gitHooksDirectory(): string
    {
        foreach (self::HOOK_DIRECTORY_CANDIDATES as $candidate) {
            if (is_file($this->absolute($candidate . '/' . self::HOOK_MARKER_ENTRY))) {
                return $candidate;
            }
        }

        return self::HOOK_DIRECTORY_CANDIDATES[0];
    }

    /** @return list<string> */
    public function syncGitHooksTokens(): array
    {
        $hooksDirectory = $this->gitHooksDirectory();
        $tokens = ['--hooks-dir=' . $hooksDirectory];

        if ($this->declaresCommitTemplate()) {
            $tokens[] = '--commit-template=' . self::COMMIT_TEMPLATE_FILE;
        }

        if ($this->hasUnmanagedHookFiles($hooksDirectory)) {
            $tokens[] = '--adopt-existing';
        }

        return $tokens;
    }

    /** {@see cliPath()} as the first word of a shell command. The path itself is for a file check or a process without a shell. */
    public function command(): string
    {
        return PrintedCommands::shellWord($this->cliPath());
    }

    /** @return non-empty-string */
    public function syncGitHooksCommand(): string
    {
        return $this->command() . ' ' . implode(' ', ['setup', 'sync-githooks', ...$this->syncGitHooksTokens()]);
    }

    /**
     * Without a declared hook policy only the commit template is agent-loop's to
     * set; sync-githooks would also move core.hooksPath (and refuses when other
     * hooks run), so the template gets its own exact command.
     *
     * @return non-empty-string
     */
    public function commitTemplateRepairCommand(): string
    {
        return $this->declaresGitHookPolicy()
            ? $this->syncGitHooksCommand()
            : 'git config commit.template ' . self::COMMIT_TEMPLATE_FILE;
    }

    public function installAssetsCommand(): string
    {
        return $this->command() . ' setup install-assets --agent=<' . implode('|', InitAgent::canonicalNames()) . '>'
            . $this->installAssetsGitSuffix();
    }

    /**
     * Installing host assets and registering Git hooks are separate steps with
     * separate effects. When the repository declares a hook policy, a printed
     * asset step therefore carries --skip-git-config, and the Git step is named
     * on its own as {@see syncGitHooksCommand()}.
     */
    public function installAssetsGitSuffix(): string
    {
        return $this->declaresGitHookPolicy() ? ' --skip-git-config' : '';
    }

    /**
     * The effective core.hooksPath, or null when it is unset.
     */
    public function configuredHooksPath(): ?string
    {
        $value = GitWorkTree::configPathValue($this->absolute(''), 'core.hooksPath');

        return $value === null || trim($value) === '' ? null : trim($value);
    }

    /**
     * Whether Git runs other executable hooks now, from core.hooksPath or, when
     * it is unset, from the Git directory's hooks/ (where CaptainHook, GrumPHP,
     * pre-commit and husky v4 install). Pointing core.hooksPath at $hooksDir
     * would silently disable them, so that is the repository owner's decision,
     * not a sync side effect. A missing directory, Git's `.sample` files and an
     * older agent-loop hook directory do not count.
     */
    public function hooksPathRunsOtherHooks(string $hooksDir): bool
    {
        if ($this->hooksPathPointsTo($hooksDir)) {
            return false;
        }
        $directory = $this->liveHooksDirectory();
        if ($directory === null || !is_dir($directory)) {
            return false;
        }
        // An older agent-loop hook directory migrates automatically, but only the
        // entries its own manifest records; any other executable hook there is
        // still someone else's.
        $packageOwned = is_file($directory . '/' . self::HOOK_MARKER_ENTRY) ? $this->manifestEntries($directory) : [];
        foreach (scandir($directory) ?: [] as $entry) {
            $path = $directory . '/' . $entry;
            if ($entry[0] === '.' || str_ends_with($entry, '.sample') || !is_file($path) || in_array($entry, $packageOwned, true)) {
                continue;
            }
            // Windows has no execute bit for extensionless hook scripts.
            if (DIRECTORY_SEPARATOR === '\\' || is_executable($path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The owner decision when other hooks run, naming an exit for each answer
     * so an obeyed host-status converges either way.
     *
     * @return non-empty-string
     */
    public function otherHooksDecision(?string $hooksDir = null): string
    {
        $hooksDir ??= $this->gitHooksDirectory();
        $configured = $this->configuredHooksPath();
        $where = $configured === null
            ? 'core.hooksPath is unset, so Git runs the executable hooks in ' . (GitWorkTree::gitPath($this->absolute(''), 'hooks') ?? '.git/hooks')
            : 'core.hooksPath=' . $configured . ' runs other executable hooks';

        return $where . '; pointing core.hooksPath at ' . $hooksDir . ' would disable them. '
            . 'Whose hooks run is the repository owner\'s decision: either review them, then run git config core.hooksPath ' . $hooksDir
            . ' and ' . ($hooksDir === $this->gitHooksDirectory() ? $this->syncGitHooksCommand() : $this->command() . ' setup sync-githooks --hooks-dir=' . $hooksDir)
            . '; or keep them and remove ' . self::HOOK_POLICY_FILE . ' so this repository stops declaring agent-loop Git hooks';
    }

    /** @return list<string> entry names an agent-loop hook manifest in $directory records */
    private function manifestEntries(string $directory): array
    {
        $manifest = $directory . '/.agent-loop-manifest.json';
        $decoded = is_file($manifest) ? json_decode((string) file_get_contents($manifest), true) : null;
        $entries = is_array($decoded) && is_array($decoded['entries'] ?? null) ? $decoded['entries'] : [];

        $names = [];
        foreach ($entries as $entry) {
            $name = is_array($entry) ? ($entry['path'] ?? $entry['name'] ?? null) : $entry;
            if (is_string($name)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /** Absolute directory Git takes hooks from now. */
    private function liveHooksDirectory(): ?string
    {
        $configured = $this->configuredHooksPath();
        $path = $configured ?? GitWorkTree::gitPath($this->absolute(''), 'hooks');
        if ($path === null || trim($path) === '') {
            return null;
        }
        $path = rtrim(str_replace('\\', '/', trim($path)), '/');

        return $this->isAbsolutePath($path) ? $path : $this->absolute($path);
    }

    private function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('#^[A-Za-z]:/#', $path) === 1;
    }

    /**
     * Whether Git already runs hooks from $hooksDir, so writing files there
     * changes hooks that execute on the next commit.
     */
    public function hooksPathPointsTo(string $hooksDir): bool
    {
        $configured = $this->configuredHooksPath();
        if ($configured === null) {
            return false;
        }
        $normalize = static function (string $path): string {
            $path = rtrim($path, '/');

            return str_starts_with($path, './') ? substr($path, 2) : $path;
        };
        $configured = str_replace('\\', '/', $configured);
        $configuredAbsolute = $this->isAbsolutePath($configured) ? $configured : $this->absolute($normalize($configured));
        $targetAbsolute = $this->absolute($normalize($hooksDir));
        $configuredReal = realpath($configuredAbsolute);
        $targetReal = realpath($targetAbsolute);
        if ($configuredReal !== false && $targetReal !== false) {
            return $configuredReal === $targetReal;
        }

        return rtrim($configuredAbsolute, '/') === rtrim($targetAbsolute, '/');
    }

    /**
     * Configuration, current package content, and executable readiness are one
     * activation fact. This deliberately does not claim that Git executed a hook.
     *
     * @return list<InitCheckResult>
     */
    public function localGitIntegrationChecks(): array
    {
        $root = $this->absolute('');
        if (!GitWorkTree::detected($root)) {
            return [];
        }

        $results = [];
        if ($this->declaresGitHookPolicy()) {
            $results[] = $this->hookPathCheck();

            $examplesCheck = $this->commitMessageExamplesCheck();
            if ($examplesCheck !== null) {
                $results[] = $examplesCheck;
            }

            $postCommitCheck = $this->postCommitCheck();
            if ($postCommitCheck !== null) {
                $results[] = $postCommitCheck;
            }
        }

        if ($this->declaresCommitTemplate()) {
            $template = GitWorkTree::configValue($root, 'commit.template');
            if ($template === null || $template === '') {
                $results[] = InitCheckResult::warn(
                    'Commit template: ' . self::COMMIT_TEMPLATE_FILE
                    . ' exists but commit.template is unset; run ' . $this->commitTemplateRepairCommand(),
                );
            } elseif (!$this->configuredFileMatches($template, self::COMMIT_TEMPLATE_FILE)) {
                $results[] = InitCheckResult::warn(
                    'Commit template: commit.template=' . $template
                    . ' does not point to ' . self::COMMIT_TEMPLATE_FILE . '; run ' . $this->commitTemplateRepairCommand(),
                );
            } else {
                $results[] = InitCheckResult::ok('Commit template: active via commit.template=' . $template);
            }
        }

        return $results;
    }

    /**
     * Installed and current hooks can still enforce the wrong rules; the examples declared next to the rules
     * prove the opposite. Nothing is reported for a project that declares none.
     */
    private function commitMessageExamplesCheck(): ?InitCheckResult
    {
        try {
            $examples = new CommitMessageExamples(GitHookConfig::load($this->absolute('')));
        } catch (InvalidArgumentException $exception) {
            return InitCheckResult::warn('Git hook rules: ' . $exception->getMessage());
        }

        if (!$examples->declared()) {
            return null;
        }

        $problems = $examples->problems();
        if ($problems === []) {
            return InitCheckResult::ok(
                'Git hook rules: ' . $examples->passCount() . ' pass and ' . $examples->failCount()
                . ' fail example(s) behave as declared',
            );
        }

        return InitCheckResult::warn(
            'Git hook rules: ' . count($problems) . ' example(s) do not behave as declared (first: ' . $problems[0]
            . '); run ' . $this->command() . ' githooks verify',
        );
    }

    /**
     * Declared post_commit checks run only through the managed post-commit wrapper. Without it (an
     * install from before the wrapper existed, or a project's own kept hook) they silently never
     * run. Nothing is reported for a project that declares none.
     */
    private function postCommitCheck(): ?InitCheckResult
    {
        $config = null;
        try {
            $config = GitHookConfig::load($this->absolute(''));
        } catch (InvalidArgumentException) {
            // commitMessageExamplesCheck() already reports an unreadable hook config.
        }
        if ($config === null) {
            return null;
        }
        if ($config->postCommitError !== null) {
            return InitCheckResult::warn('Git hooks: post_commit is invalid, so no post_commit check runs: ' . $config->postCommitError);
        }
        if ($config->postCommitChecks === []) {
            return null;
        }

        $hooksDirectory = $this->gitHooksDirectory();
        $installed = $this->absolute($hooksDirectory . '/post-commit');
        $bundled = PackageResources::gitHooksRoot() . '/post-commit';
        if (is_file($installed) && is_file($bundled) && file_get_contents($installed) === file_get_contents($bundled)) {
            return InitCheckResult::ok('Git hooks: post-commit runs ' . count($config->postCommitChecks) . ' post_commit check(s)');
        }
        if (!is_file($installed)) {
            return InitCheckResult::warn(
                'Git hooks: post_commit checks are declared but ' . $hooksDirectory . '/post-commit is not installed, so they never run; run '
                . $this->syncGitHooksCommand(),
            );
        }

        // Sync deliberately keeps a project's own post-commit, so repeating it alone never converges.
        return InitCheckResult::warn(
            'Git hooks: post_commit checks are declared but ' . $hooksDirectory . '/post-commit is not the managed hook, so they never run;'
            . ' move its commands to post_commit.checks, delete it, then run ' . $this->syncGitHooksCommand(),
        );
    }

    /**
     * What to do when Git runs no commit hook at all, so that nobody applies the declared commit rules. Null when it
     * runs one, also an older or a project's own: that one may apply them, and `setup doctor` reports its state.
     */
    public function uncheckedCommitRules(): ?string
    {
        if (!$this->declaresGitHookPolicy() || !GitWorkTree::detected($this->absolute(''))) {
            return null;
        }
        $live = $this->liveHooksDirectory();
        foreach ($live === null ? [] : ['commit-msg', 'pre-commit'] as $hook) {
            // Windows has no execute bit for extensionless hook scripts.
            if (is_file($live . '/' . $hook) && (DIRECTORY_SEPARATOR === '\\' || is_executable($live . '/' . $hook))) {
                return null;
            }
        }

        return 'Nothing checks your commits against ' . self::HOOK_POLICY_FILE . ' in this checkout. ' . $this->hookPathCheck()->message()
            . '. Do this after `finish` and before you commit: files that it writes are outside the scope of this task.';
    }

    private function hookPathCheck(): InitCheckResult
    {
        $hooksPath = GitWorkTree::configValue($this->absolute(''), 'core.hooksPath');
        if ($hooksPath === null || $hooksPath === '') {
            if ($this->hooksPathRunsOtherHooks($this->gitHooksDirectory())) {
                return InitCheckResult::warn('Git hooks: ' . $this->otherHooksDecision());
            }

            return InitCheckResult::warn(
                'Git hooks: project policy exists but core.hooksPath is unset; run ' . $this->syncGitHooksCommand(),
            );
        }

        $configuredDirectory = PathResolver::join($this->absolute(''), $hooksPath);
        if (!is_dir($configuredDirectory)) {
            return InitCheckResult::warn(
                'Git hooks: core.hooksPath=' . $hooksPath
                . ' points at a missing directory; run ' . $this->syncGitHooksCommand(),
            );
        }

        if ($this->hooksPathRunsOtherHooks($this->gitHooksDirectory()) && !$this->pointsToExecutableCurrentAgentLoopHooks($configuredDirectory)) {
            return InitCheckResult::warn('Git hooks: ' . $this->otherHooksDecision());
        }

        if (!$this->pointsToExecutableCurrentAgentLoopHooks($configuredDirectory)) {
            return InitCheckResult::warn(
                'Git hooks: core.hooksPath=' . $hooksPath
                . ' does not point to executable current agent-loop pre-commit/commit-msg hooks; run '
                . $this->syncGitHooksCommand(),
            );
        }

        return InitCheckResult::ok('Git hooks: active via core.hooksPath=' . $hooksPath);
    }

    private function pointsToExecutableCurrentAgentLoopHooks(string $configuredDirectory): bool
    {
        $packageHooksRoot = PackageResources::gitHooksRoot();

        foreach (['pre-commit', 'commit-msg'] as $hook) {
            $sourcePath = $packageHooksRoot . '/' . $hook;
            $installedPath = rtrim($configuredDirectory, '/') . '/' . $hook;
            if (!is_file($sourcePath) || !is_file($installedPath)) {
                return false;
            }

            $source = file_get_contents($sourcePath);
            $installed = file_get_contents($installedPath);
            if (!is_string($source) || !is_string($installed) || $source !== $installed) {
                return false;
            }

            if (DIRECTORY_SEPARATOR === '/' && !is_executable($installedPath)) {
                return false;
            }
        }

        return true;
    }

    private function configuredFileMatches(string $configuredPath, string $expectedPath): bool
    {
        $configured = realpath(PathResolver::join($this->absolute(''), $configuredPath));
        $expected = realpath($this->absolute($expectedPath));
        if (!is_string($configured) || !is_string($expected)) {
            return false;
        }

        return str_replace('\\', '/', $configured) === str_replace('\\', '/', $expected);
    }

    private function hasUnmanagedHookFiles(string $hooksDirectory): bool
    {
        $target = $this->absolute($hooksDirectory);
        if (!is_file($target . '/' . self::HOOK_MARKER_ENTRY)) {
            return false;
        }

        return !is_file($target . '/' . InitSyncManifest::fileName());
    }

    private static function runningStandaloneCommand(): ?string
    {
        if (!class_exists(\Phar::class, false) || \Phar::running(false) === '') {
            return null;
        }

        return self::STANDALONE_COMMAND;
    }

    /** The path of the standalone launcher that runs now, when its name is not a command on PATH. */
    public static function launcherOutsidePath(): ?string
    {
        if (self::runningStandaloneCommand() === null) {
            return null;
        }
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            if ($directory !== '' && is_executable($directory . '/' . self::STANDALONE_COMMAND)) {
                return null;
            }
        }
        $launcher = dirname(\Phar::running(false)) . '/' . self::STANDALONE_COMMAND;

        return is_executable($launcher) ? $launcher : null;
    }

    /**
     * How the plain name becomes a command, when the files of the project call it and only the path of the launcher runs.
     *
     * @param string|null $launcher what {@see launcherOutsidePath()} found
     *
     * @return non-empty-string|null
     */
    public function linkInstruction(?string $launcher): ?string
    {
        if ($launcher === null || $this->projectedCliPath() !== self::STANDALONE_COMMAND) {
            return null;
        }

        $missing = self::STANDALONE_COMMAND . ' is no command in this shell, but the instructions for the agents and the Git hooks of this project call it by that name.';
        $directory = rtrim((string) getenv('HOME'), '/') . '/.local/bin';
        $onPath = in_array($directory, explode(PATH_SEPARATOR, (string) getenv('PATH')), true);
        if (!$onPath && is_executable($directory . '/' . self::STANDALONE_COMMAND)) {
            return $missing . ' ~/.local/bin has it and is not on PATH. Add this line to the profile of your shell and start a new one: export PATH="$HOME/.local/bin:$PATH"';
        }

        // -f: a link that is there already leads nowhere, or the name would be a command.
        return $missing . ' Link it into a directory on PATH' . ($onPath ? '' : ' (~/.local/bin is not on PATH yet)')
            . ', for example: mkdir -p ~/.local/bin && ln -sf ' . PrintedCommands::shellWord($launcher) . ' ~/.local/bin/' . self::STANDALONE_COMMAND;
    }

    /** How a fresh clone gets the CLI that the project files name. */
    public function installInstruction(): string
    {
        $cliPath = $this->projectedCliPath();

        return match (true) {
            $cliPath === self::STANDALONE_COMMAND => 'install it as https://github.com/voku/agent-loop/blob/main/docs/standalone.md says',
            str_ends_with($cliPath, '/vendor/bin/agent-loop') => 'run `composer install --working-dir=' . dirname($cliPath, 3) . '`',
            default => 'run `composer install`',
        };
    }

    /** The Composer command that adds a package where agent-loop itself is installed. */
    public function composerRequireDev(string $package): string
    {
        $cliPath = $this->projectedCliPath();

        return 'composer require --dev ' . $package
            . (str_ends_with($cliPath, '/vendor/bin/agent-loop') ? ' --working-dir=' . dirname($cliPath, 3) : '');
    }

    /**
     * The program that runs now, when it was started from a folder of this project that no rule above knows, such as
     * a shared tools/vendor/bin. What is running exists, which a guess does not.
     */
    private function runningCliPath(): ?string
    {
        $script = $_SERVER['argv'][0] ?? null;
        if (!is_string($script) || basename($script) !== 'agent-loop' || !is_file($script)) {
            return null;
        }
        $directory = realpath(dirname($script));
        $root = realpath($this->rootPath);

        if (!is_string($directory) || !is_string($root) || !str_starts_with($directory . '/', $root . '/')) {
            return null;
        }

        // In the root itself the bare name would mean the program on PATH.
        return $directory === $root ? './agent-loop' : substr($directory . '/agent-loop', strlen($root) + 1);
    }

    /** The absolute directory of the Composer project that only installs agent-loop, such as tools/agent-loop, or null. */
    public static function toolDirectory(string $rootPath): ?string
    {
        $cliPath = (new self($rootPath))->isolatedToolCliPath();

        return $cliPath === null ? null : PathResolver::join($rootPath, dirname($cliPath, 3));
    }

    private function isolatedToolCliPath(): ?string
    {
        $matches = glob($this->absolute('tools/*/vendor/bin/agent-loop'));
        if (!is_array($matches)) {
            return null;
        }

        $matches = array_values(array_filter($matches, is_file(...)));
        if (count($matches) !== 1) {
            return null;
        }

        return PathResolver::relativeTo($this->rootPath, $matches[0]);
    }

    private function isRootPackage(): bool
    {
        return ($this->composerManifest('composer.json')['name'] ?? null) === 'voku/agent-loop';
    }

    /**
     * Whether a composer.json is voku/agent-loop itself or requires it, in `require` or `require-dev`.
     *
     * @param array<mixed> $manifest
     */
    private static function declaresAgentLoop(array $manifest): bool
    {
        if (($manifest['name'] ?? null) === 'voku/agent-loop') {
            return true;
        }
        foreach (['require', 'require-dev'] as $section) {
            $requirements = $manifest[$section] ?? null;
            if (is_array($requirements) && array_key_exists('voku/agent-loop', $requirements)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<mixed> the decoded composer.json, or an empty array when it is missing or unreadable */
    private function composerManifest(string $relativePath): array
    {
        $composerFile = $this->absolute($relativePath);
        if (!is_file($composerFile)) {
            return [];
        }

        $content = file_get_contents($composerFile);
        if (!is_string($content)) {
            return [];
        }

        $decoded = json_decode($content, true);

        return is_array($decoded) ? $decoded : [];
    }

    private function absolute(string $relativePath): string
    {
        $root = rtrim($this->rootPath, '/');

        return $relativePath === '' ? $root : $root . '/' . $relativePath;
    }
}
