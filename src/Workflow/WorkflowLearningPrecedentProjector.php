<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use voku\AgentLoop\ProjectLayout;
use voku\AgentRecallCompiler\LearningPrecedentPreview;
use voku\AgentRecallCompiler\Output\CompiledRecallOutputReader;
use voku\AgentRecallCompiler\Output\RenderedLearningPrecedent;
use voku\AgentRecallCompiler\RecallCompilationBlockedException;

/**
 * Names the LearningNotes Recall selects for a task where the host reads them.
 *
 * In the learning-effect experiment (docs/dogfood/2026-11-19-learning-effect-round2.md)
 * every governed agent fixed its design in the candidate Contract, while Recall
 * compiled the matching precedent only after approval and nothing the host
 * returned named it: 0 of 3 agents saw it. A candidate Contract therefore gets a
 * Recall-owned preview over its scope, so the planner and the approving human
 * see the precedent before approval; an approved Run lists what its compiled
 * briefing renders. Selection, ranking and budget stay Recall's. This is
 * historical precedent, not an instruction, and changes no lifecycle state.
 *
 * Each item carries the note's root cause next to its guidance: in the
 * 2026-12-03 dogfood runs E5c/E5d, agents given a note's title and guidance
 * reached the correct design 0 of 3 times, and 2 of 3 with the full note.
 *
 * @phpstan-type PrecedentItem array{note_id: string, pattern_key: string|null, title: string|null, guidance: string|null, root_cause: string|null, matching_task_files: list<string>, note_scope: list<string>, matching_note_scope: list<string>}
 * @phpstan-type PrecedentProjection array{source: 'candidate_contract'|'compiled_recall', status: 'selected'|'eligible'|'blocked'|'unavailable', use: 'historical_precedent_not_instruction', message: string, precedents: list<PrecedentItem>}
 */
