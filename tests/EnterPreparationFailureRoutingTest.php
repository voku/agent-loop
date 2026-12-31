<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\Workflow\HostFrontDoorApplication;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use PHPUnit\Framework\Attributes\Group;

/**
 * A deterministic preparation refusal must not name `enter` as its own repair.
 *
 * Phase F4 measured this on a clean consumer: an approved Contract selecting an
 * operating prompt the declared manifest cannot resolve made `enter` refuse and
 * then report next_action `agent-loop enter <task>` with kind=command, unchanged
 * across four consecutive iterations. The owning package had already said
 * exactly what was wrong, but agent-loop discarded that text, so the only
 * machine-readable message was an exit code shared by every possible cause.
 */
#[Group('slow')]
final class EnterPreparationFailureRoutingTest extends TestCase
{
    private const array PROMPTS = [
        'scoped-review' => 'Review the change with at least {{minimum_failure_modes}} failure modes.',
        'plain-review' => 'Review the change.',
    ];
    private const string SCOPED = '{"id":"scoped-review","arguments":{"minimum_failure_modes":3}}';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-prep-failure-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents(
            $this->root . '/src/Greeter.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace Consumer;\n\nfinal class Greeter\n{\n    public function greet(string \$name): string\n    {\n        return 'Hello ' . \$name;\n    }\n}\n",
        );
        $this->writeManifest(self::PROMPTS);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testAnUnresolvablePromptSelectionDoesNotMakeEnterNameItself(): void
    {
        $this->approveThenChangeManifest(self::SCOPED, ['other-review' => self::PROMPTS['scoped-review']]);

        $payload = $this->enter();
        $action = $payload['manifest']['next_action'];

        self::assertNotSame(
            'agent-loop enter PREP-001',
            $action,
            'enter named the command that had just refused, so a host obeying it loops forever',
        );
        self::assertSame('host_work', $payload['manifest']['next_action_kind']);
    }

    public function testTheRefusalRepeatsTheSameActionOnlyBecauseItIsIrreducible(): void
    {
        $this->approveThenChangeManifest(self::SCOPED, ['other-review' => self::PROMPTS['scoped-review']]);

        $first = $this->enter()['manifest'];
        $second = $this->enter()['manifest'];

        // Identical is correct here: the step is host work, not a command the
        // host can execute. What must never happen is a *command* kind that
        // reproduces its own refusal.
        self::assertSame($first['next_action'], $second['next_action']);
        self::assertNotSame('command', $second['next_action_kind']);
    }

    public function testTheOwnersOwnCauseSurvivesIntoTheMachineReadableSurface(): void
    {
        $this->approveThenChangeManifest(self::SCOPED, ['other-review' => self::PROMPTS['scoped-review']]);

        $payload = $this->enter();

        self::assertStringContainsString('unknown operating prompt id: scoped-review', $payload['manifest']['next_action']);
        self::assertSame('enter.preparation_failed', $payload['blockers'][0]['code']);
        self::assertStringContainsString('unknown operating prompt id: scoped-review', $payload['blockers'][0]['message']);
    }

    public function testTwoDifferentCausesNoLongerProduceTheSameMessage(): void
    {
        $this->approveThenChangeManifest(self::SCOPED, ['other-review' => self::PROMPTS['scoped-review']]);
        $unknownId = $this->enter()['blockers'][0]['message'];

        $this->removeDirectory($this->root . '/.agent-loop');
        $this->writeManifest(self::PROMPTS);
        $this->approveThenChangeManifest('{"id":"plain-review","arguments":{}}', ['plain-review' => self::PROMPTS['scoped-review']]);
        $missingArgument = $this->enter()['blockers'][0]['message'];

        self::assertStringContainsString('missing arguments: minimum_failure_modes', $missingArgument);
        self::assertNotSame(
            $unknownId,
            $missingArgument,
            'both causes collapsed into one exit-code message, so the host cannot tell them apart',
        );
    }

    /**
     * #1082: workflow plan asks Recall's catalog before writing, so an unknown id or a missing
     * argument is refused at plan time, with Recall's own reason, and no Contract exists.
     */
    public function testTheApprovalBriefNamesTheSelectedOperatingPrompts(): void
    {
        self::assertSame(0, $this->plan(self::SCOPED)[0], 'plan');

        ob_start();
        try {
            (new HostFrontDoorApplication($this->root))->run('enter', ['PREP-001', '--details', '--format=json']);
        } finally {
            $output = (string) ob_get_clean();
        }
        $lines = json_decode($output, true, 512, JSON_THROW_ON_ERROR)['human_decision']['brief']['lines'];

        self::assertContains('Operating prompts: scoped-review {"minimum_failure_modes":3}', $lines, implode("\n", $lines));
        self::assertNotSame([], array_filter($lines, static fn (string $line): bool => str_starts_with($line, 'Operating prompt manifest: ')));
    }

