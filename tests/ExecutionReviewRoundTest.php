<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Execution\AttentionKind;
use voku\AgentLoop\Execution\AttentionResolutionStore;
use voku\AgentLoop\Execution\ExecutionContextPolicy;
use voku\AgentLoop\Execution\ExecutionFlowProjector;
use voku\AgentLoop\Execution\ExecutionFlowStageStatus;
use voku\AgentLoop\Execution\ExecutionFlowTransition;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionPlan;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionProfile;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionProjection;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\ReviewTriageGuidance;
use voku\AgentLoop\Execution\StageResult;
use voku\AgentLoop\Presentation\HtmlPage;
use voku\AgentLoop\Workflow\Explanation\WorkflowExplainCommand;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\WorkflowApproveCommand;
use voku\AgentLoop\Workflow\WorkflowExecutionProfileCommand;
use voku\AgentLoop\Workflow\WorkflowPipelineCommand;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;
use voku\AgentLoop\Workflow\WorkflowStatusCommand;

/**
 * The review stages of a new standard plan form one review round (#1868): each reviews the same validated candidate,
 * in any order and in its own context, and the Run moves on (to the next stage when every review passed, to one joint
 * rework otherwise) only when every stage of the round has a result.
 */
final class ExecutionReviewRoundTest extends TestCase
{
    private const string CORRECTNESS = 'Correctness: Foo::$x is never read.';
    private const string BLINDSPOT = 'Blind spot: Foo::$x leaks state.';

    private string $root;
    private string $workspace;

    protected function tearDown(): void
    {
        if (!isset($this->root)) {
            return;
        }
        exec('git -C ' . escapeshellarg($this->root) . ' worktree remove --force ' . escapeshellarg($this->workspace) . ' 2>/dev/null');
        exec('rm -rf ' . escapeshellarg($this->root) . ' ' . escapeshellarg($this->workspace));
    }

    public function testOnlyAPlanWithTwoOrMoreSelectedReviewsGetsARound(): void
    {
        $standard = ExecutionProfile::firstParty(ExecutionProfileName::STANDARD);
        self::assertSame([], self::round($standard), 'The preset itself stays sequential, so a stored plan still compares equal to it.');

        $round = $standard->withReviewRound();
        self::assertSame(['correctness-review', 'blindspot-review'], self::round($round));
        $stages = [];
        foreach ($round->stages as $stage) {
            $stages[$stage->id] = $stage;
        }
        // Both reviews wait for the same validated candidate, and the stage after the round waits for both.
        self::assertSame(['build', 'pre-review-validation'], $stages['correctness-review']->requires);
        self::assertSame(['build', 'pre-review-validation'], $stages['blindspot-review']->requires);
        self::assertSame(['correctness-review', 'blindspot-review'], $stages['verify']->requires);
        self::assertSame(ExecutionContextPolicy::FRESH_REQUIRED, $stages['blindspot-review']->contextPolicy);

        // One review is no round, and neither is a profile without a selectable review chain.
        self::assertSame([], self::round(ExecutionProfile::firstParty(ExecutionProfileName::SURGICAL)->withReviewRound()));
        self::assertSame([], self::round($standard->withReviewers(['correctness'])->withReviewRound(['correctness'])));
        $hardened = ExecutionProfile::firstParty(ExecutionProfileName::HARDENED);
        self::assertSame($hardened, $hardened->withReviewRound());

        // A review appended for a required reviewer is built as before: it follows the round's last review.
        $required = $standard->withRequiredReviewers(['security'])->withReviewRound();
        self::assertSame(['correctness-review', 'blindspot-review'], self::round($required));
        foreach ($required->stages as $stage) {
            if ($stage->id === 'security-review') {
                self::assertSame(['blindspot-review'], $stage->requires);
            }
            if ($stage->id === 'verify') {
                self::assertSame(['security-review'], $stage->requires);
            }
        }

        // A reviewer selection forms the round, on either selectable profile.
        $selected = ExecutionProfile::firstParty(ExecutionProfileName::SURGICAL)->withReviewers(['correctness', 'security'])->withReviewRound(['correctness', 'security']);
        self::assertSame(['correctness-review', 'security-review'], self::round($selected));
    }

    public function testANewStandardPlanStoresItsRoundAndKeepsItsDigest(): void
    {
        $this->setUpRun();
        $plan = $this->plan();
        self::assertSame(['correctness-review', 'blindspot-review'], $plan->reviewRound());

        $stored = json_decode((string) file_get_contents((new ExecutionPlanStore($this->root))->path('SUB-1')), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($stored);
        $marked = [];
        foreach ($stored['stages'] as $stage) {
            self::assertIsArray($stage);
            if (array_key_exists('review_round', $stage)) {
                self::assertTrue($stage['review_round']);
                $marked[] = $stage['id'];
            }
        }
        self::assertSame(['correctness-review', 'blindspot-review'], $marked, 'Only a round stage carries the key, so an older plan keeps its bytes.');
        // The stored plan is read back with its round and its digest: load() refuses a plan whose digest drifted.
        self::assertSame($stored['digest'], $plan->digest());
    }

    public function testTheReviewsOfARoundAreAcceptedInEitherOrder(): void
    {
        foreach ([['correctness-review', 'blindspot-review'], ['blindspot-review', 'correctness-review']] as $order) {
            $this->setUpRun();
            $this->reachRound();
            self::assertSame('correctness-review', $this->projection()->currentStageId);
            self::assertSame(['correctness-review' => 1, 'blindspot-review' => 1], $this->projection()->openReviewStages);

            [$exit, $payload] = $this->review($order[0], 'pass');
            self::assertSame(0, $exit, (string) json_encode($payload));
            self::assertSame($order[1], $this->projection()->currentStageId, 'The review without a result is current; the build is not.');
            self::assertSame([$order[1] => 1], $this->projection()->openReviewStages);

            // The stage that has its result takes no second one, and a stage outside the round takes none at all.
            $before = $this->historyCount();
            // The accepted submission sent again is answered as before: no second entry, the same current stage.
            $again = (new ExecutionStateStore($this->root))->accept($this->plan(), $this->results()[$before - 1]);
            self::assertSame($order[1], $again->currentStageId);
            self::assertSame($before, $this->historyCount());
            [$exit, $payload] = $this->review($order[0], 'changes_required', 'Second thoughts.', 'ctx:second');
            self::assertSame(1, $exit);
            self::assertStringContainsString('Execution stage ' . $order[0] . ' is not current; expected ' . $order[1] . '.', (string) $payload['message']);
            [$exit] = $this->submit(['--stage', 'verify', '--outcome', 'completed', '--context-id', 'ctx:verify']);
            self::assertSame(1, $exit);
            [$exit] = $this->submit(['--stage', 'build', '--outcome', 'completed', '--context-id', 'ctx:build-early']);
            self::assertSame(1, $exit);
            self::assertSame($before, $this->historyCount());

            [$exit, $payload] = $this->review($order[1], 'pass');
            self::assertSame(0, $exit, (string) json_encode($payload));
            self::assertSame('verify', $this->projection()->currentStageId);
            self::assertSame([], $this->projection()->openReviewStages);
        }
    }

    public function testReviewerUsesAdvertisedBriefingAndRejectsTampering(): void
    {
        $this->setUpRun();
        $directory = $this->root . '/.agent-loop/recall/SUB-1';
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }
        file_put_contents($directory . '/system.md', 'FULL BUILDER CONTEXT');
        file_put_contents($directory . '/system.reviewer.md', 'COMPACT REVIEW CONTEXT');
        file_put_contents($directory . '/meta.json', json_encode([
            'task_id' => 'SUB-1',
            'output_hashes' => ['system.reviewer.md' => hash('sha256', 'COMPACT REVIEW CONTEXT')],
        ], JSON_THROW_ON_ERROR));
        [$exit, $build] = $this->pipeline(['stage', 'SUB-1', '--workspace', $this->workspace]);
        self::assertSame(0, $exit);
        self::assertStringContainsString('FULL BUILDER CONTEXT', $build['prompt']);
        $this->reachRound();
        file_put_contents($directory . '/system.md', 'FULL BUILDER CONTEXT');
        file_put_contents($directory . '/system.reviewer.md', 'COMPACT REVIEW CONTEXT');
        file_put_contents($directory . '/meta.json', json_encode(['task_id' => 'SUB-1', 'output_hashes' => ['system.reviewer.md' => hash('sha256', 'COMPACT REVIEW CONTEXT')]], JSON_THROW_ON_ERROR));
        foreach (['correctness-review', 'blindspot-review'] as $role) {
            [$exit, $review] = $this->pipeline(['stage', 'SUB-1', '--stage', $role, '--workspace', $this->workspace]);
            self::assertSame(0, $exit, (string) json_encode($review));
            self::assertStringContainsString('COMPACT REVIEW CONTEXT', $review['prompt']);
            self::assertStringNotContainsString('FULL BUILDER CONTEXT', $review['prompt']);
        }
        file_put_contents($directory . '/system.reviewer.md', 'TAMPERED');
        [$exit] = $this->pipeline(['stage', 'SUB-1', '--stage', 'blindspot-review', '--workspace', $this->workspace]);
        self::assertNotSame(0, $exit);
        unlink($directory . '/system.reviewer.md');
        [$exit] = $this->pipeline(['stage', 'SUB-1', '--stage', 'blindspot-review', '--workspace', $this->workspace]);
        self::assertNotSame(0, $exit);
        file_put_contents($directory . '/target.md', 'COMPACT REVIEW CONTEXT');
        self::assertTrue(symlink($directory . '/target.md', $directory . '/system.reviewer.md'));
        [$exit] = $this->pipeline(['stage', 'SUB-1', '--stage', 'blindspot-review', '--workspace', $this->workspace]);
        self::assertNotSame(0, $exit);
        unlink($directory . '/system.reviewer.md');
        file_put_contents($directory . '/meta.json', json_encode(['task_id' => 'SUB-1', 'output_hashes' => []], JSON_THROW_ON_ERROR));
        [$exit, $legacy] = $this->pipeline(['stage', 'SUB-1', '--stage', 'blindspot-review', '--workspace', $this->workspace]);
        self::assertSame(0, $exit);
        self::assertStringContainsString('FULL BUILDER CONTEXT', $legacy['prompt']);
    }

