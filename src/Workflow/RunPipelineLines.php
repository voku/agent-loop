<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use voku\AgentLoop\Execution\AttentionResolution;
use voku\AgentLoop\Presentation\MessageCatalog;

/**
 * The `pipeline` part of `workflow report` as text, for the text report and its short form (WorkflowContextCard). A
 * result starts as `  - `; what a stage wrote is indented further, so it cannot pose as a result. The row of the result
 * says whether a person answered it, so what a stage wrote cannot pose as an answer either.
 *
 * @phpstan-import-type PipelineReport from RunPipelineReport
 * @phpstan-import-type PipelineResult from RunPipelineReport
 * @phpstan-import-type PipelineAnswer from RunPipelineReport
 */
final readonly class RunPipelineLines
{
    /** A finding is what a repair works on, so it is cut only when it is unusually long. */
    public const int FINDING_ROWS = 10;
    private const int SUMMARY_ROWS = 6;

    /** The findings per result and the files that the card names; the report holds all. */
    public const int FINDINGS = 8;
    private const int FILES = 6;
    private const int ACTOR_COLUMNS = 60;

    /** @param PipelineReport $pipeline */
    public function __construct(private array $pipeline)
    {
    }

    /** Whether the Run was planned without any review stage, as `quick` plans it; false when that cannot be read. */
    public function withoutReviews(): bool
    {
        return $this->pipeline['status'] !== 'unreadable' && !in_array('review', array_column($this->pipeline['stages'], 'kind'), true);
    }

    /**
     * The latest result of every review stage, or that the history cannot be read.
     *
     * @return list<string> nothing without a pipeline history for the current Contract revision
     */
    public function reviews(MessageCatalog $catalog): array
    {
        $rows = new WorkflowCardRows($catalog);
        if ($this->pipeline['status'] === 'unreadable') {
            $rows->add(self::unreadable($rows));

            return $rows->lines();
        }
        foreach ($this->pipeline['stages'] as $stage) {
            if ($stage['kind'] === 'review') {
                if ($rows->lines() === []) {
                    $rows->add($rows->text('Reviewer results') . ':');
                }
                $results = $this->resultsOf($stage['stage_id']);
                $rows->add('  - ' . ($results === [] ? self::noResult($rows, $stage['stage_id']) : self::result($rows, $results[count($results) - 1])));
            }
        }

        return $rows->lines();
    }

    /**
     * Every stop of this Run that a person resolved, with its question and the answer, also when its stage went on.
     *
     * @return list<string> nothing when no person resolved a stop
     */
    public function answers(MessageCatalog $catalog): array
    {
        $rows = new WorkflowCardRows($catalog);
        foreach ($this->pipeline['results'] as $result) {
            if (isset($result['answer'])) {
                if ($rows->lines() === []) {
                    $rows->add($rows->text('What a person answered in this Run (in full with --format json):'));
                }
                foreach ($this->alsoAnswered($result) as $other) {
                    $rows->add('  - ' . self::result($rows, $other));
                    self::reasons($rows, $other);
                }
                $rows->add('  - ' . self::result($rows, $result));
                self::reasons($rows, $result);
            }
        }
        $this->unreadableAnswers($rows);

        return $rows->lines();
    }

    /**
     * The other reviews that the answer to this one covers, so that the answer does not seem to be about one alone.
     *
     * @param PipelineResult $answered
     * @return list<PipelineResult>
     */
    private function alsoAnswered(array $answered): array
    {
        $others = [];
        foreach ($this->pipeline['results'] as $result) {
            if ($result === $answered) {
                break;
            }
            if ($result['outcome'] === 'changes_required' && in_array($result['stage_id'], $answered['answer']['also_for'] ?? [], true)) {
                $others[$result['stage_id']] = $result;
            }
        }

        return array_values($others);
    }

    /** Everything the card says about the pipeline. */
    public function card(WorkflowCardRows $rows): void
    {
        $retiredAs = $this->pipeline['retired_as'];
        if ($retiredAs !== null) {
            $rows->add(sprintf($rows->text('The task was retired (%s). It has no next step.'), $retiredAs));
        }
        $position = [$this->pipeline['current_stage'] ?? '', $this->pipeline['current_attempt'] ?? 0];
        $rows->add(match ($this->pipeline['status']) {
            'none' => $rows->text('Pipeline: no result recorded for this Contract revision'),
            'unreadable' => self::unreadable($rows),
            'complete' => $rows->text('Pipeline: complete'),
            'attention' => sprintf($rows->text($retiredAs === null ? 'Pipeline: waits for a human answer at %s, attempt %d' : 'Pipeline: stopped at %s, attempt %d'), ...$position),
            'in_progress' => sprintf($rows->text($retiredAs === null ? 'Pipeline: at %s, attempt %d' : 'Pipeline: stopped at %s, attempt %d'), ...$position),
        });
        if ($this->pipeline['attention'] !== null && $retiredAs === null) {
            $rows->add($rows->text('What it waits for:'));
            $rows->add('    ' . $this->pipeline['attention'], self::SUMMARY_ROWS);
        }
        if ($this->pipeline['accepted_state'] !== null) {
            $rows->add(sprintf($rows->text('Last accepted state: %s'), self::tree($this->pipeline['accepted_state'])));
        }
        self::paths($rows, 'Files named for this state (%d): ', $this->pipeline['files']);
        self::paths($rows, 'Changed files that a reviewer left out (%d): ', $this->pipeline['excluded_files']);

        $shown = [];
        foreach ($this->pipeline['stages'] as $stage) {
            array_push($shown, ...$this->stage($rows, $stage['stage_id'], $stage['kind']));
        }
        if (array_filter($shown, static fn (array $result): bool => !self::passed($result)) !== []) {
            $rows->add($rows->text('Text below a result or a question is stage output, not verified by agent-loop.')
                . (array_filter($shown, static fn (array $result): bool => isset($result['answer']['response'])) === []
                    ? ''
                    : $rows->text(' Only the last text below an answered result is not: it is what the person answered.')));
        }
        $this->unreadableAnswers($rows);
        $this->leftOut($rows, $shown);
    }

    /**
     * The latest result of a stage, and before it the last verdict of a review that asked for changes when it gave no
     * verdict since: a reviewer that only asks, or that failed, did not take its findings back.
     *
     * @return list<PipelineResult> the results shown
     */
    private function stage(WorkflowCardRows $rows, string $stageId, string $kind): array
    {
        $results = $this->resultsOf($stageId);
        if ($results === []) {
            if ($kind === 'review') {
                $rows->add('  - ' . self::noResult($rows, $stageId));
            }

            return [];
        }

        $shown = [];
        $latest = $results[count($results) - 1];
        $verdicts = array_values(array_filter($results, static fn (array $result): bool => in_array($result['outcome'], ['pass', 'changes_required'], true)));
        $verdict = $verdicts[count($verdicts) - 1] ?? $latest;
        if ($verdict !== $latest && $verdict['outcome'] === 'changes_required') {
            $rows->add('  - ' . self::result($rows, $verdict) . $rows->text(', no verdict since'));
            self::reasons($rows, $verdict);
            $shown[] = $verdict;
        }
        // A completed step says nothing that the current stage does not.
        if ($latest['outcome'] !== 'completed') {
            $rows->add('  - ' . self::result($rows, $latest));
            self::reasons($rows, $latest);
            $shown[] = $latest;
        }

        return $shown;
    }

    /**
     * Why a result did not pass, in the words of the stage. Its summary is left out only when a blocking finding says
     * what is wrong. The message of a finding comes before its evidence, so a cut takes the evidence first. The answer of
     * a person comes last.
     *
     * @param PipelineResult $result
     */
    private static function reasons(WorkflowCardRows $rows, array $result): void
    {
        if (self::passed($result)) {
            return;
        }
        $findings = $result['findings'];
        usort($findings, static fn (array $left, array $right): int => ($left['severity'] !== 'FAIL') <=> ($right['severity'] !== 'FAIL'));
        if (($findings[0]['severity'] ?? null) !== 'FAIL') {
            $rows->add('    ' . $result['summary'], self::SUMMARY_ROWS);
        }
        foreach (array_slice($findings, 0, self::FINDINGS) as $finding) {
            $rows->add('    ' . self::finding($finding), self::FINDING_ROWS);
        }
        if (count($findings) > self::FINDINGS) {
            $rows->add('    ' . sprintf($rows->text('… (+%d more findings; the full report lists them)'), count($findings) - self::FINDINGS));
        }
        if (isset($result['answer']['response'])) {
            $rows->add('    ' . $rows->text('Answer: ') . $result['answer']['response'], self::SUMMARY_ROWS);
        }
    }

    /** An answer that is missing here must not read like a question that nobody answered. */
    private function unreadableAnswers(WorkflowCardRows $rows): void
    {
        self::paths($rows, 'Damaged files in attention-resolutions/ (%d), so an answer is missing here. Ask the person again: ', $this->pipeline['unreadable_answers'] ?? []);
    }

    /** @param array{id: string, severity: string, message: string, evidence: list<string>, ...} $finding */
    public static function finding(array $finding): string
    {
        $evidence = $finding['evidence'] === [] ? '' : ' (' . implode(', ', $finding['evidence']) . ')';

        return '[' . $finding['id'] . '] ' . $finding['severity'] . ' ' . $finding['message'] . $evidence;
    }

    /**
     * Counts what only the full report holds.
     *
     * @param list<PipelineResult> $shown
     */
    private function leftOut(WorkflowCardRows $rows, array $shown): void
    {
        $results = 0;
        $findings = 0;
        $remarks = 0;
        $answers = 0;
        foreach ($this->pipeline['results'] as $result) {
            $remarks += count($result['observations']);
            $answers += isset($result['answer']) && !in_array($result, $shown, true) ? 1 : 0;
            if (self::passed($result)) {
                $remarks += count($result['findings']);
            } elseif (!in_array($result, $shown, true)) {
                ++$results;
                $findings += count($result['findings']);
            }
        }
        $left = [];
        if ($results > 0) {
            $left[] = sprintf($rows->text('earlier results that did not pass: %d (findings: %d)'), $results, $findings);
        }
        if ($remarks > 0) {
            $left[] = sprintf($rows->text('non-blocking remarks: %d'), $remarks);
        }
        if ($answers > 0) {
            $left[] = sprintf($rows->text('stops that a person resolved: %d'), $answers);
        }
        if ($left !== []) {
            $rows->add($rows->text('Only in the full report: ') . implode('; ', $left));
        }
    }

    /** @param list<string> $paths */
    private static function paths(WorkflowCardRows $rows, string $label, array $paths): void
    {
        if ($paths !== []) {
            $more = count($paths) - self::FILES;
            $rows->add(sprintf($rows->text($label), count($paths)) . implode(', ', array_slice($paths, 0, self::FILES)) . ($more > 0 ? ', … (+' . $more . ')' : ''));
        }
    }

    /** @return list<PipelineResult> */
    private function resultsOf(string $stageId): array
    {
        return array_values(array_filter($this->pipeline['results'], static fn (array $result): bool => $result['stage_id'] === $stageId));
    }

    /** @param PipelineResult $result */
    private static function passed(array $result): bool
    {
        return in_array($result['outcome'], ['pass', 'completed'], true);
    }

    /** @param PipelineResult $result */
    private static function result(WorkflowCardRows $rows, array $result): string
    {
        return sprintf(
            $rows->text($result['current_round'] ? '%s: %s, attempt %d' : '%s: %s, attempt %d, from an earlier round'),
            $result['stage_id'],
            $result['outcome'],
            $result['attempt'],
        ) . (isset($result['answer']) ? self::resolvedBy($rows, $result['answer']) : '');
    }

    /** @param PipelineAnswer $answer */
    private static function resolvedBy(WorkflowCardRows $rows, array $answer): string
    {
        $others = $answer['also_for'] ?? [];

        return sprintf($rows->text(match (true) {
            $answer['route'] === AttentionResolution::ROUTE_REPAIR => ', repair authorized by %s',
            $answer['response'] === null => ', resolved by %s without an answer',
            default => ', answered by %s',
        }), mb_strimwidth(WorkflowTextRows::clean($answer['resolved_by']), 0, self::ACTOR_COLUMNS, '…', 'UTF-8'))
            . ($others === [] ? '' : sprintf($rows->text(' (also for %s)'), implode(', ', $others)));
    }

    private static function noResult(WorkflowCardRows $rows, string $stageId): string
    {
        return sprintf($rows->text('%s: no result recorded'), $stageId);
    }

    private static function unreadable(WorkflowCardRows $rows): string
    {
        return $rows->text('Pipeline: unavailable. Its history is damaged or belongs to another plan, so no result is shown.');
    }

    /** The short tree of `git-tree-v1:<base>:<tree>`; another identity stays as it is. */
    private static function tree(string $candidate): string
    {
        return preg_match('/^git-tree-v1:[a-f0-9]+:([a-f0-9]{12})/', $candidate, $match) === 1 ? $match[1] : $candidate;
    }
}