final readonly class WorkflowLearningPrecedentProjector
{
    public function __construct(
        private string $rootPath,
        private LearningPrecedentPreview $preview = new LearningPrecedentPreview(),
    ) {
    }

    /** @return PrecedentProjection|null null when there is no Contract scope or nothing was selected */
    public function project(string $taskId): ?array
    {
        $contract = (new TaskContractStore($this->rootPath))->find($taskId);
        if ($contract === null || !in_array($contract->status, [TaskContract::CANDIDATE, TaskContract::APPROVED], true)) {
            return null;
        }

        $source = $contract->status === TaskContract::APPROVED ? 'compiled_recall' : 'candidate_contract';
        try {
            if ($source === 'compiled_recall') {
                $output = (new CompiledRecallOutputReader())->readForTask((new ProjectLayout($this->rootPath))->recallRoot(), $taskId);
                if ($output !== null) {
                    if (StaleLearningProof::leftLearningOutOf($output)) {
                        return $this->withoutPrecedents($source, 'unavailable', 'Learning was not read for this task.');
                    }
                    $rendered = $output->renderedLearningPrecedents();
                    if ($rendered === []) {
                        return null;
                    }

                    return $output->hasFinalLearningPrecedentSelection()
                        ? $this->selected('compiled_recall', $rendered)
                        : $this->selected('compiled_recall', $rendered, 'eligible');
                }
                // Approved but not compiled yet: the preview still names the precedent.
                $source = 'candidate_contract';
            }
            $precedents = $this->preview->forCandidateScope(
                (new ProjectLayout($this->rootPath))->learningRoot(),
                $taskId,
                $contract->scope,
                $contract->tags,
            );
        } catch (RecallCompilationBlockedException $exception) {
            return $this->withoutPrecedents(
                $source,
                'blocked',
                $exception->getMessage() . ' Recall compilation for this scope will block until the note is republished or retired.',
            );
        } catch (RuntimeException $exception) {
            // Advisory projection: report why precedents are unknown instead of
            // implying there are none, and leave the failure to the owners.
            return $this->withoutPrecedents($source, 'unavailable', 'Learning precedents could not be read: ' . $exception->getMessage());
        }

        return $precedents === [] ? null : $this->selected($source, $precedents);
    }

    /** @param PrecedentProjection $projection */
    public function renderText(array $projection): string
    {
        $text = "\nLearning precedent (" . str_replace('_', ' ', $projection['source']) . '): ' . $projection['message'] . "\n";
        foreach ($projection['precedents'] as $precedent) {
            $noteId = self::singleLine($precedent['note_id']);
            $title = $precedent['title'] !== null ? self::singleLine($precedent['title']) : '';
            $text .= '- ' . ($title !== '' ? $title : $noteId) . ' [' . $noteId . "]\n";
            $guidance = $precedent['guidance'] !== null ? self::indentContinuation($precedent['guidance']) : '';
            if ($guidance !== '') {
                $text .= '  ' . $guidance . "\n";
            }
            $rootCause = $precedent['root_cause'] !== null ? self::indentContinuation($precedent['root_cause']) : '';
            if ($rootCause !== '') {
                $text .= '  Root cause in the earlier case: ' . $rootCause . "\n";
            }
            $historical = array_values(array_unique(array_filter(
                array_map(self::singleLine(...), array_diff($precedent['note_scope'], $precedent['matching_note_scope'], $precedent['matching_task_files'])),
                static fn (string $entry): bool => $entry !== '',
            )));
            if ($historical !== []) {
                $text .= "  The earlier case's scope also named (historical evidence, not by themselves required changes): " . implode(', ', $historical) . "\n";
            }
        }

        return $text;
    }

    /**
     * Note content keeps its line breaks; indent every non-empty line after the
     * first so a multi-line guidance or root cause stays inside the precedent's
     * block. Leading and trailing blank lines are dropped, and a line of only
     * spaces or tabs becomes an empty line without indent. Empty when nothing is
     * left, so the caller prints no line for it.
     */
    private static function indentContinuation(string $value): string
    {
        $lines = array_map(
            static fn (string $line): string => trim($line, " \t") === '' ? '' : $line,
            explode("\n", self::normalizeLineBreaks($value)),
        );
        while ($lines !== [] && $lines[0] === '') {
            array_shift($lines);
        }
        while ($lines !== [] && $lines[array_key_last($lines)] === '') {
            array_pop($lines);
        }

        $text = '';
        foreach ($lines as $index => $line) {
            $text .= $index === 0 ? $line : "\n" . ($line === '' ? '' : '  ' . $line);
        }

        return $text;
    }

    /**
     * A title or note id is printed on its precedent's list line, so a run of line
     * breaks and the spaces around it becomes one space. Empty when only breaks
     * and spaces are left, so a title falls back to the note id.
     */
    private static function singleLine(string $value): string
    {
        $value = trim(self::normalizeLineBreaks($value), " \t\n");

        return preg_replace('/[ \t]*\n[\s]*/', ' ', $value) ?? $value;
    }

    /** CRLF, CR and the Unicode line breaks U+0085, U+2028 and U+2029 become LF; invalid UTF-8 keeps only CRLF and CR normalised. */
    private static function normalizeLineBreaks(string $value): string
    {
        return preg_replace('/\r\n|[\r\x{0085}\x{2028}\x{2029}]/u', "\n", $value) ?? str_replace(["\r\n", "\r"], "\n", $value);
    }

    /**
     * @param 'candidate_contract'|'compiled_recall' $source
     * @param 'blocked'|'unavailable' $status
     * @return PrecedentProjection
     */
    private function withoutPrecedents(string $source, string $status, string $message): array
    {
        return [
            'source' => $source,
            'status' => $status,
            'use' => 'historical_precedent_not_instruction',
            'message' => $message,
            'precedents' => [],
        ];
    }

    /**
     * @param 'candidate_contract'|'compiled_recall' $source
     * @param non-empty-list<RenderedLearningPrecedent> $precedents
     * @param 'selected'|'eligible' $status eligible: the compiled selection report is unavailable,
     *        so these notes matched but whether the briefing rendered them is unknown
     * @return PrecedentProjection
     */
    private function selected(string $source, array $precedents, string $status = 'selected'): array
    {
        return [
            'source' => $source,
            'status' => $status,
            'use' => 'historical_precedent_not_instruction',
            'message' => match (true) {
                $source === 'candidate_contract' => 'Recall selected these LearningNotes for the candidate scope. Read them before approving the design; revise the Contract if the precedent changes it.',
                $status === 'eligible' => 'These LearningNotes matched this task, but Recall\'s final selection is unavailable, so whether the briefing rendered them is unknown. Read them before relying on the briefing.',
                default => 'Recall rendered these LearningNotes into this task\'s briefing. Check your change against them.',
            },
            'precedents' => array_map(static fn (RenderedLearningPrecedent $p): array => [
                'note_id' => $p->noteId,
                'pattern_key' => $p->patternKey,
                'title' => $p->title,
                'guidance' => $p->guidance,
                'root_cause' => $p->rootCause,
                'matching_task_files' => $p->matchingTaskFiles,
                'note_scope' => $p->noteScope,
                'matching_note_scope' => $p->matchingNoteScope,
            ], $precedents),
        ];
    }
}
