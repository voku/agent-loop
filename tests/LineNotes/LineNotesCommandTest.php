<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\LineNotes;

use PHPUnit\Framework\Attributes\DataProvider;
use voku\AgentLoop\Tests\Checkout\CheckoutCommandTestCase;

final class LineNotesCommandTest extends CheckoutCommandTestCase
{
    protected const string COMMAND = 'line-notes';

    protected function setUp(): void
    {
        parent::setUp();
        $this->put('src/Foo.php', "<?php\n\tfoo(1);\nbar();\n");
    }

    public function testANoteIsKeptFollowsItsLineAndIsAnswered(): void
    {
        $added = $this->json(['add', '--file=src/Foo.php', '--line=2', '--quote=    foo(1);', "--text=--Why 1?\nTwo lines.", '--by=Lars', '--task=T-1']);
        self::assertSame('ok', $added['status']);
        $id = $added['note']['id'];

        $this->put('src/Foo.php', "<?php\n\n// new\n\tfoo(1);\nbar();\n");
        $list = $this->json(['list']);
        self::assertSame('none', $list['authority']);
        self::assertSame('ok', $list['status']);
        self::assertCount(1, $list['notes']);
        self::assertSame(
            ['id' => $id, 'status' => 'open', 'task' => 'T-1', 'workspace' => realpath($this->root), 'removed_workspace' => null, 'file' => 'src/Foo.php', 'side' => 'new', 'line' => 2, 'current_line' => 4, 'place' => 'moved', 'quote' => "\tfoo(1);", 'text' => "--Why 1?\nTwo lines.", 'by' => 'Lars'],
            array_diff_key($list['notes'][0], ['at' => true, 'answer' => true]),
        );
        self::assertSame([], $this->json(['list', '--task', 'T-2'])['notes']);
        self::assertSame([], $this->json(['list', '--file=src/Other.php'])['notes']);

        $text = $this->answer(['list'])[1];
        self::assertStringContainsString($id . '  src/Foo.php:4 (was line 2)  Lars, task T-1', $text);
        self::assertStringContainsString("    --Why 1?\n    Two lines.\n", $text);

        self::assertSame('ok', $this->json(['done', $id, '--by', 'claude', '--answer', 'It is the default.'])['status']);
        self::assertSame([], $this->json(['list'])['notes']);
        $done = $this->json(['list', '--all'])['notes'][0];
        self::assertSame('done', $done['status']);
        self::assertSame('claude', $done['answer']['by']);
        self::assertSame('It is the default.', $done['answer']['text']);
        self::assertStringContainsString('done already, by claude', $this->json(['done', $id, '--by=codex'], 1)['error']);

        self::assertSame('ok', $this->json(['remove', $id])['status']);
        self::assertSame([], $this->json(['list', '--all'])['notes']);
    }

    public function testARemovedLineKeepsItsOldNumberAlsoWhenTheFileIsGone(): void
    {
        self::assertStringContainsString('--quote', $this->json(['add', '--file=src/Gone.php', '--side=old', '--line=7', '--text=Why?', '--by=Lars'], 1)['error']);
        $this->json(['add', '--file=src/Gone.php', '--side=old', '--line=7', '--quote=old();', '--text=Why?', '--by=Lars']);
        $note = $this->json(['list'])['notes'][0];
        self::assertSame(['old', 7, null, 'removed', 'old();'], [$note['side'], $note['line'], $note['current_line'], $note['place'], $note['quote']]);
    }

