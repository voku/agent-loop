<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use voku\AgentLoop\Presentation\MessageCatalog;

/**
 * The short form of `workflow report`: what a developer or an agent needs to pick a task up again. It reads only the
 * report array, so it cannot say more than the report. Only its own rows start in the first column or as `  - `; text
 * that a person or an agent wrote is indented further, so it cannot pose as a result.
 *
 * @phpstan-import-type PipelineReport from RunPipelineReport
 * @phpstan-import-type PipelineResult from RunPipelineReport
 */
final readonly class WorkflowContextCard
{
    private const string HANG = '    ';
    private const int GOAL_ROWS = 4;

    /** A finding is what a repair works on, so it is cut only when it is unusually long. */
    private const int FINDING_ROWS = 10;
    private const int SUMMARY_ROWS = 6;

    /** The findings per result and the files that the card names; the report holds all. */
    private const int FINDINGS = 8;
    private const int FILES = 6;

    public function __construct(private MessageCatalog $catalog)
    {
    }

    /**
     * @param array<string, mixed> $report WorkflowReportCommand::buildReport()
     * @return list<string>
     */
    public function lines(array $report): array
    {
        $task = WorkflowTextRows::clean($report['task_id']);
        $contract = $report['contract'];
        $lines = [];
        $this->add($lines, sprintf($this->t('Context card: %s'), $task));
        if ($contract['status'] === 'missing') {
            $this->add($lines, sprintf($this->t('Contract: %s'), $this->t('missing')));
        } else {
            $this->add($lines, $this->t('Goal: ') . $contract['goal'], self::GOAL_ROWS);
            $this->add($lines, sprintf($this->t('Contract: %s revision %d (%s)'), $contract['status'], $contract['revision'], $this->approval($contract['approval'])));
            $this->add($lines, sprintf($this->t('Acceptance criteria: %d, non-goals: %d'), count($contract['acceptance_criteria']), count($contract['non_goals'])));
        }

        $this->pipeline($lines, $report['pipeline']);
        if ($contract['status'] !== 'missing') {
            $this->validation($lines, $report);
        }
        if ($report['accepted_risk']['recorded']) {
            $this->add($lines, sprintf($this->t('Accepted risk: %s'), sprintf($this->t('recorded at %s'), $report['accepted_risk']['path'])));
        }
        $this->add($lines, $this->t('Full report: ') . 'agent-loop workflow report ' . $task . ' --format json');

        return $lines;
    }

    /**
     * Who approved the Contract, for the text report as well.
     *
     * @param array<string, mixed> $approval
     */
    public function approval(array $approval): string
    {
        if ($approval['by'] === null) {
            return $this->t('not approved');
        }

        return sprintf($this->t('approved by %s'), $approval['by'])
            . (($approval['policy'] ?? null) === TaskContract::APPROVAL_POLICY_DELEGATED ? $this->t(' (delegated approval, not a human approval)') : '')
            . (is_int($approval['approval_carried_from_revision'] ?? null)
                ? ', ' . TaskContract::carriedApprovalLabel($approval['approval_carried_from_revision'], $approval['approval_carry_kind'] ?? null)
                : '');
    }

    /**
     * The latest result of every review stage, for the text report as well.
     *
     * @param PipelineReport $pipeline
     * @return list<string>
     */
    public function reviewLines(array $pipeline): array
    {
        $lines = [];
        foreach ($pipeline['stages'] as $stage) {
            if ($stage['kind'] === 'review') {
                $results = self::resultsOf($pipeline, $stage['stage_id']);
                $this->add($lines, '  - ' . ($results === [] ? $this->noResult($stage['stage_id']) : $this->result($results[count($results) - 1])));
            }
        }

        return $lines;
    }

    /** Says that no result is shown, for the text report as well. */
    public function unreadable(): string
    {
        return $this->t('Pipeline: unavailable. Its history is damaged or belongs to another plan, so no result is shown.');
    }

    /**
     * @param list<string> $lines
     * @param PipelineReport $pipeline
     */
    private function pipeline(array &$lines, array $pipeline): void
    {
        $this->add($lines, match ($pipeline['status']) {
            'none' => $this->t('Pipeline: no result recorded for this Contract revision'),
            'unreadable' => $this->unreadable(),
            'retired' => sprintf($this->t('Pipeline: ended without completion, the task was retired (%s). No next step.'), $pipeline['retired_as'] ?? ''),
            'complete' => $this->t('Pipeline: complete'),
            'attention' => sprintf($this->t('Pipeline: waits for a human answer at %s, attempt %d'), $pipeline['current_stage'] ?? '', $pipeline['current_attempt'] ?? 0),
            'in_progress' => sprintf($this->t('Pipeline: at %s, attempt %d'), $pipeline['current_stage'] ?? '', $pipeline['current_attempt'] ?? 0),
        });
        if ($pipeline['attention'] !== null) {
            $this->add($lines, $this->t('What it waits for:'));
            $this->add($lines, '    ' . $pipeline['attention'], self::SUMMARY_ROWS);
        }
        if ($pipeline['accepted_state'] !== null) {
            $this->add($lines, sprintf($this->t('Last accepted state: %s'), self::tree($pipeline['accepted_state'])));
        }
        $this->paths($lines, $this->t('Files named for this state (%d): '), $pipeline['files']);
        $this->paths($lines, $this->t('Changed files that a reviewer left out (%d): '), $pipeline['excluded_files']);

        $this->results($lines, $pipeline);
    }

    /**
     * Per stage its latest result, and the last verdict of a review that asked for changes and gave no verdict since.
     *
     * @param list<string> $lines
     * @param PipelineReport $pipeline
     */
    private function results(array &$lines, array $pipeline): void
    {
        $earlier = 0;
        $remarks = 0;
        $quoted = $pipeline['attention'] !== null;
        foreach ($pipeline['stages'] as $stage) {
            $results = self::resultsOf($pipeline, $stage['stage_id']);
            if ($results === []) {
                if ($stage['kind'] === 'review') {
                    $this->add($lines, '  - ' . $this->noResult($stage['stage_id']));
                }

                continue;
            }

            $latest = array_key_last($results);
            $verdict = $latest;
            while ($verdict > 0 && !in_array($results[$verdict]['outcome'], ['pass', 'changes_required'], true)) {
                --$verdict;
            }
            foreach ($results as $index => $result) {
                $passed = self::passed($result);
                $remarks += count($result['observations']) + ($passed ? count($result['findings']) : 0);
                if ($index === $latest || ($index === $verdict && $result['outcome'] === 'changes_required')) {
                    // A completed step says nothing that the current stage does not.
                    if (!$passed || in_array($stage['kind'], ['check', 'review'], true)) {
                        $this->add($lines, '  - ' . $this->result($result) . ($index === $latest ? '' : $this->t(', no verdict since')));
                        $this->reasons($lines, $result, $passed, $pipeline['attention'] ?? '');
                        $quoted = $quoted || !$passed;
                    }
                } elseif (!$passed) {
                    ++$earlier;
                }
            }
        }

        if ($quoted) {
            $this->add($lines, $this->t('Text below a result or a question is stage output, not verified by agent-loop.'));
        }
        $left = [];
        if ($earlier > 0) {
            $left[] = sprintf($this->t('earlier results that did not pass: %d'), $earlier);
        }
        if ($remarks > 0) {
            $left[] = sprintf($this->t('non-blocking remarks: %d'), $remarks);
        }
        if ($left !== []) {
            $this->add($lines, $this->t('Only in the full report: ') . implode('; ', $left));
        }
    }

    /**
     * Why a result did not pass, in the words of the stage. Its summary is left out only when a blocking finding says
     * what is wrong, or when the open question already quotes it.
     *
     * @param list<string> $lines
     * @param PipelineResult $result
     */
    private function reasons(array &$lines, array $result, bool $passed, string $question): void
    {
        if ($passed) {
            return;
        }
        $findings = $result['findings'];
        usort($findings, static fn (array $a, array $b): int => ($a['severity'] !== 'FAIL') <=> ($b['severity'] !== 'FAIL'));
        if (($findings[0]['severity'] ?? null) !== 'FAIL' && !str_contains($question, trim($result['summary']))) {
            $this->add($lines, '    ' . $result['summary'], self::SUMMARY_ROWS);
        }
        foreach (array_slice($findings, 0, self::FINDINGS) as $finding) {
            $evidence = $finding['evidence'] === [] ? '' : ' (' . implode(', ', $finding['evidence']) . ')';
            $this->add($lines, '    [' . $finding['id'] . '] ' . $finding['severity'] . $evidence . ' ' . $finding['message'], self::FINDING_ROWS);
        }
        if (count($findings) > self::FINDINGS) {
            $this->add($lines, '    ' . sprintf($this->t('… (+%d more findings; the full report lists them)'), count($findings) - self::FINDINGS));
        }
    }

    /**
     * @param list<string> $lines
     * @param array<string, mixed> $report
     */
    private function validation(array &$lines, array $report): void
    {
        $validation = array_column($report['validation'], 'status', 'command');
        $this->add($lines, $validation === []
            ? $this->t('Validation: the Contract declares no command.')
            : sprintf(
                $this->t('Contract checks, last run for this revision: %d of %d passed, %d without a result'),
                count(array_keys($validation, 'passed', true)),
                count($validation),
                count(array_diff($validation, ['passed', 'failed'])),
            ));
        foreach (array_keys($validation, 'failed', true) as $command) {
            $this->add($lines, '  - ' . $this->t('Failed') . ': ' . $command);
        }
        foreach (ContractValidationGuidance::externalCiEntries($report) as $entry) {
            $this->add($lines, '  - ' . $this->t(ContractValidationGuidance::EXTERNAL_CI_LABEL) . ': ' . $entry);
        }
        if ($report['remote_verification'] === null) {
            $this->add($lines, sprintf($this->t('Verify evidence unavailable (%s).'), $report['remote_verification_error']));
        }
        $this->add($lines, sprintf($this->t('Verification receipt: %s'), $report['verification']['status']));
    }

    /**
     * @param list<string> $lines
     * @param list<string> $paths
     */
    private function paths(array &$lines, string $label, array $paths): void
    {
        if ($paths !== []) {
            $more = count($paths) - self::FILES;
            $this->add($lines, sprintf($label, count($paths)) . implode(', ', array_slice($paths, 0, self::FILES)) . ($more > 0 ? ', … (+' . $more . ')' : ''));
        }
    }

    /**
     * @param PipelineReport $pipeline
     * @return list<PipelineResult>
     */
    private static function resultsOf(array $pipeline, string $stageId): array
    {
        return array_values(array_filter($pipeline['results'], static fn (array $result): bool => $result['stage_id'] === $stageId));
    }

    /** @param PipelineResult $result */
    private static function passed(array $result): bool
    {
        return in_array($result['outcome'], ['pass', 'completed'], true);
    }

    /** @param PipelineResult $result */
    private function result(array $result): string
    {
        return sprintf(
            $result['on_accepted_state'] ? $this->t('%s: %s, attempt %d') : $this->t('%s: %s, attempt %d, on an earlier state'),
            $result['stage_id'],
            $result['outcome'],
            $result['attempt'],
        );
    }

    private function noResult(string $stageId): string
    {
        return sprintf($this->t('%s: no result recorded'), $stageId);
    }

    /** The short tree of `git-tree-v1:<base>:<tree>`; another identity stays as it is. */
    private static function tree(string $candidate): string
    {
        return preg_match('/^git-tree-v1:[a-f0-9]+:([a-f0-9]{12})/', $candidate, $match) === 1 ? $match[1] : $candidate;
    }

    /**
     * @param list<string> $lines
     */
    private function add(array &$lines, string $line, ?int $limit = null): void
    {
        $indent = substr($line, 0, strspn($line, ' '));
        array_push($lines, ...WorkflowTextRows::wrap(
            $indent . WorkflowTextRows::clean($line),
            $limit !== null,
            $limit,
            fn (int $hidden): string => ' ' . sprintf($this->t('… (+%d characters)'), $hidden),
            hang: self::HANG,
        ));
    }

    private function t(string $english): string
    {
        return $this->catalog->text($english);
    }
}
