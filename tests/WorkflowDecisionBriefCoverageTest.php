<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Workflow\ContractInterviewStore;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowCli;
use voku\AgentLoop\Workflow\WorkflowContractApprovalPresentation;
use voku\AgentLoop\Workflow\WorkflowDecisionBrief;
use voku\AgentLoop\Workflow\WorkflowDecisionCard;
use voku\AgentLoop\Workflow\WorkflowDecisionCardFactory;

/**
 * Every field of a decision card is either shown in `human_decision.brief` or folded for a stated reason. A new
 * card field fails here until WorkflowDecisionBrief shows it or this list says why the full card alone carries it.
 *
 * @internal
 */
final class WorkflowDecisionBriefCoverageTest extends TestCase
{
    /** The brief prints the value as the card holds it; this test looks for it. */
    private const string SHOWN = 'shown';

    /** The brief prints the value in another form, or only where it differs from the default; the goldens pin it. */
    private const string SHOWN_DERIVED = 'shown in another form';

    /** Folded: a digest, commit, id, record path or schema marker. Nobody decides on it by eye. */
    private const string IDENTIFIER = 'folded: identifier';

    /** Folded: the owner's default or its reference data; the brief prints a policy only where a project changed it. */
    private const string DEFAULT = 'folded: default';

    /** Folded: the same statement as a field the brief shows. */
    private const string REPEAT = 'folded: repeat';

    /** Folded: what the host acts on after the answer or checks before it asks; the human does not decide on it. */
    private const string HOST = 'folded: host work';

