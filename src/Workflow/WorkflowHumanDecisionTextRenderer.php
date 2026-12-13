<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use InvalidArgumentException;
use voku\AgentLoop\Execution\ExecutionPlan;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\Init\InitReviewPolicySettings;

/**
 * Human-readable CLI view of a typed Contract approval projection.
 *
 * The renderer explains owner-backed facts and consequences. It does not
 * decide whether a revision is acceptable or record the human's choice.
 */
final readonly class WorkflowHumanDecisionTextRenderer
{
    public function __construct(private string $rootPath)
    {
    }

    public function renderContractApproval(WorkflowContractApprovalPresentation $decision): string
    {
        $language = WorkflowPresentationLanguage::resolve($this->rootPath);
        $german = $language->isGerman();
        $contract = $decision->contract;
        $card = (new WorkflowDecisionCardFactory($this->rootPath, $language))->contractApproval($decision);

        // The card comes first so a host that shows only the top of the output still shows it.
        $lines = explode("\n", rtrim($this->renderCard($card, $german), "\n"));
        $lines[] = '';
        $lines[] = $german ? 'Contract-Details:' : 'Contract details:';
        $this->appendList($lines, 'Scope', $contract->scope, $german);
        $this->appendList($lines, $german ? 'Ausgeschlossen' : 'Non-goals', $contract->nonGoals, $german);
        $this->appendList($lines, $german ? 'Validierung' : 'Validation', $contract->validation, $german);
        $this->appendList(
            $lines,
            $german ? 'Operating-Prompt-Manifest' : 'Operating prompt manifest',
            $contract->operatingPromptManifest === null ? [] : [$contract->operatingPromptManifest],
            $german,
        );
        $this->appendList(
            $lines,
            $german ? 'Operating-Prompts' : 'Operating prompts',
            $decision->operatingPromptSummaries($contract->operatingPrompts),
            $german,
        );
        $this->appendRevisionDelta($lines, $decision, $german);

        return implode("\n", $lines) . "\n";
    }

    /**
     * Text form of a decision card. Every line comes from the typed card, so the
     * text and JSON projections cannot drift apart.
     */
    public function renderCard(WorkflowDecisionCard $card, ?bool $german = null): string
    {
        $german ??= WorkflowPresentationLanguage::resolve($this->rootPath)->isGerman();
        // #1185: the decision comes first, so the first phone screen is enough to answer it; every line the
        // card printed before follows under Details, nothing is dropped.
        $lines = explode("\n", rtrim($this->renderDecision($card, $german), "\n"));
        $lines[] = '';
        $lines[] = 'Details:';
        if ($card->type === 'contract_approval') {
            $base = $card->subject['base_commit'] ?? null;
            $head = $card->subject['head_commit'] ?? null;
            $lines[] = $this->baseCommitLine(is_string($base) ? $base : null, is_string($head) ? $head : null, $german);
            $surfaces = $card->subject['surfaces'] ?? null;
            if (is_array($surfaces) && $surfaces !== []) {
                $lines[] = ($german ? 'Oberflächen: ' : 'Surfaces: ') . implode(', ', array_filter($surfaces, is_string(...)));
            }
        }
        $lines[] = ($german ? 'Warum jetzt: ' : 'Why now: ') . $card->whyNow['summary'];
        foreach ($card->whyNow['changes'] as $change) {
            $lines[] = '  - ' . $change;
        }
        if ($card->proposedOutcomes !== null) {
            $lines[] = $german ? 'Vorgeschlagene Ergebnisse (nicht nachgewiesen):' : 'Proposed outcomes (not verified):';
            $previous = $card->proposedOutcomes['previous_contract_declaration'] ?? null;
            if ($previous !== null) {
                $lines[] = sprintf(
                    $german ? 'Vorherige Contract-Angaben (Revision %d; nicht als Laufzeitverhalten nachgewiesen; Freigabe-Metadaten: %s):' : 'Previous Contract declaration (revision %d; not runtime evidence; approval metadata: %s):',
                    $previous['revision'],
                    $previous['recorded_as_approved'] ? ($german ? 'als freigegeben vermerkt' : 'recorded as approved') : ($german ? 'nicht als freigegeben vermerkt' : 'not recorded as approved'),
                );
                $this->appendList($lines, $german ? 'Frühere deklarierte Verhaltensanker' : 'Previous declared behavior anchors', $previous['behavior_anchors'], $german);
                $this->appendList($lines, $german ? 'Frühere Abnahmekriterien' : 'Previous acceptance criteria', $previous['acceptance_criteria'], $german);
                $unchanged = $card->proposedOutcomes['criteria_unchanged_since_previous_revision'] ?? null;
                if (is_bool($unchanged)) {
                    $lines[] = sprintf(
                        $german ? 'Abnahmekriterien unverändert seit Revision %d: %s' : 'Acceptance criteria unchanged since revision %d: %s',
                        $previous['revision'],
                        $unchanged ? ($german ? 'ja' : 'yes') : ($german ? 'nein' : 'no'),
                    );
                }
            }
            $this->appendList($lines, $german ? 'Deklarierte Verhaltensanker' : 'Declared behavior anchors', $card->proposedOutcomes['behavior_anchors'], $german);
            $this->appendList($lines, $german ? 'Abnahmekriterien' : 'Acceptance criteria', $card->proposedOutcomes['acceptance_criteria'], $german);
            if (isset($card->subject['owner_attributions']) && is_array($card->subject['owner_attributions']) && $card->subject['owner_attributions'] !== []) {
                $lines[] = $german
                    ? 'Contract-Attributionstext (selbst angegeben; Identität und Absicht sind nicht authentifiziert):'
                    : 'Contract attribution text (self-asserted; identity and intent are not authenticated):';
                foreach ($card->subject['owner_attributions'] as $attribution) {
                    if (!is_array($attribution) || !is_string($attribution['value'] ?? null)) {
                        continue;
                    }
                    $lines[] = sprintf($german ? '  - Revision %s %s: %s' : '  - revision %s %s: %s', $attribution['revision'] ?? '?', $attribution['source'] ?? ($german ? 'unbekannte Quelle' : 'unknown source'), $attribution['value']);
                }
            }
            $review = $card->proposedOutcomes['owner_note_review'] ?? null;
            if ($review !== null) {
                $lines[] = $german ? 'Vor der Freigabe klären:' : 'Clarification before approval:';
                $lines[] = '  ' . $review['guidance'];
            }
        }
        if ($card->mayChange !== [] || $card->type === 'contract_approval') {
            $this->appendList($lines, $german ? 'Darf ändern' : 'May change', $card->mayChange, $german);
        }
        if ($card->outOfScope !== [] || $card->type === 'contract_approval') {
            $this->appendList($lines, $german ? 'Nicht enthalten' : 'Out of scope', $card->outOfScope, $german);
        }
        if ($card->type === 'contract_approval') {
            $this->appendDeveloperInterview($lines, $card->subject['developer_interview'] ?? null, $german);
            $this->appendFocusedTestPaths($lines, $card->subject['focused_test_paths'] ?? null, $german);
            $guidance = $card->subject['validation_guidance'] ?? null;
            if (is_array($guidance)) {
                $this->appendValidationGuidance($lines, $guidance, $german);
            }
            $budget = $card->subject['review_budget'] ?? null;
            if (is_array($budget)) {
                $this->appendReviewBudget($lines, $budget, $german);
            }
            $policy = $card->subject['validation_policy'] ?? null;
            $policySource = $card->subject['validation_policy_source'] ?? null;
            if (is_array($policy) || is_string($policySource)) {
                $this->appendValidationPolicy($lines, is_array($policy) ? $policy : [], is_string($policySource) ? $policySource : null, $german);
            }
            array_push($lines, ...self::remoteAcceptanceLines($card->subject, $german));
            $workspace = $card->subject['workspace'] ?? null;
            $workspaceError = $card->subject['workspace_error'] ?? null;
            $this->appendWorkspace($lines, is_array($workspace) ? $workspace : null, is_string($workspaceError) ? $workspaceError : null, $german);
        }
        $lines[] = $german ? 'Nachweis:' : 'Proof:';
        $validation = $card->proof['validation'];
        $lines[] = '  ' . ($german ? 'Validierung: ' : 'Validation: ') . $validation['state']
            . ($validation['detail'] === null ? '' : ' (' . $validation['detail'] . ')');
        foreach ($validation['planned'] as $command) {
            $lines[] = '    ' . ($german ? 'geplant: ' : 'planned: ') . $command;
        }
        $review = $card->proof['review'];
        $lines[] = '  Review: ' . $review['state'] . ($review['detail'] === null ? '' : ' (' . $review['detail'] . ')');
        if ($card->unknown !== []) {
            $lines[] = $german ? 'Unbekannt:' : 'Unknown:';
            foreach ($card->unknown as $item) {
                $lines[] = '  - ' . $item;
            }
        }
        $lines[] = '';
        $lines[] = $card->authorizes;
        $lines[] = $german ? 'Mögliche Entscheidungen:' : 'Available choices:';
        foreach ($card->choices as $choice) {
            $lines[] = '  ' . $choice['label'] . ': ' . $choice['effect'];
            if ($choice['command'] !== null) {
                $lines[] = '    ' . ($choice['id'] === 'approve' ? ($german ? 'Freigabeaktion: ' : 'Approval action: ') : '') . $choice['command'];
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * The decision-first part of a card (#1185): title, task, revision, goal, the decision, what waits on it
     * and each choice with its exact command. Every line comes from the owner card; a card from an older
     * projection without the decision fields prints only the lines it holds.
     */
    public function renderDecision(WorkflowDecisionCard $card, ?bool $german = null): string
    {
        $german ??= WorkflowPresentationLanguage::resolve($this->rootPath)->isGerman();
        $lines = [$card->title];
        $taskId = $card->subject['task_id'] ?? null;
        if (is_string($taskId)) {
            $lines[] = ($german ? 'Aufgabe: ' : 'Task: ') . $taskId;
        }
        $revision = $card->subject['contract_revision'] ?? null;
        if (is_int($revision)) {
            $lines[] = sprintf('Revision: %d', $revision);
        }
        $goal = $card->goal ?? (is_string($card->subject['goal'] ?? null) ? $card->subject['goal'] : null);
        if ($goal !== null) {
            $this->appendText($lines, $german ? 'Ziel' : 'Goal', $goal);
        }
        if ($card->question !== null) {
            $lines[] = ($german ? 'Entscheidung: ' : 'Decision: ') . $card->question;
        }
        if ($card->blocked !== null) {
            $lines[] = ($german ? 'Blockiert: ' : 'Blocked: ') . $card->blocked;
        }
        $lines[] = $german ? 'Auswahl:' : 'Choices:';
        foreach ($card->choices as $index => $choice) {
            $branch = $index === array_key_last($card->choices) ? '  `-- ' : '  |-- ';
            $lines[] = $branch . $choice['label'] . ': ' . ($choice['command'] ?? $choice['effect']);
        }
        if (is_string($taskId)) {
            $lines[] = ($german ? 'Offline-Ansicht: ' : 'Offline view: ') . 'agent-loop workflow explain ' . $taskId . ' --card';
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * The developer interview Q&A the approval rests on; a card without a recorded round prints nothing.
     *
     * @param list<string> $lines
     */
    private function appendDeveloperInterview(array &$lines, mixed $interview, bool $german): void
    {
        if (!is_array($interview)) {
            return;
        }
        $lines[] = $german ? 'Entwickler-Interview (Antworten binden nur, soweit der Contract sie festhält):' : 'Developer interview (answers bind only where the Contract states them):';
        if (is_string($interview['unreadable'] ?? null)) {
            $lines[] = ($german ? '  nicht lesbar: ' : '  unreadable: ') . InitConfigLoader::oneLine($interview['unreadable']);
        }
        $waiver = $interview['round_waiver'] ?? null;
        if (is_array($waiver)) {
            $lines[] = sprintf($german ? '  Runde verzichtet von %s: %s' : '  round waived by %s: %s', self::oneLineField($waiver, 'by'), self::oneLineField($waiver, 'reason'));
        }
        foreach (is_array($interview['questions'] ?? null) ? $interview['questions'] : [] as $question) {
            if (!is_array($question)) {
                continue;
            }
            $toAgent = ($question['asked_by_role'] ?? null) === ContractInterviewQuestion::ROLE_DEVELOPER;
            $lines[] = $toAgent
                ? sprintf($german ? '  %s (%s fragt den Agenten): %s' : '  %s (%s asks the agent): %s', self::oneLineField($question, 'id'), self::oneLineField($question, 'asked_by'), self::oneLineField($question, 'question'))
                : sprintf('  %s: %s', self::oneLineField($question, 'id'), self::oneLineField($question, 'question'));
            $answer = $question['answer'] ?? null;
            $waived = $question['waiver'] ?? null;
            $lines[] = match (true) {
                is_array($answer) && $toAgent => sprintf(
                    $german ? '    Agent-Antwort von %s (Evidenz, keine Autorität; %s): %s' : '    agent response by %s (evidence, not authority; %s): %s',
                    self::oneLineField($answer, 'by'),
                    InitConfigLoader::oneLine(implode(', ', array_filter(is_array($answer['evidence'] ?? null) ? $answer['evidence'] : [], is_string(...)))),
                    self::oneLineField($answer, 'text'),
                ),
                is_array($answer) => sprintf($german ? '    Antwort von %s: %s' : '    answer by %s: %s', self::oneLineField($answer, 'by'), self::oneLineField($answer, 'text')),
                is_array($waived) => sprintf($german ? '    verzichtet von %s: %s' : '    waived by %s: %s', self::oneLineField($waived, 'by'), self::oneLineField($waived, 'reason')),
                $toAgent => $german ? '    offen: der Agent hat noch nicht geantwortet' : '    open: the agent has not responded yet',
                default => $german ? '    offen' : '    open',
            };
        }
    }

    /** @param array<array-key, mixed> $record */
    private static function oneLineField(array $record, string $key): string
    {
        $value = $record[$key] ?? null;

        return is_string($value) ? InitConfigLoader::oneLine($value) : '?';
    }

    /**
     * The focused-test globs from the card subject; a card without them (an older
     * projection) prints nothing rather than claiming none are configured.
     *
     * @param list<string> $lines
     */
    private function appendFocusedTestPaths(array &$lines, mixed $focused, bool $german): void
    {
        if (!is_array($focused) || !is_array($focused['patterns'] ?? null)) {
            return;
        }
        $lines[] = $german
            ? 'Später ohne neue Freigabe erlaubt (contract.focused_test_paths im Basis-Commit des Contracts):'
            : 'May join later without a new approval (contract.focused_test_paths committed at the Contract base commit):';
        $patterns = array_values(array_filter($focused['patterns'], is_string(...)));
        if ($patterns === []) {
            $lines[] = '  ' . ($german
                ? '(keine konfiguriert; jede später hinzugefügte Datei braucht eine neue Freigabe)'
                : '(none configured; every file added later needs a new approval)');
        }
        foreach ($patterns as $pattern) {
            // A committed glob is repository data: one line per glob, control characters escaped. JSON keeps it as is.
            $lines[] = '  - ' . InitConfigLoader::oneLine($pattern);
        }
        foreach (is_array($focused['warnings'] ?? null) ? $focused['warnings'] : [] as $warning) {
            if (is_string($warning)) {
                $lines[] = '  ' . $warning;
            }
        }
    }

    /**
     * The review policy a plan prepared for this revision freezes: budget and reviewer selection. Printed only when the
     * project configured one or its committed section is invalid, so a project on the defaults sees no change; the JSON
     * card always carries it.
     *
     * @param list<string> $lines
     * @param array<mixed> $budget
     */
    private function appendReviewBudget(array &$lines, array $budget, bool $german): void
    {
        $error = $budget['error'] ?? null;
        // The profile is chosen after approval, so the card states where the policy applies instead of guessing it.
        $scope = $german
            ? 'gilt für surgical, standard und hardened; manual hat keine Review-Stages und liest es nicht'
            : 'applies to surgical, standard and hardened; manual has no review stages and does not read it';
        if (is_string($error)) {
            $lines[] = sprintf(
                $german
                    ? 'Review-Policy: ungültig; enter bereitet für surgical, standard und hardened keinen Ausführungsplan vor, für manual ebenfalls nicht, außer wenn nur das Budget oder review.reviewers ungültig ist: %s'
                    : 'Review policy: invalid; enter prepares no execution plan for surgical, standard or hardened, nor for manual unless only the budget or review.reviewers is invalid: %s',
                $error,
            );

            return;
        }
        $every = $budget['attention_every_changes_required'] ?? null;
        if (($budget['source'] ?? null) === InitReviewPolicySettings::SOURCE_COMMITTED && is_int($every)) {
            $allowed = is_array($budget['allowed'] ?? null) ? $budget['allowed'] : [];
            $lines[] = sprintf(
                $german
                    ? 'Review-Budget: menschliche Attention nach je %d changes_required-Ergebnissen (review.attention_every_changes_required im Basis-Commit des Contracts; erlaubt %d-%d; nie automatisch bestanden; %s)'
                    : 'Review budget: human Attention after every %d changes_required results (review.attention_every_changes_required committed at the Contract base commit; allowed %d-%d; never an automatic pass; %s)',
                $every,
                is_int($allowed['min'] ?? null) ? $allowed['min'] : InitReviewPolicySettings::MIN,
                is_int($allowed['max'] ?? null) ? $allowed['max'] : InitReviewPolicySettings::MAX,
                $scope,
            );
        }
        $reviewers = $budget['reviewers'] ?? null;
        if (($budget['reviewers_source'] ?? null) === InitReviewPolicySettings::SOURCE_COMMITTED && is_array($reviewers) && $reviewers !== []) {
            $lines[] = sprintf(
                $german
                    ? 'Reviewer: %s, in dieser Reihenfolge (review.reviewers im Basis-Commit des Contracts; ersetzt die Review-Stages von surgical und standard; hardened behält seine feste Kette; manual hat keine Review-Stages)'
                    : 'Reviewers: %s, in this order (review.reviewers committed at the Contract base commit; replaces the review stages of surgical and standard; hardened keeps its fixed chain; manual has no review stages)',
                implode(', ', array_map(static fn (mixed $id): string => is_string($id) ? $id : '?', $reviewers)),
            );
        }
        $required = $budget['required_reviewers'] ?? null;
        if (($budget['required_reviewers_source'] ?? null) === InitReviewPolicySettings::SOURCE_COMMITTED && is_array($required) && $required !== []) {
            $lines[] = sprintf(
                $german
                    ? 'Pflicht-Reviewer: %s (review.required_reviewers im Basis-Commit des Contracts; müssen den finalen Kandidaten prüfen; fehlen sie in einem Profil, werden sie vor verify angehängt; manual und eine Reviewer-Auswahl ohne sie werden abgelehnt)'
                    : 'Required reviewers: %s (review.required_reviewers committed at the Contract base commit; must review the final candidate; appended before verify where a profile lacks them; manual and a reviewer selection without them are refused)',
                implode(', ', array_map(static fn (mixed $id): string => is_string($id) ? $id : '?', $required)),
            );
        }
    }

    /**
     * The two command lists a Contract with a pre-review list (#1518) declares; the execution plan freezes both. A card
     * without them (no pre-review list, or an older projection) prints nothing.
     *
     * @param list<string> $lines
     * @param array<array-key, mixed> $policy
     * @param string|null $source the owner's label comparing the Contract's list with the project default at its base
     */
    private function appendValidationPolicy(array &$lines, array $policy, ?string $source, bool $german): void
    {
        $commands = static fn (string $key): array => is_array($policy[$key] ?? null) ? array_values(array_filter($policy[$key], is_string(...))) : [];
        $preReview = $commands('pre_review');
        $source = $source === null ? null : InitConfigLoader::oneLine($source);
        if ($preReview === [] && $source === null) {
            return;
        }
        if ($source !== null) {
            // The owner's label compares the Contract's list with the project default at its base; it is not provenance.
            $lines[] = ($german ? 'Validierungsrichtlinie: ' : 'Validation policy: ') . $source;
        }
        if ($preReview === []) {
            return;
        }
        $lines[] = $german
            ? 'Pre-Review-Validierung (läuft vor jedem Review; der Ausführungsplan friert sie ein):'
            : 'Pre-review validation (runs before each review; frozen in the execution plan):';
        foreach ($preReview as $command) {
            $lines[] = '  - ' . InitConfigLoader::oneLine($command);
        }
        $lines[] = $german
            ? 'Abnahme-Validierung (verify verlangt jeden Befehl in dieser Reihenfolge; ein Fehlschlag hält für eine menschliche Entscheidung an):'
            : 'Acceptance validation (verify requires every command in this order; a failure stops for a human decision):';
        foreach ($commands('acceptance') as $command) {
            $lines[] = '  - ' . InitConfigLoader::oneLine($command);
        }
    }

    /**
     * The isolated Run's worktree and the prepare commands `enter` runs there (#1724), or why the Run stays shared.
     *
     * @param list<string> $lines
     * @param array<array-key, mixed>|null $workspace the card's `workspace`
     */
    private function appendWorkspace(array &$lines, ?array $workspace, ?string $error, bool $german): void
    {
        if ($error !== null && trim($error) !== '') {
            $lines[] = ($german ? 'Arbeitsbereich: ' : 'Workspace: ') . InitConfigLoader::oneLine($error);
        }
        if ($workspace === null || !is_string($workspace['location'] ?? null)) {
            return;
        }
        $lines[] = ($german ? 'Arbeitsbereich: eigener Worktree des Runs: ' : "Workspace: the Run's own worktree: ") . InitConfigLoader::oneLine($workspace['location']);
        $prepare = is_array($workspace['prepare'] ?? null) ? array_filter($workspace['prepare'], is_string(...)) : [];
        $lines[] = '  ' . ($german ? 'enter führt dort einmal aus:' : 'enter runs there once:') . ($prepare === [] ? ($german ? ' nichts' : ' nothing') : '');
        foreach ($prepare as $command) {
            $lines[] = '    - ' . InitConfigLoader::oneLine($command);
        }
    }

    /**
     * The remote acceptance coverage verify will use (#1724): which trusted workflow, events, CI jobs and steps stand
     * for each acceptance command. Approving the Contract approves this coverage, so the text card shows it. The card
     * value is read through the plan's own validator; a value it refuses is named, not guessed at.
     *
     * @param array<array-key, mixed> $subject
     * @return list<string>
     */
    public static function remoteAcceptanceLines(array $subject, bool $german): array
    {
        $lines = [];
        if (array_key_exists('remote_acceptance', $subject)) {
            self::appendRemoteAcceptance($lines, $subject, $german);
        }
        $error = $subject['remote_acceptance_error'] ?? null;
        if (is_string($error) && trim($error) !== '') {
            $lines[] = ($german ? 'Remote-Abnahme: ' : 'Remote acceptance: ') . InitConfigLoader::oneLine($error);
        }

        return $lines;
    }

    /**
     * @param list<string> $lines
     * @param array<array-key, mixed> $subject
     */
    private static function appendRemoteAcceptance(array &$lines, array $subject, bool $german): void
    {
        try {
            $remote = ExecutionPlan::remoteAcceptance($subject['remote_acceptance'] ?? null, null);
        } catch (InvalidArgumentException $unreadable) {
            $lines[] = ($german ? 'Remote-Abnahme: ' : 'Remote acceptance: ') . InitConfigLoader::oneLine($unreadable->getMessage());

            return;
        }
        $workflow = InitConfigLoader::oneLine($remote['workflow']);
        $events = implode(', ', array_map(InitConfigLoader::oneLine(...), $remote['events']));
        $lines[] = $german
            ? sprintf('Remote-Abnahme (verify übernimmt einen bestandenen Lauf von %s, Ereignisse: %s, auf genau diesem Kandidaten statt die Befehle lokal auszuführen):', $workflow, $events)
            : sprintf('Remote acceptance (verify takes a passed run of %s, events: %s, on exactly this candidate instead of running the commands locally):', $workflow, $events);
        foreach ($remote['covers'] as $command => $jobs) {
            $lines[] = '  - ' . InitConfigLoader::oneLine((string) $command) . ($german ? ' durch:' : ' covered by:');
            foreach ($jobs as $job => $steps) {
                $lines[] = '    - ' . InitConfigLoader::oneLine((string) $job) . ': ' . implode(', ', array_map(InitConfigLoader::oneLine(...), $steps));
            }
        }
    }

    /**
     * The Contract's validation compared with the project's declared guidance and this machine. Printed only
     * when guidance is declared or a finding exists, so a project without `contract.validation` sees no change.
     *
     * @param list<string> $lines
     * @param array<array-key, mixed> $guidance
     */
    private function appendValidationGuidance(array &$lines, array $guidance, bool $german): void
    {
        $strings = static fn (string $key): array => is_array($guidance[$key] ?? null) ? array_values(array_filter($guidance[$key], is_string(...))) : [];
        $prepare = $strings('prepare');
        $checks = $strings('checks');
        $warnings = $strings('warnings');
        $findings = is_array($guidance['findings'] ?? null) ? array_values(array_filter($guidance['findings'], is_array(...))) : [];
        if ($prepare === [] && $checks === [] && $warnings === [] && $findings === []) {
            return;
        }
        $lines[] = $german
            ? 'Validierungsvorgaben (contract.validation im Basis-Commit des Contracts; nur Hinweise, keine Freigabe):'
            : 'Validation guidance (contract.validation committed at the Contract base commit; advisory, grants nothing):';
        if ($checks !== []) {
            $lines[] = '  ' . ($german ? 'Projekt-Checks: ' : 'Project checks: ') . implode('; ', $checks);
        }
        if ($prepare !== []) {
            $lines[] = '  ' . ($german ? 'Vorbereitung: ' : 'Preparation: ') . implode('; ', $prepare);
        }
        foreach ($findings as $finding) {
            $command = is_string($finding['command'] ?? null) ? $finding['command'] : '';
            $entry = is_int($finding['entry'] ?? null) ? $finding['entry'] : 0;
            $executable = is_string($finding['executable'] ?? null) ? $finding['executable'] : '';
            $lines[] = '  - ' . match ($finding['code'] ?? null) {
                ContractValidationGuidance::DECLARED_CHECK_MISSING => $german
                    ? 'Der Contract lässt den Projekt-Check aus: ' . $command
                    : 'The Contract omits the project check: ' . $command,
                ContractValidationGuidance::PREPARATION_MISSING => $german
                    ? sprintf('Validierung #%d nutzt %s aus einem von Git ignorierten Pfad, ohne vorherigen Vorbereitungsbefehl: %s', $entry, $executable, $command)
                    : sprintf('Validation #%d uses %s from a Git-ignored path with no preparation command before it: %s', $entry, $executable, $command),
                ContractValidationGuidance::NOT_RUNNABLE => $german
                    ? sprintf('Validierung #%d beginnt nicht mit einem ausführbaren Befehl (%s): %s', $entry, $executable, $command)
                    : sprintf('Validation #%d does not start with a runnable command (%s): %s', $entry, $executable, $command),
                default => $command,
            };
        }
        foreach ($warnings as $warning) {
            $lines[] = '  ' . $warning;
        }
    }

    /**
     * The commit exported validation starts from, and HEAD only when it differs: a fact, not a judgment
     * about whether the base is stale. A Contract without a base commit says so instead of guessing one.
     */
    private function baseCommitLine(?string $base, ?string $head, bool $german): string
    {
        $label = $german ? 'Basis-Commit: ' : 'Base commit: ';
        if ($base === null) {
            return $label . ($german ? 'keiner erfasst' : 'none recorded');
        }
        if ($head === null || $head === $base) {
            return $label . $base;
        }

        return $label . sprintf(
            $german ? '%s (HEAD ist %s; die exportierte Validierung geht vom Basis-Commit aus)' : '%s (HEAD is %s; exported validation starts from the base commit)',
            $base,
            $head,
        );
    }

    /** @param list<string> $lines */
    private function appendText(array &$lines, string $label, string $value): void
    {
        $lines[] = $label . ':';
        foreach (preg_split('/\R/', $value) ?: [$value] as $line) {
            $lines[] = '  ' . $line;
        }
    }

    /** @param list<string> $lines
     *  @param list<string> $items
     */
    private function appendList(array &$lines, string $label, array $items, bool $german): void
    {
        $lines[] = $label . ':';
        if ($items === []) {
            $lines[] = '  ' . ($german ? '(keine angegeben)' : '(none specified)');

            return;
        }
        foreach ($items as $item) {
            $lines[] = '  - ' . $item;
        }
    }

    /** @param list<string> $lines */
    private function appendRevisionDelta(
        array &$lines,
        WorkflowContractApprovalPresentation $decision,
        bool $german,
    ): void {
        $delta = $decision->revisionDelta();
        if ($delta === null) {
            return;
        }

        $lines[] = $german
            ? sprintf('Änderungen seit Revision %d (neue Revision %d):', $delta['from_revision'], $delta['to_revision'])
            : sprintf('Changes since revision %d (new revision %d):', $delta['from_revision'], $delta['to_revision']);
        if ($delta['previous_approved_by'] !== null) {
            $lines[] = '  ' . ($german ? 'Vorherige Revision freigegeben von: ' : 'Previous revision approved by: ') . $delta['previous_approved_by'];
        }
        if ($delta['previous_approved_at'] !== null) {
            $lines[] = '  ' . ($german ? 'Vorherige Freigabe am: ' : 'Previous approval at: ') . $delta['previous_approved_at'];
        }
        if ($delta['previous_goal'] !== null) {
            $lines[] = '  ' . ($german ? 'Vorheriges Ziel: ' : 'Previous goal: ') . $delta['previous_goal'];
        }
        if ($delta['base_commit_change'] !== null) {
            $none = $german ? 'keiner' : 'none';
            $lines[] = '  ' . ($german ? 'Basis-Commit: ' : 'Base commit: ')
                . ($delta['base_commit_change']['from'] ?? $none) . ' -> ' . ($delta['base_commit_change']['to'] ?? $none);
        }

        foreach ($delta['lists'] as $label => $changes) {
            $lines[] = '  ' . $this->revisionLabel($label, $german) . ':';
            foreach ($changes['added'] as $item) {
                $lines[] = '    + ' . $item;
            }
            foreach ($changes['removed'] as $item) {
                $lines[] = '    - ' . $item;
            }
        }

        if ($delta['empty']) {
            $lines[] = '  ' . ($german
                ? 'Ziel, Basis-Commit, Scope, Validierung, Ausschlüsse, Abnahmekriterien, Verhaltensanker, Tags, Oberflächen und Operating-Prompts sind unverändert.'
                : 'Goal, base commit, scope, validation, non-goals, acceptance criteria, behavior anchors, tags, surfaces, and operating prompts are unchanged.');
        }
    }

    private function revisionLabel(string $label, bool $german): string
    {
        if (!$german) {
            return $label;
        }

        return match ($label) {
            'Validation' => 'Validierung',
            'Non-goals' => 'Ausgeschlossen',
            'Acceptance criteria' => 'Abnahmekriterien',
            'Behavior anchors' => 'Verhaltensanker',
            'Surfaces' => 'Oberflächen',
            'Operating prompt manifest' => 'Operating-Prompt-Manifest',
            'Operating prompts' => 'Operating-Prompts',
            'Operating prompt order' => 'Operating-Prompt-Reihenfolge',
            default => $label,
        };
    }
}
