<?php

declare(strict_types=1);

namespace voku\AgentLoop\Workflow;

use RuntimeException;
use voku\AgentLearning\FindingIntakeProjection;
use voku\AgentLearning\FindingIntakeProjector;
use voku\AgentLearning\FindingRepository;
use voku\AgentLearning\LearningClassification;
use voku\AgentLearning\RunLearningDecision;
use voku\AgentLearning\RunLearningDecisionStatus;
use voku\AgentLearning\RunLearningDecisionStore;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentLoop\Run\GovernedRunStore;

/**
 * Projects optional post-close Learning work from Learning-owned state.
 *
 * A Finding of the Run's `findings_recorded` decision that Learning still offers to classify
 * ({@see FindingIntakeProjector}) gets a `finding_classify` follow-up; a Finding classified
 * ADD_LEARNING_NOTE gets the `learning_note` follow-up. Without the first, an unclassified
 * Finding ended the Finding-to-Note path silently (#457).
 */
final readonly class HostLearningNoteFollowUpProjector
{
    public function __construct(
        private string $rootPath,
        private FindingIntakeProjector $intake = new FindingIntakeProjector(),
    ) {
    }

    /** @return list<string> the Findings of the Run's `findings_recorded` decision, classified or not */
    public function recordedFindingIds(string $taskId): array
    {
        $run = (new GovernedRunStore($this->rootPath))->find($taskId);
        $decision = $run === null ? null : $this->findingsDecision($run);

        return $decision === null ? [] : $decision->findingIds;
    }

    /**
     * @return list<array{kind: 'finding_classify', finding_ids: list<non-empty-string>, requires: list<string>, command_template: string, skill: 'agent-learning-consumer'}|array{kind: 'learning_note', finding_ids: list<non-empty-string>, skill: 'agent-learning-note'}>
     */
    public function project(string $taskId): array
    {
        $run = (new GovernedRunStore($this->rootPath))->find($taskId);
        if ($run === null) {
            return [];
        }

        $learningRoot = WorkflowLearningRoot::forRun($this->rootPath, $run);
        $decision = $this->findingsDecision($run);
        if ($decision === null) {
            return [];
        }

        /** @var list<non-empty-string> $noteIds */
        $noteIds = [];
        /** @var list<non-empty-string> $classifyIds */
        $classifyIds = [];
        /** @var list<string> $classifyRequires */
        $classifyRequires = [];
        $findings = (new FindingRepository())->loadAll($learningRoot);
        foreach ($decision->findingIds as $findingId) {
            $finding = $findings[$findingId] ?? null;
            if ($finding === null) {
                throw new RuntimeException(
                    'Run Learning decision references missing Finding ' . $findingId . '.',
                );
            }
            foreach ($this->intake->project($finding)->availableActions as $action) {
                if ($action['id'] !== FindingIntakeProjection::ACTION_CLASSIFY) {
                    continue;
                }
                $classifyIds[] = $this->nonEmptyFindingId($finding->id);
                foreach ($action['requires'] as $required) {
                    $classifyRequires[] = $required;
                }
            }
            if ($finding->classification === LearningClassification::ADD_LEARNING_NOTE) {
                $noteIds[] = $this->nonEmptyFindingId($finding->id);
            }
        }

        $followUps = [];
        if ($classifyIds !== []) {
            $classifyIds = array_values(array_unique($classifyIds));
            sort($classifyIds, SORT_STRING);
            $classifyRequires = array_values(array_unique($classifyRequires));
            sort($classifyRequires, SORT_STRING);
            $followUps[] = [
                'kind' => 'finding_classify',
                'finding_ids' => $classifyIds,
                'requires' => $classifyRequires,
                'command_template' => 'agent-loop learn finding-classify <finding-id> <classification> [--pattern-key KEY --given TEXT --when TEXT --then TEXT | --from-proposal ID]'
                    . $this->rootOption($run->learningRoot, $learningRoot),
                'skill' => 'agent-learning-consumer',
            ];
        }
        if ($noteIds !== []) {
            sort($noteIds, SORT_STRING);
            $followUps[] = [
                'kind' => 'learning_note',
                'finding_ids' => $noteIds,
                'skill' => 'agent-learning-note',
            ];
        }

        return $followUps;
    }

    private function findingsDecision(GovernedRun $run): ?RunLearningDecision
    {
        $decision = (new RunLearningDecisionStore(WorkflowLearningRoot::forRun($this->rootPath, $run)))->find($run->runId);

        return $decision?->decision === RunLearningDecisionStatus::FINDINGS_RECORDED ? $decision : null;
    }

    /**
     * `learn` reads the configured Learning root unless `--root` names another, so a Run frozen with a different
     * root needs it in the template; otherwise the classify step would target the wrong root.
     */
    private function rootOption(?string $runLearningRoot, string $learningRoot): string
    {
        $paths = str_replace('\\', '/', [$learningRoot, (new ProjectLayout($this->rootPath))->learningRoot()]);
        if ($runLearningRoot === null || rtrim($paths[0], '/') === rtrim($paths[1], '/')) {
            return '';
        }

        return ' --root ' . escapeshellarg($runLearningRoot);
    }

    /** @return non-empty-string */
    private function nonEmptyFindingId(string $findingId): string
    {
        $findingId = trim($findingId);
        if ($findingId === '') {
            throw new RuntimeException('Learning owner returned an empty Finding id.');
        }

        return $findingId;
    }
}
