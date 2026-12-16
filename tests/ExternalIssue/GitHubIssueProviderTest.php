<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\ExternalIssue;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentKanban\ExternalIssue\ExternalIssueAttachment;
use voku\AgentKanban\ExternalIssue\ExternalIssueRecord;
use voku\AgentKanban\ExternalIssue\ExternalIssueStatus;
use voku\AgentLoop\ExternalIssue\GitHubIssueProvider;
use voku\AgentLoop\ExternalIssue\TrackerRequestFailed;

final class GitHubIssueProviderTest extends TestCase
{
    private const string UUID = '11111111-2222-3333-4444-555555555555';

    private const string SIGNED = 'https://private-user-images.githubusercontent.com/1/99-' . self::UUID . '.png?jwt=SIGNED';

    private string $answers = '';

    protected function setUp(): void
    {
        $this->answers = sys_get_temp_dir() . '/agent_loop_gh_' . bin2hex(random_bytes(6));
        mkdir($this->answers);
        // Stands in for `gh api --method GET -H <accept> <endpoint>`.
        file_put_contents($this->answers . '/gh.php', <<<'PHP'
            <?php
            $file = __DIR__ . '/' . sha1($argv[count($argv) - 1]);
            if (!is_file($file)) {
                fwrite(STDERR, 'gh: Not Found (HTTP 404)');
                exit(1);
            }
            $answer = file_get_contents($file);
            if (str_starts_with($answer, 'HTTP ')) {
                fwrite(STDERR, 'gh: failed (' . $answer . ')');
                exit(1);
            }
            echo $answer;
            PHP);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->answers . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->answers);
    }

    public function testAnIssueIsReadWithAllCommentPagesAndItsReferencesInSourceOrder(): void
    {
        $this->answer('repos/acme/shop/issues/7', $this->issue(101));
        $this->answer('repos/acme/shop/issues/7/comments?per_page=100&page=1', array_map($this->comment(...), range(1, 100)));
        $this->answer('repos/acme/shop/issues/7/comments?per_page=100&page=2', [$this->comment(101, '<a href="https://github.com/user-attachments/files/55/trace%20log.txt">trace</a>')]);

        $context = $this->provider()->issueContext('acme/shop#7');

        self::assertTrue($context->isComplete());
        self::assertSame('https://github.com/acme/shop/issues/7', $context->url);
        self::assertSame('closed (completed)', $context->status);
        self::assertSame('reporter', $context->author);
        self::assertCount(101, $context->comments);
        self::assertSame(['1', '101'], [$context->comments[0]->id, $context->comments[100]->id]);
        self::assertTrue($context->comments[0]->isEdited());
        self::assertSame(
            [
                [self::UUID, '99-' . self::UUID . '.png', 'https://github.com/user-attachments/assets/' . self::UUID, 'body', true],
                ['55', 'trace log.txt', 'https://github.com/user-attachments/files/55/trace%20log.txt', 'comment:101', true],
            ],
            array_map(static fn (ExternalIssueAttachment $file): array => [$file->id, $file->filename, $file->url, $file->origin, $file->retrievable], [$context->attachments[0], $context->attachments[2]]),
        );
        self::assertFalse($context->attachments[1]->retrievable);
        self::assertSame('https://tracking.example/pixel.png', $context->attachments[1]->url);
        self::assertStringNotContainsString('SIGNED', serialize($context));
    }

    public function testAFailedCommentPageAndAMissingCommentAreGaps(): void
    {
        $this->answer('repos/acme/shop/issues/7', $this->issue(101));
        $this->answer('repos/acme/shop/issues/7/comments?per_page=100&page=1', array_map($this->comment(...), range(1, 100)));
        $this->answer('repos/acme/shop/issues/7/comments?per_page=100&page=2', 'HTTP 502');
        $context = $this->provider()->issueContext('acme/shop#7');
        self::assertCount(100, $context->comments);
        self::assertStringContainsString('comments from page 2 on', $context->gaps[0] ?? '');

        $this->answer('repos/acme/shop/issues/7/comments?per_page=100&page=2', []);
        self::assertSame(['GitHub counts 101 comments, but only 100 were readable'], $this->provider()->issueContext('acme/shop#7')->gaps);
    }

    public function testAnImageIsReadThroughAFreshSignedLinkWithoutACredential(): void
    {
        $this->answer('repos/acme/shop/issues/7', $this->issue(0));
        $this->answer('repos/acme/shop/issues/7/comments?per_page=100&page=1', []);
        $http = new RecordingTrackerHttp([self::SIGNED => 'image']);
        $provider = $this->provider($http);
        $image = $provider->issueContext('acme/shop#7')->attachments[0];

        self::assertSame('image', $provider->fetchAttachment('acme/shop#7', $image, 1000));
        self::assertSame([self::SIGNED], array_column($http->requests, 'url'));
        self::assertSame([null], array_column($http->requests, 'authorization'));
        foreach ($http->requests[0]['allowed'] as $address) {
            self::assertMatchesRegularExpression('#^https://(?:[a-z-]+\.githubusercontent\.com|github\.com)/$#', $address);
        }

        $this->answer('repos/acme/shop/issues/7', ['body_html' => 'The image was removed.'] + $this->issue(0));
        $this->expectException(TrackerRequestFailed::class);
        $this->expectExceptionMessage('no longer part of body');
        $provider->fetchAttachment('acme/shop#7', $image, 1000);
    }

    public function testAnUploadedVideoAndUpperCaseNamesAreUploadsWithoutTheirSignedLink(): void
    {
        $video = str_replace('.png', '.mp4', self::SIGNED);
        $old = 'https://user-images.githubusercontent.com/1/2-' . str_replace('1', 'a', self::UUID) . '.PNG';
        $oldest = 'https://cloud.githubusercontent.com/assets/1/2/' . str_replace('1', 'b', self::UUID) . '.png';
        $html = '<video src="' . $video . '" data-canonical-src="' . $video . '"></video><img src="' . $old . '"><img src="' . $oldest . '">';
        $this->answer('repos/acme/shop/issues/7', ['body_html' => $html] + $this->issue(0));
        $this->answer('repos/acme/shop/issues/7/comments?per_page=100&page=1', []);
        $http = new RecordingTrackerHttp([$old => 'old', $oldest => 'oldest']);
        $provider = $this->provider($http);

        $context = $provider->issueContext('acme/shop#7');

        self::assertSame([self::UUID, str_replace('1', 'a', self::UUID), str_replace('1', 'b', self::UUID)], array_column($context->attachments, 'id'));
        self::assertSame([true, true, true], array_column($context->attachments, 'retrievable'));
        self::assertStringNotContainsString('SIGNED', serialize($context));
        self::assertSame('old', $provider->fetchAttachment('acme/shop#7', $context->attachments[1], 1000));
        self::assertSame('oldest', $provider->fetchAttachment('acme/shop#7', $context->attachments[2], 1000));
    }

    public function testAnAnswerOfAnotherShapeIsAnErrorInsteadOfAnEmptyResult(): void
    {
        $this->answer('repos/acme/shop/issues/7', '{}');
        $this->answer('repos/acme/shop/issues?state=open&per_page=100&page=1', '{"message":"odd"}');
        $messages = [];
        foreach ([fn () => $this->provider()->issueContext('acme/shop#7'), fn () => $this->provider()->fetchActiveIssues('acme/shop')] as $read) {
            try {
                $read();
            } catch (TrackerRequestFailed $exception) {
                $messages[] = $exception->getMessage();
            }
        }

        self::assertCount(2, $messages);
        self::assertStringContainsString('without the issue fields', implode("\n", $messages));
        self::assertStringContainsString('returned no list', implode("\n", $messages));
    }

    public function testAMissingGitHubCliIsNamed(): void
    {
        $this->expectException(TrackerRequestFailed::class);
        $this->expectExceptionMessage('install it and log in');
        (new GitHubIssueProvider([$this->answers . '/no-such-gh']))->issueContext('acme/shop#7');
    }

    public function testAnUnreadableIssueIsUnknownAndNeverClosed(): void
    {
        self::assertSame(ExternalIssueStatus::Unknown, $this->provider()->issueStatus('acme/shop#8'));

        $this->answer('repos/acme/shop/issues/7', $this->issue(0));
        self::assertSame(ExternalIssueStatus::Inactive, $this->provider()->issueStatus('acme/shop#7'));
        $this->answer('repos/acme/shop/issues/7', ['state' => 'open']);
        self::assertSame(ExternalIssueStatus::Active, $this->provider()->issueStatus('acme/shop#7'));

        $this->answer('repos/acme/shop/issues/7', 'HTTP 503');
        $this->expectException(TrackerRequestFailed::class);
        $this->provider()->issueStatus('acme/shop#7');
    }

    public function testOpenIssuesAreListedWithoutPullRequests(): void
    {
        $this->answer('repos/acme/shop/issues?state=open&per_page=100&page=1', [
            ['number' => 7, 'title' => 'Bug', 'state' => 'open', 'updated_at' => '2026-12-01T00:00:00Z'],
            ['number' => 8, 'title' => 'Change', 'state' => 'open', 'pull_request' => ['url' => 'x']],
        ]);

        self::assertSame(['acme/shop#7'], array_map(static fn (ExternalIssueRecord $issue): string => $issue->key, $this->provider()->fetchActiveIssues('acme/shop')));
    }

    #[DataProvider('otherKeys')]
    public function testAKeyOfAnotherShapeIsRefusedBeforeAnyRequest(string $key): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('is no GitHub issue');
        $this->provider()->issueContext($key);
    }

    /** @return iterable<string, array{string}> */
    public static function otherKeys(): iterable
    {
        yield 'deeper path' => ['acme/shop/../../user#1'];
        yield 'parent directory as owner' => ['../user#1'];
        yield 'parent directory as repository' => ['acme/..#1'];
        yield 'no number' => ['acme/shop'];
        yield 'option' => ['--method=DELETE#1'];
    }

    private function provider(?RecordingTrackerHttp $http = null): GitHubIssueProvider
    {
        return new GitHubIssueProvider([PHP_BINARY, '-n', $this->answers . '/gh.php'], $http ?? new RecordingTrackerHttp([]));
    }

    /** @param array<array-key, mixed>|string $answer */
    private function answer(string $endpoint, array|string $answer): void
    {
        file_put_contents($this->answers . '/' . sha1($endpoint), is_string($answer) ? $answer : json_encode($answer, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function issue(int $comments): array
    {
        return [
            'html_url' => 'https://github.com/acme/shop/issues/7',
            'title' => 'Checkout broken',
            'state' => 'closed',
            'state_reason' => 'completed',
            'user' => ['login' => 'reporter'],
            'created_at' => '2026-12-01T00:00:00Z',
            'updated_at' => '2026-12-02T00:00:00Z',
            'comments' => $comments,
            'body' => 'See ![shot](https://github.com/user-attachments/assets/' . self::UUID . ')',
            'body_html' => '<a href="' . self::SIGNED . '"><img src="' . self::SIGNED . '"></a>'
                . '<img src="https://camo.githubusercontent.com/abc" data-canonical-src="https://tracking.example/pixel.png">',
        ];
    }

    /** @return array<string, mixed> */
    private function comment(int $id, string $html = ''): array
    {
        return [
            'id' => $id,
            'html_url' => 'https://github.com/acme/shop/issues/7#issuecomment-' . $id,
            'user' => ['login' => 'someone'],
            'created_at' => '2026-12-01T00:00:00Z',
            'updated_at' => '2026-12-03T00:00:00Z',
            'body' => 'Comment ' . $id,
            'body_html' => $html,
        ];
    }
}
