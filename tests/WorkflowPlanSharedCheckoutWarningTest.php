<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;

/**
 * `workflow plan` says before approval when pre-review validation will run on an exported copy of tracked files,
 * because the shared checkout already differs from the base outside the Contract scope.
 */
final class WorkflowPlanSharedCheckoutWarningTest extends TestCase
{
    private const string WARNING = 'outside the Contract scope, so pre-review validation will run on an exported copy';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-shared-checkout-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Cart.php', "<?php\n");
        file_put_contents($this->root . '/.gitignore', "/vendor/\n");
        $this->git('init', '-q');
        $this->git('add', '-A');
        $this->git('-c', 'user.name=Dev', '-c', 'user.email=dev@example.invalid', '-c', 'commit.gpgsign=false', 'commit', '-q', '-m', 'initial');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testUncommittedSetupOutsideTheScopeWarnsWithoutBlockingThePlan(): void
    {
        file_put_contents($this->root . '/composer.json', "{}\n");
        mkdir($this->root . '/.claude');
        file_put_contents($this->root . '/.claude/settings.json', "{}\n");

        $output = $this->planJson(['--validation', 'composer test']);

        $warnings = self::exportWarnings($output['warnings']);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('tracked files only, without ignored files such as vendor/', $warnings[0]);
        self::assertStringContainsString('commit those changes and re-plan with --base-commit set to the new HEAD before approval', $warnings[0]);
        self::assertStringContainsString('declare the dependency preparation', $warnings[0]);
        self::assertSame('decision_required', $output['next_action_kind'], 'the warning must not block the plan');
    }

    public function testCommittingClearsTheWarningOnlyWhenTheReplanMovesTheBase(): void
    {
        file_put_contents($this->root . '/composer.json', "{}\n");
        self::assertCount(1, self::exportWarnings($this->planJson(['--validation', 'composer test'])['warnings']));

        $this->git('add', 'composer.json');
        $this->git('-c', 'user.name=Dev', '-c', 'user.email=dev@example.invalid', '-c', 'commit.gpgsign=false', 'commit', '-q', '-m', 'setup');

        $keptBase = $this->planJson(['--validation', 'composer test', '--supersede']);
        self::assertCount(1, self::exportWarnings($keptBase['warnings']), 'the Contract keeps its base, so validation would still export');

        $movedBase = $this->planJson(['--validation', 'composer test', '--supersede', '--base-commit', $this->headCommit()]);
        self::assertSame([], self::exportWarnings($movedBase['warnings']));
    }

    public function testTextOutputPrintsTheWarningAsAWarnLine(): void
    {
        file_put_contents($this->root . '/AGENTS.md', "# Agents\n");

        ob_start();
        $exit = (new WorkflowPlanCommand($this->root))->run([
            'SHOP-2', '--by', 'lars', '--file', 'src/Cart.php', '--goal', 'g', '--validation', 'composer test',
        ]);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exit);
        self::assertStringContainsString('[WARN] workflow plan: the checkout differs from base commit', $output);
    }

    public function testChangesOnlyInsideTheScopeOrTheStateRootDoNotWarn(): void
    {
        file_put_contents($this->root . '/src/Cart.php', "<?php\n// changed\n");
        mkdir($this->root . '/.agent-loop/todo', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/todo/card.md', "card\n");
        mkdir($this->root . '/vendor');
        file_put_contents($this->root . '/vendor/autoload.php', "<?php\n");

        self::assertSame([], self::exportWarnings($this->planJson(['--validation', 'composer test'])['warnings']));
    }

    public function testACheckoutEqualToTheBaseDoesNotWarn(): void
    {
        self::assertSame([], self::exportWarnings($this->planJson(['--validation', 'composer test'])['warnings']));
    }

    public function testACheckThatCannotRunAddsAWarningInsteadOfFailingThePlan(): void
    {
        $base = $this->headCommit();
        $this->git('checkout', '-q', '--orphan', 'unrelated');
        $this->git('-c', 'user.name=Dev', '-c', 'user.email=dev@example.invalid', '-c', 'commit.gpgsign=false', 'commit', '-q', '-m', 'unrelated history');

        $output = $this->planJson(['--validation', 'composer test', '--base-commit', $base]);

        $failures = array_values(array_filter(
            $output['warnings'],
            static fn (string $warning): bool => str_starts_with($warning, 'could not check whether pre-review validation will run on an exported copy'),
        ));
        self::assertCount(1, $failures);
        self::assertStringContainsString('does not descend from the governed base', $failures[0]);
        self::assertSame([], self::exportWarnings($output['warnings']));
    }

    /**
     * @param list<string> $extra
     *
     * @return array<string, mixed>
     */
    private function planJson(array $extra): array
    {
        ob_start();
        $exit = (new WorkflowPlanCommand($this->root))->run([
            'SHOP-1', '--by', 'lars', '--file', 'src/Cart.php', '--goal', 'g', ...$extra, '--format', 'json',
        ]);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);

        return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<string> $warnings
     *
     * @return list<string>
     */
    private static function exportWarnings(array $warnings): array
    {
        return array_values(array_filter($warnings, static fn (string $warning): bool => str_contains($warning, self::WARNING)));
    }

    private function headCommit(): string
    {
        exec('git -C ' . escapeshellarg($this->root) . ' rev-parse HEAD', $output, $exit);
        self::assertSame(0, $exit);

        return trim($output[0] ?? '');
    }

    private function git(string ...$args): void
    {
        $command = 'git -C ' . escapeshellarg($this->root) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1';
        exec($command, $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path) || is_link($path)) {
            if (is_file($path) || is_link($path)) {
                unlink($path);
            }

            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $this->removeDirectory($path . '/' . $entry);
        }
        rmdir($path);
    }
}
