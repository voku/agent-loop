<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Throwable;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentMap\Navigate\LoadedFiles;
use voku\AgentMap\Navigate\LoadScanner;

/**
 * Names the files that a task's pages, stylesheets and scripts load, and the files that load them.
 *
 * agent-map reads them from the text. This says no more than it does: a file that more than one address can mean is
 * marked as possible, and an address it could not resolve is named, never left out in silence.
 */
final readonly class ConnectedFiles
{
    private const int MAX_FILES = 10;
    private const int MAX_NAMES = 6;

    private const array REASONS = [
        LoadedFiles::DYNAMIC => 'an expression',
        LoadedFiles::NO_SUCH_FILE => 'no such file',
        LoadedFiles::UNKNOWN_NAME => 'neither a path nor a known package',
        LoadedFiles::TOO_MANY_FILES => 'fits too many files',
    ];

    /**
     * None when nothing is connected. A scope entry that is a directory or a pattern is not searched.
     *
     * @param list<string> $scope project-relative
     *
     * @return list<string>
     */
    public static function lines(string $rootPath, array $scope): array
    {
        $files = array_values(array_filter(
            $scope,
            static fn (string $path): bool => LoadScanner::language($path) !== null && is_file($rootPath . '/' . $path),
        ));
        $lines = [];
        try {
            $reader = new LoadedFiles($rootPath);
            foreach (array_slice($files, 0, self::MAX_FILES) as $path) {
                array_push($lines, ...self::of($reader, $path, (string) @file_get_contents($rootPath . '/' . $path)));
            }
        } catch (Throwable $exception) {
            $lines[] = 'Connected files: unknown, agent-map could not read them: ' . $exception->getMessage();
        }
        $more = count($files) - self::MAX_FILES;
        if ($more > 0) {
            $lines[] = sprintf('%d more files of the scope were not searched for connected files', $more);
        }

        // Names and addresses come from files of the project.
        return array_map(InitConfigLoader::oneLine(...), $lines);
    }

    /** @return list<string> */
    private static function of(LoadedFiles $reader, string $path, string $source): array
    {
        $loaded = $reader->of($path, $source);
        $loads = $loaders = $open = [];
        foreach ($loaded['found'] as $found) {
            // An image or a font has no code to keep in step with.
            foreach ($found['kind'] === 'asset' ? [] : $found['files'] as $file) {
                $loads[$file] = $file . ($found['certain'] ? '' : ' (possibly)');
            }
        }
        foreach (LoadScanner::language($path) === LoadScanner::PHP ? [] : $reader->loadersOf($path) as $loader) {
            $loaders[] = $loader['file'] . ':' . $loader['line'] . ($loader['certain'] ? '' : ' (possibly)');
        }
        foreach ($loaded['unresolved'] as $address) {
            if ($address['kind'] !== 'asset') {
                $open[] = sprintf('%s in line %d (%s)', $address['text'], $address['line'], self::REASONS[$address['reason']] ?? $address['reason']);
            }
        }
        $lines = [];
        foreach ([' loads ' => array_values($loads), ' is loaded by ' => $loaders, ' also loads, not resolved: ' => $open] as $words => $names) {
            if ($names !== []) {
                $more = count($names) - self::MAX_NAMES;
                $lines[] = $path . $words . implode(', ', array_slice($names, 0, self::MAX_NAMES)) . ($more > 0 ? sprintf(' and %d more', $more) : '');
            }
        }

        return $lines;
    }
}
