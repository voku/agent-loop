<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Workflow\TaskContract;
use voku\AgentLoop\Workflow\WorkflowRunPreparer;
use voku\AgentMap\Build\PhpStanSemanticAnalyzer;
use voku\AgentMap\Index\AgentMapBuilder;
use voku\AgentMap\Index\AnalysisFingerprint;
use voku\AgentMap\Index\SemanticScope;
use voku\AgentMap\IO\SourceLanguage;

/**
 * A discovery refusal has to name the index it judged.
 *
 * A repository can hold more than one agent-map index - a repository-local
 * `.agent-map/` beside the governed `.agent-loop/map/` - and only one of them
 * is the one preparation reads. A refusal that lists stale files but not the
 * file it read them from leaves a host refreshing the other index, seeing no
 * change, and running the same prescribed command again.
 */
final class DiscoveryRefusalNamesTheIndexTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-discovery-' . bin2hex(random_bytes(6));
        if (!mkdir($this->root . '/src', 0o700, true)) {
            throw new RuntimeException('Unable to create fixture root.');
        }
        file_put_contents(
            $this->root . '/src/Greeter.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace Demo;\n\nfinal class Greeter\n{\n}\n",
        );
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testAMissingIndexRefusalNamesWhereItLooked(): void
    {
        $this->assertRefusal($this->contract(), ['src/Greeter.php', $this->governedIndex()]);
    }

    public function testAStaleIndexRefusalNamesTheIndexItJudgedNotOnlyTheStaleFiles(): void
    {
        $this->writeGovernedIndex(hash('sha256', 'a hash that no longer matches the file'));

        $this->assertRefusal($this->contract(), ['stale map entries', 'src/Greeter.php', $this->governedIndex()]);
    }

    public function testARepositoryLocalIndexIsNotTheOneNamed(): void
    {
        // The failure this exists for: a fresh `.agent-map/` sitting beside a
        // stale governed index. Preparation reads the governed one, so that is
        // the path the refusal must name - naming the other would send the
        // reader to refresh a file preparation never opens.
        if (!mkdir($this->root . '/.agent-map', 0o775, true)) {
            throw new RuntimeException('Unable to create repository-local map root.');
        }
        file_put_contents(
            $this->root . '/.agent-map/php-symbols.json',
            (string) file_get_contents($this->writeGovernedIndex(hash_file('sha256', $this->root . '/src/Greeter.php') ?: '')),
        );
        $this->writeGovernedIndex(hash('sha256', 'stale'));

        $this->assertRefusal($this->contract(), [$this->governedIndex()], ['/.agent-map/']);
    }

    public function testScopeThatIsNotIndexedNamesTheIndexThatDoesNotCarryIt(): void
    {
        $this->writeGovernedIndex(hash_file('sha256', $this->root . '/src/Greeter.php') ?: '', indexTheFile: false);

        $this->assertRefusal($this->contract(), ['scope not indexed', $this->governedIndex()]);
    }

    public function testPhpScopeOutsideTheRecordedMapScopeWarnsInsteadOfRefusing(): void
    {
        // #1867: a PHPStan-built map refreshes only its recorded scope, so a translation file outside it can never be indexed.
        if (!mkdir($this->root . '/resources/i18n', 0o775, true)) {
            throw new RuntimeException('Unable to create resources fixture.');
        }
        file_put_contents($this->root . '/resources/i18n/de.php', "<?php\n\nreturn ['Findings' => 'Befunde'];\n");
        $this->writeGovernedIndex('sha256:' . hash_file('sha256', $this->root . '/src/Greeter.php'), semanticScope: ['src'], backend: self::phpStanBackend());
        $contract = $this->contract(['src/Greeter.php', 'resources/i18n/de.php']);
        $preparer = new WorkflowRunPreparer($this->root);

        $readiness = $preparer->discoveryReadiness($contract);

        self::assertSame(
            'Contract scope outside the agent-map scope (src) is not indexed: resources/i18n/de.php. Governed preparation'
            . ' continues without map facts for it; to index it, add its directory to map.paths in .agent-loop/init.json'
            . ' and rebuild the map. Index: ' . $this->governedIndex() . '.',
            $preparer->unindexedScopeWarning($contract, $readiness),
        );
        self::assertNull($preparer->unindexedScopeWarning($this->contract(), $readiness), 'Indexed scope warns about nothing.');
    }

    public function testTheWarningNamesExcludedScopeAndUsesThePluralForSeveralFiles(): void
    {
        foreach (['resources/en.php', 'resources/de.php', 'src/Generated/Proxy.php'] as $file) {
            if (!is_dir(dirname($this->root . '/' . $file))) {
                mkdir(dirname($this->root . '/' . $file), 0o775, true);
            }
            file_put_contents($this->root . '/' . $file, "<?php\n\nreturn [];\n");
        }
        $this->writeGovernedIndex('sha256:' . hash_file('sha256', $this->root . '/src/Greeter.php'), semanticScope: ['src'], backend: self::phpStanBackend(), excludes: ['~/Generated/~']);
        $contract = $this->contract(['src/Greeter.php', 'resources/en.php', 'resources/de.php', 'src/Generated/Proxy.php']);
        $preparer = new WorkflowRunPreparer($this->root);

        self::assertSame(
            'Contract scope outside the agent-map scope (src) is not indexed: resources/en.php, resources/de.php. Governed'
            . ' preparation continues without map facts for them; to index them, add their directories to map.paths in'
            . ' .agent-loop/init.json and rebuild the map. Contract scope that the agent-map excludes is not indexed:'
            . ' src/Generated/Proxy.php. Governed preparation continues without map facts for it; the map does not index'
            . ' excluded paths. Index: ' . $this->governedIndex() . '.',
            $preparer->unindexedScopeWarning($contract, $preparer->discoveryReadiness($contract)),
        );
    }

    public function testAStructuralMapStillRequiresPhpScopeOutsideItsRecordedScope(): void
    {
        // agent-map patches such a file into a structural map, so preparation asks for it instead of warning.
        mkdir($this->root . '/resources', 0o775, true);
        file_put_contents($this->root . '/resources/de.php', "<?php\n\nreturn [];\n");
        $this->writeGovernedIndex('sha256:' . hash_file('sha256', $this->root . '/src/Greeter.php'), semanticScope: ['src']);

        $this->assertRefusal($this->contract(['src/Greeter.php', 'resources/de.php']), ['scope not indexed: resources/de.php']);
    }

    public function testPhpScopeInsideTheRecordedMapScopeThatTheSnapshotLacksIsStillRefused(): void
    {
        $this->writeGovernedIndex('sha256:' . hash_file('sha256', $this->root . '/src/Greeter.php'), indexTheFile: false, semanticScope: ['src'], backend: self::phpStanBackend());

        $this->assertRefusal($this->contract(), ['scope not indexed', 'src/Greeter.php', $this->governedIndex()]);
    }

    /**
     * @param list<string> $contains
     * @param list<string> $absent
     */
    private function assertRefusal(TaskContract $contract, array $contains, array $absent = []): void
    {
        try {
            (new WorkflowRunPreparer($this->root))->discoveryReadiness($contract);
        } catch (RuntimeException $exception) {
            foreach ($contains as $needle) {
                self::assertStringContainsString($needle, $exception->getMessage());
            }
            foreach ($absent as $needle) {
                self::assertStringNotContainsString($needle, $exception->getMessage());
            }

            return;
        }

        self::fail('discovery readiness did not refuse.');
    }

    /** @param list<string> $scope */
    private function contract(array $scope = ['src/Greeter.php']): TaskContract
    {
        return new TaskContract(
            taskId: 'DISCOVERY-1',
            goal: 'Change one indexed file.',
            scope: $scope,
            nonGoals: [],
            validation: ['composer ci'],
            status: TaskContract::APPROVED,
            revision: 1,
            createdAt: '2026-09-09T00:00:00+00:00',
            updatedAt: '2026-09-09T00:00:00+00:00',
            path: $this->root . '/contract.json',
            plannedBy: 'planner',
            approvedBy: 'approver',
            approvedAt: '2026-09-09T00:00:00+00:00',
        );
    }

    private function governedIndex(): string
    {
        return $this->root . '/.agent-loop/map/php-symbols.json';
    }

    private static function phpStanBackend(): string
    {
        return AgentMapBuilder::forLanguages([SourceLanguage::PHP], new PhpStanSemanticAnalyzer())->backend();
    }

    /**
     * @param list<string>|null $semanticScope the recorded scope; null writes no fingerprint
     * @param list<string> $excludes the recorded excludes, written only with a recorded scope
     */
    private function writeGovernedIndex(string $sha256, bool $indexTheFile = true, ?array $semanticScope = null, string $backend = 'simple-php-code-parser+structural-only', array $excludes = []): string
    {
        $path = $this->governedIndex();
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create governed map root.');
        }

        file_put_contents($path, json_encode([
            'schema_version' => '2.0',
            'root' => $this->root,
            'backend' => $backend,
            'files' => $indexTheFile ? [[
                'path' => 'src/Greeter.php',
                'sha256' => $sha256,
                'namespace' => 'Demo',
                'symbols' => [],
                'semantic_status' => 'analyzed',
            ]] : [],
            'relations' => [],
            'diagnostics' => [],
            ...($semanticScope === null ? [] : ['fingerprint' => (new AnalysisFingerprint(
                phpStanVersion: 'none',
                phpStanConfigSha256: 'sha256:none',
                composerLockSha256: 'sha256:none',
                sourceDigest: 'sha256:sources',
                semanticScope: new SemanticScope($semanticScope, $excludes, []),
            ))->toArray()]),
        ], JSON_THROW_ON_ERROR));

        return $path;
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $path . '/' . $entry;
            // is_dir() follows a directory symlink, so a link inside the
            // fixture would send this recursion outside it. Unlink the link.
            if (is_link($full)) {
                unlink($full);
                continue;
            }
            is_dir($full) ? $this->removeDirectory($full) : unlink($full);
        }
        rmdir($path);
    }
}
