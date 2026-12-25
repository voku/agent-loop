<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use voku\AgentLearning\AppliedGuidanceTargetValidator;
use voku\AgentLearning\LearningRepositoryValidator;
use voku\AgentLearning\ProposalValidator;
use voku\AgentLearning\ValidationException;
use voku\AgentLoop\Init\RepositoryActivation;
use voku\AgentLoop\PathResolver;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\CanonicalJson;
use voku\AgentRecallCompiler\Output\CompiledRecallOutput;

/**
 * The one learning error that a `quick` task goes on with: a file such as MEMORY.md changed after a learned rule was
 * applied to it. The rule text is still there, only the stored hash of the file is old. agent-learning then refuses
 * to read any learning, so the task runs without it, and Recall's own records say so.
 */
final readonly class StaleLearningProof
{
    /** Id of the Recall document that says that learning was not read, and name of its directory below the Run. */
    private const string DOCUMENT_ID = 'learning-not-read';

    /** @param non-empty-list<string> $targets the changed files */
    private function __construct(private string $rootPath, private array $targets)
    {
    }

    /**
     * Null when the exception has another reason. agent-learning reports an old hash only when all its findings and
     * proposals are valid otherwise. What it or Recall checks later, such as the history, shows up after the repair.
     */
    public static function causeOf(RuntimeException $exception, string $rootPath, string $learningRoot): ?self
    {
        $layout = new ProjectLayout($rootPath);
        $directory = $learningRoot . '/proposals/applied';
        // Recall accepts only documents of the project, so the notice cannot be recorded for a Run outside of it.
        if (!$exception instanceof ValidationException || !is_dir($directory) || PathResolver::isAbsolute($layout->display($layout->runsRoot()))) {
            return null;
        }

        $counts = [];
        try {
            $findings = (new LearningRepositoryValidator())->validateFindings($learningRoot);
            foreach (preg_grep('/\.json$/', scandir($directory) ?: []) ?: [] as $name) {
                $path = $directory . '/' . $name;
                $target = (new AppliedGuidanceTargetValidator())->staleTarget((new ProposalValidator())->validateFile($path, $findings), $learningRoot, $path);
                if ($target !== null) {
                    $counts[$target] = ($counts[$target] ?? 0) + 1;
                }
            }
        } catch (RuntimeException) {
            $counts = []; // Another record is invalid too, so the exception is about that one.
        }
        if ($counts === [] || !str_ends_with($exception->getMessage(), AppliedGuidanceTargetValidator::staleTargetReason($counts))) {
            return null;
        }
        ksort($counts);

        return new self($rootPath, array_keys($counts));
    }

    public function warning(): string
    {
        // Without a file name it repairs all of them at once; one by one, agent-learning refuses while another is left.
        return sprintf(
            'Learning was not read, so this task runs without learned notes and rules: %s changed after learned rules were applied. If that change is right, run: %s learn proposal-reanchor --auto',
            implode(', ', $this->targets),
            (new RepositoryActivation($this->rootPath))->cliPath(),
        );
    }

    /**
     * Recall cannot leave learning out, so it gets an empty learning root of the same project, and a document that
     * denies what the empty result would otherwise claim.
     *
     * @return array{learningRoot: string, noticeManifest: string}
     */
    public function recallInput(string $taskId): array
    {
        $directory = (new ProjectLayout($this->rootPath))->runDirectory($taskId, self::DOCUMENT_ID);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create ' . $directory);
        }
        $depth = substr_count(PathResolver::relativeTo((string) realpath($this->rootPath), (string) realpath($directory)), '/') + 1;
        $files = [
            'config.json' => CanonicalJson::pretty(['project_root' => rtrim(str_repeat('../', $depth), '/')]),
            'documents.json' => CanonicalJson::pretty(['schema_version' => '1.0', 'documents' => [[
                'id' => self::DOCUMENT_ID,
                'type' => 'adr',
                'authority' => 'workflow_notice',
                'source' => 'notice.md',
            ]]]),
            'notice.md' => "Learning was not read for this task. Recall got no learned notes, rules, constraints or outcomes, so an empty\n"
                . "learning result does not mean that there are none.\n\n"
                . 'Reason: ' . implode(', ', $this->targets) . " changed after learned rules were applied, so their stored proof is out of date.\n",
        ];
        foreach ($files as $name => $content) {
            if (file_put_contents($directory . '/' . $name, $content) === false) {
                throw new RuntimeException('Unable to write ' . $directory . '/' . $name);
            }
        }

        return ['learningRoot' => $directory, 'noticeManifest' => $directory . '/documents.json'];
    }

    /** Whether this Recall output was compiled without learning. */
    public static function leftLearningOutOf(CompiledRecallOutput $output): bool
    {
        foreach ($output->facts() as $fact) {
            if (($fact->payload['document_id'] ?? null) === self::DOCUMENT_ID) {
                return true;
            }
        }

        return false;
    }
}
