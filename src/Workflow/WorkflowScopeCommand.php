<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use Throwable;
use voku\AgentLoop\Presentation\TerminalText;

/** `workflow scope <task-id>`: what the scope of the current Contract reaches, for the person who decides about it. */
final readonly class WorkflowScopeCommand
{
    private const int LISTED = 20;

    public function __construct(private string $rootPath)
    {
    }

    /** @param list<string> $args */
    public function run(array $args): int
    {
        $json = array_slice($args, 1) === ['--format', 'json'];
        try {
            $task = (new WorkflowTaskId($args[0] ?? ''))->value;
            if (count($args) !== 1 && !$json && array_slice($args, 1) !== ['--format', 'text']) {
                throw new RuntimeException('Expected workflow scope <task-id> [--format text|json]');
            }
            $contract = (new TaskContractStore($this->rootPath))->find($task)
                ?? throw new RuntimeException('Task ' . $task . ' has no Contract.');
            $reach = (new ContractReach($this->rootPath))->of($contract->scope);
            if ($json) {
                echo WorkflowAnswer::json('workflow scope', $task, ['authority' => 'none', 'revision' => $contract->revision, ...$reach]);

                return 0;
            }
            echo self::text($task, $contract->revision, $reach);

            return 0;
        } catch (Throwable $error) {
            return WorkflowAnswer::failed('workflow scope', $args[0] ?? null, $error, $json);
        }
    }

    /** @param array{map: string, mapped: int, entries: list<array{path: string, files: int, analysed: int, inside: int, outside: list<string>, uncertain: bool, truncated: bool}>, outside: list<string>, truncated: bool} $reach */
    private static function text(string $task, int $revision, array $reach): string
    {
        $lines = [sprintf('%s, Contract revision %d. An observation from the project map, not a verdict on the Contract.', $task, $revision)];
        if (in_array($reach['map'], ['missing', 'unreadable'], true)) {
            $lines[] = 'The project map is ' . $reach['map'] . ', so nothing is known about what depends on this scope. Build it: agent-loop map build';

            return implode("\n", $lines) . "\n";
        }
        if ($reach['map'] === 'stale') {
            $lines[] = 'The project map is older than some files. Refresh it: agent-loop map refresh';
        }
        $lines[] = 'The map covers ' . $reach['mapped'] . ' file(s); a file it does not cover is not named.';
        foreach ($reach['entries'] as $entry) {
            $lines[] = '  ' . TerminalText::line($entry['path']) . ': ' . ($entry['files'] === 0
                ? 'not in the map, so unknown'
                : count($entry['outside']) . ' file(s) outside the scope can notice a change' . ($entry['uncertain'] ? ', some of them uncertain' : ''));
        }
        foreach (array_slice($reach['outside'], 0, self::LISTED) as $path) {
            $lines[] = '    ' . TerminalText::line($path);
        }
        if (count($reach['outside']) > self::LISTED) {
            $lines[] = '    and ' . (count($reach['outside']) - self::LISTED) . ' more, see --format json';
        }
        if ($reach['truncated']) {
            $lines[] = 'The search stopped at its limit, so there can be more files.';
        }

        return implode("\n", $lines) . "\n";
    }
}
