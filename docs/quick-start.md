# Your first governed task

This guide distinguishes an existing Composer consumer from the `agent-loop`
development checkout. Use the Docker wrapper for the documented containerized
checkout when PHP and Composer are not installed on the host. The host follows
the lifecycle kernel instead of carrying its own map/Session/Recall/review
choreography.

## Existing Composer project: first Contract

Start in your own Git repository with an initial commit, PHP 8.3+ and Composer.
Configure a non-empty Git user name (`git config user.name`) before using the
examples, or replace `$(git config user.name)` with your actual actor name.
Choose the host you actually use (Codex is the example here):

```bash
composer require --dev voku/agent-loop
vendor/bin/agent-loop init scaffold --demo --agent=codex
vendor/bin/agent-loop init host-status --agent=codex --format=json
```

Follow the reported setup actions before starting a fresh coding-host session.
Asset projection does not prove that a host has loaded the assets. Then enter
`DEMO-1` using your installed binary:

```bash
vendor/bin/agent-loop enter DEMO-1 --format=json
```

An unplanned task normally returns an incomplete result and a planning template.
For a project that actually contains `src/RetryPolicy.php` and declares a
`composer test` script, a concrete example is:

```bash
vendor/bin/agent-loop workflow plan DEMO-1 \
  --by "$(git config user.name)" \
  --file src/RetryPolicy.php \
  --goal "Double the deterministic retry delay." \
  --behavior-anchor "request timeout -> RetryPolicy delay -> caller-observed wait" \
  --validation "composer test"
```

Replace the sample source path, goal, behavior anchor and validation with real
project evidence.
Planning does not authorize edits. Continue with the lifecycle described below,
using `vendor/bin/agent-loop` in your own project, not `./docker/agent-loop`.
The examples below use the development checkout's Docker wrapper.

## 1. Bootstrap the repository and host

```bash
./docker/agent-loop init scaffold --demo --agent=codex
./docker/agent-loop init doctor
```

The Docker CLI image already includes PHP, Composer, the required extensions,
Bash, ripgrep, and the reviewed `agent-dotfiles` profile. Bash commands launched
through the wrapper inherit its plain-output defaults and `agent_*` helpers;
there is no host PHP setup or manual profile-sourcing step. Select the coding
host once with `--agent=<name>` when scaffolding so its project assets are
installed in the same setup command. The selected host's files are tracked as
managed project assets. The Docker shell profile has one reviewed default, so
there is no profile selection or manual activation step.

Replace `codex` with the host you actually use. For a real repository, prefer its
real project prefix instead of tutorial state:

```bash
./docker/agent-loop init scaffold --prefix=PROJECT --agent=codex
```

Project agent assets before starting the agent session that should consume them.
Installation proves projection, not that an already-running host retroactively
loaded the files.

## 2. Start through `enter`

The ordinary lifecycle front door is:

```bash
./docker/agent-loop enter DEMO-1 --format=json
```

For a new task, the result will normally be incomplete and provide a canonical
next step. Read:

```text
mutation_ready
next_action_kind
next_action
manifest.references
```

Treat `next_action_kind` as follows:

- `command` — execute `next_action` as written;
- `command_template` — fill model-owned placeholders from the actual request and
  current repository evidence, then execute it without asking a human merely
  because placeholders exist;
- `decision_required` — a genuine human-authority decision is required; show the
  exact current Contract/risk/changed-intent subject before asking for it;
- `host_work` — perform the described implementation/model work; the text is not
  a command;
- `none` — the lifecycle has no further action.

A task whose default-topology board card is already in `VERIFY` while this
checkout has no Contract or Run for it (the work was done before, for example
from an install that left no governance trace) is not offered a fresh PLAN.
`enter` exits 2 with the `board.completed_without_governance_evidence`
disagreement and `decision_required`: the missing Contract, Run and verification
receipt are reported as missing and are never reconstructed. A human either
keeps the card as completed work, or reopens it explicitly
(`vendor/bin/agent-loop board card move DEMO-1 --to=DOING`, then
`workflow plan`, which needs its own approval). Keeping it records nothing, so
`enter` keeps reporting the same decision; a host stops there and does not
treat it as an action to run.

Do not infer a different sequence from this tutorial. If the kernel says a map
repair, approval, execution contract, review acknowledgement, Learning decision,
or another action is next, follow that exact result.

## 3. Define durable task intent when requested

For an unplanned task, `enter` returns a `command_template` PLAN similar to:

```text
agent-loop workflow plan DEMO-1 --by <actor> --file <path> --goal <goal> --validation <validation>
```

Replace every placeholder with a real value from the user's request and current
repository evidence before executing it. This is model-owned task construction,
not a human approval gate. For example:

```bash
./docker/agent-loop workflow plan DEMO-1 \
  --by "$(git config user.name)" \
  --file src/Workflow/TaskContract.php \
  --goal "Describe the specific validated source change here." \
  --behavior-anchor "Contract input -> task intent -> observable validation result" \
  --validation "composer test"
```