    /** Every card field => its class. A list is one field; a classified field is not read further. */
    private const array FIELDS = [
        'schema_version' => self::IDENTIFIER,
        'type' => self::IDENTIFIER,
        // brief.language and brief.translate_to.
        'language' => self::SHOWN_DERIVED,
        'requested_language' => self::SHOWN_DERIVED,
        'title' => self::REPEAT,
        'question' => self::SHOWN,
        'goal' => self::SHOWN,
        'blocked' => self::SHOWN,
        'subject.task_id' => self::SHOWN,
        'subject.contract_revision' => self::REPEAT,
        'subject.goal' => self::REPEAT,
        'subject.action' => self::HOST,
        // Twelve characters each, and only when HEAD has moved off the Contract base.
        'subject.base_commit' => self::SHOWN_DERIVED,
        'subject.head_commit' => self::SHOWN_DERIVED,
        'subject.contract_path' => self::IDENTIFIER,
        // Self-asserted text that bears on the approval: printed with its revision and source.
        'subject.owner_attributions' => self::SHOWN_DERIVED,
        'subject.focused_test_paths.base_commit' => self::IDENTIFIER,
        'subject.focused_test_paths.patterns' => self::SHOWN,
        'subject.focused_test_paths.warnings' => self::SHOWN,
        // The label of the patterns says it; without patterns it states the default.
        'subject.focused_test_paths.summary' => self::SHOWN_DERIVED,
        'subject.validation_guidance.base_commit' => self::IDENTIFIER,
        // The project's declared commands the findings were computed from.
        'subject.validation_guidance.prepare' => self::DEFAULT,
        'subject.validation_guidance.checks' => self::DEFAULT,
        'subject.validation_guidance.warnings' => self::SHOWN,
        // One warning sentence per finding.
        'subject.validation_guidance.findings' => self::SHOWN_DERIVED,
        // The review policy prints where its source is the committed configuration.
        'subject.review_budget.attention_every_changes_required' => self::SHOWN_DERIVED,
        'subject.review_budget.source' => self::SHOWN_DERIVED,
        'subject.review_budget.allowed' => self::DEFAULT,
        'subject.review_budget.default' => self::DEFAULT,
        'subject.review_budget.applies_to_profiles' => self::DEFAULT,
        'subject.review_budget.reviewers' => self::SHOWN,
        'subject.review_budget.reviewers_source' => self::SHOWN_DERIVED,
        'subject.review_budget.reviewers_apply_to_profiles' => self::DEFAULT,
        'subject.review_budget.required_reviewers' => self::SHOWN,
        'subject.review_budget.required_reviewers_source' => self::SHOWN_DERIVED,
        'subject.review_budget.required_reviewers_apply_to_profiles' => self::DEFAULT,
        'subject.review_budget.available_reviewers' => self::DEFAULT,
        'subject.review_budget.error' => self::SHOWN,
        'subject.validation_policy.pre_review' => self::SHOWN,
        'subject.validation_policy.acceptance' => self::REPEAT,
        'subject.validation_policy_source' => self::SHOWN,
        // The only provider there is.
        'subject.remote_acceptance.provider' => self::DEFAULT,
        'subject.remote_acceptance.workflow' => self::SHOWN,
        'subject.remote_acceptance.events' => self::SHOWN,
        'subject.remote_acceptance.covers' => self::SHOWN,
        'subject.remote_acceptance_error' => self::SHOWN,
        // One line with each command and its CI file; the label says that Loop did not verify them.
        'subject.external_ci' => self::SHOWN_DERIVED,
        'subject.workspace.mode' => self::SHOWN_DERIVED,
        'subject.workspace.location' => self::SHOWN,
        'subject.workspace.prepare' => self::SHOWN,
        'subject.workspace_error' => self::SHOWN,
        'subject.surfaces' => self::SHOWN,
        // Counted by status, and each answer a human gave with its question. An answer binds only where the Contract
        // states it, and nothing checks that it does.
        'subject.developer_interview.questions' => self::SHOWN_DERIVED,
        'subject.developer_interview.round_waiver' => self::SHOWN_DERIVED,
        'subject.developer_interview.unreadable' => self::SHOWN,
        'why_now.kind' => self::IDENTIFIER,
        'why_now.summary' => self::SHOWN,
        // Whole, except what a Contract approval of a later revision marks as restated: cut to one row below the
        // Contract that states it whole (WorkflowDecisionBriefTest pins the cut).
        'why_now.changes' => self::SHOWN,
        'why_now.restated' => self::SHOWN_DERIVED,
        // In the label of the differences: "Changes since revision N".
        'why_now.previous_revision' => self::SHOWN_DERIVED,
        'may_change' => self::SHOWN,
        'out_of_scope' => self::SHOWN,
        // One Proof line once either state is no longer the "not_run" of a decision before any Run.
        'proof.validation.state' => self::SHOWN_DERIVED,
        'proof.validation.detail' => self::SHOWN_DERIVED,
        // Whole on the Contract approval, which decides it; a later decision prints the state it reached.
        'proof.validation.planned' => self::SHOWN_DERIVED,
        'proof.review.state' => self::SHOWN_DERIVED,
        'proof.review.detail' => self::SHOWN_DERIVED,
        'authorizes' => self::SHOWN,
        'choices.id' => self::IDENTIFIER,
        'choices.label' => self::SHOWN,
        'choices.effect' => self::SHOWN,
        'choices.command' => self::HOST,
        // Every entry about this decision whole; what every approval states as one line; the translation notice as
        // brief.translate_to.
        'unknown' => self::SHOWN_DERIVED,
        'proposed_outcomes.state' => self::IDENTIFIER,
        'proposed_outcomes.behavior_anchors' => self::SHOWN,
        'proposed_outcomes.acceptance_criteria' => self::SHOWN,
        // why_now.changes lists every difference to it.
        'proposed_outcomes.previous_contract_declaration' => self::REPEAT,
        'proposed_outcomes.criteria_unchanged_since_previous_revision' => self::REPEAT,
        'proposed_outcomes.owner_note_review' => self::SHOWN_DERIVED,
    ];

    /** What every Contract approval states as Unknown; the brief says the three in one line. */
    private const array STANDING_UNKNOWN = [
        'What led to this revision (the owner records no lifecycle trigger for a plan).',
        'Change motivation: no separately recorded rationale; the goal is a proposal, not proof of its cause.',
        'Current behavior: no independently recorded baseline observation; behavior anchors are Contract declarations.',
    ];

