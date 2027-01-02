<?php

declare(strict_types=1);

namespace voku\AgentLoop\Cli;

use voku\AgentLoop\Init\RepositoryActivation;

/**
 * Makes the commands agent-loop prints run as they are printed.
 *
 * Inside, a command is always `agent-loop …`: it is saved in records and bound by digests, which must not depend on
 * how one developer installed the program. A Composer install has no such command, so the name is replaced by the path
 * of this project's CLI at the one place where text leaves the process.
 *
 * Text is replaced where a command stands, not where a sentence names agent-loop. In JSON only the fields that hold a
 * command or a message are touched, so text that a caller sends back (a card, a goal, a Contract) is never changed.
 */
final class PrintedCommands
{
    /** These print for a reader. The others print data of a package, such as a card, which may be saved again. */
    private const array TEXT_NAMESPACES = [
        CommandId::Quick, CommandId::Enter, CommandId::Finish, CommandId::Repair, CommandId::Pipeline, CommandId::Workflow,
        CommandId::Setup, CommandId::Edit, CommandId::Analyzers, CommandId::Verify, CommandId::Githooks,
    ];

    private const string JSON_FIELDS = 'next_action|action|amendment_action|command|executable|effect|message|markdown';

    /** How many output buffers belong to the process itself and not to a caller that reads the text. */
    private static int $level = 0;

    private readonly string $names;

    public function __construct(private readonly string $cliPath)
    {
        $this->names = implode('|', array_map(static fn (CommandId $id): string => $id->value, CommandId::cases()));
    }

    /**
     * From here on, what this process prints names the CLI of the project.
     *
     * @param list<string> $arguments what follows the program name
     */
    public static function start(string $rootPath, array $arguments): void
    {
        $activation = new RepositoryActivation($rootPath);
        $cliPath = $activation->cliPath();
        if ($cliPath === RepositoryActivation::STANDALONE_COMMAND) {
            // On PATH the plain name is the command. Elsewhere, as in a desktop app that brings it, only its path is.
            $cliPath = RepositoryActivation::launcherOutsidePath();
        }
        if ($cliPath === null || !$activation->cliAvailable()) {
            return;
        }
        $printed = new self($cliPath);
        PrintedCommandsFilter::attach($printed);
        if (!in_array(CommandId::tryFrom($arguments[0] ?? ''), self::TEXT_NAMESPACES, true)) {
            return;
        }
        $json = OptionTokens::wantsJson($arguments);
        self::$level = ob_get_level() + 1;
        // One output at a time, held back never: a prompt without a line end has to be read before it is answered.
        ob_start(static fn (string $output): string => $json ? $printed->inJson($output) : $printed->inText($output), 1);
    }

    public static function bufferLevel(): int
    {
        return self::$level;
    }

    public function inText(string $text): string
    {
        return $this->replaced($text, $this->cliPath);
    }

    public function inJson(string $json): string
    {
        if (!str_contains($json, RepositoryActivation::STANDALONE_COMMAND)) {
            return $json;
        }
        $path = substr(json_encode($this->cliPath, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 1, -1);

        return preg_replace_callback(
            '~("(' . self::JSON_FIELDS . ')"\s*:\s*")((?:[^"\\\\]++|\\\\.)*+)(?=")~',
            fn (array $field): string => $field[1] . ($field[2] === 'executable'
                ? ($field[3] === RepositoryActivation::STANDALONE_COMMAND ? $path : $field[3])
                : $this->replaced($field[3], $path)),
            $json,
        ) ?? $json;
    }

    private function replaced(string $text, string $cliPath): string
    {
        if (!str_contains($text, RepositoryActivation::STANDALONE_COMMAND . ' ')) {
            return $text;
        }

        // At the start of a line, after a quote or an equals sign, after a colon or the end of a sentence, after the word
        // that introduces a command and after its environment. "this repository's agent-loop workflow" is a name.
        return preg_replace(
            '~(^\h*(?:[-|`$]+\h*)*|\\\\n\h*|[`"\'=(]|[:;.,] |&& |\b(?:[Rr]un|[Uu]se|[Tt]ry|[Ww]ith|before|calling|inspect|then|or|as) |\b[A-Z_]+=\S+ )agent-loop (?=(?:' . $this->names . ')(?![\w-]))~m',
            '${1}' . addcslashes($cliPath, '\\$') . ' ',
            $text,
        ) ?? $text;
    }
}
