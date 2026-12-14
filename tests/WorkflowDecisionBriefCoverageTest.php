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
        // Self-asserted names the host compares with the Contract (owner_note_review) before it asks.
        'subject.owner_attributions' => self::HOST,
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
        'subject.workspace.mode' => self::SHOWN_DERIVED,
        'subject.workspace.location' => self::SHOWN,
        'subject.workspace.prepare' => self::SHOWN,
        'subject.workspace_error' => self::SHOWN,
        'subject.surfaces' => self::SHOWN,
        // Counted by status. An answer binds only where the Contract states it, and the Contract is shown whole.
        'subject.developer_interview.questions' => self::SHOWN_DERIVED,
        'subject.developer_interview.round_waiver' => self::SHOWN_DERIVED,
        'subject.developer_interview.unreadable' => self::SHOWN,
        'why_now.kind' => self::IDENTIFIER,
        'why_now.summary' => self::SHOWN,
        'why_now.changes' => self::SHOWN,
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
        'proposed_outcomes.owner_note_review' => self::HOST,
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
                // A first revision's summary only says that no earlier revision exists.
                if ($class !== self::SHOWN || ($path === 'why_now.summary' && $decision['card']['why_now']['kind'] === 'first_revision')) {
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

    public function testEveryPolicyAProjectChangedAndEveryWarningPrintsInTheApprovalBrief(): void
    {
        $decisions = $this->decisions();

        $subject = $decisions['approval: configured project']['card']['subject'];
        self::assertSame([
            'Runs before each review: php -l src/Foo.php',
            'Validation policy: Matches project default at Contract base',
            'Surfaces: cli',
            'Review policy committed at the Contract base commit (3): reviewers, in this order: correctness, security required reviewers: security human Attention after every 7 changes_required results',
            "Workspace: the Run's own worktree: " . $subject['workspace']['location'],
            'enter runs there once: composer install --no-interaction',
            'Remote acceptance (verify takes a passed run of .github/workflows/ci.yml, events: pull_request, push, on exactly this candidate instead of running the commands locally): - composer ci covered by: - tests: Run tests',
            'Base commit: ' . substr($subject['base_commit'], 0, 12) . ' (HEAD is ' . substr($subject['head_commit'], 0, 12) . '; exported validation starts from the base commit)',
            'Developer interview: 1 answered, 1 waived, 0 open',
        ], self::between($decisions['approval: configured project']['brief'], 'Validation: composer ci', 'Blocked: '));
        self::assertNotSame($subject['base_commit'], $subject['head_commit']);

        $subject = $decisions['approval: unusable configuration']['card']['subject'];
        self::assertSame([
            'Warning: Review policy: invalid; enter prepares no execution plan for surgical, standard or hardened, nor for manual unless only the budget or review.reviewers is invalid: ' . $subject['review_budget']['error'],
            'Warning: Workspace: ' . $subject['workspace_error'],
            'Warning: Remote acceptance: ' . $subject['remote_acceptance_error'],
            'Warning: The developer interview record could not be read: ' . $subject['developer_interview']['unreadable'],
            'Warning: Validation #1 does not start with a runnable command (vendor/bin/phpunit): vendor/bin/phpunit',
        ], self::between($decisions['approval: unusable configuration']['brief'], 'Validation: vendor/bin/phpunit', 'Blocked: '));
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
                return array_slice($rest, 0, $index);
            }
        }
        self::fail('No line starts with ' . $before);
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
            (new HostFrontDoorApplication($this->root))->run('enter', ['DEMO-1', '--format=json']);
        } finally {
            $output = (string) ob_get_clean();
        }
        $decision = json_decode($output, true, 512, JSON_THROW_ON_ERROR)['human_decision'] ?? null;
        self::assertIsArray($decision, $output);
        self::assertSame('contract_approval', $decision['type']);

        return ['card' => $decision['card'], 'brief' => $decision['brief']];
    }
}
