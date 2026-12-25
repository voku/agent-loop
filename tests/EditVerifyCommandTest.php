<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\Edit\EditCommand;
use voku\AgentLoop\Edit\Verify\VerificationBundle;
use voku\AgentLoop\Tests\Support\CachedAgentMapBuilder;
use voku\AgentMap\Index\IndexWriter;
use PHPUnit\Framework\Attributes\Group;

/**
 * Drives the real chain: `edit` compiles a plan and writes the answer sheet, the answers are filled
 * in the way an agent would, and `edit verify` grades them against the key it never saw.
 */
#[Group('slow')]
final class EditVerifyCommandTest extends TestCase
{
    private string $root;
    private string $bundle;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-edit-verify-' . bin2hex(random_bytes(6));
        $this->bundle = $this->root . '/.agent-loop/edit/EDIT-VERIFY';
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/UserService.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Demo;

        final class UserService
        {
            public function save(bool $active): void
            {
                if (!$active) {
                    return;
                }
            }
        }
        PHP);
        file_put_contents($this->root . '/src/UserController.php', <<<'PHP'
        <?php

        declare(strict_types=1);

        namespace Demo;

        final class UserController
        {
            public function submit(UserService $service): void
            {
                $service->save(true);
            }
        }
        PHP);
    }

    protected function tearDown(): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    public function testGradesCorrectAnswersAgainstTheKeyItNeverSaw(): void
    {
        $this->runEdit();
        $key = $this->key();
        $this->answer(static function (string $probeId) use ($key): array {
            $accepted = $key['probes'][$probeId]['accepted_answers'] ?? [];

            return is_array($accepted) && isset($accepted[0]) ? [(string) $accepted[0]] : [];
        });

        $output = $this->verify();

        $result = $this->verificationResult();
        self::assertGreaterThan(0, $result['knowledge_probes']['passed'], 'the fixture must produce at least one probe');
        self::assertSame(0, $result['knowledge_probes']['failed']);
        self::assertSame(0, $result['knowledge_probes']['missing']);
        self::assertStringContainsString('Edit verification:', $output);
        self::assertSame('sha256:' . hash('sha256', (string) file_get_contents($this->planFile())), $result['verification_plan_sha256']);
    }

    public function testAWrongProbeAnswerFailsAndIsReportedAsFailedNotMissing(): void
    {
        $this->runEdit();
        $this->answer(static fn (string $probeId): array => ['method:Demo\\Nope::nope']);

        $exit = $this->verifyExitCode();
        $result = $this->verificationResult();

        self::assertSame(1, $exit);
        self::assertSame('failed', $result['status']);
        self::assertSame(0, $result['knowledge_probes']['passed']);
        self::assertSame(0, $result['knowledge_probes']['missing'], 'a wrong answer is not a missing answer');
        self::assertGreaterThan(0, $result['knowledge_probes']['failed']);
    }

    public function testAnUnansweredProbeIsMissingRatherThanFailed(): void
    {
        $this->runEdit();

        self::assertSame(1, $this->verifyExitCode());

        $result = $this->verificationResult();
        self::assertSame('failed', $result['status']);
        self::assertSame(0, $result['knowledge_probes']['failed']);
        self::assertGreaterThan(0, $result['knowledge_probes']['missing']);
    }

    public function testTheTargetOfARealEditIsResolvedInThePostEditMap(): void
    {
        $this->runEdit('--runner=mechanical', '--replace-old=!$active', '--replace-new=$active === false');
        $source = (string) file_get_contents($this->root . '/src/UserService.php');
        self::assertStringContainsString('if ($active === false) {', $source);

        $gates = $this->resultAfterVerify()['gates'];
        self::assertSame('passed', $gates['post_edit_map_fresh']);
        self::assertSame('passed', $gates['target_resolvable']);

        file_put_contents($this->root . '/src/UserService.php', str_replace('function save(', 'function store(', $source));
        self::assertSame('failed', $this->resultAfterVerify()['gates']['target_resolvable'], 'A target that is gone still fails.');
    }

    public function testATargetWithoutANamespaceIsNotTheClassOfThisNameInANamespace(): void
    {
        $file = $this->root . '/src/UserService.php';
        file_put_contents($file, str_replace("namespace Demo;\n", '', (string) file_get_contents($file)));
        ob_start();
        $exit = (new EditCommand($this->root))->run(['UserService::save', '--task=EDIT-VERIFY', '--map-paths=src', '--dry-run', '--', 'Reject inactive users.']);
        ob_end_clean();
        self::assertSame(0, $exit);
        self::assertSame('passed', $this->resultAfterVerify()['gates']['target_resolvable']);

        file_put_contents($file, str_replace('final class', "namespace Demo;\n\nfinal class", (string) file_get_contents($file)));
        self::assertSame('failed', $this->resultAfterVerify()['gates']['target_resolvable']);
    }

    /** The second UserService is a conflict in every map that holds both. */
    public function testAnEditAndItsVerificationKeepTheScopeOfAStaleMap(): void
    {
        mkdir($this->root . '/src/legacy');
        copy($this->root . '/src/UserService.php', $this->root . '/src/legacy/UserService.php');
        $this->runEdit('--map-exclude=~^src/legacy/~', '--dry-run');
        file_put_contents($this->root . '/src/UserController.php', "\n// one more line\n", FILE_APPEND);

        $request = $this->requestOfAnEditWithoutMapOptions();

        self::assertSame(['src'], $request['map_paths']);
        self::assertSame(['~^src/legacy/~'], $request['map_excludes']);
        self::assertSame('passed', $this->resultAfterVerify()['gates']['target_resolvable']);
    }

    /** `quick` builds such a map in a project without one. */
    public function testTheVerificationKeepsTheScopeOfAMapOfTaskFiles(): void
    {
        mkdir($this->root . '/src/legacy');
        copy($this->root . '/src/UserService.php', $this->root . '/src/legacy/UserService.php');
        (new IndexWriter())->write(
            CachedAgentMapBuilder::build($this->root, ['src/UserService.php']),
            $this->root . '/.agent-loop/map/php-symbols.json',
        );

        $request = $this->requestOfAnEditWithoutMapOptions();

        self::assertSame(['src/UserService.php'], $request['map_paths']);
        self::assertSame([], $request['map_excludes']);
        $gates = $this->resultAfterVerify()['gates'];
        self::assertSame('passed', $gates['post_edit_map_fresh']);
        self::assertSame('passed', $gates['target_resolvable']);
    }

    /** Such as another worktree: the project does not hold the edited files, so its state proves nothing about them. */
    public function testAnEditInAnotherDirectoryIsNotVerifiedAgainstTheProject(): void
    {
        mkdir($this->root . '/copy/src', 0o775, true);
        copy($this->root . '/src/UserService.php', $this->root . '/copy/src/UserService.php');
        $this->runEdit('--map-root=copy', '--runner=mechanical', '--replace-old=!$active', '--replace-new=$active === false');
        self::assertStringContainsString('$active === false', (string) file_get_contents($this->root . '/copy/src/UserService.php'));
        self::assertStringNotContainsString('$active === false', (string) file_get_contents($this->root . '/src/UserService.php'));

        self::assertStringContainsString('The edit changed files in ' . $this->root . '/copy, but this check reads ' . $this->root . '.', $this->verify());
        $gates = $this->verificationResult()['gates'];
        self::assertSame('not_run', $gates['post_edit_map_fresh']);
        self::assertSame('not_run', $gates['target_resolvable']);
    }

    /** Closing a task reads the verdict of its bundle, without asking which edit it is about. */
    public function testAnEditRemovesTheVerdictOfTheEditBeforeIt(): void
    {
        $this->runEdit('--runner=mechanical', '--replace-old=!$active', '--replace-new=$active === false');
        $this->verify();
        self::assertFileExists($this->bundle . '/verification-result.json');

        $this->runEdit('--runner=mechanical', '--replace-old=$active === false', '--replace-new=!$active');
        self::assertFileDoesNotExist($this->bundle . '/verification-result.json');
    }

    /** Its plan is the one of the first edit again once that edit was taken back, so the records of both would fit together. */
    public function testAnEditWhoseRunnerFailsLeavesNoRecordOfTheEditBeforeIt(): void
    {
        $source = (string) file_get_contents($this->root . '/src/UserService.php');
        $this->runEdit('--runner=mechanical', '--replace-old=!$active', '--replace-new=$active === false');
        file_put_contents($this->root . '/src/UserService.php', $source);

        ob_start();
        $exit = (new EditCommand($this->root))->run(['Demo\\UserService::save', '--task=EDIT-VERIFY', '--map-paths=src', '--runner=mechanical', '--replace-old=!$typo', '--replace-new=$active === false', '--', 'Compare with false.']);
        ob_end_clean();

        self::assertSame(1, $exit);
        self::assertSame(2, $this->verifyExitCode());
        self::assertFileDoesNotExist($this->bundle . '/verification-result.json');
    }

    public function testARunnerThatChangesNoFileIsNotVerified(): void
    {
        exec('git init -q ' . escapeshellarg($this->root));
        $this->runEdit('--runner=command', '--runner-command=true');

        $gates = $this->resultAfterVerify()['gates'];
        self::assertSame('passed', $gates['runner_exit']);
        self::assertSame('not_run', $gates['php_lint_changed_files']);
    }

    public function testDeclaredCommandsAreNotExecutedWithoutOptInAndDoNotCountAsPassed(): void
    {
        $this->runEdit();
        $result = $this->resultAfterVerify();

        $commandGates = array_values(array_filter(
            $result['details']['gates'],
            static fn (array $gate): bool => in_array($gate['kind'], ['approved_validation_command', 'agent_loop_verify'], true),
        ));
        self::assertNotSame([], $commandGates, 'the fixture plan must declare at least one command gate');
        foreach ($commandGates as $gate) {
            self::assertSame('not_run', $gate['status']);
        }
        self::assertSame('failed', $result['objective_gate'], 'a required gate that did not run must not pass');
    }

    public function testRefusesToGradeAnAnswerSheetBoundToADifferentPlan(): void
    {
        $this->runEdit();
        $result = json_decode((string) file_get_contents($this->bundle . '/agent-result.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        $result['verification_plan_sha256'] = 'sha256:' . str_repeat('0', 64);
        file_put_contents($this->bundle . '/agent-result.json', json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        self::assertSame(2, $this->verifyExitCode(), 'a mismatched binding is a hard stop, not a failed gate');
        self::assertFileDoesNotExist($this->bundle . '/verification-result.json');
    }

    public function testRefusesAResultThatBoundNoPlanBecauseThePlanWasUnreadableAtEditTime(): void
    {
        $this->runEdit();
        // What VerificationPlanBinding writes when the owner reader rejected the plan during the edit.
        $result = json_decode((string) file_get_contents($this->bundle . '/agent-result.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        $result['verification_plan_sha256'] = null;
        $result['verification_plan_error'] = 'Verification plan knowledge_probes must be a JSON array';
        file_put_contents($this->bundle . '/agent-result.json', json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        // A repair can change the plan bytes while leaving the old key behind.
        file_put_contents($this->planFile(), "\n", FILE_APPEND);

        self::assertSame(2, $this->verifyExitCode(), 'a result without a plan binding is refused, even against an intact plan');
        self::assertFileDoesNotExist($this->bundle . '/verification-result.json');
        try {
            \voku\AgentLoop\Edit\Verify\VerificationBundle::load($this->bundle);
            self::fail('The damaged edit must not be graded.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('knowledge_probes must be a JSON array', $exception->getMessage());
            self::assertStringContainsString('re-run the edit', $exception->getMessage());
        }
    }

    public function testTamperedStoredPlanErrorCannotInjectVerifierOutput(): void
    {
        $this->runEdit();
        $file = $this->bundle . '/agent-result.json';
        $result = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        $result['verification_plan_sha256'] = null;
        $result['verification_plan_error'] = "SENSITIVE_MARKER\\nforged error";
        file_put_contents($file, json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        self::assertSame(2, $this->verifyExitCode());
        self::assertFileDoesNotExist($this->bundle . '/verification-result.json');
        try {
            VerificationBundle::load($this->bundle);
            self::fail('A result without a plan binding must not be graded.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('Verification plan is unreadable or invalid', $exception->getMessage());
            self::assertStringContainsString('re-run the edit', $exception->getMessage());
            self::assertStringNotContainsString('SENSITIVE_MARKER', $exception->getMessage());
            self::assertStringNotContainsString('forged error', $exception->getMessage());
        }
    }

    public function testRefusesToGradeAgainstAStructurallyDamagedPlanEvenWhenEveryHashAgrees(): void
    {
        $this->runEdit();
        $plan = json_decode((string) file_get_contents($this->planFile()), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($plan);
        // Valid JSON, wrong shape: before the owner reader this graded as a plan without probes.
        $plan['knowledge_probes'] = 'kaputt';
        $damaged = (string) json_encode($plan, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        file_put_contents($this->planFile(), $damaged);
        $sha = 'sha256:' . hash('sha256', $damaged);
        foreach ([$this->bundle . '/recall/verification-key.json' => 'plan_sha256', $this->bundle . '/agent-result.json' => 'verification_plan_sha256'] as $file => $field) {
            $document = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($document);
            $document[$field] = $sha;
            file_put_contents($file, json_encode($document, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        }

        self::assertSame(2, $this->verifyExitCode(), 'a damaged plan is a hard stop, not a graded run');
        self::assertFileDoesNotExist($this->bundle . '/verification-result.json');

        // The refusal is the owner reader's shape check, not any other verify precondition.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('knowledge_probes must be a JSON array');
        VerificationBundle::load($this->bundle);
    }

    public function testVerificationDoesNotTouchTheSharedMapIndex(): void
    {
        $this->runEdit();
        $shared = $this->root . '/.agent-loop/map/php-symbols.json';
        self::assertFileExists($shared);
        $before = (string) file_get_contents($shared);

        file_put_contents($this->root . '/src/UserService.php', (string) file_get_contents($this->root . '/src/UserService.php') . "\n// edited after the map was built\n");
        $this->verify();

        self::assertSame($before, (string) file_get_contents($shared), 'grading must not mutate state the next task reads');
    }

    private function runEdit(string ...$runner): void
    {
        ob_start();
        $exit = (new EditCommand($this->root))->run([
            'Demo\\UserService::save',
            '--task=EDIT-VERIFY',
            '--map-paths=src',
            ...($runner === [] ? ['--dry-run'] : array_values($runner)),
            '--',
            'Reject inactive users before persistence.',
        ]);
        ob_end_clean();

        self::assertSame(0, $exit);
        self::assertFileExists($this->bundle . '/agent-result.json');
    }

    /** @return array<string, mixed> */
    private function requestOfAnEditWithoutMapOptions(): array
    {
        ob_start();
        $exit = (new EditCommand($this->root))->run([
            'Demo\\UserService::save',
            '--task=EDIT-VERIFY',
            '--runner=mechanical',
            '--replace-old=!$active',
            '--replace-new=$active === false',
            '--',
            'Compare with false.',
        ]);
        ob_end_clean();

        self::assertSame(0, $exit);
        $request = json_decode((string) file_get_contents($this->bundle . '/request.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($request);

        /** @var array<string, mixed> $request */
        return $request;
    }

    /** @param callable(string): list<string> $answerFor */
    private function answer(callable $answerFor): void
    {
        $file = $this->bundle . '/agent-result.json';
        $result = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($result);

        $answers = [];
        foreach (array_keys($result['probe_answers']) as $probeId) {
            $answers[(string) $probeId] = $answerFor((string) $probeId);
        }
        $result['probe_answers'] = $answers;
        file_put_contents($file, json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
    }

    private function verify(): string
    {
        ob_start();
        (new EditCommand($this->root))->run(['verify', '--bundle=' . $this->bundle]);

        return (string) ob_get_clean();
    }

    private function verifyExitCode(): int
    {
        ob_start();
        $exit = (new EditCommand($this->root))->run(['verify', '--bundle=' . $this->bundle]);
        ob_end_clean();

        return $exit;
    }

    /** @return array<string, mixed> */
    private function resultAfterVerify(): array
    {
        $this->verify();

        return $this->verificationResult();
    }

    /** @return array<string, mixed> */
    private function verificationResult(): array
    {
        $decoded = json_decode((string) file_get_contents($this->bundle . '/verification-result.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function planFile(): string
    {
        return $this->bundle . '/recall/verification-plan.json';
    }

    /** @return array<string, mixed> */
    private function key(): array
    {
        $decoded = json_decode((string) file_get_contents($this->bundle . '/recall/verification-key.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
