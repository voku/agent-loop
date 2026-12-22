<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowDecisionCard;
use voku\AgentLoop\Workflow\WorkflowDecisionCardFactory;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionProjector;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionTextRenderer;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;

/**
 * #1518: a project may declare `contract.validation.pre_review` in `.agent-loop/init.json`. A new Contract copies it
 * from the file as committed at its base; an explicit list replaces it; `--no-pre-review-validation` opts out; a
 * later revision keeps the list (or the opt-out) of the revision it replaces. The approval card labels how the list
 * compares with the project default at the Contract base, without claiming provenance.
 */
final class WorkflowPlanPreReviewDefaultTest extends TestCase
{
    private const array DEFAULT = ['php -l src/Foo.php', 'composer test:fast'];

    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-pre-review-default-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/src', 0o775, true);
        $this->git('init', '-q');
        $this->git('config', 'user.email', 'x@y.test');
        $this->git('config', 'user.name', 'X');
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        $this->git('add', 'src/Foo.php');
        $this->git('commit', '-qm', 'base');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testANewContractCopiesTheCommittedProjectDefaultAndSaysSo(): void
    {
        $this->commitDefault(self::DEFAULT);
        [$exit, $output] = $this->plan([]);

        self::assertSame(0, $exit, $output);
        self::assertSame(self::DEFAULT, $this->contract()->preReviewValidation);
        self::assertSame(['composer ci'], $this->contract()->validation, 'the acceptance list stays the declared one');
        self::assertStringContainsString('[NOTE] workflow plan: pre-review validation copied from contract.validation.pre_review in .agent-loop/init.json at ', $output);
        self::assertStringContainsString('it runs only once this revision is approved', $output);
    }

    public function testTheJsonResultCarriesTheResolutionNote(): void
    {
        $this->commitDefault(self::DEFAULT);
        [$exit, $output] = $this->plan(['--format', 'json']);

        self::assertSame(0, $exit, $output);
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        self::assertSame(self::DEFAULT, $payload['pre_review_validation'] ?? null);
        self::assertIsArray($payload['notes'] ?? null);
        self::assertStringContainsString('copied from contract.validation.pre_review', implode("\n", $payload['notes']));
    }

    public function testAnUncommittedProjectDefaultIsNotUsed(): void
    {
        $this->writeDefault(self::DEFAULT);
        [$exit, $output] = $this->plan([]);

        self::assertSame(0, $exit, $output);
        self::assertSame([], $this->contract()->preReviewValidation);
        self::assertStringNotContainsString('[NOTE]', $output);
    }

    public function testAnExplicitListReplacesTheProjectDefault(): void
    {
        $this->commitDefault(self::DEFAULT);
        [$exit, $output] = $this->plan(['--pre-review-validation', 'composer test:fast']);

        self::assertSame(0, $exit, $output);
        self::assertSame(['composer test:fast'], $this->contract()->preReviewValidation);
        self::assertStringNotContainsString('copied from contract.validation.pre_review', $output);
    }

    public function testAnOptOutPlansNoListAndSupersessionKeepsItDespiteTheProjectDefault(): void
    {
        $this->commitDefault(self::DEFAULT);
        [$exit, $output] = $this->plan(['--no-pre-review-validation']);

        self::assertSame(0, $exit, $output);
        self::assertSame([], $this->contract()->preReviewValidation);
        self::assertStringContainsString('no pre-review list (--no-pre-review-validation)', $output);

        [$exit, $output] = $this->plan(['--supersede']);

        self::assertSame(0, $exit, $output);
        self::assertSame(2, $this->contract()->revision);
        self::assertSame([], $this->contract()->preReviewValidation, 'the opt-out survives supersession');
        self::assertStringNotContainsString('copied from contract.validation.pre_review', $output);
    }

    public function testSupersessionKeepsTheListEvenAfterTheProjectDefaultChanged(): void
    {
        $this->commitDefault(self::DEFAULT);
        self::assertSame(0, $this->plan([])[0]);
        $this->commitDefault(['composer test']);

        [$exit, $output] = $this->plan(['--supersede']);

        self::assertSame(0, $exit, $output);
        self::assertSame(self::DEFAULT, $this->contract()->preReviewValidation, 'an existing Contract is never changed by a later default');
        self::assertStringContainsString('pre-review validation kept from revision 1', $output);
        self::assertStringNotContainsString('differs from revision', $output);
    }