    /** The keys of the records a classified field holds, nested keys as a.b. */
    private const array RECORDS = [
        // Self-asserted names; the host compares them with the Contract before it asks.
        'subject.owner_attributions' => ['revision', 'source', 'status', 'value'],
        // The brief counts the questions by status and prints each answer a human gave, with its question.
        'subject.developer_interview.questions' => ['answer', 'answer.at', 'answer.by', 'answer.on_revision', 'answer.text', 'asked_at', 'asked_by', 'asked_by_role', 'asked_on_revision', 'evidence', 'id', 'question', 'status', 'waiver', 'waiver.at', 'waiver.by', 'waiver.on_revision', 'waiver.reason', 'why'],
        'subject.developer_interview.round_waiver' => ['at', 'by', 'on_revision', 'reason'],
        'subject.validation_guidance.findings' => ['code', 'command', 'entry', 'executable'],
        'subject.external_ci' => ['ci_file', 'command', 'verified_by_loop'],
        'proposed_outcomes.previous_contract_declaration' => ['acceptance_criteria', 'behavior_anchors', 'recorded_as_approved', 'revision'],
        'proposed_outcomes.owner_note_review' => ['conflict_detection', 'guidance', 'state'],
    ];

    private string $root;

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        // A host session language must not leak into the English assertions.
        foreach (['AGENT_LOOP_INTERACTION_DIR', 'AGENT_LOOP_HOST_SESSION_ID'] as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
        $this->root = sys_get_temp_dir() . '/agent-loop-brief-coverage-' . bin2hex(random_bytes(5));
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        exec('rm -rf ' . escapeshellarg($this->root) . ' ' . escapeshellarg($this->root . '.agent-loop-runs'));
    }

    public function testCardTextCannotCloseAFenceOrCreateTableCells(): void
    {
        $card = new WorkflowDecisionCard(
            'execution_attention',
            'de',
            'de',
            '~~~~ <img>',
            'No approval',
            [],
            ['kind' => 'first_revision', 'summary' => '', 'changes' => []],
            [],
            [],
            [
                'validation' => ['state' => 'failed', 'detail' => "a|b\n<script> **x**", 'planned' => []],
                'review' => ['state' => 'not_run', 'detail' => null],
            ],
            [['id' => 'wait', 'label' => 'Wait', 'effect' => 'No change', 'command' => null]],
            [],
        );
        $brief = WorkflowDecisionBrief::forCard($card, []);
        $blocks = explode("\n\n", $brief['markdown']);
        // Card text is escaped: it opens no fence, no HTML, no emphasis.
        self::assertSame('**Entscheidung:** \~\~\~\~ \<img\>', $blocks[0]);
        $table = $blocks[1];
        self::assertSame(9, substr_count($table, '|'));
        self::assertStringNotContainsString('<', $table);
        self::assertStringNotContainsString('*', $table);
        self::assertSame("| Validierung | Review |\n| --- | --- |\n| failed (a|b <script> **x**) | not_run |", html_entity_decode($table, ENT_QUOTES | ENT_HTML5));
        self::assertNull($brief['choices'][0]['command']);
    }

