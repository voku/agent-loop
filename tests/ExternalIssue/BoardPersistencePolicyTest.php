<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\ExternalIssue;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\GitWorkTree;

/** Runs the real board commands with a stub tracker and a fake `gh` that answers who can read a repository. */
final class BoardPersistencePolicyTest extends TestCase
{
    private const string SECRET = 'Internal steps to reproduce';

    private const string BOARD = 'git.example.com/team/board';

    private const string BOARD_ADDRESS = 'https://me:t0ken@git.example.com/team/board.git';

    /** Everything that copies issue text into card files. */
    private const array COPY_OPTIONS = ['--refresh-briefs', '--refresh-summaries'];

    private string $base = '';

    private string $root = '';

    private string $system = 'jira';

    private string $text = self::SECRET;

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('The fake gh is a shell script.');
        }
        $this->base = sys_get_temp_dir() . '/agent_loop_persistence_' . bin2hex(random_bytes(6));
        $this->root = $this->base . '/project';
        mkdir($this->root . '/todo/cards', 0o777, true);
        mkdir($this->root . '/.agent-loop');
        mkdir($this->root . '/private');
        mkdir($this->base . '/bin');
        mkdir($this->base . '/outside');
        file_put_contents($this->root . '/.gitignore', "/private/\n");
        // Repositories GitHub knows, by endpoint; anything else answers 404 as GitHub does for a hidden one.
        file_put_contents($this->base . '/bin/gh', <<<'SH'
            #!/bin/sh
            echo "$@" >> "$0.log"
            for endpoint; do :; done
            case "$endpoint" in
              repos/acme/public|repos/acme/open) echo "{\"html_url\":\"https://github.com/acme/x\",\"visibility\":\"public\",\"private\":false}" ;;
              repos/acme/board|repos/acme/shop) echo "{\"html_url\":\"https://github.com/acme/x\",\"visibility\":\"private\",\"private\":true}" ;;
              repos/acme/enterprise) echo "{\"html_url\":\"https://ghe.example/acme/enterprise\",\"visibility\":\"public\",\"private\":false}" ;;
              *) echo "gh: Not Found (HTTP 404)" >&2; exit 1 ;;
            esac
            SH);
        chmod($this->base . '/bin/gh', 0o755);
        $this->git('init', '-q');
        $this->git('remote', 'add', 'origin', self::BOARD_ADDRESS);
        $this->writeBoard('jira', 'jira:ABC-1');
    }

    protected function tearDown(): void
    {
        if ($this->base !== '') {
            exec('rm -rf ' . escapeshellarg($this->base));
        }
    }

    public function testByDefaultIssuesAreReadableAndNothingIsKeptInTheProject(): void
    {
        [$exit, $output] = $this->board(['card', 'context', 'ABC-1']);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString(self::SECRET, $output);

        // To look at a screenshot, outside every work tree.
        [$exit, $output] = $this->attachment($this->base . '/outside/shot.png');
        self::assertSame(0, $exit, $output);
        self::assertSame(StubIssueProvider::PNG, file_get_contents($this->base . '/outside/shot.png'));

        // Ignored or not, a work tree takes no file.
        [$exit, $output] = $this->attachment($this->root . '/private/shot.png');
        self::assertNotSame(0, $exit, $output);
        self::assertStringContainsString('external_issues.persistence in .agent-loop/init.json is "none"', $output);
        self::assertFileDoesNotExist($this->root . '/private/shot.png');

        $options = [...self::COPY_OPTIONS, '--import-missing', '--details-dir=private/details'];
        $before = $this->card();
        $preview = $this->update($options);
        self::assertSame($before, $this->card());
        $apply = $this->update(['--apply', ...$options]);
        foreach ([$preview, $apply] as [$exit, $output]) {
            self::assertSame(3, $exit, $output);
            self::assertStringContainsString('[refused] ABC-1 taskBrief', $output);
            self::assertStringContainsString('[refused] ABC-1 summary', $output);
            self::assertStringContainsString('[refused] ABC-9 card', $output);
            self::assertStringContainsString('only "tracked" allows it', $output);
        }
        self::assertStringContainsString('- **Lane:** READY', $this->card(), 'The lane copies no issue text.');
        $this->assertNothingKept();
    }

    public function testLocalAllowsIgnoredFilesButNoCardText(): void
    {
        $this->configure('local');
        [$exit, $output] = $this->attachment($this->root . '/private/shot.png');
        self::assertSame(0, $exit, $output);
        self::assertFileExists($this->root . '/private/shot.png');

        // A link in an ignored directory does not hide that the file would land in another, unignored one.
        $other = $this->base . '/other';
        mkdir($other);
        $this->git('-C', $other, 'init', '-q');
        symlink($other, $this->root . '/private/link');
        foreach ([$this->root . '/visible.png', $this->root . '/private/link/shot.png', $this->root . '/.git/shot.png'] as $path) {
            [$exit, $output] = $this->attachment($path);
            self::assertNotSame(0, $exit, $path . $output);
            self::assertFileDoesNotExist($path);
        }

        [$exit, $output] = $this->update(['--apply', '--details-dir=private/details', ...self::COPY_OPTIONS]);
        self::assertSame(3, $exit, $output);
        self::assertStringContainsString('is "local", and only "tracked" allows it', $output);
        $this->assertNothingKept();
    }

    public function testALinkWhoseTargetIsMissingIsNoPlaceOutsideTheWorkTree(): void
    {
        symlink($this->root . '/later', $this->base . '/outside/link');

        self::assertTrue(GitWorkTree::staysUntracked([$this->base . '/outside/new/shot.png']));
        self::assertFalse(GitWorkTree::staysUntracked([$this->base . '/outside/link/shot.png']));
    }

    public function testTrackedCopiesAListedSourceIntoAListedDestination(): void
    {
        $this->configure('tracked', ['jira'], [self::BOARD]);

        [$exit, $output] = $this->update(['--apply', '--import-missing', '--details-dir=private/details', ...self::COPY_OPTIONS]);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString(self::SECRET, $this->card());
        self::assertStringContainsString(self::SECRET, (string) file_get_contents($this->root . '/todo/cards/ABC-9.md'));
        self::assertFileExists($this->root . '/private/details/ABC-1.json');
        self::assertFileDoesNotExist($this->base . '/bin/gh.log', 'Another host is the project\'s own statement.');
    }

    public function testTrackedRefusesWhateverIsNotListed(): void
    {
        $this->configure('tracked', ['github:acme/shop'], [self::BOARD]);
        $this->assertCopyRefused('the source is not listed in external_issues.tracked_sources');

        $this->configure('tracked', ['jira'], ['git.example.com/team/other']);
        $this->assertCopyRefused('remote "origin" on git.example.com is not listed');

        $this->configure('tracked', ['jira'], [self::BOARD]);
        $this->git('remote', 'set-url', '--add', '--push', 'origin', self::BOARD_ADDRESS);
        $this->git('remote', 'set-url', '--add', '--push', 'origin', 'https://me:t0ken@mirror.example/team/board.git');
        $this->assertCopyRefused('remote "origin" on mirror.example is not listed');

        $this->git('config', '--unset-all', 'remote.origin.pushurl');
        $this->git('config', 'branch.topic.pushRemote', 'https://me:t0ken@fork.example/team/board.git');
        $this->assertCopyRefused('on fork.example is not listed');

        $this->git('config', '--unset', 'branch.topic.pushRemote');
        $this->git('remote', 'add', 'disk', $this->base . '/t0ken.git');
        $this->assertCopyRefused('the address of remote "disk" of the repository at');

        $this->git('remote', 'remove', 'disk');
        $this->git('remote', 'remove', 'origin');
        $this->assertCopyRefused('has no remote, so its readers are unknown');
        $this->assertNothingKept();
    }

    public function testACardDirectoryInItsOwnRepositoryIsADestinationToo(): void
    {
        $this->configure('tracked', ['jira'], [self::BOARD]);
        $config = json_decode((string) file_get_contents($this->root . '/todo/kanban.config.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        foreach (['todo/cards', 'tickets', 'todo/boards/a'] as $directory) {
            if ($directory !== 'todo/cards') {
                if ($directory === 'todo/boards/a') {
                    mkdir($this->root . '/todo/boards');
                }
                rename($this->root . '/todo/cards', $this->root . '/' . $directory);
            }
            $this->git('-C', $this->root . '/' . $directory, 'init', '-q');
            $this->git('-C', $this->root . '/' . $directory, 'remote', 'add', 'cards', 'https://public.example/team/cards.git');
            file_put_contents($this->root . '/todo/kanban.config.json', json_encode(['cardDirectory' => $directory] + $config, JSON_THROW_ON_ERROR));

            $options = ['--apply', '--refresh-briefs'];
            [$exit, $output] = $this->update($options);
            self::assertSame(3, $exit, $output);
            self::assertStringContainsString('remote "cards" on public.example is not listed', $output);
            self::assertStringContainsString('/project/' . $directory . '"', $output);

            // Named on the command line, while the usual configuration describes another board.
            rename($this->root . '/todo/kanban.config.json', $this->root . '/custom.json');
            file_put_contents($this->root . '/todo/kanban.config.json', json_encode(['cardDirectory' => 'todo/other'] + $config, JSON_THROW_ON_ERROR));
            [$exit, $output] = $this->update([...$options, '--config', $this->root . '/custom.json']);
            self::assertSame(3, $exit, $output);
            self::assertStringContainsString('remote "cards" on public.example is not listed', $output);

            exec('rm -rf ' . escapeshellarg($this->root . '/' . $directory . '/.git'));
            if ($directory !== 'todo/cards') {
                rename($this->root . '/' . $directory, $this->root . '/todo/cards');
            }
        }
    }

    public function testADetailsCopyNeedsEveryFileItWritesIgnored(): void
    {
        $this->configure('tracked', ['jira'], [self::BOARD]);
        foreach (["/private/*\n!/private/*.json\n", "*\n!*/\n!*.png\n"] as $rules) {
            file_put_contents($this->root . '/.gitignore', $rules);
            $this->assertCopyRefused('that could not be confirmed', [], ['--details-dir=private']);
        }

        // Ignored, but already part of the repository.
        file_put_contents($this->root . '/.gitignore', "/private/\n");
        file_put_contents($this->root . '/private/ABC-1.json', "{}\n");
        $this->git('add', '-f', 'private/ABC-1.json');
        $this->assertCopyRefused('that could not be confirmed', [], ['--details-dir=private']);
        self::assertSame("{}\n", file_get_contents($this->root . '/private/ABC-1.json'));
        $this->assertNothingKept();
    }

    public function testAnAddressABranchNamesIsCheckedAsGitRewritesIt(): void
    {
        $this->configure('tracked', ['jira'], [self::BOARD]);
        // A setting for a remote without an address is no destination.
        $this->git('config', 'remote.upstream.prune', 'true');
        $this->git('config', 'branch.topic.pushRemote', 'https://' . self::BOARD);
        self::assertSame(0, $this->update(['--refresh-briefs'])[0]);

        $this->git('config', 'url.https://public.example/.pushInsteadOf', 'https://git.example.com/');
        $this->git('remote', 'set-url', '--push', 'origin', self::BOARD_ADDRESS);
        $this->assertCopyRefused('remote "branch.topic.pushremote" on public.example is not listed');
    }

    public function testInsideAGitHookTheBoardsOwnRepositoryIsAsked(): void
    {
        $this->configure('tracked', ['jira'], [self::BOARD]);
        $this->git('remote', 'set-url', 'origin', 'https://public.example/team/board.git');
        $hook = $this->base . '/hook';
        mkdir($hook);
        $this->git('-C', $hook, 'init', '-q');
        $this->git('-C', $hook, 'remote', 'add', 'origin', self::BOARD_ADDRESS);

        $this->assertCopyRefused('remote "origin" on public.example is not listed', ['GIT_DIR' => $hook . '/.git']);
    }

    public function testAPublicGitHubDestinationTakesOnlyPublicGitHubIssues(): void
    {
        $destinations = ['github.com/acme/board', 'github.com/acme/public', 'github.com/acme/hidden'];
        $sources = ['jira', 'github:acme/shop', 'github:acme/open', 'github:acme/enterprise'];
        $this->configure('tracked', $sources, $destinations);

        $this->git('remote', 'set-url', 'origin', 'git@github.com:acme/public.git');
        $this->assertCopyRefused('github.com/acme/public is public');
        self::assertStringContainsString('--hostname github.com', (string) file_get_contents($this->base . '/bin/gh.log'));

        // Who can read it is unknown.
        $this->git('remote', 'set-url', 'origin', 'git@github.com:acme/hidden.git');
        $this->assertCopyRefused('GitHub did not say who can read remote "origin"');

        // A private GitHub issue, and one that only looks public because it is on another GitHub server.
        $this->git('remote', 'set-url', 'origin', 'git@github.com:acme/public.git');
        foreach (['acme/shop#7', 'acme/enterprise#7'] as $key) {
            $this->writeBoard('github', 'github:' . $key);
            $this->assertCopyRefused('github.com/acme/public is public', ['STUB_KEY' => $key]);
        }
        $this->assertNothingKept();

        $this->writeBoard('github', 'github:acme/open#7');
        [$exit, $output] = $this->update(['--apply', '--refresh-briefs'], ['STUB_KEY' => 'acme/open#7']);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString(self::SECRET, $this->card());
    }

    public function testAPrivateGitHubDestinationTakesPrivateIssues(): void
    {
        $this->configure('tracked', ['github:acme/shop'], ['github.com/acme/board']);
        $this->git('remote', 'set-url', 'origin', 'ssh://git@ssh.github.com:443/Acme/Board.git');
        $this->writeBoard('github', 'github:acme/shop#7');

        [$exit, $output] = $this->update(['--apply', '--refresh-briefs'], ['STUB_KEY' => 'acme/shop#7']);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString(self::SECRET, $this->card());
    }

    public function testAnInvalidSettingKeepsNothingAndSaysWhy(): void
    {
        foreach (['{"external_issues":{"persistence":"all","tracked_sources":["jira"],"tracked_destinations":["' . self::BOARD . '"]}}' => 'external_issues.persistence must be none, local or tracked', '{' => 'init.json'] as $config => $message) {
            file_put_contents($this->root . '/.agent-loop/init.json', $config);
            [$exit, $output] = $this->update(['--apply', ...self::COPY_OPTIONS]);
            self::assertNotSame(0, $exit, $output);
            self::assertStringContainsString($message, $output);
            self::assertNotSame(0, $this->attachment($this->root . '/private/shot.png')[0]);
        }
        $this->assertNothingKept();
    }

    public function testALocalOverrideCannotLoosenThePolicy(): void
    {
        file_put_contents($this->root . '/.agent-loop/init.local.json', '{"external_issues":{"persistence":"tracked","tracked_sources":["jira"],"tracked_destinations":["' . self::BOARD . '"]}}');

        $this->assertCopyRefused('is "none"');
    }

    public function testATightenedPolicyStopsCopiesAndReadsNoEarlierOne(): void
    {
        $this->configure('tracked', ['jira'], [self::BOARD]);
        [$exit, $output] = $this->update(['--apply', '--refresh-briefs', '--details-dir=private/details']);
        self::assertSame(0, $exit, $output);
        self::assertFileExists($this->root . '/private/details/ABC-1.json');

        $this->configure('none');
        $this->text = 'Redacted';
        $kept = $this->card();
        [$exit, $output] = $this->board(['card', 'context', 'ABC-1', '--full']);
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('Redacted', $output);
        self::assertStringNotContainsString(self::SECRET, $output);

        [$exit, $output] = $this->update(['--apply', '--refresh-briefs', '--details-dir=private/details']);
        self::assertSame(3, $exit, $output);
        self::assertStringNotContainsString(self::SECRET, $output);
        self::assertSame($kept, $this->card(), 'Text already in a card is the project\'s to remove.');
    }

    /**
     * @param array<string, string> $environment
     * @param list<string> $options
     */
    private function assertCopyRefused(string $reason, array $environment = [], array $options = []): void
    {
        foreach ([[], ['--apply']] as $apply) {
            [$exit, $output] = $this->update([...$apply, '--refresh-briefs', ...$options], $environment);
            self::assertSame(3, $exit, $output);
            self::assertStringContainsString('[refused] ABC-1 taskBrief', $output);
            self::assertStringContainsString($reason, $output);
            self::assertStringNotContainsString('t0ken', $output);
        }
        self::assertStringNotContainsString(self::SECRET, $this->card());
    }

    private function assertNothingKept(): void
    {
        exec('grep -rlF ' . escapeshellarg(self::SECRET) . ' ' . escapeshellarg($this->root), $files);
        self::assertSame([], $files);
        self::assertStringNotContainsString('Tracker title', $this->card());
        self::assertFileDoesNotExist($this->root . '/todo/cards/ABC-9.md');
    }

    private function writeBoard(string $system, string $reference): void
    {
        $this->system = $system;
        file_put_contents($this->root . '/todo/kanban.config.json', json_encode([
            'projectPrefix' => 'ABC',
            'externalIssueSystem' => $system,
            'externalStatusToLane' => ['BACKLOG' => ['Backlog'], 'READY' => ['Planned']],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($this->root . '/todo/cards/ABC-1.md', "# ABC-1: Card\n\n- **Ticket:** ABC-1\n- **Lane:** BACKLOG\n- **Status:** Backlog\n- **External issue:** {$reference}\n\n## Agent Task Brief\nBrief\n");
    }

    private function card(): string
    {
        return (string) file_get_contents($this->root . '/todo/cards/ABC-1.md');
    }

    /**
     * @param list<string> $sources
     * @param list<string> $destinations
     */
    private function configure(string $persistence, array $sources = [], array $destinations = []): void
    {
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'external_issues' => ['persistence' => $persistence, 'tracked_sources' => $sources, 'tracked_destinations' => $destinations],
        ], JSON_THROW_ON_ERROR));
    }

    /** @return array{int, string} */
    private function attachment(string $path): array
    {
        return $this->board(['card', 'context', 'ABC-1', '--attachment=shot', '--output=' . $path]);
    }

    /**
     * @param list<string> $options
     * @param array<string, string> $environment
     *
     * @return array{int, string}
     */
    private function update(array $options, array $environment = []): array
    {
        return $this->board(['external-update', '--query=all', ...$options], $environment);
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment
     *
     * @return array{int, string}
     */
    private function board(array $arguments, array $environment = []): array
    {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/bin/agent-loop', 'board', ...$arguments, '--provider-class=' . StubIssueProvider::class],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
            ['PATH' => $this->base . '/bin:' . getenv('PATH'), 'HOME' => $this->base, 'STUB_SYSTEM' => $this->system, 'STUB_TEXT' => $this->text, ...$environment],
        );
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }

    private function git(string ...$arguments): void
    {
        exec('git -C ' . escapeshellarg($this->root) . ' ' . implode(' ', array_map(escapeshellarg(...), $arguments)) . ' 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
    }
}
