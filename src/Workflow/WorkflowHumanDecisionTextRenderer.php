<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use InvalidArgumentException;
use voku\AgentLoop\Cli\PrintedCommands;
use voku\AgentLoop\Execution\ExecutionPlan;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\Init\InitReviewPolicySettings;
use voku\AgentLoop\Presentation\MessageCatalog;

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
        $catalog = $language->catalog();
        $contract = $decision->contract;
        $card = (new WorkflowDecisionCardFactory($this->rootPath, $language))->contractApproval($decision);

        // The card comes first so a host that shows only the top of the output still shows it.
        $lines = explode("\n", rtrim($this->renderCard($card, $catalog), "\n"));
        $lines[] = '';
        $lines[] = $catalog->text('Contract details:');
        $this->appendList($lines, 'Scope', $contract->scope, $catalog);
        $this->appendList($lines, $catalog->text('Non-goals'), $contract->nonGoals, $catalog);
        $this->appendList($lines, $catalog->text('Validation'), $contract->validation, $catalog);
        $this->appendList(
            $lines,
            $catalog->text('Operating prompt manifest'),
            $contract->operatingPromptManifest === null ? [] : [$contract->operatingPromptManifest],
            $catalog,
        );
        $this->appendList(
            $lines,
            $catalog->text('Operating prompts'),
            $decision->operatingPromptSummaries($contract->operatingPrompts),
            $catalog,
        );
        $this->appendRevisionDelta($lines, $decision, $catalog);

        return implode("\n", array_map(InitConfigLoader::oneLine(...), $lines)) . "\n";
    }

    /**
     * The default text of a pending decision: the owner's brief, row for row, then the command of every choice
     * that has one. The brief carries no commands, because a host runs the chosen one itself; a person at the
     * terminal needs each once. The rest of the card prints only with --details (renderCard).
     *
     * Written straight to a terminal, the same entries are laid out for that terminal instead
     * (WorkflowDecisionTerminalRenderer); a pipe, a file and a buffer a program reads the output into get the rows
     * above.
     *
     * @param array<array-key, mixed> $decision a projected human_decision
     * @param bool $commands false when the full card follows, which states each command itself
     * @param WorkflowDecisionTerminalRenderer|false|null $terminal the terminal to lay the text out for, false for
     *        the plain rows, null to find out where this process writes
     */
    public static function renderBrief(array $decision, bool $commands = true, WorkflowDecisionTerminalRenderer|false|null $terminal = null): string
    {
        $brief = is_array($decision['brief'] ?? null) ? $decision['brief'] : [];
        $terminal ??= WorkflowDecisionTerminalRenderer::detect() ?? false;
        $lines = $terminal === false ? null : $terminal->rows($decision, $commands);
        // The choices already stand in the terminal's rows, each with its command.
        $laidOut = $lines !== null;
        // With the choices, the terminal's rows are the last thing a command prints; without them the full card follows.
        $last = $laidOut && $commands;
        $commands = $commands && !$laidOut;
        $printed = $brief['human']['lines'] ?? $brief['lines'] ?? null;
        $lines ??= array_values(array_filter(is_array($printed) ? $printed : [], is_string(...)));
        $card = is_array($decision['card'] ?? null) ? $decision['card'] : [];
        // Choices that share one command print it once, under all their labels.
        $labels = [];
        foreach ($commands && is_array($card['choices'] ?? null) ? $card['choices'] : [] as $choice) {
            if (is_array($choice) && is_string($choice['label'] ?? null) && is_string($choice['command'] ?? null)) {
                $labels[$choice['command']][] = $choice['label'];
            }
        }
        $runnable = [];
        foreach ($labels as $command => $names) {
            $runnable[] = '  ' . implode(' / ', $names) . ': ' . PrintedCommands::own($command);
        }
        if ($runnable !== []) {
            $language = is_string($brief['language'] ?? null) ? $brief['language'] : MessageCatalog::SOURCE_LANGUAGE;
            array_push($lines, '', MessageCatalog::forLanguage($language)->text('Commands:'), ...$runnable);
        }
        // JSON names the gap in brief.translate_to; the text says it below the brief, outside the lines to relay. It
        // stands above a decision whose own rows are the last thing printed.
        if (is_string($brief['translate_to'] ?? null) && is_string($brief['language'] ?? null)) {
            $note = sprintf('Translate: this text is in %s; %s was requested. Translate the explanatory text for the human; keep commands and identifiers verbatim.', $brief['language'], $brief['translate_to']);
            $lines = $last ? [$note, '', ...$lines] : [...$lines, '', $note];
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * Text form of a decision card, printed with --details. Every line comes from the typed card, so the
     * text and JSON projections cannot drift apart. Planner and stage text reaches the terminal with its control
     * characters escaped, and a line break inside one value stays inside its line.
     */
    public function renderCard(WorkflowDecisionCard $card, ?MessageCatalog $catalog = null): string
    {
        $catalog ??= WorkflowPresentationLanguage::resolve($this->rootPath)->catalog();
        // #1185: the decision comes first; every line the card printed before follows under Details, nothing is
        // dropped. The default output is the brief (renderBrief); this is what --details adds.
        $lines = explode("\n", rtrim($this->renderDecision($card, $catalog), "\n"));
        $lines[] = '';
        $lines[] = 'Details:';
        if ($card->type === 'contract_approval') {
            $base = $card->subject['base_commit'] ?? null;
            $head = $card->subject['head_commit'] ?? null;
            $lines[] = $this->baseCommitLine(is_string($base) ? $base : null, is_string($head) ? $head : null, $catalog);
            $surfaces = $card->subject['surfaces'] ?? null;
            if (is_array($surfaces) && $surfaces !== []) {
                $lines[] = $catalog->text('Surfaces: ') . implode(', ', array_filter($surfaces, is_string(...)));
            }
            $delegatedReason = $card->subject['delegated_approval_reason'] ?? null;
            if (is_string($delegatedReason)) {
                $lines[] = sprintf($catalog->text('Delegated approval: committed at the base commit, but a named human approves this revision (%s).'), $delegatedReason);
            }
        }
        $lines[] = $catalog->text('Why now: ') . $card->whyNow['summary'];
        // A Contract approval of a revision after the first lists its differences once, below the Contract details
        // (appendRevisionDelta), so the current Contract reads before them (#1868).
        foreach (isset($card->whyNow['previous_revision']) ? [] : $card->whyNow['changes'] as $change) {
            $lines[] = '  - ' . $change;
        }
        if ($card->proposedOutcomes !== null) {
            $lines[] = $catalog->text('Proposed outcomes (not verified):');
            $previous = $card->proposedOutcomes['previous_contract_declaration'] ?? null;
            if ($previous !== null) {
                $lines[] = sprintf(
                    $catalog->text('Previous Contract declaration (revision %d; not runtime evidence; approval metadata: %s):'),
                    $previous['revision'],
                    $previous['recorded_as_approved'] ? $catalog->text('recorded as approved') : $catalog->text('not recorded as approved'),
                );
                $this->appendList($lines, $catalog->text('Previous declared behavior anchors'), $previous['behavior_anchors'], $catalog);
                $this->appendList($lines, $catalog->text('Previous acceptance criteria'), $previous['acceptance_criteria'], $catalog);
                $unchanged = $card->proposedOutcomes['criteria_unchanged_since_previous_revision'] ?? null;
                if (is_bool($unchanged)) {
                    $lines[] = sprintf(
                        $catalog->text('Acceptance criteria unchanged since revision %d: %s'),
                        $previous['revision'],
                        $unchanged ? $catalog->text('yes') : $catalog->text('no'),
                    );
                }
            }
            $this->appendList($lines, $catalog->text('Declared behavior anchors'), $card->proposedOutcomes['behavior_anchors'], $catalog);
            $this->appendList($lines, $catalog->text('Acceptance criteria'), $card->proposedOutcomes['acceptance_criteria'], $catalog);
            if (isset($card->subject['owner_attributions']) && is_array($card->subject['owner_attributions']) && $card->subject['owner_attributions'] !== []) {
                $lines[] = $catalog->text('Contract attribution text (self-asserted; identity and intent are not authenticated):');
                foreach ($card->subject['owner_attributions'] as $attribution) {
                    if (!is_array($attribution) || !is_string($attribution['value'] ?? null)) {
                        continue;
                    }
                    $lines[] = sprintf($catalog->text('  - revision %s %s: %s'), $attribution['revision'] ?? '?', $attribution['source'] ?? $catalog->text('unknown source'), $attribution['value']);
                }
            }
            $review = $card->proposedOutcomes['owner_note_review'] ?? null;
            if ($review !== null) {
                $lines[] = $catalog->text('Clarification before approval:');
                $lines[] = '  ' . $review['guidance'];
            }
        }
        if ($card->mayChange !== [] || $card->type === 'contract_approval') {
            $this->appendList($lines, $catalog->text('May change'), $card->mayChange, $catalog);
        }
        if ($card->outOfScope !== [] || $card->type === 'contract_approval') {
            $this->appendList($lines, $catalog->text('Out of scope'), $card->outOfScope, $catalog);
        }
        if ($card->type === 'contract_approval') {
            $this->appendDeveloperInterview($lines, $card->subject['developer_interview'] ?? null, $catalog);
            $this->appendFocusedTestPaths($lines, $card->subject['focused_test_paths'] ?? null, $catalog);
            $guidance = $card->subject['validation_guidance'] ?? null;
            if (is_array($guidance)) {
                $this->appendValidationGuidance($lines, $guidance, $catalog);
            }
            $budget = $card->subject['review_budget'] ?? null;
            if (is_array($budget)) {
                $this->appendReviewBudget($lines, $budget, $catalog);
            }
            $policy = $card->subject['validation_policy'] ?? null;
            $policySource = $card->subject['validation_policy_source'] ?? null;
            if (is_array($policy) || is_string($policySource)) {
                $this->appendValidationPolicy($lines, is_array($policy) ? $policy : [], is_string($policySource) ? $policySource : null, $catalog);
            }
            array_push($lines, ...self::remoteAcceptanceLines($card->subject, $catalog), ...self::externalCiLines($card->subject, $catalog));
            $workspace = $card->subject['workspace'] ?? null;
            $workspaceError = $card->subject['workspace_error'] ?? null;
            $this->appendWorkspace($lines, is_array($workspace) ? $workspace : null, is_string($workspaceError) ? $workspaceError : null, $catalog);
        }
        $lines[] = $catalog->text('Proof:');
        $validation = $card->proof['validation'];
        $lines[] = '  ' . $catalog->text('Validation: ') . $validation['state']
            . ($validation['detail'] === null ? '' : ' (' . $validation['detail'] . ')');
        foreach ($validation['planned'] as $command) {
            $lines[] = '    ' . $catalog->text('planned: ') . $command;
        }
        $review = $card->proof['review'];
        $lines[] = '  Review: ' . $review['state'] . ($review['detail'] === null ? '' : ' (' . $review['detail'] . ')');
        if ($card->unknown !== []) {
            $lines[] = $catalog->text('Unknown:');
            foreach ($card->unknown as $item) {
                $lines[] = '  - ' . $item;
            }
        }
        $lines[] = '';
        $lines[] = $card->authorizes;
        $lines[] = $catalog->text('Available choices:');
        foreach ($card->choices as $choice) {
            $lines[] = '  ' . $choice['label'] . ': ' . PrintedCommands::own($choice['effect']);
            if ($choice['command'] !== null) {
                $lines[] = '    ' . ($choice['id'] === 'approve' ? $catalog->text('Approval action: ') : '') . PrintedCommands::own($choice['command']);
            }
        }

        return implode("\n", array_map(InitConfigLoader::oneLine(...), $lines)) . "\n";
    }

    /**
     * The decision-first part of a card (#1185): title, task, revision, goal, the decision, what waits on it
     * and each choice with its exact command. Every line comes from the owner card; a card from an older
     * projection without the decision fields prints only the lines it holds.
     */
    public function renderDecision(WorkflowDecisionCard $card, ?MessageCatalog $catalog = null): string
    {
        $catalog ??= WorkflowPresentationLanguage::resolve($this->rootPath)->catalog();
        $lines = [$card->title];
        $taskId = $card->subject['task_id'] ?? null;
        if (is_string($taskId)) {
            $lines[] = $catalog->text('Task: ') . $taskId;
        }
        $revision = $card->subject['contract_revision'] ?? null;
        if (is_int($revision)) {
            $lines[] = sprintf('Revision: %d', $revision);
        }
        $goal = $card->goal ?? (is_string($card->subject['goal'] ?? null) ? $card->subject['goal'] : null);
        if ($goal !== null) {
            $this->appendText($lines, $catalog->text('Goal'), $goal);
        }
        if ($card->question !== null) {
            $lines[] = $catalog->text('Decision: ') . $card->question;
        }
        if ($card->blocked !== null) {
            $lines[] = $catalog->text('Blocked: ') . $card->blocked;
        }
        $lines[] = $catalog->text('Choices:');
        foreach ($card->choices as $index => $choice) {
            $branch = $index === array_key_last($card->choices) ? '  `-- ' : '  |-- ';
            $lines[] = $branch . $choice['label'] . ': ' . PrintedCommands::own($choice['command'] ?? $choice['effect']);
        }
        if (is_string($taskId)) {
            $lines[] = $catalog->text('Offline view: ') . 'agent-loop workflow explain ' . $taskId . ' --card';
        }

        return implode("\n", array_map(InitConfigLoader::oneLine(...), $lines)) . "\n";
    }

    /**
     * The developer interview Q&A the approval rests on; a card without a recorded round prints nothing.
     *
     * @param list<string> $lines
     */
    private function appendDeveloperInterview(array &$lines, mixed $interview, MessageCatalog $catalog): void
    {
        if (!is_array($interview)) {
            return;
        }
        $lines[] = $catalog->text('Developer interview (answers bind only where the Contract states them):');
        if (is_string($interview['unreadable'] ?? null)) {
            $lines[] = $catalog->text('  unreadable: ') . InitConfigLoader::oneLine($interview['unreadable']);
        }
        $waiver = $interview['round_waiver'] ?? null;
        if (is_array($waiver)) {
            $lines[] = sprintf($catalog->text('  round waived by %s: %s'), self::oneLineField($waiver, 'by'), self::oneLineField($waiver, 'reason'));
        }
        foreach (is_array($interview['questions'] ?? null) ? $interview['questions'] : [] as $question) {
            if (!is_array($question)) {
                continue;
            }
            $toAgent = ($question['asked_by_role'] ?? null) === ContractInterviewQuestion::ROLE_DEVELOPER;
            $lines[] = $toAgent
                ? sprintf($catalog->text('  %s (%s asks the agent): %s'), self::oneLineField($question, 'id'), self::oneLineField($question, 'asked_by'), self::oneLineField($question, 'question'))
                : sprintf('  %s: %s', self::oneLineField($question, 'id'), self::oneLineField($question, 'question'));
            $answer = $question['answer'] ?? null;
            $waived = $question['waiver'] ?? null;
            $lines[] = match (true) {
                is_array($answer) && $toAgent => sprintf(
                    $catalog->text('    agent response by %s (evidence, not authority; %s): %s'),
                    self::oneLineField($answer, 'by'),
                    InitConfigLoader::oneLine(implode(', ', array_filter(is_array($answer['evidence'] ?? null) ? $answer['evidence'] : [], is_string(...)))),
                    self::oneLineField($answer, 'text'),
                ),
                is_array($answer) => sprintf($catalog->text('    answer by %s: %s'), self::oneLineField($answer, 'by'), self::oneLineField($answer, 'text')),
                is_array($waived) => sprintf($catalog->text('    waived by %s: %s'), self::oneLineField($waived, 'by'), self::oneLineField($waived, 'reason')),
                $toAgent => $catalog->text('    open: the agent has not responded yet'),
                default => $catalog->text('    open'),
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
    private function appendFocusedTestPaths(array &$lines, mixed $focused, MessageCatalog $catalog): void
    {
        if (!is_array($focused) || !is_array($focused['patterns'] ?? null)) {
            return;
        }
        $lines[] = $catalog->text('May join later without a new approval (contract.focused_test_paths committed at the Contract base commit):');
        $patterns = array_values(array_filter($focused['patterns'], is_string(...)));
        if ($patterns === []) {
            $lines[] = '  ' . $catalog->text('(none configured; every file added later needs a new approval)');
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
    private function appendReviewBudget(array &$lines, array $budget, MessageCatalog $catalog): void
    {
        $error = $budget['error'] ?? null;
        // The profile is chosen after approval, so the card states where the policy applies instead of guessing it.
        $scope = $catalog->text('applies to surgical, standard and hardened; manual has no review stages and does not read it');
        if (is_string($error)) {
            $lines[] = sprintf(
                $catalog->text('Review policy: invalid; enter prepares no execution plan for surgical, standard or hardened, nor for manual unless only the budget or review.reviewers is invalid: %s'),
                $error,
            );

            return;
        }
        $every = $budget['attention_every_changes_required'] ?? null;
        if (($budget['source'] ?? null) === InitReviewPolicySettings::SOURCE_COMMITTED && is_int($every)) {
            $allowed = is_array($budget['allowed'] ?? null) ? $budget['allowed'] : [];
            $lines[] = sprintf(
                $catalog->text('Review budget: human Attention after every %d changes_required results (review.attention_every_changes_required committed at the Contract base commit; allowed %d-%d; never an automatic pass; %s)'),
                $every,
                is_int($allowed['min'] ?? null) ? $allowed['min'] : InitReviewPolicySettings::MIN,
                is_int($allowed['max'] ?? null) ? $allowed['max'] : InitReviewPolicySettings::MAX,
                $scope,
            );
        }
        $reviewers = $budget['reviewers'] ?? null;
        if (($budget['reviewers_source'] ?? null) === InitReviewPolicySettings::SOURCE_COMMITTED && is_array($reviewers) && $reviewers !== []) {
            $lines[] = sprintf(
                $catalog->text('Reviewers: %s, in this order (review.reviewers committed at the Contract base commit; replaces the review stages of surgical and standard; hardened keeps its fixed chain; manual has no review stages)'),
                implode(', ', array_map(static fn (mixed $id): string => is_string($id) ? $id : '?', $reviewers)),
            );
        }
        $required = $budget['required_reviewers'] ?? null;
        if (($budget['required_reviewers_source'] ?? null) === InitReviewPolicySettings::SOURCE_COMMITTED && is_array($required) && $required !== []) {
            $lines[] = sprintf(
                $catalog->text('Required reviewers: %s (review.required_reviewers committed at the Contract base commit; must review the final candidate; appended before verify where a profile lacks them; manual and a reviewer selection without them are refused)'),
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
    private function appendValidationPolicy(array &$lines, array $policy, ?string $source, MessageCatalog $catalog): void
    {
        $commands = static fn (string $key): array => is_array($policy[$key] ?? null) ? array_values(array_filter($policy[$key], is_string(...))) : [];
        $preReview = $commands('pre_review');
        $source = $source === null ? null : InitConfigLoader::oneLine($source);
        if ($preReview === [] && $source === null) {
            return;
        }
        if ($source !== null) {
            // The owner's label compares the Contract's list with the project default at its base; it is not provenance.
            // The card keeps the English label; only its display is translated.
            $lines[] = $catalog->text('Validation policy: ') . $catalog->text($source);
        }
        if ($preReview === []) {
            return;
        }
        $lines[] = $catalog->text('Pre-review validation (runs before each review; frozen in the execution plan):');
        foreach ($preReview as $command) {
            $lines[] = '  - ' . InitConfigLoader::oneLine($command);
        }
        $lines[] = $catalog->text('Acceptance validation (verify requires every command in this order; a failure stops for a human decision):');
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
    private function appendWorkspace(array &$lines, ?array $workspace, ?string $error, MessageCatalog $catalog): void
    {
        if ($error !== null && trim($error) !== '') {
            $lines[] = $catalog->text('Workspace: ') . InitConfigLoader::oneLine($error);
        }
        if ($workspace === null || !is_string($workspace['location'] ?? null)) {
            return;
        }
        $lines[] = $catalog->text("Workspace: the Run's own worktree: ") . InitConfigLoader::oneLine($workspace['location']);
        $prepare = is_array($workspace['prepare'] ?? null) ? array_filter($workspace['prepare'], is_string(...)) : [];
        $lines[] = '  ' . $catalog->text('enter runs there once:') . ($prepare === [] ? $catalog->text(' nothing') : '');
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
    public static function remoteAcceptanceLines(array $subject, MessageCatalog $catalog): array
    {
        $lines = [];
        if (array_key_exists('remote_acceptance', $subject)) {
            self::appendRemoteAcceptance($lines, $subject, $catalog);
        }
        $error = $subject['remote_acceptance_error'] ?? null;
        if (is_string($error) && trim($error) !== '') {
            $lines[] = $catalog->text('Remote acceptance: ') . InitConfigLoader::oneLine($error);
        }

        return $lines;
    }

    /**
     * The checks the Contract leaves to external CI (#1974), which approving it accepts.
     *
     * @param array<array-key, mixed> $subject
     * @return list<string>
     */
    public static function externalCiLines(array $subject, MessageCatalog $catalog): array
    {
        $entries = ContractValidationGuidance::externalCiEntries($subject);

        return $entries === [] ? [] : [
            $catalog->text(ContractValidationGuidance::EXTERNAL_CI_LABEL) . ':',
            ...array_map(static fn (string $entry): string => '  - ' . InitConfigLoader::oneLine($entry), $entries),
        ];
    }

    /**
     * @param list<string> $lines
     * @param array<array-key, mixed> $subject
     */
    private static function appendRemoteAcceptance(array &$lines, array $subject, MessageCatalog $catalog): void
    {
        try {
            $remote = ExecutionPlan::remoteAcceptance($subject['remote_acceptance'] ?? null, null);
        } catch (InvalidArgumentException $unreadable) {
            $lines[] = $catalog->text('Remote acceptance: ') . InitConfigLoader::oneLine($unreadable->getMessage());

            return;
        }
        $workflow = InitConfigLoader::oneLine($remote['workflow']);
        $events = implode(', ', array_map(InitConfigLoader::oneLine(...), $remote['events']));
        $lines[] = sprintf($catalog->text('Remote acceptance (verify takes a passed run of %s, events: %s, on exactly this candidate instead of running the commands locally):'), $workflow, $events);
        foreach ($remote['covers'] as $command => $jobs) {
            $lines[] = '  - ' . InitConfigLoader::oneLine(strval($command)) . $catalog->text(' covered by:');
            foreach ($jobs as $job => $steps) {
                $lines[] = '    - ' . InitConfigLoader::oneLine(strval($job)) . ': ' . implode(', ', array_map(InitConfigLoader::oneLine(...), $steps));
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
    private function appendValidationGuidance(array &$lines, array $guidance, MessageCatalog $catalog): void
    {
        $strings = static fn (string $key): array => is_array($guidance[$key] ?? null) ? array_values(array_filter($guidance[$key], is_string(...))) : [];
        $prepare = $strings('prepare');
        $checks = $strings('checks');
        $warnings = $strings('warnings');
        $findings = is_array($guidance['findings'] ?? null) ? array_values(array_filter($guidance['findings'], is_array(...))) : [];
        if ($prepare === [] && $checks === [] && $warnings === [] && $findings === []) {
            return;
        }
        $lines[] = $catalog->text('Validation guidance (contract.validation committed at the Contract base commit; advisory, grants nothing):');
        if ($checks !== []) {
            $lines[] = '  ' . $catalog->text('Project checks: ') . implode('; ', $checks);
        }
        if ($prepare !== []) {
            $lines[] = '  ' . $catalog->text('Preparation: ') . implode('; ', $prepare);
        }
        foreach ($findings as $finding) {
            $command = is_string($finding['command'] ?? null) ? $finding['command'] : '';
            $entry = is_int($finding['entry'] ?? null) ? $finding['entry'] : 0;
            $executable = is_string($finding['executable'] ?? null) ? $finding['executable'] : '';
            $lines[] = '  - ' . match ($finding['code'] ?? null) {
                ContractValidationGuidance::DECLARED_CHECK_MISSING => $catalog->text('The Contract omits the project check: ') . $command,
                ContractValidationGuidance::PREPARATION_MISSING => sprintf($catalog->text('Validation #%d uses %s from a Git-ignored path with no preparation command before it: %s'), $entry, $executable, $command),
                ContractValidationGuidance::NOT_RUNNABLE => sprintf($catalog->text('Validation #%d does not start with a runnable command (%s): %s'), $entry, $executable, $command),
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
    private function baseCommitLine(?string $base, ?string $head, MessageCatalog $catalog): string
    {
        $label = $catalog->text('Base commit: ');
        if ($base === null) {
            return $label . $catalog->text('none recorded');
        }
        if ($head === null || $head === $base) {
            return $label . $base;
        }

        return $label . sprintf(
            $catalog->text('%s (HEAD is %s; exported validation starts from the base commit)'),
            $base,
            $head,
        );
    }

    /** @param list<string> $lines */
    private function appendText(array &$lines, string $label, string $value): void
    {
        $lines[] = $label . ':';
        foreach (preg_split('/(*BSR_ANYCRLF)\R/', $value) ?: [$value] as $line) {
            $lines[] = '  ' . $line;
        }
    }

    /** @param list<string> $lines
     *  @param list<string> $items
     */
    private function appendList(array &$lines, string $label, array $items, MessageCatalog $catalog): void
    {
        $lines[] = $label . ':';
        if ($items === []) {
            $lines[] = '  ' . $catalog->text('(none specified)');

            return;
        }
        foreach ($items as $item) {
            $lines[] = '  - ' . $item;
        }
    }

    /**
     * What differs from the earlier revision, last on the card. An added validation command, non-goal or acceptance
     * criterion is cut to one row, because the card states it whole above as part of the current Contract; a removed
     * entry and the previous goal are no part of it and stay whole, and so does an added scope path (#1868).
     *
     * @param list<string> $lines
     */
    private function appendRevisionDelta(
        array &$lines,
        WorkflowContractApprovalPresentation $decision,
        MessageCatalog $catalog,
    ): void {
        $delta = $decision->revisionDelta();
        if ($delta === null) {
            return;
        }

        $lines[] = sprintf($catalog->text('Changes since revision %d (new revision %d):'), $delta['from_revision'], $delta['to_revision']);
        if ($delta['previous_approved_by'] !== null) {
            $lines[] = '  ' . $catalog->text('Previous revision approved by: ') . $delta['previous_approved_by']
                . (isset($delta['previous_approval_policy']) ? $catalog->text(' (delegated approval, not a human approval)') : '');
        }
        if ($delta['previous_approved_at'] !== null) {
            $lines[] = '  ' . $catalog->text('Previous approval at: ') . $delta['previous_approved_at'];
        }
        if ($delta['previous_goal'] !== null) {
            $lines[] = '  ' . $catalog->text('Previous goal: ') . $delta['previous_goal'];
        }
        if ($delta['base_commit_change'] !== null) {
            $none = $catalog->text('none');
            $lines[] = '  ' . $catalog->text('Base commit: ')
                . ($delta['base_commit_change']['from'] ?? $none) . ' -> ' . ($delta['base_commit_change']['to'] ?? $none);
        }

        foreach ($delta['lists'] as $label => $changes) {
            $lines[] = '  ' . $this->revisionLabel($label, $catalog) . ':';
            foreach ($changes['added'] as $item) {
                $lines[] = in_array($label, WorkflowDecisionCardFactory::RESTATED_LISTS, true)
                    ? WorkflowTextRows::oneRow('    + ' . WorkflowTextRows::clean($item), '+ ')
                    : '    + ' . $item;
            }
            foreach ($changes['removed'] as $item) {
                $lines[] = '    - ' . $item;
            }
        }

        if ($delta['empty']) {
            $lines[] = '  ' . $catalog->text('Goal, base commit, scope, validation, checks before each review, non-goals, acceptance criteria and their proof, behavior anchors, tags, surfaces, and operating prompts are unchanged.');
        }
    }

    private function revisionLabel(string $label, MessageCatalog $catalog): string
    {
        return $catalog->text($label);
    }
}
