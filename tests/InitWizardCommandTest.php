<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Execution\ReviewerCatalog;
use voku\AgentLoop\Init\InitPlanCommand;
use voku\AgentLoop\Init\InitWizardCommand;
use voku\AgentLoop\Workflow\WorkflowPresentationLanguage;

/** @internal */
final class InitWizardCommandTest extends TestCase
{
    private const array ENVIRONMENT = ['AGENT_LOOP_HOST_SESSION_ID', 'CLAUDE_CODE_SESSION_ID', 'AGENT_LOOP_INTERACTION_DIR'];

    private const array REVIEW_IDS = ['review.attention_every_changes_required', 'review.reviewers', 'review.required_reviewers'];
    private const array INTERACTION_IDS = ['interaction.human_explanations', 'interaction.decision_presentation'];
    private const array GIT_ACTION_IDS = ['git_actions.commit', 'git_actions.push', 'git_actions.pull_request', 'git_actions.merge'];

    private string $root;

    private string $preferences;

    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-setup-wizard-' . bin2hex(random_bytes(6));
        $this->preferences = $this->root . '-preferences';
        mkdir($this->root, 0o775, true);
        mkdir($this->preferences, 0o775, true);
        foreach (self::ENVIRONMENT as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
        putenv('AGENT_LOOP_INTERACTION_DIR=' . $this->preferences);
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        $this->removeTree($this->root);
        $this->removeTree($this->preferences);
    }

