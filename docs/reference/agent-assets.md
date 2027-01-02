# Agent Assets In agent-loop

## Purpose

`agent-loop` owns workflow governance, persisted state, evidence boundaries, narrow role routing, and host projection. Reusable engineering judgment belongs to `voku/agent-skills` or the focused `agent-*` package that owns it.

The Composer package installs reviewed local assets only. `setup` does not clone repositories, run remote installers, or require a plugin marketplace.

Canonical package roots:

- `resources/skills/`
- `resources/subagents/`
- `resources/hooks/codex/`
- `resources/hooks/claude/`
- `resources/tools/`
- `resources/githooks/`
- `resources/make/agent-loop.mk`
- `resources/instructions/project-instructions.md`
- `resources/prompts/operating-prompts.json`

`src/PackageResources.php` owns those locations; see
[repository layout](../contributing/repository-layout.md).

Do not duplicate engineering semantics in package workflow skills merely because a host can inject them at session start.

## First-party install and self-discovery

```bash
vendor/bin/agent-loop setup host-status --format=json
```

When exactly one probed coding-host executable is visible, `host-status` selects it automatically. Otherwise it returns `decision_required` with the explicit `--agent` choice it needs. Antigravity currently has no stable CLI probe and therefore requires explicit selection. Cursor is also intentionally unprobed in this slice: its CLI executable is named `agent`, which is too generic for filename-only auto-detection, so select it explicitly with `--agent=cursor`.

Follow the returned `next_action_kind` / `next_action` until no repository-owned action remains. A normal convergence starts by installing the package-owned assets:

```bash
vendor/bin/agent-loop setup install-assets --agent=all --dry-run
vendor/bin/agent-loop setup install-assets --agent=all
vendor/bin/agent-loop setup host-status --format=json
```

`voku/agent-loop` requires `voku/agent-skills` (`^0.3.8`), so Composer installs it with Loop; a consumer root does not require it separately. If an older root still pins `voku/agent-skills:^0.1` or `^0.2`, remove that constraint or raise it to `^0.3`, otherwise Composer holds `voku/agent-loop` at an older release.

`install-assets` projects only the skills Loop guidance references (`FirstPartyPackageCatalog::AGENT_SKILLS_EXPORTS`) with owner `voku/agent-skills`. The rest of the catalog is opt-in: select it in `.agent-loop/init.json`, or let `setup wizard` offer it as `agent_skills.optional`:

```json
{
  "agent_skills": ["linux-strace"]
}
```

Then run `vendor/bin/agent-loop setup install-assets --agent=all`. An entry that is already projected by default, or that the installed package does not ship, is ignored and reported as `[INFO] setup config:` by `install-assets`. A skill copy that earlier `cp -r` or `npx skills add` instructions placed in a target root is unmanaged: `install-assets` stops at it with `unmanaged target already exists` and names the choices: `--adopt-existing` records the existing copy as managed without touching its content, `--force` overwrites it. Projection proves that assets were installed for supported hosts; it does not prove a host discovered or followed a skill, nor that the skill improved engineering outcomes.

For development against an unreleased catalog candidate, an explicitly pinned checkout can still be projected:

```bash
vendor/bin/agent-loop setup install-assets \
  --agent=all \
  --extra-skills-root=/path/to/agent-skills/skills
```

`--extra-skills-root` is additive and repeatable for that invocation. All roots are checked before target mutation; duplicate skill IDs fail rather than selecting a winner by source order. The caller owns provenance for additional local roots.

When an external local skill root is part of the repository's normal setup, persist it in `.agent-loop/init.json` instead of repeating a CLI flag:

```json
{
  "extra_skills_roots": [
    "../agent-skills/skills",
    "/opt/team-agent-skills"
  ]
}
```

Configured extra skill roots may be project-relative or absolute local paths. They join the owner-computed desired set used by install/status/doctor/host-status; removing a root from the config makes its managed entries stale on the next default sync. The config never clones, downloads, or otherwise resolves a remote source. CLI `--extra-skills-root` remains an invocation-scoped additive override and is never written back into config.

