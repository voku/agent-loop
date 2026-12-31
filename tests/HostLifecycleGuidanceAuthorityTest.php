<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Workflow\HostFrontDoorCommand;

final class HostLifecycleGuidanceAuthorityTest extends TestCase
{
    /**
     * The Slice E falsification pass found ordinary-path guidance still carrying
     * an old phase machine and discovery-before-approval choreography. Guard the
     * concrete shapes that actually drifted; this is not a prose policy engine.
     */
    /**
     * Guidance must route to its authority, not restate it.
     *
     * `agent-loop-workflow`'s own description says to obey the lifecycle kernel's
     * structured next step "instead of reproducing workflow policy in host prose",
     * and its body carried a full copy of the `next_action_kind` treatment contract
     * anyway - a rule the always-on `AGENTS.md` router states and the `enter`/`finish`
     * result itself returns. Three copies of one rule is two chances to drift, and
     * the copy that costs tokens is the one a session has to load.
     *
     * Using a kind in context ("when `finish` returns `command_template`, fill ...")
     * is guidance and stays. Re-declaring what the kinds mean is the duplication.
     */
    public function testOrdinaryGuidanceDoesNotRestateTheNextActionKindContract(): void
    {
        $skill = file_get_contents(
            dirname(__DIR__) . '/resources/skills/agent-loop-workflow/SKILL.md',
        );

        self::assertIsString($skill);
        self::assertStringNotContainsString('`next_action_kind` has one treatment contract', $skill);
        self::assertStringNotContainsString('execute `next_action` as written', $skill);
        self::assertStringNotContainsString('no further lifecycle action is required', $skill);
        self::assertStringContainsString('`AGENTS.md` already defines how to treat each kind', $skill);
        // The routing itself must survive the subtraction.
        self::assertStringContainsString('next_action', $skill);
    }

    /**
     * The router holds the rules of `quick`, because reading them in its help cost every small fix one request that sent
     * the whole context again. The help states them too, so both have to say the same.
     */
    public function testRouterStatesTheRulesOfQuickInTheWordsOfItsHelp(): void
    {
        $router = file_get_contents(dirname(__DIR__) . '/resources/instructions/project-instructions.md');
        self::assertIsString($router);
        $paragraph = array_values(preg_grep('/^One small fix that the developer asked for in this conversation: /', explode("\n", $router)) ?: []);
        self::assertCount(1, $paragraph);
        self::assertLessThanOrEqual(950, strlen($paragraph[0]), 'every request of every session pays for it');
        self::assertStringNotContainsString('--help', $paragraph[0]);

        ob_start();
        (new HostFrontDoorCommand(sys_get_temp_dir()))->run('quick', ['--help']);
        $help = (string) preg_replace('/\s+/', ' ', (string) ob_get_clean());
        foreach ([
            'that the developer asked for in this conversation',
            'Nobody approves or reviews it',
            'at most 2 existing files and the CHANGELOG',
            '60 lines added plus removed',
            'nothing left to decide',
            'no change, even if requested, to a public interface (names, parameters, types), dependency, persisted data or what a safeguard enforces',
            'the fix keeps security, compatibility requirements and unrelated results, exceptions and side effects',
            'before you read the code',
            'does not hold or is unclear, do not edit',
            'workflow plan <task-id> --supersede',
            'finish <task-id>',
        ] as $rule) {
            self::assertStringContainsString($rule, $help);
            self::assertStringContainsString($rule, $paragraph[0]);
        }
    }

    public function testWorkflowSkillIsTheImplementationFrontDoorWithoutParallelAlias(): void
    {
        $root = dirname(__DIR__);
        $skill = file_get_contents($root . '/resources/skills/agent-loop-workflow/SKILL.md');

        self::assertIsString($skill);
        self::assertStringContainsString('end-to-end implementation request', $skill);
        self::assertStringContainsString('This is the implementation front door.', $skill);
        self::assertDirectoryDoesNotExist(
            $root . '/resources/skills/implement',
            'Implementation UX must reuse the lifecycle owner instead of copying it into an alias skill.',
        );
    }

    public function testWorkflowUsesRequirementsInterviewOnlyAsOptionalSpecialistRouting(): void
    {
        $root = dirname(__DIR__);
        $workflow = file_get_contents($root . '/resources/skills/agent-loop-workflow/SKILL.md');

        self::assertIsString($workflow);
        self::assertStringContainsString('being new does **not** by itself require an interview', $workflow);
        self::assertStringContainsString('requirements-interview', $workflow);
        self::assertStringContainsString('skip the specialist when the task is already implementation-ready', $workflow);
        self::assertStringContainsString('Selecting it is specialist routing, not a new lifecycle phase', $workflow);
        self::assertStringContainsString(
            'It must not claim or move the card, approve the Contract, mutate source, perform implementation, or invent lifecycle state.',
            $workflow,
        );
        self::assertDirectoryDoesNotExist(
            $root . '/resources/skills/requirements-interview',
            'Portable requirements clarification must stay owned by agent-skills instead of becoming a Loop lifecycle skill.',
        );
    }

