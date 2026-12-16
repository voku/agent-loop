<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\ExternalIssue;

use DateTimeImmutable;
use voku\AgentKanban\ExternalIssue\ExternalIssueAttachment;
use voku\AgentKanban\ExternalIssue\ExternalIssueContext;
use voku\AgentKanban\ExternalIssue\ExternalIssueContextProvider;
use voku\AgentKanban\ExternalIssue\ExternalIssueProvider;
use voku\AgentKanban\ExternalIssue\ExternalIssueRecord;

/** A tracker without a server: STUB_SYSTEM names it, STUB_TEXT is what its issues say, STUB_KEY its one GitHub issue. */
final class StubIssueProvider implements ExternalIssueProvider, ExternalIssueContextProvider
{
    public const string PNG = "\x89PNG\r\n\x1a\npixels";

    public function systemName(): string
    {
        return (string) getenv('STUB_SYSTEM');
    }

    public function fetchActiveIssues(string $query): array
    {
        $keys = $this->systemName() === 'github' ? [(string) getenv('STUB_KEY')] : ['ABC-1', 'ABC-9'];

        return array_map(static fn (string $key): ExternalIssueRecord => new ExternalIssueRecord($key, 'Tracker title', 'Planned', null), $keys);
    }

    public function issueContext(string $key): ExternalIssueContext
    {
        $time = new DateTimeImmutable('2026-01-01T00:00:00+00:00');

        return new ExternalIssueContext(
            $this->systemName(),
            $key,
            'https://tracker.example/' . rawurlencode($key),
            'Tracker title',
            (string) getenv('STUB_TEXT'),
            'Planned',
            null,
            $time,
            $time,
            $time,
            attachments: [new ExternalIssueAttachment('shot', 'shot.png', 'https://tracker.example/shot.png', ExternalIssueAttachment::ORIGIN_BODY, true)],
        );
    }

    public function fetchAttachment(string $key, ExternalIssueAttachment $attachment, int $maxBytes): string
    {
        return self::PNG;
    }
}
