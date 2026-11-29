<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use voku\AgentLoop\Init\HostCapability;
use voku\AgentLoop\Init\HostCapabilityMatrix;
use voku\AgentLoop\Init\HostCapabilityStatus;
use voku\AgentLoop\Init\HostRuntimeEvidence;
use voku\AgentLoop\Init\InitAgent;

/**
 * @internal
 */
final class HostCapabilityMatrixTest extends TestCase
{
    public function testEveryCanonicalAgentDeclaresEveryCapabilityExactlyOnce(): void
    {
        foreach (InitAgent::canonicalNames() as $agent) {
            $rows = HostCapabilityMatrix::forAgent($agent);

            self::assertCount(count(HostCapability::cases()), $rows);
            self::assertSame(
                array_map(static fn (HostCapability $capability): string => $capability->value, HostCapability::cases()),
                array_map(static fn (array $row): string => $row['capability']->value, $rows),
            );
        }
    }

    public function testPortableSkillAndSubagentProjectionIsSupportedForEveryCanonicalAgent(): void
    {
        foreach (InitAgent::canonicalNames() as $agent) {
            self::assertSame(HostCapabilityStatus::Supported, HostCapabilityMatrix::status($agent, HostCapability::SkillProjection));
            self::assertSame(HostCapabilityStatus::Supported, HostCapabilityMatrix::status($agent, HostCapability::SubagentProjection));

            foreach ([HostCapability::SkillProjection, HostCapability::SubagentProjection] as $capability) {
                $description = HostCapabilityMatrix::describe($agent, $capability);
                self::assertSame('adapter-declared', $description['evidence']);
                self::assertNotSame('', $description['mechanism']);
            }
        }
    }

    public function testReadOnlySubagentEnforcementReflectsObservedRuntimeBoundary(): void
    {
        self::assertSame(
            HostCapabilityStatus::Degraded,
            HostCapabilityMatrix::status('codex', HostCapability::SubagentReadOnlyEnforcement),
        );
        $codex = HostCapabilityMatrix::describe('codex', HostCapability::SubagentReadOnlyEnforcement, '0.157.0');
        self::assertSame('adapter-declared;live-runtime-refuted', $codex['evidence']);
        self::assertSame(
            'canonical subagent mutation: read-only -> Codex sandbox_mode = read-only; Codex 0.157.0 selected-child runtime proof observed no authority downgrade',
            $codex['mechanism'],
        );

        self::assertSame(
            HostCapabilityStatus::Supported,
            HostCapabilityMatrix::status('cursor', HostCapability::SubagentReadOnlyEnforcement),
        );
        $cursor = HostCapabilityMatrix::describe('cursor', HostCapability::SubagentReadOnlyEnforcement);
        self::assertSame('adapter-declared', $cursor['evidence']);
        self::assertSame(
            'canonical subagent mutation: read-only -> Cursor readonly = true',
            $cursor['mechanism'],
        );

        foreach (['claude', 'opencode', 'copilot', 'gemini', 'antigravity'] as $agent) {
            self::assertSame(
                HostCapabilityStatus::Unsupported,
                HostCapabilityMatrix::status($agent, HostCapability::SubagentReadOnlyEnforcement),
            );
            $description = HostCapabilityMatrix::describe($agent, HostCapability::SubagentReadOnlyEnforcement);
            self::assertSame('no-agent-loop-projector', $description['evidence']);
            self::assertSame(
                'no agent-loop read-only subagent enforcement projector',
                $description['mechanism'],
            );
        }
    }

    public function testPolicyProjectionExistsOnlyWhereRepositoryPolicyCanBeRepresentedHonestly(): void
    {
        foreach (['codex', 'claude', 'opencode', 'cursor'] as $agent) {
            self::assertSame(HostCapabilityStatus::Supported, HostCapabilityMatrix::status($agent, HostCapability::PolicyProjection));
            self::assertSame(
                'adapter-declared',
                HostCapabilityMatrix::describe($agent, HostCapability::PolicyProjection)['evidence'],
            );
        }

        foreach (['copilot', 'gemini', 'antigravity'] as $agent) {
            self::assertSame(HostCapabilityStatus::Unsupported, HostCapabilityMatrix::status($agent, HostCapability::PolicyProjection));
            self::assertSame(
                'no agent-loop host policy projector',
                HostCapabilityMatrix::describe($agent, HostCapability::PolicyProjection)['mechanism'],
            );
        }
    }

