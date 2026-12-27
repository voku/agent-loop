<?php

declare(strict_types=1);

namespace voku\AgentLoop\Context;

use ItpContext\Contract\RuleIdentifier;
use ItpContext\Enum\Tier;
use ItpContext\Model\RuleDef;
use voku\AgentLoop\PHPStan\Rules\NoFocusedPackageCliInWorkflowRule;
use voku\AgentLoop\Tests\AgentFacingPathGuidanceTest;
use voku\AgentLoop\Tests\ExecutionReviewRoundCapTest;
use voku\AgentLoop\Tests\ExecutionValidationRepairCapTest;
use voku\AgentLoop\Tests\InitToolsCommandTest;
use voku\AgentLoop\Tests\ProjectLayoutOwnershipTest;
use voku\AgentLoop\Tests\ProductionDevDependencyBoundaryTest;
use voku\AgentLoop\Tests\QuickDefaultValidationTest;
use voku\AgentLoop\Tests\RealIssueEvidenceToolBoundaryTest;
use voku\AgentLoop\Tests\WorkflowCloseCommandTest;

/**
 * The architecture intent a reader cannot recover from the code alone.
 *
 * Every rule here was violated at least once by a change that passed review,
 * which is the bar for adding one: a rule nobody has broken is a comment. Each
 * names the check that would catch the next violation, so `verified_by` stays a
 * reference an agent can run rather than a claim it has to trust.
 *
 * Keep this small. Density is the point — annotating everything produces a
 * second copy of the code with none of its precision.
 */
enum ArchitectureRules implements RuleIdentifier
{
    case SingleStatePathOwner;
    case TypedPackageApisInsideWorkflow;
    case EvidenceIsNotAuthority;
    case ExternalToolsStayOptional;
    case WorkflowActorIsAttribution;
    case RecordedFactsAreRead;
    case EveryUncommittedLineCounts;

    public function getDefinition(): RuleDef
    {
        return match ($this) {
            self::SingleStatePathOwner => new RuleDef(
                statement: 'Only ProjectLayout may spell a repository-local state path.',
                tier: Tier::Critical,
                owner: 'voku/agent-loop',
                rationale: 'A second literal is a second answer to "where does this live", and the two agree only in the '
                    . 'default configuration. That is how a read-only projection kept reading a pre-consolidation session '
                    . 'root after the migration, and how `setup tools` reported a built agent-map index as never built '
                    . 'while ignoring a configured state_root.',
                verifiedBy: [ProjectLayoutOwnershipTest::class, InitToolsCommandTest::class],
                refs: ['docs/compact-layout.md', 'src/ProjectLayout.php'],
            ),
            self::TypedPackageApisInsideWorkflow => new RuleDef(
                statement: 'Workflow orchestration calls typed package APIs, never a focused package CLI.',
                tier: Tier::Important,
                owner: 'voku/agent-loop',
                rationale: 'Shelling out to a sibling package duplicates argv, path, default and failure knowledge that '
                    . 'the package already owns, and the duplicate drifts silently because nothing type-checks a string.',
                verifiedBy: [NoFocusedPackageCliInWorkflowRule::class],
                refs: ['docs/architecture/first-party-capability-matrix.md'],
            ),
            self::EvidenceIsNotAuthority => new RuleDef(
                statement: 'Generated evidence never becomes approval: a produced artifact is not a passed gate.',
                tier: Tier::Critical,
                owner: 'voku/agent-loop',
                rationale: 'Rendering a review prompt, running a heuristic scanner or exercising an APPROVE transition '
                    . 'produces evidence about a check, not the judgment the check exists to obtain. Collapsing the two '
                    . 'lets a lifecycle report success while the artifact it wrote says the decision is missing.',
                verifiedBy: [WorkflowCloseCommandTest::class],
                refs: ['docs/dogfood/self-shaping.md', 'docs/workflow/learning-boundary.md'],
            ),
            self::ExternalToolsStayOptional => new RuleDef(
                statement: 'External evidence tools are discovered and reported, never required to run the workflow.',
                tier: Tier::Important,
                owner: 'voku/agent-loop',
                rationale: 'An absent tool is one evidence plane a run does not have, not a broken setup. Treating '
                    . 'presence as a precondition would make the workflow unusable in exactly the repositories that '
                    . 'have not adopted the tooling yet.',
                verifiedBy: [RealIssueEvidenceToolBoundaryTest::class, InitToolsCommandTest::class],
                refs: ['docs/dogfood/real-issue-acceptance.md'],
            ),
            self::WorkflowActorIsAttribution => new RuleDef(
                statement: 'Workflow actor strings record attribution; they do not authenticate the named person.',
                tier: Tier::Important,
                owner: 'voku/agent-loop',
                rationale: 'A caller-supplied --by value can describe who a decision is attributed to, but a string check '
                    . 'cannot prove who supplied it. The repository and its write boundary remain the trust boundary; '
                    . 'reserved-prefix checks enforce workflow consistency only.',
                verifiedBy: [ProductionDevDependencyBoundaryTest::class],
                refs: ['docs/workflow/learning-boundary.md', 'src/Workflow/WorkflowLearningRecorder.php'],
                changeGuidance: 'Do not describe --by or its reserved-prefix check as authentication or a security boundary. '
                    . 'Inspect the command inputs and repository write assumptions before expanding its guarantees.',
            ),
            self::RecordedFactsAreRead => new RuleDef(
                statement: 'What happened in a Run is recorded when it is accepted. Later code uses that record and does not read the evidence again to find it out.',
                tier: Tier::Important,
                owner: 'voku/agent-loop',
                rationale: 'Two places had this fault. One read old evidence files again to compare failures: one damaged file '
                    . 'changed the count from 2 to 5, and the Run did not stop for a person after three equal failures. Tests '
                    . 'stay green until the two answers differ.',
                verifiedBy: [ExecutionValidationRepairCapTest::class, ExecutionReviewRoundCapTest::class],
                refs: ['docs/adr/0001-read-the-recorded-fact.md'],
                changeGuidance: 'Counting or comparing recorded values is fine. If a value you need is not recorded, record it when the '
                    . 'result is accepted. A missing record is unknown and equals nothing. Only data from before the record existed '
                    . 'may be worked out, with a comment that says so.',
            ),
            self::EveryUncommittedLineCounts => new RuleDef(
                statement: 'Every uncommitted line of a file counts towards the 60 lines of a quick fix, also a line that was there before the task.',
                tier: Tier::Important,
                owner: 'voku/agent-loop',
                rationale: 'agent-loop cannot tell who wrote an uncommitted line. A version that counted only from the start of the '
                    . 'task was built and rejected: an agent that edits first and runs quick afterwards has no limit any more.',
                verifiedBy: [QuickDefaultValidationTest::class],
                refs: ['docs/adr/0002-every-uncommitted-line-counts.md'],
                changeGuidance: 'Do not leave lines out because they were there earlier. Say how many there are and never ask to undo '
                    . 'them. A changelog is the only exception.',
            ),
        };
    }
}
