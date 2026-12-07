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
     */
    private function storeWithContract(array $tags): TaskContractStore
    {
        $contracts = new TaskContractStore($this->root);
        $contracts->create(
            'GH-1',
            'Fix the defect.',
            ['src/Foo.php'],
            ['Do not change the CLI.'],
            ['composer test', 'composer ci'],
            'lars',
            'abc1234',
            $tags,
            ['Foo keeps its output'],
            'docs/prompts.json',
            [['id' => 'review.focus', 'arguments' => ['depth' => 2]]],
            ['Foo is fixed', 'Bar is fixed'],
            [['acceptance' => 'Foo is fixed', 'validations' => ['composer test']]],
            ['composer lint'],
            ['public_api'],
        );

        return $contracts;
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
