<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Ci;

use PHPUnit\Framework\TestCase;

/**
 * Composer passes everything after `@putenv ` to a single `putenv()` call, so a line like
 * `@putenv A=1 B=2` sets `A` to `1 B=2` and never sets `B`, and `@putenv A=1 && phpunit` sets
 * `A` to `1 && phpunit`. Neither fails; the second variable or command is silently lost.
 *
 * The guard fails closed: a `@putenv` entry is one `NAME=value` (or a bare `NAME`) with no
 * whitespace, so every assignment and every following command is its own script entry.
 *
 * The class also pins the fully expanded `composer ci` step list while .agent-loop/init.json
 * declares `composer ci` Git-metadata-independent (validation.reuse.git_independent_commands,
 * Contract GH-1135-DECLARE). That declaration was reviewed against exactly this step list, so a
 * change to it must be re-reviewed for reads of HEAD, the index or the refs. See
 * testComposerCiStepListMatchesTheReviewedGitIndependenceDeclaration() for what the pin does
 * not catch.
 */
final class ComposerScriptsShapeTest extends TestCase
{
    private const PUTENV_PREFIX = '@putenv';

    private const SINGLE_ASSIGNMENT = '/^[A-Za-z_][A-Za-z0-9_]*(=\S*)?$/';

    private const GIT_INDEPENDENT_COMMAND = 'composer ci';

    /**
     * The `composer ci` closure GH-1135-DECLARE reviewed, as script name => entries in
     * depth-first order of first use.
     */
    private const REVIEWED_CI_STEPS = [
        'ci' => ['@ci:static', '@test'],
        'ci:static' => [
            '@composer validate --strict',
            '@cs',
            '@phpstan',
            '@test:project-phpstan-rules',
            '@context:validate',
            '@dogfood:discipline',
            '@review:slop:install',
            '@review:slop',
        ],
        'cs' => ['php-cs-fixer check --config=.php-cs-fixer.dist.php --diff --show-progress=none'],
        'phpstan' => ['phpstan analyse --configuration=phpstan.neon.dist --memory-limit=512M'],
        'test:project-phpstan-rules' => [
            'php tools/project-phpstan-rules.php',
            'phpunit --testsuite phpstan-rules --display-warnings --fail-on-warning',
        ],
        'context:validate' => ["itp-context-validate 'voku\\AgentLoop\\Context\\ArchitectureRules'"],
        'dogfood:discipline' => ['php tools/agent-discipline-dogfood.php'],
        'review:slop:install' => ['@composer install --working-dir=tools/slop-scan --no-interaction --no-progress'],
        'review:slop' => ['php tools/slop-scan/slop-scan.php scan . --config-file slop-scan.config.json --lint'],
        'test' => ['paratest --functional --processes=8 --display-warnings --fail-on-warning'],
    ];

    private const CI_STEPS_CHANGED = 'The expanded `composer ci` step list no longer matches the one reviewed for .agent-loop/init.json validation.reuse.git_independent_commands (Contract GH-1135-DECLARE). Re-review the changed step list for reads of HEAD, the index or the refs before updating REVIEWED_CI_STEPS, or remove "composer ci" from the declaration.';

    public function testPutenvIsAlwaysItsOwnScriptEntry(): void
    {
        $violations = $this->violations($this->composerScripts());

        self::assertSame([], $violations, implode("\n", $violations));
    }

    public function testTheScannerActuallySeesTheCurrentPutenvEntries(): void
    {
        self::assertContains(
            '@putenv AGENT_LOOP_VERIFY_RELEASE_PIN_SHAS=1',
            $this->putenvEntries($this->composerScripts()),
        );
    }

    public function testAPutenvSettingTwoVariablesIsReported(): void
    {
        self::assertSame(
            ['scripts.example[0]: "@putenv A=1 B=2" must set exactly one variable; split it into one @putenv entry per variable and keep commands in their own entries'],
            $this->violations(['example' => ['@putenv A=1 B=2', 'phpunit']]),
        );
    }

