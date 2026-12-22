<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLearning\FindingCreator;
use voku\AgentLearning\FindingRepository;
use voku\AgentLearning\RunLearningDecisionStatus;
use voku\AgentLearning\RunLearningDecisionStore;
use voku\AgentLearning\ValidationException;
use voku\AgentLoop\Run\GovernedRun;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunManifestStore;
use voku\AgentLoop\Run\RunVerificationReceiptStore;
use voku\AgentLoop\Tests\Support\LifecycleCellFixture;
use voku\AgentLoop\Workflow\FinishFindingInput;
use voku\AgentLoop\Workflow\HostFinishFindingIdAdapter;
use voku\AgentLoop\Workflow\ImplementationSnapshot;
use voku\AgentLoop\Workflow\ReviewAcknowledgementStore;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowCloseCommand;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionProjection;
use voku\AgentLoop\Workflow\WorkflowHumanDecisionService;
use voku\AgentLoop\Workflow\WorkflowReviewReportReader;
use voku\AgentSession\Session;
use voku\AgentSession\SessionStore;
use voku\AgentSession\ValidationEvidenceStore;
use voku\AgentSession\ValidationStatus;
use voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture;

final class WorkflowHumanDecisionServiceTest extends TestCase
{
    public function testProjectsAndRecordsCandidateContractApprovalThroughOwnerStore(): void
    {
        $root = $this->root('approve');

        try {
            $contracts = new TaskContractStore($root);
            $contracts->create(
                'UI-1',
                'Expose the human decision boundary.',
                ['src/Foo.php'],
                [],
                ['vendor/bin/phpunit'],
                'planner',
            );
            $service = new WorkflowHumanDecisionService($root);

            $available = $service->availableActions('UI-1');
            self::assertSame([WorkflowHumanDecisionProjection::APPROVE_CONTRACT, WorkflowHumanDecisionProjection::REJECT_CONTRACT], $available->actions);

            $approved = $service->approveContract('UI-1', 'lars', 1);

            self::assertSame(TaskContract::APPROVED, $approved->status);
            self::assertSame('lars', $approved->approvedBy);
            self::assertSame(TaskContract::APPROVED, $contracts->load('UI-1')->status);
        } finally {
            $this->removeDirectory($root);
        }
    }

    /**
     * GH-1362: `workflow approve` is a thin adapter over approveContract(), so the
     * service carries the recorder and answers a repeated approval like the CLI did.
     */
    public function testApprovalRecordsItsRecorderAndARepeatKeepsTheRecordedApproval(): void
    {
        $root = $this->root('approve-repeat');
        try {
            $contracts = new TaskContractStore($root);
            $contracts->create('UI-30', 'Approve through the service.', ['src/Foo.php'], [], ['php -l src/Foo.php'], 'planner');
            $service = new WorkflowHumanDecisionService($root);

            $approved = $service->approveContract('UI-30', 'lars', 1, recordedBy: 'agent-ui');
            self::assertSame('agent-ui', $approved->recordedBy);
            $bytes = file_get_contents($approved->path);

            $repeated = $service->approveContract('UI-30', 'lars', 1, recordedBy: 'agent-ui');
            self::assertSame(TaskContract::APPROVED, $repeated->status);
            self::assertSame($approved->approvedAt, $repeated->approvedAt);
            self::assertSame($bytes, file_get_contents($approved->path), 'A repeated approval records nothing.');

            foreach ([
                'already approved with a different recorder' => static fn (): TaskContract => $service->approveContract('UI-30', 'lars', 1, recordedBy: 'other-host'),
                'revision changed' => static fn (): TaskContract => $service->approveContract('UI-30', 'lars', 2),
            ] as $expected => $repeat) {
                try {
                    $repeat();
                    self::fail('A repeated approval must still fail closed: ' . $expected);
                } catch (RuntimeException $exception) {
                    self::assertStringContainsString($expected, $exception->getMessage());
                }
            }
            self::assertSame($bytes, file_get_contents($approved->path));

            $contracts->create('UI-31', 'A rejected revision.', ['src/Foo.php'], [], ['php -l src/Foo.php'], 'planner');
            $service->rejectContract('UI-31', 'lars', 1, 'Wrong scope');
            try {
                $service->approveContract('UI-31', 'lars', 1);
                self::fail('A rejected revision cannot be approved.');
            } catch (RuntimeException $exception) {
                self::assertSame('Contract approval is not a currently available human action: revision 1 is rejected, not awaiting approval.', $exception->getMessage());
            }
        } finally {
            $this->removeDirectory($root);
        }
    }

