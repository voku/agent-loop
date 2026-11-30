<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Workflow\TaskContract;

/**
 * One predicate decides "rejected, not returned with a change request" for the replanning authority
 * check, the retire predicate and the rejection decision card (#1362).
 */
final class TaskContractRetirableRejectionTest extends TestCase
{
    /** @return iterable<string, array{TaskContract, bool, bool}> */
    public static function contracts(): iterable
    {
        yield 'awaiting approval' => [self::contract(TaskContract::CANDIDATE), false, false];
        yield 'approved' => [self::contract(TaskContract::APPROVED), false, false];
        yield 'superseded' => [self::contract(TaskContract::SUPERSEDED), false, false];
        yield 'change request' => [self::contract(TaskContract::REJECTED, TaskContract::CHANGE_REQUEST), false, false];
        yield 'rejected' => [self::contract(TaskContract::REJECTED, TaskContract::REJECTION), true, true];
        yield 'legacy rejection without a kind' => [self::contract(TaskContract::REJECTED, null), true, true];
        yield 'retired rejection' => [self::contract(TaskContract::REJECTED, TaskContract::REJECTION, 'Lars'), true, false];
        yield 'retired legacy rejection' => [self::contract(TaskContract::REJECTED, null, 'Lars'), true, false];
    }

    #[DataProvider('contracts')]
    public function testRejectionAndRetirablePredicates(TaskContract $contract, bool $rejection, bool $retirable): void
    {
        self::assertSame($rejection, $contract->isRejection());
        self::assertSame($retirable, $contract->isRetirableRejection());
        self::assertSame($contract->isRejection() && !$contract->isRetired(), $contract->isRetirableRejection());
    }

    /** @param TaskContract::REJECTION|TaskContract::CHANGE_REQUEST|null $rejectionKind */
    private static function contract(string $status, ?string $rejectionKind = null, ?string $retiredBy = null): TaskContract
    {
        $rejected = $status === TaskContract::REJECTED;

        return new TaskContract(
            taskId: 'T-1',
            goal: 'Change Foo.',
            scope: ['src/Foo.php'],
            nonGoals: [],
            validation: ['composer ci'],
            status: $status,
            revision: 1,
            createdAt: '2026-01-01T00:00:00+00:00',
            updatedAt: '2026-01-01T00:00:01+00:00',
            path: '/x/contract.json',
            plannedBy: 'planner',
            rejectedBy: $rejected ? 'Lars' : null,
            rejectedAt: $rejected ? '2026-01-01T00:00:02+00:00' : null,
            rejectionReason: $rejected ? 'Not this way.' : null,
            rejectionKind: $rejectionKind,
            retiredBy: $retiredBy,
            retiredAt: $retiredBy === null ? null : '2026-01-01T00:00:03+00:00',
        );
    }
}
