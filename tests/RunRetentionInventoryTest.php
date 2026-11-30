<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\RunRetentionInventory;
use voku\AgentLoop\Workflow\WorkflowCli;

final class RunRetentionInventoryTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-retention-' . bin2hex(random_bytes(6));
        if (!mkdir($this->root, 0o700, true)) {
            throw new RuntimeException('Cannot create fixture root.');
        }
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testEmptyRootIsNotMutated(): void
    {
        $report = (new RunRetentionInventory($this->root))->inspect();
        self::assertSame([], $report['records']);
        self::assertSame(0, $report['totals']['files']);
        self::assertFileDoesNotExist($this->root . '/.agent-loop');
    }

    public function testCurrentAndHistoryAreReportedButNeverDeclaredEligible(): void
    {
        $layout = new ProjectLayout($this->root);
        $this->writeJson($layout->runRoot('ITP-10') . '/run.json', $this->runDocument('ITP-10', 'run:ITP-10:new'));
        $history = $layout->runHistoryRoot('ITP-10') . '/old-run';
        $this->writeJson($history . '/run.json', $this->runDocument('ITP-10', 'run:ITP-10:old'));
        $this->writeJson($history . '/supersession.json', [
            'schema_version' => '1.0',
            'kind' => 'governed_run_supersession',
            'task_id' => 'ITP-10',
            'superseded_run_id' => 'run:ITP-10:old',
            'replacement_run_id' => 'run:ITP-10:new',
        ]);
        $before = $this->snapshot();
        $report = (new RunRetentionInventory($this->root))->inspect(90, new DateTimeImmutable('2026-11-12T00:00:00+00:00'));

        self::assertSame(1, $report['totals']['current']);
        self::assertSame(1, $report['totals']['history']);
        self::assertSame(3, $report['totals']['files']);
        self::assertSame(2, $report['totals']['age_threshold_met']);
        self::assertSame(['current', 'history'], array_column($report['records'], 'scope'));
        foreach ($report['records'] as $record) {
            self::assertSame('valid', $record['run_document']);
            self::assertSame('blocked', $record['retention_decision']);
            self::assertContains('cross_owner_references_unverified', $record['reasons']);
        }
        self::assertNotContains('missing_or_symlink_supersession', $report['records'][1]['reasons']);
        self::assertSame($before, $this->snapshot());
    }

    public function testMissingCorruptAndCrossOwnerEvidenceFailClosed(): void
    {
        $layout = new ProjectLayout($this->root);
        $this->writeText($layout->runRoot('ITP-20') . '/run.json', '{bad');
        $this->writeText($layout->runHistoryRoot('ITP-20') . '/old-run/verification.json', '{}');
        $before = $this->snapshot();
        $report = (new RunRetentionInventory($this->root))->inspect(0);

        self::assertContains('malformed_run_document', $report['records'][0]['reasons']);
        self::assertContains('missing_run_document', $report['records'][1]['reasons']);
        self::assertSame(0, $report['totals']['age_threshold_met']);
        self::assertSame($before, $this->snapshot());
    }

    public function testSymlinksAndWrongRunIdentityAreBlocked(): void
    {
        $layout = new ProjectLayout($this->root);
        $history = $layout->runHistoryRoot('ITP-30') . '/old-run';
        $this->writeJson($history . '/run.json', $this->runDocument('WRONG-30', 'run:WRONG-30:old'));
        $external = $this->root . '/external.txt';
        $this->writeText($external, 'do-not-follow');
        self::assertTrue(symlink($external, $history . '/linked.txt'));

        $report = (new RunRetentionInventory($this->root))->inspect();
        self::assertContains('invalid_run_identity_or_schema', $report['records'][0]['reasons']);
        self::assertContains('symlink_evidence', $report['records'][0]['reasons']);
        self::assertSame('blocked', $report['records'][0]['retention_decision']);
        self::assertSame('do-not-follow', file_get_contents($external));
    }

    public function testInvalidPreparationTimesAreRejected(): void
    {
        $layout = new ProjectLayout($this->root);
        foreach (['yesterday', '2000-02-30T01:00:00+00:00', '2020-01-01T00:00:00'] as $i => $timestamp) {
            $task = 'ITP-' . (50 + $i);
            $document = $this->runDocument($task, 'run:' . $task . ':example');
            $document['prepared_at'] = $timestamp;
            $this->writeJson($layout->runRoot($task) . '/run.json', $document);
        }

        $report = (new RunRetentionInventory($this->root))->inspect();
        self::assertCount(3, $report['records']);
        foreach ($report['records'] as $record) {
            self::assertSame('invalid', $record['run_document']);
            self::assertContains('invalid_run_identity_or_schema', $record['reasons']);
            self::assertSame('blocked', $record['retention_decision']);
        }
    }

    public function testUnsupportedSupersessionSchemaIsRejected(): void
    {
        $layout = new ProjectLayout($this->root);
        $history = $layout->runHistoryRoot('ITP-60') . '/old-run';
        $this->writeJson($history . '/run.json', $this->runDocument('ITP-60', 'run:ITP-60:old'));
        $this->writeJson($history . '/supersession.json', [
            'schema_version' => '2.0',
            'kind' => 'governed_run_supersession',
            'task_id' => 'ITP-60',
            'superseded_run_id' => 'run:ITP-60:old',
            'replacement_run_id' => 'run:ITP-60:new',
        ]);

        $report = (new RunRetentionInventory($this->root))->inspect();
        self::assertContains('invalid_supersession_evidence', $report['records'][0]['reasons']);
    }

    public function testInvalidUtf8NamesArePrintableWithoutDiscardingDistinctRuns(): void
    {
        $runsRoot = (new ProjectLayout($this->root))->runsRoot();
        $this->writeText($runsRoot . '/ITP-' . chr(255) . '/run.json', '{}');
        $this->writeText($runsRoot . '/ITP-' . chr(254) . '/run.json', '{}');
        $this->writeText($runsRoot . '/invalid-utf8-hex:invalid:4954502dff/run.json', '{}');

        ob_start();
        $exit = (new WorkflowCli($this->root))->run(['retention', 'report', '--format=json']);
        $output = (string) ob_get_clean();
        /** @var array{records: list<array{path: string, task_id: string}>} $report */
        $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(0, $exit);
        self::assertCount(3, $report['records']);
        self::assertCount(3, array_unique(array_column($report['records'], 'path')));
        self::assertCount(3, array_unique(array_column($report['records'], 'task_id')));
    }

    public function testCliReportsJsonAndNeverWritesArtifacts(): void
    {
        $before = $this->snapshot();
        ob_start();
        $exit = (new WorkflowCli($this->root))->run(['retention', 'report', '--format=json', '--older-than-days=30']);
        $content = (string) ob_get_clean();
        /** @var array{kind: string, policy: array{minimum_age_days: int}, records: list<mixed>} $report */
        $report = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(0, $exit);
        self::assertSame('governed_run_retention_inventory', $report['kind']);
        self::assertSame(30, $report['policy']['minimum_age_days']);
        self::assertSame([], $report['records']);
        self::assertSame($before, $this->snapshot());
    }

    /** @return iterable<string, array{\Closure(array<string, mixed>): array<string, mixed>}> */
    public static function runDocumentsTheStoreRefuses(): iterable
    {
        yield 'explicit null carried_revisions' => [static fn (array $run): array => ['carried_revisions' => null, 'execution_anchor' => null] + $run];
        yield 'explicit null execution_anchor' => [static fn (array $run): array => ['execution_anchor' => null] + $run];
        yield 'malformed carried entry' => [static function (array $run): array {
            $run['carried_revisions'][0]['new_human_approval'] = true;

            return $run;
        }];
        yield 'anchor with another source' => [static function (array $run): array {
            $run['execution_anchor']['contract_source']['sha256'] = 'sha256:' . str_repeat('0', 64);

            return $run;
        }];
        yield 'absolute learning_root' => [static fn (array $run): array => ['learning_root' => '/outside/learning'] + $run];
    }

    /** #1358: the inventory reports invalid exactly what GovernedRunStore refuses to load. */
    #[DataProvider('runDocumentsTheStoreRefuses')]
    public function testARunDocumentTheStoreRefusesIsInvalidAsCurrentAndAsHistory(\Closure $change): void
    {
        $records = $this->inspectContinuedRun($change($this->continuedRunDocument()));

        self::assertCount(2, $records);
        foreach ($records as $record) {
            self::assertSame('invalid', $record['run_document'], $record['scope']);
            self::assertContains('invalid_run_identity_or_schema', $record['reasons']);
            self::assertNull($record['run_id']);
        }
    }

    public function testAValidContinuedRunDocumentIsValidAsCurrentAndAsHistory(): void
    {
        $records = $this->inspectContinuedRun($this->continuedRunDocument());

        self::assertCount(2, $records);
        foreach ($records as $record) {
            self::assertSame('valid', $record['run_document'], $record['scope']);
            self::assertNotContains('invalid_run_identity_or_schema', $record['reasons']);
            self::assertSame('run:ITP-70:continued', $record['run_id']);
        }
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return list<array{scope: string, run_document: string, run_id: string|null, reasons: list<string>}>
     */
    private function inspectContinuedRun(array $document): array
    {
        $layout = new ProjectLayout($this->root);
        $this->writeJson($layout->runRoot('ITP-70') . '/run.json', $document);
        $this->writeJson($layout->runHistoryRoot('ITP-70') . '/old-run/run.json', $document);
        $records = (new RunRetentionInventory($this->root))->inspect()['records'];
        self::assertSame(['current', 'history'], array_column($records, 'scope'));

        return $records;
    }

    /**
     * A Run continued once, from revision 1 to 2, whose execution stays anchored to revision 1.
     *
     * @return array<string, mixed>
     */
    private function continuedRunDocument(): array
    {
        $from = ['path' => 'contracts/ITP-70/contract.r1.json', 'sha256' => 'sha256:' . str_repeat('a', 64)];
        $to = ['path' => 'contracts/ITP-70/contract.json', 'sha256' => 'sha256:' . str_repeat('b', 64)];

        return ['contract_revision' => 2, 'contract_source' => $to, 'execution_anchor' => ['contract_revision' => 1, 'contract_source' => $from],
            'carried_revisions' => [[
                'from_contract_revision' => 1, 'from_contract_source' => $from,
                'to_contract_revision' => 2, 'to_contract_source' => $to,
                'approval' => ['revision' => 1, 'approved_by' => 'lars', 'approved_at' => '2020-01-01T00:00:00+00:00', 'recorded_by' => null],
                'scope_added' => ['tests/FooTest.php'], 'patterns' => ['tests/**/*Test.php'], 'added_by' => 'planner',
                'session_id' => 'session:fixture', 'continued_at' => '2020-01-02T00:00:00+00:00', 'new_human_approval' => false,
            ]],
        ] + $this->runDocument('ITP-70', 'run:ITP-70:continued');
    }

    /** @return array<string, mixed> */
    private function runDocument(string $taskId, string $runId): array
    {
        return [
            'schema_version' => '1.0', 'kind' => 'governed_run',
            'task_id' => $taskId, 'run_id' => $runId, 'contract_revision' => 1,
            'contract_source' => ['path' => 'contracts/ITP-10/contract.json', 'sha256' => 'sha256:' . str_repeat('a', 64)],
            'session_id' => 'session:fixture', 'learning_root' => null,
            'prepared_at' => '2020-01-01T00:00:00+00:00',
        ];
    }

    /** @param array<string, mixed> $data */
    private function writeJson(string $path, array $data): void
    {
        $this->writeText($path, json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function writeText(string $path, string $content): void
    {
        if (!is_dir(dirname($path)) && !mkdir(dirname($path), 0o700, true) && !is_dir(dirname($path))) {
            throw new RuntimeException('Cannot create fixture directory.');
        }
        if (file_put_contents($path, $content) === false) {
            throw new RuntimeException('Cannot write fixture.');
        }
    }

    /** @return array<string, string> */
    private function snapshot(): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            $name = substr($file->getPathname(), strlen($this->root) + 1);
            $files[$name] = $file->isLink() ? 'link:' . (string) readlink($file->getPathname()) : (string) hash_file('sha256', $file->getPathname());
        }
        ksort($files);

        return $files;
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($directory);
    }
}