    public function testMarkdownAndBlocksCarryTheSameEntriesAsTheLines(): void
    {
        foreach ($this->decisions() as $name => $decision) {
            $brief = $decision['brief'];
            self::assertSame(['format' => 'gfm', 'allowed' => ['strong', 'list', 'code_span', 'table', 'backslash_escape', 'entity_reference']], $brief['render'], $name);
            self::assertSame(array_map(static fn (array $choice): array => [
                'id' => $choice['id'],
                'label' => $choice['label'],
                'effect' => $choice['effect'],
                'command' => $choice['command'],
            ], $decision['card']['choices']), $brief['choices'], $name);

            // The Markdown read as text, and the lines with their wrapped rows joined again.
            $markdown = html_entity_decode((string) preg_replace(['/^\*\*(.+?)\*\*/m', '/\\\\([[:punct:]])/', '/`/'], ['$1', '$1', ''], $brief['markdown']), ENT_QUOTES | ENT_HTML5);
            $lines = (string) preg_replace('/\n +/', ' ', implode("\n", $brief['lines']));
            $markdownAt = 0;
            $linesAt = 0;
            $sections = 0;
            foreach ($brief['blocks'] as $section) {
                ++$sections;
                self::assertNotSame([], $section, $name);
                foreach ($section as $entry) {
                    self::assertSame(['kind', 'label', 'values', 'literal'], array_keys($entry), $name);
                    self::assertContains($entry['kind'], ['field', 'text', 'proof'], $name);
                    foreach ($entry['values'] as $value) {
                        // A `quoted` span stays a code span; read as text, its backticks are gone.
                        $found = strpos($markdown, str_replace('`', '', $value), $markdownAt);
                        self::assertIsInt($found, $name . ': ' . $value . ' in the Markdown');
                        $markdownAt = $found;
                        $found = strpos($lines, $value, $linesAt);
                        self::assertIsInt($found, $name . ': ' . $value . ' in the lines');
                        $linesAt = $found;
                    }
                }
            }
            // One empty line between two sections, none elsewhere.
            self::assertSame($sections - 1, count(array_keys($brief['lines'], '', true)), $name);
            self::assertNotSame('', $brief['lines'][0], $name);
            self::assertNotSame('', $brief['lines'][count($brief['lines']) - 1], $name);
            self::assertStringNotContainsString('~~~', $brief['markdown'], $name);
            self::assertSame($decision['card']['proof']['validation']['state'] !== 'not_run' || $decision['card']['proof']['review']['state'] !== 'not_run', str_contains($brief['markdown'], "\n| --- | --- |\n"), $name);
        }
    }

    public function testEveryCardFieldIsShownInTheBriefOrFoldedForAStatedReason(): void
    {
        $seen = [];
        $unclassified = [];
        foreach ($this->decisions() as $name => $decision) {
            // A wrapped value continues on the next row; joined again it is there whole.
            $brief = (string) preg_replace('/\n +/', ' ', implode("\n", $decision['brief']['lines']));
            foreach (self::fields($decision['card']) as [$path, $value]) {
                $seen[$path] = true;
                $class = self::FIELDS[$path] ?? null;
                if ($class === null) {
                    $unclassified[$path] = true;
                }
                // A first revision's summary only says that no earlier revision exists. Every Contract approval blocks
                // all work and offers the same choices with the same effects: its brief names the choices, the full
                // card states the rest.
                if ($class !== self::SHOWN || ($path === 'why_now.summary' && $decision['card']['why_now']['kind'] === 'first_revision')
                    || ($decision['card']['type'] === 'contract_approval' && in_array($path, ['blocked', 'choices.effect'], true))) {
                    continue;
                }
                $values = [$value];
                array_walk_recursive($values, static function (?string $text) use ($brief, $name, $path): void {
                    self::assertStringContainsString($text ?? '', $brief, $name . ': ' . $path);
                });
            }
        }

        self::assertSame([], array_keys($unclassified), 'a new card field: show it in WorkflowDecisionBrief or state here why only the full card carries it');
        self::assertSame([], array_values(array_diff(array_keys(self::FIELDS), array_keys($seen))), 'classified fields no fixture card holds');
    }

    /**
     * A classified field is not read further, so a new key inside one that holds records would pass unseen. Their
     * keys are pinned here: a new one fails until the brief shows it or its field's class still holds for it.
     */
    public function testTheKeysOfEveryClassifiedRecordArePinned(): void
    {
        $keys = [];
        foreach ($this->decisions() as $decision) {
            foreach (array_keys(self::RECORDS) as $path) {
                $value = $decision['card'];
                foreach (explode('.', $path) as $segment) {
                    $value = is_array($value) ? $value[$segment] ?? null : null;
                }
                foreach (is_array($value) ? (array_is_list($value) ? $value : [$value]) : [] as $record) {
                    $keys[$path] = [...$keys[$path] ?? [], ...self::keys($record)];
                }
            }
        }
        $keys = array_map(static function (array $found): array {
            $found = array_values(array_unique($found));
            sort($found);

            return $found;
        }, $keys);

        $pinned = self::RECORDS;
        ksort($pinned);
        ksort($keys);
        self::assertSame($pinned, $keys, 'a new key in a classified record: show it in WorkflowDecisionBrief or check that the class of its field in FIELDS holds for it');
    }

