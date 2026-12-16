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

/**
 * Reads Jira issues through the REST API of Jira Server or Data Center. Read-only.
 *
 * Everything project-specific comes from the process environment: JIRA_URL, JIRA_TOKEN, JIRA_AUTH_SCHEME (`basic` with
 * JIRA_USER, or `bearer`), JIRA_API_VERSION (default 2), JIRA_JQL (the query when the caller gives none) and
 * JIRA_CHECKLIST_FIELD (id of a checklist custom field). The credentials are sent to JIRA_URL only.
 */
final readonly class JiraIssueProvider implements ExternalIssueProvider, ExternalIssueStatusLookup, ExternalIssueContextProvider
{
    private const int PAGE_SIZE = 100;

    private const int MAX_PAGES = 30;

    private const int MAX_JSON_BYTES = 33_554_432;

    private const array FIELDS = [
        'summary', 'description', 'status', 'issuetype', 'created', 'updated', 'reporter', 'priority', 'resolution',
        'labels', 'components', 'fixVersions', 'attachment', 'issuelinks',
    ];

    private string $baseUrl;

    private string $apiUrl;

    private string $authorization;

    /** @var array<string, string> */
    private array $environment;

    /** @param array<string, string>|null $environment null reads the process environment */
    public function __construct(?array $environment = null, private TrackerHttp $http = new CurlTrackerHttp())
    {
        $this->environment = $environment ?? getenv();
        $baseUrl = rtrim($this->setting('JIRA_URL'), '/');
        if (preg_match('#^https?://[^/?\#@]+(?:/[^?\#]*)?$#D', $baseUrl) !== 1) {
            throw new RuntimeException('JIRA_URL must name the Jira server, e.g. https://jira.example.com.');
        }
        $this->baseUrl = $baseUrl;
        $this->apiUrl = $baseUrl . '/rest/api/' . rawurlencode($this->setting('JIRA_API_VERSION', '2'));
        $this->authorization = $this->authorization();
    }

    public function systemName(): string
    {
        return 'jira';
    }

    /** @param string $query JQL; empty uses JIRA_JQL */
    public function fetchActiveIssues(string $query): array
    {
        $jql = $query !== '' ? $query : $this->setting('JIRA_JQL');
        if ($jql === '') {
            throw new RuntimeException('Jira needs a JQL query: pass --query or set JIRA_JQL.');
        }

        $records = [];
        $startAt = 0;
        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            $answer = $this->api('/search', json_encode([
                'jql' => $jql,
                'startAt' => $startAt,
                'maxResults' => self::PAGE_SIZE,
                'fields' => ['summary', 'status', 'updated'],
            ], JSON_THROW_ON_ERROR));
            $issues = $answer->objects('issues');
            foreach ($issues as $issue) {
                $fields = $issue->object('fields');
                $records[] = new ExternalIssueRecord($issue->text('key'), $fields->text('summary'), $fields->object('status')->text('name'), $fields->time('updated'));
            }
            $startAt += count($issues);
            $total = $answer->integer('total');
            // A short list would look like issues that are no longer active.
            if ($total === null || ($issues === [] && $startAt < $total)) {
                throw new TrackerRequestFailed(sprintf('Jira returned an incomplete search result after %d issues.', $startAt));
            }
            if ($startAt >= $total) {
                return $records;
            }
        }

        throw new RuntimeException(sprintf('The Jira query returns more issues than the limit of %d; narrow it.', self::MAX_PAGES * self::PAGE_SIZE));
    }

    public function issueStatus(string $key): ExternalIssueStatus
    {
        try {
            $status = $this->api($this->issuePath($key) . '?fields=status')->object('fields')->object('status');
        } catch (TrackerRequestFailed $exception) {
            if ($exception->isNotFoundOrNotReadable()) {
                return ExternalIssueStatus::Unknown;
            }

            throw $exception;
        }

        return match ($status->object('statusCategory')->text('key')) {
            'done' => ExternalIssueStatus::Inactive,
            'new', 'indeterminate' => ExternalIssueStatus::Active,
            default => ExternalIssueStatus::Unknown,
        };
    }

    public function issueContext(string $key): ExternalIssueContext
    {
        $retrievedAt = new DateTimeImmutable();
        $checklistField = $this->setting('JIRA_CHECKLIST_FIELD');
        $names = $checklistField === '' ? self::FIELDS : [...self::FIELDS, $checklistField];
        $fields = $this->api($this->issuePath($key) . '?fields=' . rawurlencode(implode(',', $names)))->object('fields');
        if (!$fields->has('summary')) {
            throw new TrackerRequestFailed(sprintf('Jira answered for %s without the issue fields.', $key));
        }

        $attachments = [];
        foreach ($fields->objects('attachment') as $file) {
            $url = $file->text('content');
            $attachments[] = new ExternalIssueAttachment(
                $file->text('id'),
                $file->text('filename'),
                $url,
                ExternalIssueAttachment::ORIGIN_ISSUE,
                str_starts_with($url, $this->baseUrl . '/'),
                $file->text('mimeType') ?: null,
                $file->integer('size'),
            );
        }
        $gaps = [];
        $comments = $this->comments($key, $gaps);

        return new ExternalIssueContext(
            system: $this->systemName(),
            key: $key,
            url: $this->baseUrl . '/browse/' . $key,
            title: $fields->text('summary'),
            body: $this->richText($fields, 'description'),
            status: $fields->object('status')->text('name'),
            author: $this->person($fields->object('reporter')),
            createdAt: $fields->time('created'),
            updatedAt: $fields->time('updated'),
            retrievedAt: $retrievedAt,
            comments: $comments,
            attachments: $attachments,
            details: $this->details($fields, $checklistField),
            gaps: $gaps,
        );
    }

    public function fetchAttachment(string $key, ExternalIssueAttachment $attachment, int $maxBytes): string
    {
        return $this->http->read($attachment->url, [$this->baseUrl . '/'], $maxBytes, $this->authorization);
    }

    /**
     * @param list<string> $gaps
     *
     * @return list<ExternalIssueComment>
     */
    private function comments(string $key, array &$gaps): array
    {
        $comments = [];
        $startAt = 0;
        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            try {
                $answer = $this->api(sprintf('%s/comment?startAt=%d&maxResults=%d', $this->issuePath($key), $startAt, self::PAGE_SIZE));
            } catch (TrackerRequestFailed $exception) {
                $gaps[] = sprintf('comments after the first %d: %s', $startAt, $exception->getMessage());

                return $comments;
            }
            $listed = $answer->objects('comments');
            if (!$answer->has('comments') || $answer->integer('total') === null) {
                $gaps[] = sprintf('comments after the first %d: Jira answered without a comment list or its total', $startAt);
            }
            foreach ($listed as $comment) {
                $id = $comment->text('id');
                $comments[] = new ExternalIssueComment(
                    $id,
                    $this->person($comment->object('author')),
                    $comment->time('created'),
                    $comment->time('updated'),
                    $this->richText($comment, 'body'),
                    $this->baseUrl . '/browse/' . $key . '?focusedCommentId=' . $id,
                );
            }
            $startAt += count($listed);
            $total = $answer->integer('total') ?? $startAt;
            if ($startAt >= $total) {
                return $comments;
            }
            if ($listed === []) {
                $gaps[] = sprintf('Jira counts %d comments, but only %d were readable', $total, $startAt);

                return $comments;
            }
        }
        $gaps[] = sprintf('comments after the first %d', $startAt);

        return $comments;
    }

    /** @return array<string, string> */
    private function details(TrackerFields $fields, string $checklistField): array
    {
        $names = static fn (string $field): string => implode(', ', array_filter(array_map(static fn (TrackerFields $entry): string => $entry->text('name'), $fields->objects($field))));
        $values = array_filter([
            'Type' => $fields->object('issuetype')->text('name'),
            'Priority' => $fields->object('priority')->text('name'),
            'Resolution' => $fields->object('resolution')->text('name'),
            'Labels' => implode(', ', $fields->texts('labels')),
            'Components' => $names('components'),
            'Fix versions' => $names('fixVersions'),
        ]);

        $links = [];
        foreach ($fields->objects('issuelinks') as $link) {
            foreach (['inwardIssue' => 'inward', 'outwardIssue' => 'outward'] as $side => $label) {
                if ($link->has($side)) {
                    $issue = $link->object($side);
                    $links[] = sprintf('- %s %s: %s', $link->object('type')->text($label), $issue->text('key'), $issue->object('fields')->text('summary'));
                }
            }
        }

        $checklist = [];
        foreach ($checklistField === '' ? [] : $fields->objects($checklistField) as $item) {
            $name = $item->text('name');
            if ($name !== '') {
                $checklist[] = $item->flag('isHeader') ? '- **' . $name . '**' : sprintf('- [%s] %s', $item->flag('checked') ? 'x' : ' ', $name);
            }
        }

        return array_filter([
            'Fields' => implode("\n", array_map(static fn (string $label, string $value): string => '- ' . $label . ': ' . $value, array_keys($values), $values)),
            'Checklist' => $checklist === [] && $checklistField !== '' ? $this->richText($fields, $checklistField) : implode("\n", $checklist),
            'Linked issues' => implode("\n", $links),
        ]);
    }

    /** API version 2 returns wiki text, version 3 the Atlassian Document Format. */
    private function richText(TrackerFields $fields, string $name): string
    {
        $text = $fields->text($name);

        return $text !== '' ? $text : trim($this->documentText($fields->object($name)));
    }

    private function documentText(TrackerFields $node): string
    {
        $attributes = $node->object('attrs');
        $text = match ($node->text('type')) {
            'text' => $node->verbatim('text'),
            'hardBreak' => "\n",
            'mention', 'emoji' => $attributes->text('text'),
            'inlineCard', 'blockCard' => $attributes->text('url'),
            default => '',
        };
        foreach ($node->objects('content') as $child) {
            $text .= $this->documentText($child);
        }

        return match ($node->text('type')) {
            'paragraph', 'heading', 'codeBlock', 'blockquote', 'tableRow' => rtrim($text) . "\n",
            'listItem' => '- ' . $text,
            'tableCell', 'tableHeader' => rtrim($text) . ' | ',
            default => $text,
        };
    }

    private function person(TrackerFields $person): ?string
    {
        return $person->text('displayName') ?: ($person->text('name') ?: null);
    }

    private function issuePath(string $key): string
    {
        if (preg_match('/^[A-Z][A-Z0-9_]*-\d+$/D', $key) !== 1) {
            throw new RuntimeException(sprintf('"%s" is no Jira issue key.', $key));
        }

        return '/issue/' . $key;
    }

    private function api(string $path, ?string $jsonBody = null): TrackerFields
    {
        $answer = $this->http->read($this->apiUrl . $path, [$this->baseUrl . '/'], self::MAX_JSON_BYTES, $this->authorization, $jsonBody);

        return TrackerFields::fromJson($answer, 'Jira');
    }

    private function authorization(): string
    {
        $token = $this->setting('JIRA_TOKEN');
        $user = $this->setting('JIRA_USER');

        return match ($scheme = strtolower($this->setting('JIRA_AUTH_SCHEME', 'basic'))) {
            'bearer' => $token !== '' ? 'Bearer ' . $token : throw new RuntimeException('JIRA_TOKEN is missing.'),
            'basic' => $user !== '' && $token !== '' ? 'Basic ' . base64_encode($user . ':' . $token) : throw new RuntimeException('JIRA_USER or JIRA_TOKEN is missing.'),
            default => throw new RuntimeException(sprintf('Unsupported JIRA_AUTH_SCHEME "%s"; use basic or bearer.', $scheme)),
        };
    }

    private function setting(string $name, string $default = ''): string
    {
        $value = trim($this->environment[$name] ?? '');

        return $value === '' ? $default : $value;
    }
}
