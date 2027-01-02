<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\GitWorkTree;

/** What is read from commits, also for a project in a subdirectory. One command asks for the configuration of its base commit dozens of times: Git is asked once, and never answers wrongly for it. */
final class GitWorkTreeFileAtTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-file-at-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/repo/app', 0o775, true);
        $this->git('repo', 'init', '-q', '-b', 'main');
    }

    protected function tearDown(): void
    {
        putenv('GIT_TRACE2_EVENT');
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testAFileOfACommitIsReadFromGitOnce(): void
    {
        $commit = $this->commit('config.json', '{"a":1}');

        file_put_contents($this->root . '/repo/config.json', '{"uncommitted":true}');

        self::assertSame([1, ['{"a":1}', '{"a":1}', '{"a":1}']], $this->askThreeTimes($commit, 'config.json'));
        self::assertSame('{"a":3}', GitWorkTree::fileAt($this->root . '/repo', $this->commit('config.json', '{"a":3}'), 'config.json'));
        self::assertSame('{"a":1}', GitWorkTree::fileAt($this->root . '/repo', $commit, 'config.json'));
    }

    public function testAFileThatACommitDoesNotHaveIsLookedForOnce(): void
    {
        $commit = $this->commit('config.json', '{}');
        file_put_contents($this->root . '/repo/other.json', '{"uncommitted":true}');

        self::assertSame(
            [2, [null, null, null]],
            $this->askThreeTimes($commit, 'other.json'),
            'one process to read the file and one to learn that the commit does not have it',
        );
        self::assertNull(GitWorkTree::fileAt($this->root . '/repo', $commit, 'app'), 'a directory is no file');
    }

    public function testACommitThatIsNotThereYetIsAskedForAgain(): void
    {
        $this->commit('config.json', '{}');
        $this->git('', 'clone', '-q', 'repo', 'clone');
        $commit = $this->commit('config.json', '{"new":true}');

        self::assertNull(GitWorkTree::fileAt($this->root . '/clone', $commit, 'config.json'));
        self::assertNull(GitWorkTree::fileAt($this->root . '/clone', $commit, 'missing.json'));
        $this->git('clone', 'fetch', '-q');
        self::assertSame('{"new":true}', GitWorkTree::fileAt($this->root . '/clone', $commit, 'config.json'));
        self::assertNull(GitWorkTree::fileAt($this->root . '/clone', $commit, 'missing.json'));
    }

    public function testAProjectInASubdirectoryReadsItsOwnFile(): void
    {
        $this->commit('config.json', 'root');
        $commit = $this->commit('app/config.json', 'app');
        $onlyRoot = $this->commit('only-root.json', 'root');

        for ($i = 0; $i < 2; ++$i) {
            self::assertSame('root', GitWorkTree::fileAt($this->root . '/repo', $commit, 'config.json'));
            self::assertSame('app', GitWorkTree::fileAt($this->root . '/repo/app', $commit, 'config.json'));
            self::assertNull(GitWorkTree::fileAt($this->root . '/repo/app', $onlyRoot, 'only-root.json'));
            self::assertSame('root', GitWorkTree::fileAt($this->root . '/repo', $onlyRoot, 'only-root.json'));
        }
    }

    public function testTheChangedPathsCoverTheWholeRepositoryAlsoFromASubdirectory(): void
    {
        $from = $this->commit('app/scoped.php', 'before');
        $this->commit('app/scoped.php', 'after');
        $this->commit('scoped.php', 'same name as the excluded file, but outside the project');
        $to = $this->commit('app/other.php', 'other');

        self::assertSame(['app/other.php', 'scoped.php'], GitWorkTree::changedPathsBetween($this->root . '/repo/app', $from, $to, ['scoped.php']));
        self::assertSame([], GitWorkTree::changedPathsBetween($this->root . '/repo/app', $to, $to, []));
        self::assertNull(GitWorkTree::changedPathsBetween($this->root . '/repo/app', str_repeat('0', 40), $to, []), 'an unknown commit');
        self::assertNull(GitWorkTree::changedPathsBetween($this->root . '/repo/app', substr($from, 0, 12), $to, []), 'a short id');
    }

    public function testASubmoduleThatGitIsToldToIgnoreIsAChangedPath(): void
    {
        $module = $this->commit('.gitmodules', "[submodule \"lib\"]\n\tpath = lib\n\turl = ./lib\n\tignore = all\n");
        $this->git('repo', 'update-index', '--add', '--cacheinfo', '160000,' . $module . ',lib');
        $from = $this->commit('a.php', 'a');
        $this->git('repo', 'update-index', '--cacheinfo', '160000,' . $from . ',lib');
        $to = $this->commit('a.php', 'b');

        self::assertSame(['lib'], GitWorkTree::changedPathsBetween($this->root . '/repo', $from, $to, ['a.php']));
        putenv('GIT_LITERAL_PATHSPECS=1');
        try {
            self::assertSame(['lib'], GitWorkTree::changedPathsBetween($this->root . '/repo', $from, $to, ['a.php']), 'also when the environment turns pathspecs off');
        } finally {
            putenv('GIT_LITERAL_PATHSPECS');
        }
    }

    public function testAnAbbreviatedCommitIsNotRemembered(): void
    {
        $commit = substr($this->commit('config.json', '{}'), 0, 12);

        self::assertSame([3, ['{}', '{}', '{}']], $this->askThreeTimes($commit, 'config.json'), 'a short id can become ambiguous');
    }

    /** @return array{int, list<string|null>} the number of Git processes, and the answers */
    private function askThreeTimes(string $commit, string $file): array
    {
        $answers = [];
        $trace = $this->root . '/trace.json';
        putenv('GIT_TRACE2_EVENT=' . $trace);
        try {
            for ($i = 0; $i < 3; ++$i) {
                $answers[] = GitWorkTree::fileAt($this->root . '/repo', $commit, $file);
            }
        } finally {
            putenv('GIT_TRACE2_EVENT');
        }

        return [substr_count((string) file_get_contents($trace), '"event":"start"'), $answers];
    }

    private function commit(string $file, string $content): string
    {
        file_put_contents($this->root . '/repo/' . $file, $content);
        $this->git('repo', 'add', '--', $file);
        $this->git('repo', '-c', 'user.name=Test', '-c', 'user.email=test@example.com', '-c', 'commit.gpgsign=false', 'commit', '-qm', 'Change ' . $file);

        return $this->git('repo', 'rev-parse', 'HEAD');
    }

    private function git(string $directory, string ...$arguments): string
    {
        $process = proc_open(['git', ...array_values($arguments)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root . '/' . $directory);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $error = (string) stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($process), $error);

        return trim($output);
    }
}