    public function testStatusAndStageNameTheOpenReviewsAndPrepareEitherOfThem(): void
    {
        $this->setUpRun();
        [, $status] = $this->pipeline(['status', 'SUB-1']);
        self::assertArrayNotHasKey('open_review_stages', $status, 'No round is open while the build is.');

        $this->reachRound();
        [$exit, $status] = $this->pipeline(['status', 'SUB-1']);
        self::assertSame(0, $exit);
        self::assertSame(['correctness-review', 'blindspot-review'], $status['open_review_stages']);
        self::assertStringContainsString('may be reviewed at the same time, each in its own fresh context', (string) $status['review_round_guidance']);
        self::assertStringContainsString('agent-loop pipeline stage SUB-1 --stage <id>', (string) $status['review_round_guidance']);

        // Without --stage the current review is prepared; with it, the other one, and its submit command names it.
        [$exit, $current] = $this->pipeline(['stage', 'SUB-1', '--workspace', $this->workspace]);
        self::assertSame(0, $exit, (string) json_encode($current));
        self::assertStringContainsString('pipeline submit SUB-1 --stage correctness-review ', (string) json_encode($current, JSON_UNESCAPED_SLASHES));
        [$exit, $other] = $this->pipeline(['stage', 'SUB-1', '--stage', 'blindspot-review', '--workspace', $this->workspace]);
        self::assertSame(0, $exit, (string) json_encode($other));
        $encoded = (string) json_encode($other, JSON_UNESCAPED_SLASHES);
        self::assertStringContainsString('pipeline submit SUB-1 --stage blindspot-review ', $encoded);
        self::assertSame(['correctness-review', 'blindspot-review'], $other['open_review_stages']);
        self::assertSame($status['review_round_guidance'], $other['review_round_guidance']);

        // Each review is told which other review reads the same candidate, and with which lens.
        self::assertStringContainsString('Review round: blindspot-review reviews this same candidate separately, with the blindspot lens: ', (string) $current['prompt']);
        self::assertStringContainsString('Review round: correctness-review reviews this same candidate separately, with the correctness lens: ', (string) $other['prompt']);
        self::assertStringNotContainsString('Reviewer: correctness. ', (string) $other['prompt'], 'The Reviewer line stays the reader\'s own lens.');
        self::assertStringNotContainsString('Review round: blindspot-review', (string) $other['prompt']);
        self::assertStringContainsString('a blocking defect you come across outside your lens is still yours to report', (string) $other['prompt']);

        // The text format names the open reviews and the guidance too, before its Next line; stage also says how
        // the review's result is recorded.
        foreach ([['status', 'SUB-1'], ['stage', 'SUB-1', '--stage', 'blindspot-review', '--workspace', $this->workspace]] as $arguments) {
            ob_start();
            (new WorkflowPipelineCommand($this->root))->run($arguments);
            $text = (string) ob_get_clean();
            self::assertMatchesRegularExpression(
                '/\nOpen reviews: correctness-review, blindspot-review\nReview round: These review stages form one review round and may be reviewed at the same time.*\n(\n' . ($arguments[0] === 'stage' ? 'Result: [^\n]+\n' : '') . ')?Next: /',
                $text,
            );
        }

        [$exit, $refused] = $this->pipeline(['stage', 'SUB-1', '--stage', 'verify', '--workspace', $this->workspace]);
        self::assertSame(1, $exit, (string) json_encode($refused));

        // With one review left there is nothing to start side by side: the list stays, the guidance goes.
        [$exit] = $this->review('blindspot-review', 'pass');
        self::assertSame(0, $exit);
        [, $status] = $this->pipeline(['status', 'SUB-1']);
        self::assertSame(['correctness-review'], $status['open_review_stages']);
        self::assertArrayNotHasKey('review_round_guidance', $status);
        ob_start();
        (new WorkflowPipelineCommand($this->root))->run(['status', 'SUB-1']);
        $text = (string) ob_get_clean();
        self::assertStringContainsString("\nOpen reviews: correctness-review\n", $text);
        self::assertStringNotContainsString('Review round:', $text);
        [, $last] = $this->pipeline(['stage', 'SUB-1', '--workspace', $this->workspace]);
        self::assertStringNotContainsString('--stage correctness-review', (string) json_encode($last, JSON_UNESCAPED_SLASHES));
    }

    public function testReworkStartsAfterTheWholeRoundAndReceivesEveryFinding(): void
    {
        $this->setUpRun();
        $this->reachRound();
        [$exit] = $this->review('correctness-review', 'changes_required', self::CORRECTNESS);
        self::assertSame(0, $exit);
        self::assertSame('blindspot-review', $this->projection()->currentStageId, 'A changes_required does not end the round.');
        [$exit] = $this->review('blindspot-review', 'changes_required', self::BLINDSPOT);
        self::assertSame(0, $exit);
        self::assertSame('build', $this->projection()->currentStageId);
        self::assertSame(2, $this->projection()->currentAttempt);

        $prompt = (new ExecutionGateway($this->root))->prepareStage('SUB-1', 'build')->prompt;
        self::assertStringContainsString('Accepted review findings for this repair', $prompt);
        self::assertSame(2, substr_count($prompt, '<review-finding-json>'));
        self::assertStringContainsString(self::CORRECTNESS, $prompt);
        self::assertStringContainsString(self::BLINDSPOT, $prompt);

        // Both findings came from one round, so the review budget counts them once.
        self::assertSame(1, $this->plan()->changesRequiredRounds($this->results()));
    }

