<?php

declare(strict_types=1);

namespace voku\AgentLoop\ExternalIssue;

use DateTimeImmutable;
use RuntimeException;
use voku\AgentKanban\ExternalIssue\ExternalIssueAttachment;
use voku\AgentKanban\ExternalIssue\ExternalIssueComment;
use voku\AgentKanban\ExternalIssue\ExternalIssueContext;
use voku\AgentKanban\ExternalIssue\ExternalIssueContextProvider;
use voku\AgentKanban\ExternalIssue\ExternalIssueProvider;
use voku\AgentKanban\ExternalIssue\ExternalIssueRecord;
use voku\AgentKanban\ExternalIssue\ExternalIssueStatus;
use voku\AgentKanban\ExternalIssue\ExternalIssueStatusLookup;
use voku\AgentLoop\Process\CommandProcessRunner;

/**
 * Reads GitHub issues through the GitHub CLI (`gh api`), so GitHub decides what the caller's own login may see and no
 * token passes through this class. Issue keys are `owner/repo#number`. Read-only.
 *
 * GitHub has no attachment API: uploads are links in the text. The rendered HTML of a text carries a short-lived
 * signed link for each uploaded image the caller may see, so an image is read without sending any credential to a
 * file host.
 */
final readonly class GitHubIssueProvider implements ExternalIssueProvider, ExternalIssueStatusLookup, ExternalIssueContextProvider
{
    private const int PAGE_SIZE = 100;

    private const int MAX_PAGES = 30;

    private const int TIMEOUT_SECONDS = 60;

    private const string UPLOADED_IMAGE = '#^https://private-user-images\.githubusercontent\.com/\d+/(\d+-([0-9a-f-]{36})\.[a-z0-9]+)\?#i';

    private const string LEGACY_IMAGE = '#^https://(?:user-images\.githubusercontent\.com|cloud\.githubusercontent\.com/assets)/\d+/(\d+[-/]([0-9a-f-]{36})\.[a-z0-9]+)$#i';

    private const string UPLOADED_FILE = '#^https://github\.com/(?:user-attachments|[\w.-]+/[\w.-]+)/files/(\d+)/([^/?\#]+)$#';

    /** @var non-empty-list<string> where GitHub serves uploads from */
    private const array FILE_ADDRESSES = [
        'https://private-user-images.githubusercontent.com/',
        'https://user-images.githubusercontent.com/',
        'https://cloud.githubusercontent.com/',
        'https://objects.githubusercontent.com/',
        'https://github.com/',
    ];

    /** @param non-empty-list<string> $command the GitHub CLI invocation; tests replace it */
    public function __construct(
        private array $command = ['gh'],
        private TrackerHttp $http = new CurlTrackerHttp(),
        private CommandProcessRunner $processes = new CommandProcessRunner(),
    ) {
    }

    public function systemName(): string
    {
        return 'github';
    }

    /** @param string $query the repository, `owner/repo`; its open issues are the active ones */
    public function fetchActiveIssues(string $query): array
    {
        if (preg_match('#^(?!\.{1,2}/)[\w.-]+/(?!\.{1,2}$)[\w.-]+$#D', $query) !== 1) {
            throw new RuntimeException('The query for GitHub is a repository, e.g. --query=owner/repo.');
        }

        $records = [];
        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            $issues = $this->listing(sprintf('repos/%s/issues?state=open&per_page=%d&page=%d', $query, self::PAGE_SIZE, $page));
            foreach ($issues as $issue) {
                // GitHub lists pull requests as issues.
                if (!$issue->has('pull_request')) {
                    $records[] = new ExternalIssueRecord($query . '#' . $issue->text('number'), $issue->text('title'), $issue->text('state'), $issue->time('updated_at'));
                }
            }
            if (count($issues) < self::PAGE_SIZE) {
                return $records;
            }
        }

        throw new RuntimeException(sprintf('%s has more open issues than the limit of %d.', $query, self::MAX_PAGES * self::PAGE_SIZE));
    }

    public function issueStatus(string $key): ExternalIssueStatus
    {
        try {
            $state = $this->api($this->endpoint($key))->text('state');
        } catch (TrackerRequestFailed $exception) {
            if ($exception->isNotFoundOrNotReadable()) {
                return ExternalIssueStatus::Unknown;
            }

            throw $exception;
        }

        return match ($state) {
            'open' => ExternalIssueStatus::Active,
            'closed' => ExternalIssueStatus::Inactive,
            default => ExternalIssueStatus::Unknown,
        };
    }

    public function issueContext(string $key): ExternalIssueContext
    {
        $retrievedAt = new DateTimeImmutable();
        $issue = $this->api($this->endpoint($key));
        if (!$issue->has('title')) {
            throw new TrackerRequestFailed(sprintf('GitHub answered for %s without the issue fields.', $key));
        }
        $state = $issue->text('state');
        $reason = $issue->text('state_reason');
        $attachments = $this->attachments($issue, ExternalIssueAttachment::ORIGIN_BODY);

        $comments = [];
        $gaps = [];
        foreach ($this->comments($key, $gaps) as $comment) {
            $id = $comment->text('id');
            $comments[] = new ExternalIssueComment(
                $id,
                $comment->object('user')->text('login') ?: null,
                $comment->time('created_at'),
                $comment->time('updated_at'),
                $comment->text('body'),
                $comment->text('html_url'),
            );
            $attachments += $this->attachments($comment, ExternalIssueAttachment::ORIGIN_COMMENT_PREFIX . $id);
        }
        $expected = $issue->integer('comments') ?? 0;
        if ($gaps === [] && count($comments) < $expected) {
            $gaps[] = sprintf('GitHub counts %d comments, but only %d were readable', $expected, count($comments));
        }

        return new ExternalIssueContext(
            system: $this->systemName(),
            key: $key,
            url: $issue->text('html_url'),
            title: $issue->text('title'),
            body: $issue->text('body'),
            status: $state . ($state === 'closed' && $reason !== '' ? ' (' . $reason . ')' : ''),
            author: $issue->object('user')->text('login') ?: null,
            createdAt: $issue->time('created_at'),
            updatedAt: $issue->time('updated_at'),
            retrievedAt: $retrievedAt,
            comments: $comments,
            attachments: array_map(static fn (array $found): ExternalIssueAttachment => $found[0], array_values($attachments)),
            gaps: $gaps,
        );
    }

    public function fetchAttachment(string $key, ExternalIssueAttachment $attachment, int $maxBytes): string
    {
        // The signed link is valid for minutes, so it is read again instead of being part of the context.
        $endpoint = str_starts_with($attachment->origin, ExternalIssueAttachment::ORIGIN_COMMENT_PREFIX)
            ? sprintf('repos/%s/issues/comments/%d', $this->repository($key), (int) substr($attachment->origin, strlen(ExternalIssueAttachment::ORIGIN_COMMENT_PREFIX)))
            : $this->endpoint($key);
        $found = $this->attachments($this->api($endpoint), $attachment->origin)[$attachment->id] ?? null;
        if ($found === null || $found[1] === null) {
            throw new TrackerRequestFailed(sprintf('Attachment "%s" is no longer part of %s of %s.', $attachment->id, $attachment->origin, $key));
        }

        return $this->http->read($found[1], self::FILE_ADDRESSES, $maxBytes);
    }

    /**
     * @param list<string> $gaps
     *
     * @return list<TrackerFields>
     */
    private function comments(string $key, array &$gaps): array
    {
        $comments = [];
        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            try {
                $listed = $this->listing(sprintf('%s/comments?per_page=%d&page=%d', $this->endpoint($key), self::PAGE_SIZE, $page));
            } catch (TrackerRequestFailed $exception) {
                $gaps[] = sprintf('comments from page %d on: %s', $page, $exception->getMessage());

                return $comments;
            }
            array_push($comments, ...$listed);
            if (count($listed) < self::PAGE_SIZE) {
                return $comments;
            }
        }
        $gaps[] = sprintf('comments after the first %d', count($comments));

        return $comments;
    }

    /**
     * The images and files a rendered text refers to, in text order.
     *
     * @return array<string, array{ExternalIssueAttachment, string|null}> by attachment id, with the link to read it from
     */
    private function attachments(TrackerFields $text, string $origin): array
    {
        // In GitHub's HTML an image on a foreign host is proxied and keeps its address in data-canonical-src. An uploaded
        // video has that attribute too, with its signed link, so an upload is recognised by the link itself.
        preg_match_all('#<(?:img|video)\b[^>]*>|<a\b[^>]*>#i', $text->text('body_html'), $tags);
        $attachments = [];
        foreach ($tags[0] as $tag) {
            $isLink = stripos($tag, '<a') === 0;
            $link = $this->attribute($tag, $isLink ? 'href' : 'src');
            $canonical = $isLink ? '' : $this->attribute($tag, 'data-canonical-src');
            if (preg_match(self::UPLOADED_IMAGE, $link, $matches) === 1 || preg_match(self::LEGACY_IMAGE, $link, $matches) === 1) {
                $attachment = new ExternalIssueAttachment($matches[2], basename($matches[1]), $this->originalUrl($text->text('body'), $matches[2], $link), $origin, true);
            } elseif ($isLink && preg_match(self::UPLOADED_FILE, $link, $matches) === 1) {
                $attachment = new ExternalIssueAttachment($matches[1], rawurldecode($matches[2]), $link, $origin, true);
            } elseif (!$isLink && $link !== '') {
                $isSigned = str_starts_with($canonical, 'https://private-user-images.githubusercontent.com/');
                $url = $canonical === '' || $isSigned ? explode('?', $link, 2)[0] : $canonical;
                $attachment = new ExternalIssueAttachment(substr(sha1($url), 0, 12), basename((string) parse_url($url, PHP_URL_PATH)) ?: 'image', $url, $origin, false);
                $link = null;
            } else {
                continue;
            }
            $attachments[$attachment->id] ??= [$attachment, $link];
        }

        return $attachments;
    }

    /** The link as the author's text has it, never the signed one. */
    private function originalUrl(string $markdown, string $uuid, string $link): string
    {
        return preg_match('#https://[^\s"\'<>()]*' . preg_quote($uuid, '#') . '[^\s"\'<>()?]*#', $markdown, $matches) === 1
            ? $matches[0]
            : explode('?', $link, 2)[0];
    }

    private function attribute(string $tag, string $name): string
    {
        return preg_match('#\s' . $name . '="([^"]*)"#i', $tag, $matches) === 1 ? html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5) : '';
    }

    private function endpoint(string $key): string
    {
        return sprintf('repos/%s/issues/%s', $this->repository($key), substr((string) strrchr($key, '#'), 1));
    }

    private function repository(string $key): string
    {
        if (preg_match('~^((?!\.{1,2}/)[\w.-]+/(?!\.{1,2}#)[\w.-]+)#[1-9]\d*$~D', $key, $matches) !== 1) {
            throw new RuntimeException(sprintf('"%s" is no GitHub issue; expected "External issue: github:owner/repo#number".', $key));
        }

        return $matches[1];
    }

    /** @return list<TrackerFields> */
    private function listing(string $endpoint): array
    {
        $answer = $this->api($endpoint);

        return $answer->isList() ? $answer->objects() : throw new TrackerRequestFailed('gh api ' . $endpoint . ' returned no list.');
    }

    private function api(string $endpoint): TrackerFields
    {
        try {
            $result = @$this->processes->run(
                [...$this->command, 'api', '--method', 'GET', '-H', 'Accept: application/vnd.github.full+json', $endpoint],
                (string) getcwd(),
                self::TIMEOUT_SECONDS,
            );
        } catch (RuntimeException $exception) {
            throw new TrackerRequestFailed('Could not run the GitHub CLI "gh"; install it and log in with "gh auth login".', previous: $exception);
        }
        if ($result->exitCode !== 0) {
            $status = preg_match('/\(HTTP (\d{3})\)/', $result->stderr, $matches) === 1 ? (int) $matches[1] : null;

            throw new TrackerRequestFailed(sprintf('gh api %s failed: %s', $endpoint, trim(mb_strcut(mb_scrub($result->stderr, 'UTF-8'), 0, 300, 'UTF-8'))), $status);
        }

        return TrackerFields::fromJson($result->stdout, 'gh api ' . $endpoint);
    }
}
