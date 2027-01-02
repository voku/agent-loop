<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Analyzer;

use PHPUnit\Framework\Attributes\DataProvider;
use voku\AgentLoop\Tests\Checkout\CheckoutCommandTestCase;

final class AnalyzersCommandTest extends CheckoutCommandTestCase
{
    protected const string COMMAND = 'analyzers';

    public function testEveryLanguageOfAProjectHasItsOwnResult(): void
    {
        $this->program('node_modules/.bin/eslint', '[{"filePath":"web/app.js","messages":[{"ruleId":"no-undef","severity":2,"message":"Bad.","line":2}]}]', 1);
        $this->program('node_modules/.bin/stylelint', '[]', 0);
        $this->program('node_modules/.bin/html-validate', 'Error: broken configuration', 1);
        $this->put('eslint.config.js', '');
        $this->put('.stylelintrc.json', '{}');
        $this->put('.htmlvalidate.json', '{}');
        $this->put('tsconfig.json', '{}');
        $this->put('web/app.js', "one();\ntwo();\nthree();\n");

        self::assertSame([null, null, null, null], array_column($this->json(['list'])['analyzers'], 'result'));
        $answer = $this->json(['run'], 1);
        self::assertSame(['failed', 'none', realpath($this->root)], [$answer['status'], $answer['authority'], $answer['workspace']]);
        $results = array_column($answer['analyzers'], 'result', 'name');
        self::assertSame(['tsc' => 'failed', 'eslint' => 'ok', 'stylelint' => 'ok', 'html-validate' => 'failed'], array_map(static fn (array $result): string => $result['status'], $results));
        self::assertSame('node_modules/.bin/tsc is not installed.', $results['tsc']['message']);
        self::assertStringContainsString('broken configuration', $results['html-validate']['message']);
        self::assertSame([['file' => 'web/app.js', 'line' => 2, 'current_line' => 2, 'place' => 'same', 'severity' => 'error', 'text' => 'Bad.', 'rule' => 'no-undef', 'tip' => null]], $results['eslint']['problems']);

        // One of them alone, and problems do not make the command fail.
        self::assertSame(['eslint'], array_column($this->json(['run', 'eslint'])['analyzers'], 'name'));
        self::assertStringContainsString('Known are tsc, eslint', $this->json(['run', 'phpstan'], 1)['error']);

        $this->put('web/app.js', "zero();\none();\ntwo();\nthree();\n");
        $problem = array_column($this->json(['list'])['analyzers'], 'result', 'name')['eslint']['problems'][0];
        self::assertSame([2, 3, 'moved'], [$problem['line'], $problem['current_line'], $problem['place']]);
        self::assertSame([], array_column($this->json(['list', '--file=src/Foo.php'])['analyzers'], 'result', 'name')['eslint']['problems']);
        self::assertStringContainsString("eslint  node_modules/.bin/eslint . --format json\n  1 problem(s), ", $this->answer(['list'])[1]);
        self::assertStringContainsString('  web/app.js:3 (was line 2)  Bad. [no-undef]', $this->answer(['list'])[1]);
    }

    /**
     * @param array<string, string> $files
     * @param array<string, string> $expected name => command and directory
     */
    #[DataProvider('projects')]
    public function testTheToolsAProjectHasSetUpAreFound(array $files, array $expected): void
    {
        foreach ($files as $name => $content) {
            $this->put($name, $content);
        }
        $found = [];
        foreach ($this->json(['list'])['analyzers'] as $row) {
            self::assertSame('detected', $row['source']);
            $found[$row['name']] = implode(' ', $row['command']) . ($row['directory'] === '.' ? '' : ' in ' . $row['directory']);
        }
        self::assertSame($expected, $found);
    }

