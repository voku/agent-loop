# Upgrading agent-loop

Until 1.0, breaking changes are deliberate and there are no compatibility
fallbacks: a wrong path or a stale artifact fails loudly instead of being
guessed at.

From 1.0 on, an update within 1.x does not break the documented commands, their
documented JSON output, their exit codes or the documented settings. Such a
change waits for 2.0. The commands `board`, `learn`, `recall`, `session`, `map`,
`review` and `edit` are not covered: they may change in any 1.x release, with a
release note. Only the newest 1.x release gets fixes.
[Compatibility](docs/compatibility.md) has the details, also for saved state and
for the internal PHP classes.

To see where your project actually keeps its state, ask:

```bash
vendor/bin/agent-loop setup paths            # human
vendor/bin/agent-loop setup paths --format=json   # agents and scripts
```

Do not hardcode `.agent-loop/` anywhere. It is the default, not the contract.

## Every update

From a clean working tree, and in the folder of an isolated install with `--working-dir=tools/agent-loop` on the first line:

```bash
composer update voku/agent-loop -W                       # -W: the other agent-* packages move along
vendor/bin/agent-loop setup migrate                      # saved files, such as the board; says when there is nothing to do
vendor/bin/agent-loop setup install-assets --agent=all   # the skills and instructions of this version
```

Commit the result together with `composer.lock`. An update by Renovate or Dependabot changes only the lock file, and a
board of an earlier format cannot be read until somebody migrates it. `vendor/bin/agent-loop setup migrate --check` in CI
fails on that pull request and names the command.

---

## `agent-loop edit` needs `voku/agent-edit`

agent-loop no longer installs `voku/agent-edit`. If you or your scripts use `agent-loop edit`, `edit refactor` or
`edit refactor verify`, add it to the project:

```bash
composer require --dev voku/agent-edit
```

Without it, these commands stop with exit code 1 before they write anything. All other commands work without it, also
`edit verify`. The standalone distribution still has the package.

Install it before you finish a task whose `edit refactor` is applied but not verified yet. agent-loop loads the package
from its own `vendor`: where that is not the one of the project, add it there. The Docker image has no
`agent-loop edit` any more.

---

## Files of earlier versions are migrated, no longer read

Finish or close open tasks first, then update and start from a clean working tree:

```bash
vendor/bin/agent-loop setup migrate --check   # prints what would change, changes nothing
vendor/bin/agent-loop setup migrate
git diff
```

Review the result and commit it on its own. A second run finds nothing. You need not remember this: `enter`, `finish`
and `quick` stop and name the command as long as a file has an old format.

What it changes:

| Files | Change |
| --- | --- |
| Board (`agent-kanban`) | Cards move from `todo/jira/` to the card directory of the board. Old card notation and removed settings in `kanban.config.json` are rewritten. |
| Outcome history (`agent-learning`) | Records in the format of early versions move from `outcomes.jsonl` to `outcome-summaries.jsonl`, which nothing reads. The output names guidance that such a record called harmful; Recall no longer warns about it, so review it now. |
| Installed assets | A manifest of version 2 becomes version 3. A manifest of version 1 is removed and the installed files stay. Then run the `setup install-assets` command that the output names. |

The command changes nothing at all if one file needs your decision, for example two different cards with the same id,
or a manifest in a directory that other projects use too. It names each such file and what to do.

These are not migrated, because they can be built again: compiled Recall output (`enter` compiles it) and the map
(`map refresh`). No task reads the shared `recall/current/` directory any more. Delete it: `agent-loop verify` without a
task id still checks every directory there and fails on a damaged one.

If a script of yours calls `agent-loop recall log-outcome` with a draft that it wrote itself: the draft needs the
`compilation_id` of the briefing.

---

## Stricter checks for tests and for `.agent-loop/init.json`

Finish open `quick` tasks before you update. If `.agent-loop/init.json` or `.agent-loop/githooks.json` had an
uncommitted change when such a task started, the new version refuses to finish it and names that file.

These passed before and are refused now:

