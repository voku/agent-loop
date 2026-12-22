<?php

declare(strict_types=1);

namespace voku\AgentLoop\Cli;

/**
 * Command names that ended before 1.0. Each one only names what to run instead; nothing is forwarded.
 */
final class RemovedCommands
{
    /** @var array<string, string> */
    private const array NAMESPACES = [
        'init' => 'agent-loop setup',
        'board:verify' => 'agent-loop board verify',
        'prompt' => 'agent-loop recall prompt',
    ];

    /** @var array<string, array<string, string>> */
    private const array SUBCOMMANDS = [
        'setup' => [
            'install-plan' => 'Run agent-loop setup install-assets --agent=<agent> --dry-run instead.',
            'sync-skills' => 'Run agent-loop setup install-assets --agent=<agent> instead.',
            'sync-subagents' => 'Run agent-loop setup install-assets --agent=<agent> instead.',
            'sync-instructions' => 'Run agent-loop setup install-assets --agent=<agent> instead.',
        ],
        'workflow' => [
            'retention' => 'It has no replacement.',
            'transparency' => 'The task page of agent-ui shows the same facts.',
        ],
    ];

    /** The message for a removed command, or null when the name still exists or never did. */
    public static function message(string $namespace, ?string $subcommand): ?string
    {
        $replacement = self::NAMESPACES[$namespace] ?? null;
        $current = $namespace === 'init' ? 'setup' : $namespace;
        $hint = $subcommand === null ? null : self::SUBCOMMANDS[$current][$subcommand] ?? null;
        if ($hint !== null) {
            return sprintf('agent-loop %s %s was removed. %s', $namespace, $subcommand, $hint);
        }
        if ($replacement === null) {
            return null;
        }

        return sprintf(
            'agent-loop %s was removed. Run %s%s instead.',
            $namespace,
            $replacement,
            $subcommand === null || $namespace === 'board:verify' ? '' : ' ' . $subcommand,
        );
    }
}
