<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use voku\AgentLoop\Execution\EffectiveReviewPolicy;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\StageOutcome;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunPolicyEvaluation;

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
 *     observations: list<array{attempt: int, text: string}>,
 *     findings?: list<array{attempt: int, outcome: string, finding: array{id: string, severity: string, message: string, evidence: list<string>}}>
 * }
 * @phpstan-type Acknowledgement 'agent_work'|'human_decision_pending'|'next_step_first'|'recorded'|'not_recorded'
 * @phpstan-type ValidationCounts array{declared: int, run: int, passed: int, reused: int, failed: list<string>, not_run: list<string>}
 * @phpstan-type ChangedFiles array{available: bool, unavailable_reason: string|null, total: int, outside_contract_scope: list<string>, already_changed_before_task?: list<string>}
 * @phpstan-type ReviewFacts array{
 *     acknowledgement: Acknowledgement,
 *     acknowledged_by: string|null,
 *     audit_status: string|null,
 *     review_stages: list<ReviewStage>|null,
 *     validation: ValidationCounts,
 *     external_ci?: array<array-key, mixed>,
 *     changed_files: ChangedFiles
 * }
 * @phpstan-type ReviewSummary array{
 *     acknowledgement: Acknowledgement,
 *     acknowledged_by: string|null,
 *     audit_status: string|null,
 *     review_stages: list<ReviewStage>|null,
 *     validation: ValidationCounts,
 *     external_ci?: array<array-key, mixed>,
 *     changed_files: ChangedFiles,
 *     language: string,
 *     width: int,
 *     lines: list<string>
 * }
 */