    public function testAChangedListIsNoted(): void
    {
        $this->commitDefault(self::DEFAULT);
        self::assertSame(0, $this->plan([])[0]);

        [$exit, $output] = $this->plan(['--supersede', '--pre-review-validation', 'composer test:fast']);

        self::assertSame(0, $exit, $output);
        self::assertSame(['composer test:fast'], $this->contract()->preReviewValidation);
        self::assertStringContainsString(
            'the pre-review list differs from revision 1 (was: php -l src/Foo.php | composer test:fast; now: composer test:fast)',
            $output,
        );
    }

    public function testAPlainRevisionNoLongerDropsTheList(): void
    {
        $this->commitDefault(self::DEFAULT);
        self::assertSame(0, $this->plan([])[0]);

        [$exit, $output] = $this->plan([]);

        self::assertSame(0, $exit, $output);
        self::assertSame(2, $this->contract()->revision);
        self::assertSame(self::DEFAULT, $this->contract()->preReviewValidation);
    }

    public function testCombiningAListWithTheOptOutIsRefused(): void
    {
        [$exit, $output] = $this->plan(['--pre-review-validation', 'composer test:fast', '--no-pre-review-validation', '--format', 'json']);

        self::assertSame(1, $exit);
        self::assertStringContainsString('--no-pre-review-validation cannot be combined with --pre-review-validation', $output);
        self::assertNull((new TaskContractStore($this->root))->find('VER-1'));
    }

    /** @return iterable<string, array{string|list<int|string>}> */
    public static function invalidProjectDefaults(): iterable
    {
        yield 'a string' => ['composer test:fast'];
        yield 'an empty list' => [[]];
        yield 'an empty command' => [['  ']];
        yield 'a multi-line command' => [["composer test:fast\nrm -rf /"]];
        yield 'a non-string command' => [[1]];
    }

    /** @param string|list<int|string> $preReview */
    #[DataProvider('invalidProjectDefaults')]
    public function testAnInvalidProjectDefaultRefusesPlanningInsteadOfFallingBack(string|array $preReview): void
    {
        $this->commitConfig(['contract' => ['validation' => ['pre_review' => $preReview]]]);
        [$exit, $output] = $this->plan(['--format', 'json']);

        self::assertSame(1, $exit);
        self::assertStringContainsString('contract.validation.pre_review in .agent-loop/init.json', $output);
        self::assertNull((new TaskContractStore($this->root))->find('VER-1'), 'no candidate was written');
    }

    public function testAnInvalidProjectDefaultDoesNotBlockAnExplicitChoice(): void
    {
        $this->commitConfig(['contract' => ['validation' => ['pre_review' => 'composer test:fast']]]);

        self::assertSame(0, $this->plan(['--no-pre-review-validation'])[0]);
        self::assertSame([], $this->contract()->preReviewValidation);
    }

    public function testTheOptOutCannotBeCombinedWithAScopeOnlyAmendment(): void
    {
        self::assertSame(0, $this->plan([])[0]);
        ob_start();
        try {
            $exit = (new WorkflowPlanCommand($this->root))->run([
                'VER-1', '--by', 'planner', '--supersede', '--add-scope', 'tests/FooTest.php', '--no-pre-review-validation', '--format', 'json',
            ]);
        } finally {
            $output = (string) ob_get_clean();
        }

        self::assertSame(1, $exit, $output);
        self::assertSame(1, $this->contract()->revision);
    }

    public function testTheBaseCommitDecidesWhichProjectDefaultIsCopied(): void
    {
        $this->commitDefault(['composer test']);
        $base = $this->head();
        $this->commitDefault(self::DEFAULT);

        self::assertSame(0, $this->plan(['--base-commit', $base])[0]);
        self::assertSame(['composer test'], $this->contract()->preReviewValidation);
    }

