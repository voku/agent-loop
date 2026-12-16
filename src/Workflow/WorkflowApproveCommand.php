<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use voku\AgentLoop\AgentGuidance\HostSessionBinding;
use voku\AgentLoop\Cli\OptionTokens;
use voku\AgentLoop\Execution\ExecutionProfileSelectionStore;
use voku\AgentLoop\Init\RepositoryActivation;
use voku\AgentLoop\Run\GovernedRunStore;

final readonly class WorkflowApproveCommand
{
    private const string DELEGATED_REFUSAL = 'DELEGATED_APPROVAL_REFUSED';

    public function __construct(private string $rootPath)
    {
    }

    /** @param list<string> $args */
    public function run(array $args): int
    {
        $isJson = OptionTokens::wantsJson($args);

        try {
            $taskId = new WorkflowTaskId($args[0] ?? '');
            $options = $this->parse(array_slice($args, 1));
            $contracts = new TaskContractStore($this->rootPath);
            $contract = $contracts->load($taskId->value);

            if ($options['revision'] !== $contract->revision) {
                throw new RuntimeException(sprintf(
                    'Contract revision changed since it was reviewed (reviewed %d, current %d); re-read it and approve again.',
                    $options['revision'],
                    $contract->revision,
                ));
            }

            $status = 'approved';
            // Each message is an English template with its values: JSON keeps the English sentence in every
            // language, and the text output reads it in the resolved language.
            /** @var list<array{string, list<string|int>}> $notes */
            $notes = [];
            $profileChoice = null;
            $wasAlreadyApproved = $contract->status === TaskContract::APPROVED;
            $interaction = null;
            try {
                $service = new WorkflowHumanDecisionService($this->rootPath);
                if ($options['continueSession'] === null) {
                    $contract = $service->approveContract($taskId->value, $options['by'], $options['revision'], $options['head'], $options['recordedBy'], $options['explanation'], $options['delegated'], $options['contractSha256']);
                } else {
                    ['contract' => $contract, 'interaction' => $interaction] = $service->approveContractAndContinue($taskId->value, $options['by'], $options['revision'], $options['continueSession'], $options['head'], $options['recordedBy'], $options['explanation'], $options['delegated'], $options['contractSha256']);
                }
            } catch (RuntimeException $refused) {
                if (!str_starts_with($refused->getMessage(), self::DELEGATED_REFUSAL)) {
                    throw $refused;
                }

                return $this->renderDelegatedRefusal($taskId->value, $options['revision'], $contract->contentSha256(), $options['format'], $refused->getMessage());
            }
            if (!$wasAlreadyApproved) {
                // Approval records authority and nothing else. Map discovery is
                // deterministic preparation, so `enter` reconciles it rather
                // than the host being told to run agent-map first.
                (new WorkflowHookRunner($this->rootPath))->run('approve', $taskId->value);
                $message = $contract->isDelegatedApproval()
                    ? ['Contract revision %d approved for %s by %s under the delegated approval policy (an agent approval, not a human approval)', [$contract->revision, $taskId->value, $contract->approvedBy ?? 'unknown']]
                    : ['Contract revision %d approved for %s', [$contract->revision, $taskId->value]];
            } elseif ($contract->hasCarriedApproval()) {
                // A carried approval repeats an earlier decision. Approving again records nothing,
                // so say that instead of calling this revision approved.
                $status = 'approval_carried';
                $notes[] = [
                    $contract->isDelegatedApproval()
                        ? 'Contract revision %d carries the approval of revision %d (approved by %s at %s under the delegated policy); no approval was recorded.'
                        : 'Contract revision %d carries the approval of revision %d (approved by %s at %s); no approval was recorded.',
                    [
                        $contract->revision,
                        $contract->approvalCarriedFromRevision ?? 0,
                        $contract->approvedBy ?? 'unknown',
                        $contract->approvedAt ?? 'unknown',
                    ],
                ];
                $message = ['current Contract revision carries an earlier approval; no approval was recorded', []];
            } else {
                $status = 'already_approved';
                $message = ['current Contract revision is already approved', []];
                // Re-approval never relabels a record: say which approval exists.
                if ($contract->isDelegatedApproval() && !$options['delegated']) {
                    $notes[] = ['Contract revision %d was approved by %s under the delegated policy; no human approval was recorded. Supersede the revision to record one.', [$contract->revision, $contract->approvedBy ?? 'unknown']];
                } elseif (!$contract->isDelegatedApproval() && $options['delegated']) {
                    $notes[] = ['Contract revision %d is already approved by %s; nothing was recorded.', [$contract->revision, $contract->approvedBy ?? 'unknown']];
                }
            }

            if ($interaction !== null) {
                $notes[] = ['Host session %s continues autonomously; this preference grants no authority.', [$interaction['host_session']]];
            }

            $profileChoiceError = null;
            try {
                $profileChoice = $this->profileChoice($contract, $taskId->value);
            } catch (Throwable $exception) {
                // Approval is already durable. Report the unavailable optional
                // projection without changing the approval result or guessing a profile.
                $profileChoiceError = $exception->getMessage();
            }
            if (!$wasAlreadyApproved && $profileChoice !== null) {
                $notes[] = ['Execution profile is %s and is fixed by the first enter. To choose another, run first: %s', [$profileChoice['current'], $profileChoice['command']]];
            }
            if (!$wasAlreadyApproved && $profileChoiceError !== null) {
                $notes[] = ['Execution profile selection could not be read: %s', [$profileChoiceError]];
            }

            $cli = (new RepositoryActivation($this->rootPath))->cliPath();
            if ($options['format'] === 'json') {
                $nextAction = $cli . ' enter ' . $taskId->value . ' --format=json';
                $payload = [
                    'schema_version' => '1.0',
                    'command' => 'workflow approve',
                    'task_id' => $taskId->value,
                    'status' => $status,
                    'revision' => $contract->revision,
                    ...($contract->isDelegatedApproval() ? ['approval_policy' => TaskContract::APPROVAL_POLICY_DELEGATED] : []),
                    ...(($binding = $contract->approvalContentBinding()) === null ? [] : ['content_binding' => $binding]),
                    'next_action' => $nextAction,
                    'next_action_kind' => 'command',
                ];
                if ($notes !== []) {
                    $payload['notes'] = array_map(static fn (array $note): string => vsprintf(...$note), $notes);
                }
                if ($interaction !== null) {
                    $payload['interaction'] = $interaction;
                }
                if ($profileChoice !== null) {
                    $payload['execution_profile_choice'] = $profileChoice;
                }
                if ($profileChoiceError !== null) {
                    $payload['execution_profile_choice_error'] = $profileChoiceError;
                }
                echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";

                return 0;
            }

            $catalog = WorkflowPresentationLanguage::resolve($this->rootPath)->catalog();
            echo '[OK] workflow approve: ' . vsprintf($catalog->text($message[0]), $message[1]) . "\n";
            foreach ($notes as [$template, $values]) {
                echo '[NOTE] ' . vsprintf($catalog->text($template), $values) . "\n";
            }
            echo "[NEXT] {$cli} enter {$taskId->value}\n";

            return 0;
        } catch (Throwable $exception) {
            if ($isJson) {
                $candidate = $args[0] ?? null;
                $taskIdVal = is_string($candidate) && !str_starts_with($candidate, '-') ? $candidate : null;
                echo json_encode([
                    'schema_version' => '1.0',
                    'command' => 'workflow approve',
                    'task_id' => $taskIdVal,
                    'status' => 'error',
                    'error' => $exception->getMessage(),
                    'next_action_kind' => 'host_work',
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";

                return 1;
            }

            if ($exception instanceof RuntimeException) {
                fwrite(
                    STDERR,
                    '[FAIL] workflow approve: ' . $exception->getMessage()
                    . "\n[ACTION REQUIRED] Repair the reported approval prerequisite and rerun workflow approve.\n",
                );

                return 1;
            }

            fwrite(STDERR, '[FAIL] workflow approve: ' . $exception->getMessage() . "\n");

            return 1;
        }
    }

    /**
     * A refused `--delegated` approval wrote nothing; the approval is a human decision again, so say so in the
     * same shape the lifecycle uses for one.
     */
    private function renderDelegatedRefusal(string $taskId, int $revision, string $contractSha256, string $format, string $message): int
    {
        $humanCommand = ContractApprovalCommand::render($taskId, (string) $revision, $contractSha256);
        if ($format === 'json') {
            echo json_encode([
                'schema_version' => '1.0',
                'command' => 'workflow approve',
                'task_id' => $taskId,
                'status' => 'error',
                'error' => $message,
                'delegated_approval_reason' => preg_match('/\A' . self::DELEGATED_REFUSAL . ' \(([a-z_]+)\)/', $message, $match) === 1 ? $match[1] : null,
                'next_action' => $humanCommand,
                'next_action_kind' => 'decision_required',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";

            return 1;
        }
        fwrite(STDERR, '[FAIL] workflow approve: ' . $message . "\n[NEXT] decision required: " . $humanCommand . "\n");

        return 1;
    }

    /**
     * Informational only: the profile stays selectable until the first `enter`
     * prepares the governed Run. It never changes the canonical next action.
     *
     * @return array{current: string, command: string}|null
     */
    private function profileChoice(TaskContract $contract, string $taskId): ?array
    {
        if ((new GovernedRunStore($this->rootPath))->findForContract($contract) !== null) {
            return null;
        }
        $profile = (new ExecutionProfileSelectionStore($this->rootPath))->resolve($contract)->value;

        return [
            'current' => $profile,
            'command' => (new RepositoryActivation($this->rootPath))->cliPath()
                . " workflow execution-profile {$taskId} --profile <manual|surgical|standard|hardened> --by <actor>",
        ];
    }

    /**
     * @param list<string> $tokens
     * @return array{by: string, format: string, revision: int, head: ?string, recordedBy: ?string, explanation: ?string, delegated: bool, continueSession: ?string, contractSha256: ?string}
     */
    private function parse(array $tokens): array
    {
        $delegated = false;
        $continueSession = null;
        $by = null;
        $revision = null;
        $head = null;
        $recordedBy = null;
        $explanation = null;
        $contractSha256 = null;
        $format = 'text';
        for ($index = 0, $count = count($tokens); $index < $count; ++$index) {
            $token = $tokens[$index];
            if ($token === '--json') {
                $format = 'json';
                continue;
            }
            if ($token === '--delegated') {
                $delegated = true;
                continue;
            }
            if ($token === '--continue-autonomously') {
                if ($continueSession !== null || !isset($tokens[$index + 1]) || !HostSessionBinding::isValidSessionId($tokens[$index + 1])) {
                    throw new InvalidArgumentException('--continue-autonomously requires one host session identity matching [A-Za-z0-9._-]+.');
                }
                $continueSession = $tokens[++$index];
                continue;
            }
            if ($token === '--format=json' || $token === '--format=text') {
                $format = substr($token, 9);
                continue;
            }
            if ($token === '--format') {
                if (!isset($tokens[$index + 1]) || str_starts_with($tokens[$index + 1], '--')) {
                    throw new InvalidArgumentException('--format requires a value.');
                }
                $formatVal = trim($tokens[++$index]);
                if (!in_array($formatVal, ['text', 'json'], true)) {
                    throw new InvalidArgumentException('--format must be "text" or "json".');
                }
                $format = $formatVal;
                continue;
            }
            if ($token === '--revision') {
                if (!isset($tokens[$index + 1]) || preg_match('/^[1-9][0-9]*$/', $tokens[$index + 1]) !== 1) {
                    throw new InvalidArgumentException('--revision requires a positive integer.');
                }
                $revision = (int) $tokens[++$index];
                continue;
            }
            if ($token === '--head') {
                if (!isset($tokens[$index + 1]) || preg_match('/^[a-f0-9]{40,64}$/D', $tokens[$index + 1]) !== 1) {
                    throw new InvalidArgumentException('--head requires an exact reviewed commit.');
                }
                $head = $tokens[++$index];
                continue;
            }
            if ($token === '--contract-sha256') {
                $contractSha256 = ContractApprovalCommand::contractSha256($tokens[$index + 1] ?? null)
                    ?? throw new InvalidArgumentException('--contract-sha256 requires sha256:<64 lowercase hex>, as the approval command printed it.');
                ++$index;
                continue;
            }
            if ($token === '--explanation' && isset($tokens[$index + 1]) && !str_starts_with($tokens[$index + 1], '--')) {
                $explanation = $tokens[++$index];
                continue;
            }
            if ($token !== '--by' && $token !== '--recorded-by') {
                throw new InvalidArgumentException('Unknown option: ' . $token);
            }
            if (!isset($tokens[$index + 1]) || str_starts_with($tokens[$index + 1], '--')) {
                throw new InvalidArgumentException($token . ' requires a value.');
            }
            $value = trim($tokens[++$index]);
            if ($value === '') {
                throw new InvalidArgumentException($token . ' requires a non-empty value.');
            }
            if ($token === '--recorded-by') {
                $recordedBy = $value;
                continue;
            }
            $by = $value;
        }
        if ($by === null) {
            throw new InvalidArgumentException('--by is required.');
        }
        if ($revision === null) {
            throw new InvalidArgumentException('--revision is required; re-read the current Contract revision before approving.');
        }

        return ['by' => $by, 'format' => $format, 'revision' => $revision, 'head' => $head, 'recordedBy' => $recordedBy, 'explanation' => $explanation, 'delegated' => $delegated, 'continueSession' => $continueSession, 'contractSha256' => $contractSha256];
    }
}
