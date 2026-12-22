<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Run\PipelineNextStep;

#[CoversClass(PipelineNextStep::class)]
final class PipelineNextStepTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function reasons(): iterable
    {
        $stage = 'agent-loop pipeline stage T-1';
        $status = 'agent-loop pipeline status T-1 --format=json';
        yield 'not started' => ['independent review pipeline has not started', $stage];
        yield 'open stage' => ['independent review pipeline is incomplete at stage build', $stage];
        yield 'open stage after a recovery' => ['recovered execution pipeline: independent review pipeline is incomplete at stage build', $stage];
        yield 'waiting for a decision' => ['independent review pipeline is waiting for Attention', $status];
        yield 'changed candidate' => ['recovered execution pipeline: the candidate changed', $status];
        yield 'reason unknown' => ['', $status];
    }

    #[DataProvider('reasons')]
    public function testAnOpenStageIsTheNextStepAndEverythingElseGoesThroughStatus(string $reason, string $command): void
    {
        self::assertSame($command, PipelineNextStep::action('T-1', $reason));
        self::assertSame($command, 'agent-loop ' . implode(' ', PipelineNextStep::arguments('T-1', $reason)));
    }
}