    /** @return iterable<string, array{string}> */
    public static function unreadableProjectConfigs(): iterable
    {
        yield 'invalid JSON' => ["{\"contract\": {\"validation\": {\"pre_review\": [\"composer test\"]}\n"];
        yield 'a JSON list' => ["[]\n"];
        yield 'contract not an object' => ["{\"contract\": [1]}\n"];
        yield 'validation not an object' => ["{\"contract\": {\"validation\": \"x\"}}\n"];
    }

    #[DataProvider('unreadableProjectConfigs')]
    public function testAnUnreadableCommittedConfigRefusesPlanningInsteadOfMeaningNoDefault(string $content): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', $content);
        $this->git('add', '-f', '.agent-loop/init.json');
        $this->git('commit', '-qm', 'project config');
        [$exit, $output] = $this->plan(['--format', 'json']);

        self::assertSame(1, $exit, $output);
        self::assertStringContainsString('its contract.validation.pre_review cannot be read', $output);
        self::assertNull((new TaskContractStore($this->root))->find('VER-1'));
    }

    public function testTheCardOfAnOptOutStillSaysTheProjectDefaultIsUnusable(): void
    {
        $this->commitConfig(['contract' => ['validation' => ['pre_review' => 'composer test:fast']]]);
        self::assertSame(0, $this->plan(['--no-pre-review-validation'])[0]);

        self::assertSame('Full pre-review validation (no focused policy)', $this->card()->subject['validation_policy_source'] ?? null);
    }

    public function testABaseCommitRefIsResolvedBeforeTheDefaultIsRead(): void
    {
        $this->commitDefault(self::DEFAULT);

        self::assertSame(0, $this->plan(['--base-commit', 'HEAD'])[0]);
        self::assertSame(self::DEFAULT, $this->contract()->preReviewValidation);
        self::assertSame('Matches project default at Contract base', $this->card()->subject['validation_policy_source'] ?? null);
    }

    public function testTheCardSaysWhenTheProjectDefaultIsUnusable(): void
    {
        $this->commitConfig(['contract' => ['validation' => ['pre_review' => 'composer test:fast']]]);
        self::assertSame(0, $this->plan(['--pre-review-validation', 'composer test:fast'])[0]);

        self::assertSame('No usable project default at Contract base', $this->card()->subject['validation_policy_source'] ?? null);
    }

    public function testTheCardShowsTheEffectivePolicyMatchingTheProjectDefault(): void
    {
        $this->commitDefault(self::DEFAULT);
        self::assertSame(0, $this->plan([])[0]);
        $card = $this->card();

        self::assertSame(['pre_review' => self::DEFAULT, 'acceptance' => ['composer ci']], $card->subject['validation_policy'] ?? null);
        self::assertSame('Matches project default at Contract base', $card->subject['validation_policy_source'] ?? null);
        $text = (new WorkflowHumanDecisionTextRenderer($this->root))->renderCard($card);
        self::assertStringContainsString("Validation policy: Matches project default at Contract base\n", $text);
        self::assertStringContainsString('php -l src/Foo.php', $text);
    }

    /** #1724: the card shows the remote acceptance coverage verify will use, so approving it authorizes that coverage. */
    public function testTheCardShowsTheRemoteAcceptanceCoverageVerifyWillUse(): void
    {
        $remote = ['provider' => 'github_actions', 'workflow' => '.github/workflows/ci.yml', 'events' => ['pull_request'], 'covers' => ['composer ci' => ['tests' => ['Run CI']]]];
        $this->commitConfig(['contract' => ['validation' => ['pre_review' => self::DEFAULT, 'remote_acceptance' => $remote]]]);
        self::assertSame(0, $this->plan([])[0]);
        $card = $this->card();

        self::assertSame(['pre_review' => self::DEFAULT, 'acceptance' => ['composer ci']], $card->subject['validation_policy'] ?? null);
        self::assertSame($remote, $card->subject['remote_acceptance'] ?? null);
        self::assertArrayNotHasKey('remote_acceptance_error', $card->subject);
    }

    /** #1724: remote acceptance does not depend on a pre-review list; the card shows it for a Contract without one too. */
    public function testTheCardShowsTheRemoteAcceptanceCoverageWithoutAPreReviewList(): void
    {
        $remote = ['provider' => 'github_actions', 'workflow' => '.github/workflows/ci.yml', 'events' => ['push'], 'covers' => ['composer ci' => ['tests' => ['Run CI']]]];
        $this->commitConfig(['contract' => ['validation' => ['remote_acceptance' => $remote]]]);
        self::assertSame(0, $this->plan([])[0]);
        $card = $this->card();

        self::assertArrayNotHasKey('validation_policy', $card->subject);
        self::assertSame($remote, $card->subject['remote_acceptance'] ?? null);
    }

    /** #1724: a declaration the plan would refuse is shown on the card instead of being dropped. */
    public function testTheCardShowsARemoteAcceptanceDeclarationThePlanWouldRefuse(): void
    {
        $remote = ['provider' => 'other_ci', 'workflow' => '.github/workflows/ci.yml', 'events' => ['pull_request'], 'covers' => ['composer ci' => ['tests' => ['Run CI']]]];
        $this->commitConfig(['contract' => ['validation' => ['pre_review' => self::DEFAULT, 'remote_acceptance' => $remote]]]);
        self::assertSame(0, $this->plan([])[0]);
        $card = $this->card();

        self::assertSame(['pre_review' => self::DEFAULT, 'acceptance' => ['composer ci']], $card->subject['validation_policy'] ?? null);
        self::assertStringStartsWith('REMOTE_ACCEPTANCE_CONFIG: ', (string) ($card->subject['remote_acceptance_error'] ?? ''));
    }

    /** #1974: the approver sees that a coverage of another acceptance list is not used, with both lists. */
    public function testTheCardSaysThatVerifyRunsLocallyWhenTheCoverageNamesOtherCommands(): void
    {
        $remote = ['provider' => 'github_actions', 'workflow' => '.github/workflows/ci.yml', 'events' => ['pull_request'], 'covers' => ['composer test' => ['tests' => ['Run CI']]]];
        $this->commitConfig(['contract' => ['validation' => ['remote_acceptance' => $remote]]]);
        self::assertSame(0, $this->plan([])[0]);
        $card = $this->card();

        self::assertArrayNotHasKey('remote_acceptance', $card->subject);
        self::assertSame('contract.validation.remote_acceptance covers composer test, not exactly the acceptance commands of this Contract (composer ci), so verify runs the complete acceptance list locally.', $card->subject['remote_acceptance_error'] ?? null);
    }

    /**
     * #1974: a coverage only of checks the Contract leaves to external CI is no problem. It stays one when a covered
     * command is not left to CI: not declared there, or run by the Contract itself.
     *
     * @param array<string, string> $externalCi
     * @param list<string> $extra
     */
    #[DataProvider('coverageOfAnotherList')]
    public function testACoverageOfChecksLeftToExternalCiIsNoWarning(array $externalCi, array $extra, bool $warns): void
    {
        $covers = ['composer all' => ['tests' => ['Run CI']]];
        $remote = ['provider' => 'github_actions', 'workflow' => '.github/workflows/ci.yml', 'events' => ['pull_request'], 'covers' => $covers];
        $this->commitConfig(['contract' => ['validation' => ['remote_acceptance' => $remote, 'external_ci' => $externalCi]]]);
        self::assertSame(0, $this->plan($extra)[0]);
        $card = $this->card();

        self::assertArrayNotHasKey('remote_acceptance', $card->subject);
        self::assertSame($warns, isset($card->subject['remote_acceptance_error']));
        self::assertSame($warns, str_contains((new WorkflowHumanDecisionTextRenderer($this->root))->renderCard($card), 'contract.validation.remote_acceptance covers composer all, not exactly'));
    }

    /** @return iterable<string, array{array<string, string>, list<string>, bool}> */
    public static function coverageOfAnotherList(): iterable
    {
        yield 'left to external CI' => [['composer all' => 'src/Foo.php'], [], false];
        yield 'another check is left to external CI' => [['composer slow' => 'src/Foo.php'], [], true];
        yield 'the Contract runs it before review' => [['composer all' => 'src/Foo.php'], ['--pre-review-validation', 'composer all'], true];
        yield 'the Contract accepts it too' => [['composer all' => 'src/Foo.php'], ['--validation', 'composer all'], true];
    }

    public function testTheCardSaysWhenTheListDiffersFromTheProjectDefault(): void
    {
        $this->commitDefault(self::DEFAULT);
        self::assertSame(0, $this->plan(['--pre-review-validation', 'composer test:fast'])[0]);

        self::assertSame('Differs from project default at Contract base', $this->card()->subject['validation_policy_source'] ?? null);
    }

    public function testTheCardSaysWhenNoProjectDefaultIsConfigured(): void
    {
        self::assertSame(0, $this->plan(['--pre-review-validation', 'composer test:fast'])[0]);

        self::assertSame('No project default configured', $this->card()->subject['validation_policy_source'] ?? null);
    }

    public function testTheCardShowsAnOptOutAgainstAProjectDefault(): void
    {
        $this->commitDefault(self::DEFAULT);
        self::assertSame(0, $this->plan(['--no-pre-review-validation'])[0]);
        $card = $this->card();

        self::assertArrayNotHasKey('validation_policy', $card->subject);
        self::assertSame('Full pre-review validation (no focused policy)', $card->subject['validation_policy_source'] ?? null);
        self::assertStringContainsString(
            "Validation policy: Full pre-review validation (no focused policy)\n",
            (new WorkflowHumanDecisionTextRenderer($this->root))->renderCard($card),
        );
    }

    public function testWithoutAnyListOrDefaultTheCardHasNoPolicy(): void
    {
        self::assertSame(0, $this->plan([])[0]);
        $card = $this->card();

        self::assertArrayNotHasKey('validation_policy', $card->subject);
        self::assertArrayNotHasKey('validation_policy_source', $card->subject);
        self::assertStringNotContainsString('Validation policy', (new WorkflowHumanDecisionTextRenderer($this->root))->renderCard($card));
    }

    /** @param list<string> $commands */
    private function commitDefault(array $commands): void
    {
        $this->commitConfig(['contract' => ['validation' => ['pre_review' => $commands]]]);
    }

    /** @param array<string, mixed> $config */
    private function commitConfig(array $config): void
    {
        $this->writeConfig($config);
        $this->git('add', '-f', '.agent-loop/init.json');
        $this->git('commit', '-qm', 'project config');
    }

    /** @param list<string> $commands */
    private function writeDefault(array $commands): void
    {
        $this->writeConfig(['contract' => ['validation' => ['pre_review' => $commands]]]);
    }

    /** @param array<string, mixed> $config */
    private function writeConfig(array $config): void
    {
        if (!is_dir($this->root . '/.agent-loop')) {
            mkdir($this->root . '/.agent-loop', 0o775, true);
        }
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode($config, JSON_THROW_ON_ERROR) . "\n");
    }

    /**
     * @param list<string> $extra
     * @return array{int, string}
     */
    private function plan(array $extra): array
    {
        ob_start();
        try {
            $exit = (new WorkflowPlanCommand($this->root))->run([
                'VER-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Change Foo.', '--validation', 'composer ci', ...$extra,
            ]);
        } finally {
            $output = (string) ob_get_clean();
        }

        return [$exit, $output];
    }

    private function contract(): \voku\AgentLoop\Workflow\TaskContract
    {
        return (new TaskContractStore($this->root))->load('VER-1');
    }

    private function card(): WorkflowDecisionCard
    {
        $presentation = (new WorkflowHumanDecisionProjector($this->root))->projectContractApprovalPresentation('VER-1', 'approve', 'decision_required');
        self::assertNotNull($presentation);

        return WorkflowDecisionCardFactory::forRoot($this->root)->contractApproval($presentation);
    }

    private function head(): string
    {
        exec('git -C ' . escapeshellarg($this->root) . ' rev-parse HEAD', $output, $exit);
        self::assertSame(0, $exit);

        return trim($output[0] ?? '');
    }

    private function git(string ...$arguments): void
    {
        exec('git -C ' . escapeshellarg($this->root) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
    }
}
