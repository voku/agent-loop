<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use voku\AgentLoop\Presentation\HtmlPage;
use voku\AgentLoop\Presentation\MessageCatalog;

/** Offline, informational projection. Never render executable decision actions in a historical report. */
final readonly class WorkflowReportHtmlRenderer
{
    private function __construct(private MessageCatalog $catalog)
    {
    }

    /**
     * @param array<string, mixed> $report
     * @param list<array<string, mixed>>|null $history Null when optional historical evidence cannot be read.
     * @param MessageCatalog|null $catalog the page's language; null for English
     */
    public static function render(array $report, ?array $history, ?MessageCatalog $catalog = null): string
    {
        return (new self($catalog ?? MessageCatalog::forLanguage(MessageCatalog::SOURCE_LANGUAGE)))->page($report, $history);
    }

    /**
     * @param array<string, mixed> $report
     * @param list<array<string, mixed>>|null $history
     */
    private function page(array $report, ?array $history): string
    {
        $title = sprintf($this->t('Run report · %s'), $report['task_id']);
        $contract = $report['contract'];
        $card = new WorkflowContextCard($this->catalog);
        $acknowledgedBy = $report['review']['acknowledged_by'];
        $html = '<header class="page-head"><p class="eyebrow">' . self::e($this->t('agent-loop · historical evidence')) . '</p><h1>' . self::e($title)
            . '</h1><p>' . self::e($contract['goal'] ?? $this->t('No recorded goal')) . '</p></header>'
            . $this->state($report)
            . '<section class="section section--authority"><h2>' . self::e($this->t('Contract and Run')) . '</h2>'
            . self::table([$this->t('Record'), $this->t('Value')], [
                [$this->t('Contract revision'), $contract['revision']],
                [$this->t('Contract status'), $contract['status']],
                [$this->t('Approval'), $card->approval($contract['approval'])],
                [$this->t('Run'), $report['run_id']],
                [$this->t('Review status'), !$report['review']['exists'] ? 'missing' : ($report['review']['invalid'] ? 'invalid' : $report['review']['status'] . $card->reviewNote($report))],
                [$this->t('Review acknowledged by'), $acknowledgedBy === null
                    ? $this->t('nobody')
                    : $acknowledgedBy . ($acknowledgedBy === ReviewAcknowledgement::FAST_PATH_ACTOR ? $this->t(' (automatic, no person)') : '')],
                [$this->t('Accepted risk record'), $report['accepted_risk']['recorded'] ? $this->t('present') : $this->t('missing')],
                [$this->t('Recall'), $report['recall']['status']],
                [$this->t('Review revision'), $report['review']['contract_revision']],
                [$this->t('Verification receipt'), $report['verification']['status'] . $card->receiptNote($report)],
                [$this->t('Receipt revision'), $report['verification']['contract_revision']],
                [$this->t('Receipt Run'), $report['verification']['run_id']],
                [$this->t('Learning status'), $report['learning']['status']],
                [$this->t('Learning decision'), $report['learning']['decision']],
                [$this->t('Learning Run'), $report['learning']['run_id']],
            ])
            . '<p>' . self::e($this->t('Compare Run and revision identifiers before relying on past results. This snapshot grants no approval.')) . '</p>'
            . self::details($this->t('Scope and acceptance'), array_intersect_key($contract, array_flip(['scope', 'non_goals', 'acceptance_criteria', 'behavior_anchors'])))
            . self::details($this->t('Scope comparison for supplied files'), $report['scope']) . '</section>';

        $checks = [];
        foreach ($report['validation'] as $entry) {
            $checks[] = [$entry['command'], $entry['status'], $entry['source'], $entry['reused'] ? $this->t('yes') : $this->t('no'),
                $entry['duration_ms'] === null ? null : $entry['duration_ms'] . ' ms', $entry['note'] ?? null];
        }
        $html .= '<section class="section"><h2>' . self::e($this->t('Validation')) . '</h2>'
            . ($checks === [] ? '<p>' . self::e($this->t('No validation obligations recorded.')) . '</p>' : self::table([$this->t('Command'), $this->t('Status'), $this->t('Source'), $this->t('Reused'), $this->t('Duration'), $this->t('Note')], $checks))
            . implode('', array_map(fn (string $entry): string => '<p>' . self::e($this->t(ContractValidationGuidance::EXTERNAL_CI_LABEL) . ': ' . $entry) . '</p>', ContractValidationGuidance::externalCiEntries($report)))
            . '<p>' . self::e($this->t('Latest evidence per command. Durations may belong to earlier executions. Total runtime, token usage and cost are unknown.')) . '</p></section>'
            . $this->remoteEvidence(array_key_exists('remote_verification', $report) ? $report['remote_verification'] : [])
            . $this->history($history)
            . '<footer class="page-foot">' . self::e($this->t('Local snapshot · May contain private project data. Review before sharing.')) . '</footer>';

        return HtmlPage::fromPackageResources()->render($title, $this->catalog->language, $html);
    }

    /**
     * Where the Run stands, in the words of the card. Its goal, Contract and checks are left out: the page has them.
     *
     * @param array<string, mixed> $report
     */
    private function state(array $report): string
    {
        $rows = new WorkflowCardRows($this->catalog);
        (new RunPipelineLines($report['pipeline']))->card($rows);
        $html = '';
        $open = '';
        foreach ($rows->entries() as $entry) {
            $isResult = $entry['indent'] === 2;
            // What a stage wrote stands below its result, or below the row that names what the Run waits for.
            if ($entry['indent'] > 2) {
                $html .= '<p>' . self::e($entry['text']) . '</p>';

                continue;
            }
            $html .= $open === '' ? '' : ($isResult ? '</li>' : '</li></ul>');
            $html .= $isResult ? ($open === '' ? '<ul class="facts-list">' : '') . '<li><strong>' . self::e(substr($entry['text'], 2)) . '</strong>' : '<p>' . self::e($entry['text']) . '</p>';
            $open = $isResult ? '</li></ul>' : '';
        }

        return '<section class="section section--state"><h2>' . self::e($this->t('Where the Run stands')) . '</h2>' . $html . $open
            . '<p>' . self::e($this->t('Full report: ')) . '<code>' . self::e(WorkflowContextCard::fullReport($report)) . '</code></p></section>';
    }

    /** @param list<array<string, string>>|null $records */
    private function remoteEvidence(?array $records): string
    {
        if ($records === null) {
            return '<p>' . self::e($this->t('Verify evidence unavailable or inconsistent.')) . '</p>';
        }
        $html = '';
        foreach ($records as $record) {
            $rows = [];
            foreach ($record as $key => $value) {
                if ($key !== 'url') {
                    $rows[] = [ucfirst(str_replace('_', ' ', $key)), $value];
                }
            }
            $html .= '<section class="section"><h2>' . self::e(sprintf($this->t('GitHub Actions · %s'), $record['command'])) . '</h2>'
                . '<p><a rel="noreferrer" href="' . self::e($record['url']) . '">' . self::e($this->t('Accepted verify attempt')) . '</a></p><details><summary>' . self::e($this->t('Coverage and evidence')) . '</summary>'
                . self::table([$this->t('Evidence'), $this->t('Recorded value')], $rows) . '</details></section>';
        }

        return $html;
    }

    /** @param list<array<string, mixed>>|null $history */
    private function history(?array $history): string
    {
        if ($history === null || $history === []) {
            return '<section class="section"><h2>' . self::e($this->t('Decision history')) . '</h2><p>' . self::e($this->t('History unavailable.')) . '</p></section>';
        }
        $counts = ProcessReviewCommand::summarize($history);
        $html = '<section class="section"><h2>' . self::e($this->t('Process observations')) . '</h2>'
            . self::table([$this->t('Observation'), $this->t('Count')], [
                [$this->t('Contract revisions'), $counts['contract_revisions']],
                [$this->t('Recorded decisions'), $counts['recorded_contract_decisions']],
                [$this->t('Linked explanations'), $counts['decisions_with_available_explanation']],
                [$this->t('Revisions adding scope'), $counts['revisions_adding_scope_entries']],
                [$this->t('Current Run · changes requested'), $counts['current_run_changes_required']],
                [$this->t('Current Run · repeated validation on the same candidate'), $counts['current_run_same_stage_candidate_validation_repeats']],
            ])
            . '<p>' . self::e($this->t('A repeat may be necessary. An explanation link cannot establish reading or agreement.')) . '</p></section>'
            . '<section class="section"><h2>' . self::e($this->t('Decision history')) . '</h2><ol class="facts-list">';
        foreach ($history as $row) {
            $automatic = $row['outcome'] === 'approved' && $row['actor'] === TaskContract::FAST_PATH_APPROVER ? $this->t(' (quick, no human approval)') : '';
            $html .= '<li><h3>r' . self::e($row['revision']) . ' · ' . self::e($row['outcome'] . $automatic) . '</h3><p>' . self::e($row['goal']) . '</p>'
                . '<p>' . self::e(sprintf($this->t('Explanation · %s'), $row['association'])) . '</p>'
                . self::details($this->t('Decision record'), array_intersect_key($row, array_flip(['actor', 'at', 'reason', 'recorded_by', 'carried_from', 'base_commit', 'explanation_digest'])));
            if (is_array($row['delta'])) {
                $changes = [];
                foreach ($row['delta'] as $field => $delta) {
                    $changes[] = [$field, implode(', ', $delta['added']), implode(', ', $delta['removed'])];
                }
                if ($changes !== []) {
                    $html .= self::table([$this->t('Changed field'), $this->t('Added'), $this->t('Removed')], $changes)
                        . self::details($this->t('Full revision changes including order'), $row['delta']);
                }
            } elseif ($row['revision'] > 1) {
                $html .= '<p>' . self::e($this->t('Previous revision unavailable for comparison.')) . '</p>';
            }
            if ($row['explanation'] !== null) {
                $html .= self::details($this->t('Decision basis'), $row['explanation']);
            }
            if (is_array($row['execution'])) {
                $stages = [];
                foreach ($row['execution']['stages'] ?? [] as $stage) {
                    $stages[] = [$stage['stage'], $stage['outcome'], $stage['accepted_at']];
                }
                if ($stages !== []) {
                    $html .= self::table([$this->t('Stage'), $this->t('Outcome'), $this->t('Accepted at')], $stages);
                }
                $html .= self::details($this->t('Execution evidence'), $row['execution']);
            }
            $html .= '</li>';
        }

        return $html . '</ol></section>';
    }

    /**
     * @param list<string> $headings
     * @param list<list<string|int|null>> $rows
     */
    private static function table(array $headings, array $rows): string
    {
        $html = '<div class="table-wrap"><table><thead><tr>';
        foreach ($headings as $heading) {
            $html .= '<th scope="col">' . self::e($heading) . '</th>';
        }
        $html .= '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $html .= '<tr>';
            foreach ($row as $value) {
                $html .= '<td>' . self::e($value) . '</td>';
            }
            $html .= '</tr>';
        }

        return $html . '</tbody></table></div>';
    }

    /** @param array<string, mixed> $data */
    private static function details(string $title, array $data): string
    {
        return '<details><summary>' . self::e($title) . '</summary><pre>'
            . self::e(json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))
            . '</pre></details>';
    }

    private function t(string $english): string
    {
        return $this->catalog->text($english);
    }

    private static function e(string|int|null $value): string
    {
        return HtmlPage::escape((string) ($value ?? 'unknown'));
    }
}
