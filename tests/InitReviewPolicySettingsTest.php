<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Init\InitReviewPolicySettings;

/**
 * The project's review budget is read only from `.agent-loop/init.json` as committed at a given commit (#1511): a
 * finite integer from 1 to 10, default 3; anything else is refused instead of clamped or ignored.
 *
 * @internal
 */
final class InitReviewPolicySettingsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-review-policy-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/.agent-loop', 0o775, true);
        $this->git('init', '-q');
        $this->git('config', 'user.email', 'tests@example.test');
        $this->git('config', 'user.name', 'Tests');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testNoCommitNoFileAndNoSectionDeclareNoBudget(): void
    {
        $settings = new InitReviewPolicySettings($this->root);
        self::assertNull($settings->committedAttentionInterval(null));

        file_put_contents($this->root . '/README.md', "x\n");
        $withoutConfig = $this->commit('no config');
        self::assertNull($settings->committedAttentionInterval($withoutConfig));

        $withoutSection = $this->commitConfig('{"version":1}');
        self::assertNull($settings->committedAttentionInterval($withoutSection));

        $effective = $settings->effective($withoutSection);
        self::assertSame(ExecutionStateStore::MAX_REVIEW_ROUNDS, $effective['attention_every_changes_required']);
        self::assertSame(InitReviewPolicySettings::SOURCE_DEFAULT, $effective['source']);
        self::assertSame(['min' => 1, 'max' => 10], $effective['allowed']);
        self::assertSame(3, $effective['default']);
        self::assertNull($effective['error']);
    }

    #[DataProvider('validBudgets')]
    public function testACommittedBudgetInRangeIsReturnedAsCommitted(int $every): void
    {
        $commit = $this->commitConfig('{"review":{"attention_every_changes_required":' . $every . '}}');
        $settings = new InitReviewPolicySettings($this->root);

        self::assertSame($every, $settings->committedAttentionInterval($commit));
        $effective = $settings->effective($commit);
        self::assertSame($every, $effective['attention_every_changes_required']);
        self::assertSame(InitReviewPolicySettings::SOURCE_COMMITTED, $effective['source']);
    }

    /** @return iterable<string, array{int}> */
    public static function validBudgets(): iterable
    {
        foreach ([1, 2, 3, 5, 10] as $every) {
            yield 'every ' . $every => [$every];
        }
    }

    public function testTheWorkingTreeCannotChangeTheCommittedBudget(): void
    {
        $commit = $this->commitConfig('{"review":{"attention_every_changes_required":2}}');
        file_put_contents($this->root . '/.agent-loop/init.json', '{"review":{"attention_every_changes_required":10}}');

        self::assertSame(2, (new InitReviewPolicySettings($this->root))->committedAttentionInterval($commit));
    }

    #[DataProvider('invalidConfigs')]
    public function testAnInvalidCommittedSectionIsRefusedNotClampedOrIgnored(string $json, string $reason): void
    {
        $commit = $this->commitConfig($json);
        $settings = new InitReviewPolicySettings($this->root);

        $effective = $settings->effective($commit);
        self::assertNull($effective['attention_every_changes_required']);
        self::assertIsString($effective['error']);
        self::assertStringContainsString($reason, $effective['error']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('REVIEW_POLICY_INVALID');
        $settings->committedAttentionInterval($commit);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidConfigs(): iterable
    {
        yield 'zero' => ['{"review":{"attention_every_changes_required":0}}', 'integer from 1 to 10'];
        yield 'negative' => ['{"review":{"attention_every_changes_required":-1}}', 'integer from 1 to 10'];
        yield 'above maximum' => ['{"review":{"attention_every_changes_required":11}}', 'integer from 1 to 10'];
        yield 'string' => ['{"review":{"attention_every_changes_required":"3"}}', 'integer from 1 to 10'];
        yield 'float' => ['{"review":{"attention_every_changes_required":3.0}}', 'integer from 1 to 10'];
        yield 'null' => ['{"review":{"attention_every_changes_required":null}}', 'integer from 1 to 10'];
        yield 'unknown key' => ['{"review":{"attention_every_changes_required":3,"unlimited":true}}', 'review.unlimited is not supported'];
        yield 'missing key' => ['{"review":{}}', 'must declare attention_every_changes_required'];
        yield 'not an object' => ['{"review":[3]}', 'review must be an object'];
        yield 'invalid json' => ['{"review":', 'not a JSON object'];
        yield 'empty file' => ['', 'init config is empty'];
        yield 'whitespace-only file' => [" \n\t\n", 'init config is empty'];
        yield 'json list' => ['[]', 'not a JSON object'];
    }

    public function testAbsentReviewersKeepTheProfilesAndASelectionIsReturnedInOrder(): void
    {
        $settings = new InitReviewPolicySettings($this->root);
        $budgetOnly = $this->commitConfig('{"review":{"attention_every_changes_required":2}}');
        self::assertNull($settings->committedReviewers($budgetOnly));
        self::assertSame(InitReviewPolicySettings::SOURCE_DEFAULT, $settings->effective($budgetOnly)['reviewers_source']);

        $selected = $this->commitConfig('{"review":{"reviewers":["performance","security","correctness"]}}');
        self::assertSame(['performance', 'security', 'correctness'], $settings->committedReviewers($selected));
        self::assertNull($settings->committedAttentionInterval($selected), 'Selecting reviewers configures no budget.');
        $effective = $settings->effective($selected);
        self::assertSame(['performance', 'security', 'correctness'], $effective['reviewers']);
        self::assertSame(InitReviewPolicySettings::SOURCE_COMMITTED, $effective['reviewers_source']);
        self::assertSame(InitReviewPolicySettings::SOURCE_DEFAULT, $effective['source']);
        self::assertSame(['surgical', 'standard'], $effective['reviewers_apply_to_profiles']);
        self::assertContains('simulated-user', $effective['available_reviewers'], 'Offered, never selected by default.');
    }

    public function testAnExplicitlyEmptyReviewerListIsRefusedNotTreatedAsAbsent(): void
    {
        $commit = $this->commitConfig('{"review":{"reviewers":[]}}');
        $effective = (new InitReviewPolicySettings($this->root))->effective($commit);

        self::assertNull($effective['reviewers']);
        self::assertSame(InitReviewPolicySettings::SOURCE_COMMITTED, $effective['reviewers_source']);
        self::assertStringContainsString('review.reviewers is empty', (string) $effective['error']);
        self::assertStringContainsString('select the manual profile', (string) $effective['error']);
    }

    public function testAnUntrustedReviewerIdIsNotEchoedRaw(): void
    {
        $commit = $this->commitConfig('{"review":{"reviewers":["\u001b[31mevil"]}}');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/unknown reviewer (?!\x1b)/');
        (new InitReviewPolicySettings($this->root))->committedReviewers($commit);
    }

    public function testAMissingConfigIsNotConfusedWithAnEmptyOne(): void
    {
        file_put_contents($this->root . '/README.md', "x\n");
        $missing = $this->commit('no config');
        $empty = $this->commitConfig('');
        $settings = new InitReviewPolicySettings($this->root);

        self::assertNull($settings->committedAttentionInterval($missing));
        self::assertSame(InitReviewPolicySettings::SOURCE_DEFAULT, $settings->effective($missing)['source']);
        self::assertStringContainsString('REVIEW_POLICY_INVALID', (string) $settings->effective($empty)['error']);
    }

    private function commitConfig(string $json): string
    {
        file_put_contents($this->root . '/.agent-loop/init.json', $json);

        return $this->commit('config');
    }

    private function commit(string $message): string
    {
        $this->git('add', '-A');
        $this->git('commit', '-qm', $message);

        return $this->git('rev-parse', 'HEAD');
    }

    private function git(string ...$arguments): string
    {
        exec('git -C ' . escapeshellarg($this->root) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));

        return trim(implode("\n", $output));
    }
}
