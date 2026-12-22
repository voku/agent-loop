<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use stdClass;
use RuntimeException;
use voku\AgentLoop\AgentGuidance\InteractionPreferenceStore;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunPolicyEvaluator;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowContextBudget;
use voku\AgentLoop\Workflow\WorkflowContextCommand;
use voku\AgentLoop\Workflow\WorkflowCli;
use voku\AgentMap\Index\IndexWriter;
use voku\AgentMap\MapArtifactPaths;
use voku\AgentSession\SessionStore;
use voku\AgentLoop\Tests\Support\CachedAgentMapBuilder;
use voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture;

final class WorkflowContextCommandTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-context-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/.agent-loop/sessions', 0777, true);
        mkdir($this->root . '/src', 0777, true);
        mkdir($this->root . '/.agent-loop/recall/ABC-123', 0777, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nnamespace Demo; final class Foo { public function run(): void {} }\n");

        $contracts = new TaskContractStore($this->root);
        $contracts->create(
            'ABC-123',
            'Render a compact context.',
            ['src/Foo.php'],
            ['No source bodies.'],
            ['vendor/bin/phpunit tests/FooTest.php'],
            'lars',
            acceptanceCriteria: [
                'The coding agent can see the required outcome.',
                'Required validation survives unverified context pressure.',
            ],
        );
        $contracts->approve('ABC-123', 'lars', $contracts->load('ABC-123')->revision);

        $sessions = new SessionStore();
        $session = $sessions->create($this->root . '/.agent-loop/sessions', 'ABC-123', 'context', 'lars');
        $sessions->appendRecord($session, 'decision', 'Keep output bounded', 'Do not load source bodies.');
        $sessions->addCheckpoint($session, 'Map available', 'Indexed source symbols.');

        file_put_contents($this->root . '/.agent-loop/recall/ABC-123/meta.json', json_encode([
            'schema_version' => '1.0',
            'task_id' => 'ABC-123',
            'selected_guidance' => ['G-001'],
            'selected_constraints' => [['id' => 'C-001']],
        ], JSON_THROW_ON_ERROR));
        mkdir($this->root . '/.agent-loop/map', 0777, true);
        (new IndexWriter())->write(CachedAgentMapBuilder::build($this->root, ['src'], []), $this->root . '/.agent-loop/map/php-symbols.json');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testContextAcceptsEqualsAndSeparateOptionValues(): void
    {
        foreach ([['ABC-123', '--format=json'], ['ABC-123', '--format', 'json']] as $arguments) {
            ob_start();
            $exit = (new WorkflowContextCommand($this->root))->run($arguments);
            $output = (string) ob_get_clean();
            self::assertSame(0, $exit);
            $context = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('ABC-123', $context['task_id']);
        }
    }

    public function testWorkflowCliRoutesDocumentedJsonContextInvocation(): void
    {
        ob_start();
        $exit = (new WorkflowCli($this->root))->run(['context', 'ABC-123', '--format=json']);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exit);
        $context = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('ABC-123', $context['task_id']);
        self::assertSame('2.0', $context['schema_version']);
    }

    public function testContextCombinesExistingArtifactsWithoutMutation(): void
    {
        $before = hash_file('sha256', $this->root . '/.agent-loop/sessions/' . $this->sessionId() . '/session.json');
        ob_start();
        $exit = (new WorkflowContextCommand($this->root))->run(['ABC-123']);
        $output = (string) ob_get_clean();

        self::assertSame(0, $exit);
        self::assertStringContainsString('Render a compact context.', $output);
        self::assertStringContainsString('Acceptance criteria (required, not proof):', $output);
        self::assertStringContainsString('The coding agent can see the required outcome.', $output);
        self::assertStringContainsString(
            'Human explanations: ask (interactive: ask; unattended: skip). Optional model-generated explanation work only; deterministic projections stay available; human authority remains required.',
            $output,
        );
        self::assertStringContainsString(
            'Future work: focus; do not proactively inspect adjacent future work after the current task completes. Never widen the current Contract; follow-up execution requires separate Contract authority.',
            $output,
        );
        self::assertStringContainsString('G-001 (.agent-loop/recall/ABC-123/meta.json)', $output);
        self::assertStringContainsString('Demo\\Foo', $output);
        self::assertSame($before, hash_file('sha256', $this->root . '/.agent-loop/sessions/' . $this->sessionId() . '/session.json'));
    }

    public function testInteractionOverrideDoesNotChangeAuthorityOrReviewState(): void
    {
        $directory = $this->root . '/host-preferences';
        $before = (new RunManifestProjector($this->root))->project('ABC-123');
        $store = new InteractionPreferenceStore($directory);
        $store->update('host-a', 'collaborative', null);
        $store->update('host-a', 'autonomous', 'ABC-123');
        putenv('AGENT_LOOP_INTERACTION_DIR=' . $directory);
        putenv('AGENT_LOOP_HOST_SESSION_ID=host-a');
        try {
            $context = (new WorkflowContextCommand($this->root))->build('ABC-123', 120, 12000);
            self::assertStringContainsString('Interaction mode: autonomous', implode("\n", $context['lines']));
            self::assertStringContainsString('Continue authorized implementation, verification, independent review and in-scope repair', implode("\n", $context['lines']));
            $store->update('host-a', 'collaborative', 'ABC-123');
            $changed = (new WorkflowContextCommand($this->root))->build('ABC-123', 120, 12000);
            self::assertStringContainsString('Discuss meaningful implementation choices', implode("\n", $changed['lines']));
            self::assertSame('human_required', $context['interaction']['authority_bearing_decisions']);
            self::assertEquals($before, (new RunManifestProjector($this->root))->project('ABC-123'));
        } finally {
            putenv('AGENT_LOOP_INTERACTION_DIR');
            putenv('AGENT_LOOP_HOST_SESSION_ID');
        }
    }

    public function testBoundSessionWithoutPreferenceGetsOneQuestionAndAnAnswerEndsIt(): void
    {
        $directory = $this->root . '/host-preferences';
        putenv('AGENT_LOOP_INTERACTION_DIR=' . $directory);
        putenv('CLAUDE_CODE_SESSION_ID=claude-a');
        try {
            $manifest = (new RunManifestProjector($this->root))->project('ABC-123');
            $context = (new WorkflowContextCommand($this->root))->build('ABC-123', 120, 12000);
            self::assertSame(
                ['preference' => 'unknown', 'state' => 'bound', 'source' => 'CLAUDE_CODE_SESSION_ID', 'session_id' => 'claude-a', 'mode' => null, 'mode_source' => null],
                $context['interaction']['host_session'],
            );
            $question = $context['interaction']['question'];
            self::assertNotNull($question);
            self::assertStringContainsString('"blocking":false,"unattended":"skip"', json_encode($question, JSON_THROW_ON_ERROR));
            self::assertSame(['collaborative', 'autonomous'], array_column($question['choices'], 'id'));
            self::assertStringEndsWith('workflow interaction claude-a collaborative', $question['choices'][0]['command']);
            self::assertStringEndsWith('workflow interaction claude-a autonomous', $question['choices'][1]['command']);
            self::assertStringNotContainsString('Ask the developer once', implode("\n", $context['lines']), 'The question never competes for the context budget.');
            ob_start();
            self::assertSame(0, (new WorkflowContextCommand($this->root))->run(['ABC-123']));
            $text = (string) ob_get_clean();
            self::assertSame(1, substr_count($text, 'Ask the developer once'));
            foreach ($question['choices'] as $choice) {
                self::assertStringContainsString($choice['command'], $text);
            }
            self::assertDirectoryDoesNotExist($directory, 'Asking must not write a preference.');
            self::assertEquals($manifest, (new RunManifestProjector($this->root))->project('ABC-123'));

            // A shared default, a session default and a task override each end the question.
            $store = new InteractionPreferenceStore($directory);
            $store->setDefault('earlier', 'autonomous');
            $inherited = (new WorkflowContextCommand($this->root))->build('ABC-123', 120, 12000);
            self::assertNull($inherited['interaction']['question']);
            self::assertSame(['autonomous', 'shared_default'], [$inherited['interaction']['host_session']['mode'], $inherited['interaction']['host_session']['mode_source']]);

            $store->update('claude-a', 'autonomous', null);
            $store->update('claude-a', 'collaborative', 'ABC-123');
            $overridden = (new WorkflowContextCommand($this->root))->build('ABC-123', 120, 12000);
            self::assertNull($overridden['interaction']['question']);
            self::assertSame(['collaborative', 'task_override'], [$overridden['interaction']['host_session']['mode'], $overridden['interaction']['host_session']['mode_source']]);
        } finally {
            putenv('AGENT_LOOP_INTERACTION_DIR');
            putenv('CLAUDE_CODE_SESSION_ID');
        }
    }

    public function testUnboundInvalidAndUnreadableSessionsAskNothing(): void
    {
        $directory = $this->root . '/host-preferences';
        putenv('AGENT_LOOP_INTERACTION_DIR=' . $directory);
        try {
            $command = new WorkflowContextCommand($this->root);
            $unbound = $command->build('ABC-123', 120, 12000)['interaction'];
            self::assertSame(['unbound', 'not_applicable'], [$unbound['host_session']['state'], $unbound['host_session']['preference']]);
            self::assertNull($unbound['question']);

            putenv('AGENT_LOOP_HOST_SESSION_ID=not a session');
            putenv('CLAUDE_CODE_SESSION_ID=claude-a');
            $invalid = $command->build('ABC-123', 120, 12000)['interaction'];
            self::assertSame(['invalid', null], [$invalid['host_session']['state'], $invalid['host_session']['session_id']]);
            self::assertNull($invalid['question']);

            putenv('AGENT_LOOP_HOST_SESSION_ID');
            mkdir($directory, 0o700);
            file_put_contents($directory . '/' . hash('sha256', 'claude-a') . '.json', '{ broken');
            putenv('AGENT_LOOP_INTERACTION_DIR');
            $previous = ['HOME' => getenv('HOME'), 'XDG_STATE_HOME' => getenv('XDG_STATE_HOME')];
            putenv('HOME');
            putenv('XDG_STATE_HOME');
            try {
                $noDirectory = $command->build('ABC-123', 120, 12000)['interaction'];
            } finally {
                foreach ($previous as $name => $value) {
                    putenv($value === false ? $name : $name . '=' . $value);
                }
            }
            self::assertSame('unavailable', $noDirectory['host_session']['preference']);
            self::assertNull($noDirectory['question']);

            putenv('AGENT_LOOP_INTERACTION_DIR=' . $directory);
            $unreadable = $command->build('ABC-123', 120, 12000);
            self::assertSame('unavailable', $unreadable['interaction']['host_session']['preference']);
            self::assertNull($unreadable['interaction']['question']);
            self::assertStringContainsString('Interaction preference unavailable or invalid', implode("\n", $unreadable['lines']));
        } finally {
            putenv('AGENT_LOOP_INTERACTION_DIR');
            putenv('AGENT_LOOP_HOST_SESSION_ID');
            putenv('CLAUDE_CODE_SESSION_ID');
        }
    }

    public function testTheQuestionDisplacesNoContextContentAtAnyBudget(): void
    {
        $command = new WorkflowContextCommand($this->root);
        // 640 bytes is the smallest round budget that holds the protected Git actions line (#1656); 512 fails closed.
        foreach ([[12, 640], [20, 1500], [40, 4000], [120, 12000]] as [$lines, $bytes]) {
            $unbound = $command->build('ABC-123', $lines, $bytes);
            putenv('AGENT_LOOP_INTERACTION_DIR=' . $this->root . '/host-preferences');
            putenv('CLAUDE_CODE_SESSION_ID=claude-a');
            try {
                $bound = $command->build('ABC-123', $lines, $bytes);
            } finally {
                putenv('AGENT_LOOP_INTERACTION_DIR');
                putenv('CLAUDE_CODE_SESSION_ID');
            }
            self::assertNotNull($bound['interaction']['question']);
            self::assertSame($unbound['lines'], $bound['lines']);
            self::assertSame($unbound['omitted'], $bound['omitted']);
        }
    }

    public function testEnterSurfacesTheQuestionWithoutChangingTheNextAction(): void
    {
        $enter = function (): stdClass {
            ob_start();
            try {
                (new HostFrontDoorCommand($this->root))->run('enter', ['NEW-1', '--format=json']);
            } finally {
                $output = (string) ob_get_clean();
            }
            $decoded = json_decode($output, false, 512, JSON_THROW_ON_ERROR);
            self::assertInstanceOf(stdClass::class, $decoded);

            return $decoded;
        };
        $without = $enter();
        self::assertObjectNotHasProperty('session_question', $without);

        putenv('AGENT_LOOP_INTERACTION_DIR=' . $this->root . '/host-preferences');
        putenv('CLAUDE_CODE_SESSION_ID=claude-a');
        try {
            $with = $enter();
        } finally {
            putenv('AGENT_LOOP_INTERACTION_DIR');
            putenv('CLAUDE_CODE_SESSION_ID');
        }
        ob_start();
        putenv('AGENT_LOOP_INTERACTION_DIR=' . $this->root . '/host-preferences');
        putenv('CLAUDE_CODE_SESSION_ID=claude-a');
        try {
            (new HostFrontDoorCommand($this->root))->run('enter', ['NEW-1']);
        } finally {
            $text = (string) ob_get_clean();
            putenv('AGENT_LOOP_INTERACTION_DIR');
            putenv('CLAUDE_CODE_SESSION_ID');
        }
        self::assertSame(1, substr_count($text, 'Ask the developer once'));
        self::assertSame('interaction_mode', $with->session_question->id);
        self::assertSame($without->next_action, $with->next_action);
        self::assertSame($without->next_action_kind, $with->next_action_kind);
        self::assertSame($without->mutation_ready, $with->mutation_ready);
    }

    public function testAutonomousPreferenceDoesNotApproveAnUnapprovedContract(): void
    {
        $contracts = new TaskContractStore($this->root);
        $contracts->create('PENDING-1', 'Pending work', ['src/Foo.php'], [], ['true'], 'lars');
        $projector = new RunManifestProjector($this->root);
        $before = $projector->project('PENDING-1');
        $directory = $this->root . '/host-preferences';
        (new InteractionPreferenceStore($directory))->update('host-a', 'autonomous', null);
        putenv('AGENT_LOOP_INTERACTION_DIR=' . $directory);
        putenv('AGENT_LOOP_HOST_SESSION_ID=host-a');
        try {
            $context = (new WorkflowContextCommand($this->root))->build('PENDING-1', 120, 12000);
            self::assertStringContainsString('Interaction mode: autonomous', implode("\n", $context['lines']));
            self::assertStringContainsString('not approved', implode("\n", $context['lines']));
            $after = $projector->project('PENDING-1');
            self::assertEquals($before, $after);
            self::assertFalse((new RunPolicyEvaluator())->evaluateManifest($after)->mutationAllowed);
        } finally {
            putenv('AGENT_LOOP_INTERACTION_DIR');
            putenv('AGENT_LOOP_HOST_SESSION_ID');
        }
    }

    public function testAutonomousPreferenceDoesNotBypassPendingReviewPolicy(): void
    {
        $manifest = (new RunManifestProjector($this->root))->project('ABC-123');
        $references = $manifest->references;
        $references['verification'] = ['state' => 'blocked', 'gate' => 'execution_review'];
        $references['review'] = ['state' => 'unacknowledged'];
        $policy = new RunPolicyEvaluator();
        $before = $policy->evaluate('ABC-123', 'governed', $references, []);
        $directory = $this->root . '/host-preferences';
        (new InteractionPreferenceStore($directory))->update('host-a', 'autonomous', null);
        putenv('AGENT_LOOP_INTERACTION_DIR=' . $directory);
        putenv('AGENT_LOOP_HOST_SESSION_ID=host-a');
        try {
            (new WorkflowContextCommand($this->root))->build('ABC-123', 120, 12000);
            $after = $policy->evaluate('ABC-123', 'governed', $references, []);
            self::assertFalse($after->mutationAllowed);
            self::assertSame($before->nextAction, $after->nextAction);
            self::assertEquals($before, $after);
        } finally {
            putenv('AGENT_LOOP_INTERACTION_DIR');
            putenv('AGENT_LOOP_HOST_SESSION_ID');
        }
    }

    public function testContextProjectsNeverPolicyWithoutChangingHumanAuthority(): void
    {
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'interaction' => ['human_explanations' => 'never'],
        ], JSON_THROW_ON_ERROR));

        $context = (new WorkflowContextCommand($this->root))->build('ABC-123', 120, 12000);
        $rendered = implode("\n", $context['lines']);

        self::assertSame('never', $context['interaction']['human_explanations']);
        self::assertSame('skip', $context['interaction']['interactive_behavior']);
        self::assertSame('skip', $context['interaction']['unattended_behavior']);
        self::assertSame('human_required', $context['interaction']['authority_bearing_decisions']);
        self::assertStringContainsString(
            'Human explanations: never (interactive: skip; unattended: skip). Optional model-generated explanation work only; deterministic projections stay available; human authority remains required.',
            $rendered,
        );
    }

    public function testGitActionPolicySurvivesTheSmallestBudgetAndPermitsOnlyCommits(): void
    {
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'git_actions' => ['commit' => 'permitted', 'push' => 'denied', 'pull_request' => 'denied', 'merge' => 'denied'],
        ], JSON_THROW_ON_ERROR));
        $line = 'Git actions: commit permitted (init.json); push, pull_request, merge denied (init.json). Commit permitted lets agents commit finished work without asking; project policy grants no other execution authority; pipeline commit_authority, approval, CI/merge gates and workflow, host and user restrictions stay binding.';
        $before = (new RunManifestProjector($this->root))->project('ABC-123');

        $full = (new WorkflowContextCommand($this->root))->build('ABC-123', 120, 12000);
        self::assertContains($line, $full['lines']);
        self::assertStringContainsString('Git action values: denied = do not run it; ask = ask the developer each time; commit permitted (init.json) = standing permission to commit finished work without asking each time; not prohibited by project policy (push, pull_request or merge configured as permitted) = the project does not object', implode("\n", $full['lines']));
        self::assertSame(['value' => 'permitted', 'source' => '.agent-loop/init.json'], $full['git_actions']['commit']);
        self::assertSame(['value' => 'denied', 'source' => '.agent-loop/init.json'], $full['git_actions']['merge']);

        $bounded = (new WorkflowContextCommand($this->root))->build('ABC-123', 12, 640);
        self::assertContains($line, $bounded['lines'], 'The values line is protected, not omitted for budget.');
        self::assertNotSame([], $bounded['omitted']);

        // The documented compatibility limit: at the CLI minimum the protected line no longer fits, and the context
        // fails closed instead of dropping it.
        try {
            (new WorkflowContextCommand($this->root))->build('ABC-123', 12, 512);
            self::fail('A 512-byte context must refuse instead of omitting the Git actions line.');
        } catch (RuntimeException $exception) {
            self::assertSame('Context budget cannot preserve protected projections; increase --max-lines/--max-bytes.', $exception->getMessage());
        }
        self::assertEquals($before, (new RunManifestProjector($this->root))->project('ABC-123'));
    }

    public function testInvalidGitActionConfigIsReportedAndReadAsDenied(): void
    {
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'git_actions' => ['commit' => 'always'],
        ], JSON_THROW_ON_ERROR));

        $context = (new WorkflowContextCommand($this->root))->build('ABC-123', 120, 12000);

        self::assertContains('[WARN] setup config: git_actions.commit must be denied, ask or permitted', $context['lines']);
        self::assertSame(['value' => 'denied', 'source' => 'invalid_config'], $context['git_actions']['commit']);
        self::assertStringContainsString('Git actions: commit denied (invalid config); push, pull_request, merge denied (host_policy). Project policy grants no execution authority; pipeline commit_authority, approval, CI/merge gates and workflow, host and user restrictions stay binding.', implode("\n", $context['lines']));
    }

    public function testContextProjectsPromptPresentationWithoutChangingReviewAuthority(): void
    {
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'prompting' => [
                'language' => 'de',
                'blindspots' => ['tone' => 'direct'],
            ],
        ], JSON_THROW_ON_ERROR));

        $context = (new WorkflowContextCommand($this->root))->build('ABC-123', 120, 12000);
        $rendered = implode("\n", $context['lines']);

        self::assertSame([
            'language' => 'de',
            'blindspots' => ['tone' => 'direct'],
        ], $context['prompting']);
        self::assertStringContainsString('Response language: de;', $rendered);
        self::assertStringContainsString('Blind-spot presentation: direct tone.', $rendered);
        self::assertStringContainsString('do not invent personal motives or evidence', $rendered);
        self::assertSame('human_required', $context['interaction']['authority_bearing_decisions']);
    }

    public function testContextProjectsInvestPolicyWithoutGrantingFollowUpAuthority(): void
    {
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'workflow' => [
                'future_work' => [
                    'mode' => 'invest',
                    'max_follow_up_slices' => 2,
                ],
            ],
        ], JSON_THROW_ON_ERROR));

        $context = (new WorkflowContextCommand($this->root))->build('ABC-123', 120, 12000);
        $rendered = implode("\n", $context['lines']);

        self::assertSame([
            'mode' => 'invest',
            'max_follow_up_slices' => 2,
            'current_contract_scope_expansion' => 'forbidden',
            'follow_up_authority' => 'separate_contract_required',
            'follow_up_task_identity' => [
                'source' => 'card_owner',
                'command' => 'agent-loop board card create --generate-id --title <title> --format=json',
                'rule' => 'use the card ID in the create result unchanged as the follow-up task id; never derive it from the board maximum',
            ],
        ], $context['future_work']);
        self::assertStringContainsString(
            'Future work: invest; after the current task completes, permit bounded future-work reflection and preparation of up to 2 separate follow-up candidate slice(s). Never widen the current Contract; follow-up execution requires separate Contract authority. Create each candidate\'s card with `agent-loop board card create --generate-id --title <title> --format=json` and use the returned card ID unchanged as its task id; never derive an ID from the board\'s highest number.',
            $rendered,
        );
    }

    public function testOnlyInvestModeProjectsTheOwnerGeneratedFollowUpIdentity(): void
    {
        foreach (['focus', 'discover'] as $mode) {
            file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
                'workflow' => ['future_work' => ['mode' => $mode, 'max_follow_up_slices' => 2]],
            ], JSON_THROW_ON_ERROR));

            $context = (new WorkflowContextCommand($this->root))->build('ABC-123', 120, 12000);

            self::assertArrayNotHasKey('follow_up_task_identity', $context['future_work'], $mode);
            self::assertStringNotContainsString('--generate-id', implode("\n", $context['lines']), $mode);
        }
    }

    public function testRepositoryDiscoverPolicyProjectsWithoutFollowUpPreparationAuthority(): void
    {
        $repositoryConfig = json_decode(
            (string) file_get_contents(dirname(__DIR__) . '/.agent-loop/init.json'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($repositoryConfig);
        self::assertSame('discover', $repositoryConfig['workflow']['future_work']['mode'] ?? null);
        self::assertArrayNotHasKey('max_follow_up_slices', $repositoryConfig['workflow']['future_work']);

        file_put_contents(
            $this->root . '/.agent-loop/init.json',
            json_encode($repositoryConfig, JSON_THROW_ON_ERROR),
        );
        $context = (new WorkflowContextCommand($this->root))->build('ABC-123', 120, 12000);
        $rendered = implode("\n", $context['lines']);

        self::assertSame([
            'mode' => 'discover',
            'max_follow_up_slices' => 1,
            'current_contract_scope_expansion' => 'forbidden',
            'follow_up_authority' => 'separate_contract_required',
        ], $context['future_work']);
        self::assertStringContainsString(
            'Future work: discover; after the current task completes, permit one bounded future-work reflection but do not prepare or execute follow-up work. Never widen the current Contract; follow-up execution requires separate Contract authority.',
            $rendered,
        );
        self::assertStringNotContainsString('--generate-id', $rendered);
    }

    /**
     * Release gate: the projected command is only truthful once the installed agent-kanban ships the generator.
     * Red until composer.json requires a release that contains it.
     */
    public function testInstalledKanbanProvidesTheGeneratorTheInvestProjectionNames(): void
    {
        self::assertTrue(
            class_exists(\voku\AgentKanban\Domain\CardIdGenerator::class),
            'future_work.follow_up_task_identity names `board card create --generate-id`; require the agent-kanban release that provides CardIdGenerator.',
        );
    }

    public function testContextProjectsCanonicalLifecycleAuthority(): void
    {
        $context = (new WorkflowContextCommand($this->root))->build('ABC-123', 120, 12000);
        $rendered = implode("\n", $context['lines']);

        self::assertStringContainsString('Lifecycle authority (agent-loop):', $rendered);
        self::assertStringContainsString('State: incomplete', $rendered);
        self::assertStringContainsString('Next kind: command', $rendered);
        self::assertStringContainsString('Next: agent-loop enter ABC-123', $rendered);
    }

    public function testContextBudgetPreservesLifecycleAuthorityUnderPressure(): void
    {
        $budget = new WorkflowContextBudget(4, 1000);
        $budget->add('authority', 'State: incomplete');
        $budget->add('authority', 'Next kind: command');
        $budget->add('authority', 'Next: agent-loop enter ABC-123');
        $budget->add('candidate_context', 'expanded candidate');
        $budget->add('candidate_navigation', 'ranked navigation lead');
        $budget->finish();

        self::assertContains('State: incomplete', $budget->lines());
        self::assertContains('Next kind: command', $budget->lines());
        self::assertContains('Next: agent-loop enter ABC-123', $budget->lines());
        self::assertNotContains('expanded candidate', $budget->lines());
        self::assertNotContains('ranked navigation lead', $budget->lines());
    }

    public function testContextReprojectsFreshLifecycleAuthorityAfterRunPreparation(): void
    {
        $before = (new WorkflowContextCommand($this->root))->build('ABC-123', 120, 12000);
        $beforeManifest = (new RunManifestProjector($this->root))->project('ABC-123');
        $contracts = new TaskContractStore($this->root);
        $contract = $contracts->find('ABC-123');
        self::assertNotNull($contract);
        $sessions = new SessionStore();
        $session = $sessions->load($this->root . '/.agent-loop/sessions', $this->sessionId());

        ManualProfileLifecycleFixture::run($this->root, $contract, $session, $this->root . '/.agent-loop/learning');

        $after = (new WorkflowContextCommand($this->root))->build('ABC-123', 120, 12000);
        $afterManifest = (new RunManifestProjector($this->root))->project('ABC-123');
        $afterRendered = implode("\n", $after['lines']);

        self::assertNotSame($beforeManifest->runId, $afterManifest->runId);
        self::assertNotSame($beforeManifest->nextAction, $afterManifest->nextAction);
        self::assertStringContainsString('State: ' . $afterManifest->state, $afterRendered);
        self::assertStringContainsString('Next kind: ' . $afterManifest->nextActionKind, $afterRendered);
        self::assertStringContainsString('Next: ' . $afterManifest->nextAction, $afterRendered);
        self::assertStringNotContainsString('Next: ' . $beforeManifest->nextAction, $afterRendered);
    }

    public function testContextBudgetHasClosedAuthorityByteBoundaries(): void
    {
        $authority = [
            'State: incomplete',
            'Next kind: command',
            'Next: agent-loop enter ABC-123',
        ];
        $authorityBytes = array_sum(array_map(static fn (string $line): int => strlen($line) + 1, $authority));

        $under = new WorkflowContextBudget(3, $authorityBytes - 1);
        $under->add('authority', $authority[0]);
        $under->add('authority', $authority[1]);
        $this->expectException(RuntimeException::class);
        $under->add('authority', $authority[2]);
    }

    public function testContextBudgetPreservesExactAuthorityAndFitsCandidateAtExactRemainder(): void
    {
        $authority = [
            'State: incomplete',
            'Next kind: command',
            'Next: agent-loop enter ABC-123',
        ];
        $authorityBytes = array_sum(array_map(static fn (string $line): int => strlen($line) + 1, $authority));
        $candidate = 'candidate context';
        $candidateBytes = strlen($candidate) + 1;

        $exact = new WorkflowContextBudget(3, $authorityBytes);
        foreach ($authority as $line) {
            $exact->add('authority', $line);
        }
        $exact->finish();
        self::assertSame($authority, $exact->lines());

        $withCandidate = new WorkflowContextBudget(4, $authorityBytes + $candidateBytes);
        foreach ($authority as $line) {
            $withCandidate->add('authority', $line);
        }
        $withCandidate->add('candidate_context', $candidate);
        $withCandidate->finish();

        self::assertSame([...$authority, $candidate], $withCandidate->lines());
    }

    public function testCandidatePruningDoesNotChangeProjectedAuthority(): void
    {
        $authority = [
            'State: incomplete',
            'Next kind: command',
            'Next: agent-loop enter ABC-123',
        ];
        $authorityBytes = array_sum(array_map(static fn (string $line): int => strlen($line) + 1, $authority));
        $omission = 'Omitted: 1 additional candidate_context';
        $budgetBytes = $authorityBytes + strlen($omission) + 1;

        $withoutCandidate = new WorkflowContextBudget(4, $budgetBytes);
        foreach ($authority as $line) {
            $withoutCandidate->add('authority', $line);
        }
        $withoutCandidate->finish();

        $withCandidate = new WorkflowContextBudget(4, $budgetBytes);
        foreach ($authority as $line) {
            $withCandidate->add('authority', $line);
        }
        $withCandidate->add('candidate_context', str_repeat('unverified candidate ', 20));
        $withCandidate->finish();

        self::assertSame(
            $authority,
            array_values(array_filter($withoutCandidate->lines(), static fn (string $line): bool => in_array($line, $authority, true))),
        );
        self::assertSame(
            $authority,
            array_values(array_filter($withCandidate->lines(), static fn (string $line): bool => in_array($line, $authority, true))),
        );
        self::assertSame(1, $withCandidate->omitted()['candidate_context'] ?? 0);
        foreach ($withCandidate->lines() as $line) {
            self::assertStringNotContainsString('unverified candidate', $line);
        }
    }

    public function testContextReportsOmissionsAndMissingMap(): void
    {
        unlink($this->root . '/.agent-loop/map/php-symbols.json');
        // 640 bytes: the smallest round budget that still holds the protected Git actions line (#1656) beside the
        // skip and omission lines; Contract content is still omitted, which is what this test checks.
        $context = (new WorkflowContextCommand($this->root))->build('ABC-123', 12, 640);

        self::assertNotEmpty($context['omitted']);
        self::assertContains('agent-map: index missing (.agent-loop/map/php-symbols.json)', $context['skipped']);
        $rendered = implode("\n", $context['lines']);
        self::assertStringContainsString('[SKIP] agent-map: index missing', $rendered);
        self::assertSame(1, substr_count($rendered, '[SKIP] agent-map: index missing'));
    }

    public function testContextReadsFileSectionWhenRelationCompanionIsUnavailable(): void
    {
        $index = $this->root . '/.agent-loop/map/php-symbols.json';
        $relations = MapArtifactPaths::relationsFileFor($index);
        self::assertFileExists($relations);
        unlink($relations);

        $context = (new WorkflowContextCommand($this->root))->build('ABC-123', 120, 12000);

        self::assertStringContainsString('Demo\\Foo', implode("\n", $context['lines']));
        self::assertNotContains('agent-map: index invalid (.agent-loop/map/php-symbols.json)', $context['skipped']);
    }

    public function testContextUsesNavigationFactsFromRecallBundleBeforeLegacyMap(): void
    {
        file_put_contents($this->root . '/.agent-loop/recall/ABC-123/facts.json', json_encode([
            'schema_version' => '1.0',
            'bundle_sha256' => hash('sha256', 'bundle-test'),
            'facts' => [[
                'id' => 'map.file.src/Foo.php',
                'type' => 'navigation',
                'authority' => 'derived_navigation',
                'source_ref' => '.agent-loop/map/php-symbols.json',
                'scope' => ['src/Foo.php'],
                'payload' => [
                    'path' => 'src/Foo.php',
                    'symbols' => [[
                        'fqn' => 'Demo\\BundleFoo',
                        'kind' => 'class',
                        'line_start' => 7,
                        'line_end' => 9,
                    ]],
                ],
                'conflict_key' => null,
            ]],
        ], JSON_THROW_ON_ERROR));
        unlink($this->root . '/.agent-loop/map/php-symbols.json');

        $context = (new WorkflowContextCommand($this->root))->build('ABC-123', 120, 12000);

        self::assertStringContainsString('Demo\\BundleFoo — src/Foo.php:7', implode("\n", $context['lines']));
        self::assertNotContains('agent-map: index missing (.agent-loop/map/php-symbols.json)', $context['skipped']);
    }

    public function testContextProjectsMethodsFromCompiledRecallNavigationFacts(): void
    {
        file_put_contents($this->root . '/.agent-loop/recall/ABC-123/facts.json', json_encode([
            'schema_version' => '1.0',
            'bundle_sha256' => hash('sha256', 'bundle-test'),
            'facts' => [[
                'id' => 'map.file.src/Foo.php',
                'type' => 'navigation',
                'authority' => 'derived_navigation',
                'source_ref' => '.agent-loop/map/php-symbols.json',
                'scope' => ['src/Foo.php'],
                'payload' => [
                    'path' => 'src/Foo.php',
                    'symbols' => [[
                        'name' => 'BundleFoo',
                        'fqn' => 'Demo\\BundleFoo',
                        'kind' => 'class',
                        'line_start' => 7,
                        'line_end' => 20,
                        'methods' => [[
                            'name' => 'doWork',
                            'line_start' => 12,
                            'line_end' => 18,
                        ]],
                    ]],
                ],
                'conflict_key' => null,
            ]],
        ], JSON_THROW_ON_ERROR));
        unlink($this->root . '/.agent-loop/map/php-symbols.json');

        $context = (new WorkflowContextCommand($this->root))->build('ABC-123', 120, 12000);
        $lines = implode("\n", $context['lines']);

        self::assertStringContainsString('Demo\\BundleFoo — src/Foo.php:7', $lines);
        self::assertStringContainsString('BundleFoo::doWork() — src/Foo.php:12', $lines);
    }

    public function testContextRendersSmallKanbanFactWithoutReadingBoardAgain(): void
    {
        file_put_contents($this->root . '/.agent-loop/recall/ABC-123/facts.json', json_encode([
            'schema_version' => '1.0',
            'bundle_sha256' => hash('sha256', 'bundle-test'),
            'facts' => [[
                'id' => 'kanban.ABC-123',
                'type' => 'kanban',
                'authority' => 'kanban_board',
                'source_ref' => '.agent-loop/todo/cards/ABC-123.md',
                'scope' => ['src/Foo.php'],
                'payload' => [
                    'card' => [
                        'title' => 'Keep the context bounded',
                        'lane' => 'READY',
                        'status' => 'Selected',
                        'next_action' => 'Inspect the sealed facts.',
                    ],
                ],
                'conflict_key' => 'kanban:ABC-123',
            ]],
        ], JSON_THROW_ON_ERROR));

        $context = (new WorkflowContextCommand($this->root))->build('ABC-123', 120, 12000);

        self::assertStringContainsString('Keep the context bounded (READY / Selected)', implode("\n", $context['lines']));
        self::assertStringContainsString('Next: Inspect the sealed facts.', implode("\n", $context['lines']));
    }

    public function testContextBudgetPrefersContractObligationsOverUnverifiedCandidates(): void
    {
        $budget = new WorkflowContextBudget(3, 1000);
        $budget->add('acceptance', 'Required outcome');
        $budget->add('candidate_navigation', 'ranked lead');
        $budget->add('candidate_context', 'expanded candidate');
        $budget->add('validation', 'composer test');
        $budget->finish();

        self::assertContains('Required outcome', $budget->lines());
        self::assertContains('composer test', $budget->lines());
        self::assertNotContains('ranked lead', $budget->lines());
        self::assertNotContains('expanded candidate', $budget->lines());
        self::assertSame(1, $budget->omitted()['candidate_navigation'] ?? 0);
        self::assertSame(1, $budget->omitted()['candidate_context'] ?? 0);
        self::assertStringContainsString('Omitted:', implode("\n", $budget->lines()));
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $path . '/' . $entry;
            is_dir($full) ? $this->removeDirectory($full) : unlink($full);
        }
        rmdir($path);
    }

    private function sessionId(): string
    {
        $directories = glob($this->root . '/.agent-loop/sessions/*', GLOB_ONLYDIR) ?: [];
        if ($directories === []) {
            self::fail('Expected the context fixture to contain one session.');
        }

        return basename($directories[0]);
    }
}