    /** @return iterable<string, array{array<string, string>, array<string, string>}> */
    public static function projects(): iterable
    {
        yield 'nothing' => [['src/a.py' => ''], []];
        yield 'Python' => [['pyproject.toml' => "[tool.ruff.lint]\n[tool.mypy]\n", '.venv/bin/ruff' => ''], ['ruff' => '.venv/bin/ruff check --no-fix --output-format=concise .', 'mypy' => 'mypy --no-pretty .']];
        yield 'Python without these tools' => [['pyproject.toml' => "[tool.black]\n"], []];
        yield 'Go, Rust and Blood' => [['go.mod' => '', 'Cargo.toml' => '', 'package.blood' => ''], ['go-vet' => 'go vet ./...', 'cargo' => 'cargo check --all-targets --message-format=short', 'blood' => 'blood check --all-errors --format=compact']];
        yield 'Go with its own linter' => [['go.mod' => '', '.golangci.yml' => ''], ['go-vet' => 'go vet ./...', 'golangci-lint' => 'golangci-lint run --fix=false']];
        yield 'each language in its own directory' => [
            ['Api/go.mod' => '', 'web/tsconfig.json' => '{}', 'node_modules/.bin/tsc' => '', 'vendor/x/go.mod' => '', 'vendor/go.mod' => ''],
            ['web/tsc' => '../node_modules/.bin/tsc --noEmit --pretty false in web', 'api/go-vet' => 'go vet ./... in Api'],
        ];
        yield 'an old ESLint configuration' => [['.eslintrc.json' => '{}'], ['eslint' => 'node_modules/.bin/eslint . --format json --ext .js,.cjs,.mjs,.jsx']];
        yield 'an old ESLint configuration for TypeScript' => [['.eslintrc.json' => '{"parser":"@typescript-eslint/parser"}'], ['eslint' => 'node_modules/.bin/eslint . --format json --ext .js,.cjs,.mjs,.jsx,.ts,.cts,.mts,.tsx']];
        yield 'an old ESLint configuration and a script' => [['.eslintrc' => '', 'package.json' => '{"scripts":{"lint":"eslint --ext .ts,.js ."}}'], ['eslint' => 'node_modules/.bin/eslint . --format json --ext .ts,.js']];
        yield 'slop-scan for JavaScript' => [['slop-scan.config.json' => '{}', 'package.json' => '{"devDependencies":{"slop-scan":"0.3.0"}}'], ['slop-scan' => 'node_modules/.bin/slop-scan scan . --lint']];
        yield 'slop-scan for PHP' => [['slop-scan.config.json' => '{}', 'vendor/bin/slop-scan.php' => ''], ['slop-scan-php' => 'php vendor/bin/slop-scan.php scan . --lint --cache-file=/dev/null/none']];
        yield 'slop-scan that is not installed' => [['slop-scan.config.json' => '{}', 'package.json' => '{}'], []];
        yield 'slop-scan for both' => [['slop-scan.config.json' => '{}', 'slop-scan.config.ts' => '', 'tools/slop-scan/slop-scan.php' => '', 'vendor/bin/slop-scan.php' => ''], [
            'slop-scan' => 'node_modules/.bin/slop-scan scan . --lint',
            'slop-scan-php' => 'php tools/slop-scan/slop-scan.php scan . --lint --cache-file=/dev/null/none',
        ]];
        yield 'set up for the whole project' => [['tsconfig.json' => '{}', 'web/tsconfig.json' => '{}'], ['tsc' => 'node_modules/.bin/tsc --noEmit --pretty false']];
    }

    /** @param array<string, string> $files */
    #[DataProvider('calls')]
    public function testPhpStanIsCalledTheWayTheProjectCallsIt(array $files, ?string $arguments, string $why = ''): void
    {
        $this->program('vendor/bin/phpstan', '{"totals":{"errors":0,"file_errors":0},"files":[],"errors":[]}', 0);
        foreach ($files as $name => $content) {
            $this->put($name, $content);
        }
        $result = $this->json(['run'], $arguments === null ? 1 : 0)['analyzers'][0]['result'];
        if ($arguments === null) {
            self::assertSame('failed', $result['status']);
            self::assertStringContainsString($why, $result['message']);
            self::assertFileDoesNotExist($this->root . '/called');

            return;
        }
        self::assertSame(['ok', 0], [$result['status'], $result['total']]);
        self::assertSame($arguments, trim((string) file_get_contents($this->root . '/called')));
    }

