<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentLoop\Init\InitApplyCommand;
use voku\AgentLoop\Init\InitLanguageConfigWriter;
use voku\AgentLoop\Init\InitPlanCommand;

/** @internal */
final class InitApplyCommandTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-init-apply-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->root . '/.agent-loop', 0o700, true));
    }

    protected function tearDown(): void
    {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testOnlyExplicitAcceptedLanguageCanBeWrittenAndUnknownKeysSurvive(): void
    {
        $configPath = $this->root . '/.agent-loop/init.json';
        $original = '{"version":1,"prompting":{"language":"de-DE","blindspots":{"tone":"direct"}},"other":{"keep":[1,2]}}';
        file_put_contents($configPath, $original);

        $plan = (new InitPlanCommand($this->root))->inspect('fr-FR');
        $args = [
            '--language=fr-FR',
            '--evidence-sha256=' . $plan['evidence_sha256'],
            '--accept=prompting.language',
        ];
        $command = new InitApplyCommand($this->root);

        ob_start();
        try {
            $exit = $command->run([...$args, '--dry-run']);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertSame(0, $exit);
        self::assertSame('dry_run', json_decode($output, true, 512, JSON_THROW_ON_ERROR)['status']);
        self::assertSame($original, file_get_contents($configPath));
        self::assertFileDoesNotExist($this->root . '/.agent-loop/.init-language.lock');

        ob_start();
        try {
            $exit = $command->run([...$args, '--yes']);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertSame(0, $exit);
        self::assertSame('applied', json_decode($output, true, 512, JSON_THROW_ON_ERROR)['status']);
        $decoded = json_decode((string) file_get_contents($configPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('fr-fr', $decoded['prompting']['language']);
        self::assertSame('direct', $decoded['prompting']['blindspots']['tone']);
        self::assertSame([1, 2], $decoded['other']['keep']);

        $current = (new InitPlanCommand($this->root))->inspect('fr-FR');
        self::assertSame([], $current['review_diffs']);
        self::assertSame('unchanged', (new InitLanguageConfigWriter($this->root))->apply('fr-fr', $current['evidence_sha256']));
    }

    public function testPlanningApplyWarnsAboutInvalidSiblingAndAllowsItsRepair(): void
    {
        $path = $this->root . '/.agent-loop/init.json';
        $original = '{"planning":{"prose_review_profile":"invalid"}}';
        file_put_contents($path, $original);
        $run = function (string $key, string $value, string $mode): \Symfony\Component\Process\Process {
            $plan = (new InitPlanCommand($this->root))->inspectPlanning($key, $value);
            $process = new \Symfony\Component\Process\Process([PHP_BINARY, dirname(__DIR__) . '/bin/agent-loop', 'setup', 'apply', '--planning-key=' . $key, '--planning-value=' . $value, '--evidence-sha256=' . $plan['evidence_sha256'], '--accept=planning', $mode], $this->root);
            $process->run();
            self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());
            return $process;
        };
        foreach (['--dry-run', '--yes'] as $mode) {
            $process = $run('blindspot_policy', 'when_evidence', $mode);
            self::assertStringContainsString('planning.prose_review_profile', $process->getErrorOutput());
            self::assertStringContainsString('before starting a governed Run', $process->getErrorOutput());
            self::assertSame($mode === '--yes' ? 'applied' : 'dry_run', json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR)['status']);
            if ($mode === '--dry-run') {
                self::assertSame($original, file_get_contents($path));
            }
        }
        $repair = $run('prose_review_profile', 'standard', '--yes');
        self::assertSame('', $repair->getErrorOutput());
        $config = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['prose_review_profile' => 'standard', 'blindspot_policy' => 'when_evidence'], $config['planning']);
        file_put_contents($path, '{"planning":{"prose_review_profile":"manual"},"review":{"required_reviewers":["correctness"]}}');
        $conflict = $run('blindspot_policy', 'when_evidence', '--dry-run');
        self::assertStringContainsString('planning.prose_review_profile manual', $conflict->getErrorOutput());
        self::assertStringContainsString('review.required_reviewers', $conflict->getErrorOutput());
        self::assertStringContainsString('planning recommendations will be unavailable', $conflict->getErrorOutput());
        self::assertSame('', $run('prose_review_profile', 'standard', '--dry-run')->getErrorOutput());
        file_put_contents($path, '{"planning":{"unsupported":true}}');
        self::assertStringContainsString('planning has unknown setting unsupported', $run('blindspot_policy', 'when_evidence', '--dry-run')->getErrorOutput());
    }

    public function testStaleOrUnapprovedEvidenceCannotChangeExistingFile(): void
    {
        $configPath = $this->root . '/.agent-loop/init.json';
        file_put_contents($configPath, '{"version":1,"prompting":{"language":"de"}}');
        $plan = (new InitPlanCommand($this->root))->inspect('fr');
        $command = new InitApplyCommand($this->root);
        $valid = ['--language=fr', '--evidence-sha256=' . $plan['evidence_sha256'], '--accept=prompting.language'];

        foreach ([
            ['--language=fr', '--evidence-sha256=' . $plan['evidence_sha256'], '--yes'],
            ['--language=fr', '--evidence-sha256=' . str_repeat('0', 64), '--accept=prompting.language', '--yes'],
            [...$valid, '--yes', '--dry-run'],
            [...$valid, '--accept=prompting.language'],
            ['--language=../escape', '--evidence-sha256=' . $plan['evidence_sha256'], '--accept=prompting.language', '--yes'],
        ] as $args) {
            ob_start();
            try {
                $exit = $command->run($args);
                $stdout = (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }
            self::assertSame(1, $exit);
            self::assertSame('', $stdout);
        }
        self::assertFileDoesNotExist($this->root . '/.agent-loop/.init-language.lock');

        file_put_contents($configPath, '{"version":1,"prompting":{"language":"es"},"new":"owner-edit"}');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Setup evidence changed');
        (new InitLanguageConfigWriter($this->root))->apply('fr', $plan['evidence_sha256']);
    }

    public function testDifferentLanguageCannotReuseReviewedEvidenceInCliOrLockedWriter(): void
    {
        $path = $this->root . '/.agent-loop/init.json';
        $original = '{"version":1,"prompting":{"language":"de"}}';
        file_put_contents($path, $original);
        $reviewed = (new InitPlanCommand($this->root))->inspect('fr-FR');

        ob_start();
        try {
            $exit = (new InitApplyCommand($this->root))->run([
                '--language=ja',
                '--evidence-sha256=' . $reviewed['evidence_sha256'],
                '--accept=prompting.language',
                '--yes',
            ]);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertSame(1, $exit);
        self::assertSame('', $output);
        self::assertSame($original, file_get_contents($path));

        try {
            (new InitLanguageConfigWriter($this->root))->apply('ja', $reviewed['evidence_sha256']);
            self::fail('Locked writer accepted evidence reviewed for a different language.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('Setup evidence changed', $exception->getMessage());
        }

        self::assertSame($original, file_get_contents($path));
    }

    public function testSymlinkedConfigTargetCannotBeOverwritten(): void
    {
        $outside = $this->root . '/outside.json';
        file_put_contents($outside, '{"version":1}');
        $configPath = $this->root . '/.agent-loop/init.json';
        self::assertTrue(symlink($outside, $configPath));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Symlinked project config is not supported');
        (new InitLanguageConfigWriter($this->root))->apply('de', str_repeat('0', 64));
    }

    public function testNewConfigCanBeCreatedOnlyWithExplicitApproval(): void
    {
        $plan = (new InitPlanCommand($this->root))->inspect('de-DE');
        $configPath = $this->root . '/.agent-loop/init.json';
        $command = new InitApplyCommand($this->root);
        $args = [
            '--language=de-DE',
            '--evidence-sha256=' . $plan['evidence_sha256'],
            '--accept=prompting.language',
            '--yes',
        ];

        ob_start();
        try {
            $exit = $command->run($args);
            $json = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        self::assertSame(0, $exit);
        self::assertSame('applied', json_decode($json, true, 512, JSON_THROW_ON_ERROR)['status']);
        $saved = json_decode((string) file_get_contents($configPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $saved['version']);
        self::assertSame('de-de', $saved['prompting']['language']);
    }
}
