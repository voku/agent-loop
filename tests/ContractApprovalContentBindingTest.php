<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowCli;

/**
 * An approval binds the Contract content it was shown, not only its revision number. `.agent-loop/` is not committed,
 * so two checkouts can hold different candidates under the same revision number: without the content digest, the
 * approval command printed for one would approve the other under the name of someone who never saw it.
 */
final class ContractApprovalContentBindingTest extends TestCase
{
    private const string TASK = 'T-1';

    /** @var list<string> */
    private array $roots = [];

    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    public function testAnApprovalPrintedForOneCheckoutIsRefusedWhereTheSameRevisionHoldsOtherContent(): void
    {
        $seen = $this->checkout();
        $other = $this->checkout();
        $shown = $this->plan($seen, 'Rename the helper.');
        $this->plan($other, 'Delete the helper and its callers.');

        $command = $this->approvalCommand($shown);
        self::assertStringContainsString('--revision 1 --by <named-actor> --contract-sha256 sha256:', $command);

        [$exit, $output] = $this->workflow($other, ...$this->fill($command, 'dev-who-saw-the-rename'));
        self::assertSame(1, $exit, $output);
        self::assertStringContainsString('has other content than the one that was reviewed', $output);
        $untouched = (new TaskContractStore($other))->load(self::TASK);
        self::assertSame('candidate', $untouched->status);
        self::assertNull($untouched->approvedBy);

        [$exit, $output] = $this->workflow($seen, ...$this->fill($command, 'dev-who-saw-the-rename'));
        self::assertSame(0, $exit, $output);
        $approved = (new TaskContractStore($seen))->load(self::TASK);
        self::assertSame('Rename the helper.', $approved->goal);
        self::assertSame($approved->contentSha256(), $approved->approvedContractSha256);
        self::assertSame(['status' => 'verified', 'contract_sha256' => $approved->contentSha256()], $this->decode($output)['content_binding']);
        self::assertSame(['status' => 'verified', 'contract_sha256' => $approved->contentSha256()], $this->approvalReference($seen)['content_binding']);
    }

    public function testAnApprovalWithoutTheDigestIsStillRecordedButMarkedUnverified(): void
    {
        $root = $this->checkout();
        $this->plan($root, 'Rename the helper.');

        [$exit, $output] = $this->workflow($root, 'approve', self::TASK, '--revision', '1', '--by', 'lars', '--format=json');
        self::assertSame(0, $exit, $output);

        $unverified = ['status' => 'unverified', 'reason' => 'The approval named only the revision number, not the Contract content it saw.'];
        self::assertSame($unverified, $this->decode($output)['content_binding']);
        self::assertSame($unverified, $this->approvalReference($root)['content_binding']);
        $record = $this->decode((string) file_get_contents($root . '/.agent-loop/contracts/T-1/contract.json'));
        self::assertArrayNotHasKey('approved_contract_sha256', $record, 'an unbound approval keeps the record shape it had before');
    }

    public function testEveryGeneratedApprovalCommandCarriesTheDigestOfTheCandidate(): void
    {
        $root = $this->checkout();
        $plan = $this->plan($root, 'Rename the helper.');
        $candidate = (new TaskContractStore($root))->load(self::TASK);
        $digest = $candidate->contentSha256();

        self::assertStringEndsWith(' --contract-sha256 ' . $digest, $this->approvalCommand($plan));
        $enter = $this->decode($this->capture(fn (): int => (new HostFrontDoorCommand($root))->run('enter', [self::TASK, '--format=json']))[1]);
        self::assertSame('agent-loop workflow approve T-1 --revision 1 --by <named-actor> --contract-sha256 ' . $digest, $enter['next_action'], (string) json_encode($enter));
        $manifest = (new RunManifestProjector($root))->project(self::TASK);
        self::assertSame($digest, $manifest->references['contract']['content_sha256']);

        // The digest covers content, not the decision: the approved record has the same one.
        $this->workflow($root, 'approve', self::TASK, '--revision', '1', '--by', 'lars', '--contract-sha256', $digest);
        self::assertSame($digest, (new TaskContractStore($root))->load(self::TASK)->contentSha256());
    }