`--agent=all` projects workflow skills and package roles for Codex, Claude Code, OpenCode, Copilot, Gemini CLI, Antigravity, and Cursor. Claude Code 2.1.277+ has built-in `agents-md` plugin support, but its default `claude-md-or-agents-md` mode loads `AGENTS.md` only when the project has no Claude instruction file. agent-loop therefore keeps `CLAUDE.md` with `@AGENTS.md` as the deterministic repository-level import shim instead of depending on per-user plugin options or fallback behavior. Cursor reuses the managed root `AGENTS.md` instruction router, projects skills to `.cursor/skills/<name>/SKILL.md`, and projects subagents to `.cursor/agents/<name>.md`. Executable workflow/bootstrap hook bundles remain an explicit opt-in for Codex and Claude Code. Cursor authority policy is a separate `setup sync-policy --agent=cursor` projection into `.cursor/hooks.json`, not a generic hook-bundle install.

Codex 0.176.0 and later list skills to the model by name only: the Codex feature `omit_skill_descriptions` is on by default, so the model sees a skill's description only after it opens the skill. To show the descriptions, set this in the project's `.codex/config.toml` (Codex reads project configuration in trusted projects only) or in the user's own Codex configuration:

```toml
[features]
omit_skill_descriptions = false
```

The descriptions then take room in every Codex request. `install-assets` prints a note for Codex until `.codex/config.toml` names the key with either value. It does not read the user's configuration and never writes the setting.

When `host-status` recommends `setup install-assets`, its `next_action_effects` explains that the command can update managed project instructions, host instruction imports, skills, subagents and configured Git integration. For `setup sync-policy` it names the commands that the rules block, the files that the step writes, and that tasks also work without it. Both name the matching `--dry-run` command for inspecting proposed changes. The field is null for other actions. The advice does not add a confirmation or change authority.

Its JSON has `agent_loop` with the `version` that answers. `link` is null, unless that is a standalone outside PATH while the files of the project call `agent-loop`: then it says so, with the command that links the launcher. The step that commits the setup repeats it, because the Git hooks need the command too.

`host-status` distinguishes repository convergence from host/user authority:

