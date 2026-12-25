# First-Party Agent Capability Matrix

This is the current ownership map for first-party agent behavior. Historical migration notes belong in PRs/issues, not in the live architecture contract.

> Author behavior once at the semantic owner. Project it through thin host/workflow adapters. Generated files are not runtime evidence.

## Semantic ownership

| Capability | Owner | `agent-loop` responsibility |
|---|---|---|
| Engineering lessons and principle history | `voku/learnings` | Architecture input only; never dump it wholesale into runtime context |
| Technology-neutral non-trivial engineering reasoning | `voku/agent-skills/engineering-codelight` | Route to the portable reasoning lens inside the current lifecycle action when relevant; do not copy its laws or create parallel workflow state |
| Implementation-time simplicity | `voku/agent-skills/coding-simplicity` | Select/project it for coding, bug fixing, and refactoring; do not copy its rules into session bootstrap |
| PHP static-analysis, testing, security, performance, type, architecture, and runtime-diagnostic guidance | `voku/agent-skills` | Select/project the relevant retained skill; generic framework/language knowledge stays with repository evidence and current semantic-owner documentation |
| Engineering review lenses | `voku/agent-skills/code-review-*` | Provide exact scope/evidence, select one dominant lens, persist the lens-local result, allow at most one evidence-backed handoff |
| Developer-facing prose shape for review results, questions and decision requests | `voku/agent-skills/developer-communication` | Reference it as optional from the review skill, reviewer subagents and the decision guidance; never copy its rules. It shapes the host's own lines and its version of a decision brief: it does not shorten status blocks, commands or evidence |
| Workflow phases, approval, review gate, learning decision, verify, close | `voku/agent-loop` | Canonical owner |
| Process/evidence blind-spot review | `voku/agent-loop` | Deterministic lifecycle check, separate from engineering review |
| Task assumptions, decisions, checkpoints, validation evidence | `voku/agent-session` | Orchestrate through typed package APIs |
| Bounded symbol/caller/context navigation | `voku/agent-map` | Select real source; generated map remains navigation only |
| Task-scoped L2 context compilation | `voku/agent-recall-compiler` | Compile/select task guidance |
| Findings, proposals, evidence, reviewed learning boundary | `voku/agent-learning` | Route reusable observations through explicit review before durable guidance |
| Skill projection/install | `voku/agent-loop` | Merge explicit local canonical roots, fail duplicate IDs, track one managed projection |
| Subagent representation and mutation intent | `voku/agent-loop` | Render one canonical role into host-native representation; project mutation enforcement only where the host exposes an owned native mapping |
| Host authority policy projection | `voku/agent-loop` | Project only policy that the host can represent honestly; keep trust, Auto Mode, and other user/runtime decisions outside repository ownership |
| Workflow/bootstrap hooks | `voku/agent-loop` | Project workflow/navigation/evidence discipline through explicit host adapters; do not smuggle engineering skills into every session |
| Host capability/discovery reporting | `voku/agent-loop` | Report adapter capability through `HostCapabilityMatrix` and converge current repository integration through `setup host-status`; never claim runtime consumption from file presence |

## Engineering-skill boundary

`agent-loop-discipline` is intentionally a minimal always-on lifecycle/evidence bootstrap. Conditional engineering routing belongs to the repository router and focused workflow/role surfaces rather than the SessionStart payload.

`engineering-codelight` owns technology-neutral reasoning for non-trivial engineering work. It is workflow-neutral: the active project lifecycle remains authoritative, and Loop loads only the smallest relevant skill combination instead of injecting Codelight routing or its reasoning body into every session or specialist.

For implementation minimization, the Ponytail-derived rules live in `coding-simplicity`:

```text
understand flow
  -> no change
  -> reuse repository owner
  -> stdlib
  -> native platform
  -> installed dependency
  -> shared root-cause fix
  -> minimum new code
```

That skill also owns the safety and verification floors. SessionStart/SubagentStart do not inject either the Codelight reasoning body or this implementation ladder into unrelated planning, research, review orchestration, or delegation.

Review-time simplicity is a separate concern: `code-review-simplicity` judges an existing diff; `coding-simplicity` guides implementation choices.

## Skill-source contract

`agent-loop` keeps its package workflow-skill root authoritative and may merge additional explicitly supplied **local** skill roots.