A validation value must be an executable repository-supported command, not prose
or an unresolved placeholder. Add repeatable `--acceptance` values when concrete
outcomes must survive the task.

For non-trivial work, do one bounded read-only scope pass before persisting the
first Contract so an accidental first-file guess does not become an approval
churn machine. Prefer the smallest stable honest boundary: exact files for an
isolated change, or focused implementation/test paths when the request is
structurally multi-file. Do not default to repository-wide scope merely to avoid
future prompts.

If an active task discovers additional paths outside its approved scope but the
goal, acceptance and validation remain unchanged, batch the required additions
in one explicit scope-only supersession:

```bash
./docker/agent-loop workflow plan PROJECT-1 \
  --by "$(git config user.name)" \
  --supersede \
  --add-scope tests/Feature/ \
  --add-scope src/Feature/Support.php
```

This preserves the existing Contract's goal, checks and other intent while
creating a **new unapproved** candidate revision. An active working Session is
retired; no further edits are authorized until the exact new revision receives
named human approval and the lifecycle prepares the replacement Run. Use the
ordinary full `workflow plan ... --supersede` command when product intent,
validation or acceptance actually changes. Never classify documentation or
scripts as inherently safe or widen scope without approval.

One narrow exception is opt-in per project: focused test files. A project can
list globs in `.agent-loop/init.json`:

```json
{
  "contract": {
    "focused_test_paths": ["tests/**/*Test.php", "src/**/*UnitCest.php"]
  }
}
```

`*` matches within one path segment and a whole `**` segment matches any
number of directories; neither ever stands for an empty, `.` or `..` segment,
and every other character is literal. Patterns that name
every file (`**`, `tests/*`, `src/**`, `**/*.*`) are warned about and ignored; a file name
that is only a wildcard and an extension (`**/*.php`) is kept with a warning,
because it admits every PHP file, not only tests. When every
`--add-scope` path is a file (not an existing directory) matching one of these
globs, the new revision carries the current revision's human approval instead
of waiting for a new one. The record keeps the original `approved_by` and
`approved_at` and adds `approval_carried_from_revision` and `scope_extension`
(every focused test file added since the human approval, the matching globs and
who added them). Nothing records it as a new human approval. `workflow plan`
says so and routes to `enter`. Each such path is approved as one file: the
implementation snapshot refuses a directory created there later, so validation
and `finish` cannot pass with one. The next human approval card compares with
the last human-approved revision, so it still lists the carried test files.

