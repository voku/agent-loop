<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Analyzer;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Analyzer\AnalyzerFormat;
use voku\AgentLoop\Analyzer\Problem;

/** The texts are what the tools print. */
final class AnalyzerOutputTest extends TestCase
{
    /** @param list<array{string, int|null, string, string, string|null}> $expected file, line, severity, text, rule */
    #[DataProvider('results')]
    public function testEveryToolsProblemsAreRead(AnalyzerFormat $format, string $printed, array $expected): void
    {
        $report = $format->output()->read($printed, '', 1);

        self::assertNotNull($report);
        self::assertSame($expected, array_map(
            static fn (Problem $problem): array => [$problem->file, $problem->line, $problem->severity, $problem->text, $problem->rule],
            $report->problems,
        ));
        self::assertNull($report->incomplete);
    }

    /** @return iterable<string, array{AnalyzerFormat, string, list<array{string, int|null, string, string, string|null}>}> */
    public static function results(): iterable
    {
        $lines = AnalyzerFormat::Lines;
        yield 'tsc' => [$lines, "web/a.ts(1,14): error TS2322: Type 'string' is not assignable to type 'number'.\n", [['web/a.ts', 1, 'error', "Type 'string' is not assignable to type 'number'.", 'TS2322']]];
        yield 'go vet, a type error' => [$lines, "# x\n# [x]\nvet: ./main.go:7:9: too many return values\n\thave (number)\n\twant ()\n", [['./main.go', 7, 'error', 'too many return values have (number) want ()', null]]];
        yield 'golangci-lint' => [$lines, "a.go:4:11: Error return value of `os.Remove` is not checked (errcheck)\n\tos.Remove(path)\n\t         ^\na.go:1:6: func x is unused (unused)\nfunc x() {}\n     ^\n2 issues:\n* errcheck: 1\n* unused: 1\n", [['a.go', 4, 'error', 'Error return value of `os.Remove` is not checked (errcheck)', null], ['a.go', 1, 'error', 'func x is unused (unused)', null]]];
        yield 'go vet' => [$lines, "# x\n./main.go:6:15: fmt.Printf format %d has arg \"x\" of wrong type string\n", [['./main.go', 6, 'error', 'fmt.Printf format %d has arg "x" of wrong type string', null]]];
        yield 'Ruff' => [$lines, "a.py:1:8: F401 [*] `os` imported but unused\nFound 1 error.\n[*] 1 fixable with the `--fix` option.\n", [['a.py', 1, 'error', '`os` imported but unused', 'F401']]];
        yield 'mypy' => [$lines, "a.py:4: error: Incompatible return value type (got \"int\", expected \"str\")  [return-value]\nFound 1 error in 1 file (checked 1 source file)\n", [['a.py', 4, 'error', 'Incompatible return value type (got "int", expected "str")', 'return-value']]];
        yield 'pyright' => [$lines, "/p/a.py\n  /p/a.py:4:12 - error: Type \"int\" is not assignable (reportReturnType)\n1 error, 0 warnings\n", [['/p/a.py', 4, 'error', 'Type "int" is not assignable', 'reportReturnType']]];
        yield 'Cargo, short' => [$lines, "src/main.rs:2:18: error[E0308]: mismatched types: expected `u32`, found `&str`\nsrc/main.rs:3:9: warning: unused variable: `x`\nerror: could not compile `x`\n", [
            ['src/main.rs', 2, 'error', 'mismatched types: expected `u32`, found `&str`', 'E0308'],
            ['src/main.rs', 3, 'warning', 'unused variable: `x`', null],
        ]];
        yield 'Cargo, long and in colour' => [$lines, "\e[1m\e[91merror[E0308]\e[0m: mismatched types\n \e[94m--> \e[0msrc/main.rs:2:18\n  |\n2 |     let x: u32 = \"a\";\n", [['src/main.rs', 2, 'error', 'mismatched types', 'E0308']]];
        yield 'javac' => [$lines, "A.java:2: error: incompatible types: String cannot be converted to int\n  int f() { return \"x\"; }\n                   ^\n1 error\n", [['A.java', 2, 'error', 'incompatible types: String cannot be converted to int', null]]];
        yield 'Maven' => [$lines, "[INFO] Compiling\n[ERROR] /p/src/A.java:[2,20] incompatible types\n", [['/p/src/A.java', 2, 'error', 'incompatible types', null]]];
        yield 'Kotlin 2' => [$lines, "e: file:///p/src/Main.kt:3:5 Unresolved reference 'x'.\nw: file:///p/src/Main.kt:4:9 Variable 'y' is never used\n", [
            ['/p/src/Main.kt', 3, 'error', "Unresolved reference 'x'.", null],
            ['/p/src/Main.kt', 4, 'warning', "Variable 'y' is never used", null],
        ]];
        yield 'Kotlin 1' => [$lines, "e: /p/src/Main.kt: (3, 5): Unresolved reference: x\n", [['/p/src/Main.kt', 3, 'error', 'Unresolved reference: x', null]]];
        yield 'Blood' => [$lines, "[load] rejected unbound_name: nope (main.blood) at main.blood:16:22\n  --> main.blood:16:22\n   |\n16 | priv fn g() -> u64 { nope() }\n[check] rejected type_mismatch: expected `u64`, found `str` (main.f) at main.blood:3:22 (expr 0)\n --> main.blood:3:22\n  |\n3 | priv fn f() -> u64 { \"x\" }\nerror: 2 definition(s) refused\n", [
            ['main.blood', 16, 'error', '[load] rejected unbound_name: nope (main.blood)', null],
            ['main.blood', 3, 'error', '[check] rejected type_mismatch: expected `u64`, found `str` (main.f)', null],
        ]];
        yield 'ESLint for people' => [$lines, "\n/p/web/app.js\n  2:11  warning  'unused' is assigned a value but never used  no-unused-vars\n  3:12  error    'nope' is not defined                        no-undef\n\n✖ 2 problems (1 error, 1 warning)\n", [
            ['/p/web/app.js', 2, 'warning', "'unused' is assigned a value but never used", 'no-unused-vars'],
            ['/p/web/app.js', 3, 'error', "'nope' is not defined", 'no-undef'],
        ]];
        yield 'Stylelint for people' => [$lines, "\nweb/app.css\n  3:5  ✖  Unknown property \"colr\"  property-no-unknown\n\n✖ 1 problem (1 error, 0 warnings)\n", [['web/app.css', 3, 'error', 'Unknown property "colr"', 'property-no-unknown']]];
        yield 'paths with brackets and spaces' => [$lines, "app/(shop)/[id]/my page.ts(4,1): error TS2322: Bad.\nmy dir/a.py:3: error: Bad  [x]\n./my dir/a.go:3:4: bad\n\n/p/web/my dir/x.js\n  1:1  error  Bad  no-undef\n", [
            ['app/(shop)/[id]/my page.ts', 4, 'error', 'Bad.', 'TS2322'],
            ['my dir/a.py', 3, 'error', 'Bad', 'x'],
            ['./my dir/a.go', 3, 'error', 'bad', null],
            ['/p/web/my dir/x.js', 1, 'error', 'Bad', 'no-undef'],
        ]];
        yield 'Ruff, a notebook' => [$lines, "n.ipynb:cell 2:1:7: F821 Undefined name `x`\n", [['n.ipynb', null, 'error', 'Undefined name `x` (cell 2)', 'F821']]];
        yield 'mypy, in colour' => [$lines, "a.py:4: \e[1m\e[31merror:\e(B\e[m Bad  \e[33m[x]\e(B\e[m\n", [['a.py', 4, 'error', 'Bad', 'x']]];
        yield 'ESLint' => [AnalyzerFormat::EslintJson, "\n> lint\n> eslint .\n\n" . '[{"filePath":"/p/app.js","messages":[{"ruleId":"no-undef","severity":2,"message":"\'nope\' is not defined.","line":3},{"ruleId":null,"severity":1,"message":"File ignored."}]},{"filePath":"/p/b.js","messages":[]}]', [
            ['/p/app.js', 3, 'error', "'nope' is not defined.", 'no-undef'],
            ['/p/app.js', null, 'warning', 'File ignored.', null],
        ]];
        yield 'Stylelint' => [AnalyzerFormat::EslintJson, '[{"source":"/p/app.css","warnings":[{"line":3,"rule":"property-no-unknown","severity":"error","text":"Unknown property \"colr\" (property-no-unknown)"}]}]', [['/p/app.css', 3, 'error', 'Unknown property "colr"', 'property-no-unknown']]];
        yield 'Checkstyle' => [AnalyzerFormat::Checkstyle, "Starting audit...\n<?xml version=\"1.0\"?>\n<checkstyle version=\"10\">\n<file name=\"/p/A&amp;B.java\">\n<error line=\"2\" column=\"3\" severity=\"warning\" message=\"Use &lt;T> or 'a > b'\" source=\"Check\"/>\n<error line=\"0\" severity=\"error\" message='No \"header\"'/>\n</file>\n<file name=\"/p/C.java\"/>\n</checkstyle>\nAudit done.", [
            ['/p/A&B.java', 2, 'warning', "Use <T> or 'a > b'", 'Check'],
            ['/p/A&B.java', null, 'error', 'No "header"', null],
        ]];
        yield 'PHPStan' => [AnalyzerFormat::PhpStanJson, "Note: using a configuration\n" . '{"totals":{"errors":0,"file_errors":2},"files":{"/p/A.php":{"messages":[{"message":"Function bar not found.","line":5,"identifier":"function.notFound"}]},"/p/T.php (in context of class B)":{"messages":[{"message":"In a trait.","line":null}]}},"errors":[]}', [
            ['/p/A.php', 5, 'error', 'Function bar not found.', 'function.notFound'],
            ['/p/T.php', null, 'error', 'In a trait. (in context of class B)', null],
        ]];
    }

