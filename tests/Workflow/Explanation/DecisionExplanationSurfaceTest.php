<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Workflow\Explanation;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Workflow\Explanation\DecisionBinding;
use voku\AgentLoop\Workflow\Explanation\DecisionExplanationSurface;
use voku\AgentLoop\Workflow\Explanation\WorkflowExplainCommand;
use voku\AgentLoop\Workflow\TaskContractStore;

final class DecisionExplanationSurfaceTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-explain-surface-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0o775, true);
        (new TaskContractStore($this->root))->create(
            taskId: 'EXPLAIN-1',
            goal: 'Pick the ownership model for shared asset roots.',
            scope: ['src/Init'],
            nonGoals: [],
            validation: ['composer ci'],
            plannedBy: 'codex',
        );
    }

    protected function tearDown(): void
    {
        $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    public function testNothingSavedMeansNoSurface(): void
    {
        self::assertNull(DecisionExplanationSurface::forTask($this->root, 'EXPLAIN-1'));
    }

    public function testSaveThenReadRoundTripsTheDocumentBoundToThePendingDecision(): void
    {
        $file = $this->explanation($this->boundDecision());

        [$exit, $out] = $this->explain(['EXPLAIN-1', '--from', $file, '--save', '--format', 'json']);
        $payload = json_decode($out, true);

        self::assertSame(0, $exit, $out);
        self::assertIsArray($payload);
        self::assertSame('.agent-loop/explanations/EXPLAIN-1/current.json', $payload['saved']);
        $path = (new ProjectLayout($this->root))->decisionExplanationPath('EXPLAIN-1');
        self::assertSame(file_get_contents($file), file_get_contents($path), 'the document is stored as written');

        $surface = DecisionExplanationSurface::forTask($this->root, 'EXPLAIN-1');
        self::assertNotNull($surface);
        self::assertSame('EXPLAIN-1', $surface->taskId);
        self::assertSame($payload['explanation_digest'], $surface->explanation->digest());
        self::assertSame(DecisionBinding::CURRENT, $surface->binding->status);
    }

    public function testHtmlAndTextSavesConfirmOnStandardOutput(): void
    {
        [$exit, $out] = $this->explain(['EXPLAIN-1', '--from', $this->explanation(null), '--save', '--format', 'text', '--diagrams', 'text']);

        self::assertSame(0, $exit, $out);
        self::assertStringStartsWith('[OK] workflow explain: saved .agent-loop/explanations/EXPLAIN-1/current.json as the current explanation of EXPLAIN-1', $out);
    }

    public function testWithoutSaveNothingIsStored(): void
    {
        [$exit] = $this->explain(['EXPLAIN-1', '--from', $this->explanation(null), '--format', 'json']);

        self::assertSame(0, $exit);
        self::assertNull(DecisionExplanationSurface::forTask($this->root, 'EXPLAIN-1'));
    }

    public function testInvalidDocumentIsNotSavedAndKeepsTheEarlierOne(): void
    {
        $this->explain(['EXPLAIN-1', '--from', $this->explanation(null), '--save', '--format', 'json']);
        $path = (new ProjectLayout($this->root))->decisionExplanationPath('EXPLAIN-1');
        $before = file_get_contents($path);

        $bad = $this->root . '/bad.json';
        file_put_contents($bad, json_encode(['schema' => 'nope', 'blocks' => [['kind' => 'magic']]]));
        [$exit] = $this->explain(['EXPLAIN-1', '--from', $bad, '--save', '--format', 'json']);
        self::assertSame(2, $exit);

        [$exit] = $this->explain(['EXPLAIN-1', '--from', $this->explanation(['task_id' => 'OTHER-2'] + $this->boundDecision()), '--save']);
        self::assertSame(1, $exit);

        self::assertSame($before, file_get_contents($path));
    }

    public function testInvalidDocumentOnAFreshTaskStoresNothing(): void
    {
        $bad = $this->root . '/bad.json';
        file_put_contents($bad, '{"schema":"agent-loop.decision-explanation/1"}');

        [$exit] = $this->explain(['EXPLAIN-1', '--from', $bad, '--save', '--format', 'json']);

        self::assertSame(2, $exit);
        self::assertFileDoesNotExist((new ProjectLayout($this->root))->decisionExplanationPath('EXPLAIN-1'));
    }

    public function testSaveNeedsAFilledInDocument(): void
    {
        [$exit] = $this->explain(['EXPLAIN-1', '--template', '--save']);

        self::assertSame(1, $exit);
    }

    public function testCorruptSavedExplanationThrows(): void
    {
        $path = (new ProjectLayout($this->root))->decisionExplanationPath('EXPLAIN-1');
        mkdir(dirname($path), 0o775, true);
        file_put_contents($path, '{"schema": "agent-loop.decision-explanation/1", "title": ');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The saved explanation for EXPLAIN-1 is invalid');
        DecisionExplanationSurface::forTask($this->root, 'EXPLAIN-1');
    }

    public function testBindingBecomesStaleWhenThePendingDecisionChanges(): void
    {
        $this->explain(['EXPLAIN-1', '--from', $this->explanation($this->boundDecision()), '--save']);
        self::assertTrue(DecisionExplanationSurface::forTask($this->root, 'EXPLAIN-1')?->binding->isCurrent());

        (new TaskContractStore($this->root))->revise(
            taskId: 'EXPLAIN-1',
            goal: 'Pick the ownership model for shared asset roots, now with a manifest.',
            scope: ['src/Init'],
            nonGoals: [],
            validation: ['composer ci'],
            plannedBy: 'codex',
        );

        $surface = DecisionExplanationSurface::forTask($this->root, 'EXPLAIN-1');
        self::assertNotNull($surface);
        self::assertSame(DecisionBinding::STALE, $surface->binding->status);
        $html = $surface->html();
        self::assertStringContainsString('<details class="stale-explanation">', $html);
        self::assertStringNotContainsString('Because it is cheap', $html, 'the stale preference is withheld on the page');
    }

    public function testHtmlIsThePageWorkflowExplainWrites(): void
    {
        $file = $this->explanation($this->boundDecision());
        [, $out] = $this->explain(['EXPLAIN-1', '--from', $file, '--save']);
        if (preg_match('#wrote (\S+\.html)#', $out, $match) !== 1) {
            self::fail('No HTML path in: ' . $out);
        }
        $written = (string) file_get_contents($this->root . '/' . $match[1]);
        if (preg_match('#<code>(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ)</code>#', $written, $generatedAt) !== 1) {
            self::fail('No generated-at time in the page.');
        }

        $surface = DecisionExplanationSurface::forTask($this->root, 'EXPLAIN-1');
        self::assertNotNull($surface);
        self::assertSame($written, $surface->html($generatedAt[1]));
    }

    /** @return array{task_id: string, type: string, subject_digest: string} */
    private function boundDecision(): array
    {
        [, $out] = $this->explain(['EXPLAIN-1', '--template']);
        $template = json_decode($out, true);
        self::assertIsArray($template);

        return $template['decision'];
    }

    /** @param array<string, mixed>|null $decision */
    private function explanation(?array $decision): string
    {
        $file = $this->root . '/explanation-' . bin2hex(random_bytes(3)) . '.json';
        file_put_contents($file, json_encode([
            'schema' => 'agent-loop.decision-explanation/1',
            'title' => 'Copy or share?',
            'decision' => $decision,
            'blocks' => [
                ['kind' => 'facts', 'items' => [['statement' => 'Two projects remove each other\'s files.', 'basis' => 'reproduced', 'evidence' => ['#1440']]]],
                ['kind' => 'diagram', 'title' => 'Flow', 'mermaid' => "flowchart LR\n  a[Old] -->|copy| b[New]"],
                ['kind' => 'alternatives', 'items' => [
                    ['id' => 'keep', 'label' => 'Keep it', 'summary' => 'No change.'],
                    ['id' => 'share', 'label' => 'Share it', 'summary' => 'One manifest.'],
                ]],
                ['kind' => 'preference', 'alternative' => 'keep', 'reason' => 'Because it is cheap.', 'evidence' => ['#1440']],
            ],
        ], JSON_PRETTY_PRINT));

        return $file;
    }

    /**
     * @param list<string> $args
     * @return array{int, string}
     */
    private function explain(array $args): array
    {
        ob_start();
        $exit = (new WorkflowExplainCommand($this->root, null))->run($args);

        return [$exit, (string) ob_get_clean()];
    }
}
