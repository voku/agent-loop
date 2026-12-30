<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use Closure;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;

/**
 * What a Task Contract allows after which history, asked from the real TaskContractStore.
 *
 * The two tables are the approved behaviour, one decision per line: after this history, this operation is allowed and
 * leads there. An operation that is not listed for a history is refused there and writes nothing. If this test fails, a
 * decision changed. If nobody wanted that, fix the code. If it is the point of the change, edit the lines by hand in the
 * same pull request: they show the maintainer which decisions they approve. Nothing writes the tables, on purpose.
 *
 * The test finds the histories itself. It starts without a Contract, tries every operation, and goes on from each result
 * that allows something else than the ones before. Two Contracts count as the same if they allow the same operations, so
 * wording, error codes and stored fields may change freely. LifecycleDecisionMatrixTest covers what a Run makes of these
 * Contracts.
 */
final class ContractDecisionTableTest extends TestCase
{
    private const string TASK = 'T-1';

    private const string CHANGED = 'A decision about Contracts changed. Read the comment of this test before you edit its table.';

    private const string BY_DEFAULT = <<<'TABLE'
        no Contract                            | create                                    | create
        create                                 | revise                                    | same
        create                                 | revise the shown revision                 | same
        create                                 | approve                                   | create > approve
        create                                 | approve the shown content                 | create > approve
        create                                 | approve, recorded by an agent             | create > approve, recorded by an agent
        create                                 | reject                                    | create > reject
        create                                 | request a change                          | create > request a change
        create > approve                       | revise                                    | create
        create > approve                       | revise the shown revision                 | create
        create > approve                       | approve                                   | same
        create > approve                       | approve the shown content                 | same
        create > approve                       | approve without a name                    | same
        create > approve                       | approve as an agent                       | same
        create > approve                       | work                                      | same
        create > approve, recorded by an agent | revise                                    | create
        create > approve, recorded by an agent | revise the shown revision                 | create
        create > approve, recorded by an agent | approve                                   | same
        create > approve, recorded by an agent | approve the shown content                 | same
        create > approve, recorded by an agent | approve, recorded by an agent             | same
        create > approve, recorded by an agent | approve without a name                    | same
        create > approve, recorded by an agent | approve as an agent                       | same
        create > approve, recorded by an agent | work                                      | same
        create > reject                        | revise, re-planning the rejected revision | create
        create > reject                        | retire                                    | create > reject > retire
        create > request a change              | revise                                    | create
        create > request a change              | revise the shown revision                 | create
        never                                  | create without an actor                   |
        never                                  | create with a placeholder as validation   |
        never                                  | create for workflow metadata              |
        never                                  | revise, re-planning an older revision     |
        never                                  | revise an older revision                  |
        never                                  | approve an older revision                 |
        never                                  | approve a later revision                  |
        never                                  | approve other content                     |
        never                                  | approve as a standing actor               |
        never                                  | reject an older revision                  |
        never                                  | reject without a reason                   |
        never                                  | reject as a standing actor                |
        never                                  | retire an older revision                  |
        never                                  | retire as superseded                      |
        never                                  | add a focused test                        |
        never                                  | add another file                          |
        never                                  | work on an older revision                 |
        TABLE;

