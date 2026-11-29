<?php

declare(strict_types=1);

namespace voku\AgentLoop\Dogfood;

/**
 * Asserts that every project PHPStan rule still rejects its own fixture.
 *
 * The fixtures are deliberately broken code, so the expected result is exit 1
 * with a specific diagnostic per rule. A rule that silently stops firing looks
 * exactly like a rule with nothing to report, which is why the expected
 * messages are counted rather than merely searched for.
 *
 * Runs out of process because `PHPStan\Testing\RuleTestCase` cannot share a
 * process with the Composer-based PHPStan discovery agent-map performs in the
 * ordinary PHPUnit run.
 */
final readonly class ProjectRuleFixtureCheck
{
    /** @var non-empty-array<non-empty-string, positive-int> */
    public const array EXPECTED_DIAGNOSTIC_COUNTS = [
        'Workflow orchestration must not instantiate focused-package CLI voku\AgentSession\Cli.' => 1,
        'Workflow commands must not accept --learning-root.' => 1,
        // Deliberately truncated before the retired path itself: spelling it here
        // would make this list trip the very rule it asserts.
        'Production code must not name retired state root' => 1,
        'proc_open must receive an argv array, not shell-shaped command text.' => 1,
        'Child PHP commands must place -n immediately after PHP_BINARY' => 1,
        'ProjectLayout::learningRoot() result is discarded.' => 1,
        'PHPDoc contract tags must be on separate lines' => 1,
        'Production code must not build Recall-owned artifact path' => 1,
    ];

    private const string GIT_SHAPE_MESSAGE = 'Do not infer Git repository state from is_dir(.git)';
    private const string GIT_SHAPE_DIRECT_FIXTURE = 'tests/PHPStan/data/git-directory-shape.php';
    private const string GIT_SHAPE_ALIAS_FIXTURE = 'tests/PHPStan/data/git-directory-shape-alias.php';
    private const string GIT_SHAPE_NEGATIVE_FIXTURE = 'tests/PHPStan/data/git-directory-shape-alias-negative.php';

    public function __construct(private ProcessRunner $runner)
    {
    }

    /** @return array{passed: bool, output: string, problems: list<string>} */
    public function run(): array
    {
        $result = $this->analyse([]);
        $output = $result['stdout'] . $result['stderr'];
        $negative = $this->analyse([self::GIT_SHAPE_NEGATIVE_FIXTURE]);
        $negativeOutput = $negative['stdout'] . $negative['stderr'];
        $problems = [
            ...$this->problems($result['exit_code'], $output),
            ...$this->negativeFixtureProblems($negative['exit_code'], $negativeOutput),
        ];

        return [
            'passed' => $problems === [],
            'output' => $output . $negativeOutput,
            'problems' => $problems,
        ];
    }

    /**
     * @param list<string> $paths
     *
     * @return array{exit_code: int, stdout: string, stderr: string}
     */
    private function analyse(array $paths): array
    {
        $result = $this->runner->run([
            $this->runner->vendorBinary('phpstan'),
            'analyse',
            '--configuration=phpstan/project-rule-test.neon',
            '--no-progress',
            '--error-format=raw',
            ...$paths,
        ]);

        return ['exit_code' => $result['exit_code'], 'stdout' => $result['stdout'], 'stderr' => $result['stderr']];
    }

    /**
     * Analyses the negative control on its own under the fixture configuration,
     * so an excluded or deleted fixture fails instead of passing as silent.
     *
     * @return list<string>
     */
    private function negativeFixtureProblems(int $exitCode, string $output): array
    {
        // Decide "missing" from the filesystem, not from output text: ordinary diagnostics
        // such as "Offset ... does not exist" must not be reported as a missing fixture.
        if (!is_file(dirname(__DIR__, 2) . '/' . self::GIT_SHAPE_NEGATIVE_FIXTURE)) {
            return ['Git directory shape negative-control fixture is missing: ' . self::GIT_SHAPE_NEGATIVE_FIXTURE];
        }
        if (str_contains($output, 'No files found to analyse')) {
            return ['Git directory shape negative-control fixture is excluded from analysis by phpstan/project-rule-test.neon: ' . self::GIT_SHAPE_NEGATIVE_FIXTURE];
        }
        if ($exitCode !== 0) {
            return [sprintf('Expected the Git directory shape negative-control analysis to pass with exit 0, got %d: %s', $exitCode, self::GIT_SHAPE_NEGATIVE_FIXTURE)];
        }

        return [];
    }

    /** @return list<string> */
    private function problems(int $exitCode, string $output): array
    {
        $problems = [];
        if ($exitCode !== 1) {
            $problems[] = sprintf('Expected the fixture analysis to fail with exit 1, got %d.', $exitCode);
        }
        foreach (self::EXPECTED_DIAGNOSTIC_COUNTS as $expected => $expectedCount) {
            $actualCount = substr_count($output, $expected);
            if ($actualCount !== $expectedCount) {
                $problems[] = sprintf(
                    'Expected project PHPStan error %d time(s), got %d: %s',
                    $expectedCount,
                    $actualCount,
                    $expected,
                );
            }
        }

        return [...$problems, ...$this->gitShapeProblems($output)];
    }

    /**
     * The Git shape fixtures are asserted per line: every `// MUST_DETECT`
     * line of the alias fixture reports exactly once, no other line of it
     * reports, and the negative control is silent in the full run.
     *
     * @return list<string>
     */
    private function gitShapeProblems(string $output): array
    {
        $reported = [];
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (preg_match('/^(.+?\.php):(\d+):(.*)$/', $line, $match) !== 1) {
                continue;
            }
            $path = str_replace('\\', '/', $match[1]);
            $reported[$path][] = ['line' => (int) $match[2], 'message' => $match[3]];
        }

        $root = dirname(__DIR__, 2);
        $problems = [];
        $direct = $this->gitShapeLines($reported, self::GIT_SHAPE_DIRECT_FIXTURE);
        if (count($direct) !== 1) {
            $problems[] = sprintf('Expected 1 Git directory shape diagnostic in %s, got %d.', self::GIT_SHAPE_DIRECT_FIXTURE, count($direct));
        }

        $aliasFixture = $root . '/' . self::GIT_SHAPE_ALIAS_FIXTURE;
        $source = is_file($aliasFixture) ? file($aliasFixture) : false;
        if ($source === false) {
            $problems[] = 'Missing Git directory shape fixture: ' . self::GIT_SHAPE_ALIAS_FIXTURE;
        } else {
            $expected = [];
            foreach ($source as $offset => $sourceLine) {
                if (str_contains($sourceLine, '// MUST_DETECT')) {
                    $expected[] = $offset + 1;
                }
            }
            if ($expected === []) {
                $problems[] = 'Git directory shape fixture declares no MUST_DETECT lines: ' . self::GIT_SHAPE_ALIAS_FIXTURE;
            }
            $actual = array_count_values($this->gitShapeLines($reported, self::GIT_SHAPE_ALIAS_FIXTURE));
            foreach ($expected as $line) {
                if (($actual[$line] ?? 0) !== 1) {
                    $problems[] = sprintf('Expected 1 Git directory shape diagnostic at %s:%d, got %d.', self::GIT_SHAPE_ALIAS_FIXTURE, $line, $actual[$line] ?? 0);
                }
            }
            foreach (array_diff(array_keys($actual), $expected) as $line) {
                $problems[] = sprintf('Unexpected Git directory shape diagnostic at unmarked line %s:%d.', self::GIT_SHAPE_ALIAS_FIXTURE, $line);
            }
        }

        if ($this->reportsFor($reported, self::GIT_SHAPE_NEGATIVE_FIXTURE) !== []) {
            $problems[] = 'Git directory shape negative-control fixture must have no diagnostics.';
        }

        return $problems;
    }

    /**
     * @param array<string, list<array{line: int, message: string}>> $reported
     *
     * @return list<int>
     */
    private function gitShapeLines(array $reported, string $fixture): array
    {
        $lines = [];
        foreach ($this->reportsFor($reported, $fixture) as $report) {
            if (str_contains($report['message'], self::GIT_SHAPE_MESSAGE)) {
                $lines[] = $report['line'];
            }
        }

        return $lines;
    }

    /**
     * @param array<string, list<array{line: int, message: string}>> $reported
     *
     * @return list<array{line: int, message: string}>
     */
    private function reportsFor(array $reported, string $fixture): array
    {
        $reports = [];
        foreach ($reported as $path => $pathReports) {
            if ($path === $fixture || str_ends_with($path, '/' . $fixture)) {
                $reports = [...$reports, ...$pathReports];
            }
        }

        return $reports;
    }
}
