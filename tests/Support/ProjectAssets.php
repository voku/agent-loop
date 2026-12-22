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
}
