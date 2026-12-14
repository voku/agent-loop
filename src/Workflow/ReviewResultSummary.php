<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use voku\AgentLoop\Execution\EffectiveReviewPolicy;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\Presentation\MessageCatalog;

/**
 * What the review of a governed Run recorded, for a developer who did not open the review page.
 *
 * The digest an acknowledgement binds is the blind-spot audit's. What the pipeline's reviewers wrote is typed Run
 * history (accepted stage results) that no close-out surface showed. This projects it per review stage, next to
 * validation and the changed files, and writes the short text block `finish` prints. Reviewer summaries and
 * observations are model-written: they stay data with their stage and attempt, are labelled as stage output, and
 * never become owner prose. Presentation only: the summary records nothing and grants nothing.
 *
 * @phpstan-type ReviewStage array{
 *     stage_id: string,
 *     attempt: int|null,
 *     outcome: string|null,
 *     on_accepted_candidate: bool,
 *     summary: string|null,
 *     observations: list<array{attempt: int, text: string}>
 * }
 * @phpstan-type Acknowledgement 'agent_work'|'human_decision_pending'|'recorded'|'not_recorded'
 * @phpstan-type ValidationCounts array{declared: int, run: int, passed: int, reused: int, failed: list<string>, not_run: list<string>}
 * @phpstan-type ChangedFiles array{available: bool, unavailable_reason: string|null, total: int, outside_contract_scope: list<string>}
 * @phpstan-type ReviewFacts array{
 *     acknowledgement: Acknowledgement,
 *     acknowledged_by: string|null,
 *     audit_status: string|null,
 *     review_stages: list<ReviewStage>,
 *     validation: ValidationCounts,
 *     changed_files: ChangedFiles
 * }
 * @phpstan-type ReviewSummary array{
 *     acknowledgement: Acknowledgement,
 *     acknowledged_by: string|null,
 *     audit_status: string|null,
 *     review_stages: list<ReviewStage>,
 *     validation: ValidationCounts,
 *     changed_files: ChangedFiles,
 *     language: string,
 *     width: int,
 *     lines: list<string>
 * }
 */
