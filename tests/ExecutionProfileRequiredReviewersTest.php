<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use voku\AgentLoop\Execution\ExecutionPlanStore;
use voku\AgentLoop\Execution\ExecutionProfile;
use voku\AgentLoop\Execution\ExecutionProfileName;
use voku\AgentLoop\Execution\ReviewerCatalog;

/**
 * A required reviewer must be requirable, not merely available (#1531 SIM-1): an advisory reviewer such as
 * simulated-user can run as a selected reviewer but never gates a Run, as the setup path already enforces.
 *
 * @internal
 */
final class ExecutionProfileRequiredReviewersTest extends TestCase
{
    public function testTheCatalogHasAnAvailableReviewerThatIsNotRequirable(): void
    {
        self::assertTrue(ReviewerCatalog::isAvailable('simulated-user'));
        self::assertFalse(ReviewerCatalog::isRequirable('simulated-user'));
    }

    public function testTheProfileRefusesAnAdvisoryRequiredReviewerLikeAnUnknownOne(): void
    {
        $standard = ExecutionProfile::firstParty(ExecutionProfileName::STANDARD);
        foreach (['simulated-user', 'nobody'] as $reviewer) {
            try {
                $standard->withRequiredReviewers([$reviewer]);
                self::fail('Accepted required reviewer ' . $reviewer);
            } catch (InvalidArgumentException $exception) {
                self::assertStringContainsString('cannot be required: ' . $reviewer, $exception->getMessage());
            }
        }

        self::assertContains('security', $standard->withRequiredReviewers(['security'])->finalCandidateReviewers());
    }

    public function testThePlanStoreRefusesAnAdvisoryRequiredReviewerLikeAnUnknownOne(): void
    {
        foreach (['simulated-user', 'nobody'] as $reviewer) {
            try {
                $this->decodeReviewPolicy(['review_policy' => ['required_reviewers' => [$reviewer]]]);
                self::fail('Accepted required reviewer ' . $reviewer);
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('Execution plan review_policy must be', $exception->getMessage());
            }
        }

        self::assertSame(['security'], $this->decodeReviewPolicy(['review_policy' => ['required_reviewers' => ['security']]])['requiredReviewers']);
    }

    public function testThePlanStoreStillAcceptsAnAdvisoryReviewerAsASelectedReviewer(): void
    {
        self::assertSame(
            ['correctness', 'simulated-user'],
            $this->decodeReviewPolicy(['review_policy' => ['reviewers' => ['correctness', 'simulated-user']]])['reviewers'],
        );
    }

    /**
     * @param array<mixed> $data
     *
     * @return array{reviewAttentionInterval: int|null, reviewers: non-empty-list<string>|null, requiredReviewers: non-empty-list<string>|null}
     */
    private function decodeReviewPolicy(array $data): array
    {
        $method = new ReflectionMethod(ExecutionPlanStore::class, 'decodeReviewPolicy');
        /** @var array{reviewAttentionInterval: int|null, reviewers: non-empty-list<string>|null, requiredReviewers: non-empty-list<string>|null} $policy */
        $policy = $method->invoke(new ExecutionPlanStore(sys_get_temp_dir()), $data, 'plan.json');

        return $policy;
    }
}
