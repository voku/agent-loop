<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Workflow\Explanation;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Presentation\Mermaid\MermaidSubsetValidator;
use voku\AgentLoop\Presentation\Mermaid\NodeMermaidAsciiRenderer;
use voku\AgentLoop\Workflow\Explanation\DecisionExplanation;
use voku\AgentLoop\Workflow\Explanation\DecisionExplanationInvalid;
use voku\AgentLoop\Workflow\Explanation\WorkflowExplainCommand;
use voku\AgentLoop\Workflow\TaskContractStore;

final class WorkflowExplainCommandTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-explain-' . bin2hex(random_bytes(4));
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

    public function testCardIsRepeatableAndKeepsTheSavedAgentExplanation(): void
    {
        $file = $this->explanation($this->boundDecision());
        $this->explain(['EXPLAIN-1', '--from', $file, '--save', '--format', 'json']);
        $path = $this->root . '/.agent-loop/explanations/EXPLAIN-1/current.json';
        $before = file_get_contents($path);
        $args = ['EXPLAIN-1', '--card', '--format', 'json'];
        [$exit, $out] = $this->explain($args);
        self::assertSame(0, $exit);
        self::assertSame([$exit, $out], $this->explain($args));
        $data = json_decode($out, true, 32, JSON_THROW_ON_ERROR);
        self::assertSame('none', $data['authority']);
        self::assertSame('current', $data['binding']['status']);
        self::assertSame($this->boundDecision(), $data['explanation']['decision']);
        self::assertCount(5, $data['choices']);
        self::assertSame(1, $this->explain([...$args, '--save'])[0]);
        self::assertSame(1, $this->explain([...$args, '--from', $file])[0]);
        self::assertSame(1, $this->explain([...$args, '--template'])[0]);
        self::assertSame($before, file_get_contents($path));
        (new TaskContractStore($this->root))->approve('EXPLAIN-1', 'developer', 1);
        self::assertSame(1, $this->explain($args)[0]);
    }

    public function testTheSavedExplanationIsReadWithoutWritingAnything(): void
    {
        [$exit, $out] = $this->explain(['EXPLAIN-1', '--saved', '--format', 'json']);
        self::assertSame(0, $exit);
        self::assertSame(['schema_version' => '1.0', 'command' => 'workflow explain', 'task_id' => 'EXPLAIN-1', 'authority' => 'none', 'explanation' => null], json_decode($out, true));
        self::assertSame(1, $this->explain(['EXPLAIN-1', '--saved', '--format', 'text'])[0], 'There is nothing to present.');

        $given = json_decode($this->explain(['EXPLAIN-1', '--from', $this->explanation($this->boundDecision()), '--save', '--format', 'json'])[1], true, 32, JSON_THROW_ON_ERROR);
        $files = $this->stateFiles();
        [$exit, $out] = $this->explain(['EXPLAIN-1', '--saved', '--format', 'json']);
        $data = json_decode($out, true, 32, JSON_THROW_ON_ERROR);
        self::assertSame(0, $exit);
        self::assertSame('current', $data['binding']['status']);
        self::assertCount(5, $data['choices']);
        self::assertSame($given['choices'], $data['choices'], 'An approval from here names the archived explanation too.');
        self::assertStringContainsString('--explanation', json_encode($data['choices'], JSON_THROW_ON_ERROR));
        self::assertContains('diagram', array_column($data['explanation']['blocks'], 'kind'));
        self::assertSame($files, $this->stateFiles());

        // What it returns can be changed and saved again.
        $again = $this->root . '/again.json';
        file_put_contents($again, json_encode($data['explanation'], JSON_THROW_ON_ERROR));
        self::assertSame(0, $this->explain(['EXPLAIN-1', '--from', $again, '--save', '--format', 'json'])[0]);

        foreach ([['--card'], ['--template'], ['--save'], ['--from', $again]] as $other) {
            self::assertSame(1, $this->explain(['EXPLAIN-1', '--saved', ...$other])[0], implode(' ', $other));
        }

        (new TaskContractStore($this->root))->approve('EXPLAIN-1', 'developer', 1);
        $data = json_decode($this->explain(['EXPLAIN-1', '--saved', '--format', 'json'])[1], true, 32, JSON_THROW_ON_ERROR);
        self::assertSame('stale', $data['binding']['status']);
        self::assertTrue($data['preference_withheld']);
    }

    public function testGitDoesNotSeeAnExplanationHoweverItWasWritten(): void
    {
        exec('git -C ' . escapeshellarg($this->root) . ' init -q', $output, $exit);
        self::assertSame(0, $exit);
        $file = $this->explanation($this->boundDecision());
        $ignore = $this->root . '/.agent-loop/explanations/.gitignore';
        foreach ([['--format', 'json'], ['--format', 'json', '--save'], ['--format', 'html']] as $form) {
            exec('rm -rf ' . escapeshellarg(dirname($ignore)));
            self::assertSame(0, $this->explain(['EXPLAIN-1', '--from', $file, ...$form])[0]);
            self::assertDirectoryExists(dirname($ignore) . '/EXPLAIN-1');
            self::assertSame([], $this->seen(), implode(' ', $form));
        }

        // Who wants them in the repository says so once.
        file_put_contents($ignore, '');
        self::assertSame(0, $this->explain(['EXPLAIN-1', '--from', $file, '--format', 'json', '--save'])[0]);
        self::assertSame('', file_get_contents($ignore));
        self::assertNotSame([], $this->seen());
    }

    /** @return list<string> */
    private function seen(): array
    {
        exec('git -C ' . escapeshellarg($this->root) . ' status --porcelain -uall -- .agent-loop/explanations', $lines);

        return $lines;
    }

    /** @return array<string, string> */
    private function stateFiles(): array
    {
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root . '/.agent-loop', RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            $files[$file->getPathname()] = (string) hash_file('sha256', $file->getPathname());
        }
        ksort($files);

        return $files;
    }

    public function testTemplateIsBoundToTheDecisionPendingNow(): void
    {
        [$exit, $out] = $this->explain(['EXPLAIN-1', '--template']);
        $template = json_decode($out, true);

        self::assertSame(0, $exit);
        self::assertIsArray($template);
        self::assertSame('contract_approval', $template['decision']['type']);
        self::assertMatchesRegularExpression('/\Asha256:[0-9a-f]{64}\z/', $template['decision']['subject_digest']);
        self::assertSame('ask', $template['_policy']['human_explanations']);
    }

    public function testContractApprovalTemplateDrawsBeforeAndAfterInTheCardLanguage(): void
    {
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'prompting' => ['language' => 'de-DE'],
        ], JSON_THROW_ON_ERROR));

        [$exit, $out] = $this->explain(['EXPLAIN-1', '--template']);
        $template = json_decode($out, true);

        self::assertSame(0, $exit, $out);
        self::assertIsArray($template);
        self::assertStringContainsString('Draw the before/after diagram unless no logic changes', $template['_guide']);
        $diagrams = array_values(array_filter($template['blocks'], static fn (array $block): bool => $block['kind'] === 'diagram'));
        self::assertCount(1, $diagrams);
        self::assertSame('Vorher und nachher', $diagrams[0]['title']);
        self::assertSame(
            "flowchart LR\n  subgraph before [Vorher]\n    b1[...] -->|...| b2[...]\n  end\n  subgraph after [Nachher]\n    a1[...] -->|...| a2[...]\n  end",
            $diagrams[0]['mermaid'],
        );
        self::assertTrue((new MermaidSubsetValidator())->validate($diagrams[0]['mermaid'])->isValid(), 'The skeleton is in the drawn subset.');
    }

    public function testConfiguredHumanExplanationsPolicyIsProjectedIntoTemplate(): void
    {
        foreach (['always', 'never'] as $policy) {
            file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
                'interaction' => ['human_explanations' => $policy],
            ], JSON_THROW_ON_ERROR));

            [$exit, $out] = $this->explain(['EXPLAIN-1', '--template']);
            self::assertSame(0, $exit, $out);
            $template = json_decode($out, true);
            self::assertIsArray($template);
            self::assertSame($policy, $template['_policy']['human_explanations']);
            self::assertSame('contract_approval', $template['decision']['type']);
        }
    }

    public function testHumanDecisionTerminalActuallyDrawsTheBoundDiagram(): void
    {
        self::requireNode2213();

        file_put_contents($this->root . '/.agent-loop/init.json', json_encode([
            'interaction' => ['human_explanations' => 'always'],
        ], JSON_THROW_ON_ERROR));
        $file = $this->explanation($this->boundDecision());

        ob_start();
        $exit = (new WorkflowExplainCommand($this->root))->run(['EXPLAIN-1', '--from', $file, '--save', '--format', 'text', '--width', '120']);
        $text = (string) ob_get_clean();

        self::assertSame(0, $exit, $text);
        self::assertMatchesRegularExpression('/│ *Old *├[^\n]*► *│ *New *│/u', $text, 'The actual terminal view must include two drawn nodes connected by an arrow, not just the outline.');
        self::assertStringContainsString('Old -- copy --> New', $text);
        self::assertStringContainsString('agent-loop workflow approve EXPLAIN-1 --revision 1', $text);
        self::assertFileExists($this->root . '/.agent-loop/explanations/EXPLAIN-1/current.json');

        [$exit, $out] = $this->explain(['EXPLAIN-1', '--from', $file]);
        self::assertSame(0, $exit, $out);
        $html = $this->writtenHtml($out);
        self::assertStringContainsString('banner--current', $html);
        self::assertStringContainsString('agent-loop workflow approve EXPLAIN-1 --revision 1', $html);
        self::assertStringContainsString('Old', $html);
        self::assertStringContainsString('New', $html);
    }

    public function testTheTemplateSummaryPassesTheReaderAsGenerated(): void
    {
        [, $out] = $this->explain(['EXPLAIN-1', '--template']);

        try {
            DecisionExplanation::fromJson($out);
            $errors = [];
        } catch (DecisionExplanationInvalid $invalid) {
            $errors = $invalid->errors;
        }

        // The template is a skeleton: the fields its guide asks to fill stay blank and are refused until filled.
        self::assertContains('title: must be a non-empty string', $errors);
        self::assertSame([], array_values(array_filter($errors, static fn (string $error): bool => str_starts_with($error, 'summary'))));
    }

    public function testCurrentExplanationShowsTheAuthoritativeChoicesAndTheAdvisoryPreference(): void
    {
        $file = $this->explanation($this->boundDecision());

        [$exit, $out] = $this->explain(['EXPLAIN-1', '--from', $file]);
        self::assertSame(0, $exit);
        $html = $this->writtenHtml($out);

        self::assertStringContainsString('banner--current', $html);
        self::assertStringContainsString('agent-loop workflow approve EXPLAIN-1 --revision 1', $html, 'choices come from the projector, verbatim');
        self::assertStringContainsString('advisory · not independently verified', $html);
        self::assertStringContainsString('Keep it (keep)', $html);
        self::assertStringContainsString('&lt;img src=x&gt;', $html);
        self::assertStringNotContainsString('<img src=x>', $html);
    }

    public function testOfflineCardShowsEscapedCoverageWithNumericJobName(): void
    {
        $pending = \voku\AgentLoop\Workflow\Explanation\DecisionBinding::pendingDecision($this->root, 'EXPLAIN-1');
        self::assertIsArray($pending);
        $pending['card']['subject']['remote_acceptance'] = [
            'provider' => 'github_actions',
            'workflow' => '.github/workflows/ci.yml',
            'events' => ['push'],
            'covers' => ['composer ci' => ['123' => ['Run <tests>']]],
        ];
        $binding = \voku\AgentLoop\Workflow\Explanation\DecisionBinding::resolve(null, $pending);
        $html = \voku\AgentLoop\Workflow\Explanation\DecisionExplanationHtmlRenderer::fromPackageResources()->render(
            'EXPLAIN-1',
            DecisionExplanation::fromJson((string) file_get_contents($this->explanation(null))),
            $binding,
            null,
        );
        self::assertStringContainsString('123: Run &lt;tests&gt;', $html);
    }

    public function testStaleExplanationIsMarkedInEveryFormatAndItsPreferenceWithheld(): void
    {
        $decision = ['subject_digest' => 'sha256:' . str_repeat('0', 64)] + $this->boundDecision();
        $file = $this->explanation($decision);

        [, $json] = $this->explain(['EXPLAIN-1', '--from', $file, '--format', 'json']);
        $payload = json_decode($json, true);
        self::assertIsArray($payload);
        self::assertSame('stale', $payload['binding']['status']);
        self::assertFalse($payload['binding']['usable_for_decision']);
        self::assertSame('none', $payload['authority']);
        self::assertTrue($payload['preference_withheld']);
        self::assertStringStartsWith('STALE: do not decide', $payload['warning']);
        self::assertNotContains('preference', array_column($payload['explanation']['blocks'], 'kind'));

        [, $text] = $this->explain(['EXPLAIN-1', '--from', $file, '--format', 'text', '--diagrams', 'text']);
        self::assertSame(2, substr_count($text, '[!!] STALE: do not decide based on this explanation'));
        self::assertStringNotContainsString('Because it is cheap', $text);

        [, $out] = $this->explain(['EXPLAIN-1', '--from', $file]);
        self::assertStringStartsWith('[WARN] workflow explain: stale', $out);
        $html = $this->writtenHtml($out);
        self::assertStringContainsString('<details class="stale-explanation">', $html);
        self::assertStringNotContainsString('Because it is cheap', $html);
    }

    public function testAgentTextNeverPrecedesTheStatusAndTheAuthoritativeDecision(): void
    {
        $file = $this->explanation(null);

        [, $out] = $this->explain(['EXPLAIN-1', '--from', $file]);
        $html = $this->writtenHtml($out);
        $title = 'Copy or share? &lt;img src=x&gt;';
        self::assertStringContainsString('<title>NOT LINKED · Decision explanation · EXPLAIN-1</title>', $html);
        self::assertStringNotContainsString('<title>' . $title, $html);
        $html = substr($html, (int) strpos($html, '<body>'));
        $label = strpos($html, 'Agent explanation · not authoritative');
        self::assertNotFalse($label);
        self::assertLessThan(strpos($html, 'banner--unbound'), strpos($html, '</h1>'));
        self::assertLessThan(strpos($html, $title), (int) strpos($html, 'section--authority'));
        self::assertLessThan(strpos($html, $title), $label, 'the agent title sits inside the labelled explanation');

        [, $text] = $this->explain(['EXPLAIN-1', '--from', $file, '--format', 'text', '--diagrams', 'text']);
        self::assertLessThan(strpos($text, 'Copy or share?'), (int) strpos($text, 'Agent explanation · not authoritative'));
        self::assertLessThan(strpos($text, 'Copy or share?'), (int) strpos($text, '[??] NOT LINKED'));
    }

    public function testJsonDiagramIndexPointsAtTheEmittedBlockWhenThePreferenceIsWithheld(): void
    {
        $file = $this->root . '/ordered.json';
        file_put_contents($file, json_encode([
            'schema' => 'agent-loop.decision-explanation/1',
            'title' => 'Ordered',
            'decision' => null,
            'blocks' => [
                ['kind' => 'alternatives', 'items' => [['id' => 'a', 'label' => 'A', 'summary' => 'x'], ['id' => 'b', 'label' => 'B', 'summary' => 'y']]],
                ['kind' => 'preference', 'alternative' => 'a', 'reason' => 'r', 'evidence' => ['#1']],
                ['kind' => 'diagram', 'title' => 'D', 'mermaid' => "flowchart LR\n  a --> b"],
            ],
        ]));

        [, $json] = $this->explain(['EXPLAIN-1', '--from', $file, '--format', 'json']);
        $payload = json_decode($json, true);

        self::assertIsArray($payload);
        $index = $payload['diagrams'][0]['block'];
        self::assertSame('diagram', $payload['explanation']['blocks'][$index]['kind']);
    }

    public function testUnboundExplanationIsMarkedAndWithholdsItsPreference(): void
    {
        [, $text] = $this->explain(['EXPLAIN-1', '--from', $this->explanation(null), '--format', 'text', '--diagrams', 'text']);

        self::assertStringContainsString('[??] NOT LINKED to a pending decision', $text);
        self::assertStringContainsString('agent-loop workflow approve EXPLAIN-1 --revision 1', $text);
        self::assertStringNotContainsString('Because it is cheap', $text);
    }

    public function testTerminalOutputNeedsNoNodeAndKeepsTheTextVersion(): void
    {
        $command = new WorkflowExplainCommand($this->root, new NodeMermaidAsciiRenderer('/nonexistent/node'));
        ob_start();
        $exit = $command->run(['EXPLAIN-1', '--from', $this->explanation($this->boundDecision()), '--format', 'text', '--width', '40']);
        $text = (string) ob_get_clean();

        self::assertSame(0, $exit);
        self::assertStringContainsString('Node.js was not found', $text);
        self::assertStringContainsString('Old -- copy --> New', $text);
        foreach (explode("\n", $text) as $line) {
            // Commands and the digest stay on one line so they can be copied.
            if (!str_contains($line, '$ agent-loop') && !str_starts_with($line, 'Explanation: sha256:')) {
                self::assertLessThanOrEqual(40, mb_strwidth($line, 'UTF-8'), $line);
            }
        }
    }

    public function testInvalidDocumentListsEveryReasonAndExitsTwo(): void
    {
        $file = $this->root . '/bad.json';
        file_put_contents($file, json_encode(['schema' => 'nope', 'blocks' => [['kind' => 'magic']]]));

        [$exit, $json] = $this->explain(['EXPLAIN-1', '--from', $file, '--format', 'json']);
        $payload = json_decode($json, true);

        self::assertSame(2, $exit);
        self::assertIsArray($payload);
        self::assertFalse($payload['valid']);
        self::assertGreaterThanOrEqual(3, count($payload['errors']));
    }

    public function testErrorsQuoteHostileInputWithoutTerminalControlCharacters(): void
    {
        $hostileKey = "x\u{9B}2J\u{7}\u{202E}";
        $file = $this->root . '/hostile.json';
        file_put_contents($file, json_encode([
            'schema' => 'agent-loop.decision-explanation/1',
            'title' => 'T',
            $hostileKey => 1,
            'decision' => ['task_id' => "X\e]0;pwned\u{7}\e[31mRED"] + $this->boundDecision(),
            'blocks' => [['kind' => 'text', 'body' => 'b']],
        ], JSON_UNESCAPED_UNICODE));

        [$exit, $json] = $this->explain(['EXPLAIN-1', '--from', $file, '--format', 'json']);
        $payload = json_decode($json, true);
        self::assertSame(2, $exit);
        self::assertIsArray($payload);
        $errors = implode("\n", $payload['errors']);
        self::assertStringContainsString('decision: must be null or', $errors, 'a task id that is not a workflow task id is refused');
        self::assertStringContainsString('"x\\u009b2J\\u0007\\u202e": unknown field', $errors, 'the field name is quoted with its hidden characters escaped');
        self::assertDoesNotMatchRegularExpression('/[\x{00}-\x{09}\x{0B}-\x{1F}\x{7F}-\x{9F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $errors);

        // The terminal (stderr) path, through the real CLI.
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/bin/agent-loop', 'workflow', 'explain', 'EXPLAIN-1', '--from', $file, '--format', 'text'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root);
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(2, proc_close($process), $stdout . $stderr);
        self::assertStringContainsString('unknown field', $stderr);
        self::assertDoesNotMatchRegularExpression('/[\x{00}-\x{09}\x{0B}-\x{1F}\x{7F}-\x{9F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $stderr);
    }

    public function testNumericFieldNamesAreReportedAsUnknownFields(): void
    {
        $file = $this->root . '/numeric.json';
        file_put_contents($file, '{"schema":"agent-loop.decision-explanation/1","title":"t","7":1,'
            . '"blocks":[{"kind":"facts","items":[{"statement":"s","basis":"code","evidence":["e"],"3":1}]}]}');

        [$exit, $json] = $this->explain(['EXPLAIN-1', '--from', $file, '--format', 'json']);
        $payload = json_decode($json, true);

        self::assertSame(2, $exit, $json);
        self::assertIsArray($payload);
        self::assertContains('"7": unknown field', $payload['errors']);
        self::assertContains('blocks[0].items[0]."3": unknown field', $payload['errors']);
    }

    public function testExplanationForAnotherTaskIsRefused(): void
    {
        [$exit] = $this->explain(['EXPLAIN-1', '--from', $this->explanation(['task_id' => 'OTHER-2'] + $this->boundDecision())]);

        self::assertSame(1, $exit);
    }

    private function writtenHtml(string $out): string
    {
        if (preg_match('#wrote (\S+\.html)#', $out, $match) !== 1) {
            self::fail('No HTML path in: ' . $out);
        }

        return (string) file_get_contents($this->root . '/' . $match[1]);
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
            'title' => 'Copy or share? <img src=x>',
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
        ]));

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

    private static function requireNode2213(): void
    {
        $pipes = [];
        $process = @proc_open(['node', '--version'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            self::markTestSkipped('Node.js is not available.');
        }
        $version = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0 || preg_match('/^v(\d+)\.(\d+)/', trim($version), $matches) !== 1 || version_compare($matches[1] . '.' . $matches[2], '22.13', '<')) {
            self::markTestSkipped('Node.js 22.13 or newer is not available.');
        }
    }
}