    #[DataProvider('noResults')]
    public function testWhatIsNoResultIsNeverRead(AnalyzerFormat $format, string $printed, int $exit = 1): void
    {
        self::assertNull($format->output()->read($printed, '', $exit));
    }

    /** @return iterable<string, array{0: AnalyzerFormat, 1: string, 2?: int}> */
    public static function noResults(): iterable
    {
        yield 'lines: a crash' => [AnalyzerFormat::Lines, "Traceback (most recent call last):\nKeyError: 'x'\nat 12:30:11: gave up\n"];
        yield 'lines: JSON' => [AnalyzerFormat::Lines, '[{"filePath":"a.js","messages":[]}]', 0];
        yield 'lines: JSON in lines' => [AnalyzerFormat::Lines, "{\"file\":\"a.js\"}\n{\"file\":\"b.js\"}\n", 0];
        yield 'lines: XML' => [AnalyzerFormat::Lines, '<?xml version="1.0"?><checkstyle/>', 0];
        yield 'ESLint: a crash' => [AnalyzerFormat::EslintJson, "Oops! Something went wrong!\n[object Object]\n"];
        yield 'ESLint: another list' => [AnalyzerFormat::EslintJson, '[1, 2]'];
        yield 'Checkstyle: broken off' => [AnalyzerFormat::Checkstyle, '<checkstyle version="10"><file name="A.java"><error line="2" message="x"/>'];
        yield 'PHPStan: out of memory' => [AnalyzerFormat::PhpStanJson, 'PHP Fatal error: Allowed memory size exhausted'];
    }