| Before | Now |
| --- | --- |
| a PHPUnit or Pest command that exits 0 without running a test, for example because all tests are skipped | the validation fails. Check `contract.validation.checks` and `contract.validation.pre_review` in `.agent-loop/init.json`: such a command in `pre_review` blocks the review of every new task |
| `quick --file=.agent-loop/init.json` | plan it with `workflow plan`; a named human approves it |
| `workflow approve --delegated` when that file differs between the Contract base commit and HEAD | a named human approves |
| a `quick` or delegated task that finishes after that file changed, also through a merge | undo the change, or let a named human approve a new revision |
| a `quick` task that finishes with a staged or committed change outside its scope that the working tree no longer shows | unstage the file or take the change back in a commit, or leave the fast path with `workflow plan <task-id> --supersede` |
| a task on a directory with a learning note inside it whose evidence file is missing | `enter` stops at the note. [agent-recall-compiler](https://github.com/voku/agent-recall-compiler/blob/main/UPGRADING.md) says how to repair it |

An older agent-loop does not make the checks of the first five rows, so do not mix versions on one project.
The last row comes from agent-learning 0.27.3, also with an older agent-loop.

[The project config needs a human](docs/workflow/humans.md#the-project-config-needs-a-human) and
[Validation evidence](docs/workflow/lifecycle.md#validation-evidence) have the rules.

## Short context from `quick`

`agent-loop quick` prints a shorter `Context:` block, and `context.lines` in its JSON answer holds the same
lines. A script that reads the former lines, for example the list of symbols, adds `--details`:

```bash
vendor/bin/agent-loop quick "<goal>" --file=<path> --details --format=json
```

| Before | Without `--details` |
| --- | --- |
| symbols of the files, contract, acceptance criteria, validation, policy defaults in `context.lines` | only with `--details`, after the new lines |
| `context.omitted` counts all left out lines | counts `project rule` and `learning note` |
| `--max-lines` and `--max-bytes` default to 120 and 12,000 | 40 and 4,000 |

`enter`, `finish` and `workflow context` do not change.

---

## One name per command (#1868)

An old name fails and says what to run instead. Search your scripts, Makefiles,
CI files and agent instructions for these:

| Before | Now |
| --- | --- |
| `agent-loop init …` | `agent-loop setup …`, with the same subcommands and options |
| `agent-loop board:verify` | `agent-loop board verify` |
| `agent-loop prompt …` | `agent-loop recall prompt …` |
| `setup sync-skills`, `setup sync-subagents`, `setup sync-instructions` | `setup install-assets --agent=<agent>` |
| `setup sync-skills --skills-root=<dir>` | `setup install-assets --agent=<agent> --no-package-skills --extra-skills-root=<dir>` |
| `setup sync-subagents --subagents-root=<dir>` | `setup install-assets --agent=<agent> --no-package-subagents --extra-subagents-root=<dir>` |
| `setup install-plan` | `setup install-assets --agent=<agent> --dry-run`; the system tools are in [agent assets](docs/reference/agent-assets.md#system-tools) |
| `workflow transparency <task-id>` | the task page of agent-ui |
| `workflow retention report` | nothing |

`install-assets` always installs skills, roles and instructions together. A
project that wants only its own sets `package_skills` or `package_subagents` to
`false` in `.agent-loop/init.json`. The file keeps its name.

After the update, run `setup install-assets --agent=<agent>` once. The
instructions and skills that are installed now still name the old commands.

If you use the Make include:

| Before | Now |
| --- | --- |
| `install_<client>_skills`, `install_<client>_agents` | `install_client_assets AGENT=<client>` |
| `install_agent_skills`, `install_agent_subagents` | `install_client_assets` |
| `agent_init_install_plan` | `install_client_assets AGENT_LOOP_SYNC_FLAGS=--dry-run` |
| `agent_workflow_transparency` | nothing |

`install_agent_assets` still installs everything, hooks included.

---

## Old saved state is refused (#1868)

- A task whose pipeline was last used before 0.20.108 and is not finished cannot
  continue. Finish such tasks before you update, or plan them again with
  `agent-loop workflow plan <task-id> --supersede`. Finished tasks are not
  affected.
- Claude hooks installed before 0.20.65 and never updated since cannot be updated
  or removed by agent-loop. `setup sync-hooks --agent=claude` names the commands
  and files to remove once. Then run it again.
- A script that compares the manifest's `mode` with `legacy_inferred` compares
  with `unplanned`. The `run_id` of such a task ends in `:unplanned` instead of
  `:legacy`.

---

## Fewer steps from `enter` to `finish` (#1868)

Follow `next_action` and nothing changes for you. A script that expects fixed
steps needs two changes:

- `enter`, `finish` and `workflow status` name `agent-loop pipeline stage
  <task-id>` while a stage is open, not `pipeline status`.
- When only the review acknowledgement and the Learning conclusion are open, the
  `finish` template asks for both: `--reviewed-report-sha256 <sha> --learning
  <…> --by <actor>`. The two separate calls still work.

---

## Short JSON from `enter`, `finish`, `quick`, `workflow plan` and `workflow status` (#1868)

`--format=json` no longer carries the whole `manifest` or the decision card. A
script that reads them adds `--details`:

```bash
vendor/bin/agent-loop workflow status <task-id> --details --format=json
```

| Before | Without `--details` |
| --- | --- |
| `manifest.state`, `manifest.run_id` | `state`, `run_id` |
| `manifest.references.<owner>.state` | `states.<owner>` |
| `manifest.references.<owner>.reason` | `reasons.<owner>`; for `verification`: `verification.reason` |
| `manifest.references.verification.gate`, `.host_work`, `.learning_disposition` | `verification.gate`, `.host_work`, `.learning_disposition` |
| `manifest.disagreements` | `disagreements`, only when there are any |
| `manifest.next_action` and its `kind` | `next_action`, `next_action_kind`; for `workflow status`: `policy.next_action` |
| `context.lines` | `context.lines`, but not while a human decision is pending |
| `human_decision.card`, `human_decision.brief.blocks` | only with `--details`; `brief.lines`, `.markdown` and `.choices` stay |
| paths, revisions, digests, other `context` fields | only with `--details` |

`workflow manifest <task-id> --format=json` still prints the whole manifest.

---

## A task without its execution plan does not close (#1868)

`enter` writes `.agent-loop/runs/<task-id>/execution-plan.json` for every task.
If that file is missing, `finish` and `workflow close` refuse the task and name
`agent-loop enter <task-id>`, which writes the plan again. Before, the task
closed without its required reviews. A finished task is not affected.

`enter` writes no plan that does not fit the stage results already recorded, and
none for a task that continued from an earlier revision. Then restore the file
from a copy, or plan the task again with `workflow plan <task-id> --supersede`,
which starts a new Run.

The state is called `missing_plan` instead of `legacy_run`, in the manifest's
`execution_plan.state` and in `pipeline_state` of `pipeline status` and
`workflow context`. The gate in `verification.gate` is `execution_plan`.

---

## Delegated Contract approval is opt-in (`contract.approval`)

Nothing changes unless a project commits `"contract": {"approval": "delegated"}`
in `.agent-loop/init.json`. The default is `human`, and the setup wizard
recommends `human`.

Under `delegated`, `enter` and `workflow plan` return a task's first approval as
a `command_template`, not as `decision_required`:
`agent-loop workflow approve <task> --revision <n> --delegated --by <actor>`.
`enter` then exits 1 (agent work), not 2. A host that waits for a human on every
first approval sees no human step; it should follow `next_action_kind` as
before.

The record adds `approval_policy: "delegated"`; `schema_version` stays `1.0`.
A record without the key was recorded without the delegated policy: a named,
self-asserted approval, as before. An older agent-loop
reads such a record but drops the key when it archives the revision, so do not
mix versions on one project while delegated approvals exist.

`run.json` `carried_revisions[].approval`, the manifest `run_continuation`
approval and the `governed_run_supersession` record gain the same key. Readers
that compare these approval tuples must include it.

One message changed: a Run continuation refusal now says "the Run works under
the approval of revision N" instead of "the human approval of revision N".

---

## A pending human decision exits 2 from `enter` and `finish` (#1482)

`enter` and `finish` now share one exit code, in JSON and text:

| Situation | Exit |
| --- | --- |
| Run complete (`enter`: also mutation-ready or ready to close), or task retired | 0 |
| Agent work remaining, or the command itself failed | 1 |
| Next action `decision_required`, with or without a Run | 2 |
| Any other blocked state | 2 |

This is an intentional compatibility change. A human decision on a task whose
policy state is still `incomplete` used to exit 1 and now exits 2. The most
common case is the initial Contract approval: `enter` right after
`workflow plan` exited 1 and now exits 2. The same holds for a rejected revision
without a Run, an approval repair and a pending execution Attention on an open
Run. A closeout or preparation failure while such a decision is pending also
exits 2; a usage or argument error (an unknown option, a context budget below
the minimum) still exits 1.
`finish` on a retired task exits 0 instead of 1; the task stays `retired`, with
`complete: false` and next action `none`.

A script that treats exit 2 as a failure, or accepts only 0 and 1 from
`enter`/`finish`, must accept 2. Better, route on `next_action_kind`, which did
not change. `quick` keeps its exit codes.

---

## Deterministic `verify` validates the candidate (#799)

The `verify` stage of every execution profile now runs the approved Contract's
validation commands against the governed candidate. An execution consumer that
holds the candidate outside the project checkout must pass that workspace:

```php
$gateway->runDeterministicStage($taskId, 'verify', $runWorktreePath);
```

Without it, `verify` checks the project checkout, and refuses with
`CANDIDATE_MISMATCH` when the checkout does not hold the candidate. That is the
case for `voku/agent-loop-runner` releases that predate this change: upgrade
Runner together with Loop. Contract validation commands must also be runnable in
that workspace; a command that only works in the user's checkout now fails
`verify` instead of being skipped.

---

## Package assets moved to `resources/`

`docs/` is human explanation. `resources/` is what the package ships. Every
package-owned asset moved accordingly, with no forwarding copies:

| Before | After |
| --- | --- |
| `docs/agents/skills/` | `resources/skills/` |
| `docs/agents/subagents/` | `resources/subagents/` |
| `docs/agents/codex-hooks/` | `resources/hooks/codex/` |
| `docs/agents/claude-hooks/` | `resources/hooks/claude/` |
| `docs/agents/tools/` | `resources/tools/` |
| `docs/agents/project-instructions.md` | `resources/instructions/project-instructions.md` |
| `githooks/` | `resources/githooks/` |
| `make/agent-loop.mk` | `resources/make/agent-loop.mk` |
| `resources/operating-prompts.json` | `resources/prompts/operating-prompts.json` |

**Action:** update anything in your repository that names a path below
`vendor/voku/agent-loop/`. The common one is the Make include:

```make
-include vendor/voku/agent-loop/resources/make/agent-loop.mk
```

`docs/agents/recall-documents.json` moved to `docs/recall-documents.json`, beside
the documents it indexes: its `source` entries are relative to the manifest
itself, so a project that names a manifest in `recall.document_manifests` should
update that path rather than the entries.

Ordinary `setup` usage needs no change: the commands resolve their own sources.

The default source roots also moved. If `.agent-loop/init.json` does not set
`paths.skills_root`, `paths.subagents_root`, `paths.codex_hooks_root`,
`paths.claude_hooks_root` or `paths.tools_root`, they now resolve to
`resources/skills`, `resources/subagents`, `resources/hooks/codex`,
`resources/hooks/claude` and `resources/tools` inside *your* repository instead
of `docs/agents/...`.

**Action:** if your repository keeps its own skills, subagents, hooks or tool
templates at the previous default location, either move them to the matching
`resources/...` directory or name the old location explicitly:

```json
{
  "version": 1,
  "paths": {
    "skills_root": "docs/agents/skills"
  }
}
```

Then re-run the installation and read the report:

```bash
vendor/bin/agent-loop setup install-assets --agent=<your-agent> --dry-run
vendor/bin/agent-loop setup status
```

Human documentation moved to category paths at the same time:
`docs/agents/LIFECYCLE.md` is now `docs/workflow/lifecycle.md`,
`docs/agents/INFO_Agents.md` is `docs/reference/agent-assets.md`,
`docs/agents/PROMPT_PRIMITIVES.md` is `docs/reference/prompt-primitives.md`,
`docs/agents/THIRD_PARTY_NOTICES.md` is `docs/reference/third-party-notices.md`,
the capability matrices are under `docs/architecture/`, policies under
`docs/policies/`, and dogfood reports under `docs/dogfood/`.

---

## Activation is resolved against your repository

`setup status` now reports activation, not just sources: the resolved CLI path,
whether skills are projected into a host at all, and whether `core.hooksPath`
and `commit.template` are active. Its `Next:` lines are the exact commands for
your repository. `setup install-assets` additionally activates the local Git
integration when the repository tracks `.agent-loop/githooks.json`; pass
`--skip-git-config` to keep the previous behaviour of installing hook files
without touching Git configuration. With `--skip-git-config`, hook files that
`core.hooksPath` already activates are left untouched; update them with the
`setup sync-githooks` command that `setup status` prints. `sync-githooks` no
longer disables hooks Git already runs from elsewhere (a `core.hooksPath` such
as `.husky`, or CaptainHook/GrumPHP hooks in `.git/hooks`); it refuses and
names the two ways forward.

**Action:** rerun the asset installation once, then read the activation report:

```bash
vendor/bin/agent-loop setup install-assets --agent=<your-agent>
vendor/bin/agent-loop setup status
```

Repositories that adopted the package's hook sources under a directory of their
own get the execute bit repaired on the next `setup sync-githooks` run.

---

## Project instructions now route agents into installed capabilities

`install-assets` now projects a small package-managed router into root
`AGENTS.md`. Claude Code 2.1.277+ can load `AGENTS.md` through its built-in
`agents-md` plugin when the project has no Claude instruction file, but the
default remains a fallback rather than unconditional project discovery.
agent-loop therefore keeps `CLAUDE.md` with `@AGENTS.md` as the deterministic
repository-level import shim. Gemini-compatible hosts continue to use their
import shim instead of copying the router. Project-owned instructions outside the agent-loop marker
block are preserved when package guidance changes.

**Action:** existing repositories must rerun the asset installation once after
upgrading, before starting the next coding-agent session:

```bash
vendor/bin/agent-loop setup install-assets --agent=<your-agent>
```

Do not hand-edit text between the `agent-loop:project-instructions` markers.
Put repository-specific rules outside them. A session that started before the
router was installed cannot retroactively consume the new project instructions;
start a fresh agent session after the migration.

## Workflow state is configurable

`ProjectLayout` owns every state path. Override any of them in
`.agent-loop/init.json`:

```json
{
  "version": 1,
  "paths": {
    "state_root": "var/agent-state",
    "learning_root": "infra/doc/agent-learning"
  }
}
```

| Key | Default | Moves |
| --- | --- | --- |
| `state_root` | `.agent-loop` | the whole state tree at once; the configuration files `init.json`, `init.local.json`, `githooks.json` and `workflow-hooks.json` stay in `.agent-loop/` |
| `sessions_root` | `<state_root>/sessions` | pruneable working memory |
| `learning_root` | `<state_root>/learning` | durable Learning close-out |
| `recall_root` | `<state_root>/recall` | compiled briefings |

Relative values resolve against the project root. Absolute roots outside the
checkout require an operator-owned `AGENT_LOOP_TRUSTED_EXTERNAL_STATE_PATHS`
JSON list containing each canonical path, so a Learning repository can still
live outside the repo after review. For example:

```bash
export AGENT_LOOP_TRUSTED_EXTERNAL_STATE_PATHS='["/srv/agent-state","/srv/project-learning"]'
```

Everything else
(`runs/`, `contracts/`, `edit/`, `risks/`, `tasks/`, `map/`) follows
`state_root`.

**Action:** if you previously relied on `recall_root` only, nothing changes. If
your project keeps state somewhere non-default, set `state_root` once instead
of passing path flags on every command.

## A governed Run records its Learning root

`.agent-loop/runs/<task>/run.json` requires a `learning_root` field, written by
`workflow approve` from `paths.learning_root` (or the project-layout default).
`close`, `learn`, `report` and the Run projection all read that binding. Workflow
commands no longer accept a second per-command Learning-root authority.

The value is a **project-relative path, or `null`** — never absolute. A
checkout sits at a different absolute path on every machine, so an absolute
path would make a completed Run unexplainable after a clone. `null` means the
Learning repository lives outside the project and its location is owned by
`paths.learning_root` in `.agent-loop/init.json`, re-resolved on every read.
Consequently an out-of-project Learning root must be configured.

**Action:** Run artifacts written before this change are rejected by name. Re-run
`agent-loop workflow approve <task-id> --revision <current-revision> --by <actor>` to re-prepare the Run
against the same approved Contract revision. The durable
Contract, verification receipt and Learning decision are untouched.

PHP callers must also pass the revision they reviewed as the third argument to
`TaskContractStore::approve()` and as `expectedRevision` to
`WorkflowHumanDecisionService::approveContract()`.

Configure `paths.learning_root` before approval when the project does not use
the default. `workflow plan` owns no Learning state or Learning-root option.

## Repository-local state lives under one root

```text
.agent-loop/
  init.json  todo/  tasks/  sessions/  recall/  learning/  map/  runs/  edit/
```

Source code, tests and Composer files do not move.

**Action:** move old state explicitly, then verify before deleting anything.

```text
todo/                      -> .agent-loop/todo/
tasks/                     -> .agent-loop/tasks/
session_plan/              -> .agent-loop/sessions/
infra/doc/agent-learning/  -> .agent-loop/learning/
recall/                    -> .agent-loop/recall/
.agent-map/                -> .agent-loop/map/
```

```bash
vendor/bin/agent-loop verify
```

`.agent-loop/map/` is derived state — rebuilding it is usually better than
moving `.agent-map/`. There is no copy, symlink, dual-write or historical-path
discovery between old and new roots.

Owning packages follow the same convention: `agent-kanban` → `todo/`,
`agent-session` → `sessions/`, `agent-learning` → `learning/`,
`agent-recall-compiler` → `learning/` and `recall/<task-id>/`, `agent-map` →
`map/`.

## Keeping state out of releases

```gitattributes
/.agent-loop export-ignore
```

If `agent-loop` is installed as a separate nested Composer project so it stays
out of your library's own dependencies, exclude that directory too:

```gitattributes
/tools/agent-loop export-ignore
```

See `docs/quick-start.md` for the first-task walkthrough.
