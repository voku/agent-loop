<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests\Ci;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Parser;

/**
 * CI volume is a repository invariant: every pull request still runs ci.yml, superseded
 * pull-request runs cancel, and main/tag/release workflows are never cancelled in progress.
 *
 * Path filters belong only on optional workflows. A required remote-acceptance workflow
 * that skipped a docs-only change would leave the trusted CI run missing.
 *
 * The checks of the installed product run for a release, on the pull request that adds its
 * .release marker: a tag is never changed, so they have to pass before it.
 */
final class WorkflowTriggerPolicyTest extends TestCase
{
    /** Workflow => the files that only this check uses, and for a refactoring check the code it proves. */
    private const array RELEASE_CHECKS = [
        'acceptance-criteria-candidate.yml' => ['tools/acceptance-criteria-dogfood.php'],
        'claude-runtime-proof.yml' => ['tools/Dogfood/claude-runtime-proof-*.py'],
        'codex-runtime-proof.yml' => ['tools/Dogfood/codex-implicit-router-provider-proof.py'],
        'codex-skill-consumption-proof.yml' => [],
        'docker-smoke.yml' => ['Dockerfile', 'Dockerfile.agent-ui', '.dockerignore', 'compose.yaml', 'docker/**'],
        'downstream-agent-ui-projection.yml' => [],
        'guidance-consistency-dogfood.yml' => ['tools/guidance-consistency-dogfood.php', 'tools/Dogfood/GuidanceConsistencyDogfood.php'],
        'init-recommend-dogfood.yml' => ['tools/init-recommend-dogfood.sh'],
        'installed-class-constant-refactor.yml' => ['src/Edit/**', 'src/Map/**'],
        'installed-class-constant-removal-refactor.yml' => ['src/Edit/**', 'src/Map/**'],
        'installed-edit-lifecycle.yml' => ['src/Edit/**', 'src/Map/**', 'tools/installed-edit-lifecycle.sh'],
        'installed-property-removal-refactor.yml' => ['src/Edit/**', 'src/Map/**'],
        'php-setup-skill-dogfood.yml' => [],
        'prompt-primitives-candidate.yml' => ['tools/prompt-primitives-dogfood.php'],
        'release-upgrade.yml' => ['tools/release-upgrade-dogfood.php'],
        'standalone-release.yml' => ['tools/standalone/**'],
    ];

    public function testRequiredCiWorkflowStillRunsOnEveryPullRequest(): void
    {
        $workflow = $this->workflow('ci.yml');
        $pullRequest = $this->triggers($workflow)['pull_request'] ?? null;

        self::assertTrue(
            $pullRequest === null || $pullRequest === [],
            'ci.yml is the trusted remote-acceptance workflow and must not skip pull requests with paths or paths-ignore.',
        );
        self::assertArrayHasKey('push', $this->triggers($workflow));
    }

    public function testPullRequestWorkflowsCancelSupersededRunsWithoutCancellingMainOrTags(): void
    {
        foreach ($this->workflows() as $file => $workflow) {
            $triggers = $this->triggers($workflow);
            if (!array_key_exists('pull_request', $triggers)) {
                continue;
            }

            $concurrency = $workflow['concurrency'] ?? null;
            self::assertIsArray($concurrency, $file . ' runs on pull_request and must declare a concurrency group.');
            self::assertNotSame('', (string) ($concurrency['group'] ?? ''), $file . ' concurrency group must be non-empty.');

            $cancel = $concurrency['cancel-in-progress'] ?? false;
            if ($this->runsOutsidePullRequests($triggers)) {
                self::assertSame(
                    '${{ github.event_name == \'pull_request\' }}',
                    $cancel,
                    $file . ' also runs outside pull requests, so it may cancel only superseded pull-request runs.',
                );
                // GitHub keeps one waiting run per group: a shared group would drop the run of a quick merge.
                // standalone-release.yml is the exception: it publishes only from tags, and each tag has its own group.
                if ($file !== 'standalone-release.yml') {
                    self::assertStringNotContainsString(
                        'github.ref',
                        (string) $concurrency['group'],
                        $file . ' must not put runs of different main commits in one group.',
                    );
                }

                continue;
            }

            self::assertTrue(
                $cancel === true || $cancel === '${{ github.event_name == \'pull_request\' }}',
                $file . ' must cancel superseded pull-request runs.',
            );
        }
    }

