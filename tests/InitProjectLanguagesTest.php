<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Init\InitPlanCommand;
use voku\AgentLoop\Init\InitProjectLanguages;
use voku\AgentLoop\Init\InitRecommendCommand;
use voku\AgentLoop\Init\InitWizardCommand;
use voku\AgentLoop\Map\ProjectMapBuilder;
use voku\AgentLoop\ProjectLayout;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\Language\Languages;

final class InitProjectLanguagesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-languages-' . bin2hex(random_bytes(6));
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testEveryLanguageOfAProjectIsNamedWithTheChecksItsOwnFilesDeclare(): void
    {
        $this->write([
            'api/composer.json' => '{"scripts":{"test":"phpunit","deploy":"x"}}', 'api/src/a.php' => '<?php',
            'web/package.json' => '{"scripts":{"test":"vitest","lint":"eslint .","start":"x"}}', 'web/pnpm-lock.yaml' => '',
            'web/src/a.ts' => '', 'web/src/a.scss' => '', 'web/tsconfig.json' => '{}', 'web/eslint.config.js' => '',
            'site/index.html' => '', 'pyproject.toml' => "[tool.pytest.ini_options]\n[tool.ruff]\n", 'tools/a.py' => '',
            'svc/go.mod' => '', 'svc/a.go' => '', 'crate/Cargo.toml' => '', 'crate/src/a.rs' => '',
            'app/build.gradle.kts' => '', 'app/gradlew' => '', 'app/src/A.kt' => '', 'old/pom.xml' => '', 'old/src/A.java' => '',
            'native/package.blood' => '', 'native/a.blood' => '',
            // Not the project's own source.
            'vendor/x/a.rb' => '', 'web/node_modules/x/a.css' => '', 'web/dist/a.html' => '', '.github/a.py' => '', 'ignored/a.html' => '', '.gitignore' => "ignored/\n",
        ]);
        $this->git();

        $found = (new InitProjectLanguages($this->root))->inspect();

        self::assertSame([
            'php' => ['api'], 'typescript' => ['web'], 'html' => ['site'], 'css' => ['web'], 'python' => ['tools'],
            'go' => ['svc'], 'rust' => ['crate'], 'java' => ['old'], 'kotlin' => ['app'], 'blood' => ['native'],
        ], array_column($found['languages'], 'directories', 'language'));
        self::assertSame([
            'cd api && composer run-script test' => ['php'],
            'cd web && pnpm run lint' => ['typescript'],
            'cd web && pnpm run test' => ['typescript'],
            'pytest' => ['python'],
            'cd svc && go test ./...' => ['go'],
            'cd crate && cargo test --workspace' => ['rust'],
            'cd old && mvn test' => ['java', 'kotlin'],
            'cd app && sh ./gradlew check' => ['java', 'kotlin'],
            'cd native && blood test' => ['blood'],
            // The project's own script calls ESLint already.
            'cd web && pnpm exec tsc --noEmit' => ['typescript'],
            'ruff check --no-fix .' => ['python'],
            'cd svc && go vet ./...' => ['go'],
            'cd crate && cargo check --all-targets' => ['rust'],
            'cd native && blood check --all-errors' => ['blood'],
        ], array_column($found['checks'], 'languages', 'command'));
        self::assertSame('app/build.gradle.kts', array_column($found['checks'], 'source', 'command')['cd app && sh ./gradlew check']);

        $questions = (new InitRecommendCommand($this->root))->inspect()['questions'];
        self::assertContains('No check was found for HTML, CSS. Ask how the project checks these files before a Contract names its validation commands.', $questions);
    }

    public function testARootBuildSpeaksForTheDirectoriesBelowButAModuleOrTestSetupOfItsOwnDoesNot(): void
    {
        $this->write(['Cargo.toml' => '', 'crate/Cargo.toml' => '', 'go.mod' => '', 'svc/go.mod' => '', 'build.gradle' => '', 'app/build.gradle' => '', 'pyproject.toml' => '[tool.pytest]', 'tool/pyproject.toml' => '[tool.pytest]', 'other/pyproject.toml' => '[tool.black]']);

        $commands = array_column((new InitProjectLanguages($this->root))->inspect()['checks'], 'command');

        self::assertSame(['pytest', 'cd tool && pytest', 'go test ./...', 'cd svc && go test ./...', 'cargo test --workspace', 'gradle check', 'go vet ./...', 'cd svc && go vet ./...', 'cargo check --all-targets'], $commands);
    }

    public function testWithoutGitNoLanguageIsGuessed(): void
    {
        $this->write(['a.py' => '', 'go.mod' => '']);

        self::assertSame([], (new InitProjectLanguages($this->root))->inspect()['languages']);
    }

    public function testALinkIsNotTheProjectsDeclaration(): void
    {
        $this->write(['web/a.ts' => '']);
        $outside = $this->root . '-outside.json';
        file_put_contents($outside, '{"scripts":{"test":"x"}}');
        symlink($outside, $this->root . '/web/package.json');

        try {
            self::assertSame([], (new InitProjectLanguages($this->root))->inspect()['checks']);
        } finally {
            unlink($outside);
        }
    }

    public function testADirectoryNameStaysOneArgumentAndNoOptionOfCd(): void
    {
        $this->write(["it's mine/.stylelintrc.json" => '{}', '-/go.mod' => '', "caf\xe9/go.mod" => '', "caf\xe9/a.go" => '']);
        $this->git();

        $found = (new InitProjectLanguages($this->root))->inspect();

        self::assertSame([
            'cd ./- && go test ./...',
            "cd 'it'\\''s mine' && npx --no-install stylelint '**/*.{css,scss}' --allow-empty-input",
            'cd ./- && go vet ./...',
        ], array_column($found['checks'], 'command'));
        self::assertSame([], $found['languages']);
    }

    public function testAScriptThatChangesFilesOrNeverEndsIsNoCheckAndHidesNone(): void
    {
        $this->write([
            'web/package.json' => '{"packageManager":"yarn@4.1.0","scripts":{"lint:fix":"eslint . --fix","lint":"eslint --fix .","test:watch":"vitest --watch","check-types":"tsc --noEmit","test":"npm run unit","unit":"vitest"}}',
            'web/eslint.config.js' => '', 'web/slop-scan.config.ts' => '', 'web/tsconfig.json' => '{}',
        ]);

        self::assertSame(
            ['cd web && yarn run test', 'cd web && yarn run tsc --noEmit', 'cd web && yarn run eslint .'],
            array_column((new InitProjectLanguages($this->root))->inspect()['checks'], 'command'),
        );
    }

    public function testALanguageCountsAsCheckedByWhatAScriptCalls(): void
    {
        $this->write([
            'package.json' => '{"scripts":{"lint":"npm run lint:all","lint:all":"eslint . && stylelint . && html-validate ."}}',
            'a.js' => '', 'a.css' => '', 'a.html' => '', 'b.py' => '', 'a.go' => '',
            '.agent-loop/init.json' => '{"schema_version":1,"analyzers":[{"name":"python","command":["ruff","check","--select","E,F","."]}]}',
        ]);
        $this->git();

        $found = (new InitProjectLanguages($this->root))->inspect();

        self::assertSame(['go'], $found['unchecked']);
        self::assertSame([['command' => 'ruff check --select E,F .', 'source' => 'analyzer python', 'languages' => ['python']]], $found['checks']);
    }

    public function testTestsWithoutAScriptAreFound(): void
    {
        $this->write([
            'phpunit.dist.xml' => '', 'bin/phpunit' => '', 'api/phpunit.xml' => '', 'api/tests/Pest.php' => '', 'done/phpunit.xml' => '', 'done/composer.json' => '{"scripts":{"test":["@unit"],"unit":"phpunit"}}',
            'setup.cfg' => "[tool:pytest]\n[mypy]\n", 'uv.lock' => '',
        ]);

        self::assertSame(
            ['cd done && composer run-script test', 'php bin/phpunit', 'cd api && vendor/bin/pest', 'uv run pytest', 'uv run mypy .'],
            array_column((new InitProjectLanguages($this->root))->inspect()['checks'], 'command'),
        );
    }

    public function testABloodWorkspaceIsTestedWithoutTheCopiesGitIgnores(): void
    {
        $this->write(['workspace.blood' => '', 'app/package.blood' => '', 'app/a.blood' => '', 'lib/deep/package.blood' => '', 'pkg/x/package.blood' => '', 'other/go.mod' => '', '.gitignore' => "/pkg/\n/other/\n"]);
        $this->git();

        self::assertSame(['blood test app lib/deep', 'blood check --all-errors'], array_column((new InitProjectLanguages($this->root))->inspect()['checks'], 'command'));
    }

    public function testAReviewedPlanSurvivesANewLanguageAndInstalledPrograms(): void
    {
        $this->write(['package.json' => '{}', 'web/tsconfig.json' => '{}', 'web/a.ts' => '', 'web/ruff.toml' => '']);
        $this->git();
        $before = (new InitPlanCommand($this->root))->inspect();

        $this->write(['notes.html' => '', 'node_modules/.bin/tsc' => '', 'web/.venv/bin/ruff' => '']);

        self::assertSame($before['evidence_sha256'], (new InitPlanCommand($this->root))->inspect()['evidence_sha256']);
        $this->write(['svc/go.mod' => '']);
        self::assertNotSame($before['evidence_sha256'], (new InitPlanCommand($this->root))->inspect()['evidence_sha256']);
    }

    public function testTheWizardOffersTheChecksAndAuthorizesNone(): void
    {
        $this->write(['svc/go.mod' => '', 'svc/a.go' => '']);
        $wizard = new InitWizardCommand($this->root);

        $question = array_column($wizard->inspect()['questions'], null, 'id')['checks.project_checks'];
        self::assertSame(['cd svc && go test ./...', 'cd svc && go vet ./...'], $question['options']);
        self::assertSame([], $question['default']);
        self::assertSame(['focus' => 'Go, svc/go.mod'], $question['option_details']['cd svc && go test ./...']);

        $candidates = $wizard->inspect(['checks.project_checks' => ['cd svc && go test ./...']])['validation_candidates'];
        self::assertSame(['checks.project_checks', 'cd svc && go test ./...', 'not_authorized'], [$candidates[0]['id'], $candidates[0]['command'], $candidates[0]['execution']]);

        $proposal = array_column((new InitPlanCommand($this->root))->inspect()['proposals'], null, 'kind')['project_check'];
        self::assertSame(['cd svc && go vet ./...', 'not_authorized'], [$proposal['proposed'], $proposal['execution']]);
    }

    public function testTheMapIsProposedForTheLanguagesAgentMapReadsWhereverTheyLie(): void
    {
        $this->write([
            'composer.json' => '{"autoload":{"psr-4":{"A\\\\":"src/"}}}', 'src/A.php' => '<?php', 'web/package.json' => '{}', 'web/tsconfig.json' => '{}',
            'web/src/a.ts' => '', 'web/dist/a.js' => '', 'admin/package.json' => '{}', 'admin/main.js' => '', 'assets/x.js' => '', 'a $(b)/package.json' => '{}', 'a $(b)/c.js' => '',
        ]);
        $this->git();

        $map = (new InitRecommendCommand($this->root))->inspect()['map'];
        self::assertSame(['php', 'typescript'], $map['languages'] ?? null);
        self::assertSame('web/tsconfig.json', $map['languages_source'] ?? null);
        self::assertSame('vendor/bin/agent-loop map build --paths=src,admin,web/src --languages=php,typescript', $map['command']);

        $questions = array_column((new InitWizardCommand($this->root))->inspect()['questions'], null, 'id');
        self::assertSame(['php', 'typescript'], $questions['map.languages']['default']);
        self::assertSame(['src', 'admin', 'web/src'], $questions['map.paths']['default']);
        self::assertStringContainsString(InitRecommendCommand::TYPESCRIPT_TRUST, $questions['map.languages']['prompt']);
    }

    public function testABloodProjectGetsAMapOfItsOwnPackages(): void
    {
        // Git ignores the copies of other packages below `pkg`, and the manifest in the root is no source.
        $this->write(['workspace.blood' => '', 'app/package.blood' => '', 'app/main.blood' => "namespace app\n\npub fn main() { }\n", 'pkg/ui/a.blood' => '', '.gitignore' => "/pkg/\n"]);
        $this->git();

        $map = (new InitRecommendCommand($this->root))->inspect()['map'];
        self::assertSame(['paths' => ['app'], 'languages' => ['blood']], $map['init_config']['map'] ?? null);
        self::assertSame('vendor/bin/agent-loop map build --paths=app --languages=blood', $map['command']);
        self::assertSame('directory-presence', $map['languages_source'] ?? null);
        self::assertArrayNotHasKey('typescript_paths', $map);

        $questions = array_column((new InitWizardCommand($this->root))->inspect()['questions'], null, 'id');
        self::assertSame([Languages::known()->names(), ['blood'], ['app']], [$questions['map.languages']['options'], $questions['map.languages']['default'], $questions['map.paths']['default']]);
        self::assertStringNotContainsString(InitRecommendCommand::TYPESCRIPT_TRUST, $questions['map.languages']['prompt']);

        $this->write(['.agent-loop/init.json' => '{"version":1,"map":{"languages":["blood"],"paths":["app"]}}']);
        $builder = new ProjectMapBuilder($this->root, Languages::known()->only(['blood']), ['app']);
        self::assertSame([true, false], [$builder->requiresMap('app/main.blood'), $builder->requiresMap('src/A.php')]);

        // A language that joins keeps its own paths.
        $this->write(['src/A.php' => '<?php', 'web/tsconfig.json' => '{}', 'web/package.json' => '{}', 'web/a.ts' => '']);
        $map = (new InitRecommendCommand($this->root))->inspect()['map'];
        self::assertSame(['paths' => ['src', 'web', 'app'], 'languages' => ['php', 'typescript', 'blood']], $map['init_config']['map'] ?? null);
    }

    public function testASingleBloodPackageIsMappedWhole(): void
    {
        $this->write(['package.blood' => '', 'main.blood' => '']);
        $this->git();

        self::assertSame(['.'], (new InitRecommendCommand($this->root))->inspect()['map']['paths']);
    }

    public function testAProjectWithoutALanguageOfTheMapIsNotAskedAboutIt(): void
    {
        $this->write(['index.html' => '', 'style/a.css' => '']);
        $this->git();
        $reason = 'agent-map does not read HTML, CSS, so this project has no map';

        $report = (new InitRecommendCommand($this->root))->inspect();
        self::assertSame([[], null], [$report['map']['paths'], $report['map']['command']]);
        self::assertSame($reason, $report['questions'][0]);
        $skipped = array_column((new InitWizardCommand($this->root))->inspect()['skipped'], 'reason', 'id');
        self::assertSame([$reason, $reason], [$skipped['map.languages'] ?? null, $skipped['map.paths'] ?? null]);

        // What is configured stays a question, and so does a language that joins.
        $this->write(['src/a.html' => '', '.agent-loop/init.json' => '{"map":{"paths":["src"]}}']);
        self::assertContains('map.paths', array_column((new InitWizardCommand($this->root))->inspect()['questions'], 'id'));
        unlink($this->root . '/.agent-loop/init.json');
        $this->write(['static/app.js' => '']);
        $questions = array_column((new InitWizardCommand($this->root))->inspect()['questions'], null, 'id');
        self::assertSame([['typescript'], ['static']], [$questions['map.languages']['default'], $questions['map.paths']['default']]);
    }

    public function testALanguageIsProposedOnlyWhereItsProgramIsInstalled(): void
    {
        // Rust has a `src` as well.
        $this->write(['Cargo.toml' => '[package]', 'src/main.rs' => '', 'tool/go.mod' => '', 'tool/main.go' => '']);
        $this->git();

        $this->withPrograms([], function (): void {
            $needs = 'agent-map needs Universal Ctags on PATH as `ctags` to read Go, Rust';
            $report = (new InitRecommendCommand($this->root))->inspect();
            self::assertSame([[], null], [$report['map']['paths'], $report['map']['command']]);
            self::assertSame($needs . ', so this project has no map', $report['questions'][0]);
            self::assertContains($needs . '. Ask whether to install it, before map.languages names them.', $report['questions']);
            self::assertSame($needs . ', so this project has no map', array_column((new InitWizardCommand($this->root))->inspect()['skipped'], 'reason', 'id')['map.languages'] ?? null);

            // A language that agent-map reads itself is asked for, and the other ones are still named.
            $this->write(['web/package.json' => '{}', 'web/a.js' => '']);
            $question = array_column((new InitWizardCommand($this->root))->inspect()['questions'], null, 'id')['map.languages'];
            self::assertSame(['typescript'], $question['default']);
            self::assertSame([
                'typescript' => ['focus' => 'needs Node.js on PATH'],
                ...array_fill_keys(['go', 'python', 'rust', 'java', 'kotlin'], ['focus' => 'needs Universal Ctags on PATH as `ctags`']),
            ], $question['option_details'] ?? null);
        });

        $this->withPrograms(['ctags' => "echo 'Universal Ctags 5.9.0'"], function (): void {
            $map = (new InitRecommendCommand($this->root))->inspect()['map'];
            self::assertSame(['paths' => ['web', 'tool', 'src'], 'languages' => ['typescript', 'go', 'rust']], $map['init_config']['map'] ?? null);

            // Files in the root are source for Go, and some scripts next to PHP are none.
            $this->write(['main.go' => '']);
            self::assertSame(['.'], (new InitRecommendCommand($this->root))->inspect()['map']['paths']);
            $this->write(['composer.json' => '{"autoload":{"psr-4":{"A\\\\":"lib/"}}}', 'lib/A.php' => '<?php', 'bin/a.py' => '']);
            $map = (new InitRecommendCommand($this->root))->inspect()['map'];
            self::assertSame([['php', 'typescript', 'go', 'rust'], ['lib', 'web', 'tool', 'src']], [$map['languages'] ?? null, $map['paths']]);
        });
    }

    public function testAProjectSaysWhoReadsALanguageAgentMapDoesNotKnow(): void
    {
        $this->write([
            'rules/a.rule' => "rule first\n",
            'tools/rules' => "#!/bin/sh\nread -r file\nprintf '{\"_type\":\"tag\",\"name\":\"first\",\"path\":\"%s\",\"line\":1,\"kind\":\"function\"}\\n' \"\$file\"\n",
            '.agent-loop/init.json' => '{"map":{"readers":[{"name":"rules","files":[".rule"],"command":["tools/rules"]}]}}',
        ]);
        chmod($this->root . '/tools/rules', 0o755);
        $this->git();

        $map = (new InitRecommendCommand($this->root))->inspect()['map'];
        self::assertSame(['paths' => ['rules'], 'languages' => ['rules']], $map['init_config']['map'] ?? null);
        $question = array_column((new InitWizardCommand($this->root))->inspect()['questions'], null, 'id')['map.languages'];
        self::assertSame([[...Languages::known()->names(), 'rules'], ['rules']], [$question['options'], $question['default']]);

        // The wizard takes the setting itself as JSON, for the review of a person.
        $setting = '{"map.readers":[{"name":"ruby","files":[".rb"]}]}';
        $change = (new InitWizardCommand($this->root))->inspect(['project.advanced' => $setting])['changes'][0];
        self::assertSame(['map' => ['readers' => [['name' => 'ruby', 'files' => ['.rb']]]]], $change['apply']['fragment']);

        $change = (new InitWizardCommand($this->root))->inspect(['map.languages' => ['rules']])['changes'][0];
        self::assertSame(['map' => ['languages' => ['rules']]], $change['apply']['fragment']);

        $this->write(['.agent-loop/init.json' => '{"map":{"languages":["rules"],"paths":["rules"],"readers":[{"name":"rules","files":[".rule"],"command":["tools/rules"]}]}}']);
        $builder = ProjectMapBuilder::forProject($this->root);
        self::assertSame([true, false], [$builder->requiresMap('rules/a.rule'), $builder->requiresMap('src/A.php')]);
        [$exit, $output] = $this->map('build');
        self::assertSame(0, $exit, $output);
        [$exit, $output] = $this->map('symbols', 'first', '--format=json');
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('rules/a.rule', $output);

        // Another program can find something else, so the map of the old one does not count.
        $this->write(['.agent-loop/init.json' => '{"map":{"languages":["rules"],"paths":["rules"],"readers":[{"name":"rules","files":[".rule"],"command":["tools/other"]}]}}']);
        $index = (new IndexReader())->read((new ProjectLayout($this->root))->mapIndex());
        self::assertTrue($builder->isRecordedBackendCompatible($index));
        self::assertFalse(ProjectMapBuilder::forProject($this->root)->isRecordedBackendCompatible($index));
    }

    public function testTheServerOfAProjectIsAskedForCallers(): void
    {
        $this->write(['rules/a.rule' => "total\n", '.agent-loop/init.json' => '{"map":{"languages":["rules"],"paths":["rules"],"readers":[{"name":"rules","files":[".rule"],"command":["tools/rules"],"server":["tools/no-such-server"]}]}}']);
        $this->write(['tools/rules' => "#!/bin/sh\necho '{\"_type\": \"tag\", \"name\": \"total\", \"path\": \"rules/a.rule\", \"line\": 1, \"kind\": \"function\"}'\n"]);
        chmod($this->root . '/tools/rules', 0o755);

        [$exit, $output] = $this->map('build');
        self::assertSame(0, $exit, $output);
        [, $output] = $this->map('callers', 'rules/a.rule#total');
        self::assertStringContainsString('`tools/no-such-server` is missing', $output);
    }

    public function testAProgramOfTheProjectIsAskedForCallersAndARename(): void
    {
        $this->write(['rules/a.rule' => "total\n", 'rules/b.rule' => "first\nuses total\n", '.agent-loop/init.json' => '{"map":{"languages":["rules"],"paths":["rules"],"readers":[{"name":"rules","files":[".rule"],"command":["tools/rules"],"tool":["tools/uses"]}]}}']);
        $this->write([
            'tools/rules' => "#!/bin/sh\necho '{\"_type\": \"tag\", \"name\": \"total\", \"path\": \"rules/a.rule\", \"line\": 1, \"kind\": \"function\"}'\necho '{\"_type\": \"tag\", \"name\": \"first\", \"path\": \"rules/b.rule\", \"line\": 1, \"end\": 2, \"kind\": \"function\"}'\n",
            'tools/uses' => <<<'SH'
                #!/bin/sh
                case "$(cat)" in
                    *'"do":"callers"'*) echo '{"uses": [{"file": "rules/b.rule", "line": 2}]}' ;;
                    *) echo '{"places": [{"file": "rules/a.rule", "at": 0, "text": "sum"}, {"file": "rules/b.rule", "at": 11, "text": "sum"}], "unclear": [], "problems": []}' ;;
                esac

                SH,
        ]);
        chmod($this->root . '/tools/rules', 0o755);
        chmod($this->root . '/tools/uses', 0o755);

        [$exit, $output] = $this->map('build');
        self::assertSame(0, $exit, $output);
        [$exit, $output] = $this->map('callers', 'rules/a.rule#total');
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('rules/b.rule:2', $output);
        [$exit, $output] = $this->map('function-rename-plan', 'rules/a.rule#total', 'sum', '--format=json');
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('"status": "safe"', $output);
    }

    #[DataProvider('unreadableReaders')]
    public function testAReaderThatCannotBeReadMakesTheSettingInvalid(string $readers, string $reason): void
    {
        $this->write(['.agent-loop/init.json' => '{"map":{"languages":["php"],"readers":' . $readers . '}}']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($reason);
        (new ProjectLayout($this->root))->mapLanguages();
    }

    /** @return iterable<string, array{string, string}> */
    public static function unreadableReaders(): iterable
    {
        yield 'no list' => ['{"name":"ruby"}', 'map.readers must be a list of objects'];
        yield 'no files' => ['[{"name":"ruby"}]', 'map.readers must be a list of objects'];
        yield 'an unknown key' => ['[{"name":"ruby","files":[".rb"],"format":"x"}]', 'map.readers must be a list of objects'];
        yield 'a command line' => ['[{"name":"ruby","files":[".rb"],"command":"ctags -x"}]', 'map.readers must be a list of objects'];
        yield 'a server that is no list' => ['[{"name":"ruby","files":[".rb"],"server":"ruby-lsp"}]', 'map.readers must be a list of objects'];
        yield 'a server and a tool' => ['[{"name":"ruby","files":[".rb"],"server":["ruby-lsp"],"tool":["tools/uses"]}]', 'map.readers must be a list of objects'];
        yield 'twice' => ['[{"name":"ruby","files":[".rb"]},{"name":"ruby","files":[".rake"]}]', '"ruby" is there twice'];
        yield 'no end of a name' => ['[{"name":"ruby","files":["rb"]}]', 'map.readers is invalid. The end of a file name begins with a dot'];
        yield 'PHP' => ['[{"name":"php","files":[".php"]}]', 'map.readers is invalid. agent-map reads PHP itself'];
    }

    /** @return array{int, string} */
    private function map(string ...$arguments): array
    {
        exec('cd ' . escapeshellarg($this->root) . ' && ' . implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', 'map', ...$arguments])) . ' 2>&1 </dev/null', $lines, $exit);

        return [$exit, implode("\n", $lines)];
    }

    /**
     * Runs with no other programs on PATH than Git and the given ones.
     *
     * @param array<string, string> $programs name => what it does, as a line of shell
     */
    private function withPrograms(array $programs, callable $run): void
    {
        $directory = $this->root . '/.programs-' . count($programs);
        mkdir($directory);
        $path = (string) getenv('PATH');
        symlink(trim((string) shell_exec('command -v git')), $directory . '/git');
        foreach ($programs as $name => $line) {
            file_put_contents($directory . '/' . $name, "#!/bin/sh\n" . $line . "\n");
            chmod($directory . '/' . $name, 0o755);
        }
        putenv('PATH=' . $directory);
        try {
            $run();
        } finally {
            putenv('PATH=' . $path);
        }
    }

    /** @param array<string, string> $files */
    private function write(array $files): void
    {
        foreach ($files as $file => $content) {
            $directory = dirname($this->root . '/' . $file);
            is_dir($directory) || mkdir($directory, 0o777, true);
            file_put_contents($this->root . '/' . $file, $content);
        }
    }

    private function git(): void
    {
        exec('git -C ' . escapeshellarg($this->root) . ' init -q', result_code: $exit);
        self::assertSame(0, $exit);
    }
}