    /**
     * Without this, one wrong entry in the factory's standing list would drop a decision-specific Unknown entry
     * from the brief unseen: the brief folds what the factory marks as standing.
     */
    public function testOnlyTheThreeStandingApprovalUnknownsAndTheTranslationNoticeAreFolded(): void
    {
        $checked = 0;
        $decisions = $this->decisions();
        foreach ($decisions as $name => $decision) {
            $brief = (string) preg_replace('/\n +/', ' ', implode("\n", $decision['brief']['lines']));
            foreach ($decision['card']['unknown'] as $entry) {
                if (in_array($entry, self::STANDING_UNKNOWN, true) || str_starts_with($entry, 'Card text is in ')) {
                    continue;
                }
                self::assertStringContainsString($entry, $brief, $name);
                ++$checked;
            }
        }
        self::assertGreaterThanOrEqual(3, $checked, 'the fixtures hold an interview notice, an untrusted stage message and an untyped gate');
        self::assertStringContainsString('Interview answers in this Contract: nothing checks', implode("\n", $decisions['approval: configured project']['card']['unknown']));
    }

    public function testEveryPolicyAProjectChangedAndEveryWarningPrintsInTheApprovalBrief(): void
    {
        $decisions = $this->decisions();

        $subject = $decisions['approval: configured project']['card']['subject'];
        self::assertSame([
            // A superseding revision: the self-asserted attribution and the note to clarify a conflict first.
            'Contract attribution text (self-asserted, not authenticated) (2): revision 1 planned_by: planner revision 2 planned_by: planner',
            'Clarify before approval: ' . $decisions['approval: configured project']['card']['proposed_outcomes']['owner_note_review']['guidance'],
            'Runs before each review: php -l src/Foo.php',
            'Validation policy: Matches project default at Contract base',
            'Surfaces: cli',
            'Review policy committed at the Contract base commit (3): reviewers, in this order: correctness, security required reviewers: security human Attention after every 7 changes_required results',
            "Workspace: the Run's own worktree: " . $subject['workspace']['location'],
            'enter runs there once: composer install --no-interaction',
            'Remote acceptance (verify takes a passed run of .github/workflows/ci.yml, events: pull_request, push, on exactly this candidate instead of running the commands locally): - composer ci covered by: - tests: Run tests',
            'Base commit: ' . substr($subject['base_commit'], 0, 12) . ' (HEAD is ' . substr($subject['head_commit'], 0, 12) . '; exported validation starts from the base commit)',
            // The answer a human gave prints; the waived question is counted only.
            'Developer interview: 1 answered, 1 waived, 0 open q1: Lowercase or as typed? answer by lars: Lowercase.',
            // What differs from revision 1 follows the Contract and its policy, in a block of its own.
            'Changes since revision 1 (2): Non-goals: + No other class changes. Acceptance criteria: + Foo::bar() returns the string bar.',
        ], self::between($decisions['approval: configured project']['brief'], 'Validation: composer ci', 'Unknown: '));
        self::assertNotSame($subject['base_commit'], $subject['head_commit']);

        $subject = $decisions['approval: waived interview round']['card']['subject'];
        self::assertSame([
            'May join later without a new approval: **/*.php',
            'Out of scope: none stated',
            'Acceptance criteria: none stated',
            'Validation: php -l src/Foo.php',
            'Left to external CI, not verified by agent-loop: composer ci (src/Foo.php)',
            'Developer interview: 0 answered, 0 waived, 0 open; round waived by lars: docs/foo.md settles every rule.',
            'Warning: ' . $subject['focused_test_paths']['warnings'][0],
        ], self::between($decisions['approval: waived interview round']['brief'], 'May change: src/Foo.php', 'What approval authorizes: '));
        self::assertCount(1, $subject['focused_test_paths']['warnings']);

        $subject = $decisions['approval: unusable configuration']['card']['subject'];
        self::assertSame([
            'Warning: Review policy: invalid; enter prepares no execution plan for surgical, standard or hardened, nor for manual unless only the budget or review.reviewers is invalid: ' . $subject['review_budget']['error'],
            'Warning: Workspace: ' . $subject['workspace_error'],
            'Warning: Remote acceptance: ' . $subject['remote_acceptance_error'],
            'Warning: The developer interview record could not be read: ' . $subject['developer_interview']['unreadable'],
            'Warning: Validation #1 does not start with a runnable command (vendor/bin/phpunit): vendor/bin/phpunit',
        ], self::between($decisions['approval: unusable configuration']['brief'], 'Validation: vendor/bin/phpunit', 'What approval authorizes: '));
    }