    public function testAlwaysOnDisciplineDoesNotRestateTheNextActionKindContract(): void
    {
        $skill = file_get_contents(
            dirname(__DIR__) . '/resources/skills/agent-loop-discipline/SKILL.md',
        );

        self::assertIsString($skill);
        foreach ([
            '- `command` - run it as written;',
            '- `command_template` - fill model-owned placeholders',
            '- `decision_required` - present the exact human-authority decision',
            '- `host_work` - do the described host-native implementation work;',
            '- `none` - no further lifecycle action.',
        ] as $duplicatedTreatment) {
            self::assertStringNotContainsString($duplicatedTreatment, $skill);
        }

        self::assertStringContainsString(
            'The lifecycle decides what happens next; this SessionStart skill adds no independent ordering rules.',
            $skill,
        );
    }

    /** The rule this skill defers to has to actually be in the always-on router. */
    public function testTheRouterStillCarriesTheContractTheSkillDefersTo(): void
    {
        $router = file_get_contents(dirname(__DIR__) . '/AGENTS.md');

        self::assertIsString($router);
        self::assertStringContainsString('engineering-codelight', $router);
        self::assertStringNotContainsString('C  Context is a dependency', $router);
        foreach (['command', 'command_template', 'decision_required', 'host_work', 'none'] as $kind) {
            self::assertStringContainsString(
                $kind,
                $router,
                'Deferring to the router only works while the router states it.',
            );
        }
    }

    public function testRouterChoosesASpecialistButNotAGovernedPhase(): void
    {
        $root = dirname(__DIR__);
        $router = file_get_contents($root . '/AGENTS.md');
        $workflow = file_get_contents($root . '/resources/skills/agent-loop-workflow/SKILL.md');

        self::assertIsString($router);
        self::assertIsString($workflow);
        self::assertStringContainsString('a router may select a specialist but never a lifecycle phase', $router);
        self::assertStringContainsString('Only the current result routes task start/progress, Recall/L2, repair, Learning, review, or close.', $router);
        self::assertStringContainsString('A task router may choose a specialist skill, never a lifecycle phase.', $workflow);
        self::assertStringContainsString('Only the current result routes task start/progress, Recall or repair, Learning, review, and close.', $workflow);
    }

    public function testOrdinaryHostGuidanceRoutesToCanonicalLifecycleResults(): void
    {
        $root = dirname(__DIR__);
        $paths = [
            $root . '/resources/skills/agent-loop-workflow/SKILL.md',
            $root . '/resources/skills/agent-loop-task-start/SKILL.md',
            $root . '/docs/workflow/lifecycle.md',
            $root . '/docs/quick-start.md',
        ];

        foreach ($paths as $path) {
            $contents = file_get_contents($path);
            self::assertIsString($contents);
            self::assertStringContainsString('next_action', $contents, $path . ' must route through the canonical next step');
            self::assertStringNotContainsString(
                'PLAN -> APPROVE -> ENTER/PREPARE',
                $contents,
                $path . ' must not restore the retired prose phase machine',
            );
            self::assertStringNotContainsString(
                'map build --paths=src,tests',
                $contents,
                $path . ' must not pre-empt the discovery owner with a host-side map rule',
            );
            self::assertStringNotContainsString(
                'workflow close --status done',
                $contents,
                $path . ' must not restore the pre-finish ordinary close choreography',
            );
        }
    }