    /**
     * GH-1362: `workflow retire --revision` is a thin adapter over retireRejectedContract().
     */
    public function testARejectedRevisionIsRetiredThroughTheServiceAndItsManifestIsProjected(): void
    {
        $root = $this->root('retire');
        try {
            $contracts = new TaskContractStore($root);
            $contracts->create('UI-40', 'A rejected revision.', ['src/Foo.php'], [], ['php -l src/Foo.php'], 'planner');
            $contracts->create('UI-41', 'Changes requested.', ['src/Foo.php'], [], ['php -l src/Foo.php'], 'planner');
            $service = new WorkflowHumanDecisionService($root);
            $service->rejectContract('UI-40', 'lars', 1, 'Wrong scope');
            $service->requestContractChanges('UI-41', 'lars', 1, 'Narrow the scope');
            $manifests = new RunManifestStore($root);
            self::assertSame([WorkflowHumanDecisionProjection::RETIRE_REJECTED_CONTRACT], $service->availableActions('UI-40')->actions);
            self::assertSame([], $service->availableActions('UI-41')->actions, 'A change request is re-planned, not retired.');

            $refusedBytes = file_get_contents($contracts->load('UI-41')->path);
            foreach ([
                'was returned with a change request, not rejected' => static fn (): array => $service->retireRejectedContract('UI-41', 1, 'abandoned', 'Stop', 'lars'),
                'does not name the current Contract revision 1' => static fn (): array => $service->retireRejectedContract('UI-40', 2, 'abandoned', 'Stop', 'lars'),
                'can only be retired as abandoned' => static fn (): array => $service->retireRejectedContract('UI-40', 1, 'superseded', 'Stop', 'lars'),
            ] as $expected => $retire) {
                try {
                    $retire();
                    self::fail('The retirement must be refused: ' . $expected);
                } catch (RuntimeException $exception) {
                    self::assertStringContainsString($expected, $exception->getMessage());
                }
            }
            self::assertSame($refusedBytes, file_get_contents($contracts->load('UI-41')->path));
            self::assertFalse($contracts->load('UI-40')->isRetired());
            self::assertNull($manifests->read('UI-40'), 'A refused retirement projects nothing.');

            $result = $service->retireRejectedContract('UI-40', 1, 'abandoned', 'Declined for good', 'lars', 'agent-ui');
            self::assertNull($result['run_retirement']);
            $retired = $contracts->load('UI-40');
            self::assertTrue($retired->isRetired());
            self::assertSame('lars', $retired->retiredBy);
            self::assertSame('agent-ui', $retired->retirementRecordedBy);
            self::assertSame('Declined for good', $retired->retirementReason);
            self::assertNotNull($manifests->read('UI-40'), 'The retirement projects the Run manifest, as workflow retire did.');
            self::assertSame([], $service->availableActions('UI-40')->actions, 'A retired revision offers no further decision.');

            try {
                $service->retireRejectedContract('UI-40', 1, 'abandoned', 'Again', 'lars');
                self::fail('A retired revision cannot be retired again.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('is already retired by lars', $exception->getMessage());
            }
        } finally {
            $this->removeDirectory($root);
        }
    }

    /**
     * GH-1362: the projected retire action and the store's retirement must agree for
     * every Contract state, so a host never offers a retirement the owner refuses or
     * hides one it would accept.
     */
    public function testTheProjectedRetireActionMatchesWhatTheStoreAccepts(): void
    {
        $root = $this->root('retire-agreement');
        try {
            $contracts = new TaskContractStore($root);
            $service = new WorkflowHumanDecisionService($root);
            $states = [
                'candidate' => static function (string $task): void {
                },
                'approved' => static function (string $task) use ($service): void {
                    $service->approveContract($task, 'lars', 1);
                },
                'rejected' => static function (string $task) use ($service): void {
                    $service->rejectContract($task, 'lars', 1, 'Wrong scope');
                },
                'change request' => static function (string $task) use ($service): void {
                    $service->requestContractChanges($task, 'lars', 1, 'Narrow it');
                },
                'retired' => static function (string $task) use ($service): void {
                    $service->rejectContract($task, 'lars', 1, 'Wrong scope');
                    $service->retireRejectedContract($task, 1, 'abandoned', 'Declined', 'lars');
                },
            ];
            $offered = [];
            $accepted = [];
            $number = 50;
            foreach ($states as $state => $reach) {
                $task = 'UI-' . $number++;
                $contracts->create($task, 'State ' . $state . '.', ['src/Foo.php'], [], ['php -l src/Foo.php'], 'planner');
                $reach($task);
                $actions = $service->availableActions($task);
                self::assertSame($actions->allows(WorkflowHumanDecisionProjection::RETIRE_REJECTED_CONTRACT), $contracts->load($task)->isRetirableRejection(), $state);
                // #1851: a candidate is abandoned by rejecting it first, so the rejection it needs is what is offered.
                $offered[$state] = $actions->allows(WorkflowHumanDecisionProjection::RETIRE_REJECTED_CONTRACT)
                    || ($contracts->load($task)->status === TaskContract::CANDIDATE && $actions->allows(WorkflowHumanDecisionProjection::REJECT_CONTRACT));
                try {
                    $service->retireRejectedContract($task, 1, 'abandoned', 'Agreement probe', 'lars');
                    $accepted[$state] = true;
                } catch (RuntimeException) {
                    $accepted[$state] = false;
                }
            }

            self::assertSame($accepted, $offered);
            self::assertSame(['candidate' => true, 'approved' => false, 'rejected' => true, 'change request' => false, 'retired' => false], $offered);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testRejectionPreservesReasonAndRequiresNewRevision(): void
    {
        $root = $this->root('reject');
        try {
            $contracts = new TaskContractStore($root);
            $contracts->create('UI-9', 'Original goal', ['src/Foo.php'], [], ['php -l src/Foo.php'], 'planner');
            $service = new WorkflowHumanDecisionService($root);
            foreach (['approve', 'reject'] as $action) {
                try {
                    if ($action === 'approve') {
                        $service->approveContract('UI-9', 'lars', 1, str_repeat('a', 40));
                    } else {
                        $service->rejectContract('UI-9', 'lars', 1, 'Wrong scope', str_repeat('a', 40));
                    }
                    self::fail('A decision based on an unavailable HEAD must fail closed.');
                } catch (RuntimeException $exception) {
                    self::assertStringContainsString('HEAD changed', $exception->getMessage());
                }
            }
            try {
                $service->rejectContract('UI-9', 'lars', 2, 'Wrong scope');
                self::fail('A stale revision must not be rejected.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('revision changed', $exception->getMessage());
            }
            $rejected = $service->rejectContract('UI-9', 'lars', 1, 'Wrong scope');
            self::assertSame(TaskContract::REJECTED, $rejected->status);
            self::assertSame('lars', $contracts->load('UI-9')->rejectedBy);
            self::assertSame('Wrong scope', $contracts->load('UI-9')->rejectionReason);
            // GH-1362: the only decision a rejected revision still offers is its retirement.
            self::assertSame([WorkflowHumanDecisionProjection::RETIRE_REJECTED_CONTRACT], $service->availableActions('UI-9')->actions);
            foreach (['approve', 'reject'] as $action) {
                try {
                    if ($action === 'approve') {
                        $service->approveContract('UI-9', 'lars', 1);
                    } else {
                        $service->rejectContract('UI-9', 'lars', 1, 'Another reason');
                    }
                    self::fail('A rejected Contract cannot be approved or rejected again.');
                } catch (RuntimeException $exception) {
                    self::assertStringContainsString('not a currently available human action', $exception->getMessage());
                }
            }
            // GH-1241: a rejection declines the work. Re-planning needs the exact rejected
            // revision as explicit authorization, including for direct store callers, and a
            // refused or stale attempt writes nothing.
            $rejectedBytes = file_get_contents($contracts->load('UI-9')->path);
            foreach ([null => 'only a human may decide to re-plan', 2 => 'does not name the current rejected revision 1'] as $authorization => $expected) {
                try {
                    $contracts->revise('UI-9', 'Revised goal', ['src/Foo.php'], [], ['php -l src/Foo.php'], 'planner', replanRejectedRevision: $authorization === '' ? null : $authorization);
                    self::fail('Re-planning after a rejection must require the exact rejected revision.');
                } catch (RuntimeException $exception) {
                    self::assertStringContainsString($expected, $exception->getMessage());
                }
                self::assertSame($rejectedBytes, file_get_contents($contracts->load('UI-9')->path));
                self::assertCount(0, $contracts->supersededRevisions('UI-9'));
            }
            $revision = $contracts->revise('UI-9', 'Revised goal', ['src/Foo.php'], [], ['php -l src/Foo.php'], 'planner', replanRejectedRevision: 1);
            self::assertSame(2, $revision->revision);
            self::assertSame(TaskContract::CANDIDATE, $revision->status);
            self::assertSame('Wrong scope', $contracts->supersededRevisions('UI-9')[0]->rejectionReason);
            self::assertSame(TaskContract::APPROVED, $service->approveContract('UI-9', 'lars', 2)->status);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testChangeRequestIsRecordedThroughTheEmbeddingApiWithItsKindAndRecorder(): void
    {
        $root = $this->root('request-changes');
        try {
            $contracts = new TaskContractStore($root);
            $contracts->create('UI-19', 'Original goal', ['src/Foo.php'], [], ['php -l src/Foo.php'], 'planner');
            $service = new WorkflowHumanDecisionService($root);
            try {
                $service->requestContractChanges('UI-19', 'lars', 2, 'Narrow the scope');
                self::fail('A stale revision must not receive a change request.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('revision changed', $exception->getMessage());
            }

            $requested = $service->requestContractChanges('UI-19', 'lars', 1, 'Narrow the scope', recordedBy: 'agent-ui');

            self::assertSame(TaskContract::REJECTED, $requested->status);
            $stored = $contracts->load('UI-19');
            self::assertSame(TaskContract::CHANGE_REQUEST, $stored->rejectionKind);
            self::assertSame('lars', $stored->rejectedBy);
            self::assertSame('Narrow the scope', $stored->rejectionReason);
            self::assertSame('agent-ui', $stored->recordedBy);
            self::assertSame([], $service->availableActions('UI-19')->actions);
            try {
                $service->requestContractChanges('UI-19', 'lars', 1, 'Again');
                self::fail('An ended revision cannot receive another change request.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('A change request is not a currently available human action', $exception->getMessage());
            }
            self::assertSame(TaskContract::REJECTION, $service->rejectContract(
                'UI-19',
                'lars',
                $contracts->revise('UI-19', 'Revised goal', ['src/Foo.php'], [], ['php -l src/Foo.php'], 'planner')->revision,
                'Still wrong',
            )->rejectionKind);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testCliRejectionRoutesToRevision(): void
    {
        $root = $this->root('reject-cli');
        try {
            (new TaskContractStore($root))->create('UI-10', 'Goal', ['src/Foo.php'], [], ['php -l src/Foo.php'], 'planner');
            [$exit, , $error] = $this->invokeCli($root, ['workflow', 'reject', 'UI-10', '--revision', '1', '--by', 'lars', '--reason', 'Scope needs revision']);
            self::assertSame(0, $exit, is_string($error) ? $error : '');
            [$status, $output] = $this->invokeCli($root, ['workflow', 'status', 'UI-10', '--details', '--format=json']);
            self::assertSame(0, $status);
            self::assertIsString($output);
            $projection = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('rejected', $projection['manifest']['references']['contract']['state']);
            self::assertSame('Scope needs revision', $projection['manifest']['references']['contract']['rejection_reason']);
            self::assertStringContainsString('workflow plan UI-10 --supersede', $projection['policy']['next_action']);
            [$replay] = $this->invokeCli($root, ['workflow', 'reject', 'UI-10', '--revision', '1', '--by', 'lars', '--reason', 'Scope needs revision']);
            self::assertSame(1, $replay);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testConcurrentApprovalAndRejectionCannotBothSucceed(): void
    {
        $root = $this->root('decision-race');
        try {
            $contracts = new TaskContractStore($root);
            $contracts->create('UI-11', 'Goal', ['src/Foo.php'], [], ['php -l src/Foo.php'], 'planner');
            $binary = dirname(__DIR__) . '/bin/agent-loop';
            $commands = [
                [PHP_BINARY, $binary, 'workflow', 'approve', 'UI-11', '--revision', '1', '--by', 'alice'],
                [PHP_BINARY, $binary, 'workflow', 'reject', 'UI-11', '--revision', '1', '--by', 'bob', '--reason', 'Change scope'],
            ];
            $processes = [];
            foreach ($commands as $command) {
                $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
                self::assertIsResource($process);
                fclose($pipes[0]);
                $processes[] = [$process, $pipes];
            }
            $exits = [];
            foreach ($processes as [$process, $pipes]) {
                stream_get_contents($pipes[1]);
                stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $exits[] = proc_close($process);
            }
            sort($exits);
            self::assertSame([0, 1], $exits);
            self::assertContains($contracts->load('UI-11')->status, [TaskContract::APPROVED, TaskContract::REJECTED]);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testChangedHeadInvalidatesReviewedContractDecision(): void
    {
        $root = $this->root('decision-head');
        try {
            $git = 'git -C ' . escapeshellarg($root);
            exec("$git init -q && $git config user.email test@example.invalid && $git config user.name Tester && $git commit --allow-empty -qm first", $output, $exit);
            self::assertSame(0, $exit);
            $head = trim((string) shell_exec("$git rev-parse HEAD"));
            $contracts = new TaskContractStore($root);
            $contracts->create('UI-12', 'Goal', ['src/Foo.php'], [], ['php -l src/Foo.php'], 'planner');
            exec("$git commit --allow-empty -qm second", $output, $exit);
            self::assertSame(0, $exit);
            [$approveExit] = $this->invokeCli($root, ['workflow', 'approve', 'UI-12', '--revision', '1', '--by', 'lars', '--head', $head]);
            [$rejectExit] = $this->invokeCli($root, ['workflow', 'reject', 'UI-12', '--revision', '1', '--by', 'lars', '--reason', 'Change scope', '--head', $head]);
            self::assertSame(1, $approveExit);
            self::assertSame(1, $rejectExit);
            $service = new WorkflowHumanDecisionService($root);
            foreach (['approve', 'reject'] as $action) {
                try {
                    if ($action === 'approve') {
                        $service->approveContract('UI-12', 'lars', 1, $head);
                    } else {
                        $service->rejectContract('UI-12', 'lars', 1, 'Change scope', $head);
                    }
                    self::fail('A stale HEAD must prevent either Contract decision.');
                } catch (RuntimeException $exception) {
                    self::assertStringContainsString('HEAD changed', $exception->getMessage());
                }
            }
            self::assertSame(TaskContract::CANDIDATE, $contracts->load('UI-12')->status);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testApproveContractWithMatchingExpectedRevisionSucceeds(): void
    {
        $root = $this->root('approve-revision-match');

        try {
            $contracts = new TaskContractStore($root);
            $contracts->create(
                'UI-2',
                'Expose the human decision boundary.',
                ['src/Foo.php'],
                [],
                ['vendor/bin/phpunit'],
                'planner',
            );
            $service = new WorkflowHumanDecisionService($root);

            $approved = $service->approveContract('UI-2', 'lars', 1);

            self::assertSame(TaskContract::APPROVED, $approved->status);
            self::assertSame(1, $approved->revision);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testApproveContractRefusesStaleExpectedRevision(): void
    {
        $root = $this->root('approve-revision-stale');

        try {
            $contracts = new TaskContractStore($root);
            $contracts->create(
                'UI-3',
                'Expose the human decision boundary.',
                ['src/Foo.php'],
                [],
                ['vendor/bin/phpunit'],
                'planner',
            );
            $contracts->revise(
                'UI-3',
                'Expose the human decision boundary (revised).',
                ['src/Foo.php'],
                [],
                ['vendor/bin/phpunit'],
                'planner',
            );
            $service = new WorkflowHumanDecisionService($root);

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Contract revision changed since it was reviewed');

            // The caller reviewed revision 1, but the Contract moved on to revision 2.
            $service->approveContract('UI-3', 'lars', 1);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testProjectsNoHumanActionForMissingContract(): void
    {
        $root = $this->root('missing');

        try {
            self::assertSame([], (new WorkflowHumanDecisionService($root))->availableActions('UI-1')->actions);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testRejectsInvalidReviewIdentityBeforeLookingForRunState(): void
    {
        $root = $this->root('review-digest');

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('sha256:<64 lowercase hex>');

            (new WorkflowHumanDecisionService($root))->acknowledgeReview('UI-1', 'not-a-digest', 'lars');
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testAttentionResolutionRefusesReservedStandingActorBeforeLookingForRunState(): void
    {
        $root = $this->root('attention-standing-actor');

        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('standing:');

            (new WorkflowHumanDecisionService($root))->resolveAttention('UI-1', 'attention-1', '  standing:forged ');
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testApprovalOwnerRefusesReservedStandingActorWithoutPersistingApproval(): void
    {
        $root = $this->root('standing-actor');

        try {
            $contracts = new TaskContractStore($root);
            $contracts->create(
                'STANDING-OWNER',
                'An actor string cannot impersonate a standing grant.',
                ['src/Foo.php'],
                [],
                ['vendor/bin/phpunit'],
                'planner',
            );

            try {
                $contracts->approve('STANDING-OWNER', '  standing:forged ', 1);
                self::fail('The owner must refuse the reserved standing actor.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('standing:', $exception->getMessage());
            }

            self::assertSame(TaskContract::CANDIDATE, $contracts->load('STANDING-OWNER')->status);
            self::assertNull($contracts->load('STANDING-OWNER')->approvedBy);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testHumanDecisionServiceCannotBypassTheApprovalOwner(): void
    {
        $root = $this->root('standing-service');

        try {
            $contracts = new TaskContractStore($root);
            $contracts->create(
                'STANDING-SERVICE',
                'Human adapters must not reinterpret reserved actor identity.',
                ['src/Foo.php'],
                [],
                ['vendor/bin/phpunit'],
                'planner',
            );

            try {
                (new WorkflowHumanDecisionService($root))->approveContract('STANDING-SERVICE', 'standing:forged', 1);
                self::fail('The human decision adapter must not bypass the owner.');
            } catch (RuntimeException $exception) {
                self::assertStringContainsString('standing:', $exception->getMessage());
            }

            self::assertSame(TaskContract::CANDIDATE, $contracts->load('STANDING-SERVICE')->status);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testHistoricalReservedStandingApprovalFailsClosedAndCanBeReplacedByRevision(): void
    {
        $root = $this->root('legacy-standing-contract');

        try {
            $contracts = new TaskContractStore($root);
            $candidate = $contracts->create(
                'STANDING-LEGACY-CONTRACT',
                'A persisted pseudo-actor must not remain approved after the reservation is enforced.',
                ['src/Foo.php'],
                [],
                ['vendor/bin/phpunit'],
                'planner',
            );
            $artifact = json_decode((string) file_get_contents($candidate->path), true, 512, JSON_THROW_ON_ERROR);
            $artifact['status'] = TaskContract::APPROVED;
            $artifact['approved_by'] = 'standing:legacy-spoof';
            $artifact['approved_at'] = '2026-10-31T12:00:00+00:00';
            self::assertNotFalse(file_put_contents(
                $candidate->path,
                json_encode($artifact, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n",
            ));

            $legacy = $contracts->load($candidate->taskId);
            self::assertSame(TaskContract::SUPERSEDED, $legacy->status);
            self::assertSame('standing:legacy-spoof', $legacy->approvedBy);

            $revised = $contracts->revise(
                $candidate->taskId,
                'Re-review the Contract after invalidating its pseudo-actor approval.',
                $candidate->scope,
                $candidate->nonGoals,
                $candidate->validation,
                'planner',
            );
            self::assertSame(TaskContract::CANDIDATE, $revised->status);
            self::assertSame(2, $revised->revision);

            $history = $contracts->supersededRevisions($candidate->taskId);
            self::assertCount(1, $history);
            self::assertSame(TaskContract::SUPERSEDED, $history[0]->status);
            self::assertSame('standing:legacy-spoof', $history[0]->approvedBy);

            $approved = $contracts->approve($candidate->taskId, 'lars', $revised->revision);
            self::assertSame(TaskContract::APPROVED, $approved->status);
            self::assertSame('lars', $approved->approvedBy);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testReviewAcknowledgementThroughTheEmbeddingApiKeepsItsRecorder(): void
    {
        $root = $this->root('ack-recorder');

        try {
            [, , $sha256] = $this->governedRunWithReview($root, 'ok');

            (new WorkflowHumanDecisionService($root))->acknowledgeReview('ABC-123', $sha256, 'lars', 'agent-ui');

            $acknowledgement = (new ReviewAcknowledgementStore($root))->find('ABC-123');
            self::assertNotNull($acknowledgement);
            self::assertSame(['lars', 'agent-ui'], [$acknowledgement->acknowledgedBy, $acknowledgement->recordedBy]);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testARecordedJudgmentIsNoLongerOfferedAndADirectRepeatIsRefusedBeforeAnythingIsWritten(): void
    {
        $root = $this->root('judgment-repeat');

        try {
            [, , $sha256] = $this->governedRunWithReview($root, 'ok');
            $service = new WorkflowHumanDecisionService($root);
            $service->acknowledgeReview('ABC-123', $sha256, 'lars', 'agent-ui');
            $service->recordLearning('ABC-123', 'no_durable_learning', 'lars', null);
            self::assertSame([], $service->availableActions('ABC-123')->actions, 'both judgments are recorded');
            $before = $this->workspaceDigests($root);

            // The service records only a pending judgment; `finish` answers its own reruns.
            foreach ([['lars', 'agent-ui'], ['mia', null]] as [$actor, $recorder]) {
                try {
                    $service->acknowledgeReview('ABC-123', $sha256, $actor, $recorder);
                    self::fail('A recorded acknowledgement is not pending: ' . $actor);
                } catch (RuntimeException $exception) {
                    self::assertSame('Review acknowledgement is not available for that exact current report.', $exception->getMessage());
                }
            }
            foreach (['no_durable_learning', 'follow_up_required'] as $decision) {
                try {
                    $service->recordLearning('ABC-123', $decision, 'lars', null, followUpRef: $decision === 'follow_up_required' ? 'GH-1' : null);
                    self::fail('A recorded Learning decision is not pending: ' . $decision);
                } catch (RuntimeException $exception) {
                    self::assertSame('Learning disposition is not a currently available human action.', $exception->getMessage());
                }
            }
            self::assertSame($before, $this->workspaceDigests($root), 'A refused repeat writes nothing.');
        } finally {
            $this->removeDirectory($root);
        }
    }

    /** PR #1490 review: a repeat with inline Finding inputs created its Findings before the Learning store refused it. */
    public function testARepeatedLearningDecisionWithFindingInputsCreatesNoFinding(): void
    {
        $root = $this->root('learning-repeat-findings');

        try {
            [$run, , $sha256] = $this->governedRunWithReview($root, 'ok');
            $service = new WorkflowHumanDecisionService($root);
            $service->acknowledgeReview('ABC-123', $sha256, 'lars');
            $learningRoot = $root . '/.agent-loop/learning';
            $input = new FinishFindingInput(
                'A repeated Learning decision carries inline Finding inputs.',
                'The repeat is refused before any Finding is created.',
                'recordLearning() refuses a recorded decision before it creates Findings.',
                'high',
                'public',
            );
            $service->recordLearning('ABC-123', 'findings_recorded', 'lars', null, [$input]);
            self::assertCount(1, (new FindingRepository())->loadValidated($learningRoot));
            $before = $this->workspaceDigests($root);

            $refusal = null;
            try {
                $service->recordLearning('ABC-123', 'findings_recorded', 'lars', null, [$input]);
            } catch (RuntimeException $exception) {
                $refusal = $exception->getMessage();
            }
            self::assertCount(1, (new FindingRepository())->loadValidated($learningRoot), 'No duplicate Finding is created.');
            self::assertSame('Learning disposition is not a currently available human action.', $refusal);
            self::assertSame($before, $this->workspaceDigests($root), 'The refused repeat writes nothing.');
            self::assertNotNull((new RunLearningDecisionStore($learningRoot))->find($run->runId));
        } finally {
            $this->removeDirectory($root);
        }
    }

    /**
     * #1482 (found by the lifecycle matrix): an approved follow-up revision whose only Run is the closed Run of the
     * earlier revision offered a Learning decision that recordLearning() then refused, because both judgments need
     * the current revision's own Run. Nothing is offered until enter prepares that Run.
     */
    public function testAFollowUpRevisionWithoutItsOwnRunOffersNoJudgment(): void
    {
        $fixture = LifecycleCellFixture::build('closed older/approved follow-up');
        try {
            $service = new WorkflowHumanDecisionService($fixture->root);
            self::assertSame([], $service->availableActions(LifecycleCellFixture::TASK)->actions);
            $before = $fixture->snapshot();
            try {
                $service->recordLearning(LifecycleCellFixture::TASK, 'no_durable_learning', 'lars', 'Nothing reusable.');
                $refusal = null;
            } catch (RuntimeException $exception) {
                $refusal = $exception->getMessage();
            }
            self::assertNotNull($refusal, 'the owner refuses what it does not offer');
            self::assertSame($before, $fixture->snapshot());
        } finally {
            $fixture->remove();
        }
    }

    /**
     * PR #1490 review: the repeat path let a closed Run pass the gate and reach the acknowledgement store. A closed Run
     * is frozen: it offers no judgment and takes no acknowledgement, not even the one it closed with.
     */
    public function testAClosedRunTakesNoFurtherAcknowledgement(): void
    {
        $root = $this->root('closed-run-ack');

        try {
            [, , $sha256] = $this->governedRunWithReview($root, 'ok');
            $service = new WorkflowHumanDecisionService($root);
            $service->acknowledgeReview('ABC-123', $sha256, 'lars');
            $service->recordLearning('ABC-123', 'no_durable_learning', 'lars', null);
            self::assertSame('closed', (new WorkflowCloseCommand($root))->close('ABC-123', null, null)['outcome']);
            $manifest = (new RunManifestProjector($root))->project('ABC-123');
            self::assertSame(['complete', 'ok'], [$manifest->state, $manifest->references['review']['state'] ?? null]);
            self::assertSame([], $service->availableActions('ABC-123')->actions, 'A closed Run offers no judgment.');
            $before = $this->workspaceDigests($root);

            foreach (['lars', 'mia'] as $actor) {
                try {
                    $service->acknowledgeReview('ABC-123', $sha256, $actor);
                    self::fail('A closed Run takes no acknowledgement: ' . $actor);
                } catch (RuntimeException $exception) {
                    self::assertSame('Review acknowledgement is not available for that exact current report.', $exception->getMessage());
                }
            }
            self::assertSame($before, $this->workspaceDigests($root), 'Nothing is recorded or archived for the closed Run.');
        } finally {
            $this->removeDirectory($root);
        }
    }

    /**
     * The legacy-binding repair applies to open Runs only: a closed Run whose Learning decision carries no evidence
     * binding keeps the decision it concluded with. Neither the service nor `finish --finding` records another one.
     */
    public function testAClosedRunKeepsItsLegacyUnboundLearningDecision(): void
    {
        $this->assertClosedRunKeepsItsLegacyUnboundLearningDecision('closed-run-legacy-learning', false);
    }

    /**
     * A blocking disagreement after close (here a changed Contract file) projects the closed Run as `blocked`
     * instead of `complete`; its own verification receipt still marks it closed, so it keeps its decision.
     */
    public function testABlockedClosedRunKeepsItsLegacyUnboundLearningDecision(): void
    {
        $this->assertClosedRunKeepsItsLegacyUnboundLearningDecision('blocked-closed-run-legacy-learning', true);
    }

    /** A retired Run keeps the legacy unbound decision it concluded with, as a closed one does. */
    public function testARetiredRunKeepsItsLegacyUnboundLearningDecision(): void
    {
        $root = $this->root('retired-run-legacy-learning');

        try {
            [$run, , $sha256] = $this->governedRunWithReview($root, 'ok');
            $service = new WorkflowHumanDecisionService($root);
            $service->acknowledgeReview('ABC-123', $sha256, 'lars');
            $store = new RunLearningDecisionStore($root . '/.agent-loop/learning');
            self::assertNull($store->record($run->runId, RunLearningDecisionStatus::NO_DURABLE_LEARNING, 'lars')->contractRevision);
            $service->retireRun('ABC-123', 'abandoned', 'Given up before close.', 'lars');
            self::assertNotContains(WorkflowHumanDecisionProjection::RECORD_LEARNING, $service->availableActions('ABC-123')->actions);
            $before = $this->workspaceDigests($root);

            $refusal = null;
            try {
                $service->recordLearning('ABC-123', 'no_durable_learning', 'mallory', 'Rewrite the retired Run.');
            } catch (RuntimeException $exception) {
                $refusal = $exception->getMessage();
            }
            self::assertSame('Learning disposition is not a currently available human action.', $refusal, 'A retired Run takes no Learning decision.');
            self::assertSame($before, $this->workspaceDigests($root), 'Nothing is recorded or archived for the retired Run.');
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testLearningThroughTheEmbeddingApiRecordsExistingFindingIdsWithoutAReason(): void
    {
        $root = $this->root('learning-finding-ids');

        try {
            [$run, $session, $sha256] = $this->governedRunWithReview($root, 'ok');
            $service = new WorkflowHumanDecisionService($root);
            $service->acknowledgeReview('ABC-123', $sha256, 'lars');
            $finding = (new FindingCreator())->createValidated(
                root: $root . '/.agent-loop/learning',
                taskId: 'ABC-123',
                session: $session->id,
                createdBy: 'lars',
                scope: ['src/Foo.php'],
                observation: 'An embedding host links an existing Finding.',
                evidence: [['type' => 'runtime_observation', 'summary' => 'Fixture evidence.']],
                hypothesis: 'Existing Finding ids reach the Learning decision.',
                validatedConclusion: 'recordLearning forwards existing Finding ids.',
                confidence: 'high',
                sensitivity: 'public',
            );

            $service->recordLearning('ABC-123', 'findings_recorded', 'lars', null, findingIds: [$finding->finding->id]);

            $decision = (new RunLearningDecisionStore($root . '/.agent-loop/learning'))->find($run->runId);
            self::assertNotNull($decision);
            self::assertSame([$finding->finding->id], $decision->findingIds);
            self::assertNull($decision->reason);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testAcceptedRiskClosesTheRunWithAWaivableBlockerAndIsIdempotentOnceClosed(): void
    {
        $root = $this->root('accept-risk');

        try {
            $this->readyToClose($root);
            // A broken cross-package verifier is a waivable gate failure.
            mkdir($root . '/.agent-loop/tasks', 0o775, true);
            file_put_contents($root . '/.agent-loop/tasks/ABC-123.md', '');
            $service = new WorkflowHumanDecisionService($root);

            $receipt = $service->acceptRiskAndClose('ABC-123', ' Manual review. ', 'lars');

            self::assertSame('accepted_risk', $receipt->verdict);
            self::assertSame($receipt->path, (new RunVerificationReceiptStore($root))->find('ABC-123')?->path);
            $risk = (string) file_get_contents($root . '/.agent-loop/risks/ABC-123.accepted-risk.md');
            self::assertStringContainsString('Manual review.', $risk);
            self::assertStringContainsString('lars', $risk);

            $again = $service->acceptRiskAndClose('ABC-123', 'Another reason.', 'lars');
            self::assertSame([$receipt->path, $receipt->verifiedAt, 'accepted_risk'], [$again->path, $again->verifiedAt, $again->verdict], 'A closed Run answers with its existing receipt.');
            self::assertSame($risk, file_get_contents($root . '/.agent-loop/risks/ABC-123.accepted-risk.md'));
        } finally {
            $this->removeDirectory($root);
        }
    }

    /** #1406: the board result of the close reaches the caller; a refused card leaves the Run closed. */
    public function testAcceptedRiskReturnsTheBoardWarningOfTheClose(): void
    {
        $root = $this->root('accept-risk-board');

        try {
            $this->readyToClose($root);
            mkdir($root . '/.agent-loop/tasks', 0o775, true);
            file_put_contents($root . '/.agent-loop/tasks/ABC-123.md', '');
            mkdir($root . '/.agent-loop/todo/cards', 0o775, true);
            file_put_contents($root . '/.agent-loop/todo/kanban.config.json', json_encode([
                'projectPrefix' => 'ABC',
                'cardDirectory' => 'todo/cards',
                'archiveDirectory' => 'todo/archive',
            ], JSON_THROW_ON_ERROR) . "\n");
            $card = "# ABC-123: Hold the card\n\n- **Ticket:** ABC-123\n- **Lane:** DOING\n- **Status:** Selected\n"
                . '- **Claim:** someone-else|claimed=2026-12-01T12:00:00+00:00|expires=-|rev=' . str_repeat('0', 64) . "\n";
            file_put_contents($root . '/.agent-loop/todo/cards/ABC-123.md', $card);
            $service = new WorkflowHumanDecisionService($root);

            $result = $service->acceptRiskAndCloseWithBoard('ABC-123', 'Manual review.', 'lars');

            self::assertSame('accepted_risk', $result->receipt->verdict);
            self::assertSame($result->receipt->path, (new RunVerificationReceiptStore($root))->find('ABC-123')?->path, 'the Run closed');
            self::assertNotNull($result->board);
            self::assertFalse($result->board->mutated);
            self::assertStringContainsString('someone-else', (string) $result->board->warning);
            self::assertSame('agent-loop board card archive ABC-123 --disposition=completed', $result->board->repairAction);
            self::assertSame($card, file_get_contents($root . '/.agent-loop/todo/cards/ABC-123.md'), 'the claim is left exactly as it was');
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testCliRiskAcceptanceThroughTheSharedCloseFlowStillReportsItsProgressInOrder(): void
    {
        $root = $this->root('accept-risk-cli');

        try {
            $this->readyToClose($root);
            mkdir($root . '/.agent-loop/tasks', 0o775, true);
            file_put_contents($root . '/.agent-loop/tasks/ABC-123.md', '');

            [$exit, $out, $err] = $this->invokeCli($root, ['workflow', 'close', 'ABC-123', '--status', 'done', '--accept-risk', 'Manual review.', '--accept-risk-by', 'lars']);

            self::assertSame(0, $exit, (string) $err);
            $lines = array_values(array_filter(
                explode("\n", (string) $out),
                static fn (string $line): bool => str_starts_with($line, '[FAIL] verify') || str_starts_with($line, '[WARN]') || str_starts_with($line, '[OK] workflow close'),
            ));
            self::assertSame([
                '[FAIL] verify: agent-loop verify failed',
                '[WARN] workflow close: accepted risk recorded at .agent-loop/risks/ABC-123.accepted-risk.md',
                '[OK] workflow close: durable verification receipt persisted at ' . $root . '/.agent-loop/runs/ABC-123/verification.json',
                '[OK] workflow close: disposable Session marked done',
                '[OK] workflow close: final Run projection is complete at .agent-loop/runs/ABC-123/manifest.json',
            ], $lines);
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testAcceptedRiskCannotWaiveANonWaivableFailure(): void
    {
        $root = $this->root('accept-risk-binding');

        try {
            $this->readyToClose($root);
            $contracts = new TaskContractStore($root);
            $current = $contracts->load('ABC-123');
            $contracts->revise('ABC-123', $current->goal . ' revised', $current->scope, $current->nonGoals, $current->validation, 'lars');
            $contracts->approve('ABC-123', 'lars', 2);

            try {
                (new WorkflowHumanDecisionService($root))->acceptRiskAndClose('ABC-123', 'Manual review.', 'lars');
                self::fail('A stale Contract binding must not be accepted as risk.');
            } catch (RuntimeException $exception) {
                self::assertSame('accepted risk cannot waive Contract binding; session was not closed.', $exception->getMessage());
            }
            self::assertFileDoesNotExist($root . '/.agent-loop/risks/ABC-123.accepted-risk.md');
            self::assertNull((new RunVerificationReceiptStore($root))->find('ABC-123'));

            [$exit, $out] = $this->invokeCli($root, ['workflow', 'close', 'ABC-123', '--status', 'done', '--accept-risk', 'Manual review.', '--accept-risk-by', 'lars', '--format=json']);
            $cli = json_decode((string) $out, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([1, $exception->getMessage()], [$exit, $cli['error'] ?? null], 'The service refuses with the CLI\'s message.');
            self::assertFileDoesNotExist($root . '/.agent-loop/risks/ABC-123.accepted-risk.md');
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testAcceptedRiskRequiresAReasonAndANamedActor(): void
    {
        $root = $this->root('accept-risk-blank');

        try {
            foreach ([[' ', 'lars'], ['Manual review.', ' ']] as [$reason, $actor]) {
                try {
                    (new WorkflowHumanDecisionService($root))->acceptRiskAndClose('ABC-123', $reason, $actor);
                    self::fail('A blank reason or actor must be refused.');
                } catch (RuntimeException $exception) {
                    self::assertSame('Risk acceptance requires a non-empty reason and a named actor.', $exception->getMessage());
                }
            }
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testLearningWithAnInvalidFindingIdCreatesNoFindingFromItsInputs(): void
    {
        $root = $this->root('learning-invalid-id');

        try {
            [$run, $session, $sha256] = $this->governedRunWithReview($root, 'ok');
            $service = new WorkflowHumanDecisionService($root);
            $service->acknowledgeReview('ABC-123', $sha256, 'lars');
            $learningRoot = $root . '/.agent-loop/learning';
            $input = new FinishFindingInput(
                'An embedding host records a new Finding with existing ids.',
                'Supplied ids are checked before any Finding is created.',
                'record() refuses an invalid id before it creates a Finding.',
                'high',
                'public',
            );

            try {
                $service->recordLearning('ABC-123', 'findings_recorded', 'lars', null, [$input], findingIds: ['finding.2026-01-01.000000']);
                self::fail('A nonexistent Finding id must be refused.');
            } catch (RuntimeException $exception) {
                self::assertSame('Finish finding id is not a validated Finding in the active Learning root: finding.2026-01-01.000000.', $exception->getMessage());
            }
            self::assertSame([], (new FindingRepository())->loadValidated($learningRoot), 'No Finding is created from the inputs.');
            $decisions = new RunLearningDecisionStore($learningRoot);
            self::assertNull($decisions->find($run->runId), 'No Learning decision is recorded.');

            $existing = (new FindingCreator())->createValidated(
                root: $learningRoot,
                taskId: 'ABC-123',
                session: $session->id,
                createdBy: 'lars',
                scope: ['src/Foo.php'],
                observation: 'An existing Finding of this Run.',
                evidence: [['type' => 'runtime_observation', 'summary' => 'Fixture evidence.']],
                hypothesis: 'Existing ids and new inputs record together.',
                validatedConclusion: 'record() links both.',
                confidence: 'high',
                sensitivity: 'public',
            )->finding->id;

            $service->recordLearning('ABC-123', 'findings_recorded', 'lars', null, [$input], findingIds: [$existing]);

            $decision = (new RunLearningDecisionStore($learningRoot))->find($run->runId);
            self::assertNotNull($decision);
            $findings = (new FindingRepository())->loadValidated($learningRoot);
            self::assertCount(2, $findings);
            $created = array_values(array_diff(array_keys($findings), [$existing]));
            self::assertCount(1, $created);
            self::assertSame($input->observation, $findings[$created[0]]->observation);
            $expected = [$existing, $created[0]];
            sort($expected);
            $recorded = $decision->findingIds;
            sort($recorded);
            self::assertSame($expected, $recorded, 'The existing and the created Finding are recorded together.');
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testLearningFromFindingInputsStillRefusesAnInvalidValidatedFindingInTheRoot(): void
    {
        $root = $this->root('learning-corrupt-root');

        try {
            [$run, $session, $sha256] = $this->governedRunWithReview($root, 'ok');
            $service = new WorkflowHumanDecisionService($root);
            $service->acknowledgeReview('ABC-123', $sha256, 'lars');
            $learningRoot = $root . '/.agent-loop/learning';
            $corrupt = (new FindingCreator())->createValidated(
                root: $learningRoot,
                taskId: 'ABC-123',
                session: $session->id,
                createdBy: 'lars',
                scope: ['src/Foo.php'],
                observation: 'A Finding whose evidence is later removed.',
                evidence: [['type' => 'runtime_observation', 'summary' => 'Fixture evidence.']],
                hypothesis: 'An invalid validated Finding still fails the Learning root.',
                validatedConclusion: 'record() validates the root after creating Findings.',
                confidence: 'high',
                sensitivity: 'public',
            )->path;
            $record = json_decode((string) file_get_contents($corrupt), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($record);
            $record['evidence'] = [];
            file_put_contents($corrupt, json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $input = new FinishFindingInput(
                'Inputs alone reach the Learning root.',
                'The whole root is still validated.',
                'record() refuses a root with an invalid validated Finding.',
                'high',
                'public',
            );

            try {
                $service->recordLearning('ABC-123', 'findings_recorded', 'lars', null, [$input]);
                self::fail('An invalid validated Finding in the Learning root must be refused.');
            } catch (ValidationException $exception) {
                self::assertStringContainsString('finding requires evidence', $exception->getMessage());
            }
            $decisions = new RunLearningDecisionStore($learningRoot);
            self::assertNull($decisions->find($run->runId), 'No Learning decision is recorded.');
        } finally {
            $this->removeDirectory($root);
        }
    }

    public function testCloseRefusesABlankRiskReasonBeforeWritingAndKeepsANonBlankReasonUnchanged(): void
    {
        $root = $this->root('close-blank-reason');

        try {
            $this->readyToClose($root);
            mkdir($root . '/.agent-loop/tasks', 0o775, true);
            file_put_contents($root . '/.agent-loop/tasks/ABC-123.md', '');
            $before = $this->workspaceDigests($root);
            $close = new WorkflowCloseCommand($root);
            $reported = [];
            $report = static function (string $line) use (&$reported): void {
                $reported[] = $line;
            };

            foreach (['', " \t\n"] as $blank) {
                try {
                    $close->close('ABC-123', $blank, 'lars', $report);
                    self::fail('A blank accept-risk reason must be refused.');
                } catch (RuntimeException $exception) {
                    self::assertSame('Risk acceptance requires a non-empty reason.', $exception->getMessage());
                }
            }
            self::assertSame([], $reported);
            self::assertSame($before, $this->workspaceDigests($root), 'A refused blank reason writes nothing.');

            $result = $close->close('ABC-123', ' Manual review. ', 'lars');

            self::assertSame(['closed', true], [$result['outcome'], $result['accepted_risk'] ?? null]);
            self::assertStringContainsString("Reason:  Manual review. \n", (string) file_get_contents($root . '/.agent-loop/risks/ABC-123.accepted-risk.md'));
        } finally {
            $this->removeDirectory($root);
        }
    }

    private function assertClosedRunKeepsItsLegacyUnboundLearningDecision(string $suffix, bool $tamperContract): void
    {
        $root = $this->root($suffix);

        try {
            [$run, $session, $sha256] = $this->governedRunWithReview($root, 'ok');
            $service = new WorkflowHumanDecisionService($root);
            $service->acknowledgeReview('ABC-123', $sha256, 'lars');
            $finding = (new FindingCreator())->createValidated(
                root: $root . '/.agent-loop/learning',
                taskId: 'ABC-123',
                session: $session->id,
                createdBy: 'lars',
                scope: ['src/Foo.php'],
                observation: 'A Finding that a rerun after close would link.',
                evidence: [['type' => 'runtime_observation', 'summary' => 'Fixture evidence.']],
                hypothesis: 'A closed Run keeps its Learning decision.',
                validatedConclusion: 'finish --finding records nothing for a closed Run.',
                confidence: 'high',
                sensitivity: 'public',
            )->finding->id;
            $service->recordLearning('ABC-123', 'no_durable_learning', 'lars', null);
            self::assertSame('closed', (new WorkflowCloseCommand($root))->close('ABC-123', null, null)['outcome']);

            // A decision written before GH-1252 carried no evidence binding.
            $path = (new RunLearningDecisionStore($root . '/.agent-loop/learning'))->path($run->runId);
            $decision = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decision);
            foreach (['contract_revision', 'implementation_snapshot', 'validation_evidence_sha256', 'review_evidence_sha256'] as $key) {
                $decision[$key] = null;
            }
            file_put_contents($path, json_encode($decision, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
            if ($tamperContract) {
                $contract = (new TaskContractStore($root))->load('ABC-123');
                file_put_contents($contract->path, file_get_contents($contract->path) . "\n");
            }
            $legacy = (new RunLearningDecisionStore($root . '/.agent-loop/learning'))->find($run->runId);
            self::assertNotNull($legacy);
            self::assertNull($legacy->contractRevision);
            self::assertNull($legacy->implementationSnapshot);

            $manifest = (new RunManifestProjector($root))->project('ABC-123');
            self::assertSame([$tamperContract ? 'blocked' : 'complete', 'decided'], [$manifest->state, $manifest->references['learning']['state'] ?? null]);
            self::assertSame($tamperContract, in_array('run.contract_digest_mismatch', array_column($manifest->disagreements, 'code'), true));
            self::assertSame([], $service->availableActions('ABC-123')->actions, 'A closed Run offers no judgment.');
            $before = $this->workspaceDigests($root);

            $refusal = null;
            try {
                $service->recordLearning('ABC-123', 'no_durable_learning', 'mallory', 'Rewrite the closed Run.');
            } catch (RuntimeException $exception) {
                $refusal = $exception->getMessage();
            }
            self::assertSame('Learning disposition is not a currently available human action.', $refusal, 'A closed Run takes no Learning decision.');
            self::assertSame($before, $this->workspaceDigests($root), 'Nothing is recorded or archived for the closed Run.');

            // finish refreshes derived map caches; the Learning root is what must stay unchanged.
            $learning = $this->workspaceDigests($root . '/.agent-loop/learning');
            ob_start();
            try {
                (new HostFinishFindingIdAdapter($root))->run(['ABC-123', '--finding', $finding, '--by', 'mallory', '--format=json']);
            } finally {
                ob_end_clean();
            }
            self::assertSame($learning, $this->workspaceDigests($root . '/.agent-loop/learning'), 'finish --finding records nothing for the closed Run.');
        } finally {
            $this->removeDirectory($root);
        }
    }


    /** @return array<string, string> */
    private function workspaceDigests(string $root): array
    {
        $digests = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $digests[(string) $file] = (string) hash_file('sha256', (string) $file);
        }
        ksort($digests);

        return $digests;
    }

    /**
     * An approved Contract, its governed Run with passing validation, Recall meta and a review report
     * of the given status, not yet acknowledged.
     *
     * @return array{GovernedRun, Session, string}
     */
    private function governedRunWithReview(string $root, string $status): array
    {
        mkdir($root . '/src', 0o775, true);
        file_put_contents($root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        $contracts = new TaskContractStore($root);
        $contracts->create('ABC-123', 'Keep the task scope reviewable.', ['src/Foo.php'], [], ['vendor/bin/phpunit'], 'lars');
        $contract = $contracts->approve('ABC-123', 'lars', 1);
        $snapshot = ImplementationSnapshot::capture($root, $contract);
        $session = (new SessionStore())->create($root . '/.agent-loop/sessions', 'ABC-123', by: 'lars');
        $run = ManualProfileLifecycleFixture::run($root, $contract, $session, $root . '/.agent-loop/learning');
        (new ValidationEvidenceStore())->record($session, 1, 'vendor/bin/phpunit', ValidationStatus::PASSED, 0, 10, 'lars', implementationSnapshot: $snapshot->digest);

        $recall = $root . '/.agent-loop/recall/ABC-123';
        mkdir($recall . '/reviews', 0o775, true);
        file_put_contents($recall . '/meta.json', json_encode([
            'task_id' => 'ABC-123',
            'compilation_id' => 'compilation.abc.default',
            'selected_guidance' => [],
            'selected_constraints' => [],
            'output_hashes' => [],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($recall . '/reviews/ABC-123.blindspots.json', json_encode([
            'version' => 2,
            'task_id' => 'ABC-123',
            'status' => $status,
            'contract_revision' => 1,
            'implementation_snapshot' => $snapshot->digest,
            'findings' => [],
        ], JSON_THROW_ON_ERROR));
        $sha256 = (new WorkflowReviewReportReader($root))->read('ABC-123')['sha256'];
        self::assertIsString($sha256);

        return [$run, $session, $sha256];
    }

    /** A governed Run with acknowledged review and a Learning decision: ordinary close would pass. */
    private function readyToClose(string $root): void
    {
        [, , $sha256] = $this->governedRunWithReview($root, 'ok');
        $service = new WorkflowHumanDecisionService($root);
        $service->acknowledgeReview('ABC-123', $sha256, 'lars');
        $service->recordLearning('ABC-123', 'no_durable_learning', 'lars', 'Nothing reusable from this fixture.');
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string|false, string|false}
     */
    private function invokeCli(string $root, array $arguments): array
    {
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', ...$arguments], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $out, $err];
    }

    private function root(string $suffix): string
    {
        $root = sys_get_temp_dir() . '/agent-loop-human-decision-' . $suffix . '-' . bin2hex(random_bytes(6));
        if (!mkdir($root, 0o775, true) && !is_dir($root)) {
            throw new RuntimeException('Unable to create test root.');
        }

        return $root;
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $items = scandir($path);
        if (!is_array($items)) {
            throw new RuntimeException('Unable to scan test directory.');
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $child = $path . '/' . $item;
            if (is_dir($child)) {
                $this->removeDirectory($child);
                continue;
            }
            if (!unlink($child)) {
                throw new RuntimeException('Unable to remove test file.');
            }
        }
        if (!rmdir($path)) {
            throw new RuntimeException('Unable to remove test directory.');
        }
    }
}
