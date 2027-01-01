<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use InvalidArgumentException;
use JsonException;
use RuntimeException;
use stdClass;
use Throwable;
use voku\AgentLoop\AgentGuidance\HostSessionBinding;
use voku\AgentLoop\AgentGuidance\InteractionPreference;
use voku\AgentLoop\AgentGuidance\InteractionPreferenceStore;
use voku\AgentLoop\Execution\EffectiveReviewPolicy;
use voku\AgentLoop\Execution\ExecutionProfile;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ExecutionStateStore;
use voku\AgentLoop\Execution\ReviewerCatalog;
use voku\AgentLoop\FutureWorkMode;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Workflow\WorkflowPresentationLanguage;
use voku\AgentMap\Language\Languages;
use voku\AgentMap\Language\PhpLanguage;
use voku\AgentMap\Language\TypeScriptLanguage;

/**
 * The setup wizard as a versioned question contract over existing setup evidence.
 *
 * Every run asks the same core questions in the same order; evidence only decides
 * whether a conditional question is asked and what its default is. Answers are
 * validated and turned into changes with provenance, each routed to the writer that
 * already owns it (the evidence-guarded `setup apply` for the project language, the
 * user's default-language preference for a personal language, a reviewed fragment for
 * map, skills and review policy). The step protocol
 * (`--next`) and the terminal flow (`--interactive`) walk the same questions one at a
 * time; Loop owns their order and progression. The wizard itself never writes a file
 * and never runs a project script, so rerunning it is always safe.
 */
