<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use voku\AgentRecallCompiler\OperatingPromptCatalog;
use voku\AgentRecallCompiler\OperatingPromptRequest;

/**
 * The deterministic evidence pack the agent asks the developer interview questions from (`workflow interview`).
 *
 * It gathers what the repository already says about the candidate Contract: the Contract's own gaps, passages of
 * the project's rule documents (MEMORY.md, AGENTS.md, ADRs; `contract.interview_context`) that mention the scope
 * or goal, the answers and responses already recorded in this interview, and the bounded Map/Search leads for the
 * goal. A document that was not read (too large, unreadable, beyond the document limit) is reported as skipped: what it
 * states is unknown, not absent. Every source is language-neutral: source-attached rule
 * ids (itp-context) are not part of it, because itp-context is a development dependency of Loop, not an owner API
 * it may call at run time. A gap is a reason to ask, never an answer: the pack holds no authority and decides nothing.
 */
final readonly class ContractInterviewEvidence
{
    /** The Recall recipe that turns this pack into questions, and its bound on them. */
    public const string CLARIFICATION_RECIPE = 'developer-interview';
    public const int CLARIFICATION_MAXIMUM_QUESTIONS = 5;
    private const int MAX_TERMS = 16;
    private const int MAX_DOCUMENTS = 60;
    private const int MAX_DOCUMENT_BYTES = 262144;
    private const int MAX_PASSAGES = 12;
    private const int MAX_PASSAGE_BYTES = 240;

    private const array STOP_WORDS = [
        'about', 'after', 'agent', 'again', 'before', 'being', 'between', 'could', 'every', 'first', 'their', 'there',
        'these', 'those', 'through', 'under', 'until', 'where', 'which', 'while', 'would', 'should', 'without', 'within',
        'other', 'still', 'never', 'always', 'workflow', 'contract', 'change', 'changes', 'update', 'using',
    ];

    public function __construct(private string $rootPath)
    {
    }

    /**
     * @param list<string>           $contextPaths project-relative files or directories whose Markdown is searched
     * @param ContractInterview|null $interview    the round recorded so far, whose settled questions are evidence too
     *
     * @return array{
     *     owner: string,
     *     authority: string,
     *     status: string,
     *     contract: array<string, mixed>,
     *     search_terms: list<string>,
     *     documented_rules: array{searched: list<string>, skipped: list<array{path: string, reason: string}>, missing: list<string>, passages: list<array{ref: string, text: string, matched: list<string>}>, omitted_passages: int, omitted_documents: int},
     *     discovery: array<string, mixed>,
     *     recorded_interview: list<array<string, mixed>>,
     *     gaps: list<array{code: string, message: string}>,
     *     clarification_prompt: array<string, mixed>,
     *     guidance: string
     * }
     */
    public function project(TaskContract $contract, array $contextPaths, ?ContractInterview $interview = null): array
    {
        $terms = $this->terms($contract);
        $documents = $this->documentedRules($contextPaths, $terms);
        $discovery = (new WorkflowPrePlanDiscoveryProjector($this->rootPath))->project($contract->goal);

        return [
            'owner' => 'agent-loop',
            'authority' => 'none',
            'status' => 'evidence_only',
            'contract' => [
                'revision' => $contract->revision,
                'goal' => $contract->goal,
                'scope' => $contract->scope,
                'non_goals' => $contract->nonGoals,
                'acceptance_criteria' => $contract->acceptanceCriteria,
                'validation' => $contract->validation,
            ],
            'search_terms' => $terms,
            'documented_rules' => $documents,
            'discovery' => $discovery,
            'recorded_interview' => self::recordedInterview($interview),
            'gaps' => $this->gaps($contract, $documents),
            'clarification_prompt' => $this->clarificationPrompt($contract->taskId),
            'guidance' => 'Ask the developer about the business rules this work depends on that no accepted evidence states: the Contract, '
                . 'the rule documents and the interview answers recorded so far. One decision per question, each naming the evidence it rests on '
                . '(a path:line, gap:<code> or scope path). A recorded human answer settles its rule: never ask it again. How the code behaves now '
                . 'is not an intended business rule. A skipped document is unknown evidence, not missing evidence. Ask about contradictions. '
                . 'If the evidence settles every rule, record no filler question: the developer decides whether to waive the round with '
                . 'agent-loop workflow interview ' . $contract->taskId . ' --waive all --reason <reason> --by <named-actor>. Do not answer or waive for them.',
        ];
    }

    /**
     * The L2 recipe Recall owns for this step, rendered through its typed catalog, inside Loop's workflow envelope.
     * The recipe text stays Recall's; a request the catalog refuses is reported under `error` with no content.
     *
     * @return array<string, mixed>
     */
    private function clarificationPrompt(string $taskId): array
    {
        $prompt = [
            'owner' => 'agent-recall-compiler',
            'recipe' => self::CLARIFICATION_RECIPE,
            'arguments' => ['maximum_questions' => self::CLARIFICATION_MAXIMUM_QUESTIONS],
            'authority' => 'none',
            'envelope' => 'Apply this Recall recipe to the evidence pack above, recorded_interview included. Record the questions it yields with '
                . 'agent-loop workflow interview ' . $taskId . ' --questions-file <file> --by <actor>, each naming the evidence it rests on. If it yields '
                . 'none, record nothing: present the round waiver (--waive all) to the developer as their decision. The developer asks back with '
                . '--ask-agent; respond to each of their questions with --respond <question-id> --text <response> --evidence <ref> (or --evidence unknown). '
                . 'The prompt helps compose questions; it is not workflow authority.',
        ];
        // A bundled catalog that cannot load is a broken install; it fails the command like any other owner error.
        $preview = OperatingPromptCatalog::bundled()->preview(new OperatingPromptRequest(self::CLARIFICATION_RECIPE, $prompt['arguments']));

        return $prompt + [
            'level' => $preview->level,
            'content' => $preview->content,
            'template_sha256' => $preview->templateSha256,
            'error' => $preview->validation->valid ? null : implode('; ', $preview->validation->errors),
        ];
    }

    /**
     * Search terms from the scope (file and directory names) and the goal (identifiers and longer words), lower-cased.
     *
     * @return list<string>
     */
    private function terms(TaskContract $contract): array
    {
        $terms = [];
        foreach ($contract->scope as $path) {
            $name = pathinfo($path, PATHINFO_FILENAME);
            if (strlen($name) >= 4) {
                $terms[] = strtolower($name);
            }
            $parent = basename(dirname($path));
            if ($parent !== '.' && strlen($parent) >= 4) {
                $terms[] = strtolower($parent);
            }
        }
        preg_match_all('/`([^`\s]{3,60})`|\b([A-Za-z][A-Za-z0-9_]*[a-z][A-Z][A-Za-z0-9_]*)\b|\b([A-Za-z][A-Za-z0-9_-]{5,40})\b/', $contract->goal, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            // One alternative matched; the groups of the others are empty or absent.
            $term = strtolower(($match[1] ?? '') . ($match[2] ?? '') . ($match[3] ?? ''));
            if ($term !== '' && !in_array($term, self::STOP_WORDS, true)) {
                $terms[] = $term;
            }
        }

        return array_slice(array_values(array_unique($terms)), 0, self::MAX_TERMS);
    }

    /**
     * @param list<string> $contextPaths
     * @param list<string> $terms
     *
     * @return array{searched: list<string>, skipped: list<array{path: string, reason: string}>, missing: list<string>, passages: list<array{ref: string, text: string, matched: list<string>}>, omitted_passages: int, omitted_documents: int}
     */
    private function documentedRules(array $contextPaths, array $terms): array
    {
        $root = realpath($this->rootPath);
        if ($root === false) {
            return ['searched' => [], 'skipped' => [], 'missing' => $contextPaths, 'passages' => [], 'omitted_passages' => 0, 'omitted_documents' => 0];
        }
        $missing = [];
        $files = [];
        $unreadable = [];
        foreach ($contextPaths as $relative) {
            $path = realpath($root . '/' . $relative);
            // Only documents inside the project: a symlink out of it is not the project's own rule.
            if ($path === false || !str_starts_with($path . '/', rtrim($root, '/') . '/')) {
                $missing[] = $relative;
                continue;
            }
            if (is_file($path)) {
                $files[] = $path;
                continue;
            }
            $this->collectDocuments($path, $files, $unreadable);
        }
        $files = array_values(array_unique($files));
        sort($files, SORT_STRING);
        $omittedDocuments = max(0, count($files) - self::MAX_DOCUMENTS);
        $files = array_slice($files, 0, self::MAX_DOCUMENTS);

        $passages = [];
        $matches = 0;
        $searched = [];
        $skipped = array_map(
            static fn (string $directory): array => ['path' => ltrim(substr($directory, strlen($root)), '/'), 'reason' => 'unreadable'],
            $unreadable,
        );
        foreach ($files as $file) {
            $relative = ltrim(substr($file, strlen($root)), '/');
            $size = filesize($file);
            $lines = $terms === [] || $size === false || $size > self::MAX_DOCUMENT_BYTES ? false : file($file, FILE_IGNORE_NEW_LINES);
            if ($lines === false) {
                // Not read, so what it states is unknown: never count it as searched.
                $skipped[] = ['path' => $relative, 'reason' => match (true) {
                    $terms === [] => 'no_search_terms',
                    $size !== false && $size > self::MAX_DOCUMENT_BYTES => 'too_large',
                    default => 'unreadable',
                }];
                continue;
            }
            $searched[] = $relative;
            foreach ($lines as $index => $line) {
                $haystack = strtolower($line);
                $matched = array_values(array_filter($terms, static fn (string $term): bool => str_contains($haystack, $term)));
                if ($matched === [] || trim($line) === '') {
                    continue;
                }
                ++$matches;
                $text = trim($line);
                if (strlen($text) > self::MAX_PASSAGE_BYTES) {
                    $text = rtrim(mb_strcut($text, 0, self::MAX_PASSAGE_BYTES, 'UTF-8')) . '…';
                }
                $passages = self::keepBest($passages, ['ref' => $relative . ':' . ($index + 1), 'text' => $text, 'matched' => $matched]);
            }
        }

        return [
            'searched' => $searched,
            'skipped' => $skipped,
            'missing' => $missing,
            'passages' => $passages,
            'omitted_passages' => $matches - count($passages),
            'omitted_documents' => $omittedDocuments,
        ];
    }

    /**
     * The Markdown documents below `$directory`, without following links. A directory that cannot be listed is recorded
     * in `$unreadable` instead of ending the pack: what it holds is unknown, not absent.
     *
     * @param list<string> $files
     * @param list<string> $unreadable
     */
    private function collectDocuments(string $directory, array &$files, array &$unreadable): void
    {
        $names = is_readable($directory) ? scandir($directory) : false;
        if ($names === false) {
            $unreadable[] = $directory;

            return;
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $directory . '/' . $name;
            if (is_link($path)) {
                continue;
            }
            if (is_dir($path)) {
                $this->collectDocuments($path, $files, $unreadable);
            } elseif (is_file($path) && strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'md') {
                $files[] = $path;
            }
        }
    }

    /**
     * Keep only the {@see self::MAX_PASSAGES} best passages while scanning, so memory stays bounded however many lines
     * match: most matched terms first, then document order (a later passage never displaces an equal earlier one).
     *
     * @param list<array{ref: string, text: string, matched: list<string>}> $best in rank order
     * @param array{ref: string, text: string, matched: list<string>}       $candidate
     *
     * @return list<array{ref: string, text: string, matched: list<string>}>
     */
    private static function keepBest(array $best, array $candidate): array
    {
        $position = count($best);
        while ($position > 0 && count($best[$position - 1]['matched']) < count($candidate['matched'])) {
            --$position;
        }
        array_splice($best, $position, 0, [$candidate]);

        return array_slice($best, 0, self::MAX_PASSAGES);
    }

    /**
     * The questions this round already settled: a named human's answers and waivers are decisions; the agent's
     * responses to the developer's questions are evidence with no authority.
     *
     * @return list<array<string, mixed>>
     */
    private static function recordedInterview(?ContractInterview $interview): array
    {
        $settled = [];
        foreach ($interview === null ? [] : $interview->questions as $question) {
            if ($question->isOpen()) {
                continue;
            }
            $settled[] = [
                'id' => $question->id,
                'asked_by_role' => $question->askedByRole,
                'question' => $question->question,
                'settled_as' => match (true) {
                    $question->isWaived() => 'waived',
                    $question->isAskedByDeveloper() => 'agent_response',
                    default => 'human_decision',
                },
                'text' => $question->answer ?? $question->waiverReason,
                'by' => $question->answeredBy ?? $question->waivedBy,
                'on_revision' => $question->answeredOnRevision ?? $question->waivedOnRevision,
            ] + ($question->isAskedByDeveloper() && $question->isAnswered() ? ['evidence' => $question->answerEvidence, 'authority' => 'none'] : []);
        }

        return $settled;
    }

    /**
     * @param array{searched: list<string>, skipped: list<array{path: string, reason: string}>, missing: list<string>, passages: list<array{ref: string, text: string, matched: list<string>}>, omitted_passages: int, omitted_documents: int} $documents
     *
     * @return list<array{code: string, message: string}>
     */
    private function gaps(TaskContract $contract, array $documents): array
    {
        $gaps = [];
        if ($contract->acceptanceCriteria === []) {
            $gaps[] = ['code' => 'no_acceptance_criteria', 'message' => 'The Contract states no acceptance criteria: what observable outcome makes this task done?'];
        }
        if ($contract->nonGoals === []) {
            $gaps[] = ['code' => 'no_non_goals', 'message' => 'The Contract states no non-goals: which nearby behavior must stay as it is?'];
        }
        $unread = count($documents['skipped']) + $documents['omitted_documents'];
        if ($unread > 0) {
            $gaps[] = ['code' => 'rule_documents_skipped', 'message' => sprintf(
                '%d rule document(s) or folder(s) were not read (%s): what they state is unknown, not absent; read them before asking, or name them as open evidence.',
                $unread,
                implode(', ', array_merge(
                    array_map(static fn (array $skip): string => $skip['path'] . ': ' . $skip['reason'], $documents['skipped']),
                    $documents['omitted_documents'] > 0 ? [$documents['omitted_documents'] . ' beyond the document limit'] : [],
                )),
            )];
        }
        if ($documents['searched'] === [] && $unread === 0) {
            $gaps[] = ['code' => 'no_rule_documents', 'message' => 'None of the interview context documents exists, so no written business rule was found for this work.'];
        } elseif ($documents['searched'] !== [] && $documents['passages'] === [] && $unread === 0) {
            // Claimed only when every document was read: a skipped one may document the scope.
            $gaps[] = ['code' => 'scope_not_documented', 'message' => 'No passage of the searched rule documents mentions the scope or the goal: its business rules may live only in people\'s heads.'];
        }

        return $gaps;
    }
}
