<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use voku\AgentLoop\AgentGuidance\HostSessionBinding;
use voku\AgentLoop\Execution\CommitAuthority;
use voku\AgentLoop\Execution\ExecutionGateway;
use voku\AgentLoop\FutureWorkMode;
use voku\AgentLoop\HumanExplanationPolicy;
use voku\AgentLoop\Init\GitActionPolicy;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\Init\RepositoryActivation;
use voku\AgentLoop\PathResolver;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\RecallOutputRoot;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunManifest;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunPolicyEvaluation;
use voku\AgentLoop\Workflow\Transparency\ContextCoverage;
use voku\AgentLoop\Workflow\Transparency\ContextFutureWorkPolicy;
use voku\AgentLoop\Workflow\Transparency\ContextInteractionPolicy;
use voku\AgentLoop\Workflow\Transparency\ContextOmission;
use voku\AgentMap\Index\FileEntry;
use voku\AgentMap\Index\IndexReader;
use voku\AgentRecallCompiler\Output\CompiledRecallOutputReader;
use voku\AgentSession\Session;
use voku\AgentSession\SessionHandoffProjector;
use voku\AgentSession\SessionStore;

/**
 * Read-only, budgeted task context assembled from existing owner artifacts.
 * It never compiles Recall, refreshes a map, or changes Session state: stale
 * and missing inputs are reported instead of silently repaired.
 *
 * @phpstan-type RepositoryPolicy array{
 *     interaction: HumanExplanationPolicy,
 *     futureWorkMode: FutureWorkMode,
 *     maxFollowUpSlices: int,
 *     prompting: array{language: string, blindspots: array{tone: 'measured'|'direct'|'unflinching'}},
 *     gitActions: GitActionPolicy,
 *     publicationProjected: bool,
 *     warnings: list<string>
 * }
 */
