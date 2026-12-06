<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Support;

use RuntimeException;
use voku\AgentKanban\ExternalIssue\ExternalIssueProvider;
use voku\AgentKanban\ExternalIssue\ExternalIssueRecord;

/**
 * An in-memory external issue provider for #1478 tests; Loop instantiates it from init.json like
 * agent-kanban's `external-sync --provider-class`. It never touches a network.
 */
final class StaticExternalIssueProvider implements ExternalIssueProvider
{
    /** @var list<string> keys reported as active */
    public static array $activeKeys = [];

    public static bool $fail = false;

    /** @var list<string> queries received, in order */
    public static array $queries = [];

    public static function reset(): void
    {
        self::$activeKeys = [];
        self::$fail = false;
        self::$queries = [];
    }

    public function systemName(): string
    {
        return 'tracker';
    }

    public function fetchActiveIssues(string $query): array
    {
        self::$queries[] = $query;
        if (self::$fail) {
            throw new RuntimeException('tracker unreachable');
        }

        return array_map(
            static fn (string $key): ExternalIssueRecord => new ExternalIssueRecord($key, '', 'Open', null),
            self::$activeKeys,
        );
    }
}
