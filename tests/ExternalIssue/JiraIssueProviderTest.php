<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\ExternalIssue;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentKanban\ExternalIssue\ExternalIssueStatus;
use voku\AgentLoop\ExternalIssue\JiraIssueProvider;
use voku\AgentLoop\ExternalIssue\TrackerRequestFailed;

final class JiraIssueProviderTest extends TestCase
{
    private const array ENVIRONMENT = [
        'JIRA_URL' => 'https://jira.example.test/jira/',
        'JIRA_AUTH_SCHEME' => 'bearer',
        'JIRA_TOKEN' => 'TOKEN',
        'JIRA_CHECKLIST_FIELD' => 'customfield_1',
    ];

    private const string API = 'https://jira.example.test/jira/rest/api/2';

    private const string ISSUE = self::API . '/issue/ABC-1?fields=summary%2Cdescription%2Cstatus%2Cissuetype%2Ccreated%2Cupdated%2Creporter%2Cpriority%2Cresolution%2Clabels%2Ccomponents%2CfixVersions%2Cattachment%2Cissuelinks%2Ccustomfield_1';

    public function testAnIssueIsReadWithItsProjectFieldsCommentsAndAttachments(): void
    {
        $http = new RecordingTrackerHttp([
            self::ISSUE => $this->json(['fields' => [
                'summary' => 'Share a request',
                'description' => ['type' => 'doc', 'content' => [
                    ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Two '], ['type' => 'text', 'text' => 'words']]],
                    ['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'item']]]]]]],
                ]],
                'status' => ['name' => 'Planned'],
                'issuetype' => ['name' => 'Bug'],
                'reporter' => ['displayName' => 'Erika'],
                'updated' => '2026-12-11T10:17:12.000+0100',
                'labels' => ['web', 'mail'],
                'components' => [['name' => 'Shop']],
                'attachment' => [
                    ['id' => '5', 'filename' => 'shot.png', 'content' => 'https://jira.example.test/jira/secure/attachment/5/shot.png', 'mimeType' => 'image/png', 'size' => 12],
                    ['id' => '6', 'filename' => 'x.png', 'content' => 'https://jira.example.test.evil.example/x.png'],
                ],
                'issuelinks' => [['type' => ['outward' => 'blocks'], 'outwardIssue' => ['key' => 'ABC-2', 'fields' => ['summary' => 'Next']]]],
                'customfield_1' => [['name' => 'Prepare', 'isHeader' => true], ['name' => 'Test', 'checked' => true], ['name' => 'Document']],
            ]]),
            self::API . '/issue/ABC-1/comment?startAt=0&maxResults=100' => $this->json(['total' => 2, 'comments' => [['id' => '10', 'author' => ['name' => 'max'], 'body' => 'first']]]),
            self::API . '/issue/ABC-1/comment?startAt=1&maxResults=100' => $this->json(['total' => 2, 'comments' => [['id' => '11', 'body' => 'second']]]),
        ]);

        $context = (new JiraIssueProvider(self::ENVIRONMENT, $http))->issueContext('ABC-1');

        self::assertTrue($context->isComplete());
        self::assertSame("Two words\n- item", $context->body);
        self::assertSame(['Planned', 'Erika', '2026-12-11'], [$context->status, $context->author, $context->updatedAt?->format('Y-m-d')]);
        self::assertSame('https://jira.example.test/jira/browse/ABC-1', $context->url);
        self::assertSame([
            'Fields' => "- Type: Bug\n- Labels: web, mail\n- Components: Shop",
            'Checklist' => "- **Prepare**\n- [x] Test\n- [ ] Document",
            'Linked issues' => '- blocks ABC-2: Next',
        ], $context->details);
        self::assertSame(['first', 'second'], [$context->comments[0]->body, $context->comments[1]->body]);
        self::assertSame([true, false], [$context->attachments[0]->retrievable, $context->attachments[1]->retrievable]);
        self::assertSame(['Bearer TOKEN'], array_values(array_unique(array_column($http->requests, 'authorization'))));
        self::assertSame(['https://jira.example.test/jira/'], $http->requests[0]['allowed']);
    }

    public function testAFailedOrShortCommentPageIsAGap(): void
    {
        $issue = [self::ISSUE => $this->json(['fields' => ['summary' => 'x']])];
        $first = self::API . '/issue/ABC-1/comment?startAt=0&maxResults=100';
        $second = self::API . '/issue/ABC-1/comment?startAt=1&maxResults=100';
        $page = $this->json(['total' => 2, 'comments' => [['id' => '10', 'body' => 'first']]]);

        $failed = (new JiraIssueProvider(self::ENVIRONMENT, new RecordingTrackerHttp([...$issue, $first => $page, $second => 500])))->issueContext('ABC-1');
        self::assertSame(['comments after the first 1: HTTP 500'], $failed->gaps);

        $short = (new JiraIssueProvider(self::ENVIRONMENT, new RecordingTrackerHttp([...$issue, $first => $page, $second => $this->json(['total' => 2, 'comments' => []])])))->issueContext('ABC-1');
        self::assertSame(['Jira counts 2 comments, but only 1 were readable'], $short->gaps);

        $odd = (new JiraIssueProvider(self::ENVIRONMENT, new RecordingTrackerHttp([...$issue, $first => '{}'])))->issueContext('ABC-1');
        self::assertSame(['comments after the first 0: Jira answered without a comment list or its total'], $odd->gaps);
    }

    public function testAnAnswerWithoutFieldsIsAnErrorAndAChecklistMayBeText(): void
    {
        $comments = [self::API . '/issue/ABC-1/comment?startAt=0&maxResults=100' => $this->json(['total' => 0, 'comments' => []])];
        $answer = $this->json(['fields' => ['summary' => 'x', 'customfield_1' => '* [x] Test']]);
        $context = (new JiraIssueProvider(self::ENVIRONMENT, new RecordingTrackerHttp([...$comments, self::ISSUE => $answer])))->issueContext('ABC-1');
        self::assertSame(['Checklist' => '* [x] Test'], $context->details);

        $this->expectException(TrackerRequestFailed::class);
        $this->expectExceptionMessage('without the issue fields');
        (new JiraIssueProvider(self::ENVIRONMENT, new RecordingTrackerHttp([...$comments, self::ISSUE => '{}'])))->issueContext('ABC-1');
    }

    public function testTheSearchReadsEveryPageOfTheConfiguredQuery(): void
    {
        $http = new RecordingTrackerHttp([self::API . '/search' => $this->json(['total' => 1, 'issues' => [
            ['key' => 'ABC-1', 'fields' => ['summary' => 'x', 'status' => ['name' => 'Open'], 'updated' => '2026-12-11T10:17:12.000+0100']],
        ]])]);

        $issues = (new JiraIssueProvider(['JIRA_JQL' => 'project = ABC'] + self::ENVIRONMENT, $http))->fetchActiveIssues('');

        self::assertSame(['ABC-1', 'Open'], [$issues[0]->key, $issues[0]->status]);
        self::assertStringContainsString('"jql":"project = ABC"', (string) $http->requests[0]['body']);
    }

    #[DataProvider('incompleteSearches')]
    public function testAnIncompleteSearchIsAnErrorBecauseMissingIssuesWouldLookInactive(string $answer): void
    {
        $this->expectException(TrackerRequestFailed::class);
        $this->expectExceptionMessage('incomplete search result after 0 issues');
        (new JiraIssueProvider(self::ENVIRONMENT, new RecordingTrackerHttp([self::API . '/search' => $answer])))->fetchActiveIssues('project = ABC');
    }

    /** @return iterable<string, array{string}> */
    public static function incompleteSearches(): iterable
    {
        yield 'no result fields' => ['{}'];
        yield 'empty page before the total' => ['{"total":250,"issues":[]}'];
    }

    #[DataProvider('statuses')]
    public function testTheStatusCategoryDecidesAndAnUnreadableIssueIsUnknown(string|int $answer, ExternalIssueStatus $expected): void
    {
        $http = new RecordingTrackerHttp([self::API . '/issue/ABC-1?fields=status' => $answer]);

        self::assertSame($expected, (new JiraIssueProvider(self::ENVIRONMENT, $http))->issueStatus('ABC-1'));
    }

    /** @return iterable<string, array{string|int, ExternalIssueStatus}> */
    public static function statuses(): iterable
    {
        yield 'done' => ['{"fields":{"status":{"statusCategory":{"key":"done"}}}}', ExternalIssueStatus::Inactive];
        yield 'in progress' => ['{"fields":{"status":{"statusCategory":{"key":"indeterminate"}}}}', ExternalIssueStatus::Active];
        yield 'no category' => ['{"fields":{"status":{"name":"Done"}}}', ExternalIssueStatus::Unknown];
        yield 'not found or not readable' => [404, ExternalIssueStatus::Unknown];
    }

    public function testARefusedLoginIsAnErrorAndNotAStatus(): void
    {
        $this->expectException(TrackerRequestFailed::class);
        (new JiraIssueProvider(self::ENVIRONMENT, new RecordingTrackerHttp([self::API . '/issue/ABC-1?fields=status' => 401])))->issueStatus('ABC-1');
    }

    /** @param array<string, string> $environment */
    #[DataProvider('incompleteSettings')]
    public function testAnIncompleteSettingIsNamedWithoutItsValue(array $environment, string $message): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        new JiraIssueProvider($environment, new RecordingTrackerHttp([]));
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function incompleteSettings(): iterable
    {
        yield 'no server' => [[], 'JIRA_URL'];
        yield 'credentials in the URL' => [['JIRA_URL' => 'https://user:secret@jira.example.test'], 'JIRA_URL must name'];
        yield 'no token' => [['JIRA_URL' => 'https://jira.example.test', 'JIRA_AUTH_SCHEME' => 'bearer'], 'JIRA_TOKEN is missing'];
        yield 'basic without user' => [['JIRA_URL' => 'https://jira.example.test', 'JIRA_TOKEN' => 'x'], 'JIRA_USER or JIRA_TOKEN'];
    }

    /** @param array<string, mixed> $answer */
    private function json(array $answer): string
    {
        return json_encode($answer, JSON_THROW_ON_ERROR);
    }
}