    public function testHookBackedDisciplineReflectsHostSpecificRuntimeEvidence(): void
    {
        $hookBacked = [
            HostCapability::SessionBootstrap,
            HostCapability::SubagentBootstrap,
            HostCapability::PreToolGuardrail,
            HostCapability::RepositoryHooks,
        ];

        foreach ($hookBacked as $capability) {
            self::assertSame(HostCapabilityStatus::Supported, HostCapabilityMatrix::status('codex', $capability, '0.157.0'));
            self::assertSame(
                'adapter-declared;live-runtime-verified',
                HostCapabilityMatrix::describe('codex', $capability, '0.157.0')['evidence'],
            );

            foreach (['opencode', 'copilot', 'gemini', 'antigravity'] as $agent) {
                self::assertSame(HostCapabilityStatus::Unsupported, HostCapabilityMatrix::status($agent, $capability));
                $description = HostCapabilityMatrix::describe($agent, $capability);
                self::assertSame('no-agent-loop-projector', $description['evidence']);
                self::assertSame('no agent-loop host-native projector', $description['mechanism']);
            }
        }

        self::assertStringContainsString(
            'Codex 0.157.0 project-trust and persisted-hash runtime proofs observed execution',
            HostCapabilityMatrix::describe('codex', HostCapability::SessionBootstrap, '0.157.0')['mechanism'],
        );
        self::assertStringContainsString(
            'Codex 0.157.0 selected-child runtime proof observed execution',
            HostCapabilityMatrix::describe('codex', HostCapability::SubagentBootstrap, '0.157.0')['mechanism'],
        );
        self::assertStringContainsString(
            'Codex 0.157.0 canonical exec_command/Bash runtime proof observed deny enforcement',
            HostCapabilityMatrix::describe('codex', HostCapability::PreToolGuardrail, '0.157.0')['mechanism'],
        );

        self::assertSame(
            HostCapabilityStatus::Supported,
            HostCapabilityMatrix::status('claude', HostCapability::PreToolGuardrail, '2.1.287'),
        );
        self::assertSame(
            'adapter-declared;live-runtime-verified',
            HostCapabilityMatrix::describe('claude', HostCapability::PreToolGuardrail, '2.1.287')['evidence'],
        );
        self::assertStringContainsString(
            'Claude 2.1.287 runtime proof observed bounded alternate-publication deny enforcement under bypassPermissions',
            HostCapabilityMatrix::describe('claude', HostCapability::PreToolGuardrail, '2.1.287')['mechanism'],
        );

        foreach ([HostCapability::SessionBootstrap, HostCapability::SubagentBootstrap] as $capability) {
            self::assertSame(
                HostCapabilityStatus::Supported,
                HostCapabilityMatrix::status('claude', $capability, '2.1.287'),
            );
            self::assertSame(
                'adapter-declared;live-runtime-verified',
                HostCapabilityMatrix::describe('claude', $capability, '2.1.287')['evidence'],
            );
            foreach ([null, '2.1.288'] as $otherVersion) {
                self::assertSame(HostCapabilityStatus::Degraded, HostCapabilityMatrix::status('claude', $capability, $otherVersion));
                self::assertSame(
                    'adapter-declared;live-runtime-unverified',
                    HostCapabilityMatrix::describe('claude', $capability, $otherVersion)['evidence'],
                );
            }
        }

        // The maintainer approval promotes only session/subagent bootstrap; aggregate hook coverage stays degraded.
        foreach ([null, '2.1.287'] as $version) {
            self::assertSame(HostCapabilityStatus::Degraded, HostCapabilityMatrix::status('claude', HostCapability::RepositoryHooks, $version));
            self::assertSame(
                'adapter-declared;live-runtime-unverified',
                HostCapabilityMatrix::describe('claude', HostCapability::RepositoryHooks, $version)['evidence'],
            );
            self::assertArrayNotHasKey('runtime_evidence', HostCapabilityMatrix::describe('claude', HostCapability::RepositoryHooks, $version));
        }
        self::assertSame(
            HostCapabilityStatus::Unsupported,
            HostCapabilityMatrix::status('claude', HostCapability::SubagentReadOnlyEnforcement, '2.1.287'),
        );

        foreach ([HostCapability::PreToolGuardrail, HostCapability::RepositoryHooks] as $capability) {
            self::assertSame(HostCapabilityStatus::Degraded, HostCapabilityMatrix::status('cursor', $capability));
            self::assertSame(
                'adapter-declared;live-runtime-unverified',
                HostCapabilityMatrix::describe('cursor', $capability)['evidence'],
            );
        }

        foreach ([HostCapability::SessionBootstrap, HostCapability::SubagentBootstrap] as $capability) {
            self::assertSame(HostCapabilityStatus::Unsupported, HostCapabilityMatrix::status('cursor', $capability));
            self::assertSame(
                'no-agent-loop-projector',
                HostCapabilityMatrix::describe('cursor', $capability)['evidence'],
            );
        }
    }