    private const string DELEGATED = <<<'TABLE'
        no Contract                            | create                                    | create
        create                                 | revise                                    | same
        create                                 | revise the shown revision                 | same
        create                                 | approve                                   | create > approve
        create                                 | approve the shown content                 | create > approve
        create                                 | approve, recorded by an agent             | create > approve, recorded by an agent
        create                                 | approve as an agent                       | create > approve
        create                                 | reject                                    | create > reject
        create                                 | request a change                          | create > request a change
        create > approve                       | revise                                    | create > approve > revise
        create > approve                       | revise the shown revision                 | create > approve > revise
        create > approve                       | approve                                   | same
        create > approve                       | approve the shown content                 | same
        create > approve                       | approve without a name                    | same
        create > approve                       | approve as an agent                       | same
        create > approve                       | add a focused test                        | same
        create > approve                       | work                                      | same
        create > approve, recorded by an agent | revise                                    | create > approve > revise
        create > approve, recorded by an agent | revise the shown revision                 | create > approve > revise
        create > approve, recorded by an agent | approve                                   | same
        create > approve, recorded by an agent | approve the shown content                 | same
        create > approve, recorded by an agent | approve, recorded by an agent             | same
        create > approve, recorded by an agent | approve without a name                    | same
        create > approve, recorded by an agent | approve as an agent                       | same
        create > approve, recorded by an agent | add a focused test                        | same
        create > approve, recorded by an agent | work                                      | same
        create > reject                        | revise, re-planning the rejected revision | create > approve > revise
        create > reject                        | retire                                    | create > reject > retire
        create > request a change              | revise                                    | create > approve > revise
        create > request a change              | revise the shown revision                 | create > approve > revise
        create > approve > revise              | revise                                    | same
        create > approve > revise              | revise the shown revision                 | same
        create > approve > revise              | approve                                   | create > approve
        create > approve > revise              | approve the shown content                 | create > approve
        create > approve > revise              | approve, recorded by an agent             | create > approve, recorded by an agent
        create > approve > revise              | reject                                    | create > reject
        create > approve > revise              | request a change                          | create > request a change
        never                                  | create without an actor                   |
        never                                  | create with a placeholder as validation   |
        never                                  | create for workflow metadata              |
        never                                  | revise, re-planning an older revision     |
        never                                  | revise an older revision                  |
        never                                  | approve an older revision                 |
        never                                  | approve a later revision                  |
        never                                  | approve other content                     |
        never                                  | approve as a standing actor               |
        never                                  | reject an older revision                  |
        never                                  | reject without a reason                   |
        never                                  | reject as a standing actor                |
        never                                  | retire an older revision                  |
        never                                  | retire as superseded                      |
        never                                  | add another file                          |
        never                                  | work on an older revision                 |
        TABLE;

    private string $root;

    private ?string $baseCommit = null;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-decisions-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/.agent-loop', 0o775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testWhatAContractAllowsByDefault(): void
    {
        self::assertSame(self::BY_DEFAULT, $this->table(), self::CHANGED);
    }

    /** Here an agent may record the first approval, and an approval may stay valid for an added test file. */
    public function testWhatAContractAllowsInAProjectThatDelegates(): void
    {
        file_put_contents($this->root . '/.agent-loop/init.json', '{"contract":{"approval":"delegated","focused_test_paths":["tests/**/*Test.php"]}}');
        exec('cd ' . escapeshellarg($this->root) . ' && git init -q && git add -A && git -c user.name=f -c user.email=f@e.invalid -c commit.gpgsign=false commit -qm base');
        $this->baseCommit = GitWorkTree::headCommit($this->root);

        self::assertSame(self::DELEGATED, $this->table(), self::CHANGED);
    }

