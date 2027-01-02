# Your first governed task

This guide distinguishes an existing Composer consumer from the `agent-loop`
development checkout. Use the Docker wrapper for the documented containerized
checkout when PHP and Composer are not installed on the host. The host follows
the lifecycle kernel instead of carrying its own map/Session/Recall/review
choreography.

## Existing Composer project: one governed task end to end

Start in your own Git repository with an initial commit, PHP 8.3+ and Composer.
Configure a non-empty Git user name (`git config user.name`) before using the
examples, or replace `$(git config user.name)` with your actual actor name.
Every command in this section uses the installed binary, `vendor/bin/agent-loop`.
The numbered sections after it explain each lifecycle concept with the
development checkout's Docker wrapper (`./docker/agent-loop`); do not mix the
two in one shell session.

The walkthrough below is one observed run, not a fixed sequence. It took a real
bug in a clean `voku/email-check` checkout (task `EMAIL-1`) from install to a
complete governed Run with released `voku/agent-loop` 0.20.112, PHP 8.3.6 and
Claude Code as the host. At every step the host executed the `next_action` the
previous result returned; your project, host and release can return a different
step, and the result you have wins over this page.
Most returned `next_action` strings name a bare `agent-loop`, as in the table
below. In a Composer project, run them as `vendor/bin/agent-loop …`.
The commands below are representative of that run: actor names, the workspace
path and long goal, brief and acceptance values are replaced by placeholders or
shortened. The exit codes and returned steps are the observed ones.

### Read the timeline of a PHP task

In EMAIL-1, the developer approved one behavior change: domain-list lookups
should ignore case. The agent changed the PHP code and its tests within the
approved files. The Contract named `vendor/bin/phpunit` for validation. The
pipeline ran its checks, recorded two independent reviews, then ran verify.
`finish` closed the Run after the report acknowledgement and a Learning
follow-up. That follow-up was not proof that a future task benefited.

For your own task, start with the commands your project already trusts. In a
legacy checkout this might be an existing Composer script, Codeception, or
PHPUnit plus the repository's configured PHPStan check. Inspect
[`composer.json` and CI before proposing the exact commands](reference/project-commands.md).
Do not swap tools, drop checks, or claim a per-tool pass for a command whose
only recorded result is an aggregate exit code.

Use `enter` and `finish` for the next action. To see what was approved and what
happened on your task, read its recorded history:

```bash
vendor/bin/agent-loop workflow history TASK-1
```

Replace `TASK-1` with your own task ID. This is a read-only view of Contract
decisions and retained evidence for the current Run, not a reconstruction of
the agent's chat. See [what the history records](workflow/decision-explanations.md#contract-decision-history).
The command is for your current installation; it was not part of the EMAIL-1
transcript below.

### Install and set up the host

```bash
composer require --dev "voku/agent-loop:^0.29"
vendor/bin/agent-loop setup scaffold --prefix=EMAIL --agent=claude
vendor/bin/agent-loop setup host-status --agent=claude --format=json
```

Use the host you actually use. The observed run chose its card prefix in the
`setup scaffold` line; you can leave that line out and run the scaffold command
`host-status` returns instead. In the observed run,
`host-status` exited 0 with `next_action_kind=command` and
`next_action=vendor/bin/agent-loop setup sync-policy --agent=claude`; after
running it, `host-status` reported `next_action_kind=none`. Start a fresh host
session afterwards: asset projection does not prove that a host has loaded the
assets.

#### In a folder of its own

Recommended for open source projects: agent-loop stays out of the dependencies of the project, which keeps its own PHP
version, and everybody gets the same release. The machine needs PHP 8.3+ with `pdo_sqlite`.

```bash
mkdir -p tools/agent-loop
composer require --dev --working-dir=tools/agent-loop "voku/agent-loop:^0.29"
echo '/tools/*/vendor/' >> .gitignore
tools/agent-loop/vendor/bin/agent-loop setup scaffold --prefix=EMAIL --agent=claude
```

Commit `tools/agent-loop/composer.json` and its `composer.lock`. A fresh clone then runs
`composer install --working-dir=tools/agent-loop`. Start every command in the project, not in `tools/agent-loop`.

#### Change agent-loop while you use it

