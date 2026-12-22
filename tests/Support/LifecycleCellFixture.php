<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Support;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Workflow\ImplementationSnapshot;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowCloseCommand;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionService;
use voku\AgentLoop\Workflow\WorkflowReviewReportReader;
use voku\AgentSession\SessionStatus;
use voku\AgentSession\SessionStore;
use voku\AgentSession\ValidationEvidenceStore;
use voku\AgentSession\ValidationStatus;

/**
 * One cell of the Run x Contract-revision lifecycle (#1482): a task with a linked board card whose governed Run
 * and current Contract revision are in a named state, built only through the owners (TaskContractStore,
 * GovernedRunStore, WorkflowHumanDecisionService, `workflow plan`, WorkflowCloseCommand, the board CLI). No owner
 * file is written by hand except the evidence an agent produces itself: the validation observation and the
 * blind-spot report.
 */
final class LifecycleCellFixture
{
    public const string TASK = 'KAN-1482';

    public const string ACTOR = 'lars';

    /**
     * Every reachable cell from the #1482 inventory, as "<Run>/<current Contract revision>". "older" means the Run
     * belongs to an earlier revision than the current one.
     */
    public const array CELLS = [
        'none/approved',
        'none/candidate after approved',
        'none/rejected',
        'none/retired',
        'open/approved',
        'open (Session done)/approved',
        'open older/candidate',
        'open older/change request',
        'open older/rejected',
        'ready_to_close/approved',
        'closed/approved',
        'closed older/candidate',
        'closed older/rejected',
        'closed older/retired',
        'closed older/approved follow-up',
        'retired/approved',
        'retired older/approved',
        'retired older/candidate',
        'retired older/rejected',
    ];

    private function __construct(public readonly string $root)
    {
    }

    public static function build(string $cell): self
    {
        [$run, $revision] = explode('/', $cell, 2);
        // A first revision that never was approved: no Run can exist yet.
        if (str_starts_with($revision, 'first ')) {
            if ($run !== 'none') {
                throw new RuntimeException('A first revision has no Run: ' . $cell);
            }
            $fixture = self::plannedTask();
            $service = new WorkflowHumanDecisionService($fixture->root);
            match ($revision) {
                'first candidate' => null,
                'first change request' => $service->requestContractChanges(self::TASK, self::ACTOR, 1, 'Narrow it.'),
                'first rejected' => $service->rejectContract(self::TASK, self::ACTOR, 1, 'Not this.'),
                'first retired' => [
                    $service->rejectContract(self::TASK, self::ACTOR, 1, 'Not this.'),
                    $service->retireRejectedContract(self::TASK, 1, 'abandoned', 'Ends here.', self::ACTOR),
                ],
                default => throw new RuntimeException('Unknown Contract state ' . $revision),
            };

            return $fixture;
        }
        $fixture = self::approvedTask();
        match ($run) {
            'none' => null,
            'open', 'open older' => $fixture->prepareRun(),
            'open (Session done)' => $fixture->sessionDoneWithoutReceipt(),
            'ready_to_close', 'ready_to_close older' => $fixture->readyToClose(),
            'closed', 'closed older' => $fixture->closed(),
            // The card stays archived as completed, as finish leaves it when it closes the Run.
            'closed (card archived)' => $fixture->closed(restoreCard: false),
            'retired', 'retired older' => $fixture->retiredRun(),
            default => throw new RuntimeException('Unknown Run state ' . $run),
        };
        match ($revision) {
            'approved' => str_ends_with($run, 'older') ? $fixture->supersedeAndApprove() : null,
            'approved follow-up' => $fixture->supersedeAndApprove(),
            'candidate', 'candidate after approved' => $fixture->supersede(),
            'change request' => $fixture->reject(TaskContract::CHANGE_REQUEST),
            'rejected' => $fixture->reject(TaskContract::REJECTION),
            'retired' => $fixture->retireRejected(),
            default => throw new RuntimeException('Unknown Contract state ' . $revision),
        };

        return $fixture;
    }

