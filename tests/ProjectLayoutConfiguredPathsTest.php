<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\Init\InitWorkflowPaths;
use voku\AgentLoop\ProjectLayout;

/**
 * ProjectLayout parses the configured `paths` once per distinct config content. The cache must never answer
 * for bytes it did not parse: an edited config is seen by the next lookup, and the answer equals the loader's.
 */
final class ProjectLayoutConfiguredPathsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-layout-paths-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/.agent-loop', 0o777, true);
        mkdir($this->root . '/state-a', 0o777, true);
        mkdir($this->root . '/state-b', 0o777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function testAnEditedConfigIsSeenByTheNextLookup(): void
    {
        $layout = new ProjectLayout($this->root);

        $this->writeConfig(['paths' => ['state_root' => 'state-a']]);
        self::assertSame($this->root . '/state-a', $layout->stateRoot());

        $this->writeConfig(['paths' => ['state_root' => 'state-b']]);
        self::assertSame($this->root . '/state-b', $layout->stateRoot());

        unlink($this->root . '/.agent-loop/init.json');
        self::assertSame($this->root . '/.agent-loop', $layout->stateRoot());
    }

    public function testConfiguredPathsEqualTheLoaderAnswer(): void
    {
        foreach ([
            json_encode(['paths' => ['state_root' => 'state-a', 'board_root' => '', 'unknown' => 'x', 'map_root' => 7]]),
            '[]',
            '[{"paths": {"state_root": "state-a"}}]',
            '{not json',
            '{}',
        ] as $content) {
            file_put_contents($this->root . '/.agent-loop/init.json', (string) $content);
            $expected = (new InitConfigLoader($this->root))->load(ProjectLayout::CONFIG_RELATIVE)['paths'];

            self::assertSame($expected, InitWorkflowPaths::read($this->root . '/' . ProjectLayout::CONFIG_RELATIVE), (string) $content);
        }
    }

    /** @param array<string, mixed> $config */
    private function writeConfig(array $config): void
    {
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode($config, JSON_THROW_ON_ERROR));
    }
}