    /**
     * The brief's lines after the one that is $after and before the one that starts with $before, each wrapped line
     * and each list joined into one string again: where a row ends depends on the length of the fixture's path.
     *
     * @param array<string, mixed> $brief
     * @return list<string>
     */
    private static function between(array $brief, string $after, string $before): array
    {
        $lines = explode("\n", (string) preg_replace('/\n +/', ' ', implode("\n", $brief['lines'])));
        $from = array_search($after, $lines, true);
        self::assertIsInt($from, implode("\n", $lines));
        $rest = array_slice($lines, $from + 1);
        foreach ($rest as $index => $line) {
            if (str_starts_with($line, $before)) {
                // The empty line that ends a section is layout.
                return array_values(array_filter(array_slice($rest, 0, $index), static fn (string $row): bool => $row !== ''));
            }
        }
        self::fail('No line starts with ' . $before);
    }

    public function testCardTextFormsNoListOrLinkAndTheFullCardCommandIsCode(): void
    {
        $card = new WorkflowDecisionCard(
            'execution_attention',
            'en',
            'en',
            '1. Read https://x.example/a, www.example.com, _www.evil.example and a@b.co',
            'No approval',
            [],
            ['kind' => 'first_revision', 'summary' => '', 'changes' => []],
            [],
            [],
            ['validation' => ['state' => 'not_run', 'detail' => null, 'planned' => []], 'review' => ['state' => 'not_run', 'detail' => null]],
            [['id' => 'wait', 'label' => 'Wait', 'effect' => 'No change', 'command' => null]],
            [],
        );
        $brief = WorkflowDecisionBrief::forCard($card, []);
        $blocks = explode("\n\n", $brief['markdown']);
        // GFM escapes only punctuation: the list number keeps its digit, and no URL or address becomes a link.
        self::assertSame('**Decision:** 1\. Read https\://x.example/a, www\.example.com, \_www\.evil.example and a\@b.co', $blocks[0]);
        self::assertSame('**Next: a human answers. Full card:** `agent-loop enter <task-id> --details`', $blocks[count($blocks) - 1]);
        // A quoted span stays a code span; uneven backtick runs are text, so they open no HTML, link or emphasis.
        $prose = static fn (string $text): string => explode("\n\n", WorkflowDecisionBrief::forCard(new WorkflowDecisionCard('execution_attention', 'en', 'en', 'Q', $text, [], ['kind' => 'first_revision', 'summary' => '', 'changes' => []], [], [], ['validation' => ['state' => 'not_run', 'detail' => null, 'planned' => []], 'review' => ['state' => 'not_run', 'detail' => null]], [], []), [])['markdown'])[1];
        self::assertSame('run `agent-loop enter X` now', $prose('run `agent-loop enter X` now'));
        self::assertSame('\\`\\`\\`\\<b\\>x\\</b\\>\\`', $prose('```<b>x</b>`'));
        self::assertSame('\\`\\`\\`\\[click\\](http\\://evil.example) \\*em\\*\\`', $prose('```[click](http://evil.example) *em*`'));
        self::assertSame('Next: a human answers. Full card: agent-loop enter <task-id> --details', $brief['lines'][count($brief['lines']) - 1]);
    }

