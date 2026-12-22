<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use ItpContext\Attribute\Rule;
use InvalidArgumentException;
use RuntimeException;
use voku\AgentLoop\Context\ArchitectureRules;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLearning\FindingCreator;
use voku\AgentLearning\FindingRepository;
use voku\AgentLearning\RunLearningDecision;
use voku\AgentLearning\RunLearningDecisionStatus;
use voku\AgentLearning\RunLearningDecisionStore;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentSession\Session;
use voku\AgentSession\ValidationEvidence;

final readonly class WorkflowLearningRecorder
{
    public function __construct(private string $rootPath)
    {
    }

    /**
     * The learning status is stated explicitly only where nothing already
     * implies it: Finding input implies findings_recorded, and a follow-up
     * reference alone implies follow_up_required. An explicit status that
     * contradicts that evidence fails closed. no_durable_learning is never
     * inferred; it stays a deliberate decision.
     */
    public static function resolveDecision(?string $explicit, bool $hasFindings, ?string $followUpRef): ?string
    {
        if ($hasFindings && $followUpRef !== null) {
            throw new InvalidArgumentException('Finding evidence cannot be combined with a follow-up reference.');
        }

        $implied = $hasFindings
            ? RunLearningDecisionStatus::FINDINGS_RECORDED->value
            : ($followUpRef !== null ? RunLearningDecisionStatus::FOLLOW_UP_REQUIRED->value : null);
        if ($explicit !== null && $implied !== null && $explicit !== $implied) {
            throw new InvalidArgumentException(sprintf(
                '--learning %s contradicts the supplied %s, which records %s.',
                $explicit,
                $hasFindings ? 'Finding' : 'follow-up reference',
                $implied,
            ));
        }

        return $explicit ?? $implied;
    }

    #[Rule(ArchitectureRules::WorkflowActorIsAttribution)]
    public static function assertAllowedActor(string $actor): string
    {
        $actor = trim($actor);
        if ($actor === '') {
            throw new RuntimeException('Finish learning disposition requires --by.');
        }
        if (str_starts_with($actor, 'standing:')) {
            throw new RuntimeException('The standing: actor prefix is reserved and cannot record a Learning decision.');
        }

        return $actor;
    }

    /**
     * @param list<FinishFindingInput> $findingInputs
     * @param list<string> $findingIds
     * @param bool $workflowLearn the `workflow learn` caller: its own refusal wording, and no review acknowledgement,
     *                            because it may decide from failed evidence that cannot be acknowledged
     */
    public function record(
        GovernedRun $run,
        TaskContract $contract,
        Session $session,
        string $decisionValue,
        string $decidedBy,
        ?string $reason,
        array $findingInputs = [],
        ?string $followUpRef = null,
        array $findingIds = [],
        bool $workflowLearn = false,
    ): RunLearningDecision {
        $decision = RunLearningDecisionStatus::tryFrom($decisionValue)
            ?? throw new RuntimeException('Unknown finish learning decision: ' . $decisionValue . '.');
        $decidedBy = self::assertAllowedActor($decidedBy);
        // The decision and its Finding ids or follow-up reference are the
        // evidence. 74% of real decisions were no_durable_learning plus a
        // filler sentence, so a reason is optional context, never a gate,
        // except where review observations need an explicit assessment (D2).
        $reason = $reason === null || trim($reason) === '' ? null : trim($reason);
        if ($run->taskId !== $contract->taskId || $session->taskId !== $run->taskId) {
            throw new RuntimeException('Finish learning disposition does not match the governed task lineage.');
        }
        TaskValidity::assertStillWanted($this->rootPath, $contract, 'Learning decision');
        if (($findingInputs !== [] || $findingIds !== []) && $decision !== RunLearningDecisionStatus::FINDINGS_RECORDED) {
            throw new RuntimeException('Finish Finding content or ids are only valid with --learning findings_recorded.');
        }
        self::assertObservationsDispositioned($decision, $this->reviewObservations($run), $run->runId, $reason, $workflowLearn);

        $boundary = PostExecutionEvidenceBoundary::inspect($this->rootPath, $contract, $session);
        $validationSha256 = $boundary->validationEvidenceSha256();
        $reviewSha256 = $boundary->reviewEvidenceSha256();
        if ($validationSha256 === null || $reviewSha256 === null) {
            throw new RuntimeException('Finish learning disposition requires current validation and review evidence.');
        }

        // workflow learn may decide from failed validation or review evidence, which no one can acknowledge
        // (only ok/warn reports are acknowledgeable), so it never needed the acknowledgement (#1483 decision).
        if (!$workflowLearn) {
            $acknowledgement = (new ReviewAcknowledgementStore($this->rootPath))->find($run->taskId);
            if (
                $acknowledgement === null
                || $acknowledgement->runId !== $run->runId
                || $acknowledgement->contractRevision !== $contract->revision
                || !hash_equals($acknowledgement->implementationSnapshot, $boundary->implementation->digest)
                || !hash_equals($acknowledgement->reportSha256, $reviewSha256)
            ) {
                throw new RuntimeException('Finish learning disposition requires acknowledgement of the exact current review report.');
            }
        }

        $learningRoot = WorkflowLearningRoot::forRun($this->rootPath, $run);
        // Supplied ids first, so a bad id creates no Finding.
        $this->assertFindingLineage($learningRoot, $findingIds, $run, $session);
        if ($findingInputs !== []) {
            $creator = new FindingCreator();
            $evidence = $this->findingEvidence($boundary, $reviewSha256);
            foreach ($findingInputs as $input) {
                $created = $creator->createValidated(
                    root: $learningRoot,
                    taskId: $run->taskId,
                    session: $session->id,
                    createdBy: $decidedBy,
                    scope: $contract->scope,
                    observation: $input->observation,
                    evidence: $evidence,
                    hypothesis: $input->hypothesis,
                    validatedConclusion: $input->validatedConclusion,
                    confidence: $input->confidence,
                    sensitivity: $input->sensitivity,
                );
                $findingIds[] = $created->finding->id;
            }
            // Only created Findings change the ids; this check also validates the whole root after creation.
            $this->assertFindingLineage($learningRoot, $findingIds, $run, $session);
        }

        return (new RunLearningDecisionStore($learningRoot))->record(
            $run->runId,
            $decision,
            $decidedBy,
            $reason,
            $findingIds,
            $followUpRef,
            $contract->revision,
            $boundary->implementation->digest,
            $validationSha256,
            $reviewSha256,
        );
    }

    /**
     * no_durable_learning is a claim that nothing reusable came out of the Run.
     * Recorded non-blocking review observations do not contradict that claim
     * by themselves (maintainer decision D2, #1484), but they must be assessed:
     * with observations, no_durable_learning needs a reason that says why they
     * carry no reusable lesson or follow-up. Blocking review results never
     * reach this point; they are enforced by the review and remediation gates.
     *
     * The remedy names the flags of the command that refused, so a host can act
     * on the message without translating between `finish` and `workflow learn`.
     *
     * @param list<non-empty-string> $observations
     */
    public static function assertObservationsDispositioned(
        RunLearningDecisionStatus $decision,
        array $observations,
        string $runId,
        ?string $reason,
        bool $workflowLearn = false,
    ): void {
        if (
            $decision !== RunLearningDecisionStatus::NO_DURABLE_LEARNING
            || $observations === []
            || ($reason !== null && trim($reason) !== '')
        ) {
            return;
        }

        throw new RuntimeException(sprintf(
            "%s cannot record no_durable_learning without a reason: the review stages of %s recorded %d non-blocking observation(s):\n- %s\n%s",
            $workflowLearn ? 'workflow learn' : 'finish',
            $runId,
            count($observations),
            implode("\n- ", $observations),
            $workflowLearn
                ? 'State why they carry no reusable lesson or follow-up (--reason <text>), capture them as Findings (learn capture, then --finding <id>) or link the issue that tracks them (--follow-up <ref>).'
                : 'State why they carry no reusable lesson or follow-up (--learning-reason <text>), record them as Findings (--finding-observation ... with a conclusion a human confirmed, or --finding <id>, both imply findings_recorded) or link the issue that tracks them (--follow-up-ref <ref>, implies follow_up_required).',
        ));
    }

    /**
     * Observations of every accepted passing review result of the current Run. The
     * execution state belongs to one Run; a stale state from an earlier Run
     * contributes nothing.
     *
     * @return list<non-empty-string>
     */
    public function reviewObservations(GovernedRun $run): array
    {
        $state = (new ExecutionStateStore($this->rootPath))->find($run->taskId);

        return $state === null || $state->runId !== $run->runId ? [] : $state->reviewObservations();
    }

    /**
     * Every Finding id a Learning decision records must name a validated Finding of this Run's task and Session.
     * `finish` and `workflow learn` both call this, so neither entry point can attach a Finding from another
     * lineage (#1483).
     *
     * @param list<string> $findingIds
     */
    public function assertFindingLineage(
        string $learningRoot,
        array $findingIds,
        GovernedRun $run,
        Session $session,
    ): void {
        if ($findingIds === []) {
            return;
        }

        $findings = (new FindingRepository())->loadValidated($learningRoot);
        foreach ($findingIds as $findingId) {
            $finding = $findings[$findingId] ?? null;
            if ($finding === null) {
                throw new RuntimeException('Finish finding id is not a validated Finding in the active Learning root: ' . $findingId . '.');
            }
            if ($finding->taskId !== $run->taskId || $finding->session !== $session->id) {
                throw new RuntimeException(
                    'Finish finding id does not belong to the governed task/session lineage: ' . $findingId . '.',
                );
            }
        }
    }

    /**
     * A pass that finish reused from the pipeline was not observed by finish: it says so and names its recorder, so a
     * Finding never presents the reuse as an execution (#1135).
     */
    public static function testResultSummary(ValidationEvidence $validation): string
    {
        $implementation = $validation->implementationSnapshot ?? 'unbound';
        if (WorkflowValidationRunner::isReused($validation->recordedBy)) {
            return sprintf(
                'Reused, not executed: recorded %s with exit code %d for implementation %s by %s.%s',
                $validation->status->value,
                $validation->exitCode,
                $implementation,
                (string) $validation->recordedBy,
                $validation->note === null ? '' : ' ' . $validation->note,
            );
        }

        return sprintf(
            'Observed %s with exit code %d for implementation %s.',
            $validation->status->value,
            $validation->exitCode,
            $implementation,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function findingEvidence(PostExecutionEvidenceBoundary $boundary, string $reviewSha256): array
    {
        $evidence = [];
        foreach ($boundary->validationEvidence as $validation) {
            if ($validation === null) {
                continue;
            }
            $evidence[] = [
                'type' => 'test_result',
                'command' => $validation->command,
                'summary' => self::testResultSummary($validation),
            ];
        }
        $evidence[] = [
            'type' => 'manual_verification',
            'summary' => 'Exact blind-spot report acknowledged: ' . $reviewSha256 . '.',
        ];

        return $evidence;
    }
}
