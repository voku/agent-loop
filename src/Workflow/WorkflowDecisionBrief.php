<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use Closure;
use voku\AgentLoop\Cli\PrintedCommands;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\Init\InitReviewPolicySettings;
use voku\AgentLoop\Presentation\Mermaid\MermaidDiagram;
use voku\AgentLoop\Presentation\Mermaid\MermaidRendererBundle;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Workflow\Explanation\DecisionExplanation;
use voku\AgentLoop\Workflow\Explanation\ExplanationBlock;
use voku\AgentLoop\Workflow\Explanation\ExplanationTable;

/**
 * The short form of a decision card. A terminal prints it as it is. An agent gets it as context, together with
 * REWRITE: it writes its own version for the person who decides, and shows the brief itself only on request.
 *
 * Nothing an answer authorizes is left out. Only identifiers (digests, commits, record paths), default policy,
 * exact repeats and what every Contract approval states alike (that it blocks all work, the standing Unknown entries,
 * each choice's effect but that of "Approve and continue autonomously", which names the committed approval policy)
 * stay in the card alone; WorkflowDecisionBriefCoverageTest classifies every card field. Three values
 * are cut, each marked where it stops: the goal of a decision that is not a Contract approval, the message and the
 * findings a stage wrote, unless it is the clarification the human is asked to answer, and, in the approval of a
 * revision after the first, a difference whose full text stands in the Contract above it (changes()). Presentation
 * only: the brief records nothing and grants nothing.
 */
