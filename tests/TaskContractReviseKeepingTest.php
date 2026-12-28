<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;

final class TaskContractReviseKeepingTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-revise-keeping-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0o775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testRevisionKeepsWhatTheCallerDoesNotRestate(): void
    {
        $contracts = $this->storeWithContract(['fast_path', 'micro_task', 'surgical', 'docs']);

        $revised = $contracts->reviseKeeping(
            'GH-1',
            'Fix the defect and its sibling.',
            ['src/Foo.php', 'src/Bar.php'],
            ['composer test', 'composer ci'],
            'lars',
        );

        self::assertSame(2, $revised->revision);
        self::assertSame(TaskContract::CANDIDATE, $revised->status);
        self::assertSame('Fix the defect and its sibling.', $revised->goal);
        self::assertSame(['src/Foo.php', 'src/Bar.php'], $revised->scope);
        self::assertSame(['Do not change the CLI.'], $revised->nonGoals);
        self::assertSame(['docs'], $revised->tags, 'a quick task leaves its fast-path tags behind (#1296)');
        self::assertSame(['Foo keeps its output'], $revised->behaviorAnchors);
        self::assertSame('abc1234', $revised->baseCommit);
        self::assertSame('docs/prompts.json', $revised->operatingPromptManifest);
        self::assertSame([['id' => 'review.focus', 'arguments' => ['depth' => 2]]], $revised->operatingPrompts);
        self::assertSame(['Foo is fixed', 'Bar is fixed'], $revised->acceptanceCriteria);
        self::assertSame(
            [['acceptance' => 'Foo is fixed', 'validations' => ['composer test']]],
            $revised->acceptanceObservations,
        );
        self::assertSame(['composer lint'], $revised->preReviewValidation);
        self::assertSame(['public_api'], $revised->surfaces);
    }

    public function testTheNonGoalsThatQuickWroteStayBehindWithItsTags(): void
    {
        $contracts = $this->storeWithContract(['fast_path', 'micro_task', 'surgical'], ['No breaking changes', 'Do not change the CLI.']);

        self::assertSame(['Do not change the CLI.'], $contracts->reviseKeeping('GH-1', 'Change the interface.', ['src/Foo.php'], ['composer ci'], 'lars')->nonGoals);
    }

    public function testTheCriteriaThatQuickWroteStayBehindWithItsTags(): void
    {
        $contracts = $this->storeWithContract(
            ['fast_path', 'micro_task', 'surgical'],
            acceptanceCriteria: ['Surgical change applied within declared fast-path scope', 'Required verification passes', 'Foo is fixed'],
        );

        self::assertSame(['Foo is fixed'], $contracts->reviseKeeping('GH-1', 'Fix more.', ['src/Foo.php'], ['composer ci'], 'lars')->acceptanceCriteria);
    }

    public function testCriteriaWithTheTextOfQuickStayOnAContractThatWasNoQuickTask(): void
    {
        $contracts = $this->storeWithContract(['docs'], acceptanceCriteria: ['Required verification passes', 'Foo is fixed']);

        self::assertSame(
            ['Required verification passes', 'Foo is fixed'],
            $contracts->reviseKeeping('GH-1', 'Fix more.', ['src/Foo.php'], ['composer ci'], 'lars')->acceptanceCriteria,
        );
    }

    public function testRestatedListsReplaceTheCurrentOnesAndOrphanedObservationsAreDropped(): void
    {
        $contracts = $this->storeWithContract(['docs']);

        $revised = $contracts->reviseKeeping(
            'GH-1',
            'Fix only Foo.',
            ['src/Foo.php'],
            ['composer ci'],
            'lars',
            nonGoals: [],
            acceptanceCriteria: ['Foo is fixed'],
        );

        self::assertSame([], $revised->nonGoals);
        self::assertSame(['Foo is fixed'], $revised->acceptanceCriteria);
        self::assertSame([], $revised->acceptanceObservations, 'the observation named a dropped validation command');
        self::assertSame(['docs'], $revised->tags);
    }

    public function testARemovedCriterionDropsItsObservationEvenWhenItsValidationStays(): void
    {
        $contracts = $this->storeWithContract([]);
        $warnings = [];

        $revised = $contracts->reviseKeeping(
            'GH-1',
            'Fix only Bar.',
            ['src/Foo.php'],
            ['composer test', 'composer ci'],
            'lars',
            acceptanceCriteria: ['Bar is fixed'],
            warnings: $warnings,
        );

        self::assertSame(['the 1 acceptance observation(s) of revision 1 whose criterion or validation command left the revision are not on the new revision'], $warnings);

        self::assertSame(['composer test', 'composer ci'], $revised->validation);
        self::assertSame(['Bar is fixed'], $revised->acceptanceCriteria);
        self::assertSame([], $revised->acceptanceObservations, 'the observation named a removed criterion');
    }

    public function testAStaleExpectedRevisionWritesNothing(): void
    {
        $contracts = $this->storeWithContract([]);
        $contracts->reviseKeeping('GH-1', 'Someone else edited this.', ['src/Foo.php'], ['composer ci'], 'ana', expectedRevision: 1);
        $before = $this->contractFiles();

        try {
            $contracts->reviseKeeping('GH-1', 'An older form.', ['src/Bar.php'], ['composer ci'], 'lars', expectedRevision: 1);
            self::fail('A revision based on a stale form must be refused.');
        } catch (RuntimeException $exception) {
            self::assertSame(TaskContractStore::REVISION_CHANGED_SINCE_SHOWN, $exception->getCode());
            self::assertStringContainsString('shown 1, current 2', $exception->getMessage());
        }

        self::assertSame($before, $this->contractFiles(), 'a refused revision writes nothing');
        self::assertSame('Someone else edited this.', $contracts->load('GH-1')->goal);
        self::assertSame(3, $contracts->reviseKeeping('GH-1', 'Re-read first.', ['src/Bar.php'], ['composer ci'], 'lars', expectedRevision: 2)->revision);
    }

    public function testRejectedRevisionNeedsTheExplicitReplanningDecision(): void
    {
        $contracts = $this->storeWithContract([]);
        $contracts->reject('GH-1', 'lars', 1, 'Not this work.');

        try {
            $contracts->reviseKeeping('GH-1', 'Try again.', ['src/Foo.php'], ['composer ci'], 'lars');
            self::fail('A rejected revision must not be re-planned without the human decision.');
        } catch (RuntimeException $exception) {
            self::assertSame(TaskContractStore::REPLANNING_REQUIRES_HUMAN_DECISION, $exception->getCode());
        }
        self::assertSame(1, $contracts->load('GH-1')->revision, 'a refused revision writes nothing');

        $revised = $contracts->reviseKeeping('GH-1', 'Try again.', ['src/Foo.php'], ['composer ci'], 'lars', replanRejectedRevision: 1);

        self::assertSame(2, $revised->revision);
        self::assertSame(['public_api'], $revised->surfaces);
    }

    /**
     * @param list<string> $tags
     * @param list<string> $nonGoals
     * @param list<string> $acceptanceCriteria
     */
    private function storeWithContract(
        array $tags,
        array $nonGoals = ['Do not change the CLI.'],
        array $acceptanceCriteria = ['Foo is fixed', 'Bar is fixed'],
    ): TaskContractStore {
        $contracts = new TaskContractStore($this->root);
        $contracts->create(
            'GH-1',
            'Fix the defect.',
            ['src/Foo.php'],
            $nonGoals,
            ['composer test', 'composer ci'],
            'lars',
            'abc1234',
            $tags,
            ['Foo keeps its output'],
            'docs/prompts.json',
            [['id' => 'review.focus', 'arguments' => ['depth' => 2]]],
            $acceptanceCriteria,
            [['acceptance' => 'Foo is fixed', 'validations' => ['composer test']]],
            ['composer lint'],
            ['public_api'],
        );

        return $contracts;
    }

    /** @return array<string, string> relative path => content hash */
    private function contractFiles(): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            $files[substr((string) $file, strlen($this->root))] = (string) hash_file('sha256', (string) $file);
        }
        ksort($files);

        return $files;
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($path);
    }
}