- collect/check roots before target mutation;
- missing or unreadable explicit roots fail;
- duplicate skill IDs fail;
- one target manifest tracks the merged projection;
- no remote source is downloaded by `install-assets`;
- the caller owns source provenance and may pin/check out the source before invocation.

`voku/agent-loop` requires `voku/agent-skills`. `install-assets` projects only the skills Loop guidance references (`FirstPartyPackageCatalog::AGENT_SKILLS_EXPORTS`: `code-review-*`, `coding-simplicity`, `developer-communication`, `engineering-codelight`, `requirements-interview`, `simulated-user-testing`) with owner `voku/agent-skills`; `AgentSkillsFirstPartyExportTest` fails when a Loop resource references a skill outside that list. The rest of the catalog is opt-in: `setup wizard` offers it as `agent_skills.optional`, read from the installed package, and `init.json` `agent_skills` selects it. The same skill id from a different path fails closed.

Installed release-set CI uses the locked `voku/agent-skills` package (`vendor/voku/agent-skills/skills` as extra root) and proves package workflow skills plus the retained engineering catalog coexist in the projected host roots, including `engineering-codelight`, `coding-simplicity`, `php-static-analysis`, `linux-strace`, and review skills while removed cookbook skills stay absent.

## Projection is not runtime behavior

Status meanings are strict:

- `supported`: `agent-loop` owns a host adapter/projector for the capability and contract tests can exercise that repository-side boundary;
- `degraded`: a native adapter exists, but the stronger runtime/delegation behavior implied by the capability is unverified or has been observed not to hold at a validated runtime boundary;
- `unsupported`: `agent-loop` has no adapter/projector for the capability.

`setup host-status` separately reports whether the current repository projection is present and current. Neither `supported` nor a current projection proves that a running host session consumed it.

A stronger runtime claim requires separate host evidence. PR #727 provides one
bounded example: Codex 0.157.0 explicitly selecting
`$agent-loop-workflow` loads that projected `SKILL.md` body into the real
provider request, while the paired baseline does not. This is evidence for one
package-owned skill and one explicit-selection path only; it does not promote
generic skill projection into runtime behavior or prove implicit routing,
`voku/agent-skills` interaction-skill consumption, or other hosts.

| Capability | Codex | Claude | OpenCode | Copilot | Gemini | Antigravity | Cursor |
|---|---|---|---|---|---|---|---|
| skill projection | supported | supported | supported | supported | supported | supported | supported |
| subagent projection | supported | supported | supported | supported | supported | supported | supported |
| read-only subagent enforcement | degraded | unsupported | unsupported | unsupported | unsupported | unsupported | supported |
| policy projection | supported | supported | supported | unsupported | unsupported | unsupported | supported |
| session bootstrap | supported | supported | unsupported | unsupported | unsupported | unsupported | unsupported |
| subagent bootstrap | supported | supported | unsupported | unsupported | unsupported | unsupported | unsupported |
| pre-tool guardrail | supported | supported | unsupported | unsupported | unsupported | unsupported | degraded |
| repository hooks | supported | degraded | unsupported | unsupported | unsupported | unsupported | degraded |

Host-specific policy semantics are intentionally not flattened:

- Codex receives project-layer `.codex/rules/*.rules`; agent-loop-owned direct `git push`, `gh pr create`, and `gh pr merge` prefixes use hard `forbidden`, not `prompt`, so Codex Auto-review cannot approve a matched command. The runtime resolves absolute executable paths to basename rules, but wrapper forms such as `sudo`/`env`, MCP, and other authority routes are separate and unclaimed. The host still owns project trust.

### Codex MCP authority inventory

The Codex 0.157.0 boundary is explicit rather than inferred from the shell policy:

- agent-loop does not project `mcp_servers`, Codex Apps/connector policy, or any MCP-specific allow/deny configuration;
- agent-loop's managed Codex `PreToolUse` hook currently matches `^Bash$` only, so it does not intercept MCP tool calls;
- Codex exposes MCP calls to `PreToolUse` under hook-facing names such as `mcp__<server>__<tool>` and passes the resolved JSON arguments as `tool_input`;
- Codex owns a separate MCP approval path. Configured server/tool approval modes and host permission policy participate in that decision; `read_only_hint` participates in the generic approval requirement, while Codex Apps policy additionally evaluates annotations such as `destructive_hint` and `open_world_hint`;
- those annotations are server/vendor metadata, not agent-loop authorization evidence;
- therefore an MCP tool capable of external mutation remains a host/user-configured authority route outside agent-loop's repository shell-policy claim. A future agent-loop MCP guard would need an explicit owned tool/intent contract instead of blanket-denying every MCP call.

