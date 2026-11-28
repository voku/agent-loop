<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Workflow\ValidationDiagnostic;

/**
 * The persisted raw_output keeps the end of a failing command's output, where the
 * error that explains the failure is usually printed (#1172).
 */
final class ValidationDiagnosticTest extends TestCase
{
    private const int LIMIT = 32768;

    public function testLongEarlyOutputKeepsTheLateError(): void
    {
        $late = "PHP Parse error:  syntax error, unexpected end of file in src/Late.php on line 9\n";
        $output = str_repeat("deprecation notice from an early dependency\n", 2000) . $late;
        self::assertGreaterThan(80000, strlen($output));

        $diagnostic = $this->diagnostic($output);

        self::assertSame(self::LIMIT, strlen($diagnostic->rawOutput));
        self::assertSame(substr($output, -self::LIMIT), $diagnostic->rawOutput);
        self::assertStringEndsWith($late, $diagnostic->rawOutput);
        self::assertSame(2, $diagnostic->exitCode);
        self::assertSame(ValidationDiagnostic::TOOL_PHP_LINTER, $diagnostic->toolCategory);
        self::assertSame($this->diagnostic(substr($output, -200))->errors, $diagnostic->errors, 'Errors are parsed from the full output, as before.');
    }

    public function testOutputUpToTheLimitIsStoredUnchanged(): void
    {
        foreach (['', "short failure\n", str_repeat('a', self::LIMIT)] as $output) {
            self::assertSame($output, $this->diagnostic($output)->rawOutput);
        }

        $oneOver = 'X' . str_repeat('b', self::LIMIT);
        self::assertSame(str_repeat('b', self::LIMIT), $this->diagnostic($oneOver)->rawOutput);
    }

    public function testTheCutNeverSplitsAMultiByteCharacter(): void
    {
        // "ü" is two bytes; the plain byte cut would start on its second byte.
        $output = 'ü' . str_repeat('c', self::LIMIT - 1);
        self::assertSame(self::LIMIT + 1, strlen($output));

        $tail = $this->diagnostic($output)->rawOutput;

        self::assertSame(str_repeat('c', self::LIMIT - 1), $tail);
        self::assertTrue(mb_check_encoding($tail, 'UTF-8'));
        self::assertLessThanOrEqual(self::LIMIT, strlen($tail));
    }

    private function diagnostic(string $output): ValidationDiagnostic
    {
        return ValidationDiagnostic::fromExecution('GH-1172', 1, 'php -l src/Late.php', 2, $output);
    }
}
