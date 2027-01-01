<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\Init\InitRecommendCommand;
use voku\AgentLoop\Init\InitWizardCommand;

/** @internal */
final class InitRecommendCommandTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-init-recommend-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->root)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    public function testNoToolConfigurationDoesNotInventProjectScopeOrLanguage(): void
    {
        $command = new InitRecommendCommand($this->root);
        $report = $command->inspect();

        self::assertSame(1, $report['schema_version']);
        self::assertSame([], $report['map']['paths']);
        self::assertNull($report['map']['command']);
        self::assertNull($report['map']['current_paths']);
        self::assertSame('not_configured', $report['map']['current_paths_source']);
        self::assertSame('en', $report['prompting']['language']);
        self::assertSame('default', $report['prompting']['source']);
        self::assertSame(3, $report['review']['human_attention_every_changes_required']);
        self::assertSame('default', $report['review']['source']);
        self::assertSame(['min' => 1, 'max' => 10], $report['review']['allowed']);
        self::assertSame(['surgical', 'standard', 'hardened'], $report['review']['applies_to_profiles']);
        self::assertNull($report['review']['error']);
        self::assertNull($report['review']['reviewers'], 'Absent: each profile keeps its reviewers.');
        self::assertSame('default', $report['review']['reviewers_source']);
        self::assertSame('review.reviewers', $report['review']['reviewers_key']);
        self::assertSame(['surgical', 'standard'], $report['review']['reviewers_apply_to_profiles']);
        self::assertSame(['vendor/bin/agent-loop setup sync-tools --dry-run'], $report['next_actions']);

        ob_start();
        try {
            $exit = $command->run(['--format=json']);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertSame(0, $exit);
        self::assertSame($report, json_decode($output, true, 512, JSON_THROW_ON_ERROR));
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop');
    }

    public function testCommandsNameTheCliThisProjectHas(): void
    {
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/A.php', "<?php\n");
        mkdir($this->root . '/tools/loop/vendor/bin', 0o775, true);
        file_put_contents($this->root . '/tools/loop/vendor/bin/agent-loop', '');

        $report = (new InitRecommendCommand($this->root))->inspect();
        self::assertSame('tools/loop/vendor/bin/agent-loop setup sync-tools --dry-run', $report['next_actions'][0]);

        $wizard = (new InitWizardCommand($this->root))->inspect(['map.paths' => ['src']]);
        self::assertStringStartsWith('tools/loop/vendor/bin/agent-loop map build ', $wizard['next_actions'][0]['command']);
        self::assertStringNotContainsString('"vendor/bin/agent-loop', json_encode($wizard, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    public function testReviewBudgetIsReportedFromTheCommittedConfigNotTheWorkingTree(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', '{"version":1,"review":{"attention_every_changes_required":6}}');
        $git = 'git -C ' . escapeshellarg($this->root);
        exec("$git init -q && $git config user.email t@example.test && $git config user.name T && $git add -A && $git commit -qm base 2>&1", $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
        // An uncommitted edit does not apply to a plan, so it is not reported as the effective budget either.
        file_put_contents($this->root . '/.agent-loop/init.json', '{"version":1,"review":{"attention_every_changes_required":1}}');

        $review = (new InitRecommendCommand($this->root))->inspect()['review'];

        self::assertSame(6, $review['human_attention_every_changes_required']);
        self::assertSame('committed_config', $review['source']);
        self::assertSame('review.attention_every_changes_required', $review['key']);
        self::assertSame(3, $review['default']);
        self::assertNull($review['error']);
    }

    public function testAnInvalidCommittedReviewBudgetIsReportedAsAnError(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', '{"version":1,"review":{"attention_every_changes_required":0}}');
        $git = 'git -C ' . escapeshellarg($this->root);
        exec("$git init -q && $git config user.email t@example.test && $git config user.name T && $git add -A && $git commit -qm base 2>&1", $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));

        $review = (new InitRecommendCommand($this->root))->inspect()['review'];

        self::assertNull($review['human_attention_every_changes_required']);
        self::assertStringContainsString('REVIEW_POLICY_INVALID', (string) $review['error']);
    }

    public function testACommittedReviewerSelectionIsReportedInOrder(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', '{"version":1,"review":{"reviewers":["security","blindspot"]}}');
        $git = 'git -C ' . escapeshellarg($this->root);
        exec("$git init -q && $git config user.email t@example.test && $git config user.name T && $git add -A && $git commit -qm base 2>&1", $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));

        $review = (new InitRecommendCommand($this->root))->inspect()['review'];

        self::assertSame(['security', 'blindspot'], $review['reviewers']);
        self::assertSame('committed_config', $review['reviewers_source']);
        self::assertSame('default', $review['source'], 'Selecting reviewers leaves the budget on its default.');
        self::assertSame(3, $review['human_attention_every_changes_required']);
        self::assertNull($review['error']);
    }

    public function testPhpstanPathsAreProposalsButExcludesAreNotCopiedToSlop(): void
    {
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/tests', 0o775, true);
        mkdir($this->root . '/vendor', 0o775, true);
        file_put_contents($this->root . '/vendor/Dependency.php', "<?php\n");
        file_put_contents(
            $this->root . '/phpstan.neon.dist',
            <<<'NEON'
includes:
  - vendor/project/extension.neon
parameters:
  level: 8
  paths:
    - src
    - tests
    - ../external
    - vendor
  excludePaths:
    - tests/fixtures/*
NEON,
        );
        file_put_contents(
            $this->root . '/.php-cs-fixer.dist.php',
            <<<'PHP'
<?php
file_put_contents(__DIR__ . '/pwned', 'unexpected execution');
return (new PhpCsFixer\Config())->setFinder(PhpCsFixer\Finder::create()->exclude('fixtures'));
PHP,
        );

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame(['src', 'tests'], $report['map']['paths']);
        self::assertSame(['map' => ['paths' => ['src', 'tests']]], $report['map']['init_config'] ?? null);
        self::assertSame('phpstan.neon.dist', $report['map']['source']);
        self::assertSame('vendor/bin/agent-loop map build --paths=src,tests', $report['map']['command']);
        self::assertSame(['tests/fixtures/*'], $report['exclusions']['phpstan']);
        self::assertSame([], $report['exclusions']['slop']);
        self::assertSame('.php-cs-fixer.dist.php', $report['sources']['php_cs_fixer']);
        self::assertFileDoesNotExist($this->root . '/pwned');
        self::assertFileDoesNotExist($this->root . '/slop-scan.config.json');
    }

    public function testExistingUserPreferencesAndSlopRulesAreReportedNotOverwritten(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', '{"version":1,"prompting":{"language":"de-DE"}}');
        file_put_contents($this->root . '/slop-scan.config.json', '{"ignores":["**/vendor/**","**/generated/**"],"rules":{"php.magic-numbers":{"enabled":false}}}');
        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame('de-de', $report['prompting']['language']);
        self::assertSame('.agent-loop/init.json', $report['prompting']['source']);
        self::assertSame(['**/vendor/**', '**/generated/**'], $report['exclusions']['slop']);
        self::assertSame(['src'], $report['map']['paths']);
        self::assertSame('directory-presence', $report['map']['source']);
        self::assertSame([], $report['warnings']);
    }

    public function testCurrentMapScopeIsReportedSeparatelyFromTheEvidenceRecommendation(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/app', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\n");
        file_put_contents($this->root . '/composer.json', '{"autoload":{"psr-4":{"App\\\\":"src/"}}}');
        file_put_contents($this->root . '/.agent-loop/init.json', '{"map":{"paths":["app"]}}');

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame(['src'], $report['map']['paths']);
        self::assertSame(['app'], $report['map']['current_paths']);
        self::assertSame('.agent-loop/init.json', $report['map']['current_paths_source']);
        self::assertSame(['map' => ['paths' => ['src']]], $report['map']['init_config'] ?? null);
    }

    public function testSlopPolicyEvidenceReportsScopeRulesAndExceptionsWithoutWrites(): void
    {
        $config = json_encode([
            'ignores' => ['**/vendor/**'],
            'scan' => ['pathFilters' => ['src/**', 'tests/**']],
            'rules' => ['php.magic-numbers' => ['enabled' => false]],
            'overrides' => [['path' => 'tests/**', 'rules' => ['php.magic-numbers' => ['enabled' => true]]]],
            'ignoreErrors' => [['ruleId' => 'php.magic-numbers', 'path' => 'tests/Example.php', 'count' => 1]],
        ], JSON_THROW_ON_ERROR);
        file_put_contents($this->root . '/slop-scan.config.json', $config);

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame('slop-scan.config.json', $report['slop_policy']['source']);
        self::assertSame(['src/**', 'tests/**'], $report['slop_policy']['path_filters']);
        self::assertSame(['php.magic-numbers'], $report['slop_policy']['rule_ids']);
        self::assertSame(1, $report['slop_policy']['override_count']);
        self::assertSame(1, $report['slop_policy']['ignore_error_count']);
        self::assertSame(['**/vendor/**'], $report['exclusions']['slop']);
        self::assertSame([], $report['exclusions']['phpstan']);
        self::assertNull($report['map']['command']);
        self::assertSame([], $report['warnings']);
        self::assertSame($config, file_get_contents($this->root . '/slop-scan.config.json'));
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop');
    }

    public function testMalformedSlopPolicyFieldsEmitWarningsWithoutInventingSettings(): void
    {
        file_put_contents($this->root . '/slop-scan.config.json', json_encode([
            'ignores' => ['**/vendor/**'],
            'scan' => ['pathFilters' => ['src/**', 7]],
            'rules' => ['php.magic-numbers' => 'not-an-object'],
            'overrides' => [['path' => 'tests/**'], 'invalid-entry'],
            'ignoreErrors' => ['unexpected' => ['ruleId' => 'php.magic-numbers']],
        ], JSON_THROW_ON_ERROR));

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame(['**/vendor/**'], $report['exclusions']['slop']);
        self::assertSame([], $report['slop_policy']['path_filters']);
        self::assertSame([], $report['slop_policy']['rule_ids']);
        self::assertNull($report['slop_policy']['override_count']);
        self::assertNull($report['slop_policy']['ignore_error_count']);
        self::assertCount(4, $report['warnings']);
        self::assertStringContainsString('scan.pathFilters', $report['warnings'][0]);
        self::assertStringContainsString('rules', $report['warnings'][1]);
        self::assertStringContainsString('overrides', $report['warnings'][2]);
        self::assertStringContainsString('ignoreErrors', $report['warnings'][3]);
    }

    public function testScalarSlopPolicyFieldsAreRejectedWithoutTypeErrorsOrWrites(): void
    {
        file_put_contents($this->root . '/slop-scan.config.json', json_encode([
            'ignores' => 'src/**',
            'scan' => false,
            'rules' => 3,
            'overrides' => 'invalid',
            'ignoreErrors' => true,
        ], JSON_THROW_ON_ERROR));

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame([], $report['exclusions']['slop']);
        self::assertSame([], $report['slop_policy']['path_filters']);
        self::assertSame([], $report['slop_policy']['rule_ids']);
        self::assertNull($report['slop_policy']['override_count']);
        self::assertNull($report['slop_policy']['ignore_error_count']);
        self::assertCount(5, $report['warnings']);
        self::assertStringContainsString('ignores', $report['warnings'][0]);
        self::assertStringContainsString('pathFilters', $report['warnings'][1]);
        self::assertStringContainsString('rules', $report['warnings'][2]);
        self::assertStringContainsString('overrides', $report['warnings'][3]);
        self::assertStringContainsString('ignoreErrors', $report['warnings'][4]);
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop');
    }

    public function testListShapedSlopPolicyContainersAreNotSilentlyAccepted(): void
    {
        file_put_contents($this->root . '/slop-scan.config.json', json_encode([
            'scan' => ['unexpected-array-entry'],
            'overrides' => [['unexpected-array-entry']],
            'ignoreErrors' => [['unexpected-array-entry']],
        ], JSON_THROW_ON_ERROR));

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame([], $report['slop_policy']['path_filters']);
        self::assertNull($report['slop_policy']['override_count']);
        self::assertNull($report['slop_policy']['ignore_error_count']);
        self::assertCount(3, $report['warnings']);
        self::assertStringContainsString('scan.pathFilters', $report['warnings'][0]);
        self::assertStringContainsString('overrides', $report['warnings'][1]);
        self::assertStringContainsString('ignoreErrors', $report['warnings'][2]);
    }

    public function testEmptyJsonPolicyArraysCannotMasqueradeAsObjects(): void
    {
        $config = '{"ignores":{},"scan":[],"rules":[],"overrides":[[]],"ignoreErrors":[[]]}';
        file_put_contents($this->root . '/slop-scan.config.json', $config);

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame([], $report['exclusions']['slop']);
        self::assertSame([], $report['slop_policy']['path_filters']);
        self::assertSame([], $report['slop_policy']['rule_ids']);
        self::assertNull($report['slop_policy']['override_count']);
        self::assertNull($report['slop_policy']['ignore_error_count']);
        self::assertCount(5, $report['warnings']);
        self::assertStringContainsString('ignores', $report['warnings'][0]);
        self::assertStringContainsString('scan.pathFilters', $report['warnings'][1]);
        self::assertStringContainsString('rules', $report['warnings'][2]);
        self::assertStringContainsString('overrides', $report['warnings'][3]);
        self::assertStringContainsString('ignoreErrors', $report['warnings'][4]);
        self::assertSame($config, file_get_contents($this->root . '/slop-scan.config.json'));
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop');
    }

    public function testNestedJsonPolicyShapeViolationsProduceWarnings(): void
    {
        $config = '{"ignores":["**/vendor/**"],"scan":{"pathFilters":{}},"rules":{"php.magic-numbers":[]},"overrides":[],"ignoreErrors":[]}';
        file_put_contents($this->root . '/slop-scan.config.json', $config);

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame(['**/vendor/**'], $report['exclusions']['slop']);
        self::assertSame([], $report['slop_policy']['path_filters']);
        self::assertSame([], $report['slop_policy']['rule_ids']);
        self::assertSame(0, $report['slop_policy']['override_count']);
        self::assertSame(0, $report['slop_policy']['ignore_error_count']);
        self::assertCount(2, $report['warnings']);
        self::assertStringContainsString('pathFilters', $report['warnings'][0]);
        self::assertStringContainsString('rules', $report['warnings'][1]);
        self::assertSame($config, file_get_contents($this->root . '/slop-scan.config.json'));
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop');
    }

    public function testExplicitNullSlopFieldsWarnInsteadOfMasqueradingAsAbsent(): void
    {
        $config = '{"ignores":null,"scan":null,"rules":null,"overrides":null,"ignoreErrors":null}';
        file_put_contents($this->root . '/slop-scan.config.json', $config);

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame([], $report['exclusions']['slop']);
        self::assertSame([], $report['slop_policy']['path_filters']);
        self::assertSame([], $report['slop_policy']['rule_ids']);
        self::assertNull($report['slop_policy']['override_count']);
        self::assertNull($report['slop_policy']['ignore_error_count']);
        self::assertCount(5, $report['warnings']);
        self::assertStringContainsString('ignores', $report['warnings'][0]);
        self::assertStringContainsString('pathFilters', $report['warnings'][1]);
        self::assertStringContainsString('rules', $report['warnings'][2]);
        self::assertStringContainsString('overrides', $report['warnings'][3]);
        self::assertStringContainsString('ignoreErrors', $report['warnings'][4]);
        self::assertSame($config, file_get_contents($this->root . '/slop-scan.config.json'));
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop');
    }

    public function testExplicitNullPathFiltersWarnWithoutInferringScanScope(): void
    {
        file_put_contents($this->root . '/slop-scan.config.json', '{"scan":{"pathFilters":null}}');

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame([], $report['slop_policy']['path_filters']);
        self::assertCount(1, $report['warnings']);
        self::assertStringContainsString('scan.pathFilters', $report['warnings'][0]);
    }

    public function testEmptyJsonPolicyObjectsRemainValidWhenTheirTypesAreCorrect(): void
    {
        $config = '{"ignores":[],"scan":{},"rules":{},"overrides":[],"ignoreErrors":[]}';
        file_put_contents($this->root . '/slop-scan.config.json', $config);

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame([], $report['exclusions']['slop']);
        self::assertSame([], $report['slop_policy']['path_filters']);
        self::assertSame([], $report['slop_policy']['rule_ids']);
        self::assertSame(0, $report['slop_policy']['override_count']);
        self::assertSame(0, $report['slop_policy']['ignore_error_count']);
        self::assertSame([], $report['warnings']);
        self::assertSame($config, file_get_contents($this->root . '/slop-scan.config.json'));
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop');
    }

    public function testComposerPsr4ScopeIsFallbackWhenPhpstanScopeCannotBeReadStatically(): void
    {
        mkdir($this->root . '/app', 0o775, true);
        mkdir($this->root . '/lib', 0o775, true);
        file_put_contents($this->root . '/phpstan.neon', "includes:\n  - other.neon\nparameters:\n  paths: %dynamicPath%\n");
        file_put_contents($this->root . '/composer.json', json_encode([
            'autoload' => ['psr-4' => ['Acme\\' => ['./app/', 'lib/'], 'Outside\\' => '../outside']],
        ], JSON_THROW_ON_ERROR));

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame(['app', 'lib'], $report['map']['paths']);
        self::assertSame('composer.json', $report['map']['source']);
        self::assertSame('phpstan.neon', $report['sources']['phpstan']);
    }

    public function testDevOnlyComposerScopeIsProposedWithoutRunningProjectFiles(): void
    {
        mkdir($this->root . '/spec', 0o775, true);
        file_put_contents($this->root . '/composer.json', json_encode([
            'autoload-dev' => ['psr-4' => ['Spec\\' => 'spec/']],
            'scripts' => ['test' => '@php -r "file_put_contents(\'EXECUTED\', \'bad\');"'],
        ], JSON_THROW_ON_ERROR));
        file_put_contents(
            $this->root . '/.php-cs-fixer.dist.php',
            '<?php file_put_contents(__DIR__ . "/EXECUTED", "bad"); return [];',
        );

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame(['spec'], $report['map']['paths']);
        self::assertSame('composer.json:autoload-dev', $report['map']['source']);
        self::assertSame('vendor/bin/agent-loop map build --paths=spec', $report['map']['command']);
        self::assertSame(['test'], $report['quality']['composer_scripts']);
        self::assertSame('.php-cs-fixer.dist.php', $report['sources']['php_cs_fixer']);
        self::assertFileDoesNotExist($this->root . '/EXECUTED');
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop');
    }

    public function testProductionComposerScopeTakesPrecedenceOverDevelopmentScope(): void
    {
        mkdir($this->root . '/lib', 0o775, true);
        mkdir($this->root . '/spec', 0o775, true);
        file_put_contents($this->root . '/composer.json', json_encode([
            'autoload' => ['psr-4' => ['App\\' => 'lib/']],
            'autoload-dev' => ['psr-4' => ['Spec\\' => 'spec/']],
        ], JSON_THROW_ON_ERROR));

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame(['lib'], $report['map']['paths']);
        self::assertSame('composer.json', $report['map']['source']);
    }

    public function testUnsafeDevOnlyComposerScopeDoesNotEscapeRepository(): void
    {
        file_put_contents($this->root . '/composer.json', json_encode([
            'autoload-dev' => ['psr-4' => ['Spec\\' => '../external']],
        ], JSON_THROW_ON_ERROR));

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame([], $report['map']['paths']);
        self::assertNull($report['map']['source']);
        self::assertNull($report['map']['command']);
    }

    public function testLiteralRootScopeAndNestedExcludePathsStaySeparate(): void
    {
        file_put_contents($this->root . '/phpstan.neon', "parameters:\n  paths:\n    - .\n  excludePaths:\n    analyse:\n      - tests/fixtures/*\n");

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame(['.'], $report['map']['paths']);
        self::assertSame('vendor/bin/agent-loop map build --paths=.', $report['map']['command']);
        self::assertSame(['tests/fixtures/*'], $report['exclusions']['phpstan']);
        self::assertSame([], $report['exclusions']['slop']);
    }

    public function testNestedPhpstanPathsNeverBecomeAnImplicitMapScope(): void
    {
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/app', 0o775, true);
        file_put_contents($this->root . '/phpstan.neon', "parameters:\n  paths:\n    unexpected:\n      - src\n");
        file_put_contents($this->root . '/composer.json', '{"autoload":{"psr-4":{"App\\\\":"app/"}}}');

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame(['app'], $report['map']['paths']);
        self::assertSame('composer.json', $report['map']['source']);
        self::assertSame('vendor/bin/agent-loop map build --paths=app', $report['map']['command']);
    }

    public function testNestedUnrelatedPhpstanPathKeyCannotOverrideDirectPaths(): void
    {
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/app', 0o775, true);
        file_put_contents(
            $this->root . '/phpstan.neon',
            "parameters:\n  customSettings:\n    paths:\n      - src\n  paths:\n    - app\n",
        );

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame(['app'], $report['map']['paths']);
        self::assertSame('phpstan.neon', $report['map']['source']);
        self::assertSame('vendor/bin/agent-loop map build --paths=app', $report['map']['command']);
    }

    public function testNestedUnrelatedPhpstanPathKeyCannotBecomeMapScope(): void
    {
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/app', 0o775, true);
        file_put_contents(
            $this->root . '/phpstan.neon',
            "parameters:\n  customSettings:\n    paths:\n      - src\n",
        );
        file_put_contents(
            $this->root . '/composer.json',
            json_encode(['autoload' => ['psr-4' => ['App\\' => 'app/']]], JSON_THROW_ON_ERROR),
        );

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame(['app'], $report['map']['paths']);
        self::assertSame('composer.json', $report['map']['source']);
        self::assertSame('vendor/bin/agent-loop map build --paths=app', $report['map']['command']);
    }

    public function testNestedPhpstanExcludePathsCannotOverrideDirectExclusions(): void
    {
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents(
            $this->root . '/phpstan.neon',
            "parameters:\n  customSettings:\n    excludePaths:\n      - hidden/*\n  paths:\n    - src\n  excludePaths:\n    - tests/fixtures/*\n",
        );

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame(['src'], $report['map']['paths']);
        self::assertSame(['tests/fixtures/*'], $report['exclusions']['phpstan']);
        self::assertSame([], $report['exclusions']['slop']);
    }

    public function testMixedPhpstanListAndNestedMappingIsNotPartiallyAccepted(): void
    {
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/tests', 0o775, true);
        file_put_contents($this->root . '/phpstan.neon', "parameters:\n  paths:\n    - src\n    unexpected:\n      - tests\n");

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame(['src', 'tests'], $report['map']['paths']);
        self::assertSame('directory-presence', $report['map']['source']);
    }

    public function testOutOfRootPhpstanSymlinkFailsClosed(): void
    {
        $outside = tempnam(sys_get_temp_dir(), 'init-neon-');
        self::assertIsString($outside);
        file_put_contents($outside, "parameters:\n  paths:\n    - .\n");
        self::assertTrue(symlink($outside, $this->root . '/phpstan.neon'));
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Symlinked project config');
            (new InitRecommendCommand($this->root))->inspect();
        } finally {
            unlink($outside);
        }
    }

    public function testSymlinkedConfigParentCannotEscapeTheProject(): void
    {
        $outside = sys_get_temp_dir() . '/init-outside-' . bin2hex(random_bytes(6));
        mkdir($outside, 0o775, true);
        file_put_contents($outside . '/init.json', '{"version":1,"prompting":{"language":"de"}}');
        self::assertTrue(symlink($outside, $this->root . '/.agent-loop'));
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('repository file');
            (new InitRecommendCommand($this->root))->inspect();
        } finally {
            unlink($this->root . '/.agent-loop');
            unlink($outside . '/init.json');
            rmdir($outside);
        }
    }

    public function testOversizedAgentLoopConfigFailsBeforeLoaderReadsIt(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', str_repeat(' ', 1048577));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('too large');
        (new InitRecommendCommand($this->root))->inspect();
    }

    public function testAbsolutePhpstanScopeIsNeverReinterpretedAsRelative(): void
    {
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/phpstan.neon', "parameters:\n  paths:\n    - /src\n");

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame(['src'], $report['map']['paths']);
        self::assertSame('directory-presence', $report['map']['source']);
    }

    public function testAbsoluteComposerScopeIsNeverReinterpretedAsRelative(): void
    {
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/composer.json', '{"autoload":{"psr-4":{"App\\\\":"/src"}}}');

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame(['src'], $report['map']['paths']);
        self::assertSame('directory-presence', $report['map']['source']);
    }

    public function testRealPhpstanWorkingDirectoryPlaceholderKeepsSourceProvenance(): void
    {
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents(
            $this->root . '/phpstan.neon',
            "parameters:\n    level: 8\n    paths:\n        - %currentWorkingDirectory%/src/\n",
        );

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame(['src'], $report['map']['paths']);
        self::assertSame('phpstan.neon', $report['map']['source']);
        self::assertSame('vendor/bin/agent-loop map build --paths=src', $report['map']['command']);
        self::assertSame([], $report['warnings']);
    }

    public function testWorkingDirectoryPlaceholderCannotTraverseOutsideProject(): void
    {
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents(
            $this->root . '/phpstan.neon',
            "parameters:\n  paths:\n    - %currentWorkingDirectory%/../outside\n",
        );

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame(['src'], $report['map']['paths']);
        self::assertSame('directory-presence', $report['map']['source']);
    }

    public function testQuotedFourSpacePhpstanScopeAndNestedExcludesAreReadWithoutExecution(): void
    {
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/tests', 0o775, true);
        file_put_contents($this->root . '/phpstan.neon', <<<'NEON'
parameters:
    paths:
        - "src"
        - 'tests'
    excludePaths:
      analyse:
        - "tests/fixtures/*"
NEON);

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame(['src', 'tests'], $report['map']['paths']);
        self::assertSame('phpstan.neon', $report['map']['source']);
        self::assertSame(['tests/fixtures/*'], $report['exclusions']['phpstan']);
        self::assertSame([], $report['warnings']);
    }

    public function testTabIndentedPhpstanListsEmitWarningsInsteadOfSilentlyFallingBack(): void
    {
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents(
            $this->root . '/phpstan.neon',
            "parameters:\n\tpaths:\n\t\t- src\n\texcludePaths:\n\t\t- tests/fixtures/*\n",
        );

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame(['src'], $report['map']['paths']);
        self::assertSame('directory-presence', $report['map']['source']);
        self::assertSame([], $report['exclusions']['phpstan']);
        self::assertCount(2, $report['warnings']);
        self::assertStringContainsString('parameters.paths', $report['warnings'][0]);
        self::assertStringContainsString('parameters.excludePaths', $report['warnings'][1]);
    }

    public function testUnsupportedPhpstanEntriesEmitWarningsInsteadOfSilentExclusions(): void
    {
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/phpstan.neon', "parameters:\n  paths: %dynamicPaths%\n  excludePaths:\n    - %dynamicExclude%\n");

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame(['src'], $report['map']['paths']);
        self::assertSame('directory-presence', $report['map']['source']);
        self::assertSame([], $report['exclusions']['phpstan']);
        self::assertCount(2, $report['warnings']);
        self::assertStringContainsString('parameters.paths', $report['warnings'][0]);
        self::assertStringContainsString('parameters.excludePaths', $report['warnings'][1]);
    }

    public function testMalformedSlopConfigurationFailsClosed(): void
    {
        file_put_contents($this->root . '/slop-scan.config.json', '{ broken');

        $this->expectException(\JsonException::class);
        (new InitRecommendCommand($this->root))->inspect();
    }

    public function testLargeConfigFailsClosedWithoutExecutingIt(): void
    {
        file_put_contents($this->root . '/phpstan.neon', str_repeat(' ', 1048577));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('too large');
        (new InitRecommendCommand($this->root))->inspect();
    }

    public function testUnknownArgumentsDoNotCreateSetupFiles(): void
    {
        self::assertSame(1, (new InitRecommendCommand($this->root))->run(['--apply']));
        self::assertFileDoesNotExist($this->root . '/.agent-loop/init.json');
    }

    public function testNodeProjectGetsTypeScriptMapLanguageAndPackageScriptsAsEvidence(): void
    {
        mkdir($this->root . '/src/recognition', 0o775, true);
        mkdir($this->root . '/test', 0o775, true);
        mkdir($this->root . '/node_modules/typescript', 0o775, true);
        mkdir($this->root . '/dist', 0o775, true);
        file_put_contents($this->root . '/src/recognition/matcher.ts', "export const A = 1;\n");
        file_put_contents($this->root . '/test/matcher.test.mjs', "import test from 'node:test';\n");
        file_put_contents($this->root . '/dist/matcher.js', "export const A = 1;\n");
        file_put_contents($this->root . '/tsconfig.json', "{ /* JSONC is never parsed */ }\n");
        // Workflow tooling only: a composer.json without any PHP scope.
        file_put_contents($this->root . '/composer.json', '{"require-dev": {"voku/agent-loop": "*"}}');
        file_put_contents($this->root . '/package.json', json_encode(['scripts' => [
            'typecheck' => 'tsc --noEmit',
            'build' => 'tsc',
            'test' => 'node --test test/*.test.mjs',
            'test:unit' => 'node --test',
            'lint' => 'eslint .',
            'verify' => 'npm run typecheck && npm test',
            'smoke:offline' => 'node scripts/offline-smoke.mjs',
            'postinstall' => 'node scripts/setup.mjs',
            'deploy' => '',
        ]], JSON_THROW_ON_ERROR));
        $before = $this->treeSnapshot();

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame('package.json', $report['sources']['package_json'] ?? null);
        self::assertSame('tsconfig.json', $report['sources']['tsconfig'] ?? null);
        self::assertSame(['typescript'], $report['map']['languages'] ?? null);
        self::assertSame('tsconfig.json', $report['map']['languages_source'] ?? null);
        self::assertSame(['src', 'test'], $report['map']['paths']);
        self::assertSame(['src', 'test'], $report['map']['typescript_paths'] ?? null);
        self::assertSame('directory-presence', $report['map']['typescript_paths_source'] ?? null);
        self::assertSame('directory-presence', $report['map']['source']);
        self::assertSame(['map' => ['paths' => ['src', 'test'], 'languages' => ['typescript']]], $report['map']['init_config'] ?? null);
        self::assertSame(['php'], $report['map']['current_languages'] ?? null);
        self::assertSame('vendor/bin/agent-loop map build --paths=src,test --languages=typescript', $report['map']['command']);
        self::assertContains($report['map']['command'], $report['next_actions']);
        self::assertSame('package.json', $report['quality']['package_source'] ?? null);
        self::assertSame(
            ['build', 'lint', 'test', 'test:unit', 'typecheck', 'verify'],
            $report['quality']['package_scripts'] ?? null,
            'only validation-shaped, non-empty script declarations are reported',
        );
        self::assertSame([], $report['quality']['composer_scripts']);
        self::assertStringContainsString('map.languages', implode("\n", $report['questions']));
        self::assertSame($before, $this->treeSnapshot(), 'discovery must stay read-only');

        $plan = (new \voku\AgentLoop\Init\InitPlanCommand($this->root))->inspect();
        $packageProposals = array_values(array_filter(
            $plan['proposals'],
            static fn (array $proposal): bool => $proposal['kind'] === 'package_script',
        ));
        self::assertSame(
            ['package.script.build', 'package.script.lint', 'package.script.test', 'package.script.test:unit', 'package.script.typecheck', 'package.script.verify'],
            array_column($packageProposals, 'id'),
        );
        self::assertSame(['not_authorized'], array_values(array_unique(array_column($packageProposals, 'execution'))));
    }

    public function testMixedPhpAndTypeScriptProjectKeepsThePhpScopeAndAddsTypeScriptDirectories(): void
    {
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/app', 0o775, true);
        file_put_contents($this->root . '/src/Greeter.php', "<?php\n");
        file_put_contents($this->root . '/app/main.ts', "export const A = 1;\n");
        file_put_contents($this->root . '/composer.json', '{"autoload": {"psr-4": {"App\\\\": "src/"}}}');
        file_put_contents($this->root . '/package.json', '{"scripts": {"test": "node --test"}}');

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame(['php', 'typescript'], $report['map']['languages'] ?? null);
        self::assertSame('directory-presence', $report['map']['languages_source'] ?? null, 'no tsconfig.json: the .ts files are the evidence');
        self::assertSame(['src', 'app'], $report['map']['paths']);
        self::assertSame('composer.json', $report['map']['source'], 'the PHP scope keeps its own provenance');
        self::assertSame(['app'], $report['map']['typescript_paths'] ?? null);
        self::assertSame('vendor/bin/agent-loop map build --paths=src,app --languages=php,typescript', $report['map']['command']);
    }

    public function testLaravelFrontendIsProposedWhereATsconfigSaysThatItIsTypeScript(): void
    {
        mkdir($this->root . '/app', 0o775, true);
        mkdir($this->root . '/resources/js/pages', 0o775, true);
        file_put_contents($this->root . '/app/User.php', "<?php\n");
        file_put_contents($this->root . '/resources/js/app.js', "import './bootstrap';\n");
        file_put_contents($this->root . '/phpstan.neon', "parameters:\n    paths:\n        - app\n");
        file_put_contents($this->root . '/package.json', '{"scripts": {"build": "vite build"}}');

        $skeleton = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame(['app'], $skeleton['map']['paths']);
        self::assertArrayNotHasKey('languages', $skeleton['map'], 'the few lines of the skeleton come without the typescript package');

        file_put_contents($this->root . '/resources/js/pages/Open.tsx', "export const A = 1;\n");
        file_put_contents($this->root . '/tsconfig.json', '{"include": ["resources/js/**/*.tsx"]}');

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame(['php', 'typescript'], $report['map']['languages'] ?? null);
        self::assertSame(['app', 'resources/js'], $report['map']['paths']);
        self::assertSame('phpstan.neon', $report['map']['source'], 'the PHP scope keeps its own provenance');
        self::assertSame(['resources/js'], $report['map']['typescript_paths'] ?? null);

        rename($this->root . '/resources', $this->root . '/elsewhere');
        symlink($this->root . '/elsewhere', $this->root . '/resources');

        self::assertSame(['app'], (new InitRecommendCommand($this->root))->inspect()['map']['paths'], 'the scan follows no symlink');
    }

    public function testTheFoldersThatTsconfigIncludesAreProposed(): void
    {
        foreach (['src', 'web/pages', 'resources/js', 'docs', 'real', 'dist'] as $directory) {
            mkdir($this->root . '/' . $directory, 0o775, true);
        }
        file_put_contents($this->root . '/src/Rate.php', "<?php\n");
        file_put_contents($this->root . '/web/pages/rate.ts', "export const A = 1;\n");
        file_put_contents($this->root . '/resources/js/app.ts', "export const A = 1;\n");
        file_put_contents($this->root . '/real/a.ts', "export const A = 1;\n");
        file_put_contents($this->root . '/dist/a.ts', "export const A = 1;\n");
        file_put_contents($this->root . '/docs/readme.md', "No code.\n");
        symlink($this->root . '/real', $this->root . '/linked');
        file_put_contents($this->root . '/phpstan.neon', "parameters:\n    paths:\n        - src\n");
        file_put_contents($this->root . '/package.json', '{"scripts": {"test": "tsc --noEmit"}}');
        file_put_contents($this->root . '/tsconfig.json', "{}\n");

        self::assertSame(['resources/js'], (new InitRecommendCommand($this->root))->inspect()['map']['typescript_paths'] ?? null);

        file_put_contents($this->root . '/tsconfig.json', <<<'JSON'
            {
                // A comment is allowed here.
                "compilerOptions": { "strict": true, },
                "include": ["./web/**/*", "web", "web/pages/*.ts", "resources/js/app.ts", "**/*.d.ts", "docs", "gone", "../outside", "linked", "dist", "a b"],
            }
            JSON);

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame(['resources/js', 'web'], $report['map']['typescript_paths'] ?? null, 'only folders of the project that hold such files, each once');
        self::assertSame(['src', 'resources/js', 'web'], $report['map']['paths']);
        self::assertSame(['php', 'typescript'], $report['map']['languages'] ?? null);

        // A part of a project with its own package.json keeps its folders, and none stands there twice.
        mkdir($this->root . '/shop/src', 0o775, true);
        mkdir($this->root . '/shop/tools');
        file_put_contents($this->root . '/shop/src/a.ts', "export const A = 1;\n");
        file_put_contents($this->root . '/shop/tools/a.ts', "export const A = 1;\n");
        file_put_contents($this->root . '/shop/package.json', '{}');
        file_put_contents($this->root . '/tsconfig.json', '{"include": ["shop/src", "shop/tools"]}');

        self::assertSame(['resources/js', 'shop/src', 'shop/tools'], (new InitRecommendCommand($this->root))->inspect()['map']['typescript_paths'] ?? null);
    }

    public function testPackageJsonWithoutTypeScriptEvidenceLeavesTheMapProposalAlone(): void
    {
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Greeter.php', "<?php\n");
        file_put_contents($this->root . '/package.json', '{"scripts": {"build": "webpack"}}');

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertArrayNotHasKey('languages', $report['map']);
        self::assertSame(['map' => ['paths' => ['src']]], $report['map']['init_config'] ?? null);
        self::assertSame('vendor/bin/agent-loop map build --paths=src', $report['map']['command']);
        self::assertSame(['build'], $report['quality']['package_scripts'] ?? null);
    }

    public function testProjectWithoutPackageJsonReportsNoNodeKeys(): void
    {
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/matcher.ts', "export const A = 1;\n");
        file_put_contents($this->root . '/tsconfig.json', "{}\n");

        $report = (new InitRecommendCommand($this->root))->inspect();

        self::assertSame(['phpstan', 'php_cs_fixer', 'composer', 'slop', 'agent_loop'], array_keys($report['sources']));
        self::assertSame([
            'paths',
            'source',
            'command',
            'requires_confirmation',
            'current_paths',
            'current_paths_source',
            'init_config',
        ], array_keys($report['map']));
        self::assertSame(['source', 'composer_scripts', 'requires_confirmation', 'note', 'project_checks'], array_keys($report['quality']));
        self::assertSame('vendor/bin/agent-loop map build --paths=src', $report['map']['command']);
    }

    /** @return array<string, string> */
    private function treeSnapshot(): array
    {
        $snapshot = [];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($iterator as $item) {
            $snapshot[$item->getPathname()] = $item->isDir() ? 'dir' : (string) hash_file('sha256', $item->getPathname());
        }
        ksort($snapshot);

        return $snapshot;
    }
}