final readonly class InitWizardCommand
{
    public const string SCHEMA = 'agent-loop.setup-wizard';
    /** Version 11 adds the container runtime (#1632); version 13 adds contract.approval; version 14 the planning choices (#1974); version 15 the checks of every language (#1868). */
    public const int VERSION = 15;

    /** Answers files of every version share one shape. */
    private const array ANSWERS_VERSIONS = [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13, 14, 15];

    /** What answering a question touches; nothing runs without confirmation. */
    private const array CONSEQUENCES = [
        'map.languages' => 'Sets map.languages: the languages map build indexes.',
        'map.paths' => 'Sets map.paths: the directories map build indexes. The map is built only after confirmation.',
        'checks.composer_scripts' => 'Lists the scripts as Contract validation candidates; nothing is executed.',
        'checks.package_scripts' => 'Lists the scripts as Contract validation candidates; nothing is executed.',
        'checks.project_checks' => 'Lists the commands as Contract validation candidates; nothing is executed.',
        'prompting.language' => 'Changes prompting.language in .agent-loop/init.json through setup apply after confirmation; it applies to everyone working on this project.',
        'personal.language' => 'Changes only your own default language in your user state directory through workflow interaction --default-language after confirmation; never tracked project config.',
        'agent_skills.optional' => 'Sets agent_skills; setup install-assets then projects the selected skills, after confirmation.',
        'review.attention_every_changes_required' => self::REVIEW_CONSEQUENCE,
        'review.reviewers' => self::REVIEW_CONSEQUENCE,
        'review.required_reviewers' => self::REVIEW_CONSEQUENCE,
        'planning.prose_review_profile' => 'Sets the profile the planner proposes for confirmed pure-prose tasks; required reviewers and Contract approval remain authoritative.',
        'planning.blindspot_policy' => 'Guides the planner about when to propose a blind-spot review; the selected plan and required reviewers remain authoritative.',
        'interaction.human_explanations' => 'Sets when agents generate decision explanations; approval authority is unchanged.',
        'interaction.decision_presentation' => 'Sets the preferred decision presentation (CLI or HTML); approval authority is unchanged.',
        'git_actions.commit' => self::GIT_COMMIT_CONSEQUENCE,
        'git_actions.push' => self::GIT_ACTION_CONSEQUENCE,
        'git_actions.pull_request' => self::GIT_ACTION_CONSEQUENCE,
        'git_actions.merge' => self::GIT_ACTION_CONSEQUENCE,
        'prompting.blindspots.tone' => 'Sets how bluntly blind-spot reviews present findings.',
        'workflow.future_work.mode' => 'After completion, focus stops, discover reports opportunities and invest may prepare candidates. No mode authorizes execution.',
        'contract.interview' => 'Once committed at the Contract base, required means a human must answer or waive each interview question before approval. Invalid values require the interview.',
        'contract.workspace' => 'Shared uses your checkout. Isolated creates a separate Git worktree at the Contract base and needs preparation. Approval covers the committed policy and prepare commands.',
        'contract.validation' => 'Focused local checks give early feedback. remote_acceptance waits for trusted CI on the exact candidate. external_ci does not: Loop finishes without that check and says it did not verify it. Review each changed key and commit before planning. No commands run or gain approval here.',
        'workflow.future_work.max_follow_up_slices' => 'Only invest uses this limit. Preparing candidates grants no execution authority.',
        'contract.interview_context' => 'Replaces the Markdown sources searched for project rules during interviews. An empty list clears them.',
        'contract.focused_test_paths' => 'After maintainer review and commit, matching test files may enter approved scope without another approval. Use narrow test globs.',
        'project.advanced' => 'Review each named setting manually. Paths require migration, disabling packaged assets can remove workflow support, aliases redirect hosts, extra roots and manifests add trusted inputs, PHPStan config can execute code, the UI needs a trusted loopback endpoint, host-managed publication relaxes projected restrictions, incorrect Git independence can reuse stale checks, documentation paths remove review for the files they match and tracked external issues let board commands write tracker text into card files (they need tracked_sources and tracked_destinations). The wizard writes nothing; a setting applies as soon as it is in init.json or, where its owner reads the committed file, once committed.',
        'runtime.container' => 'Generated hooks target the configured container after sync. If it is unavailable they fall back to the host. This proposal starts no container and changes no hooks.',
        'contract.approval' => 'Once committed at the Contract base and at HEAD, delegated lets the acting agent approve the first revision of a task under its own name. The record says delegated, never human. Later revisions, open questions, Attention, risk acceptance and Git permissions stay with you. To keep reviews mandatory, commit review.required_reviewers; to keep a human look at requirements, commit contract.interview: required. Invalid values read as human. A workflow preference, not a security boundary.',
    ];

    private const string GIT_COMMIT_CONSEQUENCE = 'Sets git_actions.commit. Once committed, permitted is the project\'s standing permission for agents to commit finished work without asking, ask asks each time and denied forbids commits; pipeline commit_authority, approval and host rules still win.';
    private const string GIT_ACTION_CONSEQUENCE = 'Sets this git_actions key; agents read it as guidance. It grants no permission: pipeline commit_authority, approval, CI and merge gates and host rules still win, and host_policy deny rules are unchanged.';

    private const string REVIEW_CONSEQUENCE = 'Sets this part of the review section. Plans read it only once it is committed at a Contract base commit; existing and recovered Runs keep their frozen plan.';

    /**
     * The prompts that embed values, as sprintf templates. The interactive form matches a prompt against them to
     * translate the text around the values; every other prompt is translated by its exact English text.
     */
    public const array PROMPT_TEMPLATES = [
        'agent_skills.optional' => 'Which additional voku/agent-skills skills should be projected for this project? (%s are always installed)',
        'checks' => 'Which declared %s scripts should be offered as Contract validation candidates?',
        'runtime.container' => 'Advanced: change the hook runtime? Enter a JSON object with %s. Omit unchanged keys.',
        'project.advanced' => 'Advanced: change individual settings as a JSON object with dotted keys. Omit unchanged settings. agents replaces the alias map (status, maps_to). Null defaults mean inherited or unset. Defaults: %s. Git-independent commands committed at HEAD: %s',
        'planning.review_stages' => 'Review stages after applying the committed project policy: %s.',
        // Before the next one: a prompt is matched against these templates in order, and that one matches this text too.
        'contract.validation.external_ci_more' => 'External CI: this project tracks %s and %s more. Recommended: focused checks in Loop (checks, pre_review), the full suite in external CI (external_ci maps each command to the file that runs it). Read the file first; Loop proposes no command from it.',
        'contract.validation.external_ci' => 'External CI: this project tracks %s. Recommended: focused checks in Loop (checks, pre_review), the full suite in external CI (external_ci maps each command to the file that runs it). Read the file first; Loop proposes no command from it.',
        'contract.validation.no_external_ci' => 'External CI: no tracked GitHub or GitLab CI file found, so no handoff is recommended. Keep the full suite in checks.',
    ];

    /** How many tracked CI files the contract.validation advice names; the question's file list stays complete. */
    private const int CI_FILES_NAMED = 3;

    /** The review.reviewers answer that removes the key, so each profile keeps its own reviewers. */
    public const string PRESET = 'preset';

    /** The profile setup recommends; review.reviewers then keeps its preset reviewers. */
    private const ExecutionProfileName RECOMMENDED_PROFILE = ExecutionProfileName::STANDARD;

    /** Question ID => key of the init.json review section. */
    private const array REVIEW_QUESTIONS = [
        'review.attention_every_changes_required' => 'attention_every_changes_required',
        'review.reviewers' => 'reviewers',
        'review.required_reviewers' => 'required_reviewers',
    ];

    /** Stable IDs in their fixed order. A new question gets a new ID and a new schema version. */
    public const array QUESTION_IDS = [
        'map.languages',
        'map.paths',
        'checks.composer_scripts',
        'checks.package_scripts',
        'checks.project_checks',
        'prompting.language',
        'personal.language',
        'agent_skills.optional',
        'review.attention_every_changes_required',
        'review.reviewers',
        'review.required_reviewers',
        'interaction.human_explanations',
        'interaction.decision_presentation',
        'git_actions.commit',
        'git_actions.push',
        'git_actions.pull_request',
        'git_actions.merge',
        'planning.prose_review_profile',
        'planning.blindspot_policy',
        'prompting.blindspots.tone',
        'workflow.future_work.mode',
        'contract.interview',
        'contract.workspace',
        'contract.validation',
        'workflow.future_work.max_follow_up_slices',
        'contract.interview_context',
        'contract.focused_test_paths',
        'runtime.container',
        'project.advanced',
        'contract.approval',
    ];

    /** How a skipped optional question is recorded in the normalized answers. */
    public const array SKIP = ['action' => 'skip'];

    private const int MAX_ANSWERS_BYTES = 65536;

    public function __construct(private string $rootPath)
    {
    }

    /** @param list<string> $tokens */
    public function run(array $tokens): int
    {
        try {
            $usage = 'Usage: agent-loop setup wizard [--answers=<file.json>] [--next] [--format=json], or agent-loop setup wizard --interactive';
            $answers = null;
            $answersVersion = null;
            $answersFile = null;
            $next = false;
            $interactive = false;
            foreach ($tokens as $token) {
                if (str_starts_with($token, '--answers=') && $answers === null) {
                    $answersFile = substr($token, strlen('--answers='));
                    [$answersVersion, $answers] = $this->readAnswers($answersFile);
                    continue;
                }
                $next = $next || $token === '--next';
                $interactive = $interactive || $token === '--interactive';
                if (!in_array($token, ['--format=json', '--next', '--interactive'], true)) {
                    throw new InvalidArgumentException($usage);
                }
            }
            if ($interactive) {
                if ($answers !== null || $next) {
                    throw new InvalidArgumentException($usage);
                }

                // The person reads the questions in the resolved language; the JSON this run prints stays English.
                return (new InitWizardInteractive($this, InitWizardInteractive::lines(\STDIN), static function (string $text): void {
                    fwrite(\STDERR, $text);
                }, WorkflowPresentationLanguage::resolve($this->rootPath)->catalog()))->run();
            }
            $result = $next ? $this->next($answers ?? []) : $this->inspect($answers);
            // A skipped answer sets nothing, so it does not need the changed meaning confirmed.
            if ($answersVersion === 1 && array_key_exists('personal.language', $answers) && $answers['personal.language'] !== self::SKIP) {
                $result['warnings'][] = '[WARN] setup wizard: this version 1 answers file sets personal.language, which now means your default language for every host session (version 1: this host session only). Write version 2 to confirm.';
            }
            if ($answersFile !== null && in_array(ProjectLayout::CONFIG_RELATIVE, array_column($result['changes'] ?? [], 'target'), true)) {
                $result['apply_answers'] = ['preview' => $this->cliPath() . ' setup apply --answers=' . escapeshellarg($answersFile) . ' --dry-run'];
            }
            echo self::encode($result) . "\n";

            return 0;
        } catch (InvalidArgumentException | JsonException | RuntimeException $exception) {
            fwrite(\STDERR, '[FAIL] setup wizard: ' . $exception->getMessage() . "\n");

            return 1;
        }
    }

    /** @param array<string, mixed> $result */
    public static function encode(array $result): string
    {
        return json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * The step protocol: the first question in contract order without an answer, with the
     * actions it allows and what each touches; once every question is answered or skipped,
     * the same result as a full `--answers` run. The caller relays questions; it never picks
     * the next one, so the same partial answers always give the same step.
     *
     * @param array<string, mixed> $answers question ID => answer, possibly partial
     * @return array<string, mixed>
     */
    public function next(array $answers): array
    {
        $result = $this->inspect($answers);
        $asked = $result['questions'];
        foreach ($asked as $position => $question) {
            if (!array_key_exists($question['id'], $answers)) {
                return [
                    'schema' => self::SCHEMA,
                    'version' => self::VERSION,
                    'mode' => 'read_only',
                    'evidence_sha256' => $result['evidence_sha256'],
                    'progress' => ['position' => $position + 1, 'total' => count($asked), 'answered' => array_keys($result['answers'] instanceof stdClass ? [] : $result['answers'])],
                    'step' => [
                        ...$question,
                        'actions' => WizardActions::describe(
                            $question,
                            $this->recommendedProposes($answers, $question),
                            $question['consequence'],
                            self::REVIEW_QUESTIONS[$question['id']] ?? null,
                        ),
                    ],
                    'execution' => 'not_authorized',
                    'warnings' => $result['warnings'],
                ];
            }
        }

        return ['progress' => ['position' => count($asked), 'total' => count($asked), 'answered' => array_column($asked, 'id')], 'step' => null, ...$result];
    }

    /**
     * @param array<string, mixed>|null $answers question ID => answer
     * @return array<string, mixed>
     */
    public function inspect(?array $answers = null): array
    {
        $evidence = (new InitRecommendCommand($this->rootPath))->inspect();
        $plan = (new InitPlanCommand($this->rootPath))->inspect();
        $config = (new InitConfigLoader($this->rootPath))->load((new ProjectLayout($this->rootPath))->configPath());
        $session = HostSessionBinding::fromEnvironment();
        $store = $session->directory === null ? null : new InteractionPreferenceStore($session->directory);
        try {
            $preference = $session->preference();
            $defaultLanguage = $store?->defaultLanguage();
            $hasSharedDefault = $store?->hasSharedDefault() ?? false;
        } catch (Throwable) {
            // Like WorkflowPresentationLanguage: an unreadable host preference counts as none.
            $preference = null;
            $defaultLanguage = null;
            $hasSharedDefault = false;
        }

        $questions = [];
        $skipped = [];
        // An init.json that is not valid JSON, or not a readable file, is ignored by every reader; its values are defaults, not configuration.
        $configUnreadable = InitConfigLoader::isUnreadable($config['warnings']);
        $reviewPolicy = $this->reviewPolicy();
        $interactionSettings = new InitInteractionSettings($this->rootPath);
        $interaction = $interactionSettings->inspect($config);
        $gitActions = GitActionPolicy::fromConfig($config);
        $policyQuestions = $this->policyQuestions($configUnreadable, $reviewPolicy['committed']['commit']);
        $reviewQuestions = $this->reviewQuestions($reviewPolicy['working_tree'], $reviewPolicy['committed']);
        if ($answers !== null && array_key_exists('review.required_reviewers', $answers)) {
            $requiredQuestion = array_column($reviewQuestions, null, 'id')['review.required_reviewers'];
            $proposedRequired = $this->normalizeAnswer($requiredQuestion, $answers['review.required_reviewers']);
            if (is_array($proposedRequired) && $proposedRequired !== []) {
                foreach ($policyQuestions as &$question) {
                    if ($question['id'] !== 'planning.prose_review_profile') {
                        continue;
                    }
                    $question['options'] = array_values(array_diff($question['options'], ['manual']));
                    unset($question['profile_descriptions']['manual']);
                    if ($question['current'] === 'manual') {
                        $question['current'] = null;
                        $question['current_source'] = 'invalid_config';
                        $question['default'] = 'project_default';
                        $question['default_source'] = 'agent-loop default';
                    }
                }
                unset($question);
            }
        }
        $container = $config['runtime']['container'];
        $runtimeWarnings = array_values(array_filter($config['warnings'], static fn (string $warning): bool => str_starts_with($warning, '[WARN] setup config: runtime')));
        $policyQuestions[] = $this->question('runtime.container', 'project', 'container_json', false, sprintf(self::PROMPT_TEMPLATES['runtime.container'], implode(', ', InitConfigLoader::RUNTIME_CONTAINER_KEYS)), [
            'current' => $container === [] ? null : json_encode($container, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'current_source' => match (true) {
                $container !== [] => ProjectLayout::CONFIG_RELATIVE,
                $configUnreadable || $runtimeWarnings !== [] => 'invalid_config',
                default => 'not_configured',
            },
            'default' => '{}',
            'default_source' => 'no changes',
            ...($runtimeWarnings === [] ? [] : ['diagnostic' => implode(' ', $runtimeWarnings)]),
        ]);
        $policyQuestions[] = $this->advancedQuestion($reviewPolicy['committed']['commit']);
        $policyQuestions[] = $this->choiceQuestion(self::configRoot($this->rootPath), $configUnreadable, $reviewPolicy['committed']['commit'], 'contract.approval', 'Who approves a new Contract: a named human, or the acting agent under its own name?', [InitContractSettings::APPROVAL_HUMAN, InitContractSettings::APPROVAL_DELEGATED], InitContractSettings::APPROVAL_HUMAN);
        $allQuestions = [
            ...$this->questions($evidence, $config, $configUnreadable, $preference, $defaultLanguage),
            ...$reviewQuestions,
            ...$interaction['questions'],
            ...$this->gitActionQuestions($gitActions, $config['warnings']),
            ...$policyQuestions,
        ];
        // The developer's own init.local.json value, shown beside the project question it overrides for them alone
        // (#1845, #1868 decision 10). The wizard never reads it as the current value and never proposes a change to it.
        $localOverrides = (new InitConfigLoader($this->rootPath))->localOverrides($config['prompting'])['overridden'];
        foreach ($allQuestions as $order => $question) {
            if (isset($localOverrides[$question['id']])) {
                $question['local_override'] = $localOverrides[$question['id']];
            }
            // Raw repair values belong only in the proposed change, never in the prompt.
            unset($question['invalid_value']);
            $question = ['order' => $order + 1, ...$question, 'consequence' => self::CONSEQUENCES[$question['id']]];
            if (isset($question['skipped_because'])) {
                $skipped[] = ['id' => $question['id'], 'order' => $question['order'], 'reason' => $question['skipped_because']];
                continue;
            }
            $questions[] = [...$question, 'allowed_actions' => WizardActions::allowedActions($question)];
        }

        $result = [
            'schema' => self::SCHEMA,
            'version' => self::VERSION,
            'mode' => 'read_only',
            'evidence_sha256' => $plan['evidence_sha256'],
            'questions' => $questions,
            'skipped' => $skipped,
            'review_policy' => $reviewPolicy,
        ];
        if ($answers !== null) {
            $configWarnings = array_values(array_filter($evidence['warnings'], static fn (string $warning): bool => str_contains($warning, 'setup config:')));
            $normalized = $this->validate($answers, $questions, $skipped);
            $explicit = self::explicitAnswers($answers);
            $result += $this->evaluate($normalized, $questions, $session, $store !== null && $hasSharedDefault, $configWarnings, $this->storedLanguages($config), $explicit);
            // Asked questions these answers leave out propose nothing. Listing them keeps a host that stops
            // before `--next` returns `step: null` from presenting an incomplete run as finished.
            $result['unanswered'] = array_values(array_diff(array_column($questions, 'id'), array_keys($normalized)));
            $review = $this->reviewProposal($normalized, $reviewPolicy['working_tree'], $explicit);
            if ($review !== null) {
                $result['review_policy']['proposed'] = $review['proposed'];
                array_push($result['changes'], ...$review['changes']);
                array_push($result['next_actions'], ...$review['next_actions']);
            }
            array_push($result['changes'], ...$interactionSettings->changes($normalized, $interaction, $explicit));
            array_push($result['changes'], ...$this->gitActionChanges($normalized, $gitActions, $explicit));
            foreach ($policyQuestions as $question) {
                $id = $question['id'];
                $value = $normalized[$id] ?? null;
                if ($value === null || $value === self::SKIP) {
                    continue;
                }
                $pinDefault = isset($explicit[$id]) && WizardActions::defaultSourced($question);
                if ($value === $question['current'] && !$pinDefault) {
                    continue;
                }
                if ($id === 'project.advanced') {
                    if (isset($explicit[$id])) {
                        $change = $this->advancedChange($value, $question['current'], $question['current_source'], array_keys($question['setting_defaults']));
                        if ($change !== null) {
                            $result['changes'][] = $change;
                        }
                    }
                    continue;
                }
                $fragment = $value;
                if ($id === 'contract.validation' || $id === 'runtime.container') {
                    $patch = $id === 'runtime.container' ? InitConfigLoader::runtimePatch($value) : InitContractSettings::validationPatch($value);
                    $before = json_decode($question['current'] ?? '{}', true, 512, JSON_THROW_ON_ERROR);
                    $value = array_replace($before, $patch);
                    if ($before === $value) {
                        continue;
                    }
                    $question['current'] = $before;
                    $fragment = $patch;
                }
                foreach (array_reverse(explode('.', $id)) as $key) {
                    $fragment = [$key => $fragment];
                }
                $apply = ['status' => 'manual_review', 'fragment' => $fragment];
                if (str_starts_with($id, 'planning.')) {
                    $key = substr($id, strlen('planning.'));
                    try {
                        $planningPlan = (new InitPlanCommand($this->rootPath))->inspectPlanning($key, $value);
                        $base = $this->cliPath() . sprintf(' setup apply --planning-key=%s --planning-value=%s --evidence-sha256=%s --accept=planning', $key, $value, $planningPlan['evidence_sha256']);
                        $apply = ['status' => 'supported', 'preview' => $base . ' --dry-run', 'command' => $base . ' --yes', 'instruction' => 'Commit .agent-loop/init.json after applying: enter reads only the committed values. Before applying another planning choice, rerun the wizard so its evidence reflects the updated config.'];
                    } catch (RuntimeException | InvalidArgumentException | JsonException $exception) {
                        $apply = ['status' => 'prerequisite_required', 'prerequisite' => $exception->getMessage()];
                    }
                }
                if ($id === 'runtime.container') {
                    $apply['instruction'] = 'Merge only the named keys under runtime.container. Review the target and sync Git hooks separately.';
                } elseif ($id === 'contract.validation') {
                    $apply['instruction'] = 'Replace only the named keys under contract.validation. Preserve omitted keys and review commands and CI coverage before committing.';
                }
                $result['changes'][] = [
                    'id' => $id,
                    'target' => ProjectLayout::CONFIG_RELATIVE,
                    'pointer' => '/' . str_replace('.', '/', $id),
                    'before' => $question['current'] ?? $question['invalid_value'] ?? null,
                    'before_source' => $question['current_source'],
                    'after' => $value,
                    'apply' => $apply,
                ];
            }
            // Apply the host contract after all owners have appended their proposals.
            foreach (array_keys($result['changes']) as $index) {
                $result['changes'][$index]['requires_confirmation'] = true;
            }
        }

        return $result + [
            'file_changes' => [],
            'execution' => 'not_authorized',
            'warnings' => $evidence['warnings'],
        ];
    }

    /**
     * @param array<string, mixed> $evidence
     * @param array<string, mixed> $config
     * @return list<array<string, mixed>>
     */
    private function questions(array $evidence, array $config, bool $configUnreadable, ?InteractionPreference $preference, ?string $defaultLanguage): array
    {
        $languageWarning = array_intersect(['[WARN] setup config: prompting.language must be a BCP 47 language tag', '[WARN] setup config: prompting must be an object'], $config['warnings']) !== [];
        $map = $evidence['map'];
        $configuredLanguages = $config['map']['languages'] ?? null;
        $configuredPaths = $config['map']['paths'] ?? null;
        $mapPaths = array_values(array_unique([...$map['paths'], ...($map['typescript_paths'] ?? [])]));
        $composerScripts = $evidence['quality']['composer_scripts'];
        $languagePrompt = 'Which languages should agent-map index?';
        if (in_array(TypeScriptLanguage::NAME, $map['languages'] ?? [], true) || in_array(TypeScriptLanguage::NAME, $configuredLanguages ?? [], true)) {
            $languagePrompt .= ' ' . InitRecommendCommand::TYPESCRIPT_TRUST;
        }
        $known = $config['map']['languages_error'] === null ? InitMapSettings::known($config['map']['readers']) : Languages::known();
        $needed = $this->neededFor($known);
        $packageScripts = $evidence['quality']['package_scripts'] ?? [];
        // What is configured, valid or not, stays a question.
        $withoutMap = $mapPaths === [] && !$configUnreadable && $configuredLanguages === null && $configuredPaths === null
            && $config['map']['languages_error'] === null && $config['map']['paths_error'] === null
            ? InitProjectLanguages::withoutMap($evidence['languages'], $known, $map['missing'] ?? []) : null;

        return [
            $withoutMap !== null ? ['id' => 'map.languages', 'skipped_because' => $withoutMap] : $this->question('map.languages', 'project', 'multi_choice', true, $languagePrompt, [
                'options' => $known->names(),
                ...($needed === [] ? [] : ['option_details' => $needed]),
                'default' => $map['languages'] ?? [PhpLanguage::NAME],
                'default_source' => $map['languages_source'] ?? 'agent-loop default',
                'current' => $configuredLanguages,
                'current_source' => $configuredLanguages !== null ? '.agent-loop/init.json' : ($config['map']['languages_error'] === null && !$configUnreadable ? 'not_configured' : 'invalid_config'),
            ]),
            $withoutMap !== null ? ['id' => 'map.paths', 'skipped_because' => $withoutMap] : $this->question('map.paths', 'project', 'path_list', true, 'Which directories should agent-map index?', [
                'default' => $mapPaths,
                'default_source' => $map['source'] ?? ($mapPaths === [] ? 'no_evidence' : 'directory-presence'),
                'current' => $configuredPaths,
                'current_source' => $configuredPaths !== null
                    ? '.agent-loop/init.json'
                    : ($config['map']['paths_error'] === null ? 'not_configured' : 'invalid_config'),
            ]),
            $this->scriptQuestion('checks.composer_scripts', $composerScripts, $evidence['quality']['source'], 'composer.json'),
            $this->scriptQuestion('checks.package_scripts', $packageScripts, $evidence['quality']['package_source'] ?? null, 'package.json'),
            $this->projectCheckQuestion($evidence['quality']['project_checks']),
            $this->question('prompting.language', 'project', 'bcp47', true, 'Which language should this project use by default for agent explanations?', [
                'default' => $evidence['prompting']['language'],
                'default_source' => $evidence['prompting']['source'],
                'current' => $evidence['prompting']['language'],
                // The value then is the built-in default, not what init.json says. An init.json without
                // prompting.language still leaves the default in force (#1632).
                'current_source' => match (true) {
                    $configUnreadable || $languageWarning => 'invalid_config',
                    $this->storedPromptingValue('language') === null => 'agent-loop default',
                    default => $evidence['prompting']['source'],
                },
            ]),
            $this->question('personal.language', 'personal', 'bcp47_or_inherit', false, 'Which language do you personally want decision cards in, in every host session? (inherit follows the project)', [
                'default' => 'inherit',
                'default_source' => 'project_language',
                'current' => $defaultLanguage ?? 'inherit',
                'current_source' => $defaultLanguage === null ? 'project_language' : 'user_default',
                // A language set for this session only still wins over the default while it lasts.
                'session_override' => $preference?->language,
                'storage' => 'your default language in the user state directory; never tracked project config',
            ]),
            $this->agentSkillsQuestion($config),
        ];
    }

    /**
     * The voku/agent-skills skills beyond the default exports, read from the installed package.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function agentSkillsQuestion(array $config): array
    {
        if (FirstPartyPackageCatalog::packageRoot('voku/agent-skills') === null && !FirstPartyPackageCatalog::isOwnerRepository($this->rootPath, 'voku/agent-skills')) {
            return ['id' => 'agent_skills.optional', 'skipped_because' => 'voku/agent-skills is not installed'];
        }
        $options = FirstPartyPackageCatalog::optionalAgentSkills($this->rootPath);
        if ($options === []) {
            return ['id' => 'agent_skills.optional', 'skipped_because' => 'voku/agent-skills offers no skills beyond the default exports'];
        }
        $configured = is_array($config['agent_skills'] ?? null) ? array_values(array_intersect($options, $config['agent_skills'])) : [];

        return $this->question('agent_skills.optional', 'project', 'multi_choice', false, sprintf(self::PROMPT_TEMPLATES['agent_skills.optional'], implode(', ', FirstPartyPackageCatalog::AGENT_SKILLS_EXPORTS)), [
            'options' => $options,
            // Opt-in: every projected skill lands in each host session's skill list.
            'default' => [],
            'default_source' => 'opt_in',
            'current' => $configured === [] ? null : $configured,
            'current_source' => $configured === [] ? 'not_configured' : '.agent-loop/init.json',
            // Configured entries the installed package or the default exports made obsolete; they do not block a Run.
            'ignored' => $config['agent_skills_ignored'] ?? [],
        ]);
    }

    /**
     * Whether taking the recommendation would propose anything: a change, a command or a
     * validation candidate for this question. Comparing the recommendation with `current` is
     * not enough; an unconfigured map.languages recommending php proposes nothing.
     *
     * @param array<string, mixed> $answers
     * @param array<string, mixed> $question
     */
    private function recommendedProposes(array $answers, array $question): bool
    {
        if (isset(self::REVIEW_QUESTIONS[$question['id']]) && $question['current_source'] === 'invalid_config') {
            // Any answer is part of the replacement of an invalid review section, even the default.
            return true;
        }
        if ($question['default'] === [] && $question['required']) {
            return false;
        }
        try {
            $result = $this->inspect([...$answers, $question['id'] => ['action' => 'recommended']]);
        } catch (InvalidArgumentException) {
            // The recommendation itself is refused (an evidence path such as `.`); choosing it
            // fails with that reason, so the step must still be shown and must not claim "No change."
            return true;
        }
        foreach (['changes', 'next_actions', 'validation_candidates'] as $key) {
            if (in_array($question['id'], array_column($result[$key], 'id'), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The questions answered with a value or `change` rather than `keep` or `recommended` (#1632). Such an answer is
     * the developer's own choice: it is proposed even when it equals the default in force, so it survives a later
     * default change. `keep` and `recommended` on a default keep following it and propose nothing.
     *
     * @param array<string, mixed> $answers as read, before normalization
     * @return array<string, true>
     */
    private static function explicitAnswers(array $answers): array
    {
        return array_map(
            static fn (): bool => true,
            array_filter($answers, static fn (mixed $answer): bool => !is_array($answer) || array_is_list($answer) || !in_array($answer['action'] ?? null, ['keep', 'recommended', 'skip'], true)),
        );
    }

    /**
     * @param list<string> $scripts
     * @return array<string, mixed>
     */
    private function scriptQuestion(string $id, array $scripts, ?string $source, string $manifest): array
    {
        if ($scripts === []) {
            return ['id' => $id, 'skipped_because' => $source === null ? 'no ' . $manifest : 'no validation-like scripts declared in ' . $manifest];
        }

        return $this->question($id, 'project', 'multi_choice', false, sprintf(self::PROMPT_TEMPLATES['checks'], $manifest), [
            'options' => $scripts,
            // Opt-in: a declared script name is not evidence that running it is safe.
            'default' => [],
            'default_source' => 'opt_in',
            'current' => null,
            'current_source' => 'not_recorded',
            'evidence_source' => $source,
            'note' => 'Script names only; bodies are unverified and nothing is executed.',
        ]);
    }

    /**
     * The checks of every language that no question about a root script covers.
     *
     * @param list<array{command: string, source: string, languages: list<string>}> $checks
     * @return array<string, mixed>
     */
    private function projectCheckQuestion(array $checks): array
    {
        if ($checks === []) {
            return ['id' => 'checks.project_checks', 'skipped_because' => 'no further checks found'];
        }

        return $this->question('checks.project_checks', 'project', 'multi_choice', false, 'Which checks of the other tools and directories should be offered as Contract validation candidates?', [
            'options' => array_column($checks, 'command'),
            'option_details' => array_map(static fn (array $check): array => [
                'focus' => implode(', ', [...array_map(InitProjectLanguages::title(...), $check['languages']), $check['source']]),
            ], array_column($checks, null, 'command')),
            // Opt-in: a file that names a tool does not say that the tool runs here.
            'default' => [],
            'default_source' => 'opt_in',
            'current' => null,
            'current_source' => 'not_recorded',
            'note' => 'Derived from the project\'s own files; nothing was executed.',
        ]);
    }

    /**
     * One optional question per git action (#1656). `current` is the effective value and `current_source` where it
     * comes from; an action with no project preference (`unset`) has no current choice to keep. The recommendation
     * keeps an effective value and is `ask` where there is none.
     *
     * @param list<string> $warnings
     * @return list<array<string, mixed>>
     */
    private function gitActionQuestions(GitActionPolicy $policy, array $warnings): array
    {
        $questions = [];
        foreach ($policy->actions as $action => $effective) {
            $current = $effective['value'] === GitActionPolicy::UNSET || $effective['source'] === GitActionPolicy::SOURCE_INVALID ? null : $effective['value'];
            $fields = [
                'options' => GitActionPolicy::VALUES,
                'default' => $current ?? GitActionPolicy::ASK,
                'default_source' => $current === null ? 'agent-loop recommendation' : $effective['source'],
                'current' => $current,
                'current_source' => $effective['source'],
                'effective' => $effective['value'],
            ];
            if ($effective['source'] === GitActionPolicy::SOURCE_INVALID) {
                $diagnostics = GitActionPolicy::warningsFor($warnings, $action);
                $fields['diagnostic'] = $policy->sectionInvalid || $diagnostics === []
                    ? 'Repair the invalid init.json or git_actions section first; until then agents read this action as denied.'
                    : implode('; ', $diagnostics) . '; until repaired agents read it as denied.';
            }
            $questions[] = $this->question('git_actions.' . $action, 'project', 'single_choice', false, match ($action) {
                // Whole sentences, so each translates as one text.
                GitActionPolicy::COMMIT => 'May agents commit in this project on their own? (denied = never, ask = ask each time, permitted = commit finished work without asking)',
                GitActionPolicy::PUSH => 'May agents push in this project on their own? (denied, ask, or permitted; guidance only, never permission)',
                GitActionPolicy::PULL_REQUEST => 'May agents open pull requests in this project on their own? (denied, ask, or permitted; guidance only, never permission)',
                default => 'May agents merge in this project on their own? (denied, ask, or permitted; guidance only, never permission)',
            }, $fields);
        }

        return $questions;
    }

    /**
     * Per-key fragments for manual review; an answer equal to a valid stored or derived value proposes nothing.
     *
     * @param array<string, mixed> $answers normalized answers keyed by question ID
     * @param array<string, true> $explicit question IDs answered with a value rather than keep or recommended (#1632)
     * @return list<array<string, mixed>>
     */
    private function gitActionChanges(array $answers, GitActionPolicy $policy, array $explicit): array
    {
        $changes = [];
        foreach ($policy->actions as $action => $effective) {
            $id = 'git_actions.' . $action;
            $answer = $answers[$id] ?? self::SKIP;
            $invalid = $effective['source'] === GitActionPolicy::SOURCE_INVALID;
            // An explicit answer equal to a projected default is still proposed, so the choice is stored (#1632).
            $pins = isset($explicit[$id]) && $effective['source'] !== ProjectLayout::CONFIG_RELATIVE;
            if ($answer === self::SKIP || (!$invalid && !$pins && $answer === $effective['value'])) {
                continue;
            }
            $changes[] = [
                'id' => $id,
                'target' => ProjectLayout::CONFIG_RELATIVE,
                'pointer' => '/git_actions/' . $action,
                'before' => $effective['value'],
                'before_source' => $effective['source'],
                'after' => $answer,
                'apply' => $policy->sectionInvalid
                    ? [
                        'status' => 'prerequisite_required',
                        'prerequisite' => 'Repair the invalid init.json or git_actions section, then rerun the wizard.',
                    ]
                    : [
                        'status' => 'manual_review',
                        'fragment' => ['git_actions' => [$action => $answer]],
                        'instruction' => 'Merge only this git_actions key; preserve every other setting.',
                    ],
                'requires_confirmation' => true,
            ];
        }

        return $changes;
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private function question(string $id, string $appliesTo, string $kind, bool $required, string $prompt, array $fields): array
    {
        return ['id' => $id, 'applies_to' => $appliesTo, 'kind' => $kind, 'required' => $required, 'prompt' => $prompt, ...$fields];
    }

    /**
     * The review policy in three views that must not be confused: what `.agent-loop/init.json` says in the working
     * tree, what is committed at HEAD (what a Contract planned now would freeze) and, with answers, the proposal.
     *
     * @return array{working_tree: array{attention_every_changes_required: int|null, reviewers: non-empty-list<string>|null, required_reviewers: non-empty-list<string>|null, source: string, error: string|null}, committed: array<string, mixed>, note: string}
     */
    private function reviewPolicy(): array
    {
        $settings = new InitReviewPolicySettings($this->rootPath);
        try {
            $policy = $settings->workingTreePolicy();
            $source = array_filter($policy, static fn (int|array|null $value): bool => $value !== null) === [] ? 'not_configured' : ProjectLayout::CONFIG_RELATIVE;
            $workingTree = [...$policy, 'source' => $source, 'error' => null];
        } catch (RuntimeException $exception) {
            // Invalid stays invalid: no value is shown and no default is substituted for it.
            $workingTree = ['attention_every_changes_required' => null, 'reviewers' => null, 'required_reviewers' => null, 'source' => 'invalid_config', 'error' => $exception->getMessage()];
        }
        $head = GitWorkTree::headCommit($this->rootPath);
        // Without a commit nothing is committed: the values below are then the defaults a Contract would freeze, and
        // `state` says so instead of letting them read like a committed policy (#1531).
        $state = $head === null ? 'no_commit' : 'committed';

        return [
            'working_tree' => $workingTree,
            'committed' => ['commit' => $head, 'state' => $state, ...$settings->effective($head)],
            'note' => 'Plans read the review section as committed at the Contract base commit, never the working tree. A change takes effect for Contracts planned on a commit that contains it; existing and recovered Runs keep their frozen plan.',
        ];
    }

    /**
     * @param array{attention_every_changes_required: int|null, reviewers: non-empty-list<string>|null, required_reviewers: non-empty-list<string>|null, source: string, error: string|null} $workingTree
     * @param array<string, mixed> $committed
     * @return list<array<string, mixed>>
     */
    private function reviewQuestions(array $workingTree, array $committed = []): array
    {
        // Each step shows the committed value next to the working tree's, not only at the end (#1531).
        $committedValue = static fn (string $key): array => ($committed['state'] ?? null) === 'committed'
            ? ['committed' => $committed[$key] ?? null, 'committed_source' => $committed[$key . '_source'] ?? $committed['source'] ?? null]
            : [];
        $invalid = $workingTree['source'] === 'invalid_config';
        $source = static fn (int|array|null $value): string => $invalid ? 'invalid_config' : ($value === null ? 'not_configured' : ProjectLayout::CONFIG_RELATIVE);
        $diagnostic = $invalid ? ['diagnostic' => $workingTree['error']] : [];
        $presets = [];
        foreach ([ExecutionProfileName::SURGICAL, ExecutionProfileName::STANDARD] as $profile) {
            $preset = ExecutionProfile::firstParty($profile);
            $presets[$profile->value] = EffectiveReviewPolicy::reviewStages($preset->roles, $preset->stages);
        }

        return [
            $this->question('review.attention_every_changes_required', 'project', 'integer_range', true, 'After how many changes_required review results should a Run stop for human Attention?', [
                'allowed' => ['min' => InitReviewPolicySettings::MIN, 'max' => InitReviewPolicySettings::MAX],
                'default' => ExecutionStateStore::MAX_REVIEW_ROUNDS,
                'default_source' => 'agent-loop default',
                'current' => $workingTree['attention_every_changes_required'],
                'current_source' => $source($workingTree['attention_every_changes_required']),
                ...$committedValue('attention_every_changes_required'),
                ...$diagnostic,
            ]),
            $this->question('review.reviewers', 'project', 'reviewer_sequence', true, 'Which reviewers should surgical and standard plans run, in order? (preset keeps each profile\'s own reviewers)', [
                'options' => ReviewerCatalog::availableIds(),
                'option_details' => self::reviewerDetails(ReviewerCatalog::availableIds()),
                'default' => self::PRESET,
                'default_source' => 'profile_presets',
                'recommended_profile' => self::RECOMMENDED_PROFILE->value,
                'preset_review_stages' => $presets,
                'current' => $workingTree['reviewers'],
                'current_source' => $source($workingTree['reviewers']),
                ...$committedValue('reviewers'),
                ...$diagnostic,
            ]),
            // A skipped answer would drop an unreadable requirement from the replacement, so it is required then.
            $this->question('review.required_reviewers', 'project', 'reviewer_set', $invalid, 'Which reviewers must review the final candidate of every surgical, standard and hardened Run? (manual is then refused)', [
                'options' => ReviewerCatalog::requirableIds(),
                'option_details' => self::reviewerDetails(ReviewerCatalog::requirableIds()),
                'default' => [],
                'default_source' => 'opt_in',
                'current' => $workingTree['required_reviewers'],
                'current_source' => $source($workingTree['required_reviewers']),
                ...$committedValue('required_reviewers'),
                ...$diagnostic,
            ]),
        ];
    }

    /**
     * What each offered reviewer brings, from the catalog, so a person or agent can choose knowingly. Additive: option
     * ids, answers and validation stay as they are.
     *
     * @param list<string> $ids
     * @return array<string, array{focus: string, requirable: bool, skill: string|null}>
     */
    private static function reviewerDetails(array $ids): array
    {
        $details = [];
        foreach ($ids as $id) {
            $details[$id] = ['focus' => ReviewerCatalog::focus($id), 'requirable' => ReviewerCatalog::isRequirable($id), 'skill' => ReviewerCatalog::skill($id)];
        }

        return $details;
    }

    /**
     * The review section the answers propose: the working-tree section with each answered key replaced, validated as a
     * whole, and one manual-review change per answer that differs from the working tree. Null without review answers.
     *
     * @param array<string, mixed> $answers normalized
     * @param array{attention_every_changes_required: int|null, reviewers: non-empty-list<string>|null, required_reviewers: non-empty-list<string>|null, source: string, error: string|null} $workingTree
     * @param array<string, true> $explicit
     * @return array{proposed: array<string, mixed>|null, changes: list<array<string, mixed>>, next_actions: list<array<string, mixed>>}|null
     */
    private function reviewProposal(array $answers, array $workingTree, array $explicit): ?array
    {
        $answered = array_intersect_key(array_filter($answers, static fn (int|array|string $answer): bool => $answer !== self::SKIP), self::REVIEW_QUESTIONS);
        if ($answered === []) {
            return null;
        }
        $invalid = $workingTree['source'] === 'invalid_config';
        if ($invalid && count($answered) < count(self::REVIEW_QUESTIONS)) {
            // The invalid section's keys are unknown, so only a replacement that states every key may be proposed.
            return ['proposed' => null, 'changes' => [], 'next_actions' => [[
                'id' => 'review',
                'status' => 'prerequisite_required',
                'prerequisite' => 'The review section of ' . ProjectLayout::CONFIG_RELATIVE . ' is invalid (' . rtrim($workingTree['error'] ?? '', '.') . '). Answer every review question to propose a complete replacement, or fix the section by hand.',
                'requires_confirmation' => true,
            ]]];
        }

        $section = [];
        foreach (self::REVIEW_QUESTIONS as $id => $key) {
            $section[$key] = array_key_exists($id, $answered) ? self::reviewValue($id, $answered[$id], $workingTree[$key], $invalid || isset($explicit[$id])) : $workingTree[$key];
        }
        if (!$invalid) {
            // No review question asks for it, so a fragment that replaces the section has to carry it along.
            $section['documentation_paths'] = self::configRoot($this->rootPath)->review->documentation_paths ?? null;
        }
        try {
            $proposed = InitReviewPolicySettings::proposal($section);
        } catch (RuntimeException $exception) {
            // The step flow asks review.reviewers before review.required_reviewers (#1531): an answer that conflicts
            // only with a configured key still to be asked is not refused yet, so that key can still be changed.
            $invalidAnswers = new WizardAnswerRejected('The review answers do not form a valid review section: %s', [$exception->getMessage()], $exception);
            // Only a configured key can conflict; an unconfigured one is already absent from the section.
            $pending = array_filter(array_diff_key(self::REVIEW_QUESTIONS, $answered), static fn (string $key): bool => $section[$key] !== null);
            if ($pending === []) {
                throw $invalidAnswers;
            }
            $withoutPending = $section;
            foreach ($pending as $key) {
                $withoutPending[$key] = null;
            }
            try {
                InitReviewPolicySettings::proposal($withoutPending);
            } catch (RuntimeException) {
                // The answers are invalid on their own, not only against a key still to be asked.
                throw $invalidAnswers;
            }

            return ['proposed' => null, 'changes' => [], 'next_actions' => [[
                'id' => 'review',
                'status' => 'prerequisite_required',
                'prerequisite' => 'The review answers so far conflict with the configured ' . implode(', ', $pending) . ' (' . rtrim($exception->getMessage(), '.') . '). Answer ' . implode(', ', array_keys($pending)) . ' too.',
                'requires_confirmation' => true,
            ]]];
        }

        $configured = array_keys(array_filter(array_intersect_key($workingTree, $section), static fn (int|array|null $value): bool => $value !== null));
        // An invalid section is replaced whole; otherwise each configured key the proposal leaves out is deleted.
        $remove = $invalid ? ['/review'] : array_values(array_map(static fn (string $key): string => '/review/' . $key, array_diff($configured, array_keys($proposed))));
        if ($proposed === [] && $remove !== []) {
            // Nothing is left: the whole section goes, because an empty review section is refused.
            $remove = ['/review'];
        }
        // A file that is not a JSON object has no review section to replace on its own (#1531).
        $configPath = $this->rootPath . '/' . ProjectLayout::CONFIG_RELATIVE;
        $configBytes = $invalid && is_file($configPath) ? file_get_contents($configPath) : false;
        $fileUnreadable = $invalid && !(is_string($configBytes) && json_decode($configBytes) instanceof \stdClass);
        $apply = [
            'status' => 'manual_review',
            'operation' => 'replace_section',
            'pointer' => '/review',
            'fragment' => $proposed === [] ? null : ['review' => $proposed],
            // Merging the fragment alone would keep a key it leaves out; each of these must be deleted.
            'remove' => $remove,
            'instruction' => match (true) {
                $fileUnreadable => ProjectLayout::CONFIG_RELATIVE . ' is not a JSON object, so it has no review section to replace: repair the file first, then '
                    . ($proposed === [] ? 'leave out the review section.' : 'set its review section to the fragment.'),
                $proposed === [] => 'Delete the review section of ' . ProjectLayout::CONFIG_RELATIVE . '.',
                $invalid => 'Replace the whole invalid review section of ' . ProjectLayout::CONFIG_RELATIVE . ' with the fragment; none of its current keys is kept.',
                $remove === [] => 'Replace the review section of ' . ProjectLayout::CONFIG_RELATIVE . ' with the fragment.',
                default => 'Replace the review section of ' . ProjectLayout::CONFIG_RELATIVE . ' with the fragment; merging it is not enough, because ' . implode(', ', $remove) . ' must be deleted.',
            },
        ];

        $changes = [];
        foreach (self::REVIEW_QUESTIONS as $id => $key) {
            if (!array_key_exists($id, $answered) || (!$invalid && $section[$key] === $workingTree[$key])) {
                continue;
            }
            $changes[] = [
                'id' => $id,
                'target' => ProjectLayout::CONFIG_RELATIVE,
                'pointer' => '/review/' . $key,
                'before' => $workingTree[$key],
                'before_source' => $invalid ? 'invalid_config' : ($workingTree[$key] === null ? 'not_configured' : ProjectLayout::CONFIG_RELATIVE),
                'after' => $section[$key],
                'apply' => $apply,
                'takes_effect' => 'For Contracts planned on a commit that contains the committed change; existing and recovered Runs keep their frozen plan.',
                'requires_confirmation' => true,
            ];
        }

        return ['proposed' => $proposed === [] ? null : $proposed, 'changes' => $changes, 'next_actions' => []];
    }

    /**
     * The key value an answer stands for: `preset` and an empty required list are an absent key, and the default
     * budget stays unset unless explicitly entered. Under an invalid section the
     * budget is stated as answered, because the replacement must show every value it writes (#1531).
     *
     * @param int|list<string>|string $answer a normalized review answer
     * @param int|list<string>|null $current
     * @return int|non-empty-list<string>|null
     */
    private static function reviewValue(string $id, int|array|string $answer, int|array|null $current, bool $pinBudget): int|array|null
    {
        if (is_string($answer) || $answer === []) {
            return null;
        }
        if (is_int($answer)) {
            return !$pinBudget && $current === null && $answer === ExecutionStateStore::MAX_REVIEW_ROUNDS && $id === 'review.attention_every_changes_required' ? null : $answer;
        }

        return $answer;
    }

    /**
     * @param array<string, mixed> $answers
     * @param list<array<string, mixed>> $questions
     * @param list<array{id: string, order: int, reason: string}> $skipped
     * @return array<string, mixed> normalized answers keyed by question ID, in question order
     */
    private function validate(array $answers, array $questions, array $skipped): array
    {
        $byId = array_column($questions, null, 'id');
        $skippedById = array_column($skipped, 'reason', 'id');
        foreach (array_keys($answers) as $id) {
            if (isset($skippedById[$id])) {
                throw new InvalidArgumentException(sprintf('Question %s was not asked (%s).', $id, $skippedById[$id]));
            }
            if (!isset($byId[$id])) {
                throw new InvalidArgumentException(sprintf('Unknown question ID %s; expected one of %s.', $id, implode(', ', self::QUESTION_IDS)));
            }
        }

        $normalized = [];
        foreach (self::QUESTION_IDS as $id) {
            if (array_key_exists($id, $answers)) {
                $normalized[$id] = $this->normalizeAnswer($byId[$id], $answers[$id]);
            }
        }

        return $normalized;
    }

    /**
     * Resolves an answer action: keep the current value, take the recommendation, skip an
     * optional question, or change to a value (a bare value means change).
     *
     * @param array<string, mixed> $question
     */
    private function normalizeAnswer(array $question, mixed $value): mixed
    {
        $id = $question['id'];
        if (is_array($value) && !array_is_list($value)) {
            $action = $value['action'] ?? null;
            $extra = array_diff(array_keys($value), $action === 'change' ? ['action', 'value'] : ['action']);
            if (!is_string($action) || $extra !== [] || !in_array($action, ['keep', 'recommended', 'skip', 'change'], true)) {
                throw new InvalidArgumentException($id . ' accepts a value or {"action": "keep|recommended|skip"} or {"action": "change", "value": ...}.');
            }
            if (!in_array($action, WizardActions::allowedActions($question), true)) {
                throw match ($action) {
                    'skip' => new WizardAnswerRejected('%s is required and cannot be skipped.', [$id]),
                    'keep' => new WizardAnswerRejected('%s has no current value to keep (%s).', [$id, $question['current_source']]),
                    default => new WizardAnswerRejected('%s has no recommendation to take; give a value.', [$id]),
                };
            }
            if ($action === 'skip') {
                return self::SKIP;
            }
            $value = match ($action) {
                'keep' => $question['current'],
                'recommended' => $question['default'],
                default => $value['value'] ?? null,
            };
        }

        if (isset(self::REVIEW_QUESTIONS[$id])) {
            return $this->reviewAnswer($question, $value);
        }
        if (in_array($question['kind'], ['integer_range', 'contract_paths'], true)) {
            if (!is_int($value) && !is_array($value)) {
                throw $question['kind'] === 'integer_range'
                    ? new WizardAnswerRejected('%s requires an integer.', [$id])
                    : new WizardAnswerRejected('%s requires a JSON list of paths.', [$id]);
            }

            return $this->advancedPolicyValue($id, $value);
        }
        if (in_array($id, ['project.advanced', 'contract.validation', 'runtime.container'], true)) {
            if (is_array($value) && !array_is_list($value)) {
                return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            }
            if (!is_string($value)) {
                throw new WizardAnswerRejected('%s expects a JSON object.', [$id]);
            }

            return $value;
        }
        if ($question['kind'] === 'single_choice') {
            if (!is_string($value) || !in_array($value, $question['options'], true)) {
                throw new WizardAnswerRejected('%s accepts only: %s.', [$id, implode(', ', $question['options'])]);
            }

            return $value;
        }
        $isLanguage = in_array($question['kind'], ['bcp47', 'bcp47_or_inherit'], true);
        if ($isLanguage ? !is_string($value) : !is_array($value) || !array_is_list($value)) {
            throw $isLanguage
                ? new WizardAnswerRejected('%s must be a BCP 47 language tag such as de-DE or en.', [$id])
                : new WizardAnswerRejected('%s must be a list.', [$id]);
        }

        return match ($question['kind']) {
            'multi_choice' => $this->choices($id, $value, $question['options'], $question['required']),
            'path_list' => $this->paths($id, $value),
            default => $value === 'inherit' && $question['kind'] === 'bcp47_or_inherit' ? 'inherit' : WorkflowPresentationLanguage::normalize($value),
        };
    }

    /**
     * A review answer, checked by the rules plan preparation applies to the committed section: the budget is an
     * integer from 1 to 10, reviewers are known, executable and listed once. `preset` (review.reviewers) and an empty
     * list (review.required_reviewers) stand for an absent key.
     *
     * @param array<string, mixed> $question
     * @param array<mixed>|scalar|null $value as decoded from the answers
     * @return int|list<string>|string
     */
    private function reviewAnswer(array $question, int|float|string|bool|array|null $value): int|array|string
    {
        $id = $question['id'];
        if ($question['kind'] === 'reviewer_sequence' && $value === self::PRESET) {
            return self::PRESET;
        }
        if ($question['kind'] === 'reviewer_set' && $value === []) {
            return [];
        }
        if ($value === null) {
            throw new WizardAnswerRejected('%s needs a value.', [$id]);
        }
        $key = self::REVIEW_QUESTIONS[$id];
        try {
            return InitReviewPolicySettings::proposal([$key => $value])[$key];
        } catch (RuntimeException $exception) {
            throw new WizardAnswerRejected('%s is invalid: %s', [$id, $exception->getMessage()], $exception);
        }
    }

    /**
     * @param list<mixed> $value
     * @param list<string> $options
     * @return list<string> in option order
     */
    private function choices(string $id, array $value, array $options, bool $required): array
    {
        if ($required && $value === []) {
            throw new WizardAnswerRejected('%s must be a non-empty list of: %s.', [$id, implode(', ', $options)]);
        }
        foreach ($value as $choice) {
            if (!is_string($choice) || !in_array($choice, $options, true)) {
                throw new WizardAnswerRejected('%s accepts only: %s.', [$id, implode(', ', $options)]);
            }
        }

        return array_values(array_intersect($options, $value));
    }

    /**
     * @param list<mixed> $value
     * @return non-empty-list<string>
     */
    private function paths(string $id, array $value): array
    {
        [$paths, $error] = (new InitMapSettings($this->rootPath))->validatePaths($value);
        if ($error !== null || $paths === null || $paths === []) {
            throw new WizardAnswerRejected('%s is invalid: %s', [$id, $error ?? 'map paths could not be validated']);
        }

        return $paths;
    }

    /**
     * @param array<string, mixed> $answers normalized
     * @param list<array<string, mixed>> $questions
     * @param list<string> $configWarnings
     * @param array{value: mixed}|null $storedLanguages an invalid map.languages declaration, as stored
     * @param array<string, true> $explicit question IDs answered with a value rather than keep or recommended (#1632)
     * @return array{answers: array<string, mixed>|stdClass, changes: list<array<string, mixed>>, validation_candidates: list<array<string, string>>, next_actions: list<array<string, mixed>>}
     */
    private function evaluate(array $answers, array $questions, HostSessionBinding $session, bool $hasSharedDefault, array $configWarnings, ?array $storedLanguages, array $explicit): array
    {
        $byId = array_column($questions, null, 'id');
        $changes = [];
        $candidates = [];
        $nextActions = [];
        $record = $answers;
        // A skipped question stays recorded as skipped but proposes nothing.
        $answers = array_filter($answers, static fn (mixed $answer): bool => $answer !== self::SKIP);

        // What map build resolves without --languages: the declaration, php when none, nothing when it is invalid.
        $resolvedLanguages = $storedLanguages === null ? $byId['map.languages']['current'] ?? [PhpLanguage::NAME] : null;
        // An unconfigured declaration is pinned even when the answer equals what map build resolves today (#1632).
        if (isset($answers['map.languages']) && ($answers['map.languages'] !== $resolvedLanguages || (isset($explicit['map.languages']) && $byId['map.languages']['current_source'] === 'not_configured'))) {
            $changes[] = [
                'id' => 'map.languages',
                'target' => '.agent-loop/init.json',
                'pointer' => '/map/languages',
                // An invalid declaration has no current value, but it is still what the file says.
                'before' => $byId['map.languages']['current'] ?? $storedLanguages['value'] ?? null,
                'before_source' => $byId['map.languages']['current_source'],
                'after' => $answers['map.languages'],
                // The host edits this after review, or `setup apply --answers` writes exactly these proposals.
                'apply' => ['status' => 'manual_review', 'fragment' => ['map' => ['languages' => $answers['map.languages']]]],
            ];
        }
        if (isset($answers['map.paths'])) {
            if ($answers['map.paths'] !== $byId['map.paths']['current']) {
                $changes[] = [
                    'id' => 'map.paths',
                    'target' => '.agent-loop/init.json',
                    'pointer' => '/map/paths',
                    'before' => $byId['map.paths']['current'],
                    'before_source' => $byId['map.paths']['current_source'],
                    'after' => $answers['map.paths'],
                    'apply' => ['status' => 'manual_review', 'fragment' => ['map' => ['paths' => $answers['map.paths']]]],
                ];
            }
            // Only an explicit answer may override the effective configuration.
            $languages = $answers['map.languages'] ?? $resolvedLanguages;
            if ($languages === null) {
                $nextActions[] = [
                    'id' => 'map.paths',
                    'status' => 'prerequisite_required',
                    'prerequisite' => 'Answer map.languages explicitly before building a map with an invalid language declaration.',
                    'requires_confirmation' => true,
                ];
            } else {
                $nextActions[] = [
                    'id' => 'map.paths',
                    'command' => $this->cliPath() . ' map build --paths=' . escapeshellarg(implode(',', $answers['map.paths']))
                        . ($languages === $resolvedLanguages ? '' : ' --languages=' . escapeshellarg(implode(',', $languages))),
                    'requires_confirmation' => true,
                ];
            }
        }
        foreach (['checks.composer_scripts' => 'composer', 'checks.package_scripts' => 'package.json'] as $id => $owner) {
            foreach ($answers[$id] ?? [] as $script) {
                $candidates[] = ['id' => $id, 'owner' => $owner, 'script' => $script, 'execution' => 'not_authorized', 'prerequisite' => 'Inspect the script body before naming it as Contract validation.'];
            }
        }
        foreach ($answers['checks.project_checks'] ?? [] as $command) {
            $candidates[] = ['id' => 'checks.project_checks', 'owner' => 'project', 'command' => $command, 'execution' => 'not_authorized', 'prerequisite' => 'Read what the command runs in this project before naming it as Contract validation.'];
        }
        // An invalid stored tag is replaced by the built-in default, so even an answer equal to
        // that default is a repair of init.json, as for an invalid map.languages declaration.
        $languageInvalid = $byId['prompting.language']['current_source'] === 'invalid_config';
        if (isset($answers['prompting.language']) && ($languageInvalid || $answers['prompting.language'] !== $byId['prompting.language']['current'] || (isset($explicit['prompting.language']) && WizardActions::defaultSourced($byId['prompting.language'])))) {
            $changes[] = [
                'id' => 'prompting.language',
                'target' => '.agent-loop/init.json',
                'pointer' => '/prompting/language',
                'before' => $languageInvalid ? $this->storedPromptingValue('language') : $byId['prompting.language']['current'],
                'before_source' => $byId['prompting.language']['current_source'],
                'after' => $answers['prompting.language'],
                // setup apply refuses a language change while init.json has warnings, and the
                // invalid tag is one of them: the host edits the file after review instead. Pinning the
                // default is also manual: setup apply sees no difference and would store nothing (#1632).
                'apply' => $languageInvalid || $answers['prompting.language'] === $byId['prompting.language']['current']
                    ? ['status' => 'manual_review', 'fragment' => ['prompting' => ['language' => $answers['prompting.language']]]]
                    : $this->projectLanguageApply($answers['prompting.language'], $configWarnings),
            ];
        }
        if (isset($answers['personal.language']) && $answers['personal.language'] !== $byId['personal.language']['current']) {
            $changes[] = [
                'id' => 'personal.language',
                'target' => 'user_default_language',
                'pointer' => null,
                'before' => $byId['personal.language']['current'],
                'before_source' => $byId['personal.language']['current_source'],
                'after' => $answers['personal.language'],
                'apply' => $this->personalLanguageApply($session, $hasSharedDefault, $answers['personal.language']),
            ];
        }

        if (isset($answers['agent_skills.optional']) && $answers['agent_skills.optional'] !== ($byId['agent_skills.optional']['current'] ?? [])) {
            $changes[] = [
                'id' => 'agent_skills.optional',
                'target' => '.agent-loop/init.json',
                'pointer' => '/agent_skills',
                'before' => $byId['agent_skills.optional']['current'],
                'before_source' => $byId['agent_skills.optional']['current_source'],
                'after' => $answers['agent_skills.optional'],
                'apply' => ['status' => 'manual_review', 'fragment' => ['agent_skills' => $answers['agent_skills.optional']]],
            ];
            $nextActions[] = [
                'id' => 'agent_skills.optional',
                'status' => 'prerequisite_required',
                'prerequisite' => 'Add the agent_skills fragment to .agent-loop/init.json first.',
                'then' => $this->cliPath() . ' setup install-assets --agent=<agent>',
                'requires_confirmation' => true,
            ];
        }

        // Always a JSON object, so the versioned contract keeps one type for an empty answer set.
        return ['answers' => $record === [] ? new stdClass() : $record, 'changes' => $changes, 'validation_candidates' => $candidates, 'next_actions' => $nextActions];
    }

    /**
     * @param list<string> $configWarnings
     * @return array<string, mixed>
     */
    private function projectLanguageApply(string $language, array $configWarnings): array
    {
        if ($configWarnings !== []) {
            // setup apply refuses a language change while init.json has validation warnings.
            return [
                'status' => 'prerequisite_required',
                'prerequisite' => 'Fix the .agent-loop/init.json warnings first (' . implode('; ', $configWarnings) . '), then rerun the wizard for a current apply command.',
            ];
        }
        if (!is_dir(dirname((new ProjectLayout($this->rootPath))->configPath()))) {
            // Scaffolding changes the setup evidence, so a digest computed now would already be stale.
            return [
                'status' => 'prerequisite_required',
                'prerequisite' => 'The writer needs existing workflow state: run ' . $this->cliPath() . ' setup scaffold, then rerun the wizard for a current apply command.',
            ];
        }
        $digest = (new InitPlanCommand($this->rootPath))->inspect($language)['evidence_sha256'];

        return [
            'status' => 'supported',
            'preview' => $this->cliPath() . sprintf(' setup apply --language=%s --evidence-sha256=%s --accept=prompting.language --dry-run', $language, $digest),
            'command' => $this->cliPath() . sprintf(' setup apply --language=%s --evidence-sha256=%s --accept=prompting.language --yes', $language, $digest),
        ];
    }

    /** The command that runs in this project: a project without Composer has no vendor/bin/agent-loop. */
    private function cliPath(): string
    {
        return (new RepositoryActivation($this->rootPath))->cliPath();
    }

    /** @return array<string, mixed> */
    private function personalLanguageApply(HostSessionBinding $session, bool $hasSharedDefault, string $language): array
    {
        if ($session->directory === null) {
            return [
                'status' => 'prerequisite_required',
                'prerequisite' => 'No user state directory is known: set ' . HostSessionBinding::DIRECTORY_VARIABLE . ' (or HOME), then rerun the wizard.',
            ];
        }
        $command = $this->cliPath() . ' workflow interaction --default-language=' . $language;
        if (!$hasSharedDefault) {
            // The default language is stored with the shared default mode, which must exist first.
            return [
                'status' => 'prerequisite_required',
                'prerequisite' => sprintf(
                    'A default language needs a shared default mode: run %s workflow interaction %s <collaborative|autonomous> first.',
                    $this->cliPath(),
                    $session->sessionId === null ? '<host-session-id>' : escapeshellarg($session->sessionId),
                ),
                'then' => $command,
            ];
        }

        return ['status' => 'supported', 'command' => $command];
    }

    /**
     * What this computer lacks for a language, also for one that the project does not have yet. The question itself says
     * what TypeScript needs.
     *
     * @return array<string, array{focus: string}>
     */
    private function neededFor(Languages $known): array
    {
        $needed = [];
        foreach ($known->all() as $language) {
            $missing = $language->name() === TypeScriptLanguage::NAME ? null : $language->missing($this->rootPath);
            if ($missing !== null) {
                $needed[$language->name()] = ['focus' => 'needs ' . $missing];
            }
        }

        return $needed;
    }

    /**
     * The raw map.languages value of an invalid declaration, or null when the declaration is
     * valid or absent. map build refuses an invalid one, so the wizard must not rely on it.
     *
     * @param array<string, mixed> $config
     * @return array{value: mixed}|null
     */
    private function storedLanguages(array $config): ?array
    {
        if ($config['map']['languages_error'] === null) {
            return null;
        }
        $path = (new ProjectLayout($this->rootPath))->configPath();
        $contents = is_file($path) ? file_get_contents($path) : false;
        $decoded = is_string($contents) ? json_decode($contents, true) : null;

        return ['value' => is_array($decoded) && is_array($decoded['map'] ?? null) ? $decoded['map']['languages'] ?? null : null];
    }

    /** @return array{stdClass|array<array-key, mixed>|string|int|float|bool|null, bool} */
    private static function storedPolicy(?stdClass $root, string $id): array
    {
        $stored = $root;
        $missing = false;
        foreach (explode('.', $id) as $key) {
            if (!$stored instanceof stdClass) {
                $stored = null;
                break;
            }
            if (!property_exists($stored, $key)) {
                $missing = true;
                $stored = null;
                break;
            }
            $stored = $stored->{$key};
        }

        return [$stored, $missing];
    }

    /**
     * @param int|array<array-key, mixed> $value
     * @return int|list<string>
     */
    private function advancedPolicyValue(string $id, int|array $value): int|array
    {
        if ($id === 'workflow.future_work.max_follow_up_slices') {
            if (!is_int($value) || !InitConfigLoader::validFollowUpLimit($value)) {
                throw new WizardAnswerRejected('%s requires an integer from 1 to %d.', [$id, InitConfigLoader::MAX_FOLLOW_UP_SLICES]);
            }

            return $value;
        }
        if (!is_array($value) || !array_is_list($value)) {
            throw new WizardAnswerRejected('%s requires a JSON list of paths.', [$id]);
        }
        $warnings = [];
        $contract = new stdClass();
        if ($id === 'contract.interview_context') {
            $contract->interview_context = $value;
            $paths = InitContractSettings::interviewContext($contract, $warnings);
        } else {
            $contract->focused_test_paths = $value;
            $paths = (new InitContractSettings($this->rootPath))->read($contract, $warnings)['focused_test_paths'];
        }
        if ($warnings !== [] || $paths === null) {
            throw new WizardAnswerRejected('%s contains an invalid entry. %s', [$id, InitConfigLoader::oneLine(implode(' ', $warnings))]);
        }

        return $paths;
    }

    /** @return array<string, mixed> */
    private function advancedQuestion(?string $head): array
    {
        $path = (new ProjectLayout($this->rootPath))->configPath();
        $bytes = is_file($path) ? file_get_contents($path) : '{}';
        $root = is_string($bytes) ? json_decode($bytes) : null;
        $loader = new InitConfigLoader($this->rootPath);
        $defaults = $loader->load(null);
        $keys = [
            ...array_map(static fn (string $key): string => 'paths.' . $key, InitWorkflowPaths::KEYS),
            'agents', 'package_skills', 'package_subagents', 'extra_skills_roots',
            'recall.document_manifests', 'map.phpstan_config', 'map.readers', 'analyzers', 'interaction.control_plane.enabled',
            'interaction.control_plane.host', 'interaction.control_plane.port',
            'host_policy.publication', 'host_policy.reason', InitValidationReuseSettings::KEY,
            InitReviewPolicySettings::DOCUMENTATION_PATHS_KEY,
            'external_issues.persistence', 'external_issues.tracked_sources', 'external_issues.tracked_destinations',
        ];
        $current = [];
        $fallback = [];
        foreach ($keys as $key) {
            $value = $defaults;
            foreach (explode('.', $key) as $part) {
                $value = $value[$part] ?? null;
            }
            $fallback[$key] = $key === InitValidationReuseSettings::KEY ? [] : $value;
            if ($key === InitReviewPolicySettings::DOCUMENTATION_PATHS_KEY) {
                // Read by the review owner at the Contract base commit, not by the loader: none by default.
                $fallback[$key] = null;
            }
            if ($root instanceof stdClass) {
                [$stored, $missing] = self::storedPolicy($root, $key);
                if (!$missing) {
                    $current[$key] = $key === 'agents' ? $loader->load($path)['agents'] : $stored;
                }
            }
        }
        $reuse = (new InitValidationReuseSettings($this->rootPath))->committedGitIndependentCommands($head);

        return $this->question('project.advanced', 'project', 'advanced_json', false, sprintf(self::PROMPT_TEMPLATES['project.advanced'], json_encode($fallback, JSON_THROW_ON_ERROR), json_encode($reuse['commands'], JSON_THROW_ON_ERROR)), [
            'current' => json_encode($current === [] ? new stdClass() : $current, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            // Like every other question: a file (or a missing file) that stores none of these settings configures none.
            'current_source' => $root instanceof stdClass ? ($current === [] ? 'not_configured' : ProjectLayout::CONFIG_RELATIVE) : 'invalid_config',
            'default' => '{}',
            'default_source' => 'no changes',
            'setting_defaults' => $fallback,
            'committed_reuse' => $reuse,
        ]);
    }

    /**
     * @param list<int|string> $keys
     * @return array<string, mixed>|null
     */
    private function advancedChange(string $json, string $current, string $source, array $keys): ?array
    {
        $patch = json_decode($json);
        if (!$patch instanceof stdClass) {
            throw new WizardAnswerRejected('%s expects a JSON object.', ['project.advanced']);
        }
        $before = json_decode($current, true, 16, JSON_THROW_ON_ERROR);
        $fragment = [];
        $after = $before;
        foreach (get_object_vars($patch) as $key => $value) {
            if (!in_array($key, $keys, true) || $value === null) {
                throw new WizardAnswerRejected('Unknown advanced setting or null value.');
            }
            if ($key === 'agents') {
                if (!$value instanceof stdClass) {
                    throw new WizardAnswerRejected('%s requires an alias map.', ['agents']);
                }
                $aliases = [];
                foreach (get_object_vars($value) as $alias => $definition) {
                    if (!$definition instanceof stdClass || !in_array($definition->maps_to ?? null, InitAgent::canonicalNames(), true) || ($definition->status ?? 'legacy_alias') !== 'legacy_alias') {
                        throw new WizardAnswerRejected('Each alias needs a canonical maps_to host and optional legacy_alias status.');
                    }
                    $properties = get_object_vars($definition);
                    if (array_diff(array_keys($properties), ['status', 'maps_to']) !== []) {
                        throw new WizardAnswerRejected('Unsupported alias field.');
                    }
                    $aliases[$alias] = isset($definition->status) ? ['status' => $definition->status, 'maps_to' => $definition->maps_to] : ['maps_to' => $definition->maps_to];
                }
                $value = $aliases;
            } elseif ($value instanceof stdClass) {
                throw new WizardAnswerRejected('%s cannot be an object.', [$key]);
            }
            if ($key === 'analyzers' || $key === 'map.readers') {
                // A list of objects; everything else here is a plain value or a list of them.
                [$key => $value] = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
            }
            if (($before[$key] ?? null) === $value) {
                continue;
            }
            $after[$key] = $value;
            $leaf = $key === 'agents' && $value === [] ? new stdClass() : $value;
            foreach (array_reverse(explode('.', $key)) as $part) {
                $leaf = [$part => $leaf];
            }
            $fragment = array_replace_recursive($fragment, $leaf);
        }
        if ($fragment === []) {
            return null;
        }
        $path = (new ProjectLayout($this->rootPath))->configPath();
        $stored = is_file($path) ? file_get_contents($path) : '{}';
        $root = is_string($stored) ? json_decode($stored) : null;
        if (!$root instanceof stdClass) {
            throw new WizardAnswerRejected('Repair init.json before changing advanced settings.');
        }
        foreach (get_object_vars($patch) as $key => $value) {
            $node = $root;
            $parts = explode('.', $key);
            $last = array_pop($parts);
            foreach ($parts as $part) {
                $node->{$part} ??= new stdClass();
                $node = $node->{$part};
                if (!$node instanceof stdClass) {
                    throw new WizardAnswerRejected('Invalid parent for %s', [$key]);
                }
            }
            $node->{$last} = $value;
        }
        $content = json_encode($root, JSON_THROW_ON_ERROR);
        $config = (new InitConfigLoader($this->rootPath))->load($path, $content);
        $reuse = InitValidationReuseSettings::fromContent($content);
        $warnings = [...$config['warnings'], ...$reuse['warnings']];
        if ($warnings !== []) {
            throw new InvalidArgumentException(implode(' ', $warnings));
        }
        $config['validation']['reuse']['git_independent_commands'] = $reuse['commands'];
        $documentationKey = InitReviewPolicySettings::DOCUMENTATION_PATHS_KEY;
        if (property_exists($patch, $documentationKey)) {
            try {
                InitReviewPolicySettings::proposal(['documentation_paths' => $patch->{$documentationKey}]);
            } catch (RuntimeException $exception) {
                throw new InvalidArgumentException($exception->getMessage(), previous: $exception);
            }
            $config['review']['documentation_paths'] = $patch->{$documentationKey};
        }
        foreach (get_object_vars($patch) as $key => $_) {
            $effective = $config;
            foreach (explode('.', $key) as $part) {
                $effective = $effective[$part] ?? null;
            }
            if ($effective !== $after[$key]) {
                throw new WizardAnswerRejected('Unsupported or noncanonical value for %s', [$key]);
            }
        }

        return [
            'id' => 'project.advanced',
            'target' => ProjectLayout::CONFIG_RELATIVE,
            'pointer' => '',
            'before' => $before,
            'before_source' => $source,
            'after' => $after,
            'apply' => ['status' => 'manual_review', 'fragment' => $fragment, 'instruction' => 'Replace only the named settings, preserving siblings. Review migrations, trusted inputs, publication authority and reuse independently.'],
        ];
    }

    /** The working-tree init.json as an object; null when it is not one. Read for the current values only. */
    private static function configRoot(string $rootPath): ?stdClass
    {
        $path = (new ProjectLayout($rootPath))->configPath();
        $contents = is_file($path) ? file_get_contents($path) : false;
        $root = is_string($contents) ? json_decode($contents) : new stdClass();

        return $root instanceof stdClass ? $root : null;
    }

    /**
     * @param list<string> $options
     * @return array<string, mixed>
     */
    private function choiceQuestion(?stdClass $root, bool $unreadable, ?string $head, string $id, string $prompt, array $options, string $default): array
    {
        [$stored, $missing] = self::storedPolicy($root, $id);
        $current = $missing ? $default : $stored;
        if ($id === 'workflow.future_work.mode' && is_string($current)) {
            $current = InitConfigLoader::futureWorkMode($current)?->value;
        }
        $invalid = $unreadable || !in_array($current, $options, true);
        $source = $missing ? 'agent-loop default' : ProjectLayout::CONFIG_RELATIVE;
        $fields = [
            'options' => $options,
            'current' => $invalid ? null : $current,
            'current_source' => $invalid ? 'invalid_config' : $source,
            'default' => $default,
            'default_source' => 'agent-loop default',
        ];
        if ($invalid) {
            $fields['invalid_value'] = $missing || $stored === null ? null : (is_string($stored) ? $stored : json_encode($stored));
            if ($id === 'contract.interview') {
                $fields['default'] = InitContractSettings::INTERVIEW_REQUIRED;
                $fields['default_source'] = 'fail-closed interview policy';
            }
        } elseif (!$missing && !in_array($id, ['prompting.blindspots.tone', 'contract.approval'], true)) {
            // The tone and the approval policy always recommend their default: a working tree that says delegated
            // must never make the wizard recommend delegating approval.
            $fields['default'] = $current;
            $fields['default_source'] = $source;
        }
        if (in_array($id, ['contract.workspace', 'contract.approval'], true) && $head !== null) {
            $warnings = [];
            $settings = new InitContractSettings($this->rootPath);
            if ($id === 'contract.workspace') {
                $fields['committed'] = $settings->committedWorkspace($head, $warnings);
            } else {
                ['mode' => $fields['committed'], 'warnings' => $warnings] = $settings->committedApproval($head);
            }
            $fields['committed_source'] = $warnings === [] ? $head : 'invalid_config';
            if ($warnings !== []) {
                $fields['diagnostic'] = implode(' ', $warnings);
            }
        }

        return $this->question($id, 'project', 'single_choice', false, $prompt, $fields);
    }

    /**
     * The CI configuration files HEAD tracks, and the advice that follows from them (#1974). It names no command: which
     * check a file runs takes reading it.
     *
     * @return array{files: list<string>, advice: string}
     */
    private function externalCiAdvice(?string $head): array
    {
        $files = [];
        $candidates = [
            ...(glob($this->rootPath . '/.github/workflows/*.yml') ?: []),
            ...(glob($this->rootPath . '/.github/workflows/*.yaml') ?: []),
            ...(glob($this->rootPath . '/.gitlab-ci.yml') ?: []),
        ];
        foreach ($candidates as $path) {
            $file = substr($path, strlen($this->rootPath) + 1);
            if (GitWorkTree::fileAt($this->rootPath, $head ?? '', $file) !== null) {
                $files[] = $file;
            }
        }

        // The likely full suite first, so a project with many workflows still reads its name.
        $rank = static fn (string $file): int => match (true) {
            preg_match('/^(?:\.gitlab-ci|ci|tests?)\.ya?ml$/i', basename($file)) === 1 => 0,
            preg_match('/(?:^|[-_])(?:ci|tests?)[-_.]/i', basename($file)) === 1 => 1,
            default => 2,
        };
        $named = $files;
        usort($named, static fn (string $a, string $b): int => $rank($a) <=> $rank($b));
        $shown = implode(', ', array_slice($named, 0, self::CI_FILES_NAMED));
        $more = count($files) - self::CI_FILES_NAMED;

        return [
            'files' => $files,
            'advice' => match (true) {
                $files === [] => self::PROMPT_TEMPLATES['contract.validation.no_external_ci'],
                $more > 0 => sprintf(self::PROMPT_TEMPLATES['contract.validation.external_ci_more'], $shown, $more),
                default => sprintf(self::PROMPT_TEMPLATES['contract.validation.external_ci'], $shown),
            },
        ];
    }

    /** @return list<array<string, mixed>> */
    private function policyQuestions(bool $unreadable, ?string $head): array
    {
        $root = self::configRoot($this->rootPath);
        $questions = [];
        $profiles = ['surgical', 'standard'];
        try {
            $review = new InitReviewPolicySettings($this->rootPath);
            $committedProfiles = $review->planningProseProfiles($head);
            $working = $review->workingTreePolicy();
            $profiles = $committedProfiles;
            if ($working['required_reviewers'] !== null) {
                $profiles = array_values(array_diff($profiles, ['manual']));
            }
        } catch (RuntimeException) {
            // Unreadable policy cannot establish that omitting review is permitted.
        }
        $prose = $this->choiceQuestion($root, $unreadable, $head, 'planning.prose_review_profile', 'For a confirmed pure-prose change, what review should the planner propose?', ['project_default', ...$profiles], 'project_default');
        $prose['agent_prompt'] = 'Inspect this repository and propose evidence-backed answers for the planning, focused-check and blind-spot questions in setup wizard. Explain the effects and preserve required reviews and checks.';
        $prose['profile_descriptions'] = [
            'project_default' => 'Keep the existing project and task review policy.',
            ...(!in_array('manual', $profiles, true) ? [] : ['manual' => 'No Loop review round, only when no required reviewer is configured.']),
            'surgical' => 'One independent review unless the project policy selects different reviewers.',
            'standard' => 'Correctness and blind-spot reviews unless the project policy selects different reviewers.',
        ];
        if ($head !== null) {
            $candidate = new \voku\AgentLoop\Workflow\TaskContract('SETUP-PREVIEW', 'Preview review policy', ['__unclassified__'], [], [], 'candidate', 1, '', '', '', 'setup', $head);
            foreach (['surgical', 'standard'] as $profileName) {
                try {
                    $effective = \voku\AgentLoop\Execution\EffectiveReviewPolicy::forSelection($this->rootPath, $candidate, \voku\AgentLoop\Execution\ExecutionProfileName::from($profileName), null);
                    $stages = $effective->reviewStageIds();
                    $prose['profile_descriptions'][$profileName] = sprintf(self::PROMPT_TEMPLATES['planning.review_stages'], $stages === [] ? 'none' : implode(', ', $stages));
                } catch (RuntimeException) {
                    $prose['profile_descriptions'][$profileName] = 'The committed review policy cannot currently be resolved; fix it before selecting a profile.';
                }
            }
        }
        $questions[] = $prose;
        $blindspot = $this->choiceQuestion($root, $unreadable, $head, 'planning.blindspot_policy', 'When should the planner propose an independent blind-spot review?', InitReviewPolicySettings::PLANNING_VALUES['blindspot_policy'], 'project_default');
        $blindspot['profile_descriptions'] = [
            'project_default' => 'Keep the existing project and task review policy.',
            'when_evidence' => 'Without concrete evidence, propose the correctness review alone; add the blind-spot reviewer when a concrete risk, recurrence or relevant finding warrants it. Required reviewers and changes to safeguards keep their reviews.',
        ];
        $questions[] = $blindspot;
        foreach ([
            'prompting.blindspots.tone' => ['How should blind-spot reviews phrase criticism?', InitConfigLoader::BLINDSPOT_TONES, InitConfigLoader::BLINDSPOT_TONES[0]],
            'workflow.future_work.mode' => ['After completion, stop (focus), report opportunities (discover) or prepare candidates (invest)?', array_column(FutureWorkMode::cases(), 'value'), FutureWorkMode::FOCUS->value],
            'contract.interview' => ['Require the developer interview before Contract approval?', [InitContractSettings::INTERVIEW_OFF, InitContractSettings::INTERVIEW_REQUIRED], InitContractSettings::INTERVIEW_OFF],
            'contract.workspace' => ['Where should a Run work?', [InitContractSettings::WORKSPACE_SHARED, InitContractSettings::WORKSPACE_ISOLATED], InitContractSettings::WORKSPACE_SHARED],
        ] as $id => [$prompt, $options, $default]) {
            $questions[] = $this->choiceQuestion($root, $unreadable, $head, $id, $prompt, $options, $default);
        }

        $validation = $root->contract->validation ?? null;
        $invalid = $unreadable || ($validation !== null && !$validation instanceof stdClass);
        $questions[] = $this->question('contract.validation', 'project', 'validation_json', false, 'Which existing checks should Loop run before review and before completion, and which should external CI run without Loop waiting? Enter a JSON object with prepare, checks or pre_review command lists or a remote_acceptance or external_ci object. Omit unchanged keys.', [
            'current' => $validation instanceof stdClass ? json_encode($validation, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) : null,
            'current_source' => $invalid ? 'invalid_config' : ($validation === null ? 'not_configured' : ProjectLayout::CONFIG_RELATIVE),
            'default' => '{}',
            'default_source' => 'no changes',
            'external_ci' => $this->externalCiAdvice($head),
        ]);

        foreach ([
            'workflow.future_work.max_follow_up_slices' => ['How many follow-up candidates may invest prepare?', InitConfigLoader::DEFAULT_FOLLOW_UP_SLICES],
            'contract.interview_context' => ['Which project paths should supply interview context?', InitContractSettings::DEFAULT_INTERVIEW_CONTEXT],
            'contract.focused_test_paths' => ['Which focused test globs should a maintainer allow?', []],
        ] as $id => [$prompt, $default]) {
            [$stored, $missing] = self::storedPolicy($root, $id);
            $current = null;
            $fields = [];
            try {
                $value = $missing && !$unreadable ? $default : $stored;
                if (!is_int($value) && !is_array($value)) {
                    throw new InvalidArgumentException($id . ' has an invalid configuration value.');
                }
                $current = $this->advancedPolicyValue($id, $value);
            } catch (InvalidArgumentException $exception) {
                $fields['diagnostic'] = $exception->getMessage();
                $fields['invalid_value'] = $stored;
            }
            $source = $missing ? 'agent-loop default' : ProjectLayout::CONFIG_RELATIVE;
            if (is_int($default)) {
                $fields['allowed'] = ['min' => 1, 'max' => InitConfigLoader::MAX_FOLLOW_UP_SLICES];
            }
            $questions[] = $this->question($id, 'project', is_int($default) ? 'integer_range' : 'contract_paths', false, $prompt, [
                ...$fields,
                'current' => $current,
                'current_source' => $current === null ? 'invalid_config' : $source,
                'default' => $current ?? $default,
                'default_source' => $current === null ? 'agent-loop default' : $source,
            ]);
        }

        return $questions;
    }

    /**
     * The prompting value init.json stores, for the repair's `before`: a string as stored,
     * any other value as its JSON, and null when it is absent or the file cannot be read.
     */
    private function storedPromptingValue(string ...$keys): ?string
    {
        $path = (new ProjectLayout($this->rootPath))->configPath();
        $contents = is_file($path) ? file_get_contents($path) : false;
        $decoded = is_string($contents) ? json_decode($contents, true) : null;
        $stored = $decoded['prompting'] ?? null;
        foreach ($keys as $key) {
            $stored = is_array($stored) ? $stored[$key] ?? null : null;
        }
        if ($stored === null || is_string($stored)) {
            return $stored;
        }
        $encoded = json_encode($stored);

        return $encoded === false ? null : $encoded;
    }

    /** @return array{0: int, 1: array<string, mixed>} the file's version and its answers */
    public function readAnswers(string $path): array
    {
        if ($path === '' || !is_file($path) || !is_readable($path)) {
            throw new InvalidArgumentException('Answers file is not a readable file: ' . $path);
        }
        if (filesize($path) > self::MAX_ANSWERS_BYTES) {
            throw new InvalidArgumentException('Answers file is larger than ' . self::MAX_ANSWERS_BYTES . ' bytes.');
        }
        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            throw new InvalidArgumentException('Cannot read answers file: ' . $path);
        }
        $decoded = json_decode($contents, true, 16, JSON_THROW_ON_ERROR);
        $document = null;
        $shape = 'Answers file must be {"version": ' . self::VERSION . ', "answers": {"<question-id>": <value>}} (versions 1 to ' . (self::VERSION - 1) . ' are also read).';
        if (!is_array($decoded) || !in_array($decoded['version'] ?? null, self::ANSWERS_VERSIONS, true) || !is_array($decoded['answers'] ?? null)) {
            throw new InvalidArgumentException($shape);
        }
        $answers = [];
        foreach ($decoded['answers'] as $id => $value) {
            if (!is_string($id)) {
                throw new InvalidArgumentException($shape);
            }
            // Associative decoding loses the distinction between an empty object and a list.
            // Keep the original JSON shape for object patches, including nested command lists.
            if (in_array($id, ['runtime.container', 'contract.validation', 'project.advanced'], true) && is_array($value['value'] ?? null)) {
                $document ??= json_decode($contents, false, 16, JSON_THROW_ON_ERROR);
                $value['value'] = json_encode($document->answers->{$id}->value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            }
            $answers[$id] = $value;
        }

        return [$decoded['version'], $answers];
    }
}
