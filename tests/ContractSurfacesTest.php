<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentLoop\Dispatcher;
use voku\AgentLoop\ProjectLayout;
use voku\AgentLoop\Run\RunManifest;
use voku\AgentLoop\Tests\Support\ManualProfileLifecycleFixture;
use voku\AgentLoop\Workflow\ContractSurface;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\TaskContractStore;
use voku\AgentLoop\Workflow\WorkflowPlanCommand;

/**
 * #1492: a Contract may declare typed surfaces; the approval card shows them, a full revision restates
 * them, a scope-only amendment keeps them, and a complete finish returns advisory developer hints that
 * never change completion, the next action, blockers or Learning.
 */
final class ContractSurfacesTest extends TestCase
{
    private const string TASK = 'SURF-1';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-contract-surfaces-' . bin2hex(random_bytes(5));
        if (!mkdir($this->root . '/src', 0o775, true) && !is_dir($this->root . '/src')) {
            throw new RuntimeException('Unable to create the surfaces fixture root.');
        }
        $this->writeImplementation('Hello ');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function refusedSurfaces(): iterable
    {
        yield 'unknown kind' => [['ui', 'frontend'], 'Unknown Contract surface frontend'];
        yield 'duplicate kind' => [['cli', 'cli'], 'Contract surface cli is listed more than once'];
    }

    /** @param list<string> $surfaces */
    #[DataProvider('refusedSurfaces')]
    public function testAnUnknownOrRepeatedSurfaceIsRefusedAndNothingIsWritten(array $surfaces, string $message): void
    {
        $error = $this->planError(...$this->surfaceArguments($surfaces));

        self::assertStringContainsString($message, $error);
        self::assertNull((new TaskContractStore($this->root))->find(self::TASK), 'no Contract was written');
    }

    public function testSurfacesAreStoredInCanonicalOrderAndAbsentWithoutAny(): void
    {
        [$exit] = $this->plan('--surface', 'refactor', '--surface', 'cli', '--surface', 'ui');
        self::assertSame(0, $exit);
        $contract = (new TaskContractStore($this->root))->load(self::TASK);
        self::assertSame(['ui', 'cli', 'refactor'], $contract->surfaces);
        self::assertSame(['ui', 'cli', 'refactor'], $this->storedContract()['surfaces']);

        [$exit] = $this->plan('--supersede', '--clear-surfaces');
        self::assertSame(0, $exit);
        self::assertSame([], (new TaskContractStore($this->root))->load(self::TASK)->surfaces);
        self::assertArrayNotHasKey('surfaces', $this->storedContract(), 'a Contract without surfaces keeps its earlier bytes');
    }