final readonly class ReviewResultSummary
{
    /** Rows are wrapped here, counted in characters, so a host relays them without wrapping them again. */
    public const int WIDTH = 92;

    private const int SUMMARY_ROWS = 4;
    private const int OBSERVATION_ROWS = 2;

    private MessageCatalog $catalog;

    /** @param MessageCatalog|null $catalog the language of the text block; null for the developer's resolved language */
    public function __construct(private string $rootPath, ?MessageCatalog $catalog = null)
    {
        $this->catalog = $catalog ?? WorkflowPresentationLanguage::resolve($rootPath)->catalog();
    }

    /**
     * The summary `finish` shows while the acknowledgement is pending and when it closes the Run.
     *
     * @param bool $humanDecisionPending the front door routed `decision_required`, so nothing here may read as
     *        "no decision needed"
     * @return ReviewSummary
     *
     * @throws RuntimeException when there is no Contract. An unreadable Run history or report throws as its store
     *         does; the caller reports either instead of showing an empty reviewer list.
     */
    public function forFinish(string $taskId, bool $humanDecisionPending): array
    {
        $contract = (new TaskContractStore($this->rootPath))->find($taskId);
        if ($contract === null) {
            throw new RuntimeException('Cannot summarize a review without a durable Contract.');
        }
        $diff = (new HumanReviewDiffCollector($this->rootPath))->collect($contract);
        $summary = $this->project(
            (new WorkflowReportCommand($this->rootPath))->buildReport($taskId, $diff->changedFiles),
            $diff,
            $this->reviewStages($taskId),
            $humanDecisionPending,
        );

        return $summary + [
            'language' => $this->catalog->language,
            'width' => self::WIDTH,
            'lines' => $this->lines($taskId, $summary),
        ];
    }

    /**
     * Every review stage of the task's execution plan with its latest accepted result, in plan order.
     *
     * A stage without a result keeps `outcome` null. Observations are those of every passing result of the stage,
     * each with its attempt: a later review runs in a fresh context, so its silence does not clear an earlier one
     * (ExecutionState::reviewObservations()), and the Learning step still asks about it.
     *
     * @return list<ReviewStage>
     */
    public function reviewStages(string $taskId): array
    {
        $plan = (new ExecutionPlanStore($this->rootPath))->find($taskId);
        $state = (new ExecutionStateStore($this->rootPath))->find($taskId);
        if ($plan === null || $state === null || $state->executionPlanDigest !== $plan->digest()) {
            return [];
        }

        $latest = [];
        $observations = [];
        foreach ($state->history as $accepted) {
            $result = $accepted->result;
            $latest[$result->stageId] = $result;
            if ($result->outcome === StageOutcome::PASS) {
                foreach ($result->observations as $observation) {
                    $observations[$result->stageId][] = ['attempt' => $result->attempt, 'text' => $observation];
                }
            }
        }

        $stages = [];
        foreach (EffectiveReviewPolicy::reviewStages($plan->roles, $plan->stages) as $stageId) {
            $result = $latest[$stageId] ?? null;
            $stages[] = [
                'stage_id' => $stageId,
                'attempt' => $result?->attempt,
                'outcome' => $result?->outcome->value,
                'on_accepted_candidate' => $result !== null && $result->candidateRevision === $state->candidateRevision,
                'summary' => $result?->summary,
                'observations' => $observations[$stageId] ?? [],
            ];
        }

        return $stages;
    }

    /**
     * @param array<string, mixed> $report WorkflowReportCommand::buildReport()
     * @param list<ReviewStage> $stages
     * @return ReviewFacts
     */
    public function project(array $report, HumanReviewDiff $diff, array $stages, bool $humanDecisionPending): array
    {
        $review = is_array($report['review'] ?? null) ? $report['review'] : [];
        $acknowledgedBy = is_string($review['acknowledged_by'] ?? null) ? $review['acknowledged_by'] : null;
        $outside = is_array($report['scope'] ?? null) ? $report['scope']['outside_approved_scope'] ?? null : null;

        $validation = ['declared' => 0, 'run' => 0, 'passed' => 0, 'reused' => 0, 'failed' => [], 'not_run' => []];
        foreach (is_array($report['validation'] ?? null) ? $report['validation'] : [] as $row) {
            if (!is_array($row) || !is_string($row['command'] ?? null)) {
                continue;
            }
            ++$validation['declared'];
            $status = $row['status'] ?? null;
            if ($status === 'passed') {
                ++$validation['passed'];
                $validation['reused'] += ($row['reused'] ?? false) === true ? 1 : 0;
            } elseif ($status === 'failed') {
                $validation['failed'][] = $row['command'];
            } else {
                // No result for this Contract revision (missing or stale): a planned command, never a pass.
                $validation['not_run'][] = $row['command'];
            }
        }
        $validation['run'] = $validation['passed'] + count($validation['failed']);

        return [
            'acknowledgement' => match (true) {
                $acknowledgedBy !== null => 'recorded',
                ($review['status'] ?? null) !== 'unacknowledged' => 'not_recorded',
                $humanDecisionPending => 'human_decision_pending',
                default => 'agent_work',
            },
            'acknowledged_by' => $acknowledgedBy,
            'audit_status' => is_string($review['report_status'] ?? null) ? $review['report_status'] : null,
            'review_stages' => $stages,
            'validation' => $validation,
            'changed_files' => [
                'available' => $diff->available,
                'unavailable_reason' => $diff->unavailableReason,
                'total' => count($diff->changedFiles),
                'outside_contract_scope' => is_array($outside) ? array_values(array_filter($outside, is_string(...))) : [],
            ],
        ];
    }

    /**
     * The text block: whose step the acknowledgement is, each reviewer's result, validation, the changed files and
     * what the acknowledged digest covers. Stage text is cut after a few rows, marked where it stops; the summary
     * data and the review page keep it whole.
     *
     * @param ReviewFacts $summary
     * @return list<string>
     */
    public function lines(string $taskId, array $summary): array
    {
        $taskId = self::clean($taskId);
        $lines = [];
        $this->text($lines, match ($summary['acknowledgement']) {
            'agent_work' => sprintf($this->t('Review of %s: the acknowledgement is agent work. No decision needed.'), $taskId),
            'human_decision_pending' => sprintf($this->t('Review of %s: not acknowledged yet; an open human decision comes first.'), $taskId),
            'recorded' => sprintf($this->t('Review of %s: acknowledged by %s.'), $taskId, self::clean($summary['acknowledged_by'] ?? '')),
            'not_recorded' => sprintf($this->t('Review of %s: no acknowledgement is recorded for the current report.'), $taskId),
        });

        if ($summary['review_stages'] === []) {
            $this->text($lines, $this->t('Reviewer results: none in the execution history of this Run.'));
        }
        foreach ($summary['review_stages'] as $stage) {
            if ($stage['outcome'] === null) {
                $this->text($lines, sprintf($this->t('%s: no result recorded'), self::clean($stage['stage_id'])));

                continue;
            }
            $this->text($lines, sprintf(
                $stage['on_accepted_candidate']
                    ? $this->t('%s: %s, attempt %d. Stage output, not verified by agent-loop:')
                    : $this->t('%s: %s, attempt %d, on an earlier candidate. Stage output, not verified by agent-loop:'),
                self::clean($stage['stage_id']),
                $stage['outcome'],
                $stage['attempt'] ?? 0,
            ));
            if (($stage['summary'] ?? '') !== '') {
                $this->text($lines, '  ' . $this->t('Summary: ') . self::clean($stage['summary']), self::SUMMARY_ROWS);
            }
            foreach ($stage['observations'] as $observation) {
                // An observation of an earlier attempt is about an earlier candidate; the latest review did not see it.
                $earlier = $observation['attempt'] === $stage['attempt'] ? '' : sprintf($this->t('(attempt %d)'), $observation['attempt']) . ' ';
                $this->text($lines, '  - ' . $earlier . self::clean($observation['text']), self::OBSERVATION_ROWS);
            }
        }

        $validation = $summary['validation'];
        $this->text($lines, $validation['declared'] === 0
            ? $this->t('Validation: the Contract declares no command.')
            : sprintf($this->t('Validation: %d of %d commands that ran passed'), $validation['passed'], $validation['run'])
                . ($validation['reused'] === 0 ? '' : sprintf($this->t(' (%d reused, not executed again)'), $validation['reused'])));
        self::entry($lines, $this->t('Failed'), $validation['failed']);
        self::entry($lines, $this->t('Not run'), $validation['not_run']);

        $files = $summary['changed_files'];
        $outside = $files['available'] ? $files['outside_contract_scope'] : [];
        $this->text($lines, match (true) {
            // The collector's English reason, translated where the catalog has it.
            !$files['available'] => sprintf($this->t('Changed files: unavailable (%s)'), $this->catalog->text($files['unavailable_reason'] ?? 'Git diff unavailable.')),
            $outside === [] => sprintf($this->t('Changed files: %d, all inside the Contract scope'), $files['total']),
            default => sprintf($this->t('Changed files: %d'), $files['total']),
        });
        self::entry($lines, $this->t('Outside the Contract scope'), $outside);

        $this->text($lines, sprintf($this->t('Blind-spot audit: %s'), $summary['audit_status'] ?? $this->t('unavailable')));
        $this->text($lines, $this->t('The acknowledged digest covers the blind-spot audit only, not the reviewer results.'));
        $lines[] = $this->t('Full report: ') . 'agent-loop workflow review ' . $taskId;

        return $lines;
    }

    /**
     * `Label: value` for one entry, `Label (N):` and one indented entry per line for more, nothing for none.
     * The entries are commands and paths: never wrapped.
     *
     * @param list<string> $lines
     * @param list<string> $entries
     */
    private static function entry(array &$lines, string $label, array $entries): void
    {
        if (count($entries) > 1) {
            $lines[] = sprintf('%s (%d):', $label, count($entries));
        }
        foreach ($entries as $entry) {
            $lines[] = count($entries) > 1 ? '  ' . self::clean($entry) : $label . ': ' . self::clean($entry);
        }
    }

    /**
     * Adds one line as rows of at most WIDTH characters, broken at spaces only; the rows after the first are
     * indented two more spaces than the line.
     *
     * @param list<string> $lines
     * @param int|null $limit the most rows model-written text may take. A cut drops whole words until the marker,
     *        which names the number of characters left out, fits on the last row.
     */
    private function text(array &$lines, string $line, ?int $limit = null): void
    {
        $text = ltrim($line, ' ');
        $indent = substr($line, 0, strlen($line) - strlen($text));
        $rows = [];
        $row = $indent;
        foreach (explode(' ', $text) as $word) {
            if (trim($row) !== '' && mb_strlen($row . ' ' . $word) > self::WIDTH) {
                $rows[] = $row;
                $row = $indent . '  ' . $word;

                continue;
            }
            $row .= (trim($row) === '' ? '' : ' ') . $word;
        }
        $rows[] = $row;

        if ($limit !== null && count($rows) > $limit) {
            $length = static fn (array $rows): int => mb_strlen(implode(' ', array_map(ltrim(...), $rows)));
            $more = fn (array $kept): string => ' ' . sprintf($this->t('… (+%d characters)'), $length($rows) - $length($kept));
            $kept = array_slice($rows, 0, $limit);
            $last = $limit - 1;
            while (mb_strlen($kept[$last] . $more($kept)) > self::WIDTH && str_contains(ltrim($kept[$last]), ' ')) {
                $kept[$last] = implode(' ', array_slice(explode(' ', $kept[$last]), 0, -1));
            }
            $kept[$last] .= $more($kept);
            $rows = $kept;
        }

        array_push($lines, ...$rows);
    }

    /** Text as one line: runs of whitespace become one space, control characters are escaped. */
    private static function clean(string $value): string
    {
        $value = mb_scrub($value, 'UTF-8');

        return InitConfigLoader::oneLine(trim(preg_replace('/\s+/u', ' ', $value) ?? $value));
    }

    private function t(string $english): string
    {
        return $this->catalog->text($english);
    }
}
