<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use FilesystemIterator;
use RuntimeException;
use SplFileInfo;
use voku\AgentLearning\AppliedGuidanceTargetValidator;
use voku\AgentLearning\DecisionHistoryValidator;
use voku\AgentLearning\GuidanceOutcomeEventRepository;
use voku\AgentLearning\GuidanceUsageProjector;
use voku\AgentLearning\LearningRepositoryValidator;
use voku\AgentLearning\OutcomeRepository;
use voku\AgentLearning\ProposalLifecycle;
use voku\AgentLearning\ProposalValidator;
use voku\AgentLearning\RecallSelectionEventRepository;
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
     * Null when the exception has another reason, or when learning has another error too. Only a reference to an unknown
     * finding or proposal cannot be seen here: agent-learning checks it after the hash, and has no call for it alone.
     */
    public static function onlyCauseOf(RuntimeException $exception, string $rootPath, string $learningRoot): ?self
    {
        $layout = new ProjectLayout($rootPath);
        // Recall accepts only documents of the project, so the notice cannot be recorded for a Run outside of it.
        if (!$exception instanceof ValidationException || PathResolver::isAbsolute($layout->display($layout->runsRoot()))) {
            return null;
        }

        $targets = [];
        try {
            $findings = (new LearningRepositoryValidator())->validateFindings($learningRoot);
            $lifecycle = new ProposalLifecycle();
            $proposals = [];
            foreach ($lifecycle->directories() as $status) {
                $directory = $learningRoot . '/proposals/' . $status;
                /** @var SplFileInfo $file */
                foreach (is_dir($directory) ? new FilesystemIterator($directory) : [] as $file) {
                    if ($file->getExtension() !== 'json') {
                        continue;
                    }
                    $path = $file->getPathname();
                    $proposal = (new ProposalValidator())->validateFile($path, $findings);
                    $lifecycle->assertPathMatchesStatus($proposal, $path, $learningRoot);
                    $target = (new AppliedGuidanceTargetValidator())->staleTarget($proposal, $learningRoot, $path);
                    if ($target !== null) {
                        $targets[(string) realpath($path)] = $target;
                    }
                    if (isset($proposals[$proposal->id])) {
                        return null;
                    }
                    $proposals[$proposal->id] = $proposal;
                }
            }
            // agent-learning reads these only after the proposals, so an error in them hides behind the old hash.
            (new DecisionHistoryValidator())->validateHistory($learningRoot, $proposals);
            (new OutcomeRepository())->loadAll($learningRoot, $proposals);
            (new GuidanceUsageProjector())->project(
                (new RecallSelectionEventRepository())->load($learningRoot),
                (new GuidanceOutcomeEventRepository())->load($learningRoot),
            );
        } catch (RuntimeException) {
            return null;
        }

        if (!isset($targets[(string) realpath($exception->filePath)])) {
            return null;
        }
        $targets = array_values(array_unique($targets));
        sort($targets);

        return new self($rootPath, $targets);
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
