<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow\Explanation;

use RuntimeException;
use Throwable;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\Presentation\Mermaid\NodeMermaidAsciiRenderer;
use voku\AgentLoop\Presentation\TerminalText;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\RecallOutputRoot;
use voku\AgentLoop\Workflow\WorkflowTaskId;

/**
 * "workflow explain": present an agent-written explanation of the pending
 * human decision as offline HTML, terminal text or JSON; --save also keeps it
 * as the task's current explanation for DecisionExplanationSurface.
 *
 * Presentation only. It approves nothing, changes no workflow state and adds no gate:
 * the pending decision and its commands come from the decision projector at
 * the moment of rendering, and the explanation is checked against it.
 */
final readonly class WorkflowExplainCommand
{
    private const array FORMATS = ['html', 'text', 'json'];

    /** @param string $stdin where "--from -" reads from */
    public function __construct(
        private string $rootPath,
        private ?NodeMermaidAsciiRenderer $drawer = new NodeMermaidAsciiRenderer(),
        private string $stdin = 'php://stdin',
    ) {
    }

    /** @param list<string> $args */
    public function run(array $args): int
    {
        try {
            $options = $this->parse($args);
            $taskId = (new WorkflowTaskId($options['task']))->value;
            if ($options['template']) {
                echo json_encode($this->template($taskId), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

                return 0;
            }

            if ($options['saved']) {
                return $this->saved($taskId, $options);
            }

            $pending = $options['card'] ? DecisionBinding::pendingDecision($this->rootPath, $taskId) : null;
            $source = $options['card']
                ? DecisionCardSnapshot::document($taskId, $pending)
                : $this->readSource($options['from'] ?? '');
            try {
                $explanation = DecisionExplanation::fromJson($source);
            } catch (DecisionExplanationInvalid $invalid) {
                return $this->invalid($invalid, $options['format']);
            }
            DecisionExplanationStore::assertForTask($explanation, $taskId);
            $binding = DecisionBinding::resolve($explanation->decision, $pending ?? DecisionBinding::pendingDecision($this->rootPath, $taskId));
            $reference = ExplanationReference::unverified();
            if ($binding->isCurrent()) {
                $reference = (new DecisionExplanationStore($this->rootPath))->archive($taskId, $explanation);
                $binding = $binding->withReference($reference->digest);
                if ($reference->digest === null && $options['format'] !== 'json') {
                    echo "[WARN] Explanation archive unavailable. The decision remains available.\n";
                }
            }
            $saved = null;
            if ($options['save']) {
                $saved = RecallOutputRoot::relativeTo($this->rootPath, (new DecisionExplanationStore($this->rootPath))->save($taskId, $source));
                if ($options['format'] !== 'json') {
                    echo '[OK] workflow explain: saved ' . $saved . ' as the current explanation of ' . $taskId . '; it records and approves nothing.' . "\n";
                }
            }

            return $this->present($taskId, $explanation, $binding, $saved, $reference, $options);
        } catch (Throwable $exception) {
            // Messages can quote untrusted input: strip control, escape and bidi characters before they reach the terminal.
            fwrite(STDERR, '[FAIL] workflow explain: ' . TerminalText::line($exception->getMessage()) . "\n");

            return 1;
        }
    }

    /**
     * The saved explanation against the decision pending now. It saves and archives nothing: a host may ask for it as often as it likes.
     *
     * @param array{width: int|null, diagrams: string, card: bool, format: string} $options
     */
    private function saved(string $taskId, array $options): int
    {
        $store = new DecisionExplanationStore($this->rootPath);
        $explanation = $store->find($taskId);
        if ($explanation === null) {
            if ($options['format'] !== 'json') {
                throw new RuntimeException('No explanation is saved for ' . $taskId . '.');
            }
            echo json_encode(['schema_version' => '1.0', 'command' => 'workflow explain', 'task_id' => $taskId, 'authority' => 'none', 'explanation' => null], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";

            return 0;
        }

        $binding = DecisionBinding::resolve($explanation->decision, DecisionBinding::pendingDecision($this->rootPath, $taskId));
        $reference = ExplanationReference::unverified();
        if ($binding->isCurrent()) {
            $reference = $store->archived($taskId, $explanation);
            $binding = $binding->withReference($reference->digest);
        }

        return $this->present($taskId, $explanation, $binding, null, $reference, $options);
    }

    /** @param array{width: int|null, diagrams: string, card: bool, format: string} $options */
    private function present(string $taskId, DecisionExplanation $explanation, DecisionBinding $binding, ?string $saved, ExplanationReference $reference, array $options): int
    {
        return match ($options['format']) {
            'text' => $this->text($taskId, $explanation, $binding, $options),
            'json' => $this->json($taskId, $explanation, $binding, $saved, $reference),
            default => $this->html($taskId, $explanation, $binding, $options['card']),
        };
    }

    /** @return array<string, mixed> a fillable document bound to the decision that is pending now */
    public function template(string $taskId): array
    {
        $pending = DecisionBinding::pendingDecision($this->rootPath, $taskId);
        $view = DecisionBinding::resolve(null, $pending);
        $card = $view->cardView();
        $policy = (new InitConfigLoader($this->rootPath))->load((new ProjectLayout($this->rootPath))->configPath());
        $language = $card?->optional('language') ?? 'en';
        $approval = $view->pendingView()?->text('type') === 'contract_approval';
        $diagram = ['kind' => 'diagram', 'title' => '', 'mermaid' => "flowchart LR\n  a[Before] --> b[After]", 'evidence' => []];
        $table = [];
        if ($approval) {
            $catalog = MessageCatalog::forLanguage($language);
            $table = [[
                'kind' => 'table',
                'title' => $catalog->text('What changes'),
                'columns' => [$catalog->text('Situation'), $catalog->text('Before'), $catalog->text('After')],
                'rows' => [['', '', ''], ['', '', '']],
            ]];
            $diagram = [
                'kind' => 'diagram',
                'title' => $catalog->text('Before and after this change'),
                'mermaid' => "flowchart LR\n"
                    . '  subgraph before [' . $catalog->text('Before') . "]\n    b1[...] -->|...| b2[...]\n  end\n"
                    . '  subgraph after [' . $catalog->text('After') . "]\n    a1[...] -->|...| a2[...]\n  end",
                'evidence' => [],
            ];
        }

        return [
            '_guide' => 'Fill in title, summary and blocks, delete what you do not need, then run: agent-loop workflow explain ' . $taskId . ' --from <file> '
                . ($approval ? '--save, and run agent-loop enter ' . $taskId . ' again: the brief you explain the approval from now opens with the saved text. A commit after saving makes it outdated: put the text into a new template then. ' : '(add --save so a host such as agent-ui can show it next to the decision). ')
                . 'Keep verified facts, assumptions and unknowns apart; every fact needs evidence a developer can check. '
                . 'A preference is optional advisory text: add one only when the evidence supports it. See https://github.com/voku/agent-loop/blob/main/docs/workflow/decision-explanations.md.'
                . ($approval ? ' Write in the language named in `language`, for a developer who has not followed your work: what happens today and to whom, why that needs a change, what you build or change, part by part, and why this way and not another. Name every gap that stays open. '
                    . 'Leave out test files, commands and agent-loop terms. The limits and what an approval covers follow from the Contract: do not restate them. Describe consequences without arguing for a yes; a no to this plan is not a no to the goal. '
                    . 'Keep title and summary to about ten lines of plain text; Markdown is not rendered. '
                    . 'Keep the table when it is known what will change: one row per situation, the behavior today and after this Contract in short cells, at most about five rows. Include what stays the same (write the same text in both cells), what stays open and what gets weaker. When the question is which way to go, compare the ways instead. The approval itself shows a table of at most 3 columns and 8 rows: with more than two ways, give each way a row. '
                    . 'Draw the before/after diagram unless no logic changes; delete it then. It shows the functions, conditions and calls that this Contract touches, today and after, named as in the code, with an unquoted label on every arrow and their places as path:line in `evidence`. Never draw the steps of agent-loop.' : ''),
            '_policy' => [
                'human_explanations' => $policy['interaction']['human_explanations'],
                'meaning' => 'ask: write one with a before/after table for a Contract approval, offer one for other decisions and write it only when the developer wants one; always: write one for each decision; never: do not write one unless asked.',
            ],
            '_pending' => $pending === null ? null : [
                'type' => $view->pendingView()?->text('type'),
                'action' => $view->pendingView()?->text('action'),
                'title' => $card?->optional('title'),
            ],
            'schema' => DecisionExplanation::SCHEMA,
            'language' => $language,
            'title' => '',
            'summary' => null,
            'decision' => $pending === null ? null : [
                'task_id' => $taskId,
                'type' => $view->pendingView()?->text('type') ?? '',
                'subject_digest' => DecisionBinding::subjectDigest($pending),
            ],
            'blocks' => [
                ...$table,
                ['kind' => 'facts', 'items' => [['statement' => '', 'basis' => 'code', 'evidence' => ['path/to/file.php:42']]]],
                ['kind' => 'unknowns', 'items' => [['statement' => '', 'blocking' => false]]],
                $diagram,
                ['kind' => 'alternatives', 'items' => [
                    ['id' => 'option-a', 'label' => '', 'summary' => '', 'consequences' => [], 'evidence' => []],
                    ['id' => 'option-b', 'label' => '', 'summary' => '', 'consequences' => [], 'evidence' => []],
                ]],
            ],
        ];
    }

    /** @param array{width: int|null, diagrams: string, card: bool} $options */
    private function text(string $taskId, DecisionExplanation $explanation, DecisionBinding $binding, array $options): int
    {
        $columns = getenv('COLUMNS');
        $fromEnvironment = is_string($columns) ? filter_var($columns, FILTER_VALIDATE_INT) : false;
        $width = $options['width'] ?? ($fromEnvironment === false ? 80 : $fromEnvironment);
        $drawer = $options['diagrams'] === 'text' ? null : $this->drawer;
        echo (new DecisionExplanationTextRenderer($drawer))->render($taskId, $explanation, $binding, $width, $options['card']);

        return 0;
    }

    private function html(string $taskId, DecisionExplanation $explanation, DecisionBinding $binding, bool $snapshot): int
    {
        $generatedAt = $snapshot ? null : gmdate('Y-m-d\TH:i:s\Z');
        $html = DecisionExplanationHtmlRenderer::fromPackageResources()->render($taskId, $explanation, $binding, $generatedAt, $snapshot);
        $path = (new DecisionExplanationStore($this->rootPath))->writePage($taskId, $html);

        $marker = $binding->isCurrent() ? '[OK]' : '[WARN]';
        echo $marker . ' workflow explain: ' . $binding->status . ' - ' . $binding->reason . "\n";
        echo self::written($this->rootPath, $path);

        return 0;
    }

    /** Where a page is and how to open it. */
    public static function written(string $rootPath, string $path): string
    {
        $absolute = realpath($path);

        return '[OK] workflow explain: wrote ' . RecallOutputRoot::relativeTo($rootPath, $path) . "\n"
            . '      open: file://' . str_replace(' ', '%20', $absolute === false ? $path : $absolute) . "\n"
            . '      This file:// link is local to the machine running agent-loop. From another environment (a container, Windows with WSL) open the relative path above in your own checkout.' . "\n"
            . '      The page is presentation only; decide through the commands it shows from agent-loop.' . "\n";
    }

    private function json(string $taskId, DecisionExplanation $explanation, DecisionBinding $binding, ?string $saved, ExplanationReference $reference): int
    {
        // "block" indexes explanation.blocks as emitted below, which leaves out a withheld preference.
        $diagrams = [];
        $position = 0;
        foreach ($explanation->views() as $index => $block) {
            if ($block->kind() === 'preference' && !$binding->isCurrent()) {
                continue;
            }
            $diagram = $explanation->diagrams[$index] ?? null;
            if ($diagram !== null) {
                $diagrams[] = ['block' => $position, 'type' => $diagram->type, 'valid' => $diagram->isValid(), 'errors' => $diagram->errorMessages(), 'outline' => $diagram->outline];
            }
            $position++;
        }
        $payload = [
            'schema_version' => '1.0',
            'command' => 'workflow explain',
            'task_id' => $taskId,
            'authority' => 'none',
            'binding' => $binding->toArray(),
        ] + ($binding->isCurrent() ? [] : [
            'warning' => strtoupper($binding->status) . ': do not decide based on this explanation. ' . $binding->reason . ' Its preference is withheld; run "agent-loop enter ' . $taskId . '" for the current decision.',
        ]) + [
            'explanation_digest' => $explanation->digest(),
            'reference_status' => $reference->status,
            'choices' => $binding->pending['card']['choices'] ?? [],
            'explanation' => $explanation->toArray($binding->isCurrent()),
            'preference_withheld' => !$binding->isCurrent() && $explanation->preference() !== null,
            'diagrams' => $diagrams,
        ] + ($saved === null ? [] : ['saved' => $saved]);

        echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";

        return 0;
    }

    private function invalid(DecisionExplanationInvalid $invalid, string $format): int
    {
        $errors = array_map(TerminalText::line(...), $invalid->errors);
        if ($format === 'json') {
            echo json_encode(['schema_version' => '1.0', 'command' => 'workflow explain', 'valid' => false, 'errors' => $errors], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        } else {
            fwrite(STDERR, '[FAIL] workflow explain: the explanation document is invalid:' . "\n");
            foreach ($errors as $error) {
                fwrite(STDERR, '  - ' . $error . "\n");
            }
        }

        return 2;
    }

    private function readSource(string $from): string
    {
        if ($from === '-') {
            $content = file_get_contents($this->stdin, false, null, 0, DecisionExplanation::MAX_BYTES + 1);
        } else {
            if (!is_file($from)) {
                throw new RuntimeException('No explanation file at ' . $from . '.');
            }
            $size = filesize($from);
            if ($size !== false && $size > DecisionExplanation::MAX_BYTES) {
                throw new RuntimeException('The explanation file is larger than ' . DecisionExplanation::MAX_BYTES . ' bytes.');
            }
            $content = file_get_contents($from, false, null, 0, DecisionExplanation::MAX_BYTES + 1);
        }
        if (!is_string($content)) {
            throw new RuntimeException('Unable to read the explanation from ' . $from . '.');
        }

        return $content;
    }

    /**
     * @param list<string> $args
     * @return array{task: string, template: bool, card: bool, saved: bool, from: string|null, save: bool, format: string, width: int|null, diagrams: string}
     */
    private function parse(array $args): array
    {
        $options = ['task' => '', 'template' => false, 'card' => false, 'saved' => false, 'from' => null, 'save' => false, 'format' => 'html', 'width' => null, 'diagrams' => 'auto'];
        $formatGiven = false;
        for ($i = 0; $i < count($args); $i++) {
            $arg = $args[$i];
            $value = null;
            if (str_starts_with($arg, '--') && str_contains($arg, '=')) {
                [$arg, $value] = explode('=', $arg, 2);
            }
            $next = function () use (&$i, $args, $arg, &$value): string {
                if ($value !== null) {
                    return $value;
                }
                $i++;
                if (!isset($args[$i])) {
                    throw new RuntimeException($arg . ' needs a value.');
                }

                return $args[$i];
            };
            switch ($arg) {
                case '--card':
                    if ($value !== null) {
                        throw new RuntimeException('--card takes no value.');
                    }
                    $options['card'] = true;
                    break;
                case '--saved':
                    if ($value !== null) {
                        throw new RuntimeException('--saved takes no value.');
                    }
                    $options['saved'] = true;
                    break;
                case '--template':
                    $options['template'] = true;
                    break;
                case '--from':
                    $options['from'] = $next();
                    break;
                case '--save':
                    $options['save'] = true;
                    break;
                case '--format':
                    $options['format'] = $next();
                    $formatGiven = true;
                    break;
                case '--width':
                    $width = filter_var($next(), FILTER_VALIDATE_INT, ['options' => ['min_range' => 40, 'max_range' => 200]]);
                    if ($width === false) {
                        throw new RuntimeException('--width must be a number from 40 to 200.');
                    }
                    $options['width'] = $width;
                    break;
                case '--diagrams':
                    $options['diagrams'] = $next();
                    if (!in_array($options['diagrams'], ['auto', 'text'], true)) {
                        throw new RuntimeException('--diagrams must be auto or text.');
                    }
                    break;
                default:
                    if (str_starts_with($arg, '-') || $options['task'] !== '') {
                        throw new RuntimeException('Unknown argument ' . $arg . '. Usage: agent-loop workflow explain <task-id> --card | --template | --saved | --from <file|-> [--save] [--format html|text|json] [--width N] [--diagrams auto|text]');
                    }
                    $options['task'] = $arg;
            }
        }
        if (!in_array($options['format'], self::FORMATS, true)) {
            throw new RuntimeException('--format must be html, text or json.');
        }
        if ($options['card'] && $options['save']) {
            throw new RuntimeException('--card cannot replace a saved explanation.');
        }
        if (count(array_filter([$options['template'], $options['card'], $options['saved'], $options['from'] !== null])) !== 1) {
            throw new RuntimeException('Choose one of --card, --template (print a document to fill in), --saved (present the saved one) or --from <file|-> (present a filled-in document).');
        }
        if ($options['save'] && ($options['template'] || $options['saved'])) {
            throw new RuntimeException('--save stores a filled-in document; use it with --from.');
        }
        if ($options['template'] && $formatGiven && $options['format'] !== 'json') {
            throw new RuntimeException('--template prints JSON only.');
        }

        return $options;
    }
}