    public function testAPutenvChainedWithACommandIsReported(): void
    {
        self::assertCount(1, $this->violations(['example' => '@putenv A=1 && phpunit']));
    }

    public function testAPutenvWithoutAnAssignmentIsReported(): void
    {
        self::assertCount(1, $this->violations(['example' => ['@putenv']]));
        self::assertCount(1, $this->violations(['example' => ['@putenv  ']]));
    }

    public function testSingleAssignmentsAndUnsetsAreAccepted(): void
    {
        self::assertSame([], $this->violations([
            'example' => ['@putenv A=1', '@putenv B=', '@putenv C', 'phpunit'],
            'other' => '@putenv D=two',
            'unrelated' => 'php -r "putenv(\'A=1 B=2\');"',
        ]));
    }

    /**
     * Pins the expanded `composer ci` step list while .agent-loop/init.json (working tree) lists
     * `composer ci` in validation.reuse.git_independent_commands. When the declaration does not
     * list it, the test is skipped and asserts nothing about the step list.
     *
     * Limit: the pin covers the composer.json script entries only. It does not prove Git
     * independence and does not catch a Git read added inside a test or tool these steps run,
     * such as a new phpunit test or a change to a tool. The known Git reads the declaration
     * review accepted are tests/AgentLoopHistoricalEditReplayTest.php, the one existing reader of
     * the checkout's object store (it passes or skips), and Composer's root-version guessing in
     * `composer validate --strict` and `review:slop:install`, whose result is not used.
     */
    public function testComposerCiStepListMatchesTheReviewedGitIndependenceDeclaration(): void
    {
        if (!$this->declaresGitIndependent(\dirname(__DIR__, 2) . '/.agent-loop/init.json', self::GIT_INDEPENDENT_COMMAND)) {
            self::markTestSkipped('.agent-loop/init.json does not declare "composer ci" Git-metadata-independent, so its step list is not pinned.');
        }

        self::assertSame(self::REVIEWED_CI_STEPS, $this->expandedSteps($this->composerScripts(), 'ci'), self::CI_STEPS_CHANGED);
    }

    public function testExpansionFollowsNestedScriptReferencesAndKeepsComposerBuiltins(): void
    {
        self::assertSame(
            [
                'ci' => ['@composer validate', '@putenv A=1', '@outer --flag', '@php -v', '@missing'],
                'outer' => ['@inner', 'echo outer'],
                'inner' => ['echo inner'],
            ],
            $this->expandedSteps([
                'ci' => ['@composer validate', '@putenv A=1', '@outer --flag', '@php -v', '@missing'],
                'outer' => ['@inner', 'echo outer'],
                'inner' => 'echo inner',
                'unrelated' => 'echo unrelated',
            ], 'ci'),
        );
    }

    public function testAChangedNestedEntryChangesTheExpansion(): void
    {
        $scripts = ['ci' => ['@a:b'], 'a:b' => ['@c'], 'c' => 'echo c'];
        $changed = $scripts;
        $changed['c'] = 'git rev-parse HEAD';

        self::assertNotSame($this->expandedSteps($scripts, 'ci'), $this->expandedSteps($changed, 'ci'));
    }

    public function testExpansionVisitsEachScriptOnceAndEndsOnACycle(): void
    {
        self::assertSame(
            ['ci' => ['@a', '@b'], 'a' => ['@b'], 'b' => ['@a']],
            $this->expandedSteps(['ci' => ['@a', '@b'], 'a' => '@b', 'b' => '@a'], 'ci'),
        );
    }

    public function testOnlyADeclarationListingComposerCiEnablesThePin(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'agent-loop-ci-pin-');
        self::assertIsString($file);

