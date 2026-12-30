<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Support;

use RuntimeException;
use voku\AgentLoop\Init\InitInstallAssetsCommand;

/** Runs `setup install-assets` for a project that installs only its own skills and roles. */
final class ProjectAssets
{
    /**
     * @param list<string> $tokens
     *
     * @return array{exit: int, output: string}
     */
    public static function install(string $root, array $tokens): array
    {
        $config = $root . '/.agent-loop/init.json';
        if (!is_file($config)) {
            if (!is_dir(dirname($config)) && !mkdir(dirname($config), 0o775, true)) {
                throw new RuntimeException('Unable to create ' . dirname($config));
            }
            file_put_contents($config, '{"version":1,"package_skills":false,"package_subagents":false}' . "\n");
        }

        ob_start();
        $exit = (new InitInstallAssetsCommand($root))->run([...$tokens, '--skip-git-config']);

        return ['exit' => $exit, 'output' => (string) ob_get_clean()];
    }

    /**
     * A current manifest whose entries come from a source that is not there.
     *
     * @param list<string> $entries
     */
    public static function manifest(string $kind, string $agent, array $entries): string
    {
        return json_encode(['version' => 3, 'kind' => $kind, 'agent' => $agent, 'required_capabilities' => [], 'entries' => array_map(static fn (string $entry): array => [
            'target' => $entry,
            'source_id' => 'skill:' . $entry,
            'semantic_owner' => 'voku/agent-loop',
            'source_path' => null,
            'source_reference' => 'missing/' . $entry,
            'source_sha256' => 'sha256:' . str_repeat('0', 64),
            'representation_sha256' => 'sha256:' . str_repeat('0', 64),
            'adopted' => false,
        ], $entries)], JSON_THROW_ON_ERROR) . "\n";
    }
}
