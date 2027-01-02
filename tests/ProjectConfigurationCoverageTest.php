<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use voku\AgentLoop\Init\GitActionPolicy;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\Init\InitContractSettings;
use voku\AgentLoop\Init\InitReviewPolicySettings;
use voku\AgentLoop\Workflow\DocumentationPathPattern;
use voku\AgentLoop\Init\InitValidationReuseSettings;
use voku\AgentLoop\Init\InitWizardCommand;
use voku\AgentLoop\Init\InitWorkflowPaths;

/**
 * Every `.agent-loop/init.json` leaf a reader accepts is classified, and the classification matches
 * docs/reference/configuration-coverage.md (#1632). A new option fails here until it is classified there.
 */
final class ProjectConfigurationCoverageTest extends TestCase
{
    private const string WIZARD = 'wizard';

    private const string DOC = __DIR__ . '/../docs/reference/configuration-coverage.md';

    /** Every init.json leaf => its class. The reasons are in the document. */
    private const array LEAVES = [
        'paths.skills_root' => self::WIZARD,
        'paths.subagents_root' => self::WIZARD,
        'paths.codex_hooks_root' => self::WIZARD,
        'paths.claude_hooks_root' => self::WIZARD,
        'paths.tools_root' => self::WIZARD,
        'paths.state_root' => self::WIZARD,
        'paths.board_root' => self::WIZARD,
        'paths.sessions_root' => self::WIZARD,
        'paths.learning_root' => self::WIZARD,
        'paths.recall_root' => self::WIZARD,
        'paths.map_root' => self::WIZARD,
        'agents.<agent>.status' => self::WIZARD,
        'agents.<agent>.maps_to' => self::WIZARD,
        'package_skills' => self::WIZARD,
        'package_subagents' => self::WIZARD,
        'extra_skills_roots' => self::WIZARD,
        'agent_skills' => self::WIZARD,
        'recall.document_manifests' => self::WIZARD,
        'map.languages' => self::WIZARD,
        'map.paths' => self::WIZARD,
        'map.phpstan_config' => self::WIZARD,
        'map.readers' => self::WIZARD,
        'analyzers' => self::WIZARD,
        'contract.focused_test_paths' => self::WIZARD,
        'contract.validation.prepare' => self::WIZARD,
        'contract.validation.checks' => self::WIZARD,
        'contract.validation.pre_review' => self::WIZARD,
        'contract.validation.remote_acceptance' => self::WIZARD,
        'contract.validation.external_ci' => self::WIZARD,
        'contract.interview' => self::WIZARD,
        'contract.interview_context' => self::WIZARD,
        'contract.workspace' => self::WIZARD,
        'contract.approval' => self::WIZARD,
        'prompting.language' => self::WIZARD,
        'planning.prose_review_profile' => self::WIZARD,
        'planning.blindspot_policy' => self::WIZARD,
        'prompting.blindspots.tone' => self::WIZARD,
        'interaction.human_explanations' => self::WIZARD,
        'interaction.decision_presentation' => self::WIZARD,
        'interaction.control_plane.enabled' => self::WIZARD,
        'interaction.control_plane.host' => self::WIZARD,
        'interaction.control_plane.port' => self::WIZARD,
        'workflow.future_work.mode' => self::WIZARD,
        'workflow.future_work.max_follow_up_slices' => self::WIZARD,
        'runtime.container.service' => self::WIZARD,
        'runtime.container.image' => self::WIZARD,
        'runtime.container.workdir' => self::WIZARD,
        'runtime.container.user' => self::WIZARD,
        'host_policy.publication' => self::WIZARD,
        'host_policy.reason' => self::WIZARD,
        'git_actions.commit' => self::WIZARD,
        'git_actions.push' => self::WIZARD,
        'git_actions.pull_request' => self::WIZARD,
        'git_actions.merge' => self::WIZARD,
        'review.attention_every_changes_required' => self::WIZARD,
        'review.reviewers' => self::WIZARD,
        'review.required_reviewers' => self::WIZARD,
        'review.documentation_paths' => self::WIZARD,
        'validation.reuse.git_independent_commands' => self::WIZARD,
        'external_issues.persistence' => self::WIZARD,
        'external_issues.tracked_sources' => self::WIZARD,
        'external_issues.tracked_destinations' => self::WIZARD,
    ];