Source boundary checked against `openai/codex` tag `rust-v0.157.0`: `codex-rs/core/src/tools/handlers/mcp.rs` (hook-facing MCP tool name and PreToolUse payload) and `codex-rs/core/src/mcp_tool_call.rs` (MCP approval modes, permission policy, and annotation handling). This is an inventory of the current authority boundary, not proof that arbitrary third-party MCP annotations are correct or trustworthy.
- Codex roles with canonical `mutation: read-only` receive native `sandbox_mode = "read-only"`; this proves deterministic repository projection, not runtime enforcement. Real Codex 0.157.0 proof run `36356682049` selected `agent-loop-investigator` and observed both parent and child writes succeed, producing `role_read_only_not_enforced`. The capability therefore remains `degraded` for this runtime boundary. That proof did not exercise explicit parent runtime overrides, hooks, or MCP, so those surfaces remain separate and unclaimed; see PR #645 and `docs/dogfood/2026-09-27-gh-640-real-learning-reflection.md`.
- Codex hook-backed session bootstrap, subagent bootstrap, pre-tool guardrail, and repository hooks are `supported` because pinned Codex 0.157.0 runtime proofs now observe those exact boundaries: SessionStart execution with project trust plus persisted `trusted_hash` invalidation, SubagentStart execution for a selected managed child, and PreToolUse denial on the canonical `exec_command`/Bash route. This does not widen the claim to MCP, shell-wrapper variants, unrelated tools, explicit parent permission overrides, or the interactive `/hooks` TUI interaction.
- Claude receives shared-project hard `deny` rules for the canonical direct `git push`, `gh pr create`, and `gh pr merge` command forms. Claude Bash rules match command text rather than establishing a security boundary around the underlying program, so alternate executable paths, git option/config forms, quoted subcommands, shell wrappers, MCP, and other authority routes remain separate and unclaimed; Auto Mode classifier configuration remains user/local/managed scoped.
- Claude executable hooks are registered granularly inside project `.claude/settings.json`; agent-loop owns only its canonical command handlers and receipt, while unrelated project hook events, matcher groups, and handlers are preserved. The Claude `PreToolUse` guardrail adds bounded lexical defense-in-depth for known alternate publication forms such as executable paths, `git -C` / `git -c`, simple `sudo` / `env` prefixes, and chained `gh pr create` / `gh pr merge`. Pinned Claude Code 2.1.287 runtime evidence now observes that exact `PreToolUse ^Bash$` hook denying a bounded alternate-publication command even under `bypassPermissions`, so `pre-tool-guardrail` is supported with live-runtime evidence. Aggregate repository-hook coverage, arbitrary shell wrappers, quoted subcommands, MCP, and other authority routes remain separate and unclaimed or degraded as appropriate.
- Claude `session-bootstrap` and `subagent-bootstrap` are `supported` only for pinned Claude Code 2.1.287, and only for the execution contexts the step `Prove Claude SessionStart and SubagentStart hook context` in `.github/workflows/claude-runtime-proof.yml` executes (evidence: `workflow_dispatch` run `46238739502` on `main` at `8d24d31643faca752f71559acc25597365884141`; first added in #819). With only the SessionStart registration active, a fresh non-interactive `claude -p` startup request carries the projected `additionalContext` exactly once; with only the SubagentStart registration active, a native foreground `Agent` child request carries the projected context exactly once. Each hook is registered alone in its own run, so the analyzer's check that the child carries no SessionStart witness holds by the proof's design and is not an independent observation. `tools/Dogfood/claude-runtime-proof-analyze.py` fails the job on any other count. Any other or undetected Claude version reports `degraded` with `live-runtime-unverified`. `repository-hooks` stays `degraded`: the approved promotion covers the two bootstrap capabilities only. Each promoted claim has three evidence levels:

  | Evidence level | `session-bootstrap` | `subagent-bootstrap` |
  |---|---|---|
  | Repository projection | adapter-declared SessionStart registration in `.claude/settings.json` | adapter-declared SubagentStart registration in `.claude/settings.json` |
  | Host consumption | verified for Claude Code 2.1.287 in one fresh non-interactive `claude -p` startup request | verified for Claude Code 2.1.287 in one native foreground `Agent` child request of a fresh non-interactive `claude -p` session |
  | Runtime enforcement | none claimed: injected context is guidance, not an enforcement boundary | none claimed: subagent read-only enforcement stays `unsupported` |
  | Unverified (no evidence) | SessionStart and SubagentStart registered together (the projected configuration; the proof registers each alone); SessionStart `resume`, `clear`, `compact` and `fork`; interactive `claude` sessions and workspace trust; MCP authority | SessionStart and SubagentStart registered together; children of resumed, cleared or compacted sessions; interactive `claude` sessions and workspace trust; MCP authority |

  The projected SessionStart matcher lists `resume`, `clear`, `compact`, and `fork`, but this proof does not run those sources, so they are unverified rather than supported.
- OpenCode receives granular `deny` rules because `--auto` can auto-approve `ask` decisions while explicit denies remain effective.
- Claude, OpenCode, Copilot, Gemini, and Antigravity still receive portable role semantics, but Loop does not invent a read-only enforcement claim without an owned native host mapping.
- Claude roles with canonical `mutation: read-only` receive the frontmatter line `tools: Read, Grep, Glob, Bash, Skill`. Three things stay separate:
  - **Tool selection:** the line names the tools the role is offered, so the edit tools and every other tool schema stay out of that role's context. Measured on Claude Code CLI 2.1.353 with the projected `agent-loop-code-reviewer` as the session's agent (`claude -p --agent`), one turn without a tool call: without a permission flag the role was offered Read, Bash and Skill instead of 36 tools, and its start context fell from 31,773 to 18,836 tokens; with `--allowedTools` naming the five tools it was offered all five instead of 38, and the start context fell from 33,395 to 20,454 tokens (without that flag the build offered Grep and Glob to neither variant). No MCP server was configured in that probe. A role started as a subagent of a running session, other Claude versions and other hosts were not measured.
  - **Permissions:** the line changes no permission setting. The host's own permission rules and the projected `deny` rules decide as before.
  - **Enforcement:** Bash stays in the list, because a reviewer reproduces a finding and calls agent-loop through it, so the role can still write through a shell. The line is no read-only guarantee, and `read-only subagent enforcement` stays `unsupported` for Claude.
- Cursor receives the shared root `AGENTS.md` router, `.cursor/skills`, and `.cursor/agents`; canonical `mutation: read-only` renders as native `readonly: true`. This proves repository-side projection only, not runtime discovery or enforcement.
- Cursor shell authority policy projects one agent-loop-owned `beforeShellExecution` entry into `.cursor/hooks.json` and installs its repository-local guard with `failClosed: true`. Existing unrelated hook entries are preserved. Cursor CLI policy and MCP authority coverage are separate surfaces and remain unclaimed pending #616.
- Cursor `pre-tool-guardrail` and `repository-hooks` remain `degraded` because only the adapter is contract-tested; actual hook execution is Slice 3 runtime evidence. Cursor session/subagent bootstrap remain unsupported because this policy hook does not implement those lifecycle events.
- Cursor runtime probing remains `unprobed`: the generic executable name `agent` is not used for automatic host selection.
- Copilot, Gemini, and Antigravity still converge portable instructions/skills/subagents without an `agent-loop` policy projector; Cursor now has a repository policy projector but still reports its runtime-proof boundary separately.

A vendor feature can prove that a possible mechanism exists; it does not turn an `unsupported` or `degraded` cell green. Change a status only with evidence at the boundary that new status claims.

## Non-goals

- no package/repository per capability noun;
- no universal host schema that erases real client differences;
- no engineering handbook duplicated into workflow/bootstrap guidance;
- no remote marketplace/network dependency in normal runtime;
- no generated-file-presence test presented as delegated runtime proof;
- no automatic durable-memory promotion.

## Dogfood requirement

Changes to these boundaries run through `agent-loop` itself. PR CI executes the real diff through self-shape governance, while installed release-set dogfood projects the exact pinned first-party engineering-skill source into a clean consumer.

For Codelight composition, dogfood must prove both sides of the boundary:

1. the exact pinned `engineering-codelight` skill is loadable/projected beside package-owned workflow skills;
2. the always-on discipline/session context routes to it without containing the nine-law reasoning body, and workflow authority remains the lifecycle result's `next_action_kind` / `next_action`.

For `coding-simplicity`, dogfood likewise proves the loadable implementation skill remains present while the always-on discipline/session context does **not** contain its implementation ladder.