    /** @return iterable<string, array{0: array<string, string>, 1: string|null, 2?: string}> */
    public static function calls(): iterable
    {
        $json = 'analyse --error-format=json --no-progress';
        $script = static fn (string ...$scripts): array => ['composer.json' => json_encode(['scripts' => $scripts], JSON_THROW_ON_ERROR)];
        yield 'nothing configured' => [[], $json];
        yield 'a Composer script' => [$script('@phpstan', 'phpstan analyse --generate-baseline', 'phpstan analyse -bx.neon', 'phpstan analyse -c a.neon --memory-limit=1G --error-format raw'), $json . ' -c a.neon --memory-limit=1G'];
        yield 'its options stand before a --' => [$script('vendor/bin/phpstan analyze -l 9 -- src'), $json . ' -l 9 -- src'];
        yield 'without the word analyse' => [$script('phpstan --memory-limit=1G'), $json . ' --memory-limit=1G'];
        yield 'another command of PHPStan' => [$script('phpstan clear-result-cache'), $json];
        yield 'several calls, one named like the tool' => [['composer.json' => '{"scripts":{"phpstan:quick":"phpstan analyse -l 0 src/New","phpstan":"phpstan analyse -c a.neon"}}'], $json . ' -c a.neon'];
        yield 'several calls' => [$script('phpstan analyse -c a.neon src', 'phpstan analyse -c b.neon tests'), null, 'in 2 ways'];
        yield 'a call that cannot be asked for JSON' => [$script('vendor/bin/phpstan analyse src | tee x'), null, 'phpstan analyse src | tee x'];
    }

    public function testARunNeverChangesFilesAndSaysWhyItCannotStart(): void
    {
        $this->program('node_modules/.bin/stylelint', '[]', 0);
        $this->put('.stylelintrc.json', '{"fix": true}');
        self::assertStringContainsString('would change files', $this->json(['list'])['analyzers'][0]['problem']);
        self::assertStringContainsString('  cannot run. The Stylelint configuration has "fix"', $this->answer(['list'])[1]);
        self::assertStringContainsString('would change files', $this->json(['run'], 1)['analyzers'][0]['result']['message']);
        self::assertFileDoesNotExist($this->root . '/called');
    }

    public function testARunThatWasStoppedOrOnlyFailedIsNoCleanOne(): void
    {
        $this->put('.agent-loop/init.json', '{"analyzers":[{"name":"x","command":["./lint"]}]}');
        $this->put('a.txt', "x\n");
        $this->put('lint', "#!/bin/sh\necho 'a.txt:1: error: bad'\nkill -9 \$\$\n");
        chmod($this->root . '/lint', 0o755);
        $result = $this->json(['run'], 1)['analyzers'][0]['result'];
        self::assertSame(['failed', 1], [$result['status'], $result['total']]);
        $this->put('.agent-loop/init.json', '{"analyzers":[{"name":"x","command":["./lint"],"format":"eslint-json"}]}');
        $this->program('lint', '[{"source":"a.css","warnings":[]}]', 2);
        self::assertStringContainsString('(exit 2)', $this->json(['run'], 1)['analyzers'][0]['result']['message']);
        // A setting nobody can read is no missing setting.
        $this->put('tsconfig.json', '{}');
        $this->put('.agent-loop/init.json', '{"analyzers":[{"name":"x","command":["./lint"]},]}');
        self::assertStringContainsString('invalid JSON', $this->json(['list'], 1)['error']);
    }

