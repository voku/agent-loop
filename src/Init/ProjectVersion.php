<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use Composer\InstalledVersions;
use voku\AgentLoop\Cli\OptionTokens;

/**
 * The version of agent-loop that a project uses, which is the one in its composer.lock.
 *
 * Another one can run: a standalone install, or vendor/ of a checkout that was not installed again after a pull. Setup
 * would then replace the skills, instructions and hooks of the project by those of its own version, and the next
 * developer puts them back.
 */
final readonly class ProjectVersion
{
    private const array WRITES = ['install-assets', 'sync-hooks', 'sync-policy', 'sync-githooks', 'migrate'];

    /**
     * Why this setup command must not run now, with what to do instead, or null.
     *
     * @param list<string> $tokens the command and what follows it
     */
    public static function refusal(string $rootPath, array $tokens, ?string $running = null): ?string
    {
        if (
            !in_array($tokens[0] ?? '', self::WRITES, true)
            || OptionTokens::hasFlag($tokens, 'dry-run')
            || OptionTokens::hasFlag($tokens, 'check')
        ) {
            return null;
        }

        return self::mismatch($rootPath, $running);
    }

    /** @return non-empty-string|null */
    public static function mismatch(string $rootPath, ?string $running = null): ?string
    {
        $activation = new RepositoryActivation($rootPath);
        $cliPath = $activation->projectedCliPath();
        $suffix = 'vendor/bin/agent-loop';
        if (!str_ends_with($cliPath, $suffix)) {
            return null;
        }
        $lock = substr($cliPath, 0, -strlen($suffix)) . 'composer.lock';
        $locked = self::locked($rootPath . '/' . $lock);
        $running ??= InstalledVersions::getPrettyVersion('voku/agent-loop');
        if ($locked === null || $running === null || !self::released($running) || ltrim($running, 'v') === $locked) {
            return null;
        }

        return 'This project uses agent-loop ' . $locked . ' (' . $lock . '), and ' . ltrim($running, 'v') . ' is running. '
            . 'Setup would write the files of the other version. First ' . $activation->installInstruction() . ', then use '
            . $cliPath . '.';
    }

    private static function locked(string $path): ?string
    {
        $json = is_file($path) ? file_get_contents($path) : false;
        $lock = $json === false ? null : json_decode($json, true);
        foreach (['packages', 'packages-dev'] as $section) {
            foreach (is_array($lock) && is_array($lock[$section] ?? null) ? $lock[$section] : [] as $package) {
                $version = is_array($package) && ($package['name'] ?? null) === 'voku/agent-loop' ? $package['version'] ?? null : null;
                if (is_string($version) && self::released($version)) {
                    return ltrim($version, 'v');
                }
            }
        }

        return null;
    }

    /** A branch or a local checkout is used on purpose and has no version to compare. */
    private static function released(string $version): bool
    {
        return preg_match('/^v?\d+\.\d+\.\d+$/D', $version) === 1;
    }
}
