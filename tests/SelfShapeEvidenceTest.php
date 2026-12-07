<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Dogfood\RunProjectionAssertion;
use voku\AgentLoop\Dogfood\SelfShapeEvidence;

/**
 * The self-shape gate's decisions, which were previously untestable Bash.
 *
 * Both defects this gate shipped this month are pinned here: a finding
 * detection that watched one directory, and a projection check that trusted an
 * exit code. Neither could have had a test while the logic lived in a shell
 * script, which is the whole argument for the move.
 *
 * @internal
 */
final class SelfShapeEvidenceTest extends TestCase
{
    /** @var list<string> */
    private array $temporaryRoots = [];

    public function testAConsolidatedFindingStillCountsAsRecorded(): void
    {
        // The defect: `learn finding-transition` moves a finding out of
        // validated/, so watching that directory alone reported none.
        $evidence = new SelfShapeEvidence(
            ['.agent-loop/learning/findings/consolidated/finding.2026-08-14.005.json'],
            true,
        );

        self::assertSame(['finding.2026-08-14.005'], $evidence->recordedFindingIds());
        self::assertSame('no_durable_learning', $evidence->learningStatus());
    }

    public function testAFindingIsCountedOnceAcrossARename(): void
    {
        $evidence = new SelfShapeEvidence([
            '.agent-loop/learning/findings/validated/finding.2026-08-14.005.json',
            '.agent-loop/learning/findings/consolidated/finding.2026-08-14.005.json',
            '.agent-loop/learning/findings/consolidated/finding.2026-08-14.006.json',
        ], false);

        self::assertSame(['finding.2026-08-14.005', 'finding.2026-08-14.006'], $evidence->recordedFindingIds());
    }

    public function testUnrelatedPathsAreNotMistakenForFindings(): void
    {
        $evidence = new SelfShapeEvidence([
            'src/GitWorkTree.php',
            '.agent-loop/learning/proposals/candidate/proposal.2026-08-14.001.json',
            '.agent-loop/learning/findings/consolidated/notes.json',
        ], false);

        self::assertSame([], $evidence->recordedFindingIds());
        self::assertSame('no_durable_learning', $evidence->learningStatus());
    }

    public function testWindowsPathSeparatorsAreUnderstood(): void
    {
        $evidence = new SelfShapeEvidence(
            ['.agent-loop\\learning\\findings\\consolidated\\finding.2026-08-14.005.json'],
            false,
        );

        self::assertSame(['finding.2026-08-14.005'], $evidence->recordedFindingIds());
    }

