<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Closure;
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
 * stage wrote. Presentation only: the brief records nothing and grants nothing.
 */
final readonly class WorkflowDecisionBrief
{
    /** Rows are wrapped here, counted in characters, so a host relays them without wrapping them again. */
    public const int WIDTH = 92;

    private const int GOAL_ROWS = 2;
    private const int STAGE_MESSAGE_ROWS = 4;

    /** Stands for a space that must not end a row; no value holds it, because control characters are escaped first. */
    private const string NO_BREAK = "\x1F";

    private function __construct(private MessageCatalog $catalog)
    {
    }

    /**
     * @param array<string, mixed> $subject the decision subject; only an Attention's stage message is read from it,
     *        because the card keeps model-written stage text out of its own fields
     * @return array{language: string, translate_to: string|null, width: int, lines: list<string>}
     */
    public static function forCard(WorkflowDecisionCard $card, array $subject): array
    {
        return [
            'language' => $card->language,
            // The card states the two languages differently exactly when no catalog serves the requested one.
            'translate_to' => $card->requestedLanguage === $card->language ? null : $card->requestedLanguage,
            'width' => self::WIDTH,
            'lines' => (new self(MessageCatalog::forLanguage($card->language)))->lines($card, $subject),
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
     * @return list<string>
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
            $goal = $this->rows($this->t('Goal') . ': ' . self::clean($card->goal));
            array_push($lines, ...($approval ? $goal : self::limited($goal, self::GOAL_ROWS, static fn (): string => ' …')));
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
            $this->policy($lines, $card->subject);
        }

        $validation = $card->proof['validation'];
        $review = $card->proof['review'];
        // "not_run" on both is the state of every decision before a Run exists; any other state is evidence.
        if ($validation['state'] !== WorkflowDecisionCardFactory::NOT_RUN || $review['state'] !== WorkflowDecisionCardFactory::NOT_RUN) {
            $state = static fn (string $state, ?string $detail): string => $state . ($detail === null ? '' : ' (' . $detail . ')');
            $this->text($lines, sprintf(
                $this->t('Proof: validation %s · review %s'),
                $state($validation['state'], $validation['detail']),
                $state($review['state'], $review['detail']),
            ));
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
        // `enter` prints every field of the card as text and records nothing while the decision is pending.
        $lines[] = $this->t('Next: a human answers. Full card: ') . 'agent-loop enter ' . (is_string($taskId) ? self::clean($taskId) : '<task-id>');

        return $lines;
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
     * deterministic stage's message is not quoted; its failing checks are the card's own lines.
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
        array_push($lines, ...self::limited($this->rows('  "' . $message . '"'), self::STAGE_MESSAGE_ROWS, $more));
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
            $this->entry($lines, $this->t('enter runs there once:'), $prepare === [] ? [$this->t(' nothing')] : $prepare, true);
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
            }
        }

        foreach (array_filter($section('validation_guidance')['findings'] ?? [], is_array(...)) as $finding) {
            $command = self::field($finding, 'command');
            $entry = is_int($finding['entry'] ?? null) ? $finding['entry'] : 0;
            // The full card's own sentences for the planner's findings.
            $warnings[] = match ($finding['code'] ?? null) {
                ContractValidationGuidance::DECLARED_CHECK_MISSING => $this->t('The Contract omits the project check: ') . $command,
                ContractValidationGuidance::PREPARATION_MISSING => sprintf($this->t('Validation #%d uses %s from a Git-ignored path with no preparation command before it: %s'), $entry, self::field($finding, 'executable'), $command),
                ContractValidationGuidance::NOT_RUNNABLE => sprintf($this->t('Validation #%d does not start with a runnable command (%s): %s'), $entry, self::field($finding, 'executable'), $command),
                default => $command,
            };
        }
        array_push($warnings, ...self::strings($section('validation_guidance')['warnings'] ?? null));
        foreach ($warnings as $warning) {
            $this->text($lines, $this->t('Warning: ') . $warning);
        }
    }

    /**
     * `Label: value` for one entry; `Label (N):` and one indented entry per line for more; nothing for none.
     *
     * @param list<string> $lines
     * @param array<array-key, mixed> $entries
     * @param bool $whole the entries are paths, globs or commands: never wrapped
     */
    private function entry(array &$lines, string $label, array $entries, bool $whole = false): void
    {
        $label = rtrim($label, ': ');
        $entries = array_values(array_filter(array_map(self::clean(...), self::strings($entries)), static fn (string $entry): bool => $entry !== ''));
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
     * One line as rows of at most WIDTH characters; the rows after the first are indented two more spaces than the
     * line. A row ends only at a space outside a command or a `quoted` span, so a path, glob, command or
     * argument such as <reason> stays whole, also when it is longer than a row.
     *
     * @return list<string>
     */
    private function rows(string $line): array
    {
        $text = ltrim($line, ' ');
        $indent = substr($line, 0, strlen($line) - strlen($text));
        // A command in running text is `quoted`, or starts at agent-loop and one of its commands and ends with the
        // clause it stands in. "agent-loop records ..." is prose.
        $commands = implode('|', array_map(static fn (CommandId $command): string => preg_quote($command->value, '/'), CommandId::cases()));
        $text = preg_replace_callback(
            '/`[^`]*`|\bagent-loop (?:' . $commands . ')(?![^ ,;:.)])(?: [^ ]*[^ ,;:.)])*(?: [^ ]+)?/u',
            static fn (array $match): string => str_replace(' ', self::NO_BREAK, $match[0]),
            $text,
        ) ?? $text;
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

        return str_replace(self::NO_BREAK, ' ', $rows);
    }

    /**
     * At most $limit of the rows; a cut value drops whole words until $more, which is given the number of
     * characters left out, fits on the last row.
     *
     * @param list<string> $rows
     * @param Closure(int): string $more
     * @return list<string>
     */
    private static function limited(array $rows, int $limit, Closure $more): array
    {
        if (count($rows) <= $limit) {
            return $rows;
        }
        $kept = array_slice($rows, 0, $limit - 1);
        $last = $rows[$limit - 1];
        $length = static fn (array $rows): int => mb_strlen(implode(' ', array_map(ltrim(...), $rows)));
        $mark = static fn (string $last): string => $last . $more($length($rows) - $length([...$kept, $last]));
        while (mb_strlen($mark($last)) > self::WIDTH && str_contains(ltrim($last), ' ')) {
            $last = substr($last, 0, (int) strrpos($last, ' '));
        }

        return [...$kept, $mark($last)];
    }

    /** Owner and planner text as one line: runs of whitespace become one space, control characters are escaped. */
    private static function clean(string $value): string
    {
        $value = mb_scrub($value, 'UTF-8');

        return InitConfigLoader::oneLine(trim(preg_replace('/\s+/u', ' ', $value) ?? $value));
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
