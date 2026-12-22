<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Init\SubagentDefinition;

/** @internal */
final class FirstPartyAgentAssetContractTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, list<string>}>
     */
    public static function roleProvider(): iterable
    {
        yield 'investigator' => [
            'agent-loop-investigate',
            'agent-loop-investigator',
            [
                'agent-loop map',
                'map discover --region',
                'map history coupling',
                'map history claims',
                'heuristic',
                'clean Git checkpoint',
                'real source',
                'Read-only',
            ],
        ];
        yield 'surgical builder' => [
            'agent-loop-surgical-edit',
            'agent-loop-surgical-builder',
            ['runner=auto', 'smallest', 'scope'],
        ];
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function skillBackedRoleProvider(): iterable
    {
        yield 'code reviewer' => [
            'agent-loop-code-reviewer',
            'agent-loop-code-review',
            ['raw diff', 'agent-loop map', 'correctness', 'Read-only', '## Result', 'STATUS: findings', 'STATUS: clean', 'STATUS: blocked'],
        ];
        yield 'blind-spot reviewer' => [
            'agent-loop-blindspot-reviewer',
            'agent-loop-blindspot-review',
            ['Partial failure', 'Irreversible external writes', 'Audit trail', 'Abstraction justification', '### VERDICT:', '### Resolution Node'],
        ];
        yield 'solution triager' => [
            'agent-loop-solution-triager',
            'agent-loop-solution-triage',
            ['already_implemented', 'verification_only', 'small_patch_needed', 'new_implementation_required', 'unclear', 'Read-only', '## Terminal Contract'],
        ];
    }

    /**
     * These subagents load their skill, so one call has one set of rules and one result format. They used to restate
     * the skill with a second format and without some of its seams.
     *
     * @param list<string> $rules
     */
    #[DataProvider('skillBackedRoleProvider')]
    public function testASkillBackedSubagentLeavesTheRulesToItsSkill(string $subagentName, string $skillName, array $rules): void
    {
        $root = dirname(__DIR__) . '/resources';
        $subagentPath = $root . '/subagents/' . $subagentName . '.md';
        self::assertSame([], SubagentDefinition::validationErrors($subagentPath));
        $subagent = (string) file_get_contents($subagentPath);
        $skill = (string) file_get_contents($root . '/skills/' . $skillName . '/SKILL.md');

        self::assertStringContainsString('Load the installed `' . $skillName . '` skill before you start and follow it.', $subagent);
        self::assertStringContainsString('read-only', $subagent);
        self::assertStringContainsString('If the skill is not installed, name that gap in your result.', $subagent);
        self::assertStringNotContainsString('```', $subagent, 'The result format belongs to the skill.');
        foreach ($rules as $rule) {
            self::assertStringContainsString($rule, $skill);
        }
    }

    /** @param list<string> $invariants */
    #[DataProvider('roleProvider')]
    public function testPortableSkillAndSubagentKeepRoleInvariants(
        string $skillName,
        string $subagentName,
        array $invariants,
    ): void {
        $root = dirname(__DIR__);
        $skillPath = $root . '/resources/skills/' . $skillName . '/SKILL.md';
        $subagentPath = $root . '/resources/subagents/' . $subagentName . '.md';

        self::assertFileExists($skillPath);
        self::assertFileExists($subagentPath);
        self::assertSame([], SubagentDefinition::validationErrors($subagentPath));

        $skill = (string) file_get_contents($skillPath);
        $subagent = (string) file_get_contents($subagentPath);
        foreach ($invariants as $invariant) {
            self::assertStringContainsStringIgnoringCase($invariant, $skill, $skillName . ' misses role invariant: ' . $invariant);
            self::assertStringContainsStringIgnoringCase($invariant, $subagent, $subagentName . ' misses role invariant: ' . $invariant);
        }

        if ($skillName === 'agent-loop-investigate') {
            self::assertStringContainsStringIgnoringCase('do not run `history observe` during investigation', $skill);
            self::assertStringContainsStringIgnoringCase('do not run `map history observe` during investigation', $subagent);
        }
    }

    public function testBoundedGitHistoryInvestigationIsConditionalAndReadOnly(): void
    {
        $root = dirname(__DIR__);
        $skill = file_get_contents($root . '/resources/skills/agent-loop-investigate/SKILL.md');
        $investigator = file_get_contents($root . '/resources/subagents/agent-loop-investigator.md');
        $bootstrap = file_get_contents($root . '/resources/skills/agent-loop-discipline/SKILL.md');

        self::assertIsString($skill);
        self::assertIsString($investigator);
        self::assertIsString($bootstrap);

        foreach ([$skill, $investigator] as $guidance) {
            self::assertStringContainsStringIgnoringCase('regression', $guidance);
            self::assertStringContainsStringIgnoringCase('bug fix', $guidance);
            self::assertStringContainsStringIgnoringCase('security fix', $guidance);
            self::assertStringContainsStringIgnoringCase('greenfield', $guidance);
            self::assertStringContainsString('git rev-parse --is-shallow-repository', $guidance);
            self::assertStringContainsString('log --follow', $guidance);
            self::assertStringContainsString('history_incomplete=true', $guidance);
            self::assertStringContainsStringIgnoringCase('do not automatically fetch', $guidance);
            self::assertStringContainsStringIgnoringCase('Contract', $guidance);
            self::assertStringContainsStringIgnoringCase('read-only', $guidance);
        }

        self::assertStringContainsString('--max-count=15', $skill);
        self::assertStringContainsString('log --follow --find-renames --name-status', $skill);
        self::assertStringContainsString('log --follow --find-renames --name-status', $investigator);
        self::assertStringContainsString('src/path-at-commit.php', $skill);
        self::assertStringContainsString('set -o pipefail', $skill);
        self::assertStringContainsString('set -o pipefail', $investigator);
        self::assertStringContainsString('git --no-pager show --stat', $skill);
        self::assertStringContainsString('git --no-pager blame -L', $skill);
        self::assertStringContainsString("git --no-pager log --max-count=15 -S'literal'", $skill);
        self::assertStringContainsString('200 displayed diff lines', $skill);
        self::assertStringContainsString('awk \'NR <= 200', $skill);
        self::assertStringContainsString('[output truncated after 200 lines]', $skill);
        self::assertStringContainsString('Pickaxe (`-S`/`-G`) may search much further', $skill);
        self::assertStringContainsString('Do not create a cache, lifecycle state', $skill);
        self::assertStringNotContainsString('## Bounded Git History Investigation', $bootstrap);
        self::assertStringNotContainsString('git --no-pager log --follow', $bootstrap);
    }

    /** #1497: a merge removed #1301's code and its tests; default log, pickaxe, blame and remerge-diff did not show it. */
    public function testHistoryInvestigationFindsChangesAMergeDroppedAndLeavesConfirmationToTheHost(): void
    {
        $root = dirname(__DIR__);
        $skill = file_get_contents($root . '/resources/skills/agent-loop-investigate/SKILL.md');
        $investigator = file_get_contents($root . '/resources/subagents/agent-loop-investigator.md');

        self::assertIsString($skill);
        self::assertIsString($investigator);

        foreach ([$skill, $investigator] as $guidance) {
            self::assertStringContainsString('<merge>^1 <merge>', $guidance);
            self::assertStringContainsString('<merge>^2 <merge>', $guidance);
            self::assertStringContainsString('merge-base --all', $guidance);
            self::assertStringContainsString('merge-base --is-ancestor <adding-commit> HEAD', $guidance);
            self::assertStringContainsString('--full-history', $guidance);
            self::assertStringContainsString('--remerge-diff', $guidance);
            self::assertStringContainsStringIgnoringCase('host', $guidance);
        }

        self::assertStringContainsString("git --no-pager log -m --format=%H -S'literal'", $skill);
        self::assertStringContainsString("git grep -c -F 'literal'", $skill);
        self::assertStringContainsString('Do not cap the unfiltered `-m` list with `--max-count`', $skill);
        self::assertStringContainsString('--no-scripts --no-plugins', $skill);
        self::assertStringContainsString('git grep -c -F', $investigator);
        self::assertStringContainsString('cannot reveal a revert that the automatic merge itself produced', $skill);
        self::assertStringContainsString('An empty path-limited result is therefore not evidence', $skill);
        self::assertStringContainsString('same independent regression test', $skill);
        self::assertStringContainsString('never a revision\'s own tests', $skill);
        self::assertStringContainsString('known-good, suspected-bad and fixed revisions', $skill);
        self::assertStringContainsString('A worktree is not a sandbox', $skill);
        self::assertStringContainsString('The investigator stays read-only', $skill);
        self::assertStringContainsString('these are report words, not workflow states', $skill);
        self::assertStringContainsString('git log -m -S', $investigator);
        self::assertStringContainsString('Historical test confirmation is host work', $investigator);
        self::assertStringContainsString('do not run them', $investigator);
    }

    public function testSurgicalBugFixRoutesToReadOnlyHistoryInvestigationWithoutDuplicatingIt(): void
    {
        $root = dirname(__DIR__);
        $skill = file_get_contents($root . '/resources/skills/agent-loop-surgical-edit/SKILL.md');
        $builder = file_get_contents($root . '/resources/subagents/agent-loop-surgical-builder.md');
        $investigator = file_get_contents($root . '/resources/skills/agent-loop-investigate/SKILL.md');
        $bootstrap = file_get_contents($root . '/resources/skills/agent-loop-discipline/SKILL.md');

        self::assertIsString($skill);
        self::assertIsString($builder);
        self::assertIsString($investigator);
        self::assertIsString($bootstrap);

        foreach ([$skill, $builder] as $guidance) {
            self::assertStringContainsString('agent-loop-investigate', $guidance);
            self::assertStringContainsStringIgnoringCase('regression', $guidance);
            self::assertStringContainsStringIgnoringCase('security fix', $guidance);
            self::assertStringContainsStringIgnoringCase('before edit', $guidance);
            self::assertStringContainsStringIgnoringCase('greenfield', $guidance);
            self::assertStringContainsStringIgnoringCase('scope_expanded', $guidance);
            self::assertStringNotContainsString('git --no-pager log', $guidance);
        }

        self::assertStringContainsString('## Bounded Git History Investigation', $investigator);
        self::assertStringNotContainsString('## Bounded Git History Investigation', $skill);
        self::assertStringNotContainsString('agent-loop-investigate', $bootstrap);
    }

    public function testPackageOwnedAgentAssetsContainNoRemoteBootstrap(): void
    {
        $root = dirname(__DIR__) . '/resources';
        $paths = array_merge(
            glob($root . '/skills/*/SKILL.md') ?: [],
            glob($root . '/subagents/*.md') ?: [],
            glob($root . '/codex-hooks/*') ?: [],
            glob($root . '/codex-hooks/hooks/*.php') ?: [],
            glob($root . '/claude-hooks/*') ?: [],
            glob($root . '/claude-hooks/hooks/*.php') ?: [],
        );

        self::assertNotSame([], $paths);
        foreach ($paths as $path) {
            if (!is_file($path)) {
                continue;
            }

            $content = (string) file_get_contents($path);
            self::assertStringNotContainsString('raw.githubusercontent.com', $content, $path . ' contains a remote bootstrap URL.');
        }
    }
}