- instructions, skills, and subagents are checked for current managed projections, not merely manifest presence;
- Codex, Claude Code, OpenCode, and Cursor expose repository policy projection as a separate capability;
- a project can record that it does not adopt the publication deny rules, for example when agents are meant to push and merge after green exact-head CI in a cloud session. Set `"host_policy": {"publication": "host_managed", "reason": "<why>"}` in `.agent-loop/init.json`. `host-status` then reports `policy: waived` with the reason and no longer routes to `sync-policy`, and `sync-policy` (also with `--force`) writes no publication rules and removes none a project already has. agent-loop then stops projecting `git push`, `gh pr create` and `gh pr merge` denies; rules a project already has stay in force until removed by hand, so `waived` describes the recorded decision, not the host's effective permissions. agent-loop's Contract approval, review, exact-head CI and merge gates are unchanged. The setting is recorded attribution, not an authenticated permission. An unknown value, a missing or empty reason, or a non-object `host_policy` is a config warning and keeps the default projection;
- Codex policy uses project `.codex/rules/*.rules`; agent-loop-owned direct `git push`, `gh pr create`, and `gh pr merge` prefixes are `forbidden` rather than `prompt`, so Auto-review is not an approval path for matched commands. Absolute executable paths are resolved by Codex at runtime, while wrapper forms such as `sudo`/`env`, MCP, and other authority routes remain separate; project trust stays host/user-owned;
- Claude executable hook projection merges only agent-loop-owned command registrations into project `.claude/settings.json` and tracks those registrations with a repository receipt under `.claude/hooks/`; unrelated project hook events, matcher groups, and handlers remain project-owned and are preserved;
- Claude `session-bootstrap` and `subagent-bootstrap` are `supported` only when the detected Claude Code version is exactly the pinned 2.1.287 that `.github/workflows/claude-runtime-proof.yml` exercises (step `Prove Claude SessionStart and SubagentStart hook context`): one fresh `claude -p` startup request and one native foreground Agent child request of a fresh `claude -p` session each carry the projected context exactly once. That is evidence of repository projection and host consumption only; no runtime enforcement is claimed, and subagent read-only enforcement stays `unsupported`. both hooks registered together (the proof registers each alone), SessionStart `resume`/`clear`/`compact`/`fork`, Agent children of resumed, cleared or compacted sessions, interactive sessions and workspace trust, and MCP authority are unverified; `repository-hooks` stays `degraded`. See `docs/architecture/first-party-capability-matrix.md` for the cited run;
- Cursor shell policy uses a native `.cursor/hooks.json` `beforeShellExecution` entry plus an agent-loop-owned guard script with `failClosed: true`; unrelated hook entries remain project-owned and are preserved; Cursor CLI policy and MCP authority coverage remain separate and unclaimed;
- Copilot, Gemini CLI, and Antigravity can still converge portable assets even though agent-loop has no repository policy projector for them;
- canonical `mutation: read-only` projects to Cursor frontmatter `readonly: true`; that is deterministic adapter evidence, not proof that a running Cursor instance discovered or enforced the role;
- canonical `mutation: read-only` projects to Claude frontmatter `tools: Read, Grep, Glob, Bash, Skill`, for package roles and for a project's own roles alike. This is tool selection: the role is offered these tools and carries no other tool schema in its context. It is not a permission (no permission setting changes) and not enforcement (Bash stays, so `subagent-read-only-enforcement` remains `unsupported` for Claude). A project installed before this line receives it with `setup install-assets --agent=claude`. Until that install ran, `setup host-status --agent=claude` reports `subagents: missing`, names the four package role files under `outdated` and returns the `install-assets` command as the next action, and `setup status` lists them as `stale` (see [Desired set](#desired-set)). Claude Code reads the agent files again in a new session;
- Cursor `pre-tool-guardrail` and `repository-hooks` are `degraded` until a real Cursor runtime proves hook execution; session/subagent bootstrap remain unsupported;
- `runtime_boundary` describes trust, Auto Mode, runtime discovery, or other host-owned decisions and is never authority to mutate them automatically.

## Bootstrap boundary

`agent-loop-discipline` is deliberately a **minimal always-on workflow bootstrap**. Session/subagent hooks inject only:

- routing to persisted workflow/lifecycle authority;
- workflow evidence integrity;
- bounded workflow-output receipts.

The hook may append bounded resume navigation from current persisted Run state. That navigation is not workflow authority.

Conditional detail stays with the focused owner and is loaded only when the current work needs it:

- workflow/prompt/reflection behavior -> `agent-loop-workflow` plus `resources/prompts/operating-prompts.json`;
- PHP/Map navigation -> `agent-loop-investigate` and the Map boundary below;
- L2 construction -> `agent-loop-l2-context`;
- implementation/review judgment -> the selected engineering/review skill;
- role behavior -> the selected subagent definition;
- review/close detail -> `agent-loop-review-close`.

The always-on bootstrap therefore does **not** carry adaptive-navigation procedures, prompt-control recipes, L2 construction, engineering/role routing, hook detail, or close choreography. Those surfaces remain available without being paid for in every SessionStart/SubagentStart context.

This boundary was retained only after the #663 paired real-host crossover showed the deletion-only bootstrap preserved or improved the required lifecycle, authority, and evidence behavior. The bootstrap must not grow a second copy of focused owner guidance merely because hooks can inject it.

## Engineering skill routing

Reusable engineering behavior is selected when the task needs it:

