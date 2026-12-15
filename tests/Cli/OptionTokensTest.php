<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Cli\OptionTokens;

final class OptionTokensTest extends TestCase
{
    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function jsonRequests(): iterable
    {
        yield '--format=json' => [['TASK-1', '--format=json']];
        yield '--json' => [['--json', 'TASK-1']];
        yield '--format json' => [['TASK-1', '--format', 'json']];
        yield 'next to unrelated options' => [['TASK-1', '--by', 'dev', '--format=json', '--details']];
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function noJsonRequests(): iterable
    {
        yield 'no tokens' => [[]];
        yield 'no format option' => [['TASK-1', '--by', 'dev']];
        yield '--format=text' => [['TASK-1', '--format=text']];
        yield '--format text' => [['TASK-1', '--format', 'text']];
        yield '--format as the last token' => [['TASK-1', '--format']];
        yield 'json as a positional value' => [['json']];
        yield 'json as another option value' => [['--by', 'json']];
        yield 'a different case' => [['--format=JSON']];
    }

    /**
     * @param list<string> $tokens
     */
    #[DataProvider('jsonRequests')]
    public function testWantsJsonRecognisesEveryJsonSpelling(array $tokens): void
    {
        self::assertTrue(OptionTokens::wantsJson($tokens));
    }

    /**
     * @param list<string> $tokens
     */
    #[DataProvider('noJsonRequests')]
    public function testWantsJsonIgnoresEverythingElse(array $tokens): void
    {
        self::assertFalse(OptionTokens::wantsJson($tokens));
    }
}
