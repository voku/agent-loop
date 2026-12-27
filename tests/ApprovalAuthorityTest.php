<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Workflow\ContractApprovalPolicy;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\ReviewAcknowledgementStore;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowCli;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionService;
use voku\AgentLoop\Workflow\WorkflowReviewReportReader;

/**
 * `.agent-loop/init.json` decides who approves a Contract. So an approval that no human gave (`quick`, `--delegated`)
 * never reaches that file: not under another name, and not by a change while the task runs. Every case uses a real Git
 * project and the real commands.
 */
final class ApprovalAuthorityTest extends TestCase
{
    private const string TASK = 'T-1';
    private const string SHOWS_WORKING_TREE = 'git diff --text HEAD:./.agent-loop/init.json .agent-loop/init.json';
    private const string HUMAN = '{"contract":{"approval":"human"}}';
    private const string DELEGATED = '{"contract":{"approval":"delegated"}}';
    private const string DELEGATED_WITHOUT_REVIEW = '{"contract":{"approval":"delegated"},"review":{"documentation_paths":["src/**"]}}';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-authority-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . '/src/data.json', "{}\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/*\n!/.agent-loop/init.json\n");
        $this->git('init', '-q');
        $this->git('config', 'user.email', 'f@e.invalid');
        $this->git('config', 'user.name', 'f');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root) . ' ' . escapeshellarg($this->root . '-clean') . ' ' . escapeshellarg($this->root . '.agent-loop-runs'));
    }

    /** @return array<string, array{string}> */
    public static function namesOfTheConfig(): array
    {
        return [
            'its own name' => [ProjectLayout::CONFIG_RELATIVE],
            'leading ./' => ['./' . ProjectLayout::CONFIG_RELATIVE],
            'symbolic link' => ['src/link.json'],
            'symbolic link to a link' => ['src/chain.json'],
            'linked directory' => ['cfg/init.json'],
            'hard link' => ['src/hard.json'],
        ];
    }

    #[DataProvider('namesOfTheConfig')]
    public function testQuickNeverApprovesTheConfig(string $name): void
    {
        $this->commitConfigAndItsLinks(self::HUMAN);

        [$exit, $answer] = $this->quick($name);

        self::assertSame(1, $exit);
        self::assertStringStartsWith('FAST_PATH_CONFIG_REFUSED: .agent-loop/init.json decides who approves a Contract', $answer['error']['message']);
        self::assertStringContainsString('agent-loop workflow plan T-1 --by <actor> --goal <goal> --file .agent-loop/init.json --validation <command>', $answer['error']['message']);
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/contracts/T-1', 'nothing is left that blocks the standard Contract');
    }

    public function testQuickNeverApprovesTheConfigThroughAParentDirectory(): void
    {
        $this->commitConfigAndItsLinks(self::HUMAN);

        [$exit, $answer] = $this->quick('src/../.agent-loop/init.json');

        self::assertSame(1, $exit);
        self::assertStringStartsWith('FAST_PATH_CONFIG_REFUSED', $answer['error']['message']);
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/contracts/T-1');
    }

    #[DataProvider('namesOfTheConfig')]
    public function testADelegatedApprovalNeverCoversTheConfig(string $name): void
    {
        $this->commitConfigAndItsLinks(self::DELEGATED);
        $this->plan($name);

        [$exit, $output] = $this->workflow('approve', self::TASK, '--revision', '1', '--delegated', '--by', 'claude', '--format=json');

        self::assertSame(1, $exit);
        self::assertStringContainsString('DELEGATED_APPROVAL_REFUSED (config_in_scope)', $output);
        self::assertSame('candidate', $this->contract()['status']);
    }

    public function testADelegatedApprovalNeverCoversALinkedDirectoryWithTheConfig(): void
    {
        $this->commitConfigAndItsLinks(self::DELEGATED);
        $this->plan('cfg');

        [$exit, $output] = $this->workflow('approve', self::TASK, '--revision', '1', '--delegated', '--by', 'claude', '--format=json');

        self::assertSame(1, $exit);
        self::assertStringContainsString('DELEGATED_APPROVAL_REFUSED (config_in_scope)', $output);
    }

    public function testALinkThatReplacesTheFileAfterPlanningIsSeenAtApproval(): void
    {
        $this->commit(self::DELEGATED);
        $plan = $this->plan('src/data.json');
        self::assertSame('command_template', $plan['next_action_kind'], 'the agent may approve the plain file');
        $this->replaceByLink('src/data.json', '../.agent-loop/init.json');

        [$exit, $output] = $this->workflow('approve', self::TASK, '--revision', '1', '--delegated', '--by', 'claude', '--format=json');

        self::assertSame(1, $exit);
        self::assertStringContainsString('DELEGATED_APPROVAL_REFUSED (config_in_scope)', $output);
    }

    public function testAFastPathContractThatQuickDidNotCreateNeverCoversTheConfig(): void
    {
        $this->commit(self::HUMAN);
        $this->plan(ProjectLayout::CONFIG_RELATIVE, '--tag', 'fast_path');

        [$exit, $output] = $this->workflow('approve', self::TASK, '--revision', '1', '--by', 'lars', '--format=json');

        self::assertSame(1, $exit);
        self::assertStringContainsString('FAST_PATH_CONFIG_REFUSED', $output);
        self::assertSame('candidate', $this->contract()['status']);
    }

    /** @return iterable<string, array{string, callable(self): void}> */
    public static function configChangesDuringTheTask(): iterable
    {
        $edit = static fn (self $test) => $test->write(ProjectLayout::CONFIG_RELATIVE, self::DELEGATED_WITHOUT_REVIEW);
        $changes = [
            'edited' => $edit,
            'committed' => static function (self $test) use ($edit): void {
                $edit($test);
                $test->commitAll();
            },
            'committed and put back in the working tree' => static function (self $test) use ($edit): void {
                $before = (string) file_get_contents($test->root . '/' . ProjectLayout::CONFIG_RELATIVE);
                $edit($test);
                $test->commitAll();
                $test->write(ProjectLayout::CONFIG_RELATIVE, $before);
            },
            'replaced by a link to the approved file' => static function (self $test): void {
                $test->write('src/data.json', (string) file_get_contents($test->root . '/' . ProjectLayout::CONFIG_RELATIVE));
                $test->replaceByLink(ProjectLayout::CONFIG_RELATIVE, '../src/data.json');
            },
            'edited through the approved file' => static function (self $test): void {
                unlink($test->root . '/src/data.json');
                link($test->root . '/' . ProjectLayout::CONFIG_RELATIVE, $test->root . '/src/data.json');
                $test->write('src/data.json', self::DELEGATED_WITHOUT_REVIEW);
            },
            'moved over the approved file' => static function (self $test) use ($edit): void {
                $test->git('mv', '-f', ProjectLayout::CONFIG_RELATIVE, 'src/data.json');
                $edit($test);
            },
            'deleted' => static function (self $test): void {
                unlink($test->root . '/' . ProjectLayout::CONFIG_RELATIVE);
            },
        ];
        foreach (['quick', 'delegated'] as $approval) {
            foreach ($changes as $name => $change) {
                yield $approval . ': ' . $name => [$approval, $change];
            }
        }
    }

    /** @param callable(self): void $change */
    #[DataProvider('configChangesDuringTheTask')]
    public function testARunWithoutAHumanDoesNotCloseOnceTheConfigChanged(string $approval, callable $change): void
    {
        $this->startRunApprovedBy($approval);
        $this->write('src/data.json', "{\"a\": 1}\n");
        $change($this);

        [, $answer] = $this->finish();
        self::assertNotSame('complete', $answer['state']);
        self::assertStringContainsString(ProjectLayout::CONFIG_RELATIVE, $answer['next_action']);

        // Accepting the risk is no decision about the file.
        [$exit, $output] = $this->workflow('close', self::TASK, '--status', 'done', '--accept-risk', 'fine', '--accept-risk-by', 'claude', '--format=json');
        $close = $this->decode($output);
        self::assertSame([1, 'approval_authority'], [$exit, $close['non_waivable_failures'][0]['gate']]);
        self::assertStringStartsWith('.agent-loop/init.json changed after Contract revision 1 was approved (in ', $close['error']);
        self::assertStringEndsWith('Accepted risk does not replace that decision; session was not closed.', $close['error']);
        self::assertSame(['agent-loop workflow status T-1 --format=json', 'command'], [$close['next_action'], $close['next_action_kind']]);
        $status = $this->decode($this->workflow('status', self::TASK, '--format=json')[1]);
        self::assertSame('blocked', $status['state']);
    }

    /** @return array<string, array{string}> */
    public static function approvalsWithoutAHuman(): array
    {
        return ['quick' => ['quick'], 'delegated' => ['delegated']];
    }

    #[DataProvider('approvalsWithoutAHuman')]
    public function testARunGoesOnOnceTheChangeIsUndone(string $approval): void
    {
        $config = $this->startRunApprovedBy($approval);
        $this->write('src/data.json', "{\"a\": 1}\n");
        $this->write(ProjectLayout::CONFIG_RELATIVE, self::DELEGATED_WITHOUT_REVIEW);
        self::assertSame('blocked', $this->finish()[1]['state']);

        $this->write(ProjectLayout::CONFIG_RELATIVE, $config);

        self::assertSame('complete', $this->finishWithReviewAndLearning()['state']);
    }

    #[DataProvider('approvalsWithoutAHuman')]
    public function testANamedHumanCanApproveTheChangeWithThePrintedCommand(string $approval): void
    {
        $this->startRunApprovedBy($approval);
        $this->write('src/data.json', "{\"a\": 1}\n");
        $this->write(ProjectLayout::CONFIG_RELATIVE, self::DELEGATED_WITHOUT_REVIEW);
        self::assertStringContainsString('Keep the change: For example when a merge brought it in. Plan a revision that has the file in its scope. A named human then approves it.', (string) preg_replace('/\s+/', ' ', $this->frontDoor('finish', self::TASK)[1]));
        $answer = $this->finish()[1];
        self::assertSame(['blocked', 'decision_required'], [$answer['state'], $answer['next_action_kind']]);
        self::assertStringEndsWith('let a named human approve a revision with that file: agent-loop workflow plan T-1 --supersede --add-scope .agent-loop/init.json --by <actor>.', $answer['next_action']);

        $this->addScope(ProjectLayout::CONFIG_RELATIVE);
        self::assertSame('candidate', $this->contract()['status'], 'no earlier approval covers the file');
        self::assertStringContainsString('.agent-loop/init.json changed after the previous revision was approved. It decides who approves a Contract. Your approval accepts the file as it is now. Changed in the working tree. Show it: git diff ', (string) preg_replace('/\s+/', ' ', $this->frontDoor('enter', self::TASK)[1]));
        [$exit] = $this->workflow('explain', self::TASK, '--card');
        self::assertSame(0, $exit);
        $pages = glob($this->root . '/.agent-loop/explanations/T-1/*.html') ?: [];
        self::assertCount(1, $pages);
        $page = html_entity_decode((string) file_get_contents($pages[0]));
        self::assertStringContainsString('Your approval accepts the file as it is now.', $page);
        self::assertStringContainsString('Changed in the working tree. Show it: git diff ', $page);
        $this->approve('--by', 'lars', revision: '2');

        self::assertSame('complete', $this->finishWithReviewAndLearning()['state']);
    }

    #[DataProvider('approvalsWithoutAHuman')]
    public function testAStoredReviewReportDoesNotHideTheQuestionAboutTheConfig(string $approval): void
    {
        $this->startRunApprovedBy($approval);
        $this->write('src/data.json', "{\"a\": 1}\n");
        // Not ready yet, so finish stores a review report that a person could acknowledge.
        $this->write('src/other.json', "{}\n");
        self::assertSame('incomplete', $this->finish()[1]['state']);
        $this->write(ProjectLayout::CONFIG_RELATIVE, self::DELEGATED_WITHOUT_REVIEW);

        $decision = $this->assertConfigDecisionAcrossConsumers();

        self::assertSame('human_authority', $decision['type']);
        self::assertSame(
            [
                'undo_config_change' => null,
                'supersede' => 'agent-loop workflow plan T-1 --supersede --add-scope .agent-loop/init.json --by <actor>',
                'stop' => null,
            ],
            array_column($decision['card']['choices'], 'command', 'id'),
        );
        self::assertSame(['Changed in the working tree. Show it: ' . self::SHOWS_WORKING_TREE], $decision['card']['why_now']['changes']);
        $decisions = new WorkflowHumanDecisionService($this->root);

        // Whoever answers the earlier question anyway gets the open one, and nothing is recorded.
        $report = (new WorkflowReviewReportReader($this->root))->read('T-1')['sha256'];
        self::assertIsString($report);
        foreach ([
            'your review acknowledgement, your Learning decision' => ['--reviewed-report-sha256', $report, '--learning', 'no_durable_learning', '--by', 'lars'],
            'your Learning decision' => ['--finding', 'finding.1', '--by', 'lars'],
        ] as $answers => $answer) {
            [$exit, $refused] = $this->finish('--details', ...$answer);
            $message = 'Not recorded: ' . $answers . '. Another step comes first. Give the answer again after it if it still applies.';
            self::assertSame([2, 'refused', $message], [$exit, $refused['mutation_status'], $refused['error']['message'] ?? null]);
            self::assertStringContainsString($message, (string) preg_replace('/\s+/', ' ', $this->frontDoor('finish', self::TASK, ...$answer)[1]));
            self::assertSame($decision['card']['question'], $refused['human_decision']['card']['question']);
            self::assertSame($decision['card']['choices'], $refused['human_decision']['card']['choices']);
        }
        self::assertNull((new ReviewAcknowledgementStore($this->root))->find('T-1'));
        try {
            $decisions->acknowledgeReview('T-1', $report, 'lars');
            self::fail('The acknowledgement was recorded.');
        } catch (RuntimeException $exception) {
            self::assertStringStartsWith('Another decision comes first; nothing was written. .agent-loop/init.json changed', $exception->getMessage());
        }
    }

    /**
     * What happens to the file before and after the approval; the lines of the card, where %s is the base commit; and
     * what the commands on it print, all together.
     *
     * @return array<string, array{callable(self): void, callable(self): void, list<string>, list<string>}>
     */
    public static function changesAndWhatTheCardShows(): array
    {
        $nothing = static function (self $test): void {
        };
        $write = static fn (string $content): callable => static fn (self $test) => $test->write(ProjectLayout::CONFIG_RELATIVE, $content);
        $commit = 'Changed in a commit. Show it: git diff --text %s HEAD -- .agent-loop/init.json';
        $show = 'git show HEAD:./.agent-loop/init.json';
        $earlier = 'The comparison can also show what was changed before the approval.';
        $workingTree = 'Changed in the working tree. Show it: ' . self::SHOWS_WORKING_TREE;
        $harmless = '{"contract":{"approval":"human"},"x":1}';

        return [
            'committed, and the working tree looks harmless' => [$nothing, static function (self $test) use ($harmless): void {
                $test->commit(self::DELEGATED);
                $test->write(ProjectLayout::CONFIG_RELATIVE, $harmless);
            }, [$commit, $workingTree], ['+' . self::DELEGATED, '+' . $harmless]],
            'committed and put back in the working tree' => [$nothing, static function (self $test): void {
                $test->commit(self::DELEGATED);
                $test->write(ProjectLayout::CONFIG_RELATIVE, self::HUMAN);
            }, [$commit], ['+' . self::DELEGATED]],
            'committed only' => [$nothing, static fn (self $test) => $test->commit(self::DELEGATED), [$commit], ['+' . self::DELEGATED]],
            'edited before the approval, then committed and put back' => [$write($harmless), static function (self $test): void {
                $test->commit(self::DELEGATED);
                $test->write(ProjectLayout::CONFIG_RELATIVE, self::HUMAN);
            }, [$commit, $workingTree, $earlier], ['+' . self::DELEGATED, '+' . self::HUMAN]],
            'edited before the approval and committed with another edit' => [$write($harmless), static fn (self $test) => $test->commit(self::DELEGATED), [$commit, $earlier], ['+' . self::DELEGATED]],
            'edited before the approval and put back' => [$write($harmless), $write(self::HUMAN), [
                'Changed in the working tree. The file is again as in the current commit; at the approval it was different. It holds now: ' . $show,
            ], [self::HUMAN]],
            'edited before the approval and again after it' => [$write($harmless), $write(self::DELEGATED), [
                $workingTree, $earlier,
            ], ['+' . self::DELEGATED]],
            'hidden from git status' => [$nothing, static function (self $test): void {
                $test->git('update-index', '--skip-worktree', ProjectLayout::CONFIG_RELATIVE);
                $test->write(ProjectLayout::CONFIG_RELATIVE, self::DELEGATED);
            }, [$workingTree], ['+' . self::DELEGATED]],
            'deleted, and hidden from git status' => [$nothing, static function (self $test): void {
                $test->git('update-index', '--skip-worktree', ProjectLayout::CONFIG_RELATIVE);
                unlink($test->root . '/' . ProjectLayout::CONFIG_RELATIVE);
            }, ['Changed in the working tree. The file is deleted. The current commit holds: ' . $show], [self::HUMAN]],
            'a committed link whose target changed again' => [$nothing, static function (self $test): void {
                $test->replaceByLink(ProjectLayout::CONFIG_RELATIVE, '../src/data.json');
                $test->commitAll();
                $test->write('src/data.json', self::DELEGATED);
            }, [$commit, 'Changed in the working tree. The file is a link to ../src/data.json: look at that file, too.'], ['+../src/data.json']],
            'no diff for JSON files' => [static function (self $test): void {
                $test->write('.gitattributes', "*.json -diff\n");
                $test->commitAll();
            }, $write(self::DELEGATED), [$workingTree], ['+' . self::DELEGATED]],
            'removed from Git, but still there' => [$nothing, static function (self $test): void {
                $test->git('rm', '-q', '--cached', ProjectLayout::CONFIG_RELATIVE);
                $test->git('commit', '-qm', 'remove');
                $test->write(ProjectLayout::CONFIG_RELATIVE, self::DELEGATED);
            }, [$commit, 'Changed in the working tree. Git cannot show it: the current commit does not have the file.'], ['-' . self::HUMAN]],
        ];
    }

    /**
     * @param callable(self): void $before
     * @param callable(self): void $after
     * @param list<string> $lines
     * @param list<string> $printed
     */
    #[DataProvider('changesAndWhatTheCardShows')]
    public function testTheCardShowsEveryPlaceThatChanged(callable $before, callable $after, array $lines, array $printed): void
    {
        $this->commit(self::HUMAN);
        $before($this);
        $this->startRunApprovedBy('quick', commit: false);
        $after($this);

        $decision = $this->finish('--details')[1]['human_decision'];

        $base = $this->contract()['base_commit'];
        self::assertSame(str_replace('%s', $base, $lines), $decision['card']['why_now']['changes']);
        self::assertStringContainsString('no longer runs as a quick task', $decision['card']['choices'][1]['effect']);
        $output = '';
        foreach (array_filter(array_column($decision['subject']['project_config_change']['views'], 'command')) as $command) {
            $output .= shell_exec('cd ' . escapeshellarg($this->root) . ' && ' . $command . ' 2>&1');
        }
        foreach ($printed as $line) {
            self::assertMatchesRegularExpression('/^' . preg_quote($line, '/') . '$/m', $output);
        }
        self::assertStringNotContainsString('fatal', $output);
    }

    public function testTheConfigQuestionStaysWhileTheRecallFilesAreMissing(): void
    {
        $this->startRunApprovedBy('delegated');
        $this->write(ProjectLayout::CONFIG_RELATIVE, self::DELEGATED_WITHOUT_REVIEW);
        rename($this->root . '/.agent-loop/recall', $this->root . '/recall-moved');

        $this->assertConfigDecisionAcrossConsumers();
    }

    /** @return array<string, mixed> */
    private function assertConfigDecisionAcrossConsumers(): array
    {
        [$exit, $finish] = $this->finish('--details');
        self::assertSame('blocked', $finish['state']);
        self::assertSame('decision_required', $finish['next_action_kind']);
        self::assertSame(2, $exit);
        $card = $finish['human_decision']['card'];
        self::assertSame('Undo the change of .agent-loop/init.json, or keep it?', $card['question']);
        foreach ([
            'status' => $this->workflow('status', self::TASK, '--format=json', '--details'),
            'enter' => $this->frontDoor('enter', self::TASK, '--format=json', '--details'),
        ] as $command => [$code, $output]) {
            self::assertSame(2, $code, $command);
            $result = $this->decode($output);
            self::assertSame('blocked', $result['state'], $command);
            if ($command === 'enter') {
                self::assertSame('decision_required', $result['next_action_kind']);
                self::assertFalse($result['mutation_ready']);
            }
            self::assertSame($card['question'], $result['human_decision']['card']['question'], $command);
            foreach (['id', 'label', 'command', 'effect'] as $field) {
                self::assertSame(array_column($card['choices'], $field), array_column($result['human_decision']['card']['choices'], $field), $command);
            }
        }
        self::assertSame([], (new WorkflowHumanDecisionService($this->root))->availableActions(self::TASK)->actions);

        return $finish['human_decision'];
    }

    public function testTheConfigQuestionComesBeforeAFailedReview(): void
    {
        $this->startRunApprovedBy('delegated');
        $this->write('src/data.json', "{\"a\": 1}\n");
        unlink($this->root . '/.agent-loop/recall/T-1/validation-plan.md');
        self::assertSame('review.failed', $this->finish()[1]['blockers'][0]['code']);
        $this->write(ProjectLayout::CONFIG_RELATIVE, self::DELEGATED_WITHOUT_REVIEW);

        $answer = $this->finish('--details')[1];

        self::assertSame('verification.approval_authority', $answer['blockers'][0]['code']);
        self::assertSame('Undo the change of .agent-loop/init.json, or keep it?', $answer['human_decision']['card']['question']);
    }

    #[DataProvider('approvalsWithoutAHuman')]
    public function testAnEarlierEditOfTheConfigStopsNoTask(string $approval): void
    {
        $this->commit($approval === 'delegated' ? self::DELEGATED : self::HUMAN);
        $this->write(ProjectLayout::CONFIG_RELATIVE, self::DELEGATED_WITHOUT_REVIEW);
        $this->startRunApprovedBy($approval, commit: false);
        $this->write('src/data.json', "{\"a\": 1}\n");
        // The commit holds what was there at the approval.
        $this->commitAll();

        self::assertSame('complete', $this->finishWithReviewAndLearning()['state']);
    }

    /** @return array<string, array{callable(self): void}> */
    public static function visibleConfigChanges(): array
    {
        return [
            'edited' => [static fn (self $test) => $test->write(ProjectLayout::CONFIG_RELATIVE, self::DELEGATED)],
            'committed' => [static fn (self $test) => $test->commit(self::DELEGATED)],
            'replaced by a link' => [static fn (self $test) => $test->replaceByLink(ProjectLayout::CONFIG_RELATIVE, '../src/data.json')],
            'deleted' => [static function (self $test): void {
                unlink($test->root . '/' . ProjectLayout::CONFIG_RELATIVE);
            }],
        ];
    }

    /** @param callable(self): void $change */
    #[DataProvider('visibleConfigChanges')]
    public function testARunThatAHumanApprovedShowsTheChangedConfigAndGoesOn(callable $change): void
    {
        $this->startRunApprovedBy('human');
        self::assertArrayNotHasKey('approved_project_config', $this->contract());
        $this->write('src/data.json', "{\"a\": 1}\n");
        $change($this);

        self::assertMatchesRegularExpression('/^Outside the Contract scope: \.agent-loop\/init\.json$/m', $this->frontDoor('finish', self::TASK)[1]);
        self::assertSame('complete', $this->finishWithReviewAndLearning()['state']);
    }

    public function testAnEditBetweenTheApprovalAndTheStartIsSeen(): void
    {
        $this->commit(self::DELEGATED);
        $this->plan('src/data.json');
        self::assertSame(0, $this->workflow('approve', self::TASK, '--revision', '1', '--delegated', '--by', 'claude')[0]);
        $this->write(ProjectLayout::CONFIG_RELATIVE, self::DELEGATED_WITHOUT_REVIEW);

        $answer = $this->decode($this->frontDoor('enter', self::TASK, '--format=json')[1]);

        self::assertSame(['blocked', false], [$answer['state'], $answer['mutation_ready']]);
        self::assertStringStartsWith('.agent-loop/init.json changed after Contract revision 1 was approved', $answer['next_action']);
    }

    public function testAStricterConfigAfterThePlanNeedsAHuman(): void
    {
        $this->commit(self::DELEGATED);
        $this->plan('src/data.json');
        $this->commit('{"contract":{"approval":"delegated","interview":"required"}}');

        [$exit, $output] = $this->workflow('approve', self::TASK, '--revision', '1', '--delegated', '--by', 'claude', '--format=json');

        self::assertSame(1, $exit);
        self::assertStringContainsString('DELEGATED_APPROVAL_REFUSED (config_changed_since_base)', $output);
        self::assertSame('candidate', $this->contract()['status']);
    }

    public function testAnotherCheckoutDoesNotHideTheChange(): void
    {
        $this->startRunApprovedBy('delegated');
        $this->write('src/data.json', "{\"a\": 1}\n");
        $this->git('worktree', 'add', '-q', '--detach', $this->root . '-clean');
        file_put_contents($this->root . '-clean/src/data.json', "{\"a\": 1}\n");
        $this->write(ProjectLayout::CONFIG_RELATIVE, self::DELEGATED_WITHOUT_REVIEW);

        $answer = $this->finish('--workspace', $this->root . '-clean')[1];

        self::assertSame('blocked', $answer['state']);
        self::assertStringStartsWith('.agent-loop/init.json changed after Contract revision 1 was approved (in the working tree)', $answer['next_action']);
    }

    public function testAnIsolatedRunAnswersForItsOwnWorktree(): void
    {
        $config = '{"contract":{"approval":"delegated","workspace":"isolated"}}';
        $this->commit($config);
        $this->startRunApprovedBy('delegated', commit: false);
        $worktree = (glob($this->root . '.agent-loop-runs/*') ?: [])[0] ?? self::fail('no worktree');

        // The owner checkout may move on, for example to the config that another task brought in.
        $this->commit(self::DELEGATED_WITHOUT_REVIEW);
        self::assertNotSame('blocked', $this->decode($this->workflow('status', self::TASK, '--format=json')[1])['state']);

        file_put_contents($worktree . '/' . ProjectLayout::CONFIG_RELATIVE, self::DELEGATED_WITHOUT_REVIEW . ' ');
        file_put_contents($worktree . '/src/data.json', "{\"a\": 1}\n");
        self::assertSame('blocked', $this->finish()[1]['state']);
        [$exit, $output] = $this->workflow('close', self::TASK, '--status', 'done');
        self::assertSame(1, $exit);
        self::assertStringContainsString('[FAIL] approval_authority: .agent-loop/init.json changed after Contract revision 1 was approved (in ', $output);
        self::assertStringContainsString('--by <actor>. That revision starts in a new worktree; take your changes there.', $output);
    }

    public function testAMissingWorktreeOfAnIsolatedRunIsNoConfigChange(): void
    {
        $this->commit('{"contract":{"approval":"delegated","workspace":"isolated"}}');
        $this->startRunApprovedBy('delegated', commit: false);
        $this->git('worktree', 'remove', '--force', (glob($this->root . '.agent-loop-runs/*') ?: [])[0] ?? self::fail('no worktree'));

        self::assertTrue($this->decode($this->frontDoor('enter', self::TASK, '--format=json')[1])['mutation_ready'], 'enter creates it again');
    }

    public function testAMissingBaseCommitIsNoChange(): void
    {
        $this->startRunApprovedBy('delegated');
        $contract = $this->contract();
        $this->write('src/data.json', "{\"a\": 1}\n");
        $this->commitAll();
        // A squash merge whose branch is gone: the base commit no longer exists.
        $this->git('branch', '-m', 'work');
        $this->git('checkout', '-q', '--orphan', 'squashed');
        $this->git('commit', '-qm', 'squashed');
        $this->git('branch', '-q', '-D', 'work');
        $this->git('reflog', 'expire', '--expire=now', '--all');
        $this->git('gc', '-q', '--prune=now');
        exec('git -C ' . escapeshellarg($this->root) . ' cat-file -e ' . escapeshellarg($contract['base_commit']) . ' 2>&1', result_code: $exit);
        self::assertNotSame(0, $exit, 'the base commit is gone');

        self::assertStringNotContainsString('.agent-loop/init.json changed', $this->finish()[1]['next_action']);

        $this->commit(self::DELEGATED_WITHOUT_REVIEW);
        self::assertSame(
            ['Changed in a commit. The commit the task started from is not available. The file holds now: git show HEAD:./.agent-loop/init.json'],
            $this->finish('--details')[1]['human_decision']['card']['why_now']['changes'],
        );
    }

    public function testAClosedRunStaysClosedWhenTheConfigChangesLater(): void
    {
        $this->startRunApprovedBy('delegated');
        $this->write('src/data.json', "{\"a\": 1}\n");
        self::assertSame('complete', $this->finishWithReviewAndLearning()['state']);

        $this->commit(self::HUMAN);

        self::assertSame('complete', $this->decode($this->workflow('status', self::TASK, '--format=json')[1])['state']);
    }

    public function testAnApprovalRecordedByAnOlderVersionIsNotChecked(): void
    {
        $this->startRunApprovedBy('delegated');
        $contract = $this->contract();
        unset($contract['approved_project_config']);
        self::assertNull((new ContractApprovalPolicy($this->root))->unapprovedConfigChange($this->rewriteContract($contract)));
    }

    /** @return array<string, array{string}> */
    public static function malformedConfigRecords(): array
    {
        return [
            'null' => ['null'],
            'no working tree' => ['{"committed": null}'],
            'no digest' => ['{"committed": "x", "working_tree": null}'],
            'a list' => ['{"committed": [null], "working_tree": null}'],
            'unknown key' => ['{"committed": null, "more": 1, "working_tree": null}'],
        ];
    }

    #[DataProvider('malformedConfigRecords')]
    public function testAMalformedConfigRecordIsRefused(string $record): void
    {
        $this->startRunApprovedBy('delegated');

        $this->expectExceptionMessage('Contract has a malformed or orphaned approved_project_config in ');
        $this->rewriteContract(['approved_project_config' => json_decode($record, true, 8, JSON_THROW_ON_ERROR)] + $this->contract());
    }

    /** @param array<string, mixed> $contract */
    private function rewriteContract(array $contract): TaskContract
    {
        $this->write('.agent-loop/contracts/T-1/contract.json', json_encode($contract, JSON_THROW_ON_ERROR));

        return (new TaskContractStore($this->root))->load(self::TASK);
    }

    public function testAnApprovalIsNotCarriedToALinkToTheConfig(): void
    {
        $this->commit('{"contract":{"approval":"delegated","focused_test_paths":["tests/*Test.php"]}}');
        mkdir($this->root . '/tests');
        $this->write('tests/PlainTest.php', '{}');
        symlink('../.agent-loop/init.json', $this->root . '/tests/LinkTest.php');
        $this->plan('src/data.json');
        [$exit, $output] = $this->workflow('approve', self::TASK, '--revision', '1', '--delegated', '--by', 'claude');
        self::assertSame(0, $exit, $output);

        $this->addScope('tests/PlainTest.php');
        self::assertSame(['approved', 1], [$this->contract()['status'], $this->contract()['approval_carried_from_revision']], 'a plain test file is covered by the committed pattern');

        $output = $this->addScope('tests/LinkTest.php');
        self::assertStringContainsString('approval was not carried, so this revision needs a human approval: revision 2 was approved under the delegated policy, and the added focused-test paths bring .agent-loop/init.json into the scope', $output);
        self::assertSame('candidate', $this->contract()['status']);
    }

    private function addScope(string $path): string
    {
        [$exit, $output] = $this->workflow('plan', self::TASK, '--supersede', '--add-scope', $path, '--by', 'claude', '--format=json');
        self::assertSame(0, $exit, $output);

        return $output;
    }

    private function commitConfigAndItsLinks(string $config): void
    {
        $this->write(ProjectLayout::CONFIG_RELATIVE, $config);
        symlink('../.agent-loop/init.json', $this->root . '/src/link.json');
        symlink('link.json', $this->root . '/src/chain.json');
        symlink('.agent-loop', $this->root . '/cfg');
        link($this->root . '/.agent-loop/init.json', $this->root . '/src/hard.json');
        $this->commitAll();
    }

    private function commit(string $config): void
    {
        $this->write(ProjectLayout::CONFIG_RELATIVE, $config);
        $this->commitAll();
    }

    private function commitAll(): void
    {
        $this->git('add', '-A');
        $this->git('commit', '-qm', 'change');
    }

    private function write(string $path, string $content): void
    {
        file_put_contents($this->root . '/' . $path, $content);
    }

    private function replaceByLink(string $path, string $target): void
    {
        unlink($this->root . '/' . $path);
        symlink($target, $this->root . '/' . $path);
    }

    /** Starts a Run for src/data.json without review stages; returns the config it was approved with. */
    private function startRunApprovedBy(string $approval, bool $commit = true): string
    {
        $config = $approval === 'delegated' ? self::DELEGATED : self::HUMAN;
        if ($commit) {
            $this->commit($config);
        }
        if ($approval === 'quick') {
            self::assertTrue($this->quick('src/data.json')[1]['mutation_ready']);

            return $config;
        }
        $this->plan('src/data.json');
        $this->approve(...($approval === 'delegated' ? ['--delegated', '--by', 'claude'] : ['--by', 'lars']));

        return $config;
    }

    private function approve(string $first, string $second, string $third = '', string $revision = '1'): void
    {
        foreach ([
            ['approve', self::TASK, '--revision', $revision, $first, $second, ...($third === '' ? [] : [$third])],
            ['execution-profile', self::TASK, '--profile', 'manual', '--by', 'lars'],
        ] as $arguments) {
            [$exit, $output] = $this->workflow(...$arguments);
            self::assertSame(0, $exit, $output);
        }
        self::assertTrue($this->decode($this->frontDoor('enter', self::TASK, '--format=json')[1])['mutation_ready']);
    }

    /** @return array<string, mixed> */
    private function plan(string $file, string ...$extra): array
    {
        [$exit, $output] = $this->workflow('plan', self::TASK, '--by', 'planner', '--goal', 'Edit it.', '--file', $file, '--validation', 'true', '--format=json', ...array_values($extra));
        self::assertSame(0, $exit, $output);

        return $this->decode($output);
    }

    /** @return array{int, array<string, mixed>} */
    private function quick(string $file): array
    {
        [$exit, $output] = $this->frontDoor('quick', self::TASK, 'Edit it.', '--file=' . $file, '--verify=true', '--format=json');

        return [$exit, $this->decode($output)];
    }

    /** @return array{int, array<string, mixed>} */
    private function finish(string ...$arguments): array
    {
        [$exit, $output] = $this->frontDoor('finish', self::TASK, '--format=json', ...array_values($arguments));

        return [$exit, $this->decode($output)];
    }

    /** @return array<string, mixed> */
    private function finishWithReviewAndLearning(): array
    {
        $answer = $this->finish()[1];
        if ($answer['state'] === 'complete') {
            return $answer;
        }
        if (preg_match('/--reviewed-report-sha256 (sha256:[a-f0-9]{64})/', $answer['next_action'], $digest) !== 1) {
            self::fail('finish does not ask for the review: ' . $answer['next_action']);
        }

        return $this->finish('--reviewed-report-sha256', $digest[1], '--by', 'lars', '--learning', 'no_durable_learning')[1];
    }

    /** @return array<string, mixed> */
    private function contract(): array
    {
        return $this->decode((string) file_get_contents($this->root . '/.agent-loop/contracts/T-1/contract.json'));
    }

    /** @return array{int, string} */
    private function workflow(string ...$arguments): array
    {
        return $this->capture(fn (): int => (new WorkflowCli($this->root))->run(array_values($arguments)));
    }

    /** @return array{int, string} */
    private function frontDoor(string $command, string ...$arguments): array
    {
        return $this->capture(fn (): int => (new HostFrontDoorApplication($this->root))->run($command, array_values($arguments)));
    }

    /**
     * @param callable(): int $run
     *
     * @return array{int, string}
     */
    private function capture(callable $run): array
    {
        ob_start();
        try {
            $exit = $run();
        } finally {
            $output = (string) ob_get_clean();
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
        $command = implode(' ', array_map(escapeshellarg(...), ['git', '-C', $this->root, ...array_values($arguments)]));
        self::assertSame(0, $this->capture(static function () use ($command): int {
            passthru($command . ' 2>&1', $exit);

            return $exit;
        })[0], $command);
    }
}