    /**
     * Each operation gets the store and the current revision, 0 without a Contract. It is refused if it throws a
     * RuntimeException or returns null, as a declined carry does.
     *
     * @return array<string, Closure(TaskContractStore, int): mixed>
     */
    private function operations(): array
    {
        $keep = ['taskId' => self::TASK, 'goal' => 'Greet by name.', 'scope' => ['src/Greeter.php'], 'validation' => ['composer test'], 'plannedBy' => 'agent'];
        $plan = [...$keep, 'nonGoals' => [], 'baseCommit' => $this->baseCommit];
        $ann = ['taskId' => self::TASK, 'by' => 'ann'];
        $zero = 'sha256:' . str_repeat('0', 64);

        return [
            'create' => static fn (TaskContractStore $store): TaskContract => $store->create(...$plan),
            'create without an actor' => static fn (TaskContractStore $store): TaskContract => $store->create(...[...$plan, 'plannedBy' => ' ']),
            'create with a placeholder as validation' => static fn (TaskContractStore $store): TaskContract => $store->create(...[...$plan, 'validation' => ['<cmd>']]),
            'create for workflow metadata' => static fn (TaskContractStore $store): TaskContract => $store->create(...[...$plan, 'scope' => ['.agent-loop/contracts']]),
            'revise' => static fn (TaskContractStore $store): TaskContract => $store->revise(...$plan),
            'revise, re-planning the rejected revision' => static fn (TaskContractStore $store, int $revision): TaskContract => $store->revise(...$plan, replanRejectedRevision: $revision),
            'revise, re-planning an older revision' => static fn (TaskContractStore $store, int $revision): TaskContract => $store->revise(...$plan, replanRejectedRevision: $revision - 1),
            'revise the shown revision' => static fn (TaskContractStore $store, int $revision): TaskContract => $store->reviseKeeping(...$keep, expectedRevision: $revision),
            'revise an older revision' => static fn (TaskContractStore $store, int $revision): TaskContract => $store->reviseKeeping(...$keep, expectedRevision: $revision - 1),
            'approve' => static fn (TaskContractStore $store, int $revision): TaskContract => $store->approve(...$ann, expectedRevision: $revision),
            'approve an older revision' => static fn (TaskContractStore $store, int $revision): TaskContract => $store->approve(...$ann, expectedRevision: $revision - 1),
            'approve a later revision' => static fn (TaskContractStore $store, int $revision): TaskContract => $store->approve(...$ann, expectedRevision: $revision + 1),
            'approve the shown content' => static fn (TaskContractStore $store, int $revision): TaskContract => $store->approve(...$ann, expectedRevision: $revision, contractSha256: $store->load(self::TASK)->contentSha256()),
            'approve other content' => static fn (TaskContractStore $store, int $revision): TaskContract => $store->approve(...$ann, expectedRevision: $revision, contractSha256: $zero),
            'approve, recorded by an agent' => static fn (TaskContractStore $store, int $revision): TaskContract => $store->approve(...$ann, expectedRevision: $revision, recordedBy: 'agent'),
            'approve without a name' => static fn (TaskContractStore $store, int $revision): TaskContract => $store->approve(self::TASK, ' ', $revision),
            'approve as a standing actor' => static fn (TaskContractStore $store, int $revision): TaskContract => $store->approve(self::TASK, 'standing:ann', $revision),
            'approve as an agent' => static fn (TaskContractStore $store, int $revision): TaskContract => $store->approve(self::TASK, 'agent', $revision, delegated: true),
            'reject' => static fn (TaskContractStore $store, int $revision): TaskContract => $store->reject(...$ann, expectedRevision: $revision, reason: 'Not needed.'),
            'reject an older revision' => static fn (TaskContractStore $store, int $revision): TaskContract => $store->reject(...$ann, expectedRevision: $revision - 1, reason: 'Not needed.'),
            'reject without a reason' => static fn (TaskContractStore $store, int $revision): TaskContract => $store->reject(...$ann, expectedRevision: $revision, reason: ' '),
            'reject as a standing actor' => static fn (TaskContractStore $store, int $revision): TaskContract => $store->reject(self::TASK, 'standing:ann', $revision, 'Not needed.'),
            'request a change' => static fn (TaskContractStore $store, int $revision): TaskContract => $store->reject(...$ann, expectedRevision: $revision, reason: 'Keep the title.', kind: TaskContract::CHANGE_REQUEST),
            'retire' => static fn (TaskContractStore $store, int $revision): array => $store->retireRejected(...$ann, expectedRevision: $revision, status: 'abandoned', reason: 'Not needed.'),
            'retire an older revision' => static fn (TaskContractStore $store, int $revision): array => $store->retireRejected(...$ann, expectedRevision: $revision - 1, status: 'abandoned', reason: 'Not needed.'),
            'retire as superseded' => static fn (TaskContractStore $store, int $revision): array => $store->retireRejected(...$ann, expectedRevision: $revision, status: 'superseded', reason: 'Not needed.'),
            'add a focused test' => static fn (TaskContractStore $store, int $revision): ?TaskContract => $store->carryApprovalForFocusedTests(self::TASK, $revision, ['tests/GreeterTest.php'], 'agent'),
            'add another file' => static fn (TaskContractStore $store, int $revision): ?TaskContract => $store->carryApprovalForFocusedTests(self::TASK, $revision, ['src/Other.php'], 'agent'),
            // The gate in front of the work. This test needs no work behind it.
            'work' => static fn (TaskContractStore $store, int $revision): ?true => self::reaches(static fn (Closure $work) => $store->withApprovedRevision(self::TASK, $revision, $work)),
            'work on an older revision' => static fn (TaskContractStore $store, int $revision): ?true => self::reaches(static fn (Closure $work) => $store->withApprovedRevision(self::TASK, $revision - 1, $work)),
        ];
    }

