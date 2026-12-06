<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Support;

use RuntimeException;
use voku\AgentKanban\ExternalIssue\ExternalIssueProvider;
use voku\AgentKanban\ExternalIssue\ExternalIssueRecord;

/**
 * An in-memory external issue provider a test declares in init config (#1478). It never talks to a network:
 * a test sets the active issue keys it reports, and counts the queries it received.
 */
final class RecordingExternalIssueProvider implements ExternalIssueProvider
{
    /** @var list<string> */
    public static array $activeKeys = [];

    /** @var list<string> */
    public static array $queries = [];

    public static bool $fail = false;

    public static function reset(): void
    {
        self::$activeKeys = [];
        self::$queries = [];
        self::$fail = false;
    }

    public function systemName(): string
    {
        return 'tracker';
    }

    public function fetchActiveIssues(string $query): array
    {
        self::$queries[] = $query;
        if (self::$fail) {
            throw new RuntimeException('tracker is unreachable');
        }

        return array_map(
            static fn (string $key): ExternalIssueRecord => new ExternalIssueRecord($key, '', 'Open', null),
            self::$activeKeys,
        );
    }
}
