<?php

declare(strict_types=1);

namespace voku\AgentLoop\Init;

use InvalidArgumentException;
use RuntimeException;
use stdClass;
use voku\AgentLoop\Execution\ExecutionPlan;
use voku\AgentLoop\GitWorkTree;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Workflow\FocusedTestPathPattern;

/**
 * The `contract` section of init config.
 *
 * `focused_test_paths` lists the globs whose matching files may join an approved
 * Contract through `workflow plan --supersede --add-scope` without a new human
 * approval. It is empty by default: nothing qualifies until a project opts in.
 *
 * The patterns that decide a carried approval are read from the config as
 * committed at the approved Contract's base commit (`committedFocusedTestPatterns()`),
 * never from the working tree, so an agent cannot widen its own approval by editing
 * `.agent-loop/init.json` during the Run.
 *
 * `validation` declares the project's own validation guidance: `prepare` lists the
 * commands that provide ignored dependencies (for example `composer install`), `checks`
 * the checks a Contract is expected to run (for example `composer ci`). It is guidance,
 * never authority: nothing is executed or approved because of it, and a Contract still
 * declares and approves its own exact commands. `ContractValidationGuidance` compares a
 * Contract's validation with it.
 *
 * `validation.pre_review` is the one list `workflow plan` uses (#1518): it copies it into a new candidate Contract
 * that names no pre-review list. It still executes nothing by itself: the copied list is shown on the approval card
 * and only runs once that revision is approved. It is read from the committed file at the Contract base
 * (`committedPreReviewValidation()`), and an invalid entry refuses planning instead of being dropped.
 *
 * `interview` (`off` by default, or `required`) opts a project into the developer interview round: while it is
 * `required`, a candidate Contract cannot be approved until the agent has recorded evidence-grounded questions and a
 * named human has answered or waived each one (`workflow interview`). `interview_context` lists the files or
 * directories whose Markdown the interview evidence pack searches for documented rules (default: MEMORY.md, AGENTS.md,
 * docs/adr, docs/decisions). Both are read from the file as committed at the Contract base commit
 * (`committedInterview()`), so an agent cannot switch the gate off for its own Contract.
 *
 * `validation.remote_acceptance` opts a project into remote acceptance (#1724): the trusted GitHub Actions workflow, the
 * events that may trigger it, and for each acceptance command the CI jobs and step names that run it. The execution
 * plan of a Contract with a pre-review list freezes it from the file as committed at the base commit
 * (`committedRemoteAcceptance()`), so the Contract approval is the authority for that coverage; verify then takes
 * a trusted CI run of the exact candidate instead of running the acceptance list locally.
 *
 * `validation.external_ci` names the checks the project leaves to its external CI (#1974): each command with the CI
 * configuration file that runs it. A Contract that does not list such a command finishes without it. Loop does not
 * run it, wait for it or ask CI about it; the approval card and the finish result say that Loop did not verify it
 * (`committedExternalChecks()`).
 *
 * `workspace` (`shared` by default, or `isolated`) chooses where a Run works (#1724): `isolated` makes `enter` create one
 * registered worktree for the Run at the Contract base, outside the owner checkout, and prepare it with
 * `validation.prepare`. The execution plan freezes it from the file as committed at the base commit
 * (`committedWorkspace()`), so the Contract approval covers those prepare commands.
 *
 * `approval` (`human` by default, or `delegated`) decides who records a task's first Contract approval: under
 * `delegated` the acting agent may approve it under its own name with `workflow approve --delegated`, and the record
 * says `approval_policy: delegated`. It is read from the file as committed at the Contract base commit and at HEAD
 * (`committedApproval()`); `ContractApprovalPolicy` decides each candidate.
 *
 * @phpstan-import-type RemoteAcceptance from ExecutionPlan
 */
