<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\GitHooks\CommitMessageRejection;
use voku\AgentLoop\GitHooks\CommitMessageRejectionStore;
use voku\AgentLoop\GitHooks\CommitMessageValidator;
use voku\AgentLoop\GitHooks\CommitMessageVerdictKind;
use voku\AgentLoop\GitHooks\GitHookConfig;
use voku\AgentLoop\GitHooks\GitHooksCli;
use voku\AgentLoop\GitHooks\UnreadableCommitMessageRejection;

/**
 * The typed commit-msg verdict, the rejection record the hook leaves in the Git directory, and its reader (#1201).
 *
 * @internal
 */
final class CommitMessageRejectionRecordTest extends TestCase
{
    private const array GIT_ENVIRONMENT = ['GIT_DIR', 'GIT_WORK_TREE', 'GIT_INDEX_FILE', 'GIT_COMMON_DIR', 'GIT_CEILING_DIRECTORIES', 'TMPDIR'];

    private string $root;

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        // A suite started from inside a Git hook must not point these repositories at the outer index.
        foreach (self::GIT_ENVIRONMENT as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }

        $this->root = sys_get_temp_dir() . '/agent-loop-commit-rejection-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/repo/.agent-loop', 0o775, true);
        self::assertTrue(copy(dirname(__DIR__) . '/.agent-loop/githooks.json', $this->root . '/repo/.agent-loop/githooks.json'));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }

    /**
     * @return iterable<string, array{string, CommitMessageVerdictKind}>
     */
    public static function repositoryConventionMessages(): iterable
    {
        yield 'concrete reason' => ["fix(parser): reject empty input\n\nWHY: Empty input crashed the tokenizer.\n", CommitMessageVerdictKind::ACCEPTED];
        yield 'trivial header' => ["fixup! fix(parser): reject empty input\n", CommitMessageVerdictKind::ACCEPTED];
        yield 'missing body' => ["fix(parser): reject empty input\n", CommitMessageVerdictKind::REASON_MISSING];
        yield 'no section' => ["fix(parser): reject empty input\n\nThe tokenizer crashed.\n", CommitMessageVerdictKind::REASON_MISSING];
        yield 'empty section' => ["fix(parser): reject empty input\n\nWHY:\n\nEVIDENCE:\n- tests ran\n", CommitMessageVerdictKind::REASON_MISSING];
        yield 'references only' => ["fix(parser): reject empty input\n\nWHY:\nRefs: #1184\n", CommitMessageVerdictKind::REASON_MISSING];
        yield 'generic header' => ["cleanup\n\nWHY: Empty input crashed the tokenizer.\n", CommitMessageVerdictKind::OTHER_REJECTION];
        yield 'empty header' => ["\n\n", CommitMessageVerdictKind::OTHER_REJECTION];
        yield 'forbidden placeholder' => ["fix(parser): reject empty input\n\nWHY: [FILL]\n", CommitMessageVerdictKind::OTHER_REJECTION];
    }

    #[DataProvider('repositoryConventionMessages')]
    public function testVerdictSeparatesAMissingReasonFromOtherRejections(string $message, CommitMessageVerdictKind $expected): void
    {
        $validator = new CommitMessageValidator(GitHookConfig::load($this->root . '/repo'));
        $verdict = $validator->verdict($message);

        self::assertSame($expected, $verdict->kind);
        self::assertSame('WHY', $verdict->requiredSection);
        // validate() keeps its exact strings: the verdict only adds the typed kind.
        self::assertSame($validator->validate($message), $verdict->violations);
        self::assertSame($expected === CommitMessageVerdictKind::ACCEPTED, $verdict->violations === []);
    }

    public function testAVagueReasonIsAMissingReason(): void
    {
        $validator = new CommitMessageValidator(GitHookConfig::fromArray(['commit_msg' => [
            'required_section' => 'WHY',
            'vague_phrases' => ['cleanup'],
        ]]));

        $vague = $validator->verdict("Tidy the parser\n\nWHY: cleanup\n");
        self::assertSame(CommitMessageVerdictKind::REASON_MISSING, $vague->kind);
        self::assertSame(['WHY section is brief and vague ("cleanup").', 'Name the metric, the failure, the problem behind the ticket, or the risk instead.'], $vague->violations);
        self::assertSame(CommitMessageVerdictKind::ACCEPTED, $validator->verdict("Tidy the parser\n\nWHY: Empty input crashed the tokenizer.\n")->kind);

        // Without a required section, nothing can be a missing reason.
        $noSection = new CommitMessageValidator(GitHookConfig::fromArray(['commit_msg' => ['header_pattern' => '/^feat: /']]));
        $verdict = $noSection->verdict("fix stuff\n");
        self::assertSame(CommitMessageVerdictKind::OTHER_REJECTION, $verdict->kind);
        self::assertNull($verdict->requiredSection);
        self::assertSame(CommitMessageVerdictKind::ACCEPTED, $noSection->verdict("feat: add a parser\n")->kind);
    }

    public function testRealCommitWritesTheRecordOnRefusalAndRemovesItOnAcceptance(): void
    {
        $repo = $this->initRepository();
        $this->commit($repo, "Add the first file\n\nWHY: Give the repository a HEAD.\n", 'first.txt');
        $head = $this->git($repo, 'rev-parse HEAD');
        self::assertNull(CommitMessageRejectionStore::latest($repo));

        $this->writeFile($repo . '/tracked.txt', "one\n");
        $this->git($repo, 'add tracked.txt');
        $stagedTree = $this->git($repo, 'write-tree');
        [$exit, $output] = $this->gitCommit($repo, "fix(parser): reject empty input\n\nWHY:\nRefs: #1184\n");
        self::assertNotSame(0, $exit);

        $record = CommitMessageRejectionStore::latest($repo);
        self::assertInstanceOf(CommitMessageRejection::class, $record);
        self::assertTrue($record->isReasonMissing());
        self::assertSame(CommitMessageRejectionStore::SCHEMA_VERSION, $record->schemaVersion);
        self::assertSame('WHY', $record->requiredSection);
        self::assertSame($head, $record->head);
        self::assertSame($stagedTree, $record->stagedTree);
        foreach ($record->violations as $violation) {
            self::assertStringContainsString('  - ' . $violation, $output, 'the record keeps the printed violation lines');
        }
        self::assertSame($repo . '/.git/' . CommitMessageRejectionStore::GIT_PATH, $record->path);
        self::assertStringNotContainsString(
            CommitMessageRejectionStore::GIT_PATH,
            $this->git($repo, 'status --porcelain --ignored --untracked-files=all'),
            'the record is never part of the worktree',
        );

        // A header rejection replaces it with the other kind.
        [$exit] = $this->gitCommit($repo, "cleanup\n\nWHY: Empty input crashed the tokenizer.\n");
        self::assertNotSame(0, $exit);
        $record = CommitMessageRejectionStore::latest($repo);
        self::assertInstanceOf(CommitMessageRejection::class, $record);
        self::assertSame(CommitMessageVerdictKind::OTHER_REJECTION, $record->kind);
        self::assertFalse($record->isReasonMissing());

        // An accepted commit leaves no record behind.
        [$exit] = $this->gitCommit($repo, "fix(parser): reject empty input\n\nWHY: Empty input crashed the tokenizer.\n");
        self::assertSame(0, $exit);
        self::assertNull(CommitMessageRejectionStore::latest($repo));
        self::assertFileDoesNotExist($repo . '/.git/' . CommitMessageRejectionStore::GIT_PATH);
    }

    public function testStagedTreeIdentityNoLongerMatchesAfterGitAdd(): void
    {
        $repo = $this->initRepository();
        $this->writeFile($repo . '/tracked.txt', "one\n");
        $this->git($repo, 'add tracked.txt');
        [$exit] = $this->gitCommit($repo, "fix(parser): reject empty input\n");
        self::assertNotSame(0, $exit);

        $record = CommitMessageRejectionStore::latest($repo);
        self::assertInstanceOf(CommitMessageRejection::class, $record);
        self::assertTrue($record->isReasonMissing());
        self::assertNull($record->head, 'an unborn branch has no HEAD');
        self::assertTrue(CommitMessageRejectionStore::stagedTreeMatches($repo, $record));

        // A worktree edit alone does not change the staged selection ...
        $this->writeFile($repo . '/tracked.txt', "two\n");
        self::assertTrue(CommitMessageRejectionStore::stagedTreeMatches($repo, $record));

        // ... staging it does.
        $this->git($repo, 'add tracked.txt');
        self::assertFalse(CommitMessageRejectionStore::stagedTreeMatches($repo, $record));
        self::assertNotSame($record->stagedTree, CommitMessageRejectionStore::currentStagedTree($repo));

        // Restoring the staged content restores the identity: it is content, not a timestamp.
        $this->writeFile($repo . '/tracked.txt', "one\n");
        $this->git($repo, 'add tracked.txt');
        self::assertTrue(CommitMessageRejectionStore::stagedTreeMatches($repo, $record));
    }

    public function testReadingTheStagedTreeNeitherLocksNorRewritesTheIndex(): void
    {
        $repo = $this->initRepository();
        self::assertNotNull(CommitMessageRejectionStore::currentStagedTree($repo), 'a fresh repository has an empty selection');
        $this->writeFile($repo . '/tracked.txt', "one\n");
        $this->git($repo, 'add tracked.txt');
        $index = $repo . '/.git/index';
        $before = (string) md5_file($index);

        // Right after `git add` the cache-tree is invalid, so a plain `git write-tree` would rewrite the index.
        self::assertNotNull(CommitMessageRejectionStore::currentStagedTree($repo));
        self::assertSame($before, md5_file($index));
        self::assertFileDoesNotExist($index . '.lock');

        // While another Git process holds the index lock, the default index is not a known selection.
        $this->writeFile($index . '.lock', '');
        self::assertNull(CommitMessageRejectionStore::currentStagedTree($repo));
        unlink($index . '.lock');
        self::assertSame($this->git($repo, 'write-tree'), CommitMessageRejectionStore::currentStagedTree($repo));
    }

    public function testAHookThatIsNotHandedTheCommitIndexRecordsNoStagedTree(): void
    {
        $repo = $this->initRepository();
        $this->commit($repo, "Add the first file\n\nWHY: Give the repository a HEAD.\n", 'first.txt');
        // Like a container hook without the mapped variable: Git commits from index.lock, the hook sees only .git/index.
        $this->writeFile(
            $repo . '/.githooks/commit-msg',
            "#!/bin/sh\nunset GIT_INDEX_FILE\nexec " . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/agent-loop')
            . " githooks commit-msg \"\$1\"\n",
        );
        $this->writeFile($repo . '/first.txt', "changed\n");

        $messageFile = $this->root . '/commit-message.txt';
        $this->writeFile($messageFile, "fix(parser): reject empty input\n");
        exec($this->gitCommand($repo) . 'commit --quiet -a -F ' . escapeshellarg($messageFile) . ' 2>&1', $output, $exit);
        self::assertNotSame(0, $exit);

        $record = CommitMessageRejectionStore::latest($repo);
        self::assertInstanceOf(CommitMessageRejection::class, $record);
        self::assertTrue($record->isReasonMissing());
        self::assertNull($record->stagedTree, 'the real index is not what `commit -a` was committing');
        self::assertFalse(CommitMessageRejectionStore::stagedTreeMatches($repo, $record));
    }

    public function testAPathLimitedCommitRecordsTheIndexTheHookWasHanded(): void
    {
        $repo = $this->initRepository();
        $this->commit($repo, "Add the first file\n\nWHY: Give the repository a HEAD.\n", 'first.txt');
        $this->writeFile($repo . '/first.txt', "changed but not staged\n");
        $this->writeFile($repo . '/other.txt', "staged\n");
        $this->git($repo, 'add other.txt');
        $indexTree = $this->git($repo, 'write-tree');

        // `git commit first.txt` commits that one file from a separate index that Git hands the hook.
        [$exit] = $this->gitCommit($repo, "fix(parser): reject empty input\n", 'first.txt');
        self::assertNotSame(0, $exit);

        $record = CommitMessageRejectionStore::latest($repo);
        self::assertInstanceOf(CommitMessageRejection::class, $record);
        self::assertNotNull($record->stagedTree);
        self::assertNotSame($indexTree, $record->stagedTree);
        self::assertFalse(CommitMessageRejectionStore::stagedTreeMatches($repo, $record), 'the real index never held that selection');
    }

    public function testALinkedWorktreeKeepsItsOwnRecord(): void
    {
        $repo = $this->initRepository();
        $this->commit($repo, "Add the first file\n\nWHY: Give the repository a HEAD.\n", 'first.txt');
        $worktree = $this->root . '/linked';
        $this->git($repo, 'worktree add --quiet ' . escapeshellarg($worktree));
        self::assertTrue(is_file($worktree . '/.git'), 'a linked worktree has a .git file, not a directory');
        mkdir($worktree . '/.agent-loop');
        self::assertTrue(copy($repo . '/.agent-loop/githooks.json', $worktree . '/.agent-loop/githooks.json'));

        $this->writeFile($worktree . '/tracked.txt', "one\n");
        $this->git($worktree, 'add tracked.txt');
        $stagedTree = $this->git($worktree, 'write-tree');
        [$exit] = $this->gitCommit($worktree, "fix(parser): reject empty input\n");
        self::assertNotSame(0, $exit);

        $path = CommitMessageRejectionStore::path($worktree);
        self::assertSame($this->git($worktree, 'rev-parse --absolute-git-dir') . '/' . CommitMessageRejectionStore::GIT_PATH, $path);
        self::assertNotSame(CommitMessageRejectionStore::path($repo), $path);

        $record = CommitMessageRejectionStore::latest($worktree);
        self::assertInstanceOf(CommitMessageRejection::class, $record);
        self::assertTrue($record->isReasonMissing());
        self::assertSame($stagedTree, $record->stagedTree);
        self::assertTrue(CommitMessageRejectionStore::stagedTreeMatches($worktree, $record));
        self::assertNull(CommitMessageRejectionStore::latest($repo), 'the main worktree has no refusal');

        [$exit] = $this->gitCommit($worktree, "fix(parser): reject empty input\n\nWHY: Empty input crashed the tokenizer.\n");
        self::assertSame(0, $exit);
        self::assertNull(CommitMessageRejectionStore::latest($worktree));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function untrustworthyRecords(): iterable
    {
        $valid = [
            'schema' => CommitMessageRejectionStore::SCHEMA,
            'schema_version' => CommitMessageRejectionStore::SCHEMA_VERSION,
            'verdict' => 'reason_missing',
            'required_section' => 'WHY',
            'head' => null,
            'staged_tree' => str_repeat('a', 40),
            'violations' => ['No WHY section found.'],
            'recorded_at' => '2026-11-29T08:00:00+00:00',
        ];
        $encode = static fn (array $record): string => (string) json_encode($record);

        yield 'not JSON' => ['{"schema": ', UnreadableCommitMessageRejection::MALFORMED_JSON];
        yield 'JSON list' => ['[1, 2]', UnreadableCommitMessageRejection::MALFORMED_JSON];
        yield 'JSON scalar' => ['"reason_missing"', UnreadableCommitMessageRejection::MALFORMED_JSON];
        yield 'unknown version' => [$encode(['schema_version' => 2] + $valid), UnreadableCommitMessageRejection::UNSUPPORTED_SCHEMA];
        yield 'version as string' => [$encode(['schema_version' => '1'] + $valid), UnreadableCommitMessageRejection::UNSUPPORTED_SCHEMA];
        yield 'foreign schema' => [$encode(['schema' => 'other.schema'] + $valid), UnreadableCommitMessageRejection::UNSUPPORTED_SCHEMA];
        yield 'no schema' => [$encode(array_diff_key($valid, ['schema' => true])), UnreadableCommitMessageRejection::UNSUPPORTED_SCHEMA];
        yield 'unknown verdict' => [$encode(['verdict' => 'why_missing'] + $valid), UnreadableCommitMessageRejection::INVALID_RECORD];
        yield 'accepted verdict' => [$encode(['verdict' => 'accepted'] + $valid), UnreadableCommitMessageRejection::INVALID_RECORD];
        yield 'missing reason without section' => [$encode(['required_section' => null] + $valid), UnreadableCommitMessageRejection::INVALID_RECORD];
        yield 'short tree id' => [$encode(['staged_tree' => 'abc123'] + $valid), UnreadableCommitMessageRejection::INVALID_RECORD];
        yield 'head not a string' => [$encode(['head' => 42] + $valid), UnreadableCommitMessageRejection::INVALID_RECORD];
        yield 'no violations' => [$encode(['violations' => []] + $valid), UnreadableCommitMessageRejection::INVALID_RECORD];
        yield 'violation not a string' => [$encode(['violations' => [7]] + $valid), UnreadableCommitMessageRejection::INVALID_RECORD];
        yield 'overflowing timestamp' => [$encode(['recorded_at' => '2026-13-29T08:00:00+00:00'] + $valid), UnreadableCommitMessageRejection::INVALID_RECORD];
        yield 'no timestamp' => [$encode(array_diff_key($valid, ['recorded_at' => true])), UnreadableCommitMessageRejection::INVALID_RECORD];
    }

    #[DataProvider('untrustworthyRecords')]
    public function testAnUntrustworthyRecordIsReportedAsUnreadable(string $content, string $reason): void
    {
        $repo = $this->initRepository();
        $path = CommitMessageRejectionStore::path($repo);
        self::assertNotNull($path);
        $this->writeFile($path, $content);

        $result = CommitMessageRejectionStore::latest($repo);
        self::assertInstanceOf(UnreadableCommitMessageRejection::class, $result);
        self::assertSame($reason, $result->reason);
        self::assertSame($path, $result->path);
    }

    public function testAWellFormedRecordWrittenByHandIsRead(): void
    {
        $repo = $this->initRepository();
        $path = CommitMessageRejectionStore::path($repo);
        self::assertNotNull($path);
        $this->writeFile($path, (string) json_encode([
            'schema' => CommitMessageRejectionStore::SCHEMA,
            'schema_version' => 1,
            'verdict' => 'other_rejection',
            'required_section' => null,
            'head' => null,
            'staged_tree' => null,
            'violations' => ['Invalid commit header: cleanup'],
            'recorded_at' => '2026-11-29T08:00:00+00:00',
        ]));

        $record = CommitMessageRejectionStore::latest($repo);
        self::assertInstanceOf(CommitMessageRejection::class, $record);
        self::assertSame(CommitMessageVerdictKind::OTHER_REJECTION, $record->kind);
        self::assertFalse(CommitMessageRejectionStore::stagedTreeMatches($repo, $record), 'an unknown staged tree never matches');
    }

    public function testAnEmptyConfiguredSectionNameStillYieldsAReadableRecord(): void
    {
        $repo = $this->initRepository();
        $this->writeFile($repo . '/.agent-loop/githooks.json', (string) json_encode(['commit_msg' => ['required_section' => '']]));
        $message = $this->root . '/message.txt';
        $this->writeFile($message, "fix(parser): reject empty input\n");

        [$exit] = $this->runHook($repo, $message);
        self::assertSame(1, $exit);
        $record = CommitMessageRejectionStore::latest($repo);
        self::assertInstanceOf(CommitMessageRejection::class, $record);
        self::assertTrue($record->isReasonMissing());
        self::assertSame('', $record->requiredSection);
    }

    public function testARecordWriteFailureLeavesTheHookResultUnchanged(): void
    {
        $repo = $this->initRepository();
        $message = $this->root . '/message.txt';
        $this->writeFile($message, "fix(parser): reject empty input\n\nWHY:\nRefs: #1184\n");

        [$exit, $output] = $this->runHook($repo, $message);
        self::assertSame(1, $exit);
        self::assertInstanceOf(CommitMessageRejection::class, CommitMessageRejectionStore::latest($repo));

        // A directory where the record belongs makes both the removal and the write fail.
        $path = CommitMessageRejectionStore::path($repo);
        self::assertNotNull($path);
        unlink($path);
        mkdir($path);

        [$failedExit, $failedOutput] = $this->runHook($repo, $message);
        self::assertSame($exit, $failedExit);
        self::assertSame($output, $failedOutput);
        self::assertDirectoryExists($path);
        self::assertSame([basename($path)], array_values(preg_grep('/^' . preg_quote(basename($path), '/') . '/', (array) scandir(dirname($path))) ?: []), 'no staging file is left behind');
        $unreadable = CommitMessageRejectionStore::latest($repo);
        self::assertInstanceOf(UnreadableCommitMessageRejection::class, $unreadable);
        self::assertSame(UnreadableCommitMessageRejection::UNREADABLE_FILE, $unreadable->reason);

        // The installed hook in a real `git commit` prints exactly the same, warnings included.
        $this->writeFile($repo . '/tracked.txt', "one\n");
        $this->git($repo, 'add tracked.txt');
        $refused = "fix(parser): reject empty input\n\nWHY:\nRefs: #1184\n";
        $withDirectory = $this->gitCommit($repo, $refused);
        rmdir($path);
        $withRecord = $this->gitCommit($repo, $refused);
        self::assertInstanceOf(CommitMessageRejection::class, CommitMessageRejectionStore::latest($repo));
        self::assertNotSame(0, $withRecord[0]);
        self::assertSame($withRecord, $withDirectory);

        // An unusable system temp directory changes nothing either: no notice, the same record.
        putenv('TMPDIR=' . $this->root . '/missing-tmp');
        $withoutTemp = $this->gitCommit($repo, $refused);
        self::assertSame($withRecord, $withoutTemp);
        $record = CommitMessageRejectionStore::latest($repo);
        self::assertInstanceOf(CommitMessageRejection::class, $record);
        self::assertNotNull($record->stagedTree);
        self::assertSame(0o666 & ~umask(), fileperms($path) & 0o777, 'the record is as readable as an ordinary file');

        $this->writeFile($message, "fix(parser): reject empty input\n\nWHY: Empty input crashed the tokenizer.\n");
        self::assertSame([0, ''], $this->runHook($repo, $message));
    }

    public function testOutsideAGitWorktreeTheHookStillRunsAndNothingIsRecorded(): void
    {
        $plain = $this->root . '/repo';
        // Git must not look above this test's root, even when the system temp directory sits inside a checkout.
        putenv('GIT_CEILING_DIRECTORIES=' . $this->root);
        $message = $this->root . '/message.txt';
        $this->writeFile($message, "fix(parser): reject empty input\n");

        [$exit, $output] = $this->runHook($plain, $message);
        self::assertSame(1, $exit);
        self::assertStringContainsString('Missing commit body', $output);
        self::assertNull(CommitMessageRejectionStore::path($plain));
        self::assertNull(CommitMessageRejectionStore::latest($plain));
    }

    private function initRepository(): string
    {
        $repo = $this->root . '/repo';
        mkdir($repo . '/.githooks', 0o775, true);
        $this->writeFile(
            $repo . '/.githooks/commit-msg',
            "#!/bin/sh\nexec " . escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/agent-loop')
            . " githooks commit-msg \"\$1\"\n",
        );
        chmod($repo . '/.githooks/commit-msg', 0o775);
        foreach (['init --quiet', 'config core.hooksPath ' . escapeshellarg($repo . '/.githooks'), 'config commit.cleanup strip'] as $setup) {
            $this->git($repo, $setup);
        }

        return $repo;
    }

    private function commit(string $repo, string $message, string $file): void
    {
        $this->writeFile($repo . '/' . $file, bin2hex(random_bytes(4)) . "\n");
        $this->git($repo, 'add ' . escapeshellarg($file));
        [$exit, $output] = $this->gitCommit($repo, $message);
        self::assertSame(0, $exit, $output);
    }

    /**
     * @return array{int, string}
     */
    private function gitCommit(string $repo, string $message, ?string $pathspec = null): array
    {
        $messageFile = $this->root . '/commit-message.txt';
        $this->writeFile($messageFile, $message);
        exec(
            $this->gitCommand($repo) . 'commit --quiet -F ' . escapeshellarg($messageFile)
            . ($pathspec === null ? '' : ' -- ' . escapeshellarg($pathspec)) . ' 2>&1',
            $output,
            $exit,
        );

        return [$exit, implode("\n", $output)];
    }

    private function git(string $repo, string $arguments): string
    {
        exec($this->gitCommand($repo) . $arguments . ' 2>&1', $output, $exit);
        self::assertSame(0, $exit, $arguments . ': ' . implode("\n", $output));

        return trim(implode("\n", $output));
    }

    private function gitCommand(string $repo): string
    {
        return 'git -C ' . escapeshellarg($repo) . ' -c user.name=Test -c user.email=test@example.invalid -c commit.gpgsign=false ';
    }

    /**
     * @return array{int, string}
     */
    private function runHook(string $root, string $messageFile): array
    {
        ob_start();
        try {
            $exit = (new GitHooksCli($root))->run(['commit-msg', $messageFile]);
        } finally {
            $output = (string) ob_get_clean();
        }

        return [$exit, $output];
    }

    private function writeFile(string $path, string $content): void
    {
        self::assertNotFalse(file_put_contents($path, $content));
    }
}