    /** Wizard question => the init.json leaves it proposes, or null when it proposes none. */
    private const array QUESTION_TARGETS = [
        'map.languages' => 'map.languages',
        'map.paths' => 'map.paths',
        // Lists scripts as validation candidates; it never proposes contract.validation.
        'checks.composer_scripts' => null,
        'checks.package_scripts' => null,
        'checks.project_checks' => null,
        'prompting.language' => 'prompting.language',
        // Your own default in the user state directory, not project config.
        'personal.language' => null,
        'agent_skills.optional' => 'agent_skills',
        'review.attention_every_changes_required' => 'review.attention_every_changes_required',
        'review.reviewers' => 'review.reviewers',
        'review.required_reviewers' => 'review.required_reviewers',
        'interaction.human_explanations' => 'interaction.human_explanations',
        'interaction.decision_presentation' => 'interaction.decision_presentation',
        'git_actions.commit' => 'git_actions.commit',
        'git_actions.push' => 'git_actions.push',
        'git_actions.pull_request' => 'git_actions.pull_request',
        'git_actions.merge' => 'git_actions.merge',
        'planning.prose_review_profile' => 'planning.prose_review_profile',
        'planning.blindspot_policy' => 'planning.blindspot_policy',
        'prompting.blindspots.tone' => 'prompting.blindspots.tone',
        'workflow.future_work.mode' => 'workflow.future_work.mode',
        'contract.interview' => 'contract.interview',
        'contract.workspace' => 'contract.workspace',
        'contract.validation' => ['contract.validation.prepare', 'contract.validation.checks', 'contract.validation.pre_review', 'contract.validation.remote_acceptance', 'contract.validation.external_ci'],
        'workflow.future_work.max_follow_up_slices' => 'workflow.future_work.max_follow_up_slices',
        'contract.interview_context' => 'contract.interview_context',
        'contract.focused_test_paths' => 'contract.focused_test_paths',
        'runtime.container' => ['runtime.container.service', 'runtime.container.image', 'runtime.container.workdir', 'runtime.container.user'],
        'project.advanced' => [
            'paths.skills_root',
            'paths.subagents_root',
            'paths.codex_hooks_root',
            'paths.claude_hooks_root',
            'paths.tools_root',
            'paths.state_root',
            'paths.board_root',
            'paths.sessions_root',
            'paths.learning_root',
            'paths.recall_root',
            'paths.map_root',
            'agents.<agent>.status',
            'agents.<agent>.maps_to',
            'package_skills',
            'package_subagents',
            'extra_skills_roots',
            'recall.document_manifests',
            'map.phpstan_config',
            'map.readers',
            'analyzers',
            'interaction.control_plane.enabled',
            'interaction.control_plane.host',
            'interaction.control_plane.port',
            'host_policy.publication',
            'host_policy.reason',
            'validation.reuse.git_independent_commands',
            'review.documentation_paths',
            'external_issues.persistence',
            'external_issues.tracked_sources',
            'external_issues.tracked_destinations',
        ],
        'contract.approval' => 'contract.approval',
    ];

    /** Loader output that reports on the config instead of carrying a setting. */
    private const array DIAGNOSTICS = ['warnings', 'agent_skills_ignored', 'agent_skills_missing', 'map.languages_error', 'map.paths_error'];

    /** @var list<string> */
    private array $tempDirs = [];

    public function testEveryWizardQuestionNamesAClassifiedLeafAndEveryWizardLeafHasAQuestion(): void
    {
        self::assertSame(InitWizardCommand::QUESTION_IDS, array_keys(self::QUESTION_TARGETS));

        $targets = [];
        foreach (self::QUESTION_TARGETS as $target) {
            array_push($targets, ...(array) $target);
        }
        sort($targets);
        $wizardLeaves = array_keys(self::LEAVES);
        sort($wizardLeaves);
        // A leaf a question proposes is classified wizard, and a leaf classified wizard has a question.
        self::assertSame($wizardLeaves, $targets);
    }

