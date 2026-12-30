<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Throwable;
use voku\AgentLoop\Presentation\TerminalText;

/** The JSON envelope that a user interface can check before it trusts an answer, also when the command failed. */
final readonly class WorkflowAnswer
{
    private const int FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT;

    /** @param array<string, mixed> $facts */
    public static function json(string $command, ?string $task, array $facts): string
    {
        return json_encode(['schema_version' => '1.0', 'command' => $command, 'task' => $task, ...$facts], self::FLAGS | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    }

    /** Prints why the command failed and returns its exit code. */
    public static function failed(string $command, ?string $task, Throwable $error, bool $json): int
    {
        if ($json) {
            echo self::json($command, $task, ['status' => 'error', 'error' => $error->getMessage()]);
        } else {
            fwrite(STDERR, '[FAIL] ' . $command . ': ' . TerminalText::line($error->getMessage()) . "\n");
        }

        return 1;
    }
}
