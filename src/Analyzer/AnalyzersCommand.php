<?php

declare(strict_types=1);

namespace voku\AgentLoop\Analyzer;

use InvalidArgumentException;
use Throwable;
use voku\AgentLoop\Checkout\CheckoutLines;
use voku\AgentLoop\Cli\OptionTokens;
use voku\AgentLoop\Cli\StrictOptions;
use voku\AgentLoop\Presentation\TerminalText;
use voku\AgentLoop\Workflow\WorkflowAnswer;

/**
 * `analyzers`: runs the tools of the project that find problems in code, whatever language they are for, and shows what
 * they said on the lines it is about. This helps to find and repair. It is no validation evidence: that is what the
 * commands of the Contract print when `finish` runs them.
 */
final readonly class AnalyzersCommand
{
    private const string HELP = <<<'TEXT'
        Usage: agent-loop analyzers <command> [--format text|json]

          list     [--workspace DIR] [--file PATH]
                   The analyzers of the project, and what each one said when it last ran, with the line it stands on now.
          run      [<name> ...] [--workspace DIR]
                   Runs all of them, or the named ones, one after another. Exit 0 means that each one gave a result, also
                   when it found problems.

        The analyzers are the list "analyzers" in .agent-loop/init.json. Without it, they are the tools the project has set
        up itself, for example PHPStan, TypeScript, ESLint, Stylelint, html-validate, Ruff, mypy, go vet, Cargo and Blood.
        --workspace is another worktree of this repository, for example the one of an isolated Run.
        The results are no validation evidence; finish still runs the commands of the Contract.

        TEXT;

    public function __construct(private string $rootPath)
    {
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
        $name = 'analyzers ' . $command;
        try {
            if (!in_array($command, ['list', 'run'], true)) {
                throw new InvalidArgumentException('Unknown command. Use list or run.');
            }
            [$words, $options] = StrictOptions::parse($rest, $command === 'list' ? ['workspace', 'file'] : ['workspace']);
            if ($command === 'list' && $words !== []) {
                throw new InvalidArgumentException('Unexpected argument: ' . $words[0]);
            }
            $workspace = CheckoutLines::workspace($this->rootPath, $options['workspace'] ?? null);
            $analyzers = (new ProjectAnalyzers($this->rootPath))->in($workspace);
            $results = new AnalyzerResults($this->rootPath);
            if ($command === 'run') {
                $analyzers = self::named($analyzers, $words);
                foreach ($analyzers as $analyzer) {
                    if (!$json) {
                        fwrite(STDERR, 'Running ' . $analyzer->name . ': ' . TerminalText::line(implode(' ', $analyzer->command)) . "\n");
                    }
                    $results->save($analyzer, $workspace, AnalyzerRun::of($analyzer, $workspace));
                }
            }
            $rows = self::rows($analyzers, $results, $workspace, isset($options['file']) ? CheckoutLines::relative($workspace, $options['file']) : null);
            $failed = array_filter($rows, static fn (array $row): bool => is_array($row['result']) && $row['result']['status'] !== AnalyzerRun::OK) !== [];
            $status = $command === 'run' && $failed ? 'failed' : 'ok';
            echo $json
                ? WorkflowAnswer::json($name, null, ['status' => $status, 'authority' => 'none', 'workspace' => $workspace, 'analyzers' => $rows])
                : self::render($rows, $workspace === CheckoutLines::workspace($this->rootPath, null) ? null : $workspace);

            return $status === 'ok' ? 0 : 1;
        } catch (Throwable $error) {
            return WorkflowAnswer::failed($name, null, $error, $json);
        }
    }

    /**
     * @param list<Analyzer> $analyzers
     * @param list<string> $names
     *
     * @return non-empty-list<Analyzer>
     */
    private static function named(array $analyzers, array $names): array
    {
        $known = array_map(static fn (Analyzer $analyzer): string => $analyzer->name, $analyzers);
        $unknown = array_diff($names, $known);
        if ($unknown !== []) {
            throw new InvalidArgumentException('There is no analyzer ' . reset($unknown) . '. ' . ($known === [] ? '' : 'Known are ' . implode(', ', $known) . '.'));
        }
        $chosen = array_values(array_filter($analyzers, static fn (Analyzer $analyzer): bool => $names === [] || in_array($analyzer->name, $names, true)));
        if ($chosen === []) {
            throw new InvalidArgumentException('No analyzer found. Name the tools of this project in "analyzers" of .agent-loop/init.json.');
        }

        return $chosen;
    }

    /**
     * @param list<Analyzer> $analyzers
     *
     * @return list<array<string, mixed>>
     */
    private static function rows(array $analyzers, AnalyzerResults $results, string $workspace, ?string $file): array
    {
        $lines = new CheckoutLines();
        $state = new CheckoutState();
        $rows = [];
        foreach ($analyzers as $analyzer) {
            $result = $results->of($analyzer, $workspace, $lines, $state);
            if ($result !== null && $file !== null && is_array($result['problems'])) {
                $result['problems'] = array_values(array_filter($result['problems'], static fn (mixed $problem): bool => is_array($problem) && $problem['file'] === $file));
            }
            $rows[] = [
                'name' => $analyzer->name,
                'command' => $analyzer->command,
                'directory' => $analyzer->directory,
                'format' => $analyzer->format->value,
                'source' => $analyzer->source,
                'problem' => $analyzer->problem,
                'result' => $result,
            ];
        }

        return $rows;
    }

    /** @param list<array<string, mixed>> $rows */
    private static function render(array $rows, ?string $workspace): string
    {
        $out = [count($rows) . ' analyzer(s)' . ($workspace === null ? '' : ' in ' . TerminalText::line($workspace))];
        foreach ($rows as $row) {
            $result = $row['result'];
            $out[] = '';
            $out[] = $row['name'] . '  ' . TerminalText::line(implode(' ', is_array($row['command']) ? $row['command'] : [])) . ($row['directory'] === '.' ? '' : '  in ' . $row['directory']);
            if (!is_array($result)) {
                $out[] = $row['problem'] === null ? '  has not run yet' : '  cannot run. ' . TerminalText::line((string) $row['problem']);
                continue;
            }
            $out[] = '  ' . ($result['status'] === AnalyzerRun::OK ? $result['total'] . ' problem(s)' : 'failed. ' . TerminalText::line((string) $result['message']))
                . ', ' . $result['at'] . ($result['stale'] === true ? ', files changed since' : '');
            foreach (is_array($result['general']) ? $result['general'] : [] as $text) {
                $out[] = '  ' . TerminalText::line((string) $text);
            }
            foreach (is_array($result['problems']) ? $result['problems'] : [] as $problem) {
                $out[] = '  ' . CheckoutLines::placeText($problem) . '  ' . ($problem['severity'] === Problem::WARNING ? 'warning: ' : '') . TerminalText::line((string) $problem['text']) . ($problem['rule'] === null ? '' : ' [' . TerminalText::line((string) $problem['rule']) . ']');
            }
        }

        return implode("\n", $out) . "\n";
    }
}
