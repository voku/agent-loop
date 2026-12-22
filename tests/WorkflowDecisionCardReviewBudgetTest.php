<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowExecutionProfileCommand;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;

/**
 * The approval card shows the review budget the execution plan will freeze for the revision (#1511), so approving a
 * budget other than the default is a visible human choice, not something config does on its own.
 *
 * @internal
 */
final class WorkflowDecisionCardReviewBudgetTest extends TestCase
{
    private string $root;

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        foreach (['AGENT_LOOP_INTERACTION_DIR', 'AGENT_LOOP_HOST_SESSION_ID'] as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
        $this->root = sys_get_temp_dir() . '/agent-loop-card-budget-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/*\n!/.agent-loop/init.json\n");
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testTheDefaultBudgetIsInTheCardWithItsSourceAndRange(): void
    {
        $this->commitBase(null);
        $card = $this->card();

        self::assertSame([
            'attention_every_changes_required' => 3,
            'source' => 'default',
            'allowed' => ['min' => 1, 'max' => 10],
            'default' => 3,
            'applies_to_profiles' => ['surgical', 'standard', 'hardened'],
            'reviewers' => null,
            'reviewers_source' => 'default',
            'reviewers_apply_to_profiles' => ['surgical', 'standard'],
            'required_reviewers' => null,
            'required_reviewers_source' => 'default',
            'required_reviewers_apply_to_profiles' => ['surgical', 'standard', 'hardened'],
            'available_reviewers' => ['correctness', 'blindspot', 'architecture', 'security', 'performance', 'error-handling', 'simplicity', 'type-safety', 'independent-verification', 'simulated-user'],
            'error' => null,
        ], $card['subject']['review_budget']);
        self::assertStringNotContainsString('Reviewers:', $this->text());
        // The text view stays as it was for a project on the default budget.
        self::assertStringNotContainsString('Review budget', $this->text());
    }

    public function testACommittedBudgetAboveTheDefaultIsShownAsCommittedConfig(): void
    {
        $this->commitBase('{"review":{"attention_every_changes_required":7}}');
        $card = $this->card();

        self::assertSame(7, $card['subject']['review_budget']['attention_every_changes_required']);
        self::assertSame('committed_config', $card['subject']['review_budget']['source']);
        self::assertStringContainsString(
            'Review budget: human Attention after every 7 changes_required results (review.attention_every_changes_required committed at the Contract base commit; allowed 1-10; never an automatic pass; applies to surgical, standard and hardened; manual has no review stages and does not read it)',
            $this->text(),
        );
    }

    public function testAnInvalidCommittedBudgetIsShownBeforeApproval(): void
    {
        $this->commitBase('{"review":{"attention_every_changes_required":50}}');
        $card = $this->card();

        self::assertNull($card['subject']['review_budget']['attention_every_changes_required']);
        self::assertStringContainsString('REVIEW_POLICY_INVALID', (string) $card['subject']['review_budget']['error']);
        self::assertStringContainsString('Review policy: invalid; enter prepares no execution plan for surgical, standard or hardened, nor for manual unless only the budget or review.reviewers is invalid: REVIEW_POLICY_INVALID', $this->text());
    }

    public function testAManualRunNeitherReadsNorFreezesTheConfiguredBudget(): void
    {
        // Even an invalid committed budget does not apply to a manual Run: its plan has no review stage.
        $this->commitBase('{"review":{"attention_every_changes_required":50}}');
        ob_start();
        $exits = [
            (new WorkflowApproveCommand($this->root))->run(['DEMO-1', '--revision', '1', '--by', 'lars']),
            (new WorkflowExecutionProfileCommand($this->root))->run(['DEMO-1', '--profile', 'manual', '--by', 'lars']),
            (new HostFrontDoorCommand($this->root))->run('enter', ['DEMO-1', '--format=json']),
        ];
        $output = (string) ob_get_clean();
        self::assertSame([0, 0, 0], $exits, $output);
        self::assertStringNotContainsString('REVIEW_POLICY_INVALID', $output);

        $plan = (new ExecutionPlanStore($this->root))->load('DEMO-1');
        self::assertSame(ExecutionProfileName::MANUAL, $plan->profile);
        self::assertNull($plan->reviewAttentionInterval, 'A manual plan freezes no review budget.');
        self::assertSame([], array_filter($plan->stages, static fn ($stage): bool => $stage->roleId !== null));
    }

    private function commitBase(?string $initJson): void
    {
        if ($initJson !== null) {
            file_put_contents($this->root . '/.agent-loop/init.json', $initJson);
        }
        $git = 'git -C ' . escapeshellarg($this->root);
        exec("$git init -q && $git config user.email tests@example.test && $git config user.name Tests && $git add -A && $git commit -qm base", $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));

        ob_start();
        $exit = (new WorkflowPlanCommand($this->root))->run([
            'DEMO-1', '--by', 'lars', '--file', 'src/Foo.php',
            '--goal', 'Add a bar() method to Foo.',
            '--validation', 'php -l src/Foo.php',
        ]);
        $output = (string) ob_get_clean();
        self::assertSame(0, $exit, $output);
    }

    /** @return array<string, mixed> */
    private function card(): array
    {
        ob_start();
        (new HostFrontDoorApplication($this->root))->run('enter', ['DEMO-1', '--details', '--format=json']);
        $decoded = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['human_decision']['card'] ?? null);

        return $decoded['human_decision']['card'];
    }

    /** The full card: the review budget is card detail, which the text output prints with --details. */
    private function text(): string
    {
        ob_start();
        (new HostFrontDoorCommand($this->root))->run('enter', ['DEMO-1', '--details']);

        return (string) ob_get_clean();
    }
}
