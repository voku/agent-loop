<?php

declare(strict_types=1);

namespace voku\AgentLoop\LineNotes;

use InvalidArgumentException;
use Throwable;
use voku\AgentLoop\Checkout\CheckoutLines;
use voku\AgentLoop\Checkout\LineAnchor;
use voku\AgentLoop\Cli\OptionTokens;
use voku\AgentLoop\Cli\StrictOptions;
use voku\AgentLoop\Presentation\TerminalText;
use voku\AgentLoop\Workflow\WorkflowAnswer;
use voku\AgentLoop\Workflow\WorkflowTaskId;

/**
 * `line-notes`: what a developer says about single lines while reading a change, for whichever agent works on it. A note
 * is advice. It approves nothing, blocks nothing and is no evidence.
 */
final readonly class LineNotesCommand
{
    private const int MAX_TEXT_BYTES = 8000;

    /** The options of each command; `=` marks the ones it cannot do without. */
    private const array OPTIONS = [
        'list' => ['task', 'file', 'workspace', 'all'],
        'add' => ['file=', 'line=', 'text=', 'by=', 'side', 'quote', 'task', 'workspace'],
        'done' => ['by=', 'answer'],
        'remove' => [],
    ];

    private const string HELP = <<<'TEXT'
        Usage: agent-loop line-notes <command> [--format text|json]

          list     [--task ID] [--file PATH] [--workspace DIR] [--all]
                   The open notes with the line each one stands on now. --all adds the notes that are done.
          add      --file PATH --line N --text TEXT --by NAME [--task ID] [--workspace DIR] [--quote TEXT] [--side new|old]
                   Keeps a note. --quote is the line as it was shown; the note is refused when the file says something
                   else by now. --side old is for a line the change removed, with its old number.
          done     <note-id> --by NAME [--answer TEXT]
                   Says that a note is dealt with, and how.
          remove   <note-id>
                   Takes a note back.

        --workspace is another worktree of this repository when the code is there, for example the one of an isolated Run.
        A note approves nothing, blocks nothing and is no validation evidence.

        TEXT;

    private LineNoteStore $store;

    public function __construct(private string $rootPath)
    {
        $this->store = new LineNoteStore($rootPath);
    }

    /** @param list<string> $args */
    public function run(array $args): int
    {
        $command = $args[0] ?? 'help';
        $rest = array_slice($args, 1);
        if (in_array($command, ['help', '--help', '-h'], true) || array_intersect(['--help', '-h'], $rest) !== []) {
            echo self::HELP;

            return 0;
        }
        $json = OptionTokens::wantsJson($rest);
        $name = 'line-notes ' . $command;
        try {
            if (!isset(self::OPTIONS[$command])) {
                throw new InvalidArgumentException('Unknown command. Use ' . implode(', ', array_keys(self::OPTIONS)) . '.');
            }
            [$words, $options] = StrictOptions::parse($rest, self::OPTIONS[$command]);
            $id = $words[0] ?? '';
            if (count($words) !== (in_array($command, ['done', 'remove'], true) ? 1 : 0)) {
                throw new InvalidArgumentException($id === '' ? 'Name the note.' : 'Unexpected argument: ' . $words[count($words) - 1]);
            }

            switch ($command) {
                case 'list':
                    return $this->show($name, $options, $json);
                case 'add':
                    $note = $this->add($options);
                    break;
                case 'done':
                    $note = $this->store->read($id);
                    if ($note->answer !== null) {
                        throw new InvalidArgumentException('Line note ' . $id . ' is done already, by ' . $note->answer['by'] . '.');
                    }
                    $note = $note->answered(['by' => self::name($options), 'text' => self::text($options['answer'] ?? ''), 'at' => gmdate('c')]);
                    $this->store->save($note);
                    break;
                default:
                    $note = $this->store->read($id);
                    $this->store->remove($id);
            }
            if ($json) {
                echo WorkflowAnswer::json($name, $note->task, ['status' => 'ok', 'note' => $this->describe($note, new CheckoutLines())]);
            } else {
                echo '[OK] ' . $name . ': ' . $note->id . ' ' . TerminalText::line($note->file) . ':' . $note->anchor->line . "\n";
            }

            return 0;
        } catch (Throwable $error) {
            return WorkflowAnswer::failed($name, null, $error, $json);
        }
    }

    /** @param array<string, string> $options */
    private function add(array $options): LineNote
    {
        $workspace = CheckoutLines::workspace($this->rootPath, $options['workspace'] ?? null);
        $file = CheckoutLines::relative($workspace, $options['file']);
        $line = filter_var($options['line'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $text = self::text($options['text']);
        $side = $options['side'] ?? LineNote::SIDE_NEW;
        if ($line === false || $text === '' || !in_array($side, [LineNote::SIDE_NEW, LineNote::SIDE_OLD], true)) {
            throw new InvalidArgumentException('Needed are a line number from 1, a text, and new or old for --side.');
        }
        $quote = $options['quote'] ?? null;
        if ($side === LineNote::SIDE_OLD) {
            $anchor = new LineAnchor($line, $quote ?? throw new InvalidArgumentException('A removed line stands in no file, so --side old needs its text in --quote.'));
        } else {
            $lines = (new CheckoutLines())->of($workspace, $file) ?? throw new InvalidArgumentException('There is no text file ' . $file . ' in ' . $workspace . '.');
            $anchor = LineAnchor::at($lines, $line) ?? throw new InvalidArgumentException($file . ' has no line ' . $line . '.');
            if ($quote !== null && !$anchor->wasShownAs($quote)) {
                throw new InvalidArgumentException($file . ' changed since it was shown: line ' . $line . ' says something else now. Nothing was kept.');
            }
        }
        $task = isset($options['task']) ? (new WorkflowTaskId($options['task']))->value : null;
        $note = new LineNote(LineNoteStore::newId(), $task, $workspace, $file, $side, $anchor, $text, self::name($options), gmdate('c'));
        $this->store->save($note);

        return $note;
    }

    /** @param array<string, string> $options */
    private function show(string $name, array $options, bool $json): int
    {
        $root = CheckoutLines::workspace($this->rootPath, null);
        $workspace = isset($options['workspace']) ? CheckoutLines::workspace($this->rootPath, $options['workspace']) : null;
        $file = isset($options['file']) ? CheckoutLines::relative($workspace ?? $root, $options['file']) : null;
        $task = $options['task'] ?? null;
        $lines = new CheckoutLines();

        $notes = [];
        foreach ($this->store->all() as $note) {
            if ((!isset($options['all']) && $note->answer !== null) || ($task !== null && $note->task !== $task) || ($file !== null && $note->file !== $file)) {
                continue;
            }
            $row = $this->describe($note, $lines);
            if ($workspace === null || $row['workspace'] === $workspace) {
                $notes[] = $row;
            }
        }
        echo $json
            ? WorkflowAnswer::json($name, $task, ['status' => 'ok', 'authority' => 'none', 'notes' => $notes])
            : self::render($notes, $root);

        return 0;
    }

    /** @return array<string, mixed> */
    private function describe(LineNote $note, CheckoutLines $lines): array
    {
        // The worktree of a Run is removed when its change was taken over: the note goes on in the project itself.
        $gone = !is_dir($note->workspace);
        $workspace = $gone ? CheckoutLines::workspace($this->rootPath, null) : $note->workspace;
        $now = $note->side === LineNote::SIDE_OLD
            ? ['line' => null, 'place' => 'removed']
            : $note->anchor->locate($lines->of($workspace, $note->file));

        return [
            'id' => $note->id,
            'status' => $note->status(),
            'task' => $note->task,
            'workspace' => $workspace,
            'removed_workspace' => $gone ? $note->workspace : null,
            'file' => $note->file,
            'side' => $note->side,
            'line' => $note->anchor->line,
            'current_line' => $now['line'],
            'place' => $now['place'],
            'quote' => $note->anchor->quote,
            'text' => $note->text,
            'by' => $note->by,
            'at' => $note->at,
            'answer' => $note->answer,
        ];
    }

    /** @param list<array<string, mixed>> $notes */
    private static function render(array $notes, string $root): string
    {
        $indent = static fn (string $text): string => '    ' . str_replace("\n", "\n    ", TerminalText::sanitize($text));
        $out = [count($notes) . ' line note(s)'];
        foreach ($notes as $note) {
            $out[] = '';
            $out[] = $note['id'] . '  ' . CheckoutLines::placeText($note) . '  ' . TerminalText::line($note['by'] . ($note['task'] === null ? '' : ', task ' . $note['task'])) . ($note['status'] === LineNote::DONE ? '  [done]' : '');
            if ($note['workspace'] !== $root) {
                $out[] = '  in ' . TerminalText::line((string) $note['workspace']);
            }
            $out[] = '  | ' . TerminalText::line((string) $note['quote']);
            $out[] = $indent((string) $note['text']);
            if (is_array($note['answer'])) {
                $out[] = $indent('Answer of ' . $note['answer']['by'] . ': ' . $note['answer']['text']);
            }
        }
        if (in_array(LineNote::OPEN, array_column($notes, 'status'), true)) {
            $out[] = '';
            $out[] = 'When one is dealt with: agent-loop line-notes done <note-id> --by <you> --answer "<what you did>"';
        }

        return implode("\n", $out) . "\n";
    }

    /** @param array<string, string> $options */
    private static function name(array $options): string
    {
        $name = TerminalText::line($options['by']);

        return $name !== '' ? $name : throw new InvalidArgumentException('--by needs a name.');
    }

    private static function text(string $text): string
    {
        $text = trim(TerminalText::sanitize($text));

        return strlen($text) <= self::MAX_TEXT_BYTES ? $text : throw new InvalidArgumentException('The text is longer than ' . self::MAX_TEXT_BYTES . ' bytes.');
    }
}
