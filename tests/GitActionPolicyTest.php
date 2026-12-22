<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLoop\Execution\CommitAuthority;
use voku\AgentLoop\Init\GitActionPolicy;
use voku\AgentLoop\Init\InitConfigLoader;
use voku\AgentLoop\Init\InitWizardCommand;
use voku\AgentLoop\PackageResources;

/**
 * The project git action policy (#1656): effective values with provenance, the legacy defaults, invalid input read
 * as denied, and the one guidance line agents receive.
 *
 * @phpstan-import-type InitConfig from InitConfigLoader
 *
 * @internal
 */
final class GitActionPolicyTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-loop-git-actions-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($this->root . '/.agent-loop', 0o775, true));
    }

    protected function tearDown(): void
    {
        @unlink($this->root . '/.agent-loop/init.json');
        @rmdir($this->root . '/.agent-loop');
        @rmdir($this->root);
    }

    public function testAnUnconfiguredProjectKeepsTheProjectedPublicationDenyAndStatesNoCommitPreference(): void
    {
        $policy = GitActionPolicy::fromConfig($this->load(null));

        self::assertSame([
            'commit' => ['value' => 'unset', 'source' => 'agent-loop default'],
            'push' => ['value' => 'denied', 'source' => 'host_policy.publication=projected'],
            'pull_request' => ['value' => 'denied', 'source' => 'host_policy.publication=projected'],
            'merge' => ['value' => 'denied', 'source' => 'host_policy.publication=projected'],
        ], $policy->actions);
        self::assertFalse($policy->sectionInvalid);
        self::assertSame(
            'Git actions: commit unset (default); push, pull_request, merge denied (host_policy). Project policy grants no execution authority; pipeline commit_authority, approval, CI/merge gates and workflow, host and user restrictions stay binding.',
            $policy->line(true),
        );
    }

    public function testAHostManagedProjectStatesNoPublicationPreference(): void
    {
        $policy = GitActionPolicy::fromConfig($this->load(['host_policy' => ['publication' => 'host_managed', 'reason' => 'Agents publish after green CI.']]));

        self::assertSame(['value' => 'unset', 'source' => 'agent-loop default'], $policy->actions['commit']);
        foreach (GitActionPolicy::PUBLICATION_ACTIONS as $action) {
            self::assertSame(['value' => 'unset', 'source' => 'host_policy.publication=host_managed'], $policy->actions[$action], $action);
        }
    }

    public function testEachActionIsConfiguredIndependently(): void
    {
        $config = $this->load(['git_actions' => ['commit' => 'permitted', 'push' => 'denied', 'pull_request' => 'denied', 'merge' => 'denied']]);
        $policy = GitActionPolicy::fromConfig($config);

        self::assertSame([], $config['warnings']);
        self::assertSame(['commit' => 'permitted', 'push' => 'denied', 'pull_request' => 'denied', 'merge' => 'denied'], $config['git_actions']);
        self::assertSame(['value' => 'permitted', 'source' => '.agent-loop/init.json'], $policy->actions['commit']);
        self::assertSame(['value' => 'denied', 'source' => '.agent-loop/init.json'], $policy->actions['merge']);
        self::assertSame(
            'Git actions: commit permitted (init.json); push, pull_request, merge denied (init.json). Commit permitted lets agents commit finished work without asking; project policy grants no other execution authority; pipeline commit_authority, approval, CI/merge gates and workflow, host and user restrictions stay binding.',
            $policy->line(true),
        );

        $partial = GitActionPolicy::fromConfig($this->load(['git_actions' => ['pull_request' => 'ask']]));
        self::assertSame(['value' => 'ask', 'source' => '.agent-loop/init.json'], $partial->actions['pull_request']);
        self::assertSame(['value' => 'denied', 'source' => 'host_policy.publication=projected'], $partial->actions['push'], 'An action left out keeps its legacy default.');
    }

    public function testInvalidDeclarationsAreDiagnosedAndReadAsDeniedNeverPermitted(): void
    {
        $config = $this->load(['git_actions' => ['commit' => 'yes', 'push' => true, 'merge' => 'permitted', 'rebase' => 'permitted']]);
        $policy = GitActionPolicy::fromConfig($config);

        self::assertSame([
            '[WARN] setup config: git_actions.commit must be denied, ask or permitted',
            '[WARN] setup config: git_actions.push must be denied, ask or permitted',
            '[WARN] setup config: git_actions has unknown action rebase; expected commit, push, pull_request, merge',
        ], $config['warnings']);
        self::assertSame(['value' => 'denied', 'source' => 'invalid_config'], $policy->actions['commit']);
        self::assertSame(['value' => 'denied', 'source' => 'invalid_config'], $policy->actions['push']);
        self::assertSame(['value' => 'permitted', 'source' => '.agent-loop/init.json'], $policy->actions['merge'], 'A valid sibling is still read.');
        self::assertSame(['value' => 'denied', 'source' => 'host_policy.publication=projected'], $policy->actions['pull_request']);

        $section = GitActionPolicy::fromConfig($this->load(['git_actions' => ['permitted']]));
        self::assertTrue($section->sectionInvalid);
        foreach (GitActionPolicy::ACTIONS as $action) {
            self::assertSame(['value' => 'denied', 'source' => 'invalid_config'], $section->actions[$action], $action);
        }

        $unreadable = $this->load(null, '{"git_actions": {"commit": "permitted"');
        foreach (GitActionPolicy::fromConfig($unreadable)->actions as $action => $effective) {
            self::assertSame('denied', $effective['value'], $action . ' of an unreadable config');
        }
    }

    public function testAConfigPathThatIsNotARegularFileIsUnreadableNotAbsent(): void
    {
        $path = $this->root . '/.agent-loop/init.json';
        self::assertTrue(mkdir($path));
        try {
            $directory = (new InitConfigLoader($this->root))->load('.agent-loop/init.json');
            try {
                (new InitWizardCommand($this->root))->inspect();
                $wizardRefusal = null;
            } catch (RuntimeException $exception) {
                $wizardRefusal = $exception->getMessage();
            }
        } finally {
            rmdir($path);
        }
        self::assertSame('Config must be a readable repository file: .agent-loop/init.json', $wizardRefusal, 'The wizard refuses the path before it reads any section, so no question reads it as not configured.');
        self::assertSame([InitConfigLoader::NOT_A_FILE_WARNING], $directory['warnings']);
        self::assertTrue(InitConfigLoader::isUnreadable($directory['warnings']));
        foreach (GitActionPolicy::fromConfig($directory)->actions as $action => $effective) {
            self::assertSame(['value' => 'denied', 'source' => 'invalid_config'], $effective, $action . ' of a directory at the config path');
        }

        self::assertTrue(symlink($this->root . '/missing.json', $path));
        try {
            $dangling = (new InitConfigLoader($this->root))->load('.agent-loop/init.json');
        } finally {
            unlink($path);
        }
        self::assertSame([InitConfigLoader::NOT_A_FILE_WARNING], $dangling['warnings'], 'A dangling symlink is not an absent config.');
        foreach (GitActionPolicy::fromConfig($dangling)->actions as $action => $effective) {
            self::assertSame(['value' => 'denied', 'source' => 'invalid_config'], $effective, $action . ' of a dangling symlink at the config path');
        }
        self::assertSame([], $this->load(null)['warnings'], 'A genuinely absent config keeps the defaults silently.');
    }

    public function testAnActivePipelineDenialReplacesTheProjectCommitPreference(): void
    {
        $policy = GitActionPolicy::fromConfig($this->load(['git_actions' => ['commit' => 'permitted', 'push' => 'denied', 'pull_request' => 'denied', 'merge' => 'denied']]));

        self::assertSame(
            'Git actions: commit denied by the active pipeline (pipeline_owns_candidate; project: permitted); push, pull_request, merge denied (init.json). Project policy grants no execution authority; pipeline commit_authority, approval, CI/merge gates and workflow, host and user restrictions stay binding.',
            $policy->line(true, CommitAuthority::activePipeline()),
        );
        self::assertSame($policy->line(true), $policy->line(true, CommitAuthority::completedPipeline()), 'No pipeline restriction leaves the project\'s standing commit permission in place.');
    }

    public function testEveryPipelineRestrictionNamesItselfAndWithholdsTheCommitPermission(): void
    {
        $policy = GitActionPolicy::fromConfig($this->load(['git_actions' => ['commit' => 'permitted']]));
        $restrictions = [
            'limited by the active pipeline to publishing its exact candidate (remote_acceptance_publication; project: permitted)' => CommitAuthority::remoteAcceptancePublication(str_repeat('a', 40), str_repeat('b', 40)),
            'not to be run while the pipeline state is unreadable (pipeline_state_unreadable; project: permitted)' => CommitAuthority::unreadable(),
            // #2011: a completed pipeline whose candidate is not in this checkout yet is not called active.
            'denied until the reviewed candidate is adopted (candidate_not_adopted; project: permitted)' => CommitAuthority::candidateNotAdopted(),
        ];
        foreach ($restrictions as $commit => $authority) {
            $line = $policy->line(true, $authority);
            self::assertStringStartsWith('Git actions: commit ' . $commit . ';', $line);
            self::assertStringNotContainsString('Commit permitted lets agents commit', $line, $commit);
            self::assertStringContainsString('Project policy grants no execution authority;', $line, $commit);
        }
        self::assertSame($policy->line(true), $policy->line(true, CommitAuthority::noActivePipeline()), 'Without a pipeline the project\'s commit permission stands.');
        self::assertStringContainsString('Commit permitted lets agents commit finished work without asking;', $policy->line(true, CommitAuthority::completedPipeline()));
    }

    public function testAPermittedPublicationActionNamesTheProjectedHostRulesThatStillApply(): void
    {
        $policy = GitActionPolicy::fromConfig($this->load(['git_actions' => ['push' => 'permitted', 'merge' => 'ask']]));

        self::assertStringEndsWith(' Host deny rules still cover push, merge.', $policy->line(true));
        self::assertStringContainsString('push not prohibited by project policy (init.json)', $policy->line(true), 'Only a commit counts as permitted.');
        self::assertStringContainsString('Project policy grants no execution authority;', $policy->line(true));
        self::assertStringNotContainsString('Host deny rules', $policy->line(false), 'host_managed projects no deny rules.');
    }

    public function testACommitPermissionStillDeniesPermissionForPermittedPublication(): void
    {
        $policy = GitActionPolicy::fromConfig($this->load(['git_actions' => ['commit' => 'permitted', 'push' => 'permitted', 'pull_request' => 'permitted', 'merge' => 'permitted']]));

        self::assertSame(
            'Git actions: commit permitted (init.json); push, pull_request, merge not prohibited by project policy (init.json). Commit permitted lets agents commit finished work without asking; project policy grants no other execution authority; pipeline commit_authority, approval, CI/merge gates and workflow, host and user restrictions stay binding.',
            $policy->line(false),
        );
    }

    /**
     * @param array<string, mixed>|null $config
     * @return InitConfig
     */
    private function load(?array $config, ?string $raw = null): array
    {
        $path = $this->root . '/.agent-loop/init.json';
        @unlink($path);
        if ($config !== null || $raw !== null) {
            file_put_contents($path, $raw ?? json_encode($config, JSON_THROW_ON_ERROR));
        }

        return (new InitConfigLoader($this->root))->load('.agent-loop/init.json');
    }

    public function testTheWizardAsksTheCommitQuestionAsAStandingPermissionAndPublicationAsGuidance(): void
    {
        $prompts = array_column((new InitWizardCommand($this->root))->inspect()['questions'], 'prompt', 'id');
        $commit = 'May agents commit in this project on their own? (denied = never, ask = ask each time, permitted = commit finished work without asking)';
        self::assertSame($commit, $prompts['git_actions.commit']);
        foreach (['git_actions.push', 'git_actions.pull_request', 'git_actions.merge'] as $id) {
            self::assertStringContainsString('guidance only, never permission', $prompts[$id], $id);
        }

        $consequence = (new \ReflectionClassConstant(InitWizardCommand::class, 'CONSEQUENCES'))->getValue()['git_actions.commit'];
        self::assertIsString($consequence);
        self::assertStringContainsString('permitted is the project\'s standing permission for agents to commit finished work without asking, ask asks each time and denied forbids commits', $consequence);

        $german = require PackageResources::i18nRoot() . '/de.php';
        self::assertIsArray($german);
        self::assertSame('Dürfen Agents in diesem Projekt selbstständig committen? (denied = nie, ask = jedes Mal fragen, permitted = fertige Arbeit ohne Rückfrage committen)', $german[$commit]);
        self::assertIsString($german[$consequence] ?? null);
        self::assertStringContainsString('ohne Rückfrage', $german[$consequence]);
    }
}