    public function testAnOptionOfPhpWithAMinusIsKept(): void
    {
        $this->put('vendor/bin/phpstan', '<?php echo json_encode(["totals" => [], "files" => [], "errors" => [ini_get("memory_limit")]]);');
        $this->put('composer.json', '{"scripts":{"phpstan":"@php -d memory_limit=-1 vendor/bin/phpstan analyse src"}}');
        self::assertSame(['-1'], $this->json(['run'])['analyzers'][0]['result']['general']);
    }

    public function testTheListOfTheProjectReplacesWhatIsFound(): void
    {
        $this->program('api/tools/lint', "a.kt:1:1: Bad\nother/gone.kt:3:1: Elsewhere\n", 1);
        $this->put('go.mod', '');
        $this->put('api/a.kt', "x\n");
        $this->put('.agent-loop/init.json', '{"analyzers":[{"name":"kotlin","command":["tools/lint","--a b"],"directory":"api"}]}');

        $row = $this->json(['run'])['analyzers'];
        self::assertCount(1, $row);
        self::assertSame(['kotlin', ['tools/lint', '--a b'], 'api', 'lines', 'configured'], [$row[0]['name'], $row[0]['command'], $row[0]['directory'], $row[0]['format'], $row[0]['source']]);
        self::assertSame('--a b', trim((string) file_get_contents($this->root . '/api/called')));
        self::assertSame(['api/a.kt'], array_column($row[0]['result']['problems'], 'file'));
        self::assertSame([2, ['other/gone.kt:3 Elsewhere']], [$row[0]['result']['total'], $row[0]['result']['general']]);

        // A result belongs to the call that gave it.
        $this->put('.agent-loop/init.json', '{"analyzers":[{"name":"kotlin","command":["tools/lint"],"directory":"api"}]}');
        self::assertNull($this->json(['list'])['analyzers'][0]['result']);

        $this->put('.agent-loop/init.json', '{"analyzers":[{"name":"kotlin","command":"tools/lint"}]}');
        self::assertStringContainsString('analyzers.kotlin.command must be a list of its words', $this->json(['run'], 1)['error']);
    }

    public function testAProgramThatDoesNotStartReplacesTheOldResult(): void
    {
        $this->put('.agent-loop/init.json', '{"analyzers":[{"name":"x","command":["./lint"]}]}');
        $this->program('lint', '', 0);
        self::assertSame('ok', $this->json(['run'])['analyzers'][0]['result']['status']);
        $this->put('lint', "#!/no/such/shell\n");
        $result = $this->json(['run'], 1)['analyzers'][0]['result'];
        self::assertSame(['failed', []], [$result['status'], $result['problems']]);
        unlink($this->root . '/lint');
        self::assertSame('./lint is not installed.', $this->json(['run'], 1)['analyzers'][0]['result']['message']);
        self::assertSame('failed', $this->json(['list'])['analyzers'][0]['result']['status']);
    }

    public function testAResultKnowsItsCheckoutAndItsAge(): void
    {
        $this->program('node_modules/.bin/eslint', '[]', 0);
        $this->put('eslint.config.js', '');
        $this->put('a.js', "a\n");
        // What an analyzer writes itself is a changed file too, unless Git ignores it.
        $this->put('.gitignore', "called\n");
        $then = time() - 100;
        touch($this->root . '/a.js', $then);
        $this->git('init -q');
        $this->git('add -f .');
        $this->git('-c user.name=t -c user.email=t@example.org commit -qm x');
        $this->git('worktree add -q ../tree');
        $stale = fn (string ...$args): mixed => $this->json(['list', ...array_values($args)])['analyzers'][0]['result']['stale'] ?? 'not run';

        self::assertFalse($this->json(['run'])['analyzers'][0]['result']['stale']);
        self::assertSame('not run', $stale('--workspace=../tree'));
        self::assertStringNotContainsString('.agent-loop', $this->git('status --porcelain'));
        $this->git('-c user.name=t -c user.email=t@example.org commit -qam y --allow-empty');
        self::assertFalse($stale());
        touch($this->root . '/a.js', time() + 100);
        self::assertTrue($stale());
        touch($this->root . '/a.js', $then);
        self::assertFalse($stale());
        $this->put('a.js', "b\nc\n");
        touch($this->root . '/a.js', $then);
        self::assertTrue($stale(), 'other content with the old time');
        $this->put('a.js', "a\n");
        touch($this->root . '/a.js', $then);
        self::assertFalse($stale());
        $this->put('b.js', '');
        touch($this->root . '/b.js', time() - 100);
        self::assertTrue($stale());

        // The result of a removed worktree goes with it.
        self::assertSame(0, $this->answer(['run', '--workspace=../tree', '--format=json'])[0]);
        self::assertCount(2, glob($this->root . '/.agent-loop/analyzers/*.json') ?: []);
        $this->git('worktree remove --force ../tree');
        $this->json(['run']);
        self::assertCount(1, glob($this->root . '/.agent-loop/analyzers/*.json') ?: []);
    }

