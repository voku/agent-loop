<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Execution\EffectiveReviewPolicy;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionProfileSelectionStore;
use voku\AgentLoop\Init\InitReviewPolicySettings;
use voku\AgentLoop\Workflow\DocumentationPathPattern;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;

/**
 * `review.documentation_paths` (#1868, decision 9): a Contract whose whole scope is committed documentation runs
 * without review stages, even where `review.required_reviewers` is set; agent instruction files never count.
 */
final class DocumentationOnlyReviewTest extends TestCase
{
    private const string POLICY = '{"review":{"required_reviewers":["correctness"],"documentation_paths":["README.md","CHANGELOG*","docs/**"]}}';

    private string $root = '';

    protected function tearDown(): void
    {
        if ($this->root !== '') {
            exec('rm -rf ' . escapeshellarg($this->root));
        }
    }

    public function testPatternsMatchDocumentationButNeverAgentInstructionFiles(): void
    {
        $patterns = [DocumentationPathPattern::fromString('docs/**'), DocumentationPathPattern::fromString('CHANGELOG*')];

        self::assertTrue(DocumentationPathPattern::coversOnlyDocumentation($patterns, ['docs/guide.md', 'docs/a/b/c.txt', './CHANGELOG']));
        self::assertFalse(DocumentationPathPattern::coversOnlyDocumentation($patterns, ['docs/guide.md', 'src/Foo.php']));
        self::assertFalse(DocumentationPathPattern::coversOnlyDocumentation($patterns, ['docs/skills/review/SKILL.md']));
        self::assertFalse(DocumentationPathPattern::coversOnlyDocumentation([DocumentationPathPattern::fromString('*.md')], ['AGENTS.md']));
        self::assertFalse(DocumentationPathPattern::coversOnlyDocumentation($patterns, []), 'An empty scope is not documentation-only.');
        self::assertFalse(DocumentationPathPattern::fromString('docs/**')->matches('docs'), 'A final ** needs a file below the directory.');
        self::assertFalse(DocumentationPathPattern::fromString('docs/**')->matches('docs/../src/Foo.php'));
    }

    public function testUnusablePatternsAreRefused(): void
    {
        foreach (['', '/etc/passwd', 'docs/../src', '**', '*', 'docs/a**'] as $pattern) {
            try {
                DocumentationPathPattern::fromString($pattern);
                self::fail('Accepted ' . $pattern);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAnInvalidCommittedListIsRefusedLikeTheRestOfTheReviewSection(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('REVIEW_POLICY_INVALID: review.documentation_paths');
        InitReviewPolicySettings::proposal(['documentation_paths' => []]);
    }

    public function testADocumentationOnlyContractDefaultsToManualDespiteRequiredReviewers(): void
    {
        $this->bootstrap(['README.md', 'docs/guide.md']);
        $contract = (new TaskContractStore($this->root))->load('DOC-1');

        self::assertSame(ExecutionProfileName::MANUAL, (new ExecutionProfileSelectionStore($this->root))->resolve($contract));
        self::assertSame(ExecutionProfileName::MANUAL, EffectiveReviewPolicy::resolve($this->root, $contract)->profile->name);

        ob_start();
        try {
            $exit = (new HostFrontDoorCommand($this->root))->run('enter', ['DOC-1', '--format=json']);
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame(0, $exit, $output);
        self::assertSame(ExecutionProfileName::MANUAL, (new ExecutionPlanStore($this->root))->load('DOC-1')->profile);
    }

    public function testAnAgentInstructionFileInScopeKeepsTheFullReview(): void
    {
        $this->bootstrap(['README.md', 'AGENTS.md']);
        $contract = (new TaskContractStore($this->root))->load('DOC-1');

        self::assertSame(ExecutionProfileName::STANDARD, (new ExecutionProfileSelectionStore($this->root))->resolve($contract));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('REVIEW_POLICY_REQUIRED');
        EffectiveReviewPolicy::forSelection($this->root, $contract, ExecutionProfileName::MANUAL, null);
    }

    /** @param list<string> $files */
    private function bootstrap(array $files): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-docs-only-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        mkdir($this->root . '/docs', 0o775, true);
        foreach (['README.md', 'AGENTS.md', 'docs/guide.md'] as $file) {
            file_put_contents($this->root . '/' . $file, "# Text\n");
        }
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/*\n!/.agent-loop/init.json\n/vendor/\n");
        file_put_contents($this->root . '/.agent-loop/init.json', self::POLICY);
        foreach ([['init', '-q'], ['config', 'user.email', 'x@y.test'], ['config', 'user.name', 'X'], ['add', '.'], ['commit', '-qm', 'base']] as $arguments) {
            exec('git -C ' . escapeshellarg($this->root) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $ignored, $code);
            self::assertSame(0, $code);
        }
        $base = trim((string) shell_exec('git -C ' . escapeshellarg($this->root) . ' rev-parse HEAD'));

        $fileOptions = [];
        foreach ($files as $file) {
            $fileOptions[] = '--file';
            $fileOptions[] = $file;
        }
        ob_start();
        try {
            $exits = [
                (new WorkflowPlanCommand($this->root))->run([
                    'DOC-1', '--by', 'planner', ...$fileOptions, '--goal', 'Update the documentation.',
                    '--validation', 'test -f README.md', '--base-commit', $base,
                ]),
                (new WorkflowApproveCommand($this->root))->run(['DOC-1', '--revision', '1', '--by', 'approver']),
            ];
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame([0, 0], $exits, $output);
    }
}