- `engineering-codelight`: technology-neutral evidence-first reasoning for non-trivial engineering work; it operates inside the current Loop action and does not own lifecycle state;
- `coding-simplicity`: coding, bug fixing, and refactoring with the smallest correct implementation;
- `php-static-analysis`: strict PHP type-contract and analyzer guidance;
- `linux-strace`: bounded Linux syscall/runtime diagnosis when runtime evidence, not generic PHP knowledge, is the question;
- `agent-loop-solution-triage`: triage whether existing code/tests already satisfy a requirement;
- `agent-loop-blindspot-review`: evidence-first stress testing of plans and diffs for hidden failure modes;
- `code-review-*`: one dominant engineering review lens, with at most one evidence-backed handoff;
- `code-review-simplicity`: review-time complexity judgment, distinct from implementation-time `coding-simplicity`.

Select the smallest relevant combination. `engineering-codelight` does not imply that every specialist also loads it.

`coding-simplicity` is the first-party adaptation of Ponytail's useful implementation mechanics: understand the real flow, search no-change/reuse/stdlib/native/installed options before new code, fix the shared root cause, preserve safety constraints, and leave the smallest meaningful proof. It intentionally drops Ponytail's persona, intensity modes, output-style rules, and session-wide persistence.

If a required engineering skill is unavailable, report that capability gap. Do not silently recreate the missing skill inside `agent-loop-discipline`.

## Role routing

Use narrow roles only when their verified scope fits:

1. `agent-loop-investigate` / investigator: locate definitions, callers, and tests; never edit.
2. `agent-loop-solution-triager`: determine whether existing code/tests already satisfy the ask before writing new code.
3. `agent-loop-surgical-edit` / surgical builder: already-understood one/two-file edit; load `coding-simplicity` for implementation choices when installed.
4. `agent-loop-blindspot-reviewer`: pressure-test plans and diffs for hidden failure modes, partial failures, and unhandled branches.
5. `agent-loop-code-review` / reviewer: complete raw diff through one dominant installed `code-review-*` lens.
6. `agent-loop-simplify-review`: current-diff simplicity review.
7. `agent-loop-simplify-audit`: bounded repository-wide simplicity audit.
8. Ambiguous, architectural, new-feature, or broader work stays in the main governed workflow.

Narrow roles end with the fixed status or verdict that their skill or the stage prompt defines instead of hiding escalation in prose.

## Evidence and human gates

Never fabricate versions, paths, line numbers, command results, approvals, validation/review results, product intent, or runtime behavior. Read the owning source/state or run a safe probe when possible; otherwise name the exact unknown.

Human authority is requested only when the current lifecycle returns `decision_required`. Present the exact decision subject from that result rather than maintaining a parallel historical gate list. Reads, edits, tests, diagnostics, ordinary review acknowledgement, Learning disposition, and reports remain agent work unless the lifecycle explicitly says otherwise.

Hooks are behavioral guardrails, never correctness or security boundaries. Product code, CI, trust-boundary checks, and workflow gates must remain correct when hooks do not execute.

## Host capability projection

`HostCapabilityMatrix` reports adapter evidence, not vendor marketing surface:

- `supported`: agent-loop owns a repository-side adapter/projector for the capability and contract tests can exercise that repository-side boundary;
- `degraded`: a native adapter exists, but the stronger host runtime/delegation behavior has not been observed;
- `unsupported`: agent-loop has no adapter/projector for that capability.

Skill/subagent projection is not proof of host discovery or runtime execution. `setup host-status` reports current projection separately and never upgrades file presence into runtime consumption. See `FIRST_PARTY_CAPABILITY_MATRIX.md` for the current matrix.

## Current commands

```bash
vendor/bin/agent-loop setup doctor
vendor/bin/agent-loop setup status
vendor/bin/agent-loop setup host-status --format=json
vendor/bin/agent-loop setup tools
vendor/bin/agent-loop setup validate --kind=all
vendor/bin/agent-loop setup install-assets --agent=all --dry-run
vendor/bin/agent-loop setup host-status --agent=cursor --format=json
vendor/bin/agent-loop setup sync-policy --agent=codex --dry-run
vendor/bin/agent-loop setup sync-policy --agent=claude --dry-run
vendor/bin/agent-loop setup sync-policy --agent=opencode --dry-run
vendor/bin/agent-loop setup sync-policy --agent=cursor --dry-run
vendor/bin/agent-loop setup sync-hooks --agent=codex --dry-run
vendor/bin/agent-loop setup sync-hooks --agent=claude --dry-run
```