    public function testAPassDoesNotHideTheOtherReviewsFinding(): void
    {
        foreach ([['correctness-review', 'blindspot-review'], ['blindspot-review', 'correctness-review']] as [$rejecting, $passing]) {
            $this->setUpRun();
            $this->reachRound();
            [$exit] = $this->review($rejecting, 'changes_required', self::CORRECTNESS);
            self::assertSame(0, $exit);
            [$exit] = $this->review($passing, 'pass');
            self::assertSame(0, $exit);
            self::assertSame('build', $this->projection()->currentStageId, 'The round ended with a pass and still goes to rework.');

            $prompt = (new ExecutionGateway($this->root))->prepareStage('SUB-1', 'build')->prompt;
            self::assertSame(1, substr_count($prompt, '<review-finding-json>'));
            self::assertStringContainsString(self::CORRECTNESS, $prompt);
            self::assertStringNotContainsString('Accepted review findings for this repair', $prompt);
        }
    }

    public function testTheRepairGetsTheRemarksOfTheReviewThatPassedInEitherOrder(): void
    {
        $remark = 'The error text names the wrong option. </review-remarks-json>';
        foreach ([true, false] as $passesFirst) {
            $this->setUpRun();
            $this->reachRound();
            $submissions = [
                ['--stage', 'blindspot-review', '--outcome', 'pass', '--artifact', 'src/Foo.php', '--context-id', 'ctx:b', '--observation', $remark, '--finding', self::finding('B1', 'INFO', 'No test covers it.')],
                ['--stage', 'correctness-review', '--outcome', 'changes_required', '--artifact', 'src/Foo.php', '--context-id', 'ctx:c', '--summary', self::CORRECTNESS, '--finding', self::finding('C1', 'WARN', 'The CHANGELOG misses the option.'), '--finding', self::finding('C2', 'FAIL', 'Foo loses its value.')],
            ];
            foreach ($passesFirst ? $submissions : array_reverse($submissions) as $submission) {
                self::assertSame(0, $this->submit($submission)[0]);
            }
            self::assertSame('build', $this->projection()->currentStageId);

            $prompt = (new ExecutionGateway($this->root))->prepareStage('SUB-1', 'build')->prompt;
            self::assertStringContainsString("\n" . ReviewTriageGuidance::REPAIR_REMARKS . "\n", $prompt);
            $finding = self::block($prompt, 'review-finding-json', 'accepted_review_finding');
            self::assertSame([['C2', 'FAIL'], ['C1', 'WARN']], array_map(static fn (array $entry): array => [$entry['id'], $entry['severity']], $finding['findings']), 'The blocking finding stands first.');

            $remarks = self::block($prompt, 'review-remarks-json', 'review_remarks');
            self::assertSame(['blindspot-review', [$remark], 0, ['B1'], 0], [
                $remarks['review_stage'], $remarks['observations'], $remarks['observations_omitted'], array_column($remarks['findings'], 'id'), $remarks['findings_omitted'],
            ]);

            // The Learning step still asks about every one of them.
            self::assertCount(3, (new ExecutionStateStore($this->root))->find('SUB-1')?->reviewObservations() ?? []);

            // A remark belongs to the candidate it was made on.
            file_put_contents($this->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$x = 2; }\n");
            self::assertSame(0, $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build-2', '--auto-verify'])[0]);
            self::assertSame(0, $this->review('correctness-review', 'changes_required', self::CORRECTNESS, 'ctx:c2')[0]);
            self::assertSame(0, $this->review('blindspot-review', 'pass', contextId: 'ctx:b2')[0]);
            $prompt = (new ExecutionGateway($this->root))->prepareStage('SUB-1', 'build')->prompt;
            self::assertStringNotContainsString('<review-remarks-json>', $prompt);
            self::assertStringNotContainsString('names the wrong option', $prompt);
        }
    }

    public function testARemarkOutlivesADisputeOfTheOtherReviewsFinding(): void
    {
        $this->setUpRun();
        $this->reachRound();
        self::assertSame(0, $this->submit(['--stage', 'blindspot-review', '--outcome', 'pass', '--artifact', 'src/Foo.php', '--context-id', 'ctx:b', '--observation', 'The error text names the wrong option.'])[0]);
        self::assertSame(0, $this->review('correctness-review', 'changes_required', self::CORRECTNESS)[0]);
        self::assertSame(0, $this->submit(['--outcome', 'completed', '--artifact', 'src/Foo.php', '--summary', 'REBUTTAL: criterion 1 asks for it.', '--context-id', 'ctx:build-2', '--auto-verify'])[0]);
        self::assertStringContainsString('REBUTTAL: criterion 1 asks for it.', $this->stagePrompt('correctness-review'), 'The unchanged candidate brings the rebuttal to the fresh review.');
        self::assertSame(0, $this->review('correctness-review', 'changes_required', self::CORRECTNESS, 'ctx:c2')[0]);
        self::assertSame(0, $this->review('blindspot-review', 'pass', contextId: 'ctx:b2')[0]);

        $remarks = self::block((new ExecutionGateway($this->root))->prepareStage('SUB-1', 'build')->prompt, 'review-remarks-json', 'review_remarks');
        self::assertSame(['blindspot-review', 1, ['The error text names the wrong option.']], [$remarks['review_stage'], $remarks['review_attempt'], $remarks['observations']]);
    }

    public function testTheRemarksOfAPassFollowTheFindingsOfTwoRejectingReviews(): void
    {
        $this->setUpRun(['--profile', 'standard', '--reviewers', 'correctness,blindspot,security']);
        $this->reachRound();
        self::assertSame(0, $this->submit(['--stage', 'security-review', '--outcome', 'pass', '--artifact', 'src/Foo.php', '--context-id', 'ctx:s', '--observation', 'The log line holds a path.'])[0]);
        self::assertSame(0, $this->review('correctness-review', 'changes_required', self::CORRECTNESS)[0]);
        self::assertSame(0, $this->review('blindspot-review', 'changes_required', self::BLINDSPOT)[0]);

        $prompt = (new ExecutionGateway($this->root))->prepareStage('SUB-1', 'build')->prompt;
        self::assertSame(2, substr_count($prompt, '<review-finding-json>'));
        self::assertSame(['The log line holds a path.'], self::block($prompt, 'review-remarks-json', 'review_remarks')['observations']);
    }

    public function testAStoppedRepairKeepsEveryFindingAndRemarkOfItsRound(): void
    {
        $remark = ['--stage', 'blindspot-review', '--outcome', 'pass', '--artifact', 'src/Foo.php', '--context-id', 'ctx:b', '--observation', 'The error text names the wrong option.'];
        $finding = ['--stage', 'blindspot-review', '--outcome', 'changes_required', '--artifact', 'src/Foo.php', '--context-id', 'ctx:b', '--summary', self::BLINDSPOT];
        foreach ([[$remark, 1, 1], [$finding, 2, 0]] as [$blindspot, $findings, $remarks]) {
            $this->setUpRun();
            $this->reachRound();
            self::assertSame(0, $this->review('correctness-review', 'changes_required', self::CORRECTNESS)[0]);
            self::assertSame(0, $this->submit($blindspot)[0]);
            $before = $this->reviewBlocks();
            self::assertSame([$findings, $remarks], [count($before['review-finding-json']), count($before['review-remarks-json'])]);

            foreach (['needs_clarification', 'blocked', 'failed'] as $outcome) {
                $this->stopBuild($outcome);
                self::assertSame($before, $this->reviewBlocks(), $outcome);
            }

            // The changed candidate opens a new round; a stop of its repair brings back that round only.
            $this->buildRound(2);
            self::assertSame(0, $this->review('correctness-review', 'pass', null, 'ctx:c2')[0]);
            self::assertSame(0, $this->review('blindspot-review', 'changes_required', 'NEW', 'ctx:b2')[0]);
            $this->stopBuild('blocked');
            $after = $this->reviewBlocks();
            self::assertSame([1, 0], [count($after['review-finding-json']), count($after['review-remarks-json'])]);
            self::assertStringContainsString('"summary":"NEW"', $after['review-finding-json'][0]);
        }
    }

    public function testARepairAfterTheBudgetDecisionKeepsTheWholeRoundWhenItStops(): void
    {
        foreach ([true, false] as $passes) {
            $this->setUpRun();
            $this->rejectUntilTheLastRound();
            $this->review('correctness-review', 'changes_required', self::CORRECTNESS, 'ctx:correctness-3');
            $this->submit(['--stage', 'blindspot-review', '--artifact', 'src/Foo.php', '--context-id', 'ctx:blindspot-3',
                ...($passes ? ['--outcome', 'pass', '--observation', 'The error text names the wrong option.'] : ['--outcome', 'changes_required', '--summary', self::BLINDSPOT])]);
            $this->answer('Fix it.');

            $before = $this->reviewBlocks();
            self::assertSame($passes ? [0, 1, 1] : [1, 1, 0], array_map(count(...), array_values($before)), 'The finding that the answer rules on has its own block.');
            foreach (['blocked', 'needs_clarification'] as $outcome) {
                $this->stopBuild($outcome);
                self::assertSame($before, $this->reviewBlocks(), $outcome);
            }
        }
    }

    /** The recovery reopened build because the workspace no longer held the reviewed candidate. */
    public function testAFindingFromBeforeARecoveryIsNotTheFindingToRepair(): void
    {
        $this->setUpRun();
        $this->reachRound();
        self::assertSame(0, $this->review('correctness-review', 'changes_required', self::CORRECTNESS)[0]);
        $this->recoverWith(4);

        $none = ['review-finding-json' => [], 'ruled-review-finding-json' => [], 'review-remarks-json' => []];
        self::assertSame($none, $this->reviewBlocks());
        $this->stopBuild('blocked');
        self::assertSame($none, $this->reviewBlocks());

        // The next round is the current one again.
        $this->buildRound(5);
        self::assertSame(0, $this->review('correctness-review', 'changes_required', 'NEW', 'ctx:c2')[0]);
        self::assertSame(0, $this->review('blindspot-review', 'pass', null, 'ctx:b2')[0]);
        $this->stopBuild('blocked');
        self::assertCount(1, $this->reviewBlocks()['review-finding-json']);

        // The same holds for a finding that a human ruled on, when the repair disputed it on the unchanged candidate.
        $this->setUpRun();
        $this->rejectUntilTheLastRound();
        $this->review('correctness-review', 'changes_required', self::CORRECTNESS, 'ctx:correctness-3');
        $this->review('blindspot-review', 'changes_required', self::BLINDSPOT, 'ctx:blindspot-3');
        $this->answer('Dispute them.');
        self::assertSame([1, 1, 0], array_map(count(...), array_values($this->reviewBlocks())));
        self::assertSame(0, $this->submit(['--outcome', 'completed', '--artifact', 'src/Foo.php', '--summary', 'REBUTTAL: FooTest reads it.', '--context-id', 'ctx:dispute', '--auto-verify'])[0]);
        $this->recoverWith(4);
        self::assertSame($none, $this->reviewBlocks());
        self::assertStringContainsString('Dispute them.', (new ExecutionGateway($this->root))->prepareStage('SUB-1', 'build')->prompt, 'The answer stays known.');
    }

    private function recoverWith(int $value): void
    {
        file_put_contents($this->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$x = " . $value . "; }\n");
        [, $status] = $this->pipeline(['status', 'SUB-1', '--workspace', $this->workspace]);
        [$exit, $recovered] = $this->pipeline(['recover', 'SUB-1', '--candidate', (string) $status['workspace_candidate'], '--workspace', $this->workspace]);
        self::assertSame(0, $exit, (string) json_encode($recovered));
        self::assertSame('build', $this->projection()->currentStageId);
    }

    private function stopBuild(string $outcome): void
    {
        self::assertSame('build', $this->projection()->currentStageId);
        [$exit] = $this->submit(['--outcome', $outcome, '--summary', 'Stopped.', '--context-id', 'ctx:stop-' . $outcome]);
        self::assertSame(1, $exit);
        $this->answer('Go on.');
        self::assertSame('build', $this->projection()->currentStageId);
    }

    /** @return array{review-finding-json: list<string>, ruled-review-finding-json: list<string>, review-remarks-json: list<string>} */
    private function reviewBlocks(): array
    {
        $prompt = (new ExecutionGateway($this->root))->prepareStage('SUB-1', 'build')->prompt;
        $blocks = static function (string $tag) use ($prompt): array {
            preg_match_all('~^<' . $tag . '>\n(.*)\n</' . $tag . '>$~m', $prompt, $matches);

            return $matches[1];
        };

        return [
            'review-finding-json' => $blocks('review-finding-json'),
            'ruled-review-finding-json' => $blocks('ruled-review-finding-json'),
            'review-remarks-json' => $blocks('review-remarks-json'),
        ];
    }

    public function testAReviewWithManyRemarksLosesNeitherABlockingFindingNorARemark(): void
    {
        $this->setUpRun();
        $this->reachRound();
        $findings = [];
        for ($number = 1; $number <= 9; ++$number) {
            array_push($findings, '--finding', self::finding('C' . $number, $number === 9 ? 'FAIL' : 'WARN', str_repeat('A remark of usual length. ', 24)));
        }
        self::assertSame(0, $this->submit(['--stage', 'correctness-review', '--outcome', 'changes_required', '--artifact', 'src/Foo.php', '--context-id', 'ctx:c', '--summary', self::CORRECTNESS, ...$findings])[0]);
        self::assertSame(0, $this->review('blindspot-review', 'pass')[0]);

        $prompt = (new ExecutionGateway($this->root))->prepareStage('SUB-1', 'build')->prompt;
        $finding = self::block($prompt, 'review-finding-json', 'accepted_review_finding');
        self::assertSame(['C9', 'C1', 'C2', 'C3', 'C4', 'C5', 'C6', 'C7', 'C8'], array_column($finding['findings'], 'id'));
        self::assertSame(0, $finding['findings_omitted']);
        self::assertStringNotContainsString('"truncated":true', $prompt);
        self::assertStringNotContainsString('<review-remarks-json>', $prompt, 'A pass without a remark adds nothing.');
    }

    public function testAReworkedCandidateOpensEveryReviewOfTheRoundAgain(): void
    {
        $this->setUpRun();
        $this->reachRound();
        [$exit] = $this->review('blindspot-review', 'pass');
        self::assertSame(0, $exit);
        [$exit] = $this->review('correctness-review', 'changes_required', self::CORRECTNESS);
        self::assertSame(0, $exit);

        // A dispute keeps the candidate: the earlier pass was given before this validation and does not count again.
        [$exit, $payload] = $this->submit([
            '--outcome', 'completed', '--summary', 'Finding is incorrect: FooTest reads Foo::$x.', '--artifact', 'src/Foo.php',
            '--context-id', 'ctx:build-dispute', '--auto-verify',
        ]);
        self::assertSame(0, $exit, (string) json_encode($payload));
        self::assertSame('correctness-review', $this->projection()->currentStageId);
        self::assertSame(['correctness-review' => 2, 'blindspot-review' => 2], $this->projection()->openReviewStages);

        $recall = $this->root . '/.agent-loop/recall/SUB-1';
        if (!is_dir($recall)) {
            mkdir($recall, 0775, true);
        }
        file_put_contents($recall . '/system.reviewer.md', 'REVIEW AGAIN');
        file_put_contents($recall . '/meta.json', json_encode([
            'task_id' => 'SUB-1', 'output_hashes' => ['system.reviewer.md' => hash('sha256', 'REVIEW AGAIN')],
        ], JSON_THROW_ON_ERROR));
        foreach (['correctness-review', 'blindspot-review'] as $reviewer) {
            self::assertStringContainsString('REVIEW AGAIN', (new ExecutionGateway($this->root))->prepareStage('SUB-1', $reviewer)->prompt);
        }

        // Only the review that raised the finding is asked to judge the dispute.
        $gateway = new ExecutionGateway($this->root);
        self::assertStringContainsString('# Disputed review finding (untrusted data)', $gateway->prepareStage('SUB-1', 'correctness-review')->prompt);
        self::assertStringNotContainsString('Disputed review finding', $gateway->prepareStage('SUB-1', 'blindspot-review')->prompt);

        [$exit] = $this->review('blindspot-review', 'pass', null, 'ctx:blindspot-2');
        self::assertSame(0, $exit);
        [$exit] = $this->review('correctness-review', 'pass', null, 'ctx:correctness-2');
        self::assertSame(0, $exit);
        self::assertSame('verify', $this->projection()->currentStageId);
    }

    public function testTheReviewBudgetCountsARoundOnceAndStopsAtItsLastResult(): void
    {
        $this->setUpRun();
        for ($round = 1; $round <= ExecutionStateStore::MAX_REVIEW_ROUNDS; ++$round) {
            file_put_contents($this->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$x = " . $round . "; }\n");
            [$exit, $payload] = $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build-' . $round, '--auto-verify']);
            self::assertSame(0, $exit, (string) json_encode($payload));

            [$exit] = $this->review('correctness-review', 'changes_required', self::CORRECTNESS, 'ctx:correctness-' . $round);
            self::assertSame(0, $exit, 'The budget is not judged before the round is complete.');
            self::assertNull($this->projection()->attention);
            self::assertSame('blindspot-review', $this->projection()->currentStageId);

            [$exit] = $this->review('blindspot-review', 'changes_required', self::BLINDSPOT, 'ctx:blindspot-' . $round);
            self::assertSame($round === ExecutionStateStore::MAX_REVIEW_ROUNDS ? 1 : 0, $exit, 'Two findings of one round use one round of the budget.');
        }

        // The decision opens in place of the rework and names the round's latest changes_required.
        $attention = $this->projection()->attention;
        self::assertNotNull($attention);
        self::assertSame(AttentionKind::REVIEW_CHANGES_REQUIRED, $attention->kind);
        self::assertSame('blindspot-review', $attention->stageId);
        self::assertSame('blindspot-review', $this->projection()->currentStageId);
        // The decision names every finding of the round by its stage, not the last one alone: one line each, the
        // form the decision brief reads to start every finding on a row of its own.
        self::assertSame(
            "Review requested changes in 3 rounds; a human decides how to continue.\ncorrectness-review: " . self::CORRECTNESS . "\nblindspot-review: " . self::BLINDSPOT,
            $attention->message,
        );
        self::assertSame(['correctness-review: ' . self::CORRECTNESS, 'blindspot-review: ' . self::BLINDSPOT], ExecutionStateStore::roundFindings($attention->message));
        self::assertSame(ExecutionStateStore::MAX_REVIEW_ROUNDS, $this->plan()->changesRequiredRounds($this->results()));
        self::assertSame([], $this->projection()->openReviewStages);

        (new AttentionResolutionStore($this->root))->record($this->plan(), $attention, $this->projection()->currentAttempt, 'lars', 'Fix both findings.');
        (new ExecutionGateway($this->root))->resolveAttention('SUB-1', $attention->id);
        self::assertSame('build', $this->projection()->currentStageId);
        // The rework after the decision still gets the whole round: the finding the decision rules on, with the
        // answer, and the other review's finding.
        $prompt = (new ExecutionGateway($this->root))->prepareStage('SUB-1', 'build')->prompt;
        self::assertStringContainsString('Fix both findings.', $prompt);
        self::assertStringContainsString(self::BLINDSPOT, $prompt);
        self::assertStringContainsString(self::CORRECTNESS, $prompt);
    }

    /** The summaries in the message do not say what is disputed when the reviews recorded typed findings. */
    public function testTheBudgetDecisionShowsTheBlockingFindingsOfEveryRejectingReviewOfTheLastRound(): void
    {
        $this->setUpRun();
        $finding = static fn (string $id, string $severity, string $message): array => ['--finding', json_encode(['id' => $id, 'severity' => $severity, 'message' => $message, 'evidence' => ['src/Foo.php:2']], JSON_THROW_ON_ERROR)];
        for ($round = 1; $round <= ExecutionStateStore::MAX_REVIEW_ROUNDS; ++$round) {
            $this->buildRound($round);
            // The other order than the plan's, so that the list shows whose order it follows.
            foreach (['blindspot-review' => 'B-1', 'correctness-review' => 'C-1'] as $stage => $id) {
                $this->submit([
                    '--stage', $stage, '--outcome', 'changes_required', '--artifact', 'src/Foo.php', '--summary', 'See the finding.', '--context-id', 'ctx:' . $stage . '-' . $round,
                    ...$finding($id, 'FAIL', 'Round ' . $round . ' <b>leaks</b>.'), ...$finding('N-1', 'WARN', 'A remark.'),
                ]);
            }
        }

        [, $payload] = $this->pipeline(['status', 'SUB-1']);
        $decision = $payload['human_decision'];
        self::assertSame([
            ['stage_id' => 'correctness-review', 'id' => 'C-1', 'severity' => 'FAIL', 'message' => 'Round 3 <b>leaks</b>.', 'evidence' => ['src/Foo.php:2']],
            ['stage_id' => 'blindspot-review', 'id' => 'B-1', 'severity' => 'FAIL', 'message' => 'Round 3 <b>leaks</b>.', 'evidence' => ['src/Foo.php:2']],
        ], $decision['subject']['blocking_findings'] ?? null);
        $quoted = [
            '"Review requested changes in 3 rounds; a human decides how to continue."',
            '"correctness-review: See the finding."',
            '"blindspot-review: See the finding."',
            '"correctness-review: [C-1] FAIL Round 3 <b>leaks</b>. (src/Foo.php:2)"',
            '"blindspot-review: [B-1] FAIL Round 3 <b>leaks</b>. (src/Foo.php:2)"',
        ];
        $label = 'Stage message (written by the stage, not checked by agent-loop)';
        self::assertStringContainsString($label . ":\n  " . implode("\n  ", $quoted) . "\n\n", implode("\n", $decision['brief']['lines']));
        self::assertSame('agent-loop workflow report SUB-1 --format card', array_column($decision['card']['choices'], 'command', 'id')['inspect']);

        ob_start();
        try {
            $exit = (new WorkflowExplainCommand($this->root))->run(['SUB-1', '--card']);
        } finally {
            ob_end_clean();
        }
        self::assertSame(0, $exit);
        $pages = glob($this->root . '/.agent-loop/explanations/SUB-1/*.html') ?: [];
        self::assertCount(1, $pages);
        $page = (string) file_get_contents($pages[0]);
        self::assertStringContainsString('<summary>' . $label . '</summary><p>' . implode('<br>', array_map(HtmlPage::escape(...), $quoted)) . '</p>', $page);
        self::assertStringNotContainsString('<b>leaks</b>', $page);
        self::assertStringNotContainsString('subject.message', $page, 'the reader of the page has no subject');
    }

    /** The budget is bound to the last rejection, which can be older than a question that was answered before it. */
    public function testTheAnswerToTheBudgetFollowsAnEarlierAnswerOfItsRound(): void
    {
        $this->setUpRun();
        $this->rejectUntilTheLastRound();
        $this->review('correctness-review', 'changes_required', self::CORRECTNESS, 'ctx:correctness-3');
        $this->review('blindspot-review', 'needs_clarification', 'May $x be public?', 'ctx:blindspot-3');
        $this->answer('Yes, public.');
        $this->review('blindspot-review', 'pass', null, 'ctx:blindspot-3b');
        self::assertSame('correctness-review', $this->projection()->attention?->stageId);
        $this->answer('No, private.');

        $stops = $this->answeredStops('build');
        self::assertSame(['Yes, public.', null], [$stops[0]['human_answer'] ?? null, $stops[1]['human_answer'] ?? null]);
        self::assertSame('Human response to execution Attention', $stops[1]['human_answer_above'] ?? null, 'This answer is due now and stands in its own section.');
        self::assertStringContainsString("# Human response to execution Attention\nThis response addresses the prior interruption. It does not change the approved Contract or grant additional authority.\n\"No, private.\"\n", (new ExecutionGateway($this->root))->prepareStage('SUB-1', 'build')->prompt);
        self::assertSame([], array_column($this->answeredStops('build'), 'rejections'));
    }

    /** "Only the first one" says nothing beside a single finding. */
    public function testTheAnswerToTheBudgetStandsWithEveryFindingItDecidesOn(): void
    {
        $this->setUpRun();
        $this->rejectUntilTheLastRound();
        // The question lists them in the order of the plan, whichever came in first.
        $this->review('blindspot-review', 'changes_required', self::BLINDSPOT, 'ctx:blindspot-3');
        $this->review('correctness-review', 'changes_required', self::CORRECTNESS, 'ctx:correctness-3');
        self::assertStringContainsString("\ncorrectness-review: " . self::CORRECTNESS . "\nblindspot-review: ", (string) $this->projection()->attention?->message);
        $this->answer('Fix only the first one.');

        $stops = $this->answeredStops('build');
        self::assertCount(1, $stops);
        self::assertSame('Human response to execution Attention', $stops[0]['human_answer_above'] ?? null, 'One pointer for all findings of the round.');
        self::assertSame(1, substr_count((new ExecutionGateway($this->root))->prepareStage('SUB-1', 'build')->prompt, 'Fix only the first one.'));
        self::assertSame([['correctness-review', self::CORRECTNESS], ['blindspot-review', self::BLINDSPOT]], array_map(static fn (array $rejection): array => [$rejection['stage'], $rejection['summary']], $stops[0]['rejections']));

        $this->buildRound(4);
        // The answer is due for the review that it is bound to, here the last one that rejected; the other one gets it in
        // the list.
        foreach (['correctness-review' => [self::CORRECTNESS, '1 of 2'], 'blindspot-review' => [self::BLINDSPOT, '2 of 2']] as $stage => $own) {
            $stops = $this->answeredStops($stage);
            self::assertSame([[$stage, ...$own]], array_map(static fn (array $stop): array => [$stop['stage'], $stop['summary'], $stop['finding']], $stops), 'its own report only');
            self::assertSame($stage === 'correctness-review' ? [null, 'Human response to execution Attention'] : ['Fix only the first one.', null], [$stops[0]['human_answer'] ?? null, $stops[0]['human_answer_above'] ?? null]);
            self::assertSame(1, substr_count((new ExecutionGateway($this->root))->prepareStage('SUB-1', $stage)->prompt, 'Fix only the first one.'));
            self::assertArrayNotHasKey('rejections', $stops[0]);
        }
    }

    private function rejectUntilTheLastRound(): void
    {
        for ($round = 1; $round < ExecutionStateStore::MAX_REVIEW_ROUNDS; ++$round) {
            $this->buildRound($round);
            $this->review('correctness-review', 'changes_required', 'Earlier.', 'ctx:correctness-' . $round);
            $this->review('blindspot-review', 'pass', null, 'ctx:blindspot-' . $round);
        }
        $this->buildRound(ExecutionStateStore::MAX_REVIEW_ROUNDS);
    }

    private function buildRound(int $round): void
    {
        file_put_contents($this->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$x = " . $round . "; }\n");
        [$exit, $payload] = $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build-' . $round, '--auto-verify']);
        self::assertSame(0, $exit, (string) json_encode($payload));
    }

    /** @return list<array<string, mixed>> */
    private function answeredStops(string $stageId): array
    {
        preg_match_all('/^<answered-stop-json>\n(.*)\n<\/answered-stop-json>$/m', (new ExecutionGateway($this->root))->prepareStage('SUB-1', $stageId)->prompt, $matches);

        return array_map(static fn (string $json): array => json_decode($json, true, 512, JSON_THROW_ON_ERROR)['answered_stop'], $matches[1]);
    }

    public function testAnOpenQuestionStopsTheRoundUntilItIsAnswered(): void
    {
        $this->setUpRun();
        $this->reachRound();
        [$exit] = $this->review('blindspot-review', 'needs_clarification', 'Is Foo::$x public API?');
        self::assertSame(1, $exit);
        $attention = $this->projection()->attention;
        self::assertNotNull($attention);
        self::assertSame(AttentionKind::CLARIFICATION_REQUIRED, $attention->kind);
        self::assertSame('blindspot-review', $attention->stageId);
        self::assertSame([], $this->projection()->openReviewStages);

        // The other review is not accepted past the open question.
        $before = $this->historyCount();
        [$exit, $payload] = $this->review('correctness-review', 'pass');
        self::assertSame(1, $exit);
        self::assertStringContainsString('Pipeline is waiting for attention', (string) $payload['message']);
        self::assertSame($before, $this->historyCount());

        (new AttentionResolutionStore($this->root))->record($this->plan(), $attention, $this->projection()->currentAttempt, 'lars', 'It is internal.');
        (new ExecutionGateway($this->root))->resolveAttention('SUB-1', $attention->id);
        self::assertSame('correctness-review', $this->projection()->currentStageId, 'The round resumes at its first review without a result.');
        self::assertSame(['correctness-review' => 1, 'blindspot-review' => 2], $this->projection()->openReviewStages);

        [$exit, $payload] = $this->review('blindspot-review', 'pass', null, 'ctx:blindspot-2');
        self::assertSame(0, $exit, (string) json_encode($payload));
        [$exit, $payload] = $this->review('correctness-review', 'pass');
        self::assertSame(0, $exit, (string) json_encode($payload));
        self::assertSame('verify', $this->projection()->currentStageId);
    }

    public function testEveryOutcomeOfARoundIsRecordedThroughTheEmittedGuidance(): void
    {
        $this->setUpRun();
        $this->reachRound();

        // (c) A reviewer question goes through the command for outcomes that are no verdict (#1958): it names the
        // stage, the context and the workspace like the verdict template, and cites no artifact.
        [, $blindspot] = $this->pipeline(['stage', 'SUB-1', '--stage', 'blindspot-review', '--workspace', $this->workspace]);
        $question = $blindspot['non_verdict_submission']['next_action'];
        self::assertSame(['blocked', 'needs_clarification', 'failed'], $blindspot['non_verdict_submission']['outcomes']);
        self::assertSame(
            'agent-loop pipeline submit SUB-1 --stage blindspot-review --outcome "<blocked|needs_clarification|failed>" --summary "<summary>"'
            . ' --context-id "<host-context-id>" --workspace ' . escapeshellarg($this->workspace),
            $question,
        );
        ob_start();
        (new WorkflowPipelineCommand($this->root))->run(['stage', 'SUB-1', '--stage', 'blindspot-review', '--workspace', $this->workspace]);
        self::assertStringContainsString("\nOther outcomes command: " . $question . "\n", (string) ob_get_clean());
        [$exit, $payload] = $this->pipeline($this->fromTemplate($question, [
            '"<blocked|needs_clarification|failed>"' => 'needs_clarification', '<summary>' => 'Is Foo::$x public API?', '<host-context-id>' => 'ctx:blindspot',
        ]));
        self::assertSame(1, $exit, (string) json_encode($payload));
        self::assertSame('waiting_for_attention', $payload['status'], (string) json_encode($payload));
        $attention = $this->projection()->attention;
        self::assertNotNull($attention);
        self::assertSame(AttentionKind::CLARIFICATION_REQUIRED, $attention->kind);
        self::assertSame('blindspot-review', $attention->stageId);
        self::assertSame('Is Foo::$x public API?', $attention->message);
        $this->answer('It is internal.');

        // Both reviews are open again; each takes its verdict through its own template.
        [, $blindspot] = $this->pipeline(['stage', 'SUB-1', '--stage', 'blindspot-review', '--workspace', $this->workspace]);
        [, $correctness] = $this->pipeline(['stage', 'SUB-1', '--stage', 'correctness-review', '--workspace', $this->workspace]);
        self::assertStringContainsString(' --stage correctness-review ', $correctness['non_verdict_submission']['next_action']);

        // (a) A pass.
        [$exit, $payload] = $this->pipeline($this->fromTemplate($blindspot['next_action'], [
            '"<pass|changes_required>"' => 'pass', '<summary>' => 'Reviewed the complete diff.', '<host-context-id>' => 'ctx:blindspot-2',
        ]));
        self::assertSame(0, $exit, (string) json_encode($payload));
        self::assertSame('correctness-review', $this->projection()->currentStageId);

        // (b) A changes_required with a typed finding, as the Result line describes.
        $finding = '{"id":"unread-property","severity":"FAIL","message":"Foo::$x is never read.","evidence":["src/Foo.php:2"]}';
        [$exit, $payload] = $this->pipeline([...$this->fromTemplate($correctness['next_action'], [
            '"<pass|changes_required>"' => 'changes_required', '<summary>' => self::CORRECTNESS, '<host-context-id>' => 'ctx:correctness',
        ]), '--finding', $finding]);
        self::assertSame(0, $exit, (string) json_encode($payload));
        self::assertSame('build', $this->projection()->currentStageId);

        // No exceptional outcome was recorded as a pass.
        $reviews = array_values(array_filter($this->results(), static fn (StageResult $result): bool => str_ends_with($result->stageId, '-review')));
        self::assertSame(
            [['blindspot-review', 'needs_clarification'], ['blindspot-review', 'pass'], ['correctness-review', 'changes_required']],
            array_map(static fn (StageResult $result): array => [$result->stageId, $result->outcome->value], $reviews),
        );
    }

    /**
     * Fill a submit template's placeholders the way a host would and split it like a shell.
     *
     * @param array<string, string> $placeholders
     *
     * @return list<string>
     */
    private function fromTemplate(string $template, array $placeholders): array
    {
        self::assertStringStartsWith('agent-loop pipeline submit ', $template);
        $filled = strtr(substr($template, strlen('agent-loop pipeline ')), $placeholders);
        self::assertStringNotContainsString('<', $filled, 'Every placeholder of the template must be one this test fills.');
        preg_match_all('/"([^"]*)"|\'([^\']*)\'|(\S+)/', $filled, $matches, PREG_SET_ORDER);

        return array_map(static fn (array $match): string => $match[count($match) - 1], $matches);
    }

    public function testEachQuestionOfARoundIsAnsweredToTheReviewThatAskedIt(): void
    {
        $this->setUpRun();
        $this->reachRound();

        // Both reviews ask before either has run again: the second answer must not replace the first.
        $this->review('blindspot-review', 'needs_clarification', 'Is Foo::$x public API?');
        $this->answer('Blind spot answer: it is internal.');
        $this->review('correctness-review', 'needs_clarification', 'May Foo::$x stay unread?');
        $this->answer('Correctness answer: yes, for now.');

        self::assertSame(['correctness-review' => 2, 'blindspot-review' => 2], $this->projection()->openReviewStages);
        $blindspot = $this->stagePrompt('blindspot-review');
        self::assertStringContainsString('Blind spot answer: it is internal.', $blindspot);
        self::assertStringNotContainsString('Correctness answer', $blindspot);
        $correctness = $this->stagePrompt('correctness-review');
        self::assertStringContainsString('Correctness answer: yes, for now.', $correctness);
        self::assertStringNotContainsString('Blind spot answer', $correctness);

        // An answer stays with its review until that review returns its next result, whichever review goes first.
        [$exit, $payload] = $this->review('correctness-review', 'pass', null, 'ctx:correctness-2');
        self::assertSame(0, $exit, (string) json_encode($payload));
        self::assertStringContainsString('Blind spot answer: it is internal.', $this->stagePrompt('blindspot-review'));
        [$exit, $payload] = $this->review('blindspot-review', 'pass', null, 'ctx:blindspot-2');
        self::assertSame(0, $exit, (string) json_encode($payload));
        self::assertSame('verify', $this->projection()->currentStageId);
        self::assertSame([], (new ExecutionStateStore($this->root))->find('SUB-1')?->routedReviewAttentionIds);
    }

    public function testAnAnswerSurvivesARecoveryWhileAnotherReviewOfTheRoundIsCurrent(): void
    {
        $this->setUpRun();
        $this->reachRound();
        $this->review('blindspot-review', 'needs_clarification', 'Is Foo::$x public API?');
        $this->answer('Blind spot answer: it is internal.');
        self::assertSame('correctness-review', $this->projection()->currentStageId);

        // The candidate changes under the open round: recovery reopens build while the asking review is not current.
        file_put_contents($this->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$x = 2; }\n");
        [, $status] = $this->pipeline(['status', 'SUB-1', '--workspace', $this->workspace]);
        [$exit, $recovered] = $this->pipeline(['recover', 'SUB-1', '--candidate', (string) $status['workspace_candidate'], '--workspace', $this->workspace]);
        self::assertSame(0, $exit, (string) json_encode($recovered));
        self::assertSame('build', $this->projection()->currentStageId);

        [$exit, $payload] = $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build-2', '--auto-verify']);
        self::assertSame(0, $exit, (string) json_encode($payload));
        self::assertSame('correctness-review', $this->projection()->currentStageId);
        self::assertStringContainsString('Blind spot answer: it is internal.', $this->stagePrompt('blindspot-review'));
        self::assertStringNotContainsString('Blind spot answer', $this->stagePrompt('correctness-review'));
    }

    public function testTheReviewsOfARoundMayNotShareAContext(): void
    {
        $this->setUpRun();
        $this->reachRound();
        [$exit] = $this->review('blindspot-review', 'pass', null, 'ctx:shared');
        self::assertSame(0, $exit);
        $before = $this->historyCount();
        [$exit, $payload] = $this->review('correctness-review', 'pass', null, 'ctx:shared');
        self::assertSame(1, $exit);
        self::assertStringContainsString('CONTEXT_REUSE_FORBIDDEN', (string) $payload['message']);
        self::assertStringContainsString('reused the context of blindspot-review in the same review round', (string) $payload['message']);
        self::assertSame($before, $this->historyCount());

        [$exit] = $this->review('correctness-review', 'pass');
        self::assertSame(0, $exit);
        [$exit, $payload] = $this->pipeline(['run', 'SUB-1', '--workspace', $this->workspace]);
        self::assertSame(0, $exit, (string) json_encode($payload));
        self::assertNull($this->projection()->currentStageId);
        // The close gate reads the reviews once the reviewed candidate is in the repository.
        copy($this->workspace . '/src/Foo.php', $this->root . '/src/Foo.php');
        self::assertStringNotContainsString('shares its context', $this->closeGateReason());

        // The close gate checks the stored results again, so a state that carries one context for both is not closed.
        $path = (new ExecutionStateStore($this->root))->path('SUB-1');
        file_put_contents($path, str_replace('ctx:shared', 'ctx:correctness-review', (string) file_get_contents($path)));
        self::assertStringContainsString(
            'semantic review stage correctness-review shares its context with blindspot-review of the same review round',
            $this->closeGateReason(),
        );
    }

    /** @return list<string> */
    private static function round(ExecutionProfile $profile): array
    {
        $round = [];
        foreach ($profile->stages as $stage) {
            if ($stage->reviewRound) {
                $round[] = $stage->id;
            }
        }

        return $round;
    }

    /**
     * Requires exactly one closing tag, so the text of a remark cannot close its block.
     *
     * @return array<string, mixed>
     */
    private static function block(string $prompt, string $tag, string $key): array
    {
        self::assertSame(1, substr_count($prompt, '</' . $tag . '>'));
        $data = json_decode(explode("\n</" . $tag . '>', explode('<' . $tag . ">\n", $prompt)[1] ?? '')[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertIsArray($data[$key] ?? null);

        return $data[$key];
    }

    private static function finding(string $id, string $severity, string $message): string
    {
        return json_encode(['id' => $id, 'severity' => $severity, 'message' => $message, 'evidence' => ['src/Foo.php:2']], JSON_THROW_ON_ERROR);
    }

    /** @param list<string> $profile */
    private function setUpRun(array $profile = ['--profile', 'standard']): void
    {
        if (isset($this->root)) {
            $this->tearDown();
        }
        $suffix = bin2hex(random_bytes(5));
        $this->root = sys_get_temp_dir() . '/agent-loop-round-' . $suffix;
        $this->workspace = sys_get_temp_dir() . '/agent-loop-round-ws-' . $suffix;
        mkdir($this->root . '/.agent-loop/learning', 0o775, true);
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/\n/vendor/\n");
        $this->git($this->root, 'init', '-q');
        $this->git($this->root, 'config', 'user.email', 'x@y.test');
        $this->git($this->root, 'config', 'user.name', 'X');
        $this->git($this->root, 'add', '.');
        $this->git($this->root, 'commit', '-qm', 'base');
        $base = $this->git($this->root, 'rev-parse', 'HEAD');
        $this->git($this->root, 'worktree', 'add', '-q', '--detach', $this->workspace, $base);

        ob_start();
        try {
            $exits = [
                (new WorkflowPlanCommand($this->root))->run([
                    'SUB-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Change Foo.',
                    '--validation', 'php -l src/Foo.php', '--base-commit', $base,
                ]),
                (new WorkflowApproveCommand($this->root))->run(['SUB-1', '--revision', '1', '--by', 'approver']),
                (new WorkflowExecutionProfileCommand($this->root))->run(['SUB-1', ...$profile, '--by', 'approver']),
                (new HostFrontDoorCommand($this->root))->run('enter', ['SUB-1', '--format=json']),
            ];
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame([0, 0, 0, 0], $exits, $output);

        [$exit] = $this->submit(['--outcome', 'completed']);
        self::assertSame(0, $exit);
        self::assertSame('build', $this->projection()->currentStageId);
    }

    private function reachRound(): void
    {
        file_put_contents($this->workspace . '/src/Foo.php', "<?php\nfinal class Foo { public int \$x = 1; }\n");
        [$exit, $payload] = $this->submit(['--outcome', 'completed', '--context-id', 'ctx:build-1', '--auto-verify']);
        self::assertSame(0, $exit, (string) json_encode($payload));
    }

    /** @return array{0: int, 1: array<array-key, mixed>} */
    private function review(string $stageId, string $outcome, ?string $summary = null, ?string $contextId = null): array
    {
        return $this->submit([
            '--stage', $stageId, '--outcome', $outcome, '--artifact', 'src/Foo.php',
            ...($summary === null ? [] : ['--summary', $summary]),
            '--context-id', $contextId ?? 'ctx:' . $stageId,
        ]);
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{0: int, 1: array<array-key, mixed>}
     */
    private function submit(array $arguments): array
    {
        $result = $this->pipeline(['submit', 'SUB-1', ...$arguments, '--workspace', $this->workspace]);
        $this->assertTheFlowShowsWhereTheRunIs();

        return $result;
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{0: int, 1: array<array-key, mixed>}
     */
    private function pipeline(array $arguments): array
    {
        $level = ob_get_level();
        ob_start();
        try {
            $exit = (new WorkflowPipelineCommand($this->root))->run([...$arguments, '--format=json']);
            $output = (string) ob_get_clean();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
        $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return [$exit, $decoded];
    }

    private function answer(string $response): void
    {
        $attention = $this->projection()->attention;
        self::assertNotNull($attention);
        (new AttentionResolutionStore($this->root))->record($this->plan(), $attention, $this->projection()->currentAttempt, 'lars', $response);
        (new ExecutionGateway($this->root))->resolveAttention('SUB-1', $attention->id);
        $this->assertTheFlowShowsWhereTheRunIs();
    }

    /** ExecutionStateStore decides where the Run goes; the flow a consumer draws has to say the same after every result. */
    private function assertTheFlowShowsWhereTheRunIs(): void
    {
        $flow = (new ExecutionFlowProjector())->forTask($this->root, 'SUB-1');
        self::assertNotNull($flow);
        $projection = $this->projection();
        $attempts = [];
        $waiting = [];
        foreach ($flow->stages as $stage) {
            if ($stage->status === ExecutionFlowStageStatus::CURRENT) {
                $attempts[$stage->id] = $stage->attempt;
            }
            if ($stage->status === ExecutionFlowStageStatus::WAITING) {
                $waiting[] = $stage->id;
            }
        }
        $current = $projection->currentStageId;
        self::assertSame($projection->attention === null ? [] : [$current], $waiting);
        self::assertSame(match (true) {
            $projection->attention !== null || $current === null => [],
            $projection->openReviewStages !== [] => $projection->openReviewStages,
            default => [$current => $projection->currentAttempt],
        }, $attempts);
        self::assertSame($projection->complete(), $flow->complete);
        self::assertSame(
            array_map(static fn (StageResult $result): array => [$result->stageId, $result->attempt, $result->outcome], $this->results()),
            array_map(static fn (ExecutionFlowTransition $transition): array => [$transition->stageId, $transition->attempt, $transition->outcome], $flow->transitions),
        );
        $last = $flow->transitions[array_key_last($flow->transitions) ?? 0] ?? null;
        foreach ($last->routes ?? [] as $number) {
            $target = $flow->routes[$number]->to;
            self::assertTrue($target === $current || isset($projection->openReviewStages[$target]), 'A taken route has to lead to where the Run is.');
        }
        if ($last !== null && $last->routes === [] && $projection->attention === null) {
            self::assertContains($current, [$last->stageId, ...array_keys($projection->openReviewStages)], 'Without a route the Run is still where it was.');
        }
    }

    private function stagePrompt(string $stageId): string
    {
        [$exit, $payload] = $this->pipeline(['stage', 'SUB-1', '--stage', $stageId, '--workspace', $this->workspace]);
        self::assertSame(0, $exit, (string) json_encode($payload));

        return (string) json_encode($payload, JSON_UNESCAPED_SLASHES);
    }

    private function closeGateReason(): string
    {
        ob_start();
        (new WorkflowStatusCommand($this->root))->run(['SUB-1', '--format=json']);
        $status = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($status);

        return (string) json_encode($status['verification'] ?? null);
    }

    private function plan(): ExecutionPlan
    {
        return (new ExecutionPlanStore($this->root))->load('SUB-1');
    }

    private function projection(): ExecutionProjection
    {
        return (new ExecutionGateway($this->root))->projection('SUB-1');
    }

    private function historyCount(): int
    {
        return count((new ExecutionStateStore($this->root))->find('SUB-1')->history ?? []);
    }

    /** @return list<\voku\AgentLoop\Execution\StageResult> */
    private function results(): array
    {
        $results = [];
        foreach ((new ExecutionStateStore($this->root))->find('SUB-1')->history ?? [] as $accepted) {
            $results[] = $accepted->result;
        }

        return $results;
    }

    private function git(string $directory, string ...$arguments): string
    {
        exec('git -C ' . escapeshellarg($directory) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));

        return trim(implode("\n", $output));
    }
}
