<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Workflow\ValidationDiagnostic;
use voku\AgentLoop\Workflow\ValidationDiagnosticStore;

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

    public function testAnErrorBeforeTheCutIsStillParsedWhileOnlyTheTailIsStored(): void
    {
        $early = "PHP Parse error:  syntax error, unexpected token \"}\" in src/Early.php on line 3\n";
        $output = $early . str_repeat("later progress line\n", 4000);
        self::assertGreaterThan(self::LIMIT, strlen($output));

        $diagnostic = $this->diagnostic($output);

        self::assertStringNotContainsString('src/Early.php', $diagnostic->rawOutput);
        self::assertSame(self::LIMIT, strlen($diagnostic->rawOutput));
        self::assertNotSame([], $diagnostic->errors);
        self::assertStringContainsString('syntax error', $diagnostic->errors[0]['message']);
        self::assertSame('src/Early.php', $diagnostic->errors[0]['file'] ?? null);
    }

    public function testTheCutNeverSplitsAThreeOrFourByteCharacter(): void
    {
        foreach (['€' => 3, '😀' => 4] as $character => $bytes) {
            self::assertSame($bytes, strlen($character));
            for ($intoCharacter = 1; $intoCharacter < $bytes; ++$intoCharacter) {
                // The plain byte cut lands $intoCharacter bytes inside the character.
                $output = $character . str_repeat('d', self::LIMIT - $bytes + $intoCharacter);
                self::assertSame(self::LIMIT + $intoCharacter, strlen($output));

                $tail = $this->diagnostic($output)->rawOutput;

                self::assertTrue(mb_check_encoding($tail, 'UTF-8'), $character . ' split at byte ' . $intoCharacter);
                self::assertSame(str_repeat('d', self::LIMIT - $bytes + $intoCharacter), $tail);
            }
        }
    }

    public function testInvalidUtf8OutputIsStillRecorded(): void
    {
        $root = sys_get_temp_dir() . '/agent-loop-diagnostic-' . bin2hex(random_bytes(6));
        mkdir($root, 0o775, true);
        try {
            $output = "valid prefix ü\n\xC3\x28 broken byte\n\xFF\xFE binary tail\n";
            self::assertFalse(mb_check_encoding($output, 'UTF-8'));

            $store = new ValidationDiagnosticStore($root);
            $store->record($this->diagnostic($output));
            $stored = $store->find('GH-1172');

            self::assertNotNull($stored);
            self::assertTrue(mb_check_encoding($stored->rawOutput, 'UTF-8'));
            self::assertStringStartsWith("valid prefix ü\n", $stored->rawOutput);
            self::assertStringContainsString("\u{FFFD}", $stored->rawOutput);
            self::assertStringContainsString(' binary tail', $stored->rawOutput);
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    private function diagnostic(string $output): ValidationDiagnostic
    {
        return ValidationDiagnostic::fromExecution('GH-1172', 1, 'php -l src/Late.php', 2, $output);
    }
}
