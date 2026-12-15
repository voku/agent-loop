<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use voku\AgentLoop\Cli\CommandId;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\Init\InitReviewPolicySettings;
use voku\AgentLoop\Presentation\MessageCatalog;

/**
 * The short form of a decision card: the lines a host relays unchanged before it asks a human.
 *
 * Nothing an answer authorizes is left out. Only identifiers (digests, commits, record paths), default policy and
 * exact repeats stay in the card alone; WorkflowDecisionBriefCoverageTest classifies every card field. Two values
 * are cut, each marked where it stops: the goal of a decision that is not a Contract approval, and the message a
 * stage wrote, unless that message is the clarification the human is asked to answer. Presentation only: the brief
 * records nothing and grants nothing.
 */
final readonly class WorkflowDecisionBrief
{
    /** Rows are wrapped here, counted in terminal columns, so a host relays them without wrapping them again. */
    public const int WIDTH = WorkflowTextRows::WIDTH;

    private const int GOAL_ROWS = 2;
    private const int STAGE_MESSAGE_ROWS = 4;

    private function __construct(private MessageCatalog $catalog)
    {
    }

    /**
     * @param array<string, mixed> $subject the decision subject; only an Attention's stage message is read from it,
     *        because the card keeps model-written stage text out of its own fields
     * @return array{language: string, translate_to: string|null, width: int, lines: list<string>, markdown: string,
     *     render: array{format: string, allowed: list<string>}, choices: list<array{id: string, label: string, effect: string, command: string|null}>}
     */
    public static function forCard(WorkflowDecisionCard $card, array $subject): array
    {
        return [
            'language' => $card->language,
            // The card states the two languages differently exactly when no catalog serves the requested one.
            'translate_to' => $card->requestedLanguage === $card->language ? null : $card->requestedLanguage,
            'width' => self::WIDTH,
            ...(new self(MessageCatalog::forLanguage($card->language)))->lines($card, $subject),
            'render' => ['format' => 'gfm', 'allowed' => ['fenced_code', 'table']],
            'choices' => array_map(static fn (array $choice): array => [
                'id' => $choice['id'],
                'label' => $choice['label'],
                'effect' => $choice['effect'],
                'command' => $choice['command'],
            ], $card->choices),
        ];
    }

    /**
     * The brief of a decision whose card could not be built: the gate itself, in the source language.
     *
     * @return array{language: string, translate_to: null, width: int, lines: list<string>}
     */
    public static function withoutCard(string $taskId, string $action): array
    {
        return [
            'language' => MessageCatalog::SOURCE_LANGUAGE,
            'translate_to' => null,
            'width' => self::WIDTH,
            'lines' => [
                'Decision: ' . self::clean($taskId) . ': human decision required',
                'Next: ' . self::clean($action),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $subject
     * @return array{lines: list<string>, markdown: string}
     */
    private function lines(WorkflowDecisionCard $card, array $subject): array
    {
        $approval = $card->type === 'contract_approval';
        $lines = [];
        $this->text($lines, $this->t('Decision: ') . ($card->question ?? $card->title));
        if ($approval) {
            // What changed since the revision the human last saw comes before the Contract it led to.
            $this->whyNow($lines, $card);
        }
        if ($card->goal !== null) {
            $goal = $this->t('Goal') . ': ' . self::clean($card->goal);
            // The approval decides the goal and shows it whole; a later decision only recalls it.
            array_push($lines, ...($approval ? $this->rows($goal) : WorkflowTextRows::wrap($goal, true, self::GOAL_ROWS, static fn (): string => ' …')));
        }
        if (!$approval) {
            $this->whyNow($lines, $card);
            $this->stageMessage($lines, $subject);
        }

        $noneStated = [$this->t('none stated')];
        $this->entry($lines, $this->t('May change'), $card->mayChange, true);
        if ($approval) {
            $focused = $card->subject['focused_test_paths'] ?? null;
            $this->entry($lines, $this->t('May join later without a new approval'), self::strings(is_array($focused) ? $focused['patterns'] ?? null : null), true);
        }
        $this->entry($lines, $this->t('Out of scope'), $approval && $card->outOfScope === [] ? $noneStated : $card->outOfScope);
        if ($approval) {
            $this->entry($lines, $this->t('Behavior anchors'), $card->proposedOutcomes['behavior_anchors'] ?? []);
            $criteria = $card->proposedOutcomes['acceptance_criteria'] ?? [];
            $this->entry($lines, $this->t('Acceptance criteria'), $criteria === [] ? $noneStated : $criteria);
            $this->entry($lines, $this->t('Validation'), $card->proof['validation']['planned'], true);
            foreach (self::strings($card->proof['validation']['planned']) as $index => $command) {
                // Shown as stored, with a visible \n: the shell gets the whole entry as one multi-line script.
                $breaks = substr_count(str_replace(["\r\n", "\r"], "\n", trim($command)), "\n");
                if ($breaks > 0) {
                    $this->text($lines, sprintf($this->t('Warning: validation #%d spans %d lines; the shell runs them as one multi-line script.'), $index + 1, $breaks + 1));
                }
            }
            $this->operatingPrompts($lines, $subject);
            $this->attribution($lines, $card);
            $this->policy($lines, $card->subject);
        }

        $markdown = '';
        $resume = 0;
        $validation = $card->proof['validation'];
        $review = $card->proof['review'];
        // "not_run" on both is the state of every decision before a Run exists; any other state is evidence.
        if ($validation['state'] !== WorkflowDecisionCardFactory::NOT_RUN || $review['state'] !== WorkflowDecisionCardFactory::NOT_RUN) {
            $state = static fn (string $state, ?string $detail): string => $state . ($detail === null ? '' : ' (' . $detail . ')');
            $validationText = $state($validation['state'], $validation['detail']);
            $reviewText = $state($review['state'], $review['detail']);
            $markdown = self::fence($lines) . "\n\n"
                . '| ' . $this->t('Validation') . " | Review |\n| --- | --- |\n"
                . '| ' . self::cell($validationText) . ' | ' . self::cell($reviewText) . " |\n\n";
            $this->text($lines, sprintf($this->t('Proof: validation %s · review %s'), $validationText, $reviewText));
            $resume = count($lines);
        }
        if ($card->blocked !== null) {
            $this->text($lines, $this->t('Blocked: ') . $card->blocked);
        }
        // The factory marks what every Contract approval states and the translation notice (translate_to).
        $unknown = array_values(array_diff($card->unknown, $card->standingUnknown));
        if ($approval) {
            array_unshift($unknown, $this->t('agent-loop has no record of what triggered this plan, why the change is wanted, or the current behavior; the goal and the behavior anchors are what the Contract claims.'));
        }
        $this->entry($lines, $this->t('Unknown:'), $unknown);
        $this->text($lines, $card->authorizes);
        $lines[] = $this->t('Choices:');
        foreach ($card->choices as $choice) {
            $this->text($lines, '  ' . $choice['label'] . ': ' . $choice['effect']);
        }
        $taskId = $card->subject['task_id'] ?? null;
        // `enter --details` prints every field of the card as text and records nothing while the decision is pending.
        // The command stays whole, so a long task id moves it to a row of its own.
        array_push($lines, ...$this->rows($this->t('Next: a human answers. Full card: ') . 'agent-loop enter ' . (is_string($taskId) ? self::clean($taskId) : '<task-id>') . ' --details'));

        return ['lines' => $lines, 'markdown' => $markdown . self::fence(array_slice($lines, $resume))];
    }

    /** @param list<string> $lines */
    private static function fence(array $lines): string
    {
        // Stage messages and paths can themselves contain closing fences.
        $text = implode("\n", $lines);
        preg_match_all('/~{3,}/', $text, $runs);
        $width = 3;
        foreach ($runs[0] as $run) {
            $width = max($width, strlen($run) + 1);
        }
        $fence = str_repeat('~', $width);

        return $fence . "\n" . $text . "\n" . $fence;
    }

    private static function cell(string $value): string
    {
        // Encode punctuation before GFM can interpret pipes, links, HTML or inline formatting.
        $text = self::clean($value);

        return preg_replace_callback('/[[:punct:]]/', static fn (array $match): string => '&#' . ord($match[0]) . ';', $text) ?? $text;
    }

    /**
     * The operating prompts the revision selects, with their arguments, and their manifest: the approval decides
     * them as much as the scope. Nothing prints when the revision selects none.
     *
     * @param list<string> $lines
     * @param array<string, mixed> $subject
     */
    private function operatingPrompts(array &$lines, array $subject): void
    {
        $prompts = [];
        foreach (is_array($subject['operating_prompts'] ?? null) ? $subject['operating_prompts'] : [] as $prompt) {
            if (is_array($prompt) && is_string($prompt['id'] ?? null)) {
                $arguments = is_array($prompt['arguments'] ?? null) ? $prompt['arguments'] : [];
                ksort($arguments, SORT_STRING);
                $prompts[] = $prompt['id'] . ($arguments === [] ? '' : ' ' . json_encode($arguments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            }
        }
        if ($prompts === []) {
            return;
        }
        $this->entry($lines, $this->t('Operating prompts'), $prompts, true);
        if (is_string($subject['operating_prompt_manifest'] ?? null)) {
            $this->entry($lines, $this->t('Operating prompt manifest'), [$subject['operating_prompt_manifest']], true);
        }
    }

    /**
     * The Contract's self-asserted attribution text and, when it may conflict with criteria a human approved
     * before, the owner's note to clarify first: both bear on whether to approve, so they are not left to the
     * full card.
     *
     * @param list<string> $lines
     */
    private function attribution(array &$lines, WorkflowDecisionCard $card): void
    {
        $attributions = [];
        foreach (is_array($card->subject['owner_attributions'] ?? null) ? $card->subject['owner_attributions'] : [] as $attribution) {
            if (is_array($attribution) && is_string($attribution['value'] ?? null)) {
                $revision = is_int($attribution['revision'] ?? null) ? $attribution['revision'] : '?';
                $source = is_string($attribution['source'] ?? null) ? self::clean($attribution['source']) : $this->t('unknown source');
                $attributions[] = sprintf($this->t('revision %s %s: %s'), $revision, $source, $attribution['value']);
            }
        }
        $this->entry($lines, $this->t('Contract attribution text (self-asserted, not authenticated)'), $attributions);
        $review = $card->proposedOutcomes['owner_note_review'] ?? null;
        if ($review !== null) {
            $this->text($lines, $this->t('Clarify before approval: ') . $review['guidance']);
        }
    }

    /**
     * Why the decision is pending, then what the owner lists for it. A first revision has no earlier one to
     * compare with, so its summary carries nothing.
     *
     * @param list<string> $lines
     */
    private function whyNow(array &$lines, WorkflowDecisionCard $card): void
    {
        if ($card->whyNow['kind'] !== 'first_revision') {
            $this->text($lines, $this->t('Why now: ') . $card->whyNow['summary']);
        }
        if ($card->type === 'contract_interview') {
            // Each entry carries its own label: why it is asked, the evidence, the other open questions.
            foreach ($card->whyNow['changes'] as $entry) {
                $this->text($lines, $entry);
            }

            return;
        }
        $label = match ($card->type) {
            'contract_approval' => $this->t('Changes in this revision'),
            'learning_disposition' => $this->t('Review observations'),
            'execution_attention' => $this->t('Check output'),
            'contract_supersession' => $this->t('Needed'),
            default => $this->t('Blockers'),
        };
        // A deterministic stage's own check lines name commands: kept whole.
        $this->entry($lines, $label, $card->whyNow['changes'], $card->type === 'execution_attention');
    }

    /**
     * The message of an agent stage, quoted and cut: model-written text that agent-loop did not check. A
     * clarification is the question the human answers, so it is quoted whole. A deterministic stage's message is
     * not quoted; its failing checks are the card's own lines.
     *
     * @param list<string> $lines
     * @param array<string, mixed> $subject
     */
    private function stageMessage(array &$lines, array $subject): void
    {
        $message = is_string($subject['message'] ?? null) ? self::clean($subject['message']) : '';
        if ($message === '' || ($subject['message_source'] ?? null) !== 'untrusted_stage_output') {
            return;
        }
        $lines[] = $this->t('Stage message (written by the stage, not checked by agent-loop)') . ':';
        // The closing quote is no character of the message.
        $more = fn (int $hidden): string => '" ' . sprintf($this->t('… (+%d characters)'), $hidden - 1);
        $limit = ($subject['attention_kind'] ?? null) === 'clarification_required' ? null : self::STAGE_MESSAGE_ROWS;
        // No span of model-written text is kept whole: a word wider than a row is split, so the cut holds.
        array_push($lines, ...WorkflowTextRows::wrap('  "' . $message . '"', true, $limit, $more));
    }

    /**
     * A Contract approval's typed warnings and every policy that is not the default. Approving the Contract
     * approves these, so each prints; a project on the defaults prints nothing here.
     *
     * @param list<string> $lines
     * @param array<string, mixed> $subject the card subject
     */
    private function policy(array &$lines, array $subject): void
    {
        $section = static fn (string $key): array => is_array($subject[$key] ?? null) ? $subject[$key] : [];
        $warnings = self::strings($section('focused_test_paths')['warnings'] ?? null);

        $this->entry($lines, $this->t('Runs before each review'), self::strings($section('validation_policy')['pre_review'] ?? null), true);
        if (is_string($subject['validation_policy_source'] ?? null)) {
            // The card keeps the owner's English label; only its display is translated, as in the full card.
            $this->text($lines, $this->t('Validation policy: ') . $this->catalog->text($subject['validation_policy_source']));
        }
        $this->entry($lines, $this->t('Surfaces: '), [implode(', ', self::strings($subject['surfaces'] ?? null))]);
        if (is_string($subject['delegated_approval_reason'] ?? null)) {
            // The project delegates first approvals, so the human sees why this one is still theirs.
            $this->text($lines, sprintf($this->t('Delegated approval does not apply here (%s): a named human approves.'), self::clean($subject['delegated_approval_reason'])));
        }

        $review = $section('review_budget');
        $committed = static fn (string $key): bool => ($review[$key] ?? null) === InitReviewPolicySettings::SOURCE_COMMITTED;
        if (is_string($review['error'] ?? null)) {
            $warnings[] = sprintf($this->t('Review policy: invalid; enter prepares no execution plan for surgical, standard or hardened, nor for manual unless only the budget or review.reviewers is invalid: %s'), $review['error']);
        } else {
            $policy = [];
            if ($committed('reviewers_source') && self::strings($review['reviewers'] ?? null) !== []) {
                $policy[] = sprintf($this->t('reviewers, in this order: %s'), implode(', ', self::strings($review['reviewers'])));
            }
            if ($committed('required_reviewers_source') && self::strings($review['required_reviewers'] ?? null) !== []) {
                $policy[] = sprintf($this->t('required reviewers: %s'), implode(', ', self::strings($review['required_reviewers'])));
            }
            if ($committed('source') && is_int($review['attention_every_changes_required'] ?? null)) {
                $policy[] = sprintf($this->t('human Attention after every %d changes_required results'), $review['attention_every_changes_required']);
            }
            $this->entry($lines, $this->t('Review policy committed at the Contract base commit'), $policy);
        }

        $workspace = $section('workspace');
        if (is_string($workspace['location'] ?? null)) {
            $this->text($lines, $this->catalog->text("Workspace: the Run's own worktree: ") . $workspace['location']);
            $prepare = self::strings($workspace['prepare'] ?? null);
            $this->entry($lines, $this->t('enter runs there once:'), $prepare === [] ? [ltrim($this->t(' nothing'))] : $prepare, true);
        }
        if (is_string($subject['workspace_error'] ?? null)) {
            $warnings[] = $this->t('Workspace: ') . $subject['workspace_error'];
        }

        // Which CI jobs and steps stand for each acceptance command: the full card's own lines.
        foreach (WorkflowHumanDecisionTextRenderer::remoteAcceptanceLines(array_intersect_key($subject, ['remote_acceptance' => true]), $this->catalog) as $line) {
            // The indented rows name commands, jobs and steps: kept whole.
            array_push($lines, ...(str_starts_with($line, ' ') ? [$line] : $this->rows($line)));
        }
        if (is_string($subject['remote_acceptance_error'] ?? null)) {
            $warnings[] = $this->t('Remote acceptance: ') . $subject['remote_acceptance_error'];
        }

        $base = $subject['base_commit'] ?? null;
        $head = $subject['head_commit'] ?? null;
        if (is_string($base) && is_string($head) && $base !== $head) {
            $this->text($lines, $this->t('Base commit: ') . sprintf($this->t('%s (HEAD is %s; exported validation starts from the base commit)'), substr($base, 0, 12), substr($head, 0, 12)));
        }

        if (is_array($subject['developer_interview'] ?? null)) {
            $interview = $subject['developer_interview'];
            if (is_string($interview['unreadable'] ?? null)) {
                $warnings[] = sprintf($this->t('The developer interview record could not be read: %s'), $interview['unreadable']);
            } else {
                $questions = array_filter(is_array($interview['questions'] ?? null) ? $interview['questions'] : [], is_array(...));
                $status = array_count_values(self::strings(array_column($questions, 'status')));
                $waiver = $interview['round_waiver'] ?? null;
                $this->text($lines, sprintf($this->t('Developer interview: %d answered, %d waived, %d open'), $status['answered'] ?? 0, $status['waived'] ?? 0, $status['open'] ?? 0)
                    . (is_array($waiver) ? '; ' . ltrim(sprintf($this->t('  round waived by %s: %s'), self::field($waiver, 'by'), self::field($waiver, 'reason'))) : ''));
                // What a human answered binds only where the Contract states it, and nothing checks that it does
                // (the card says so under Unknown): each such answer prints, so the human can compare.
                foreach ($questions as $question) {
                    $answer = $question['answer'] ?? null;
                    if (is_array($answer) && ($question['asked_by_role'] ?? null) !== ContractInterviewQuestion::ROLE_DEVELOPER) {
                        $this->text($lines, '  ' . self::field($question, 'id') . ': ' . self::field($question, 'question'));
                        $this->text($lines, sprintf($this->t('    answer by %s: %s'), self::field($answer, 'by'), self::field($answer, 'text')));
                    }
                }
            }
        }

        $warnings = array_map(self::clean(...), $warnings);
        $findings = $section('validation_guidance')['findings'] ?? null;
        foreach (array_filter(is_array($findings) ? $findings : [], is_array(...)) as $finding) {
            $entry = is_int($finding['entry'] ?? null) ? $finding['entry'] : 0;
            // The full card's own sentences for the planner's findings; each ends with the command, which stays whole.
            $warnings[] = self::clean(match ($finding['code'] ?? null) {
                ContractValidationGuidance::DECLARED_CHECK_MISSING => $this->t('The Contract omits the project check: '),
                ContractValidationGuidance::PREPARATION_MISSING => sprintf($this->t('Validation #%d uses %s from a Git-ignored path with no preparation command before it: %s'), $entry, self::field($finding, 'executable'), ''),
                ContractValidationGuidance::NOT_RUNNABLE => sprintf($this->t('Validation #%d does not start with a runnable command (%s): %s'), $entry, self::field($finding, 'executable'), ''),
                default => '',
            }) . ' ' . str_replace(' ', WorkflowTextRows::NO_BREAK, self::stored(self::field($finding, 'command')));
        }
        array_push($warnings, ...array_map(self::clean(...), self::strings($section('validation_guidance')['warnings'] ?? null)));
        foreach ($warnings as $warning) {
            array_push($lines, ...$this->rows($this->t('Warning: ') . ltrim($warning)));
        }
    }

    /**
     * `Label: value` for one entry; `Label (N):` and one indented entry per line for more; nothing for none.
     *
     * @param list<string> $lines
     * @param array<array-key, mixed> $entries
     * @param bool $whole the entries are paths, globs or commands: shown as stored and never wrapped, because a
     *        line break in a command starts another command and two spaces in a path name another file
     */
    private function entry(array &$lines, string $label, array $entries, bool $whole = false): void
    {
        $label = rtrim($label, ': ');
        $entries = array_values(array_filter(array_map($whole ? self::stored(...) : self::clean(...), self::strings($entries)), static fn (string $entry): bool => trim($entry) !== ''));
        if (count($entries) > 1) {
            $lines[] = sprintf('%s (%d):', $label, count($entries));
        }
        foreach ($entries as $entry) {
            $line = count($entries) > 1 ? '  ' . $entry : $label . ': ' . $entry;
            array_push($lines, ...($whole ? [$line] : $this->rows($line)));
        }
    }

    /** @param list<string> $lines */
    private function text(array &$lines, string $line): void
    {
        // The indent of a choice line is layout, not part of its value.
        $text = ltrim($line, ' ');
        array_push($lines, ...$this->rows(substr($line, 0, strlen($line) - strlen($text)) . self::clean($text)));
    }

    /**
     * One cleaned line as rows of at most WIDTH columns (WorkflowTextRows::wrap()). A `quoted` span and an
     * agent-loop command in running text are never broken. A row ends only at a space, so a word wider than a row
     * (a path, a glob, an argument such as <reason>, text written without spaces) takes a row of its own.
     *
     * @return list<string>
     */
    private function rows(string $line): array
    {
        // A command in running text is `quoted`, or starts at agent-loop and one of its commands and ends with the
        // clause it stands in. "agent-loop records ..." is prose.
        $commands = implode('|', array_map(static fn (CommandId $command): string => preg_quote($command->value, '/'), CommandId::cases()));

        return WorkflowTextRows::wrap(preg_replace_callback(
            '/`[^`]*`|\bagent-loop (?:' . $commands . ')(?![^ ,;:.)])(?: [^ ]*[^ ,;:.)])*(?: [^ ]+)?/u',
            static fn (array $match): string => str_replace(' ', WorkflowTextRows::NO_BREAK, $match[0]),
            $line,
        ) ?? $line);
    }

    /** Owner and planner text as one line: runs of whitespace become one space, control characters are escaped. */
    private static function clean(string $value): string
    {
        return WorkflowTextRows::clean($value);
    }

    /** A path, glob or command as it is stored: only control and format characters are escaped, visibly. */
    private static function stored(string $value): string
    {
        return InitConfigLoader::oneLine($value);
    }

    /** @return list<string> */
    private static function strings(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }

    /** @param array<array-key, mixed> $record */
    private static function field(array $record, string $key): string
    {
        return is_string($record[$key] ?? null) ? $record[$key] : '?';
    }

    private function t(string $english): string
    {
        return $this->catalog->text($english);
    }
}