    public function testAMalformedDigestIsRefusedBeforeAnythingIsRecorded(): void
    {
        $root = $this->checkout();
        $this->plan($root, 'Rename the helper.');

        [$exit, $output] = $this->workflow($root, 'approve', self::TASK, '--revision', '1', '--by', 'lars', '--contract-sha256', 'sha256:ABC', '--format=json');
        self::assertSame(1, $exit, $output);
        self::assertStringContainsString('--contract-sha256 requires sha256:<64 lowercase hex>', $output);
        self::assertSame('candidate', (new TaskContractStore($root))->load(self::TASK)->status);
    }

    public function testARecordedDigestWithoutAnApprovalFailsClosed(): void
    {
        $root = $this->checkout();
        $this->plan($root, 'Rename the helper.');
        $path = $root . '/.agent-loop/contracts/T-1/contract.json';
        $record = $this->decode((string) file_get_contents($path));
        $record['approved_contract_sha256'] = 'sha256:' . str_repeat('a', 64);
        file_put_contents($path, json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('malformed or orphaned approved_contract_sha256');
        (new TaskContractStore($root))->load(self::TASK);
    }

    private function checkout(): string
    {
        $root = sys_get_temp_dir() . '/agent-loop-content-binding-' . bin2hex(random_bytes(6));
        $this->roots[] = $root;
        mkdir($root . '/src', 0o775, true);
        mkdir($root . '/.agent-loop/learning', 0o775, true);
        file_put_contents($root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($root . '/.gitignore', "/.agent-loop/*\n!/.agent-loop/init.json\n");
        file_put_contents($root . '/.agent-loop/init.json', '{"contract":{"interview":"off"}}');
        foreach ([['init', '-q'], ['config', 'user.email', 'f@e.invalid'], ['config', 'user.name', 'f'], ['add', '-A'], ['commit', '-qm', 'base']] as $arguments) {
            exec('git -C ' . escapeshellarg($root) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $output, $exit);
            self::assertSame(0, $exit, implode("\n", $output));
        }

        return $root;
    }

    /** @return array<string, mixed> */
    private function plan(string $root, string $goal): array
    {
        [$exit, $output] = $this->workflow($root, 'plan', self::TASK, '--by', 'planner', '--file', 'src/Foo.php', '--goal', $goal, '--validation', 'php -l src/Foo.php', '--format=json');
        self::assertSame(0, $exit, $output);

        return $this->decode($output);
    }

    /** @param array<string, mixed> $plan */
    private function approvalCommand(array $plan): string
    {
        $command = $plan['next_action'] ?? null;
        self::assertIsString($command, (string) json_encode($plan));
        self::assertStringStartsWith('agent-loop workflow approve T-1 --revision 1 ', $command);

        return $command;
    }

    /**
     * The arguments after `agent-loop workflow`, with the actor filled in as a host would.
     *
     * @return list<string>
     */
    private function fill(string $command, string $actor): array
    {
        return [...array_slice(explode(' ', str_replace('<named-actor>', $actor, $command)), 2), '--format=json'];
    }

    /** @return array<string, mixed> */
    private function approvalReference(string $root): array
    {
        return (new RunManifestProjector($root))->project(self::TASK)->references['approval'];
    }

    /** @return array{0: int, 1: string} */
    private function workflow(string $root, string ...$arguments): array
    {
        return $this->capture(fn (): int => (new WorkflowCli($root))->run(array_values($arguments)));
    }

    /**
     * @param callable(): int $run
     *
     * @return array{0: int, 1: string}
     */
    private function capture(callable $run): array
    {
        $level = ob_get_level();
        ob_start();
        try {
            $exit = $run();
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
}
