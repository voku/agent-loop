<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Process\Process;
use voku\AgentLoop\Init\FirstPartyPackageCatalog;

/** @internal */
final class InitApplyAnswersTest extends TestCase
{
    /** Two spaces, text that is not ASCII, a review key no question asks for and a setting agent-loop does not know. */
    private const string CONFIG = <<<'JSON'
        {
          "version": 1,
          "review": {
            "reviewers": [
              "correctness"
            ],
            "documentation_paths": [
              "docs/Übersicht/**"
            ]
          },
          "interaction": {
            "control_plane": {
              "port": 8090
            }
          }
        }

        JSON;

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-apply-answers-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/.agent-loop', 0o775, true);
        mkdir($this->root . '/src');
        mkdir($this->root . '/docs');
        file_put_contents($this->root . '/docs/rules.md', "# Rules\n");
        file_put_contents($this->root . '/.agent-loop/init.json', self::CONFIG);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testEveryKindOfProjectAnswerIsWrittenAsPreviewedAndTheRestStays(): void
    {
        $this->answers([
            'map.languages' => ['php'],
            'map.paths' => ['src'],
            'prompting.language' => 'de',
            'personal.language' => 'fr',
            'review.attention_every_changes_required' => 5,
            'review.reviewers' => 'preset',
            'interaction.decision_presentation' => 'html',
            'git_actions.commit' => 'denied',
            'planning.blindspot_policy' => 'when_evidence',
            'prompting.blindspots.tone' => 'direct',
            'workflow.future_work.mode' => ['action' => 'skip'],
            'contract.workspace' => 'isolated',
            'contract.validation' => ['action' => 'change', 'value' => ['checks' => ['composer ci']]],
            'contract.interview_context' => ['docs/rules.md'],
            'runtime.container' => ['action' => 'change', 'value' => ['service' => 'app', 'workdir' => '/app']],
            'project.advanced' => ['action' => 'change', 'value' => ['package_skills' => true]],
            'contract.approval' => 'human',
        ]);

        $preview = $this->json([]);
        self::assertSame('dry_run', $preview['status']);
        self::assertSame(self::CONFIG, $this->config());
        self::assertSame(['personal.language'], array_column($preview['not_applied'], 'id'));
        self::assertContains(['id' => 'git_actions.commit', 'before' => 'unset', 'after' => 'denied'], array_map(
            static fn (array $change): array => array_intersect_key($change, ['id' => 1, 'before' => 1, 'after' => 1]),
            $preview['changes'],
        ));

        self::assertSame('applied', $this->json(['--accept=answers', '--evidence-sha256=' . $preview['evidence_sha256'], '--yes'])['status']);
        self::assertSame([
            'version' => 1,
            'review' => ['documentation_paths' => ['docs/Übersicht/**'], 'attention_every_changes_required' => 5],
            'interaction' => ['control_plane' => ['port' => 8090], 'decision_presentation' => 'html'],
            'map' => ['languages' => ['php'], 'paths' => ['src']],
            'prompting' => ['language' => 'de', 'blindspots' => ['tone' => 'direct']],
            'git_actions' => ['commit' => 'denied'],
            'planning' => ['blindspot_policy' => 'when_evidence'],
            'contract' => ['workspace' => 'isolated', 'validation' => ['checks' => ['composer ci']], 'interview_context' => ['docs/rules.md'], 'approval' => 'human'],
            'runtime' => ['container' => ['service' => 'app', 'workdir' => '/app']],
            'package_skills' => true,
        ], json_decode($this->config(), true, 512, JSON_THROW_ON_ERROR));
        self::assertStringContainsString("\n  \"review\": {\n    \"documentation_paths\": [\n      \"docs/Übersicht/**\"\n", $this->config());

        // The same answers propose nothing more, and applying that changes nothing.
        $again = $this->json([]);
        self::assertSame([], $again['changes']);
        $written = $this->config();
        self::assertSame('unchanged', $this->json(['--accept=answers', '--evidence-sha256=' . $again['evidence_sha256'], '--yes'])['status']);
        self::assertSame($written, $this->config());
    }

    public function testOnlyTheReviewedResultCanBeWritten(): void
    {
        $this->answers(['git_actions.push' => 'ask']);
        $digest = $this->json([])['evidence_sha256'];
        self::assertStringContainsString('--accept=answers', $this->refused(['--yes']));
        self::assertStringContainsString('--accept=answers', $this->refused(['--yes', '--evidence-sha256=' . $digest]));
        self::assertStringContainsString('excludes --dry-run', $this->refused(['--yes', '--dry-run', '--accept=answers', '--evidence-sha256=' . $digest]));
        self::assertStringContainsString('each once', $this->refused(['--answers=other.json']));

        $this->answers(['git_actions.push' => 'permitted']);
        self::assertStringContainsString('changed since review', $this->refused(['--yes', '--accept=answers', '--evidence-sha256=' . $digest]));
        $this->answers(['git_actions.push' => 'ask']);
        file_put_contents($this->root . '/.agent-loop/init.json', self::CONFIG . "\n");
        self::assertStringContainsString('changed since review', $this->refused(['--yes', '--accept=answers', '--evidence-sha256=' . $digest]));
        self::assertSame(self::CONFIG . "\n", $this->config());
    }