    public function testReleaseTagWorkflowIsNeverCancelledInProgress(): void
    {
        $workflow = $this->workflow('release-tag.yml');
        $concurrency = $workflow['concurrency'] ?? null;

        if ($concurrency === null) {
            return;
        }

        self::assertIsArray($concurrency);
        self::assertNotSame(
            true,
            $concurrency['cancel-in-progress'] ?? false,
            'Tag release must not cancel an in-progress main release run.',
        );
    }

    public function testEveryOtherPullRequestWorkflowSkipsUnrelatedChanges(): void
    {
        foreach ($this->workflows() as $file => $workflow) {
            $triggers = $this->triggers($workflow);
            if ($file === 'ci.yml' || !array_key_exists('pull_request', $triggers)) {
                continue;
            }
            self::assertNotEmpty($triggers['pull_request']['paths'] ?? [], $file . ' must skip unrelated pull requests: each job waits for a free machine.');
            self::assertArrayNotHasKey('paths-ignore', $triggers['pull_request'], $file . ' should use an allow-list of relevant paths.');
        }
    }

    public function testReleaseChecksRunForAReleaseAndForTheirOwnChanges(): void
    {
        foreach (self::RELEASE_CHECKS as $file => $own) {
            $triggers = $this->triggers($this->workflow($file));
            $expected = ['.release/**', ...$own, '.github/workflows/' . $file];
            self::assertEqualsCanonicalizing($expected, $triggers['pull_request']['paths'] ?? [], $file);
            self::assertArrayHasKey('workflow_dispatch', $triggers, $file . ' must be startable by hand for a pull request that skips it.');
            if ($file === 'standalone-release.yml') {
                self::assertEqualsCanonicalizing($expected, $triggers['push']['paths'] ?? [], $file);

                continue;
            }
            self::assertArrayNotHasKey('push', $triggers, $file . ' ran on the release pull request already.');
        }
    }

    public function testManualDiagnosticsWorkflowStaysDispatchOnly(): void
    {
        $triggers = $this->triggers($this->workflow('ci-diagnostics.yml'));

        self::assertSame(['workflow_dispatch'], array_keys($triggers));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function workflows(): array
    {
        $directory = dirname(__DIR__, 2) . '/.github/workflows';
        $files = glob($directory . '/*.{yml,yaml}', GLOB_BRACE);
        self::assertIsArray($files);
        self::assertNotSame([], $files);

        $workflows = [];
        foreach ($files as $path) {
            $workflows[basename($path)] = $this->parse($path);
        }
        ksort($workflows);

        return $workflows;
    }

    /**
     * @return array<string, mixed>
     */
    private function workflow(string $file): array
    {
        return $this->parse(dirname(__DIR__, 2) . '/.github/workflows/' . $file);
    }

    /**
     * @return array<string, mixed>
     */
    private function parse(string $path): array
    {
        $parsed = (new Parser())->parseFile($path);
        self::assertIsArray($parsed, basename($path) . ' must parse as a workflow mapping.');
        self::assertArrayHasKey('on', $parsed, basename($path) . ' must declare on: triggers.');

        return $parsed;
    }

    /**
     * @param array<string, mixed> $workflow
     *
     * @return array<string, mixed>
     */
    private function triggers(array $workflow): array
    {
        $declaredTriggers = $workflow['on'] ?? null;
        if (is_string($declaredTriggers)) {
            return [$declaredTriggers => []];
        }
        if (is_array($declaredTriggers) && array_is_list($declaredTriggers)) {
            $triggers = [];
            foreach ($declaredTriggers as $event) {
                self::assertIsString($event);
                $triggers[$event] = [];
            }

            return $triggers;
        }

        self::assertIsArray($declaredTriggers, 'Workflow must declare on: triggers.');

        return $declaredTriggers;
    }

    /**
     * @param array<string, mixed> $triggers
     */
    private function runsOutsidePullRequests(array $triggers): bool
    {
        foreach (array_keys($triggers) as $event) {
            if ($event !== 'pull_request' && $event !== 'workflow_dispatch') {
                return true;
            }
        }

        return false;
    }
}