    public function testTheSameEvidenceAndAnswersGiveByteIdenticalOutputWithStableQuestionOrder(): void
    {
        $this->writePhpProject();
        $answers = $this->answersFile(['prompting.language' => 'de', 'map.paths' => ['src']]);

        [$firstExit, $first] = $this->runWizard(['--answers=' . $answers]);
        [$secondExit, $second] = $this->runWizard(['--answers=' . $answers]);

        self::assertSame(0, $firstExit);
        self::assertSame(0, $secondExit);
        self::assertSame($first, $second);
        $payload = json_decode($first, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(InitWizardCommand::SCHEMA, $payload['schema']);
        self::assertSame(15, $payload['version']);
        foreach ($payload['questions'] as $question) {
            self::assertNotSame('', $question['consequence']);
        }
        $order = array_merge(array_column($payload['questions'], 'order', 'id'), array_column($payload['skipped'], 'order', 'id'));
        asort($order);
        self::assertSame(InitWizardCommand::QUESTION_IDS, array_keys($order), 'Asked and skipped questions keep their fixed positions.');
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop', 'The wizard writes nothing.');
    }

    public function testAnAnswersRunListsTheAskedQuestionsItLeavesOpen(): void
    {
        $this->writePhpProject();
        $wizard = new InitWizardCommand($this->root);
        $asked = array_column($wizard->inspect()['questions'], 'id');

        // Walk the step protocol to its end, as a host does: every asked question gets an answer.
        $answers = [];
        for ($step = $wizard->next($answers); $step['step'] !== null; $step = $wizard->next($answers)) {
            $allowed = $step['step']['allowed_actions'];
            $answers[$step['step']['id']] = ['action' => in_array('skip', $allowed, true) ? 'skip' : (in_array('recommended', $allowed, true) ? 'recommended' : 'keep')];
        }
        self::assertSame($asked, array_keys($answers));
        self::assertSame([], $step['unanswered']);
        self::assertSame([], $wizard->inspect($answers)['unanswered']);

        // A host that leaves the step protocol one question early gets a result that names the open one.
        $last = array_key_last($answers);
        unset($answers[$last]);
        self::assertSame([$last], $wizard->inspect($answers)['unanswered']);

        // Open questions are listed in contract order; an empty answers file leaves every asked question open.
        self::assertSame(array_values(array_diff($asked, ['map.paths'])), $wizard->inspect(['map.paths' => ['src']])['unanswered']);
        [$exit, $output] = $this->runWizard(['--answers=' . $this->answersFile([])]);
        self::assertSame(0, $exit);
        self::assertSame($asked, json_decode($output, true, 512, JSON_THROW_ON_ERROR)['unanswered']);
    }

    public function testPhpOnlyProjectAsksComposerChecksAndSkipsPackageChecks(): void
    {
        $this->writePhpProject();

        $wizard = (new InitWizardCommand($this->root))->inspect();

        self::assertSame(['map.languages', 'map.paths', 'checks.composer_scripts', 'prompting.language', 'personal.language', 'agent_skills.optional', ...self::REVIEW_IDS, ...self::INTERACTION_IDS, ...self::GIT_ACTION_IDS, 'planning.prose_review_profile', 'planning.blindspot_policy', 'prompting.blindspots.tone', 'workflow.future_work.mode', 'contract.interview', 'contract.workspace', 'contract.validation', 'workflow.future_work.max_follow_up_slices', 'contract.interview_context', 'contract.focused_test_paths', 'runtime.container', 'project.advanced', 'contract.approval'], array_column($wizard['questions'], 'id'));
        self::assertSame([['id' => 'checks.package_scripts', 'order' => 4, 'reason' => 'no package.json'], ['id' => 'checks.project_checks', 'order' => 5, 'reason' => 'no further checks found']], $wizard['skipped']);
        $questions = array_column($wizard['questions'], null, 'id');
        self::assertSame(['php'], $questions['map.languages']['default']);
        self::assertSame(['src'], $questions['map.paths']['default']);
        self::assertSame(['test'], $questions['checks.composer_scripts']['options'], 'Only declared validation-like script names are offered.');
        self::assertSame([], $questions['checks.composer_scripts']['default'], 'Checks are opt-in.');
        self::assertSame('en', $questions['prompting.language']['current']);
        self::assertSame('inherit', $questions['personal.language']['current']);
        self::assertSame('personal', $questions['personal.language']['applies_to']);
        self::assertSame('not_authorized', $wizard['execution']);
    }

    public function testJavaScriptOnlyProjectAsksPackageChecksAndProposesTypescript(): void
    {
        $this->writeJavaScriptProject();

        $wizard = (new InitWizardCommand($this->root))->inspect();

        self::assertSame([['id' => 'checks.composer_scripts', 'order' => 3, 'reason' => 'no composer.json'], ['id' => 'checks.project_checks', 'order' => 5, 'reason' => 'no further checks found']], $wizard['skipped']);
        $questions = array_column($wizard['questions'], null, 'id');
        self::assertSame(['typescript'], $questions['map.languages']['default']);
        self::assertSame(['lib'], $questions['map.paths']['default']);
        self::assertSame(['lint', 'test'], $questions['checks.package_scripts']['options']);
    }

    public function testPolyglotProjectAsksBothCheckQuestionsAndProposesBothLanguages(): void
    {
        $this->writePhpProject();
        $this->writeJavaScriptProject();

        $wizard = (new InitWizardCommand($this->root))->inspect();

        self::assertSame(['checks.project_checks'], array_column($wizard['skipped'], 'id'));
        $questions = array_column($wizard['questions'], null, 'id');
        self::assertSame(['php', 'typescript'], $questions['map.languages']['default']);
        self::assertSame(['src', 'lib'], $questions['map.paths']['default']);
        self::assertSame(['test'], $questions['checks.composer_scripts']['options']);
        self::assertSame(['lint', 'test'], $questions['checks.package_scripts']['options']);
    }

    public function testEmptyProjectKeepsCoreQuestionsAndReportsMissingEvidence(): void
    {
        $wizard = (new InitWizardCommand($this->root))->inspect();

        self::assertSame(['map.languages', 'map.paths', 'prompting.language', 'personal.language', 'agent_skills.optional', ...self::REVIEW_IDS, ...self::INTERACTION_IDS, ...self::GIT_ACTION_IDS, 'planning.prose_review_profile', 'planning.blindspot_policy', 'prompting.blindspots.tone', 'workflow.future_work.mode', 'contract.interview', 'contract.workspace', 'contract.validation', 'workflow.future_work.max_follow_up_slices', 'contract.interview_context', 'contract.focused_test_paths', 'runtime.container', 'project.advanced', 'contract.approval'], array_column($wizard['questions'], 'id'));
        self::assertSame(['no composer.json', 'no package.json', 'no further checks found'], array_column($wizard['skipped'], 'reason'));
        $questions = array_column($wizard['questions'], null, 'id');
        self::assertSame([], $questions['map.paths']['default']);
        self::assertSame('no_evidence', $questions['map.paths']['default_source']);
    }

    public function testPersistedMapPathsAreShownAndChangedOnlyAsAReviewedFragment(): void
    {
        $this->writePhpProject();
        mkdir($this->root . '/tests', 0o775, true);
        mkdir($this->root . '/.agent-loop', 0o775, true);
        $configPath = $this->root . '/.agent-loop/init.json';
        file_put_contents($configPath, '{"map":{"paths":["src"]}}');

        $wizard = new InitWizardCommand($this->root);
        $question = array_column($wizard->inspect()['questions'], null, 'id')['map.paths'];
        self::assertSame(['src'], $question['current']);
        self::assertSame('.agent-loop/init.json', $question['current_source']);

        $proposal = $wizard->inspect(['map.paths' => ['src', 'tests']]);

        self::assertSame([[
            'id' => 'map.paths',
            'target' => '.agent-loop/init.json',
            'pointer' => '/map/paths',
            'before' => ['src'],
            'before_source' => '.agent-loop/init.json',
            'after' => ['src', 'tests'],
            'apply' => ['status' => 'manual_review', 'fragment' => ['map' => ['paths' => ['src', 'tests']]]],
            'requires_confirmation' => true,
        ]], $proposal['changes']);
        self::assertSame('{"map":{"paths":["src"]}}', file_get_contents($configPath), 'The wizard proposes but never writes init.json.');
        self::assertSame([], $proposal['file_changes']);
    }

    public function testAnExplicitAnswerEqualToTheDefaultIsPinnedWhileKeepAndRecommendedFollowIt(): void
    {
        $this->writePhpProject();
        $wizard = new InitWizardCommand($this->root);
        $defaults = [
            'map.languages' => ['php'],
            'prompting.language' => 'en',
            'interaction.human_explanations' => 'ask',
            'git_actions.push' => 'denied',
        ];

        // Default: each value equals what is in force, but only a default supplies it, so the choice is stored (#1632).
        $pinned = $wizard->inspect([...$defaults, 'personal.language' => 'inherit']);
        self::assertSame(['map.languages', 'prompting.language', 'interaction.human_explanations', 'git_actions.push'], array_column($pinned['changes'], 'id'));
        foreach ($pinned['changes'] as $change) {
            self::assertSame($defaults[$change['id']], $change['after'], $change['id']);
        }
        self::assertSame(['not_configured', 'agent-loop default', 'agent-loop default', 'host_policy.publication=projected'], array_column($pinned['changes'], 'before_source'));
        self::assertSame(['status' => 'manual_review', 'fragment' => ['prompting' => ['language' => 'en']]], $pinned['changes'][1]['apply'], 'setup apply would store nothing for a language equal to the default.');

        // keep and recommended on a default keep following it: nothing is proposed.
        $following = $wizard->inspect([
            'map.languages' => ['action' => 'recommended'],
            'prompting.language' => ['action' => 'keep'],
            'interaction.human_explanations' => ['action' => 'keep'],
            'git_actions.push' => ['action' => 'recommended'],
        ]);
        self::assertSame([], $following['changes']);
        self::assertSame([], $following['file_changes']);

        // Unchanged: the same values already stored propose nothing.
        $this->writeConfig(['map' => ['languages' => ['php']], 'prompting' => ['language' => 'en'], 'interaction' => ['human_explanations' => 'ask'], 'git_actions' => ['push' => 'denied']]);
        $stored = (new InitWizardCommand($this->root))->inspect($defaults);
        self::assertSame([], $stored['changes']);

        // Changed: a different value is proposed, as before.
        self::assertSame(['git_actions.push'], array_column((new InitWizardCommand($this->root))->inspect(['git_actions.push' => 'ask'])['changes'], 'id'));
    }

    public function testProjectLanguageChangeRoutesToTheEvidenceGuardedApplyCommand(): void
    {
        $this->writePhpProject();
        $withoutState = (new InitWizardCommand($this->root))->inspect(['prompting.language' => 'de-DE'])['changes'][0]['apply'];
        self::assertSame('prerequisite_required', $withoutState['status']);
        self::assertStringContainsString('setup scaffold', $withoutState['prerequisite']);
        self::assertArrayNotHasKey('command', $withoutState, 'A digest computed before scaffolding would be stale once the prerequisite is followed.');
        ob_start();
        $scaffold = (new Dispatcher($this->root))->run(['agent-loop', 'setup', 'scaffold', '--prefix=TST']);
        ob_end_clean();
        self::assertSame(0, $scaffold);

        $wizard = (new InitWizardCommand($this->root))->inspect(['prompting.language' => 'de-DE', 'checks.composer_scripts' => ['test']]);

        $digest = (new InitPlanCommand($this->root))->inspect('de-de')['evidence_sha256'];
        self::assertSame([[
            'id' => 'prompting.language',
            'target' => '.agent-loop/init.json',
            'pointer' => '/prompting/language',
            'before' => 'en',
            'before_source' => array_column($wizard['questions'], null, 'id')['prompting.language']['current_source'],
            'after' => 'de-de',
            'apply' => [
                'status' => 'supported',
                'preview' => 'vendor/bin/agent-loop setup apply --language=de-de --evidence-sha256=' . $digest . ' --accept=prompting.language --dry-run',
                'command' => 'vendor/bin/agent-loop setup apply --language=de-de --evidence-sha256=' . $digest . ' --accept=prompting.language --yes',
            ],
            'requires_confirmation' => true,
        ]], $wizard['changes']);
        self::assertSame('not_authorized', $wizard['validation_candidates'][0]['execution']);
        self::assertSame('test', $wizard['validation_candidates'][0]['script']);

        $dispatcher = new Dispatcher($this->root);
        ob_start();
        $exit = $dispatcher->run(['agent-loop', 'setup', 'apply', '--language=de-de', '--evidence-sha256=' . $digest, '--accept=prompting.language', '--yes']);
        ob_end_clean();
        self::assertSame(0, $exit, 'The reported command is accepted by the existing writer.');
        self::assertSame([], (new InitWizardCommand($this->root))->inspect(['prompting.language' => 'de-de'])['changes'], 'A rerun after applying reports nothing left to change.');
    }

    public function testTwoUsersKeepDifferentPersonalLanguagesAcrossSessionsWithoutTouchingProjectConfig(): void
    {
        $this->writePhpProject();
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', "{\n  \"prompting\": {\"language\": \"en\"}\n}\n");
        $configBefore = file_get_contents($this->root . '/.agent-loop/init.json');
        // Each user has their own state directory; the default language lives there.
        $anna = $this->preferences . '/anna';
        $ben = $this->preferences . '/ben';
        foreach (['anna' => $anna, 'ben' => $ben] as $user => $directory) {
            putenv('AGENT_LOOP_INTERACTION_DIR=' . $directory);
            self::assertSame(0, $this->dispatch(['workflow', 'interaction', 'session-' . $user . '-1', 'collaborative']));
        }

        putenv('AGENT_LOOP_INTERACTION_DIR=' . $anna);
        putenv('AGENT_LOOP_HOST_SESSION_ID=session-anna-1');
        $change = (new InitWizardCommand($this->root))->inspect(['personal.language' => 'de'])['changes'][0];
        self::assertSame('user_default_language', $change['target']);
        self::assertSame(['inherit', 'de'], [$change['before'], $change['after']]);
        self::assertSame('vendor/bin/agent-loop workflow interaction --default-language=de', $change['apply']['command']);
        self::assertSame(0, $this->dispatch(['workflow', 'interaction', '--default-language=de']), 'The reported command is accepted by the preference owner.');

        putenv('AGENT_LOOP_HOST_SESSION_ID=session-anna-2');
        $fresh = array_column((new InitWizardCommand($this->root))->inspect()['questions'], null, 'id')['personal.language'];
        self::assertSame(['de', 'user_default'], [$fresh['current'], $fresh['current_source']], 'A fresh session of the same user keeps the default language.');
        self::assertSame('de', WorkflowPresentationLanguage::resolve($this->root)->language);
        self::assertSame([], (new InitWizardCommand($this->root))->inspect(['personal.language' => 'de'])['changes'], 'A rerun after applying reports nothing left to change.');

        putenv('AGENT_LOOP_INTERACTION_DIR=' . $ben);
        putenv('AGENT_LOOP_HOST_SESSION_ID=session-ben-2');
        $other = array_column((new InitWizardCommand($this->root))->inspect()['questions'], null, 'id')['personal.language'];
        self::assertSame(['inherit', 'project_language'], [$other['current'], $other['current_source']], "Another user's preference is unaffected.");
        self::assertSame($configBefore, file_get_contents($this->root . '/.agent-loop/init.json'));

        putenv('AGENT_LOOP_INTERACTION_DIR=' . $this->preferences . '/carl');
        $withoutDefault = (new InitWizardCommand($this->root))->inspect(['personal.language' => 'fr'])['changes'][0]['apply'];
        self::assertSame('prerequisite_required', $withoutDefault['status'], 'The default language needs a shared default mode first.');
        self::assertStringContainsString("vendor/bin/agent-loop workflow interaction 'session-ben-2' <collaborative|autonomous> first", $withoutDefault['prerequisite']);
        self::assertSame('vendor/bin/agent-loop workflow interaction --default-language=fr', $withoutDefault['then']);
        self::assertArrayNotHasKey('command', $withoutDefault);
    }

    public function testUnknownSkippedOrInvalidAnswersFailExplicitly(): void
    {
        $this->writePhpProject();
        $cases = [
            ['nope' => 'x'],
            ['checks.package_scripts' => ['test']],
            ['map.languages' => ['cobol']],
            ['map.languages' => []],
            ['map.paths' => ['../outside']],
            ['map.paths' => ['missing']],
            ['prompting.language' => 'DE_de'],
            ['checks.composer_scripts' => ['ci']],
        ];
        foreach ($cases as $answers) {
            [$exit, $stdout, $stderr] = $this->runWizard(['--answers=' . $this->answersFile($answers)]);
            self::assertSame(1, $exit, json_encode($answers, JSON_THROW_ON_ERROR));
            self::assertSame('', $stdout);
            self::assertStringStartsWith('[FAIL] setup wizard: ', $stderr);
        }

        [$emptyExit, $emptyAnswers] = $this->runWizard(['--answers=' . $this->answersFile([])]);
        self::assertSame(0, $emptyExit);
        self::assertStringContainsString('"answers": {}', $emptyAnswers, 'answers is always a JSON object.');

        file_put_contents($this->root . '/bad.json', '{"answers": {}}');
        self::assertSame(1, $this->runWizard(['--answers=' . $this->root . '/bad.json'])[0], 'An unversioned answers file is refused.');
        self::assertSame(1, $this->runWizard(['--answers=' . $this->root . '/missing.json'])[0]);
        self::assertSame(1, $this->runWizard(['--format=text'])[0]);
    }

    public function testMapBuildCommandKeepsConfiguredLanguagesAndQuotesItsValues(): void
    {
        $this->writePhpProject();
        $this->writeJavaScriptProject();
        file_put_contents($this->root . '/tsconfig.json', '{}');
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', '{"map": {"languages": ["php"]}}');

        $configured = (new InitWizardCommand($this->root))->inspect(['map.paths' => ['src']]);
        self::assertSame("vendor/bin/agent-loop map build --paths='src'", $configured['next_actions'][0]['command'], 'An unanswered language question must not override init.json.');
        self::assertSame(['map.paths'], array_column($configured['changes'], 'id'));
        self::assertSame(['map' => ['paths' => ['src']]], $configured['changes'][0]['apply']['fragment']);

        $answered = (new InitWizardCommand($this->root))->inspect(['map.paths' => ['src', 'lib'], 'map.languages' => ['typescript', 'php']]);
        self::assertSame("vendor/bin/agent-loop map build --paths='src,lib' --languages='php,typescript'", $answered['next_actions'][0]['command']);

        file_put_contents($this->root . '/.agent-loop/init.json', '{"map": {"languages": ["php", "typescript"]}}');
        $narrowed = (new InitWizardCommand($this->root))->inspect(['map.paths' => ['src'], 'map.languages' => ['php']]);
        self::assertSame("vendor/bin/agent-loop map build --paths='src' --languages='php'", $narrowed['next_actions'][0]['command'], 'Narrowing must be explicit; map build would otherwise add the configured languages.');
    }

    /**
     * The emitted command is executed, not only compared as a string: it must
     * build a PHPStan-backed map of the answered scope (#1217 item 2).
     */
    public function testTheEmittedMapBuildCommandBuildsAPhpStanBackedMap(): void
    {
        $package = dirname(__DIR__);
        if (!is_file($package . '/vendor/phpstan/phpstan/phpstan.phar')) {
            self::markTestSkipped('phpstan/phpstan is not installed.');
        }
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/tests', 0o775, true);
        file_put_contents($this->root . '/composer.json', json_encode(['autoload' => ['psr-4' => ['Fixture\\' => 'src/']]], JSON_THROW_ON_ERROR));
        file_put_contents($this->root . '/src/Contract.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace Fixture;\n\nfinal class Contract\n{\n    public function __construct(public ?string \$baseCommit = null)\n    {\n    }\n}\n");
        file_put_contents($this->root . '/src/Store.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace Fixture;\n\nfinal class Store\n{\n    public function create(string \$base): Contract\n    {\n        return new Contract(\$base);\n    }\n}\n");
        file_put_contents($this->root . '/tests/StoreTest.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace Fixture;\n\nfinal class StoreTest\n{\n    public function run(): ?string\n    {\n        return (new Store())->create('x')->baseCommit;\n    }\n}\n");

        $result = (new InitWizardCommand($this->root))->inspect(['map.paths' => ['src', 'tests']]);
        $command = $result['next_actions'][0]['command'];
        self::assertSame("vendor/bin/agent-loop map build --paths='src,tests'", $command);

        // The fixture has no vendor/, so run this package's CLI in its place.
        $executable = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($package . '/bin/agent-loop');
        self::assertStringStartsWith('vendor/bin/agent-loop ', $command);
        $process = proc_open(
            $executable . substr($command, strlen('vendor/bin/agent-loop')),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
        );
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $stdout . $stderr);
        self::assertStringContainsString('Wrote 3 file(s)', $stdout);

        $symbols = json_decode((string) file_get_contents($this->root . '/.agent-loop/map/php-symbols.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('simple-php-code-parser+phpstan', $symbols['backend']);
        self::assertSame(['src', 'tests'], $symbols['fingerprint']['semantic_scope']['paths']);
        $relations = json_decode((string) file_get_contents($this->root . '/.agent-loop/map/php-relations.json'), true, 512, JSON_THROW_ON_ERROR);
        $resolved = array_values(array_filter(
            $relations['relations'],
            static fn (array $relation): bool => $relation['resolution'] === 'phpstan_resolved'
                && $relation['file'] === 'tests/StoreTest.php',
        ));
        self::assertNotSame([], $resolved, 'The cross-file call and property access are resolved by PHPStan.');
        self::assertContains('property:Fixture\Contract::$baseCommit', array_merge(...array_column($resolved, 'target_ids')));
    }

    public function testPathsOnlyKeepsEffectiveFallbackUntilLanguagesAreAccepted(): void
    {
        $this->writePhpProject();
        $this->writeJavaScriptProject();

        $wizard = new InitWizardCommand($this->root);
        $paths = $wizard->inspect(['map.paths' => ['src', 'lib']]);
        self::assertSame(['map.paths'], array_column($paths['changes'], 'id'));
        self::assertSame("vendor/bin/agent-loop map build --paths='src,lib'", $paths['next_actions'][0]['command']);
        self::assertSame(['php', 'typescript'], array_column($paths['questions'], null, 'id')['map.languages']['default']);

        $accepted = $wizard->inspect(['map.paths' => ['src', 'lib'], 'map.languages' => ['action' => 'recommended']]);
        self::assertSame(['map.languages', 'map.paths'], array_column($accepted['changes'], 'id'));
        self::assertSame(['map' => ['languages' => ['php', 'typescript']]], $accepted['changes'][0]['apply']['fragment']);
        self::assertSame("vendor/bin/agent-loop map build --paths='src,lib' --languages='php,typescript'", $accepted['next_actions'][0]['command']);
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop');
    }

    public function testAnInvalidLanguageDeclarationIsRepairedAndNotTreatedAsPhp(): void
    {
        $this->writePhpProject();
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', '{"map": {"languages": ["php", "cobol"]}}');

        $answered = (new InitWizardCommand($this->root))->inspect(['map.languages' => ['php'], 'map.paths' => ['src']]);
        self::assertSame('invalid_config', $answered['changes'][0]['before_source']);
        self::assertSame(['map' => ['languages' => ['php']]], $answered['changes'][0]['apply']['fragment']);
        self::assertSame("vendor/bin/agent-loop map build --paths='src' --languages='php'", $answered['next_actions'][0]['command'], 'map build refuses an invalid declaration unless --languages is explicit.');

        $unanswered = (new InitWizardCommand($this->root))->inspect(['map.paths' => ['src']]);
        self::assertSame('prerequisite_required', $unanswered['next_actions'][0]['status']);
        self::assertStringContainsString('map.languages', $unanswered['next_actions'][0]['prerequisite']);
        self::assertArrayNotHasKey('command', $unanswered['next_actions'][0]);
        self::assertSame('map.languages', (new InitWizardCommand($this->root))->next(['map.paths' => ['src']])['step']['id']);

        $withLanguage = (new InitWizardCommand($this->root))->inspect(['map.languages' => ['php'], 'prompting.language' => 'de']);
        self::assertSame(['map.languages', 'prompting.language'], array_column($withLanguage['changes'], 'id'), 'The repair is still offered next to the blocked language change.');
        self::assertSame('prerequisite_required', $withLanguage['changes'][1]['apply']['status']);
        self::assertStringContainsString('init.json warnings', $withLanguage['changes'][1]['apply']['prerequisite']);
    }

    public function testAnInvalidPromptingLanguageIsOfferedAsARepairEvenForTheDefault(): void
    {
        $this->writePhpProject();
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', '{"prompting": {"language": "de_DE"}}');

        foreach (['en', ['action' => 'keep'], ['action' => 'recommended'], 'de'] as $answer) {
            $changes = (new InitWizardCommand($this->root))->inspect(['prompting.language' => $answer])['changes'];
            self::assertSame(['prompting.language'], array_column($changes, 'id'), 'Before #1217 an answer equal to the built-in default proposed nothing and the bad tag stayed.');
            self::assertSame('de_DE', $changes[0]['before'], 'The repair names what the file stores, not the built-in default.');
            self::assertSame('invalid_config', $changes[0]['before_source']);
            self::assertSame('manual_review', $changes[0]['apply']['status']);
            self::assertSame(['prompting' => ['language' => $changes[0]['after']]], $changes[0]['apply']['fragment']);
        }

        file_put_contents($this->root . '/.agent-loop/init.json', '{"prompting": {"language": "en"}}');
        self::assertSame([], (new InitWizardCommand($this->root))->inspect(['prompting.language' => 'en'])['changes'], 'A valid tag that matches still proposes nothing.');
    }

    public function testTheNextStepDoesNotCallKeepingAnInvalidPromptingLanguageANoOp(): void
    {
        $this->writePhpProject();
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', '{"prompting": {"language": "de_DE"}}');

        // Answer every earlier question, then read the step a host relays for prompting.language.
        $answered = [];
        do {
            $step = (new InitWizardCommand($this->root))->next($answered)['step'];
            self::assertIsArray($step);
            if ($step['id'] !== 'prompting.language') {
                $answered[$step['id']] = $step['required'] ? ['action' => 'recommended'] : InitWizardCommand::SKIP;
            }
        } while ($step['id'] !== 'prompting.language');
        $effects = array_column($step['actions'], 'effect', 'action');

        self::assertSame($step['consequence'], $effects['keep'], 'Keeping the built-in default repairs init.json, as the answers result proposes.');
        self::assertSame($step['consequence'], $effects['recommended']);

        file_put_contents($this->root . '/.agent-loop/init.json', '{"prompting": {"language": "en"}}');
        $valid = (new InitWizardCommand($this->root))->next($answered)['step'];
        self::assertIsArray($valid);
        self::assertSame('No change.', array_column($valid['actions'], 'effect', 'action')['keep'], 'A valid stored language that is kept still changes nothing.');
    }

    public function testAnUnreadableInitJsonIsReportedAsInvalidNotAsUnconfiguredOrAsItsOwnSource(): void
    {
        $this->writePhpProject();
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', '{"map": {"languages": ["php"]');

        $questions = array_column((new InitWizardCommand($this->root))->inspect()['questions'], null, 'id');

        self::assertSame([null, 'invalid_config'], [$questions['map.languages']['current'], $questions['map.languages']['current_source']]);
        self::assertSame('invalid_config', $questions['prompting.language']['current_source'], 'The language is the built-in default, not a value read from init.json.');

        file_put_contents($this->root . '/.agent-loop/init.json', '{"prompting": {"language": "not a tag"}}');
        $badTag = array_column((new InitWizardCommand($this->root))->inspect()['questions'], null, 'id');
        self::assertSame('invalid_config', $badTag['prompting.language']['current_source']);
        self::assertSame('not_configured', $badTag['map.languages']['current_source']);
    }

    public function testAnUnansweredLanguageQuestionProposesNoLanguagesThatInitJsonWouldNotKeep(): void
    {
        $this->writePhpProject();
        $this->writeJavaScriptProject();
        file_put_contents($this->root . '/tsconfig.json', '{}');

        $result = (new InitWizardCommand($this->root))->inspect(['map.paths' => ['src', 'lib']]);

        self::assertSame(['php', 'typescript'], array_column($result['questions'], null, 'id')['map.languages']['default'], 'The proposal is still the recommendation.');
        self::assertSame("vendor/bin/agent-loop map build --paths='src,lib'", $result['next_actions'][0]['command'], 'Without a map.languages answer the build indexes what a later plain map build indexes.');
        self::assertSame(['map.paths'], array_column($result['changes'], 'id'));
        self::assertSame(['map' => ['paths' => ['src', 'lib']]], $result['changes'][0]['apply']['fragment']);
    }

    public function testRepairingAnInvalidLanguageDeclarationShowsTheStoredValueAsBefore(): void
    {
        $this->writePhpProject();
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', '{"map": {"languages": ["php", "cobol"]}}');

        $change = (new InitWizardCommand($this->root))->inspect(['map.languages' => ['php']])['changes'][0];

        self::assertSame(['php', 'cobol'], $change['before']);
        self::assertSame('invalid_config', $change['before_source']);
    }

    public function testAVersionOneAnswersFileThatSetsAPersonalLanguageIsWarnedAbout(): void
    {
        $this->writePhpProject();
        $warning = 'this version 1 answers file sets personal.language';

        [$exit, $stdout] = $this->runWizard(['--answers=' . $this->answersFile(['personal.language' => 'de'], 1)]);
        self::assertSame(0, $exit);
        self::assertStringContainsString($warning, implode("\n", json_decode($stdout, true, 512, JSON_THROW_ON_ERROR)['warnings']));

        // A skipped answer sets nothing, so it needs no warning (#1217).
        foreach ([[['personal.language' => 'de'], 2], [['prompting.language' => 'de'], 1], [['personal.language' => ['action' => 'skip']], 1]] as [$answers, $version]) {
            [, $stdout] = $this->runWizard(['--answers=' . $this->answersFile($answers, $version)]);
            self::assertStringNotContainsString($warning, $stdout);
        }
    }

    public function testMapPathsMustBePlainDirectoriesInsideTheProject(): void
    {
        $this->writePhpProject();
        mkdir($this->root . '/my src', 0o775, true);
        mkdir($this->root . '/.source', 0o775, true);
        symlink(sys_get_temp_dir(), $this->root . '/outside-link');
        foreach (['my src', 'outside-link', 'src;id', '-src'] as $path) {
            [$exit, , $stderr] = $this->runWizard(['--answers=' . $this->answersFile(['map.paths' => [$path]])]);
            self::assertSame(1, $exit, $path);
            self::assertStringContainsString('map.paths is invalid', $stderr);
        }

        [$exit, $stdout, $stderr] = $this->runWizard(['--answers=' . $this->answersFile(['map.paths' => ['.source']])]);
        self::assertSame(0, $exit, $stderr);
        self::assertSame(['.source'], json_decode($stdout, true, 512, JSON_THROW_ON_ERROR)['answers']['map.paths']);
    }

    public function testMapPathsRejectAgentMapDefaultExcludedDirectories(): void
    {
        $this->writePhpProject();
        mkdir($this->root . '/vendor', 0o775, true);
        file_put_contents($this->root . '/vendor/Dependency.php', "<?php\n");

        [$exit, , $stderr] = $this->runWizard(['--answers=' . $this->answersFile(['map.paths' => ['vendor']])]);

        self::assertSame(1, $exit);
        self::assertStringContainsString('excluded by agent-map default source exclusions', $stderr);
    }

    public function testReviewQuestionsRecommendTheStandardPresetAndProposeNothingWhenTaken(): void
    {
        $this->writePhpProject();
        $wizard = new InitWizardCommand($this->root);

        $questions = array_column($wizard->inspect()['questions'], null, 'id');
        self::assertSame([9, 10, 11], array_column(array_intersect_key($questions, array_flip(self::REVIEW_IDS)), 'order'), 'Appended after every earlier question.');
        $budget = $questions['review.attention_every_changes_required'];
        self::assertSame(['integer_range', 3, 'agent-loop default', ['min' => 1, 'max' => 10], null, 'not_configured'], [$budget['kind'], $budget['default'], $budget['default_source'], $budget['allowed'], $budget['current'], $budget['current_source']]);
        $reviewers = $questions['review.reviewers'];
        self::assertSame(['preset', 'standard', 'not_configured'], [$reviewers['default'], $reviewers['recommended_profile'], $reviewers['current_source']]);
        self::assertSame(['surgical' => ['review'], 'standard' => ['correctness-review', 'blindspot-review']], $reviewers['preset_review_stages']);
        self::assertContains('simulated-user', $reviewers['options'], 'An executable reviewer is offered; the recommended preset does not select it.');
        $required = $questions['review.required_reviewers'];
        self::assertSame([[], false], [$required['default'], $required['required']]);
        self::assertNotContains('simulated-user', $required['options'], 'An advisory reviewer is never offered as required.');
        self::assertSame($reviewers['options'], array_keys($reviewers['option_details']), 'Every offered reviewer is described, in option order.');
        self::assertSame($required['options'], array_keys($required['option_details']));
        self::assertSame(['focus' => ReviewerCatalog::focus('simplicity'), 'requirable' => true, 'skill' => 'code-review-simplicity'], $reviewers['option_details']['simplicity']);
        self::assertFalse($reviewers['option_details']['simulated-user']['requirable']);
        self::assertNull($reviewers['option_details']['independent-verification']['skill']);
        foreach (['error-handling', 'simplicity', 'type-safety'] as $lens) {
            self::assertContains($lens, $required['options'], 'A shipped engineering lens may be required.');
        }

        $recommended = $wizard->inspect(array_fill_keys(self::REVIEW_IDS, ['action' => 'recommended']));
        self::assertSame([], $recommended['changes'], 'The default budget and the presets are what an unconfigured project already runs.');
        self::assertNull($recommended['review_policy']['proposed'] ?? null);
        foreach ([3, ['action' => 'change', 'value' => 3]] as $answer) {
            $pinned = $wizard->inspect(['review.attention_every_changes_required' => $answer]);
            self::assertSame(['review' => ['attention_every_changes_required' => 3]], $pinned['changes'][0]['apply']['fragment']);
        }
        $earlier = ['map.languages' => ['php'], 'map.paths' => ['src'], 'prompting.language' => 'en'];
        foreach (array_keys($questions) as $id) {
            if (!isset($earlier[$id]) && !in_array($id, self::REVIEW_IDS, true)) {
                $earlier[$id] = ['action' => 'skip'];
            }
        }
        $step = $wizard->next($earlier)['step'];
        self::assertSame('review.attention_every_changes_required', $step['id']);
        self::assertSame([['action' => 'recommended', 'value' => 3, 'effect' => 'No change.'], ['action' => 'change', 'effect' => $step['consequence']]], $step['actions'], 'Nothing to keep while unset; the recommendation keeps it unset.');
    }

    /** #1531: taking the recommendation names the requirement it deletes, and each step shows the committed value. */
    public function testRecommendedRemovalOfAConfiguredRequirementIsNamed(): void
    {
        $this->writePhpProject();
        $this->writeConfig(['review' => ['required_reviewers' => ['security']]]);
        $this->git('init', '-q');
        $this->git('add', '-A');
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@example.invalid', 'commit', '-qm', 'init');
        $wizard = new InitWizardCommand($this->root);

        $questions = array_column($wizard->inspect()['questions'], null, 'id');
        self::assertSame([['security'], 'committed_config'], [$questions['review.required_reviewers']['committed'], $questions['review.required_reviewers']['committed_source']]);

        $earlier = [];
        foreach ($questions as $id => $question) {
            if (!in_array($id, self::REVIEW_IDS, true)) {
                $earlier[$id] = $question['required'] ? ['action' => 'recommended'] : ['action' => 'skip'];
            }
        }
        $step = $wizard->next([...$earlier, 'review.attention_every_changes_required' => ['action' => 'recommended'], 'review.reviewers' => ['action' => 'recommended']])['step'];
        self::assertSame('review.required_reviewers', $step['id']);
        $recommended = array_column($step['actions'], null, 'action')['recommended'];
        self::assertStringStartsWith('Removes the configured required_reviewers (security). ', $recommended['effect']);
    }

    /** #1531: the step flow can drop a required reviewer that the earlier reviewers answer leaves out. */
    public function testAReviewersAnswerThatConflictsOnlyWithAPendingRequirementWaitsForIt(): void
    {
        $this->writePhpProject();
        $this->writeConfig(['review' => ['reviewers' => ['correctness', 'security'], 'required_reviewers' => ['security']]]);
        $wizard = new InitWizardCommand($this->root);

        $partial = $wizard->inspect(['review.reviewers' => ['correctness']]);
        self::assertSame([], $partial['changes']);
        self::assertSame(['review', 'prerequisite_required'], [$partial['next_actions'][0]['id'], $partial['next_actions'][0]['status']]);
        self::assertStringContainsString('Answer review.required_reviewers too.', $partial['next_actions'][0]['prerequisite']);

        $complete = $wizard->inspect(['review.reviewers' => ['correctness'], 'review.required_reviewers' => []]);
        self::assertSame(['review' => ['reviewers' => ['correctness']]], $complete['changes'][0]['apply']['fragment']);
    }

    /** #1531: in a project without a commit, the committed view says nothing is committed. */
    public function testReviewPolicyWithoutACommitSaysNothingIsCommitted(): void
    {
        $this->writePhpProject();
        $this->writeConfig(['review' => ['attention_every_changes_required' => 4]]);

        $committed = (new InitWizardCommand($this->root))->inspect()['review_policy']['committed'];

        self::assertSame([null, 'no_commit'], [$committed['commit'], $committed['state']]);
    }

    public function testReviewPolicyShowsTheWorkingTreeApartFromTheCommittedPolicy(): void
    {
        $this->writePhpProject();
        $this->writeConfig(['review' => ['attention_every_changes_required' => 4]]);
        $this->git('init', '-q');
        $this->git('add', '-A');
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@example.invalid', 'commit', '-qm', 'init');
        $this->writeConfig(['review' => ['attention_every_changes_required' => 6, 'reviewers' => ['correctness', 'security']]]);

        $policy = (new InitWizardCommand($this->root))->inspect(['review.attention_every_changes_required' => 7])['review_policy'];

        self::assertSame(['attention_every_changes_required' => 6, 'reviewers' => ['correctness', 'security'], 'required_reviewers' => null, 'source' => '.agent-loop/init.json', 'error' => null], $policy['working_tree']);
        self::assertSame([4, 'committed_config', null], [$policy['committed']['attention_every_changes_required'], $policy['committed']['source'], $policy['committed']['reviewers']]);
        self::assertSame(40, strlen((string) $policy['committed']['commit']));
        self::assertSame('committed', $policy['committed']['state']);
        self::assertSame(['attention_every_changes_required' => 7, 'reviewers' => ['correctness', 'security']], $policy['proposed']);
    }

    public function testAReviewAnswerReplacesTheSectionAndKeepsUnansweredKeys(): void
    {
        $this->writePhpProject();
        $config = $this->writeConfig(['map' => ['paths' => ['src']], 'review' => ['attention_every_changes_required' => 4, 'reviewers' => ['correctness', 'security'], 'required_reviewers' => ['security']]]);
        $wizard = new InitWizardCommand($this->root);

        $result = $wizard->inspect(['review.attention_every_changes_required' => 6, 'review.reviewers' => ['action' => 'keep']]);

        self::assertCount(1, $result['changes'], 'A kept answer proposes nothing.');
        $change = $result['changes'][0];
        self::assertSame(['review.attention_every_changes_required', '/review/attention_every_changes_required', 4, '.agent-loop/init.json', 6, true], [$change['id'], $change['pointer'], $change['before'], $change['before_source'], $change['after'], $change['requires_confirmation']]);
        self::assertSame([
            'status' => 'manual_review',
            'operation' => 'replace_section',
            'pointer' => '/review',
            'fragment' => ['review' => ['attention_every_changes_required' => 6, 'reviewers' => ['correctness', 'security'], 'required_reviewers' => ['security']]],
            'remove' => [],
            'instruction' => 'Replace the review section of .agent-loop/init.json with the fragment.',
        ], $change['apply']);
        self::assertStringContainsString('existing and recovered Runs keep their frozen plan', $change['takes_effect']);
        self::assertSame($config, file_get_contents($this->root . '/.agent-loop/init.json'), 'Answering never writes the config.');
    }

    public function testPresetNamesTheReviewerKeyThatMustBeDeleted(): void
    {
        $this->writePhpProject();
        $this->writeConfig(['review' => ['attention_every_changes_required' => 4, 'reviewers' => ['correctness', 'security'], 'required_reviewers' => ['security']]]);
        $wizard = new InitWizardCommand($this->root);

        $kept = $wizard->inspect(['review.reviewers' => 'preset'])['changes'];
        self::assertSame(['review.reviewers'], array_column($kept, 'id'));
        self::assertSame([['correctness', 'security'], null], [$kept[0]['before'], $kept[0]['after']]);
        self::assertSame(['review' => ['attention_every_changes_required' => 4, 'required_reviewers' => ['security']]], $kept[0]['apply']['fragment'], 'The required reviewer stays: each profile appends it.');
        self::assertSame(['/review/reviewers'], $kept[0]['apply']['remove']);
        self::assertSame('Replace the review section of .agent-loop/init.json with the fragment; merging it is not enough, because /review/reviewers must be deleted.', $kept[0]['apply']['instruction']);

        $cleared = $wizard->inspect(['review.attention_every_changes_required' => 4, 'review.reviewers' => 'preset', 'review.required_reviewers' => []])['changes'];
        self::assertSame(['review.reviewers', 'review.required_reviewers'], array_column($cleared, 'id'));
        self::assertSame(['/review/reviewers', '/review/required_reviewers'], $cleared[0]['apply']['remove']);

        $this->writeConfig(['review' => ['reviewers' => ['correctness', 'security']]]);
        $deleted = (new InitWizardCommand($this->root))->inspect(['review.reviewers' => 'preset'])['changes'][0]['apply'];
        self::assertSame([null, ['/review'], 'Delete the review section of .agent-loop/init.json.'], [$deleted['fragment'], $deleted['remove'], $deleted['instruction']], 'An empty review section is refused, so the whole section goes.');
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $answers
     */
    #[DataProvider('invalidReviewAnswers')]
    public function testInvalidReviewAnswersFail(array $config, array $answers, string $message): void
    {
        $this->writePhpProject();
        $before = $this->writeConfig($config);

        [$exit, $stdout, $stderr] = $this->runWizard(['--answers=' . $this->answersFile($answers), '--format=json']);

        self::assertSame([1, ''], [$exit, $stdout]);
        self::assertStringContainsString('[FAIL] setup wizard: ', $stderr);
        self::assertStringContainsString($message, $stderr);
        self::assertSame($before, file_get_contents($this->root . '/.agent-loop/init.json'));
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, string}> */
    public static function invalidReviewAnswers(): iterable
    {
        $budget = 'review.attention_every_changes_required must be an integer from 1 to 10';
        yield 'zero budget' => [[], ['review.attention_every_changes_required' => 0], $budget];
        yield 'budget above 10' => [[], ['review.attention_every_changes_required' => 11], $budget];
        yield 'string budget' => [[], ['review.attention_every_changes_required' => '3'], $budget];
        yield 'fractional budget' => [[], ['review.attention_every_changes_required' => 2.5], $budget];
        yield 'change without value' => [[], ['review.attention_every_changes_required' => ['action' => 'change']], 'review.attention_every_changes_required needs a value.'];
        yield 'empty reviewers' => [[], ['review.reviewers' => []], 'review.reviewers is empty'];
        yield 'unknown reviewer' => [[], ['review.reviewers' => ['correctness', 'typo']], 'review.reviewers names unknown reviewer typo'];
        yield 'duplicate reviewer' => [[], ['review.reviewers' => ['correctness', 'correctness']], 'review.reviewers names reviewer correctness more than once'];
        yield 'advisory required reviewer' => [[], ['review.required_reviewers' => ['simulated-user']], 'review.required_reviewers names reviewer simulated-user, which is advisory and cannot be required'];
        yield 'duplicate required reviewer' => [[], ['review.required_reviewers' => ['security', 'security']], 'review.required_reviewers names reviewer security more than once'];
        yield 'answered required reviewer omitted' => [[], ['review.reviewers' => ['correctness'], 'review.required_reviewers' => ['security']], 'review.reviewers omits required reviewer security'];
        yield 'configured required reviewer omitted' => [['review' => ['required_reviewers' => ['security']]], ['review.reviewers' => ['correctness', 'blindspot'], 'review.required_reviewers' => ['action' => 'keep']], 'review.reviewers omits required reviewer security'];
    }

    public function testAnInvalidReviewSectionStaysInvalidUntilEveryKeyIsAnswered(): void
    {
        $this->writePhpProject();
        $config = $this->writeConfig(['review' => ['attention_every_changes_required' => 40, 'reviewer' => ['security']]]);
        $wizard = new InitWizardCommand($this->root);

        $inspected = $wizard->inspect();
        $questions = array_column($inspected['questions'], null, 'id');
        foreach (self::REVIEW_IDS as $id) {
            self::assertSame([null, 'invalid_config', true], [$questions[$id]['current'], $questions[$id]['current_source'], $questions[$id]['required']], $id . ': no default is substituted, and a requirement cannot be skipped away.');
            self::assertStringContainsString('review.reviewer is not supported', $questions[$id]['diagnostic']);
        }
        self::assertSame('invalid_config', $inspected['review_policy']['working_tree']['source']);
        self::assertStringContainsString('in .agent-loop/init.json in the working tree', (string) $inspected['review_policy']['working_tree']['error']);

        $earlier = [];
        foreach ($inspected['questions'] as $question) {
            if (!in_array($question['id'], self::REVIEW_IDS, true)) {
                $earlier[$question['id']] = $question['required'] ? ['action' => 'recommended'] : ['action' => 'skip'];
            }
        }
        $step = $wizard->next($earlier)['step'];
        self::assertSame('review.attention_every_changes_required', $step['id']);
        self::assertSame([['action' => 'recommended', 'value' => 3, 'effect' => $step['consequence']], ['action' => 'change', 'effect' => $step['consequence']]], $step['actions'], 'No keep, and the default repairs the section instead of claiming no change.');

        $partial = $wizard->inspect(['review.attention_every_changes_required' => 5]);
        self::assertSame([], $partial['changes']);
        self::assertSame(['review', 'prerequisite_required'], [$partial['next_actions'][0]['id'], $partial['next_actions'][0]['status']]);

        $complete = $wizard->inspect(['review.attention_every_changes_required' => 3, 'review.reviewers' => 'preset', 'review.required_reviewers' => ['security']]);
        self::assertSame(self::REVIEW_IDS, array_column($complete['changes'], 'id'), 'Even an answer equal to the default repairs the file.');
        // #1531: the replacement states the budget it writes, even the default; `after: null` hid it.
        self::assertSame(3, $complete['changes'][0]['after']);
        self::assertSame(['review' => ['attention_every_changes_required' => 3, 'required_reviewers' => ['security']]], $complete['changes'][0]['apply']['fragment']);
        self::assertSame(['/review'], $complete['changes'][0]['apply']['remove']);
        self::assertSame($config, file_get_contents($this->root . '/.agent-loop/init.json'));

        self::assertSame('Replace the whole invalid review section of .agent-loop/init.json with the fragment; none of its current keys is kept.', $complete['changes'][0]['apply']['instruction']);

        [$exit, , $stderr] = $this->runWizard(['--answers=' . $this->answersFile(['review.attention_every_changes_required' => ['action' => 'keep']]), '--format=json']);
        self::assertSame(1, $exit);
        self::assertStringContainsString('has no current value to keep (invalid_config)', $stderr);

        // The requirement the invalid file may hold is not dropped by a default nobody chose.
        $unchosen = ['review.attention_every_changes_required' => 3, 'review.reviewers' => 'preset', 'review.required_reviewers' => ['action' => 'recommended']];
        [$exit, $stdout, $stderr] = $this->runWizard(['--answers=' . $this->answersFile($unchosen), '--format=json']);
        self::assertSame([1, ''], [$exit, $stdout]);
        self::assertStringContainsString('review.required_reviewers has no recommendation to take; give a value.', $stderr);
        self::assertSame(['change'], array_column($wizard->next(array_diff_key($unchosen, ['review.required_reviewers' => true]) + $earlier)['step']['actions'], 'action'));
    }

    /** #1531: a file that is not a JSON object has no review section to replace on its own. */
    public function testAnInitFileThatIsNotJsonIsNotDescribedAsAReviewSection(): void
    {
        $this->writePhpProject();
        $this->writeConfig([]);
        file_put_contents($this->root . '/.agent-loop/init.json', '{not json');

        $complete = (new InitWizardCommand($this->root))->inspect(['review.attention_every_changes_required' => 4, 'review.reviewers' => 'preset', 'review.required_reviewers' => ['security']]);

        self::assertNotSame([], $complete['changes']);
        self::assertSame(
            '.agent-loop/init.json is not a JSON object, so it has no review section to replace: repair the file first, then set its review section to the fragment.',
            $complete['changes'][0]['apply']['instruction'],
        );
    }

    /** @return iterable<string, array{array<string, mixed>|null}> */
    public static function reviewSectionStates(): iterable
    {
        yield 'unconfigured' => [null];
        yield 'configured' => [['review' => ['attention_every_changes_required' => 4, 'reviewers' => ['correctness', 'security'], 'required_reviewers' => ['security']]]];
        yield 'invalid' => [['review' => ['attention_every_changes_required' => 40]]];
    }

    /** @param array<string, mixed>|null $config */
    #[DataProvider('reviewSectionStates')]
    public function testInspectProjectsTheActionsEachStepOffers(?array $config): void
    {
        $this->writePhpProject();
        $before = $config === null ? null : $this->writeConfig($config);
        $wizard = new InitWizardCommand($this->root);

        $questions = $wizard->inspect()['questions'];
        $answers = [];
        foreach ($questions as $question) {
            self::assertArrayNotHasKey('actions', $question, 'inspect() projects only action ids, not previews.');
            $step = $wizard->next($answers)['step'];
            self::assertSame($question['id'], $step['id']);
            self::assertSame($step['allowed_actions'], array_column($step['actions'], 'action'), $question['id'] . ': the step offers exactly the projected actions.');
            self::assertSame($question['allowed_actions'], $step['allowed_actions'], $question['id'] . ': batch and step projections agree.');
            $answers[$question['id']] = ['action' => match (true) {
                in_array('recommended', $question['allowed_actions'], true) => 'recommended',
                in_array('keep', $question['allowed_actions'], true) => 'keep',
                default => 'skip',
            }];
            if ($answers[$question['id']]['action'] === 'skip' && !in_array('skip', $question['allowed_actions'], true)) {
                // Only change is left (a required reviewer set under an invalid section): give the owner's default.
                $answers[$question['id']] = ['action' => 'change', 'value' => $question['default']];
            }
        }
        self::assertNull($wizard->next($answers)['step'], 'Every question was reached.');

        $byId = array_column($questions, null, 'id');
        $expected = match (true) {
            $config === null => [['recommended', 'change'], ['recommended', 'change'], ['recommended', 'change', 'skip']],
            isset($config['review']['reviewers']) => [['keep', 'recommended', 'change'], ['keep', 'recommended', 'change'], ['keep', 'recommended', 'change', 'skip']],
            default => [['recommended', 'change'], ['recommended', 'change'], ['change']],
        };
        self::assertSame($expected, array_map(static fn (string $id): array => $byId[$id]['allowed_actions'], self::REVIEW_IDS));
        if ($before !== null) {
            self::assertSame($before, file_get_contents($this->root . '/.agent-loop/init.json'));
        }
    }

    /** @param array<string, mixed>|null $config */
    #[DataProvider('reviewSectionStates')]
    public function testAnActionOutsideAllowedActionsIsRefusedWithTheOwnersMessage(?array $config): void
    {
        $this->writePhpProject();
        if ($config !== null) {
            $this->writeConfig($config);
        }
        $wizard = new InitWizardCommand($this->root);

        $refused = 0;
        foreach ($wizard->inspect()['questions'] as $question) {
            foreach (array_diff(['keep', 'recommended', 'change', 'skip'], $question['allowed_actions']) as $action) {
                $message = match ($action) {
                    'skip' => $question['id'] . ' is required and cannot be skipped.',
                    'keep' => $question['id'] . ' has no current value to keep (' . $question['current_source'] . ').',
                    default => $question['id'] . ' has no recommendation to take; give a value.',
                };
                try {
                    $wizard->inspect([$question['id'] => ['action' => $action]]);
                    self::fail($question['id'] . ': ' . $action . ' is not allowed and must be refused.');
                } catch (\InvalidArgumentException $exception) {
                    self::assertSame($message, $exception->getMessage());
                    ++$refused;
                }
            }
        }
        self::assertGreaterThan(0, $refused);
    }

    public function testEmptyObjectPatchesRemainDistinctFromListsInAnswerFiles(): void
    {
        $this->writePhpProject();
        $this->writeConfig(['runtime' => ['container' => ['service' => 'app']], 'contract' => ['validation' => ['checks' => ['composer test']]]]);
        foreach (['runtime.container', 'contract.validation', 'project.advanced'] as $id) {
            $file = $this->answersFile([$id => ['action' => 'change', 'value' => new \stdClass()]]);
            [$exit, $stdout, $stderr] = $this->runWizard(['--answers=' . $file, '--format=json']);
            self::assertSame(0, $exit, $stderr);
            self::assertSame([], json_decode($stdout, true, 512, JSON_THROW_ON_ERROR)['changes']);
            $invalid = $this->answersFile([$id => ['action' => 'change', 'value' => []]]);
            self::assertSame(1, $this->runWizard(['--answers=' . $invalid, '--format=json'])[0]);
        }
    }

    public function testAdvancedQuestionPinsDefaultsWithoutWritingOrGrantingAuthority(): void
    {
        $this->writePhpProject();
        $wizard = new InitWizardCommand($this->root);
        $bytes = $this->writeConfig(['interaction' => ['control_plane' => ['port' => 9999]]]);
        $id = 'project.advanced';
        foreach (['keep', 'recommended', 'skip'] as $action) {
            self::assertSame([], $wizard->inspect([$id => ['action' => $action]])['changes']);
        }
        $patch = [
            'package_skills' => true,
            'interaction.control_plane.enabled' => true,
            'paths.sessions_root' => '.sessions',
            'recall.document_manifests' => ['docs/project.json'],
            'validation.reuse.git_independent_commands' => ['make check'],
            'review.documentation_paths' => ['README.md', 'docs/**'],
            'agents' => ['old' => ['status' => 'legacy_alias', 'maps_to' => 'codex']],
            'external_issues.persistence' => 'tracked',
            'external_issues.tracked_sources' => ['jira'],
            'analyzers' => [['name' => 'types', 'command' => ['npx', 'tsc', '--noEmit'], 'directory' => 'web']],
        ];
        $result = $wizard->inspect([$id => ['action' => 'change', 'value' => $patch]]);
        $change = $result['changes'][0];
        self::assertSame(9999, $change['after']['interaction.control_plane.port']);
        self::assertSame(['control_plane' => ['enabled' => true]], $change['apply']['fragment']['interaction']);
        self::assertTrue($change['apply']['fragment']['package_skills']);
        self::assertSame(['make check'], $change['apply']['fragment']['validation']['reuse']['git_independent_commands']);
        self::assertSame(['README.md', 'docs/**'], $change['apply']['fragment']['review']['documentation_paths']);
        self::assertSame(['persistence' => 'tracked', 'tracked_sources' => ['jira']], $change['apply']['fragment']['external_issues']);
        self::assertSame($patch['analyzers'], $change['apply']['fragment']['analyzers']);
        self::assertSame('manual_review', $change['apply']['status']);
        self::assertTrue($change['requires_confirmation']);
        self::assertSame('not_authorized', $result['execution']);
        self::assertSame($bytes, file_get_contents($this->root . '/.agent-loop/init.json'));
    }

    public function testAdvancedQuestionReportsWhereItsCurrentValueComesFrom(): void
    {
        $this->writePhpProject();
        $wizard = new InitWizardCommand($this->root);
        $source = static fn (array $result): array => array_intersect_key(
            array_column($result['questions'], null, 'id')['project.advanced'],
            ['current' => true, 'current_source' => true],
        );

        // No file, and a file storing none of the advanced settings, configure none of them.
        foreach ([null, ['prompting' => ['language' => 'de']]] as $stored) {
            if ($stored !== null) {
                $this->writeConfig($stored);
            }
            self::assertSame(['current' => '{}', 'current_source' => 'not_configured'], $source($wizard->inspect()));
        }

        $this->writeConfig(['package_skills' => false]);
        self::assertSame(['current' => '{"package_skills":false}', 'current_source' => '.agent-loop/init.json'], $source($wizard->inspect()));
        $change = $wizard->inspect(['project.advanced' => ['action' => 'change', 'value' => ['package_subagents' => false]]])['changes'][0];
        self::assertSame('.agent-loop/init.json', $change['before_source']);

        file_put_contents($this->root . '/.agent-loop/init.json', '[]');
        self::assertSame('invalid_config', $source($wizard->inspect())['current_source']);
    }

    public function testAdvancedAnswersRespectOwnerRestrictions(): void
    {
        $this->writePhpProject();
        foreach ([
            ['git_actions.merge' => 'permitted'],
            ['host_policy.publication' => 'host_managed'],
            ['paths.state_root' => false],
            ['interaction.control_plane.host' => 'example.com'],
            ['validation.reuse.git_independent_commands' => ["make\ncheck"]],
            ['recall.document_manifests' => ['../outside.json']],
            ['review.documentation_paths' => ['../outside.md']],
            ['review.documentation_paths' => []],
            ['analyzers' => []],
            ['analyzers' => [['name' => 'types', 'command' => 'npx tsc']]],
            ['external_issues.persistence' => 'all'],
            ['external_issues.tracked_destinations' => ['https://git.example.com/team/project']],
        ] as $patch) {
            $file = $this->answersFile(['project.advanced' => ['action' => 'change', 'value' => $patch]]);
            self::assertSame(1, $this->runWizard(['--answers=' . $file, '--format=json'])[0]);
        }
    }

    public function testRuntimeChangesPreserveSiblingsAndUseContainerValidation(): void
    {
        $this->writePhpProject();
        $wizard = new InitWizardCommand($this->root);
        $id = 'runtime.container';
        self::assertSame([], $wizard->inspect([$id => ['action' => 'recommended']])['changes']);
        $current = ['service' => 'app', 'user' => 'www-data'];
        $bytes = $this->writeConfig(['runtime' => ['container' => $current]]);
        foreach (['keep', 'recommended', 'skip'] as $action) {
            self::assertSame([], $wizard->inspect([$id => ['action' => $action]])['changes']);
        }
        $patch = ['workdir' => '/project', 'image' => 'example:1'];
        $result = $wizard->inspect([$id => ['action' => 'change', 'value' => $patch]]);
        $change = $result['changes'][0];
        self::assertSame($current, $change['before']);
        self::assertSame($current + $patch, $change['after']);
        self::assertSame(['runtime' => ['container' => $patch]], $change['apply']['fragment']);
        self::assertSame('manual_review', $change['apply']['status']);
        self::assertTrue($change['requires_confirmation']);
        self::assertSame('not_authorized', $result['execution']);
        self::assertSame($bytes, file_get_contents($this->root . '/.agent-loop/init.json'));
        $this->writeConfig(['runtime' => ['container' => ['service' => 'app', 'workdir' => 'relative']]]);
        $partial = $wizard->inspect([$id => ['action' => 'keep']]);
        self::assertSame([], $partial['changes']);
        $question = array_column($partial['questions'], null, 'id')[$id];
        self::assertSame('{"service":"app"}', $question['current']);
        self::assertStringContainsString('absolute path', $question['diagnostic']);
        self::assertSame(['service' => 'app', 'workdir' => '/src'], $wizard->inspect([$id => '{"workdir":"/src"}'])['changes'][0]['after']);
        foreach (['[]', '{"workdir":"relative"}', '{"service":"ok","unknown":1}', '{"image":" "}', '{"user":"bad\nname"}'] as $invalid) {
            try {
                $wizard->inspect([$id => $invalid]);
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString($id, $exception->getMessage());

                continue;
            }
            self::fail('Invalid runtime accepted.');
        }
    }

    public function testAdvancedPoliciesPreserveInheritedAndExplicitChoices(): void
    {
        $this->writePhpProject();
        $wizard = new InitWizardCommand($this->root);
        $limit = 'workflow.future_work.max_follow_up_slices';
        $context = 'contract.interview_context';
        $tests = 'contract.focused_test_paths';
        foreach (['recommended', 'keep', 'skip'] as $action) {
            self::assertSame([], $wizard->inspect(array_fill_keys([$limit, $context, $tests], ['action' => $action]))['changes']);
        }
        $pin = $wizard->inspect([$limit => 1, $tests => []])['changes'];
        self::assertSame([1, []], array_column($pin, 'after'));
        $this->writeConfig(['workflow' => ['future_work' => ['max_follow_up_slices' => 3]], 'contract' => ['interview_context' => ['docs/rules.md'], 'focused_test_paths' => ['tests/*Test.php']]]);
        self::assertSame([], $wizard->inspect(array_fill_keys([$limit, $context, $tests], ['action' => 'recommended']))['changes']);
        $changes = $wizard->inspect([$limit => 10, $context => [], $tests => []])['changes'];
        self::assertSame([3, ['docs/rules.md'], ['tests/*Test.php']], array_column($changes, 'before'));
        self::assertSame(['workflow' => ['future_work' => ['max_follow_up_slices' => 10]]], $changes[0]['apply']['fragment']);
        self::assertSame(['manual_review', 'manual_review', 'manual_review'], array_column(array_column($changes, 'apply'), 'status'));
        $this->writeConfig(['contract' => ['interview_context' => ['docs', '../escape']]]);
        $repair = $wizard->inspect([$context => ['docs']]);
        self::assertSame('invalid_config', $repair['changes'][0]['before_source']);
        self::assertSame(['docs', '../escape'], $repair['changes'][0]['before']);
        foreach ([[$limit, 0], [$limit, 11], [$limit, '2'], [$context, ['docs', '../escape']], [$tests, ['../escape']], [$tests, ['**/*.php']]] as [$id, $answer]) {
            try {
                $wizard->inspect([$id => $answer]);
            } catch (\InvalidArgumentException $exception) {
                self::assertStringContainsString($id, $exception->getMessage());

                continue;
            }
            self::fail('Accepted invalid ' . $id);
        }
    }

    public function testWorkspaceAndValidationAreReviewOnly(): void
    {
        $this->writePhpProject();
        $wizard = new InitWizardCommand($this->root);
        $workspace = 'contract.workspace';
        $validation = 'contract.validation';
        self::assertSame([], $wizard->inspect(array_fill_keys([$workspace, $validation], ['action' => 'recommended']))['changes']);
        self::assertSame('shared', $wizard->inspect([$workspace => 'shared'])['changes'][0]['after']);
        $this->writeConfig(['contract' => ['workspace' => 'shared']]);
        $this->git('init', '-q');
        $this->git('add', '-A');
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@example.invalid', 'commit', '-qm', 'init');
        $bytes = $this->writeConfig(['contract' => ['workspace' => 'isolated', 'validation' => ['checks' => ['npm test']]]]);
        $question = array_column($wizard->inspect()['questions'], null, 'id')[$workspace];
        self::assertSame(['isolated', 'shared'], [$question['current'], $question['committed']]);
        self::assertSame([], $wizard->inspect(array_fill_keys([$workspace, $validation], ['action' => 'keep']))['changes']);
        $patch = [
            'prepare' => ['npm ci'],
            'pre_review' => ['npm run focused'],
            'remote_acceptance' => ['provider' => 'github_actions', 'workflow' => '.github/workflows/test.yml', 'events' => ['push'], 'covers' => ['npm test' => ['tests' => ['Run tests']]]],
        ];
        $result = $wizard->inspect([$workspace => 'shared', $validation => ['action' => 'change', 'value' => $patch]]);
        self::assertSame(['manual_review', 'manual_review'], array_column(array_column($result['changes'], 'apply'), 'status'));
        self::assertSame(['checks' => ['npm test']] + $patch, $result['changes'][1]['after']);
        self::assertSame(['contract' => ['validation' => $patch]], $result['changes'][1]['apply']['fragment']);
        self::assertSame($bytes, file_get_contents($this->root . '/.agent-loop/init.json'));
        self::assertSame('not_authorized', $result['execution']);
        $external = $wizard->inspect([$validation => '{"external_ci":{"npm test":".github/workflows/test.yml"}}'])['changes'][0];
        self::assertSame(['contract' => ['validation' => ['external_ci' => ['npm test' => '.github/workflows/test.yml']]]], $external['apply']['fragment']);
        self::assertSame('manual_review', $external['apply']['status']);
        foreach (['{"external_ci":{}}', '{"external_ci":{"npm test":""}}', 'bad', '[]', '{"unknown":[]}', '{"prepare":["bad\ncommand"]}', '{"pre_review":[]}', '{"remote_acceptance":{}}'] as $invalid) {
            try {
                $wizard->inspect([$validation => $invalid]);
                self::fail('Accepted ' . $invalid);
            } catch (\InvalidArgumentException $exception) {
                self::assertNotSame('', $exception->getMessage());
            }
        }
    }

    /** #1974: the handoff is recommended only for a CI file HEAD tracks, and no command is guessed from it. */
    public function testTheValidationQuestionNamesTheTrackedCiFiles(): void
    {
        $this->writePhpProject();
        $question = fn (): array => array_column((new InitWizardCommand($this->root))->inspect()['questions'], null, 'id')['contract.validation'];
        $none = 'External CI: no tracked GitHub or GitLab CI file found, so no handoff is recommended. Keep the full suite in checks.';
        mkdir($this->root . '/.github/workflows', 0o775, true);
        file_put_contents($this->root . '/.github/workflows/ci.yml', "jobs:\n  tests:\n    steps:\n      - run: composer secret-suite\n");
        self::assertSame(['files' => [], 'advice' => $none], $question()['external_ci']);

        $this->git('init', '-q');
        $this->git('add', 'composer.json');
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@example.invalid', 'commit', '-qm', 'init');
        self::assertSame(['files' => [], 'advice' => $none], $question()['external_ci'], 'An untracked CI file is no evidence.');

        file_put_contents($this->root . '/.gitlab-ci.yml', "test:\n  script: make\n");
        $this->git('add', '-A');
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@example.invalid', 'commit', '-qm', 'ci');
        $found = $question();
        self::assertSame(['.github/workflows/ci.yml', '.gitlab-ci.yml'], $found['external_ci']['files']);
        self::assertStringContainsString('this project tracks .github/workflows/ci.yml, .gitlab-ci.yml. Recommended: focused checks in Loop', $found['external_ci']['advice']);
        self::assertStringNotContainsString('secret-suite', json_encode($found, JSON_THROW_ON_ERROR));
        self::assertSame('{}', $found['default'], 'The advice changes nothing by itself.');

        // Many workflows: three names, the likely suite first, and the number of the others; the list stays complete.
        foreach (['aaa', 'ci-nightly', 'tests', 'decide', 'zzz'] as $name) {
            file_put_contents($this->root . '/.github/workflows/' . $name . '.yml', "on: push\n");
        }
        $this->git('add', '-A');
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@example.invalid', 'commit', '-qm', 'more ci');
        $many = $question()['external_ci'];
        self::assertCount(7, $many['files']);
        self::assertStringStartsWith('External CI: this project tracks .github/workflows/ci.yml, .github/workflows/tests.yml, .gitlab-ci.yml and 4 more. Recommended: ', $many['advice']);

        // One more than the sentence names, with the partly matching name before the others.
        $this->git('rm', '-q', '.github/workflows/tests.yml', '.gitlab-ci.yml', '.github/workflows/zzz.yml');
        $this->git('-c', 'user.name=t', '-c', 'user.email=t@example.invalid', 'commit', '-qm', 'less ci');
        self::assertStringContainsString('tracks .github/workflows/ci.yml, .github/workflows/ci-nightly.yml, .github/workflows/aaa.yml and 1 more. Recommended: ', $question()['external_ci']['advice']);
    }

    public function testPolicyChoicesPinDefaultsAndRespectStoredModes(): void
    {
        $this->writePhpProject();
        $wizard = new InitWizardCommand($this->root);
        $mode = 'workflow.future_work.mode';
        $interview = 'contract.interview';
        foreach (['recommended', 'keep', 'skip'] as $action) {
            self::assertSame([], $wizard->inspect(array_fill_keys([$mode, $interview], ['action' => $action]))['changes']);
        }
        $changes = $wizard->inspect([$mode => 'focus', $interview => 'off'])['changes'];
        self::assertSame(['workflow' => ['future_work' => ['mode' => 'focus']]], $changes[0]['apply']['fragment']);
        self::assertSame(['contract' => ['interview' => 'off']], $changes[1]['apply']['fragment']);
        $this->writeConfig(['workflow' => ['future_work' => ['mode' => ' DISCOVER ']], 'contract' => ['interview' => 'required']]);
        self::assertSame([], $wizard->inspect([$mode => 'discover', $interview => 'required'])['changes']);
        self::assertSame([], $wizard->inspect(array_fill_keys([$mode, $interview], ['action' => 'recommended']))['changes']);
        $this->writeConfig(['workflow' => ['future_work' => ['mode' => 'bad']], 'contract' => ['interview' => 'bad']]);
        $repair = $wizard->inspect(array_fill_keys([$mode, $interview], ['action' => 'recommended']));
        self::assertArrayNotHasKey('invalid_value', array_column($repair['questions'], null, 'id')[$interview]);
        self::assertSame(['focus', 'required'], array_column($repair['changes'], 'after'));
        self::assertSame(['bad', 'bad'], array_column($repair['changes'], 'before'));
        self::assertSame([], $repair['file_changes']);
    }

    public function testBlindspotToneDistinguishesInheritedPinnedAndInvalidValues(): void
    {
        $this->writePhpProject();
        $wizard = new InitWizardCommand($this->root);
        $id = 'prompting.blindspots.tone';
        foreach (['keep', 'recommended', 'skip'] as $action) {
            self::assertSame([], $wizard->inspect([$id => ['action' => $action]])['changes']);
        }
        $pin = $wizard->inspect([$id => 'measured'])['changes'][0];
        self::assertSame(['status' => 'manual_review', 'fragment' => ['prompting' => ['blindspots' => ['tone' => 'measured']]]], $pin['apply']);
        $this->writeConfig(['prompting' => ['blindspots' => ['tone' => 'direct']]]);
        self::assertSame([], $wizard->inspect([$id => 'direct'])['changes']);
        $this->writeConfig(['prompting' => ['blindspots' => ['tone' => 'unknown']]]);
        $repair = $wizard->inspect([$id => 'unflinching'])['changes'][0];
        self::assertSame('invalid_config', $repair['before_source']);
        self::assertSame('unknown', $repair['before']);
    }

    public function testInteractionOptionsExposeOwnerDefaultsChoicesAndPerKeyFragments(): void
    {
        $this->writePhpProject();
        $wizard = new InitWizardCommand($this->root);
        $questions = array_column($wizard->inspect()['questions'], null, 'id');

        self::assertSame(['ask', 'always', 'never'], $questions['interaction.human_explanations']['options']);
        self::assertSame('ask', $questions['interaction.human_explanations']['default']);
        self::assertSame('agent-loop default', $questions['interaction.human_explanations']['default_source']);
        self::assertSame('ask', $questions['interaction.human_explanations']['current']);
        self::assertSame('agent-loop default', $questions['interaction.human_explanations']['current_source']);
        self::assertArrayNotHasKey('section_invalid', $questions['interaction.human_explanations']);

        self::assertSame(['cli', 'html'], $questions['interaction.decision_presentation']['options']);
        self::assertSame('cli', $questions['interaction.decision_presentation']['default']);
        self::assertSame('cli', $questions['interaction.decision_presentation']['current']);
        self::assertArrayNotHasKey('section_invalid', $questions['interaction.decision_presentation']);
        self::assertSame([12, 13], [$questions['interaction.human_explanations']['order'], $questions['interaction.decision_presentation']['order']]);

        // Unconfigured defaults: keep, recommended, and skip all produce no changes.
        self::assertSame([], $wizard->inspect(array_fill_keys(self::INTERACTION_IDS, ['action' => 'keep']))['changes']);
        self::assertSame([], $wizard->inspect(array_fill_keys(self::INTERACTION_IDS, ['action' => 'recommended']))['changes']);
        self::assertSame([], $wizard->inspect(array_fill_keys(self::INTERACTION_IDS, ['action' => 'skip']))['changes']);

        foreach (['ask', 'always', 'never'] as $policy) {
            self::assertSame($policy, $wizard->inspect(['interaction.human_explanations' => $policy])['answers']['interaction.human_explanations']);
        }
        foreach (['cli', 'html'] as $presentation) {
            self::assertSame($presentation, $wizard->inspect(['interaction.decision_presentation' => $presentation])['answers']['interaction.decision_presentation']);
        }
    }

    public function testInteractionChangesArePerKeyPreservingSiblingsAndSupportingPartialAnswers(): void
    {
        $this->writePhpProject();
        $before = $this->writeConfig([
            'interaction' => [
                'human_explanations' => 'never',
                'decision_presentation' => 'cli',
                'control_plane' => ['enabled' => true, 'host' => '127.0.0.1', 'port' => 8088],
            ],
        ]);
        $wizard = new InitWizardCommand($this->root);

        // Partial answer: only decision_presentation changes; human_explanations and control_plane stay untouched.
        $partial = $wizard->inspect(['interaction.decision_presentation' => 'html']);
        self::assertCount(1, $partial['changes']);
        self::assertSame('interaction.decision_presentation', $partial['changes'][0]['id']);
        self::assertSame('cli', $partial['changes'][0]['before']);
        self::assertSame('.agent-loop/init.json', $partial['changes'][0]['before_source']);
        self::assertSame('html', $partial['changes'][0]['after']);
        self::assertSame(['interaction' => ['decision_presentation' => 'html']], $partial['changes'][0]['apply']['fragment']);
        self::assertTrue($partial['changes'][0]['requires_confirmation']);

        // Keep preserves non-default configured value; recommended reverts it to the default.
        self::assertSame([], $wizard->inspect(['interaction.human_explanations' => ['action' => 'keep']])['changes']);
        $reverted = $wizard->inspect(['interaction.human_explanations' => ['action' => 'recommended']])['changes'];
        self::assertCount(1, $reverted);
        self::assertSame('never', $reverted[0]['before']);
        self::assertSame('ask', $reverted[0]['after']);
        self::assertSame(['interaction' => ['human_explanations' => 'ask']], $reverted[0]['apply']['fragment']);

        self::assertSame($before, file_get_contents($this->root . '/.agent-loop/init.json'));
    }

    public function testInvalidInteractionIsDiagnosedWithoutSuppressingValidSiblings(): void
    {
        $this->writePhpProject();
        $this->writeConfig([
            'interaction' => [
                'human_explanations' => 'sometimes',
                'decision_presentation' => 'html',
            ],
        ]);
        $wizard = new InitWizardCommand($this->root);
        $questions = array_column($wizard->inspect()['questions'], null, 'id');

        self::assertNull($questions['interaction.human_explanations']['current']);
        self::assertSame('invalid_config', $questions['interaction.human_explanations']['current_source']);
        self::assertStringContainsString('interaction.human_explanations must be ask, always, or never', $questions['interaction.human_explanations']['diagnostic']);
        self::assertNotContains('keep', $questions['interaction.human_explanations']['allowed_actions']);

        // Valid sibling leaf remains intact and independent.
        self::assertSame('html', $questions['interaction.decision_presentation']['current']);
        self::assertSame('.agent-loop/init.json', $questions['interaction.decision_presentation']['current_source']);
        self::assertArrayNotHasKey('diagnostic', $questions['interaction.decision_presentation']);

        $repair = $wizard->inspect(['interaction.human_explanations' => ['action' => 'recommended']]);
        self::assertCount(1, $repair['changes']);
        self::assertSame('sometimes', $repair['changes'][0]['before']);
        self::assertSame('invalid_config', $repair['changes'][0]['before_source']);
        self::assertSame('ask', $repair['changes'][0]['after']);
        self::assertSame('manual_review', $repair['changes'][0]['apply']['status']);
        self::assertSame(['interaction' => ['human_explanations' => 'ask']], $repair['changes'][0]['apply']['fragment']);

        // Non-object interaction section requires repairing init.json first.
        $this->writeConfig(['interaction' => 'broken']);
        $brokenQuestions = array_column($wizard->inspect()['questions'], null, 'id');
        self::assertSame('invalid_config', $brokenQuestions['interaction.human_explanations']['current_source']);
        self::assertSame('invalid_config', $brokenQuestions['interaction.decision_presentation']['current_source']);
        $brokenProposal = $wizard->inspect(['interaction.human_explanations' => 'always']);
        self::assertSame('prerequisite_required', $brokenProposal['changes'][0]['apply']['status']);
    }

    /** @return iterable<string, array{string, string|list<string>|int}> */
    public static function invalidInteractionAnswers(): iterable
    {
        yield 'unknown presentation' => ['interaction.decision_presentation', 'pdf'];
        yield 'unknown explanation policy' => ['interaction.human_explanations', 'sometimes'];
        yield 'empty string' => ['interaction.human_explanations', ''];
        yield 'non-string list' => ['interaction.decision_presentation', ['cli']];
        yield 'integer' => ['interaction.human_explanations', 123];
    }

    /** @param string|list<string>|int $value */
    #[DataProvider('invalidInteractionAnswers')]
    public function testInvalidInteractionAnswersAreRefused(string $questionId, string|array|int $value): void
    {
        $this->writePhpProject();
        $wizard = new InitWizardCommand($this->root);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($questionId . ' accepts only:');
        $wizard->inspect([$questionId => $value]);
    }

    public function testGitActionQuestionsShowEffectiveValuesSourcesAndLegacyDefaults(): void
    {
        $this->writePhpProject();
        $wizard = new InitWizardCommand($this->root);
        $questions = array_column($wizard->inspect()['questions'], null, 'id');

        self::assertSame([14, 15, 16, 17], array_map(static fn (string $id): int => $questions[$id]['order'], self::GIT_ACTION_IDS));
        self::assertSame(['denied', 'ask', 'permitted'], $questions['git_actions.commit']['options']);
        self::assertSame([null, 'agent-loop default', 'unset'], [$questions['git_actions.commit']['current'], $questions['git_actions.commit']['current_source'], $questions['git_actions.commit']['effective']]);
        self::assertSame(['recommended', 'change', 'skip'], $questions['git_actions.commit']['allowed_actions'], 'No preference: nothing to keep.');
        self::assertSame(['ask', 'agent-loop recommendation'], [$questions['git_actions.commit']['default'], $questions['git_actions.commit']['default_source']]);
        foreach (['git_actions.push', 'git_actions.pull_request', 'git_actions.merge'] as $id) {
            self::assertSame(['denied', 'host_policy.publication=projected', 'denied'], [$questions[$id]['current'], $questions[$id]['current_source'], $questions[$id]['default']], $id);
        }

        // Unanswered, kept or skipped: the legacy behavior proposes nothing.
        $publication = array_slice(self::GIT_ACTION_IDS, 1);
        self::assertSame([], $wizard->inspect(array_fill_keys($publication, ['action' => 'keep']))['changes']);
        self::assertSame([], $wizard->inspect(array_fill_keys($publication, ['action' => 'recommended']))['changes']);
        self::assertSame([], $wizard->inspect(array_fill_keys(self::GIT_ACTION_IDS, ['action' => 'skip']))['changes']);

        $this->writeConfig(['host_policy' => ['publication' => 'host_managed', 'reason' => 'Agents publish after green CI.']]);
        $managed = array_column($wizard->inspect()['questions'], null, 'id');
        self::assertSame([null, 'host_policy.publication=host_managed', 'unset'], [$managed['git_actions.merge']['current'], $managed['git_actions.merge']['current_source'], $managed['git_actions.merge']['effective']]);
    }

    public function testGitActionChangesArePerKeyAndPreserveSiblings(): void
    {
        $this->writePhpProject();
        $before = $this->writeConfig([
            'git_actions' => ['merge' => 'denied'],
            'host_policy' => ['publication' => 'host_managed', 'reason' => 'Agents publish after green CI.'],
        ]);
        $wizard = new InitWizardCommand($this->root);

        $result = $wizard->inspect([
            'git_actions.commit' => 'permitted',
            'git_actions.push' => 'denied',
            'git_actions.pull_request' => 'denied',
            'git_actions.merge' => ['action' => 'keep'],
        ]);
        $changes = array_column($result['changes'], null, 'id');

        self::assertSame(['git_actions.commit', 'git_actions.push', 'git_actions.pull_request'], array_keys($changes), 'A kept merge proposes nothing.');
        self::assertSame(['unset', 'agent-loop default', 'permitted'], [$changes['git_actions.commit']['before'], $changes['git_actions.commit']['before_source'], $changes['git_actions.commit']['after']]);
        self::assertSame('/git_actions/push', $changes['git_actions.push']['pointer']);
        self::assertSame(['unset', 'host_policy.publication=host_managed'], [$changes['git_actions.push']['before'], $changes['git_actions.push']['before_source']]);
        self::assertSame(['status' => 'manual_review', 'fragment' => ['git_actions' => ['push' => 'denied']], 'instruction' => 'Merge only this git_actions key; preserve every other setting.'], $changes['git_actions.push']['apply']);
        self::assertTrue($changes['git_actions.commit']['requires_confirmation']);
        self::assertSame('not_authorized', $result['execution']);
        self::assertSame($before, file_get_contents($this->root . '/.agent-loop/init.json'), 'The wizard writes nothing.');
    }

    public function testInvalidGitActionsAreDiagnosedAsDeniedAndRepairedOnlyThroughReview(): void
    {
        $this->writePhpProject();
        $this->writeConfig(['git_actions' => ['commit' => 'always', 'push' => 'permitted']]);
        $wizard = new InitWizardCommand($this->root);
        $questions = array_column($wizard->inspect()['questions'], null, 'id');

        self::assertSame([null, 'invalid_config', 'denied'], [$questions['git_actions.commit']['current'], $questions['git_actions.commit']['current_source'], $questions['git_actions.commit']['effective']]);
        self::assertSame('[WARN] setup config: git_actions.commit must be denied, ask or permitted; until repaired agents read it as denied.', $questions['git_actions.commit']['diagnostic']);
        self::assertSame(['permitted', '.agent-loop/init.json'], [$questions['git_actions.push']['current'], $questions['git_actions.push']['current_source']], 'A valid sibling stays readable.');

        $repair = $wizard->inspect(['git_actions.commit' => 'denied'])['changes'];
        self::assertSame([['denied', 'invalid_config', 'denied', 'manual_review']], array_map(static fn (array $change): array => [$change['before'], $change['before_source'], $change['after'], $change['apply']['status']], $repair), 'Repairing to denied is still proposed.');

        $this->writeConfig(['git_actions' => 'permitted']);
        $broken = $wizard->inspect(['git_actions.merge' => 'ask']);
        self::assertSame('invalid_config', array_column($broken['questions'], null, 'id')['git_actions.merge']['current_source']);
        self::assertSame('prerequisite_required', $broken['changes'][0]['apply']['status']);
    }

    /** @return iterable<string, array{string, string|bool|list<string>}> */
    public static function invalidGitActionAnswers(): iterable
    {
        yield 'unknown value' => ['git_actions.commit', 'always'];
        yield 'unset is not a choice' => ['git_actions.push', 'unset'];
        yield 'boolean' => ['git_actions.merge', true];
        yield 'list' => ['git_actions.pull_request', ['ask']];
    }

    /** @param string|bool|list<string> $value */
    #[DataProvider('invalidGitActionAnswers')]
    public function testInvalidGitActionAnswersAreRefusedInEveryMode(string $questionId, string|bool|array $value): void
    {
        $this->writePhpProject();

        [$exit, $stdout, $stderr] = $this->runWizard(['--next', '--answers=' . $this->answersFile([$questionId => $value])]);
        self::assertSame([1, ''], [$exit, $stdout]);
        self::assertStringContainsString($questionId . ' accepts only: denied, ask, permitted.', $stderr);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($questionId . ' accepts only: denied, ask, permitted.');
        (new InitWizardCommand($this->root))->inspect([$questionId => $value]);
    }

    /** @return iterable<string, array{int}> */
    public static function legacyAnswerVersions(): iterable
    {
        foreach ([1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12] as $version) {
            yield 'version ' . $version => [$version];
        }
    }

    #[DataProvider('legacyAnswerVersions')]
    public function testLegacyAnswersDocumentsRemainReadable(int $version): void
    {
        $this->writePhpProject();

        [$exit, $stdout, $stderr] = $this->runWizard(['--answers=' . $this->answersFile(['prompting.language' => 'de'], $version), '--format=json']);

        self::assertSame(0, $exit, $stderr);
        $payload = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([15, ['prompting.language']], [$payload['version'], array_column($payload['changes'], 'id')]);
    }

    /**
     * @param array<string, mixed> $config
     * @return string the bytes written
     */
    private function writeConfig(array $config): string
    {
        if (!is_dir($this->root . '/.agent-loop')) {
            mkdir($this->root . '/.agent-loop', 0o775, true);
        }
        $bytes = json_encode($config === [] ? new \stdClass() : $config, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n";
        file_put_contents($this->root . '/.agent-loop/init.json', $bytes);

        return $bytes;
    }

    private function git(string ...$arguments): void
    {
        exec('git -C ' . escapeshellarg($this->root) . ' ' . implode(' ', array_map('escapeshellarg', $arguments)) . ' 2>&1', $output, $exit);
        self::assertSame(0, $exit, implode("\n", $output));
    }

    /** @param list<string> $arguments */
    private function dispatch(array $arguments): int
    {
        ob_start();
        try {
            return (new Dispatcher($this->root))->run(['agent-loop', ...$arguments]);
        } finally {
            ob_end_clean();
        }
    }

    private function writePhpProject(): void
    {
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        file_put_contents($this->root . '/composer.json', json_encode([
            'autoload' => ['psr-4' => ['App\\' => 'src/']],
            'scripts' => ['test' => 'vendor/bin/phpunit', 'post-install-cmd' => 'echo ignored'],
        ], JSON_THROW_ON_ERROR));
    }

    private function writeJavaScriptProject(): void
    {
        mkdir($this->root . '/lib', 0o775, true);
        file_put_contents($this->root . '/lib/index.js', "export const x = 1;\n");
        file_put_contents($this->root . '/package.json', json_encode([
            'scripts' => ['test' => 'node --test', 'lint' => 'eslint .', 'start' => 'node lib/index.js'],
        ], JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $answers */
    private function answersFile(array $answers, int $version = InitWizardCommand::VERSION): string
    {
        $path = $this->root . '-answers-' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($path, json_encode(['version' => $version, 'answers' => $answers], JSON_THROW_ON_ERROR));
        $this->answerFiles[] = $path;

        return $path;
    }

    /** @var list<string> */
    private array $answerFiles = [];

    /**
     * @param list<string> $tokens
     * @return array{0: int, 1: string, 2: string}
     */
    private function runWizard(array $tokens): array
    {
        $stderrPath = $this->root . '-stderr';
        $command = sprintf(
            '%s %s setup wizard %s 2>%s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(dirname(__DIR__) . '/bin/agent-loop'),
            implode(' ', array_map('escapeshellarg', $tokens)),
            escapeshellarg($stderrPath),
        );
        $output = [];
        $exit = 0;
        exec('cd ' . escapeshellarg($this->root) . ' && ' . $command, $output, $exit);
        $stderr = is_file($stderrPath) ? (string) file_get_contents($stderrPath) : '';
        @unlink($stderrPath);

        return [$exit, $output === [] ? '' : implode("\n", $output) . "\n", $stderr];
    }

    private function removeTree(string $path): void
    {
        foreach ($this->answerFiles as $file) {
            @unlink($file);
        }
        if (!is_dir($path)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($path);
    }
}