    /** An approved revision 1 of a task whose card is active on its board, without a Run. */
    public static function approvedTask(): self
    {
        $fixture = self::plannedTask();
        (new WorkflowHumanDecisionService($fixture->root))->approveContract(self::TASK, self::ACTOR, 1);

        return $fixture;
    }

    /** A candidate revision 1, not yet decided, of a task whose card is active on its board. */
    public static function plannedTask(): self
    {
        $root = (getenv('TMPDIR') ?: sys_get_temp_dir()) . '/agent-loop-lifecycle-cell-' . bin2hex(random_bytes(6));
        foreach (['/src', '/.agent-loop/todo/cards'] as $directory) {
            if (!mkdir($root . $directory, 0o775, true) && !is_dir($root . $directory)) {
                throw new RuntimeException('Unable to create the lifecycle cell root.');
            }
        }
        file_put_contents($root . '/.agent-loop/todo/kanban.config.json', json_encode(['boards' => ['main' => [
            'projectPrefix' => 'KAN',
            'cardDirectory' => 'todo/cards',
            'archiveDirectory' => 'todo/archive',
            'lanes' => ['BACKLOG', 'READY', 'DOING', 'REVIEW', 'VERIFY', 'BLOCKED'],
            'transitions' => [
                'BACKLOG' => ['READY'],
                'READY' => ['DOING', 'BLOCKED'],
                'DOING' => ['REVIEW', 'BLOCKED'],
                'REVIEW' => ['VERIFY', 'DOING'],
                'VERIFY' => ['DOING'],
                'BLOCKED' => ['READY', 'DOING', 'BACKLOG'],
            ],
            'requiredFieldsByLane' => ['READY' => ['taskBrief']],
        ]]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
        file_put_contents($root . '/.agent-loop/todo/cards/' . self::TASK . '.md', '# ' . self::TASK . ": Lifecycle cell\n\n- **Ticket:** " . self::TASK
            . "\n- **Lane:** READY\n- **Status:** Selected\n\n## Agent Task Brief\n\nKeep the lifecycle consistent.\n");
        file_put_contents($root . '/src/Greeter.php', "<?php\n\ndeclare(strict_types=1);\n\nfinal class Greeter\n{\n}\n");
        (new TaskContractStore($root))->create(self::TASK, 'Keep the lifecycle consistent.', ['src/Greeter.php'], [], ['php -l src/Greeter.php'], self::ACTOR);

        return new self($root);
    }

    public function contract(): TaskContract
    {
        return (new TaskContractStore($this->root))->load(self::TASK);
    }

    public function run(): ?GovernedRun
    {
        return (new GovernedRunStore($this->root))->find(self::TASK);
    }

    /** The current blind-spot report's identity, or null without one. */
    public function reviewSha256(): ?string
    {
        $sha256 = (new WorkflowReviewReportReader($this->root))->read(self::TASK)['sha256'];

        return is_string($sha256) ? $sha256 : null;
    }

    /** Archives the task's card as dropped through agent-kanban, so task validity blocks (#1478). */
    public function dropCard(): void
    {
        $this->board(['archive', self::TASK, '--disposition=dropped']);
    }

    /**
     * Runs one agent-loop command in-process through the Dispatcher, as the CLI does; returns its exit code and
     * standard output.
     *
     * @param list<string> $argv without the leading `agent-loop`
     * @return array{0: int, 1: string}
     */
    public function cli(array $argv): array
    {
        return self::cliIn($this->root, $argv);
    }

    /**
     * The same in-process run for any governed root, e.g. a VerifyStageRunFixture.
     *
     * @param list<string> $argv without the leading `agent-loop`
     * @return array{0: int, 1: string}
     */
    public static function cliIn(string $root, array $argv): array
    {
        $cwd = getcwd();
        chdir($root);
        ob_start();
        try {
            $exit = (new Dispatcher($root))->run(['agent-loop', ...$argv]);
        } finally {
            $output = (string) ob_get_clean();
            if (is_string($cwd)) {
                chdir($cwd);
            }
        }

        return [$exit, $output];
    }

    /**
     * Runs bin/agent-loop as a separate process in $root. Owner refusals go to standard error, which an in-process
     * run cannot capture; this returns the exit code and both streams so a test can assert the refusal reason.
     *
     * @param list<string> $argv without the leading `agent-loop`
     * @return array{exit: int, stdout: string, stderr: string}
     */
    public static function process(string $root, array $argv): array
    {
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/bin/agent-loop', ...$argv], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start bin/agent-loop.');
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    }

    /** @return array<string, string> every durable file below .agent-loop, the card board included, with its hash */
    public function snapshot(): array
    {
        return self::snapshotOf($this->root);
    }

    /** @return array<string, string> every file below $root/.agent-loop, the card board included, with its content hash */
    public static function snapshotOf(string $root): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/.agent-loop', RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            $files[substr($file->getPathname(), strlen($root) + 1)] = (string) hash_file('sha256', $file->getPathname());
        }
        ksort($files);

        return $files;
    }

