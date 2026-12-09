<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use InvalidArgumentException;
use JsonException;
use RuntimeException;
use Throwable;
use voku\AgentLoop\PathResolver;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunPolicyEvaluation;
use voku\AgentLoop\Run\RunPolicyEvaluator;

/**
 * `workflow interview`: the developer interview round of a candidate Contract.
 *
 * Without a recording option it shows the round and the evidence pack the agent asks from. `--questions-file`
 * records the agent's evidence-grounded questions; `--answer` and `--waive` record a named human's answer or
 * waiver through {@see WorkflowHumanDecisionService}. While `contract.interview` is `required`, `workflow approve`
 * waits until every question is answered or waived.
 *
 * The round runs both ways: `--ask-agent` records a question a named developer asks the agent, and `--respond`
 * the agent's response with the evidence it rests on (repeat `--evidence`). Approval waits for every response.
 */
final readonly class WorkflowInterviewCommand
{
    private const array OPTIONS = ['--questions-file', '--answer', '--text', '--waive', '--reason', '--ask-agent', '--why', '--respond', '--evidence', '--by', '--recorded-by', '--format'];
    private const array MODES = ['--questions-file', '--answer', '--waive', '--ask-agent', '--respond'];

    public function __construct(private string $rootPath)
    {
    }

    /** @param list<string> $args */
    public function run(array $args): int
    {
        $json = in_array('--json', $args, true) || in_array('--format=json', $args, true);
        try {
            $taskId = (new WorkflowTaskId($args[0] ?? ''))->value;
            ['options' => $options, 'evidence' => $evidence] = $this->parse(array_values(array_filter(array_slice($args, 1), static fn (string $arg): bool => $arg !== '--json')));
            $json = $json || ($options['--format'] ?? 'text') === 'json';
            $recorded = $this->record($taskId, $options, $evidence);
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
     * @return array{options: array<string, string>, evidence: list<string>} `--evidence` is the one repeatable option
     */
    private function parse(array $args): array
    {
        $options = [];
        $evidence = [];
        for ($i = 0, $count = count($args); $i < $count; ++$i) {
            [$option, $inline] = array_pad(explode('=', $args[$i], 2), 2, null);
            if (!in_array($option, self::OPTIONS, true) || isset($options[$option])) {
                throw new InvalidArgumentException('Unknown or duplicate option: ' . $option);
            }
            $value = $inline ?? ($args[++$i] ?? '');
            if ($value === '' || str_starts_with($value, '--')) {
                throw new InvalidArgumentException($option . ' requires a value.');
            }
            if ($option === '--evidence') {
                $evidence[] = $value;
                continue;
            }
            $options[$option] = $value;
        }
        if ($evidence !== []) {
            // Marks the option as given, for the per-mode checks below.
            $options['--evidence'] = $evidence[0];
        }
        if (isset($options['--format']) && !in_array($options['--format'], ['text', 'json'], true)) {
            throw new InvalidArgumentException('--format must be text or json.');
        }
        $modes = array_values(array_intersect(self::MODES, array_keys($options)));
        if (count($modes) > 1) {
            throw new InvalidArgumentException('Use one of ' . implode(', ', self::MODES) . ' per call.');
        }
        $allowed = match ($modes[0] ?? null) {
            '--questions-file' => ['--questions-file', '--by', '--format'],
            '--answer' => ['--answer', '--text', '--by', '--recorded-by', '--format'],
            '--waive' => ['--waive', '--reason', '--by', '--recorded-by', '--format'],
            '--ask-agent' => ['--ask-agent', '--why', '--by', '--format'],
            '--respond' => ['--respond', '--text', '--evidence', '--by', '--format'],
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
            '--ask-agent' => ['--by'],
            '--respond' => ['--text', '--evidence', '--by'],
            default => [],
        };
        foreach ($required as $option) {
            if (!isset($options[$option])) {
                throw new InvalidArgumentException(self::usage());
            }
        }

        return ['options' => $options, 'evidence' => $evidence];
    }

    /**
     * @param array<string, string> $options
     * @param list<string>          $evidence
     */
    private function record(string $taskId, array $options, array $evidence): ?string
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
        if (isset($options['--ask-agent'])) {
            $interview = $decisions->askAgentInterviewQuestion($taskId, $options['--ask-agent'], $options['--by'], $options['--why'] ?? null);

            // Ids are assigned in order, so the new question is the last one.
            return 'question q' . count($interview->questions) . ' to the agent asked by ' . trim($options['--by']);
        }
        if (isset($options['--respond'])) {
            (new ContractInterviewStore($this->rootPath))->respond($taskId, $options['--respond'], $options['--text'], $evidence, $options['--by']);

            return 'question ' . $options['--respond'] . ' responded to by ' . trim($options['--by']);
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
        $runProjection = null;
        try {
            $policy = (new RunPolicyEvaluator())->evaluateManifest((new RunManifestProjector($this->rootPath))->project($taskId));
            $next = ['action' => $policy->nextAction, 'kind' => $policy->nextActionKind];
        } catch (RuntimeException $exception) {
            // The interview record is already written (or only read); a broken Run must not report that write as failed,
            // which would invite a duplicate retry. Approval stays gated by the Contract store, not by this output.
            $runProjection = ['status' => 'failed', 'error' => $exception->getMessage()];
            $next = ['action' => sprintf(
                'repair the Run state of %s (%s), then read the next action with agent-loop workflow interview %s --format=json; %s',
                $taskId,
                $exception->getMessage(),
                $taskId,
                $recorded === null ? 'nothing was recorded' : 'the interview change above is recorded, do not record it again',
            ), 'kind' => RunPolicyEvaluation::KIND_HOST_WORK];
        }
        $evidence = $withEvidence ? (new ContractInterviewEvidence($this->rootPath))->project($contract, $gate['context'], $interview) : null;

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
                'open_developer_question_ids' => $gate['open_developer_question_ids'],
                'questions' => $interview === null ? [] : array_map(static fn (ContractInterviewQuestion $question): array => $question->toArray(), $interview->questions),
                'round_waiver' => $interview?->toArray()['round_waiver'],
                'source' => PathResolver::relativeTo($this->rootPath, (new ContractInterviewStore($this->rootPath))->path($taskId)),
                'reason' => $gate['reason'],
            ],
            'questions_file_format' => self::questionsFileFormat(),
        ] + ($evidence === null ? [] : ['evidence' => $evidence]) + ($runProjection === null ? [] : ['run_projection' => $runProjection]) + [
            'next_action' => $next['action'],
            'next_action_kind' => $next['kind'],
        ];
        $text = $this->text($taskId, $recorded, $contract, $gate, $evidence, $next['action']);
        if ($runProjection !== null) {
            $text = '[WARN] workflow interview: the Run projection failed: ' . $runProjection['error'] . "\n" . $text;
        }

        return ['json' => $payload, 'text' => $text];
    }

    /**
     * @param array{state: string, policy: string, policy_warnings: list<string>, interview: ?ContractInterview} $gate
     * @param array{documented_rules: array{passages: list<array{ref: string, text: string, matched: list<string>}>}, gaps: list<array{code: string, message: string}>, guidance: string}|null $evidence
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
            $lines[] = sprintf(
                '  %s [%s, %s, asked on revision %d] %s',
                $question->id,
                $question->isAskedByDeveloper() ? 'developer ' . $question->askedBy . ' asks the agent' : 'agent asks',
                $status,
                $question->askedOnRevision,
                $question->question,
            );
            if ($question->why !== null) {
                $lines[] = '      why: ' . $question->why;
            }
            if ($question->evidence !== []) {
                $lines[] = '      evidence: ' . implode(', ', $question->evidence);
            }
            if ($question->isAnswered() && $question->isAskedByDeveloper()) {
                $lines[] = sprintf('      agent response (%s, evidence, not authority): %s', $question->answeredBy ?? '?', $question->answer ?? '');
                $lines[] = '      response evidence: ' . implode(', ', $question->answerEvidence);
            } elseif ($question->isAnswered()) {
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
            $lines[] = '  ' . $evidence['guidance'];
            $lines[] = '  Clarification prompt: agent-recall-compiler recipe ' . ContractInterviewEvidence::CLARIFICATION_RECIPE
                . ' (L2), rendered under evidence.clarification_prompt in --format=json.';
        }
        $lines[] = 'Next action: ' . $nextAction;

        return implode("\n", $lines) . "\n";
    }

    private static function usage(): string
    {
        return 'Usage: workflow interview <task-id> [--format text|json]'
            . ' | --questions-file <path> --by <actor>'
            . ' | --answer <question-id> --text <answer> --by <named-actor> [--recorded-by <actor>]'
            . ' | --waive <question-id|all> --reason <reason> --by <named-actor> [--recorded-by <actor>]'
            . ' | --ask-agent <question> [--why <why>] --by <named-actor>'
            . ' | --respond <question-id> --text <response> --evidence <ref|unknown> [--evidence <ref> ...] --by <actor>';
    }

    private static function questionsFileFormat(): string
    {
        return 'The questions file is JSON: {"questions": [{"question": "<one decision to ask>", "why": "<why the evidence leaves it open>", "evidence": ["<path:line | gap:<code> | scope path>", ...]}, ...]}.';
    }
}