`doctor`, `status`, and `host-status` are read-only. Mutation lives behind explicit `install-assets` / `sync-*` commands.

### System tools

`rg` (ripgrep) and `jq` help every coding host; `setup tools` shows whether they are there. Check them by hand with `rg --version` and `jq --version`, in the environment the host runs in (WSL2, Linux or Windows). Install a missing one through your reviewed operating-system package source: agent-loop never fetches or runs an installer.

After an install, restart the coding host in that environment so it reads the new instructions, skills and roles. Codex loads project rules for a trusted project only: read `.codex/rules/agent-loop.rules` before you grant trust.

## Consumer Git footprint

The CLI install-assets command maintains precise generated ignore rules for
package-owned skills and subagents in project-local target directories. It
does not ignore entire host or skill directories, adopted or mixed ownership
manifests, or change the Git index. Dry-run previews the update without
writing. See [consumer repository footprint](../workflow/consumer-repo-footprint.md)
for classification, regeneration, existing policy and typed setup limitations.

## Desired set

For one resolved `.agent-loop/init.json`, the managed skill and subagent source resolvers compute one **desired set**: the configured project roots, configured `extra_skills_roots`, and the enabled first-party package exports (`package_skills` / `package_subagents`). Maintainer-only package skills belong to it only in their owner repository. `install-assets`, `status`, `doctor`, and `host-status` all read that set. `install-assets` writes the whole set plus invocation-scoped `--extra-*-root` sources and removes managed entries outside it.

A missing package copy is reported by `status` and `doctor` as locally modified, and `host-status` returns `install-assets` as the next action, which restores it. Switching a package flag off makes its installed copies stale, and the next `install-assets` removes them.

An installed copy can be outdated although nobody touched it: after an agent-loop upgrade that changes only how a source is rendered for a host, the file and its source are still what the last install recorded. `status` and `host-status` compare the installed copy with what this agent-loop would project now, as the install plan does. In a target root inside the project, `status` lists such an entry as `stale` under `Managed asset drift`, and `host-status` reports its kind (`skills` or `subagents`) as `missing`, names the entry as `<kind>/<entry>` in `outdated` (an `Outdated:` line in the text format) and returns `install-assets` as the next action. `doctor` counts the entry as `stale`. `install-assets --dry-run` lists the entry as an update, and the install replaces it. `outdated` also names an entry whose source changed since the last install while the installed copy was not touched; `status` lists that entry as `stale` too. A locally modified copy and an adopted one keep their own state and are not listed under `outdated`. Nothing is installed automatically.

### Target roots outside the project

Loop manages skills only inside the current project. The CLI and typed setup API resolve the target against the canonical project root before writing. A missing directory under a local parent is fine. External, unresolved and escaping targets are blocked even when empty. A linked manifest is refused. Dry runs report the same restriction. Force, adoption and uninstall cannot bypass it. Existing external copies stay in place.

Host overrides still work for project-local directories. For example, from the project root use `CODEX_SKILLS_DIR="$PWD/.codex/skills" vendor/bin/agent-loop setup install-assets --agent=codex`. Keep that override for subsequent commands if `CODEX_HOME` points elsewhere. For Claude use `CLAUDE_SKILLS_DIR="$PWD/.claude/skills"`. Configure the host to load the local copy. No files are automatically migrated.

Subagents and Codex hooks retain their separate policy for roots outside the project. Their manifests record the source of each asset but cannot tell which projects use it. In these roots the commands:

- install a vacant file using exclusive creation;
- leave a target alone (`[KEEP]`) when it already equals what this project would project;
- never replace a target that differs, also when it comes from the same package in another version, and never remove one: such a target is `[BLOCKED]`, and a recorded entry this project does not want is `[KEEP]` and stays recorded verbatim;
- do not overwrite with `--force`; `--adopt-existing` only records an unmanaged target and grants no later replace or remove;
- stop without touching anything at a manifest of an earlier version. `setup migrate` rewrites version 2 there, but leaves version 1 to you, because removing it would drop the entries of other projects.

