<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\TaskValidity;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowExecutionProfileCommand;
use voku\AgentLoop\Workflow\HumanReviewDiffCollector;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowHumanReviewCommand;
use voku\AgentLoop\Workflow\WorkflowPipelineCommand;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;

/**
 * #1724: with `contract.workspace: "isolated"` committed at the Contract base, `enter` gives the Run its own registered
 * worktree next to the owner checkout, prepares it once, and every pipeline command of the Run works there when
 * `--workspace` is omitted, while the owner checkout and its unrelated changes stay untouched.
 */
final class ExecutionIsolatedWorkspaceTest extends TestCase
{
    private string $parent;
    private string $root;
    private string $base = '';
    private string $log;
    /** Only its git() helper is used; it creates nothing until a Run is entered through it. */
    private VerifyStageRunFixture $fixture;

    protected function setUp(): void
    {
        $this->parent = sys_get_temp_dir() . '/agent-loop-isolated-' . bin2hex(random_bytes(5));
        $this->root = $this->parent . '/project';
        $this->log = $this->parent . '/validation-cwd.log';
        $this->fixture = new VerifyStageRunFixture();
        mkdir($this->root . '/src', 0o775, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->parent));
    }

    public function testAnIsolatedRunWorksInItsOwnWorktreeFromEnterThroughVerify(): void
    {
        $this->commitProject(['workspace' => 'isolated', 'validation' => ['prepare' => ['php prepare.php']]]);
        file_put_contents($this->root . '/unrelated.txt', "another task's uncommitted work\n");
        $ownerBefore = $this->fixture->git($this->root, 'status', '--porcelain');

        $card = $this->plan();
        $location = $card['subject']['workspace']['location'] ?? null;
        self::assertIsString($location);
        self::assertSame(['mode' => 'isolated', 'location' => $location, 'prepare' => ['php prepare.php']], $card['subject']['workspace']);
        self::assertStringStartsWith(realpath($this->parent) . '/project.agent-loop-runs/ISO-1-', $location);
        $text = $this->planText();
        self::assertStringContainsString("Workspace: the Run's own worktree: " . $location, $text);
        self::assertStringContainsString('    - php prepare.php', $text);

        $enter = $this->enter();
        $workspace = $enter['workspace'] ?? null;
        self::assertIsString($workspace, json_encode($enter, JSON_THROW_ON_ERROR));
        self::assertSame(1, preg_match('/^' . preg_quote(substr($location, 0, -strlen('<run>')), '/') . '[0-9a-f]{12}$/', $workspace), $workspace);
        self::assertStringNotContainsString(realpath($this->root) . '/', $workspace . '/', 'the worktree sits outside the owner checkout');
        self::assertStringContainsString('worktree ' . $workspace . "\n", $this->fixture->git($this->root, 'worktree', 'list', '--porcelain') . "\n");
        self::assertSame($this->base, $this->fixture->git($workspace, 'rev-parse', 'HEAD'), 'detached at the Contract base');
        self::assertFileExists($workspace . '/vendor/bin/check', 'enter ran the frozen prepare command in the worktree');
        self::assertFileDoesNotExist($this->root . '/vendor/bin/check');
        $plan = (new ExecutionPlanStore($this->root))->load('ISO-1');
        self::assertSame(['path' => $workspace, 'prepare' => ['php prepare.php']], $plan->workspace);
        self::assertSame($workspace, (new ExecutionPlanStore($this->root))->boundWorkspace('ISO-1'));

        [$exit, $stage] = $this->pipeline(['stage', 'ISO-1']);
        self::assertSame(0, $exit, json_encode($stage, JSON_THROW_ON_ERROR));
        self::assertSame($workspace, $stage['workspace']);
        self::assertStringNotContainsString('<workspace-with', (string) $stage['next_action']);
        // A subagent that gets only the prompt still opens the worktree, not the main checkout.
        $promptLine = "\nWorkspace: " . $workspace . ' (the project files of this Run are in this worktree, not in the main checkout;';
        self::assertStringContainsString($promptLine, (string) $stage['prompt']);
        [$exit] = $this->pipeline(['submit', 'ISO-1', '--outcome', 'completed', '--summary', 'located']);
        self::assertSame(0, $exit);

        file_put_contents($workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$x = 1; }\n");
        [$exit, $refused] = $this->pipeline(['submit', 'ISO-1', '--outcome', 'completed', '--summary', 'built', '--context-id', 'ctx:build', '--workspace=' . $this->root]);
        self::assertSame(1, $exit);
        self::assertStringContainsString('WORKSPACE_BOUND: the isolated Run of ISO-1 works in ' . $workspace, (string) $refused['message']);
        [$exit, $built] = $this->pipeline(['submit', 'ISO-1', '--outcome', 'completed', '--summary', 'built', '--context-id', 'ctx:build']);
        self::assertSame(0, $exit, json_encode($built, JSON_THROW_ON_ERROR));
        $candidate = (new ExecutionGateway($this->root))->projection('ISO-1')->candidateRevision;
        self::assertStringStartsWith('git-tree-v1:' . $this->base . ':', $candidate);

        [$exit, $status] = $this->pipeline(['status', 'ISO-1']);
        self::assertSame(0, $exit, json_encode($status, JSON_THROW_ON_ERROR));
        self::assertSame(['agent-loop pipeline run ISO-1', 'command'], [$status['next_action'], $status['next_action_kind']], 'the deterministic stage needs no workspace to fill in');
        [$exit, $stage] = $this->pipeline(['stage', 'ISO-1']);
        self::assertSame(0, $exit, json_encode($stage, JSON_THROW_ON_ERROR));
        self::assertSame(['agent-loop pipeline run ISO-1', 'command'], [$stage['next_action'], $stage['next_action_kind']]);
        [$exit, $validated] = $this->pipeline(['run', 'ISO-1']);
        self::assertSame(0, $exit, json_encode($validated, JSON_THROW_ON_ERROR));
        [, $review] = $this->pipeline(['stage', 'ISO-1']);
        self::assertStringContainsString($promptLine, (string) $review['prompt']);
        [$exit, $reviewed] = $this->pipeline(['submit', 'ISO-1', '--outcome', 'pass', '--summary', 'reviewed', '--context-id', 'ctx:review', '--artifact', 'src/Foo.php']);
        self::assertSame(0, $exit, json_encode($reviewed, JSON_THROW_ON_ERROR));
        [$exit, $verified] = $this->pipeline(['run', 'ISO-1']);
        self::assertSame(0, $exit, json_encode($verified, JSON_THROW_ON_ERROR));
        self::assertTrue((new ExecutionGateway($this->root))->projection('ISO-1')->complete(), json_encode($verified, JSON_THROW_ON_ERROR));
        $ran = file($this->log, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($ran);
        self::assertSame([$workspace], array_values(array_unique(array_map(static fn (string $cwd): string => (string) realpath($cwd), $ran))), 'candidate validation and verify ran in the worktree, without an export');

        // Every reader that names no workspace compares the bound worktree, not the untouched owner checkout.
        $resumed = (string) ($this->enter()['next_action'] ?? '');
        self::assertStringContainsString('agent-loop finish ISO-1', $resumed);
        self::assertStringNotContainsString('adopt', $resumed, 'enter does not ask to copy the candidate into the owner checkout');
        [$exit, $all] = $this->pipeline(['status', '--all']);
        self::assertSame(0, $exit, json_encode($all, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('candidate_changed', json_encode($all, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('pipeline_owns_candidate', json_encode($all, JSON_THROW_ON_ERROR));
        [, $finish] = $this->capture(fn (): int => (new HostFrontDoorCommand($this->root))->run('finish', ['ISO-1', '--details', '--format=json']));
        $finished = json_decode($finish, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($finished);
        self::assertStringNotContainsString('STALE_CANDIDATE', $finish, 'finish observes the worktree that holds the reviewed candidate');
        self::assertStringContainsString('agent-loop finish ISO-1 --reviewed-report-sha256 ', (string) ($finished['next_action'] ?? ''), 'finish routes the verified Run to the review acknowledgement');

        self::assertSame($ownerBefore, $this->fixture->git($this->root, 'status', '--porcelain'), 'the owner checkout and its unrelated changes are untouched');
        self::assertSame("<?php\nfinal class Foo {}\n", file_get_contents($this->root . '/src/Foo.php'));
    }

    public function testAManualRunFinishesAgainstItsOwnWorktreeWithoutAPipelineCandidate(): void
    {
        $this->commitProject(['workspace' => 'isolated']);
        $this->plan();
        $workspace = $this->enter('manual')['workspace'] ?? null;
        self::assertIsString($workspace);
        file_put_contents($workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$x = 1; }\n");
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo { public int \$unrelated = 2; }\n");
        $ownerBefore = $this->fixture->git($this->root, 'status', '--porcelain');

        [, $finish] = $this->capture(fn (): int => (new HostFrontDoorCommand($this->root))->run('finish', ['ISO-1', '--details', '--format=json']));
        self::assertStringNotContainsString('STALE_CANDIDATE', $finish);
        $ran = file($this->log, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($ran, $finish);
        self::assertSame([$workspace], array_values(array_unique(array_map(static fn (string $cwd): string => (string) realpath($cwd), $ran))), 'finish validates the worktree, not the unrelated owner edit');
        self::assertSame($ownerBefore, $this->fixture->git($this->root, 'status', '--porcelain'));
        self::assertStringContainsString('$unrelated', (string) file_get_contents($this->root . '/src/Foo.php'));

        // finish names the bound worktree in its own follow-up actions; following them is never refused.
        $next = (string) (json_decode($finish, true, 512, JSON_THROW_ON_ERROR)['next_action'] ?? '');
        self::assertStringContainsString("--workspace '" . $workspace . "'", $next, $finish);
        [$exit, $followed] = $this->capture(fn (): int => (new HostFrontDoorCommand($this->root))->run('finish', ['ISO-1', '--details', '--format=json', '--workspace=' . $workspace]));
        self::assertStringNotContainsString('STALE_CANDIDATE', $followed);
        $ran = file($this->log, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($ran, 'exit ' . $exit);
        self::assertSame([$workspace], array_values(array_unique(array_map(static fn (string $cwd): string => (string) realpath($cwd), $ran))));

        [$exit, $refused] = $this->capture(fn (): int => (new HostFrontDoorCommand($this->root))->run('finish', ['ISO-1', '--details', '--format=json', '--workspace=' . $this->root]));
        self::assertSame(1, $exit);
        self::assertStringContainsString('WORKSPACE_BOUND', $refused);

        // Following the chain to the end closes the Run, and finish then says where the uncommitted result lives.
        if (preg_match('/--reviewed-report-sha256 (sha256:[0-9a-f]{64})/', $next, $sha) !== 1) {
            self::fail($next);
        }
        $reviewedSha = $sha[1];
        $this->capture(fn (): int => (new HostFrontDoorCommand($this->root))->run('finish', ['ISO-1', '--format=json', '--reviewed-report-sha256', $reviewedSha, '--by', 'dev', '--workspace=' . $workspace]));
        [$exit, $closed] = $this->capture(fn (): int => (new HostFrontDoorCommand($this->root))->run('finish', ['ISO-1', '--format=json', '--learning', 'no_durable_learning', '--learning-reason', 'nothing reusable', '--by', 'dev', '--workspace=' . $workspace]));
        $payload = json_decode($closed, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        $hostWork = 'the Run worktree ' . $workspace . ' holds the reviewed change, which agent-loop never commits; integrate it, then remove the worktree (git worktree remove ' . escapeshellarg($workspace) . ').';
        self::assertSame([true, ['path' => $workspace, 'host_work' => $hostWork]], [$payload['complete'] ?? null, $payload['isolated_workspace'] ?? null], $closed);
        [, $text] = $this->capture(fn (): int => (new HostFrontDoorCommand($this->root))->run('finish', ['ISO-1']));
        self::assertStringContainsString('Result: ' . $hostWork . "\n", $text);
    }

    /** finish refuses what a quick task changed in the worktree, so enter looks there too, not in the owner checkout. */
    public function testEnterNamesTheWayOutThatFinishNamesForAQuickChangeInTheWorktree(): void
    {
        $this->commitProject(['workspace' => 'isolated']);
        $answer = function (string $command, string ...$arguments): array {
            $payload = json_decode($this->capture(fn (): int => (new HostFrontDoorCommand($this->root))->run($command, ['ISO-1', ...array_values($arguments), '--format=json']))[1], true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);

            return $payload;
        };
        $answer('quick', 'Grow Foo', '--file=src/Foo.php');
        $workspace = $answer('enter')['workspace'] ?? null;
        self::assertIsString($workspace);

        $source = (string) file_get_contents($workspace . '/src/Foo.php');
        foreach (['src/Foo.php' => 'Fast-path line limit exceeded: 70 ', 'src/Stray.php' => 'Fast-path scope violated: modified undeclared file(s): src/Stray.php.'] as $file => $reason) {
            file_put_contents($workspace . '/' . $file, $source . str_repeat("// line\n", 70));
            foreach (['finish', 'enter'] as $command) {
                $payload = $answer($command);
                self::assertStringStartsWith('agent-loop workflow plan ISO-1 --supersede ', $payload['next_action'], $command . ' ' . $file);
                self::assertStringStartsWith($reason, ($payload['blockers'] ?? $payload['warnings'])[0]['message'], $command);
            }
            file_put_contents($workspace . '/src/Foo.php', $source);
        }

        unlink($workspace . '/src/Stray.php');
        file_put_contents($this->root . '/src/Stray.php', $source);
        self::assertStringStartsWith('agent-loop finish ISO-1 ', $answer('enter')['next_action'], 'a file in the owner checkout is not part of the Run');
        self::assertTrue($answer('finish')['complete']);
    }

    /** The task began in a worktree without the changes of the owner checkout, so the page claims nothing about them. */
    public function testTheReviewPageOfAnIsolatedQuickRunDoesNotCallOwnerChangesEarlierOnes(): void
    {
        $this->commitProject(['workspace' => 'isolated']);
        file_put_contents($this->root . '/src/Stray.php', "<?php\n");
        [$exit, $output] = $this->capture(fn (): int => (new HostFrontDoorCommand($this->root))->run('quick', ['ISO-1', 'Grow Foo', '--file=src/Foo.php', '--format=json']));
        self::assertSame(0, $exit, $output);
        $workspace = (new ExecutionPlanStore($this->root))->boundWorkspace('ISO-1');
        self::assertIsString($workspace);
        self::assertFileExists($this->root . '/.agent-loop/runs/ISO-1/fast-path-scope-baseline.json');
        $page = fn (): string => (new WorkflowHumanReviewCommand($this->root))->render('ISO-1');
        self::assertStringNotContainsString('Already changed before this task', $page());

        file_put_contents($workspace . '/src/Foo.php', "// grown\n", FILE_APPEND);
        [$exit, $output] = $this->capture(fn (): int => (new HostFrontDoorCommand($this->root))->run('finish', ['ISO-1', '--format=json']));
        self::assertSame(0, $exit, $output);
        self::assertNull((new ExecutionPlanStore($this->root))->boundWorkspace('ISO-1'), 'a closed Run no longer claims its worktree');
        self::assertStringNotContainsString('Already changed before this task', $page());

        file_put_contents((new ExecutionPlanStore($this->root))->path('ISO-1'), '{');
        $contract = (new TaskContractStore($this->root))->load('ISO-1');
        self::assertStringContainsString('execution plan', (string) (new HumanReviewDiffCollector($this->root))->collect($contract)->unavailableReason);
    }

    /** Approving a new revision starts an empty worktree. Neither the approval nor `enter` said where the work so far is. */
    public function testANewRevisionSaysWhereTheWorkOfTheEarlierOneStays(): void
    {
        $this->commitProject(['workspace' => 'isolated']);
        $this->plan();
        $first = $this->enter('manual')['workspace'] ?? null;
        self::assertIsString($first);
        $supersede = function (int $revision): string {
            [$exit, $output] = $this->capture(fn (): int => (new WorkflowPlanCommand($this->root))->run(['ISO-1', '--supersede', '--by', 'planner', '--add-scope', 'src/Bar' . $revision . '.php']));
            self::assertSame(0, $exit, $output);

            return (string) preg_replace('/\s+/', ' ', $output);
        };
        $approveAndEnter = function (int $revision): array {
            [$exit, $output] = $this->capture(fn (): int => (new WorkflowApproveCommand($this->root))->run(['ISO-1', '--revision', (string) $revision, '--by', 'approver']));
            self::assertSame(0, $exit, $output);

            return $this->enter();
        };
        $warned = static fn (array $enter): array => array_values(array_filter(
            is_array($enter['warnings'] ?? null) ? $enter['warnings'] : [],
            static fn (mixed $warning): bool => is_array($warning) && ($warning['code'] ?? null) === 'enter.earlier_worktree_holds_work',
        ));

        // Nothing was changed yet, so nothing stays behind.
        self::assertStringNotContainsString('starts without the changes', $supersede(2));
        $second = $approveAndEnter(2);
        $secondPath = $second['workspace'] ?? null;
        self::assertIsString($secondPath);
        self::assertNotSame($first, $secondPath);
        self::assertSame([], $warned($second));

        file_put_contents($secondPath . '/src/Foo.php', "// work of revision 2\n", FILE_APPEND);
        self::assertStringContainsString('Revision 3 starts without the changes made under revision 2; they stay in its worktree ' . $secondPath . '.', $supersede(3));
        $third = $approveAndEnter(3);
        $thirdPath = $third['workspace'] ?? null;
        self::assertIsString($thirdPath);
        self::assertStringNotContainsString('work of revision 2', (string) file_get_contents($thirdPath . '/src/Foo.php'));
        self::assertSame([[
            'code' => 'enter.earlier_worktree_holds_work',
            'owner' => 'agent-loop',
            'message' => 'An earlier Run of this task left changes in ' . $secondPath . '. This Run started without them: take over what the approved Contract still needs.',
        ]], $warned($third));
        self::assertStringContainsString('left changes in ' . $secondPath, $this->capture(fn (): int => (new HostFrontDoorCommand($this->root))->run('enter', ['ISO-1']))[1]);

        // A commit in the worktree is work too, and once this Run has work of its own the hint has done its job.
        $this->fixture->git($secondPath, 'commit', '-qam', 'work');
        self::assertCount(1, $warned($this->enter()));
        file_put_contents($thirdPath . '/src/Foo.php', "// taken over\n", FILE_APPEND);
        self::assertSame([], $warned($this->enter()));
    }

    public function testResumeFailsClosedWhenTheBoundWorktreeIsGoneAndEnterNeverOverwritesADirectory(): void
    {
        $this->commitProject(['workspace' => 'isolated']);
        $this->plan();
        $workspace = $this->enter()['workspace'] ?? null;
        self::assertIsString($workspace);

        $this->fixture->git($this->root, 'worktree', 'remove', '--force', $workspace);
        [$exit, $stage] = $this->pipeline(['stage', 'ISO-1']);
        self::assertSame(1, $exit);
        self::assertMatchesRegularExpression('/STALE_CANDIDATE|CANDIDATE_MISMATCH/', (string) $stage['message']);

        $this->enter();
        self::assertSame($this->base, $this->fixture->git($workspace, 'rev-parse', 'HEAD'), 'enter creates a removed worktree again at the base');
        [$exit] = $this->pipeline(['stage', 'ISO-1']);
        self::assertSame(0, $exit);

        $this->fixture->git($this->root, 'worktree', 'remove', '--force', $workspace);
        mkdir($workspace, 0o775, true);
        file_put_contents($workspace . '/keep.txt', 'not a worktree');
        $enter = $this->enter();
        self::assertStringContainsString('STALE_CANDIDATE', json_encode($enter['blockers'] ?? [], JSON_THROW_ON_ERROR));
        self::assertSame('not a worktree', file_get_contents($workspace . '/keep.txt'), 'enter never replaces what is at the bound path');
    }

    /** While a human has to decide whether the task goes on, enter prepares nothing for it (#1868). */
    public function testEnterCreatesNoRemovedWorktreeAgainWhileTheTaskWaitsForADecision(): void
    {
        $this->commitProject(['workspace' => 'isolated']);
        $this->plan();
        $workspace = $this->enter()['workspace'] ?? null;
        self::assertIsString($workspace);
        $this->fixture->git($this->root, 'worktree', 'remove', '--force', $workspace);

        // A board that names this task but not its card, and no record that the task began without a board.
        unlink($this->root . '/.agent-loop/contracts/ISO-1/board-link.json');
        mkdir($this->root . '/.agent-loop/todo/cards', 0o775, true);
        $config = $this->root . '/.agent-loop/todo/kanban.config.json';
        file_put_contents($config, json_encode([
            'projectPrefix' => 'ISO',
            'cardDirectory' => 'todo/cards',
            'archiveDirectory' => 'todo/archive',
            'lanes' => ['READY', 'DOING'],
            'transitions' => ['READY' => ['DOING'], 'DOING' => ['READY']],
            'requiredFieldsByLane' => ['READY' => ['taskBrief']],
        ], JSON_THROW_ON_ERROR));
        self::assertSame([TaskValidity::CARD_MISSING], array_column($this->enter()['blockers'] ?? [], 'code'));
        self::assertDirectoryDoesNotExist($workspace);

        unlink($config);
        $this->enter();
        self::assertDirectoryExists($workspace);
    }

    public function testAFailingPrepareCommandFailsEnterAndEnterRetriesItInTheSameWorktree(): void
    {
        $this->commitProject(['workspace' => 'isolated', 'validation' => ['prepare' => ['php -r "echo \'no deps\'; exit(3);"']]]);
        $this->plan();
        $enter = $this->enter();
        $blockers = json_encode($enter['blockers'] ?? [], JSON_THROW_ON_ERROR);
        self::assertStringContainsString('WORKSPACE_PREPARE_FAILED', $blockers);
        self::assertStringContainsString('exited 3', $blockers);
        self::assertStringContainsString('no deps', $blockers);
        $workspace = (new ExecutionPlanStore($this->root))->boundWorkspace('ISO-1');
        self::assertIsString($workspace);
        file_put_contents($workspace . '/src/Foo.php', "<?php\n// kept\n");

        $again = json_encode($this->enter()['blockers'] ?? [], JSON_THROW_ON_ERROR);
        self::assertStringContainsString('WORKSPACE_PREPARE_FAILED', $again, 'enter retries prepare');
        self::assertSame("<?php\n// kept\n", file_get_contents($workspace . '/src/Foo.php'), 'in the same worktree, edits kept');
    }

    public function testPrepareOutputGitDoesNotIgnoreFailsEnterUntilItIsIgnored(): void
    {
        $this->commitProject(['workspace' => 'isolated', 'validation' => ['prepare' => ['php -r "file_put_contents(\'generated.lock\', \'x\');"']]]);
        $this->plan();
        $blockers = json_encode($this->enter()['blockers'] ?? [], JSON_THROW_ON_ERROR);
        self::assertStringContainsString('WORKSPACE_PREPARE_DIRTY', $blockers);
        self::assertStringContainsString('generated.lock', $blockers);
        $workspace = (new ExecutionPlanStore($this->root))->boundWorkspace('ISO-1');
        self::assertIsString($workspace);
        self::assertFileDoesNotExist((new \voku\AgentLoop\ProjectLayout($this->root))->runChildFile('ISO-1', 'isolated-workspace-prepared'));
        $retried = json_encode($this->enter()['blockers'] ?? [], JSON_THROW_ON_ERROR);
        self::assertStringContainsString('WORKSPACE_PREPARE_DIRTY', $retried, 'a retry with the residue still there fails again');
        self::assertStringContainsString('generated.lock', $retried);

        file_put_contents($this->fixture->git($workspace, 'rev-parse', '--path-format=absolute', '--git-path', 'info/exclude'), "generated.lock\n", FILE_APPEND);
        $enter = $this->enter();
        self::assertArrayNotHasKey('blockers', $enter, json_encode($enter, JSON_THROW_ON_ERROR));
        self::assertSame($workspace, $enter['workspace'] ?? null, 'enter retried prepare in the same worktree');
    }

    public function testTheTextNamesWhereToWorkAndARetiredRunNoLongerClaimsItsWorktree(): void
    {
        $this->commitProject(['workspace' => 'isolated']);
        $this->plan();
        $workspace = $this->enter()['workspace'] ?? null;
        self::assertIsString($workspace);
        $where = "(this Run's own worktree: make every edit and run the project's commands there; run agent-loop itself from this checkout)";
        self::assertStringContainsString('Workspace: ' . $workspace . ' ' . $where, $this->capture(fn (): int => (new HostFrontDoorCommand($this->root))->run('enter', ['ISO-1']))[1]);
        self::assertStringContainsString('Workspace: ' . $workspace . ' ' . $where, $this->capture(fn (): int => (new WorkflowPipelineCommand($this->root))->run(['stage', 'ISO-1']))[1]);
        $this->capture(fn (): int => (new \voku\AgentLoop\Workflow\WorkflowRetireCommand($this->root))->run(['ISO-1', '--status', 'abandoned', '--reason', 'not needed', '--by', 'approver']));
        $this->fixture->git($this->root, 'worktree', 'remove', '--force', $workspace);

        self::assertNull((new ExecutionPlanStore($this->root))->boundWorkspace('ISO-1'));
        [, $status] = $this->pipeline(['status', 'ISO-1']);
        self::assertStringNotContainsString('STALE_CANDIDATE', json_encode($status, JSON_THROW_ON_ERROR));
        $enter = $this->enter();
        self::assertArrayNotHasKey('workspace', $enter, 'enter names no deleted worktree');
        self::assertDirectoryDoesNotExist($workspace, 'and does not create it again for the retired Run');
    }

    public function testAProjectRootThatIsALinkedWorktreeGetsNoNestedWorktree(): void
    {
        $this->commitProject(['workspace' => 'isolated']);
        $linked = $this->parent . '/runner-worktree';
        $this->fixture->git($this->root, 'worktree', 'add', '-q', '--detach', $linked, $this->base);
        $main = $this->root;
        $this->root = $linked;
        try {
            $card = $this->plan();
            self::assertStringContainsString('already a linked worktree', (string) ($card['subject']['workspace']['location'] ?? ''));
            $enter = $this->enter();
            self::assertArrayNotHasKey('workspace', $enter);
            self::assertNull((new ExecutionPlanStore($linked))->load('ISO-1')->workspace);
            self::assertDirectoryDoesNotExist($this->parent . '/runner-worktree.agent-loop-runs');
        } finally {
            $this->root = $main;
        }
    }

    public function testASharedUnconfiguredOrUnreadablePolicyKeepsTheRunInTheOwnerCheckout(): void
    {
        foreach ([[], ['workspace' => 'shared'], ['workspace' => 'yes']] as $index => $contract) {
            if ($index > 0) {
                exec('rm -rf ' . escapeshellarg($this->parent));
                mkdir($this->root . '/src', 0o775, true);
            }
            $this->commitProject($contract);
            $card = $this->plan();
            self::assertArrayNotHasKey('workspace', $card['subject']);
            if ($contract === ['workspace' => 'yes']) {
                self::assertStringContainsString('contract.workspace in .agent-loop/init.json at ' . $this->base . ' must be "shared" or "isolated"', (string) $card['subject']['workspace_error']);
            } else {
                self::assertArrayNotHasKey('workspace_error', $card['subject']);
            }
            $enter = $this->enter();
            self::assertArrayNotHasKey('workspace', $enter);
            $planJson = file_get_contents((new ExecutionPlanStore($this->root))->path('ISO-1'));
            self::assertIsString($planJson);
            self::assertArrayNotHasKey('workspace', json_decode($planJson, true, 512, JSON_THROW_ON_ERROR), 'the plan keeps its bytes');
            self::assertNull((new ExecutionPlanStore($this->root))->boundWorkspace('ISO-1'));
            self::assertStringNotContainsString("\nWorkspace: ", (string) $this->pipeline(['stage', 'ISO-1'])[1]['prompt']);
            self::assertDirectoryDoesNotExist($this->root . '.agent-loop-runs');
        }
    }

    /** @param array<string, mixed> $contract the committed `contract` section */
    private function commitProject(array $contract): void
    {
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/*\n!/.agent-loop/init.json\n/vendor/\n");
        file_put_contents($this->root . '/prepare.php', "<?php\nmkdir('vendor/bin', 0o775, true);\nfile_put_contents('vendor/bin/check', \"#!/bin/sh\\nexit 0\\n\");\n");
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode($contract === [] ? new \stdClass() : ['contract' => $contract], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        $this->fixture->git($this->root, 'init', '-q');
        $this->fixture->git($this->root, 'config', 'user.email', 'x@y.test');
        $this->fixture->git($this->root, 'config', 'user.name', 'X');
        $this->fixture->git($this->root, 'add', '.');
        $this->fixture->git($this->root, 'commit', '-qm', 'base');
        $this->base = $this->fixture->git($this->root, 'rev-parse', 'HEAD');
    }

    /** @return array<string, mixed> the approval card of the planned Contract */
    private function plan(): array
    {
        $validation = 'php -r ' . escapeshellarg('file_put_contents(' . var_export($this->log, true) . ', getcwd() . "\n", FILE_APPEND);');
        [$exit, $output] = $this->capture(fn (): int => (new WorkflowPlanCommand($this->root))->run([
            'ISO-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Change Foo.', '--validation', $validation,
            '--base-commit', $this->base, '--details', '--format=json',
        ]));
        self::assertSame(0, $exit, $output);
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        $card = $payload['human_decision']['card'] ?? null;
        self::assertIsArray($card, $output);

        return $card;
    }

    private function planText(): string
    {
        $contract = (new \voku\AgentLoop\Workflow\TaskContractStore($this->root))->load('ISO-1');
        $card = \voku\AgentLoop\Workflow\WorkflowDecisionCardFactory::forRoot($this->root)
            ->contractApproval(new \voku\AgentLoop\Workflow\WorkflowContractApprovalPresentation($contract, null, 'approve', $this->base));

        return (new \voku\AgentLoop\Workflow\WorkflowHumanDecisionTextRenderer($this->root))->renderCard($card, MessageCatalog::forLanguage('en'));
    }

    /** @return array<string, mixed> */
    private function enter(string $profile = 'surgical'): array
    {
        if ((new \voku\AgentLoop\Workflow\TaskContractStore($this->root))->load('ISO-1')->status !== \voku\AgentLoop\Workflow\TaskContract::APPROVED) {
            $this->capture(fn (): int => (new WorkflowApproveCommand($this->root))->run(['ISO-1', '--revision', '1', '--by', 'approver']));
            $this->capture(fn (): int => (new WorkflowExecutionProfileCommand($this->root))->run(['ISO-1', '--profile', $profile, '--by', 'approver']));
        }
        [$exit, $output] = $this->capture(fn (): int => (new HostFrontDoorCommand($this->root))->run('enter', ['ISO-1', '--details', '--format=json']));
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload, $output . ' (exit ' . $exit . ')');

        return $payload;
    }

    /**
     * @param list<string> $arguments
     * @return array{0: int, 1: array<string, mixed>}
     */
    private function pipeline(array $arguments): array
    {
        [$exit, $output] = $this->capture(fn (): int => (new WorkflowPipelineCommand($this->root))->run([...$arguments, '--format=json']));
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload, $output);

        return [$exit, $payload];
    }

    /** @return array{0: int, 1: string} */
    private function capture(callable $command): array
    {
        $level = ob_get_level();
        ob_start();
        try {
            $exit = $command();
            $output = (string) ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
        self::assertIsInt($exit);

        return [$exit, $output];
    }
}