    /**
     * Cards that together hold every field: an approval of a superseding revision in a project that changed every
     * policy the card states, an approval whose committed configuration and interview record cannot be used, and one
     * card of every other decision type.
     *
     * @return array<string, array{card: array<string, mixed>, brief: array<string, mixed>}>
     */
    private function decisions(): array
    {
        $decisions = [];
        $this->project(json_encode([
            'contract' => [
                'workspace' => 'isolated',
                'interview' => 'required',
                'focused_test_paths' => ['tests/**/*Test.php'],
                'validation' => [
                    'prepare' => ['composer install --no-interaction'],
                    'pre_review' => ['php -l src/Foo.php'],
                    'remote_acceptance' => ['provider' => 'github_actions', 'workflow' => '.github/workflows/ci.yml', 'events' => ['pull_request', 'push'], 'covers' => ['composer ci' => ['tests' => ['Run tests']]]],
                ],
            ],
            'review' => ['reviewers' => ['correctness', 'security'], 'required_reviewers' => ['security'], 'attention_every_changes_required' => 7],
        ], JSON_THROW_ON_ERROR));
        $plan = ['plan', 'DEMO-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Add a bar() method to Foo.', '--validation', 'composer ci', '--surface', 'cli', '--behavior-anchor', 'Foo has no bar() today.'];
        $this->cli($plan);
        file_put_contents($this->root . '/.agent-loop/questions.json', json_encode(['questions' => [
            ['question' => 'Lowercase or as typed?', 'why' => 'No document says.', 'evidence' => ['gap:scope_not_documented']],
            ['question' => 'Static or instance?', 'why' => 'No document says.', 'evidence' => ['gap:scope_not_documented']],
        ]], JSON_THROW_ON_ERROR));
        $this->cli(['interview', 'DEMO-1', '--questions-file', $this->root . '/.agent-loop/questions.json', '--by', 'agent']);
        $this->cli(['interview', 'DEMO-1', '--answer', 'q1', '--text', 'Lowercase.', '--by', 'lars']);
        $this->cli(['interview', 'DEMO-1', '--waive', 'q2', '--reason', 'Settled by Foo being final.', '--by', 'lars']);
        $this->cli(['request-changes', 'DEMO-1', '--revision', '1', '--by', 'lars', '--reason', 'Name the return value.']);
        $this->cli([...$plan, '--supersede', '--non-goal', 'No other class changes.', '--acceptance', 'Foo::bar() returns the string bar.']);
        // The Contract base is no longer HEAD.
        file_put_contents($this->root . '/README.md', "later\n");
        $this->git('add README.md', 'commit -qm later');
        $decisions['approval: configured project'] = $this->enter();

        exec('rm -rf ' . escapeshellarg($this->root) . ' ' . escapeshellarg($this->root . '.agent-loop-runs'));
        $this->project('{"contract": {"interview": "required", "focused_test_paths": ["**/*.php"], "validation": {"external_ci": {"composer ci": "src/Foo.php"}}}}');
        $this->cli(['plan', 'DEMO-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Add a bar() method to Foo.', '--validation', 'php -l src/Foo.php']);
        $this->cli(['interview', 'DEMO-1', '--waive', 'all', '--reason', 'docs/foo.md settles every rule.', '--by', 'lars']);
        $decisions['approval: waived interview round'] = $this->enter();

        exec('rm -rf ' . escapeshellarg($this->root));
        $this->project('{"contract": {"workspace": "elsewhere", "validation": {"remote_acceptance": {"provider": "jenkins"}}}, "review": {"reviewers": "all"}}');
        $this->cli(['plan', 'DEMO-1', '--by', 'planner', '--file', 'src/Foo.php', '--goal', 'Add a bar() method to Foo.', '--validation', 'vendor/bin/phpunit']);
        // With an unreadable interview record the owner routes to its repair, not to the approval; the card a host
        // can still ask for (workflow explain, the text renderer) states the record as unreadable.
        file_put_contents((new ContractInterviewStore($this->root))->path('DEMO-1'), '{');
        $factory = WorkflowDecisionCardFactory::forRoot($this->root);
        $card = $factory->contractApproval(new WorkflowContractApprovalPresentation((new TaskContractStore($this->root))->load('DEMO-1'), null, 'agent-loop workflow approve DEMO-1 --revision 1 --by <named-actor>'));
        $decisions['approval: unusable configuration'] = ['card' => $card->toArray(), 'brief' => WorkflowDecisionBrief::forCard($card, $card->subject)];

        foreach (WorkflowDecisionBriefTest::decisions() as $name => [$type, $action, $subject]) {
            $card = $factory->forDecision($type, 'DEMO-1', $action, $subject);
            $decisions[$name] = ['card' => $card->toArray(), 'brief' => WorkflowDecisionBrief::forCard($card, $subject)];
        }

        return $decisions;
    }

