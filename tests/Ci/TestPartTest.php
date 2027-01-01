<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Ci;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** CI runs the tests in parts. A file in no part would never run there, and CI would stay green. */
final class TestPartTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../..';

    public function testEveryTestFileIsInExactlyOnePart(): void
    {
        $root = (string) realpath(self::ROOT);
        $expected = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/tests', FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = (string) $file;
            if (str_ends_with($path, 'Test.php') && !str_starts_with($path, $root . '/tests/PHPStan/')) {
                $expected[] = $path;
            }
        }
        sort($expected);

        $parts = array_map(fn (string $share): array => $this->files($share), ['1/3', '2/3', '3/3']);
        $all = array_merge(...$parts);
        sort($all);

        self::assertSame($expected, $all);
        self::assertLessThanOrEqual(1, max(array_map(count(...), $parts)) - min(array_map(count(...), $parts)));
    }

    public function testAPartKeepsTheSettingsOfTheWholeSuite(): void
    {
        $whole = simplexml_load_file(self::ROOT . '/phpunit.xml');
        $part = simplexml_load_string($this->part('2/3')[1]);
        self::assertNotFalse($whole);
        self::assertNotFalse($part);

        self::assertFileExists((string) $part['bootstrap']);
        self::assertSame((string) realpath(self::ROOT . '/' . $whole['bootstrap']), realpath((string) $part['bootstrap']));
        unset($whole['bootstrap'], $part['bootstrap'], $whole->testsuites, $part->testsuites);
        self::assertXmlStringEqualsXmlString((string) $whole->asXML(), (string) $part->asXML());
    }

    #[DataProvider('invalidShares')]
    public function testAShareThatDoesNotExistIsRefused(string $share): void
    {
        [$exitCode, $output] = $this->part($share);

        self::assertSame(2, $exitCode);
        self::assertSame('', $output);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidShares(): iterable
    {
        yield 'none' => [''];
        yield 'before the first' => ['0/3'];
        yield 'after the last' => ['4/3'];
        yield 'no number of parts' => ['1'];
        yield 'more than a share' => ["1/3\n"];
    }

    /** @return list<string> */
    private function files(string $share): array
    {
        [$exitCode, $output] = $this->part($share);
        self::assertSame(0, $exitCode);
        $configuration = simplexml_load_string($output);
        self::assertNotFalse($configuration);
        $files = [];
        foreach ($configuration->xpath('//testsuite[@name = "agent-loop"]/file') ?: [] as $file) {
            $files[] = (string) $file;
        }

        return $files;
    }

    /** @return array{int, string} */
    private function part(string $share): array
    {
        $process = proc_open([PHP_BINARY, self::ROOT . '/tools/test-part.php', $share], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);

        return [proc_close($process), $output];
    }
}