final readonly class WorkflowDecisionBrief
{
    /** Rows are wrapped here, counted in terminal columns, so a terminal shows them without wrapping them again. */
    public const int WIDTH = WorkflowTextRows::WIDTH;

    private const int GOAL_ROWS = 2;
    private const int STAGE_MESSAGE_ROWS = 4;
    private const array RENDER = ['format' => 'gfm', 'allowed' => ['strong', 'list', 'code_span', 'table', 'backslash_escape', 'entity_reference']];

    /** A project's pattern that names test files: a test directory, or a file name that ends like a test's. */
    private const string TEST_PATTERN = '~(?:^|/)(?:[Tt]ests?|[Ss]pecs?|__tests__)/|(?:Test|Tests|Cest|Spec|[._-]test|[._-]spec)\.[^/]+$~D';

    /**
     * A check of the project that runs all its tests: a test tool with nothing but options that are known to leave no
     * test out while the check still passes, or a Composer script called test or ci.
     */
    private const string TEST_RUN = '~^(?:php )?(?:\S*/)?(?:phpunit|paratest|pest)(?: --(?:no-(?:progress|coverage|output)|testdox|compact|parallel|functional|random-order|ci|coverage|coverage-text|stop-on-(?:failure|error)|(?:fail|do-not-fail)-on-[a-z-]+|display-[a-z-]+|colors(?:=[a-z]+)?|(?:processes|order-by|min)(?:[ =][\w.,-]+)?))*$|^composer (?:run |run-script )?(?:tests?|ci)$~D';

    /** What a person who got the brief would answer: the agent explains the decision before it asks. */
    private const string REWRITE = 'What? Explain this decision once more to the person who makes it, in your own words and with the developer-communication skill. The brief is your context, not your message. Start with what it is about, what happens today and why it needs an answer. Then say only what matters for the answer: what changes, what a yes allows, and every limit, warning, risk and open question that could change the answer. When it is known what will change, show it as a small Markdown table with at most about five rows: the situation, how it is today, how it will be. Include what stays the same, what stays open and what gets weaker. When the question is which way to go, compare the ways instead. Leave out tests, experiments, checks, file lists and identifiers unless the answer depends on them. Add only facts you checked, and do not argue for a yes. Say in one sentence that these are your words and that the answer applies to the full card. Offer in one sentence to draw the change as a diagram, unless one is linked already. End with the exact question, what each choice does, also a no, and the command of the full card. Where the skill says otherwise, this text wins.';

    private function __construct(private MessageCatalog $catalog)
    {
    }

    /**
     * @param array<string, mixed> $subject the decision subject; only an Attention's stage message and blocking
     *        findings are read from it, because the card keeps model-written stage text out of its own fields
     * @param DecisionExplanation|null $explanation the agent's saved explanation of exactly this decision
     * @param bool $explanationMissing the project asks for an explanation and none is saved for this decision
     * @param bool $settingsChanged the project configuration differs between the compared revision and this one
     * @return array{language: string, translate_to: string|null, question: string, width: int, lines: list<string>, markdown: string,
     *     blocks: list<list<array{kind: string, label: string|null, values: list<string>, literal: bool}>>,
     *     human?: array{lines: list<string>, markdown: string, blocks: list<list<array{kind: string, label: string|null, values: list<string>, literal: bool}>>, render: array{format: string, allowed: list<string>}},
     *     rewrite: string, render: array{format: string, allowed: list<string>}, choices: list<array{id: string, label: string, effect: string, command: string|null}>}
     */
    public static function forCard(WorkflowDecisionCard $card, array $subject, ?DecisionExplanation $explanation = null, bool $explanationMissing = false, bool $settingsChanged = false): array
    {
        $catalog = MessageCatalog::forLanguage($card->language);

        return [
            'language' => $card->language,
            // The card states the two languages differently exactly when no catalog serves the requested one.
            'translate_to' => $card->requestedLanguage === $card->language ? null : $card->requestedLanguage,
            'question' => self::clean($card->question ?? $card->title),
            'width' => self::WIDTH,
            ...(new self($catalog))->lines($card, $subject, $explanation, $explanationMissing, $settingsChanged),
            'rewrite' => $catalog->text(self::REWRITE),
            // Exactly what markdown() writes: bold labels, lists, code spans, the proof table and its escapes.
            'render' => self::RENDER,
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
     * @return array{language: string, translate_to: null, question: string, width: int, lines: list<string>}
     */
    public static function withoutCard(string $taskId, string $action): array
    {
        return [
            'language' => MessageCatalog::SOURCE_LANGUAGE,
            'translate_to' => null,
            'question' => self::clean($taskId) . ': human decision required',
            'width' => self::WIDTH,
            'lines' => [
                'Decision: ' . self::clean($taskId) . ': human decision required',
                'Next: ' . self::clean($action),
            ],
        ];
    }

    /**
     * The brief as sections of entries, each section a group a human reads together. For a Contract approval, `human`
     * is the same brief as a person reads it (human()); `lines`, `markdown` and `blocks` keep every entry.
     *
     * @param array<string, mixed> $subject
     * @return array{lines: list<string>, markdown: string, blocks: list<list<array{kind: string, label: string|null, values: list<string>, literal: bool}>>, human?: array{lines: list<string>, markdown: string, blocks: list<list<array{kind: string, label: string|null, values: list<string>, literal: bool}>>, render: array{format: string, allowed: list<string>}}}
     */
    private function lines(WorkflowDecisionCard $card, array $subject, ?DecisionExplanation $explanation, bool $explanationMissing, bool $settingsChanged): array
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
        $details = PrintedCommands::own('agent-loop enter ' . (is_string($taskId) ? self::clean($taskId) : '<task-id>') . ' --details');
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
        $brief = $this->rendered($sections);
        if ($approval) {
            $human = $this->rendered($this->human($sections, $card, $explanation, $explanationMissing, $settingsChanged), $explanation !== null);
            $brief['human'] = $human + ['render' => ['format' => 'gfm', 'allowed' => [...self::RENDER['allowed'], 'blockquote']]];
        }

        return $brief;
    }

    /**
     * `lines`, `markdown` and `blocks` are all rendered from the same entries, so they state the same facts in the
     * same order.
     *
     * @param list<list<array{kind: string, label: string|null, values: list<string>, literal: bool, rows: list<string>, table?: list<non-empty-list<string>>, markdown?: string}>> $sections
     * @param bool $quoted the second section is the agent's text: its Markdown is one quote, so no line of it can
     *        pass for a line of agent-loop's
     * @return array{lines: list<string>, markdown: string, blocks: list<list<array{kind: string, label: string|null, values: list<string>, literal: bool, table?: list<non-empty-list<string>>}>>}
     */
    private function rendered(array $sections, bool $quoted = false): array
    {
        $lines = [];
        $markdown = [];
        $blocks = [];
        foreach (array_values(array_filter($sections, static fn (array $section): bool => $section !== [])) as $index => $section) {
            if ($index > 0) {
                $lines[] = '';
            }
            $block = [];
            $texts = [];
            foreach ($section as $entry) {
                array_push($lines, ...$entry['rows']);
                $texts[] = $entry['markdown'] ?? $this->markdown($entry);
                unset($entry['rows'], $entry['markdown']);
                $block[] = $entry;
            }
            $text = implode("\n\n", $texts);
            $markdown[] = $quoted && $index === 1 ? '> ' . str_replace("\n", "\n> ", $text) : $text;
            $blocks[] = $block;
        }

        return ['lines' => $lines, 'markdown' => implode("\n\n", $markdown), 'blocks' => $blocks];
    }

    /**
     * What a person reads before a Contract approval: the entries of the brief, with the agent's explanation in
     * front of the Contract. Every entry is shown, also one that is new to the brief, except what leftOut() names;
     * the last section says what that is and how much of it.
     *
     * @param list<list<array{kind: string, label: string|null, values: list<string>, literal: bool, rows: list<string>}>> $sections
     * @return list<list<array{kind: string, label: string|null, values: list<string>, literal: bool, rows: list<string>}>>
     */
    private function human(array $sections, WorkflowDecisionCard $card, ?DecisionExplanation $explanation, bool $explanationMissing, bool $settingsChanged): array
    {
        if ($settingsChanged) {
            $this->text($sections[3], sprintf($this->t('The project settings (%s) changed since that revision, or the two versions cannot be compared. This text shows only some of them, as they are now: look at the file before you approve.'), ProjectLayout::CONFIG_RELATIVE));
        }
        $taskId = is_string($card->subject['task_id'] ?? null) ? self::clean($card->subject['task_id']) : '<task-id>';
        $leftOut = $this->leftOut($card, !$settingsChanged && ($card->subject['project_config_changed'] ?? false) !== true);
        $interview = explode('%d', $this->t('Developer interview: %d answered, %d waived, %d open'))[0];
        $left = [];
        $goal = [];
        foreach ($sections as $index => $section) {
            $kept = [];
            foreach ($section as $entry) {
                $hidden = $leftOut($entry);
                if ($hidden !== []) {
                    // Two rows only comment on the rows before them, which are counted.
                    $comment = in_array($entry['label'], [rtrim($this->t('Validation policy: '), ': '), rtrim($this->t('Clarify before approval: '), ': ')], true);
                    foreach ($comment ? [] : $hidden as $what) {
                        $left[$what] = ($left[$what] ?? 0) + 1;
                    }
                    $values = array_values(array_diff_key($entry['values'], $hidden));
                    $label = $entry['label'] === $this->t('Validation') ? $this->t("Validation beyond the project's usual checks") : $entry['label'] ?? '';
                    $this->entry($kept, $label, $values, $entry['literal']);
                } elseif ($entry['label'] === $this->t('Goal')) {
                    $goal[] = $entry;
                } else {
                    $kept[] = $entry;
                    if ($entry['label'] === null && str_starts_with($entry['values'][0], $interview)) {
                        $this->otherQuestions($kept, $card);
                    }
                }
            }
            $sections[$index] = $kept;
        }
        // The goal opens the Contract, which starts below the agent's text and is all that an approval covers. Without
        // that text it stays below the question, as in the full list.
        $about = [];
        if ($explanation !== null) {
            $this->introduction($about, $taskId, $explanation);
            $contract = [];
            $this->text($contract, $this->t('The Contract follows. You approve only the Contract: the text above explains it and changes nothing in it.'));
            $goal = [...$contract, ...$goal];
        } elseif ($explanationMissing) {
            $this->entry($about, $this->t('About this change'), [sprintf($this->t('not written for the current state yet. The agent owes you this before you answer: `%s`'), PrintedCommands::own('agent-loop workflow explain ' . $taskId . ' --template'))]);
            $this->drawing($about);
        }
        if ($about === []) {
            $sections[0] = [...$sections[0], ...$goal];
        } else {
            $sections[1] = [...$goal, ...$sections[1]];
            array_splice($sections, 1, 0, [$about]);
        }
        if ($left !== []) {
            $what = array_map(fn (string $kind, int $count): string => sprintf($this->t($kind), $count), array_keys($left), $left);
            $row = [];
            $this->entry($row, sprintf($this->t('Not shown here (%d)'), array_sum($left)), [implode(' · ', $what) . '. ' . $this->t('Your approval covers these too; the full card lists them.')]);
            // Above the last row, which names the command of the full card.
            array_splice($sections[count($sections) - 1], -1, 0, $row);
        }

        return $sections;
    }

    /**
     * The entries of a Contract approval that say the same on every approval of the project, or only name test files.
     * Nothing else is left out: a limit, a criterion, a warning, an unknown, a check that is not the project's own
     * and any entry this list does not name are shown.
     *
     *  - Test files, as contract.focused_test_paths names them at the Contract base commit, and those patterns. When
     *    a pattern does not name test files or the owner warns about one, both are shown; when the change is only about
     *    tests, the files are.
     *  - The project's own checks before each review, and validation commands that the project declares itself. Where
     *    those checks run all tests of the project before each review, also a command that only runs such test files. Each
     *    kind has its own count, so a Contract that runs no test of its own can be told from one that does.
     *  - The project's review policy and workspace. The CI jobs that stand for a command are shown.
     *  - Who planned and approved a revision, when each is one word such as `agent`, with the note to compare that
     *    text with the criteria. Longer text may state an intent and is shown.
     *
     * @param bool $settled false when the project configuration is not the one of the earlier revision: then everything
     *        that comes from that file is shown
     * @return Closure(array{kind: string, label: string|null, values: list<string>, literal: bool, rows: list<string>}): array<int, string> the kind of each value that is left out
     */
    private function leftOut(WorkflowDecisionCard $card, bool $settled): Closure
    {
        $subject = $card->subject;
        $strings = static fn (string $part, string $key): array => self::strings(is_array($subject[$part] ?? null) ? $subject[$part][$key] ?? null : null);
        $patterns = $strings('focused_test_paths', 'patterns');
        $testsOnly = $settled && $strings('focused_test_paths', 'warnings') === [] && preg_grep(self::TEST_PATTERN, $patterns, PREG_GREP_INVERT) === [];
        // A pattern without a literal extension also matches directories, and one of those covers everything below it.
        $testFiles = $testsOnly ? array_map(FocusedTestPathPattern::fromString(...), array_values(preg_grep('~\.[^./*]+$~D', $patterns) ?: [])) : [];
        $isTest = static fn (string $path): bool => FocusedTestPathPattern::matching($testFiles, $path) !== [];
        $aboutTests = array_filter($card->mayChange, $isTest) === $card->mayChange;

        $own = $settled && ($subject['validation_policy_source'] ?? null) === WorkflowDecisionCardFactory::MATCHES_PROJECT;
        $before = $own ? $strings('validation_policy', 'pre_review') : [];
        $testsRun = preg_grep(self::TEST_RUN, $before) !== [];
        $checks = $settled ? [...$strings('validation_guidance', 'checks'), ...$before] : [];
        $prepare = $settled ? $strings('validation_guidance', 'prepare') : [];
        $usual = static fn (string $command): ?string => match (true) {
            // A command in both lists checks nothing by itself.
            in_array($command, $prepare, true) => "the project's preparation commands (%d)",
            in_array($command, $checks, true) => "the project's own checks (%d)",
            $testsRun && self::runsOnlyTests($command, $isTest) => 'commands that only run test files (%d)',
            default => null,
        };
        // The card's warning names a command of several lines by its number in the whole list.
        $numbered = preg_grep('/(*BSR_ANYCRLF)\R/', array_map(trim(...), $card->proof['validation']['planned'])) !== [];

        $names = true;
        foreach (is_array($subject['owner_attributions'] ?? null) ? $subject['owner_attributions'] : [] as $attribution) {
            $names = $names && is_array($attribution) && is_string($attribution['value'] ?? null) && preg_match('/\A[\p{L}\p{N}._@-]+\z/u', $attribution['value']) === 1;
        }
        $label = fn (string $english): string => rtrim($this->t($english), ': ');
        $settings = [$label('Review policy committed at the Contract base commit'), $label("Workspace: the Run's own worktree: "), $label('enter runs there once:')];
        // The brief may cut an added entry, so the card's own list decides; both have the same order.
        $added = array_filter($card->whyNow['changes'], function (string $change) use ($isTest, $usual): bool {
            [$list, $entry] = [...explode(WorkflowDecisionCardFactory::ADDED, $change, 2), ''];

            return ($list === $this->t('Scope') && $isTest($entry)) || ($list === $this->t('Validation') && $usual($entry) !== null);
        });
        $kind = static fn (array $values, string $what): array => array_fill_keys(array_keys($values), $what);

        return static fn (array $entry): array => match (true) {
            $entry['label'] === null => [],
            $entry['label'] === $label('May change') => $kind($aboutTests ? [] : array_filter($entry['values'], $isTest), 'test files that may change (%d)'),
            $entry['label'] === $label('May join later without a new approval') => $kind($testsOnly ? $entry['values'] : [], 'patterns for test files that may join later without a new approval (%d)'),
            $entry['label'] === $label('Validation') => array_filter($numbered ? [] : array_map($usual, $entry['values']), is_string(...)),
            in_array($entry['label'], [$label('Runs before each review'), $label('Validation policy: ')], true) => $kind($own ? $entry['values'] : [], "the project's checks before each review (%d)"),
            in_array($entry['label'], $settings, true) => $kind($settled ? $entry['values'] : [], "the project's review and workspace settings (%d)"),
            in_array($entry['label'], [$label('Contract attribution text (self-asserted, not authenticated)'), $label('Clarify before approval: ')], true) => $kind($names ? $entry['values'] : [], 'who planned and approved (%d)'),
            // When that is all that changed, it is the reason for the question.
            str_starts_with($entry['label'], $label('Changes')) => $kind(array_diff_key($entry['values'], $added) === [] ? [] : array_intersect_key($entry['values'], $added), 'added test files and usual validation commands under the changes (%d)'),
            default => [],
        };
    }

    /**
     * Whether a command only runs PHPUnit, Paratest or Pest on named test files. An option that is not listed here,
     * a quote or a shell character makes it a command to look at.
     *
     * @param Closure(string): bool $isTest
     */
    private static function runsOnlyTests(string $command, Closure $isTest): bool
    {
        if (preg_match('~\A(?:\./)?vendor/bin/(?:phpunit|paratest|pest)((?: --(?:filter[ =][\w:]+|fail-on-[a-z]+|display-[a-z]+|no-coverage))*)((?: [\w./-]+)+)\z~', $command, $match) !== 1) {
            return false;
        }
        $files = explode(' ', trim($match[2]));

        return array_filter($files, $isTest) === $files;
    }

    /**
     * What the change is about, from the agent's saved explanation: its title and summary, then its text, facts,
     * assumptions, unknowns, alternatives and small tables. agent-loop checked none of it, so every label says whose
     * text it is. Evidence, diagrams and larger tables stay on the explanation page, and the agent gives its
     * preference as its own line below the brief.
     *
     * @param list<array{kind: string, label: string|null, values: list<string>, literal: bool, rows: list<string>}> $section
     */
    private function introduction(array &$section, string $taskId, DecisionExplanation $explanation): void
    {
        $this->entry($section, $this->t('About this change (written by the agent, not checked by agent-loop)'), [$explanation->title], prose: true);
        $agent = function (?string $title, string $kind, array $entries) use (&$section): void {
            // Only a text goes by its title alone: an assumption or an unknown must not read like a fact.
            $name = $title === null ? $this->t($kind) : (in_array($kind, ['Details', 'Table'], true) ? '' : $this->t($kind) . ': ') . mb_strimwidth(self::clean($title), 0, 60, '…', 'UTF-8');
            $this->entry($section, sprintf($this->t('According to the agent: %s'), $name), $entries, prose: true);
        };
        $agent(null, 'Summary', self::paragraphs($explanation->summary ?? ''));
        $statements = fn (ExplanationBlock $block): array => array_map(fn (ExplanationBlock $item): string => $item->text('statement') . ($item->optional('basis') === 'reported' ? $this->t(' (reported to the agent, not checked)') : ''), $block->items());
        foreach ($explanation->views() as $block) {
            match ($block->kind()) {
                'text' => $agent($block->optional('title'), 'Details', self::paragraphs($block->text('body'))),
                'facts' => $agent($block->optional('title'), 'Facts', $statements($block)),
                'assumptions' => $agent($block->optional('title'), 'Assumptions', $statements($block)),
                'unknowns' => $agent($block->optional('title'), 'Unknowns', $this->unknowns($block)),
                'alternatives' => $agent($block->optional('title'), 'Alternatives', array_map(self::alternative(...), $block->items())),
                'table' => $this->table($section, $block, $agent),
                default => null,
            };
        }
        $this->labelled($section, $this->t('Evidence, diagrams and tables: '), PrintedCommands::own('agent-loop enter ' . $taskId . ' --visual'), true);
        // The page shows no picture of a diagram outside the subset it can draw, and none at all without its renderer.
        $valid = array_filter($explanation->diagrams, static fn (MermaidDiagram $diagram): bool => $diagram->isValid());
        $this->drawing($section, $valid !== [] && MermaidRendererBundle::verified() !== null);
    }

    /**
     * A small table, such as today's behavior beside the planned one: columns in Markdown, and rows of text where a
     * terminal is too narrow for columns.
     *
     * @param list<array{kind: string, label: string|null, values: list<string>, literal: bool, rows: list<string>, table?: list<non-empty-list<string>>}> $section
     * @param Closure(string|null, string, list<string>): void $agent
     */
    private function table(array &$section, ExplanationBlock $block, Closure $agent): void
    {
        // Cells can hold only characters that look blank.
        $rows = array_values(array_filter($block->rows(), static fn (array $row): bool => implode('', array_map(self::clean(...), $row)) !== ''));
        if ($rows === []) {
            return;
        }
        $table = new ExplanationTable($block->strings('columns'), $rows);
        if (!$table->fitsCard()) {
            $agent($block->optional('title'), 'Table', [sprintf($this->t('a table too large for this text (columns: %d, rows: %d); the page below shows it'), count($table->columns), count($table->rows))]);

            return;
        }
        $stacked = array_map(static fn (array $row): array => array_map(self::clean(...), $row), $table->stacked());
        $agent($block->optional('title'), 'Table', array_map(static fn (array $row): string => implode(' · ', $row), $stacked));
        $entry = array_pop($section);
        if ($entry === null) {
            return;
        }
        $entry['rows'] = [sprintf('%s (%d):', $entry['label'] ?? '', count($stacked))];
        foreach ($stacked as $row) {
            foreach ($row as $index => $cell) {
                array_push($entry['rows'], ...WorkflowTextRows::wrap(($index === 0 ? '  ' : '    ') . $cell, true));
            }
        }
        $line = static fn (array $cells): string => '| ' . implode(' | ', $cells) . ' |';
        $entry['table'] = $stacked;
        $entry['markdown'] = '**' . self::escape($entry['label'] ?? '') . ":**\n\n" . implode("\n", [
            $line(array_map(self::column(...), $table->columns)),
            $line(array_fill(0, count($table->columns), '---')),
            ...array_map(static fn (array $row): string => $line(array_map(self::column(...), $row)), $table->rows),
        ]);
        $section[] = $entry;
    }

    /** One cell of a table as GFM text. A `quoted` span that holds a pipe would end the cell. */
    private static function column(string $text): string
    {
        $text = self::clean($text);

        return str_contains($text, '|') ? self::cell($text) : self::escape($text);
    }

    /** @param list<array{kind: string, label: string|null, values: list<string>, literal: bool, rows: list<string>}> $section */
    private function drawing(array &$section, bool $drawn = false): void
    {
        $this->entry($section, $this->t('As a diagram'), [$drawn
            ? $this->t('The page above already shows one. Your agent can change it, send it to you or describe it as text.')
            : $this->t('Tell your agent: "Draw this change as a diagram." It can show, for example, the flow before and after. Asking for it approves nothing.'),
        ]);
    }

    /**
     * The interview questions that the full list only counts: waived, open, or asked of the agent.
     *
     * @param list<array{kind: string, label: string|null, values: list<string>, literal: bool, rows: list<string>}> $section
     */
    private function otherQuestions(array &$section, WorkflowDecisionCard $card): void
    {
        $questions = is_array($card->subject['developer_interview'] ?? null) ? $card->subject['developer_interview']['questions'] ?? null : null;
        foreach (array_filter(is_array($questions) ? $questions : [], is_array(...)) as $question) {
            $answer = $question['answer'] ?? null;
            $toAgent = ($question['asked_by_role'] ?? null) === ContractInterviewQuestion::ROLE_DEVELOPER;
            if (is_array($answer) && !$toAgent) {
                continue;
            }
            $waiver = $question['waiver'] ?? null;
            $this->text($section, $toAgent
                ? sprintf($this->t('  %s (%s asks the agent): %s'), self::field($question, 'id'), self::field($question, 'asked_by'), self::field($question, 'question'))
                : '  ' . self::field($question, 'id') . ': ' . self::field($question, 'question'));
            $this->text($section, match (true) {
                is_array($answer) => sprintf($this->t('    agent response by %s (evidence, not authority; %s): %s'), self::field($answer, 'by'), implode(', ', self::strings($answer['evidence'] ?? null)), self::field($answer, 'text')),
                is_array($waiver) => sprintf($this->t('    waived by %s: %s'), self::field($waiver, 'by'), self::field($waiver, 'reason')),
                $toAgent => $this->t('    open: the agent has not responded yet'),
                default => $this->t('    open'),
            });
        }
    }

    /**
     * What the agent does not know; what the human should settle before the answer comes first.
     *
     * @return list<string>
     */
    private function unknowns(ExplanationBlock $block): array
    {
        $first = [];
        $rest = [];
        foreach ($block->items() as $item) {
            if ($item->flag('blocking')) {
                $first[] = $this->t('To be answered first: ') . $item->text('statement');
            } else {
                $rest[] = $item->text('statement');
            }
        }

        return [...$first, ...$rest];
    }

    private static function alternative(ExplanationBlock $item): string
    {
        $consequences = array_map(static fn (string $text): string => rtrim($text, '. '), $item->strings('consequences'));

        return $item->text('label') . ': ' . $item->text('summary') . ($consequences === [] ? '' : ' (' . implode('; ', $consequences) . ')');
    }

    /**
     * An empty line or the start of a list item starts a new paragraph; every other line break is only wrapping. The
     * brief lists the paragraphs itself, so a bullet of the agent's would stand there twice.
     *
     * @return list<string>
     */
    private static function paragraphs(string $text): array
    {
        $paragraphs = preg_split('/\n[ \t]*\n|\n(?=[ \t]*(?:[-*•]|\d+[.)])[ \t])/u', $text) ?: [];

        return preg_replace('/^\s*[-*•] +/u', '', $paragraphs);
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
     * The Contract's self-asserted attribution text and, when it may conflict with what was approved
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
        // Without an approved revision there is nothing the text could conflict with.
        $review = $card->proposedOutcomes['owner_note_review'] ?? null;
        if ($review !== null && ($card->proposedOutcomes['previous_contract_declaration']['recorded_as_approved'] ?? false)) {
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
        if ($card->type === 'contract_interview' || $card->whyNow['kind'] === 'project_config_changed') {
            // Each entry carries its own label: why it is asked, the evidence, the other open questions; or where the
            // project config changed, with the command that shows it, kept whole.
            foreach ($card->whyNow['changes'] as $entry) {
                $this->text($section, $entry, $card->type !== 'contract_interview');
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
        // What the card states elsewhere is not said twice; the full card has it.
        $changes = array_values(array_diff_key($card->whyNow['changes'], array_flip($card->whyNow['restated'] ?? [])));
        $this->entry($section, $label, $changes, $card->type === 'execution_attention');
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
     * What stageMessage() quotes, for the decision page, which wraps by itself.
     *
     * @param array<string, mixed> $subject
     * @return list<string>
     */
    public static function quotedStageMessage(array $subject, MessageCatalog $catalog): array
    {
        $section = [];
        (new self($catalog))->stageMessage($section, $subject);

        return $section[0]['values'] ?? [];
    }

    /**
     * The message of an agent stage, quoted and cut: model-written text that agent-loop did not check. A
     * clarification is the question the human answers, so it is quoted whole. The findings of a review round are
     * quoted one by one, and so are the blocking findings the reviews recorded, as many and as long as the report
     * card shows them. A deterministic stage's message is not quoted; its failing checks are the card's own lines.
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
        $texts = $findings === [] ? [$message] : array_map(self::clean(...), [explode("\n", $stored, 2)[0], ...$findings]);
        $parts = array_map(static fn (string $text): array => [$text, $limit], $texts);
        /** @var list<array{stage_id: string, id: string, severity: string, message: string, evidence: list<string>}> $blocking */
        $blocking = $subject['blocking_findings'] ?? [];
        $counts = [];
        $hidden = 0;
        foreach ($blocking as $finding) {
            $stageId = $finding['stage_id'];
            $counts[$stageId] = ($counts[$stageId] ?? 0) + 1;
            if ($counts[$stageId] > RunPipelineLines::FINDINGS) {
                ++$hidden;
            } else {
                $parts[] = [self::clean($stageId . ': ' . RunPipelineLines::finding($finding)), RunPipelineLines::FINDING_ROWS];
            }
        }
        $values = [];
        $rows = [];
        foreach ($parts as [$part, $partLimit]) {
            // No span of model-written text is kept whole: a word wider than a row is split, so the cut holds.
            $partRows = WorkflowTextRows::wrap('  "' . $part . '"', true, $partLimit, $more);
            $values[] = $partLimit === null ? '"' . $part . '"' : self::joined($partRows);
            $rows = [...$rows, ...$partRows];
        }
        if ($hidden > 0) {
            $left = sprintf($this->t('… (+%d more findings; the full report lists them)'), $hidden);
            $values[] = $left;
            $rows[] = '  ' . $left;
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
            foreach (ProjectConfigChange::lines($subject['project_config_change'] ?? null, $this->catalog) as $line) {
                $this->text($section, $line, true);
            }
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
     * @param bool $prose the entries are the agent's sentences: wrapped at every space, also inside a command they name
     */
    private function entry(array &$section, string $label, array $entries, bool $whole = false, bool $prose = false): void
    {
        $label = rtrim($label, ': ');
        $entries = array_values(array_filter(array_map($whole ? self::stored(...) : self::clean(...), self::strings($entries)), static fn (string $entry): bool => trim($entry) !== ''));
        if ($entries === []) {
            return;
        }
        $rows = count($entries) > 1 ? [sprintf('%s (%d):', $label, count($entries))] : [];
        foreach ($entries as $entry) {
            $line = count($entries) > 1 ? '  ' . $entry : $label . ': ' . $entry;
            array_push($rows, ...($whole ? [$line] : ($prose ? WorkflowTextRows::wrap($line, true) : $this->rows($line))));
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
