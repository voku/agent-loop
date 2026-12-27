<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use voku\AgentLoop\Presentation\MessageCatalog;

/**
 * The short form of `workflow report`: what a developer or an agent needs to pick a task up again. It reads only the
 * report array, so it cannot say more than the report, and it marks everything it cuts or leaves out.
 */
final readonly class WorkflowContextCard
{
    private const int GOAL_ROWS = 4;
    /** A finding is what a repair works on, so it is cut only when it is unusually long. */
    private const int FINDING_ROWS = 10;
    private const int SUMMARY_ROWS = 6;

    /** The findings and files that the card names; the report holds all. */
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
            $this->add($lines, sprintf($this->t('Contract: %s revision %d (%s)'), $contract['status'], $contract['revision'], $this->approval($contract['approval']))
                . '; ' . sprintf($this->t('acceptance criteria: %d, non-goals: %d'), count($contract['acceptance_criteria']), count($contract['non_goals'])));
        }

        $this->pipeline($lines, $report['pipeline']);

        $validation = array_column($report['validation'], 'status', 'command');
        if ($contract['status'] !== 'missing') {
            $this->add($lines, $validation === []
                ? $this->t('Validation: the Contract declares no command.')
                : sprintf($this->t('Contract checks at the finish: %d of %d passed, %d without a result'), count(array_keys($validation, 'passed', true)), count($validation), count(array_diff($validation, ['passed', 'failed']))));
            $this->add($lines, sprintf($this->t('Verification receipt: %s'), $report['verification']['status']));
        }
        foreach (array_keys($validation, 'failed', true) as $command) {
            $this->add($lines, '  - ' . $this->t('Failed') . ': ' . $command);
        }
        foreach (ContractValidationGuidance::externalCiEntries($report) as $entry) {
            $this->add($lines, '  - ' . $this->t(ContractValidationGuidance::EXTERNAL_CI_LABEL) . ': ' . $entry);
        }
        if ($report['accepted_risk']['recorded']) {
            $this->add($lines, sprintf($this->t('Accepted risk: %s'), sprintf($this->t('recorded at %s'), $report['accepted_risk']['path'])));
        }
        $this->add($lines, $this->t('Full report: ') . 'agent-loop workflow report ' . $task . ' --format json');

        return $lines;
    }

    /**
     * One line per review stage with its latest result, for the text report as well.
     *
     * @param list<array<string, mixed>> $stages
     * @return list<string>
     */
    public function reviewLines(array $stages): array
    {
        $lines = [];
        foreach ($stages as $stage) {
            $this->add($lines, '  - ' . ($stage['outcome'] === null
                ? sprintf($this->t('%s: no result recorded'), $stage['stage_id'])
                : $this->result($stage)));
        }

        return $lines;
    }

    /**
     * @param list<string> $lines
     * @param array<string, mixed> $pipeline RunPipelineReport::project()
     */
    private function pipeline(array &$lines, array $pipeline): void
    {
        if ($pipeline['status'] === 'none') {
            $this->add($lines, $this->t('Pipeline: no result recorded for this Contract revision'));

            return;
        }
        if ($pipeline['status'] === 'unreadable') {
            $this->add($lines, $this->unreadable());

            return;
        }

        $this->add($lines, match ($pipeline['status']) {
            'complete' => $this->t('Pipeline: complete'),
            'attention' => $this->t('Pipeline: waits for a human answer'),
            default => sprintf($this->t('Pipeline: at %s, attempt %d'), $pipeline['current_stage'], $pipeline['current_attempt']),
        } . '; ' . sprintf($this->t('build attempts: %d'), $pipeline['build_attempts']));
        if ($pipeline['attention'] !== null) {
            $this->add($lines, '  ' . $pipeline['attention'], self::SUMMARY_ROWS);
        }
        $this->add($lines, sprintf($this->t('Last accepted state: %s'), self::tree($pipeline['candidate_revision'])));
        if ($pipeline['files'] !== null) {
            $more = count($pipeline['files']) - self::FILES;
            $this->add($lines, sprintf($this->t('Files named for this state (%d): '), count($pipeline['files']))
                . implode(', ', array_slice($pipeline['files'], 0, self::FILES)) . ($more > 0 ? ', … (+' . $more . ')' : ''));
        }

        $checks = [];
        foreach ($pipeline['checks'] as $check) {
            $checks[$check['stage_id']] = $check;
        }
        foreach ($checks as $check) {
            $this->add($lines, '  - ' . $this->result($check));
            if ($check['summary'] !== null) {
                $this->add($lines, '    ' . $check['summary'], self::SUMMARY_ROWS);
            }
        }

        array_push($lines, ...$this->reviewLines($pipeline['review_stages']));
        $this->findings($lines, $pipeline['review_stages']);
    }

    /**
     * The findings of a review whose latest result is no pass, and a count of everything else. Whether a repair resolved
     * an earlier finding is the reviewers' verdict, so the card only says which later result the stage has.
     *
     * @param list<string> $lines
     * @param list<array<string, mixed>> $stages
     */
    private function findings(array &$lines, array $stages): void
    {
        $open = [];
        $earlier = 0;
        $remarks = 0;
        foreach ($stages as $stage) {
            $remarks += count($stage['observations']);
            $named = false;
            foreach ($stage['findings'] ?? [] as $entry) {
                if ($entry['outcome'] === 'pass') {
                    ++$remarks;
                } elseif ($entry['attempt'] === $stage['attempt']) {
                    $open[] = $entry['finding'];
                    $named = true;
                } else {
                    ++$earlier;
                }
            }
            // The summary of a review with typed findings repeats them.
            if (!$named && $stage['outcome'] !== null && $stage['outcome'] !== 'pass') {
                $this->add($lines, '    ' . sprintf($this->t('%s says: '), $stage['stage_id']) . $stage['summary'], self::SUMMARY_ROWS);
            }
        }

        if ($open !== []) {
            $this->add($lines, sprintf($this->t('Findings of the latest review (%d), written by the reviewer:'), count($open)));
            usort($open, static fn (array $a, array $b): int => ($a['severity'] !== 'FAIL') <=> ($b['severity'] !== 'FAIL'));
        }
        foreach (array_slice($open, 0, self::FINDINGS) as $finding) {
            $evidence = $finding['evidence'] === [] ? '' : ' (' . implode(', ', $finding['evidence']) . ')';
            $this->add($lines, '  - [' . $finding['id'] . '] ' . $finding['severity'] . $evidence . ' ' . $finding['message'], self::FINDING_ROWS);
        }
        if (count($open) > self::FINDINGS) {
            $this->add($lines, '  ' . sprintf($this->t('… (+%d more findings; the full report lists them)'), count($open) - self::FINDINGS));
        }
        $left = [];
        if ($earlier > 0) {
            $left[] = sprintf($this->t('findings of earlier reviews that did not pass: %d'), $earlier);
        }
        if ($remarks > 0) {
            $left[] = sprintf($this->t('non-blocking remarks: %d'), $remarks);
        }
        if ($left !== []) {
            $this->add($lines, $this->t('Only in the full report: ') . implode('; ', $left));
        }
    }

    /** Says that no result is shown, for the text report as well. */
    public function unreadable(): string
    {
        return $this->t('Pipeline: unavailable. Its history is damaged or belongs to another plan, so no result is shown.');
    }

    /** @param array<string, mixed> $result a check or review stage with an accepted result */
    private function result(array $result): string
    {
        return sprintf(
            $result['on_accepted_candidate'] ? $this->t('%s: %s, attempt %d') : $this->t('%s: %s, attempt %d, on an earlier state'),
            $result['stage_id'],
            $result['outcome'],
            $result['attempt'],
        );
    }

    /** @param array<string, mixed> $approval */
    private function approval(array $approval): string
    {
        return $approval['by'] === null
            ? $this->t('not approved')
            : sprintf($this->t('approved by %s'), $approval['by'])
                . (($approval['policy'] ?? null) === TaskContract::APPROVAL_POLICY_DELEGATED ? $this->t(' (delegated approval, not a human approval)') : '');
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
        ));
    }

    private function t(string $english): string
    {
        return $this->catalog->text($english);
    }
}
