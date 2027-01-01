<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Init\InitPlanCommand;
use voku\AgentLoop\Init\InitProjectLanguages;
use voku\AgentLoop\Init\InitRecommendCommand;
use voku\AgentLoop\Init\InitWizardCommand;
use voku\AgentLoop\Map\ProjectMapBuilder;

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
            'web/eslint.config.js' => '', 'web/tsconfig.json' => '{}',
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
        self::assertSame([['php', 'typescript', 'blood'], ['blood'], ['app']], [$questions['map.languages']['options'], $questions['map.languages']['default'], $questions['map.paths']['default']]);
        self::assertStringNotContainsString(InitRecommendCommand::TYPESCRIPT_TRUST, $questions['map.languages']['prompt']);

        $this->write(['.agent-loop/init.json' => '{"version":1,"map":{"languages":["blood"],"paths":["app"]}}']);
        $builder = new ProjectMapBuilder($this->root, ['blood'], ['app']);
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
        // Rust has a `src` as well.
        $this->write(['Cargo.toml' => '[package]', 'src/main.rs' => '', 'tool/go.mod' => '', 'tool/main.go' => '']);
        $this->git();
        $reason = 'agent-map does not read Go, Rust, so this project has no map';

        $report = (new InitRecommendCommand($this->root))->inspect();
        self::assertSame([[], null], [$report['map']['paths'], $report['map']['command']]);
        self::assertSame($reason, $report['questions'][0]);
        $skipped = array_column((new InitWizardCommand($this->root))->inspect()['skipped'], 'reason', 'id');
        self::assertSame([$reason, $reason], [$skipped['map.languages'] ?? null, $skipped['map.paths'] ?? null]);

        // What is configured stays a question, and so does a language that joins.
        $this->write(['.agent-loop/init.json' => '{"map":{"paths":["src"]}}']);
        self::assertContains('map.paths', array_column((new InitWizardCommand($this->root))->inspect()['questions'], 'id'));
        unlink($this->root . '/.agent-loop/init.json');
        $this->write(['static/app.js' => '']);
        $questions = array_column((new InitWizardCommand($this->root))->inspect()['questions'], null, 'id');
        self::assertSame([['typescript'], ['static']], [$questions['map.languages']['default'], $questions['map.paths']['default']]);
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
