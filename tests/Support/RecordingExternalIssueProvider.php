<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Support;

use RuntimeException;
use voku\AgentKanban\ExternalIssue\ExternalIssueProvider;
use voku\AgentKanban\ExternalIssue\ExternalIssueRecord;
use voku\AgentKanban\ExternalIssue\ExternalIssueStatus;
use voku\AgentKanban\ExternalIssue\ExternalIssueStatusLookup;

/**
 * An in-memory external issue provider an embedding host would inject (#1478). It never touches a network
 * and records every query it receives. It answers status lookups explicitly (#1479): a key in $activeKeys is
 * active, any other key is inactive.
 */
final class RecordingExternalIssueProvider implements ExternalIssueProvider, ExternalIssueStatusLookup
{
    /** @var list<string> */
    private array $queries = [];

    /** @param list<string> $activeKeys */
    public function __construct(public array $activeKeys = [], public bool $fail = false)
    {
    }

    /** @return list<string> the queries received, in order */
    public function queries(): array
    {
        return $this->queries;
    }

    public function systemName(): string
    {
        return 'tracker';
    }

    public function fetchActiveIssues(string $query): array
    {
        $this->queries[] = $query;
        if ($this->fail) {
            throw new RuntimeException('tracker unreachable');
        }

        return array_map(
            static fn (string $key): ExternalIssueRecord => new ExternalIssueRecord($key, '', 'Open', null),
            $this->activeKeys,
        );
    }

    public function issueStatus(string $key): ExternalIssueStatus
    {
        $this->queries[] = 'status:' . $key;
        if ($this->fail) {
            throw new RuntimeException('tracker unreachable');
        }

        return in_array($key, $this->activeKeys, true) ? ExternalIssueStatus::Active : ExternalIssueStatus::Inactive;
    }
}