    public function testNothingToSayIsAResultOnlyWhenTheToolSaysSo(): void
    {
        self::assertSame([], AnalyzerFormat::Lines->output()->read("Success: no issues found\n", '', 0)?->problems);
        self::assertSame([], AnalyzerFormat::EslintJson->output()->read('[]', '', 0)?->problems);
        self::assertSame([], AnalyzerFormat::Checkstyle->output()->read('<checkstyle version="10"/>', '', 0)?->problems);
        self::assertSame([], AnalyzerFormat::PhpStanJson->output()->read('{"totals":{"errors":0},"files":[],"errors":[]}', '', 0)?->problems);
    }

    public function testNotesExplainTheProblemBeforeThemAndBothStreamsCountOnce(): void
    {
        $line = "a.py:4: error: Bad  [x]\na.py:4: note: Because.\nb.py:9: note: See here.\n";
        $problems = AnalyzerFormat::Lines->output()->read($line, "a.py:4: error: Bad  [x]\n", 1)->problems ?? [];
        self::assertCount(1, $problems);
        self::assertStringContainsString("Because.\nb.py:9 See here.", AnalyzerFormat::Lines->output()->read($line, '', 1)->problems[0]->tip ?? '');
    }

    /** @param list<string> $general */
    #[DataProvider('partly')]
    public function testARunThatStoppedEarlySaysSo(AnalyzerFormat $format, string $printed, int $problems, array $general, ?string $incomplete): void
    {
        $report = $format->output()->read($printed, '', 2);
        self::assertNotNull($report);
        self::assertCount($problems, $report->problems);
        self::assertSame($general, $report->general);
        self::assertSame($incomplete, $report->incomplete);
    }

