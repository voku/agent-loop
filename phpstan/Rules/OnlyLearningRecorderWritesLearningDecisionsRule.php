<?php

declare(strict_types=1);

namespace voku\AgentLoop\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;
use voku\AgentLearning\RunLearningDecisionStore;
use voku\AgentLoop\Workflow\WorkflowLearningRecorder;

/**
 * agent-learning owns the Run Learning decision store, so Loop cannot put its task-validity and review-acknowledgement
 * guard inside that store (#1483). WorkflowLearningRecorder is Loop's one writer of it: every other Loop class that
 * records a decision would be a side entry around that guard. Reads stay free, and test fixtures may seed the store.
 *
 * @implements Rule<MethodCall>
 */
final class OnlyLearningRecorderWritesLearningDecisionsRule implements Rule
{
    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    /**
     * @return list<\PHPStan\Rules\RuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $namespace = $scope->getNamespace();
        if (
            !$node->name instanceof Identifier
            || $node->name->toLowerString() !== 'record'
            || $namespace === null
            || !str_starts_with($namespace . '\\', 'voku\\AgentLoop\\')
            || str_starts_with($namespace . '\\', 'voku\\AgentLoop\\Tests\\')
            || $scope->getClassReflection()?->getName() === WorkflowLearningRecorder::class
            || (new ObjectType(RunLearningDecisionStore::class))->isSuperTypeOf($scope->getType($node->var))->no()
        ) {
            return [];
        }

        return [RuleErrorBuilder::message(
            'Only WorkflowLearningRecorder may call RunLearningDecisionStore::record(). Record the Learning decision through WorkflowLearningRecorder::record() (or WorkflowHumanDecisionService::recordLearning()) so task validity and the review acknowledgement are checked.',
        )->identifier('agentLoop.learning.sideEntryWriter')->build()];
    }
}
