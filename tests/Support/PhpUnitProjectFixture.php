<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Support;

/** A project with one passing test, one class of skipped tests and a folder without tests, for real PHPUnit runs. */
final class PhpUnitProjectFixture
{
    /** Below $directory: tests/PassTest.php, tests/SkipTest.php and empty/. */
    public static function create(string $directory): void
    {
        mkdir($directory . '/tests', 0o775, true);
        mkdir($directory . '/empty', 0o775, true);
        file_put_contents($directory . '/tests/PassTest.php', "<?php\nfinal class PassTest extends \\PHPUnit\\Framework\\TestCase\n{\n    public function testOne(): void { self::assertTrue(true); }\n}\n");
        file_put_contents($directory . '/tests/SkipTest.php', "<?php\nfinal class SkipTest extends \\PHPUnit\\Framework\\TestCase\n{\n    public function testOne(): void { self::markTestSkipped('needs redis'); }\n    public function testTwo(): void { self::markTestSkipped('needs redis'); }\n}\n");
    }

    /** The installed PHPUnit, run in the working directory of the command. */
    public static function command(string $arguments): string
    {
        return escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/vendor/phpunit/phpunit/phpunit') . ' --no-configuration --do-not-cache-result ' . $arguments;
    }
}
