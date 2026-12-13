<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use LogicException;
use RuntimeException;
use Throwable;
use voku\AgentKanban\Domain\ArchiveDisposition;
use voku\AgentLoop\Execution\CandidateWorkspaceIdentity;
use voku\AgentLoop\Init\InitContractSettings;
use voku\AgentLoop\Init\InitReviewPolicySettings;
use voku\AgentLoop\PathResolver;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunManifestProjector;

/**
 * Builds the decision card for each decision_required type from facts the owners
 * already hold: the Contract and its revision history, the RunManifest's
 * validation and review references, the review report and the gate's blockers.
 * It adds no judgment: a state the owner does not report becomes "unknown", and
 * nothing is described as passed unless the owner's own state says so.
 */
final readonly class WorkflowDecisionCardFactory
{
    public const string NOT_RUN = 'not_run';
    public const string UNKNOWN = 'unknown';

    /**
     * Every choice id a card can offer, per card (#1355). A choice outside this catalog is refused
     * when the card is built, so each new choice is declared here, where
     * WorkflowDecisionCardServiceMapTest requires a typed method or an explicit classification for it.
     * Any decision type without its own card renders the human_authority choices.
     *
     * @var array<string, list<string>>
     */
    public const array CHOICE_IDS = [
        'contract_approval' => ['approve', 'request_changes', 'reject'],
        'contract_interview' => ['answer_question', 'ask_agent', 'waive_question', 'request_changes', 'reject'],
        'review_acknowledgement' => ['acknowledge', 'inspect', 'gate_action'],
        'learning_disposition' => ['no_durable_learning', 'findings_recorded', 'follow_up_required', 'gate_action'],
        'execution_attention' => ['answer_then_resolve', 'resolve_to_rework', 'fix_then_resolve', 'retry_with_remote_ci', 'authorize_repair', 'resolve', 'retire_run', 'inspect'],
        'risk_acceptance' => ['accept_risk', 'fix_blocker'],
        'contract_rejection' => ['replan', 'keep_blocked', 'retire'],
        'contract_supersession' => ['supersede', 'stop'],
        'human_authority' => ['keep_completed', 'reopen', 'restore_card', 'close_board_completed', 'retire_run', 'supersede', 'reject', 'retire', 'stop', 'perform_action'],
    ];

    public function __construct(private string $rootPath, private WorkflowPresentationLanguage $language)
    {
    }

    public static function forRoot(string $rootPath): self
    {
        return new self($rootPath, WorkflowPresentationLanguage::resolve($rootPath));
    }

    public function contractApproval(WorkflowContractApprovalPresentation $presentation): WorkflowDecisionCard
    {
        $contract = $presentation->contract;
        $delta = $presentation->revisionDelta();
        try {
            $run = (new GovernedRunStore($this->rootPath))->find($contract->taskId);
            $runBound = $run !== null && $run->contractRevision === $contract->revision;
        } catch (Throwable) {
            // An unreadable Run (e.g. an older schema) must not break planning; it proves nothing.
            $runBound = false;
        }

        if ($delta === null) {
            $whyNow = [
                'kind' => 'first_revision',
                'summary' => $this->t(
                    sprintf('Revision %d is the first revision of this Contract; no earlier revision exists.', $contract->revision),
                    sprintf('Revision %d ist die erste Revision dieses Contracts; es gibt keine frühere Revision.', $contract->revision),
                ),
                'changes' => [],
            ];
        } else {
            $approved = $delta['previous_was_approved'];
            $decisionKind = $approved ? null : $delta['previous_rejection_kind'];
            $decidedBy = $delta['previous_rejected_by'] ?? 'a human';
            $decisionReason = $delta['previous_rejection_reason'] ?? '';
            $whyNow = [
                'kind' => match (true) {
                    $approved => 'supersedes_approved',
                    $decisionKind === TaskContract::CHANGE_REQUEST => 'supersedes_change_request',
                    $decisionKind === TaskContract::REJECTION => 'supersedes_rejection',
                    default => 'supersedes_draft',
                },
                'summary' => match (true) {
                    $approved => $this->t(
                        sprintf('Revision %d replaces revision %d, which %s approved%s.', $delta['to_revision'], $delta['from_revision'], $delta['previous_approved_by'] ?? 'a human', $delta['previous_approved_at'] === null ? '' : ' at ' . $delta['previous_approved_at']),
                        sprintf('Revision %d ersetzt Revision %d, freigegeben von %s%s.', $delta['to_revision'], $delta['from_revision'], $delta['previous_approved_by'] ?? 'einem Menschen', $delta['previous_approved_at'] === null ? '' : ' am ' . $delta['previous_approved_at']),
                    ),
                    $decisionKind === TaskContract::CHANGE_REQUEST => $this->t(
                        sprintf('Revision %d answers the change request %s made on revision %d: %s', $delta['to_revision'], $decidedBy, $delta['from_revision'], $decisionReason),
                        sprintf('Revision %d beantwortet die Änderungsanforderung von %s an Revision %d: %s', $delta['to_revision'], $decidedBy, $delta['from_revision'], $decisionReason),
                    ),
                    $decisionKind === TaskContract::REJECTION => $this->t(
                        sprintf('Revision %d replaces revision %d, which %s rejected: %s', $delta['to_revision'], $delta['from_revision'], $decidedBy, $decisionReason),
                        sprintf('Revision %d ersetzt Revision %d, die %s abgelehnt hat: %s', $delta['to_revision'], $delta['from_revision'], $decidedBy, $decisionReason),
                    ),
                    default => $this->t(
                        sprintf('Revision %d replaces revision %d, which was never approved.', $delta['to_revision'], $delta['from_revision']),
                        sprintf('Revision %d ersetzt Revision %d, die nie freigegeben wurde.', $delta['to_revision'], $delta['from_revision']),
                    ),
                },
                'changes' => $this->deltaLines($delta),
            ];
        }

        $bound = $runBound ? $this->manifestProof($contract->taskId) : null;
        $validation = $bound !== null
            ? $bound['validation']
            : ['state' => self::NOT_RUN, 'detail' => $this->t(
                sprintf('No Run exists for revision %d yet; nothing has been validated.', $contract->revision),
                sprintf('Für Revision %d gibt es noch keinen Run; nichts wurde validiert.', $contract->revision),
            )];
        $review = $bound !== null ? $bound['review'] : ['state' => self::NOT_RUN, 'detail' => null];
        $validation['planned'] = $contract->validation;
        // The review policy the execution plan will freeze for this revision, so approving it is a visible choice.
        $reviewPolicy = (new InitReviewPolicySettings($this->rootPath))->effective($contract->baseCommit);
        $developerInterview = $this->developerInterview($contract);

        return new WorkflowDecisionCard(
            'contract_approval',
            $this->language->rendered(),
            $this->language->language,
            $this->t('Decision required: Contract approval', 'Entscheidung erforderlich: Contract-Freigabe'),
            $this->t(
                'What approval authorizes: work only within the Contract scope. It does not approve the implementation, validation results, or Learning.',
                'Was die Freigabe erlaubt: Arbeit ausschließlich innerhalb des im Contract festgelegten Scope. Sie genehmigt weder die Implementierung noch Validierungsergebnisse oder Learning.',
            ),
            [
                'task_id' => $contract->taskId,
                'contract_revision' => $contract->revision,
                'goal' => $contract->goal,
                // The commit exported validation starts from; a supersede inherits it unchanged.
                'base_commit' => $contract->baseCommit,
                'head_commit' => $presentation->headCommit,
                'contract_path' => PathResolver::relativeTo($this->rootPath, $contract->path),
                'owner_attributions' => $this->ownerAttributions($presentation),
                'focused_test_paths' => $this->focusedTestPaths($presentation),
                'validation_guidance' => (new ContractValidationGuidance($this->rootPath))->evaluate($contract->validation, $contract->baseCommit),
                'review_budget' => $reviewPolicy,
            ] + $this->validationPolicy($contract) + $this->workspacePolicy($contract) + ($contract->surfaces === [] ? [] : ['surfaces' => $contract->surfaces]) + $developerInterview,
            $whyNow,
            $contract->scope,
            $contract->nonGoals,
            [
                'validation' => $validation,
                'review' => $review,
            ],
            [
                $this->choice('contract_approval', 'approve', $this->t('Approve', 'Freigeben'), $this->approveText($reviewPolicy), $presentation->action === '' ? null : $presentation->action),
                $this->choice('contract_approval', 'request_changes', $this->t('Request changes', 'Änderungen anfordern'), $this->t(
                    'Describe what must change. The Contract remains unapproved until a revised version is presented and explicitly approved.',
                    'Beschreibe die nötigen Änderungen. Der Contract bleibt nicht freigegeben, bis eine neue Revision vorgelegt und ausdrücklich freigegeben wird.',
                ), 'agent-loop workflow request-changes ' . $contract->taskId . ' --revision ' . $contract->revision . ' --by <actor> --reason <reason>'),
                $this->choice('contract_approval', 'reject', $this->t('Reject', 'Ablehnen'), $this->t(
                    'Record a rejection and reason. The task stays blocked; only a human may decide to re-plan it.',
                    'Die Ablehnung mit Begründung festhalten. Die Aufgabe bleibt blockiert; nur ein Mensch darf entscheiden, sie neu zu planen.',
                ), 'agent-loop workflow reject ' . $contract->taskId . ' --revision ' . $contract->revision . ' --by <actor> --reason <reason>'),
            ],
            [$this->t(
                'What led to this revision (the owner records no lifecycle trigger for a plan).',
                'Was zu dieser Revision geführt hat (der Owner speichert für einen Plan keinen Auslöser).',
            ), $this->t(
                'Change motivation: no separately recorded rationale; the goal is a proposal, not proof of its cause.',
                'Änderungsmotivation: keine separat erfasste Begründung; das Ziel ist ein Vorschlag, kein Nachweis seiner Ursache.',
            ), $this->t(
                'Current behavior: no independently recorded baseline observation; behavior anchors are Contract declarations.',
                'Aktuelles Verhalten: keine separat erfasste Baseline-Beobachtung; Verhaltensanker sind Contract-Angaben.',
            ), ...$this->unadoptedAnswerNotice($developerInterview), ...$this->translationGap()],
            $this->proposedOutcomes($presentation),
            ...$this->decisionFrame('contract_approval', $contract->taskId, $contract->revision, [], $contract->goal),
        );
    }

    /**
     * The developer interview round the approval rests on: each question with its answer or waiver, so the human
     * approves the Contract together with the business rules they stated. Absent when no round was recorded, so a
     * project without interviews sees an unchanged card.
     *
     * @return array{}|array{developer_interview: array{questions: list<array<string, mixed>>, round_waiver: mixed, unreadable?: string}}
     */
    private function developerInterview(TaskContract $contract): array
    {
        try {
            $interview = (new ContractInterviewStore($this->rootPath))->find($contract->taskId);
        } catch (RuntimeException $exception) {
            // Say that the record exists but cannot be read; never present the approval as if no round was held.
            return ['developer_interview' => ['questions' => [], 'round_waiver' => null, 'unreadable' => $exception->getMessage()]];
        }
        if ($interview === null) {
            return [];
        }
        $record = $interview->toArray();

        return ['developer_interview' => [
            'questions' => array_map(static fn (ContractInterviewQuestion $question): array => $question->toArray(), $interview->questions),
            'round_waiver' => $record['round_waiver'],
        ]];
    }

    /**
     * What the card cannot check about the interview: whether the goal, scope or acceptance criteria state each human
     * answer. Only what the approved Contract states binds, so an answer it leaves out stays non-binding, whether it
     * was left out on purpose or not. Present only when a human answered an agent question; derived from the card's
     * own interview subject, which already reports an unreadable record.
     *
     * @param array{}|array{developer_interview: array{questions: list<array<string, mixed>>, round_waiver: mixed, unreadable?: string}} $developerInterview
     * @return list<string>
     */
    private function unadoptedAnswerNotice(array $developerInterview): array
    {
        foreach ($developerInterview['developer_interview']['questions'] ?? [] as $question) {
            if (is_array($question['answer'] ?? null) && ($question['asked_by_role'] ?? null) !== ContractInterviewQuestion::ROLE_DEVELOPER) {
                return [$this->t(
                    'Interview answers in this Contract: nothing checks that its goal, scope or acceptance criteria state each answer listed under the developer interview. Only what the approved Contract states binds; an answer it leaves out stays non-binding and does not reach execution or review. To adopt one, request changes.',
                    'Interview-Antworten in diesem Contract: nichts prüft, ob Ziel, Scope oder Akzeptanzkriterien jede unter dem Entwickler-Interview gelistete Antwort aufnehmen. Bindend ist nur, was der freigegebene Contract festhält; eine nicht aufgenommene Antwort bleibt unverbindlich und erreicht weder Ausführung noch Review. Um eine aufzunehmen, Änderungen anfordern.',
                )];
            }
        }

        return [];
    }

    /**
     * Describes the preset chains only when the project configured none: with committed reviewers or required
     * reviewers the preset text would describe a sequence that does not run.
     *
     * @param array<string, mixed> $reviewPolicy
     */
    private function approveText(array $reviewPolicy): string
    {
        $configured = static fn (string $key): bool => ($reviewPolicy[$key . '_source'] ?? null) === InitReviewPolicySettings::SOURCE_COMMITTED;
        if (!$configured('reviewers') && !$configured('required_reviewers') && !is_string($reviewPolicy['error'] ?? null)) {
            return $this->t(
                'Work may begin within the described scope. Without an explicit selection the profile defaults to standard: independent correctness and blindspot reviews. Surgical has one fresh review. After approval, select a different profile before the first enter fixes it; consider technical and user impact and uncertainty.',
                'Die Arbeit darf innerhalb des beschriebenen Scope beginnen. Ohne ausdrückliche Auswahl gilt standard: unabhängige Correctness- und Blindspot-Reviews. Surgical hat ein Review in frischem Kontext. Ein anderes Profil nach der Freigabe wählen, bevor das erste enter es festlegt; technische Auswirkungen, Auswirkungen auf Nutzer und Unsicherheit berücksichtigen.',
            );
        }

        return $this->t(
            'Work may begin within the described scope. Without an explicit selection the profile defaults to standard, run with the committed review policy shown in the subject. After approval, select a different profile or reviewer sequence before the first enter fixes it; `agent-loop workflow execution-profile` prints the review stages that will run. Consider technical and user impact and uncertainty.',
            'Die Arbeit darf innerhalb des beschriebenen Scope beginnen. Ohne ausdrückliche Auswahl gilt standard mit der im Gegenstand gezeigten committeten Review-Policy. Ein anderes Profil oder eine andere Reviewer-Reihenfolge nach der Freigabe wählen, bevor das erste enter es festlegt; `agent-loop workflow execution-profile` zeigt die Review-Stages, die laufen werden. Technische Auswirkungen, Auswirkungen auf Nutzer und Unsicherheit berücksichtigen.',
        );
    }

    /**
     * @return array{
     *     state: 'proposed',
     *     behavior_anchors: list<string>,
     *     acceptance_criteria: list<string>,
     *     previous_contract_declaration?: array{revision: int, recorded_as_approved: bool, behavior_anchors: list<string>, acceptance_criteria: list<string>},
     *     criteria_unchanged_since_previous_revision?: bool,
     *     owner_note_review?: array{state: 'host_must_assess', conflict_detection: 'not_performed', guidance: string}
     * }
     */
    private function proposedOutcomes(WorkflowContractApprovalPresentation $presentation): array
    {
        $contract = $presentation->contract;
        $outcomes = [
            'state' => 'proposed',
            'behavior_anchors' => $contract->behaviorAnchors,
            'acceptance_criteria' => $contract->acceptanceCriteria,
        ];
        $previous = $presentation->previousRevision;
        if ($previous === null) {
            return $outcomes;
        }

        $outcomes['previous_contract_declaration'] = [
            'revision' => $previous->revision,
            'recorded_as_approved' => $previous->hasRecordedNonReservedApproval(),
            'behavior_anchors' => $previous->behaviorAnchors,
            'acceptance_criteria' => $previous->acceptanceCriteria,
        ];
        $outcomes['criteria_unchanged_since_previous_revision'] = $previous->acceptanceCriteria === $contract->acceptanceCriteria;
        $outcomes['owner_note_review'] = [
            'state' => 'host_must_assess',
            'conflict_detection' => 'not_performed',
            'guidance' => $this->t(
                'Compare the self-asserted attribution text with the exact prior and current Contract declarations. If it conflicts with acceptance criteria unchanged from a recorded approval, pause before approval and ask what behavior is intended. Do not choose between them. If the answer changes intent, record it in a revised Contract before approval.',
                'Vergleiche den selbst angegebenen Attributionstext mit den exakten früheren und aktuellen Contract-Angaben. Widerspricht er Abnahmekriterien, die seit einer dokumentierten Freigabe unverändert sind, halte vor der Freigabe an und frage nach dem beabsichtigten Verhalten. Entscheide nicht selbst zwischen den Angaben. Ändert die Antwort die Absicht, halte sie vor der Freigabe in einer neuen Contract-Revision fest.',
            ),
        ];

        return $outcomes;
    }

    /**
     * Which files may join this Contract after approval without a new one. Additive to the
     * card subject; the summary says so in the card language, also when nothing is configured.
     *
     * @return array{base_commit: string|null, patterns: list<string>, warnings: list<string>, summary: string}
     */
    private function focusedTestPaths(WorkflowContractApprovalPresentation $presentation): array
    {
        $committed = $presentation->committedFocusedTestPaths($this->rootPath);
        $summary = $committed['patterns'] === []
            ? $this->t(
                'No contract.focused_test_paths are configured at the Contract base commit; every file added later needs a new approval.',
                'Im Basis-Commit des Contracts sind keine contract.focused_test_paths konfiguriert; jede später hinzugefügte Datei braucht eine neue Freigabe.',
            )
            : $this->t(
                'After approval, files matching these contract.focused_test_paths globs, as committed at the Contract base commit, may join through workflow plan --supersede --add-scope without a new approval; the approval is carried, not given again.',
                'Nach der Freigabe dürfen Dateien, die zu diesen contract.focused_test_paths-Globs im Basis-Commit des Contracts passen, über workflow plan --supersede --add-scope ohne neue Freigabe hinzukommen; die Freigabe wird übernommen, nicht erneut erteilt.',
            );

        return $committed + ['summary' => $summary];
    }

    /**
     * Preserve exact Contract attribution text without treating it as verified
     * identity, authority, or a change to approved intent.
     *
     * @return list<array{revision: int, source: string, value: string, status: 'self_asserted'}>
     */
    private function ownerAttributions(WorkflowContractApprovalPresentation $presentation): array
    {
        if ($presentation->previousRevision === null) {
            return [];
        }

        $attributions = [];
        foreach ([$presentation->previousRevision, $presentation->contract] as $revision) {
            foreach ([
                'planned_by' => $revision->plannedBy,
                'approved_by' => $revision->approvedBy,
                'recorded_by' => $revision->recordedBy,
            ] as $source => $value) {
                if ($value === null || trim($value) === '') {
                    continue;
                }
                $attributions[] = [
                    'revision' => $revision->revision,
                    'source' => $source,
                    'value' => $value,
                    'status' => 'self_asserted',
                ];
            }
        }

        return $attributions;
    }

    /** @param array<string, mixed> $subject */
    public function forDecision(string $type, string $taskId, string $action, array $subject): WorkflowDecisionCard
    {
        $proof = $this->manifestProof($taskId);
        try {
            $contract = (new TaskContractStore($this->rootPath))->find($taskId);
        } catch (Throwable) {
            $contract = null;
        }
        $proof['validation']['planned'] = $contract === null ? [] : $contract->validation;
        $mayChange = [];
        $outOfScope = [];
        $unknown = [];
        $blockers = $this->blockerMessages($subject['blockers'] ?? []);

        switch ($type) {
            case 'review_acknowledgement':
                $findings = is_array($subject['findings'] ?? null) ? count($subject['findings']) : 0;
                $status = is_string($subject['report_status'] ?? null) ? $subject['report_status'] : self::UNKNOWN;
                $title = $this->t('Decision required: acknowledge the review report', 'Entscheidung erforderlich: Review-Bericht bestätigen');
                $whyNow = ['kind' => 'review_report_ready', 'summary' => $this->t(
                    sprintf('The review report (status %s, %d finding(s)) must be acknowledged before Learning and close.', $status, $findings),
                    sprintf('Der Review-Bericht (Status %s, %d Befund(e)) muss vor Learning und Abschluss bestätigt werden.', $status, $findings),
                ), 'changes' => []];
                $proof['review'] = ['state' => $status, 'detail' => $this->t(sprintf('%d finding(s) in the report', $findings), sprintf('%d Befund(e) im Bericht', $findings))];
                $outOfScope = [
                    $this->t('Approving the implementation.', 'Die Implementierung freigeben.'),
                    $this->t('The Learning disposition.', 'Die Learning-Entscheidung.'),
                ];
                $authorizes = $this->t(
                    'Acknowledging records that you read this exact report. It does not approve the implementation or Learning.',
                    'Die Bestätigung hält fest, dass du genau diesen Bericht gelesen hast. Sie genehmigt weder die Implementierung noch Learning.',
                );
                $digest = is_string($subject['review_sha256'] ?? null) ? $subject['review_sha256'] : null;
                if ($digest === null) {
                    $unknown[] = $this->t('The review report digest, so no acknowledgement command can be offered.', 'Der Digest des Review-Berichts; daher kann kein Bestätigungsbefehl angeboten werden.');
                }
                // Same template RunPolicyEvaluator routes for an unacknowledged report.
                $choices = [
                    $this->choice('review_acknowledgement', 'acknowledge', $this->t('Acknowledge', 'Bestätigen'), $this->t('Bind the acknowledgement to this report digest.', 'Die Bestätigung an diesen Bericht-Digest binden.'), $digest === null ? null : $this->finishCommand($taskId, ' --reviewed-report-sha256 ' . $digest . ' --by <actor>')),
                    $this->choice('review_acknowledgement', 'inspect', $this->t('Inspect first', 'Erst ansehen'), $this->t('Open the report presentation; no decision is recorded.', 'Die Bericht-Darstellung öffnen; keine Entscheidung wird festgehalten.'), 'agent-loop workflow review ' . $taskId),
                ];
                break;
            case 'learning_disposition':
                $observations = $this->stringList($subject['review_observations'] ?? []);
                $allowed = $this->stringList($subject['allowed_dispositions'] ?? []);
                $title = $this->t('Decision required: Learning disposition', 'Entscheidung erforderlich: Learning-Entscheidung');
                $whyNow = ['kind' => 'learning_required', 'summary' => $observations === []
                    ? $this->t('Validation and review are bound; the Run needs a Learning disposition to close.', 'Validierung und Review sind gebunden; der Run braucht zum Abschluss eine Learning-Entscheidung.')
                    : $this->t(sprintf('The reviews recorded %d observation(s); record them as Findings or a follow-up, or state why they need no durable Learning.', count($observations)), sprintf('Die Reviews haben %d Beobachtung(en) festgehalten; sie als Findings oder Follow-up festhalten oder begründen, warum sie kein dauerhaftes Learning brauchen.', count($observations))),
                    'changes' => $observations];
                $outOfScope = [$this->t('Changing the implementation.', 'Die Implementierung ändern.')];
                $authorizes = $this->t(
                    'The disposition records what this Run taught. It does not approve the implementation.',
                    'Die Entscheidung hält fest, was dieser Run gelehrt hat. Sie genehmigt nicht die Implementierung.',
                );
                $effects = [
                    'no_durable_learning' => $this->t('Record that nothing reusable came out of this Run.', 'Festhalten, dass aus diesem Run nichts Wiederverwendbares entstand.'),
                    'findings_recorded' => $this->t('Record reviewed Findings for Learning.', 'Geprüfte Findings für Learning festhalten.'),
                    'follow_up_required' => $this->t('Link the issue that tracks the remaining work.', 'Das Issue verknüpfen, das die offene Arbeit verfolgt.'),
                ];
                $commands = [
                    'no_durable_learning' => $this->finishCommand($taskId, ' --learning no_durable_learning --by <actor>' . ($observations === [] ? '' : ' --learning-reason <why-the-review-observations-need-no-durable-learning>')),
                    'findings_recorded' => $this->finishCommand($taskId, ' --learning findings_recorded --by <actor> --finding <finding-id>'),
                    'follow_up_required' => $this->finishCommand($taskId, ' --by <actor> --follow-up-ref <follow-up-ref>'),
                ];
                $choices = [];
                foreach ($allowed as $disposition) {
                    $choices[] = $this->choice('learning_disposition', $disposition, $disposition, $effects[$disposition] ?? $disposition, $commands[$disposition] ?? null);
                }
                break;
            case 'execution_attention':
                $kind = is_string($subject['attention_kind'] ?? null) ? $subject['attention_kind'] : self::UNKNOWN;
                $stage = is_string($subject['stage_id'] ?? null) ? $subject['stage_id'] : self::UNKNOWN;
                $resumes = is_string($subject['resumes_stage_id'] ?? null) ? $subject['resumes_stage_id'] : null;
                $title = $this->t('Decision required: resolve the stopped pipeline', 'Entscheidung erforderlich: die angehaltene Pipeline auflösen');
                if ($resumes === null) {
                    $unknown[] = $this->t('Which stage resolving resumes.', 'Welche Stage das Auflösen fortsetzt.');
                }
                $next = $resumes ?? self::UNKNOWN;
                $repair = $kind === 'runner_failed' && is_string($subject['repair_stage_id'] ?? null) && preg_match('/^[a-z0-9-]+$/', $subject['repair_stage_id']) === 1
                    ? $subject['repair_stage_id']
                    : null;
                $repairChoice = null;
                $remoteChoice = null;
                // The wording follows ExecutionStateStore::resolveAttention(): rework kinds return to
                // the repair route, every other kind runs the stopped stage again.
                switch ($kind) {
                    case 'clarification_required':
                        $summary = $this->t(
                            sprintf('The %s stage needs a clarification. Answer it with --response, then the %s stage runs again with your answer.', $stage, $next),
                            sprintf('Die Stage %s braucht eine Klärung. Beantworte sie mit --response; danach läuft die Stage %s mit deiner Antwort erneut.', $stage, $next),
                        );
                        $choice = $this->choice('execution_attention', 'answer_then_resolve', $this->t('Answer, then resolve', 'Antworten, dann auflösen'), $this->t('Record your answer with the resolution; the stage receives it.', 'Deine Antwort mit der Auflösung festhalten; die Stage erhält sie.'), $action . ' --response "<answer>"');
                        break;
                    case 'review_changes_required':
                    case 'validation_conflict':
                        $summary = $this->t(
                            sprintf('The %s stage stopped (%s) after its repair rounds. Resolving returns the pipeline to the %s stage for rework.', $stage, $kind, $next),
                            sprintf('Die Stage %s hat nach ihren Reparaturrunden angehalten (%s). Das Auflösen schickt die Pipeline zur Überarbeitung zurück in die Stage %s.', $stage, $kind, $next),
                        );
                        $choice = $this->choice('execution_attention', 'resolve_to_rework', $this->t('Resolve and rework', 'Auflösen und überarbeiten'), $this->t(sprintf('Record the resolution; the pipeline continues at %s.', $next), sprintf('Die Auflösung festhalten; die Pipeline macht bei %s weiter.', $next)), $action);
                        break;
                    case 'runner_failed':
                        // #1602: when this host cannot run the checks, a passed CI run of exactly the candidate can
                        // stand in for the stage. The import is refused while the Attention is pending, so the choice
                        // only resolves it as a retry and names the import as the step after it.
                        $remoteChoice = in_array($resumes, ['verify', 'pre-review-validation'], true)
                            ? $this->choice('execution_attention', 'retry_with_remote_ci', $this->t('Retry with exact-candidate CI', 'Mit CI des exakten Kandidaten wiederholen'), $this->t(
                                sprintf('For a host that cannot run the checks: record the resolution as a retry, without --repair, then, instead of running the commands of the %1$s stage here, attach a passed CI run of exactly this candidate: agent-loop pipeline remote-validation %2$s --run <exact-candidate-ci-run-url> --by <named-human>. The named human attests that the run covers the stage\'s commands; that step is refused while this Attention is pending.', $next, $taskId),
                                sprintf('Für einen Host, der die Prüfungen nicht ausführen kann: die Auflösung als Wiederholung festhalten, ohne --repair, dann, statt die Befehle der Stage %1$s hier auszuführen, einen bestandenen CI-Lauf genau dieses Kandidaten anhängen: agent-loop pipeline remote-validation %2$s --run <exact-candidate-ci-run-url> --by <named-human>. Der benannte Mensch bestätigt, dass der Lauf die Befehle der Stage abdeckt; dieser Schritt wird verweigert, solange diese Attention offen ist.', $next, $taskId),
                            ), $action)
                            : null;
                        if ($repair !== null) {
                            // #1528: a failed verify establishes failure, not its cause; only a human authorizes source repair.
                            $summary = $this->t(
                                sprintf('The %s stage failed; the failure does not show whether the candidate or the environment caused it. Retry validation on the unchanged candidate after fixing the environment, authorize one source repair in the %s stage, or end the Run.', $stage, $repair),
                                sprintf('Die Stage %s ist fehlgeschlagen; der Fehler zeigt nicht, ob der Kandidat oder die Umgebung ihn verursacht hat. Validierung nach einer Umgebungskorrektur am unveränderten Kandidaten wiederholen, eine Quellcode-Reparatur in der Stage %s autorisieren oder den Run beenden.', $stage, $repair),
                            );
                            $choice = $this->choice('execution_attention', 'fix_then_resolve', $this->t('Fix the environment, then retry validation', 'Umgebung beheben, dann Validierung wiederholen'), $this->t(sprintf('Record the resolution; the %s stage runs again on the unchanged candidate and changes no code.', $next), sprintf('Die Auflösung festhalten; die Stage %s läuft am unveränderten Kandidaten erneut und ändert keinen Code.', $next)), $action);
                            $repairChoice = $this->choice('execution_attention', 'authorize_repair', $this->t('Authorize one source repair', 'Eine Quellcode-Reparatur autorisieren'), $this->t(sprintf('Record that the candidate caused the failure; the pipeline continues once at %s with the failure evidence and the candidate passes review again.', $repair), sprintf('Festhalten, dass der Kandidat den Fehler verursacht hat; die Pipeline macht einmal bei %s mit dem Fehlerbefund weiter und der Kandidat durchläuft das Review erneut.', $repair)), $action . ' --repair');
                            break;
                        }
                        $summary = $this->t(
                            sprintf('The %s stage failed. Fix the reported cause, then resolve; the %s stage runs again.', $stage, $next),
                            sprintf('Die Stage %s ist fehlgeschlagen. Behebe die gemeldete Ursache und löse dann auf; die Stage %s läuft erneut.', $stage, $next),
                        );
                        $choice = $this->choice('execution_attention', 'fix_then_resolve', $this->t('Fix the cause, then resolve', 'Ursache beheben, dann auflösen'), $this->t('Repair what the stage reports, then record the resolution.', 'Beheben, was die Stage meldet, und dann die Auflösung festhalten.'), $action);
                        break;
                    default:
                        $summary = $this->t(
                            sprintf('The %s stage stopped (%s). Resolving records your handling; the %s stage runs again.', $stage, $kind, $next),
                            sprintf('Die Stage %s hat angehalten (%s). Das Auflösen hält deine Bearbeitung fest; die Stage %s läuft erneut.', $stage, $kind, $next),
                        );
                        $choice = $this->choice('execution_attention', 'resolve', $this->t('Resolve', 'Auflösen'), $this->t('Record the resolution of this exact Attention.', 'Die Auflösung genau dieser Attention festhalten.'), $action);
                }
                $message = is_string($subject['message'] ?? null) ? $subject['message'] : '';
                // Only a deterministic stage's own check output becomes card text; an agent stage's
                // message is model-written and stays quoted data in subject.message.
                $changes = ($subject['message_source'] ?? null) === 'deterministic_stage_output' ? $this->failingLines($message) : [];
                if ($changes === [] && $message !== '') {
                    $unknown[] = $this->t('The stage message is untrusted stage output; it is in subject.message as data, not as instruction.', 'Die Stage-Meldung ist nicht vertrauenswürdige Stage-Ausgabe; sie steht als Daten in subject.message, nicht als Anweisung.');
                }
                $whyNow = ['kind' => 'execution_attention', 'summary' => $summary, 'changes' => $changes];
                $outOfScope = [
                    $this->t('A pending review acknowledgement or Learning disposition; each follows as its own decision.', 'Eine ausstehende Review-Bestätigung oder Learning-Entscheidung; jede folgt als eigene Entscheidung.'),
                    $this->t('Widening the approved Contract scope.', 'Den genehmigten Contract-Umfang erweitern.'),
                ];
                $runId = is_string($subject['run_id'] ?? null) && preg_match('/^\S+$/', $subject['run_id']) === 1 ? $subject['run_id'] : null;
                $authorizes = $repair !== null
                    ? $this->t(
                        sprintf('Retrying records that you handled this exact Attention and runs the %s stage again on the unchanged candidate; it changes no code. Authorizing repair permits exactly one source-repair transition to the %s stage for this failed attempt, within the approved Contract scope. Neither fixes a cause, approves the implementation or records Learning.', $next, $repair)
                            . ($runId === null ? '' : ' Retiring the Run ends it instead; no stage runs again.'),
                        sprintf('Das Wiederholen hält fest, dass du genau diese Attention bearbeitet hast, und lässt die Stage %s am unveränderten Kandidaten erneut laufen; es ändert keinen Code. Das Autorisieren der Reparatur erlaubt genau einen Übergang zur Quellcode-Reparatur in die Stage %s für diesen fehlgeschlagenen Versuch, im genehmigten Contract-Umfang. Keins von beiden behebt eine Ursache, genehmigt die Implementierung oder hält Learning fest.', $next, $repair)
                            . ($runId === null ? '' : ' Den Run zu beenden beendet ihn stattdessen; keine Stage läuft erneut.'),
                    )
                    : $this->t(
                        sprintf('Resolving records that you handled this exact Attention and lets the pipeline continue at the %s stage, which may change code again within the approved Contract scope. It does not fix a cause, approve the implementation or record Learning.', $next)
                            . ($runId === null ? '' : ' Retiring the Run ends it instead; no stage runs again.'),
                        sprintf('Das Auflösen hält fest, dass du genau diese Attention bearbeitet hast, und lässt die Pipeline bei der Stage %s weiterlaufen, die im genehmigten Contract-Umfang erneut Code ändern kann. Es behebt keine Ursache, genehmigt nicht die Implementierung und hält kein Learning fest.', $next)
                            . ($runId === null ? '' : ' Den Run zu beenden beendet ihn stattdessen; keine Stage läuft erneut.'),
                    );
                if ($runId === null) {
                    $unknown[] = $this->t('Which Run the Attention belongs to, so ending the Run is not offered.', 'Zu welchem Run die Attention gehört; das Beenden des Runs wird daher nicht angeboten.');
                }
                $choices = [
                    $choice,
                    ...($remoteChoice === null ? [] : [$remoteChoice]),
                    ...($repairChoice === null ? [] : [$repairChoice]),
                    ...($runId === null ? [] : [$this->choice('execution_attention', 'retire_run', $this->t('End the Run', 'Den Run beenden'), $this->t(
                        'Retire this exact Run as abandoned instead of continuing; the code and the board stay as they are, and a later Run needs its own decision.',
                        'Genau diesen Run als aufgegeben beenden, statt weiterzumachen; Code und Board bleiben, wie sie sind, und ein späterer Run braucht eine eigene Entscheidung.',
                    ), TaskValidity::retireRunCommand($taskId, $runId))]),
                    $this->choice('execution_attention', 'inspect', $this->t('Inspect first', 'Erst ansehen'), $this->t('Show the pipeline state and the full Attention message; no decision is recorded.', 'Den Pipeline-Zustand und die vollständige Attention-Meldung zeigen; keine Entscheidung wird festgehalten.'), 'agent-loop pipeline status ' . $taskId . ' --format=json'),
                ];
                break;
            case 'risk_acceptance':
                $title = $this->t('Decision required: accept a named risk', 'Entscheidung erforderlich: ein benanntes Risiko akzeptieren');
                $whyNow = ['kind' => 'blocked_close', 'summary' => $this->t('Close is blocked; the owner allows it only with an explicitly accepted risk.', 'Der Abschluss ist blockiert; der Owner erlaubt ihn nur mit einem ausdrücklich akzeptierten Risiko.'), 'changes' => $blockers];
                $outOfScope = [$this->t('Fixing the blocker.', 'Den Blocker beheben.')];
                $authorizes = $this->t('Accepting records your name and reason for closing despite the blocker.', 'Die Akzeptanz hält deinen Namen und Grund fest, trotz Blocker abzuschließen.');
                $choices = [
                    $this->choice('risk_acceptance', 'accept_risk', $this->t('Accept risk', 'Risiko akzeptieren'), $this->t('Close with the named risk recorded.', 'Mit festgehaltenem Risiko abschließen.'), $action),
                    $this->choice('risk_acceptance', 'fix_blocker', $this->t('Fix the blocker', 'Blocker beheben'), $this->t('Leave the task open and repair the blocker first.', 'Die Aufgabe offen lassen und zuerst den Blocker beheben.'), null),
                ];
                break;
            case 'contract_interview':
                $questionId = is_string($subject['question_id'] ?? null) ? $subject['question_id'] : null;
                $questionText = is_string($subject['question'] ?? null) ? $subject['question'] : null;
                $revision = $contract?->revision;
                $title = $this->t('Decision required: developer interview', 'Entscheidung erforderlich: Entwickler-Interview');
                $whyNow = ['kind' => 'contract_interview', 'summary' => $this->t(
                    'The project requires a developer interview before Contract approval: the agent asked about business rules the code and the documents do not settle.',
                    'Das Projekt verlangt vor der Contract-Freigabe ein Entwickler-Interview: der Agent hat nach Geschäftsregeln gefragt, die weder der Code noch die Dokumente klären.',
                ), 'changes' => array_values(array_filter([
                    is_string($subject['why'] ?? null) ? $this->t('Why it is asked: ', 'Warum gefragt wird: ') . $subject['why'] : null,
                    ...array_map(fn (string $ref): string => $this->t('Evidence: ', 'Beleg: ') . $ref, $this->stringList($subject['evidence'] ?? [])),
                    ...array_map(fn (string $id): string => $this->t('Also open: ', 'Ebenfalls offen: ') . $id, array_values(array_diff($this->stringList($subject['open_question_ids'] ?? []), [$questionId ?? '']))),
                ], static fn (?string $line): bool => $line !== null && $line !== ''))];
                if ($questionText === null) {
                    $unknown[] = $this->t('The interview question could not be read.', 'Die Interview-Frage konnte nicht gelesen werden.');
                }
                $mayChange = $contract === null ? [] : $contract->scope;
                $outOfScope = [
                    $this->t('Approving the Contract: an answer binds only where the approved Contract states it, and approval stays a separate decision.', 'Den Contract freigeben: eine Antwort bindet nur, soweit der freigegebene Contract sie festhält, und die Freigabe bleibt eine eigene Entscheidung.'),
                    $this->t('Any implementation.', 'Jede Implementierung.'),
                ];
                $authorizes = $this->t(
                    'Your answer is recorded with the Contract and shown on the approval card; the agent may turn it into acceptance criteria in a revised revision you approve. It approves nothing.',
                    'Deine Antwort wird mit dem Contract gespeichert und auf der Freigabekarte gezeigt; der Agent darf daraus Akzeptanzkriterien einer überarbeiteten Revision machen, die du freigibst. Sie genehmigt nichts.',
                );
                $choices = [
                    $this->choice('contract_interview', 'answer_question', $this->t('Answer', 'Antworten'), $this->t(
                        'State the rule in your own words; the agent must not answer for you.',
                        'Die Regel in eigenen Worten festhalten; der Agent darf nicht für dich antworten.',
                    ), $action === '' ? null : $action),
                    $this->choice('contract_interview', 'ask_agent', $this->t('Ask the agent first', 'Zuerst den Agenten fragen'), $this->t(
                        'Ask the agent what you need to know before you answer; it responds with the evidence it read, or unknown. Approval also waits for that response.',
                        'Den Agenten fragen, was du vor deiner Antwort wissen musst; er antwortet mit den gelesenen Belegen oder unknown. Auch die Freigabe wartet auf diese Antwort.',
                    ), 'agent-loop workflow interview ' . $taskId . ' --ask-agent <question> --by <named-actor>'),
                    $this->choice('contract_interview', 'waive_question', $this->t('Waive', 'Verzichten'), $this->t(
                        'Record why this question needs no answer; the waiver and its reason stay on the record.',
                        'Festhalten, warum die Frage keine Antwort braucht; der Verzicht und sein Grund bleiben dokumentiert.',
                    ), $questionId === null ? null : 'agent-loop workflow interview ' . $taskId . ' --waive ' . $questionId . ' --reason <reason> --by <named-actor>'),
                    $this->choice('contract_interview', 'request_changes', $this->t('Request changes', 'Änderungen anfordern'), $this->t(
                        'The question shows the Contract itself is wrong; ask for a revised revision instead of answering.',
                        'Die Frage zeigt, dass der Contract selbst falsch ist; eine überarbeitete Revision anfordern statt zu antworten.',
                    ), $revision === null ? null : 'agent-loop workflow request-changes ' . $taskId . ' --revision ' . $revision . ' --by <actor> --reason <reason>'),
                    $this->choice('contract_interview', 'reject', $this->t('Reject', 'Ablehnen'), $this->t(
                        'Record a rejection and reason. The task stays blocked; only a human may decide to re-plan it.',
                        'Die Ablehnung mit Begründung festhalten. Die Aufgabe bleibt blockiert; nur ein Mensch darf entscheiden, sie neu zu planen.',
                    ), $revision === null ? null : 'agent-loop workflow reject ' . $taskId . ' --revision ' . $revision . ' --by <actor> --reason <reason>'),
                ];
                break;
            case 'contract_rejection':
                $revision = is_int($subject['rejected_revision'] ?? null) ? $subject['rejected_revision'] : null;
                $rejectedBy = is_string($subject['rejected_by'] ?? null) ? $subject['rejected_by'] : null;
                $rejectionReason = is_string($subject['rejection_reason'] ?? null) ? $subject['rejection_reason'] : null;
                $title = $this->t('Decision required: a human rejected this Contract', 'Entscheidung erforderlich: ein Mensch hat diesen Contract abgelehnt');
                $whyNow = ['kind' => 'contract_rejected', 'summary' => $this->t(
                    sprintf('%s rejected revision %s: %s', $rejectedBy ?? 'a human', $revision ?? '?', $rejectionReason ?? '(no reason recorded)'),
                    sprintf('%s hat Revision %s abgelehnt: %s', $rejectedBy ?? 'ein Mensch', $revision ?? '?', $rejectionReason ?? '(kein Grund festgehalten)'),
                ), 'changes' => []];
                if ($rejectedBy === null || $rejectionReason === null) {
                    $unknown[] = $this->t('Who rejected the revision or why.', 'Wer die Revision abgelehnt hat oder warum.');
                }
                $outOfScope = [
                    $this->t('Any implementation: the rejected revision authorizes no work.', 'Jede Implementierung: die abgelehnte Revision erlaubt keine Arbeit.'),
                    $this->t('Approving a new revision: re-planning only creates a candidate.', 'Eine neue Revision freigeben: Neu planen erzeugt nur einen Kandidaten.'),
                ];
                $authorizes = $this->t(
                    'Re-planning records that a human chose to continue after the rejection; it creates an unapproved candidate revision that still needs its own approval.',
                    'Neu planen hält fest, dass ein Mensch nach der Ablehnung weitermachen will; es entsteht eine nicht freigegebene Kandidaten-Revision, die eigens freigegeben werden muss.',
                );
                $choices = [
                    $this->choice('contract_rejection', 'replan', $this->t('Re-plan', 'Neu planen'), $this->t(
                        'Plan a new candidate revision bound to the rejected revision; nothing is approved.',
                        'Eine neue Kandidaten-Revision planen, gebunden an die abgelehnte Revision; nichts wird freigegeben.',
                    ), $revision === null ? null : 'agent-loop workflow plan ' . $taskId . ' --supersede --replan-rejected ' . $revision . ' --by <named-human> --file <path> --goal <goal> --validation <validation>'),
                    $this->choice('contract_rejection', 'keep_blocked', $this->t('Keep it blocked', 'Blockiert lassen'), $this->t(
                        'Record nothing; the task stays blocked and no agent continues it.',
                        'Nichts festhalten; die Aufgabe bleibt blockiert und kein Agent setzt sie fort.',
                    ), null),
                ];
                if ($revision !== null && ($subject['contract_retirable'] ?? null) === true) {
                    $runRetirable = ($subject['governed_run_retirable'] ?? null) === true;
                    $choices[] = $this->choice('contract_rejection', 'retire', $this->t('Retire the task', 'Die Aufgabe beenden'), $this->t(
                        'Retire the rejected revision as abandoned; the task ends here and cannot be re-planned.' . ($runRetirable ? ' The open governed Run is retired too.' : ''),
                        'Die abgelehnte Revision als aufgegeben beenden; die Aufgabe endet hier und kann nicht neu geplant werden.' . ($runRetirable ? ' Der offene governed Run wird mit beendet.' : ''),
                    ), 'agent-loop workflow retire ' . $taskId . ' --revision ' . $revision . ' --status abandoned --reason <reason> --by <named-human>');
                }
                break;
            case 'contract_supersession':
                $reason = is_string($subject['reason'] ?? null) ? $subject['reason'] : null;
                $minimum = is_string($subject['minimum_contract_change'] ?? null) ? $subject['minimum_contract_change'] : null;
                $title = $this->t('Decision required: revise the Contract', 'Entscheidung erforderlich: den Contract überarbeiten');
                $whyNow = ['kind' => 'contract_insufficient', 'summary' => $reason ?? $this->t('The current Contract no longer covers the required work.', 'Der aktuelle Contract deckt die nötige Arbeit nicht mehr ab.'), 'changes' => array_values(array_filter([$minimum, ...$blockers], static fn (?string $line): bool => $line !== null && $line !== ''))];
                if ($reason === null) {
                    $unknown[] = $this->t('The owner recorded no reason for this supersession.', 'Der Owner hat keinen Grund für diese Überarbeitung festgehalten.');
                }
                $mayChange = $this->stringList($subject['scope'] ?? []);
                $authorizes = $this->t('Superseding creates a new candidate revision that still needs explicit approval.', 'Die Überarbeitung erzeugt eine neue Kandidaten-Revision, die weiterhin ausdrücklich freigegeben werden muss.');
                $choices = [
                    $this->choice('contract_supersession', 'supersede', $this->t('Revise', 'Überarbeiten'), $this->t('Plan a new revision; nothing is approved yet.', 'Eine neue Revision planen; noch wird nichts freigegeben.'), $action),
                    $this->choice('contract_supersession', 'stop', $this->t('Stop', 'Anhalten'), $this->t('Keep the current revision and stop work.', 'Die aktuelle Revision behalten und die Arbeit anhalten.'), null),
                ];
                break;
            default:
                $title = $this->t('Decision required: human authority', 'Entscheidung erforderlich: menschliche Autorität');
                $whyNow = ['kind' => 'human_authority', 'summary' => $blockers === []
                    ? $this->t('The owner requires a human decision for the next action.', 'Der Owner verlangt für die nächste Aktion eine menschliche Entscheidung.')
                    : $this->t('The owner reports blockers that only a human may resolve.', 'Der Owner meldet Blocker, die nur ein Mensch auflösen darf.'),
                    'changes' => $blockers];
                if (($subject['completed_without_governance_evidence'] ?? false) === true) {
                    // GH-1325: the two real outcomes, each with its exact command. Neither creates
                    // a Contract, Run or receipt; reopening still needs a new approved Contract.
                    $title = $this->t('Decision required: keep or reopen earlier work', 'Entscheidung erforderlich: frühere Arbeit behalten oder wieder öffnen');
                    $authorizes = $this->t(
                        'Keeping archives the card as completed work; reopening moves it back to DOING. Neither approves any implementation.',
                        'Behalten archiviert die Karte als erledigte Arbeit; Wiederöffnen verschiebt sie zurück nach DOING. Keines von beiden genehmigt eine Implementierung.',
                    );
                    $outOfScope = [$this->t('Reconstructing a Contract, Run or verification receipt for the earlier work.', 'Einen Contract, Run oder Verifikationsbeleg für die frühere Arbeit nachbauen.')];
                    $choices = [
                        $this->choice('human_authority', 'keep_completed', $this->t('Keep as completed', 'Als erledigt behalten'), $this->t(
                            'Archive the card as completed work; agent-loop stops asking about it. Restoring the card reopens the question.',
                            'Die Karte als erledigte Arbeit archivieren; agent-loop fragt nicht mehr danach. Wiederherstellen der Karte öffnet die Frage erneut.',
                        ), 'agent-loop board card archive ' . $taskId . ' --disposition=completed'),
                        $this->choice('human_authority', 'reopen', $this->t('Reopen', 'Wieder öffnen'), $this->t(
                            'Move the card back to DOING, then plan a new Contract with agent-loop workflow plan; it needs its own approval.',
                            'Die Karte zurück nach DOING verschieben, dann mit agent-loop workflow plan einen neuen Contract planen; er braucht eine eigene Freigabe.',
                        ), 'agent-loop board card move ' . $taskId . ' --to=DOING'),
                    ];
                    break;
                }
                $validity = is_array($subject['task_validity'] ?? null) ? $subject['task_validity'] : null;
                if ($validity !== null) {
                    // #1478: the board no longer wants the task. Every command is executable as printed.
                    $reason = $validity['reason'] ?? null;
                    $selector = is_string($validity['board_selector'] ?? null) ? $validity['board_selector'] : '';
                    // Board text and board commands name the card; agent-loop commands name the task.
                    $cardId = is_string($validity['card_id'] ?? null) ? $validity['card_id'] : $taskId;
                    $revision = is_int($validity['contract_revision'] ?? null) ? $validity['contract_revision'] : null;
                    $title = match ($reason) {
                        'card_dropped' => $this->t('Decision required: the task card was dropped', 'Entscheidung erforderlich: die Aufgabenkarte wurde verworfen'),
                        'card_missing' => $this->t('Decision required: the task card is missing', 'Entscheidung erforderlich: die Aufgabenkarte fehlt'),
                        'card_archived_unattributed' => $this->t('Decision required: the task card was archived without a name', 'Entscheidung erforderlich: die Aufgabenkarte wurde ohne Namen archiviert'),
                        'card_paused' => $this->t('Decision required: the task card was moved out of work', 'Entscheidung erforderlich: die Aufgabenkarte wurde aus der Arbeit genommen'),
                        'issue_provider_failed' => $this->t('Decision required: the task\'s external issue could not be checked', 'Entscheidung erforderlich: das externe Ticket der Aufgabe konnte nicht geprüft werden'),
                        default => $this->t('Decision required: the task\'s external issue is no longer active', 'Entscheidung erforderlich: das externe Ticket der Aufgabe ist nicht mehr aktiv'),
                    };
                    $whyNow = ['kind' => 'task_validity', 'summary' => match ($reason) {
                        'card_dropped' => $this->t(sprintf('Board card %s is archived with disposition `dropped`.', $cardId), sprintf('Die Board-Karte %s ist mit der Disposition `dropped` archiviert.', $cardId)),
                        'card_missing' => $this->t(sprintf('Board card %s is neither on its board nor archived.', $cardId), sprintf('Die Board-Karte %s ist weder auf ihrem Board noch archiviert.', $cardId)),
                        'card_paused' => $this->t(
                            sprintf('A named human moved board card %s out of work while its governed Run is open; agent-loop does not move it back.', $cardId),
                            sprintf('Ein Mensch hat die Board-Karte %s namentlich aus der Arbeit genommen, während ihr governed Run offen ist; agent-loop schiebt sie nicht zurück.', $cardId),
                        ),
                        'card_archived_unattributed' => $this->t(
                            sprintf('Board card %s is archived without the name of the human who archived it, or without a disposition, while its governed Run is open; agent-loop ends a Run on the board\'s word only for a named archive.', $cardId),
                            sprintf('Die Board-Karte %s ist ohne den Namen des archivierenden Menschen oder ohne Disposition archiviert, während ihr governed Run offen ist; agent-loop beendet einen Run nur bei einem namentlichen Archiv auf Wort des Boards.', $cardId),
                        ),
                        'issue_provider_failed' => $this->t(sprintf('The external issue provider failed to report whether the issue of board card %s is still active.', $cardId), sprintf('Der Ticket-Provider konnte nicht melden, ob das Ticket der Board-Karte %s noch aktiv ist.', $cardId)),
                        default => $this->t(sprintf('The external issue of board card %s is no longer active.', $cardId), sprintf('Das externe Ticket der Board-Karte %s ist nicht mehr aktiv.', $cardId)),
                    }, 'changes' => $blockers];
                    $authorizes = $this->t(
                        'Nothing is approved here: continuing needs the board to want the task again; giving it up is recorded through agent-loop.',
                        'Hier wird nichts genehmigt: Weitermachen setzt voraus, dass das Board die Aufgabe wieder will; Aufgeben wird über agent-loop festgehalten.',
                    );
                    $outOfScope = [$this->t('Any implementation, validation or close while the board does not want the task.', 'Jede Implementierung, Validierung oder jeder Abschluss, solange das Board die Aufgabe nicht will.')];
                    $choices = [$this->choice('human_authority', 'restore_card', $this->t('Continue the task', 'Die Aufgabe fortsetzen'), match ($reason) {
                        'card_dropped', 'card_archived_unattributed' => $this->t('Restore the card to its board; the task then continues where it stopped.', 'Die Karte auf ihr Board zurückholen; die Aufgabe geht dann dort weiter, wo sie angehalten hat.'),
                        'card_paused' => $this->t('Move the card on in your name; agent-loop then takes it to the active lane and the task continues where it stopped.', 'Die Karte in deinem Namen weiterschieben; agent-loop bringt sie dann in die aktive Spalte, und die Aufgabe geht dort weiter, wo sie angehalten hat.'),
                        'card_missing' => $this->t('Recreate the card through agent-kanban; the task then continues where it stopped.', 'Die Karte über agent-kanban neu anlegen; die Aufgabe geht dann dort weiter, wo sie angehalten hat.'),
                        'issue_provider_failed' => $this->t('Run enter or finish again once the external issue provider answers.', 'enter oder finish erneut ausführen, sobald der Ticket-Provider antwortet.'),
                        default => $this->t('Reactivate the external issue or remove the card\'s issue reference; enter then continues the approved Contract.', 'Das externe Ticket reaktivieren oder den Ticketverweis der Karte entfernen; enter setzt dann den freigegebenen Contract fort.'),
                    }, match ($reason) {
                        'card_dropped', 'card_archived_unattributed' => TaskValidity::restoreCommand($cardId, $selector),
                        'card_paused' => is_string($validity['resume_command'] ?? null) ? $validity['resume_command'] : null,
                        default => null,
                    })];
                    $status = is_string($validity['contract_status'] ?? null) ? $validity['contract_status'] : null;
                    // The retire command names the exact open Run the owner projected (#1483). A subject that reports
                    // an open Run without its id offers no retirement at all, so no command can retire an unnamed Run.
                    $hasRun = ($validity['governed_run'] ?? null) === true;
                    $runId = is_string($validity['governed_run_id'] ?? null) && preg_match('/^\S+$/', $validity['governed_run_id']) === 1
                        ? $validity['governed_run_id']
                        : null;
                    if ($hasRun && $runId === null) {
                        $unknown[] = $this->t('Which governed Run is open, so giving the task up is not offered.', 'Welcher governed Run offen ist; das Aufgeben der Aufgabe wird daher nicht angeboten.');
                    }
                    if ($reason === 'card_archived_unattributed' && $runId !== null && ($validity['archive_disposition'] ?? null) === ArchiveDisposition::COMPLETED->value) {
                        // #1406: the human who confirms the archive closes the Run on the board's word, unverified.
                        $choices[] = $this->choice('human_authority', 'close_board_completed', $this->t('Close as completed on the board\'s word', 'Auf Wort des Boards als erledigt schließen'), $this->t(
                            'End the governed Run as board_completed in your name: it counts as done, and agent-loop records that it verified nothing.',
                            'Den governed Run in deinem Namen als board_completed beenden: er gilt als erledigt, und agent-loop hält fest, dass nichts verifiziert wurde.',
                        ), TaskValidity::boardCompletedCommand($taskId, $runId));
                    }
                    if ($revision !== null && $status !== null && (!$hasRun || $runId !== null)) {
                        // Only the remaining steps: after each step of the no-Run sequence this decision stays in front.
                        $giveUp = TaskValidity::giveUpCommands($taskId, $hasRun ? $runId : null, $revision, $status);
                        $later = array_slice($giveUp, 1);
                        $then = $later === [] ? '' : ' ' . $this->t('Then run ', 'Dann ausführen: ') . implode($this->t(', then ', ', dann '), $later) . '.';
                        $label = $this->t('Give the task up', 'Die Aufgabe aufgeben');
                        $choices[] = match (true) {
                            $hasRun => $this->choice('human_authority', 'retire_run', $label, $this->t(
                                'Retire the governed Run as abandoned; the code and the board stay as they are.',
                                'Den governed Run als aufgegeben beenden; Code und Board bleiben, wie sie sind.',
                            ), $giveUp[0]),
                            $status === TaskContract::APPROVED => $this->choice('human_authority', 'supersede', $label, $this->t(
                                'No governed Run exists to retire, and an approved revision cannot be rejected: supersede it with a throwaway candidate revision.',
                                'Es gibt keinen governed Run zum Beenden, und eine freigegebene Revision kann nicht abgelehnt werden: sie durch eine Wegwerf-Kandidaten-Revision ablösen.',
                            ) . $then, $giveUp[0]),
                            $status === TaskContract::CANDIDATE => $this->choice('human_authority', 'reject', $label, $this->t(
                                'Reject the throwaway candidate revision, so it can be retired.',
                                'Die Wegwerf-Kandidaten-Revision ablehnen, damit sie beendet werden kann.',
                            ) . $then, $giveUp[0]),
                            default => $this->choice('human_authority', 'retire', $label, $this->t(
                                'Retire the rejected revision as abandoned; the task ends here and cannot be re-planned.',
                                'Die abgelehnte Revision als aufgegeben beenden; die Aufgabe endet hier und kann nicht neu geplant werden.',
                            ), $giveUp[0]),
                        };
                    }
                    $choices[] = $this->choice('human_authority', 'stop', $this->t('Stop', 'Anhalten'), $this->t(
                        'Record nothing; the task stays blocked and no agent continues it.',
                        'Nichts festhalten; die Aufgabe bleibt blockiert und kein Agent setzt sie fort.',
                    ), null);
                    break;
                }
                $unknown[] = $this->t('The owner provides no typed subject for this gate.', 'Der Owner liefert für dieses Gate keinen typisierten Gegenstand.');
                $authorizes = $this->t('Only the action below; nothing else is approved.', 'Nur die Aktion unten; sonst wird nichts genehmigt.');
                $choices = [$this->choice('human_authority', 'perform_action', $this->t('Perform the action', 'Aktion ausführen'), $this->t('Run the owner action as written.', 'Die Owner-Aktion wie angegeben ausführen.'), $action)];
        }

        // These two card types can sit behind a decision_required gate that another
        // owner raised (e.g. a stopped execution contract); show that gate's action too.
        if (in_array($type, ['review_acknowledgement', 'learning_disposition'], true) && $action !== '') {
            $choices[] = $this->choice($type, 'gate_action', $this->t('Resolve the reported gate', 'Das gemeldete Gate auflösen'), $this->t('The owner reports this action as the current human gate.', 'Der Owner meldet diese Aktion als aktuelles menschliches Gate.'), $this->commandOrNull($action, $unknown));
        }
        foreach ($choices as $index => $choice) {
            if ($choice['command'] !== null && $choice['command'] === $action) {
                $choices[$index]['command'] = $this->commandOrNull($action, $unknown);
            }
        }

        return new WorkflowDecisionCard(
            $type,
            $this->language->rendered(),
            $this->language->language,
            $title,
            $authorizes,
            ['task_id' => $taskId, 'contract_revision' => $contract?->revision, 'action' => $action],
            $whyNow,
            $mayChange,
            $outOfScope,
            $proof,
            $choices,
            [...$unknown, ...$this->translationGap()],
            null,
            ...$this->decisionFrame($type, $taskId, $contract?->revision, $subject, $contract?->goal, array_column($choices, 'id')),
        );
    }

    /**
     * #1185: the decision-first owner facts of a card: the decision in one line, the Contract goal and what
     * waits on the answer. Each line restates what this gate type already means for the task; it never
     * recommends a choice or estimates benefit or cost, which the owner does not hold.
     *
     * @param array<string, mixed> $subject
     * @param list<string> $choiceIds
     * @return array{question: string, goal: string|null, blocked: string}
     */
    private function decisionFrame(string $type, string $taskId, ?int $revision, array $subject, ?string $goal, array $choiceIds = []): array
    {
        $validity = is_array($subject['task_validity'] ?? null) ? $subject['task_validity'] : null;
        // A task-validity card offers giving the task up only when it holds that second choice.
        $giveUp = array_intersect(['retire_run', 'supersede', 'reject', 'retire'], $choiceIds) !== [];
        $rev = $revision === null ? '' : ' ' . $this->t('revision', 'Revision') . ' ' . $revision;
        $stage = is_string($subject['stage_id'] ?? null) ? $subject['stage_id'] : self::UNKNOWN;
        $kind = is_string($subject['attention_kind'] ?? null) ? $subject['attention_kind'] : self::UNKNOWN;
        [$question, $blocked] = match (true) {
            $type === 'contract_approval' => [
                $this->t(sprintf('Approve Contract %s%s?', $taskId, $rev), sprintf('Contract %s%s freigeben?', $taskId, $rev)),
                $this->t(sprintf('All work on %s: nothing is edited until a revision is approved.', $taskId), sprintf('Alle Arbeit an %s: nichts wird bearbeitet, bevor eine Revision freigegeben ist.', $taskId)),
            ],
            $type === 'review_acknowledgement' => [
                $this->t(sprintf('Acknowledge the review report for %s?', $taskId), sprintf('Den Review-Bericht für %s bestätigen?', $taskId)),
                $this->t(sprintf('Closing %s waits for the acknowledgement.', $taskId), sprintf('Der Abschluss von %s wartet auf die Bestätigung.', $taskId)),
            ],
            $type === 'learning_disposition' => [
                $this->t(sprintf('Which Learning disposition should %s record?', $taskId), sprintf('Welche Learning-Entscheidung soll %s festhalten?', $taskId)),
                $this->t(sprintf('Closing %s waits for the Learning disposition.', $taskId), sprintf('Der Abschluss von %s wartet auf die Learning-Entscheidung.', $taskId)),
            ],
            $type === 'execution_attention' => [
                $this->t(sprintf('How should the stopped %s stage (%s) of %s be resolved?', $stage, $kind, $taskId), sprintf('Wie soll die angehaltene Stage %s (%s) von %s aufgelöst werden?', $stage, $kind, $taskId)),
                $this->t(sprintf('The pipeline of %s stays stopped at the %s stage.', $taskId, $stage), sprintf('Die Pipeline von %s bleibt in der Stage %s angehalten.', $taskId, $stage)),
            ],
            $type === 'risk_acceptance' => [
                $this->t(sprintf('Accept the named risk and close %s despite the blocker?', $taskId), sprintf('Das benannte Risiko akzeptieren und %s trotz Blocker abschließen?', $taskId)),
                $this->t(sprintf('Closing %s stays blocked.', $taskId), sprintf('Der Abschluss von %s bleibt blockiert.', $taskId)),
            ],
            $type === 'contract_interview' => [
                $this->t(
                    sprintf('Developer interview for %s (%s): %s', $taskId, is_string($subject['question_id'] ?? null) ? $subject['question_id'] : self::UNKNOWN, is_string($subject['question'] ?? null) ? $subject['question'] : self::UNKNOWN),
                    sprintf('Entwickler-Interview für %s (%s): %s', $taskId, is_string($subject['question_id'] ?? null) ? $subject['question_id'] : self::UNKNOWN, is_string($subject['question'] ?? null) ? $subject['question'] : self::UNKNOWN),
                ),
                $this->t(sprintf('Approval of %s%s waits until every interview question is answered or waived.', $taskId, $rev), sprintf('Die Freigabe von %s%s wartet, bis jede Interview-Frage beantwortet oder verzichtet ist.', $taskId, $rev)),
            ],
            $type === 'contract_rejection' => [
                $this->t(sprintf('Contract %s was rejected: how should the task continue?', $taskId), sprintf('Contract %s wurde abgelehnt: wie soll es mit der Aufgabe weitergehen?', $taskId)),
                $this->t(sprintf('All work on %s stays blocked until a human decides.', $taskId), sprintf('Alle Arbeit an %s bleibt blockiert, bis ein Mensch entscheidet.', $taskId)),
            ],
            $type === 'contract_supersession' => [
                $this->t(sprintf('Revise the Contract of %s, or stop?', $taskId), sprintf('Den Contract von %s überarbeiten oder anhalten?', $taskId)),
                $this->t(sprintf('Work on %s beyond the current Contract scope.', $taskId), sprintf('Arbeit an %s über den aktuellen Contract-Scope hinaus.', $taskId)),
            ],
            ($subject['completed_without_governance_evidence'] ?? false) === true => [
                $this->t(sprintf('Keep the earlier work on %s as completed, or reopen it?', $taskId), sprintf('Die frühere Arbeit an %s als erledigt behalten oder wieder öffnen?', $taskId)),
                $this->t(sprintf('Further work on %s waits for this decision.', $taskId), sprintf('Weitere Arbeit an %s wartet auf diese Entscheidung.', $taskId)),
            ],
            $validity !== null && ($validity['reason'] ?? null) === 'issue_provider_failed' => [
                $this->t(sprintf('The external issue of %s could not be checked: how should the task continue?', $taskId), sprintf('Das externe Ticket von %s konnte nicht geprüft werden: wie soll es mit der Aufgabe weitergehen?', $taskId)),
                $this->t(sprintf('Implementation, validation and close of %s.', $taskId), sprintf('Implementierung, Validierung und Abschluss von %s.', $taskId)),
            ],
            $validity !== null => [
                $giveUp
                    ? $this->t(sprintf('The board no longer wants %s: continue it or give it up?', $taskId), sprintf('Das Board will %s nicht mehr: fortsetzen oder aufgeben?', $taskId))
                    : $this->t(sprintf('The board no longer wants %s: how should the task continue?', $taskId), sprintf('Das Board will %s nicht mehr: wie soll es mit der Aufgabe weitergehen?', $taskId)),
                $this->t(sprintf('Implementation, validation and close of %s.', $taskId), sprintf('Implementierung, Validierung und Abschluss von %s.', $taskId)),
            ],
            default => [
                $this->t(sprintf('Which of the choices below should %s take?', $taskId), sprintf('Welche der folgenden Möglichkeiten soll %s nehmen?', $taskId)),
                $this->t(sprintf('Further work on %s waits for this decision.', $taskId), sprintf('Weitere Arbeit an %s wartet auf diese Entscheidung.', $taskId)),
            ],
        };

        return ['question' => $question, 'goal' => $goal === null || trim($goal) === '' ? null : $goal, 'blocked' => $blocked];
    }

    /**
     * Decision text exists only in English and German. When another language was
     * requested, say so instead of letting the card claim it.
     *
     * @return list<string>
     */
    private function translationGap(): array
    {
        $requested = $this->language->language;
        if ($requested === $this->language->rendered() || str_starts_with($requested, $this->language->rendered() . '-')) {
            return [];
        }

        return ['Card text is in ' . $this->language->rendered() . '; ' . $requested . ' was requested. Translate the explanatory text for the human; keep commands and identifiers verbatim.'];
    }

    /**
     * Validation and review as the RunManifest reports them, unchanged.
     *
     * @return array{validation: array{state: string, detail: string|null, planned: list<string>}, review: array{state: string, detail: string|null}}
     */
    private function manifestProof(string $taskId): array
    {
        try {
            $references = (new RunManifestProjector($this->rootPath))->project($taskId)->references;
        } catch (Throwable) {
            return [
                'validation' => ['state' => self::UNKNOWN, 'detail' => null, 'planned' => []],
                'review' => ['state' => self::UNKNOWN, 'detail' => null],
            ];
        }
        $verification = is_array($references['verification'] ?? null) ? $references['verification'] : [];
        $review = is_array($references['review'] ?? null) ? $references['review'] : [];

        return [
            'validation' => [
                'state' => is_string($verification['state'] ?? null) ? $verification['state'] : self::UNKNOWN,
                'detail' => is_string($verification['reason'] ?? null) ? $verification['reason'] : null,
                'planned' => [],
            ],
            'review' => [
                'state' => is_string($review['state'] ?? null) ? $review['state'] : self::UNKNOWN,
                'detail' => null,
            ],
        ];
    }

    /**
     * @param array{lists: array<string, array{added: list<string>, removed: list<string>}>, previous_goal: string|null, base_commit_change: array{from: string|null, to: string|null}|null, empty: bool} $delta
     * @return list<string>
     */
    private function deltaLines(array $delta): array
    {
        $lines = [];
        if ($delta['previous_goal'] !== null) {
            $lines[] = $this->t('Goal changed (was: ', 'Ziel geändert (vorher: ') . $delta['previous_goal'] . ')';
        }
        if ($delta['base_commit_change'] !== null) {
            $none = $this->t('none', 'keiner');
            $lines[] = $this->t('Base commit changed: ', 'Basis-Commit geändert: ')
                . ($delta['base_commit_change']['from'] ?? $none) . ' -> ' . ($delta['base_commit_change']['to'] ?? $none);
        }
        foreach ($delta['lists'] as $label => $changes) {
            $label = $this->language->isGerman() ? match ($label) {
                'Validation' => 'Validierung',
                'Non-goals' => 'Ausgeschlossen',
                'Acceptance criteria' => 'Abnahmekriterien',
                'Behavior anchors' => 'Verhaltensanker',
                'Surfaces' => 'Oberflächen',
                'Operating prompt manifest' => 'Operating-Prompt-Manifest',
                'Operating prompts' => 'Operating-Prompts',
                'Operating prompt order' => 'Operating-Prompt-Reihenfolge',
                default => $label,
            } : $label;
            foreach ($changes['added'] as $item) {
                $lines[] = $label . ': + ' . $item;
            }
            foreach ($changes['removed'] as $item) {
                $lines[] = $label . ': - ' . $item;
            }
        }
        if ($delta['empty']) {
            $lines[] = $this->t('No Contract field changed.', 'Kein Contract-Feld hat sich geändert.');
        }

        return $lines;
    }

    /** @return list<string> */
    private function blockerMessages(mixed $blockers): array
    {
        $messages = [];
        if (is_array($blockers)) {
            foreach ($blockers as $blocker) {
                if (is_array($blocker) && is_string($blocker['message'] ?? null) && $blocker['message'] !== '') {
                    $messages[] = $blocker['message'];
                }
            }
        }

        return $messages;
    }

    /** @return list<string> */
    private function stringList(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }

    /**
     * The gate's next_action is sometimes prose ("revise the approved Contract ...")
     * rather than a command; prose is never presented as a runnable command.
     *
     * @param list<string> $unknown
     */
    private function commandOrNull(string $action, array &$unknown): ?string
    {
        if (str_starts_with($action, 'agent-loop ')) {
            return $action;
        }
        $unknown[] = $this->t('A runnable command for: ', 'Ein ausführbarer Befehl für: ') . $action;

        return null;
    }

    /**
     * The failing check lines a deterministic stage wrote itself, or its first line when none is marked.
     *
     * A failing validation command's label is followed by that command's output tail, which the
     * candidate's own tests or scripts produce. Reading stops after that label (and after the
     * "could not complete" label, which carries the same tail), so command output never becomes
     * card text even when it imitates a [FAIL] line.
     *
     * @return list<string>
     */
    private function failingLines(string $message): array
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $message)), static fn (string $line): bool => $line !== ''));
        $failing = [];
        foreach ($lines as $line) {
            // The verifier's closing "[FAIL] agent-loop verify: drift detected, see above." names no check.
            if (!str_starts_with($line, '[FAIL]') || str_starts_with($line, '[FAIL] agent-loop verify:')) {
                continue;
            }
            $failing[] = $line;
            if (preg_match('/\((?:exit -?\d+|exit unavailable)[;)]/', $line) === 1
                || str_starts_with($line, '[FAIL] Candidate validation could not complete:')) {
                break;
            }
        }

        return array_slice($failing !== [] ? $failing : array_slice($lines, 0, 1), 0, 10);
    }

    /** @return array{id: string, label: string, effect: string, command: string|null} */
    private function choice(string $card, string $id, string $label, string $effect, ?string $command): array
    {
        if (!in_array($id, self::CHOICE_IDS[$card] ?? [], true)) {
            throw new LogicException(sprintf('Decision card %s offers choice %s, which WorkflowDecisionCardFactory::CHOICE_IDS does not declare.', $card, $id));
        }

        return ['id' => $id, 'label' => $label, 'effect' => $effect, 'command' => $command];
    }

    /**
     * A finish choice for `$taskId`. While finish observes a registered worktree (#1487), the choice names the same
     * `--workspace` as the next action HostFrontDoorCommand projects, so a reviewer who runs the choice does not
     * land back on the owner checkout's merged content.
     */
    private function finishCommand(string $taskId, string $options): string
    {
        $workspace = ObservedWorkspace::bound($this->rootPath);

        return 'agent-loop finish ' . $taskId . $options . ($workspace === null ? '' : ' --workspace ' . escapeshellarg($workspace));
    }

    private function t(string $english, string $german): string
    {
        return $this->language->isGerman() ? $german : $english;
    }

    /**
     * Where the Run will work when the project's committed `contract.workspace` is `isolated` (#1724): its own worktree
     * next to this checkout and the `contract.validation.prepare` commands `enter` runs there, so approving the Contract
     * approves running them. A value that cannot be read is shown as `workspace_error` (the Run then stays in this
     * checkout); a shared or unconfigured project adds nothing, so its card keeps its bytes.
     *
     * @return array{}|array{workspace: array{mode: string, location: string, prepare: list<string>}}|array{workspace_error: string}
     */
    private function workspacePolicy(TaskContract $contract): array
    {
        $settings = new InitContractSettings($this->rootPath);
        $warnings = [];
        $mode = $settings->committedWorkspace($contract->baseCommit, $warnings);
        if ($warnings !== []) {
            return ['workspace_error' => implode(' ', $warnings)];
        }
        if ($mode !== InitContractSettings::WORKSPACE_ISOLATED) {
            return [];
        }
        $root = realpath($this->rootPath);
        $location = !is_string($root) || (new CandidateWorkspaceIdentity())->isLinkedWorktree($root)
            ? $this->t('this checkout: it is already a linked worktree, so no nested worktree is created', 'dieser Checkout: er ist bereits ein verknüpfter Worktree, daher wird kein verschachtelter Worktree angelegt')
            : dirname($root) . '/' . basename($root) . '.agent-loop-runs/' . preg_replace('/[^A-Za-z0-9._-]/', '-', $contract->taskId) . '-<run>';

        return ['workspace' => [
            'mode' => $mode,
            'location' => $location,
            'prepare' => $settings->committedValidation($contract->baseCommit)['prepare'],
        ]];
    }

    /**
     * The two command lists of a Contract with a pre-review list (#1518), which the execution plan freezes, and how the
     * list compares with `contract.validation.pre_review` in `.agent-loop/init.json` at the Contract base. The Contract
     * does not record where its list came from, so the label states only that comparison, never provenance. A Contract
     * without a list shows the policy only when the project declares one, so every other card keeps its bytes.
     *
     * The remote acceptance coverage verify will use, read from `.agent-loop/init.json` at the Contract base (#1724),
     * is shown for every Contract, with or without such a list, as `remote_acceptance`, so approving the Contract is the
     * human authority for which CI jobs and steps stand for each acceptance command; a declaration the plan would
     * refuse, or a committed init.json that cannot be read (verify then runs locally), is shown as `remote_acceptance_error`.
     *
     * @return array<string, mixed>
     */
    private function validationPolicy(TaskContract $contract): array
    {
        $remote = $this->remoteAcceptance($contract);
        try {
            $default = (new InitContractSettings($this->rootPath))->committedPreReviewValidation($contract->baseCommit);
            $usable = true;
        } catch (RuntimeException) {
            $default = [];
            $usable = false;
        }
        if ($contract->preReviewValidation === [] && $default === [] && $usable) {
            return $remote;
        }
        $source = match (true) {
            $contract->preReviewValidation === [] => 'Full pre-review validation (no focused policy)',
            !$usable => 'No usable project default at Contract base',
            $default === [] => 'No project default configured',
            $default === $contract->preReviewValidation => 'Matches project default at Contract base',
            default => 'Differs from project default at Contract base',
        };

        if ($contract->preReviewValidation === []) {
            return ['validation_policy_source' => $source] + $remote;
        }

        // The label is a separate key, so a policy card's `validation_policy` keeps the shape slice 1 introduced.
        return [
            'validation_policy' => [
                'pre_review' => $contract->preReviewValidation,
                'acceptance' => $contract->validation,
            ],
            'validation_policy_source' => $source,
        ] + $remote;
    }

    /**
     * The declared remote acceptance coverage of the Contract's acceptance list at its base, or why verify runs locally.
     *
     * @return array<string, mixed>
     */
    private function remoteAcceptance(TaskContract $contract): array
    {
        if ($contract->validation === []) {
            return [];
        }
        $warnings = [];
        try {
            $remote = (new InitContractSettings($this->rootPath))->committedRemoteAcceptance($contract->baseCommit, $contract->validation, $warnings);
        } catch (RuntimeException $invalid) {
            return ['remote_acceptance_error' => $invalid->getMessage()];
        }

        // A committed init.json that cannot be read is not an unconfigured project: show why verify runs locally.
        return ($remote === null ? [] : ['remote_acceptance' => $remote])
            + ($warnings === [] ? [] : ['remote_acceptance_error' => implode(' ', $warnings)]);
    }
}
