<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\WorkflowContractApprovalPresentation;
use voku\AgentLoop\Workflow\WorkflowDecisionCardFactory;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionTextRenderer;

final class WorkflowContractApprovalBaselineTest extends TestCase
{
    public function testArchivedHumanApprovalIsVisibleWithoutGrantingCurrentAuthority(): void
    {
        $previous = $this->contract(TaskContract::SUPERSEDED, 'project-owner', '2026-11-07T12:00:00+00:00');
        $candidate = $this->contract(TaskContract::CANDIDATE, null, null);
        $presentation = new WorkflowContractApprovalPresentation($candidate, $previous, 'approve');
        $delta = $presentation->revisionDelta();

        self::assertTrue($previous->hasRecordedNonReservedApproval());
        self::assertFalse($previous->hasNonReservedApproval());
        self::assertTrue($delta['previous_was_approved'] ?? false);
        self::assertSame('project-owner', $delta['previous_approved_by'] ?? null);
        self::assertSame('2026-11-07T12:00:00+00:00', $delta['previous_approved_at'] ?? null);
        self::assertTrue($presentation->subject('contract.json')['revision_delta']['previous_was_approved']);
    }

    public function testLegacyReservedPseudoActorIsNotPresentedAsHumanApproval(): void
    {
        $previous = $this->contract(TaskContract::SUPERSEDED, ' standing:legacy-actor ', '2026-11-07T12:00:00+00:00');
        $presentation = new WorkflowContractApprovalPresentation(
            $this->contract(TaskContract::CANDIDATE, null, null),
            $previous,
            'approve',
        );
        $delta = $presentation->revisionDelta();

        self::assertFalse($previous->hasRecordedNonReservedApproval());
        self::assertFalse($delta['previous_was_approved'] ?? true);
        self::assertNull($delta['previous_approved_by'] ?? null);
        self::assertNull($delta['previous_approved_at'] ?? null);
    }

    public function testIncompleteApprovalMetadataIsNotPresentedAsHumanApproval(): void
    {
        foreach ([null, '', ' ', 'standing:actor'] as $actor) {
            $previous = $this->contract(TaskContract::SUPERSEDED, $actor, '2026-11-07T12:00:00+00:00');
            self::assertFalse($previous->hasRecordedNonReservedApproval());
        }

        $previous = $this->contract(TaskContract::SUPERSEDED, 'project-owner', null);
        self::assertFalse($previous->hasRecordedNonReservedApproval());

        $previous = $this->contract(TaskContract::SUPERSEDED, 'project-owner', '');
        self::assertFalse($previous->hasRecordedNonReservedApproval());

        $presentation = new WorkflowContractApprovalPresentation(
            $this->contract(TaskContract::CANDIDATE, null, null),
            $this->contract(TaskContract::SUPERSEDED, null, null),
            'approve',
        );
        $delta = $presentation->revisionDelta();
        self::assertFalse($delta['previous_was_approved'] ?? true);
        self::assertNull($delta['previous_approved_by'] ?? null);
    }

    public function testBaseCommitOnlyRevisionNamesBothCommitsInsteadOfClaimingNoChange(): void
    {
        $previous = $this->contract(TaskContract::SUPERSEDED, null, null, '74e676e6');
        $candidate = $this->contract(TaskContract::CANDIDATE, null, null, '5284e3e6');
        $presentation = new WorkflowContractApprovalPresentation($candidate, $previous, 'approve');
        $delta = $presentation->revisionDelta();

        self::assertNotNull($delta);
        self::assertSame(['from' => '74e676e6', 'to' => '5284e3e6'], $delta['base_commit_change']);
        self::assertFalse($delta['empty']);
        self::assertSame([], $delta['lists']);

        $root = sys_get_temp_dir() . '/agent-loop-base-commit-' . bin2hex(random_bytes(4));
        mkdir($root, 0o777, true);
        $card = WorkflowDecisionCardFactory::forRoot($root)->contractApproval($presentation)->toArray();

        self::assertSame('supersedes_draft', $card['why_now']['kind']);
        self::assertSame(['Base commit changed: 74e676e6 -> 5284e3e6'], $card['why_now']['changes']);
        self::assertStringNotContainsString('No Contract field changed', implode("\n", $card['why_now']['changes']));
    }

    public function testTagsOnlyRevisionNamesTheTagChange(): void
    {
        $presentation = new WorkflowContractApprovalPresentation(
            $this->contract(TaskContract::CANDIDATE, null, null, '74e676e6', ['risk:high']),
            $this->contract(TaskContract::SUPERSEDED, null, null, '74e676e6', ['fast_path', 'risk:high']),
            'approve',
        );
        $delta = $presentation->revisionDelta();

        self::assertNotNull($delta);
        self::assertSame(['Tags' => ['added' => [], 'removed' => ['fast_path']]], $delta['lists']);
        self::assertFalse($delta['empty']);

        $root = sys_get_temp_dir() . '/agent-loop-tags-delta-' . bin2hex(random_bytes(4));
        mkdir($root, 0o777, true);
        $card = WorkflowDecisionCardFactory::forRoot($root)->contractApproval($presentation)->toArray();

        self::assertSame(['Tags: - fast_path'], $card['why_now']['changes']);
    }

