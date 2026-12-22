<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Presentation\MessageCatalog;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\WorkflowContractApprovalPresentation;
use voku\AgentLoop\Workflow\WorkflowDecisionBrief;
use voku\AgentLoop\Workflow\WorkflowDecisionCardFactory;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionTextRenderer;

final class WorkflowContractApprovalBaselineTest extends TestCase
{
    /** @var list<string> */
    private array $temporaryRoots = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryRoots as $root) {
            self::removeDirectory($root);
        }
        $this->temporaryRoots = [];
    }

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

        $root = $this->temporaryRoot('agent-loop-base-commit');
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

        $root = $this->temporaryRoot('agent-loop-tags-delta');
        $card = WorkflowDecisionCardFactory::forRoot($root)->contractApproval($presentation)->toArray();

        self::assertSame(['Tags: - fast_path'], $card['why_now']['changes']);
    }

    public function testRevisionThatOnlyChangesTheChecksBeforeEachReviewListsThem(): void
    {
        $presentation = new WorkflowContractApprovalPresentation(
            $this->contract(TaskContract::CANDIDATE, null, null, preReviewValidation: ['composer ci:static', 'composer test:fast']),
            $this->contract(TaskContract::SUPERSEDED, null, null, preReviewValidation: ['composer install', 'composer ci:static']),
            'approve',
        );

        self::assertSame(
            ['Runs before each review' => ['added' => ['composer test:fast'], 'removed' => ['composer install']]],
            $presentation->revisionDelta()['lists'] ?? null,
        );
        $this->assertEveryViewShowsTheChange($presentation, 'Runs before each review', 'Läuft vor jedem Review', 'composer test:fast', 'composer install');
    }

    public function testRevisionThatOnlyChangesTheProofOfAnAcceptanceCriterionListsIt(): void
    {
        $presentation = new WorkflowContractApprovalPresentation(
            $this->contract(TaskContract::CANDIDATE, null, null, acceptanceObservations: [['acceptance' => 'It works', 'validations' => ['composer test', 'composer lint']]]),
            $this->contract(TaskContract::SUPERSEDED, null, null, acceptanceObservations: [['acceptance' => 'It works', 'validations' => ['composer test', 'composer check']]]),
            'approve',
        );

        $this->assertEveryViewShowsTheChange(
            $presentation,
            'Proof of acceptance criteria',
            'Nachweis der Abnahmekriterien',
            'It works -> composer lint',
            'It works -> composer check',
        );
    }

    /** An order alone is no change, neither of the checks nor of the commands that prove one criterion. */
    public function testRevisionThatOnlyReordersCommandsStillSaysThatNothingChanged(): void
    {
        $before = ['composer test', 'composer lint'];
        $after = ['composer lint', 'composer test'];
        $presentation = new WorkflowContractApprovalPresentation(
            $this->contract(TaskContract::CANDIDATE, null, null, preReviewValidation: $after, acceptanceObservations: [['acceptance' => 'It works', 'validations' => $after]]),
            $this->contract(TaskContract::SUPERSEDED, null, null, preReviewValidation: $before, acceptanceObservations: [['acceptance' => 'It works', 'validations' => $before]]),
            'approve',
        );
        $root = $this->temporaryRoot('agent-loop-no-change');

        $delta = $presentation->revisionDelta();
        self::assertNotNull($delta);
        self::assertSame([], $delta['lists']);
        self::assertTrue($delta['empty']);
        self::assertSame(['No Contract field changed.'], WorkflowDecisionCardFactory::forRoot($root)->contractApproval($presentation)->toArray()['why_now']['changes']);
        self::assertStringContainsString(
            'validation, checks before each review, non-goals, acceptance criteria and their proof,',
            (new WorkflowHumanDecisionTextRenderer($root))->renderContractApproval($presentation),
        );
    }

    /** The card, its brief and the full text output, in English and German. */
    private function assertEveryViewShowsTheChange(WorkflowContractApprovalPresentation $presentation, string $english, string $german, string $added, string $removed): void
    {
        foreach (['en' => $english, 'de' => $german] as $language => $label) {
            $root = $this->temporaryRoot('agent-loop-delta-' . $language);
            mkdir($root . '/.agent-loop');
            file_put_contents($root . '/.agent-loop/init.json', json_encode(['prompting' => ['language' => $language]], JSON_THROW_ON_ERROR));

            $card = WorkflowDecisionCardFactory::forRoot($root)->contractApproval($presentation);
            self::assertSame([$label . ': + ' . $added, $label . ': - ' . $removed], $card->toArray()['why_now']['changes']);

            $brief = WorkflowDecisionBrief::forCard($card, $card->subject)['markdown'];
            $text = (new WorkflowHumanDecisionTextRenderer($root))->renderContractApproval($presentation);
            foreach ([$added, $removed] as $entry) {
                self::assertStringContainsString($entry, stripslashes(html_entity_decode($brief)));
            }
            self::assertStringContainsString("\n  {$label}:\n    + {$added}\n    - {$removed}\n", $text);
        }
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
        $root = $this->temporaryRoot('agent-loop-base-first');
        $card = WorkflowDecisionCardFactory::forRoot($root)->contractApproval($presentation);

        self::assertSame('first_revision', $card->whyNow['kind']);
        self::assertSame('74e676e6', $card->subject['base_commit']);
        self::assertSame('74e676e6', $presentation->subject('contract.json')['base_commit']);
        $text = (new WorkflowHumanDecisionTextRenderer($root))->renderCard($card, MessageCatalog::forLanguage('en'));
        self::assertStringContainsString("\nBase commit: 74e676e6\nWhy now: ", $text);
        self::assertStringNotContainsString('HEAD', $text);
        self::assertStringContainsString("\nBasis-Commit: 74e676e6\nWarum jetzt: ", (new WorkflowHumanDecisionTextRenderer($root))->renderCard($card, MessageCatalog::forLanguage('de')));
    }

    public function testUnknownHeadPrintsTheBaseCommitWithoutADifferenceNote(): void
    {
        $presentation = new WorkflowContractApprovalPresentation($this->contract(TaskContract::CANDIDATE, null, null, '74e676e6'), null, 'approve');
        $root = $this->temporaryRoot('agent-loop-base-no-head');
        $card = WorkflowDecisionCardFactory::forRoot($root)->contractApproval($presentation);

        self::assertNull($card->subject['head_commit']);
        $text = (new WorkflowHumanDecisionTextRenderer($root))->renderCard($card, MessageCatalog::forLanguage('en'));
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
        $root = $this->temporaryRoot('agent-loop-base-none');
        $card = WorkflowDecisionCardFactory::forRoot($root)->contractApproval($presentation);

        self::assertArrayHasKey('base_commit', $card->subject);
        self::assertNull($card->subject['base_commit']);
        $renderer = new WorkflowHumanDecisionTextRenderer($root);
        self::assertStringContainsString("\nBase commit: none recorded\nWhy now: ", $renderer->renderCard($card, MessageCatalog::forLanguage('en')));
        self::assertStringContainsString("\nBasis-Commit: keiner erfasst\nWarum jetzt: ", $renderer->renderCard($card, MessageCatalog::forLanguage('de')));
    }

    /**
     * @param list<string> $tags
     * @param list<string> $preReviewValidation
     * @param list<array{acceptance: string, validations: list<string>}> $acceptanceObservations
     */
    private function contract(
        string $status,
        ?string $approvedBy,
        ?string $approvedAt,
        ?string $baseCommit = null,
        array $tags = [],
        array $preReviewValidation = [],
        array $acceptanceObservations = [],
    ): TaskContract {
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
            preReviewValidation: $preReviewValidation,
            acceptanceObservations: $acceptanceObservations,
        );
    }

    /** A fresh directory below the temp dir, removed again in tearDown. */
    private function temporaryRoot(string $prefix): string
    {
        $root = sys_get_temp_dir() . '/' . $prefix . '-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($root, 0o777, true));
        $this->temporaryRoots[] = $root;

        return $root;
    }

    /** Removes a directory this test allocated; nothing else is ever deleted (#1486). */
    private static function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($directory);
    }
}