    public function testRuntimeEvidenceIsVerifiedOnlyForTheExactTestedVersion(): void
    {
        $capability = HostCapability::PreToolGuardrail;

        self::assertSame(
            'adapter-declared;live-runtime-verified',
            HostCapabilityMatrix::describe('codex', $capability, '0.157.0')['evidence'],
        );
        foreach ([null, '0.158.0', 'not-a-version'] as $version) {
            $description = HostCapabilityMatrix::describe('codex', $capability, $version);
            self::assertSame(HostCapabilityStatus::Degraded, $description['status']);
            self::assertSame('adapter-declared;live-runtime-unverified', $description['evidence']);
            self::assertStringContainsString('0.157.0', $description['mechanism']);
        }

        self::assertSame(
            HostCapabilityStatus::Supported,
            HostCapabilityMatrix::status('claude', $capability, '2.1.287'),
        );
        self::assertSame(
            HostCapabilityStatus::Degraded,
            HostCapabilityMatrix::status('claude', $capability, '2.1.288'),
        );
    }

    public function testRuntimeProvenanceAndFreshnessAreTypedAndIndependentFromProjection(): void
    {
        $capability = HostCapability::PreToolGuardrail;
        foreach (['codex' => '0.157.0', 'claude' => '2.1.287'] as $host => $version) {
            $row = HostCapabilityMatrix::describe($host, $capability, $version);
            $evidence = $row['runtime_evidence'] ?? null;
            self::assertInstanceOf(HostRuntimeEvidence::class, $evidence);
            self::assertSame($host, $evidence->host);
            self::assertSame($capability, $evidence->capability);
            self::assertSame($version, $evidence->hostVersion);
            self::assertSame('2026-10-19', $evidence->verifiedAt->format('Y-m-d'));
            self::assertStringContainsString('https://github.com/voku/agent-loop/actions/runs/', $evidence->evidenceRef);
            self::assertStringContainsString('ac1b898', $evidence->verifiedBy);
            self::assertSame('exact_verified', $evidence->classification($version));
            self::assertSame('unavailable', $evidence->classification(null));
            foreach (['0.0.1', '999.0.0', 'malformed'] as $other) {
                self::assertSame('drift_unverified', $evidence->classification($other));
            }
            self::assertSame('adapter-declared', HostCapabilityMatrix::describe($host, HostCapability::SkillProjection, null)['evidence']);
        }
    }

    public function testClaudeBootstrapClaimsPointAtTheExactContextHookProofAndStayBounded(): void
    {
        $expected = [
            HostCapability::SessionBootstrap->value => [
                'projection: adapter-declared; host consumption: Claude 2.1.287 runtime proof observed the projected additionalContext exactly once in a fresh non-interactive claude -p startup request',
                'runtime enforcement: none claimed',
                'unverified: SessionStart and SubagentStart registered together (the proof registered each alone), resume, clear, compact, fork, interactive sessions and workspace trust, MCP authority',
            ],
            HostCapability::SubagentBootstrap->value => [
                'projection: adapter-declared; host consumption: Claude 2.1.287 runtime proof observed the projected additionalContext exactly once in a native foreground Agent child request of a fresh non-interactive claude -p session',
                'runtime enforcement: none claimed, subagent read-only enforcement remains unsupported',
                'unverified: SessionStart and SubagentStart registered together (the proof registered each alone), children of resumed, cleared or compacted sessions, interactive sessions and workspace trust, MCP authority',
            ],
        ];

        foreach ([HostCapability::SessionBootstrap, HostCapability::SubagentBootstrap] as $capability) {
            $row = HostCapabilityMatrix::describe('claude', $capability, '2.1.287');
            foreach ($expected[$capability->value] as $fragment) {
                self::assertStringContainsString($fragment, $row['mechanism']);
            }

            $evidence = $row['runtime_evidence'] ?? null;
            self::assertInstanceOf(HostRuntimeEvidence::class, $evidence);
            self::assertSame('claude', $evidence->host);
            self::assertSame($capability, $evidence->capability);
            self::assertSame('2.1.287', $evidence->hostVersion);
            self::assertSame('2026-11-29T07:36:35+00:00', $evidence->verifiedAt->format(DATE_ATOM));
            self::assertSame('https://github.com/voku/agent-loop/actions/runs/46238739502', $evidence->evidenceRef);
            self::assertSame(
                'GitHub Actions pinned claude runtime proof step "Prove Claude SessionStart and SubagentStart hook context" at 8d24d31643faca752f71559acc25597365884141, gated by tools/Dogfood/claude-runtime-proof-analyze.py',
                $evidence->verifiedBy,
            );

            $drifted = HostCapabilityMatrix::describe('claude', $capability, '2.1.288');
            self::assertStringContainsString('live-runtime evidence unverified (tested=2.1.287, current=2.1.288)', $drifted['mechanism']);
        }

        // The PreToolUse claim keeps its own, older proof run.
        $preTool = HostCapabilityMatrix::describe('claude', HostCapability::PreToolGuardrail, '2.1.287')['runtime_evidence'] ?? null;
        self::assertInstanceOf(HostRuntimeEvidence::class, $preTool);
        self::assertSame('https://github.com/voku/agent-loop/actions/runs/39291414596', $preTool->evidenceRef);
    }