    public function testAResultKnowsItsLineAgainWithoutACopyOfItsText(): void
    {
        $this->program('scan', '{"version":"2.1.0","runs":[{"results":[{"ruleId":"password","message":{"text":"A password"},"locations":[{"physicalLocation":{"artifactLocation":{"uri":"k.txt"},"region":{"startLine":2}}}]}]}]}', 1);
        $this->put('.agent-loop/init.json', '{"version": 1, "analyzers": [{"name": "secrets", "command": ["./scan"], "format": "sarif"}]}');
        // A text in another alphabet is a text too, also in the lines around the problem.
        $this->put('k.txt', "секрет\npassword = hunter2\n秘密\nfour\n");
        touch($this->root . '/k.txt', time() - 100);
        $this->json(['run']);
        [$record] = glob($this->root . '/.agent-loop/analyzers/*.json') ?: [''];

        $kept = json_encode(json_decode((string) file_get_contents($record), true, 512, JSON_THROW_ON_ERROR), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        foreach (['hunter2', 'секрет', '秘密'] as $text) {
            self::assertStringNotContainsString($text, $kept);
        }
        $this->put('k.txt', "new\nсекрет\npassword = hunter2\n秘密\nfour\n");
        $problem = $this->json(['list'])['analyzers'][0]['result']['problems'][0];
        self::assertSame([2, 3, 'moved'], [$problem['line'], $problem['current_line'], $problem['place']]);
        $this->put('k.txt', "new\nсекрет\npassword = env\n秘密\nfour\n");
        self::assertSame('changed', $this->json(['list'])['analyzers'][0]['result']['problems'][0]['place']);

        // A record of an older version holds the text: it is no result any more and goes with the next run of any tool.
        $old = dirname($record) . '/0123456789abcdef.json';
        $text = str_replace('"1.1"', '"1.0"', (string) file_get_contents($record), $replaced);
        self::assertSame(1, $replaced);
        file_put_contents($record, $text);
        file_put_contents($old, $text);
        self::assertNull($this->json(['list'])['analyzers'][0]['result']);
        $this->json(['run']);
        self::assertFileDoesNotExist($old);
        self::assertNotNull($this->json(['list'])['analyzers'][0]['result']);
    }

    public function testNoToolIsAnError(): void
    {
        self::assertStringContainsString('No analyzer found', $this->json(['run'], 1)['error']);
        self::assertStringContainsString('Unknown command', $this->json(['check'], 1)['error']);
        self::assertStringContainsString('Usage: agent-loop analyzers', $this->answer(['help'])[1]);
    }

    private function program(string $file, string $prints, int $exit): void
    {
        $this->put($file, "#!/bin/sh\necho \"\$*\" > called\necho 'A note.' >&2\ncat <<'END'\n" . $prints . "\nEND\nexit " . $exit . "\n");
        chmod($this->root . '/' . $file, 0o755);
    }
}
