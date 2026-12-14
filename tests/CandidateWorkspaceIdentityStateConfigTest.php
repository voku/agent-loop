<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Execution\CandidateWorkspaceIdentity;

/**
 * The state root is excluded from a candidate, but the repository configuration tracked below it is candidate
 * content (#1237): GH-1201 changed `.agent-loop/githooks.json`, and its reviewed tree still held the base file.
 */
final class CandidateWorkspaceIdentityStateConfigTest extends TestCase
{
    private const string STATE = '.agent-loop';

    private string $root;
    private string $base;
    private CandidateWorkspaceIdentity $identity;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-identity-config-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0777, true);
        mkdir($this->root . '/.agent-loop/learning', 0777, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\n");
        file_put_contents($this->root . '/.agent-loop/githooks.json', "{}\n");
        file_put_contents($this->root . '/.agent-loop/init.json', "{}\n");
        file_put_contents($this->root . '/.agent-loop/learning/config.json', "{}\n");
        $this->git(['init', '-q']);
        $this->git(['add', '-A']);
        $this->git(['-c', 'user.name=t', '-c', 'user.email=t@example.org', 'commit', '-q', '-m', 'base']);
        $this->base = trim($this->git(['rev-parse', 'HEAD']));
        $this->identity = new CandidateWorkspaceIdentity();
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testUnchangedConfigurationKeepsTheIdentityOfTheBase(): void
    {
        $baseTree = trim($this->git(['rev-parse', $this->base . '^{tree}']));

        self::assertSame('git-tree-v1:' . $this->base . ':' . $baseTree, $this->identity->observe($this->root, $this->base, self::STATE));
        self::assertSame(
            'git-tree-v1:' . $this->base . ':' . $baseTree,
            $this->identity->observe($this->root, $this->base, self::STATE, ['src/Foo.php', '.agent-loop/githooks.json']),
        );
    }

    public function testAConfigurationChangeIsPartOfTheWholeTreeCandidate(): void
    {
        foreach (['.agent-loop/githooks.json', '.agent-loop/init.json'] as $path) {
            $before = $this->identity->observe($this->root, $this->base, self::STATE);
            file_put_contents($this->root . '/' . $path, "{\"changed\": true}\n");

            self::assertNotSame($before, $this->identity->observe($this->root, $this->base, self::STATE), $path);
            $this->expectMismatch(fn () => $this->identity->assertHolds($this->root, $this->base, $before, self::STATE));
        }
    }

    public function testAConfigurationChangeNamedByTheScopeIsPartOfTheScopedCandidate(): void
    {
        $scope = ['src/Foo.php', '.agent-loop/githooks.json'];
        $before = $this->identity->observe($this->root, $this->base, self::STATE, $scope);
        file_put_contents($this->root . '/.agent-loop/githooks.json', "{\"changed\": true}\n");

        $after = $this->identity->observe($this->root, $this->base, self::STATE, $scope);
        self::assertNotSame($before, $after);
        $this->identity->assertHolds($this->root, $this->base, $after, self::STATE, $scope);
        $this->expectMismatch(fn () => $this->identity->assertHolds($this->root, $this->base, $before, self::STATE, $scope));
    }

    public function testAConfigurationChangeOutsideTheScopeStaysForeign(): void
    {
        $scope = ['src/Foo.php'];
        $before = $this->identity->observe($this->root, $this->base, self::STATE, $scope);
        file_put_contents($this->root . '/.agent-loop/githooks.json', "{\"another task\": true}\n");

        self::assertSame($before, $this->identity->observe($this->root, $this->base, self::STATE, $scope));
        self::assertTrue($this->identity->differsOutsideScope($this->root, $this->base, self::STATE, $scope));
    }

    public function testLoopsOwnStateNeverChangesTheIdentity(): void
    {
        $before = $this->identity->observe($this->root, $this->base, self::STATE);
        $scopedBefore = $this->identity->observe($this->root, $this->base, self::STATE, ['src/Foo.php', '.agent-loop']);

        mkdir($this->root . '/.agent-loop/runs/1', 0777, true);
        file_put_contents($this->root . '/.agent-loop/runs/1/execution-state.json', "{}\n");
        file_put_contents($this->root . '/.agent-loop/learning/config.json', "{\"tracked state\": true}\n");
        file_put_contents($this->root . '/.agent-loop/learning/finding.json', "{}\n");

        self::assertSame($before, $this->identity->observe($this->root, $this->base, self::STATE));
        self::assertSame($scopedBefore, $this->identity->observe($this->root, $this->base, self::STATE, ['src/Foo.php', '.agent-loop']));
    }

    public function testADirectoryScopeOverTheStateRootStillBindsOnlyTheConfiguration(): void
    {
        $scope = ['.agent-loop'];
        $before = $this->identity->observe($this->root, $this->base, self::STATE, $scope);
        file_put_contents($this->root . '/.agent-loop/init.json', "{\"changed\": true}\n");

        self::assertNotSame($before, $this->identity->observe($this->root, $this->base, self::STATE, $scope));
    }

    public function testAnIgnoredStateRootWithForceTrackedConfigurationStillObservesAndBinds(): void
    {
        // agent-ui ignores the whole state root and force-tracks its init.json.
        $root = sys_get_temp_dir() . '/agent-loop-identity-ignored-' . bin2hex(random_bytes(6));
        mkdir($root . '/.agent-loop', 0777, true);
        file_put_contents($root . '/.gitignore', "/.agent-loop/\n");
        file_put_contents($root . '/.agent-loop/init.json', "{}\n");
        file_put_contents($root . '/.agent-loop/githooks.json', "{\"untracked\": true}\n");
        $git = static function (string ...$arguments) use ($root): string {
            exec('git -C ' . escapeshellarg($root) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $output, $exit);
            self::assertSame(0, $exit, implode("\n", $output));

            return trim(implode("\n", $output));
        };
        try {
            $git('init', '-q');
            $git('add', '.gitignore');
            $git('add', '-f', '.agent-loop/init.json');
            $git('-c', 'user.name=t', '-c', 'user.email=t@example.org', 'commit', '-q', '-m', 'base');
            $base = $git('rev-parse', 'HEAD');
            $baseTree = $git('rev-parse', $base . '^{tree}');

            self::assertSame('git-tree-v1:' . $base . ':' . $baseTree, $this->identity->observe($root, $base, self::STATE), 'unchanged, and the ignored untracked githooks.json stays out');

            foreach ([['.agent-loop/init.json'], ['.agent-loop']] as $scope) {
                self::assertSame('git-tree-v1:' . $base . ':' . $baseTree, $this->identity->observe($root, $base, self::STATE, $scope), 'scoped, unchanged');
            }

            file_put_contents($root . '/.agent-loop/init.json', "{\"changed\": true}\n");
            $changed = $this->identity->observe($root, $base, self::STATE);
            self::assertNotSame('git-tree-v1:' . $base . ':' . $baseTree, $changed);
            foreach ([['.agent-loop/init.json'], ['.agent-loop']] as $scope) {
                self::assertSame($changed, $this->identity->observe($root, $base, self::STATE, $scope), 'scoped binds the same change');
                $this->identity->assertHolds($root, $base, $changed, self::STATE, $scope);
            }
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    public function testConfigurationTrackedOnlyInTheIndexJoinsTheCandidateAndItsUntrackedSiblingStaysOut(): void
    {
        // Real Git, no stubs: init.json is not at the base, only force-added to the index of an ignored state root;
        // githooks.json next to it is never tracked. Both paths are asked about together.
        $root = sys_get_temp_dir() . '/agent-loop-identity-index-' . bin2hex(random_bytes(6));
        mkdir($root . '/.agent-loop', 0777, true);
        file_put_contents($root . '/.gitignore', "/.agent-loop/\n");
        $git = static function (string ...$arguments) use ($root): string {
            exec('git -C ' . escapeshellarg($root) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $output, $exit);
            self::assertSame(0, $exit, implode("\n", $output));

            return trim(implode("\n", $output));
        };
        try {
            $git('init', '-q');
            $git('add', '.gitignore');
            $git('-c', 'user.name=t', '-c', 'user.email=t@example.org', 'commit', '-q', '-m', 'base');
            $base = $git('rev-parse', 'HEAD');
            $baseTree = $git('rev-parse', $base . '^{tree}');
            file_put_contents($root . '/.agent-loop/init.json', "{\"indexed\": true}\n");
            file_put_contents($root . '/.agent-loop/githooks.json', "{\"untracked\": true}\n");

            self::assertSame('git-tree-v1:' . $base . ':' . $baseTree, $this->identity->observe($root, $base, self::STATE), 'neither file is tracked yet');

            $git('add', '-f', '.agent-loop/init.json');
            $candidate = $this->identity->observe($root, $base, self::STATE);
            $tree = substr($candidate, strlen('git-tree-v1:' . $base . ':'));
            self::assertSame(".agent-loop/init.json\n.gitignore", $git('ls-tree', '-r', '--name-only', $tree));
            self::assertSame("{\"indexed\": true}", $git('cat-file', 'blob', $tree . ':.agent-loop/init.json'));
            self::assertSame($candidate, $this->identity->observe($root, $base, self::STATE, ['.agent-loop']), 'a scope over the state root binds the same change');
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    private function expectMismatch(callable $check): void
    {
        try {
            $check();
        } catch (RuntimeException $exception) {
            self::assertStringStartsWith('CANDIDATE_MISMATCH:', $exception->getMessage());

            return;
        }

        self::fail('Expected CANDIDATE_MISMATCH.');
    }

    /** @param non-empty-list<string> $arguments */
    private function git(array $arguments): string
    {
        $command = 'git -C ' . escapeshellarg($this->root) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1';
        exec($command, $output, $exitCode);
        self::assertSame(0, $exitCode, $command . "\n" . implode("\n", $output));

        return implode("\n", $output);
    }
}
