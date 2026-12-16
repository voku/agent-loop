<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\ExternalIssue;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\ExternalIssue\IssueTransfer;

final class IssueTransferTest extends TestCase
{
    #[DataProvider('addresses')]
    public function testEachWayToWriteARemoteReadsAsHostAndPath(string $address, ?string $destination): void
    {
        self::assertSame($destination, IssueTransfer::destination($address));
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function addresses(): iterable
    {
        yield 'https with credentials' => ['https://user:s3cret@Git.Example.com/Team/board.git', 'git.example.com/Team/board'];
        yield 'default port' => ['https://git.example.com:443/team/board/', 'git.example.com/team/board'];
        yield 'own port' => ['ssh://git@git.example.com:2222/team/board.git', 'git.example.com:2222/team/board'];
        yield 'a default port of another scheme is its own' => ['https://git.example.com:22/team/board', 'git.example.com:22/team/board'];
        yield 'scp form' => ['git@git.example.com:team/sub/board.git', 'git.example.com/team/sub/board'];
        yield 'GitHub folds case' => ['git@GitHub.com:Acme/Shop.git', 'github.com/acme/shop'];
        yield 'GitHub over the https port' => ['ssh://git@ssh.github.com:443/acme/shop.git', 'github.com/acme/shop'];
        yield 'GitHub www and root dot' => ['https://www.github.com./acme/shop', 'github.com/acme/shop'];
        yield 'local path' => ['/srv/git/board.git', null];
        yield 'file address' => ['file:///srv/git/board.git', null];
        yield 'helper transport' => ['ext::sh -c true', null];
        yield 'parent directory' => ['https://git.example.com/team/../other', null];
        yield 'encoded path' => ['https://org@git.example.com/org/My%20Project/_git/board', 'git.example.com/org/My%20Project/_git/board'];
        yield 'query' => ['https://git.example.com/team/board?token=s3cret', null];
        yield 'no path' => ['https://git.example.com/', null];
    }

    public function testASourceIsASystemOrOneGitHubRepository(): void
    {
        self::assertTrue(IssueTransfer::sourceIsListed('jira', 'ABC-1', ['jira']));
        self::assertTrue(IssueTransfer::sourceIsListed('github', 'Acme/Shop#7', ['github:acme/shop']));
        self::assertTrue(IssueTransfer::sourceIsListed('github', 'acme/shop#7', ['github']));
        self::assertFalse(IssueTransfer::sourceIsListed('github', 'acme/shop#7', ['github:acme/other', 'jira']));
        self::assertFalse(IssueTransfer::sourceIsListed('jira', 'acme/shop#7', ['github:acme/shop']));
        self::assertFalse(IssueTransfer::sourceIsListed('jira', 'ABC-1', []));
    }
}