    /**
     * @param array<array-key, mixed> $record
     * @return list<string>
     */
    private static function keys(array $record, string $prefix = ''): array
    {
        $keys = [];
        foreach ($record as $key => $value) {
            $keys[] = $prefix . $key;
            if (is_array($value) && !array_is_list($value)) {
                array_push($keys, ...self::keys($value, $prefix . $key . '.'));
            }
        }

        return $keys;
    }

    /**
     * The fields of a card as [path, value]: a classified path is one field, an entry of a list has the list's path.
     *
     * @param array<array-key, mixed> $card
     * @return list<array{string, mixed}>
     */
    private static function fields(array $card, string $path = ''): array
    {
        $fields = [];
        foreach ($card as $key => $value) {
            $at = array_is_list($card) ? $path : ltrim($path . '.' . $key, '.');
            if (isset(self::FIELDS[$at]) || !is_array($value) || $value === []) {
                $fields[] = [$at, $value];

                continue;
            }
            array_push($fields, ...self::fields($value, $at));
        }

        return $fields;
    }

    private function project(string $init): void
    {
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/.agent-loop', 0o775, true);
        mkdir($this->root . '/.github/workflows', 0o775, true);
        file_put_contents($this->root . '/.github/workflows/ci.yml', "name: ci\non: [pull_request, push]\njobs:\n  tests:\n    runs-on: ubuntu-latest\n    steps:\n      - name: Run tests\n        run: composer ci\n");
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . '/.gitignore', "/.agent-loop/*\n!/.agent-loop/init.json\n");
        file_put_contents($this->root . '/.agent-loop/init.json', $init);
        $this->git('init -q', 'config user.email tests@example.test', 'config user.name Tests', 'add -A', 'commit -qm base', 'remote add origin git@github.com:acme/widget.git');
    }

    private function git(string ...$commands): void
    {
        foreach ($commands as $command) {
            exec('git -C ' . escapeshellarg($this->root) . ' ' . $command . ' 2>&1', $output, $exit);
            self::assertSame(0, $exit, $command . "\n" . implode("\n", $output));
        }
    }

    /** @param list<string> $arguments */
    private function cli(array $arguments): void
    {
        ob_start();
        try {
            $exit = (new WorkflowCli($this->root))->run($arguments);
        } finally {
            $output = (string) ob_get_clean();
        }
        self::assertSame(0, $exit, implode(' ', $arguments) . "\n" . $output);
    }

    /** @return array{card: array<string, mixed>, brief: array<string, mixed>} */
    private function enter(): array
    {
        ob_start();
        try {
            (new HostFrontDoorApplication($this->root))->run('enter', ['DEMO-1', '--details', '--format=json']);
        } finally {
            $output = (string) ob_get_clean();
        }
        $decision = json_decode($output, true, 512, JSON_THROW_ON_ERROR)['human_decision'] ?? null;
        self::assertIsArray($decision, $output);
        self::assertSame('contract_approval', $decision['type']);

        return ['card' => $decision['card'], 'brief' => $decision['brief']];
    }
}