The globs are read from `init.json` as committed at the Contract's base commit
(the project's own file, also when the project is a repository subdirectory),
never from the working tree, so a pattern added during the task cannot approve
itself. The list is empty by default; any other added path still needs approval.
A revision whose execution profile was set to anything but `standard` is not
carried either: that selection binds to the exact revision, so the human sees it
again through `workflow approve` instead of the replacement Run silently using
`standard`. Nor is a revision whose Run a human retired (`workflow retire`) or
that was closed: a successor needs a human approval, and a carried one must not
reopen the task. The same holds when the retirement comes after the carry: `enter`
refuses to prepare a successor Run for a carried revision once the Run it would
replace was retired or closed, before it starts a Session, so retrying `enter`
repeats that refusal. When the Run, retirement, verification receipt or
execution-profile file cannot be read, the approval is not carried: `workflow plan`
writes an ordinary candidate revision that needs `workflow approve` and prints a
warning naming the unreadable file. A carried revision also runs no `approve` workflow hook,
because no approval was recorded; `workflow approve` on it reports status
`approval_carried`, says no approval was recorded and writes nothing.
The working Session is still retired and `enter` prepares a replacement Run, as
for any approved revision.

A project can also declare its own validation guidance in the same section, so
a Contract that skips the project's checks, or depends on files it never
prepares, shows that before approval instead of failing late in a Run:

```json
{
  "contract": {
    "validation": {
      "prepare": ["composer install --no-interaction"],
      "checks": ["composer ci"]
    }
  }
}
```

`workflow plan`, `quick` and the approval card (`subject.validation_guidance`)
then compare the Contract's validation with it and with this machine:

- a declared `checks` command that is not one of the Contract's commands;
- an entry whose executable lives in a Git-ignored path (`vendor/bin/…`) with no
  declared `prepare` command before it, which would exit 127 when a Run
  validates a tracked-files export;
- an entry that does not start with a runnable command: not on this machine's
  `PATH`, not a shell builtin and not an existing file, such as a prose sentence.

These are warnings, never authority. Nothing is executed, refused or approved
because of them, and a Contract still declares
and approves its exact commands. Like the focused-test globs, the guidance is read
as committed at the Contract's base commit; without it, only the runnable check
applies. An invalid `contract.validation` entry is reported with these warnings and
never blocks `quick` or a Run. Commands match exactly after trimming and dropping leading `NAME=value` environment
assignments, so `COMPOSER_ALLOW_SUPERUSER=1 composer ci` satisfies a declared `composer ci`,
but a Contract entry `composer install --no-interaction` does not satisfy a declared `composer install`;
declare the exact command the Contract should use. The runnable and ignored-path
checks describe this machine and working tree, so they can differ between machines.

Without `--verify`, `quick` picks its validation from the files it may change:
`php -l` for each PHP file. For any other file it uses the declared
`contract.validation.checks`, as committed at HEAD. When none are declared it
uses a check of the file itself: a JSON parse for `.json`, which a deleted file
passes. A tracked file gets `git diff --check <base-commit> -- <file>` with git's
whitespace rules switched off, which fails on left-over conflict markers. An
untracked file is scanned for an opening or closing conflict-marker line. These are minimal checks; declare the project's
real checks, or pass `--verify`, for anything stronger.

After PLAN, call `enter --format=json` again. Do **not** manually insert a map
build or approval because an older quick-start used to list one. Existing PHP
scope may require discovery; when it does, the lifecycle kernel returns the
owner-produced map repair as `next_action` before it asks for approval.

## 4. Respect authority-bearing decisions

When `next_action_kind=decision_required`, the decision is human-owned. Do not
fabricate an approver, accepted-risk owner, destructive/irreversible choice, or
changed product intent.

Do not ask for an opaque “confirm?” either. Before Contract approval, show the
exact candidate revision including goal, scope, non-goals, acceptance criteria
and validation. That approval is the ordinary task-authority gate. Once the exact
Contract is approved, normal implementation, validation, review acknowledgement,
Learning disposition, Recall outcome logging, local commits and closeout inside
that Contract do not require ceremonial re-approval.

Approval seals one exact Contract revision. It does not create the governed Run,
Session, or Recall output. The next `enter` performs deterministic preparation
through the package owners and returns bounded current context.

## 5. Implement when authorized

When the result says implementation work is authorized (`mutation_ready=true` or
`next_action_kind=host_work`), make the smallest correct change in the approved
scope using normal repository tools.

`agent-map` can be used for precise source navigation when useful, but it is not
a mandatory tutorial phase. A discovery repair required by policy comes from the
canonical next step; optional navigation remains host/tool choice.

## 6. Finish through the kernel

After host-native mutation, run:

```bash
./docker/agent-loop finish DEMO-1 --format=json
```

Then obey the returned `next_action_kind` and `next_action` until the lifecycle
reports `none` / complete.

`finish` owns deterministic validation/review/Learning/close-out ordering. The
quick-start intentionally does not list those gates, because a duplicated prose
checklist can drift from executable policy.

A failing validation may return:

```text
next_action_kind = host_work
next_action = change the implementation so the declared validation passes: ...
```

That is deliberate: re-running the command that just observed the same failing
implementation would not make progress. Fix the implementation, then call
`finish` again.

After the approved task reaches review, `finish --format=json` may return a
review `command_template` plus `review_presentation`. Surface the generated HTML
workbench and exact report SHA-256/verdict/findings so the developer can see the
result, then let the acting agent record the acknowledgement and continue. A host
that explicitly requires manual acknowledgement can use the typed
`WorkflowHumanDecisionService` instead.

Learning disposition is likewise ordinary post-approval judgment and normally
arrives as a `command_template`; fill its status/reason from current evidence.
Accepted risk, changed Contract intent/scope/policy, or another explicitly human
choice may instead be `decision_required`; show that exact subject before asking.

## 7. Confirm completion

A complete structured result has no further lifecycle action. Useful diagnostic
surfaces remain available:

```bash
./docker/agent-loop workflow status DEMO-1 --format=json
./docker/agent-loop workflow report DEMO-1 --format=json
./docker/agent-loop verify --task-id=DEMO-1
```

These are diagnostics/read-only evidence, not another required happy-path
sequence.

## Optional L2 operating prompts

Select a reusable operating prompt only when it actually matches the task, and
select it in the Contract before approval. The package that owns the recipe owns
its schema and construction semantics. Example:

```bash
./docker/agent-loop workflow plan PROJECT-1 \
  --by "$(git config user.name)" \
  --file src/SomeOwningClass.php \
  --goal "Find and fix the smallest evidenced workflow integration gap." \
  --validation "composer ci" \
  --operating-prompt-manifest vendor/voku/agent-recall-compiler/resources/skills/agent-recall-consumer/operating-prompts.json \
  --operating-prompt '{"id":"missingness-audit","arguments":{}}'
```

After that, return to `enter --format=json`. If the selected policy requires a
project-specific execution contract, the lifecycle result surfaces that next
step; do not copy Recall's construction rules into this tutorial. Construction
from approved evidence is a `command_template` unless the lifecycle explicitly
names a human authority boundary.

## Lower-level tools

`board`, `map`, `session`, `recall`, `learn`, `review`, `edit`, and `verify` remain
available for navigation, diagnostics, specialist work, CI, and recovery. They
are not mandatory phases simply because the CLI exposes them.

The ordinary host contract is intentionally small:

```text
enter
  -> obey canonical next step
  -> host-native mutation when authorized
  -> finish
  -> obey canonical next step
  -> complete
```

If following a canonical command deterministically returns the same refusal and
the same next action, record that as a workflow defect rather than teaching the
host a private workaround.