final readonly class InitContractSettings
{
    public function __construct(private string $rootPath)
    {
    }

    /**
     * @param mixed $shape the decoded `contract` value, objects kept as objects
     * @param list<string> $warnings
     *
     * @return array{focused_test_paths: list<string>, validation: array{prepare: list<string>, checks: list<string>}}
     */
    public function read(mixed $shape, array &$warnings): array
    {
        $advisoryWarnings = [];

        return [
            'focused_test_paths' => array_map(
                static fn (FocusedTestPathPattern $pattern): string => $pattern->pattern,
                $this->patterns($shape, $warnings),
            ),
            // Advisory guidance: its own problems are reported where it is compared (ContractValidationGuidance, from the
            // committed file), never added to the config warnings that make ProjectLayout refuse a Run.
            'validation' => $shape instanceof stdClass ? self::validation($shape, $advisoryWarnings) : ['prepare' => [], 'checks' => []],
        ];
    }

    /**
     * The `contract.validation` guidance declared in `.agent-loop/init.json` as committed at $commit,
     * read like `committedFocusedTestPatterns()`: empty when the commit is unknown or the file is not
     * committed there, and the warnings cover only the `contract.validation` entry.
     *
     * @return array{prepare: list<string>, checks: list<string>, warnings: list<string>}
     */
    public function committedValidation(?string $commit): array
    {
        $none = ['prepare' => [], 'checks' => [], 'warnings' => []];
        if ($commit === null) {
            return $none;
        }
        $content = GitWorkTree::fileAt($this->rootPath, $commit, ProjectLayout::CONFIG_RELATIVE);
        if ($content === null || $content === '') {
            return $none;
        }
        $shape = json_decode($content);
        if (!$shape instanceof stdClass) {
            return ['prepare' => [], 'checks' => [], 'warnings' => ['[WARN] init config: invalid JSON; no contract.validation guidance applies']];
        }
        if (!property_exists($shape, 'contract') || !$shape->contract instanceof stdClass) {
            return $none;
        }
        $warnings = [];
        $validation = self::validation($shape->contract, $warnings);

        return $validation + ['warnings' => array_map(InitConfigLoader::oneLine(...), $warnings)];
    }

    /**
     * @param list<string> $warnings
     *
     * @return array{prepare: list<string>, checks: list<string>}
     */
    private static function validation(stdClass $contract, array &$warnings): array
    {
        $empty = ['prepare' => [], 'checks' => []];
        if (!property_exists($contract, 'validation')) {
            return $empty;
        }
        $shape = $contract->validation;
        if (!$shape instanceof stdClass) {
            $warnings[] = '[WARN] init config: contract.validation must be an object with prepare and checks lists';

            return $empty;
        }
        foreach (array_keys(get_object_vars($shape)) as $key) {
            if (!in_array($key, self::VALIDATION_KEYS, true)) {
                $warnings[] = '[WARN] init config: contract.validation.' . InitConfigLoader::untrustedValue(sprintf('%s', $key)) . ' is not supported (' . implode(', ', self::VALIDATION_KEYS) . ')';
            }
        }

        return [
            'prepare' => self::commands($shape, 'prepare', $warnings),
            'checks' => self::commands($shape, 'checks', $warnings),
        ];
    }

    /**
     * @param list<string> $warnings
     *
     * @return list<string>
     */
    private static function commands(stdClass $shape, string $key, array &$warnings): array
    {
        if (!property_exists($shape, $key)) {
            return [];
        }
        $values = $shape->{$key};
        if (!is_array($values)) {
            $warnings[] = '[WARN] init config: contract.validation.' . $key . ' must be a list of commands; ignored';

            return [];
        }
        $commands = [];
        foreach ($values as $value) {
            $command = is_string($value) ? trim($value) : '';
            if ($command === '' || preg_match('/[\x00-\x1F\x7F]/', $command) === 1) {
                $warnings[] = '[WARN] init config: contract.validation.' . $key . ' entries must be non-empty one-line commands; one ignored';

                continue;
            }
            $commands[] = $command;
        }

        return array_values(array_unique($commands));
    }

    /**
     * The `contract.validation.pre_review` commands declared in `.agent-loop/init.json` as committed at $commit, in
     * order; empty when the commit is unknown, the file is not committed there, or declares none. A file that is not a
     * JSON object (or whose contract or contract.validation is not one), or a declared value that is not a list of
     * non-empty one-line commands, throws: an explicit project default that
     * cannot be used is never silently dropped or replaced by the acceptance list.
     *
     * @return list<string>
     */
    public function committedPreReviewValidation(?string $commit): array
    {
        // `--base-commit` may name a ref such as HEAD; read the commit it resolves to, as the Contract will store it.
        $commit = $commit === null ? null : (GitWorkTree::resolveCommit($this->rootPath, $commit) ?? $commit);
        if ($commit === null) {
            return [];
        }
        $content = GitWorkTree::fileAt($this->rootPath, $commit, ProjectLayout::CONFIG_RELATIVE);
        if ($content === null || trim($content) === '') {
            return [];
        }
        $shape = json_decode($content);
        $contract = $shape instanceof stdClass ? ($shape->contract ?? null) : null;
        $validation = $contract instanceof stdClass ? ($contract->validation ?? null) : null;
        // An empty list (`[]`, as PHP encodes an empty array) declares nothing; any other non-object is unreadable.
        if (!$shape instanceof stdClass
            || (!in_array($contract, [null, []], true) && !$contract instanceof stdClass)
            || (!in_array($validation, [null, []], true) && !$validation instanceof stdClass)) {
            // A file that cannot be read cannot say whether it declares a default; never guess "none".
            throw new \RuntimeException(sprintf(
                '%s at %s is not a JSON object with object-valued contract and contract.validation, so its contract.validation.pre_review cannot be read; fix it, or pass --pre-review-validation or --no-pre-review-validation.',
                ProjectLayout::CONFIG_RELATIVE,
                $commit,
            ));
        }
        if (!$validation instanceof stdClass || !property_exists($validation, 'pre_review')) {
            return [];
        }
        $invalid = new \RuntimeException(sprintf(
            'contract.validation.pre_review in %s at %s must be a non-empty list of non-empty one-line commands; fix it, or pass --pre-review-validation or --no-pre-review-validation.',
            ProjectLayout::CONFIG_RELATIVE,
            $commit,
        ));
        $values = $validation->pre_review;
        if (!is_array($values) || $values === []) {
            throw $invalid;
        }
        $commands = [];
        foreach ($values as $value) {
            $command = is_string($value) ? trim($value) : '';
            if ($command === '' || preg_match('/[\x00-\x1F\x7F]/', $command) === 1) {
                throw $invalid;
            }
            $commands[] = $command;
        }

        return array_values(array_unique($commands));
    }

    /**
     * The `contract.validation.remote_acceptance` coverage declared in `.agent-loop/init.json` as committed at $commit
     * for the acceptance commands `$acceptance` (#1724), or null when the commit is unknown, the file is not committed
     * there, or it declares none: verify then runs the acceptance list locally. A file that is committed but cannot be
     * read (not a JSON object, or `contract` or `contract.validation` not an object) also yields null, so verify runs
     * locally, but it is not taken for an unconfigured project: a warning in `$warnings` names the problem. A valid
     * declaration whose `covers` keys differ from `$acceptance` also yields null and a warning: CI evidence for part of
     * the list proves nothing about the rest, so verify runs the complete list locally. No warning when each covered
     * command is in `$leftToExternalCi`: the Contract then needs none of them by design. A declared value that is not
     * valid in itself throws: the plan is refused rather than verified with a coverage nobody approved.
     *
     * @param list<string> $acceptance
     * @param list<string> $warnings
     * @param list<string> $leftToExternalCi the commands this Contract leaves to external CI
     *
     * @param-out list<string> $warnings
     *
     * @return RemoteAcceptance|null
     */
    public function committedRemoteAcceptance(?string $commit, array $acceptance, array &$warnings = [], array $leftToExternalCi = []): ?array
    {
        $commit = $commit === null ? null : (GitWorkTree::resolveCommit($this->rootPath, $commit) ?? $commit);
        $content = $commit === null ? null : GitWorkTree::fileAt($this->rootPath, $commit, ProjectLayout::CONFIG_RELATIVE);
        if ($content === null) {
            return null;
        }
        $committedInit = json_decode($content, true);
        $contract = is_array($committedInit) ? ($committedInit['contract'] ?? []) : null;
        $validation = is_array($contract) ? ($contract['validation'] ?? []) : null;
        if (!is_array($validation)) {
            $warnings[] = sprintf(
                'contract.validation.remote_acceptance cannot be read: %s at %s is not a JSON object with object-valued contract and contract.validation, so verify runs the acceptance list locally; fix it at the base commit to use remote acceptance.',
                ProjectLayout::CONFIG_RELATIVE,
                $commit,
            );

            return null;
        }
        if (!array_key_exists('remote_acceptance', $validation)) {
            return null;
        }
        try {
            $covered = array_map(strval(...), array_keys(ExecutionPlan::remoteAcceptance($validation['remote_acceptance'], null)['covers']));
            if (array_diff($covered, $acceptance) !== [] || array_diff($acceptance, $covered) !== []) {
                if (array_diff($covered, $leftToExternalCi) === []) {
                    return null;
                }
                $warnings[] = sprintf(
                    'contract.validation.remote_acceptance covers %s, not exactly the acceptance commands of this Contract (%s), so verify runs the complete acceptance list locally.',
                    implode(', ', $covered),
                    implode(', ', $acceptance),
                );

                return null;
            }

            return ExecutionPlan::remoteAcceptance($validation['remote_acceptance'], $acceptance);
        } catch (InvalidArgumentException $invalid) {
            throw new RuntimeException(sprintf(
                'REMOTE_ACCEPTANCE_CONFIG: contract.validation.remote_acceptance in %s at %s %s; fix it at the base commit or plan the Contract on a base without it. No execution plan was written.',
                ProjectLayout::CONFIG_RELATIVE,
                $commit,
                $invalid->getMessage(),
            ), 0, $invalid);
        }
    }

    /**
     * The checks `contract.validation.external_ci` leaves to the project's external CI (#1974), as committed at $commit:
     * each command with the CI configuration file that runs it. The file must be tracked there, so the result never
     * names a CI that does not exist; an entry that is not usable is dropped with a warning. A file whose JSON,
     * `contract` or `contract.validation` cannot be read declares nothing here; committedValidation() reports it.
     *
     * @return array{checks: list<array{command: string, ci_file: string}>, warnings: list<string>}
     */
    public function committedExternalChecks(?string $commit): array
    {
        $commit = $commit === null ? null : (GitWorkTree::resolveCommit($this->rootPath, $commit) ?? $commit);
        $content = $commit === null ? null : GitWorkTree::fileAt($this->rootPath, $commit, ProjectLayout::CONFIG_RELATIVE);
        $shape = $content === null ? null : json_decode($content);
        $contract = $shape instanceof stdClass ? $shape->contract ?? null : null;
        $validation = $contract instanceof stdClass ? $contract->validation ?? null : null;
        if ($commit === null || !$validation instanceof stdClass || !property_exists($validation, 'external_ci')) {
            return ['checks' => [], 'warnings' => []];
        }
        try {
            $declared = self::externalCi($validation);
        } catch (InvalidArgumentException $invalid) {
            return ['checks' => [], 'warnings' => ['[WARN] init config: ' . $invalid->getMessage() . '; no check counts as left to external CI']];
        }
        $checks = [];
        $warnings = [];
        foreach ($declared as $check) {
            if (GitWorkTree::fileAt($this->rootPath, $commit, $check['ci_file']) === null) {
                $warnings[] = '[WARN] init config: contract.validation.external_ci names ' . InitConfigLoader::untrustedValue($check['ci_file'])
                    . ' for ' . InitConfigLoader::untrustedValue($check['command']) . ', which is not a tracked file; that check does not count as left to external CI';

                continue;
            }
            $checks[] = $check;
        }

        return ['checks' => $checks, 'warnings' => $warnings];
    }

    /**
     * @return non-empty-list<array{command: string, ci_file: string}> the CI file is relative to the project root
     *
     * @throws InvalidArgumentException when `external_ci` is not an object that maps commands to files
     */
    private static function externalCi(stdClass $validation): array
    {
        $checks = [];
        foreach ($validation->external_ci instanceof stdClass ? get_object_vars($validation->external_ci) : [] as $name => $file) {
            $command = trim(sprintf('%s', $name));
            $file = is_string($file) ? trim($file) : '';
            if (
                $command === '' || $file === '' || preg_match('/[\x00-\x1F\x7F]/', $command . $file) === 1
                || str_starts_with($file, '/') || in_array('..', explode('/', $file), true)
            ) {
                $checks = [];

                break;
            }
            $checks[] = ['command' => $command, 'ci_file' => $file];
        }

        return $checks !== [] ? $checks : throw new InvalidArgumentException('contract.validation.external_ci must be an object that maps each check to the CI file in this project that runs it, such as {"composer ci": ".github/workflows/ci.yml"}');
    }

    /** The keys contract.validation accepts; any other key is diagnosed. */
    public const array VALIDATION_KEYS = ['prepare', 'checks', 'pre_review', 'remote_acceptance', 'external_ci'];

    public const string WORKSPACE_SHARED = 'shared';
    public const string WORKSPACE_ISOLATED = 'isolated';

    /**
     * Validate only explicitly proposed keys. The plan checks coverage against actual acceptance at the base.
     *
     * @return array<string, mixed>
     */
    public static function validationPatch(string $json): array
    {
        $shape = json_decode($json);
        if (!$shape instanceof stdClass) {
            throw new \InvalidArgumentException('contract.validation expects a JSON object.');
        }
        $patch = [];
        foreach (get_object_vars($shape) as $key => $value) {
            if (!in_array($key, self::VALIDATION_KEYS, true)) {
                throw new \InvalidArgumentException('Unknown contract.validation key. Use ' . implode(', ', self::VALIDATION_KEYS) . '.');
            }
            if ($key === 'remote_acceptance') {
                $patch[$key] = ExecutionPlan::remoteAcceptance(json_decode(json_encode($value, JSON_THROW_ON_ERROR), true), null);

                continue;
            }
            if ($key === 'external_ci') {
                $patch[$key] = array_column(self::externalCi($shape), 'ci_file', 'command');

                continue;
            }
            $warnings = [];
            $commands = self::commands($shape, $key, $warnings);
            if ($warnings !== [] || ($key === 'pre_review' && $commands === [])) {
                throw new \InvalidArgumentException($warnings[0] ?? 'contract.validation.pre_review requires at least one command.');
            }
            $patch[$key] = $commands;
        }

        return $patch;
    }

    /**
     * The `contract.workspace` policy declared in `.agent-loop/init.json` as committed at $commit (#1724): `isolated`
     * gives each Run its own registered worktree, created by `enter` at the Contract base; `shared` (and an absent key,
     * an unknown commit or an uncommitted file) keeps the Run in the owner checkout as before. A value that cannot be
     * read also keeps the Run shared, never guessing isolation nobody approved, and says why in `$warnings`.
     *
     * @param list<string> $warnings
     *
     * @param-out list<string> $warnings
     *
     * @return self::WORKSPACE_SHARED|self::WORKSPACE_ISOLATED
     */
    public function committedWorkspace(?string $commit, array &$warnings = []): string
    {
        $commit = $commit === null ? null : (GitWorkTree::resolveCommit($this->rootPath, $commit) ?? $commit);
        $content = $commit === null ? null : GitWorkTree::fileAt($this->rootPath, $commit, ProjectLayout::CONFIG_RELATIVE);
        if ($content === null) {
            return self::WORKSPACE_SHARED;
        }
        $committedInit = json_decode($content, true);
        $contract = is_array($committedInit) ? ($committedInit['contract'] ?? []) : [];
        // A file that is not JSON at all is reported by the readers of the whole file; it declares no isolation.
        $value = is_array($contract) ? ($contract['workspace'] ?? self::WORKSPACE_SHARED) : null;
        if ($value === self::WORKSPACE_SHARED || $value === self::WORKSPACE_ISOLATED) {
            return $value;
        }
        $warnings[] = sprintf(
            '%s in %s at %s must be "shared" or "isolated", so the Run stays in the owner checkout; fix it at the base commit to isolate the Run.',
            is_array($contract) ? 'contract.workspace' : 'contract (an object holding workspace)',
            ProjectLayout::CONFIG_RELATIVE,
            $commit,
        );

        return self::WORKSPACE_SHARED;
    }

    public const string APPROVAL_HUMAN = 'human';
    public const string APPROVAL_DELEGATED = 'delegated';

    /**
     * The `contract.approval` policy declared in `.agent-loop/init.json` as committed at $commit. Only the exact string
     * `delegated` delegates. An unknown commit, an uncommitted file or an absent key is `human` without a warning; a file
     * that is not a JSON object, or any other value, is `human` with one: a broken setting never delegates.
     *
     * @return array{mode: self::APPROVAL_HUMAN|self::APPROVAL_DELEGATED, warnings: list<string>}
     */
    public function committedApproval(?string $commit): array
    {
        $human = ['mode' => self::APPROVAL_HUMAN, 'warnings' => []];
        $content = $commit === null ? null : GitWorkTree::fileAt($this->rootPath, $commit, ProjectLayout::CONFIG_RELATIVE);
        if ($content === null) {
            return $human;
        }
        $shape = json_decode($content);
        if (!$shape instanceof stdClass) {
            return ['mode' => self::APPROVAL_HUMAN, 'warnings' => ['[WARN] init config: invalid JSON; contract.approval cannot be read, so a named human approves the Contract']];
        }
        $contract = $shape->contract ?? null;
        if (!$contract instanceof stdClass || !property_exists($contract, 'approval') || $contract->approval === self::APPROVAL_HUMAN) {
            return $human;
        }
        if ($contract->approval === self::APPROVAL_DELEGATED) {
            return ['mode' => self::APPROVAL_DELEGATED, 'warnings' => []];
        }

        return ['mode' => self::APPROVAL_HUMAN, 'warnings' => ['[WARN] init config: contract.approval must be "human" or "delegated"; a named human approves the Contract until it is fixed']];
    }

    public const string INTERVIEW_OFF = 'off';
    public const string INTERVIEW_REQUIRED = 'required';

    /** @var list<string> */
    public const array DEFAULT_INTERVIEW_CONTEXT = ['MEMORY.md', 'AGENTS.md', 'docs/adr', 'docs/decisions'];

    /**
     * The `contract.interview` policy and `contract.interview_context` paths declared in `.agent-loop/init.json` as
     * committed at $commit. `off` when the commit is unknown or the file is not committed there. A value the reader
     * cannot use fails closed: an unreadable file or an unknown `interview` value reads as `required`, with a warning,
     * because guessing `off` would let a broken setting drop a gate the project asked for.
     *
     * @return array{mode: self::INTERVIEW_OFF|self::INTERVIEW_REQUIRED, context: list<string>, warnings: list<string>}
     */
    public function committedInterview(?string $commit): array
    {
        $off = ['mode' => self::INTERVIEW_OFF, 'context' => self::DEFAULT_INTERVIEW_CONTEXT, 'warnings' => []];
        if ($commit === null) {
            return $off;
        }
        $content = GitWorkTree::fileAt($this->rootPath, $commit, ProjectLayout::CONFIG_RELATIVE);
        if ($content === null) {
            return $off;
        }
        // An empty committed file is unreadable policy, not an absent one: it fails closed like invalid JSON.
        $shape = json_decode($content);
        if (!$shape instanceof stdClass) {
            return ['mode' => self::INTERVIEW_REQUIRED, 'context' => self::DEFAULT_INTERVIEW_CONTEXT, 'warnings' => [
                '[WARN] init config: invalid JSON; contract.interview cannot be read, so the interview round is required',
            ]];
        }
        $contract = $shape->contract ?? null;
        if (!$contract instanceof stdClass) {
            return $off;
        }
        $warnings = [];
        $mode = self::INTERVIEW_OFF;
        if (property_exists($contract, 'interview')) {
            $value = $contract->interview;
            if ($value === self::INTERVIEW_OFF || $value === self::INTERVIEW_REQUIRED) {
                $mode = $value;
            } else {
                $mode = self::INTERVIEW_REQUIRED;
                $warnings[] = '[WARN] init config: contract.interview must be "off" or "required"; the interview round is required until it is fixed';
            }
        }
        $context = self::DEFAULT_INTERVIEW_CONTEXT;
        if (property_exists($contract, 'interview_context')) {
            $paths = self::interviewContext($contract, $warnings);
            $context = $paths ?? $context;
        }

        return ['mode' => $mode, 'context' => $context, 'warnings' => array_map(InitConfigLoader::oneLine(...), $warnings)];
    }

    /**
     * @param list<string> $warnings
     *
     * @return list<string>|null null when the value is unusable and the default applies
     */
    public static function interviewContext(stdClass $contract, array &$warnings): ?array
    {
        $values = $contract->interview_context ?? null;
        if (!is_array($values)) {
            $warnings[] = '[WARN] init config: contract.interview_context must be a list of project-relative paths; the default applies';

            return null;
        }
        $paths = [];
        foreach ($values as $value) {
            $raw = is_string($value) ? trim(str_replace('\\', '/', $value), ' ') : '';
            // Checked before the boundary slashes are trimmed, so /docs/rules.md is refused, not read as docs/rules.md.
            $path = trim($raw, '/');
            if (
                $path === ''
                || preg_match('/[\x00-\x1F\x7F]/', $raw) === 1
                || str_starts_with($raw, '/')
                || preg_match('#\A[A-Za-z]:#', $raw) === 1
                || preg_match('#(^|/)\.\.(/|$)#', $path) === 1
            ) {
                $warnings[] = '[WARN] init config: contract.interview_context entries must be relative paths inside the project, without a leading / or ..; one ignored';

                continue;
            }
            $paths[] = $path;
        }

        return array_values(array_unique($paths));
    }

    /**
     * The focused-test globs declared in `.agent-loop/init.json` as committed at $commit.
     *
     * Empty when the commit is unknown, the file is not committed there, or it
     * declares none. The warnings are those about the `contract` section of that
     * committed file (or its being unreadable), one line each; warnings about other
     * sections never decide which files may join a Contract, so they are left out.
     *
     * @return array{patterns: list<FocusedTestPathPattern>, warnings: list<string>}
     */
    public function committedFocusedTestPatterns(?string $commit): array
    {
        if ($commit === null) {
            return ['patterns' => [], 'warnings' => []];
        }
        $content = GitWorkTree::fileAt($this->rootPath, $commit, ProjectLayout::CONFIG_RELATIVE);
        if ($content === null || $content === '') {
            return ['patterns' => [], 'warnings' => []];
        }

        $shape = json_decode($content);
        if (!$shape instanceof stdClass) {
            return ['patterns' => [], 'warnings' => ['[WARN] init config: invalid JSON; no contract.focused_test_paths apply']];
        }
        if (!property_exists($shape, 'contract')) {
            return ['patterns' => [], 'warnings' => []];
        }
        $warnings = [];
        $patterns = $this->patterns($shape->contract, $warnings);

        return [
            'patterns' => $patterns,
            'warnings' => array_map(InitConfigLoader::oneLine(...), $warnings),
        ];
    }

    /**
     * @param list<string> $warnings
     *
     * @return list<FocusedTestPathPattern>
     */
    private function patterns(mixed $shape, array &$warnings): array
    {
        if (!$shape instanceof stdClass) {
            $warnings[] = '[WARN] init config: contract must be an object';

            return [];
        }
        if (!property_exists($shape, 'focused_test_paths')) {
            return [];
        }

        // A JSON array decodes to a PHP list even in object mode; a JSON object stays a
        // stdClass, which listFromConfig() refuses as not a list.
        return FocusedTestPathPattern::listFromConfig($shape->focused_test_paths, $warnings);
    }
}