    /** @param list<string> $args */
    #[DataProvider('refused')]
    public function testWhatCannotBeKeptIsRefusedAndKeepsNothing(array $args, string $why): void
    {
        file_put_contents($this->base . '/secret', 'x');
        symlink($this->base . '/secret', $this->root . '/link');
        self::assertStringContainsString($why, $this->json($args, 1)['error']);
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/line-notes');
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function refused(): iterable
    {
        $add = ['add', '--text=t', '--by=Lars'];
        yield 'the file changed since it was shown' => [[...$add, '--file=src/Foo.php', '--line=3', '--quote=baz();'], 'changed since it was shown'];
        yield 'no such line' => [[...$add, '--file=src/Foo.php', '--line=9'], 'has no line 9'];
        yield 'line zero' => [[...$add, '--file=src/Foo.php', '--line=0'], 'a line number from 1'];
        yield 'no such file' => [[...$add, '--file=src/No.php', '--line=1'], 'There is no text file'];
        yield 'above the project' => [[...$add, '--file=src/../../secret', '--line=1'], 'must be inside'];
        yield 'elsewhere' => [[...$add, '--file=/etc/passwd', '--line=1'], 'must be inside'];
        yield 'a link that leads out' => [[...$add, '--file=link', '--line=1'], 'must be inside'];
        yield 'another repository' => [[...$add, '--file=secret', '--line=1', '--workspace=..'], 'is no worktree of the repository'];
        yield 'no name' => [['add', '--text=t', '--file=src/Foo.php', '--line=1'], '--by is needed'];
        yield 'no text' => [['add', '--text= ', '--by=Lars', '--file=src/Foo.php', '--line=1'], '--text is needed'];
        yield 'an invalid task' => [[...$add, '--file=src/Foo.php', '--line=1', '--task=../x'], 'Invalid workflow task id'];
        yield 'an unknown option' => [['list', '--open'], 'Unknown or repeated option: --open'];
        yield 'an unknown note' => [['remove', '../../init'], 'There is no line note'];
        yield 'an unknown command' => [['close'], 'Unknown command'];
    }

    public function testNotesDoNotShowUpInGitAndKnowTheWorktreeTheyWereWrittenIn(): void
    {
        $this->git('init -q');
        $this->git('add .');
        $this->git('-c user.name=t -c user.email=t@example.org commit -qm x');
        $this->git('worktree add -q ../tree');
        file_put_contents($this->base . '/tree/src/Foo.php', "only here\n");

        $note = $this->json(['add', '--workspace=../tree', '--file=' . $this->base . '/tree/src/Foo.php', '--line=1', '--quote=only here', '--text=t', '--by=Lars'])['note'];
        self::assertSame([realpath($this->base . '/tree'), 'src/Foo.php', 'same'], [$note['workspace'], $note['file'], $note['place']]);
        self::assertSame('', $this->git('status --porcelain'));
        self::assertCount(1, $this->json(['list', '--workspace=../tree'])['notes']);
        self::assertSame([], $this->json(['list', '--workspace=.'])['notes']);
    }

    public function testANoteOutlivesTheWorktreeItWasWrittenIn(): void
    {
        $this->git('init -q');
        $this->git('add .');
        $this->git('-c user.name=t -c user.email=t@example.org commit -qm x');
        $this->git('worktree add -q ../tree');
        $tree = (string) realpath($this->base . '/tree');
        $this->json(['add', '--workspace=../tree', '--file=src/Foo.php', '--line=3', '--text=t', '--by=Lars']);
        self::assertStringContainsString("\n  in " . $tree . "\n", $this->answer(['list'])[1]);

        $this->git('worktree remove --force ../tree');
        $note = $this->json(['list'])['notes'][0];
        self::assertSame([realpath($this->root), $tree, 3, 'same'], [$note['workspace'], $note['removed_workspace'], $note['current_line'], $note['place']]);
        self::assertStringNotContainsString("\n  in ", $this->answer(['list'])[1]);
    }

    public function testTheProjectMayBeNamedThroughALink(): void
    {
        symlink($this->root, $this->base . '/link');
        self::assertSame('src/Foo.php', $this->json(['add', '--file=' . $this->base . '/link/src/Foo.php', '--line=1', '--text=t', '--by=Lars'])['note']['file']);
    }

    public function testADirectoryOfTheProjectIsNoWorktree(): void
    {
        $this->git('init -q');
        self::assertStringContainsString('is no worktree', $this->json(['add', '--workspace=src', '--file=Foo.php', '--line=1', '--text=t', '--by=Lars'], 1)['error']);
    }

    public function testAnUnreadableNoteIsAnErrorAndNotAnEmptyList(): void
    {
        $this->put('.agent-loop/line-notes/n-00000000.json', '{"schema_version":"2.0"}');
        self::assertStringContainsString('no line note this version can read', $this->json(['list'], 1)['error']);
    }
}
