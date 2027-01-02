<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\Workflow\ContractValidationGuidance;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;

/** GH-1208 slice B: a Contract's validation compared with the project's declared guidance before approval. */
final class ContractValidationGuidanceTest extends TestCase
{
    /** #1974: the full suite is left to external CI, the focused check stays with Loop. */
    private const string EXTERNAL = '{"contract": {"validation": {"checks": ["composer test", "composer ci"], "external_ci": {"composer ci": "ci.yml"}}}}';

    private const string GUIDANCE = '{"contract": {"validation": {"prepare": ["composer install"], "checks": ["composer ci"]}}}';

    private string $root;
    private string $bin;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-guidance-' . bin2hex(random_bytes(5));
        $this->bin = $this->root . '-bin';
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->bin, 0o775, true);
        // A controlled PATH: `composer` exists on it, nothing else does.
        file_put_contents($this->bin . '/composer', "#!/bin/sh\nexit 0\n");
        chmod($this->bin . '/composer', 0o755);
        file_put_contents($this->root . '/src/Foo.php', "<?php\n");
        file_put_contents($this->root . '/.gitignore', "/vendor/\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root) . ' ' . escapeshellarg($this->bin));
    }

    public function testADeclaredCheckTheContractOmitsAndAnUnpreparedIgnoredExecutableAreReported(): void
    {
        $base = $this->commit(self::GUIDANCE);

        $result = $this->guidance()->evaluate(['vendor/bin/phpunit tests/FooTest.php'], $base);

        self::assertSame(['composer install'], $result['prepare']);
        self::assertSame(['composer ci'], $result['checks']);
        self::assertSame([
            ['code' => 'declared_check_missing', 'entry' => null, 'command' => 'composer ci', 'executable' => null],
            ['code' => 'preparation_missing', 'entry' => 1, 'command' => 'vendor/bin/phpunit tests/FooTest.php', 'executable' => 'vendor/bin/phpunit'],
        ], $result['findings']);
    }

    public function testAContractThatPreparesFirstAndRunsTheDeclaredCheckHasNoFinding(): void
    {
        $base = $this->commit(self::GUIDANCE);

        $result = $this->guidance()->evaluate(['composer install', 'vendor/bin/phpunit', ' composer ci '], $base);

        self::assertSame([], $result['findings'], 'Preparation before the ignored executable satisfies it, even though vendor/ is absent now.');
    }

    public function testLeadingEnvironmentAssignmentsDoNotHideADeclaredCommand(): void
    {
        $base = $this->commit(self::GUIDANCE);

        $result = $this->guidance()->evaluate(['COMPOSER_ALLOW_SUPERUSER=1 composer install', 'vendor/bin/phpunit', 'COMPOSER_ALLOW_SUPERUSER=1 XDEBUG_MODE=off composer ci'], $base);
        self::assertSame([], $result['findings'], 'An environment prefix does not change which command runs.');

        $commented = $this->guidance()->evaluate(['X=1;# composer install', 'vendor/bin/phpunit', 'X=1;# composer ci'], $base);
        self::assertSame(['declared_check_missing', 'preparation_missing'], array_column($commented['findings'], 'code'), 'A check behind a shell comment does not run.');

        $other = $this->guidance()->evaluate(['composer ci --no-plugins'], $base);
        self::assertSame(['declared_check_missing'], array_column($other['findings'], 'code'), 'Different arguments are a different command.');
    }

    public function testPreparationAfterTheIgnoredExecutableDoesNotCount(): void
    {
        $base = $this->commit(self::GUIDANCE);

        $codes = array_column($this->guidance()->evaluate(['vendor/bin/phpunit', 'composer install', 'composer ci'], $base)['findings'], 'code');

        self::assertSame(['preparation_missing'], $codes);
    }

    public function testProseIsNotRunnable(): void
    {
        $base = $this->commit('{}');

        $findings = $this->guidance()->evaluate(['Exact-head installed-consumer workflow passes'], $base)['findings'];

        self::assertSame([['code' => 'not_runnable', 'entry' => 1, 'command' => 'Exact-head installed-consumer workflow passes', 'executable' => 'Exact-head']], $findings);
        self::assertStringContainsString("is not on this machine's PATH or a shell builtin", ContractValidationGuidance::warningLines($findings)[0]);
    }

    public function testAnIgnoredExecutableIsJudgedByExistenceWhenNoPreparationIsDeclared(): void
    {
        $base = $this->commit('{}');

        $missing = $this->guidance()->evaluate(['vendor/bin/phpunit'], $base)['findings'];
        self::assertSame(['not_runnable'], array_column($missing, 'code'));
        self::assertStringContainsString('vendor/bin/phpunit does not exist or is not executable', ContractValidationGuidance::warningLines($missing)[0]);

        mkdir($this->root . '/vendor/bin', 0o775, true);
        file_put_contents($this->root . '/vendor/bin/phpunit', "#!/bin/sh\n");
        if (DIRECTORY_SEPARATOR === '/') {
            self::assertSame(['not_runnable'], array_column($this->guidance()->evaluate(['vendor/bin/phpunit'], $base)['findings'], 'code'), 'A file without the execute bit cannot be started.');
        }
        chmod($this->root . '/vendor/bin/phpunit', 0o755);
        self::assertSame([], $this->guidance()->evaluate(['vendor/bin/phpunit', './vendor/bin/phpunit'], $base)['findings']);
    }

    public function testAMissingDependencyBehindAnInterpreterIsNamed(): void
    {
        $base = $this->commit('{}');
        $this->addInterpreters();
        $commands = ['php vendor/bin/phpstan analyse', 'XDEBUG_MODE=off php8.3 -d memory_limit=-1 ./vendor/bin/phpstan'];

        foreach ($commands as $command) {
            $findings = $this->guidance()->evaluate([$command], $base)['findings'];
            self::assertSame([['code' => 'not_runnable', 'entry' => 1, 'command' => $command, 'executable' => 'vendor/bin/phpstan']], $findings);
        }
        self::assertStringContainsString('vendor/bin/phpstan does not exist', ContractValidationGuidance::warningLines($findings)[0]);

        mkdir($this->root . '/vendor/bin', 0o775, true);
        file_put_contents($this->root . '/vendor/bin/phpstan', "<?php\n");
        self::assertSame([], $this->guidance()->evaluate($commands, $base)['findings'], 'An interpreter needs no execute bit.');
    }

    public function testAScriptThatTheTaskMayAddOrThatIsNotPlainIsNotJudged(): void
    {
        $base = $this->commit('{}');

        $this->addInterpreters();
        self::assertSame([], $this->guidance()->evaluate(['php tests/new.php', 'php -l vendor/a.php', 'php "$DIR/vendor/a.php"', 'php ../vendor/a.php', 'php -r "echo 1;"', 'sh -c "vendor/bin/a"'], $base)['findings']);
        $prepared = $this->commit('{"schema_version":1,"contract":{"validation":{"prepare":["composer install"]}}}');
        self::assertSame([], $this->guidance()->evaluate(['composer install', 'php vendor/bin/phpstan'], $prepared)['findings']);
    }

    public function testABackslashInAUnixFileNameIsPartOfTheName(): void
    {
        if (DIRECTORY_SEPARATOR !== '/') {
            self::markTestSkipped('On Windows a backslash is a path separator.');
        }
        $base = $this->commit('{}');
        mkdir($this->root . '/tools/a', 0o775, true);
        file_put_contents($this->root . '/tools/a/b', "#!/bin/sh\n");
        chmod($this->root . '/tools/a/b', 0o755);

        $findings = $this->guidance()->evaluate(['./tools/a\\\\b'], $base)['findings'];

        self::assertSame(['not_runnable'], array_column($findings, 'code'), 'tools/a\\b is a different file from tools/a/b.');
    }

    public function testAssignmentsBuiltinsAndComputedExecutablesAreHandled(): void
    {
        $base = $this->commit('{}');

        $result = $this->guidance()->evaluate([
            'XDEBUG_MODE=off COMPOSER_NO_INTERACTION=1 composer test',
            'cd src && make',
            '$PHP -l src/Foo.php',
            '"composer" validate',
            'XDEBUG_MODE=off nope-not-installed',
            '! grep -q forbidden src',
            'typeset x',
            'let x=1',
            '# a comment',
            '(cd src && make)',
        ], $base);

        self::assertSame([['code' => 'not_runnable', 'entry' => 5, 'command' => 'XDEBUG_MODE=off nope-not-installed', 'executable' => 'nope-not-installed']], $result['findings']);
    }

    public function testOnlyTheGuidanceCommittedAtTheBaseCommitApplies(): void
    {
        $base = $this->commit('{}');
        file_put_contents($this->root . '/.agent-loop/init.json', self::GUIDANCE);

        $result = $this->guidance()->evaluate(['composer test'], $base);
        self::assertSame([], $result['checks'], 'An uncommitted edit must not change what the card for this revision shows.');
        self::assertSame([], $result['findings']);
        self::assertSame([], $this->guidance()->evaluate(['composer test'], null)['checks'], 'No base commit, no declared guidance.');
    }

    public function testInvalidGuidanceIsReportedAndIgnored(): void
    {
        $base = $this->commit('{"contract": {"validation": {"checks": "composer ci", "prepare": ["", "composer install"], "extra": 1}}}');

        $result = $this->guidance()->evaluate(['composer test'], $base);

        self::assertSame([], $result['checks']);
        self::assertSame(['composer install'], $result['prepare']);
        self::assertSame([
            '[WARN] init config: contract.validation.extra is not supported (prepare, checks, pre_review, remote_acceptance, external_ci)',
            '[WARN] init config: contract.validation.prepare entries must be non-empty one-line commands; one ignored',
            '[WARN] init config: contract.validation.checks must be a list of commands; ignored',
        ], $result['warnings']);
        $loaded = (new InitConfigLoader($this->root))->load($this->root . '/.agent-loop/init.json');
        self::assertSame(['prepare' => ['composer install'], 'checks' => []], $loaded['contract']['validation']);
        self::assertSame([], $loaded['warnings'], 'Advisory guidance problems must not become config warnings, which make ProjectLayout refuse a Run.');
    }

    public function testPlanWarnsAndTheApprovalCardShowsTheGuidance(): void
    {
        $base = $this->commit(self::GUIDANCE);

        $json = $this->plan(['GUIDE-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'g', '--validation', 'true', '--base-commit', $base, '--details', '--format', 'json']);
        self::assertContains('validation omits the project check declared in contract.validation.checks: composer ci', $json['warnings']);
        self::assertSame('decision_required', $json['next_action_kind'], 'Guidance is advisory; the plan still routes to approval.');
        $subject = $json['human_decision']['card']['subject']['validation_guidance'];
        self::assertSame(['composer ci'], $subject['checks']);
        self::assertSame('declared_check_missing', $subject['findings'][0]['code']);

        $text = $this->planText(['GUIDE-2', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'g', '--validation', 'true', '--base-commit', $base, '--details']);
        self::assertStringContainsString('[WARN] workflow plan: validation omits the project check declared in contract.validation.checks: composer ci', $text);
        self::assertStringContainsString('Validation guidance (contract.validation committed at the Contract base commit; advisory, grants nothing):', $text);
        self::assertStringContainsString('  - The Contract omits the project check: composer ci', $text);
    }

    public function testConfigWarningsPrintOnceWithTheirCommittedSourceInPlanAndQuickText(): void
    {
        $this->commit('{"contract": {"validation": {"checks": "composer ci"}}}');

        $plan = $this->planText(['GUIDE-4', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'g', '--validation', 'true', '--base-commit', trim((string) shell_exec('git -C ' . escapeshellarg($this->root) . ' rev-parse HEAD'))]);
        self::assertStringContainsString('[WARN] workflow plan: init config: contract.validation.checks must be a list of commands; ignored (in .agent-loop/init.json as committed at the Contract base commit)', $plan);
        self::assertStringNotContainsString('[WARN] workflow plan: [WARN]', $plan);

        // Invalid guidance is advisory: quick still prepares its Run and reports the problem once.
        ob_start();
        try {
            $exit = (new HostFrontDoorCommand($this->root))->run('quick', ['QUICK-TEXT', 'Fix Foo', '--file=src/Foo.php']);
        } finally {
            $quick = (string) ob_get_clean();
        }
        self::assertSame(0, $exit, $quick);
        self::assertStringContainsString('[WARN] init config: contract.validation.checks must be a list of commands; ignored (in .agent-loop/init.json as committed at the Contract base commit)', $quick);
        self::assertStringNotContainsString('[WARN] [WARN]', $quick);
    }

    public function testTheGermanCardSectionNamesTheOmittedCheck(): void
    {
        $base = $this->commit('{"prompting": {"language": "de"}, "contract": {"validation": {"checks": ["composer ci"]}}}');

        $text = $this->planText(['GUIDE-5', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'g', '--validation', 'true', '--base-commit', $base, '--details']);

        self::assertStringContainsString('Validierungsvorgaben (contract.validation im Basis-Commit des Contracts; nur Hinweise, keine Freigabe):', $text);
        self::assertStringContainsString('  - Der Contract lässt den Projekt-Check aus: composer ci', $text);
    }

    public function testACardWithoutDeclaredGuidanceOrFindingsPrintsNoGuidanceSection(): void
    {
        $base = $this->commit('{}');

        $text = $this->planText(['GUIDE-3', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'g', '--validation', 'true', '--base-commit', $base, '--details']);

        self::assertStringNotContainsString('Validation guidance', $text);
    }

    public function testQuickReportsTheGuidanceWithoutChangingItsCommands(): void
    {
        $this->commit(self::GUIDANCE);

        ob_start();
        try {
            (new HostFrontDoorCommand($this->root))->run('quick', ['QUICK-GUIDE', 'Fix Foo', '--file=src/Foo.php', '--format=json']);
        } finally {
            $output = (string) ob_get_clean();
        }
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(["php -l 'src/Foo.php'"], $payload['validation'], 'quick keeps its default commands.');
        $guidance = array_values(array_filter($payload['warnings'], static fn (array $warning): bool => $warning['code'] === 'quick.validation_guidance'));
        self::assertSame('validation omits the project check declared in contract.validation.checks: composer ci', $guidance[0]['message'] ?? null);
        self::assertSame('agent-loop', $guidance[0]['owner']);
    }

    public function testACheckLeftToExternalCiIsNamedAsNotVerifiedAndNeverAsMissing(): void
    {
        file_put_contents($this->root . '/ci.yml', "on: push\n");
        $base = $this->commit(self::EXTERNAL);
        $plan = static fn (string $task, string ...$validation): array => [
            $task, '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'g', '--base-commit', $base,
            ...array_merge(...array_map(static fn (string $command): array => ['--validation', $command], $validation)),
        ];

        $json = $this->plan([...$plan('EXT-1', 'composer test'), '--details', '--format', 'json']);
        $subject = $json['human_decision']['card']['subject'];
        self::assertSame([['command' => 'composer ci', 'ci_file' => 'ci.yml', 'verified_by_loop' => false]], $subject['external_ci']);
        self::assertSame([], $subject['validation_guidance']['findings'], 'A check left to external CI is not a missing check.');
        self::assertStringContainsString('Left to external CI, not verified by agent-loop: composer ci (ci.yml)', implode(' ', $json['human_decision']['brief']['lines']));

        $text = $this->planText([...$plan('EXT-2', 'composer test'), '--details']);
        self::assertStringContainsString("\nLeft to external CI, not verified by agent-loop:\n  - composer ci (ci.yml)\n", $text);

        // A command the Contract lists, before review or for acceptance, is a Loop check and not left to CI.
        foreach ([['EXT-3', ['composer test', 'CI=1 composer ci'], []], ['EXT-4', ['composer test'], ['--pre-review-validation', 'composer ci']]] as [$task, $validation, $extra]) {
            $listed = $this->plan([...$plan($task, ...$validation), ...$extra, '--details', '--format', 'json']);
            self::assertArrayNotHasKey('external_ci', $listed['human_decision']['card']['subject'], $task);
        }
    }

    /** #1974: a check the Contract runs before review is not omitted; one it runs nowhere still is. */
    public function testADeclaredCheckTheContractRunsBeforeReviewIsNotMissing(): void
    {
        $base = $this->commit('{"contract": {"validation": {"checks": ["composer lint", "composer test"]}}}');
        $args = ['PRE-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'g', '--base-commit', $base, '--validation', 'composer ci', '--details', '--format', 'json'];

        $json = $this->plan([...$args, '--pre-review-validation', 'CI=1 composer lint']);

        $missing = ['validation omits the project check declared in contract.validation.checks: composer test'];
        self::assertSame($missing, array_values(array_filter($json['warnings'], static fn (string $warning): bool => str_contains($warning, 'omits the project check'))));
        self::assertSame(['composer test'], array_column($json['human_decision']['card']['subject']['validation_guidance']['findings'], 'command'));
        self::assertSame(['composer lint', 'composer test'], array_column($this->guidance()->evaluate(['composer ci'], $base)['findings'], 'command'), 'Without the pre-review list both are missing.');
    }

    public function testTheGermanCardNamesTheCheckLeftToExternalCi(): void
    {
        file_put_contents($this->root . '/ci.yml', "on: push\n");
        $base = $this->commit('{"prompting": {"language": "de"}, ' . substr(self::EXTERNAL, 1));

        $text = $this->planText(['EXT-DE', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'g', '--validation', 'composer test', '--base-commit', $base, '--details']);

        self::assertStringContainsString("\nDer externen CI überlassen, von agent-loop nicht geprüft:\n  - composer ci (ci.yml)\n", $text);
    }

    /** @return iterable<string, array{string, string}> */
    public static function unusableExternalCi(): iterable
    {
        yield 'a missing file' => ['{"composer ci": "nope.yml"}', 'which is not a tracked file'];
        yield 'a file that is not committed' => ['{"composer ci": "uncommitted.yml"}', 'which is not a tracked file'];
        yield 'a directory' => ['{"composer ci": "src"}', 'which is not a tracked file'];
        yield 'a path outside the project' => ['{"composer ci": "../ci.yml"}', 'must be an object that maps each check to the CI file'];
        yield 'a list' => ['["composer ci"]', 'must be an object that maps each check to the CI file'];
        yield 'an empty object' => ['{}', 'must be an object that maps each check to the CI file'];
        yield 'one entry without a file' => ['{"composer ci": "ci.yml", "composer all": true}', 'must be an object that maps each check to the CI file'];
    }

    #[DataProvider('unusableExternalCi')]
    public function testAnUnusableExternalCiEntryIsAWarningAndNoExternalCheck(string $externalCi, string $reason): void
    {
        file_put_contents($this->root . '/ci.yml', "on: push\n");
        $base = $this->commit('{"contract": {"validation": {"checks": ["composer ci"], "external_ci": ' . $externalCi . '}}}');
        file_put_contents($this->root . '/uncommitted.yml', "on: push\n");

        $text = $this->planText(['EXT-BAD', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'g', '--validation', 'true', '--base-commit', $base, '--details']);

        self::assertMatchesRegularExpression('/^\[WARN\] workflow plan: init config: contract\.validation\.external_ci .*' . preg_quote($reason, '/') . '.*committed at the Contract base commit\)$/m', $text);
        self::assertStringContainsString('  - The Contract omits the project check: composer ci', $text);
        self::assertStringNotContainsString('Left to external CI', $text);
    }

    private function addInterpreters(): void
    {
        foreach (['php', 'php8.3', 'sh'] as $name) {
            copy($this->bin . '/composer', $this->bin . '/' . $name);
            chmod($this->bin . '/' . $name, 0o755);
        }
    }

    private function guidance(): ContractValidationGuidance
    {
        return new ContractValidationGuidance($this->root, $this->bin);
    }

    private function commit(string $config): string
    {
        if (!is_dir($this->root . '/.agent-loop')) {
            mkdir($this->root . '/.agent-loop', 0o775, true);
        }
        file_put_contents($this->root . '/.agent-loop/init.json', $config);
        $git = 'git -C ' . escapeshellarg($this->root) . ' -c user.email=x@y.test -c user.name=X ';
        exec('git init -q ' . escapeshellarg($this->root) . ' && ' . $git . 'add -A && ' . $git . 'commit -qm base --allow-empty 2>&1', $output, $exit);
        if ($exit !== 0) {
            throw new RuntimeException('Unable to commit the guidance fixture: ' . implode("\n", $output));
        }

        return trim((string) shell_exec('git -C ' . escapeshellarg($this->root) . ' rev-parse HEAD'));
    }

    /**
     * @param list<string> $args
     *
     * @return array<string, mixed>
     */
    private function plan(array $args): array
    {
        return json_decode($this->planText($args), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param list<string> $args */
    private function planText(array $args): string
    {
        ob_start();
        try {
            $exit = (new WorkflowPlanCommand($this->root))->run($args);
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame(0, $exit, $output);

        return $output;
    }
}
