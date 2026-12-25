<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\Init\InitReviewPolicySettings;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\ProjectLayout;

/**
 * The short form of a decision card: the lines a host relays unchanged before it asks a human.
 *
 * Nothing an answer authorizes is left out. Only identifiers (digests, commits, record paths), default policy,
 * exact repeats and what every Contract approval states alike (that it blocks all work, the standing Unknown entries,
 * each choice's effect but that of "Approve and continue autonomously", which names the committed approval policy)
 * stay in the card alone; WorkflowDecisionBriefCoverageTest classifies every card field. Three values
 * are cut, each marked where it stops: the goal of a decision that is not a Contract approval, the message a
 * stage wrote, unless that message is the clarification the human is asked to answer, and, in the approval of a
 * revision after the first, a difference whose full text stands in the Contract above it (changes()). Presentation
 * only: the brief records nothing and grants nothing.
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
     *     blocks: list<list<array{kind: string, label: string|null, values: list<string>, literal: bool}>>,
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
            // Exactly what markdown() writes: bold labels, lists, code spans, the proof table and its escapes.
            'render' => ['format' => 'gfm', 'allowed' => ['strong', 'list', 'code_span', 'table', 'backslash_escape', 'entity_reference']],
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
     * The brief as sections of entries, each section a group a human reads together; `lines`, `markdown` and
     * `blocks` are all rendered from the same entries, so they state the same facts in the same order.
     *
     * @param array<string, mixed> $subject
     * @return array{lines: list<string>, markdown: string, blocks: list<list<array{kind: string, label: string|null, values: list<string>, literal: bool}>>}
     */
    private function lines(WorkflowDecisionCard $card, array $subject): array
    {
        $approval = $card->type === 'contract_approval';
        // The decision; what may change; what it is checked against; where it stands; how to answer.
        $sections = [[], [], [], [], []];
        $this->entry($sections[0], $this->t('Decision: '), [$card->question ?? $card->title]);
        if ($approval) {
            // Why a revision after the first is asked; what differs from the earlier one follows the Contract (#1868).
            $this->whyNow($sections[0], $card);
        }
        if ($card->goal !== null) {
            $goal = $this->t('Goal') . ': ' . self::clean($card->goal);
            // The approval decides the goal and shows it whole; a later decision only recalls it.
            $rows = $approval ? $this->rows($goal) : WorkflowTextRows::wrap($goal, true, self::GOAL_ROWS, static fn (): string => ' …');
            $this->add($sections[0], 'field', $this->t('Goal'), [substr(self::joined($rows), strlen($this->t('Goal') . ': '))], false, $rows);
        }
        if (!$approval) {
            $this->whyNow($sections[0], $card);
            $this->stageMessage($sections[0], $subject);
        }

        $noneStated = [$this->t('none stated')];
        $this->entry($sections[1], $this->t('May change'), $card->mayChange, true);
        if ($approval) {
            $focused = $card->subject['focused_test_paths'] ?? null;
            $this->entry($sections[1], $this->t('May join later without a new approval'), self::strings(is_array($focused) ? $focused['patterns'] ?? null : null), true);
        }
        $this->entry($sections[1], $this->t('Out of scope'), $approval && $card->outOfScope === [] ? $noneStated : $card->outOfScope);
        if ($approval) {
            $this->entry($sections[2], $this->t('Behavior anchors'), $card->proposedOutcomes['behavior_anchors'] ?? []);
            $criteria = $card->proposedOutcomes['acceptance_criteria'] ?? [];
            $this->entry($sections[2], $this->t('Acceptance criteria'), $criteria === [] ? $noneStated : $criteria);
            $this->entry($sections[2], $this->t('Validation'), $card->proof['validation']['planned'], true);
            foreach (self::strings($card->proof['validation']['planned']) as $index => $command) {
                // Shown as stored, with a visible \n: the shell gets the whole entry as one multi-line script.
                $breaks = substr_count(str_replace(["\r\n", "\r"], "\n", trim($command)), "\n");
                if ($breaks > 0) {
                    [$warning, $message] = explode(': ', sprintf($this->t('Warning: validation #%d spans %d lines; the shell runs them as one multi-line script.'), $index + 1, $breaks + 1), 2);
                    $this->labelled($sections[2], $warning . ': ', $message);
                }
            }
            $this->operatingPrompts($sections[2], $subject);
            $this->attribution($sections[2], $card);
            $this->policy($sections[2], $card->subject);
        }
        $changes = [];
        if ($approval) {
            $this->changes($changes, $card);
        }

        $validation = $card->proof['validation'];
        $review = $card->proof['review'];
        // "not_run" on both is the state of every decision before a Run exists; any other state is evidence.
        if ($validation['state'] !== WorkflowDecisionCardFactory::NOT_RUN || $review['state'] !== WorkflowDecisionCardFactory::NOT_RUN) {
            $state = static fn (string $state, ?string $detail): string => self::clean($state . ($detail === null ? '' : ' (' . $detail . ')'));
            $values = [$state($validation['state'], $validation['detail']), $state($review['state'], $review['detail'])];
            $this->add($sections[3], 'proof', rtrim($this->t('Proof:'), ': '), $values, false, $this->rows(sprintf($this->t('Proof: validation %s · review %s'), ...$values)));
        }
        // A Contract approval always blocks all work on the task until a revision is approved: only the full card
        // repeats that, as it repeats the factory's standing Unknown entries.
        if ($card->blocked !== null && !$approval) {
            $this->entry($sections[3], $this->t('Blocked: '), [$card->blocked]);
        }
        // The factory marks what every Contract approval states and the translation notice (translate_to).
        $this->entry($sections[3], $this->t('Unknown:'), array_values(array_diff($card->unknown, $card->standingUnknown)));
        $this->text($sections[3], $card->authorizes);

        $taskId = $card->subject['task_id'] ?? null;
        $details = 'agent-loop enter ' . (is_string($taskId) ? self::clean($taskId) : '<task-id>') . ' --details';
        if ($approval) {
            // Every approval offers its choices with the same effects; the full card states each effect.
            $this->entry($sections[4], $this->t('Choices:'), [implode(' · ', array_column($card->choices, 'label'))]);
            foreach ($card->choices as $choice) {
                // The one effect that is not the same on every approval: it names the committed approval policy,
                // which decides whether later Contracts still come to a human.
                if ($choice['id'] === 'approve_and_continue') {
                    $this->entry($sections[4], $choice['label'], [$choice['effect']]);
                }
            }
            $this->entry($sections[4], $this->t('Full card: '), [$details], true);
        } else {
            $choices = array_map(static fn (array $choice): string => self::clean($choice['label'] . ': ' . $choice['effect']), $card->choices);
            $rows = [$this->t('Choices:')];
            foreach ($choices as $choice) {
                array_push($rows, ...$this->rows('  ' . $choice));
            }
            $this->add($sections[4], 'field', rtrim($this->t('Choices:'), ': '), $choices, false, $rows);
            // `enter --details` prints every field of the card as text and records nothing while the decision is pending.
            // The command stays whole, so a long task id moves it to a row of its own.
            $this->labelled($sections[4], $this->t('Next: a human answers. Full card: '), $details, true);
        }

        // The differences from the earlier revision are a group of their own, below the Contract they led to.
        array_splice($sections, 3, 0, [$changes]);
        $sections = array_values(array_filter($sections, static fn (array $section): bool => $section !== []));
        $lines = [];
        $markdown = [];
        $blocks = [];
        foreach ($sections as $index => $section) {
            if ($index > 0) {
                $lines[] = '';
            }
            $block = [];
            foreach ($section as $entry) {
                array_push($lines, ...$entry['rows']);
                $markdown[] = $this->markdown($entry);
                unset($entry['rows']);
                $block[] = $entry;
            }
            $blocks[] = $block;
        }

        return ['lines' => $lines, 'markdown' => implode("\n\n", $markdown), 'blocks' => $blocks];
    }

    /**
     * One entry as GFM: a bold label, one value after it or several as a list, literal values (paths, globs,
     * commands) as code spans, and the proof as the two-column table.
     *
     * @param array{kind: string, label: string|null, values: list<string>, literal: bool, rows: list<string>} $entry
     */
    private function markdown(array $entry): string
    {
        $value = static fn (string $text): string => $entry['literal'] ? self::code($text) : self::escape($text);
        if ($entry['kind'] === 'proof') {
            return '| ' . $this->t('Validation') . " | Review |\n| --- | --- |\n| " . self::cell($entry['values'][0]) . ' | ' . self::cell($entry['values'][1]) . ' |';
        }
        if ($entry['label'] === null) {
            return $value($entry['values'][0]);
        }
        $label = self::escape($entry['label']);
        if (count($entry['values']) === 1) {
            return '**' . $label . ':** ' . $value($entry['values'][0]);
        }

        return sprintf('**%s (%d):**', $label, count($entry['values'])) . "\n" . implode("\n", array_map(static fn (string $text): string => '- ' . $value($text), $entry['values']));
    }

    /**
     * Owner and planner text as GFM text: a `quoted` span stays a code span; elsewhere each character that could
     * start a link, an image, HTML, an entity, emphasis, code or a table cell is escaped, and so is a mark that
     * would start a heading, a list or a quote.
     */
    private static function escape(string $text): string
    {
        // GFM pairs backtick runs of equal length: only a single backtick on each side, next to no other backtick,
        // is a code span for certain. Every other backtick is escaped with the text around it.
        $parts = preg_split('/((?<!`)`[^`]+`(?!`))/', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        $escaped = '';
        foreach ($parts as $part) {
            $escaped .= preg_match('/^`[^`]+`$/', $part) === 1
                ? $part
                // An autolink needs `://`, a `www.` or an `@`: escaping those leaves a URL or an address as text.
                : (preg_replace(['/[\\\\`*_\[\]<>&|~!#]|:(?=\/\/)|@/', '/(www)\./i'], ['\\\\$0', '$1\\\\.'], $part) ?? $part);
        }

        // GFM escapes only punctuation: a list number keeps its digits and escapes its delimiter.
        return preg_replace(['/^([+=-])/', '/^(\d+)([.)])/'], ['\\\\$1', '$1\\\\$2'], $escaped) ?? $escaped;
    }

    /** A path, glob or command as a code span that no backtick inside it can close. */
    private static function code(string $text): string
    {
        preg_match_all('/`+/', $text, $runs);
        $fence = str_repeat('`', max([0, ...array_map(strlen(...), $runs[0])]) + 1);
        $pad = str_starts_with($text, '`') || str_ends_with($text, '`') ? ' ' : '';

        return $fence . $pad . $text . $pad . $fence;
    }

    private static function cell(string $value): string
    {
        // Encode punctuation before GFM can interpret pipes, links, HTML or inline formatting.
        $text = self::clean($value);

        return preg_replace_callback('/[[:punct:]]/', static fn (array $match): string => '&#' . ord($match[0]) . ';', $text) ?? $text;
    }

    /**
     * Wrapped rows as one line again, for the entry the rows render.
     *
     * @param list<string> $rows
     */
    private static function joined(array $rows): string
    {
        return trim((string) preg_replace('/\s+/', ' ', str_replace(WorkflowTextRows::NO_BREAK, ' ', implode(' ', $rows))));
    }

    /**
     * @param list<array{kind: string, label: string|null, values: list<string>, literal: bool, rows: list<string>}> $section
     * @param list<string> $values
     * @param list<string> $rows
     */
    private function add(array &$section, string $kind, ?string $label, array $values, bool $literal, array $rows): void
    {
        $section[] = [
            'kind' => $kind,
            'label' => $label,
            'values' => array_map(static fn (string $value): string => str_replace(WorkflowTextRows::NO_BREAK, ' ', $value), $values),
            'literal' => $literal,
            'rows' => $rows,
        ];
    }

    /**
     * The operating prompts the revision selects, with their arguments, and their manifest: the approval decides
     * them as much as the scope. Nothing prints when the revision selects none.
     *
     * @param list<array{kind: string, label: string|null, values: list<string>, literal: bool, rows: list<string>}> $section
     * @param array<string, mixed> $subject
     */
    private function operatingPrompts(array &$section, array $subject): void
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
        $this->entry($section, $this->t('Operating prompts'), $prompts, true);
        if (is_string($subject['operating_prompt_manifest'] ?? null)) {
            $this->entry($section, $this->t('Operating prompt manifest'), [$subject['operating_prompt_manifest']], true);
        }
    }

    /**
     * The Contract's self-asserted attribution text and, when it may conflict with criteria a human approved
     * before, the owner's note to clarify first: both bear on whether to approve, so they are not left to the
     * full card.
     *
     * @param list<array{kind: string, label: string|null, values: list<string>, literal: bool, rows: list<string>}> $section
     */
    private function attribution(array &$section, WorkflowDecisionCard $card): void
    {
        $attributions = [];
        foreach (is_array($card->subject['owner_attributions'] ?? null) ? $card->subject['owner_attributions'] : [] as $attribution) {
            if (is_array($attribution) && is_string($attribution['value'] ?? null)) {
                $revision = is_int($attribution['revision'] ?? null) ? $attribution['revision'] : '?';
                $source = is_string($attribution['source'] ?? null) ? self::clean($attribution['source']) : $this->t('unknown source');
                $attributions[] = sprintf($this->t('revision %s %s: %s'), $revision, $source, $attribution['value']);
            }
        }
        $this->entry($section, $this->t('Contract attribution text (self-asserted, not authenticated)'), $attributions);
        $review = $card->proposedOutcomes['owner_note_review'] ?? null;
        if ($review !== null) {
            $this->entry($section, $this->t('Clarify before approval: '), [$review['guidance']]);
        }
    }

    /**
     * Why the decision is pending, then what the owner lists for it. A first revision has no earlier one to
     * compare with, so its summary carries nothing. A Contract approval lists nothing here: what differs from the
     * earlier revision follows the Contract (changes()).
     *
     * @param list<array{kind: string, label: string|null, values: list<string>, literal: bool, rows: list<string>}> $section
     */
    private function whyNow(array &$section, WorkflowDecisionCard $card): void
    {
        if ($card->whyNow['kind'] !== 'first_revision') {
            $this->entry($section, $this->t('Why now: '), [$card->whyNow['summary']]);
        }
        if ($card->type === 'contract_approval') {
            return;
        }
        if ($card->type === 'contract_interview') {
            // Each entry carries its own label: why it is asked, the evidence, the other open questions.
            foreach ($card->whyNow['changes'] as $entry) {
                $this->text($section, $entry);
            }

            return;
        }
        $label = match ($card->type) {
            'learning_disposition' => $this->t('Review observations'),
            'execution_attention' => $this->t('Check output'),
            'contract_supersession' => $this->t('Needed'),
            default => $this->t('Blockers'),
        };
        // A deterministic stage's own check lines name commands: kept whole.
        $this->entry($section, $label, $card->whyNow['changes'], $card->type === 'execution_attention');
    }

    /**
     * What differs from the revision a Contract approval compares with, as one entry whose label names that revision
     * (#1868): the human reads the complete current Contract first and needs no earlier revision to follow it. A
     * difference the card marks as restated (an added non-goal, criterion or validation command) stands whole in the
     * Contract above and is cut to one row; a removed entry and the replaced goal stand nowhere else and stay whole,
     * and so does an added scope path. A first revision has no differences and prints nothing.
     *
     * @param list<array{kind: string, label: string|null, values: list<string>, literal: bool, rows: list<string>}> $section
     */
    private function changes(array &$section, WorkflowDecisionCard $card): void
    {
        $changes = array_map(self::clean(...), $card->whyNow['changes']);
        if ($changes === []) {
            return;
        }
        $previous = $card->whyNow['previous_revision'] ?? null;
        $label = $previous === null ? $this->t('Changes') : sprintf($this->t('Changes since revision %d'), $previous);
        $prefix = count($changes) > 1 ? '  ' : $label . ': ';
        $rows = count($changes) > 1 ? [sprintf('%s (%d):', $label, count($changes))] : [];
        $values = [];
        foreach ($changes as $index => $change) {
            $restated = in_array($index, $card->whyNow['restated'] ?? [], true);
            $changeRows = $restated ? [WorkflowTextRows::oneRow($prefix . $change, WorkflowDecisionCardFactory::ADDED)] : $this->rows($prefix . $change);
            $values[] = $restated ? substr(self::joined($changeRows), strlen(ltrim($prefix))) : $change;
            array_push($rows, ...$changeRows);
        }
        $this->add($section, 'field', $label, $values, false, $rows);
    }

    /**
     * The message of an agent stage, quoted and cut: model-written text that agent-loop did not check. A
     * clarification is the question the human answers, so it is quoted whole. The findings of a review round are
     * quoted one by one. A deterministic stage's message is not quoted; its failing checks are the card's own lines.
     *
     * @param list<array{kind: string, label: string|null, values: list<string>, literal: bool, rows: list<string>}> $section
     * @param array<string, mixed> $subject
     */
    private function stageMessage(array &$section, array $subject): void
    {
        $stored = is_string($subject['message'] ?? null) ? $subject['message'] : '';
        $message = self::clean($stored);
        if ($message === '' || ($subject['message_source'] ?? null) !== 'untrusted_stage_output') {
            return;
        }
        $label = $this->t('Stage message (written by the stage, not checked by agent-loop)');
        // The closing quote is no character of the message.
        $more = fn (int $hidden): string => '" ' . sprintf($this->t('… (+%d characters)'), $hidden - 1);
        $limit = ($subject['attention_kind'] ?? null) === 'clarification_required' ? null : self::STAGE_MESSAGE_ROWS;
        // After a review round with several findings the budget decision is about each of them (#1868): the opening
        // sentence and every finding start on a row of their own and are cut separately, so a long finding hides none.
        $findings = ($subject['attention_kind'] ?? null) === 'review_changes_required' ? ExecutionStateStore::roundFindings($stored) : [];
        $parts = $findings === [] ? [$message] : array_map(self::clean(...), [explode("\n", $stored, 2)[0], ...$findings]);
        $values = [];
        $rows = [];
        foreach ($parts as $part) {
            // No span of model-written text is kept whole: a word wider than a row is split, so the cut holds.
            $partRows = WorkflowTextRows::wrap('  "' . $part . '"', true, $limit, $more);
            $values[] = self::joined($partRows);
            $rows = [...$rows, ...$partRows];
        }
        $this->add($section, 'field', $label, $values, false, [$label . ':', ...$rows]);
    }

    /**
     * A Contract approval's typed warnings and every policy that is not the default. Approving the Contract
     * approves these, so each prints; a project on the defaults prints nothing here.
     *
     * @param list<array{kind: string, label: string|null, values: list<string>, literal: bool, rows: list<string>}> $section
     * @param array<string, mixed> $subject the card subject
     */
    private function policy(array &$section, array $subject): void
    {
        $part = static fn (string $key): array => is_array($subject[$key] ?? null) ? $subject[$key] : [];
        $warnings = self::strings($part('focused_test_paths')['warnings'] ?? null);

        $this->entry($section, $this->t('Runs before each review'), self::strings($part('validation_policy')['pre_review'] ?? null), true);
        if (is_string($subject['validation_policy_source'] ?? null)) {
            // The card keeps the owner's English label; only its display is translated, as in the full card.
            $this->entry($section, $this->t('Validation policy: '), [$this->catalog->text($subject['validation_policy_source'])]);
        }
        $this->entry($section, $this->t('Surfaces: '), [implode(', ', self::strings($subject['surfaces'] ?? null))]);
        if (is_string($subject['delegated_approval_reason'] ?? null)) {
            // The project delegates first approvals, so the human sees why this one is still theirs.
            $this->text($section, sprintf($this->t('Delegated approval does not apply here (%s): a named human approves.'), self::clean($subject['delegated_approval_reason'])));
        }
        if (($subject['project_config_changed'] ?? false) === true) {
            $this->text($section, sprintf($this->t('%s changed after the previous revision was approved. It decides who approves a Contract. Your approval accepts the file as it is now.'), ProjectLayout::CONFIG_RELATIVE));
        }

        $review = $part('review_budget');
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
            $this->entry($section, $this->t('Review policy committed at the Contract base commit'), $policy);
        }

        $workspace = $part('workspace');
        if (is_string($workspace['location'] ?? null)) {
            $this->labelled($section, $this->catalog->text("Workspace: the Run's own worktree: "), self::clean($workspace['location']), true);
            $prepare = self::strings($workspace['prepare'] ?? null);
            $this->entry($section, $this->t('enter runs there once:'), $prepare === [] ? [ltrim($this->t(' nothing'))] : $prepare, true);
        }
        if (is_string($subject['workspace_error'] ?? null)) {
            $warnings[] = $this->t('Workspace: ') . $subject['workspace_error'];
        }

        // Which CI jobs and steps stand for each acceptance command: the full card's own lines.
        foreach (WorkflowHumanDecisionTextRenderer::remoteAcceptanceLines(array_intersect_key($subject, ['remote_acceptance' => true]), $this->catalog) as $line) {
            // The indented rows name commands, jobs and steps: kept whole.
            $this->text($section, $line, str_starts_with($line, ' '));
        }
        if (is_string($subject['remote_acceptance_error'] ?? null)) {
            $warnings[] = $this->t('Remote acceptance: ') . $subject['remote_acceptance_error'];
        }
        $this->entry($section, $this->t(ContractValidationGuidance::EXTERNAL_CI_LABEL), ContractValidationGuidance::externalCiEntries($subject), true);

        $base = $subject['base_commit'] ?? null;
        $head = $subject['head_commit'] ?? null;
        if (is_string($base) && is_string($head) && $base !== $head) {
            $this->entry($section, $this->t('Base commit: '), [sprintf($this->t('%s (HEAD is %s; exported validation starts from the base commit)'), substr($base, 0, 12), substr($head, 0, 12))]);
        }

        if (is_array($subject['developer_interview'] ?? null)) {
            $interview = $subject['developer_interview'];
            if (is_string($interview['unreadable'] ?? null)) {
                $warnings[] = sprintf($this->t('The developer interview record could not be read: %s'), $interview['unreadable']);
            } else {
                $questions = array_filter(is_array($interview['questions'] ?? null) ? $interview['questions'] : [], is_array(...));
                $status = array_count_values(self::strings(array_column($questions, 'status')));
                $waiver = $interview['round_waiver'] ?? null;
                $this->text($section, sprintf($this->t('Developer interview: %d answered, %d waived, %d open'), $status['answered'] ?? 0, $status['waived'] ?? 0, $status['open'] ?? 0)
                    . (is_array($waiver) ? '; ' . ltrim(sprintf($this->t('  round waived by %s: %s'), self::field($waiver, 'by'), self::field($waiver, 'reason'))) : ''));
                // What a human answered binds only where the Contract states it, and nothing checks that it does
                // (the card says so under Unknown): each such answer prints, so the human can compare.
                foreach ($questions as $question) {
                    $answer = $question['answer'] ?? null;
                    if (is_array($answer) && ($question['asked_by_role'] ?? null) !== ContractInterviewQuestion::ROLE_DEVELOPER) {
                        $this->text($section, '  ' . self::field($question, 'id') . ': ' . self::field($question, 'question'));
                        $this->text($section, sprintf($this->t('    answer by %s: %s'), self::field($answer, 'by'), self::field($answer, 'text')));
                    }
                }
            }
        }

        $warnings = array_map(self::clean(...), $warnings);
        $findings = $part('validation_guidance')['findings'] ?? null;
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
        array_push($warnings, ...array_map(self::clean(...), self::strings($part('validation_guidance')['warnings'] ?? null)));
        foreach ($warnings as $warning) {
            $this->add($section, 'field', rtrim($this->t('Warning: '), ': '), [ltrim($warning)], false, $this->rows($this->t('Warning: ') . ltrim($warning)));
        }
    }

    /**
     * `Label: value` for one entry; `Label (N):` and one indented entry per line for more; nothing for none.
     *
     * @param list<array{kind: string, label: string|null, values: list<string>, literal: bool, rows: list<string>}> $section
     * @param array<array-key, mixed> $entries
     * @param bool $whole the entries are paths, globs or commands: shown as stored and never wrapped, because a
     *        line break in a command starts another command and two spaces in a path name another file
     */
    private function entry(array &$section, string $label, array $entries, bool $whole = false): void
    {
        $label = rtrim($label, ': ');
        $entries = array_values(array_filter(array_map($whole ? self::stored(...) : self::clean(...), self::strings($entries)), static fn (string $entry): bool => trim($entry) !== ''));
        if ($entries === []) {
            return;
        }
        $rows = count($entries) > 1 ? [sprintf('%s (%d):', $label, count($entries))] : [];
        foreach ($entries as $entry) {
            $line = count($entries) > 1 ? '  ' . $entry : $label . ': ' . $entry;
            array_push($rows, ...($whole ? [$line] : $this->rows($line)));
        }
        $this->add($section, 'field', $label, $entries, $whole, $rows);
    }

    /**
     * One value after its label on the same rows, so the Markdown can show the label bold and a literal as code.
     *
     * @param list<array{kind: string, label: string|null, values: list<string>, literal: bool, rows: list<string>}> $section
     */
    private function labelled(array &$section, string $prefix, string $value, bool $literal = false): void
    {
        $value = $literal ? $value : self::clean($value);
        $this->add($section, 'field', rtrim($prefix, ': '), [$value], $literal, $this->rows($prefix . $value));
    }

    /** @param list<array{kind: string, label: string|null, values: list<string>, literal: bool, rows: list<string>}> $section */
    private function text(array &$section, string $line, bool $literal = false): void
    {
        // The indent of a nested line is layout, not part of its value.
        $text = ltrim($line, ' ');
        $value = $literal ? $text : self::clean($text);
        $this->add($section, 'text', null, [$value], $literal, $literal ? [$line] : $this->rows(substr($line, 0, strlen($line) - strlen($text)) . $value));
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
        return WorkflowTextRows::wrap(WorkflowTextRows::bound($line));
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
