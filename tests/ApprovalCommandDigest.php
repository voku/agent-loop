<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use voku\AgentLoop\Workflow\TaskContractStore;

/** What a generated `workflow approve` command ends with for the Contract a test fixture holds. */
final class ApprovalCommandDigest
{
    /** The ` --contract-sha256 sha256:<hex>` suffix for the current Contract of `$taskId` in `$root`. */
    public static function suffix(string $root, string $taskId): string
    {
        return ' --contract-sha256 ' . (new TaskContractStore($root))->load($taskId)->contentSha256();
    }
}