    public function remove(): void
    {
        if (!is_dir($this->root)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    /**
     * An open Run whose Session an agent marked done through agent-session, without the close that writes the Run's
     * verification receipt. The Session is working memory and ends no governed Run (#1482).
     */
    public function sessionDoneWithoutReceipt(): void
    {
        $run = $this->prepareRun();
        $sessions = new SessionStore();
        $sessions->close($sessions->load((new ProjectLayout($this->root))->sessionsRoot(), $run->sessionId), SessionStatus::DONE, 'Marked done without closing the Run.');
    }

    /**
     * Makes the cell root a Git repository with one commit of its current files, so `enter` can bind the standard
     * execution profile to an exact base commit. Opt-in: the cells themselves need no Git.
     */
    public function commitToGit(): void
    {
        foreach ([['init', '--quiet'], ['add', '--all'], ['-c', 'user.name=lifecycle-cell', '-c', 'user.email=lifecycle-cell@example.invalid', 'commit', '--quiet', '--no-gpg-sign', '--message', 'Lifecycle cell']] as $arguments) {
            $output = [];
            exec('git -C ' . escapeshellarg($this->root) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $output, $exit);
            if ($exit !== 0) {
                throw new RuntimeException('git ' . $arguments[0] . ' failed in the lifecycle cell: ' . implode("\n", $output));
            }
        }
    }

    /** A governed Run for the current approved revision, in a new Session. */
    public function prepareRun(): GovernedRun
    {
        $session = (new SessionStore())->create((new ProjectLayout($this->root))->sessionsRoot(), self::TASK, by: self::ACTOR);

        return ManualProfileLifecycleFixture::run($this->root, $this->contract(), $session, (new ProjectLayout($this->root))->learningRoot());
    }

    /**
     * The open Run with passing validation, compiled Recall and an acknowledged `ok` review, its Learning
     * decision recorded: ordinary close would pass.
     */
    public function readyToClose(): void
    {
        $run = $this->prepareRun();
        $contract = $this->contract();
        $snapshot = ImplementationSnapshot::capture($this->root, $contract);
        $session = (new SessionStore())->load((new ProjectLayout($this->root))->sessionsRoot(), $run->sessionId);
        (new ValidationEvidenceStore())->record($session, 1, 'php -l src/Greeter.php', ValidationStatus::PASSED, 0, 10, self::ACTOR, implementationSnapshot: $snapshot->digest);
        $recall = $this->root . '/.agent-loop/recall/' . self::TASK;
        if (!mkdir($recall . '/reviews', 0o775, true) && !is_dir($recall . '/reviews')) {
            throw new RuntimeException('Unable to create the Recall directory.');
        }
        file_put_contents($recall . '/meta.json', json_encode([
            'task_id' => self::TASK,
            'compilation_id' => 'compilation.lifecycle.default',
            'selected_guidance' => [],
            'selected_constraints' => [],
            'output_hashes' => [],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($recall . '/reviews/' . self::TASK . '.blindspots.json', json_encode([
            'version' => 2,
            'task_id' => self::TASK,
            'status' => 'ok',
            'contract_revision' => $contract->revision,
            'implementation_snapshot' => $snapshot->digest,
            'findings' => [],
        ], JSON_THROW_ON_ERROR));
        $service = new WorkflowHumanDecisionService($this->root);
        $service->acknowledgeReview(self::TASK, $this->reviewSha256() ?? throw new RuntimeException('No review report.'), self::ACTOR);
        $service->recordLearning(self::TASK, 'no_durable_learning', self::ACTOR, 'Nothing reusable from this fixture.');
    }

    /**
     * A Run closed by `workflow close`, which archives its card as completed; unless $restoreCard is false, the card is
     * restored for later revisions.
     */
    public function closed(bool $restoreCard = true): void
    {
        $this->readyToClose();
        $outcome = (new WorkflowCloseCommand($this->root))->close(self::TASK, null, null)['outcome'];
        if ($outcome !== 'closed') {
            throw new RuntimeException('The fixture Run did not close: ' . $outcome);
        }
        if ($restoreCard) {
            $this->board(['restore', self::TASK]);
        }
    }

    /** An open Run that a human retired as abandoned through the owner service. */
    public function retiredRun(): void
    {
        $this->prepareRun();
        (new WorkflowHumanDecisionService($this->root))->retireRun(self::TASK, 'abandoned', 'Given up in the fixture.', self::ACTOR);
    }

    /** A new candidate revision planned with `workflow plan --supersede`, as a human would. */
    public function supersede(): void
    {
        [$exit, $output] = $this->cli([
            'workflow', 'plan', self::TASK, '--by', self::ACTOR, '--supersede',
            '--file', 'src/Greeter.php', '--goal', 'Revise the lifecycle cell.', '--validation', 'php -l src/Greeter.php',
        ]);
        if ($exit !== 0) {
            throw new RuntimeException('workflow plan --supersede failed: ' . $output);
        }
    }

    public function supersedeAndApprove(): void
    {
        $this->supersede();
        (new WorkflowHumanDecisionService($this->root))->approveContract(self::TASK, self::ACTOR, $this->contract()->revision);
    }

    /** A superseding candidate, rejected or returned with a change request through the owner service. */
    public function reject(string $kind): void
    {
        $this->supersede();
        $service = new WorkflowHumanDecisionService($this->root);
        $revision = $this->contract()->revision;
        $kind === TaskContract::CHANGE_REQUEST
            ? $service->requestContractChanges(self::TASK, self::ACTOR, $revision, 'Narrow it.')
            : $service->rejectContract(self::TASK, self::ACTOR, $revision, 'Not this.');
    }

    public function retireRejected(): void
    {
        $this->reject(TaskContract::REJECTION);
        $this->retireCurrentRejection();
    }

    /** Retires the current, rejected revision through the owner service (with an open Run, that Run too). */
    public function retireCurrentRejection(): void
    {
        (new WorkflowHumanDecisionService($this->root))->retireRejectedContract(self::TASK, $this->contract()->revision, 'abandoned', 'Ends here.', self::ACTOR);
    }

    /** @param list<string> $arguments */
    private function board(array $arguments): void
    {
        [$exit, $output] = $this->cli(['board', 'card', ...$arguments]);
        if ($exit !== 0) {
            throw new RuntimeException('board card ' . implode(' ', $arguments) . ' failed: ' . $output);
        }
    }
}
