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

    public function testAPhpUnitFailureKeepsItsDiffAndItsLocation(): void
    {
        $errors = $this->phpUnitErrors(<<<'TXT'
        There were 4 failures:

        1) Demo\NthTest::testNth
        Failed asserting that two arrays are identical.
        --- Expected
        +++ Actual
        @@ @@
         Array &0 [
        -    0 => 'b',
        +    0 => 'x',
         ]

        /app/tests/NthTest.php:268

        2) Demo\NthTest::testMessage
        The second key.
        Failed asserting that false is true.

        /app/tests/NthTest.php:12

        3) Demo\NthTest::testMock
        Expectation failed for method name is "count" when invoked 1 time.
        Method was expected to be called 1 time, actually called 0 times.

        4) Demo\NthTest::testData with data set "at 10:30"
        Failed asserting that false is true.

        /app/tests/NthTest.php:20

        FAILURES!
        Tests: 4, Assertions: 4, Failures: 4.
        TXT);

        self::assertSame([
            [
                'message' => "Demo\\NthTest::testNth: Failed asserting that two arrays are identical.\n--- Expected\n+++ Actual\n@@ @@\n Array &0 [\n-    0 => 'b',\n+    0 => 'x',\n ]",
                'file' => '/app/tests/NthTest.php',
                'line' => 268,
            ],
            [
                'message' => "Demo\\NthTest::testMessage: The second key.\nFailed asserting that false is true.",
                'file' => '/app/tests/NthTest.php',
                'line' => 12,
            ],
            ['message' => "Demo\\NthTest::testMock: Expectation failed for method name is \"count\" when invoked 1 time.\nMethod was expected to be called 1 time, actually called 0 times."],
            [
                'message' => 'Demo\NthTest::testData with data set "at 10:30": Failed asserting that false is true.',
                'file' => '/app/tests/NthTest.php',
                'line' => 20,
            ],
        ], $errors);
    }

    public function testTheDiffsOfPhpUnitFailuresAreBounded(): void
    {
        $output = '';
        for ($failure = 1; $failure <= 6; ++$failure) {
            $output .= $failure . ") Demo\\LongTest::test" . $failure . "\nFailed asserting that two arrays are identical.\n--- Expected\n+++ Actual\n@@ @@\n"
                . str_repeat('-' . str_repeat('ü', 300) . "\n", 5000) . str_repeat("+    'actual',\n", 5000)
                . "\n/app/tests/LongTest.php:" . $failure . "\n\n";
        }

        $errors = $this->phpUnitErrors($output);

        self::assertSame([1, 2, 3, 4, 5, 6], array_column($errors, 'line'));
        $lines = explode("\n", $errors[0]['message']);
        self::assertSame(array_fill(0, 5, '-' . str_repeat('ü', 198) . '…'), array_slice($lines, 4, 5));
        self::assertSame(
            ['(more lines: 4995)', ...array_fill(0, 5, "+    'actual',"), '(more lines: 4995)'],
            array_slice($lines, 9),
            'A long expected value leaves room for the actual one.',
        );
        self::assertSame("Demo\\LongTest::test6: Failed asserting that two arrays are identical.\n(more lines: 10003)", $errors[5]['message']);
    }

    public function testAGapInTheDiffOfAPhpUnitFailureStaysVisible(): void
    {
        $errors = $this->phpUnitErrors(<<<'TXT'
        1) Demo\LongTest::testLong
        Failed asserting that two arrays are identical.
        --- Expected
        +++ Actual
        @@ @@
         Array &0 [
             0 => 1,
             1 => 2,
        -    2 => 3,
        +    2 => 0,
             3 => 4,
             4 => 5,
             5 => 6,
        @@ @@
             27 => 28,
             28 => 29,
             29 => 30,
        -    30 => 31,
        +    30 => 0,
             31 => 32,
         ]

        /app/tests/LongTest.php:7
        TXT);

        self::assertSame(<<<'TXT'
        Demo\LongTest::testLong: Failed asserting that two arrays are identical.
        --- Expected
        +++ Actual
        @@ @@
         Array &0 [
             0 => 1,
             1 => 2,
        -    2 => 3,
        +    2 => 0,
             3 => 4,
             4 => 5,
        (more lines: 5)
        -    30 => 31,
        +    30 => 0,
        (more lines: 2)
        TXT, $errors[0]['message']);
    }

    /** "✅" and the Cyrillic "х" contain the byte 0x85, which is a line break in Latin-1. */
    public function testCharactersInTheDiffOfAPhpUnitFailureStayWhole(): void
    {
        $diff = "--- Expected\n+++ Actual\n@@ @@\n-'✅ хлеб'\n+'❌ хлеб и ✅'";

        $errors = $this->phpUnitErrors("1) NthTest::testNth\nFailed asserting that two strings are identical.\n" . $diff . "\n\n/app/tests/NthTest.php:7\n");

        self::assertSame("NthTest::testNth: Failed asserting that two strings are identical.\n" . $diff, $errors[0]['message']);
    }

    public function testOnlyThePathAndLineOfAPhpFileAreTheLocationOfAPhpUnitFailure(): void
    {
        foreach ([
            'Open http://localhost:8080 to see it.',
            'at 10:30',
            'http://localhost/index.php:8080',
            'See /app/tests/NthTest.php:7',
            '/app/tests/NthTest.php:7 is the cause.',
        ] as $text) {
            self::assertSame(
                [['message' => "NthTest::testServe: Server started.\nWorkers: 2"]],
                $this->phpUnitErrors("1) NthTest::testServe\nServer started.\nWorkers: 2\n\n" . $text . "\nError: worker 2 died\n\n/app/tests/NthTest.php:7\n"),
                $text,
            );
        }

        foreach (['/app/my tests/NthTest.php', '/app/tests/nth.phpt', 'C:\app\tests\NthTest.php'] as $file) {
            self::assertSame(
                [['message' => 'NthTest::testNth: Failed asserting that false is true.', 'file' => $file, 'line' => 7]],
                $this->phpUnitErrors("1) NthTest::testNth\r\nFailed asserting that false is true.\r\n\r\n" . $file . ":7\r\n"),
            );
        }
    }

    /** @return list<array{file?: string, line?: int, message: string}> */
    private function phpUnitErrors(string $output): array
    {
        return ValidationDiagnostic::fromExecution('K-10', 1, 'vendor/bin/phpunit tests', 1, $output)->errors;
    }

    private function diagnostic(string $output): ValidationDiagnostic
    {
        return ValidationDiagnostic::fromExecution('GH-1172', 1, 'php -l src/Late.php', 2, $output);
    }

    public function testAGoFailureNamesTheTestItsPackageAndWhereItPanicked(): void
    {
        $frames = "\ngoroutine 6 [running]:\npanic({0x6cb4a0?})\n\t/go/src/runtime/panic.go:859 +0x125\nshop/sub.Third(...)\n\t/w/sub/price.go:3\nshop.TestBoom(0x2c?)\n\t/w/boom_test.go:9 +0xa\ntesting.tRunner(0x2c)\n\t/go/src/testing/testing.go:2195 +0xea\n";
        $output = "=== RUN   TestBoom\n--- FAIL: TestBoom (0.00s)\npanic: index out of range [2] [recovered, repanicked]\n" . $frames . "FAIL\tshop\t0.007s\n"
            . "=== RUN   TestNote\n    price_test.go:5: only a note\n--- PASS: TestNote (0.00s)\n--- FAIL: TestTotal (0.00s)\n    --- FAIL: TestTotal/empty (0.00s)\n        price_test.go:9: total = 1,\n            want 0\n    price_test.go:11: rounding\nFAIL\nFAIL\tshop/sub\t0.004s\n"
            . "# shop/api\napi/get.go:4:2: undefined: io\nFAIL\tshop/api [build failed]\nFAIL\n";

        self::assertSame([
            ['file' => '/w/sub/price.go', 'line' => 3, 'message' => 'TestBoom (shop): panic: index out of range [2]'],
            ['file' => 'price_test.go', 'line' => 9, 'message' => "TestTotal/empty (shop/sub): total = 1,\nwant 0"],
            ['file' => 'price_test.go', 'line' => 11, 'message' => 'TestTotal (shop/sub): rounding'],
            ['file' => 'api/get.go', 'line' => 4, 'message' => 'undefined: io'],
        ], ValidationDiagnostic::fromExecution('T', 1, 'go test ./...', 1, $output)->errors);
    }

    /** @param list<array<string, int|string>> $errors */
    #[\PHPUnit\Framework\Attributes\DataProvider('reasonsOfOtherTools')]
    public function testTheReasonOfAFailureStays(string $output, array $errors): void
    {
        self::assertSame($errors, ValidationDiagnostic::fromExecution('T', 1, 'make check', 1, $output)->errors);
    }

    /** @return iterable<string, array{string, list<array<string, int|string>>}> */
    public static function reasonsOfOtherTools(): iterable
    {
        yield 'Windows line ends' => ["not ok 1 - adds\r\n  ---\r\n  location: '/w/a.test.js:3:1'\r\n  error: 'bad result'\r\n  ...\r\n", [['file' => '/w/a.test.js', 'line' => 3, 'message' => 'adds: bad result']]];
        yield 'a run that stopped' => ["1..573\nnot ok 1 - database handle\nBail out! Could not connect to database.\n", [['message' => 'Bail out! Could not connect to database.'], ['message' => 'database handle']]];
        yield 'an expected failure' => ["not ok 2 - later # todo\nnot ok 3 - reads \\# todo lists\n1..3\n", [['message' => 'reads \\# todo lists']]];
        yield 'a reason under another key' => ["not ok 1 - resolves address\n  ---\n  message: 'hostname is unknown'\n  severity: fail\n  ...\n", [['message' => 'resolves address: hostname is unknown']]];
        yield 'an error without a file' => ["src/a.rs:1:2: error: unused variable\nerror: cannot read config.toml\n", [['file' => 'src/a.rs', 'line' => 1, 'message' => 'unused variable'], ['message' => 'error: cannot read config.toml']]];
        yield 'a crash after a problem' => ["main.go:7:2: unused result\npanic: no such rule\n", [['file' => 'main.go', 'line' => 7, 'message' => 'unused result'], ['message' => 'panic: no such rule']]];
    }
}