    /** @param Closure(Closure): mixed $gate */
    private static function reaches(Closure $gate): ?true
    {
        $reached = null;
        try {
            $gate(static function () use (&$reached): never {
                $reached = true;

                throw new RuntimeException('The gate is open.');
            });
        } catch (RuntimeException $refusal) {
            if ($reached === null) {
                throw $refusal;
            }
        }

        return $reached;
    }

    private function table(): string
    {
        // Allowed operations => the shortest history that allows them.
        $histories = [];
        $next = $this->allowed($this->files());
        $open = [['no Contract', $next]];
        $histories[implode("\n", array_keys($next))] = 'no Contract';
        $never = $this->operations();
        $lines = [];
        while ($open !== []) {
            [$history, $allowed] = array_shift($open);
            foreach ($allowed as $operation => $files) {
                unset($never[$operation]);
                $next = $this->allowed($files);
                $key = implode("\n", array_keys($next));
                if (!isset($histories[$key])) {
                    $histories[$key] = $history === 'no Contract' ? $operation : $history . ' > ' . $operation;
                    $open[] = [$histories[$key], $next];
                }
                $lines[] = sprintf('%-38s | %-41s | %s', $history, $operation, $histories[$key] === $history ? 'same' : $histories[$key]);
            }
        }
        foreach (array_keys($never) as $operation) {
            $lines[] = sprintf('%-38s | %-41s |', 'never', $operation);
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, string> $files the files of the Contract to start from
     * @return array<string, array<string, string>> allowed operation => the files after it
     */
    private function allowed(array $files): array
    {
        $allowed = [];
        foreach ($this->operations() as $name => $operation) {
            $this->restore($files);
            $store = new TaskContractStore($this->root);
            // Outside of the try: a Contract that nobody can read is a failure, not a refusal.
            $revision = $store->find(self::TASK)->revision ?? 0;
            try {
                $result = $operation($store, $revision);
            } catch (RuntimeException) {
                $result = null;
            }
            $after = $this->files();
            if ($result !== null) {
                $allowed[$name] = $after;
            } else {
                self::assertSame($files, $after, '"' . $name . '" was refused, but wrote something.');
            }
        }

        return $allowed;
    }

    /** @param array<string, string> $files */
    private function restore(array $files): void
    {
        $now = $this->files();
        array_map(unlink(...), array_keys(array_diff_key($now, $files)));
        foreach (array_diff_assoc($files, $now) as $path => $content) {
            file_put_contents($path, $content);
        }
    }

    /** @return array<string, string> path => content, without the lock files */
    private function files(): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root . '/.agent-loop', FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && $file->getExtension() !== 'lock') {
                $files[$file->getPathname()] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }
}