    public function testAStoredSurfaceListThatIsNotCanonicalFailsClosed(): void
    {
        $this->plan('--surface', 'ui', '--surface', 'cli');
        $path = $this->contractPath();
        $stored = $this->storedContract();
        $stored['surfaces'] = ['cli', 'ui'];
        file_put_contents($path, json_encode($stored, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not in canonical order');
        (new TaskContractStore($this->root))->load(self::TASK);
    }

    public function testTheApprovalCardShowsSurfacesAndAFullRevisionListsTheirChangesInWhyNow(): void
    {
        $first = $this->planJson('--surface', 'cli', '--surface', 'ui');
        self::assertSame(['ui', 'cli'], $first['human_decision']['card']['subject']['surfaces']);

        // --surface on a supersession replaces the earlier surfaces; the card lists what changed.
        $second = $this->planJson('--supersede', '--surface', 'ui', '--surface', 'docs');
        self::assertSame(['ui', 'docs'], $second['human_decision']['card']['subject']['surfaces']);
        self::assertSame(['Surfaces: + docs', 'Surfaces: - cli'], $second['human_decision']['card']['why_now']['changes']);

        $third = $this->planJson('--supersede', '--clear-surfaces');
        self::assertArrayNotHasKey('surfaces', $third['human_decision']['card']['subject']);
        self::assertSame(['Surfaces: - ui', 'Surfaces: - docs'], $third['human_decision']['card']['why_now']['changes']);
    }

    /**
     * A revision keeps surfaces unless they are explicitly replaced or cleared, with or without --supersede, as
     * a revision keeps its pre-review list (#1492, #1518). Every outcome is an unapproved candidate; only an
     * explicit change shows up as a Surfaces change on the card.
     *
     * @return iterable<string, array{0: list<string>, 1: list<string>, 2: list<string>, 3: list<string>}>
     */
    public static function supersessions(): iterable
    {
        $cases = [
            'unchanged' => [['cli'], [], ['cli'], []],
            'added' => [[], ['--surface', 'auth'], ['auth'], ['Surfaces: + auth']],
            'added to existing' => [['cli'], ['--surface', 'cli', '--surface', 'auth'], ['cli', 'auth'], ['Surfaces: + auth']],
            'replaced' => [['cli'], ['--surface', 'ui'], ['ui'], ['Surfaces: + ui', 'Surfaces: - cli']],
            'removed' => [['cli', 'docs'], ['--clear-surfaces'], [], ['Surfaces: - cli', 'Surfaces: - docs']],
            'historical without surfaces' => [[], [], [], []],
        ];
        foreach ($cases as $name => [$before, $arguments, $after, $changes]) {
            yield 'supersede, ' . $name => [$before, ['--supersede', ...$arguments], $after, $changes];
            yield 'plain revision, ' . $name => [$before, $arguments, $after, $changes];
        }
    }

    /**
     * @param list<string> $before
     * @param list<string> $arguments
     * @param list<string> $after
     * @param list<string> $changes
     */
    #[DataProvider('supersessions')]
    public function testSupersessionKeepsSurfacesUnlessExplicitlyReplacedOrCleared(array $before, array $arguments, array $after, array $changes): void
    {
        $this->plan(...$this->surfaceArguments($before));
        $contracts = new TaskContractStore($this->root);
        $contracts->approve(self::TASK, 'lars', 1);

        $result = $this->planJson(...$arguments);

        self::assertSame('decision_required', $result['next_action_kind']);
        $contract = $contracts->load(self::TASK);
        self::assertSame(2, $contract->revision);
        self::assertSame(TaskContract::CANDIDATE, $contract->status);
        self::assertFalse($contract->hasCarriedApproval());
        self::assertNull($contract->approvedBy);
        self::assertSame($after, $contract->surfaces);
        self::assertSame($after, $result['human_decision']['card']['subject']['surfaces'] ?? []);
        self::assertSame($changes, array_values(array_filter(
            $result['human_decision']['card']['why_now']['changes'],
            static fn (string $change): bool => str_starts_with($change, 'Surfaces:'),
        )));
        if ($after === []) {
            self::assertArrayNotHasKey('surfaces', $this->storedContract(), 'no surfaces, no key');
        }
    }

    public function testClearSurfacesIsRefusedOnANewContractAndNothingIsWritten(): void
    {
        self::assertStringContainsString('a new Contract has no surfaces to clear', $this->planError('--clear-surfaces'));

        self::assertNull((new TaskContractStore($this->root))->find(self::TASK));
    }

    /** @return iterable<string, array{0: list<string>, 1: string}> */
    public static function refusedClearSurfaces(): iterable
    {
        yield 'with --surface' => [['--supersede', '--clear-surfaces', '--surface', 'ui'], 'do not combine it with --surface'];
        yield 'repeated' => [['--supersede', '--clear-surfaces', '--clear-surfaces'], '--clear-surfaces may be provided only once.'];
        yield 'with --add-scope' => [['--supersede', '--add-scope', 'tests/GreeterTest.php', '--clear-surfaces'], 'scope-only amendment'];
    }

    /** @param list<string> $arguments */
    #[DataProvider('refusedClearSurfaces')]
    public function testClearSurfacesIsRefusedWithConflictingOptionsAndNothingIsWritten(array $arguments, string $message): void
    {
        $this->plan('--surface', 'cli');
        $contracts = new TaskContractStore($this->root);
        $contracts->approve(self::TASK, 'lars', 1);
        $before = (string) file_get_contents($this->contractPath());

        self::assertStringContainsString($message, $this->planError(...$arguments));

        self::assertSame($before, file_get_contents($this->contractPath()), 'nothing was written');
    }

    public function testTheTextCardPrintsASurfacesLine(): void
    {
        [, $output] = $this->plan('--surface', 'auth');

        self::assertStringContainsString("Surfaces: auth\n", $output);
    }

    public function testAScopeOnlyAmendmentRefusesSurfacesAndKeepsTheExistingOnes(): void
    {
        $this->git('init', '-q');
        $this->git('config', 'user.email', 'fixture@example.invalid');
        $this->git('config', 'user.name', 'fixture');
        $this->commitFocusedTestPatterns();
        $this->plan('--surface', 'cli', '--base-commit', 'HEAD');
        $contracts = new TaskContractStore($this->root);
        $contracts->approve(self::TASK, 'lars', 1);

        $error = $this->planError('--supersede', '--add-scope', 'tests/GreeterTest.php', '--surface', 'ui');
        self::assertStringContainsString('scope-only amendment', $error);
        self::assertSame(1, $contracts->load(self::TASK)->revision, 'nothing was written');

        $carried = $this->planJson('--supersede', '--add-scope', 'tests/GreeterTest.php');
        self::assertSame('carried', $carried['approval']['state']);
        $contract = $contracts->load(self::TASK);
        self::assertSame(TaskContract::APPROVED, $contract->status);
        self::assertSame(1, $contract->approvalCarriedFromRevision);
        self::assertSame(['cli'], $contract->surfaces, 'a carried approval covers exactly the approved surfaces');
    }

    public function testAFullRevisionThatChangesSurfacesNeverInheritsTheEarlierApproval(): void
    {
        $this->git('init', '-q');
        $this->git('config', 'user.email', 'fixture@example.invalid');
        $this->git('config', 'user.name', 'fixture');
        $this->commitFocusedTestPatterns();
        $this->plan('--surface', 'cli', '--base-commit', 'HEAD');
        $contracts = new TaskContractStore($this->root);
        $contracts->approve(self::TASK, 'lars', 1);

        // The same scope plus a focused test file would carry; restating it as a full revision with another surface must not.
        $result = $this->planJson('--supersede', '--file', 'tests/GreeterTest.php', '--surface', 'cli', '--surface', 'auth', '--base-commit', 'HEAD');

        self::assertSame('decision_required', $result['next_action_kind']);
        self::assertArrayNotHasKey('approval', $result);
        $contract = $contracts->load(self::TASK);
        self::assertSame(TaskContract::CANDIDATE, $contract->status);
        self::assertFalse($contract->hasCarriedApproval());
        self::assertNull($contract->approvedBy);
        self::assertSame(['cli', 'auth'], $contract->surfaces);
        self::assertSame(['Scope: + tests/GreeterTest.php', 'Surfaces: + auth'], $result['human_decision']['card']['why_now']['changes']);
    }

    public function testHintsAreDeterministicAndPointOnlyAtContractScopeAndValidation(): void
    {
        $this->plan('--surface', 'data_query', '--surface', 'ui', '--surface', 'library');
        $contract = (new TaskContractStore($this->root))->load(self::TASK);

        $hints = ContractSurface::developerHints($contract);

        self::assertSame($hints, ContractSurface::developerHints((new TaskContractStore($this->root))->load(self::TASK)));
        $entryPoints = ['src/Greeter.php', 'php -l src/Greeter.php'];
        self::assertSame([
            ['surface' => 'ui', 'activity' => 'simulated-user and accessibility checks', 'entry_points' => $entryPoints, 'authority' => 'advisory'],
            ['surface' => 'data_query', 'activity' => 'performance, injection and isolation checks', 'entry_points' => $entryPoints, 'authority' => 'advisory'],
            ['surface' => 'library', 'activity' => 'consumer and compatibility tests', 'entry_points' => $entryPoints, 'authority' => 'advisory'],
        ], $hints);
    }

    public function testTaskHintsFollowTheContractGatingAndAManifestOffersThemOnlyWhenComplete(): void
    {
        $this->plan('--surface', 'cli');
        self::assertSame([], ContractSurface::developerHintsForTask($this->root, self::TASK), 'a candidate Contract offers none');

        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'approve', self::TASK, '--revision', '1', '--by', 'lars']), 'approve');
        $hints = ContractSurface::developerHintsForTask($this->root, self::TASK);
        self::assertSame(ContractSurface::developerHints((new TaskContractStore($this->root))->load(self::TASK)), $hints);
        self::assertSame('cli', $hints[0]['surface'] ?? null);