    /**
     * The owner writes the facts of a decision once (`human_decision.brief`), and the host explains them as
     * `brief.rewrite` asks. Guidance to lay the card out again, field by field, stays retired.
     */
    public function testDecisionGuidanceExplainsTheOwnerBriefInsteadOfPastingIt(): void
    {
        $root = dirname(__DIR__);
        $workflow = file_get_contents($root . '/resources/skills/agent-loop-workflow/SKILL.md');

        self::assertIsString($workflow);
        self::assertStringContainsString('as if the developer had answered it with `brief.rewrite`. Do what that reply says and send your version, not the brief.', $workflow);
        self::assertStringContainsString('where the two differ, `brief.rewrite` and the rules here win.', $workflow);
        self::assertStringContainsString('Never cut a limit, warning or open question that could change the answer.', $workflow);
        self::assertStringContainsString('Original requested: relay its `markdown` unchanged', $workflow);
        self::assertStringContainsString("- Advice: one line starting `My advice (not agent-loop's):` with the choice verified evidence favors and that evidence, or `none` with the unresolved fact or risk.", $workflow);
        self::assertStringContainsString("Run the chosen choice's command from the result you showed, never from a newer one. When the owner refuses, or a newer result shows another brief or other choice commands, present the current decision instead.", $workflow);
        self::assertStringContainsString('Record under your own actor name; use the developer\'s only for a step they explicitly decided in this conversation,', $workflow);
        self::assertStringContainsString('An acknowledgement waives nothing and approves nothing.', $workflow);

        // What a host must read at every decision stays short: the parts about the brief, the host's own lines,
        // the answer and the review acknowledgement together stay within 450 words.
        $words = 0;
        foreach ([
            ['**Answer the "What?".**', '**Show the decision visual'],
            ['**Add after your version', '**On the answer.**'],
            ['**On the answer.**', '**Optional decision explanation.**'],
            ['**Review acknowledgement and Learning disposition', '## Reflection, Future Work'],
        ] as [$from, $to]) {
            $start = strpos($workflow, $from);
            self::assertIsInt($start, $from);
            $end = strpos($workflow, $to, $start);
            self::assertIsInt($end, $to);
            $part = preg_split('/\s+/', trim(substr($workflow, $start, $end - $start)));
            self::assertIsArray($part);
            $words += count($part);
        }
        self::assertLessThanOrEqual(450, $words);

        foreach ([
            'resources/instructions/project-instructions.md',
            'resources/skills/agent-loop-workflow/SKILL.md',
            'resources/skills/agent-loop-workflow/references/developer-interview.md',
            'resources/skills/agent-loop-discipline/SKILL.md',
            'resources/skills/agent-loop-review-close/SKILL.md',
            'resources/skills/agent-loop-task-start/SKILL.md',
            'docs/workflow/humans.md',
            'docs/workflow/lifecycle.md',
            'docs/workflow/decision-explanations.md',
            'docs/quick-start.md',
            'docs/architecture/first-party-capability-matrix.md',
        ] as $path) {
            $contents = file_get_contents($root . '/' . $path);
            self::assertIsString($contents);
            foreach ([
                'complete as details',
                'complete, as details',
                'every card field',
                'every field of that card',
                'Decision first, by default',
                'When you must compose the card yourself',
                'never let it shorten',
                'inline card',
            ] as $retiredRule) {
                self::assertStringNotContainsString($retiredRule, $contents, $path . ' must not tell a host to retell the card');
            }
        }
    }

    public function testTaskStartDoesNotClaimApprovalCreatesPreparedWorkingState(): void
    {
        $path = dirname(__DIR__) . '/resources/skills/agent-loop-task-start/SKILL.md';
        $contents = file_get_contents($path);
        self::assertIsString($contents);

        foreach ([
            'approval prepares the governed Run/Session',
            'workflow approve` creates the governed working state',
            'initial map/Search preflight belongs before approval',
        ] as $retiredClaim) {
            self::assertStringNotContainsString($retiredClaim, $contents);
        }

        self::assertMatchesRegularExpression(
            '/Approval records authority for the exact Contract\s+revision/',
            $contents,
        );
        self::assertMatchesRegularExpression(
            '/preparation happens deterministically behind\s+`enter`/',
            $contents,
        );
    }

    public function testLifecycleReferenceKeepsApprovalAndEnterOwnershipDistinct(): void
    {
        $path = dirname(__DIR__) . '/docs/workflow/lifecycle.md';
        $contents = file_get_contents($path);
        self::assertIsString($contents);

        self::assertStringContainsString('Approval is an authority boundary.', $contents);
        // A named human by default; the agent under a committed `contract.approval: delegated`.
        self::assertMatchesRegularExpression('/That approval is the ordinary\s+task-authority gate\./', $contents);
        self::assertMatchesRegularExpression('/`contract\.approval: delegated`\s+lets\s+the acting agent approve a task\'s first revision under its own name/', $contents);
        self::assertMatchesRegularExpression(
            '/Approval itself does \*\*not\*\*\s+allocate the governed Run, Session or Recall output\./',
            $contents,
        );
        self::assertStringContainsString('`enter` owns deterministic post-approval preparation/reconciliation.', $contents);
        self::assertMatchesRegularExpression(
            '/review acknowledgement, Learning\s+judgment, Recall outcome logging, local commits and closeout inside the same\s+Contract may be delegated to the acting agent\./',
            $contents,
        );
    }
}