    public function testChangingMemoryWithoutEvidenceFailsRatherThanPickingAStatus(): void
    {
        $evidence = new SelfShapeEvidence(['MEMORY.md'], true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('a durable rule needs evidence');
        $evidence->learningStatus();
    }

    public function testValidatedMaintenanceCanReuseExistingFindingWithoutInventingNewFinding(): void
    {
        $evidence = new SelfShapeEvidence(['MEMORY.md'], true);
        self::assertSame('no_durable_learning', $evidence->learningStatus(true));
    }

    public function testAFindingFromAnotherTaskIsNamedButNeverCited(): void
    {
        // #1576: workflow learn SELF-SHAPE refuses a Finding from another
        // lineage, and a committed Finding always has one.
        $root = $this->repositoryWithFindings([
            'validated/finding.2026-12-07.219668.json' => ['id' => 'finding.2026-12-07.219668', 'task_id' => 'GH-1237-PATHS'],
        ]);

        $evidence = SelfShapeEvidence::fromRepository(
            $root,
            ['.agent-loop/learning/findings/validated/finding.2026-12-07.219668.json'],
            false,
        );

        self::assertSame('no_durable_learning', $evidence->learningStatus());
        self::assertStringContainsString('finding.2026-12-07.219668 (task GH-1237-PATHS)', $evidence->learningReason());
    }

    public function testAFindingFromAnotherTaskIsStillEvidenceForAMemoryChange(): void
    {
        $root = $this->repositoryWithFindings([
            'consolidated/finding.2026-08-14.005.json' => ['id' => 'finding.2026-08-14.005', 'task_id' => 'GH-1'],
        ]);

        $evidence = SelfShapeEvidence::fromRepository(
            $root,
            ['.agent-loop/learning/findings/consolidated/finding.2026-08-14.005.json'],
            true,
        );

        self::assertSame('no_durable_learning', $evidence->learningStatus());
        self::assertSame('no_durable_learning', $evidence->learningStatus(true));
    }

    public function testARenamedFindingIsReadFromThePathThatExistsAtHead(): void
    {
        $root = $this->repositoryWithFindings([
            'consolidated/finding.2026-08-14.005.json' => ['id' => 'finding.2026-08-14.005', 'task_id' => 'GH-1'],
        ]);

        $evidence = SelfShapeEvidence::fromRepository($root, [
            '.agent-loop/learning/findings/validated/finding.2026-08-14.005.json',
            '.agent-loop/learning/findings/consolidated/finding.2026-08-14.005.json',
        ], false);

        self::assertStringContainsString('finding.2026-08-14.005 (task GH-1)', $evidence->learningReason());
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>|null}>
     */
    public static function unreadableFindings(): iterable
    {
        yield 'no task_id' => ['finding.2026-08-14.005.json', ['id' => 'finding.2026-08-14.005']];
        yield 'empty task_id' => ['finding.2026-08-14.005.json', ['id' => 'finding.2026-08-14.005', 'task_id' => ' ']];
        yield 'not JSON' => ['finding.2026-08-14.005.json', null];
        yield 'missing at head' => ['finding.2026-08-14.006.json', ['id' => 'finding.2026-08-14.006', 'task_id' => 'GH-1']];
    }

    /**
     * @param array<string, mixed>|null $content
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unreadableFindings')]
    public function testAFindingWithoutAReadableRecordingTaskFailsClosed(string $file, ?array $content): void
    {
        $root = $this->repositoryWithFindings(['validated/' . $file => $content]);

        $this->expectException(RuntimeException::class);
        SelfShapeEvidence::fromRepository(
            $root,
            ['.agent-loop/learning/findings/validated/finding.2026-08-14.005.json'],
            false,
        );
    }

    public function testAReasonIsNeverWrittenWithoutTheRecordingTasks(): void
    {
        $evidence = new SelfShapeEvidence(['.agent-loop/learning/findings/validated/finding.2026-08-14.005.json'], false);

        $this->expectException(RuntimeException::class);
        $evidence->learningReason();
    }

    public function testACompleteProjectionHasNoProblems(): void
    {
        $problems = (new RunProjectionAssertion())->beforePrune($this->projection('done'), 'run:X:1', 'findings_recorded');

        self::assertSame([], $problems);
    }

    public function testAProjectionThatDisagreesReportsEveryDisagreement(): void
    {
        $status = $this->projection('done');
        $status['manifest']['state'] = 'incomplete';
        $status['manifest']['references']['learning']['decision'] = 'no_durable_learning';

        $problems = (new RunProjectionAssertion())->beforePrune($status, 'run:X:1', 'findings_recorded');

        self::assertCount(2, $problems, 'A reviewer wants every disagreement, not the first.');
        self::assertStringContainsString("manifest.state is 'incomplete'", $problems[0]);
    }

    public function testPruningMustNotTakeTheDurableFactsWithIt(): void
    {
        $assertion = new RunProjectionAssertion();

        self::assertSame([], $assertion->afterPrune($this->projection('missing'), 'run:X:1'));

        $damaged = $this->projection('missing');
        $damaged['manifest']['references']['verification']['state'] = 'missing';
        self::assertNotSame([], $assertion->afterPrune($damaged, 'run:X:1'));
    }

    public function testSyntheticSelfShapeDoesNotClaimAgentRecallConsumption(): void
    {
        $runner = file_get_contents(dirname(__DIR__) . '/tools/self-shape-dogfood.php');

        self::assertIsString($runner);
        self::assertStringContainsString(
            "'recall_system_consumption_by_agent' => 'not_exercised'",
            $runner,
        );
    }

    /**
     * @param array<string, array<string, mixed>|null> $findings content by path below the findings directory; null writes invalid JSON
     */
    private function repositoryWithFindings(array $findings): string
    {
        $root = sys_get_temp_dir() . '/self-shape-evidence-' . bin2hex(random_bytes(6));
        foreach ($findings as $path => $content) {
            $file = $root . '/.agent-loop/learning/findings/' . $path;
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0o775, true);
            }
            file_put_contents($file, $content === null ? '{not json' : json_encode($content, JSON_THROW_ON_ERROR));
        }
        $this->temporaryRoots[] = $root;

        return $root;
    }

    protected function tearDown(): void
    {
        foreach ($this->temporaryRoots as $root) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($root);
        }
        $this->temporaryRoots = [];
    }

    /** @return array<string, mixed> */
    private function projection(string $sessionState): array
    {
        return [
            'manifest' => [
                'run_id' => 'run:X:1',
                'state' => 'complete',
                'next_action' => 'none',
                'references' => [
                    'session' => ['state' => $sessionState],
                    'verification' => ['state' => 'passed'],
                    'learning' => ['state' => 'decided', 'decision' => 'findings_recorded'],
                ],
            ],
        ];
    }
}
