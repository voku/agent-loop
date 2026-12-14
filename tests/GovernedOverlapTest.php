<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Workflow\GovernedOverlap;
use voku\AgentLoop\Workflow\TaskContractStore;

/**
 * The overlap reads the touched files through agent-edit's typed receipt reader, so map-root-relative receipt paths
 * are compared with repository-relative Contract scopes in the same frame.
 */
final class GovernedOverlapTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-overlap-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/bundle', 0o775, true);
        (new TaskContractStore($this->root))->create('GOV-3', 'Rename in the nested package.', ['sub/src'], [], ['composer ci'], 'lars');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testADryRunUnderANestedMapRootIsComparedRepositoryRelative(): void
    {
        $this->writeReceipt(['map_root' => 'sub', 'planned_changes' => [['path' => 'src/Service.php', 'change' => 'modify', 'lines_added' => 1, 'lines_removed' => 1]]]);

        $overlaps = (new GovernedOverlap($this->root))->record('local', $this->root . '/bundle');

        self::assertSame([['task_id' => 'GOV-3', 'contract_status' => 'candidate', 'contract_revision' => 1, 'paths' => ['sub/src/Service.php']]], $overlaps);
    }

    public function testAReceiptAgentEditCannotReadIsNotSilentlyTreatedAsUntouched(): void
    {
        $this->writeReceipt(['schema_version' => '2.0']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsupported agent-edit receipt schema_version');
        (new GovernedOverlap($this->root))->record('local', $this->root . '/bundle');
    }

    public function testABundleWithoutAReceiptRecordsNothing(): void
    {
        self::assertSame([], (new GovernedOverlap($this->root))->record('local', $this->root . '/bundle'));
        self::assertFileDoesNotExist($this->root . '/bundle/' . GovernedOverlap::FILE);
    }

    /** @param array<string, mixed> $fields */
    private function writeReceipt(array $fields): void
    {
        file_put_contents($this->root . '/bundle/execution.json', json_encode($fields + [
            'schema_version' => '1.0',
            'status' => 'prepared',
            'plan' => ['type' => 'method_rename_plan', 'target_id' => 'method:Demo\\Service::oldName'],
            'runner' => ['exit_code' => 0, 'dry_run' => true],
            'changed_files' => [],
            'changed_files_source' => 'git_status_diff',
        ], JSON_THROW_ON_ERROR));
    }
}
