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
 * command or a message are touched, so text that a caller sends back (a card, a goal, a Contract) is never changed. What
 * a person or an agent wrote is printed as it was written, see {@see self::keep()}.
 */
final class PrintedCommands
{
    /** These print for a reader. The others print data of a package, such as a card, which may be saved again. */
    private const array TEXT_NAMESPACES = [
        CommandId::Quick, CommandId::Enter, CommandId::Finish, CommandId::Repair, CommandId::Pipeline, CommandId::Workflow,
        CommandId::Setup, CommandId::Edit, CommandId::Analyzers, CommandId::Verify, CommandId::Githooks,
        CommandId::Help, CommandId::Commands,
    ];

    private const string JSON_FIELDS = 'next_action|action|amendment_action|command|executable|effect|message|markdown|_guide|envelope|guidance|review_round_guidance';

    /** As long as the name it stands for, so that a layout does not move. */
    private const string HIDDEN = "agent\x1Aloop";

    /** How many output buffers belong to the process itself and not to a caller that reads the text. */
    private static int $level = 0;

    private static ?self $current = null;

    /** @var array<string, string> written text that names a command => the pattern that finds it, also when a layout wrapped it */
    private static array $kept = [];

    private readonly string $names;

    /** @param string $cliPath the path itself, not quoted for a shell */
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
        self::$current = $printed;
        self::keep(array_map(static fn (string $argument): string => preg_replace('/^--[a-z-]+=/', '', $argument) ?? $argument, $arguments));
        PrintedCommandsFilter::attach($printed);
        $namespace = in_array($arguments[0] ?? '', ['', '-h', '--help'], true) ? CommandId::Help : CommandId::tryFrom($arguments[0]);
        if (!in_array($namespace, self::TEXT_NAMESPACES, true)) {
            return;
        }
        $json = null;
        self::$level = ob_get_level() + 1;
        // One output at a time, held back never: a prompt without a line end has to be read before it is answered.
        ob_start(static function (string $output) use ($printed, &$json): string {
            // The output itself says what it is: each command reads its options in its own way.
            $json ??= trim($output) === '' ? null : str_starts_with(ltrim($output), '{');

            return self::shown($json === true ? $printed->inJson($output) : $printed->inText($output));
        }, 1);
    }

    /**
     * Text that a person or an agent wrote, such as the goal of a Contract. A command in it is part of what it says:
     * who approves it has to read the sentence that is saved.
     *
     * @param array<mixed> $written strings at any depth
     */
    public static function keep(array $written): void
    {
        if (self::$current === null) {
            return;
        }
        array_walk_recursive($written, static function (mixed $text): void {
            if (!is_string($text) || !str_contains($text, RepositoryActivation::STANDALONE_COMMAND . ' ')) {
                return;
            }
            foreach (preg_split('/\R/u', $text) ?: [$text] as $line) {
                $line = trim($line);
                // A bare command is no sentence, and hiding it would hide the same command of agent-loop too.
                if (preg_match('/^agent-loop [\w -]*$/D', $line) === 1) {
                    continue;
                }
                foreach ([$line, ...array_map(static fn (int $flags): string => substr((string) json_encode($line, $flags), 1, -1), [0, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_UNICODE, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE])] as $form) {
                    self::$kept[$form] = '~' . implode('\s+', array_map(static fn (string $word): string => preg_quote($word, '~'), preg_split('/\s+/', $form) ?: [$form])) . '~';
                }
            }
        });
    }

    /** What leaves the process: the hidden names are back. */
    public static function shown(string $text): string
    {
        return str_replace(self::HIDDEN, RepositoryActivation::STANDALONE_COMMAND, $text);
    }

    public static function bufferLevel(): int
    {
        return self::$level;
    }

    /** For a layout that depends on the length of the text or puts colors around it: what the reader will see, before it is laid out. */
    public static function asPrinted(string $text): string
    {
        return self::$level === 0 ? self::inFile($text) : self::$current?->inText($text) ?? $text;
    }

    /** The same for text that does not go through the output of this process. */
    public static function inFile(string $text): string
    {
        return self::$current === null ? $text : self::shown(self::$current->inText($text));
    }

    public function inText(string $text): string
    {
        return $this->replaced($text, self::shellWord($this->cliPath));
    }

    public function inJson(string $json): string
    {
        if (!str_contains($json, RepositoryActivation::STANDALONE_COMMAND)) {
            return $json;
        }
        // `executable` starts a process without a shell, so it is the path itself. The other fields are text for a shell.
        $escaped = static fn (string $path): string => substr(json_encode($path, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 1, -1);
        $executable = $escaped($this->cliPath);
        $word = $escaped(self::shellWord($this->cliPath));

        return preg_replace_callback(
            '~("(' . self::JSON_FIELDS . ')"\s*:\s*")((?:[^"\\\\]++|\\\\.)*+)(?=")~',
            fn (array $field): string => $field[1] . ($field[2] === 'executable'
                ? ($field[3] === RepositoryActivation::STANDALONE_COMMAND ? $executable : $field[3])
                : $this->replaced($field[3], $word)),
            $json,
        ) ?? $json;
    }

    /** The argument as one word of a shell command, quoted only when it needs to be. */
    public static function shellWord(string $argument): string
    {
        return preg_match('~^[\w@%+=:,./-]+$~D', $argument) === 1 ? $argument : escapeshellarg($argument);
    }

    private function replaced(string $text, string $word): string
    {
        if (!str_contains($text, RepositoryActivation::STANDALONE_COMMAND . ' ')) {
            return $text;
        }

        foreach (self::$kept as $pattern) {
            $text = preg_replace_callback($pattern, static fn (array $written): string => str_replace(RepositoryActivation::STANDALONE_COMMAND, self::HIDDEN, $written[0]), $text) ?? $text;
        }

        // At the start of a line, after a quote or an equals sign, after a colon or the end of a sentence, after the word
        // that introduces a command and after its environment. "this repository's agent-loop workflow" is a name.
        return preg_replace(
            '~(^\h*(?:[-|`$]+\h*)*|\\\\n\h*|[`"\'=(]|[:;.,] |&& |\b(?:[Rr]un|[Uu]se|[Tt]ry|[Ww]ith|before|calling|inspect|then|or|as) |\b[A-Z_]+=\S+ )agent-loop (?=(?:' . $this->names . ')(?![\w-]))~m',
            '${1}' . addcslashes($word, '\\$') . ' ',
            $text,
        ) ?? $text;
    }
}