This turns the installed agent-loop packages into Git checkouts of the same versions:

```bash
composer reinstall 'voku/agent-*' --prefer-source --working-dir=tools/agent-loop
```

Then edit any PHP file below `tools/agent-loop/vendor/voku/`. The next command of the project already runs the change, and
no file that the project tracks is touched. To keep a fix, commit it on a branch there and push it:

```bash
git -C tools/agent-loop/vendor/voku/agent-kanban switch -c my-fix
```

`composer install` leaves your changes alone. Composer refuses to update or reinstall a package with uncommitted changes
or with a branch that was not pushed. After a refused `reinstall` other packages can be missing: bring them back as
checkouts with `composer install --prefer-source --working-dir=tools/agent-loop`. Without `--prefer-source` they have no
Git of their own, and the next `reinstall` deletes your edits without a question.

Composer does not notice a new file that Git does not know yet, and `reinstall` deletes it: commit first. To go back to the
released files, push your changes, or drop them together with the branch, and run the same `reinstall` with `--prefer-dist`.

An edited agent-loop is for experiments. What it recorded for a task does not prove what the released version would say.

### First setup without a preferences interview

When asked to install and start work, check Git status before setup and follow
these rules unless the developer requests guided configuration. Ask only by
exception: once the host setup has converged in a repository with at least one
commit, `host-status` supplies the board prefix and the commit step.

- Keep an existing board identity. For a new board, use the requested prefix
  (for example `--prefix=SHOP`), then an established task ID convention;
  otherwise run the scaffold command `host-status` returns for a repository
  that was never scaffolded. Its prefix comes from the `composer.json` name or
  the directory name (`acme/php-shop` gives `PHPSHOP`); when neither yields
  one, `host-status` asks once. If the requested prefix and an established
  convention conflict, ask. Scaffolding without a prefix still leaves a new
  board unconfigured.
- Keep existing settings and let wizard defaults apply without writing answers
  on the developer's behalf. Use the wizard for requested customization.
- After the scaffold, `host-status` returns the commit step until
  `.agent-loop/init.json` is committed. Before `workflow plan`, commit the
  scaffold only with existing commit authorization and when project, host and
  workflow rules permit it. Setup alone grants no commit permission, and a
  setup default never authorizes a commit. Compare the staged and unstaged
  changes with the initial status. Commit only the setup paths it names,
  excluding unrelated staged work. If a file mixes setup and earlier edits,
  stop before committing it.
- Ask one combined question about any unresolved choices, mixed changes or
  missing permission. With other uncommitted changes, `host-status` returns
  that question itself. Name the affected paths and explain that the plan
  needs the scaffold in its base commit. Never treat silence as approval.

### Create the task and plan it

`setup scaffold --demo` creates a sample `DEMO-1` card. For real work, create a
card for the task and commit it under the same authorization rules:

```bash
vendor/bin/agent-loop board card create EMAIL-1 --title="Domain list checks ignore domain case" --lane=BACKLOG --brief="isExampleDomain() compares the domain case-sensitively."
vendor/bin/agent-loop enter EMAIL-1 --format=json
```

`enter` exited 1 (not ready for mutation) with a planning `command_template`.
The agent filled it from repository evidence:

```bash
vendor/bin/agent-loop workflow plan EMAIL-1 \
  --by "$(git config user.name)" \
  --file src/voku/helper/EmailCheck.php --file tests/EmailCheckTest.php \
  --goal "Make the domain-list checks compare the domain case-insensitively." \
  --behavior-anchor "mixed-case domain -> EmailCheck::is*Domain list lookup -> isValid result" \
  --acceptance "isValid('foo@EXAMPLE.com', true, false, false, false, false) returns false." \
  --validation "vendor/bin/phpunit"
```

