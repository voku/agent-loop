<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Execution\CandidateWorkspaceIdentity;

/**
 * After a squash merge the owner checkout holds the reviewed change next to other merged work on the same files
 * (#1237): GH-1141 could not finish because main's CHANGELOG also carried the #1232 entry.
 */
final class CandidateWorkspaceIdentityAdoptionTest extends TestCase
{
    private const array SCOPE = ['CHANGELOG.md', 'src/Rule.php'];

    private string $root;
    private string $base;
    private string $candidate;
    private CandidateWorkspaceIdentity $identity;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-identity-adoption-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0777, true);
        file_put_contents($this->root . '/CHANGELOG.md', "## [Unreleased]\n\n### Fixed\n\n## [1.0.0]\n\n- First.\n");
        file_put_contents($this->root . '/src/Rule.php', "<?php\n// rule v1\n");
        file_put_contents($this->root . '/src/Old.php', "<?php\n// removed by the candidate\n");
        $this->git(['init', '-q']);
        $this->git(['config', 'user.email', 't@example.org']);
        $this->git(['config', 'user.name', 't']);
        $this->git(['add', '-A']);
        $this->git(['commit', '-q', '-m', 'base']);
        $this->base = $this->git(['rev-parse', 'HEAD']);
        $this->identity = new CandidateWorkspaceIdentity();

        // The reviewed candidate: a changelog entry, a rule change and a deleted file.
        $this->writeCandidate();
        $this->candidate = $this->identity->observe($this->root, $this->base, null, [...self::SCOPE, 'src/Old.php']);
        $this->git(['stash', '-q', '-u']);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testASquashMergeNextToAnotherTasksEntryNamesTheReviewedTree(): void
    {
        $this->mergeOtherTaskThenSquashCandidate();
        $scope = [...self::SCOPE, 'src/Old.php'];

        $commit = $this->identity->mergedCandidateCommit($this->root, $this->base, $this->candidate, $scope);

        self::assertNotNull($commit);
        self::assertSame(explode(':', $this->candidate)[2], $this->git(['rev-parse', $commit . '^{tree}']), 'exactly the reviewed tree');
        self::assertSame($this->base, $this->git(['rev-parse', $commit . '^']), 'on the governed base');
        self::assertSame($commit, $this->identity->mergedCandidateCommit($this->root, $this->base, $this->candidate, $scope), 'deterministic');
        self::assertStringNotContainsString($commit, $this->git(['for-each-ref', '--format=%(objectname)']), 'no ref points at it');
    }

    public function testUncommittedScopeEditsAreNotAnAdoption(): void
    {
        $this->mergeOtherTaskThenSquashCandidate();
        file_put_contents($this->root . '/src/Rule.php', "<?php\n// rule v2\n// unreviewed\n");

        self::assertNull($this->identity->mergedCandidateCommit($this->root, $this->base, $this->candidate, [...self::SCOPE, 'src/Old.php']));
    }

    public function testAMissingOrConflictingReviewedChangeIsNotAnAdoption(): void
    {
        $this->mergeOtherTaskThenSquashCandidate();
        $scope = [...self::SCOPE, 'src/Old.php'];

        file_put_contents($this->root . '/src/Rule.php', "<?php\n// rule v3, not the reviewed v2\n");
        $this->git(['commit', '-q', '-am', 'later rewrite']);
        self::assertNull($this->identity->mergedCandidateCommit($this->root, $this->base, $this->candidate, $scope));

        $this->git(['reset', '-q', '--hard', 'HEAD~1']);
        file_put_contents($this->root . '/src/Old.php', "<?php\n// re-added\n");
        $this->git(['add', 'src/Old.php']);
        $this->git(['commit', '-q', '-m', 're-add deleted file']);
        self::assertNull($this->identity->mergedCandidateCommit($this->root, $this->base, $this->candidate, $scope));
    }

    public function testACandidateChangeOutsideTheScopeIsNotAnAdoption(): void
    {
        $this->mergeOtherTaskThenSquashCandidate();

        self::assertNull($this->identity->mergedCandidateCommit($this->root, $this->base, $this->candidate, self::SCOPE));
    }

    public function testAnExactlyAdoptedOrUnmergedCandidateIsNotThisCase(): void
    {
        $scope = [...self::SCOPE, 'src/Old.php'];
        self::assertNull($this->identity->mergedCandidateCommit($this->root, $this->base, $this->base, $scope), 'no change at all');
        self::assertNull($this->identity->mergedCandidateCommit($this->root, $this->base, $this->candidate, $scope), 'HEAD is still the base');
        self::assertNull($this->identity->mergedCandidateCommit($this->root, $this->base, $this->candidate, []), 'whole-tree identity');
    }

    public function testAReviewedDeletionMustBeInHeadNotJustTheSurroundingLines(): void
    {
        file_put_contents($this->root . '/src/Rule.php', "<?php\n// rule v1\n// DANGEROUS\n");
        $this->git(['commit', '-q', '-am', 'base with a line to delete']);
        $base = $this->git(['rev-parse', 'HEAD']);
        file_put_contents($this->root . '/src/Rule.php', "<?php\n// rule v1\n");
        $candidate = $this->identity->observe($this->root, $base, null, ['src/Rule.php']);
        $this->git(['checkout', '-q', '--', 'src/Rule.php']);

        self::assertNull($this->identity->mergedCandidateCommit($this->root, $base, $candidate, ['src/Rule.php']), 'HEAD still at the base');

        file_put_contents($this->root . '/src/Rule.php', "<?php\n// rule v1\n// fix\n// DANGEROUS\n");
        $this->git(['commit', '-q', '-am', 'merge that keeps the reviewed-deleted line']);
        $candidateWithFix = (function () use ($base): string {
            file_put_contents($this->root . '/src/Rule.php', "<?php\n// rule v1\n// fix\n");
            $observed = $this->identity->observe($this->root, $base, null, ['src/Rule.php']);
            $this->git(['checkout', '-q', '--', 'src/Rule.php']);

            return $observed;
        })();
        self::assertNull($this->identity->mergedCandidateCommit($this->root, $base, $candidateWithFix, ['src/Rule.php']), 'a re-added reviewed deletion');
    }

    public function testDeletedLinesThatLookLikeDiffHeadersAreStillSeen(): void
    {
        foreach (["-- x", "++ x"] as $line) {
            file_put_contents($this->root . '/src/Rule.php', "a\n" . $line . "\nc\n");
            $this->git(['commit', '-q', '-am', 'base with ' . $line]);
            $base = $this->git(['rev-parse', 'HEAD']);
            file_put_contents($this->root . '/src/Rule.php', "a\nc\n");
            $candidate = $this->identity->observe($this->root, $base, null, ['src/Rule.php']);
            $this->git(['checkout', '-q', '--', 'src/Rule.php']);

            self::assertNull($this->identity->mergedCandidateCommit($this->root, $base, $candidate, ['src/Rule.php']), $line . ': HEAD at base');

            file_put_contents($this->root . '/src/Rule.php', "a\n" . $line . "\nc\nOTHER\n");
            $this->git(['commit', '-q', '-am', 'other work keeping ' . $line]);
            self::assertNull($this->identity->mergedCandidateCommit($this->root, $base, $candidate, ['src/Rule.php']), $line . ': re-added next to other work');
        }
    }

    public function testAStagedDeletionOfAReviewedFileIsAnUncommittedScopeEdit(): void
    {
        $scope = [...self::SCOPE, 'src/Old.php', 'src/New.php'];
        file_put_contents($this->root . '/src/New.php', "<?php\n// added by the candidate\n");
        $candidate = $this->identity->observe($this->root, $this->base, null, $scope);
        $this->git(['add', 'src/New.php']);
        $this->git(['commit', '-q', '-m', 'candidate adds New.php plus other work']);
        file_put_contents($this->root . '/src/Rule.php', "<?php\n// rule v1\n// other work\n");
        $this->git(['commit', '-q', '-am', 'other work']);
        self::assertNotNull($this->identity->mergedCandidateCommit($this->root, $this->base, $candidate, $scope), 'committed HEAD holds it');

        $this->git(['rm', '-q', 'src/New.php']);
        self::assertNull($this->identity->mergedCandidateCommit($this->root, $this->base, $candidate, $scope), 'staged deletion');
    }

    public function testIndexFlagsCannotHideAnUncommittedScopeEdit(): void
    {
        $this->mergeOtherTaskThenSquashCandidate();
        $scope = [...self::SCOPE, 'src/Old.php'];
        self::assertNotNull($this->identity->mergedCandidateCommit($this->root, $this->base, $this->candidate, $scope));

        foreach (['--skip-worktree', '--assume-unchanged'] as $flag) {
            $this->git(['update-index', $flag, 'src/Rule.php']);
            file_put_contents($this->root . '/src/Rule.php', "<?php\n// EVIL\n");
            self::assertNull($this->identity->mergedCandidateCommit($this->root, $this->base, $this->candidate, $scope), $flag);
            $this->git(['update-index', '--no' . substr($flag, 1), 'src/Rule.php']);
            $this->git(['checkout', '-q', '--', 'src/Rule.php']);
        }
    }

    public function testAReviewedGitlinkChangeMustBeInHead(): void
    {
        $sub = '0123456789abcdef0123456789abcdef01234567';
        $this->git(['update-index', '--add', '--cacheinfo', '160000,' . $sub . ',sub']);
        $this->git(['commit', '-q', '-m', 'base with a gitlink']);
        $base = $this->git(['rev-parse', 'HEAD']);
        $this->git(['update-index', '--cacheinfo', '160000,89abcdef0123456789abcdef0123456789abcdef,sub']);
        $tree = $this->git(['write-tree']);
        $candidate = 'git-tree-v1:' . $base . ':' . $tree;
        $this->git(['update-index', '--cacheinfo', '160000,' . $sub . ',sub']);
        file_put_contents($this->root . '/src/Rule.php', "<?php\n// rule v1\n// other work\n");
        $this->git(['commit', '-q', '-am', 'other work without the reviewed gitlink move']);

        self::assertNull($this->identity->mergedCandidateCommit($this->root, $base, $candidate, ['sub', 'src/Rule.php']));
    }

    public function testAReviewedModeChangeMustBeInHead(): void
    {
        chmod($this->root . '/src/Rule.php', 0755);
        $candidate = $this->identity->observe($this->root, $this->base, null, ['src/Rule.php']);
        chmod($this->root . '/src/Rule.php', 0644);
        file_put_contents($this->root . '/src/Rule.php', "<?php\n// rule v1\n// other work\n");
        $this->git(['commit', '-q', '-am', 'other work without the reviewed +x']);

        self::assertNull($this->identity->mergedCandidateCommit($this->root, $this->base, $candidate, ['src/Rule.php']));
    }

    private function writeCandidate(): void
    {
        file_put_contents($this->root . '/CHANGELOG.md', "## [Unreleased]\n\n### Fixed\n\n- Candidate entry.\n\n## [1.0.0]\n\n- First.\n");
        file_put_contents($this->root . '/src/Rule.php', "<?php\n// rule v2\n");
        unlink($this->root . '/src/Old.php');
    }

    /** Main first takes another task's changelog entry, then the candidate as one squashed commit. */
    private function mergeOtherTaskThenSquashCandidate(): void
    {
        file_put_contents($this->root . '/CHANGELOG.md', "## [Unreleased]\n\n### Fixed\n\n- Other task entry.\n\n## [1.0.0]\n\n- First.\n");
        $this->git(['commit', '-q', '-am', 'other task']);
        file_put_contents($this->root . '/CHANGELOG.md', "## [Unreleased]\n\n### Fixed\n\n- Candidate entry.\n- Other task entry.\n\n## [1.0.0]\n\n- First.\n");
        file_put_contents($this->root . '/src/Rule.php', "<?php\n// rule v2\n");
        unlink($this->root . '/src/Old.php');
        $this->git(['add', '-A']);
        $this->git(['commit', '-q', '-m', 'candidate (squash)']);
    }

    /** @param non-empty-list<string> $arguments */
    private function git(array $arguments): string
    {
        $command = 'git -C ' . escapeshellarg($this->root) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1';
        exec($command, $output, $exitCode);
        self::assertSame(0, $exitCode, $command . "\n" . implode("\n", $output));

        return trim(implode("\n", $output));
    }
}
