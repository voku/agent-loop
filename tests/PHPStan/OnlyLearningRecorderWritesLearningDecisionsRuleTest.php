<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\PHPStan;

use PHPStan\Rules\Rule;
use PHPStan\Testing\RuleTestCase;
use voku\AgentLoop\PHPStan\Rules\OnlyLearningRecorderWritesLearningDecisionsRule;

/**
 * A new Loop class that records a Run Learning decision directly is a side entry around the recorder's guards (#1483).
 *
 * @extends RuleTestCase<OnlyLearningRecorderWritesLearningDecisionsRule>
 */
final class OnlyLearningRecorderWritesLearningDecisionsRuleTest extends RuleTestCase
{
    private const string MESSAGE = 'Only WorkflowLearningRecorder may call RunLearningDecisionStore::record(). Record the Learning decision through WorkflowLearningRecorder::record() (or WorkflowHumanDecisionService::recordLearning()) so task validity and the review acknowledgement are checked.';

    protected function getRule(): Rule
    {
        return new OnlyLearningRecorderWritesLearningDecisionsRule();
    }

    public function testADirectWriteOutsideTheRecorderIsReportedAndReadsAreNot(): void
    {
        $this->analyse([__DIR__ . '/rule-fixtures/learning-decision-writer.php'], [
            [self::MESSAGE, 14],
            [self::MESSAGE, 15],
        ]);
    }

    public function testTheRecorderItselfMayWrite(): void
    {
        $this->analyse([__DIR__ . '/../../src/Workflow/WorkflowLearningRecorder.php'], []);
    }
}