    public function testUnchangedBaseCommitIsNotReportedAsAChange(): void
    {
        $presentation = new WorkflowContractApprovalPresentation(
            $this->contract(TaskContract::CANDIDATE, null, null, '74e676e6'),
            $this->contract(TaskContract::SUPERSEDED, null, null, '74e676e6'),
            'approve',
        );
        $delta = $presentation->revisionDelta();

        self::assertNotNull($delta);
        self::assertNull($delta['base_commit_change']);
        self::assertTrue($delta['empty']);
    }

    public function testFirstRevisionCardCarriesTheBaseCommitAndPrintsItOnce(): void
    {
        $presentation = new WorkflowContractApprovalPresentation($this->contract(TaskContract::CANDIDATE, null, null, '74e676e6'), null, 'approve', '74e676e6');
        $root = sys_get_temp_dir() . '/agent-loop-base-first-' . bin2hex(random_bytes(4));
        mkdir($root, 0o777, true);
        $card = WorkflowDecisionCardFactory::forRoot($root)->contractApproval($presentation);

        self::assertSame('first_revision', $card->whyNow['kind']);
        self::assertSame('74e676e6', $card->subject['base_commit']);
        self::assertSame('74e676e6', $presentation->subject('contract.json')['base_commit']);
        $text = (new WorkflowHumanDecisionTextRenderer($root))->renderCard($card, false);
        self::assertStringContainsString("\nBase commit: 74e676e6\nWhy now: ", $text);
        self::assertStringNotContainsString('HEAD', $text);
        self::assertStringContainsString("\nBasis-Commit: 74e676e6\nWarum jetzt: ", (new WorkflowHumanDecisionTextRenderer($root))->renderCard($card, true));
    }

    public function testUnknownHeadPrintsTheBaseCommitWithoutADifferenceNote(): void
    {
        $presentation = new WorkflowContractApprovalPresentation($this->contract(TaskContract::CANDIDATE, null, null, '74e676e6'), null, 'approve');
        $root = sys_get_temp_dir() . '/agent-loop-base-no-head-' . bin2hex(random_bytes(4));
        mkdir($root, 0o777, true);
        $card = WorkflowDecisionCardFactory::forRoot($root)->contractApproval($presentation);

        self::assertNull($card->subject['head_commit']);
        $text = (new WorkflowHumanDecisionTextRenderer($root))->renderCard($card, false);
        self::assertStringContainsString("\nBase commit: 74e676e6\nWhy now: ", $text);
        self::assertStringNotContainsString('HEAD', $text);
    }

    public function testContractWithoutBaseCommitRendersANeutralLine(): void
    {
        $presentation = new WorkflowContractApprovalPresentation(
            $this->contract(TaskContract::CANDIDATE, null, null),
            $this->contract(TaskContract::SUPERSEDED, null, null),
            'approve',
            str_repeat('a', 40),
        );
        $root = sys_get_temp_dir() . '/agent-loop-base-none-' . bin2hex(random_bytes(4));
        mkdir($root, 0o777, true);
        $card = WorkflowDecisionCardFactory::forRoot($root)->contractApproval($presentation);

        self::assertArrayHasKey('base_commit', $card->subject);
        self::assertNull($card->subject['base_commit']);
        $renderer = new WorkflowHumanDecisionTextRenderer($root);
        self::assertStringContainsString("\nBase commit: none recorded\nWhy now: ", $renderer->renderCard($card, false));
        self::assertStringContainsString("\nBasis-Commit: keiner erfasst\nWarum jetzt: ", $renderer->renderCard($card, true));
    }

    /** @param list<string> $tags */
    private function contract(string $status, ?string $approvedBy, ?string $approvedAt, ?string $baseCommit = null, array $tags = []): TaskContract
    {
        return new TaskContract(
            taskId: 'APPROVAL-BASELINE',
            goal: 'Review the approval baseline.',
            scope: ['src/Workflow'],
            nonGoals: [],
            validation: ['vendor/bin/phpunit'],
            status: $status,
            revision: $status === TaskContract::CANDIDATE ? 2 : 1,
            createdAt: '2026-11-07T11:00:00+00:00',
            updatedAt: '2026-11-07T11:00:00+00:00',
            path: '/tmp/approval-baseline.json',
            plannedBy: 'planner',
            approvedBy: $approvedBy,
            approvedAt: $approvedAt,
            baseCommit: $baseCommit,
            tags: $tags,
        );
    }
}