        try {
            $cases = [
                '{"validation":{"reuse":{"git_independent_commands":["composer ci"]}}}' => true,
                '{"validation":{"reuse":{"git_independent_commands":["composer test"]}}}' => false,
                '{"validation":{"reuse":{"git_independent_commands":"composer ci"}}}' => false,
                '{"validation":{}}' => false,
                '{}' => false,
                'not json' => false,
            ];
            foreach ($cases as $json => $expected) {
                file_put_contents($file, $json);
                self::assertSame($expected, $this->declaresGitIndependent($file, self::GIT_INDEPENDENT_COMMAND), $json);
            }

            unlink($file);
            self::assertFalse($this->declaresGitIndependent($file, self::GIT_INDEPENDENT_COMMAND));
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    /**
     * @param array<string, mixed> $scripts
     *
     * @return list<string>
     */
    private function violations(array $scripts): array
    {
        $violations = [];
        foreach ($scripts as $name => $entries) {
            foreach (\is_array($entries) ? $entries : [$entries] as $index => $entry) {
                if (!\is_string($entry) || !$this->isPutenv($entry)) {
                    continue;
                }

                $assignment = substr($entry, \strlen(self::PUTENV_PREFIX) + 1);
                if (preg_match(self::SINGLE_ASSIGNMENT, $assignment) === 1) {
                    continue;
                }

                $violations[] = \sprintf(
                    'scripts.%s[%s]: "%s" must set exactly one variable; split it into one @putenv entry per variable and keep commands in their own entries',
                    $name,
                    $index,
                    $entry,
                );
            }
        }

        return $violations;
    }

    /**
     * @param array<string, mixed> $scripts
     *
     * @return list<string>
     */
    private function putenvEntries(array $scripts): array
    {
        $found = [];
        foreach ($scripts as $entries) {
            foreach (\is_array($entries) ? $entries : [$entries] as $entry) {
                if (\is_string($entry) && $this->isPutenv($entry)) {
                    $found[] = $entry;
                }
            }
        }

        return $found;
    }

    private function isPutenv(string $entry): bool
    {
        return $entry === self::PUTENV_PREFIX || str_starts_with($entry, self::PUTENV_PREFIX . ' ');
    }

    private function declaresGitIndependent(string $initFile, string $command): bool
    {
        $json = is_file($initFile) ? file_get_contents($initFile) : false;
        $init = \is_string($json) ? json_decode($json, true) : null;
        $commands = \is_array($init) ? ($init['validation']['reuse']['git_independent_commands'] ?? null) : null;

        return \is_array($commands) && array_is_list($commands) && \in_array($command, $commands, true);
    }

    /**
     * Expands $root through `@name` entries whose first word names a script in $scripts, so
     * Composer built-ins such as `@composer`, `@php` and `@putenv` stay leaves. Each script is
     * listed once, in depth-first order of first use.
     *
     * @param array<string, mixed> $scripts
     *
     * @return array<string, list<string>>
     */
    private function expandedSteps(array $scripts, string $root): array
    {
        $expanded = [];
        $pending = [$root];
        while ($pending !== []) {
            $name = array_shift($pending);
            if (\array_key_exists($name, $expanded) || !\array_key_exists($name, $scripts)) {
                continue;
            }

            $entries = [];
            $children = [];
            foreach (\is_array($scripts[$name]) ? $scripts[$name] : [$scripts[$name]] as $entry) {
                $entry = \is_string($entry) ? $entry : (string) json_encode($entry);
                $entries[] = $entry;
                if (str_starts_with($entry, '@')) {
                    $children[] = explode(' ', substr($entry, 1), 2)[0];
                }
            }

            $expanded[$name] = $entries;
            array_unshift($pending, ...$children);
        }

        return $expanded;
    }

    /**
     * @return array<string, mixed>
     */
    private function composerScripts(): array
    {
        $composer = json_decode(
            (string) file_get_contents(\dirname(__DIR__, 2) . '/composer.json'),
            true,
            512,
            \JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($composer);
        self::assertIsArray($composer['scripts'] ?? null);

        /** @var array<string, mixed> $scripts */
        $scripts = $composer['scripts'];

        return $scripts;
    }
}