`--dry-run` reports the same decisions. `uninstall-assets` plans every entry in such a root as blocked. `host-status` treats recorded extras as no drift; a blocked desired entry is not ready, and `host-status`, `enter` and `quick` (`*.host_setup_decision_required`) name a human decision about that root instead of advising `install-assets` again. The typed install plan (`RepositorySetupService::planInstall()`, used by embedding hosts) makes the same decisions: another project's recorded entry neither blocks nor changes the install, and an entry already equal to this project's projection is a no-op even when its recorded digest differs. A write keeps the capabilities the manifest already requires (`required_capabilities`) and adds this project's, instead of replacing them, so another project's requirements stay recorded. Roots inside the project behave as described above.

This costs even a single project that keeps its assets in a shared root such as `CODEX_HOME`: after an agent-loop upgrade changes a package subagent, the copy there differs from the new version and is `[BLOCKED]`, not updated, because agent-loop cannot tell whether another project still uses the old one. `host-status` names this as a human decision. Update the copy by hand, or point the host at a root inside the project (for example `CODEX_HOME` set to the absolute path of the project's `.codex` directory), which is replaced and pruned as usual.

Shared ownership across projects is tracked in #1440.

Every manifest write first checks that the manifest's bytes still equal what the command loaded and otherwise fails without rewriting it. This is a best-effort guard, not a lock: a writer that lands between the check and the write is still lost, and files a command already installed before the check failed stay on disk without a record. Concurrent installs into one root are a known limitation.

## Container runtime for Git hooks

A project whose tooling runs inside a container declares that runtime once in `.agent-loop/init.json`:

```json
{
  "runtime": {
    "container": {
      "service": "php",
      "image": "my-app-php",
      "workdir": "/var/www/html",
      "user": "www-data"
    }
  }
}
```

`setup sync-githooks` (also invoked by `install-assets`) resolves each value with one precedence rule: an explicit `--container-*` flag, then `runtime.container`, then the value already in the generated `.githooks/lib/agent-loop-hooks.env`, then empty. The generated hooks then run their checks in that container when it is reachable: inside it, through `docker compose exec` for the service, or through `docker exec` for a running container of the image. If Docker is unavailable or no configured container is running, they fall back to host execution, so a declared runtime is a target, not a guarantee. An empty environment always means host execution. The workdir is passed to `cd` as an argument, never interpolated into shell source. Values containing control characters are rejected. Before this, a re-sync without flags silently rewrote the environment and moved a container-bound project's pre-commit checks onto the host. Invalid entries (unknown keys, empty values, a relative `workdir`) produce `init config` warnings and are ignored.

The package make fragment (`resources/make/agent-loop.mk`) reuses the same runtime. When the including Makefile defines no `AGENT_LOOP_RUN`, its `agent_workflow_*` targets (the targets that call `AGENT_LOOP_RUN`) run through the generated `$(AGENT_LOOP_GITHOOKS_DIR)/lib/agent-loop-hooks.sh`: in the declared container when it is reachable, otherwise on the host. Without a generated hook library they run directly on the host as before. A host-defined `AGENT_LOOP_RUN` always takes precedence. The `agent_init_*`/`validate_*`/`install_*` asset targets call `AGENT_LOOP_INIT` directly and are not routed this way. "In the declared container" is decided by the hook library: inside a container (`/.dockerenv`) it runs in place only when the checkout being worked on is located at the declared workdir, i.e. the Git top-level of the current directory resolves to the same real path. A different container that merely has the same path uses the normal compose/docker/host resolution instead. The command reaches the runtime as one quoted argument; nothing parses `next_action` or maps lifecycle actions to targets.

## Map boundary

Generated map files are navigation state, not source evidence:

```bash
vendor/bin/agent-loop map query <symbol>
vendor/bin/agent-loop map related <symbol>
vendor/bin/agent-loop map file <path>
vendor/bin/agent-loop map scope <symbol>
vendor/bin/agent-loop map context <symbol>
vendor/bin/agent-loop map changed --base=<ref>
```

Choose navigation by the information needed, routing by question shape rather than habit; the `agent-loop-investigate` skill owns this choice. For a known file, name or literal, including config, template, exception-message and filename questions, `rg`, `rg --files` and focused reads are enough, without building Map merely for policy compliance. Use the Map when it adds what text search cannot establish, such as unknown implementation ownership, which of several same-named methods a call reaches, inheritance, cross-file impact, provenance/value flow or production/test relationships, and prefer a governed Map plan for a supported rename, removal or move.

If Map is unavailable or stale and repairing it would cost more than the question warrants, record that limitation and fall back to CLI navigation. Do not mechanically repeat equivalent discovery with both Map and text search, and never infer a semantic relationship from a literal match alone. `grep`, `git grep`, and `find` remain available; `sed -i` remains blocked by the Codex guardrail. Query Map when it adds structural value, then inspect only the selected real source still needed. Never dump `.agent-loop/map/php-symbols.json` or `.agent-loop/map/search.sqlite` into a prompt.

## Dogfood contract

`composer dogfood:discipline` verifies the minimal bootstrap boundary, hook behavior, safe resume projection, unchanged raw commands, bounded map denial, and absence of conditional specialist guidance from SessionStart/SubagentStart context.

PR CI additionally runs `tools/self-shape-dogfood.php` against the real PR diff. The installed release-set job installs the candidate into a clean Composer consumer and projects the published `voku/agent-skills` release pinned in [composer.lock](../../composer.lock), including `engineering-codelight` and `simulated-user-testing`; that path proves specialist projection independently from the always-on discipline. Together these paths prove that workflow bootstrap and loadable engineering skills remain separate without requiring the bootstrap to route every specialist.

A green installer proves projection mechanics only. Runtime/delegation claims require their own evidence.

## Provenance

- `FIRST_PARTY_CAPABILITY_MATRIX.md`: semantic owners and host projection boundaries.
- `UPSTREAM_CAPABILITY_MATRIX.md`: row-by-row adaptation decisions for upstream ideas.
- `THIRD_PARTY_NOTICES.md`: source pins and licensing.

A source recheck is not adaptation evidence, and an upstream benchmark is not proof of first-party equivalence.

## Validation

```bash
vendor/bin/agent-loop setup validate --kind=all
vendor/bin/agent-loop setup install-assets --agent=all --dry-run
vendor/bin/agent-loop setup host-status --format=json
vendor/bin/agent-loop setup doctor
vendor/bin/phpunit --filter 'AgentDisciplineHook|InitInstallAssets|InitHostStatus|OpenCodeHostProjection|Init'
vendor/bin/phpstan analyse --configuration=phpstan.neon.dist --memory-limit=512M
composer dogfood:discipline
composer ci
```

Never report a command as passed unless its exit status was observed.

## Coding-host integration at a glance

This summary moved here from the top-level [README](../../README.md).

Package-owned skills and roles can be projected from the installed Composer
package into supported coding hosts, without downloading remote agent code:

```bash
vendor/bin/agent-loop setup install-assets --agent=all --dry-run
vendor/bin/agent-loop setup install-assets --agent=all
vendor/bin/agent-loop setup host-status --format=json
```

`install-assets --dry-run` shows the exact managed asset changes the current
project would receive without writing them. Portable assets are available for
Codex, Claude Code, OpenCode, Copilot, Gemini CLI, Antigravity, and Cursor.

Cursor projects the shared `AGENTS.md` router plus native `.cursor/skills` and
`.cursor/agents` assets. Its repository shell authority policy uses a native
`.cursor/hooks.json` `beforeShellExecution` guard with `failClosed: true`;
unrelated project hooks are preserved. Cursor CLI policy and MCP authority
coverage are separate and unclaimed. Cursor runtime auto-detection and live
hook/read-only enforcement remain unverified, so use explicit `--agent=cursor`
selection.