    /** @param array<string, mixed> $answers */
    #[DataProvider('unfinishedAnswers')]
    public function testAnswersThatCannotBeWrittenWholeAreRefusedWhole(string $config, array $answers, string $reason): void
    {
        file_put_contents($this->root . '/.agent-loop/init.json', $config);
        $this->answers(['map.paths' => ['src'], ...$answers]);

        self::assertStringContainsString($reason, $this->refused([]));
        self::assertSame($config, $this->config());
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function unfinishedAnswers(): iterable
    {
        yield 'an invalid section needs every review answer' => ['{"review":{"reviewers":[]}}', ['review.attention_every_changes_required' => 5], 'Answer every review question'];
        yield 'an invalid section of git actions' => ['{"git_actions":"none"}', ['git_actions.push' => 'ask'], 'git_actions.push: Repair the invalid init.json'];
        yield 'a prose profile that required reviewers rule out' => ['{"planning":{"prose_review_profile":"manual"}}', ['review.required_reviewers' => ['security']], 'planning.prose_review_profile manual conflicts'];
        yield 'a file that is not JSON' => ['{', [], 'malformed JSON'];
    }

    public function testAnInvalidReviewSectionIsReplacedWholeAndAnEmptyOneRemoved(): void
    {
        file_put_contents($this->root . '/.agent-loop/init.json', '{"review":{"reviewers":[],"other":1}}');
        $this->answers(['review.attention_every_changes_required' => 5, 'review.reviewers' => 'preset', 'review.required_reviewers' => []]);
        // The preview names every value that goes with the section, also the ones no answer is about.
        self::assertSame([
            ['review.attention_every_changes_required', null, 5],
            ['review.reviewers', [], null],
            ['review.required_reviewers', null, null],
            ['review.other', 1, null],
        ], array_map(static fn (array $change): array => [$change['id'], $change['before'], $change['after']], $this->json([])['changes']));
        $this->apply();
        self::assertSame(['review' => ['attention_every_changes_required' => 5]], json_decode($this->config(), true, 512, JSON_THROW_ON_ERROR));

        file_put_contents($this->root . '/.agent-loop/init.json', "{\n\t\"review\": {\n\t\t\"reviewers\": [\"correctness\"]\n\t},\n\t\"paths\": {}\n}\n");
        $this->answers(['review.reviewers' => 'preset']);
        $this->apply();
        self::assertSame("{\n\t\"paths\": {}\n}\n", $this->config());
    }

    public function testThePreviewNamesTheStoredSkillsThatAreNotAvailableAnyMore(): void
    {
        $available = FirstPartyPackageCatalog::optionalAgentSkills($this->root)[0];
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode(['agent_skills' => [$available, 'gone']], JSON_THROW_ON_ERROR));
        $this->answers(['agent_skills.optional' => []]);

        self::assertSame([$available, 'gone'], $this->json([])['changes'][0]['before']);
    }

    public function testAProjectWithoutWorkflowStateIsNotScaffoldedByTheWay(): void
    {
        $this->remove($this->root . '/.agent-loop');
        $this->answers(['map.paths' => ['src']]);

        self::assertStringContainsString('setup scaffold', $this->refused([]));
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop');
    }

    private function remove(string $directory): void
    {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($directory);
    }

    /** @param array<string, mixed> $answers */
    private function answers(array $answers): void
    {
        file_put_contents($this->root . '/answers.json', json_encode(['version' => 14, 'answers' => $answers], JSON_THROW_ON_ERROR));
    }

    private function config(): string
    {
        return (string) file_get_contents($this->root . '/.agent-loop/init.json');
    }

    private function apply(): void
    {
        self::assertSame('applied', $this->json(['--accept=answers', '--evidence-sha256=' . $this->json([])['evidence_sha256'], '--yes'])['status']);
    }

    /**
     * @param list<string> $options
     *
     * @return array<string, mixed>
     */
    private function json(array $options): array
    {
        $process = $this->process($options);
        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param list<string> $options */
    private function refused(array $options): string
    {
        $process = $this->process($options);
        self::assertSame(1, $process->getExitCode());
        self::assertSame('', $process->getOutput());

        return $process->getErrorOutput();
    }

    /** @param list<string> $options */
    private function process(array $options): Process
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', 'setup', 'apply', '--answers=answers.json', ...$options], $this->root, ['AGENT_LOOP_INTERACTION_DIR' => $this->root . '/preferences']);
        $process->run();

        return $process;
    }
}