    public function testTheClassifiedLeavesAreExactlyTheLeavesTheOwnersRead(): void
    {
        $defaults = (new InitConfigLoader($this->tempDir()))->load(null);
        $owned = [];
        foreach (self::flatten($defaults) as $path) {
            if (in_array($path, self::DIAGNOSTICS, true)) {
                continue;
            }
            // A map whose default is empty: its owner names the keys.
            $keys = match ($path) {
                'paths' => InitWorkflowPaths::KEYS,
                'agents' => ['<agent>.status', '<agent>.maps_to'],
                'runtime.container' => InitConfigLoader::RUNTIME_CONTAINER_KEYS,
                'git_actions' => GitActionPolicy::ACTIONS,
                default => null,
            };
            if ($keys === null) {
                $owned[] = $path;

                continue;
            }
            foreach ($keys as $key) {
                $owned[] = $path . '.' . $key;
            }
        }
        // Read at a Contract's base commit by their own owners, not by the loader.
        foreach (InitReviewPolicySettings::REVIEW_KEYS as $key) {
            $owned[] = 'review.' . $key;
        }
        foreach (InitReviewPolicySettings::PLANNING_KEYS as $key) {
            $owned[] = 'planning.' . $key;
        }
        foreach (InitContractSettings::VALIDATION_KEYS as $key) {
            $owned[] = 'contract.validation.' . $key;
        }
        $owned[] = 'contract.interview';
        $owned[] = 'contract.interview_context';
        $owned[] = 'contract.workspace';
        $owned[] = 'contract.approval';
        $owned[] = InitValidationReuseSettings::KEY;

        $owned = array_values(array_unique($owned));
        sort($owned);
        $classified = array_keys(self::LEAVES);
        sort($classified);
        self::assertSame($classified, $owned, 'classify every leaf in docs/reference/configuration-coverage.md and in this test');
    }

