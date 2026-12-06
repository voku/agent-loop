<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowValidationRunner;
use voku\AgentSession\SessionStore;

/**
 * #1518 lifecycle proof: real governed pipelines whose validation commands are counting fixture scripts. Each scenario
 * runs once with only the acceptance list (today's behaviour: every validation stage runs it) and once with the split
 * lists that the dogfood default declares (pre-review: static + fast tests; acceptance: the full gate).
 */
final class ExecutionValidationPhaseScenarioTest extends TestCase
{
    private const string IMPLEMENTATION = "<?php\nfinal class Foo { public int \$x = 1; }\n";
    private const string BROKEN = "<?php\nfinal class Foo { public int \$x = 1; } // BUG\n";

    /** @var list<string> */
    private array $paths = [];

    private ?VerifyStageRunFixture $fixture = null;

    protected function tearDown(): void
    {
        $this->fixture?->remove();
        foreach ($this->paths as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    /**
     * @return iterable<string, array{list<string>, list<StageOutcome>, bool, list<string>}>
     */
    public static function scenarios(): iterable
    {
        $docs = "<?php\n/** Documents Foo. */\nfinal class Foo {}\n";
        $repair1 = self::IMPLEMENTATION . "// review repair 1: wording\n";
        $repair2 = $repair1 . "// review repair 2: wording\n";
        $three = [self::IMPLEMENTATION, $repair1, $repair2];
        $threeReviews = [StageOutcome::CHANGES_REQUIRED, StageOutcome::CHANGES_REQUIRED, StageOutcome::PASS];

        yield '1 documentation only, acceptance list only' => [[$docs], [StageOutcome::PASS], false, [
            'pre-review-validation#1 C=1',
            'verify#1 reused=1',
            'finish C=0',
        ]];
        yield '1 documentation only, split lists' => [[$docs], [StageOutcome::PASS], true, [
            'pre-review-validation#1 S=1 F=1',
            'verify#1 C=1',
            'finish C=0',
        ]];
        yield '2 PHP implementation, acceptance list only' => [[self::IMPLEMENTATION], [StageOutcome::PASS], false, [
            'pre-review-validation#1 C=1',
            'verify#1 reused=1',
            'finish C=0',
        ]];
        yield '2 PHP implementation, split lists' => [[self::IMPLEMENTATION], [StageOutcome::PASS], true, [
            'pre-review-validation#1 S=1 F=1',
            'verify#1 C=1',
            'finish C=0',
        ]];
        yield '3 implementation and two documentation-only review repairs, acceptance list only' => [$three, $threeReviews, false, [
            'pre-review-validation#1 C=1',
            'pre-review-validation#2 C=1',
            'pre-review-validation#3 C=1',
            'verify#1 reused=1',
            'finish C=0',
        ]];
        yield '3 implementation and two documentation-only review repairs, split lists' => [$three, $threeReviews, true, [
            'pre-review-validation#1 S=1 F=1',
            'pre-review-validation#2 S=1 F=1',
            'pre-review-validation#3 S=1 F=1',
            'verify#1 C=1',
            'finish C=0',
        ]];
        yield '4 failed final acceptance and a behavioural repair, acceptance list only' => [[self::BROKEN, self::IMPLEMENTATION], [StageOutcome::PASS], false, [
            'pre-review-validation#1 C=1',
            'pre-review-validation#2 C=1',
            'verify#1 reused=1',
            'finish C=0',
        ]];
        yield '4 failed final acceptance and a behavioural repair, split lists' => [[self::BROKEN, self::IMPLEMENTATION], [StageOutcome::PASS, StageOutcome::PASS], true, [
            'pre-review-validation#1 S=1 F=1',
            'verify#1 C=1',
            'pre-review-validation#2 S=1 F=1',
            'verify#2 C=1',
            'finish C=0',
        ]];
    }

    /**
     * @param list<string>       $sources  the candidate each build attempt writes, in order
     * @param list<StageOutcome> $reviews  each review attempt's verdict, in order
     * @param list<string>       $expected per validation stage attempt, how often each command executed
     */
    #[DataProvider('scenarios')]
    public function testScenario(array $sources, array $reviews, bool $split, array $expected): void
    {
        $counters = ['S' => $this->path(), 'F' => $this->path(), 'C' => $this->path()];
        $static = $this->counting($counters['S']);
        $fast = $this->counting($counters['F']);
        $full = $this->counting($counters['C'], failOnBug: true);
        $acceptance = [$full];
        $preReview = $split ? [$static, $fast] : [];

        $fixture = $this->fixture = new VerifyStageRunFixture(true);
        $fixture->reachPreReviewWith((string) array_shift($sources), $acceptance, preReviewValidation: $preReview);
        $gateway = new ExecutionGateway($fixture->root);
        $candidates = [$fixture->candidate()];

        $log = [];
        $guard = 0;
        while (!($projection = $gateway->projection('VER-1'))->complete()) {
            self::assertNull($projection->attention, 'no human Attention in a scenario');
            self::assertLessThan(20, ++$guard);
            $stage = (string) $projection->currentStageId;
            if ($stage === 'build') {
                $candidates[] = $fixture->build((string) array_shift($sources));
                continue;
            }
            if ($stage === 'review') {
                $fixture->submit($gateway, $gateway->prepareStage('VER-1', 'review'), array_shift($reviews) ?? StageOutcome::PASS, $fixture->candidate(), 'ctx:review:' . $guard);
                continue;
            }
            $attempt = $gateway->prepareStage('VER-1', $stage)->attempt;
            $before = $this->counts($counters);
            $gateway->runDeterministicStage('VER-1', $stage, $fixture->root);
            $log[] = $stage . '#' . $attempt . $this->delta($before, $this->counts($counters)) . $this->reused($fixture);
        }

        $final = $gateway->projection('VER-1');
        self::assertSame($candidates[array_key_last($candidates)], $final->candidateRevision, 'the last built candidate is the accepted one');
        self::assertCount(count(array_unique($candidates)), $candidates, 'every repair is a new candidate revision');
        self::assertSame([], $sources, 'every scripted build ran');

        $before = $this->counts($counters);
        $this->finish($fixture);
        $log[] = 'finish' . ($this->delta($before, $this->counts($counters)) ?: ' C=0');
        $evidence = $this->selection($fixture)->currentFor($full);
        self::assertSame(WorkflowValidationRunner::RECORDED_BY_REUSED, $evidence?->recordedBy, 'finish reused the passing acceptance command');

        self::assertSame($expected, $log);
        $state = (new ExecutionStateStore($fixture->root))->find('VER-1');
        self::assertNotNull($state);
        $verify = array_filter($state->history, static fn ($entry): bool => $entry->result->stageId === 'verify');
        $lastVerify = end($verify);
        self::assertNotFalse($lastVerify);
        self::assertSame(StageOutcome::PASS, $lastVerify->result->outcome, 'final acceptance passed');
    }

    /**
     * @param array<string, string> $counters
     * @return array<string, int>
     */
    private function counts(array $counters): array
    {
        return array_map(static fn (string $path): int => is_file($path) ? strlen((string) file_get_contents($path)) : 0, $counters);
    }

    /**
     * @param array<string, int> $before
     * @param array<string, int> $after
     */
    private function delta(array $before, array $after): string
    {
        $parts = '';
        foreach ($after as $name => $count) {
            if ($count !== $before[$name]) {
                $parts .= ' ' . $name . '=' . ($count - $before[$name]);
            }
        }

        return $parts;
    }

    /** How many commands the stage just recorded reused instead of executing. */
    private function reused(VerifyStageRunFixture $fixture): string
    {
        $state = (new ExecutionStateStore($fixture->root))->find('VER-1');
        self::assertNotNull($state);
        $history = $state->history;
        $last = end($history);
        self::assertNotFalse($last);
        $reused = substr_count($last->result->summary, '[REUSED] ');

        return $reused === 0 ? '' : ' reused=' . $reused;
    }

    private function selection(VerifyStageRunFixture $fixture): \voku\AgentSession\ValidationEvidenceSelection
    {
        $contract = (new TaskContractStore($fixture->root))->load('VER-1');
        $run = (new GovernedRunStore($fixture->root))->find('VER-1');
        self::assertNotNull($run);

        return (new \voku\AgentSession\ValidationEvidenceStore())->select(
            (new SessionStore())->load((new ProjectLayout($fixture->root))->sessionsRoot(), $run->sessionId),
            $contract->revision,
            \voku\AgentLoop\Workflow\ImplementationSnapshot::capture($fixture->root, $contract)->digest,
            $contract->validation,
        );
    }

    private function finish(VerifyStageRunFixture $fixture): void
    {
        $contract = (new TaskContractStore($fixture->root))->load('VER-1');
        $run = (new GovernedRunStore($fixture->root))->find('VER-1');
        self::assertNotNull($run);
        $session = (new SessionStore())->load((new ProjectLayout($fixture->root))->sessionsRoot(), $run->sessionId);
        (new WorkflowValidationRunner($fixture->root))->run($contract, $run, $session);
    }

    private function path(): string
    {
        return $this->paths[] = sys_get_temp_dir() . '/agent-loop-scenario-counter-' . bin2hex(random_bytes(5));
    }

    /** A fixture command that counts its invocations; with `$failOnBug` it exits 1 while the candidate carries BUG. */
    private function counting(string $counter, bool $failOnBug = false): string
    {
        $code = 'file_put_contents(' . var_export($counter, true) . ', "x", FILE_APPEND);';
        if ($failOnBug) {
            $code .= ' exit(str_contains((string) file_get_contents("src/Foo.php"), "BUG") ? 1 : 0);';
        }

        return 'php -r ' . escapeshellarg($code);
    }
}