    public function testPlanRefusesASelectionTheManifestCannotResolve(): void
    {
        foreach ([
            '{"id":"no-such-prompt","arguments":{}}' => 'unknown operating prompt id: no-such-prompt',
            '{"id":"scoped-review","arguments":{}}' => 'operating prompt scoped-review is missing argument: minimum_failure_modes',
        ] as $selection => $reason) {
            [$exit, $error] = $this->plan($selection);
            self::assertSame(1, $exit, $selection);
            self::assertStringContainsString($reason, $error);
            self::assertStringContainsString('No Contract was written.', $error);
            self::assertFileDoesNotExist($this->root . '/.agent-loop/contracts/PREP-001/contract.json');
        }

        unlink($this->root . '/prompts.json');
        [$exit, $error] = $this->plan(self::SCOPED);
        self::assertSame(1, $exit, 'A missing manifest is refused before the Contract, as enter would refuse it after approval.');
        self::assertStringContainsString('operating prompt manifest not found', $error);
        self::assertStringContainsString('No Contract was written.', $error);
        self::assertFileDoesNotExist($this->root . '/.agent-loop/contracts/PREP-001/contract.json');

        $this->writeManifest(self::PROMPTS);
        self::assertSame(0, $this->plan(self::SCOPED)[0], 'A selection the manifest resolves is still planned.');
    }

    /**
     * Approve a selection the manifest resolves, then change the manifest: the case where only
     * `enter` can still find out, because plan already refuses an unresolvable selection (#1082).
     *
     * @param array<string, string> $promptsAfterApproval
     */
    private function approveThenChangeManifest(string $selection, array $promptsAfterApproval): void
    {
        self::assertSame(0, $this->plan($selection)[0], 'plan');
        self::assertSame(0, $this->dispatch(['agent-loop', 'map', 'build', '--paths=src', '--backend=structural']), 'map build');
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'approve', 'PREP-001', '--revision', '1', '--by', 'lars']), 'approve');
        $this->writeManifest($promptsAfterApproval);
    }

    /** @return array{int, string} the exit code and, on a refusal, the JSON error */
    private function plan(string $selection): array
    {
        $current = getcwd();
        self::assertIsString($current);
        chdir($this->root);
        ob_start();
        try {
            $exit = (new Dispatcher($this->root))->run([
                'agent-loop', 'workflow', 'plan', 'PREP-001', '--by', 'lars',
                '--file', 'src/Greeter.php', '--goal', 'Punctuate.',
                '--validation', 'php -l src/Greeter.php',
                '--operating-prompt-manifest', $this->root . '/prompts.json',
                '--operating-prompt', $selection,
                '--format=json',
            ]);
        } finally {
            $output = (string) ob_get_clean();
            chdir($current);
        }
        $payload = json_decode($output, true);

        return [$exit, is_array($payload) && is_string($payload['error'] ?? null) ? $payload['error'] : ''];
    }

    /** @param array<string, string> $prompts id => template */
    private function writeManifest(array $prompts): void
    {
        $entries = [];
        foreach ($prompts as $id => $template) {
            $entries[] = ['id' => $id, 'level' => 2, 'template' => $template];
        }
        file_put_contents($this->root . '/prompts.json', json_encode(['schema_version' => '1.0', 'prompts' => $entries], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function enter(): array
    {
        \voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture::beforeEnter($this->root, 'PREP-001');
        $dispatcher = new Dispatcher($this->root);
        $runner = static function (array $rest) use ($dispatcher): int {
            /** @var list<string> $argv */
            $argv = ['agent-loop', 'recall', ...array_values($rest)];

            return $dispatcher->run($argv);
        };

        ob_start();
        (new HostFrontDoorCommand($this->root))->run('enter', ['PREP-001', '--format=json']);
        $output = (string) ob_get_clean();

        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return $payload;
    }

    /** @param list<string> $argv */
    private function dispatch(array $argv): int
    {
        $current = getcwd();
        self::assertIsString($current);
        chdir($this->root);

        try {
            ob_start();

            return (new Dispatcher($this->root))->run($argv);
        } finally {
            ob_end_clean();
            chdir($current);
        }
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