    public function testEveryClassifiedLeafIsReadByItsOwner(): void
    {
        $root = $this->tempDir();
        mkdir($root . '/.agent-loop', 0o775, true);
        mkdir($root . '/src', 0o775, true);
        mkdir($root . '/docs', 0o775, true);
        file_put_contents($root . '/phpstan.custom.neon', "parameters:\n");
        file_put_contents($root . '/docs/manifest.json', '{}');
        $config = [
            'paths' => array_combine(InitWorkflowPaths::KEYS, array_map(static fn (string $key): string => 'custom/' . $key, InitWorkflowPaths::KEYS)),
            'agents' => ['codex' => ['status' => 'supported', 'maps_to' => 'codex']],
            'package_skills' => false,
            'package_subagents' => false,
            'extra_skills_roots' => ['skills'],
            'agent_skills' => ['not-an-installed-skill'],
            'recall' => ['document_manifests' => ['docs/manifest.json']],
            'map' => ['languages' => ['typescript'], 'paths' => ['src'], 'phpstan_config' => 'phpstan.custom.neon'],
            'analyzers' => [['name' => 'types', 'command' => ['npx', 'tsc'], 'directory' => 'web', 'format' => 'lines'], ['name' => 'css', 'command' => ['stylelint']]],
            'contract' => [
                'focused_test_paths' => ['tests/*Test.php'],
                'validation' => [
                    'prepare' => ['make deps'],
                    'checks' => ['make test'],
                    'pre_review' => ['make lint'],
                    'remote_acceptance' => ['provider' => 'github_actions', 'workflow' => '.github/workflows/ci.yml', 'events' => ['pull_request'], 'covers' => ['make test' => ['tests' => ['Run tests']]]],
                    'external_ci' => ['make all' => 'docs/manifest.json'],
                ],
                'interview' => 'required',
                'interview_context' => ['docs'],
                'workspace' => 'isolated',
                'approval' => 'delegated',
            ],
            'prompting' => ['language' => 'de', 'blindspots' => ['tone' => 'direct']],
            'interaction' => [
                'human_explanations' => 'always',
                'decision_presentation' => 'html',
                'control_plane' => ['enabled' => true, 'host' => 'localhost', 'port' => 9099],
            ],
            'workflow' => ['future_work' => ['mode' => 'discover', 'max_follow_up_slices' => 3]],
            'runtime' => ['container' => ['service' => 'php', 'image' => 'php:8.4', 'workdir' => '/app', 'user' => 'www-data']],
            'host_policy' => ['publication' => 'host_managed', 'reason' => 'CI publishes'],
            'git_actions' => ['commit' => 'permitted', 'push' => 'ask', 'pull_request' => 'ask', 'merge' => 'denied'],
            'review' => ['attention_every_changes_required' => 2, 'reviewers' => ['correctness', 'security'], 'required_reviewers' => ['security'], 'documentation_paths' => ['docs/**']],
            'validation' => ['reuse' => ['git_independent_commands' => ['make lint']]],
            'external_issues' => ['persistence' => 'tracked', 'tracked_sources' => ['jira', 'github:owner/repo'], 'tracked_destinations' => ['git.example.com/team/project']],
        ];
        file_put_contents($root . '/.agent-loop/init.json', json_encode($config, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        foreach ([['init', '-q'], ['add', '-A'], ['-c', 'user.name=t', '-c', 'user.email=t@example.invalid', 'commit', '-q', '-m', 'config'], ['rev-parse', 'HEAD']] as $arguments) {
            $process = proc_open(['git', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]);
            self::assertIsString($output);
            $commit = trim($output);
            stream_get_contents($pipes[2]);
            self::assertSame(0, proc_close($process), 'git ' . implode(' ', $arguments));
        }

        $loaded = (new InitConfigLoader($root))->load('.agent-loop/init.json');
        self::assertSame([], $loaded['warnings']);
        // Read and refused as not installed: still a leaf the loader reads.
        self::assertStringContainsString('not-an-installed-skill', implode("\n", $loaded['agent_skills_ignored']));

        $read = [
            'paths' => $loaded['paths'],
            'agents' => $loaded['agents'],
            'package_skills' => $loaded['package_skills'],
            'package_subagents' => $loaded['package_subagents'],
            'extra_skills_roots' => $loaded['extra_skills_roots'],
            'recall' => $loaded['recall'],
            'map' => ['languages' => $loaded['map']['languages'], 'paths' => $loaded['map']['paths'], 'phpstan_config' => $loaded['map']['phpstan_config']],
            'analyzers' => $loaded['analyzers'],
            'contract' => [
                'focused_test_paths' => $loaded['contract']['focused_test_paths'],
                'validation' => $loaded['contract']['validation'] + [
                    'pre_review' => (new InitContractSettings($root))->committedPreReviewValidation($commit),
                    // Read for the acceptance list it covers, which is the Contract's: here the declared check.
                    'remote_acceptance' => (new InitContractSettings($root))->committedRemoteAcceptance($commit, ['make test']),
                    'external_ci' => array_column((new InitContractSettings($root))->committedExternalChecks($commit)['checks'], 'ci_file', 'command'),
                ],
            ],
            'prompting' => $loaded['prompting'],
            'interaction' => $loaded['interaction'],
            'workflow' => $loaded['workflow'],
            'runtime' => $loaded['runtime'],
            'host_policy' => $loaded['host_policy'],
            'git_actions' => $loaded['git_actions'],
            'external_issues' => $loaded['external_issues'],
            'review' => array_intersect_key((new InitReviewPolicySettings($root))->committedPolicy($commit), $config['review']) + [
                'documentation_paths' => array_map(
                    static fn (DocumentationPathPattern $pattern): string => $pattern->pattern,
                    (new InitReviewPolicySettings($root))->committedDocumentationPaths($commit),
                ),
            ],
            'validation' => ['reuse' => ['git_independent_commands' => (new InitValidationReuseSettings($root))->committedGitIndependentCommands($commit)['commands']]],
        ];
        $interview = (new InitContractSettings($root))->committedInterview($commit);
        $read['contract']['interview'] = $interview['mode'];
        $read['contract']['interview_context'] = $interview['context'];
        $read['contract']['workspace'] = (new InitContractSettings($root))->committedWorkspace($commit);
        $read['contract']['approval'] = (new InitContractSettings($root))->committedApproval($commit)['mode'];

        $expected = $config;
        unset($expected['agent_skills']);
        // Normalized by the reader, not echoed.
        $expected['map']['phpstan_config'] = $loaded['map']['phpstan_config'];
        self::assertIsString($loaded['map']['phpstan_config']);
        self::assertStringEndsWith('phpstan.custom.neon', $loaded['map']['phpstan_config']);
        // assertEquals: the order of object keys does not matter, the order of lists does.
        self::assertEquals($expected, $read);
    }

    public function testEveryLocallyOverridableKeyIsAClassifiedDocumentedSetting(): void
    {
        $document = file_get_contents(self::DOC);
        self::assertIsString($document);
        foreach (InitConfigLoader::LOCAL_OVERRIDE_KEYS as $key) {
            self::assertArrayHasKey($key, self::LEAVES, $key);
        }
        self::assertStringContainsString('Locally overridable in `.agent-loop/init.local.json`: `' . implode('`, `', InitConfigLoader::LOCAL_OVERRIDE_KEYS) . '`.', $document);
    }

    public function testTheDocumentClassifiesEveryLeafAsTheTestDoes(): void
    {
        $document = file_get_contents(self::DOC);
        self::assertIsString($document);
        preg_match_all('/^\| `([^`]+)` \|[^|]*\|[^|]*\| `(wizard|missing_useful|direct_edit)` \|/m', $document, $rows, PREG_SET_ORDER);
        $documented = [];
        foreach ($rows as $row) {
            self::assertArrayNotHasKey($row[1], $documented, $row[1] . ' is documented twice');
            $documented[$row[1]] = $row[2];
        }
        ksort($documented);
        $leaves = self::LEAVES;
        ksort($leaves);
        self::assertSame($leaves, $documented);
    }

    #[After]
    public function removeTempDirs(): void
    {
        foreach ($this->tempDirs as $dir) {
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($items as $item) {
                $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($dir);
        }
        $this->tempDirs = [];
    }

    /**
     * #1974: this repository lets a trusted CI run stand for `composer ci`. The declared jobs are the whole matrix of a pull
     * request, by the names GitHub reports, and they check out its head, not its merge. For PHP 8.3 their parts are all of
     * `composer ci`: its two scripts, and every share of the tests. PHP 8.5 leaves out the static script, and main runs
     * all parts on PHP 8.4.
     */
    public function testTheDeclaredRemoteAcceptanceMatchesTheCiWorkflow(): void
    {
        $config = json_decode((string) file_get_contents(__DIR__ . '/../.agent-loop/init.json'), true, 512, JSON_THROW_ON_ERROR);
        $declared = $config['contract']['validation']['remote_acceptance'] ?? null;
        self::assertIsArray($declared);
        $workflow = Yaml::parseFile(__DIR__ . '/../' . $declared['workflow']);
        $tests = $workflow['jobs']['tests'];

        self::assertSame(['pull_request'], $declared['events']);
        self::assertArrayHasKey('pull_request', $workflow['on']);
        self::assertArrayNotHasKey('name', $tests, 'a job name would replace the declared ones');
        self::assertArrayNotHasKey('if', $tests);
        $matrix = $tests['strategy']['matrix'];
        self::assertSame(['php', 'part', 'exclude'], array_keys($matrix));
        self::assertSame('${{ fromJSON(github.event_name == \'pull_request\' && \'["8.3", "8.5"]\' || \'["8.4"]\') }}', $matrix['php']);
        self::assertSame([['php' => '8.5', 'part' => 'static']], $matrix['exclude'], 'every other left out part is a part that no pull request runs');
        $jobs = [];
        foreach (['8.3', '8.5'] as $php) {
            foreach ($matrix['part'] as $part) {
                if (!in_array(['php' => $php, 'part' => $part], $matrix['exclude'], true)) {
                    $jobs[] = 'tests (' . $php . ', ' . $part . ')';
                }
            }
        }
        self::assertSame(['composer ci' => array_fill_keys($jobs, ['Run this part of composer ci'])], $declared['covers']);

        $steps = array_values(array_filter($tests['steps'], static fn (array $step): bool => ($step['name'] ?? null) === 'Run this part of composer ci'));
        self::assertCount(1, $steps);
        self::assertSame([], array_intersect(['if', 'continue-on-error'], array_keys($steps[0])));
        $scripts = json_decode((string) file_get_contents(__DIR__ . '/../composer.json'), true, 512, JSON_THROW_ON_ERROR)['scripts'];
        self::assertSame(['@ci:static', '@test'], $scripts['ci'], 'a new script of `composer ci` needs a part that runs it');
        self::assertSame('${{ matrix.part }}', $steps[0]['env']['PART']);
        self::assertSame(<<<'RUN'
            if [ "$PART" = static ]; then
              composer ci:static
            else
              php tools/test-part.php "$PART" > "$RUNNER_TEMP/phpunit-part.xml"
              composer test -- --configuration="$RUNNER_TEMP/phpunit-part.xml"
            fi

            RUN, $steps[0]['run']);
        $shares = count($matrix['part']) - 1;
        self::assertSame(
            ['static', ...array_map(static fn (int $share): string => $share . '/' . $shares, range(1, $shares))],
            $matrix['part'],
            'without every share, tests are left out and CI stays green',
        );
        self::assertArrayNotHasKey('continue-on-error', $tests);
        self::assertStringStartsWith('actions/checkout@', $tests['steps'][0]['uses']);
        self::assertSame('${{ github.event.pull_request.head.sha || github.sha }}', $tests['steps'][0]['with']['ref']);
    }

    /**
     * @param array<array-key, mixed> $values
     *
     * @return list<string>
     */
    private static function flatten(array $values, string $prefix = ''): array
    {
        $paths = [];
        foreach ($values as $key => $value) {
            $path = $prefix . $key;
            if (is_array($value) && $value !== [] && !array_is_list($value)) {
                array_push($paths, ...self::flatten($value, $path . '.'));

                continue;
            }
            $paths[] = $path;
        }

        return $paths;
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/agent-loop-config-coverage-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o775, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }
}
