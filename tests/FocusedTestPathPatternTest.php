<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Workflow\FocusedTestPathPattern;

final class FocusedTestPathPatternTest extends TestCase
{
    /** @return iterable<string, array{string, string, bool}> */
    public static function matchCases(): iterable
    {
        yield 'double star spans directories' => ['tests/**/*Test.php', 'tests/Unit/Deep/FooTest.php', true];
        yield 'double star matches zero directories' => ['tests/**/*Test.php', 'tests/FooTest.php', true];
        yield 'double star keeps the fixed prefix' => ['tests/**/*Test.php', 'src/FooTest.php', false];
        yield 'single star stays in one segment' => ['tests/*Test.php', 'tests/Unit/FooTest.php', false];
        yield 'single star in one segment' => ['tests/*Test.php', 'tests/FooTest.php', true];
        yield 'co-located Codeception Cest' => ['src/**/*UnitCest.php', 'src/Billing/InvoiceUnitCest.php', true];
        yield 'co-located Cest needs its suffix' => ['src/**/*UnitCest.php', 'src/Billing/Invoice.php', false];
        yield 'leading double star' => ['**/*Test.php', 'packages/a/tests/FooTest.php', true];
        yield 'dot is literal' => ['test/**/*.test.ts', 'test/a/fooXtestXts', false];
        yield 'dot pattern matches' => ['test/**/*.test.ts', 'test/a/foo.test.ts', true];
        yield 'regex characters are literal' => ['tests/(a)+/*Test.php', 'tests/(a)+/FooTest.php', true];
        yield 'regex characters do not act' => ['tests/(a)+/*Test.php', 'tests/aa/FooTest.php', false];
        yield 'no suffix extension' => ['tests/**/*Test.php', 'tests/FooTest.php.bak', false];
        yield 'double star still spans a dot-prefixed directory' => ['tests/**/*Test.php', 'tests/.hidden/FooTest.php', true];
        yield 'single star still matches one ordinary segment' => ['tests/*/FooTest.php', 'tests/Unit/FooTest.php', true];
        // #1263: no wildcard stands for an empty, "." or ".." segment.
        yield 'double star never spans a parent segment' => ['tests/**/*Test.php', 'tests/../src/FooTest.php', false];
        yield 'double star never spans a current segment' => ['tests/**/*Test.php', 'tests/./FooTest.php', false];
        yield 'leading double star never spans a parent segment' => ['**/*Test.php', '../FooTest.php', false];
        yield 'single star segment is never a parent' => ['tests/*/FooTest.php', 'tests/../FooTest.php', false];
        yield 'single star segment is never current' => ['tests/*/FooTest.php', 'tests/./FooTest.php', false];
        yield 'single star segment is never empty' => ['tests/*/FooTest.php', 'tests//FooTest.php', false];
        yield 'star dot segment is never a parent' => ['tests/*./FooTest.php', 'tests/../FooTest.php', false];
        yield 'star dot segment is never current' => ['tests/*./FooTest.php', 'tests/./FooTest.php', false];
    }

    #[DataProvider('matchCases')]
    public function testMatches(string $pattern, string $path, bool $expected): void
    {
        self::assertSame($expected, FocusedTestPathPattern::fromString($pattern)->matches($path));
    }

    /** @return iterable<string, array{string}> */
    public static function invalidPatterns(): iterable
    {
        yield 'empty' => [''];
        yield 'absolute' => ['/tests/*Test.php'];
        yield 'windows drive' => ['C:/tests/*Test.php'];
        yield 'parent traversal' => ['../tests/*Test.php'];
        yield 'empty segment' => ['tests//*Test.php'];
        yield 'partial double star' => ['tests/a**/*Test.php'];
        yield 'everything' => ['**'];
        yield 'every file in a directory' => ['tests/*'];
        yield 'every file below a directory' => ['src/**'];
        yield 'every file with any extension' => ['**/*.*'];
    }

    #[DataProvider('invalidPatterns')]
    public function testRejectsUnusablePatterns(string $pattern): void
    {
        $this->expectException(InvalidArgumentException::class);
        FocusedTestPathPattern::fromString($pattern);
    }

    public function testListFromConfigWarnsAboutAndSkipsUnusableEntriesAndSortsTheRest(): void
    {
        $warnings = [];
        $patterns = FocusedTestPathPattern::listFromConfig(
            ['tests/**/*Test.php', 7, '**', './src/**/*Cest.php', 'tests/**/*Test.php'],
            $warnings,
        );

        self::assertSame(
            ['src/**/*Cest.php', 'tests/**/*Test.php'],
            array_map(static fn (FocusedTestPathPattern $pattern): string => $pattern->pattern, $patterns),
        );
        self::assertCount(2, $warnings);
        self::assertStringContainsString('entries must be strings', $warnings[0]);
        self::assertStringContainsString('must name test files', $warnings[1]);
    }

    public function testListFromConfigKeepsButWarnsAboutExtensionOnlyFileNames(): void
    {
        $warnings = [];
        $patterns = FocusedTestPathPattern::listFromConfig(['**/*.php', 'tests/**/*.ts', 'tests/**/*Test.php'], $warnings);

        self::assertCount(3, $patterns);
        self::assertCount(2, $warnings);
        self::assertStringContainsString('**/*.php matches every file with that extension', $warnings[0]);
        self::assertStringContainsString('tests/**/*.ts matches every file with that extension', $warnings[1]);
    }

    public function testListFromConfigRefusesANonList(): void
    {
        $warnings = [];
        self::assertSame([], FocusedTestPathPattern::listFromConfig('tests/**/*Test.php', $warnings));
        self::assertStringContainsString('must be a list', $warnings[0]);
    }
}
