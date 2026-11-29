<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use JsonException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\Init\HostRuntimeProbe;
use voku\AgentLoop\Init\InitHostStatusCommand;
use voku\AgentLoop\Init\RepositorySetupIntegrationState;
use voku\AgentLoop\Init\RepositorySetupNextActionKind;
use voku\AgentLoop\Init\RepositorySetupOperation;
use voku\AgentLoop\Init\RepositorySetupRuntimeState;
use voku\AgentLoop\Init\RepositorySetupSelection;
use voku\AgentLoop\Init\RepositorySetupService;

final class RepositorySetupServiceTest extends TestCase
{
    private string $root;

    private string $binRoot;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-setup-service-' . bin2hex(random_bytes(6));
        $this->binRoot = $this->root . '/bin';
        if (!mkdir($this->binRoot, 0o775, true) && !is_dir($this->binRoot)) {
            throw new RuntimeException('Unable to create setup-service fixture root.');
        }
        $this->createExecutable('opencode');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testTypedProjectionIsTheSameContractRenderedByHostStatusJson(): void
    {
        $probe = new HostRuntimeProbe($this->binRoot, self::pathExt());
        $projection = (new RepositorySetupService($this->root, $probe))->overview();

        self::assertSame('opencode', $projection->host);
        self::assertSame(RepositorySetupSelection::AUTO, $projection->selection);
        self::assertNotNull($projection->runtime);
        self::assertSame(RepositorySetupRuntimeState::AVAILABLE, $projection->runtime->status);
        self::assertNotNull($projection->integration);
        self::assertSame(RepositorySetupIntegrationState::MISSING, $projection->integration->instructions);
        self::assertSame(RepositorySetupIntegrationState::MISSING, $projection->integration->skills);
        self::assertSame(RepositorySetupIntegrationState::MISSING, $projection->integration->subagents);
        self::assertSame(RepositorySetupIntegrationState::MISSING, $projection->integration->policy);
        self::assertSame(RepositorySetupIntegrationState::NOT_DECLARED, $projection->integration->gitIntegration);
        self::assertSame(RepositorySetupNextActionKind::COMMAND, $projection->nextActionKind);
        self::assertSame('vendor/bin/agent-loop init install-assets --agent=opencode', $projection->nextAction);

        ob_start();
        try {
            $exit = (new InitHostStatusCommand($this->root, $probe))->run(['--format=json']);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertSame(0, $exit, $output);

        try {
            $cli = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            self::fail('Host status did not return valid JSON: ' . $exception->getMessage() . "\n" . $output);
        }
        self::assertIsArray($cli);
        self::assertSame($projection->toArray(), $cli);
    }

    public function testFullyWaivedPolicyIsAConvergedSetupStateWithoutSyncOperation(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'host_policy' => [
                'publication' => ['git_push' => 'host_managed', 'pr_create' => 'host_managed', 'pr_merge' => 'host_managed'],
                'reason' => 'The host owns all publication decisions.',
            ],
        ], JSON_THROW_ON_ERROR));
        $service = new RepositorySetupService($this->root, new HostRuntimeProbe($this->binRoot, self::pathExt()));

        $projection = $service->overview('opencode');
        self::assertNotNull($projection->integration);
        self::assertSame(RepositorySetupIntegrationState::WAIVED, $projection->integration->policy);
        self::assertSame(['git_push' => 'host_managed', 'pr_create' => 'host_managed', 'pr_merge' => 'host_managed'], $projection->publicationPolicy);
        self::assertSame('The host owns all publication decisions.', $projection->publicationReason);
        self::assertStringNotContainsString('sync-policy', (string) $projection->nextAction);
        self::assertNotContains(RepositorySetupOperation::SYNC_POLICY, $service->legalOperations('opencode'));
    }

    public function testCursorMissingReferencedScriptConvergesUnderAllWaivedPolicy(): void
    {
        $this->createExecutable('cursor');
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'host_policy' => [
                'publication' => ['git_push' => 'host_managed', 'pr_create' => 'host_managed', 'pr_merge' => 'host_managed'],
                'reason' => 'The host owns all publication decisions.',
            ],
        ], JSON_THROW_ON_ERROR));
        mkdir($this->root . '/.cursor/hooks', 0o775, true);
        $hooksPath = $this->root . '/.cursor/hooks.json';
        $originalHooks = json_encode([
            'version' => 1,
            'hooks' => ['beforeShellExecution' => [[
                'command' => 'php .cursor/hooks/authority_policy.php',
                'timeout' => 10,
                'failClosed' => true,
            ]]],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
        file_put_contents($hooksPath, $originalHooks);

        $service = new RepositorySetupService($this->root, new HostRuntimeProbe($this->binRoot, self::pathExt()));
        $before = $service->overview('cursor');

        self::assertNotNull($before->integration);
        self::assertSame(RepositorySetupIntegrationState::MISSING, $before->integration->policy);
        self::assertContains(RepositorySetupOperation::SYNC_POLICY, $service->legalOperations('cursor'));

        $service->syncPolicy('cursor');
        $after = $service->overview('cursor');

        self::assertNotNull($after->integration);
        self::assertSame(RepositorySetupIntegrationState::WAIVED, $after->integration->policy);
        self::assertNotContains(RepositorySetupOperation::SYNC_POLICY, $service->legalOperations('cursor'));
        self::assertFileExists($this->root . '/.cursor/hooks/authority_policy.php');
        self::assertSame($originalHooks, file_get_contents($hooksPath));
    }

    public function testAmbiguousRuntimeSelectionRemainsAnExplicitDecision(): void
    {
        $this->createExecutable('claude');
        $projection = (new RepositorySetupService(
            $this->root,
            new HostRuntimeProbe($this->binRoot, self::pathExt()),
        ))->overview();

        self::assertNull($projection->host);
        self::assertSame(RepositorySetupSelection::AMBIGUOUS, $projection->selection);
        self::assertNull($projection->runtime);
        self::assertNull($projection->integration);
        self::assertSame(RepositorySetupNextActionKind::DECISION_REQUIRED, $projection->nextActionKind);
        self::assertIsString($projection->nextAction);
        self::assertStringContainsString('--agent=<claude|opencode>', $projection->nextAction);
    }

    private function createExecutable(string $name): void
    {
        $path = $this->binRoot . DIRECTORY_SEPARATOR . self::executableFileName($name);
        if (file_put_contents($path, "#!/bin/sh\nexit 0\n") === false) {
            throw new RuntimeException('Unable to create fake host executable: ' . $path);
        }
        if (DIRECTORY_SEPARATOR === '/' && !chmod($path, 0o755)) {
            throw new RuntimeException('Unable to make fake host executable executable: ' . $path);
        }
    }

    private static function executableFileName(string $name): string
    {
        return DIRECTORY_SEPARATOR === '\\' ? $name . '.EXE' : $name;
    }

    private static function pathExt(): ?string
    {
        return DIRECTORY_SEPARATOR === '\\' ? '.EXE' : null;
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
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($path);
    }
}
