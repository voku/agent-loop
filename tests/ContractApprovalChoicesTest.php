<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\AgentGuidance\InteractionPreferenceStore;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowCli;

/**
 * #1851: the Contract approval card offers approve, approve and continue autonomously, request changes, pause, reject
 * and abandon. Continuing is the same approval plus the host session's interaction preference, which grants no
 * authority; abandoning rejects and retires an unapproved candidate in one step.
 *
 * @internal
 */
final class ContractApprovalChoicesTest extends TestCase
{
    private const array ENVIRONMENT = ['AGENT_LOOP_HOST_SESSION_ID', 'AGENT_LOOP_INTERACTION_DIR', 'CLAUDE_CODE_SESSION_ID'];

    private string $root;

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-approval-choices-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/*\n!/.agent-loop/init.json\n");
        $this->git('init', '-q');
        $this->git('config', 'user.email', 'f@e.invalid');
        $this->git('config', 'user.name', 'f');
        $this->git('add', '-A');
        $this->git('commit', '-qm', 'base');
        foreach (self::ENVIRONMENT as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
        putenv('AGENT_LOOP_HOST_SESSION_ID=sess-1');
        putenv('AGENT_LOOP_INTERACTION_DIR=' . $this->root . '/interaction');
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testApproveAndContinueRecordsTheSameApprovalAndTheSessionMode(): void
    {
        $choice = $this->choice($this->plan('T-1'), 'approve_and_continue');
        self::assertSame('agent-loop workflow approve T-1 --revision 1 --by <named-actor>' . ApprovalCommandDigest::suffix($this->root, 'T-1') . ' --continue-autonomously sess-1', $choice['command']);
        self::assertStringEndsWith('Later Contracts still need a human approval (committed policy: human).', $choice['effect']);

        [$exit, $output] = $this->workflow('approve', 'T-1', '--revision', '1', '--by', 'lars', '--continue-autonomously', 'sess-1', '--format=json');
        self::assertSame(0, $exit, $output);
        $approve = $this->decode($output);
        self::assertSame('approved', $approve['status']);
        self::assertSame(['host_session' => 'sess-1', 'mode' => 'autonomous'], $approve['interaction']);
        self::assertArrayNotHasKey('approval_policy', $approve, 'a human approval, not a delegated one');
        $contract = (new TaskContractStore($this->root))->load('T-1');
        self::assertSame(TaskContract::APPROVED, $contract->status);
        self::assertSame('lars', $contract->approvedBy);
        self::assertSame('autonomous', (new InteractionPreferenceStore($this->root . '/interaction'))->effective('sess-1')?->modeFor('T-2'));

        // The session already continues autonomously: the next task's card offers the plain approval only.
        $ids = array_column($this->plan('T-2')['human_decision']['card']['choices'], 'id');
        self::assertSame(['approve', 'request_changes', 'pause', 'reject', 'abandon'], $ids);
    }

    public function testUnderTheDelegatedPolicyTheChoiceSaysTheAgentApprovesLaterFirstRevisions(): void
    {
        file_put_contents($this->root . '/' . ProjectLayout::CONFIG_RELATIVE, '{"contract":{"approval":"delegated"}}');
        $this->git('add', '-A');
        $this->git('commit', '-qm', 'delegated');

        // The fast_path tag keeps this revision with a human, so the card is shown.
        $choice = $this->choice($this->plan('T-1', '--tag', 'fast_path'), 'approve_and_continue');
        self::assertStringEndsWith('Later Contracts: the agent approves first revisions (committed policy: delegated).', $choice['effect']);
    }

    public function testWithoutAHostSessionNoContinuationIsOffered(): void
    {
        putenv('AGENT_LOOP_HOST_SESSION_ID');

        self::assertSame(['approve', 'request_changes', 'pause', 'reject', 'abandon'], array_column($this->plan('T-1')['human_decision']['card']['choices'], 'id'));
    }

    public function testAContinuationThatCannotBeNamedApprovesNothing(): void
    {
        $this->plan('T-1');

        [$exit, $output] = $this->workflow('approve', 'T-1', '--revision', '1', '--by', 'lars', '--continue-autonomously', '../x');
        self::assertSame(1, $exit, $output);
        self::assertSame(TaskContract::CANDIDATE, (new TaskContractStore($this->root))->load('T-1')->status);

        // A refused delegated approval saves no mode either.
        [$exit, $output] = $this->workflow('approve', 'T-1', '--revision', '1', '--delegated', '--by', 'claude', '--continue-autonomously', 'sess-1', '--format=json');
        self::assertSame(1, $exit, $output);
        self::assertSame('decision_required', $this->decode($output)['next_action_kind']);
        self::assertNull((new InteractionPreferenceStore($this->root . '/interaction'))->effective('sess-1'));
        self::assertSame(TaskContract::CANDIDATE, (new TaskContractStore($this->root))->load('T-1')->status);
    }

    public function testAbandonRejectsAndRetiresACandidateInOneStep(): void
    {
        $choice = $this->choice($this->plan('T-1'), 'abandon');
        self::assertSame('agent-loop workflow retire T-1 --revision 1 --status abandoned --reason <reason> --by <named-human>', $choice['command']);
        self::assertNull($this->choice($this->plan('T-2'), 'pause')['command'], 'pausing records nothing');

        [$exit, $output] = $this->workflow('retire', 'T-1', '--revision', '1', '--status', 'superseded', '--reason', 'Not needed.', '--by', 'lars');
        self::assertSame(1, $exit, $output);
        self::assertSame(TaskContract::CANDIDATE, (new TaskContractStore($this->root))->load('T-1')->status, 'a refused abandon rejects nothing');

        [$exit, $output] = $this->workflow('retire', 'T-1', '--revision', '1', '--status', 'abandoned', '--reason', 'Not needed.', '--by', 'lars');
        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('Contract revision 1 of T-1 rejected and retired as abandoned by lars', $output);
        $contract = (new TaskContractStore($this->root))->load('T-1');
        self::assertTrue($contract->isRetired());
        self::assertSame(TaskContract::REJECTION, $contract->rejectionKind);
        self::assertSame('Not needed.', $contract->rejectionReason);
        self::assertSame('lars', $contract->retiredBy);
    }

    /**
     * @param array<string, mixed> $plan
     *
     * @return array{id: string, label: string, effect: string, command: string|null}
     */
    private function choice(array $plan, string $id): array
    {
        foreach ($plan['human_decision']['brief']['choices'] as $choice) {
            if ($choice['id'] === $id) {
                return $choice;
            }
        }
        self::fail('The card offers no ' . $id . ' choice.');
    }

    /** @return array<string, mixed> */
    private function plan(string $task, string ...$extra): array
    {
        [$exit, $output] = $this->workflow('plan', $task, '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Edit Foo.', '--validation', 'php -l src/Foo.php', ...[...$extra, '--details', '--format=json']);
        self::assertSame(0, $exit, $output);

        return $this->decode($output);
    }

    /** @return array{0: int, 1: string} */
    private function workflow(string ...$arguments): array
    {
        $level = ob_get_level();
        ob_start();
        try {
            $exit = (new WorkflowCli($this->root))->run(array_values($arguments));
            $output = (string) ob_get_clean();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        return [$exit, $output];
    }

    /** @return array<string, mixed> */
    private function decode(string $json): array
    {
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function git(string ...$arguments): void
    {
        exec('git -C ' . escapeshellarg($this->root) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
    }
}
