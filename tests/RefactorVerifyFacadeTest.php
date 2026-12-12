<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentEdit\EditEngine;
use voku\AgentEdit\Verify\MapManifestEvidence;
use voku\AgentLoop\Edit\Refactor\RefactorVerifyDispatchCommand;
use voku\AgentLoop\Init\RepositorySetupService;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\IndexWriter;
use voku\AgentLoop\Tests\Support\CachedAgentMapBuilder;

final class RefactorVerifyFacadeTest extends TestCase
{
    private const string PACKAGE_COPY = '.claude/skills/code-review-architecture';
    private const string PACKAGE_MENTION = self::PACKAGE_COPY . '/rules/arch-unidirectional-data-flow.md';
    private const array HOST_ENVIRONMENT = [
        'CLAUDE_SKILLS_DIR', 'CLAUDE_AGENTS_DIR', 'CODEX_HOME', 'CODEX_SKILLS_DIR', 'CODEX_AGENTS_DIR',
    ];

    private string $root;
    private ?string $localSkills = null;
    /** @var array<string, string|false> */
    private array $environment = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-refactor-verify-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        mkdir($this->root . '/.agent-loop/edit/RENAME-1', 0o775, true);
        mkdir($this->root . '/.agent-loop/map', 0o775, true);
        file_put_contents($this->root . '/src/Service.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Demo;

final class Service
{
}
PHP);
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            $value === false ? putenv($name) : putenv($name . '=' . $value);
        }
        if ($this->localSkills !== null) {
            exec('rm -rf ' . escapeshellarg($this->localSkills));
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    public function testFacadeVerifiesReceiptThroughAgentEditUsingLoopMapDefault(): void
    {
        $bundle = $this->prepareAppliedClassRename();

        $exit = (new RefactorVerifyDispatchCommand($this->root))->run([
            '--bundle=.agent-loop/edit/RENAME-1',
        ]);

        self::assertSame(0, $exit);
        $result = $this->json($bundle . '/verification-result.json');
        self::assertSame('passed', $result['status'] ?? null);
        self::assertSame('rename_plan_verification', $result['kind'] ?? null);
        self::assertSame('class_rename_plan', $result['plan']['type'] ?? null);
        self::assertSame(['src/RenamedService.php', 'src/Service.php'], $result['changed_files'] ?? null);
    }

    public function testFacadeReportsIncompleteAndExitsThreeForGitFreeMapScopedEvidence(): void
    {
        $bundle = $this->prepareAppliedClassRename(gitFree: true);

        ob_start();
        $exit = (new RefactorVerifyDispatchCommand($this->root))->run([
            '--bundle=.agent-loop/edit/RENAME-1',
        ]);
        $output = (string) ob_get_clean();

        self::assertSame(3, $exit);
        self::assertStringContainsString('verification: incomplete', $output);
        self::assertStringNotContainsString('verification: passed', $output);
        $result = $this->json($bundle . '/verification-result.json');
        self::assertSame('incomplete', $result['status'] ?? null);
        self::assertSame('scope_unproven', $result['scope']['status'] ?? null);
        self::assertSame('map_indexed_files', $result['scope']['proven'] ?? null);
        self::assertSame(['src/RenamedService.php', 'src/Service.php'], $result['changed_files'] ?? null);
    }

    public function testAnUnchangedFirstPartySkillCopyIsNotResidueWhileProjectDocsStillBlock(): void
    {
        // The installed agent-skills copy mentions `Cart $cart` in an example; the project's README mentions the
        // renamed class the same way. Only the README is the project's to fix (#1710, consumer journey of #1709).
        $this->installClaudeAssets();
        file_put_contents($this->root . '/README.md', "Pass a `Cart` to the checkout.\n");
        $bundle = $this->prepareAppliedClassRename(class: 'Cart', renamed: 'ShoppingCart');

        ob_start();
        $exit = (new RefactorVerifyDispatchCommand($this->root))->run(['--bundle=.agent-loop/edit/RENAME-1']);
        $output = (string) ob_get_clean();

        self::assertSame(3, $exit, $output);
        $residue = $this->json($bundle . '/verification-result.json')['residue'] ?? [];
        self::assertIsArray($residue);
        self::assertSame('open', $residue['status'] ?? null);
        self::assertSame(['README.md'], array_column($residue['references'] ?? [], 'path'));
        self::assertGreaterThanOrEqual(1, $residue['excluded'] ?? 0);
        self::assertContains(self::PACKAGE_COPY, $residue['unchanged_projections'] ?? []);

        file_put_contents($this->root . '/README.md', "Pass a `ShoppingCart` to the checkout.\n");
        ob_start();
        $fixedExit = (new RefactorVerifyDispatchCommand($this->root))->run(['--bundle=.agent-loop/edit/RENAME-1']);
        $fixedOutput = (string) ob_get_clean();

        self::assertSame(0, $fixedExit, $fixedOutput);
        self::assertSame('clear', $this->json($bundle . '/verification-result.json')['residue']['status'] ?? null);
        self::assertStringContainsString('Cart $cart', (string) file_get_contents($this->root . '/' . self::PACKAGE_MENTION));
    }

    public function testProjectAndLocalOwnedCopiesAndALocallyEditedPackageCopyStillBlock(): void
    {
        // All three projections below are managed; the two own skills and the package copy are even drift-`current`
        // before the edit. Only an unchanged copy of a first-party package is excluded.
        $this->installClaudeAssets(withOwnSkills: true);
        file_put_contents($this->root . '/' . self::PACKAGE_MENTION, "\nLocal team note.\n", FILE_APPEND);
        $bundle = $this->prepareAppliedClassRename(class: 'Cart', renamed: 'ShoppingCart');

        ob_start();
        $exit = (new RefactorVerifyDispatchCommand($this->root))->run(['--bundle=.agent-loop/edit/RENAME-1']);
        $output = (string) ob_get_clean();

        self::assertSame(3, $exit, $output);
        $residue = $this->json($bundle . '/verification-result.json')['residue'] ?? [];
        self::assertIsArray($residue);
        $paths = array_column($residue['references'] ?? [], 'path');
        self::assertContains('.claude/skills/cart-notes/SKILL.md', $paths, 'semantic_owner project');
        self::assertContains('.claude/skills/local-cart/SKILL.md', $paths, 'semantic_owner local');
        self::assertContains(self::PACKAGE_MENTION, $paths, 'locally edited first-party copy');
        self::assertContains('project-skills/cart-notes/SKILL.md', $paths, 'the project-owned source itself');
        $excluded = $residue['unchanged_projections'] ?? [];
        self::assertIsArray($excluded);
        foreach (['.claude/skills/cart-notes', '.claude/skills/local-cart', self::PACKAGE_COPY] as $copy) {
            self::assertNotContains($copy, $excluded);
        }
    }

    public function testAPackageCopyInsideItsOwnRepositoryStillBlocks(): void
    {
        // In voku/agent-skills itself the installed copy is the repository's own work, not a package copy. Today the
        // drift inspector already stops reporting it current; the owner check in the facade is the second guard.
        $this->installClaudeAssets();
        file_put_contents($this->root . '/composer.json', json_encode(['name' => 'voku/agent-skills'], JSON_THROW_ON_ERROR));
        $bundle = $this->prepareAppliedClassRename(class: 'Cart', renamed: 'ShoppingCart');

        ob_start();
        $exit = (new RefactorVerifyDispatchCommand($this->root))->run(['--bundle=.agent-loop/edit/RENAME-1']);
        $output = (string) ob_get_clean();

        self::assertSame(3, $exit, $output);
        $residue = $this->json($bundle . '/verification-result.json')['residue'] ?? [];
        self::assertIsArray($residue);
        self::assertContains(self::PACKAGE_MENTION, array_column($residue['references'] ?? [], 'path'));
        self::assertNotContains(self::PACKAGE_COPY, $residue['unchanged_projections'] ?? []);
    }

    public function testASymlinkedPackageCopyStillBlocks(): void
    {
        // The copy's content is unchanged, but it resolves through a symlink, so it is not proven to be the project
        // file the scan reports. Today the drift inspector already stops reporting it current; the facade's
        // realpath check is the second guard.
        $this->installClaudeAssets();
        mkdir($this->root . '/linked', 0o775, true);
        rename($this->root . '/' . self::PACKAGE_COPY, $this->root . '/linked/code-review-architecture');
        symlink($this->root . '/linked/code-review-architecture', $this->root . '/' . self::PACKAGE_COPY);
        $bundle = $this->prepareAppliedClassRename(class: 'Cart', renamed: 'ShoppingCart');

        ob_start();
        $exit = (new RefactorVerifyDispatchCommand($this->root))->run(['--bundle=.agent-loop/edit/RENAME-1']);
        $output = (string) ob_get_clean();

        self::assertSame(3, $exit, $output);
        $residue = $this->json($bundle . '/verification-result.json')['residue'] ?? [];
        self::assertIsArray($residue);
        // The scan reports the mention under the symlink's real target, which is a plain project directory.
        self::assertContains('linked/code-review-architecture/rules/arch-unidirectional-data-flow.md', array_column($residue['references'] ?? [], 'path'));
        self::assertNotContains(self::PACKAGE_COPY, $residue['unchanged_projections'] ?? []);
    }

    public function testWithoutAnySetupManifestNothingIsExcluded(): void
    {
        mkdir($this->root . '/' . self::PACKAGE_COPY . '/rules', 0o775, true);
        file_put_contents($this->root . '/' . self::PACKAGE_MENTION, "```php\nfunction total(Cart \$cart) {}\n```\n");
        $bundle = $this->prepareAppliedClassRename(class: 'Cart', renamed: 'ShoppingCart');

        ob_start();
        $exit = (new RefactorVerifyDispatchCommand($this->root))->run(['--bundle=.agent-loop/edit/RENAME-1']);
        ob_end_clean();

        self::assertSame(3, $exit);
        $residue = $this->json($bundle . '/verification-result.json')['residue'] ?? [];
        self::assertIsArray($residue);
        self::assertSame([self::PACKAGE_MENTION], array_column($residue['references'] ?? [], 'path'));
        self::assertArrayNotHasKey('unchanged_projections', $residue);
    }

    public function testConflictingSkillSourcesExcludeNothingInsteadOfFailingVerify(): void
    {
        // Two configured skill roots defining the same skill make the desired asset set unresolvable. Verify must
        // still run and scan every installed copy, not crash (review finding on GH-1710).
        $this->installClaudeAssets();
        foreach (['team-a', 'team-b'] as $root) {
            mkdir($this->root . '/' . $root . '/dup', 0o775, true);
            file_put_contents($this->root . '/' . $root . '/dup/SKILL.md', "---\nname: dup\ndescription: Duplicate.\n---\n");
        }
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode(['version' => 1, 'extra_skills_roots' => ['team-a', 'team-b']], JSON_THROW_ON_ERROR));
        $bundle = $this->prepareAppliedClassRename(class: 'Cart', renamed: 'ShoppingCart');

        ob_start();
        $exit = (new RefactorVerifyDispatchCommand($this->root))->run(['--bundle=.agent-loop/edit/RENAME-1']);
        ob_end_clean();

        self::assertSame(3, $exit);
        $residue = $this->json($bundle . '/verification-result.json')['residue'] ?? [];
        self::assertIsArray($residue);
        self::assertContains(self::PACKAGE_MENTION, array_column($residue['references'] ?? [], 'path'));
        self::assertArrayNotHasKey('unchanged_projections', $residue);
    }

    /** Installs the default Claude assets the way `setup install-assets --agent=claude` does, into this project only. */
    private function installClaudeAssets(bool $withOwnSkills = false): void
    {
        foreach (self::HOST_ENVIRONMENT as $name) {
            $this->environment[$name] = getenv($name);
            putenv($name);
        }
        file_put_contents($this->root . '/composer.json', json_encode(['name' => 'acme/shop'], JSON_THROW_ON_ERROR));
        $config = ['version' => 1];
        if ($withOwnSkills) {
            $this->localSkills = sys_get_temp_dir() . '/agent-loop-local-skills-' . bin2hex(random_bytes(6));
            $sources = [$this->root . '/project-skills/cart-notes' => 'cart-notes', $this->localSkills . '/local-cart' => 'local-cart'];
            foreach ($sources as $directory => $name) {
                mkdir($directory, 0o775, true);
                file_put_contents($directory . '/SKILL.md', "---\nname: {$name}\ndescription: Cart notes.\n---\n\n```php\nfunction total(Cart \$cart) {}\n```\n");
            }
            $config['extra_skills_roots'] = ['project-skills', $this->localSkills];
        }
        file_put_contents($this->root . '/.agent-loop/init.json', json_encode($config, JSON_THROW_ON_ERROR));

        $service = new RepositorySetupService($this->root);
        $plan = $service->planInstall('claude', false);
        self::assertTrue($service->install($plan, $plan->expectedState->value)->succeeded);
        self::assertStringContainsString('Cart $cart', (string) file_get_contents($this->root . '/' . self::PACKAGE_MENTION));
    }

    private function prepareAppliedClassRename(bool $gitFree = false, string $class = 'Service', string $renamed = 'RenamedService'): string
    {
        if ($class !== 'Service') {
            unlink($this->root . '/src/Service.php');
            file_put_contents($this->root . '/src/' . $class . '.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace Demo;\n\nfinal class {$class}\n{\n}\n");
        }
        $beforeMap = CachedAgentMapBuilder::build($this->root, ['src'], []);
        $manifestBefore = $gitFree ? MapManifestEvidence::capture($beforeMap, $this->root) : null;
        $target = 'class:Demo\\' . $class;
        $source = (string) file_get_contents($this->root . '/src/' . $class . '.php');
        $start = strpos($source, 'class ' . $class);
        self::assertIsInt($start);
        $start += strlen('class ');
        $sourceHash = $this->sourceHash($beforeMap, 'src/' . $class . '.php');
        $plan = [
            'type' => 'class_rename_plan',
            'contract_version' => '1.0',
            'status' => 'safe',
            'target_id' => $target,
            'original_fqn' => 'Demo\\' . $class,
            'provenance' => [
                'map_digest' => $beforeMap->mapDigest(),
                'backend' => $beforeMap->backend,
                'analysis_fingerprint' => $beforeMap->fingerprint?->toArray(),
            ],
            'edits' => [[
                'path' => 'src/' . $class . '.php',
                'source_sha256' => $sourceHash,
                'start_file_pos' => $start,
                'end_file_pos' => $start + strlen($class) - 1,
                'line_start' => 7,
                'line_end' => 7,
                'expected' => $class,
                'replacement' => $renamed,
                'role' => 'class_declaration',
                'symbol_id' => $target,
                'resolution' => 'parser_resolved',
            ]],
            'moves' => [[
                'from_path' => 'src/' . $class . '.php',
                'to_path' => 'src/' . $renamed . '.php',
                'source_sha256' => $sourceHash,
                'reason' => 'same-directory class file move',
            ]],
            'blind_spots' => [],
            'stale_evidence' => [],
            'blockers' => [],
            'not_observable' => [],
        ];

        (new EditEngine())->apply($plan, $beforeMap, $this->root);
        $afterMap = CachedAgentMapBuilder::build($this->root, ['src'], []);
        (new IndexWriter())->write($afterMap, $this->root . '/.agent-loop/map/php-symbols.json');

        $bundle = $this->root . '/.agent-loop/edit/RENAME-1';
        $planPath = $bundle . '/plan.json';
        $planRaw = json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        file_put_contents($planPath, $planRaw);
        file_put_contents($bundle . '/execution.json', json_encode([
            'schema_version' => '1.0',
            'status' => 'runner_succeeded',
            'task_id' => 'RENAME-1',
            'plan' => [
                'path' => $planPath,
                'sha256' => 'sha256:' . hash('sha256', $planRaw),
                'type' => 'class_rename_plan',
                'contract_version' => '1.0',
                'target_id' => $target,
            ],
            'runner' => [
                'name' => 'rename-plan',
                'dry_run' => false,
            ],
        ] + $this->observedChangedFiles($bundle, $manifestBefore, ['src/' . $class . '.php', 'src/' . $renamed . '.php']), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

        return $bundle;
    }

    /**
     * @param array<string, string>|null $manifestBefore Map-scoped manifest captured before the edit, for Git-free receipts
     * @param list<string> $changedFiles the files a Git-observed receipt reports
     * @return array<string, mixed>
     */
    private function observedChangedFiles(string $bundle, ?array $manifestBefore, array $changedFiles): array
    {
        if ($manifestBefore === null) {
            return [
                'changed_files' => $changedFiles,
                'changed_files_source' => 'git_status_diff',
            ];
        }

        $encoded = MapManifestEvidence::encode($manifestBefore);
        file_put_contents($bundle . '/' . MapManifestEvidence::FILE, $encoded);

        return [
            'changed_files' => MapManifestEvidence::changedSince($manifestBefore, $this->root),
            'changed_files_source' => MapManifestEvidence::SOURCE,
            'scope_evidence' => MapManifestEvidence::reference($encoded),
        ];
    }

    private function sourceHash(AgentMapIndex $map, string $path): string
    {
        $file = $map->file($path);
        self::assertNotNull($file);

        return $file->sha256;
    }

    /** @return array<string, mixed> */
    private function json(string $path): array
    {
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