final readonly class ReviewResultSummary
{
    /** Rows are wrapped here, counted in terminal columns, so a host relays them without wrapping them again. */
    public const int WIDTH = WorkflowTextRows::WIDTH;

    /** What the front door routed next, as far as it says whose step the acknowledgement is. */
    public const string ROUTED_ACKNOWLEDGEMENT = 'acknowledgement';
    public const string ROUTED_HUMAN_DECISION = 'human_decision';
    public const string ROUTED_OTHER_STEP = 'other_step';
    public const string ROUTED_NOTHING = 'nothing';

    private const int SUMMARY_ROWS = 4;
    private const int OBSERVATION_ROWS = 2;

    /** The entries the text block prints per review stage and for the audit; the review page holds all. */
    private const int OBSERVATIONS = 5;

    private MessageCatalog $catalog;

    /** @param MessageCatalog|null $catalog the language of the text block; null for the developer's resolved language */
    public function __construct(private string $rootPath, ?MessageCatalog $catalog = null)
    {
        $this->catalog = $catalog ?? WorkflowPresentationLanguage::resolve($rootPath)->catalog();
    }

    /**
     * Which ROUTED_* value the front door's next action is. The acknowledgement is the agent's step only where the
     * owner routed its command; a report that merely is unacknowledged does not say so.
     *
     * @param list<string>|null $arguments the arguments of the routed next-action invocation
     * @return self::ROUTED_*
     */
    public static function routed(string $nextActionKind, ?array $arguments): string
    {
        return match (true) {
            $nextActionKind === RunPolicyEvaluation::KIND_DECISION_REQUIRED => self::ROUTED_HUMAN_DECISION,
            $nextActionKind === RunPolicyEvaluation::KIND_NONE => self::ROUTED_NOTHING,
            in_array('--reviewed-report-sha256', $arguments ?? [], true) => self::ROUTED_ACKNOWLEDGEMENT,
            default => self::ROUTED_OTHER_STEP,
        };
    }

    /**
     * The summary `finish` shows while the acknowledgement is pending and when it closes the Run.
     *
     * @param self::ROUTED_* $routed what the front door routed next (routed()), so the first line never says
     *        "agent work" or "no decision needed" against it
     * @return ReviewSummary
     *
     * @throws RuntimeException when there is no Contract. An unreadable Run history or report throws as its store
     *         does; the caller reports either instead of showing an empty reviewer list.
     */
    public function forFinish(string $taskId, string $routed): array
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
            $routed,
        );

        return $summary + [
            'language' => $this->catalog->language,
            'width' => self::WIDTH,
            'lines' => $this->lines($taskId, $summary, $this->auditReasons($contract)),
        ];
    }

    /**
     * Why the audit is not ok, one entry per warning or failure of the persisted report. Without the reason an agent
     * searches the full report for it, also where the Run never planned the review that the audit misses.
     *
     * @return list<string>
     */
    private function auditReasons(TaskContract $contract): array
    {
        $plan = (new ExecutionPlanStore($this->rootPath))->find($contract->taskId);
        // The plan of an earlier revision stays on disk until the Run of the next one is entered.
        $plansNoReview = $plan !== null
            && $plan->contractRevision === $contract->revision
            && EffectiveReviewPolicy::reviewStages($plan->roles, $plan->stages) === [];

        $reasons = [];
        foreach ((new WorkflowReviewReportReader($this->rootPath))->detail($contract->taskId)->findings as $finding) {
            if (in_array(strtolower($finding->severity), ['warn', 'fail'], true)) {
                $reasons[] = $finding->id . ': ' . ($plansNoReview && $finding->id === 'missing_review_checkpoint'
                    ? $this->t('this Run plans no review stage.')
                    : $finding->message);
            }
        }

        return $reasons;
    }

    /**
     * Every review stage of the task's execution plan with its latest accepted result, in plan order.
     *
     * A stage without a result keeps `outcome` null. Observations are those of every passing result of the stage,
     * each with its attempt: a later review runs in a fresh context, so its silence does not clear an earlier one
     * (ExecutionState::reviewObservations()), and the Learning step still asks about it.
     *
     * @return list<ReviewStage>|null an empty list where no execution history holds a reviewer result for the
     *         current Contract revision (no execution state, as for a Run without a pipeline, or a history that
     *         belongs to the Run of another revision); null where a history exists but cannot be read by its plan
     *         (the plan is missing, or the state is bound to another plan)
     */
    public function reviewStages(string $taskId): ?array
    {
        $plan = (new ExecutionPlanStore($this->rootPath))->find($taskId);
        $state = (new ExecutionStateStore($this->rootPath))->find($taskId);
        if ($state === null) {
            return [];
        }
        if ($plan === null || $state->executionPlanDigest !== $plan->digest()) {
            return null;
        }
        if (!self::isHistoryOfCurrentRevision($this->rootPath, $taskId, $state->runId)) {
            return [];
        }

        $latest = [];
        $observations = [];
        $findings = [];
        foreach ($state->history as $accepted) {
            $result = $accepted->result;
            $latest[$result->stageId] = $result;
            if ($result->outcome === StageOutcome::PASS) {
                foreach ($result->observations as $observation) {
                    $observations[$result->stageId][] = ['attempt' => $result->attempt, 'text' => $observation];
                }
            }
            // Typed findings of every accepted review result, blocking ones of a changes_required attempt included.
            foreach ($result->findings as $finding) {
                $findings[$result->stageId][] = ['attempt' => $result->attempt, 'outcome' => $result->outcome->value, 'finding' => $finding->toArray()];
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
                'findings' => $findings[$stageId] ?? [],
            ];
        }

        return $stages;
    }

    /**
     * Whether the execution history of $runId is that of the Run of the current Contract revision. A superseding
     * revision keeps the earlier Run's plan and state on disk until its own Run is entered; what the reviewers
     * said about that earlier candidate is no result of the revision now shown.
     */
    public static function isHistoryOfCurrentRevision(string $rootPath, string $taskId, string $runId): bool
    {
        $contract = (new TaskContractStore($rootPath))->find($taskId);
        $run = (new GovernedRunStore($rootPath))->find($taskId);

        return $contract !== null && $run !== null && $run->contractRevision === $contract->revision && $run->runId === $runId;
    }

    /**
     * @param array<string, mixed> $report WorkflowReportCommand::buildReport()
     * @param list<ReviewStage>|null $stages reviewStages()
     * @param self::ROUTED_* $routed
     * @return ReviewFacts
     */
    public function project(array $report, HumanReviewDiff $diff, ?array $stages, string $routed): array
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
        // Executed by this finish: a reused result passed earlier and was not run again.
        $validation['run'] = $validation['passed'] - $validation['reused'] + count($validation['failed']);

        return [
            'acknowledgement' => match (true) {
                $acknowledgedBy !== null => 'recorded',
                // A Run that routes nothing further (retired) takes no acknowledgement.
                ($review['status'] ?? null) !== 'unacknowledged' || $routed === self::ROUTED_NOTHING => 'not_recorded',
                $routed === self::ROUTED_HUMAN_DECISION => 'human_decision_pending',
                $routed === self::ROUTED_ACKNOWLEDGEMENT => 'agent_work',
                default => 'next_step_first',
            },
            'acknowledged_by' => $acknowledgedBy,
            'audit_status' => is_string($review['report_status'] ?? null) ? $review['report_status'] : null,
            'review_stages' => $stages,
            'validation' => $validation,
            // Left to external CI: never counted above, because Loop neither ran nor verified it.
            ...(is_array($report['external_ci'] ?? null) ? ['external_ci' => $report['external_ci']] : []),
            'changed_files' => [
                'available' => $diff->available,
                'unavailable_reason' => $diff->unavailableReason,
                'total' => count(array_diff($diff->changedFiles, $diff->changedBeforeTask)),
                'outside_contract_scope' => is_array($outside) ? array_values(array_diff(array_filter($outside, is_string(...)), $diff->changedBeforeTask)) : [],
                ...($diff->changedBeforeTask === [] ? [] : ['already_changed_before_task' => $diff->changedBeforeTask]),
            ],
        ];
    }

    /**
     * The text block: whose step the acknowledgement is, each reviewer's result, validation, the changed files and
     * what the acknowledged digest covers. Stage text is cut after a few rows, marked where it stops; the summary
     * data and the review page keep it whole.
     *
     * @param ReviewFacts $summary
     * @param list<string> $auditReasons auditReasons()
     * @return list<string>
     */
    public function lines(string $taskId, array $summary, array $auditReasons = []): array
    {
        $taskId = self::clean($taskId);
        $lines = [];
        $this->text($lines, match ($summary['acknowledgement']) {
            'agent_work' => sprintf($this->t('Review of %s: the acknowledgement is agent work. No decision needed.'), $taskId),
            'human_decision_pending' => sprintf($this->t('Review of %s: not acknowledged yet; an open human decision comes first.'), $taskId),
            'next_step_first' => sprintf($this->t('Review of %s: not acknowledged yet; the current next step comes first. No decision needed.'), $taskId),
            'recorded' => sprintf($this->t('Review of %s: acknowledged by %s.'), $taskId, self::clean($summary['acknowledged_by'] ?? '')),
            'not_recorded' => sprintf($this->t('Review of %s: no acknowledgement is recorded for the current report.'), $taskId),
        });

        if ($summary['review_stages'] === null) {
            $this->text($lines, $this->t('Reviewer results: unavailable (the execution plan and state of this Run do not match).'));
        } elseif ($summary['review_stages'] === []) {
            $this->text($lines, $this->t('Reviewer results: none in the execution history of this Run.'));
        }
        foreach ($summary['review_stages'] ?? [] as $stage) {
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
            foreach (array_slice($stage['observations'], 0, self::OBSERVATIONS) as $observation) {
                // An observation of an earlier attempt is about an earlier candidate; the latest review did not see it.
                $earlier = $observation['attempt'] === $stage['attempt'] ? '' : sprintf($this->t('(attempt %d)'), $observation['attempt']) . ' ';
                $this->text($lines, '  - ' . $earlier . self::clean($observation['text']), self::OBSERVATION_ROWS);
            }
            if (count($stage['observations']) > self::OBSERVATIONS) {
                $this->text($lines, '  ' . sprintf($this->t('… (+%d more observations; the full report lists them)'), count($stage['observations']) - self::OBSERVATIONS));
            }
            // The latest attempt's findings first, so the cap counts an earlier attempt's findings rather than hiding current ones.
            $findings = $stage['findings'] ?? [];
            usort($findings, static fn (array $a, array $b): int => ($a['attempt'] !== $stage['attempt']) <=> ($b['attempt'] !== $stage['attempt']));
            foreach (array_slice($findings, 0, self::OBSERVATIONS) as $entry) {
                $finding = $entry['finding'];
                // A finding of an earlier attempt names that attempt's outcome: a FAIL there blocked an earlier candidate.
                $earlier = $entry['attempt'] === $stage['attempt'] ? '' : sprintf($this->t('(attempt %d, %s)'), $entry['attempt'], $entry['outcome']) . ' ';
                $this->text($lines, '  - ' . $earlier . self::clean('[' . $finding['id'] . '] ' . $finding['severity'] . ' ' . $finding['message']
                    . ($finding['evidence'] === [] ? '' : ' (' . implode(', ', $finding['evidence']) . ')')), self::OBSERVATION_ROWS);
            }
            if (count($findings) > self::OBSERVATIONS) {
                $this->text($lines, '  ' . sprintf($this->t('… (+%d more findings; the full report lists them)'), count($findings) - self::OBSERVATIONS));
            }
        }

        $validation = $summary['validation'];
        $this->text($lines, $validation['declared'] === 0
            ? $this->t('Validation: the Contract declares no command.')
            : sprintf($this->t('Validation: %d of %d declared commands passed'), $validation['passed'], $validation['declared'])
                . ($validation['reused'] === 0 ? '' : sprintf($this->t(' (%d reused from earlier evidence, not run again)'), $validation['reused'])));
        $this->entry($lines, $this->t('Failed'), $validation['failed']);
        $this->entry($lines, $this->t('Not run'), $validation['not_run']);
        $this->entry($lines, $this->t(ContractValidationGuidance::EXTERNAL_CI_LABEL), ContractValidationGuidance::externalCiEntries($summary));

        $files = $summary['changed_files'];
        $outside = $files['available'] ? $files['outside_contract_scope'] : [];
        $this->text($lines, match (true) {
            // The collector's English reason, translated where the catalog has it.
            !$files['available'] => sprintf($this->t('Changed files: unavailable (%s)'), $this->catalog->text($files['unavailable_reason'] ?? 'Git diff unavailable.')),
            $outside === [] => sprintf($this->t('Changed files: %d, all inside the Contract scope'), $files['total']),
            default => sprintf($this->t('Changed files: %d'), $files['total']),
        });
        $this->entry($lines, $this->t('Outside the Contract scope'), $outside);
        $this->entry($lines, $this->t('Already changed before this task'), $files['already_changed_before_task'] ?? []);

        $this->text($lines, sprintf($this->t('Blind-spot audit: %s'), $summary['audit_status'] ?? $this->t('unavailable')));
        foreach (array_slice($auditReasons, 0, self::OBSERVATIONS) as $reason) {
            $this->text($lines, '  ' . self::clean($reason), self::OBSERVATION_ROWS);
        }
        if (count($auditReasons) > self::OBSERVATIONS) {
            $this->text($lines, '  ' . sprintf($this->t('… (+%d more findings; the full report lists them)'), count($auditReasons) - self::OBSERVATIONS));
        }
        $this->text($lines, $this->t('The acknowledged digest covers the blind-spot audit only, not the reviewer results.'));
        $this->text($lines, $this->t('Full report: ') . 'agent-loop workflow review ' . $taskId);

        return $lines;
    }

    /**
     * `Label: value` for one entry, `Label (N):` and one indented entry per line for more, nothing for none.
     * The entries are commands and paths: a row ends at a space, and one without a space is split at the width, so
     * every row of the block keeps its width.
     *
     * @param list<string> $lines
     * @param list<string> $entries
     */
    private function entry(array &$lines, string $label, array $entries): void
    {
        if (count($entries) > 1) {
            $lines[] = sprintf('%s (%d):', $label, count($entries));
        }
        foreach ($entries as $entry) {
            $this->text($lines, count($entries) > 1 ? '  ' . self::clean($entry) : $label . ': ' . self::clean($entry));
        }
    }

    /**
     * Adds one cleaned line as rows of at most WIDTH columns (WorkflowTextRows::wrap()). A word wider than a row is
     * split, so stage text can neither grow a row past the width nor escape the row limit.
     *
     * @param list<string> $lines
     * @param int|null $limit the most rows model-written text may take; the marker of a cut names the number of
     *        characters left out
     */
    private function text(array &$lines, string $line, ?int $limit = null): void
    {
        array_push($lines, ...WorkflowTextRows::wrap($line, true, $limit, fn (int $hidden): string => ' ' . sprintf($this->t('… (+%d characters)'), $hidden)));
    }

    /** Text as one line: runs of whitespace become one space, control characters are escaped. */
    private static function clean(string $value): string
    {
        return WorkflowTextRows::clean($value);
    }

    private function t(string $english): string
    {
        return $this->catalog->text($english);
    }
}
