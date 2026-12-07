<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow\Explanation;

use RuntimeException;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Workflow\WorkflowTaskId;

/**
 * Keeps one saved decision explanation per task, so an embedding host can show
 * it next to the pending decision. Saving records nothing else: no approval,
 * no gate and no lifecycle change. Only a valid document for the task is
 * stored, byte for byte as the agent wrote it.
 */
final readonly class DecisionExplanationStore
{
    public function __construct(private string $rootPath)
    {
    }

    /**
     * Validates the document and stores it as the task's current explanation, replacing an earlier one.
     *
     * @throws DecisionExplanationInvalid when the document is invalid; nothing is stored
     * @throws RuntimeException when the document names another task or cannot be written
     *
     * @return string the path it was stored at
     */
    public function save(string $taskId, string $json): string
    {
        $taskId = (new WorkflowTaskId($taskId))->value;
        self::assertForTask(DecisionExplanation::fromJson($json), $taskId);

        $path = (new ProjectLayout($this->rootPath))->decisionExplanationPath($taskId);
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create the explanation directory: ' . $directory);
        }
        $temporary = $path . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($temporary, $json) === false || !rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('Unable to save the explanation: ' . $path);
        }

        return $path;
    }

    /**
     * The task's saved explanation, or null when none is saved.
     *
     * @throws RuntimeException when a saved explanation cannot be read, is invalid or names another task,
     *         or the task id or state path is unsafe
     */
    public function find(string $taskId): ?DecisionExplanation
    {
        $taskId = (new WorkflowTaskId($taskId))->value;
        $path = (new ProjectLayout($this->rootPath))->decisionExplanationPath($taskId);
        if (!is_file($path)) {
            return null;
        }
        $size = filesize($path);
        if ($size !== false && $size > DecisionExplanation::MAX_BYTES) {
            throw new RuntimeException('The saved explanation for ' . $taskId . ' is larger than ' . DecisionExplanation::MAX_BYTES . ' bytes.');
        }
        $json = file_get_contents($path, false, null, 0, DecisionExplanation::MAX_BYTES + 1);
        if (!is_string($json)) {
            throw new RuntimeException('Unable to read the saved explanation for ' . $taskId . '.');
        }
        try {
            $explanation = DecisionExplanation::fromJson($json);
        } catch (DecisionExplanationInvalid $invalid) {
            throw new RuntimeException('The saved explanation for ' . $taskId . ' is invalid: ' . implode('; ', $invalid->errors), 0, $invalid);
        }
        self::assertForTask($explanation, $taskId);

        return $explanation;
    }

    /** @throws RuntimeException when the explanation is bound to another task */
    public static function assertForTask(DecisionExplanation $explanation, string $taskId): void
    {
        if ($explanation->decision !== null && $explanation->decision['task_id'] !== $taskId) {
            throw new RuntimeException('The explanation is for task ' . $explanation->decision['task_id'] . ', not ' . $taskId . '.');
        }
    }
}
