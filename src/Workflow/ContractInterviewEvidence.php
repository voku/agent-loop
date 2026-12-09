<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use FilesystemIterator;
use ItpContext\Service\SourceRuleHintProjector;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The deterministic evidence pack the agent asks the developer interview questions from (`workflow interview`).
 *
 * It gathers what the repository already says about the candidate Contract: the Contract's own gaps, passages of
 * the project's rule documents (MEMORY.md, AGENTS.md, ADRs; `contract.interview_context`) that mention the scope
 * or goal, the itp-context rule ids attached to the scope's PHP sources, and the bounded Map/Search leads for the
 * goal. A gap is a reason to ask, never an answer: the pack holds no authority and decides nothing.
 */
final readonly class ContractInterviewEvidence
{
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
     * @param list<string> $contextPaths project-relative files or directories whose Markdown is searched
     *
     * @return array{
     *     owner: string,
     *     authority: string,
     *     status: string,
     *     contract: array<string, mixed>,
     *     search_terms: list<string>,
     *     documented_rules: array{searched: list<string>, missing: list<string>, passages: list<array{ref: string, text: string, matched: list<string>}>, omitted_passages: int, omitted_documents: int},
     *     source_rule_hints: array<string, mixed>,
     *     discovery: array<string, mixed>,
     *     gaps: list<array{code: string, message: string}>,
     *     guidance: string
     * }
     */
    public function project(TaskContract $contract, array $contextPaths): array
    {
        $terms = $this->terms($contract);
        $documents = $this->documentedRules($contextPaths, $terms);
        $ruleHints = $this->sourceRuleHints($contract->scope);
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
            'source_rule_hints' => $ruleHints,
            'discovery' => $discovery,
            'gaps' => $this->gaps($contract, $documents, $ruleHints),
            'guidance' => 'Ask the developer about the business rules this work depends on that the code and these documents do not state, '
                . 'one decision per question, each naming the evidence it rests on (a path:line, gap:<code>, rule:<id> or scope path). '
                . 'Do not answer a question yourself, and do not ask what the evidence already settles.',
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
            $term = strtolower($match[1] !== '' ? $match[1] : ($match[2] ?? '') . ($match[3] ?? ''));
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
     * @return array{searched: list<string>, missing: list<string>, passages: list<array{ref: string, text: string, matched: list<string>}>, omitted_passages: int, omitted_documents: int}
     */
    private function documentedRules(array $contextPaths, array $terms): array
    {
        $root = realpath($this->rootPath);
        if ($root === false) {
            return ['searched' => [], 'missing' => $contextPaths, 'passages' => [], 'omitted_passages' => 0, 'omitted_documents' => 0];
        }
        $missing = [];
        $files = [];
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
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS));
            /** @var SplFileInfo $entry */
            foreach ($iterator as $entry) {
                if ($entry->isFile() && !$entry->isLink() && strtolower($entry->getExtension()) === 'md') {
                    $files[] = $entry->getPathname();
                }
            }
        }
        $files = array_values(array_unique($files));
        sort($files, SORT_STRING);
        $omittedDocuments = max(0, count($files) - self::MAX_DOCUMENTS);
        $files = array_slice($files, 0, self::MAX_DOCUMENTS);

        $candidates = [];
        $searched = [];
        foreach ($files as $file) {
            $relative = ltrim(substr($file, strlen($root)), '/');
            $searched[] = $relative;
            $size = filesize($file);
            if ($terms === [] || $size === false || $size > self::MAX_DOCUMENT_BYTES) {
                continue;
            }
            $lines = file($file, FILE_IGNORE_NEW_LINES);
            foreach ($lines === false ? [] : $lines as $index => $line) {
                $haystack = strtolower($line);
                $matched = array_values(array_filter($terms, static fn (string $term): bool => str_contains($haystack, $term)));
                if ($matched === [] || trim($line) === '') {
                    continue;
                }
                $text = trim($line);
                if (strlen($text) > self::MAX_PASSAGE_BYTES) {
                    $text = rtrim(mb_strcut($text, 0, self::MAX_PASSAGE_BYTES, 'UTF-8')) . '…';
                }
                $candidates[] = ['ref' => $relative . ':' . ($index + 1), 'text' => $text, 'matched' => $matched];
            }
        }
        // The passages naming most terms first, then in document order, so the cut is stable.
        $order = array_keys($candidates);
        usort($order, static fn (int $left, int $right): int => [count($candidates[$right]['matched']), $left] <=> [count($candidates[$left]['matched']), $right]);
        $passages = array_map(static fn (int $index): array => $candidates[$index], array_slice($order, 0, self::MAX_PASSAGES));

        return [
            'searched' => $searched,
            'missing' => $missing,
            'passages' => $passages,
            'omitted_passages' => max(0, count($candidates) - self::MAX_PASSAGES),
            'omitted_documents' => $omittedDocuments,
        ];
    }

    /**
     * The itp-context rule ids attached to the scope's PHP sources: syntax only, never resolved or autoloaded.
     *
     * @param list<string> $scope
     *
     * @return array<string, mixed>
     */
    private function sourceRuleHints(array $scope): array
    {
        $paths = array_values(array_filter($scope, static fn (string $path): bool => str_ends_with(strtolower($path), '.php')));
        if ($paths === []) {
            return ['owner' => 'itp-context', 'status' => 'abstained', 'authority' => 'none', 'reason' => 'no_php_scope'];
        }
        if (!class_exists(SourceRuleHintProjector::class)) {
            return ['owner' => 'itp-context', 'status' => 'abstained', 'authority' => 'none', 'reason' => 'itp_context_unavailable'];
        }

        return (new SourceRuleHintProjector($this->rootPath))->project($paths);
    }

    /**
     * @param array{searched: list<string>, missing: list<string>, passages: list<array{ref: string, text: string, matched: list<string>}>, omitted_passages: int, omitted_documents: int} $documents
     * @param array<string, mixed> $ruleHints
     *
     * @return list<array{code: string, message: string}>
     */
    private function gaps(TaskContract $contract, array $documents, array $ruleHints): array
    {
        $gaps = [];
        if ($contract->acceptanceCriteria === []) {
            $gaps[] = ['code' => 'no_acceptance_criteria', 'message' => 'The Contract states no acceptance criteria: what observable outcome makes this task done?'];
        }
        if ($contract->nonGoals === []) {
            $gaps[] = ['code' => 'no_non_goals', 'message' => 'The Contract states no non-goals: which nearby behavior must stay as it is?'];
        }
        if ($documents['searched'] === []) {
            $gaps[] = ['code' => 'no_rule_documents', 'message' => 'None of the interview context documents exists, so no written business rule was found for this work.'];
        } elseif ($documents['passages'] === []) {
            $gaps[] = ['code' => 'scope_not_documented', 'message' => 'No passage of the searched rule documents mentions the scope or the goal: its business rules may live only in people\'s heads.'];
        }
        if (($ruleHints['status'] ?? null) !== 'ready' && ($ruleHints['reason'] ?? null) === 'no_rules_in_inspected_files') {
            $gaps[] = ['code' => 'no_source_rules', 'message' => 'The scope\'s PHP sources carry no itp-context rule attribute.'];
        }

        return $gaps;
    }
}
