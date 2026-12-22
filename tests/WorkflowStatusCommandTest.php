<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLearning\RunLearningDecisionStatus;
use voku\AgentLearning\RunLearningDecisionStore;
use voku\AgentLoop\Run\GovernedRunStore;
use voku\AgentLoop\Run\RunManifestProjector;
use voku\AgentLoop\Run\RunManifestStore;
use voku\AgentLoop\Workflow\ImplementationSnapshot;
use voku\AgentLoop\Workflow\PostExecutionEvidenceBoundary;
use voku\AgentLoop\Workflow\ReviewAcknowledgementStore;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowReviewReportReader;
use voku\AgentLoop\Workflow\WorkflowStatusCommand;
use voku\AgentSession\SessionStore;
use voku\AgentSession\ValidationEvidenceStore;
use voku\AgentSession\ValidationStatus;
use voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture;

final class WorkflowStatusCommandTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-status-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0o775, true);
    }

    protected function tearDown(): void
    {
        $this->rm($this->root);
    }

    public function testStatusNamesDurableLifecycleWithoutWritingAnything(): void
    {
        $before = $this->files();

        [$exit, $out] = $this->statusOf('ABC-123');

        self::assertSame(0, $exit);
        self::assertStringContainsString('Policy:', $out);
        self::assertStringContainsString('Mutation:', $out);
        self::assertStringContainsString('Ordinary close:', $out);
        self::assertStringContainsString('Next kind:', $out);
        foreach ([
            'Board:',
            'Session:',
            'Contract:',
            'Approval:',
            'Map:',
            'Search index:',
            'Recall:',
            'Execution contract:',
            'Verification:',
            'Review:',
            'Learning:',
            'Outcome lineage:',
        ] as $stage) {
            self::assertStringContainsString($stage, $out);
        }
        self::assertStringNotContainsString('Work brief:', $out);
        self::assertStringContainsString('workflow plan ABC-123', $out);
        self::assertSame($before, $this->files(), 'status is read-only');
    }

    public function testStatusProjectsLifecyclePolicyResultForDeveloper(): void
    {
        [$exit, $output] = $this->statusOf('ABC-123', ['--details', '--format=json']);
        $status = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(0, $exit);
        self::assertSame('incomplete', $status['policy']['state'] ?? null);
        self::assertFalse($status['policy']['mutation_allowed'] ?? true);
        self::assertFalse($status['policy']['ordinary_close_allowed'] ?? true);
        self::assertSame('command_template', $status['policy']['next_action_kind'] ?? null);
        self::assertStringContainsString('workflow plan ABC-123', (string) ($status['policy']['next_action'] ?? ''));
        self::assertIsArray($status['policy']['blockers'] ?? null);
        self::assertSame($status['manifest']['state'] ?? null, $status['policy']['state'] ?? null);
    }

    public function testStatusWithJsonFlag(): void
    {
        [$exit, $output] = $this->statusOf('ABC-123', ['--details', '--json']);
        $status = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(0, $exit);
        self::assertSame('incomplete', $status['policy']['state'] ?? null);
        self::assertSame('ABC-123', $status['manifest']['task_id'] ?? null);
    }

    public function testStatusTextLabelsFollowTheProjectLanguageWhileValuesStayEnglish(): void
    {
        mkdir($this->root . '/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode(['prompting' => ['language' => 'de']], JSON_THROW_ON_ERROR));
        $contracts = new TaskContractStore($this->root);
        $contracts->create('ABC-123', 'Keep the task scope reviewable.', ['src/Foo.php'], [], ['vendor/bin/phpunit'], 'lars', acceptanceCriteria: ['The scope stays reviewable.']);
        $contracts->approve('ABC-123', 'lars', 1, recordedBy: 'claude');
        [$exit, $json] = $this->statusOf('ABC-123', ['--format=json']);
        self::assertSame(0, $exit);

        $out = $this->statusText('ABC-123');

        foreach (['Gesamt:', 'Ergebnis der Lifecycle-Policy', 'Abnahmekriterien:', 'Policy:', 'Normaler Abschluss:', 'Aktionsart:', 'Lifecycle:', 'Freigabe:', 'Suchindex:', 'Verifikation:', 'Nächster Schritt:'] as $label) {
            self::assertStringContainsString($label, $out);
        }
        self::assertStringContainsString('Revision 1 von lars, erfasst von "claude" (selbst angegeben, nicht geprüft)', $out);
        // A translated label keeps the value column where the English label puts it.
        self::assertMatchesRegularExpression('/^  Schreibzugriff: {5}(?:allowed|not_allowed)$/m', $out);
        self::assertMatchesRegularExpression('/^  Gesamt: {13}incomplete {13}Ergebnis der Lifecycle-Policy$/m', $out);
        self::assertStringNotContainsString('Ordinary close:', $out);
        // States, tokens and machine-readable output stay English.
        self::assertSame(json_decode($json, true, 512, JSON_THROW_ON_ERROR)['policy']['state'], 'incomplete');
        self::assertStringNotContainsString('Gesamt', $json);
    }

    public function testMixedCaseJsonFormatIsHonouredWhenTaskIdIsInvalid(): void
    {
        foreach ([['--format=JSON'], ['--format', ' JSON ']] as $options) {
            [$exit, $output] = $this->statusOf('bad/id', $options);
            $status = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

            self::assertSame(1, $exit);
            self::assertSame('error', $status['status'] ?? null);
            self::assertSame('bad/id', $status['task_id'] ?? null);
        }
    }

    public function testLastFormatOptionAlsoDeterminesTheErrorFormat(): void
    {
        foreach ([['--json', '--format=text'], ['--format=json', '--format', 'text']] as $options) {
            [$successExit, $successOutput] = $this->statusOf('ABC-123', $options);
            [$errorExit, $errorOutput] = $this->statusOf('bad/id', $options);

            self::assertSame(0, $successExit);
            self::assertStringContainsString('Task ABC-123', $successOutput);
            self::assertSame(1, $errorExit);
            self::assertSame('', $errorOutput, 'Text-mode errors must not emit a JSON document on stdout.');
        }

        [$exit, $output] = $this->statusOf('bad/id', ['--format=text', '--format=JSON']);
        self::assertSame(1, $exit);
        self::assertSame('error', json_decode($output, true, 512, JSON_THROW_ON_ERROR)['status']);

        [$exit, $output] = $this->statusOf('--all', ['--json', '--format=text', '--expect=blocked']);
        self::assertSame(1, $exit);
        self::assertSame('', $output);

        [$exit, $output] = $this->statusOf('--all', ['--format=text', '--format=JSON', '--expect=blocked']);
        self::assertSame(1, $exit);
        self::assertSame('project', json_decode($output, true, 512, JSON_THROW_ON_ERROR)['scope']);
    }

    public function testMixedCaseJsonFormatIsHonouredForAllTasksErrors(): void
    {
        [$exit, $output] = $this->statusOf('--all', ['--format=JSON', '--expect=blocked']);
        $status = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(1, $exit);
        self::assertSame('error', $status['status'] ?? null);
        self::assertSame('project', $status['scope'] ?? null);
    }

    public function testATaskIdThatIsNotUtf8GetsTheJsonErrorObject(): void
    {
        // Before #1406's fix the error path's json_encode threw, so the CLI ended in a PHP fatal with exit 255.
        [$exit, $output] = $this->statusOf("ABC-\xff", ['--format=json']);
        $status = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(1, $exit);
        self::assertSame(['workflow status', 'error'], [$status['command'] ?? null, $status['status'] ?? null]);
        self::assertSame("ABC-\u{FFFD}", $status['task_id'] ?? null);
        self::assertStringContainsString('Invalid workflow task id', (string) ($status['error'] ?? ''));
    }

    public function testExpectedStateMakesIncompleteHostDogfoodFailExecutable(): void
    {
        [$failedExit, $failedOutput] = $this->statusOf(
            'ABC-123',
            ['--details', '--format=json', '--expect=complete'],
        );
        $failed = json_decode($failedOutput, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(1, $failedExit);
        self::assertSame('incomplete', $failed['manifest']['state'] ?? null);

        [$matchedExit, $matchedOutput] = $this->statusOf(
            'ABC-123',
            ['--format', 'json', '--expect', 'incomplete'],
        );
        $matched = json_decode($matchedOutput, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(0, $matchedExit);
        self::assertSame('incomplete', $matched['state'] ?? null);
    }

    public function testUnknownExpectedStateFailsClosed(): void
    {
        [$exit] = $this->statusOf('ABC-123', ['--expect=done-ish']);

        self::assertSame(1, $exit);
    }

    public function testNextCommandFollowsOwnerArtifacts(): void
    {
        $contracts = new TaskContractStore($this->root);
        $contracts->create('ABC-123', 'Keep the task scope reviewable.', ['src/Foo.php'], [], ['vendor/bin/phpunit'], 'lars');
        self::assertStringContainsString('workflow approve ABC-123', $this->statusText('ABC-123'));

        $contract = $contracts->approve('ABC-123', 'lars', $contracts->load('ABC-123')->revision);
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Foo.php', "<?php\nfinal class Foo {}\n");
        $snapshot = ImplementationSnapshot::capture($this->root, $contract);
        $session = (new SessionStore())->create($this->root . '/.agent-loop/sessions', 'ABC-123', by: 'lars');
        $run = ManualProfileLifecycleFixture::run($this->root, $contract, $session, $this->root . '/.agent-loop/learning');
        $approved = $this->statusText('ABC-123');
        self::assertStringContainsString('Contract:', $approved);
        self::assertStringContainsString('revision 1', $approved);
        self::assertStringContainsString('revision 1 by lars', $approved);
        self::assertStringContainsString('agent-loop enter ABC-123', $approved);

        $this->writeRecall();
        self::assertStringContainsString('agent-loop finish ABC-123', $this->statusText('ABC-123'));

        (new ValidationEvidenceStore())->record(
            $session,
            $contract->revision,
            'vendor/bin/phpunit',
            ValidationStatus::PASSED,
            0,
            10,
            'lars',
            implementationSnapshot: $snapshot->digest,
        );
        self::assertStringContainsString('agent-loop finish ABC-123', $this->statusText('ABC-123'));

        mkdir($this->root . '/.agent-loop/recall/ABC-123/reviews', 0o775, true);
        file_put_contents(
            $this->root . '/.agent-loop/recall/ABC-123/reviews/ABC-123.blindspots.json',
            json_encode([
                'version' => 2,
                'task_id' => 'ABC-123',
                'status' => 'ok',
                'contract_revision' => $contract->revision,
                'implementation_snapshot' => $snapshot->digest,
                'findings' => [],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n",
        );
        $review = (new WorkflowReviewReportReader($this->root))->read('ABC-123');
        self::assertSame('unacknowledged', $review['status']);
        self::assertNotNull($review['sha256']);
        $reviewAction = $this->statusText('ABC-123');
        self::assertStringContainsString('agent-loop finish ABC-123 --reviewed-report-sha256 ' . $review['sha256'], $reviewAction);

        (new ReviewAcknowledgementStore($this->root))->record(
            $run,
            $contract,
            $snapshot,
            $review['sha256'],
            'lars',
        );
        self::assertStringContainsString('agent-loop finish ABC-123 --learning', $this->statusText('ABC-123'));

        $boundary = PostExecutionEvidenceBoundary::inspect($this->root, $contract, $session);
        $validationSha = $boundary->validationEvidenceSha256();
        $reviewSha = $boundary->reviewEvidenceSha256();
        self::assertNotNull($validationSha);
        self::assertNotNull($reviewSha);
        (new RunLearningDecisionStore($this->root . '/.agent-loop/learning'))->record(
            $run->runId,
            RunLearningDecisionStatus::NO_DURABLE_LEARNING,
            'lars',
            'No durable learning for status fixture.',
            contractRevision: $contract->revision,
            implementationSnapshot: $snapshot->digest,
            validationEvidenceSha256: $validationSha,
            reviewEvidenceSha256: $reviewSha,
        );
        self::assertStringContainsString('agent-loop finish ABC-123', $this->statusText('ABC-123'));
    }

    public function testEphemeralSessionIsExperimentAndAsksToBeClosed(): void
    {
        $session = (new SessionStore())->create($this->root . '/.agent-loop/sessions', 'ABC-123', by: 'lars', ephemeral: true);

        $out = $this->statusText('ABC-123');

        self::assertStringContainsString('experiment', $out);
        self::assertStringContainsString('ephemeral', $out);
        self::assertStringContainsString('session close ' . $session->id, $out);
    }

    public function testUnreadableReviewBlocksStatusInsteadOfMasqueradingAsProgress(): void
    {
        mkdir($this->root . '/.agent-loop/recall/ABC-123/reviews', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/recall/ABC-123/reviews/ABC-123.blindspots.json', '{');

        [$exit, $out] = $this->statusOf('ABC-123');

        self::assertSame(2, $exit);
        self::assertStringContainsString('blocked', $out);
        self::assertStringContainsString('review.report_invalid', $out);
    }

    public function testMalformedExecutionContractEvidenceRemainsObservable(): void
    {
        $contracts = new TaskContractStore($this->root);
        $contracts->create(
            'ABC-123',
            'Keep malformed L2 evidence observable.',
            ['src/Foo.php'],
            [],
            ['vendor/bin/phpunit'],
            'lars',
            operatingPromptManifest: 'skills/operational-prompting/operating-prompts.json',
            operatingPrompts: [[
                'id' => 'coverage-mutation',
                'arguments' => [],
            ]],
        );
        $contracts->approve('ABC-123', 'lars', $contracts->load('ABC-123')->revision);

        mkdir($this->root . '/.agent-loop/recall/ABC-123', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/recall/ABC-123/facts.json', '{');

        [$exit, $output] = $this->statusOf('ABC-123', ['--details', '--format=json']);
        $status = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(0, $exit);
        self::assertSame('incomplete', $status['manifest']['state'] ?? null);
        self::assertSame('invalid', $status['manifest']['references']['execution_contract']['state'] ?? null);
        // Recall owns the facts document and now reports its own malformation.
        // What agent-loop still guarantees is that the reason stays specific
        // enough to find the evidence, so this asserts that rather than the
        // owner's wording or its private filename.
        $reason = (string) ($status['manifest']['references']['execution_contract']['reason'] ?? '');
        self::assertStringContainsString('JSON', $reason);
        self::assertStringContainsString('.agent-loop/recall/ABC-123', $reason);
    }

    public function testStatusReportsLinkedRecallOutputAsBlocked(): void
    {
        $recallRoot = $this->root . '/.agent-loop/recall';
        $outside = $this->root . '-outside-recall';
        mkdir($recallRoot, 0o775, true);
        mkdir($outside, 0o775, true);
        if (!@symlink($outside, $recallRoot . '/ABC-123')) {
            rmdir($outside);
            self::markTestSkipped('symlink() is not available.');
        }

        try {
            [$exit, $output] = $this->statusOf('ABC-123', ['--details', '--format=json']);
            $status = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

            self::assertSame(2, $exit);
            self::assertSame('blocked', $status['policy']['state'] ?? null);
            self::assertSame('invalid', $status['manifest']['references']['recall']['state'] ?? null);
            self::assertNotSame('error', $status['status'] ?? null);
        } finally {
            unlink($recallRoot . '/ABC-123');
            rmdir($outside);
        }
    }

    public function testJsonStatusReportsPersistedProjectionFreshness(): void
    {
        $projector = new RunManifestProjector($this->root);
        $store = new RunManifestStore($this->root);
        $store->write($projector->project('ABC-123'));

        [$currentExit, $currentOutput] = $this->statusOf('ABC-123', ['--details', '--format=json']);
        $current = json_decode($currentOutput, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(0, $currentExit);
        self::assertSame('current', $current['storage']['state'] ?? null);
        self::assertSame('legacy_inferred', $current['manifest']['mode'] ?? null);

        (new TaskContractStore($this->root))->create(
            'ABC-123',
            'Create a real planned lifecycle.',
            ['src/Foo.php'],
            [],
            ['vendor/bin/phpunit'],
            'lars',
        );
        [$staleExit, $staleOutput] = $this->statusOf('ABC-123', ['--details', '--format', 'json']);
        $stale = json_decode($staleOutput, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(0, $staleExit);
        self::assertSame('stale', $stale['storage']['state'] ?? null);
        self::assertSame('planned', $stale['manifest']['mode'] ?? null);
    }

    private function writeRecall(): void
    {
        mkdir($this->root . '/.agent-loop/recall/ABC-123', 0o775, true);
        file_put_contents(
            $this->root . '/.agent-loop/recall/ABC-123/meta.json',
            json_encode([
                'task_id' => 'ABC-123',
                'compilation_id' => 'status-fixture',
                'selected_guidance' => [],
                'selected_constraints' => [],
                'output_hashes' => [],
            ], JSON_THROW_ON_ERROR),
        );
    }

    /**
     * @param list<string> $options
     * @return array{0: int, 1: string}
     */
    private function statusOf(string $taskId, array $options = []): array
    {
        ob_start();
        try {
            $exit = (new WorkflowStatusCommand($this->root))->run([$taskId, ...$options]);
        } finally {
            $out = (string) ob_get_clean();
        }

        return [$exit, $out];
    }

    /**
     * Reads the current on-disk workflow state, so two calls can return different text.
     *
     * @phpstan-impure
     */
    private function statusText(string $taskId): string
    {
        [$exit, $out] = $this->statusOf($taskId);
        self::assertSame(0, $exit, $out);

        return $out;
    }

    /** @return list<string> */
    private function files(): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
        ) as $file) {
            $files[] = $file->getPathname();
        }
        sort($files);

        return $files;
    }

    private function rm(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
    }
}