        self::assertSame($hints, ContractSurface::developerHintsForManifest($this->root, $this->manifest('complete')));
        foreach (['incomplete', 'ready_to_close', 'blocked', 'retired', 'an-unknown-state'] as $state) {
            self::assertSame([], ContractSurface::developerHintsForManifest($this->root, $this->manifest($state)), $state);
        }
        self::assertSame([], ContractSurface::developerHintsForTask($this->root, 'GH-9999'), 'no Contract, no hints');
    }

    public function testARejectedOrRetiredContractOffersNoTaskHints(): void
    {
        $this->plan('--surface', 'cli');
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'reject', self::TASK, '--revision', '1', '--by', 'lars', '--reason', 'Not this work.']), 'reject');
        self::assertSame([], ContractSurface::developerHintsForTask($this->root, self::TASK), 'rejected');

        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'retire', self::TASK, '--revision', '1', '--status', 'abandoned', '--by', 'lars', '--reason', 'Dropped.']), 'retire');
        self::assertTrue((new TaskContractStore($this->root))->load(self::TASK)->isRetired());
        self::assertSame([], ContractSurface::developerHintsForTask($this->root, self::TASK), 'retired');
        self::assertSame([], ContractSurface::developerHintsForManifest($this->root, $this->manifest('complete')));
    }

    public function testAMissingContractOffersNoHintsAndAnUnreadableOneThrows(): void
    {
        self::assertSame([], ContractSurface::developerHintsForTask($this->root, self::TASK));
        self::assertSame([], ContractSurface::developerHintsForManifest($this->root, $this->manifest('complete')));

        $this->plan('--surface', 'cli');
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'approve', self::TASK, '--revision', '1', '--by', 'lars']), 'approve');
        $files = glob($this->root . '/.agent-loop/contracts/' . self::TASK . '/contract.json');
        self::assertIsArray($files);
        self::assertCount(1, $files);
        file_put_contents($files[0], '{not json');

        self::assertSame([], ContractSurface::developerHintsForManifest($this->root, $this->manifest('running')));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid Contract JSON');
        ContractSurface::developerHintsForTask($this->root, self::TASK);
    }

    #[Group('slow')]
    public function testACompleteFinishAddsAdvisoryHintsWithoutChangingItsRouting(): void
    {
        $withSurfaces = $this->finishedRun('--surface', 'cli', '--surface', 'ui');
        $this->removeDirectory($this->root);
        mkdir($this->root . '/src', 0o775, true);
        $this->writeImplementation('Hello ');
        $without = $this->finishedRun();

        self::assertTrue($withSurfaces['complete']);
        $entryPoints = ['src/Greeter.php', 'php -l src/Greeter.php'];
        self::assertSame([
            ['surface' => 'ui', 'activity' => 'simulated-user and accessibility checks', 'entry_points' => $entryPoints, 'authority' => 'advisory'],
            ['surface' => 'cli', 'activity' => 'usage and error-path checks', 'entry_points' => $entryPoints, 'authority' => 'advisory'],
        ], $withSurfaces['developer_hints']);
        self::assertArrayNotHasKey('developer_hints', $without, 'no surfaces, no hints');
        foreach (['complete', 'next_action', 'next_action_kind', 'next_action_invocation', 'blockers', 'learning_maintenance', 'hooks'] as $key) {
            self::assertSame($without[$key] ?? null, $withSurfaces[$key] ?? null, $key . ' is unchanged by hints');
        }
        self::assertSame($without['manifest']['state'], $withSurfaces['manifest']['state']);
        self::assertSame($without['manifest']['learning'] ?? null, $withSurfaces['manifest']['learning'] ?? null);
        self::assertSame(
            array_keys($without),
            array_values(array_diff(array_keys($withSurfaces), ['developer_hints'])),
            'hints add one key and nothing else',
        );
    }

    #[Group('slow')]
    public function testAnIncompleteFinishOffersNoHints(): void
    {
        $this->plan('--surface', 'cli');
        $this->approveAndEnter();
        $this->writeImplementation('Hello ', '!');

        $payload = $this->finishJson([]);

        self::assertFalse($payload['complete']);
        self::assertArrayNotHasKey('developer_hints', $payload);
    }

    #[Group('slow')]
    public function testARejectedOrRetiredContractOffersNoHints(): void
    {
        $this->plan('--surface', 'cli');
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'reject', self::TASK, '--revision', '1', '--by', 'lars', '--reason', 'Not this work.']), 'reject');
        self::assertSame(TaskContract::REJECTED, (new TaskContractStore($this->root))->load(self::TASK)->status);
        self::assertArrayNotHasKey('developer_hints', $this->finishJson([]));

        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'retire', self::TASK, '--revision', '1', '--status', 'abandoned', '--by', 'lars', '--reason', 'Dropped.']), 'retire');
        self::assertTrue((new TaskContractStore($this->root))->load(self::TASK)->isRetired());
        $retired = $this->finishJson([]);
        self::assertArrayNotHasKey('developer_hints', $retired);
    }

    private function manifest(string $state): RunManifest
    {
        return new RunManifest(self::TASK, 'run:' . self::TASK . ':test', 'governed', $state, [], [], 'none');
    }

    /**
     * The guard in HostFrontDoorCommand::developerHints() offers hints only for an approved, unretired Contract.
     * No public path reaches it with another Contract: a complete finish needs an approved Contract, and only
     * a rejected revision can be retired. It is checked directly, with the approved Contract as control.
     */
    public function testTheHintGuardOffersHintsOnlyForAnApprovedUnretiredContract(): void
    {
        $hints = new \ReflectionMethod(HostFrontDoorCommand::class, 'developerHints');
        $command = new HostFrontDoorCommand($this->root);
        $contracts = new TaskContractStore($this->root);

        $this->plan('--surface', 'cli');
        self::assertSame([], $hints->invoke($command, self::TASK), 'candidate');

        $contracts->approve(self::TASK, 'lars', 1);
        self::assertSame(['cli'], array_column($hints->invoke($command, self::TASK), 'surface'), 'approved control');

        $this->planJson('--supersede');
        self::assertSame(['cli'], $contracts->load(self::TASK)->surfaces);
        self::assertSame([], $hints->invoke($command, self::TASK), 'superseded candidate');
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'reject', self::TASK, '--revision', '2', '--by', 'lars', '--reason', 'Not this work.']), 'reject');
        self::assertSame([], $hints->invoke($command, self::TASK), 'rejected');
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'retire', self::TASK, '--revision', '2', '--status', 'abandoned', '--by', 'lars', '--reason', 'Dropped.']), 'retire');
        self::assertTrue($contracts->load(self::TASK)->isRetired());
        self::assertSame([], $hints->invoke($command, self::TASK), 'retired');
        self::assertSame([], $hints->invoke($command, 'MISSING-1'), 'an unreadable Contract offers none');
    }

    /** @return array<string, mixed> */
    private function finishedRun(string ...$surfaceArguments): array
    {
        $this->plan(...$surfaceArguments);
        $this->approveAndEnter();
        $this->writeImplementation('Hello ', '!');
        $this->frontDoor('finish');
        $this->frontDoor('finish', ['--reviewed-report-sha256', $this->reviewSha256(), '--by', 'lars']);

        return $this->finishJson(['--learning', 'no_durable_learning', '--learning-reason', 'none', '--by', 'lars']);
    }

    private function approveAndEnter(): void
    {
        self::assertSame(0, $this->dispatch(['agent-loop', 'map', 'build', '--paths=src', '--backend=structural']), 'map build');
        self::assertSame(0, $this->dispatch(['agent-loop', 'workflow', 'approve', self::TASK, '--revision', '1', '--by', 'lars']), 'approve');
        self::assertSame(0, $this->frontDoor('enter')[0], 'enter');
    }

    /**
     * @param list<string> $rest
     * @return array<string, mixed>
     */
    private function finishJson(array $rest): array
    {
        [, $output] = $this->frontDoor('finish', [...$rest, '--details', '--format=json']);
        $payload = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return $payload;
    }

    private function reviewSha256(): string
    {
        ob_start();
        (new Dispatcher($this->root))->run(['agent-loop', 'workflow', 'status', self::TASK, '--details', '--format=json']);
        $status = json_decode((string) ob_get_clean(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($status);
        $sha = $status['manifest']['references']['review']['source']['sha256'] ?? null;
        self::assertIsString($sha);

        return $sha;
    }

    /**
     * @param list<string> $rest
     * @return array{0: int, 1: string}
     */
    private function frontDoor(string $command, array $rest = []): array
    {
        if ($command === 'enter') {
            ManualProfileLifecycleFixture::beforeEnter($this->root, self::TASK);
        }
        ob_start();
        $exit = (new HostFrontDoorCommand($this->root))->run($command, [self::TASK, ...$rest]);

        return [$exit, (string) ob_get_clean()];
    }

    /** @param list<string> $argv */
    private function dispatch(array $argv): int
    {
        ob_start();
        $exit = (new Dispatcher($this->root))->run($argv);
        ob_end_clean();

        return $exit;
    }

    /**
     * A plain plan of src/Greeter.php; a scope-only amendment passes its own options instead.
     *
     * @return array{0: int, 1: string}
     */
    private function plan(string ...$arguments): array
    {
        $scopeOnly = in_array('--add-scope', $arguments, true);
        $base = $scopeOnly ? [] : ['--file', 'src/Greeter.php', '--goal', 'Greet with emphasis.', '--validation', 'php -l src/Greeter.php'];
        ob_start();
        try {
            $exit = (new WorkflowPlanCommand($this->root))->run([self::TASK, '--by', 'lars', ...$base, ...array_values($arguments)]);
        } finally {
            $output = (string) ob_get_clean();
        }

        return [$exit, $output];
    }

    /** @return array<string, mixed> */
    private function planJson(string ...$arguments): array
    {
        [$exit, $output] = $this->plan(...[...$arguments, '--details', '--format=json']);
        self::assertSame(0, $exit, $output);
        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($result);

        return $result;
    }

    private function planError(string ...$arguments): string
    {
        [$exit, $output] = $this->plan(...[...$arguments, '--details', '--format=json']);
        self::assertSame(1, $exit, $output);
        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($result);
        self::assertSame('error', $result['status']);
        self::assertIsString($result['error']);

        return $result['error'];
    }

    /**
     * @param list<string> $surfaces
     * @return list<string>
     */
    private function surfaceArguments(array $surfaces): array
    {
        $arguments = [];
        foreach ($surfaces as $surface) {
            $arguments[] = '--surface';
            $arguments[] = $surface;
        }

        return $arguments;
    }

    private function contractPath(): string
    {
        return (new TaskContractStore($this->root))->load(self::TASK)->path;
    }

    /** @return array<string, mixed> */
    private function storedContract(): array
    {
        $stored = json_decode((string) file_get_contents($this->contractPath()), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($stored);

        return $stored;
    }

    private function commitFocusedTestPatterns(): void
    {
        $config = $this->root . '/' . ProjectLayout::CONFIG_RELATIVE;
        if (!is_dir(dirname($config))) {
            mkdir(dirname($config), 0o775, true);
        }
        file_put_contents($config, json_encode(['contract' => ['focused_test_paths' => ['tests/**/*Test.php']]], JSON_THROW_ON_ERROR));
        $this->git('add', '-A');
        $this->git('commit', '-q', '-m', 'fixture');
    }

    private function writeImplementation(string $greeting, string $suffix = ''): void
    {
        file_put_contents(
            $this->root . '/src/Greeter.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace Consumer;\n\nfinal class Greeter\n{\n    public function greet(string \$name): string\n    {\n        return '" . $greeting . "' . \$name . '" . $suffix . "';\n    }\n}\n",
        );
    }

    private function git(string ...$arguments): void
    {
        $process = proc_open(['git', ...array_values($arguments)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->root);
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to run git in the fixture.');
        }
        $stderr = stream_get_contents($pipes[2]);
        stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException('git ' . implode(' ', $arguments) . ' failed: ' . $stderr);
        }
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        ) as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($directory);
    }
}