Planning exited 0, wrote revision 1 and authorized nothing; its own
`next_action_kind` was already `decision_required`. The next `enter` exited 1 with
`next_action_kind=decision_required` and a `human_decision.card`. That was the
exit on 0.20.112; since #1482 `enter` exits 2 here, as it does for every pending
human decision (see [What the run showed](#what-the-run-showed)).

### The one human decision

The host showed that decision (goal, scope, out-of-scope, planned validation,
choices) to the developer, who approved it; a host now explains
`human_decision.brief` in its own words for this. A developer at the terminal
reads the text itself in the output of `enter`, followed by each choice's
command; `enter <task-id> --details` adds the full card. Only then did the host
record it:

```bash
vendor/bin/agent-loop workflow approve EMAIL-1 --revision 1 --by "<the approving human>"
```

When the agent records a decision the human made, it also names itself with
`--recorded-by <recorder>`, as in the observed run.

Releases after this observed run print the approval command with
`--contract-sha256 sha256:<digest>` at the end: the digest of the Contract
content that was shown. Keep it when you run the command. If the Contract in
this checkout holds other content under the same revision number, the approval
is refused and nothing is recorded. An approval without the option is still
accepted, and the workflow status then shows its `content_binding` as
`unverified`.

This was the only human decision in the run. Never record an approval nobody
made. A project that committed `contract.approval: delegated` has no human
decision here: the agent approves as itself with `--delegated`. Review acknowledgement and Learning disposition later in the run were
ordinary `command_template` steps for the agent.

### Run the governed pipeline

```bash
vendor/bin/agent-loop enter EMAIL-1 --format=json
```

`enter` exited 0 with `mutation_ready=true`: it prepared the Run, Session and
Recall (the card had moved from BACKLOG to READY). Its `next_action` was
`agent-loop pipeline status EMAIL-1 --format=json`, which named the current
stage of the standard profile. An agent stage took two commands:

```bash
vendor/bin/agent-loop pipeline stage EMAIL-1
vendor/bin/agent-loop pipeline submit EMAIL-1 --outcome completed --summary "<evidence-backed summary>"
```

Releases after this observed run skip the `pipeline status` step: `enter` names
`agent-loop pipeline stage EMAIL-1` itself.

`pipeline stage` printed the stage prompt and the exact `submit` template to use
next. In the observed run:

- `investigate` was read-only: one `submit --outcome completed`.
- `build` was where the agent edited the two approved files. Its `submit` also
  took `--context-id <host context>` and `--workspace <checkout>`.
- `pre-review-validation` ran the Contract's validation through
  `pipeline run EMAIL-1 --workspace <checkout>` (exit 0).
- `correctness-review` and `blindspot-review` each ran in a fresh subagent
  context. Each `submit` passed `--outcome pass`, `--context-id <reviewer
  context>`, one `--artifact` per changed file and one `--observation` per
  non-blocking finding.
- `verify` ran the validation again on the exact candidate through
  `pipeline run EMAIL-1 --workspace <checkout>` (exit 0) and returned
  `agent-loop finish EMAIL-1`.

The two validation stages took one `pipeline run` each. All of these commands
exited 0.

A project that commits `contract.workspace: "isolated"` in `.agent-loop/init.json`
gets one worktree per Run instead: `enter` creates and prepares it and prints its
path, and every command above then works there without `--workspace`
([isolated Run workspace](reference/project-aware-init.md#isolated-run-workspace)).

### Finish

```bash
vendor/bin/agent-loop finish EMAIL-1 --format=json
```

`finish` exited 1 three times, and each time returned the next
`command_template`:

1. Acknowledge the review report by its digest:
   `finish EMAIL-1 --reviewed-report-sha256 <sha256> --by <actor>`.
   The report in this run had `report_status=warn` (`missing_outcome_closeout`,
   `missing_review_checkpoint`), for markers the standard pipeline had not asked
   for. `finish` accepts a `warn` report like an `ok` one; only `fail` blocks.
2. Record the Learning disposition, with `--learning <findings_recorded|follow_up_required>`
   because the reviews recorded observations. `findings_recorded` accepts only
   a validated Learning Finding. The run had only an unvalidated candidate
   (recorded with `vendor/bin/agent-loop learn capture`), so
   `finish` refused it, and the agent used
   `--learning follow_up_required --follow-up-ref <issue>` instead.
   A shorter path the run did not use: `finish` records a validated Finding
   itself from one aligned set of `--finding-observation`,
   `--finding-hypothesis`, `--finding-conclusion`, `--finding-confidence` and
   `--finding-sensitivity` per Finding, which implies
   `--learning findings_recorded`.
3. That last call exited 0 with `complete=true` and `next_action=none`.

Releases after this observed run ask for both in one step: the first `finish`
returns one template with `--reviewed-report-sha256` and `--learning`, so two
calls close the task. The two separate calls still work.

`vendor/bin/agent-loop workflow status EMAIL-1 --format=json` then reported
state `complete`.

### What the run showed

Each lifecycle step of the run, with its observed exit code and the step it
returned:

| Step | Exit | `next_action_kind` | `next_action` |
|---|---|---|---|
| `setup host-status` | 0 | `command` | `vendor/bin/agent-loop setup sync-policy --agent=claude` |
| `setup host-status` (after `setup sync-policy`) | 0 | `none` | — |
| `enter` (no Contract) | 1 | `command_template` | `agent-loop workflow plan EMAIL-1 --by <actor> …` |
| `workflow plan` | 0 | `decision_required` | `agent-loop workflow approve EMAIL-1 --revision 1 --by <named-actor>` |
| `enter` (unapproved revision) | 1 | `decision_required` | the same approval |
| `workflow approve` (human decision) | 0 | — | `vendor/bin/agent-loop enter EMAIL-1` |
| `enter` (approved) | 0 | `command` | `agent-loop pipeline status EMAIL-1 --format=json` |
| `pipeline status` | 0 | `host_work` | `agent-loop pipeline stage EMAIL-1` |
| `pipeline submit` (investigate) | 0 | `host_work` | `agent-loop pipeline stage EMAIL-1` |
| `pipeline submit` (build) | 0 | `command` | `agent-loop pipeline run EMAIL-1 --workspace <checkout>` |
| `pipeline run` (pre-review-validation) | 0 | `host_work` | `agent-loop pipeline stage EMAIL-1` |
| `pipeline submit` (correctness-review) | 0 | `host_work` | `agent-loop pipeline stage EMAIL-1` |
| `pipeline submit` (blindspot-review) | 0 | `command_template` | `agent-loop pipeline run EMAIL-1 --workspace "<workspace-with-candidate>"` |
| `pipeline run` (verify) | 0 | `command` | `agent-loop finish EMAIL-1` |
| `finish` | 1 | `command_template` | `… --reviewed-report-sha256 <sha256> --by <actor>` |
| `finish --reviewed-report-sha256 …` | 1 | `command_template` | `… --learning <findings_recorded\|follow_up_required> …` |
| `finish --learning findings_recorded …` (refused) | 1 | `command_template` | the same Learning template |
| `finish --learning follow_up_required …` | 0 | `none` | `none` |
| `workflow status` | 0 | `none` | `none` |

`composer require`, `setup scaffold`, `setup sync-policy`, `board card create`
and each `pipeline stage` also exited 0.

- Every non-zero exit from `enter` and `finish` came with a `next_action` that
  moved the task forward. The host never had to infer a lifecycle step from
  this page.
- In this run, `enter` exited 1 until the task was ready for mutation, and
  `finish` exited 1 until the Run was complete.
- The table records the observed 0.20.112 run and is not rewritten.
  `tools/published-consumer-onboarding.sh` replays it against a current release.
  Three rows differ there:
  - Since #1482, `enter` and `finish` share one exit code: 0 once the Run is
    complete or the task is retired, 1 while agent work remains, and 2 whenever
    the next step is a human decision (`decision_required`, with or without a
    Run) or the task is otherwise blocked. The `enter` (unapproved revision) row
    therefore exits 2.
  - `setup host-status` after `setup sync-policy` returns `host_work`, the setup
    commit step, until `.agent-loop/init.json` is committed, and `none` after
    that commit (#1854).
  - The Learning template after the review acknowledgement also offers
    `no_durable_learning`, which needs a `--learning-reason` while reviews
    recorded observations (#1484).
- There is no `--version` command (it exited 1 with "Unknown command"). The
  loaded release is visible through Composer (`composer show voku/agent-loop`).

The full transcript, with every exit code, is in
[#1156](https://github.com/voku/agent-loop/issues/1156).

## 1. Bootstrap the repository and host

```bash
./docker/agent-loop setup scaffold --demo --agent=codex
./docker/agent-loop setup doctor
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
./docker/agent-loop setup scaffold --prefix=PROJECT --agent=codex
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
states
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
globs, the new revision carries the current revision's approval instead
of waiting for a new one. The record keeps the original `approved_by` and
`approved_at` and adds `approval_carried_from_revision` and `scope_extension`
(every focused test file added since the approval, the matching globs and
who added them). Nothing records it as a new human approval. `workflow plan`
says so and routes to `enter`. Each such path is approved as one file: the
implementation snapshot refuses a directory created there later, so validation
and `finish` cannot pass with one. The next human approval card compares with
the last revision that was approved itself, so it still lists the carried test files.

The globs are read from `init.json` as committed at the Contract's base commit
(the project's own file, also when the project is a repository subdirectory),
never from the working tree, so a pattern added during the task cannot approve
itself. The list is empty by default; any other added path still needs approval.
A revision whose execution profile was set to anything but `standard` is not
carried either: that selection binds to the exact revision, so the human sees it
again through `workflow approve` instead of the Run silently using `standard`. Nor is a revision whose Run a human retired (`workflow retire`) or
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
While the Run is open and keeps its Session, `workflow plan` leaves that Session
open and `enter` continues the Run under the carried revision at its current
execution stage (`"run_transition": "continued"`): it keeps its id, Session and
execution plan, and no new human approval is recorded. A Run whose Session is
done is continued too: `enter` reopens that Session, and refuses while another
Session for the task is open. A Run whose Session was dropped by an earlier
`workflow plan` is replaced by a new Run, as for any approved revision. When the
current Run refuses the carry, for example because it already recorded its
Learning decision, `workflow plan` writes an ordinary candidate and a warning
names the reason. See
[lifecycle](workflow/lifecycle.md#continuing-a-run-under-a-carried-approval).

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

`quick` refuses a `--verify` value with an unquoted `|` inside a word, such as
`--filter A|B`, and creates no Contract. The shell reads it as a pipe, and only
the exit code of the last command counts, so the check would never pass, or pass
although the tests fail. Quote the pattern (`--filter 'A|B'`), or write a pipe
that you mean with spaces. Not checked for this are a command with `$(…)` or
backticks, and the quoted command of a nested shell, such as `sh -c "…"`.

`quick` prints only what the fix needs to start. The `Context:` block holds:

- the location, callers and tests of up to three methods that the goal names as `Class::method`, or as `name()`
  when only one method of the files has that name; in the other languages of the map the location of what the goal
  names as the map does, such as `Order.Total`, or as `Total()`;
- for a page, a stylesheet or a script: the files it loads, the files that load it, and what could not be resolved;
- the text of the project rules that match the files, also of a rule that `MEMORY.md` already holds;
- up to three learning notes, as earlier cases and not as instructions;
- up to three validated Findings about the files, each with its id, its date and how many match. A Finding is an
  observation that nobody checked again since that date, so compare it with the source first;
- the Git actions, configuration warnings and every policy setting that you changed.

What the map or Recall cannot answer is `unknown`. Name the method in the goal to get its location. The block is
limited to 40 lines and 4,000 bytes; only rules, connected files, notes and Findings are left out, Findings first, and the output
then counts them and names the file with their full text. `--max-lines` and `--max-bytes` change the limit,
`--details` adds the complete context. Once the task exists, `workflow context <task-id>` prints the complete context.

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
next_action = change the implementation so the declared validation passes: ... (failed); details: ... (agent-loop repair DEMO-1 shows more); ...
```

That is deliberate: re-running the command that just observed the same failing
implementation would not make progress. Fix the implementation, then call
`finish` again.

`details` is one line from the output of the failed command: the first error that
`finish` recognised, else the end of the output. When there is more, it names
`agent-loop repair DEMO-1`, which prints what `finish` stored without running the
command again. After two repair attempts that command asks for a human instead,
and `finish` no longer names it.

After the approved task reaches review, `finish --format=json` may return a
review `command_template` plus `review_presentation`. Surface the generated HTML
workbench and exact report SHA-256/verdict/findings and relay
`review_presentation.summary.lines` (each reviewer's result, validation and
changed files) unchanged so the developer can see the result, then let the
acting agent record the acknowledgement and continue. A host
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
./docker/agent-loop workflow report DEMO-1 --format json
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
