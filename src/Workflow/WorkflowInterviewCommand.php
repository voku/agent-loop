<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;
use voku\AgentLoop\PathResolver;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunPolicyEvaluator;

/**
 * `workflow interview`: the developer interview round of a candidate Contract.
 *
 * Without a recording option it shows the round and the evidence pack the agent asks from. `--questions-file`
 * records the agent's evidence-grounded questions; `--answer` and `--waive` record a named human's answer or
 * waiver through {@see WorkflowHumanDecisionService}. While `contract.interview` is `required`, `workflow approve`
 * waits until every question is answered or waived.
 */
final readonly class WorkflowInterviewCommand
{
    private const array OPTIONS = ['--questions-file', '--answer', '--text', '--waive', '--reason', '--by', '--recorded-by', '--format'];

    public function __construct(private string $rootPath)
    {
    }

    /** @param list<string> $args */
    public function run(array $args): int
    {
        $json = in_array('--json', $args, true) || in_array('--format=json', $args, true);
        try {
            $taskId = (new WorkflowTaskId($args[0] ?? ''))->value;
            $options = $this->parse(array_values(array_filter(array_slice($args, 1), static fn (string $arg): bool => $arg !== '--json')));
            $json = $json || ($options['--format'] ?? 'text') === 'json';
            $recorded = $this->record($taskId, $options);
            ['json' => $payload, 'text' => $text] = $this->render($taskId, $recorded, $recorded === null);
            echo $json
                ? json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n"
                : $text;

            return 0;
        } catch (Throwable $exception) {
            if ($json) {
                echo json_encode(['status' => 'failed', 'command' => 'workflow interview', 'error' => $exception->getMessage()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
            } else {
                fwrite(STDERR, '[FAIL] workflow interview: ' . $exception->getMessage() . "\n");
            }

            return 1;
        }
    }

    /**
     * @param list<string> $args
     *
     * @return array<string, string>
     */
    private function parse(array $args): array
    {
        $options = [];
        for ($i = 0, $count = count($args); $i < $count; ++$i) {
            [$option, $inline] = array_pad(explode('=', $args[$i], 2), 2, null);
            if (!in_array($option, self::OPTIONS, true) || isset($options[$option])) {
                throw new InvalidArgumentException('Unknown or duplicate option: ' . $option);
            }
            $value = $inline ?? ($args[++$i] ?? '');
            if ($value === '' || str_starts_with($value, '--')) {
                throw new InvalidArgumentException($option . ' requires a value.');
            }
            $options[$option] = $value;
        }
        if (isset($options['--format']) && !in_array($options['--format'], ['text', 'json'], true)) {
            throw new InvalidArgumentException('--format must be text or json.');
        }
        $modes = array_values(array_intersect(['--questions-file', '--answer', '--waive'], array_keys($options)));
        if (count($modes) > 1) {
            throw new InvalidArgumentException('Use one of --questions-file, --answer or --waive per call.');
        }
        $allowed = match ($modes[0] ?? null) {
            '--questions-file' => ['--questions-file', '--by', '--format'],
            '--answer' => ['--answer', '--text', '--by', '--recorded-by', '--format'],
            '--waive' => ['--waive', '--reason', '--by', '--recorded-by', '--format'],
            default => ['--format'],
        };
        $extra = array_diff(array_keys($options), $allowed);
        if ($extra !== []) {
            throw new InvalidArgumentException(self::usage() . ' (' . implode(', ', $extra) . ' does not apply here.)');
        }
        $required = match ($modes[0] ?? null) {
            '--questions-file' => ['--by'],
            '--answer' => ['--text', '--by'],
            '--waive' => ['--reason', '--by'],
            default => [],
        };
        foreach ($required as $option) {
            if (!isset($options[$option])) {
                throw new InvalidArgumentException(self::usage());
            }
        }

        return $options;
    }

    /** @param array<string, string> $options */
    private function record(string $taskId, array $options): ?string
    {
        $decisions = new WorkflowHumanDecisionService($this->rootPath);
        if (isset($options['--questions-file'])) {
            $questions = $this->questionsFile($options['--questions-file']);
            (new ContractInterviewStore($this->rootPath))->ask($taskId, $questions, $options['--by']);

            return sprintf('%d question(s) recorded', count($questions));
        }
        if (isset($options['--answer'])) {
            $decisions->answerInterviewQuestion($taskId, $options['--answer'], $options['--text'], $options['--by'], $options['--recorded-by'] ?? null);

            return 'question ' . $options['--answer'] . ' answered by ' . trim($options['--by']);
        }
        if (isset($options['--waive'])) {
            $decisions->waiveInterviewQuestion($taskId, $options['--waive'], $options['--reason'], $options['--by'], $options['--recorded-by'] ?? null);

            return ($options['--waive'] === ContractInterviewStore::WAIVE_ALL ? 'open questions (or the round)' : 'question ' . $options['--waive'])
                . ' waived by ' . trim($options['--by']);
        }

        return null;
    }

    /** @return list<array{question: string, why: string, evidence: list<string>}> */
    private function questionsFile(string $path): array
    {
        $resolved = PathResolver::join($this->rootPath, $path);
        $contents = is_file($resolved) ? file_get_contents($resolved) : false;
        if (!is_string($contents)) {
            throw new RuntimeException('Unable to read the questions file: ' . $path);
        }
        try {
            $document = json_decode($contents, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('The questions file is not valid JSON: ' . $exception->getMessage(), 0, $exception);
        }
        $items = is_array($document) && array_key_exists('questions', $document) ? $document['questions'] : $document;
        if (!is_array($items) || !array_is_list($items)) {
            throw new RuntimeException(self::questionsFileFormat());
        }
        $questions = [];
        foreach ($items as $item) {
            $evidence = is_array($item) ? ($item['evidence'] ?? null) : null;
            if (
                !is_array($item) || !is_string($item['question'] ?? null) || !is_string($item['why'] ?? null)
                || !is_array($evidence) || !array_is_list($evidence)
                || array_filter($evidence, static fn (mixed $ref): bool => !is_string($ref)) !== []
            ) {
                throw new RuntimeException(self::questionsFileFormat());
            }
            /** @var list<string> $evidence */
            $questions[] = ['question' => $item['question'], 'why' => $item['why'], 'evidence' => $evidence];
        }

        return $questions;
    }

    /**
     * The JSON view and the text view of the same typed owner state.
     *
     * @return array{json: array<string, mixed>, text: string}
     */
    private function render(string $taskId, ?string $recorded, bool $withEvidence): array
    {
        $contract = (new TaskContractStore($this->rootPath))->load($taskId);
        $gate = (new ContractInterviewGate($this->rootPath))->evaluate($contract);
        $interview = $gate['interview'];
        $policy = (new RunPolicyEvaluator())->evaluateManifest((new RunManifestProjector($this->rootPath))->project($taskId));
        $evidence = $withEvidence ? (new ContractInterviewEvidence($this->rootPath))->project($contract, $gate['context']) : null;

        $payload = [
            'status' => $recorded === null ? 'shown' : 'recorded',
            'command' => 'workflow interview',
            'task_id' => $taskId,
            'recorded' => $recorded,
            'contract_revision' => $contract->revision,
            'contract_status' => $contract->status,
            'interview' => [
                'state' => $gate['state'],
                'policy' => $gate['policy'],
                'policy_warnings' => $gate['policy_warnings'],
                'open_question_ids' => $gate['open_question_ids'],
                'questions' => $interview === null ? [] : array_map(static fn (ContractInterviewQuestion $question): array => $question->toArray(), $interview->questions),
                'round_waiver' => $interview?->toArray()['round_waiver'],
                'source' => PathResolver::relativeTo($this->rootPath, (new ContractInterviewStore($this->rootPath))->path($taskId)),
                'reason' => $gate['reason'],
            ],
            'questions_file_format' => self::questionsFileFormat(),
        ] + ($evidence === null ? [] : ['evidence' => $evidence]) + [
            'next_action' => $policy->nextAction,
            'next_action_kind' => $policy->nextActionKind,
        ];

        return ['json' => $payload, 'text' => $this->text($taskId, $recorded, $contract, $gate, $evidence, $policy->nextAction)];
    }

    /**
     * @param array{state: string, policy: string, policy_warnings: list<string>, interview: ?ContractInterview} $gate
     * @param array{documented_rules: array{passages: list<array{ref: string, text: string, matched: list<string>}>}, source_rule_hints: array<string, mixed>, gaps: list<array{code: string, message: string}>, guidance: string}|null $evidence
     */
    private function text(string $taskId, ?string $recorded, TaskContract $contract, array $gate, ?array $evidence, string $nextAction): string
    {
        $lines = [sprintf(
            '%s workflow interview: %s, Contract revision %d (%s); interview %s (policy %s)',
            $recorded === null ? '[INFO]' : '[OK]',
            $taskId,
            $contract->revision,
            $contract->status,
            $gate['state'],
            $gate['policy'],
        )];
        if ($recorded !== null) {
            $lines[] = '  Recorded: ' . $recorded;
        }
        foreach ($gate['policy_warnings'] as $warning) {
            $lines[] = '  ' . $warning;
        }
        $interview = $gate['interview'];
        $roundWaiver = $interview?->roundWaiver;
        if ($roundWaiver !== null) {
            $lines[] = sprintf('  round waived by %s: %s', $roundWaiver['by'], $roundWaiver['reason']);
        }
        foreach ($interview === null ? [] : $interview->questions as $question) {
            $status = $question->isAnswered() ? 'answered' : ($question->isWaived() ? 'waived' : 'open');
            $lines[] = sprintf('  %s [%s, asked on revision %d] %s', $question->id, $status, $question->askedOnRevision, $question->question);
            $lines[] = '      why: ' . $question->why;
            $lines[] = '      evidence: ' . implode(', ', $question->evidence);
            if ($question->isAnswered()) {
                $lines[] = sprintf('      answer (%s): %s', $question->answeredBy ?? '?', $question->answer ?? '');
            }
            if ($question->isWaived()) {
                $lines[] = sprintf('      waived (%s): %s', $question->waivedBy ?? '?', $question->waiverReason ?? '');
            }
        }
        if ($evidence !== null) {
            foreach ($evidence['gaps'] as $gap) {
                $lines[] = '  gap:' . $gap['code'] . ' ' . $gap['message'];
            }
            foreach ($evidence['documented_rules']['passages'] as $passage) {
                $lines[] = '  ' . $passage['ref'] . ' ' . $passage['text'];
            }
            $rules = $evidence['source_rule_hints']['rules'] ?? null;
            foreach (is_array($rules) ? $rules : [] as $rule) {
                if (is_array($rule) && is_string($rule['rule_id'] ?? null)) {
                    $lines[] = '  rule:' . $rule['rule_id'];
                }
            }
            $lines[] = '  ' . $evidence['guidance'];
        }
        $lines[] = 'Next action: ' . $nextAction;

        return implode("\n", $lines) . "\n";
    }

    private static function usage(): string
    {
        return 'Usage: workflow interview <task-id> [--format text|json]'
            . ' | --questions-file <path> --by <actor>'
            . ' | --answer <question-id> --text <answer> --by <named-actor> [--recorded-by <actor>]'
            . ' | --waive <question-id|all> --reason <reason> --by <named-actor> [--recorded-by <actor>]';
    }

    private static function questionsFileFormat(): string
    {
        return 'The questions file is JSON: {"questions": [{"question": "<one decision to ask>", "why": "<why the evidence leaves it open>", "evidence": ["<path:line | gap:<code> | rule:<id> | scope path>", ...]}, ...]}.';
    }
}
