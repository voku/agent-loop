<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use Throwable;
use voku\AgentLoop\Execution\ExecutionFlowProjector;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\Presentation\TerminalText;

final readonly class WorkflowHistoryCommand
{
    private const JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT;

    public function __construct(private string $rootPath)
    {
    }

    /** @param list<string> $args */
    public function run(array $args): int
    {
        try {
            if (($args[0] ?? '') === '--verify' && count($args) === 2) {
                return $this->verify($args[1]);
            }
            if (count($args) === 2 && in_array($args[0], ['--file', '--symbol', '--commit'], true)) {
                echo (new DecisionTrace($this->rootPath))->lookup($args[0], $args[1]);

                return 0;
            }
            $task = (new WorkflowTaskId($args[0] ?? ''))->value;
            $format = $args[2] ?? 'text';
            if (count($args) !== 1 && (count($args) !== 3 || $args[1] !== '--format' || !in_array($format, ['json', 'text', 'html', 'bundle'], true))) {
                throw new RuntimeException('Expected workflow history <task-id> [--format text|json|html|bundle]');
            }
            if ($format === 'json') {
                echo json_encode($this->facts($task), self::JSON) . "\n";

                return 0;
            }
            $rows = (new DecisionHistory($this->rootPath))->revisions($task);
            if ($format === 'bundle') {
                $items = [];
                foreach ($rows as $row) {
                    if (is_array($row['execution'])) {
                        // The bundle names no actor.
                        unset($row['execution']['attention_resolutions']);
                    }
                    $items[] = array_intersect_key($row, array_flip(['revision', 'base_commit', 'outcome', 'association', 'explanation_digest', 'execution']));
                }
                $payload = ['schema' => 'agent-loop.history/1', 'task' => $task, 'items' => $items];
                echo json_encode(['payload' => $payload, 'sha256' => hash('sha256', json_encode($payload, self::JSON))], self::JSON) . "\n";

                return 0;
            }

            echo $this->render($task, $rows, $format === 'html');

            return 0;
        } catch (Throwable $error) {
            if (array_slice($args, 1) === ['--format', 'json']) {
                echo json_encode(['schema_version' => '1.0', 'command' => 'workflow history', 'task' => $args[0], 'status' => 'error', 'error' => $error->getMessage()], self::JSON | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";

                return 1;
            }
            fwrite(STDERR, '[FAIL] history: ' . TerminalText::line($error->getMessage()) . "\n");

            return 1;
        }
    }

    /**
     * The decisions per Contract revision, everything that happened to the task in one list, and the way of its Run
     * through the plan. A task without a Contract has no revision; its card can still have a history.
     *
     * @return array<string, mixed>
     */
    private function facts(string $task): array
    {
        $timeline = (new TaskTimeline($this->rootPath))->forTask($task);
        $revisions = [];
        try {
            $revisions = (new TaskContractStore($this->rootPath))->find($task) === null ? [] : (new DecisionHistory($this->rootPath))->revisions($task);
        } catch (Throwable) {
            $timeline['unreadable'][] = 'revisions';
        }
        if ($revisions === [] && $timeline['events'] === [] && $timeline['unreadable'] === []) {
            throw new RuntimeException('No Contract, card or Learning record exists for task ' . $task . '.');
        }
        $flow = null;
        try {
            $flow = (new ExecutionFlowProjector())->forTask($this->rootPath, $task)?->toArray();
        } catch (Throwable) {
            $timeline['unreadable'][] = 'execution_plan';
        }

        return [
            'schema_version' => '1.0',
            'command' => 'workflow history',
            'task' => $task,
            'authority' => 'none',
            'revisions' => $revisions,
            'events' => $timeline['events'],
            'flow' => $flow,
            'unreadable' => $timeline['unreadable'],
        ];
    }

    private function verify(string $path): int
    {
        if (str_contains($path, '://') || !is_file($path)) {
            throw new RuntimeException('Expected a local evidence file.');
        }
        $bytes = file_get_contents($path, false, null, 0, 8388609);
        if ($bytes === false || strlen($bytes) > 8388608) {
            throw new RuntimeException('Unreadable evidence or larger than 8 MiB.');
        }
        $bundle = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($bundle) || !is_array($bundle['payload'] ?? null)
            || ($bundle['payload']['schema'] ?? null) !== 'agent-loop.history/1'
            || !is_string($bundle['payload']['task'] ?? null) || !is_array($bundle['payload']['items'] ?? null)
            || !array_is_list($bundle['payload']['items']) || $bundle['payload']['items'] === []
            || ($bundle['sha256'] ?? null) !== hash('sha256', json_encode($bundle['payload'], self::JSON))) {
            throw new RuntimeException('Invalid history bundle or checksum mismatch.');
        }
        foreach ($bundle['payload']['items'] as $item) {
            if (!is_array($item) || !is_int($item['revision'] ?? null) || !is_string($item['outcome'] ?? null)) {
                throw new RuntimeException('Invalid revision entry.');
            }
        }
        echo "History payload checksum matches. Origin and referenced evidence are unverified.\n";

        return 0;
    }

    /**
     * Both the HTML page and the text output are for a person and render in the resolved
     * presentation language; recorded values stay as recorded.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function render(string $task, array $rows, bool $html): string
    {
        $catalog = WorkflowPresentationLanguage::resolve($this->rootPath)->catalog();
        $title = sprintf($catalog->text('Decision history · %s'), $task);
        $output = $html ? '<!doctype html><html lang="' . self::escape($catalog->language) . '"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta http-equiv="Content-Security-Policy" content="default-src &#39;none&#39;; style-src &#39;unsafe-inline&#39;; base-uri &#39;none&#39;">'
            . '<title>' . self::escape($title) . '</title><style>body{font:16px/1.6 system-ui;max-width:52rem;margin:auto;padding:2rem;color:#15233d;background:#f4f7fc;overflow-wrap:anywhere}article{background:white;border-left:4px solid #335bd4;padding:1rem 1.5rem;margin:1.6rem 0;border-radius:6px}summary{cursor:pointer;color:#2047b6}pre{white-space:pre-wrap;background:#f4f7fc;padding:1rem}small{color:#485674}</style><main><h1>' . self::escape($title) . '</h1>'
            : $title . "\n";
        $output .= $catalog->text('Historical evidence only. Association does not prove reading or agreement.') . "\n";
        foreach ($rows as $row) {
            $heading = 'r' . self::display($row['revision'], $catalog) . ' · ' . self::display($row['outcome'], $catalog) . ' · ' . self::display($row['goal'], $catalog);
            $output .= $html ? '<article><h2>' . self::escape($heading) . '</h2>' : "\n+ " . TerminalText::line($heading) . "\n";
            foreach (['actor', 'at', 'recorded_by', 'carried_from', 'reason', 'association', 'base_commit', 'delta', 'execution', 'explanation'] as $field) {
                $value = $row[$field];
                if ($value === null && $field !== 'reason') {
                    continue;
                }
                $label = self::label($field, $catalog);
                if (!$html && is_array($value)) {
                    if ($field === 'execution') {
                        $stages = $value['stages'] ?? [];
                        if (is_array($stages)) {
                            foreach ($stages as $stage) {
                                if (is_array($stage)) {
                                    $output .= '|   ' . TerminalText::line(self::display($stage['stage'] ?? null, $catalog) . ' · ' . self::display($stage['outcome'] ?? null, $catalog)) . "\n";
                                }
                            }
                        }
                        unset($value['stages']);
                        $resolutions = $value['attention_resolutions'] ?? null;
                        if (is_array($resolutions) && array_is_list($resolutions)) {
                            foreach ($resolutions as $resolution) {
                                if (is_array($resolution)) {
                                    $output .= '|   ' . TerminalText::line(self::display($resolution['stage'] ?? null, $catalog) . ' · ' . sprintf(
                                        $catalog->text('Attention resolved by %s at %s'),
                                        self::display($resolution['resolved_by'] ?? null, $catalog),
                                        self::display($resolution['resolved_at'] ?? null, $catalog),
                                    )) . "\n";
                                }
                            }
                            unset($value['attention_resolutions']);
                        }
                    } elseif ($field === 'explanation') {
                        $value = $value['title'] ?? null;
                    }
                }
                $content = self::display($value, $catalog);
                if ($html) {
                    $output .= is_array($value)
                        ? '<details><summary>' . self::escape($label) . '</summary><pre>' . self::escape($content) . '</pre></details>'
                        : '<div><small>' . self::escape($label) . '</small> ' . self::escape($content) . '</div>';
                } else {
                    $output .= '| ' . $label . ': ' . TerminalText::line($content) . "\n";
                }
            }
            $output .= $html ? '</article>' : '';
        }

        return $output . ($html ? '</main></html>' : '');
    }

    private static function label(string $field, MessageCatalog $catalog): string
    {
        return match ($field) {
            'actor' => $catalog->text('Actor'),
            'at' => $catalog->text('At'),
            'recorded_by' => $catalog->text('Recorded by'),
            'carried_from' => $catalog->text('Carried from'),
            'reason' => $catalog->text('Reason'),
            'association' => $catalog->text('Association'),
            'base_commit' => $catalog->text('Base commit'),
            'delta' => $catalog->text('Delta'),
            'execution' => $catalog->text('Execution'),
            'explanation' => $catalog->text('Explanation'),
            default => ucfirst(str_replace('_', ' ', $field)),
        };
    }

    private static function display(mixed $value, MessageCatalog $catalog): string
    {
        return $value === null ? $catalog->text('not recorded') : (is_string($value) ? $value : json_encode($value, self::JSON));
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
