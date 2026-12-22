<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\Tests\Support\VerifyStageRunFixture;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\WorkflowDecisionCardFactory;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionTextRenderer;
use voku\AgentLoop\Workflow\WorkflowInteractionCommand;
use voku\AgentLoop\Workflow\WorkflowPipelineCommand;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;
use voku\AgentLoop\Workflow\WorkflowReviewReportReader;

/**
 * #1185: a developer must be able to answer a consequential decision from the first phone screen.
 * A 390 px wide, 844 px tall phone with a 14 px monospace font shows about 44 columns and 35 lines, so
 * the decision, the goal, what waits and the first exact command must fit there once wrapped.
 *
 * @internal
 */
final class DecisionFirstPresentationTest extends TestCase
{
    private const int COLUMNS = 44;
    private const int SCREEN_LINES = 35;

    /** A real Contract goal of this size (GH-1185-M) pushed the old question onto screen 4. */
    private const string GOAL = 'A developer can understand and answer a consequential decision from the first phone screen. '
        . 'Every decision card gains owner-fact fields question, goal and blocked; the text renderer and the waiting '
        . 'pipeline status lead with them and the choices, details after. The complete card and JSON payload stay unchanged.';

    private string $root;

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        foreach (['AGENT_LOOP_INTERACTION_DIR', 'AGENT_LOOP_HOST_SESSION_ID'] as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
        $this->root = sys_get_temp_dir() . '/agent-loop-decision-first-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/\n");
        $git = 'git -C ' . escapeshellarg($this->root);
        exec("$git init -q && $git config user.email tests@example.test && $git config user.name Tests && $git add -A && $git commit -qm base", $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testContractApprovalFitsTheFirstPhoneScreenInEnglishAndGerman(): void
    {
        $scope = [];
        for ($i = 1; $i <= 14; ++$i) {
            $scope[] = '--file';
            $scope[] = 'src/Workflow/LongDecisionScopeFile' . $i . '.php';
        }
        ob_start();
        $exit = (new WorkflowPlanCommand($this->root))->run(['DEMO-1', '--by', 'lars', ...$scope, '--goal', self::GOAL, '--non-goal', 'No new package.', '--validation', 'php -l src/Foo.php']);
        $planned = (string) ob_get_clean();
        self::assertSame(0, $exit, $planned);

        $card = $this->enterJson()['human_decision']['card'];
        self::assertSame('Approve Contract DEMO-1 revision 1?', $card['question']);
        self::assertSame(self::GOAL, $card['goal']);
        self::assertSame('All work on DEMO-1: nothing is edited until a revision is approved.', $card['blocked']);

        $approve = 'agent-loop workflow approve DEMO-1 --revision 1 --by <named-actor>' . ApprovalCommandDigest::suffix($this->root, 'DEMO-1') . '';

        // Default text: the brief. The question and the goal open it; the rest of the card is not printed.
        $short = $this->enterText();
        self::assertSame('Decision: Approve Contract DEMO-1 revision 1?', explode("\n", $short)[4], $short);
        $this->assertOnFirstScreen($short, [
            'Decision: Approve Contract DEMO-1 revision 1?',
            'A developer can understand',
            'payload stay unchanged.',
        ]);
        // Every approval blocks all work until a revision is approved: only the full card repeats it.
        self::assertStringNotContainsString("\nBlocked: ", $short);
        self::assertStringContainsString("\n  src/Workflow/LongDecisionScopeFile14.php\nOut of scope: No new package.\n", $short, 'a long scope is listed whole, not cut');
        self::assertStringContainsString("\nCommands:\n  Approve: " . $approve . "\n", $short);
        self::assertSame(1, substr_count($short, $approve), 'each command prints once');
        foreach (["\nDetails:\n", 'Decision required:', 'Contract details', 'Approval action:', "\nContext:"] as $detail) {
            self::assertStringNotContainsString($detail, $short);
        }

        // --details: the full card follows the brief, decision first (#1185), and drops nothing.
        $english = $this->cardPart($this->enterText('--details'));
        $this->assertOnFirstScreen($english, [
            'Decision: Approve Contract DEMO-1 revision 1?',
            'A developer can understand',
            'payload stay unchanged.',
            'Blocked: All work on DEMO-1',
            $approve,
        ]);
        // Nothing the card printed before is dropped: it follows under Details.
        self::assertStringContainsString("\nDetails:\n", $english);
        self::assertStringContainsString("  - src/Workflow/LongDecisionScopeFile14.php\nOut of scope:\n  - No new package.", $english);
        self::assertStringContainsString('Approval action: ' . $approve, $english);
        self::assertLessThan(strpos($english, "\nDetails:\n"), strpos($english, 'Decision: '));

        $this->useGermanSession();
        $shortGerman = $this->enterText();
        self::assertSame('Entscheidung: Contract DEMO-1 Revision 1 freigeben?', explode("\n", $shortGerman)[4], $shortGerman);
        $this->assertOnFirstScreen($shortGerman, ['Entscheidung: Contract DEMO-1 Revision 1 freigeben?', 'A developer can understand']);
        self::assertStringNotContainsString("\nBlockiert: ", $shortGerman);
        self::assertStringContainsString("\nBefehle:\n", $shortGerman);
        // approve_and_continue extends the same command, so the plain one is counted as its own row.
        self::assertSame(1, substr_count($shortGerman, $approve . "\n"));
        $this->assertOnFirstScreen($this->cardPart($this->enterText('--details')), [
            'Entscheidung: Contract DEMO-1 Revision 1 freigeben?',
            'A developer can understand',
            'Blockiert: Alle Arbeit an DEMO-1',
            $approve,
        ]);
    }

    public function testAStoppedPipelineLeadsWithTheDecisionInEnglishAndGerman(): void
    {
        $fixture = new VerifyStageRunFixture();
        try {
            $fixture->reachVerifyWith("<?php\nfinal class Foo { public const int VALUE = 1; }\n");
            copy($fixture->workspace . '/src/Foo.php', $fixture->root . '/src/Foo.php');
            $this->finish($fixture->root);
            $review = (new WorkflowReviewReportReader($fixture->root))->read('VER-1');
            $this->finish($fixture->root, '--reviewed-report-sha256', (string) ($review['sha256'] ?? ''), '--by', 'reviewer');
            mkdir($fixture->root . '/.agent-loop/tasks', 0o775, true);
            file_put_contents($fixture->root . '/.agent-loop/tasks/VER-1.md', '');
            self::assertFalse((new ExecutionGateway($fixture->root))->runDeterministicStage('VER-1', 'verify', $fixture->workspace)->complete());

            ob_start();
            (new WorkflowPipelineCommand($fixture->root))->run(['status', 'VER-1', '--format=json']);
            $status = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($status);
            $card = $status['human_decision']['card'];
            self::assertSame('How should the stopped verify stage (runner_failed) of VER-1 be resolved?', $card['question']);
            self::assertSame('Change Foo.', $card['goal'], 'the Contract goal now reaches gate cards beyond approval');
            self::assertSame('The pipeline of VER-1 stays stopped at the verify stage.', $card['blocked']);

            $english = $this->statusText($fixture->root);
            self::assertStringStartsWith("Decision: How should the stopped verify stage (runner_failed) of VER-1 be resolved?\nGoal: Change Foo.\n", $english);
            $this->assertOnFirstScreen($english, [
                'Decision: How should the stopped verify stage',
                'Goal: Change Foo.',
                'Blocked: The pipeline of VER-1',
            ]);
            // The brief carries no command; each choice's command follows it once, under its label.
            self::assertSame($status['human_decision']['brief']['lines'], array_slice(explode("\n", $english), 0, count($status['human_decision']['brief']['lines'])));
            self::assertSame(1, substr_count($english, "\nCommands:\n"));
            // Choices that share the resolve command print it once, under all their labels.
            $sharing = array_column(array_filter($card['choices'], static fn (array $choice): bool => $choice['command'] === $status['next_action']), 'label');
            self::assertContains('Fix the cause, then resolve', $sharing);
            self::assertSame(1, substr_count($english, '  ' . implode(' / ', $sharing) . ': ' . $status['next_action'] . "\n"));
            self::assertStringNotContainsString("\nDetails:\n", $english);
            // The status lines and the stage's own message follow the decision; none is dropped.
            self::assertLessThan(strpos($english, 'agent-loop pipeline status VER-1'), strpos($english, 'Decision: '));
            self::assertStringContainsString('[ATTENTION] ', $english);
            self::assertStringContainsString('Next: ' . $status['next_action'], $english);

            putenv('AGENT_LOOP_INTERACTION_DIR=' . $this->root . '/interaction');
            putenv('AGENT_LOOP_HOST_SESSION_ID=sess-de');
            ob_start();
            (new WorkflowInteractionCommand())->run(['sess-de', 'collaborative']);
            (new WorkflowInteractionCommand())->run(['sess-de', '--language=de-DE']);
            ob_end_clean();
            $german = $this->statusText($fixture->root);
            $this->assertOnFirstScreen($german, [
                'Entscheidung: Wie soll die angehaltene Stage verify',
                'Blockiert: Die Pipeline von VER-1',
            ]);
            self::assertStringContainsString("\nBefehle:\n", $german);
            self::assertStringContainsString(': ' . $status['next_action'] . "\n", $german);
        } finally {
            $fixture->remove();
        }
    }

    public function testEveryCardTypeStatesItsQuestionAndBlockedWorkAndNoAdvice(): void
    {
        $factory = WorkflowDecisionCardFactory::forRoot($this->root);
        $types = ['contract_interview', 'review_acknowledgement', 'learning_disposition', 'execution_attention', 'risk_acceptance', 'contract_rejection', 'contract_supersession', 'human_authority'];
        foreach ($types as $type) {
            $card = $factory->forDecision($type, 'DEMO-9', 'agent-loop finish DEMO-9', [])->toArray();
            self::assertIsString($card['question'], $type);
            self::assertStringContainsString('DEMO-9', $card['question'], $type);
            self::assertIsString($card['blocked'], $type);
            self::assertNull($card['goal'], $type . ': no Contract, so no goal is claimed');
            foreach (['recommendation', 'benefit', 'cost'] as $advice) {
                self::assertArrayNotHasKey($advice, $card, $type . ' carries owner facts only');
            }
            $text = (new WorkflowHumanDecisionTextRenderer($this->root))->renderCard($factory->forDecision($type, 'DEMO-9', 'agent-loop finish DEMO-9', []), MessageCatalog::forLanguage('en'));
            self::assertStringNotContainsString("\nGoal:", $text, $type . ': an unknown goal is omitted, not printed as unknown');
            self::assertStringContainsString("\nDetails:\n", $text, $type);
            self::assertStringContainsString("\nAvailable choices:\n", $text, $type . ': the full choices stay under Details');
        }
    }

    public function testATaskValidityQuestionClaimsOnlyWhatItsCardOffers(): void
    {
        $factory = WorkflowDecisionCardFactory::forRoot($this->root);
        $card = static fn (array $validity): array => $factory->forDecision('human_authority', 'DEMO-9', 'agent-loop enter DEMO-9', ['task_validity' => $validity])->toArray();

        $failed = $card(['reason' => 'issue_provider_failed', 'card_id' => 'DEMO-9']);
        self::assertSame('The external issue of DEMO-9 could not be checked: how should the task continue?', $failed['question'], 'a failed provider is not a board that dropped the task');

        $noContract = $card(['reason' => 'card_dropped', 'card_id' => 'DEMO-9']);
        self::assertSame([], array_intersect(['retire_run', 'supersede', 'reject', 'retire'], array_column($noContract['choices'], 'id')));
        self::assertSame('The board no longer wants DEMO-9: how should the task continue?', $noContract['question'], 'no give-up choice, so the question offers none');

        $withContract = $card(['reason' => 'card_dropped', 'card_id' => 'DEMO-9', 'contract_revision' => 1, 'contract_status' => 'candidate']);
        self::assertContains('reject', array_column($withContract['choices'], 'id'));
        self::assertSame('The board no longer wants DEMO-9: continue it or give it up?', $withContract['question']);
    }

    /** @param list<string> $needles */
    private function assertOnFirstScreen(string $text, array $needles): void
    {
        $screen = implode("\n", array_slice($this->wrap($text), 0, self::SCREEN_LINES));
        // wrap() breaks a long token such as the approval's content digest mid-word, so whitespace is ignored.
        $flat = preg_replace('/\s+/', '', $screen) ?? $screen;
        foreach ($needles as $needle) {
            self::assertStringContainsString(preg_replace('/\s+/', '', $needle) ?? $needle, $flat, "Not on the first phone screen:\n" . $screen);
        }
    }

    /** @return list<string> Lines as a 44-column phone shows them; long tokens break mid-word. */
    private function wrap(string $text): array
    {
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            foreach (explode("\n", wordwrap($line, self::COLUMNS, "\n", true)) as $wrapped) {
                $lines[] = $wrapped;
            }
        }

        return $lines;
    }

    private function useGermanSession(): void
    {
        putenv('AGENT_LOOP_INTERACTION_DIR=' . $this->root . '/interaction');
        putenv('AGENT_LOOP_HOST_SESSION_ID=sess-de');
        ob_start();
        (new WorkflowInteractionCommand())->run(['sess-de', 'collaborative']);
        (new WorkflowInteractionCommand())->run(['sess-de', '--language=de-DE']);
        ob_end_clean();
    }

    /** The `enter` text output; `--details` adds the full card after the brief. */
    private function enterText(string ...$options): string
    {
        ob_start();
        (new HostFrontDoorCommand($this->root))->run('enter', ['DEMO-1', ...array_values($options)]);

        return (string) ob_get_clean();
    }

    /** The full card of an `enter --details` text output, without the rows before it. */
    private function cardPart(string $text): string
    {
        $start = strpos($text, 'Decision required:');
        if ($start === false) {
            $start = strpos($text, 'Entscheidung erforderlich:');
        }
        self::assertNotFalse($start, $text);

        return substr($text, $start);
    }

    /** @return array<string, mixed> */
    private function enterJson(): array
    {
        ob_start();
        (new HostFrontDoorApplication($this->root))->run('enter', ['DEMO-1', '--details', '--format=json']);
        $decoded = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function statusText(string $root): string
    {
        ob_start();
        (new WorkflowPipelineCommand($root))->run(['status', 'VER-1']);

        return (string) ob_get_clean();
    }

    private function finish(string $root, string ...$options): void
    {
        ob_start();
        (new HostFrontDoorApplication($root))->run('finish', array_values(['VER-1', '--details', '--format=json', ...$options]));
        ob_end_clean();
    }
}
