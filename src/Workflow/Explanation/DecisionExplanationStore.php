<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow\Explanation;

use RuntimeException;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Workflow\WorkflowTaskId;

/**
 * Keeps the current decision explanation and content-addressed snapshots, so an embedding host can show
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
        $document = DecisionExplanation::fromJson($json);
        self::assertForTask($document, $taskId);

        $path = (new ProjectLayout($this->rootPath))->decisionExplanationPath($taskId);
        $directory = dirname($path);
        if (!$this->prepare($directory, 0o775)) {
            throw new RuntimeException('Unable to create the explanation directory: ' . $directory);
        }
        try {
            $previous = $this->find($taskId);
            if ($previous !== null && $previous->digest() !== $document->digest()) {
                $this->archive($taskId, $previous);
            }
        } catch (\Throwable) {
            // A broken current.json must still be replaceable.
        }
        $temporary = $path . '.tmp.' . bin2hex(random_bytes(6));
        if (file_put_contents($temporary, $json) === false || !rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException('Unable to save the explanation: ' . $path);
        }

        $this->archive($taskId, $document);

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
        return $this->read($taskId, (new ProjectLayout($this->rootPath))->decisionExplanationPath($taskId));
    }

    /**
     * The saved explanation when it was written for exactly this decision, else null. A missing, damaged or older
     * document explains nothing here, and it never stops the decision.
     *
     * @param array<string, mixed> $decision a projected human_decision
     */
    public function findCurrent(string $taskId, array $decision): ?DecisionExplanation
    {
        try {
            $saved = $this->find($taskId);
            $current = $saved !== null && DecisionBinding::resolve($saved->decision, $decision)->isCurrent() ? $saved : null;
        } catch (\Throwable) {
            $current = null;
        }

        return $current;
    }

    /** Repeated host reads reuse identical bytes. Refuse an altered page instead of handing out its link. */
    public function writePage(string $taskId, string $html): string
    {
        $path = (new ProjectLayout($this->rootPath))->explanationPagePath($taskId, $html);
        $directory = dirname($path);
        if (!$this->prepare($directory, 0o700)) {
            throw new RuntimeException('Unable to create the explanation directory: ' . $directory);
        }
        if (!is_file($path)) {
            $temp = $path . '.' . bin2hex(random_bytes(8));
            try {
                if (@file_put_contents($temp, $html) !== strlen($html)) {
                    throw new RuntimeException('Unable to write the explanation: ' . $path);
                }
                if (!@link($temp, $path) && !file_exists($path)) {
                    // Filesystems without hard links can still publish an offline page.
                    @rename($temp, $path);
                }
            } finally {
                @unlink($temp);
            }
        }
        if (@hash_file('sha256', $path) !== hash('sha256', $html)) {
            throw new RuntimeException('Unable to verify the explanation: ' . $path);
        }

        return $path;
    }

    /** Publish only complete snapshots. Optional provenance must never block a decision. */
    public function archive(string $taskId, DecisionExplanation $document): ExplanationReference
    {
        try {
            return ExplanationReference::archived($this->publish($taskId, $document));
        } catch (\Throwable) {
            return ExplanationReference::unavailable();
        }
    }

    /** What archive() stored earlier for this document. It only reads. */
    public function archived(string $taskId, DecisionExplanation $document): ExplanationReference
    {
        try {
            $digest = $document->digest();

            return $this->version($taskId, $digest) === null ? ExplanationReference::unverified() : ExplanationReference::archived($digest);
        } catch (\Throwable) {
            return ExplanationReference::unavailable();
        }
    }

    private function publish(string $taskId, DecisionExplanation $document): ?string
    {
        self::assertForTask($document, $taskId);
        $digest = $document->digest();
        $path = (new ProjectLayout($this->rootPath))->explanationArchivePath($taskId, $digest);
        if (!is_file($path)) {
            $directory = dirname($path);
            if (!$this->prepare($directory, 0o700)) {
                return null;
            }
            $temp = $path . '.' . bin2hex(random_bytes(8));
            $json = json_encode($document->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            try {
                if (@file_put_contents($temp, $json) !== strlen($json)) {
                    return null;
                }
                @link($temp, $path);
            } finally {
                @unlink($temp);
            }
        }

        return $this->version($taskId, $digest)?->digest();
    }

    /**
     * Creates the directory, and keeps all explanations out of Git: they are local, and one page holds 1.7 MB. An
     * ignore file that somebody wrote or emptied stays as it is, and a missing one never stops the explanation.
     */
    private function prepare(string $directory, int $mode): bool
    {
        if (!is_dir($directory) && !@mkdir($directory, $mode, true) && !is_dir($directory)) {
            return false;
        }
        $ignore = (new ProjectLayout($this->rootPath))->explanationIgnorePath();
        if (!file_exists($ignore) && !is_link($ignore)) {
            @file_put_contents($ignore, "*\n");
        }

        return true;
    }

    public function version(string $taskId, string $digest): ?DecisionExplanation
    {
        $path = (new ProjectLayout($this->rootPath))->explanationArchivePath($taskId, $digest);
        $document = $this->read($taskId, $path);

        return $document?->digest() === $digest ? $document : null;
    }

    private function read(string $taskId, string $path): ?DecisionExplanation
    {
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
