<?php

declare(strict_types=1);

namespace voku\AgentLoop\Cli;

use voku\AgentLoop\Init\RepositoryActivation;
use voku\AgentLoop\Run\CanonicalJson;
use voku\AgentLoop\Run\RunPolicyEvaluation;

/**
 * Agent-loop takes the current directory as the project. Started in a folder below it, it found no workflow there,
 * called an approved task unplanned, and `quick` made a second `.agent-loop`. This names the directory instead.
 *
 * A folder with a workflow of its own is a project, and `setup scaffold` makes one, also in a folder of a repository.
 */
final readonly class StartDirectory
{
    private const array ANYWHERE = [CommandId::Help, CommandId::Commands, CommandId::Githooks];

    /**
     * @param string $project the directory to start in
     * @param string $command the same command, to be run as it is
     */
    private function __construct(
        private string $project,
        private string $command,
    ) {
    }

    /**
     * The directory this command belongs to when it is another one, or null.
     *
     * @param list<string> $arguments what follows the program name
     */
    public static function elsewhere(string $directory, array $arguments): ?self
    {
        $command = CommandId::tryFrom($arguments[0] ?? '');
        if (
            $command === null
            || in_array($command, self::ANYWHERE, true)
            || array_intersect(['help', '--help', '-h'], $arguments) !== []
            || OptionTokens::value($arguments, 'root') !== null
            || is_dir($directory . '/.agent-loop')
        ) {
            return null;
        }
        [$project, $repository] = self::above($directory);
        if ($repository === null) {
            return null;
        }
        // Inside the folder that only holds the tool, such as tools/agent-loop, nothing is ever the project.
        $tool = RepositoryActivation::toolDirectory($repository);
        if ($tool !== null && $tool === $directory) {
            $project ??= $repository;
        } elseif ($command === CommandId::Setup && ($arguments[1] ?? null) === 'scaffold') {
            return null;
        }
        if ($project === null) {
            return null;
        }

        return new self($project, 'cd ' . self::word($project) . ' && ' . implode(' ', array_map(
            self::word(...),
            [(new RepositoryActivation($project))->cliPath(), ...$arguments],
        )));
    }

    /** @param list<string> $arguments what follows the program name */
    public function refuse(array $arguments): int
    {
        $message = 'The Agent Loop files of this project belong in ' . $this->project
            . ', and a command has to start there. Paths such as --file are relative to it.';
        $command = $arguments[0] ?? 'agent-loop';
        if (!OptionTokens::wantsJson($arguments)) {
            fwrite(STDERR, '[FAIL] ' . $command . ': ' . $message . "\nRun: " . $this->command . "\n");

            return 1;
        }

        $error = ['code' => 'start_directory.not_the_project', 'owner' => 'agent-loop', 'message' => $message];
        echo CanonicalJson::compact([
            'schema_version' => '1.0',
            'command' => $command,
            'status' => 'error',
            'error' => $error,
            'blockers' => [$error],
            'next_action' => $this->command,
            'next_action_kind' => RunPolicyEvaluation::KIND_COMMAND,
            'next_action_invocation' => null,
        ]);

        return 1;
    }

    /** @return array{?string, ?string} the nearest directory above with a workflow, and the top of the Git repository */
    private static function above(string $directory): array
    {
        $project = null;
        while (!file_exists($directory . '/.git')) {
            $parent = dirname($directory);
            if ($parent === $directory) {
                return [null, null];
            }
            $directory = $parent;
            if ($project === null && is_dir($directory . '/.agent-loop')) {
                $project = $directory;
            }
        }

        return [$project, $directory];
    }

    private static function word(string $argument): string
    {
        return preg_match('~^[\w@%+=:,./-]+$~D', $argument) === 1 ? $argument : escapeshellarg($argument);
    }
}