    public function testClaudeContextHookEvidenceStepStillExistsInThePinnedWorkflow(): void
    {
        $workflow = file_get_contents(dirname(__DIR__) . '/.github/workflows/claude-runtime-proof.yml');
        self::assertIsString($workflow);
        self::assertStringContainsString("CLAUDE_VERSION: '2.1.287'", $workflow);
        self::assertStringContainsString('- name: Prove Claude SessionStart and SubagentStart hook context', $workflow);
        self::assertStringContainsString('only_hook_event SessionStart', $workflow);
        self::assertStringContainsString('only_hook_event SubagentStart', $workflow);
        self::assertStringContainsString('resume_exact_once_context: true', $workflow);
        self::assertStringContainsString('interactive_workspace_trust: true', $workflow);

        $analyzer = file_get_contents(dirname(__DIR__) . '/tools/Dogfood/claude-runtime-proof-analyze.py');
        self::assertIsString($analyzer);
        self::assertStringContainsString('SessionStart: expected exactly one projected hook context', $analyzer);
        self::assertStringContainsString('SubagentStart: expected exactly one projected hook context', $analyzer);
    }

    public function testHistoricalRefutationDoesNotBecomeEvidenceForADifferentRuntime(): void
    {
        foreach ([null, '0.158.0'] as $version) {
            $row = HostCapabilityMatrix::describe('codex', HostCapability::SubagentReadOnlyEnforcement, $version);
            self::assertSame('adapter-declared;live-runtime-unverified', $row['evidence']);
            self::assertStringContainsString('live-runtime evidence unverified (tested=0.157.0, current=' . ($version ?? 'unknown') . ')', $row['mechanism']);
            self::assertSame(HostCapabilityStatus::Degraded, $row['status']);
        }
    }

    public function testKnownNativeMechanismsAreExplainedWithoutClaimingRuntimeExecution(): void
    {
        self::assertSame(
            'SKILL.md -> GitHub Copilot skills directory',
            HostCapabilityMatrix::describe('copilot', HostCapability::SkillProjection)['mechanism'],
        );
        self::assertSame(
            'SKILL.md -> OpenCode .opencode/skills directory',
            HostCapabilityMatrix::describe('opencode', HostCapability::SkillProjection)['mechanism'],
        );
        self::assertSame(
            'SKILL.md -> Cursor .cursor/skills directory',
            HostCapabilityMatrix::describe('cursor', HostCapability::SkillProjection)['mechanism'],
        );
        self::assertSame(
            'canonical subagent -> Cursor .cursor/agents Markdown definition',
            HostCapabilityMatrix::describe('cursor', HostCapability::SubagentProjection)['mechanism'],
        );
        self::assertSame(
            '.codex/rules/agent-loop.rules forbidden direct publication command prefixes',
            HostCapabilityMatrix::describe('codex', HostCapability::PolicyProjection)['mechanism'],
        );
        self::assertSame(
            'Codex hooks.json PreToolUse ^Bash$ command hook; Codex 0.157.0 canonical exec_command/Bash runtime proof observed deny enforcement',
            HostCapabilityMatrix::describe('codex', HostCapability::PreToolGuardrail, '0.157.0')['mechanism'],
        );
        self::assertSame(
            'Claude project settings granular hook registrations + repository-local command hooks',
            HostCapabilityMatrix::describe('claude', HostCapability::RepositoryHooks)['mechanism'],
        );
        self::assertSame(
            'Claude project settings PreToolUse ^Bash$ command hook; Claude 2.1.287 runtime proof observed bounded alternate-publication deny enforcement under bypassPermissions',
            HostCapabilityMatrix::describe('claude', HostCapability::PreToolGuardrail, '2.1.287')['mechanism'],
        );
        self::assertSame(
            '.cursor/hooks.json beforeShellExecution fail-closed shell authority policy',
            HostCapabilityMatrix::describe('cursor', HostCapability::PolicyProjection)['mechanism'],
        );
        self::assertSame(
            'Cursor .cursor/hooks.json beforeShellExecution + repository-local fail-closed shell authority guard',
            HostCapabilityMatrix::describe('cursor', HostCapability::PreToolGuardrail)['mechanism'],
        );
    }

    public function testUnknownCanonicalAgentIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown canonical agent: imaginary-agent');

        HostCapabilityMatrix::forAgent('imaginary-agent');
    }
}
