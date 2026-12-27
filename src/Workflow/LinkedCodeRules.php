<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

/**
 * Names the command that prints the voku/itp-context rules linked with `#[Rule]` to the files of a task.
 *
 * It only looks for the attribute in the source text. The rules stay with itp-context: this neither resolves
 * nor runs them, and a project without its command gets nothing.
 */
final readonly class LinkedCodeRules
{
    private const string COMMAND = 'vendor/bin/itp-context-summarize';
    private const string ATTRIBUTE = 'ItpContext\\Attribute\\Rule';
    private const int MAX_FILES = 3;

    /**
     * One line, or none when no file carries a rule. A scope entry that is a directory or a pattern is not searched.
     *
     * @param list<string> $scope project-relative
     * @return list<string>
     */
    public static function lines(string $rootPath, array $scope): array
    {
        if (!is_file($rootPath . '/' . self::COMMAND)) {
            return [];
        }
        $commands = [];
        foreach ($scope as $path) {
            $file = $rootPath . '/' . $path;
            $source = str_ends_with($path, '.php') && is_file($file) ? (string) @file_get_contents($file) : '';
            // A file can import the attribute without carrying it, and the command would then print nothing.
            if (str_contains($source, self::ATTRIBUTE) && preg_match('/^\h*#\[.*\bRule\(/m', $source) === 1) {
                $commands[] = self::COMMAND . ' ' . (preg_match('~^[\w./-]+$~D', $path) === 1 ? $path : escapeshellarg($path));
            }
        }
        if ($commands === []) {
            return [];
        }
        $more = count($commands) - self::MAX_FILES;

        return ['This code has architecture rules. Read them before you change or review it: '
            . implode('; ', array_slice($commands, 0, self::MAX_FILES)) . ($more > 0 ? sprintf('; and for %d more files of the scope', $more) : '')];
    }
}
