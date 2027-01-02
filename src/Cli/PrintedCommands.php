<?php

declare(strict_types=1);

namespace voku\AgentLoop\Cli;

use voku\AgentLoop\Init\RepositoryActivation;

/**
 * Makes the commands agent-loop prints run as they are printed.
 *
 * Inside, a command is always `agent-loop …`: it is saved in records and bound by digests, which must not depend on
 * how one developer installed the program. A Composer install has no such command, so the name is replaced by the path
 * of this project's CLI where text leaves the process.
 *
 * The output also holds text of others: a goal, an answer, a finding, what a test printed. A finished text does not say
 * who wrote which part, and a changed goal would be approved as something else than what is saved. So the name is only
 * replaced where agent-loop itself puts a command: in the fields and on the lines named here, and by {@see self::own()}.
 * Such a line can quote a check of the project, so there only the command that starts it or follows a word like "run"
 * is replaced. A command anywhere else keeps the plain name.
 */
final class PrintedCommands
{
    /** These print only text of agent-loop. */
    private const array OWN_NAMESPACES = [CommandId::Setup, CommandId::Githooks, CommandId::Help, CommandId::Commands];

    /** These print for a reader, also text of others. The rest print data of a package, such as a card, which may be saved again. */
    private const array TEXT_NAMESPACES = [
        CommandId::Quick, CommandId::Enter, CommandId::Finish, CommandId::Repair, CommandId::Pipeline, CommandId::Workflow,
        CommandId::Edit, CommandId::Analyzers, CommandId::Verify,
    ];

    private const string JSON_FIELDS = 'next_action|action|amendment_action|repair_action|_guide|envelope|review_round_guidance';

    /** What stands before a command on a line of its own. */
    private const string LABELS = 'Next|Next action|Next \(your change\)|next \[\w+\]|Approval action|Full report|Offline view|Nothing is approved by this\. Read the decision'
        . '|More|Nächster Schritt|Vollständiger Bericht';

    /** The words with which a sentence of agent-loop names a command. A quoted check or test output stands after other words. */
    private const string SPOKEN = '\b(?:[Rr]un(?: first)?:?|[Uu]se|[Tt]ry|[Ww]ith|calling|then|or) (?:[`\']|\\\\?")?';

    /** The commands of a decision, which nobody else writes in this form. */
    private const string DECISION = 'workflow (?:approve|reject|request-changes|retire|execution-profile|attention) \S+ --(?:revision|profile|run|resolve)\b';

    /** How many output buffers belong to the process itself and not to a caller that reads the text. */
    private static int $level = 0;

    private static ?self $current = null;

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
        PrintedCommandsFilter::attach($printed);
        $namespace = in_array($arguments[0] ?? '', ['', '-h', '--help'], true) ? CommandId::Help : CommandId::tryFrom($arguments[0]);
        $own = in_array($namespace, self::OWN_NAMESPACES, true);
        if (!$own && !in_array($namespace, self::TEXT_NAMESPACES, true)) {
            return;
        }
        $json = null;
        self::$level = ob_get_level() + 1;
        // One output at a time, held back never: a prompt without a line end has to be read before it is answered.
        ob_start(static function (string $output) use ($printed, $own, &$json): string {
            // The output itself says what it is: each command reads its options in its own way.
            $json ??= trim($output) === '' ? null : str_starts_with(ltrim($output), '{');

            return $json === true ? $printed->inJson($output) : ($own ? $printed->inOwnText($output) : $printed->inText($output));
        }, 1);
    }

    public static function bufferLevel(): int
    {
        return self::$level;
    }

    /** Text that agent-loop wrote itself, as the reader will see it: before a layout, or for a file. Never for text of others. */
    public static function own(string $text): string
    {
        return self::$current?->inOwnText($text) ?? $text;
    }

    public function inOwnText(string $text): string
    {
        return $this->replaced($text, self::shellWord($this->cliPath));
    }

    /**
     * The lines of agent-loop in a text that may also hold lines of others.
     *
     * @param bool $refusal the text comes from the error stream, where `[FAIL]` and `ERROR:` start a sentence of agent-loop. In the
     *        output it may also start a line that a test printed.
     */
    public function inText(string $text, bool $refusal = false): string
    {
        if (!str_contains($text, RepositoryActivation::STANDALONE_COMMAND . ' ')) {
            return $text;
        }
        $word = self::shellWord($this->cliPath);
        $text = preg_replace_callback('~^Next:\n(?:\h+(?:\|-- )?agent-loop .*(?:\n|$))+~m', fn (array $list): string => $this->inOwnText($list[0]), $text) ?? $text;

        // Such a line is a sentence of agent-loop, except where it repeats the question of a stage.
        return preg_replace_callback(
            '~^\h*(?:\[NEXT\]|(?:' . self::LABELS . '):|' . ($refusal ? 'ERROR:|\[(?:FAIL|ERROR)\]|' : '') . '\[(?:WARN|NOTE|OK|ACTION REQUIRED)\](?!.*\battention:)) \K.*$~m',
            fn (array $line): string => $this->inSentence($line[0], $word),
            $text,
        ) ?? $text;
    }

    public function inJson(string $json): string
    {
        if (!str_contains($json, RepositoryActivation::STANDALONE_COMMAND)) {
            return $json;
        }
        // `executable` starts a process without a shell, so it is the path itself. The other fields are text for a shell.
        // A `command` that is none of a decision may be the check of a Contract.
        $escaped = static fn (string $path): string => substr(json_encode($path, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 1, -1);
        $executable = addcslashes($escaped($this->cliPath), '\\$');
        $word = $escaped(self::shellWord($this->cliPath));
        $json = preg_replace('~("executable"\s*:\s*")agent-loop(?=")~', '${1}' . $executable, $json) ?? $json;
        $json = preg_replace('~("command"\s*:\s*")agent-loop (?=' . self::DECISION . ')~', '${1}' . addcslashes($word, '\\$') . ' ', $json) ?? $json;

        $json = preg_replace_callback(
            '~("effect"\s*:\s*")((?:[^"\\\\]++|\\\\.)*+)(?=")~',
            fn (array $field): string => $field[1] . $this->replaced($field[2], $word),
            $json,
        ) ?? $json;

        return preg_replace_callback(
            '~("(?:' . self::JSON_FIELDS . ')"\s*:\s*")((?:[^"\\\\]++|\\\\.)*+)(?=")~',
            fn (array $field): string => $field[1] . $this->inSentence($field[2], $word),
            $json,
        ) ?? $json;
    }

    /** The argument as one word of a shell command, quoted only when it needs to be. */
    public static function shellWord(string $argument): string
    {
        return preg_match('~^[\w@%+=:,./-]+$~D', $argument) === 1 ? $argument : escapeshellarg($argument);
    }

    /** A sentence of agent-loop can quote a check of the project or what it printed, so only the command it starts with or tells to run is meant. */
    private function inSentence(string $text, string $word): string
    {
        return preg_replace(
            '~(^|' . self::SPOKEN . ')agent-loop (?=(?:' . $this->names . ')(?![\w-]))~',
            '${1}' . addcslashes($word, '\\$') . ' ',
            $text,
        ) ?? $text;
    }

    private function replaced(string $text, string $word): string
    {
        if (!str_contains($text, RepositoryActivation::STANDALONE_COMMAND . ' ')) {
            return $text;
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