final readonly class WorkflowContextCommand
{
    private const string FOLLOW_UP_CARD_COMMAND = 'agent-loop board card create --generate-id --title <title> --format=json';

    /** Identity of a prepared follow-up comes from the board owner, not from the host (agent-kanban CardIdGenerator). */
    private const array FOLLOW_UP_TASK_IDENTITY = [
        'source' => 'card_owner',
        'command' => self::FOLLOW_UP_CARD_COMMAND,
        'rule' => 'use the card ID in the create result unchanged as the follow-up task id; never derive it from the board maximum',
    ];

    public const int DEFAULT_MAX_LINES = 120;
    public const int DEFAULT_MAX_BYTES = 12000;

    public function __construct(private string $rootPath)
    {
    }

    /**
     * The same context construction as `build()`, projected as typed facts.
     *
     * This deliberately wraps `build()` rather than reimplementing it: skipped
     * inputs and budget omissions are produced by assembling the context, so a
     * second assembler would be a second answer that drifts. Only the already
     * shape-typed keys are read — never the rendered `lines`, which is a
     * display format and has never been an API.
     */
    public function coverage(
        string $taskId,
        int $maxLines = self::DEFAULT_MAX_LINES,
        int $maxBytes = self::DEFAULT_MAX_BYTES,
    ): ContextCoverage {
        $context = $this->build($taskId, $maxLines, $maxBytes);

        $omitted = [];
        foreach ($context['omitted'] as $category => $count) {
            $omitted[] = new ContextOmission($category, $count);
        }
        // Deterministic order: the source is a category-keyed map, whose
        // iteration order is insertion order and therefore budget-dependent.
        usort($omitted, static fn (ContextOmission $left, ContextOmission $right): int => $left->category <=> $right->category);

        return new ContextCoverage(
            skipped: $context['skipped'],
            omitted: $omitted,
            interaction: new ContextInteractionPolicy(
                HumanExplanationPolicy::from($context['interaction']['human_explanations']),
            ),
            futureWork: new ContextFutureWorkPolicy(
                FutureWorkMode::from($context['future_work']['mode']),
                $context['future_work']['max_follow_up_slices'],
            ),
        );
    }

    /** @param list<string> $args */
    public function run(array $args): int
    {
        try {
            $taskId = new WorkflowTaskId($args[0] ?? '');
            if (($args[1] ?? null) === '--explain') {
                return $this->explain($taskId->value, array_slice($args, 2));
            }
            $options = $this->parse(array_slice($args, 1));
            $context = $this->build($taskId->value, $options['maxLines'], $options['maxBytes']);
            if ($options['format'] === 'json') {
                echo json_encode($context, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
            } else {
                echo implode("\n", $context['lines']) . "\n";
                if ($context['interaction']['question'] !== null) {
                    echo self::questionLine($context['interaction']['question']) . "\n";
                }
            }

            return 0;
        } catch (InvalidArgumentException $exception) {
            fwrite(STDERR, '[FAIL] workflow context: ' . $exception->getMessage() . "\n");

            return 1;
        } catch (Throwable $exception) {
            fwrite(STDERR, '[FAIL] workflow context: ' . $exception->getMessage() . "\n");

            return 1;
        }
    }

    /** @param list<string> $format */
    private function explain(string $taskId, array $format): int
    {
        if (!in_array($format, [[], ['--format', 'text'], ['--format', 'json']], true)) {
            throw new InvalidArgumentException('Expected workflow context <task-id> --explain [--format text|json]');
        }
        $explanation = new WorkflowContextExplanation($this->rootPath);
        echo $format === ['--format', 'json']
            ? WorkflowAnswer::json('workflow context --explain', $taskId, $explanation->forTask($taskId))
            : $explanation->text($taskId);

        return 0;
    }

    /**
     * @param list<string> $tokens
     * @return array{format: 'text'|'json', maxLines: int, maxBytes: int}
     */
    private function parse(array $tokens): array
    {
        $format = 'text';
        $maxLines = self::DEFAULT_MAX_LINES;
        $maxBytes = self::DEFAULT_MAX_BYTES;
        for ($index = 0, $count = count($tokens); $index < $count; ++$index) {
            $token = $tokens[$index];
            $parts = explode('=', $token, 2);
            $option = $parts[0];
            if (!in_array($option, ['--format', '--max-lines', '--max-bytes'], true)) {
                throw new InvalidArgumentException('Unknown option: ' . $token);
            }
            if (count($parts) === 2) {
                $value = trim($parts[1]);
            } else {
                if (!isset($tokens[$index + 1]) || str_starts_with($tokens[$index + 1], '--')) {
                    throw new InvalidArgumentException($option . ' requires a value.');
                }
                $value = trim($tokens[++$index]);
            }
            $token = $option;
            if ($value === '') {
                throw new InvalidArgumentException($token . ' requires a non-empty value.');
            }
            match ($token) {
                '--format' => $format = $value,
                '--max-lines' => $maxLines = $this->positive($value, '--max-lines'),
                '--max-bytes' => $maxBytes = $this->positive($value, '--max-bytes'),
            };
        }
        if (!in_array($format, ['text', 'json'], true)) {
            throw new InvalidArgumentException('--format must be text or json.');
        }
        if ($maxLines < 12 || $maxBytes < 512) {
            throw new InvalidArgumentException('Context budgets require at least --max-lines=12 and --max-bytes=512 so omissions remain visible.');
        }

        /** @var 'text'|'json' $format */
        return compact('format', 'maxLines', 'maxBytes');
    }

    /**
     * @param RunPolicyEvaluation|null $shown the next step that the caller shows, when it is another one than the manifest names
     * @return array{
     *     schema_version: string,
     *     task_id: string,
     *     prompting: array{language: string, blindspots: array{tone: 'measured'|'direct'|'unflinching'}},
     *     interaction: array{
     *         human_explanations: 'ask'|'always'|'never',
     *         interactive_behavior: 'ask'|'generate'|'skip',
     *         unattended_behavior: 'generate'|'skip',
     *         authority_bearing_decisions: 'human_required',
     *         host_session: array{state: string, source: string|null, session_id: string|null, preference: 'not_applicable'|'unavailable'|'unknown'|'known', mode: string|null, mode_source: 'task_override'|'session_default'|'shared_default'|null},
     *         question: array{id: 'interaction_mode', text: string, blocking: false, unattended: 'skip', choices: list<array{id: string, effect: string, command: string}>}|null
     *     },
     *     future_work: array{
     *         mode: 'focus'|'discover'|'invest',
     *         max_follow_up_slices: int,
     *         current_contract_scope_expansion: 'forbidden',
     *         follow_up_authority: 'separate_contract_required',
     *         follow_up_task_identity?: array{source: 'card_owner', command: string, rule: string}
     *     },
     *     git_actions: array<string, array{value: string, source: string}>,
     *     lines: list<string>,
     *     omitted: array<string, int>,
     *     skipped: list<string>
     * }
     */
    public function build(string $taskId, int $maxLines, int $maxBytes, ?RunPolicyEvaluation $shown = null): array
    {
        $report = (new WorkflowReportCommand($this->rootPath))->buildReport($taskId);
        $repositoryPolicy = $this->repositoryPolicy();
        $policy = $repositoryPolicy['interaction'];
        $futureWorkMode = $repositoryPolicy['futureWorkMode'];
        $maxFollowUpSlices = $repositoryPolicy['maxFollowUpSlices'];
        $prompting = $repositoryPolicy['prompting'];

        $budget = new WorkflowContextBudget($maxLines, $maxBytes);
        $budget->add('header', 'Task: ' . $taskId);
        $budget->add('header', 'Run: ' . ($report['run_id'] ?? 'missing'));
        $budget->add('header', 'Session: ' . ($report['session']['id'] ?? 'missing'));
        $manifest = (new RunManifestProjector($this->rootPath))->project($taskId);
        $hostSession = $this->hostSession($taskId);
        foreach ($this->policyLines($taskId, $manifest, $repositoryPolicy, $hostSession) as $index => ['line' => $line]) {
            // Protected (authority) and ahead of every omittable line, so a bounded context never drops it (#1656).
            $budget->add($index === 0 ? 'authority' : 'policy', $line);
        }
        $question = $hostSession['preference'] === 'unknown' ? $this->interactionQuestion((string) $hostSession['session_id']) : null;

        $this->addLifecycleAuthority($budget, $shown ?? $manifest);

        $contract = $report['contract'];
        if ($contract['status'] === 'missing') {
            $budget->add('contract', 'Contract: missing');
        } else {
            $budget->add(
                'contract',
                'Contract: revision ' . $contract['revision'] . ', '
                . ($contract['approval']['by'] === null ? 'not approved' : 'approved by ' . $contract['approval']['by']
                    . (($contract['approval']['policy'] ?? null) === TaskContract::APPROVAL_POLICY_DELEGATED ? ' (delegated approval, not a human approval)' : '')),
            );
            if (isset($contract['change_request'])) {
                $budget->add('contract', (new WorkflowContextCard(MessageCatalog::forLanguage(MessageCatalog::SOURCE_LANGUAGE)))->changeRequest($taskId, $contract['change_request']));
            }
            $budget->section('Goal');
            $budget->add('contract', '  ' . $contract['goal']);
            $budget->section($contract['status'] === TaskContract::APPROVED ? 'Approved scope' : 'Unapproved scope');
            foreach ($contract['scope'] as $scope) {
                $budget->add('scope', '  ' . $scope);
            }
            foreach (LinkedCodeRules::lines($this->rootPath, $contract['scope']) as $line) {
                $budget->add('scope', '  ' . $line);
            }
            if ($contract['non_goals'] !== []) {
                $budget->section('Non-goals');
                foreach ($contract['non_goals'] as $nonGoal) {
                    $budget->add('contract', '  ' . $nonGoal);
                }
            }
            if ($contract['acceptance_criteria'] !== []) {
                $budget->section('Acceptance criteria (required, not proof)');
                foreach ($contract['acceptance_criteria'] as $criterion) {
                    $budget->add('acceptance', '  ' . $criterion);
                }
            }
            $this->addDeveloperInterview($budget, $taskId);
        }

        $session = $this->session($taskId, $report['session']['id'] ?? null);
        if ($session !== null) {
            $this->addSessionState($budget, $session);
        }
        $this->addExecutionContract($budget, $taskId);
        $hasBundleNavigation = $this->addRecall($budget, $taskId);
        if (!$hasBundleNavigation) {
            $this->addMap($budget, $this->stringList($contract['scope'] ?? null));
        }
        $connected = ConnectedFiles::lines($this->rootPath, $this->stringList($contract['scope'] ?? null));
        if ($connected !== []) {
            $budget->section('Connected files');
            foreach ($connected as $line) {
                $budget->add('connected file line', '  ' . $line);
            }
        }
        $this->addEarlierFindings($budget, $taskId, $contract['revision'] ?? null);
        $budget->section('Required validation');
        foreach ($report['validation'] as $validation) {
            $budget->add('validation', sprintf(
                '  [%s] %s (Contract revision %d, source %s)',
                $validation['status'],
                $validation['command'],
                $validation['contract_revision'],
                $validation['source'],
            ));
        }
        if ($report['validation'] === []) {
            $budget->add('validation', '  [SKIP] no Contract validation requirements');
        }
        $budget->finish();
        if (($budget->omitted()['execution_contract'] ?? 0) > 0) {
            throw new RuntimeException(
                'Governed execution contract exceeds the current context budget. Increase --max-lines/--max-bytes; refusing to present a partial L1.',
            );
        }

        if ($contract['status'] === TaskContract::APPROVED && is_int($contract['revision'])) {
            $budget->appendAdvice(ContractRevisionContext::lines($this->rootPath, $taskId, $contract['revision']));
        }

        return [
            'schema_version' => '2.0',
            'task_id' => $taskId,
            'prompting' => $prompting,
            'interaction' => [
                'human_explanations' => $policy->value,
                'interactive_behavior' => $policy->interactiveBehavior(),
                'unattended_behavior' => $policy->unattendedBehavior(),
                'authority_bearing_decisions' => 'human_required',
                'host_session' => $hostSession,
                'question' => $question,
            ],
            'future_work' => [
                'mode' => $futureWorkMode->value,
                'max_follow_up_slices' => $maxFollowUpSlices,
                'current_contract_scope_expansion' => 'forbidden',
                'follow_up_authority' => 'separate_contract_required',
            ] + ($futureWorkMode === FutureWorkMode::INVEST ? ['follow_up_task_identity' => self::FOLLOW_UP_TASK_IDENTITY] : []),
            'git_actions' => $repositoryPolicy['gitActions']->actions,
            'lines' => $budget->lines(),
            'omitted' => $budget->omitted(),
            'skipped' => $budget->skipped(),
        ];
    }

    /**
     * The policy a short context cannot leave out: the git actions, configuration warnings, a chosen interaction
     * mode, and every value that is not the product default.
     *
     * @return list<string>
     */
    public function notablePolicyLines(string $taskId, RunManifest $manifest): array
    {
        $lines = $this->policyLines($taskId, $manifest, $this->repositoryPolicy(), $this->hostSession($taskId));

        return array_column(array_filter($lines, static fn (array $line): bool => $line['notable']), 'line');
    }

    /**
     * The git actions come first.
     *
     * @param RepositoryPolicy $repositoryPolicy
     * @param array{preference: string, mode: string|null, ...} $hostSession
     * @return non-empty-list<array{line: string, notable: bool}>
     */
    private function policyLines(string $taskId, RunManifest $manifest, array $repositoryPolicy, array $hostSession): array
    {
        $loader = new InitConfigLoader($this->rootPath);
        $default = $loader->load(null);
        $lines = [[
            'line' => $repositoryPolicy['gitActions']->line($repositoryPolicy['publicationProjected'], $this->commitAuthority($taskId, $manifest)),
            'notable' => true,
        ]];
        foreach ($repositoryPolicy['warnings'] as $warning) {
            $lines[] = ['line' => $warning, 'notable' => true];
        }
        $policy = $repositoryPolicy['interaction'];
        $lines[] = [
            'line' => 'Human explanations: ' . $policy->value
                . ' (interactive: ' . $policy->interactiveBehavior()
                . '; unattended: ' . $policy->unattendedBehavior()
                . '). Optional model-generated explanation work only; deterministic projections stay available; human authority remains required.',
            'notable' => $policy->value !== $default['interaction']['human_explanations'],
        ];
        $lines[] = [
            'line' => $this->futureWorkLine($repositoryPolicy['futureWorkMode'], $repositoryPolicy['maxFollowUpSlices']),
            'notable' => $repositoryPolicy['futureWorkMode']->value !== $default['workflow']['future_work']['mode'],
        ];
        $prompting = $repositoryPolicy['prompting'];
        $presentationLanguage = WorkflowPresentationLanguage::resolve($this->rootPath);
        $lines[] = [
            'line' => 'Response language: ' . $presentationLanguage->language
                . self::languageSource($presentationLanguage->source, $prompting['language'])
                . '; preserve source text, technical identifiers, evidence citations, and required machine-readable status tokens.',
            'notable' => $presentationLanguage->source !== WorkflowPresentationLanguage::SOURCE_PROJECT || $prompting['language'] !== $default['prompting']['language'],
        ];
        $lines[] = ['line' => GitActionPolicy::legend(), 'notable' => false];
        $tone = $loader->localOverrides($prompting)['prompting']['blindspots']['tone'];
        $lines[] = [
            'line' => 'Blind-spot presentation: ' . $tone . ' tone. Focus on the task or concern supplied by the user; do not invent personal motives or evidence.',
            'notable' => $tone !== $default['prompting']['blindspots']['tone'],
        ];
        if ($hostSession['mode'] !== null) {
            $guidance = $hostSession['mode'] === 'autonomous'
                ? 'Continue authorized implementation, verification, independent review and in-scope repair without redundant permission requests.'
                : 'Discuss meaningful implementation choices and invite feedback; handle routine work without ceremonial confirmations.';
            $lines[] = ['line' => 'Interaction mode: ' . $hostSession['mode'] . '. ' . $guidance . ' Behavioral guidance only; no authorization or gate changes.', 'notable' => true];
        } elseif ($hostSession['preference'] === 'unavailable') {
            $lines[] = ['line' => 'Interaction preference unavailable or invalid; no authority is inferred.', 'notable' => true];
        }

        return $lines;
    }

    private static function languageSource(string $source, string $projectLanguage): string
    {
        return match ($source) {
            WorkflowPresentationLanguage::SOURCE_HOST_SESSION => ' (host session; project: ' . $projectLanguage . ')',
            WorkflowPresentationLanguage::SOURCE_LOCAL => ' (' . ProjectLayout::LOCAL_CONFIG_RELATIVE . '; project: ' . $projectLanguage . ')',
            WorkflowPresentationLanguage::SOURCE_USER_DEFAULT => ' (user default; project: ' . $projectLanguage . ')',
            default => '',
        };
    }

    /**
     * Binding and preference are separate facts: an unbound or invalid session
     * has no preference to ask for, an unreadable store is not "no preference".
     *
     * @return array{state: string, source: string|null, session_id: string|null, preference: 'not_applicable'|'unavailable'|'unknown'|'known', mode: string|null, mode_source: 'task_override'|'session_default'|'shared_default'|null}
     */
    private function hostSession(string $taskId): array
    {
        $binding = HostSessionBinding::fromEnvironment();
        $projection = [
            'state' => $binding->state,
            'source' => $binding->source,
            'session_id' => $binding->sessionId,
            'preference' => 'not_applicable',
            'mode' => null,
            'mode_source' => null,
        ];
        if ($binding->state !== HostSessionBinding::BOUND) {
            return $projection;
        }
        if ($binding->directory === null) {
            return ['preference' => 'unavailable'] + $projection;
        }
        try {
            $preference = $binding->preference();
            $shared = $binding->inheritsSharedDefault();
        } catch (Throwable) {
            return ['preference' => 'unavailable'] + $projection;
        }
        if ($preference === null) {
            return ['preference' => 'unknown'] + $projection;
        }

        return [
            'preference' => 'known',
            'mode' => $preference->modeFor($taskId),
            'mode_source' => match (true) {
                isset($preference->taskOverrides[$taskId]) => 'task_override',
                $shared => 'shared_default',
                default => 'session_default',
            },
        ] + $projection;
    }

    /** @return array{id: 'interaction_mode', text: string, blocking: false, unattended: 'skip', choices: list<array{id: string, effect: string, command: string}>} */
    private function interactionQuestion(string $sessionId): array
    {
        $command = (new RepositoryActivation($this->rootPath))->cliPath() . ' workflow interaction ' . $sessionId . ' ';

        return [
            'id' => 'interaction_mode',
            'text' => 'How should I work in this session: discuss meaningful choices with you, or continue autonomously inside the approved scope?',
            'blocking' => false,
            'unattended' => 'skip',
            'choices' => [
                ['id' => 'collaborative', 'effect' => 'Discuss meaningful implementation choices; routine work needs no confirmation.', 'command' => $command . 'collaborative'],
                ['id' => 'autonomous', 'effect' => 'Continue authorized work, review and in-scope repair without extra questions. This choice changes no approval.', 'command' => $command . 'autonomous'],
            ],
        ];
    }

    /**
     * Rendered outside the context budget: an optional question must never evict
     * Contract content or make a bounded execution contract exceed its budget.
     *
     * @param array{text: string, choices: list<array{id: string, effect: string, command: string}>} $question
     */
    public static function questionLine(array $question): string
    {
        return 'Ask the developer once, before host work (skip when unattended or already stated): ' . $question['text']
            . ' Save the answer: ' . implode(' | ', array_column($question['choices'], 'command'))
            . '. Grants no authority and blocks nothing.';
    }

    /** @return RepositoryPolicy */
    private function repositoryPolicy(): array
    {
        $layout = new ProjectLayout($this->rootPath);
        $config = (new InitConfigLoader($this->rootPath))->load($layout->configPath());
        $warnings = array_values(array_filter(
            $config['warnings'],
            static fn (string $warning): bool => InitConfigLoader::isUnreadableWarning($warning)
                || str_starts_with($warning, '[WARN] setup config: interaction')
                || str_starts_with($warning, '[WARN] setup config: prompting')
                || str_starts_with($warning, '[WARN] setup config: workflow')
                || str_starts_with($warning, GitActionPolicy::WARNING_PREFIX),
        ));

        return [
            'interaction' => HumanExplanationPolicy::from($config['interaction']['human_explanations']),
            'futureWorkMode' => FutureWorkMode::from($config['workflow']['future_work']['mode']),
            'maxFollowUpSlices' => $config['workflow']['future_work']['max_follow_up_slices'],
            'prompting' => $config['prompting'],
            'gitActions' => GitActionPolicy::fromConfig($config),
            'publicationProjected' => $config['host_policy']['publication'] === InitConfigLoader::PUBLICATION_PROJECTED,
            'warnings' => $warnings,
        ];
    }

    private function futureWorkLine(FutureWorkMode $mode, int $maxFollowUpSlices): string
    {
        $behavior = match ($mode) {
            FutureWorkMode::FOCUS => 'do not proactively inspect adjacent future work after the current task completes',
            FutureWorkMode::DISCOVER => 'after the current task completes, permit one bounded future-work reflection but do not prepare or execute follow-up work',
            FutureWorkMode::INVEST => 'after the current task completes, permit bounded future-work reflection and preparation of up to ' . $maxFollowUpSlices . ' separate follow-up candidate slice(s)',
        };

        $identity = $mode === FutureWorkMode::INVEST
            ? ' Create each candidate\'s card with `' . self::FOLLOW_UP_CARD_COMMAND . '` and use the returned card ID unchanged as its task id; never derive an ID from the board\'s highest number.'
            : '';

        return 'Future work: ' . $mode->value . '; ' . $behavior
            . '. Never widen the current Contract; follow-up execution requires separate Contract authority.' . $identity;
    }

    /**
     * The developer's interview answers and waivers: human decisions about business rules, recorded with the Contract.
     * They bind only where the approved Contract states them; an answer it leaves out is context, not an instruction.
     */
    private function addDeveloperInterview(WorkflowContextBudget $budget, string $taskId): void
    {
        try {
            $interview = (new ContractInterviewStore($this->rootPath))->find($taskId);
        } catch (RuntimeException $exception) {
            $budget->section('Developer interview (recorded human answers: binding only where the approved Contract states them; not proof)');
            $budget->add('acceptance', '  unreadable: ' . $exception->getMessage());

            return;
        }
        if ($interview === null || ($interview->questions === [] && $interview->roundWaiver === null)) {
            return;
        }
        $budget->section('Developer interview (recorded human answers: binding only where the approved Contract states them; not proof)');
        if ($interview->roundWaiver !== null) {
            $budget->add('acceptance', '  round waived by ' . $interview->roundWaiver['by'] . ': ' . $interview->roundWaiver['reason']);
        }
        foreach ($interview->questions as $question) {
            $toAgent = $question->isAskedByDeveloper();
            $budget->add('acceptance', '  ' . $question->id . ($toAgent ? ' (' . $question->askedBy . ' asks the agent)' : '') . ': ' . $question->question);
            $budget->add('acceptance', match (true) {
                $question->isAnswered() && $toAgent => '    agent response by ' . $question->answeredBy . ' (evidence, not authority; ' . implode(', ', $question->answerEvidence) . '): '
                    . preg_replace('/\s+/', ' ', (string) $question->answer),
                $question->isAnswered() => '    answer by ' . $question->answeredBy . ': ' . preg_replace('/\s+/', ' ', (string) $question->answer),
                $question->isWaived() => '    waived by ' . $question->waivedBy . ': ' . $question->waiverReason,
                $toAgent => '    open: the agent has not responded yet',
                default => '    open: not answered yet',
            });
        }
    }

    /**
     * The task's pipeline commit authority for the Git actions line (#1868), read like `pipeline status --all` reads it:
     * from the Run and its projected execution plan, plus the remote-acceptance publication of an in-progress pipeline.
     * A complete pipeline whose candidate changed since (any drift but none or unchanged, as `pipeline status` routes it)
     * reads as candidate_changed; when the checkout still holds the base, the denial names the missing adoption (#2011).
     * A failure reads as unreadable, which the line treats as a restriction.
     */
    private function commitAuthority(string $taskId, RunManifest $manifest): CommitAuthority
    {
        try {
            $run = (new GovernedRunStore($this->rootPath))->find($taskId);
            $runEnded = $run !== null && TaskValidity::runEnded($this->rootPath, $run);
            $plan = $manifest->references['execution_plan'] ?? null;
            $plan = is_array($plan) ? $plan : [];
            $pipeline = is_array($plan['pipeline'] ?? null) ? $plan['pipeline'] : [];
            $progress = is_string($pipeline['state'] ?? null) ? $pipeline['state'] : null;
            $state = match ($plan['state'] ?? null) {
                'prepared' => $progress === null ? 'unreadable' : ($progress === 'stale' ? 'stale_state' : $progress),
                'stale' => 'stale_plan',
                'none' => 'none',
                'selected' => 'selected',
                RunManifestProjector::PLAN_MISSING => RunManifestProjector::PLAN_MISSING,
                default => 'unreadable',
            };
            $gateway = new ExecutionGateway($this->rootPath);
            $notAdopted = false;
            if ($state === 'complete' && !$runEnded) {
                $drift = $gateway->observeCandidateDrift($taskId)[0];
                $notAdopted = $drift === 'awaiting_adoption';
                if (!in_array($drift, ['none', 'unchanged'], true)) {
                    $state = 'candidate_changed';
                }
            }
            $publication = null;
            if ($state === 'in_progress' && !$runEnded) {
                $observed = $gateway->observeStatusProjection($taskId);
                if ($observed !== null && $observed[0]->runId !== $run?->runId) {
                    return CommitAuthority::unreadable();
                }
                $publication = $observed === null ? null : $gateway->remoteAcceptancePublication($observed[0], $observed[1]);
            }

            return CommitAuthority::forPipelineState($state, $runEnded, $publication, $notAdopted);
        } catch (Throwable) {
            return CommitAuthority::unreadable();
        }
    }

    private function addLifecycleAuthority(WorkflowContextBudget $budget, RunManifest|RunPolicyEvaluation $step): void
    {
        $budget->section('Lifecycle authority (agent-loop)');
        $budget->add('authority', '  State: ' . $step->state);
        $budget->add('authority', '  Next kind: ' . $step->nextActionKind);
        $budget->add('authority', '  Next: ' . $step->nextAction);
    }

    private function session(string $taskId, mixed $id): ?Session
    {
        if (!is_string($id) || $id === '') {
            return null;
        }
        $root = (new ProjectLayout($this->rootPath))->sessionsRoot();
        $session = null;
        try {
            $session = (new SessionStore())->load($root, $id);
        } catch (Throwable) {
            $session = null;
        }
        if ($session === null) {
            return null;
        }

        return $session->taskId === $taskId ? $session : null;
    }

    private function addSessionState(WorkflowContextBudget $budget, Session $session): void
    {
        $handoff = (new SessionHandoffProjector())->project($session);

        $budget->section('Session decisions and assumptions');
        foreach ($handoff->decisions as $decision) {
            $budget->add('decision', '  ' . $decision . ' (Session handoff)');
        }
        foreach ($handoff->assumptions as $assumption) {
            $budget->add('assumption', '  ' . $assumption . ' (Session handoff)');
        }
        $budget->section('Recent checkpoints');
        foreach (array_slice(array_reverse($handoff->checkpoints), 0, 5) as $checkpoint) {
            $budget->add('checkpoint', '  ' . $checkpoint['id'] . ' ' . $checkpoint['title']);
        }
    }

    private function addExecutionContract(WorkflowContextBudget $budget, string $taskId): void
    {
        $reference = (new ExecutionContractStore($this->rootPath))->materializeCurrentReadyDocument($taskId);
        if (($reference['state'] ?? null) !== 'ready') {
            return;
        }

        $document = $reference['materialized_document'] ?? null;
        if (!is_array($document)) {
            throw new RuntimeException('Ready execution contract has no materialized document.');
        }
        $source = $document['source'] ?? null;
        $content = $document['content'] ?? null;
        if (!is_array($source) || !is_string($content)) {
            throw new RuntimeException('Ready execution contract materialization is invalid.');
        }
        $path = $source['path'] ?? null;
        $sha256 = $source['sha256'] ?? null;
        if (!is_string($path) || !is_string($sha256)) {
            throw new RuntimeException('Ready execution contract materialization has an invalid source.');
        }

        $budget->section('Governed execution contract');
        $budget->add('execution_contract', '  Source: ' . $path . ' (' . $sha256 . ')');
        foreach (explode("\n", rtrim($content, "\n")) as $line) {
            $budget->add('execution_contract', $line === '' ? '' : '  ' . $line);
        }
    }

    /**
     * @return bool true when the compiled bundle supplied navigation facts or
     *              an explicit navigation status. Otherwise the current map is
     *              read directly without mutating or rebuilding it.
     */
    private function addRecall(WorkflowContextBudget $budget, string $taskId): bool
    {
        $directory = (new ProjectLayout($this->rootPath))->recallTaskDirectory($taskId);
        $reader = new CompiledRecallOutputReader();
        $relative = RecallOutputRoot::relativeTo($this->rootPath, $reader->identityPath($directory));
        $output = null;
        $invalid = false;
        try {
            $output = $reader->read($directory);
        } catch (RuntimeException) {
            $invalid = true;
        }
        if ($invalid) {
            $budget->skip('recall: invalid ' . $relative);

            return false;
        }
        if ($output === null) {
            $budget->skip('recall: missing ' . $relative);

            return false;
        }

        $budget->section('Selected guidance');
        if (StaleLearningProof::leftLearningOutOf($output)) {
            $budget->add('guidance', '  unknown, learning was not read for this task');
        }
        foreach ([...$output->selectedGuidance(), ...$output->selectedConstraints()] as $id) {
            // The owner drops empty ids; a whitespace-only one would still
            // reach the context as a blank guidance line.
            if (trim($id) === '') {
                continue;
            }
            $budget->add('guidance', '  ' . $id . ' (' . $relative . ')');
        }

        if (!$output->hasFacts()) {
            return false;
        }
        if (!$output->areFactsReadable()) {
            // Compiled facts exist but cannot be read. Returning true keeps the
            // caller from silently falling back to the live map, which would
            // present current navigation as though the bundle had supplied it.
            $budget->skip('recall: invalid compiled facts in ' . RecallOutputRoot::relativeTo($this->rootPath, $directory));

            return true;
        }

        $handledNavigation = false;
        $addedCoordination = false;
        foreach ($output->facts() as $fact) {
            if ($fact->type === 'kanban') {
                $card = is_array($fact->payload['card'] ?? null) ? $fact->payload['card'] : [];
                if (!$addedCoordination) {
                    $budget->section('Task coordination');
                    $addedCoordination = true;
                }
                $source = $fact->sourceRef ?? 'unknown board source';
                $title = is_string($card['title'] ?? null) ? trim($card['title']) : '';
                $lane = is_string($card['lane'] ?? null) ? trim($card['lane']) : '';
                $status = is_string($card['status'] ?? null) ? trim($card['status']) : '';
                $budget->add('coordination', '  ' . ($title === '' ? $source : $title) . ' (' . trim(implode(' / ', array_filter([$lane, $status]))) . ')');
                if (is_string($card['next_action'] ?? null) && trim($card['next_action']) !== '') {
                    $budget->add('coordination', '  Next: ' . trim($card['next_action']));
                }

                continue;
            }
            if ($fact->type === 'navigation_candidates') {
                (new WorkflowRankedMapContextExpander($this->rootPath))->add($budget, $fact);
                continue;
            }
            if ($fact->type === 'navigation_status') {
                $scope = $fact->scope === [] ? 'unknown' : implode(', ', $fact->scope);
                $status = is_string($fact->payload['status'] ?? null) ? $fact->payload['status'] : 'unavailable';
                $budget->skip('agent-map: ' . $status . ' for ' . $scope . ' (recorded in recall bundle)');
                $handledNavigation = true;
                continue;
            }
            if ($fact->type !== 'navigation') {
                continue;
            }
            $handledNavigation = true;
            $budget->section('Relevant symbols');
            $file = is_string($fact->payload['path'] ?? null) ? $fact->payload['path'] : 'unknown';
            foreach ($fact->payload['symbols'] ?? [] as $symbol) {
                if (!is_array($symbol) || !is_string($symbol['fqn'] ?? null)) {
                    continue;
                }
                $line = is_int($symbol['line_start'] ?? null) ? $symbol['line_start'] : 0;
                $budget->add('symbol', '  ' . $symbol['fqn'] . ' — ' . $file . ':' . $line);
                $name = is_string($symbol['name'] ?? null) && $symbol['name'] !== '' ? $symbol['name'] : $symbol['fqn'];
                $methods = is_array($symbol['methods'] ?? null) ? $symbol['methods'] : [];
                foreach ($methods as $method) {
                    if (!is_array($method) || !is_string($method['name'] ?? null)) {
                        continue;
                    }
                    $methodLine = is_int($method['line_start'] ?? null) ? $method['line_start'] : 0;
                    $budget->add('symbol', '    ' . $name . '::' . $method['name'] . '() — ' . $file . ':' . $methodLine);
                }
            }
        }

        return $handledNavigation;
    }

    /** Last of the omittable lines, so a small budget leaves them out first. addRecall() reports an output it cannot read. */
    private function addEarlierFindings(WorkflowContextBudget $budget, string $taskId, ?int $revision): void
    {
        try {
            $output = (new CompiledRecallOutputReader())->read((new ProjectLayout($this->rootPath))->recallTaskDirectory($taskId));
        } catch (RuntimeException) {
            return;
        }
        if ($output === null || $revision === null || !$output->bindsTo($taskId, $revision)) {
            return; // The Findings of another revision can be about other files.
        }
        foreach ($output->facts() as $fact) {
            if ($fact->type === 'learning_finding_status') {
                $budget->skip('earlier findings: unknown, agent-learning could not list them');
            }
        }
        foreach (QuickTaskContext::findingLines($output) as $line) {
            $budget->add('finding', $line);
        }
    }

    /** @param list<string> $scope */
    private function addMap(WorkflowContextBudget $budget, array $scope): void
    {
        $indexPath = (new ProjectLayout($this->rootPath))->mapIndex();
        $relativeIndex = PathResolver::relativeTo($this->rootPath, $indexPath);
        if (!is_file($indexPath)) {
            $budget->skip('agent-map: index missing (' . $relativeIndex . ')');

            return;
        }
        try {
            $index = (new IndexReader())->readSections($indexPath, ['files']);
        } catch (Throwable) {
            $budget->skip('agent-map: index invalid (' . $relativeIndex . ')');

            return;
        }
        $budget->section('Relevant symbols');
        foreach ($scope as $path) {
            $file = $index->file($path);
            if ($file instanceof FileEntry) {
                $this->addFileSymbols($budget, $file);

                continue;
            }

            $prefix = rtrim($path, '/') . '/';
            $matches = array_filter($index->files, static fn (FileEntry $entry): bool => str_starts_with($entry->path, $prefix));
            if ($matches !== []) {
                foreach ($matches as $match) {
                    $this->addFileSymbols($budget, $match);
                }

                continue;
            }

            $budget->skip("agent-map: scope entry '{$path}' matched no file in the index (check the path, or that {$relativeIndex} is up to date)");
        }
    }

    private function addFileSymbols(WorkflowContextBudget $budget, FileEntry $file): void
    {
        foreach ($file->symbols as $symbol) {
            $budget->add('symbol', '  ' . $symbol->fqn . ' — ' . $file->path . ':' . $symbol->lineStart);
            foreach ($symbol->methods as $method) {
                $budget->add('symbol', '    ' . $symbol->name . '::' . $method->name . '() — ' . $file->path . ':' . $method->lineStart);
            }
        }
    }

    private function positive(string $value, string $option): int
    {
        if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < 1) {
            throw new InvalidArgumentException($option . ' requires a positive integer.');
        }

        return (int) $value;
    }

    /** @return list<string> */
    private function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, static fn (mixed $item): bool => is_string($item)));
    }
}
