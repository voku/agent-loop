<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Support;

use voku\AgentKanban\ExternalIssue\ExternalIssueProvider;
use voku\AgentKanban\ExternalIssue\ExternalIssueRecord;

/**
 * A provider that can only list the issues a query returns as active (#1479). Absence from its answer says
 * nothing about whether an issue is closed.
 */
final class ListingOnlyExternalIssueProvider implements ExternalIssueProvider
{
    /** @param list<string> $activeKeys */
    public function __construct(public array $activeKeys = [])
    {
    }

    public function systemName(): string
    {
        return 'tracker';
    }

    public function fetchActiveIssues(string $query): array
    {
        return array_map(
            static fn (string $key): ExternalIssueRecord => new ExternalIssueRecord($key, '', 'Open', null),
            $this->activeKeys,
        );
    }
}