    /** @return iterable<string, array{AnalyzerFormat, string, int, list<string>, string|null}> */
    public static function partly(): iterable
    {
        $lines = AnalyzerFormat::Lines;
        yield 'Cargo, a build script failed' => [$lines, "a/src/lib.rs:1:9: warning: unused variable: `x`\nwarning: `a` (lib) generated 1 warning\nerror: failed to run custom build command for `b v0.1.0`\n", 1, ['error: failed to run custom build command for `b v0.1.0`'], 'error: failed to run custom build command for `b v0.1.0`'];
        yield 'tsc, an error of the whole project' => [$lines, "error TS2688: Cannot find type definition file for 'nope'.\n  The file is in the program because:\nsrc/a.ts(1,7): error TS2322: Bad.\n", 1, ["error TS2688: Cannot find type definition file for 'nope'."], null];
        yield 'mypy, a syntax error' => [$lines, "a.py:1: error: Invalid syntax  [syntax]\nFound 1 error in 1 file (errors prevented further checking)\n", 1, [], 'Found 1 error in 1 file (errors prevented further checking)'];
        yield 'Go, a panic' => [$lines, "a.go:3:1: bad\npanic: boom\n\ngoroutine 1 [running]:\nmain.main()\n\t/p/main.go:2 +0x28\n", 1, [], 'panic: boom'];
        yield 'Rust, long' => [$lines, "error[E0308]: mismatched types\n --> my dir/lib.rs:2:5\n  |\nnote: function defined here\n --> src/b.rs:9:4\nerror: could not compile `x` (lib) due to 1 previous error\n", 1, [], null];
        yield 'Stylelint, a rule with a wrong option' => [AnalyzerFormat::EslintJson, '[{"source":"/p/a.css","invalidOptionWarnings":[{"text":"Invalid option value"}],"parseErrors":[],"warnings":[]}]', 0, [], 'Invalid option value'];
        yield 'Checkstyle, an exception' => [AnalyzerFormat::Checkstyle, '<checkstyle><file name="A.java"><exception><![CDATA[x]]></exception></file></checkstyle>', 0, [], 'Its output holds an exception.'];
        yield 'PHPStan, a syntax error' => [AnalyzerFormat::PhpStanJson, '{"totals":{},"files":{"/p/A.php":{"messages":[{"message":"Syntax error","line":5,"identifier":"phpstan.parse"}]}},"errors":[]}', 1, [], '/p/A.php cannot be parsed.'];
    }

    public function testAWorkerOfPhpStanThatDiedMakesTheRunIncompleteAndAnUnusedIgnoreDoesNot(): void
    {
        $read = static fn (string $error): ?string => AnalyzerFormat::PhpStanJson->output()->read(json_encode(['totals' => ['errors' => 1], 'files' => [], 'errors' => [$error]], JSON_THROW_ON_ERROR), '', 1)?->incomplete;

        self::assertSame('Child process error (exit code 255)', $read('Child process error (exit code 255)'));
        self::assertNotNull($read('Internal error: x in file /p/A.php'));
        self::assertNull($read('Ignored error pattern #x# was not matched in reported errors.'));
    }
}
