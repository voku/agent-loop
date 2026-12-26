<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use InvalidArgumentException;
use Throwable;
use voku\AgentKanban\ExternalIssue\ExternalIssueProvider;
use voku\AgentLoop\Cli\OptionTokens;
use voku\AgentLoop\Run\RunManifest;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunPolicyEvaluation;
use voku\AgentLoop\Run\RunPolicyEvaluator;

/**
 * Bridges existing durable Finding ids into the host-facing finish command.
 *
 * The ordinary finish command still owns deterministic validation, review
 * acknowledgement and close. This adapter only fills the one missing bridge:
 * reusing Findings that already exist in agent-learning.
 *
 * With a host's external issue provider (#1478) its finish steps share one answer, so the command asks the
 * provider at most once, and no Learning is recorded while a task-validity condition holds.
 */
final readonly class HostFinishFindingIdAdapter
{
    public function __construct(
        private string $rootPath,
        private ?ExternalIssueProvider $externalIssueProvider = null,
        private string $externalIssueQuery = '',
    ) {
    }

    /** @param list<string> $args */
    public function supports(array $args): bool
    {
        return $this->hasOption(array_slice($args, 1), 'finding');
    }

    /** @param list<string> $args */
    public function run(array $args): int
    {
        $taskId = new WorkflowTaskId($args[0] ?? '');
        $tokens = array_slice($args, 1);
        $format = OptionTokens::value($tokens, 'format') ?? 'text';
        $explicitLearning = OptionTokens::value($tokens, 'learning');
        $by = OptionTokens::value($tokens, 'by');
        $reason = OptionTokens::value($tokens, 'learning-reason');
        $followUpRef = OptionTokens::value($tokens, 'follow-up-ref');
        $findingIds = OptionTokens::values($tokens, 'finding');
        $argumentsAccepted = false;

        try {
            // Finding ids already record findings_recorded; an explicit status is
            // optional and only has to agree.
            WorkflowLearningRecorder::resolveDecision($explicitLearning, true, $followUpRef);
            if ($findingIds === []) {
                throw new InvalidArgumentException('--finding requires at least one non-empty Finding id.');
            }
            if ($this->hasInlineFindingInput($tokens)) {
                throw new InvalidArgumentException(
                    '--finding cannot be combined with inline --finding-observation/--finding-hypothesis/--finding-conclusion/--finding-confidence/--finding-sensitivity input.',
                );
            }
            if ($by === null) {
                throw new InvalidArgumentException('A learning decision requires --by <actor>.');
            }
            if (str_starts_with(trim($by), 'standing:')) {
                throw new InvalidArgumentException('The standing: actor prefix is reserved and cannot authorize a Finding-ID finish.');
            }
            $provider = $this->externalIssueProvider === null ? null : AnswerOnceExternalIssueProvider::wrap($this->externalIssueProvider);
            $command = new HostFrontDoorCommand($this->rootPath, externalIssueProvider: $provider, externalIssueQuery: $this->externalIssueQuery);
            $prepared = $this->withoutLearningInput($args);
            // The preparing finish reports a refused option itself, except in the learning input it does not get.
            $refusedByPreparation = $command->finishOptionError(array_slice($prepared, 1)) !== null;
            if (!$refusedByPreparation && ($error = $command->finishOptionError($tokens)) !== null) {
                throw $error;
            }
            // Everything before this point is a usage or argument error, which exits 1 as at the front door.
            $argumentsAccepted = true;

            // The preparing finish runs without the learning input, but a Session repair must name the full rerun.
            $preparation = $this->runQuietly($command, $prepared, ['agent-loop', 'finish', ...$args]);
            if ($preparation['unreadableSessionFailure'] !== null) {
                // The preparing finish ended on an unreadable Session and printed nothing for it; report it
                // here, once, with the full rerun, whatever the following projection would make of it.
                throw $preparation['unreadableSessionFailure'];
            }
            $manifest = (new RunManifestProjector($this->rootPath))->project($taskId->value);
            if (
                // A retired Run is terminal (#1406: the preparing finish may just have settled a board archive).
                $manifest->state === 'retired'
                || TaskValidity::blocks($manifest->disagreements)
                || ContractApprovalPolicy::waitsForConfigDecision($manifest->references)
                || ($provider !== null && (new TaskValidity($this->rootPath, $provider, $this->externalIssueQuery))->remote($manifest) !== null)
            ) {
                // The preparing finish already stopped at the decision about the task or about the changed project
                // config; no Learning is recorded for it.
                echo $preparation['stdout'];

                return $preparation['exit'];
            }
            if (
                !in_array($manifest->references['review']['state'] ?? null, ['ok', 'warn'], true)
                || $refusedByPreparation
            ) {
                echo $preparation['stdout'];

                return $preparation['exit'];
            }

            // A rerun of the recorded decision writes nothing and a different one is refused; a pending one is
            // recorded by the human-decision owner, so its task-validity gate holds here too.
            $learningIsRecorded = $command->rerunsRecordedLearning($taskId->value, 'findings_recorded', $by, $reason, false, $followUpRef, $findingIds);
            if (!$command->acknowledgementIsRecorded($taskId->value, $tokens)) {
                // The preparing finish did not record the acknowledgement of this call; its answer says why.
                echo $preparation['stdout'];

                return $preparation['exit'];
            }
            if (!$learningIsRecorded) {
                (new WorkflowHumanDecisionService($this->rootPath))->recordLearning(
                    taskId: $taskId->value,
                    decision: 'findings_recorded',
                    decidedBy: $by,
                    reason: $reason,
                    followUpRef: $followUpRef,
                    findingIds: $findingIds,
                );
            }

            return $command->run('finish', [...$this->finalArgs($taskId->value, $format), ...(OptionTokens::hasFlag($tokens, 'details') ? ['--details'] : [])]);
        } catch (Throwable $exception) {
            // One guarded projection feeds both the exit code and the printed next action (#1530), so they cannot
            // disagree, and a manifest that cannot be projected refuses with exit 1 instead of escaping run().
            $manifest = null;
            $policy = null;
            try {
                $manifest = (new RunManifestProjector($this->rootPath))->project($taskId->value);
                $policy = (new RunPolicyEvaluator())->evaluateManifest($manifest);
            } catch (Throwable) {
                // The refusal below stands without a manifest, as the front door's does.
            }
            $exitCode = $argumentsAccepted ? HostFrontDoorCommand::failureExitCodeForPolicy($policy, $exception) : 1;

            return $this->refuse(
                $taskId->value,
                $format,
                $exception->getMessage(),
                $exitCode,
                $manifest,
                $policy,
                UnreadableSessionRecovery::fromThrowable($exception, ['agent-loop', 'finish', ...$args]),
            );
        }
    }

    /**
     * @param list<string> $args
     * @param list<string> $rerunCommand
     * @return array{exit: int, stdout: string, unreadableSessionFailure: Throwable|null}
     */
    private function runQuietly(HostFrontDoorCommand $command, array $args, array $rerunCommand): array
    {
        $unreadableSessionFailure = null;
        $level = ob_get_level();
        ob_start();
        try {
            // Its STDERR cannot be captured here, so take an unreadable-Session failure back instead of
            // letting it print: this adapter's refusal reports it once.
            $exit = $command->run('finish', $args, true, $rerunCommand, static function (Throwable $failure) use (&$unreadableSessionFailure): void {
                $unreadableSessionFailure = $failure;
            });
            $stdout = (string) ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }

        return ['exit' => $exit, 'stdout' => $stdout, 'unreadableSessionFailure' => $unreadableSessionFailure];
    }

    /**
     * @param list<string> $args
     * @return list<string>
     */
    private function withoutLearningInput(array $args): array
    {
        $result = [];
        $removed = ['learning', 'learning-reason', 'finding', 'follow-up-ref'];
        for ($index = 0, $count = count($args); $index < $count; ++$index) {
            $token = $args[$index];
            if (!str_starts_with($token, '--')) {
                $result[] = $token;
                continue;
            }

            $name = strtok(substr($token, 2), '=');
            if (!is_string($name) || !in_array($name, $removed, true)) {
                $result[] = $token;
                continue;
            }
            if (!str_contains($token, '=')) {
                ++$index;
            }
        }

        return $result;
    }

    /** @return list<string> */
    private function finalArgs(string $taskId, string $format): array
    {
        return $format === 'json' ? [$taskId, '--format', 'json'] : [$taskId];
    }

    /**
     * @param int $exitCode from HostFrontDoorCommand::failureExitCodeForPolicy(), or 1 for an argument error
     * @param RunManifest|null $manifest the refusal's one projection; null when it could not be projected
     */
    private function refuse(
        string $taskId,
        string $format,
        string $message,
        int $exitCode,
        ?RunManifest $manifest,
        ?RunPolicyEvaluation $policy,
        ?UnreadableSessionRecovery $recovery = null,
    ): int {
        if ($format !== 'json') {
            fwrite(STDERR, '[FAIL] finish: ' . $message . "\n");
            if ($recovery !== null) {
                fwrite(STDERR, implode("\n", $recovery->textLines()) . "\n");
            }

            return $exitCode;
        }

        if ($recovery !== null) {
            // An unreadable Session is no closeout failure the manifest can route: name its repair and the rerun.
            $payload = [
                'schema_version' => '1.0',
                'command' => 'finish',
                'task_id' => $taskId,
                // Marks a failed command, as HostFrontDoorCommand does, so no post-processing reads Sessions again.
                'status' => 'error',
                'complete' => false,
                'mutation_status' => 'refused',
                'error' => $recovery->error(),
                'blockers' => [$recovery->error()],
                'next_action' => $recovery->nextAction(),
                'next_action_kind' => $recovery->nextActionKind(),
                'next_action_invocation' => null,
                'unreadable_sessions' => $recovery->unreadableSessions(),
            ];
            if ($manifest !== null) {
                // The manifest may need the same unreadable Session; the recovery above stands without it.
                $payload['manifest'] = $manifest->toArray();
            }
            echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";

            return $exitCode;
        }

        $error = [
            'code' => 'finish.closeout_failed',
            'owner' => 'agent-loop',
            'message' => $message,
        ];
        $payload = [
            'schema_version' => '1.0',
            'command' => 'finish',
            'task_id' => $taskId,
            'complete' => false,
            'mutation_status' => 'refused',
            'error' => $error,
            'blockers' => [$error],
            // Without a projection there is no routed next action: the failure itself is the host's work, as at
            // the front door.
            'next_action' => $policy->nextAction ?? $message,
            'next_action_kind' => $policy->nextActionKind ?? RunPolicyEvaluation::KIND_HOST_WORK,
        ];
        if ($manifest !== null) {
            $payload['manifest'] = $manifest->toArray();
        }
        echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";

        return $exitCode;
    }

    /** @param list<string> $tokens */
    private function hasInlineFindingInput(array $tokens): bool
    {
        $names = [
            'finding-observation',
            'finding-hypothesis',
            'finding-conclusion',
            'finding-confidence',
            'finding-sensitivity',
        ];
        foreach ($names as $name) {
            if ($this->hasOption($tokens, $name)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<string> $tokens */
    private function hasOption(array $tokens, string $name): bool
    {
        $exact = '--' . $name;
        $prefix = $exact . '=';
        foreach ($tokens as $token) {
            if ($token === $exact || str_starts_with($token, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
