# The governed lifecycle across the agent-* packages

This document describes the current ownership model and the ordinary host path.
It deliberately avoids reproducing every gate or prerequisite: those decisions
belong to executable owners and are projected through the lifecycle kernel.

Only `agent-loop` owns cross-package lifecycle policy. The focused packages keep
their own state and semantics.

| Package | Owns |
| --- | --- |
| `agent-kanban` | durable board/work-item state |
| `agent-session` | task-local mutable working state and validation evidence |
| `agent-map` | repository/navigation facts and search |
| `agent-recall-compiler` | governed briefing, Recall artifacts and Recall-owned review semantics |
| `agent-learning` | findings, proposals, evidence and durable Learning decisions |
| `agent-loop` | Contract/Run lifecycle, cross-owner policy, routing and host projection |

## Ordinary Host Path

The stable host-facing contract is intentionally small:

```text
human/task intent
  -> agent-loop enter <task-id> --format=json
  -> obey next_action_kind / next_action
  -> host-native implementation when authorized
  -> agent-loop finish <task-id> --format=json
  -> obey next_action_kind / next_action
  -> complete
```

The host does not need to know package storage paths, reconstruct gate ordering,
or remember a map/Recall/Session preparation sequence.

For non-trivial PHP work where structural discovery is relevant, the host may
pass the bounded task request to the initial PLAN lookup:

```bash
agent-loop enter <task-id> --request "<task request>" --format=json
```

Only when `enter` returns the initial `workflow plan` template does Loop inspect
an already-current Map and Search index and add `references.discovery`. Missing,
stale, unreadable, or unhelpful evidence is reported as an abstention. The
command never builds or refreshes those indexes. Ranked candidates and
structural references remain unverified navigation evidence: the host inspects
source and chooses the Contract scope, and the human approval boundary is
unchanged. Without `--request`, the PLAN response carries no `references.discovery`.

Whenever `enter` returns a `workflow plan` template (no Contract yet, or a
change request), it adds `references.acceptance_criteria_prompt`: Recall's
`acceptance-criteria` recipe, rendered through Recall's typed catalog, with
`owner: agent-recall-compiler` and `authority: none`. Text output prints the
recipe under a line that names the owner and the recipe. It guides how the
criteria are worded and decides nothing. For every other next action the
reference is absent.

Once the host can name the behavior it is changing, it can ask which files
structurally depend on that symbol:

```bash
agent-loop enter <task-id> --target '<Class>::$property' --target '<Class>::method' --format=json
```

`--target` accepts a class, `Class::method`, `Class::$property` or function
(at most five, repeatable) and works on every `enter` path. Loop reads the
already-current Map through its typed relation API and adds
`references.target_evidence`: the declaring file, then test and source files
whose relations (calls, property access, instantiation, type references,
inheritance, trait use) point at the symbol, with per-kind counts, most references first,
eight files per role and an `omitted` count. For a class, references to its
methods and properties count too. A short class name resolves only when exactly
one class, interface, trait or enum carries it. A function name resolves to the
global function of that name; without one it resolves only when exactly one
namespaced function carries it. A target that matches several candidates
abstains on its own row as `target_ambiguous`, one that matches none as
`target_unresolved`. When the Contract is approved each path carries
`in_contract_scope`; the Contract is not changed. A missing or stale Map
(`map_not_current`), a source edit while the evidence was being read
(`evidence_became_stale`) or an agent-map failure while building it
(`projection_failed`) abstains for the whole projection; none of these, and no
per-target abstention, changes the `enter` result. A failure reading Loop's own
Contract is a Loop error and fails `enter` like any other read of that store. A file with no recorded references is missing evidence, not proof
that nothing depends on the symbol. The projection has authority `none`: it is
a list of files to read, and choosing scope or requesting a Contract revision
stays with the host and the human approval boundary.

The structured lifecycle result exposes the facts needed for routing:

- `mutation_ready` — whether implementation work is currently authorized. It is
  never true while the next action is a human decision (`decision_required`, for
  example a pending execution Attention). While an execution Attention is
  pending, a plain `finish` runs no validation and drafts no review report; it
  only re-renders `reviews/<task>.human.html` from reports an earlier `finish`
  drafted, and a `fast_path` Run is not acknowledged or closed automatically,
  even when another blocker leads as the next action (#1482). A validation
  failure that would first appear then is found only after the decision; a
  failure recorded before the Attention, and still current, outranks it.
  Explicit `finish` options such as `--recall-outcome-draft` are not gated by a
  pending Attention yet (#1483). Task validity is enforced by the writers
  themselves: Run preparation, review acknowledgement, the Learning decision
  (`WorkflowLearningRecorder`, the one writer a PHPStan rule allows) and the
  verification receipt, including an accepted-risk close, refuse while the board
  no longer wants the task, whichever command calls them (#1483). So do the
  `ExecutionGateway` methods that hand out, run, accept or resolve a pipeline
  stage, for a host that calls the gateway without the `pipeline` command, and a
  deterministic stage checks again after each declared command before it records
  evidence or an outcome; its read projections and `pipeline recover` are not
  questioned. `enter` and `finish` derive their exit code from the same policy,
  in JSON and text: 2 whenever the next action is `decision_required` (a
  pending Attention, an unapproved or rejected Contract revision, a task-validity
  decision), with or without a Run, and for any other blocked state; 0 once the
  Run is complete (or, for `enter`, mutation-ready or ready to close) and for a
  retired task; 1 while agent work remains or when the command itself failed.
  A closeout or preparation failure while a human decision is pending exits 2,
  including a refused `finish --finding`; a usage or argument error and an
  unreadable Session still exit 1, because no decision can be read before the
  Session is repaired. When `finish` gets a review acknowledgement, a
  Learning decision or a Recall outcome draft that it cannot record, because
  another decision comes first or the Run is over, it says so: the text names it as `Not recorded`, and the
  JSON has `mutation_status: refused` and `error.code:
  finish.answer_not_recorded`. The exit code stays the one of the state. An
  answer that is recorded already is not refused. `finish --finding` that
  contradicts the decision of a closed Run, or comes before a new revision is
  approved, fails with `finish.closeout_failed` instead; both have
  `mutation_status: refused`. A retired task
  stays `retired` with next action `none`, and `finish` on it validates,
  drafts, records and closes nothing. Route on `next_action_kind`, not on the
  exit code;
- `next_action_kind` — how the host must treat the next step;
- `next_action` — the canonical next step;
- `states` — one state per owner supporting that decision, with `reasons` where
  an owner gives one, and `verification` with what the open close gate asks for;
- `change_request` — only when the current revision came back with a change
  request: `revision`, `requested_by` and `reason_in_own_words`, what the person
  wrote. `workflow report --format json` has it as `contract.change_request`;
- `disagreements` — only when owners contradict each other.

The JSON of `enter`, `finish`, `quick` and `workflow status <task-id>` is short:
the next step, the problems, the decision brief and these states. `--details`
adds the whole `manifest` (every `references` entry with its paths, revisions and
digests), the complete `context`, the decision card (`human_decision.card`) and
the other renderings of the brief (`lines`, `blocks`, `human`), and prints the
JSON indented. The short brief has the text once, as `markdown`, with the
`question` as its own field; of a Contract approval it is the text that a person
reads (`human.markdown` with `--details`). Ask for the details only when a step
needs one of those facts. `workflow plan` keeps them behind `--details` too.

Current `next_action_kind` values are:

- `command` — execute the command as written;
- `command_template` — fill model-owned placeholders from current task intent and
  repository evidence, then execute it without creating a human gate merely
  because the command is incomplete text;
- `decision_required` — a genuine human-authority decision is required; present
  the exact current decision subject before requesting it;
- `host_work` — perform the described host-native implementation/model work;
- `none` — no further lifecycle action is required.

A canonical command should make progress when obeyed. If it deterministically
refuses and returns the same state/action, that is a lifecycle defect, not a host
instruction to invent a workaround.

## Contract And Approval

PLAN persists durable task intent: task id, goal, scope, validation and other
selected policy. It creates neither a governed Run nor working Session. Building
a PLAN command from the user's request and bounded repository evidence is model
work and is exposed as `command_template`, not as implicit human approval.

For non-trivial work, one bounded read-only scope pass before the first PLAN
should identify the smallest stable honest mutation boundary rather than binding
an accidental first-file guess. Exact files remain appropriate for isolated
changes; focused implementation/test paths are appropriate when the requested
behavior is structurally multi-file. Repository-wide scope is not a shortcut for
avoiding future approvals.

Approval is an authority boundary. By default a named human approves the exact
Contract revision. A project that committed `contract.approval: delegated` lets
the acting agent approve a task's first revision under its own name; the record
then says `approval_policy: delegated`. Before asking, the host presents that
exact candidate Contract: goal, scope, non-goals, acceptance criteria,
validation and relevant selected policy. That approval is the ordinary
task-authority gate. Once it exists, normal
implementation, deterministic validation, review acknowledgement, Learning
judgment, Recall outcome logging, local commits and closeout inside the same
Contract may be delegated to the acting agent. Approval itself does **not**
allocate the governed Run, Session or Recall output.

While that decision (or any other human decision) is pending, the text output of
`enter`, `finish` and `workflow plan` is short: the header rows (command, Run,
state), the lines of `human_decision.brief` (of a Contract approval those of its
`human` part), and each choice's command once:
under `Commands:`, or beside its choice when the text goes straight to a
terminal, where the decision is also the last thing the command prints.
`--details` adds the full decision card, the Contract
details, the session question and the context after the brief. The JSON leaves
the context out in that state too. See
[humans.md](humans.md#presenting-a-human-decision).

`enter` owns deterministic post-approval preparation/reconciliation. It creates
or reuses the Run-bound Session, prepares the governed Run, compiles current
Recall through the Recall owner and returns bounded context. Repeated `enter` is
safe for the current binding and reconciles superseded state through owner APIs.

Discovery prerequisites are also surfaced by the lifecycle kernel. For example,
when existing PHP scope requires map evidence and no usable map exists, the
canonical next step names the owner-produced map repair before approval instead
of letting the host discover that rule from a failing command's prose.

A newly discovered file already inside the approved boundary is ordinary
implementation discovery, not changed authority. Necessary work outside that
boundary requires Contract supersession only when the approved mutation boundary
really changes; goal/policy/acceptance changes remain explicit human-owned intent.

### Contract surfaces and developer hints

`workflow plan --surface <kind>` (repeatable) declares which surfaces the work
touches: `ui`, `public_api`, `cli`, `auth`, `data_query`, `config`, `library`,
`docs` or `refactor` (#1492). An unknown or repeated kind is refused and no
Contract is written. The Contract stores them in that canonical order and has no
`surfaces` key when none are declared, so existing Contracts are unchanged.

A revision that passes no `--surface` keeps the existing surfaces, with or
without `--supersede`, the same way it keeps the pre-review list. Passing
`--surface` replaces them, and `--clear-surfaces` removes them; `--clear-surfaces`
is refused on a new Contract and with `--surface` or `--add-scope`. Either change makes an unapproved candidate revision: added and
removed surfaces appear in the approval card's `why_now`, and the card shows the
declared surfaces (`subject.surfaces`, and a `Surfaces:` text line). A scope-only
`--add-scope` amendment refuses `--surface` and keeps the existing surfaces.

A carried focused-test approval continues a Run only while the approved intent
is unchanged. Next to the goal, validation, acceptance criteria and the other
intent fields, the Run's revision and the carried revision must have the same
surfaces and the same ordered `pre_review_validation` list. Any added, removed,
replaced or reordered entry refuses the continuation (`its intent differs`).
Contracts that have neither field compare as empty lists, so they continue as
before.

When `finish` completes an approved, unretired Contract that declares surfaces,
its payload adds `developer_hints`: one entry per surface, in canonical order,
with `surface`, a suggested `activity`, `entry_points` and `authority: advisory`.

| Surface | Suggested activity |
| --- | --- |
| `ui` | simulated-user and accessibility checks |
| `public_api`, `library` | consumer and compatibility tests |
| `cli` | usage and error-path checks |
| `auth` | authorization tests |
| `data_query` | performance, injection and isolation checks |
| `config` | secure defaults and recovery |
| `docs` | executable examples |
| `refactor` | differential behaviour checks |

The entry points are only the Contract's scope paths and validation commands:
references, not a claim that verification was sufficient. Nothing executes them.
Hints are advisory: they add no reviewer or stage, are not review observations or
Learning inputs, never block, and never change `complete`, `next_action`,
`next_action_kind` or `blockers`. Surfaces do not select reviewers.

## Implementation

Once mutation is authorized, implementation is host-native. The host edits real
source with repository-native tools and the smallest correct scope.

`agent-map` remains useful navigation and evidence, but generated map state is
not lifecycle authority. `agent-loop edit` remains a specialist deterministic
edit surface; ordinary work does not require an edit bundle merely because the
command exists.

When selected Recall policy requires an L2 execution contract, the lifecycle
result surfaces that requirement and the current Recall-owned construction
instructions define its semantics. Hosts must not keep a parallel copy of those
rules. Constructing that project-specific L1 from approved intent/evidence is a
`command_template` unless the lifecycle explicitly reports a human authority
boundary.

### Commits while the pipeline runs

Every stage prompt says "Do not commit, push, merge, …": the governed pipeline
owns the uncommitted candidate, and a commit would change the candidate under
review. `pipeline status --format=json` reports the same rule as a
host-neutral fact, so a host or hook can read it instead of guessing from Git
state (#1481). `pipeline run`, `submit` and `recover --format=json` carry the
same `commit_authority` for the state they leave, from the same policy:

```json
"commit_authority": {
  "status": "denied",
  "reason_code": "pipeline_owns_candidate",
  "reason": "The governed pipeline owns the uncommitted candidate. ...",
  "task_id": "GH-1481-A",
  "run_id": "run:GH-1481-A:..."
}
```

- `denied` (`pipeline_owns_candidate`) while the pipeline is `not_started`,
  `in_progress`, `waiting_for_attention` or `candidate_changed`.
- `denied` (`candidate_not_adopted`) when the pipeline is complete but the
  compared checkout still holds the base on the approved scope, because the
  reviewed candidate lives in another worktree (#1615). The state is still
  `candidate_changed` and `next_action` still says to adopt the reviewed
  candidate; a commit in this checkout would not contain it. Once the candidate
  is adopted there, or `--workspace` names the worktree that holds it, the
  pipeline reads `complete` again.
- `unknown` (`no_pipeline_restriction`) once it is `complete`. agent-loop then
  places no pipeline restriction, but that is not permission: host, sandbox and
  repository rules still apply.
- There is no `allowed` value. When `pipeline status` fails (its JSON is
  `status: error`: no approved Contract or governed Run, a retired Run, or
  stale or corrupt execution state), the field is absent; treat that as
  `unknown`, never as permission. A pending task-validity decision does not
  hide it.
- `pipeline status <task-id>` never prepares a missing execution plan or
  state. When the Run has none (`enter` writes both, so that is a Run that predates
  execution plans or a crash after `run.json`), it reports
  `"status": "not_prepared"` with the task's `pipeline_state` and the
  `commit_authority` `--all` gives for it, and routes to
  `agent-loop pipeline stage <task-id>`, which prepares them (#1481).

Without a task id, `pipeline status --all [--format text|json]` lists every
task that has a Contract, sorted by task id, with the Run that the manifest
selects (the current Run; historical Runs are never listed), its
`pipeline_state` and its `commit_authority`. It only reads: it never prepares a
plan. agent-loop records no checkout for a pipeline, except the own worktree of
an isolated Run (`contract.workspace`), so the payload says `"workspace_attribution": "unknown"`, and it never combines the entries
into one project verdict. Both views use one policy, in this order:

| `pipeline_state` | `commit_authority` |
| --- | --- |
| `complete` | `unknown` / `no_pipeline_restriction` |
| any state of a Run that ended (retired, or verified) | `unknown` / `no_active_pipeline` |
| `candidate_changed` of a complete pipeline whose compared checkout still holds the base | `denied` / `candidate_not_adopted` |
| `not_started`, `in_progress`, `waiting_for_attention`, `candidate_changed` | `denied` / `pipeline_owns_candidate` |
| `none`, `selected` (approved, no Run yet) | `unknown` / `no_active_pipeline` |
| `stale_plan`, `missing_plan`, `unreadable`, `stale_state`, anything else | `unknown` / `pipeline_state_unreadable` |

A completed pipeline is compared with the owner checkout exactly as
`pipeline status <task-id>` compares it, so a candidate changed after
completion is listed as `candidate_changed` and `denied` in both views; a
comparison that fails lists the task as `unreadable`. `--all` accepts only
`--format`; it refuses `--workspace` and every other option, because the
listing is not scoped to a checkout. When the Contract directory cannot be
read, the command fails (`status: error`, exit 1) instead of printing an empty
list.

`no_active_pipeline` means agent-loop confirmed that there is no active
pipeline; `pipeline_state_unreadable` means it could not tell, so an active
pipeline is not ruled out. One unreadable task does not hide the others. Every
`unknown` is still not permission.

`reason_code` is stable for machines; `reason` is explanatory text and may
change. The text output shows one `Commits:` line. The fact is a projection,
not enforcement: it changes no hook and grants nothing. It is scoped to the
named task and Run; it says nothing about other checkouts or tasks.

## Recovering a Changed Candidate

If implementation changes after the fresh-context reviews passed, either after
the execution pipeline completed or while it waits at the deterministic `verify`
stage, recovery keeps the same Run, approved Contract revision and execution
plan. Loop never carries the earlier reviews over to the changed content:
`pipeline status` and `pipeline run` report `"status": "candidate_changed"` in
their JSON, with the observed `workspace_candidate` when the change can be
recovered, and the close gate (`finish`, `workflow status`) blocks at
the execution review gate with a reason naming both candidates and the exact
recovery command. A Run waiting at `verify` is compared only when `--workspace`
names where the candidate lives; a completed Run is compared in the owner
checkout, where it closes. A bare `pipeline run` at `verify` compares the owner
checkout and still fails with `CANDIDATE_MISMATCH` when that checkout does not
hold the reviewed candidate; the message names `--workspace` for a candidate in
another worktree and `pipeline status --workspace .` for the recovery route. Recovery is never named when it would reopen build on
the wrong content; these cases get host work instead:

- The compared workspace still holds the base (the owner checkout on its approved
  scope, any other worktree on its whole tree): the reviewed candidate is waiting
  to be adopted from its worktree.
- The workspace holds base content again on a path the reviewed candidate changed,
  for example an unadopted candidate next to an unrelated owner-checkout edit:
  adopt the reviewed candidate, or restore those paths, first. The host work
  still names the observed candidate: when the revert is intended, run the
  `agent-loop pipeline recover <task-id> --candidate <observed>` command it
  shows (with `--workspace` when one was compared), which reopens build for
  fresh reviews of the reverted content.
- A separate candidate worktree changed paths outside the approved scope, next to
  or instead of an in-scope change (`changed_outside_scope`): the host work lists
  those paths and names no recovery, which would refuse them. Revert those paths
  in that worktree, or supersede the Contract with
  `agent-loop workflow plan <task-id> --by <actor> --supersede --add-scope <path>`.
- The Run already recorded its Learning decision: start a new Contract revision.

### Before a review stage

A candidate can also change after build and pre-review validation accepted it,
before a review has seen it (#1407). While a Run waits at a review stage
(also one resumed after a resolved Attention),
`pipeline status`, `pipeline stage` and `pipeline run` compare the workspace
that `--workspace` names. Hosts that know the workspace the Run uses should pass
it to both `status` and `stage`. After `status`, `run` or `submit` with
`--workspace`, the next `pipeline stage` command carries the same workspace,
and so does the review submit template of `pipeline stage --workspace`:

- When that workspace no longer holds the governed candidate, `pipeline stage`
  prints no review prompt and exits non-zero, and `pipeline status` reports
  `candidate_changed`. Text and JSON of both name the same next step.
- For an in-scope change (`workspace_candidate` set) the next step is
  `agent-loop pipeline recover <task-id> --candidate <observed> --workspace <path>`.
  Recovery reopens build once, as it does at `verify`. A repeated identical
  recover returns the same reopened build. Pre-review validation and every
  review stage of the profile then run again for the new candidate.
- For any other difference (the base, reverted reviewed paths, and in a
  candidate worktree also paths outside the scope) the next step is host work:
  restore the candidate in that workspace, or name the workspace that holds it.
  No recovery is named. In the owner checkout, files outside the scope are not a
  difference at all; see [Shared owner checkout](#shared-owner-checkout).
- Recovery at a review stage is refused while Attention is pending, and when the
  claimed candidate is not the one the workspace holds.

Without `--workspace` nothing is blocked. The owner checkout can differ from a
Run worktree that still holds the candidate, so a difference there is only a
`workspace_hint`. The hint asks for the Run's workspace and names no recovery;
`status` stays `in_progress` and `stage` still prints the prompt. Such a
candidate is not checked before the review. `verify` stays the last gate, and
`pipeline submit` of a review stage does not compare the workspace.

An owner checkout that still holds the governed base gets no `workspace_hint`:
that is the normal worktree setup, where the owner checkout only awaits adoption
of the Run's candidate. Every other difference still adds the hint. Loop does not
record where build ran, so in the shared owner-checkout setup an in-scope
candidate that was reverted or stashed reads the same way and also gets no hint
at a review stage. `verify` and close still refuse it, but their guidance then
names a Run worktree that does not exist; restore the candidate in the owner
checkout, or pass `--workspace`, to compare it before the review.

One case is not a changed candidate at all. After a squash merge, the owner
checkout's committed `HEAD` can hold every reviewed change next to other
committed work on the same files, such as another task's changelog entry. Loop
reports `merged_with_other_work` and names no recovery when three things hold:
the scope has no uncommitted change, every path the candidate changed is in
scope, and `HEAD`'s version of each such path is the reviewed version with lines
only inserted. Loop instead names a commit that has exactly the reviewed tree on
the governed base. It writes that commit itself, and no ref points at it.
Finish against it from a separate worktree, so the shared owner checkout keeps
its `HEAD`, index and installed dependencies (#1487):

```bash
git worktree add --detach <dir> <commit>
agent-loop finish <task-id> --workspace <dir>
# follow each next action finish returns (validation, review acknowledgement,
# Learning), each with the same --workspace, until finish reports complete
git worktree remove <dir>
```

Run every `finish` step of that close (validation, review acknowledgement,
Learning) with the same `--workspace`; the next action `finish` projects for
its own next step already carries it. It observes the content there (the
implementation snapshot, the declared validation's working directory, the
close-gate comparison and the review diff, including the review page the JSON
response presents), while every record stays in the
owner checkout: Contract, Run, Session, review report, receipt and Learning
decision. `finish --workspace` refuses, before recording anything, a directory
that is not a registered worktree of the repository and a worktree that does not
hold exactly the reviewed candidate; on a Run that is already closed it reports
the closed Run, as plain `finish` does. Nothing stores that workspace, except for an
isolated Run (`contract.workspace: "isolated"`, #1724), whose plan binds the worktree
`enter` created: there `finish` observes it without `--workspace`, and once the
Run is closed it names that worktree as the place of the reviewed change
(`isolated_workspace`). A fresh
worktree has no installed dependencies, so validation that runs there needs them
installed first. Remove the worktree only after the last `finish` step: until
then every step observes the content there.

Under `--workspace`, `finish` reuses only a pass that `verify` recorded in that
same worktree: the accepted `verify` attempt ran there and left a
`validation_identity` receipt for the command, and the identity observed in the
worktree now (its path, content, dependencies, tracked state files, Git
metadata and toolchain) still equals it. Otherwise, including a `verify` that
ran in the owner checkout or another worktree, the command executes in the
worktree; see [Reusing a pre-review pass in verify](../execution-runner-boundary.md#reusing-a-pre-review-pass-in-verify).

Today a bound `finish` reuses verify's pass only in this order:

1. `pipeline run <task-id> --workspace <dir>` runs verify in the worktree;
2. right after it, every `finish` step (validation, review acknowledgement,
   Learning) runs with the same `--workspace <dir>`;
3. only then is the candidate staged, committed or pushed.

This order is a current technical limitation, not the intended long-term
workflow. The identity also binds HEAD, the index, the refs and the local Git
configuration, and every worktree of a repository shares the refs and that
configuration. So between verify and `finish`, any of these changes the
identity, including:

- a `git add` or a commit in this worktree;
- a commit, push or fetch in any worktree of the repository (another task's
  included) that moves a branch or remote-tracking ref;
- creating a branch, a tag or a stash, or deleting or pruning a branch, in any
  worktree;
- `git push -u` (or `--set-upstream`), which also writes the upstream into the
  shared local Git configuration.

`finish` then executes the declared commands again: it costs time, never a
false pass. A remote `verify` pass (#1602, #1724) is the exception: it is bound
to the candidate tree, not to a path or to Git metadata, so `finish
--workspace` reuses it for every command it covers while the worktree holds
exactly that candidate.

A pass `finish` itself already recorded on the same implementation snapshot
stays current, as it does without `--workspace`: that snapshot is the reviewed content, wherever it was observed.
That pass may itself be one an earlier plain `finish` reused from verify.
It stops counting, and `finish` runs the command again, when commits since then
changed a file outside the approved scope, for example after another branch was
merged. Files of the scope, the board's cards, the Learning root and
`.agent-loop/` do not count for this. An approval, a review and its
acknowledgement stay as they are, because the reviewed files are the same. Only
a Learning decision that was recorded on the earlier result is asked for once
more. While another command has failed, nothing runs again without
`--revalidate`, also after the cause was repaired in another branch, and a risk
can be accepted only after that. `--revalidate` runs an outdated pass again
even when a command before it fails once more. When `finish` repeats a command,
its passes behind that command run again too, because they can depend on it,
like tests on `composer install`. When others commit while the command runs,
its pass is already outdated: then run `finish` again, or work in a worktree of
its own. A pass without a recorded commit (from an older version) counts while
nothing else was committed since the Contract's base commit. A closed task is
not reopened.
Declared validation (in `finish`, verify and the `pre-review-validation` and
`pre-independent-validation` stages) and the review diff do not follow the
inherited Git location variables in `GitLocationEnvironment::KEYS`, such as
`GIT_DIR`, `GIT_WORK_TREE`, `GIT_INDEX_FILE` and `GIT_CEILING_DIRECTORIES`: Git
discovers the repository from the directory it runs in. Other Git variables,
such as `GIT_CONFIG_*`, are passed through.

A merge that removes or rewrites a reviewed line is still a changed candidate.
The canonical order avoids this case altogether. Once verify and the exact-head
CI of the pull request pass, run `finish` (review acknowledgement and Learning)
at the reviewed head, then merge. In this order the candidate is committed and
pushed before `finish`, so `finish --workspace` executes the declared commands
again (see the reuse order and its limitation above).

Loop does not recover on its own; the owner supplies the content-addressed
candidate to:

```bash
agent-loop pipeline recover <task-id> --candidate <git-tree-v1-revision>
```

Loop verifies that claim against the current workspace, compares it with the
accepted candidate and checks every changed path against the approved Contract
scope. When the comparison itself cannot run, close stays blocked. If the
governed base commit is no longer in the repository (for example after a
shallow clone or rewritten history), the close-readiness detail names that
commit and how to restore it (`git fetch origin <base-commit>`), then run
`finish` again. An unchanged candidate leaves the pipeline complete. A changed,
in-scope candidate appends a recovery record and reopens at a new `build`
attempt. Historical results remain available for audit, but results accepted
before recovery cannot satisfy the reopened attempt.

The recovered candidate must pass through the ordinary owner-side candidate
observation, then the plan's deterministic pre-review validation gate, before a
build result can advance to review. Correctness review, blind-spot review and
final deterministic verification then run against the current candidate. Until that pipeline completes, close readiness remains blocked and
`workflow status` routes to `pipeline stage` (or to `pipeline status`, when the
candidate has to be settled first), ahead of older close-out reports or Learning
decisions. The exception is a recovered pipeline that stopped again
for execution Attention (#1480). Failing declared validation still comes first.
Otherwise `workflow status`, `enter` and `finish` name the same decision as
`pipeline status`:
`agent-loop workflow attention <task-id> --resolve <attention-id> --by <actor>`.
Ambiguous changes, and in a candidate worktree changes outside the scope, fail
closed.

### Shared owner checkout

Several tasks can work in one owner checkout at the same time (#1407). There a
Run's candidate is its approved Contract scope on the governed base, the same
scoped `CandidateWorkspaceIdentity` tree that pre-review validation and `verify`
already used. Drift observation, `pipeline recover` and the recovery check under
the state lock all use it:

- Another task's uncommitted files, or its commit on a descendant of the
  governed base, neither block nor reopen this Run at `status`, `stage`,
  `submit`, `recover` or `verify`.
- When the Run's own scoped files changed next to other tasks' edits, `pipeline
  recover` reopens build for the scoped candidate only. The other files and the
  Git index are left exactly as they are, and pre-review validation and every
  review run again for the new candidate.
- Deterministic validation compares the candidate before and after the declared
  commands. A scoped change before validation stops the stage before any command
  runs and names the recovery. A scoped change while the commands run fails the
  stage and leaves no PASS and no reuse receipt for it. A change outside the
  scope while the commands run does not fail the stage; its summary says so,
  and that command records no reuse receipt, so `verify` executes it again.
  A reuse receipt binds the whole tree observed just before and just after its
  command, and `verify` looks a receipt up against the whole tree as it is just
  before that lookup, so a file another task changed in the meantime makes the
  command execute instead of being reused. These are observations at those
  moments, not isolation.
- When files outside the scope already differ before validation starts, the
  declared commands run on an export of the accepted tree (tracked files only);
  see [Verify in a shared checkout](../execution-runner-boundary.md#verify-in-a-shared-checkout).

This is optimistic validation, not isolation:

- Validation that runs in place reads the whole checkout. A change outside the
  scope while it runs (shared configuration, dependencies, generated files, a
  sibling test) can influence the result, and Loop cannot tell whether it did.
  The stage summary only records that such files changed.
- The comparison runs before and after the commands, not continuously. A
  scoped change that is reverted before the commands finish is not detected;
  only a snapshot the commands cannot reach (the export, or a separate
  worktree) rules that out.
- The scoped identity covers the approved files, not every input of a
  validation command. Loop never claims an earlier PASS for changed scoped
  inputs, nor after commits that changed other files. It does not track other
  inputs: uncommitted files outside the scope, ignored files such as installed
  dependencies, the runtime and the network.
- A dedicated candidate worktree is the isolation option. It keeps whole-tree
  identity: any change there, inside or outside the scope, is a changed
  candidate, and a change outside the scope gets host work, not recovery.
- Final `verify` still re-proves the accepted candidate after its commands and
  stays the last gate.

## Finish And Close-Out

`finish` is the deterministic close-out front door. It reconciles current
implementation-bound evidence and reports the first decisive next step. The host
must not maintain its own list of validation, review, Recall, Learning, integrity
or close gates.

Examples of the kinds of next step `finish` may expose include:

- an executable lifecycle/specialist `command`;
- a model-owned `command_template` that can be completed from current evidence,
  including ordinary post-approval review acknowledgement or Learning judgment;
- a `decision_required` Contract/risk/changed-intent decision;
- `host_work` when observed validation means implementation must change;
- `none` when the governed Run is complete.

The exact gate set and ordering are executable policy and may evolve. Keeping
that list in prose previously drifted, so this document intentionally does not
enumerate it.

### A closed Run is final

Once `finish` closed a Run (its verification receipt and durable Learning
decision record one implementation snapshot of that Run), the Run is frozen. A
later edit in the owner checkout leaves `workflow status`, `pipeline status` and
`pipeline run` complete with next action `none`: no recovery, no supersede
route, no stale receipt. `enter` does not reopen the closed Session or start a
superseding receipt, and `workflow close` answers `already_closed` without
inspecting the workspace again. The manifest's `references.closure` names the
closed Run and, as `amendment_action`, the way to change it: a new Contract
revision with `workflow plan <task> ... --supersede`, approved like any other
revision, which gets a new Run and new evidence.

The freeze is a comparison of persisted records only. It no longer applies, and
the ordinary currentness checks run again, when the Contract revision or digest
changed after close, a newer Run exists, the Run was retired, its Session is no
longer done, or the receipt or Learning decision does not bind to the Run id,
revision, Contract digest and implementation snapshot.

### The Kanban card follows the Run

A task whose id names a card on the project board (`agent-kanban`) has that card
moved with the governed lifecycle (#1406). The Run, not the card, is the
authority: the card reflects progress, it neither proves it nor grants approval.

- `enter` moves the card to the active lane (`DOING`), also from `READY`, along
  the board's permitted transitions only, when it prepares a Run: a new Run, a
  replacement, or one whose Session or compiled Recall it has to restore. An
  `enter` that finds the Run already prepared moves a card still waiting in a
  waiting lane back to the active lane, unless a named human paused the task
  there, someone else's live claim holds the card, or the board permits no move
  toward the active lane (see "The board pauses and resumes work" below).
- After a successful close, once the Run's close receipt is persisted and binds
  the Run, `workflow close` (and `finish`, which closes through it) moves the
  card to the board's completed state: a `DONE` lane where the board has one,
  else `VERIFY`, followed by the archive with the disposition `completed` where
  the board has an archive (agent-kanban's inferred and `board.md` boards have
  none: there `VERIFY` is the end). The close call alone never archives anything.
- The close records its own archive as `Archived by: standing:agent-loop`, a
  reserved name that stands for no human. On an approved amendment of that
  closed Run, `enter` brings exactly such a card back, to the active lane where
  the board permits the move, and says so in one line
  (`enter.kanban_card_restored`); an `enter` that fails for another reason can
  leave the line out, and the card records `Restored by: agent-loop`. If the
  board refuses the restore, the card stays archived and leads to the question
  below; the next `enter` tries again. An archive by a person, named or not, is
  never undone: "The board wins" below decides. So it does for a card
  agent-loop archived before it recorded this name.
- Repeating it changes nothing more. After a crash between the receipt and the
  archive, `workflow close <task> --status done` answers `already_closed` and
  reconciles the card.
- A board that refuses never changes the closed Run. `workflow close` prints a
  `[WARN]` line and, where an executable command can finish the card (closing
  again, or `agent-loop board card archive <id> --disposition=completed` for a
  card someone else holds on a board with an archive, with `--board=<id>` for a
  card on a second board), an `[ACTION REQUIRED]`
  line; its JSON carries the same as `board.warning`, `board.repair_action` and
  `next_action`. A `finish` that performs the close reports the same: the same
  lines in its text output and the same `board` object in its JSON (`null`
  when that `finish` closed nothing, for example on a Run already closed). Its
  `next_action` becomes the board's repair only when the lifecycle has no step
  left. A held card on a board without an archive, or a board with no
  completed state at all, gets the warning only (for a held card it names the
  release and the close that follows): no command is invented that cannot work.
  A held card already in its completed lane is left alone without a warning.
- A board that cannot be read when a closed Run's card is still active makes
  the final projection blocked, so `workflow close` still refuses (exit 1),
  but its error carries the projection's own next step, the agent-kanban
  error under `board.unreadable` and what to repair, and says that the
  durable close evidence is unchanged. Once the board reads again, the same
  close answers `already_closed` and reconciles the card.
- `workflow status` stays read-only: a completed Run whose default-board card is
  still short of its completed state (in `VERIFY` too where the board has an
  archive) is reported as `board.active_after_run_complete`. It names
  `workflow close` as the repair only for a Run that close reconciles, one with
  a persisted close receipt and Learning decision, and a card nobody holds; for
  a held card it names the holder's release first.
- A card a named human restored from the archive after the Run closed
  (`agent-loop board card restore <id> --by=<name>`, agent-kanban 0.5.5) is a
  human decision, for example to finish further items of the card. The closed
  Run leaves it where it is: `workflow status` reports no
  `board.active_after_run_complete` and names no close (`next_action: none`),
  but shows `restored_by` and `restored_at` on the manifest's board reference,
  as `finish` does. `workflow close` neither moves nor archives the card: it
  warns that the card was left alone, with no repair. `finish` on the closed Run
  closes nothing and leaves the card too. The receipt stays unchanged. This holds only when agent-kanban's `Restored at` is later
  than the close receipt's `verified_at`. An unnamed restore, one by
  agent-loop's own or a reserved `standing:` actor, or one not later than the
  close (left over by a crash of that close), is reconciled by
  `workflow close` as before. A later Run of the task archives the card as
  usual when it closes, and that archive removes the restore fields.
- Two closed-Run cases name no close, because close would fail the same way
  every time:
  - The board archives completed cards, has no `DONE` lane, and its archive
    already holds a card with the same id. The card stays where it is, and a
    human decides which card file is the real one. `workflow close` warns
    without a repair command; `board.active_after_run_complete` says the same.
    This holds whoever holds the card.
  - For a card nobody holds, the board refuses the way to its completed state:
    no permitted transition path leads there, or agent-kanban's verifier
    refuses the card in a lane on the way, for a reason other than the task
    brief close fills in (for example a field the lane requires).
    `board.active_after_run_complete` names the refusal. Once the card or the
    board no longer refuses, `workflow close` moves it on; otherwise a human
    completes it through agent-kanban.

Three identities stay apart. The Contract's approver authorises the work.
`agent-loop` moves the card and is the actor of those moves. The executing
agent claims and works the card. The synchronisation never creates, changes or
releases a claim, and it never moves or archives a card that someone else holds
a live claim on; it names the claim instead. When `enter` prepares a Run, its
warning also names the holder's release,
`agent-loop board card release <card-id> --by=<holder>`, and `agent-loop enter
<task-id>` as the step that moves the card on (#1686). Only the holder can
release a claim, so neither is a repair command. A claim with no expiry never
expires: one the synchronisation itself left in the approver's name before
0.21.10 holds the card until a human releases it.

### The board wins

A human can end a task on the board, whatever the Run says (#1406): the work is
no longer wanted, the customer withdrew it, or it was finished outside the
governed lifecycle. The human archives the card with a disposition and their
name, `agent-loop board card archive <id> --disposition=completed|dropped
--by=<name>` (agent-kanban records `Archived by`). Loop honours that archive
while the task has an open governed Run of an approved Contract:

- At the next `enter`, `finish` or writing `pipeline` command for the task
  (`run`, `stage`, `submit`, `recover`, `remote-validation`), before that command
  reads anything else, Loop retires the Run in the archiver's name
  (`BoardArchiveSettlement`). No decision card is shown.
- `completed` ends the Run with the retirement status `board_completed`. The task
  counts as done on the board's word, and the retirement reason records that
  Loop verified nothing: no validation, review or Learning decision was needed,
  and no verification receipt is written.
- `dropped` ends the Run as `abandoned`.
- `workflow status`, `pipeline status` and other read-only projections
  (`workflow manifest`, a UI) write nothing. Until a command settles the
  archive, they report the board as `archived_by_human`
  with `board.task_card_archived_by_human` and name
  `agent-loop finish <task-id> --format=json` as the next command.

An archive that names no human, a `standing:` actor or no disposition is not
settled while a Run is open. It is the human decision
`board.task_card_archived_unattributed`, and the card offers these choices:

- restore the card;
- close the Run as completed on the board's word,
  `workflow retire <task-id> --run <run-id> --status board_completed --reason
  <reason> --by <human>`, offered only when the card is archived as completed
  and refused otherwise. The retirement records that Loop verified nothing, next
  to the human's reason;
- retire it as abandoned;
- stop.

An unnamed `dropped` archive keeps its `board.task_card_dropped` decision.
Without an open Run nothing changes: a card archived as completed or without a
disposition raises no question, and a dropped one stays a decision. If a named
human archived the card as completed before its Run existed, `enter` settles the
archive as soon as it prepares the Run. A card dropped before its Run existed
prepares no Run: it stays the `board.task_card_dropped` decision. A board that cannot be read settles nothing; the
manifest reports it as unreadable.

### A task whose card is not there

The card of a task is the card whose id is the task id. Loop records per task
what it saw on the board (`.agent-loop/contracts/<task-id>/board-link.json`),
because the board as it is now cannot say whether a card was deleted or never
existed:

| When the task began | Now | What `enter` and `finish` do |
| --- | --- | --- |
| no board | no board | continue |
| no board | a board was created later, without this card | continue |
| the card was linked | the card is there | continue |
| the card was linked | the card was deleted | ask a human (`board.task_card_missing`) |
| the card was linked | the board is not configured any more, or cannot be read | stop with `board.unreadable` until the board is back |

- "No board" means that no configured board took the card id when the first
  Contract was planned. Another project's board does not count.
- A card is linked as soon as a command that writes sees it, on the board or in
  its archive, also for a task that began without a board. That is final, so
  deleting the card then asks a human.
- Everything else asks as well: a task planned by a version without this record,
  and one whose card was already missing when it was planned.
- Loop creates no card for such a task and moves no other card for it. The
  record is no part of the Contract: digests and approvals stay as they are.

### The board pauses and resumes work

The board also keeps an open Run's card in the right lane (#1406). Loop knows
who moved a card through agent-kanban: `agent-loop board card move <id>
--to=<lane> --actor=<name>` records `Moved by` and `Moved from` (agent-kanban
0.5.3); a move without `--actor` clears both. Loop's own moves name
`agent-loop`. While the task has an open governed Run of an approved Contract,
its card can wait in BACKLOG, READY, TODO or PLANNED:

- A card a named human moved there or to BLOCKED out of work, from DOING, REVIEW
  or another lane of work, pauses the task. The default board permits no move
  from DOING back to READY; BLOCKED is the way to pause there. No Loop command moves it back. `enter`,
  `finish` and the writers stop at the human decision `board.task_card_paused`.
  `workflow status` shows the board as `paused`, with `paused_by` and
  `moved_from`. The card offers these choices:
  - continue, with the printed `agent-loop board card move <id>
    --to=<active-lane> --actor=<named-human>`;
  - retire the Run as abandoned;
  - stop.

  Once the human moves the card on, the task continues its Run where it
  stopped.
- Any other waiting card goes back to the active lane at the next `enter` or
  `finish`, as `enter` does when it prepares a Run. This covers a card moved
  there without a name, by Loop, or out of BLOCKED or another waiting lane.
  `workflow status` and `pipeline status` move no card. They report
  `board.ready_with_governed_run` or `board.backlog_with_governed_run` with
  `agent-loop enter <task-id>` as the repair. Loop moves nothing once the Run
  is complete, while someone else's live claim holds the card, or where the
  board permits no move toward the active lane.
- A card a named human put in BLOCKED before its Run existed stays there, even
  when `enter` prepares the Run. If the card came from a lane of work, that
  `enter` finds the task paused and asks. Loop moves a card in BLOCKED only when
  it got there without a name.

### Bring the whole board in line

`enter`, `finish` and `workflow close` settle the card of their own task. For
every task at once, `workflow sync-board` lists where the board and the workflow
differ, and writes nothing:

```bash
vendor/bin/agent-loop workflow sync-board [--format text|json]
vendor/bin/agent-loop workflow sync-board --apply <plan-sha256>
```

The rules are the ones above. A `step` is a difference nobody has to decide:

- `start`: a card waits while its Run is open and goes to the active lane;
- `complete`: the Run is closed and its card goes to the board's completed state;
- `end_run`: a named human archived the card, so its open Run ends as they decided.

Everything else is a `conflict`: a named human moved the card, someone else holds
it, the board permits no move, or the archive has no name. `summary` says why,
and `message` also names the commands that settle it. `needs_decision` is true
where the task waits for a decision. Syncing never touches a conflict. Decide it
at its task, or move the card.

`--apply` takes the `plan_sha256` that was shown and runs exactly these steps.
When a card or a Run changed since, it changes nothing and says so. A step the
board refuses is reported in `results` with exit code 1; the others still run.

For a user interface, `workflow status <task-id> --format=json` reports what a
human can do without being asked, as `human_actions`:

- `pause`: `card_id`, `lane`, `card_revision` and `board` for the move that
  pauses the task, `agent-loop board card move <card_id> --to=<lane>
  --actor=<human> --expected-revision=<card_revision>` (with `--board=<board>`
  unless `board` is null);
- `abandon`: `run_id` for `agent-loop workflow retire <task-id> --run <run_id>
  --status abandoned --reason <reason> --by <human>`.

Each is null when it is not possible now: `pause` also while the task is paused
or its current Contract revision is not approved, or when no lane would accept
the card as it is.
A paused task's decision names the move that continues it in
`human_decision.subject.task_validity`: `card_id` there, and `resume` with
`lane`, `card_revision` and `board`. `resume` is null when the board permits no
way back to the active lane.

## Validation Evidence

Validation evidence is owned by Session and bound to the current Contract
revision and implementation identity. A recorded command/result is evidence;
conversation claims are not.

When current validation has **failed**, the lifecycle can return `host_work`
because the next useful action is to repair implementation rather than re-run
`finish` forever. When validation evidence is merely missing, the owner may
instead expose an executable deterministic action. The host should not infer
that distinction by parsing error text.

A test command proves something only if it executed a test. PHPUnit and Pest can
exit 0 without one: for a folder without tests, when every test is skipped, and
before PHPUnit 12 for a filter or a group that matches nothing. Loop reads their
result line and records such a run as **failed**, with the exit code 0 and the
note `exit 0, but no test was executed`. This holds for `finish`, for the
validation stages and for `agent-loop edit verify --run-commands`. If a command
starts several test runs, one executed test is enough; other tools in the same
command, such as a linter, do not count. Loop cannot see it when the output has
no result line, for example with `--no-output`.

### Separate pre-review and acceptance validation

A Contract may declare an explicit pre-review list next to its `validation`
(#1518, slice 1):

```bash
agent-loop workflow plan <task-id> --by <actor> --file <path> --goal <goal> \
  --pre-review-validation 'composer ci:fast' \
  --validation 'composer ci'
```

The flag is repeatable; an empty entry is refused. The Contract stores it as
`pre_review_validation` only when declared, so a Contract without it keeps its
exact bytes and behaviour. The approval card shows the pre-review commands
separately from the acceptance commands (`subject.validation_policy`).

A project may declare a default list as `contract.validation.pre_review` in
`.agent-loop/init.json`; `workflow plan` copies it, as committed at the base,
into a new Contract that passes neither `--pre-review-validation` nor
`--no-pre-review-validation`. A later revision keeps the previous revision's
list or opt-out unless one of the flags is passed. See
[Declaring a project pre-review validation default](../reference/project-aware-init.md#declaring-a-project-pre-review-validation-default).

When such a Contract is approved, the execution plan freezes both lists as
`validation_policy: {pre_review, acceptance}`. Pre-review validation (and
hardened's pre-independent validation) runs exactly the frozen pre-review list,
and `verify` needs current evidence for every frozen acceptance command, in the
approved order, executed in `verify` or reused under the existing per-command
identity receipts; a pre-review receipt only ever covers the exact command it
ran. A later Contract edit does not change what an existing plan runs or
requires.

Only such a plan has a failed-`verify` route back to `build`, in every profile,
so a repaired candidate passes the whole review chain again. Since #1528 that
route is never taken automatically: a failed validation establishes failure, not
its cause. An exit code says how a command ended, not whether the candidate, the
environment, an exported copy or a concurrent change outside the scope failed
it. Every failed `verify` of such a plan stops with `runner_failed` Attention on
the exact Run, candidate and attempt, and a human chooses:

- retry validation: `agent-loop workflow attention <task-id> --resolve <attention-id> --by <actor>`
  runs `verify` again on the unchanged candidate, for example after an
  environment fix; the candidate keeps its reviews;
- authorize one source repair: the same command with `--repair` records the
  route `repair` in the Attention resolution and resumes `build` once, with the
  failing output as `validation_failure`;
- retire the Run.

The Attention message puts the failing command, its exit code and its bounded
output tail before the consistency output, strips control characters from that
output and marks it as untrusted data. `--repair` is refused before anything is
recorded unless the pending Attention is this attempt's failed `verify` of the
current candidate and the plan declares the route. An interrupted resolution is
completed with the route it recorded; a later call with another route is refused
as stale, and a missing or invalid recorded route never grants a repair. Each
repair needs its own Attention, so one authorization covers one transition.

A repair starts only from the exact candidate whose `verify` stopped. The owner
compares the workspace (the owner checkout, or the Run's worktree named with
`--workspace`) with that candidate twice: when `--repair` is recorded, and again
when the repair's first `build` stage is handed out (`pipeline stage`,
`ExecutionGateway::prepareStage()` or `prepareStageForEnvironment()`). Edits
made while the Attention was pending refuse both with `CANDIDATE_MISMATCH`
instead of becoming part of the repair. Submitting a stage result uses
`prepareStageForSubmission()`, which never hands out work and so does not
compare.
Successful `verify` is unchanged, and a failed `verify` never completes the
pipeline. Plans without a policy keep their PASS-only `verify`, whose failure
raises Attention as before.

A Contract gets the policy only from an explicit list or from the project
default described above; there is no product default, and `quick` never sets
it. This repository declares a default, so its new Contracts carry it unless
planned with `--no-pre-review-validation`. Plans without it keep their
payload, digest, PASS-only `verify` and recovery behaviour.

`finish` reuses the full `verify` pass (#1518, slice 2). For a plan with a
frozen policy, an in-place `verify` (not an exported copy) records, for each
acceptance command it executed and that passed, the same identity receipt
pre-review validation records, and the Git-independent receipt for a command
`validation.reuse.git_independent_commands` declares at the Contract base. Each
is recorded only when the identity is the same before and after the command.
After the pipeline completed, `finish` looks up the `verify` receipt first and
then the pre-review receipt, which covers a command `verify` itself reused; the
reuse note names the stage and attempt that passed it. Every other `finish`
reuse rule is unchanged: a command after one that executed executes too, a
`finish` failure or a change outside the approved scope stops reuse, and the
snapshot is checked again. After a commit only a declared command is reused.
`verify` of a plan without a policy records no receipt, so `finish` reuses
exactly what it did before.

### Validation the host cannot run

When the host cannot run the approved checks (no disk, too little CPU, a
missing service), retiring the Run is not the delivery path (#1602). A passed
remote CI run of exactly the candidate can stand in for the deterministic
validation of the current stage:

```bash
agent-loop pipeline remote-validation <task-id> --run https://github.com/<owner>/<repo>/actions/runs/<run-id>[/attempts/<n>] --by <named-human>
```

It applies to `pre-review-validation` and `verify` (`--stage` names one; the
default is the current stage) while no Attention is pending. After a failed
`verify`, resolve its Attention as a retry first. The run is read with the
GitHub CLI (`gh api`), so the host needs `gh` with access to the repository.

Before it writes anything, the owner checks, and refuses otherwise:

- the board still wants the task;
- the run is `completed` with conclusion `success`;
- the run belongs to the repository the `origin` remote names;
- the workspace holds the accepted candidate;
- the run's head commit holds exactly that candidate on the governed base.

For the last check the commit's tree is compared after taking Loop's state root
from the base, as the candidate is formed. A commit with any other change, or on
another base, is refused with `REMOTE_VALIDATION_CANDIDATE_MISMATCH`. A commit
that is not in the local repository is refused until it is fetched.

What the owner cannot check is which commands the run executed. The named human
(`--by`, never a `standing:` actor) attests that the run covers the stage's
required commands. An immutable, content-addressed attestation below the Run's
`remote-validation/` directory records the run (repository, id, attempt,
workflow, head commit), the bound Run, plan, stage, attempt and candidate, the
commands, the human and a statement that the commands were attested, not
observed. Each command gets one `remote_validation` evidence entry naming that
record, and the stage is accepted as a pass. `verify` still runs its owner
consistency check on this host.

The import is pass-only: a run that did not pass is refused, never recorded as a
failure. `finish` takes a remote `verify` pass for each command it covers
instead of executing it, while the checkout holds the candidate and nothing
outside the scope, and also under `finish --workspace` while that worktree
holds the same candidate (#1724). The session's validation note names the run
and the human. An attestation whose content no longer matches its digest is not
reused.

A check the project leaves to external CI (`contract.validation.external_ci`,
#1974) is not part of this: a Contract that does not list it finishes without
it, and every result says that agent-loop did not verify it. See
[External CI](../reference/project-aware-init.md#external-ci).

### Remote acceptance

A project can run its acceptance suite once, in its trusted CI on the exact
reviewed candidate, instead of in `verify` on the host and again in `finish`
(#1724). It opts in with `contract.validation.remote_acceptance` in
`.agent-loop/init.json` (see
[project-aware init](../reference/project-aware-init.md#remote-acceptance)):
the trusted workflow file, the events that may trigger it, and for each
acceptance command the CI jobs and step names that run it. Without it nothing
changes.

Loop reads that declaration from the file as committed at the plan's base
commit, which no later edit can change, wherever verify needs it; the plan
stores no copy, and a pre-review list is not needed. It applies to a Contract
whose acceptance commands are exactly the keys of `covers`. For any other
Contract `verify` runs the complete acceptance list locally, as without a
declaration, and the approval card says so. A declaration that is malformed in
itself refuses the plan with `REMOTE_ACCEPTANCE_CONFIG`. The Contract approval
card shows the coverage as `subject.remote_acceptance` (and a declaration the
plan would refuse), so the approval is the human authority for the coverage.
Plans written by 0.21.35 hold a copy in `validation_policy.remote_acceptance`;
they still load unchanged, and the copy is the same declaration.

The flow is: build, pre-review validation (the focused list, or the acceptance
list when the Contract declares none), the reviews, then:

1. `pipeline run` and `pipeline submit --auto-verify` stop at `verify` instead
   of running the acceptance list. The next action is `host_work`: commit
   exactly the candidate tree with the base as its only parent, push that
   commit fast-forward, without force, to the branch the host is authorized to
   push, wait until the trusted workflow completes on it, then attach the run.
   A workflow that runs on `pull_request` only starts for an open pull request;
   the host opens one only where the project or the developer allows it.
   While the Run waits there with no pending Attention and the workspace holds
   the candidate, `commit_authority` (in `pipeline status <task-id>` and
   `pipeline status --all`) is `publish_candidate_only` with reason
   `remote_acceptance_publication`, naming the base and the candidate. It allows
   exactly that commit and that fast-forward push. It grants no other commit,
   push, pull request, merge, approval or repair; every other state keeps its
   value.
2. `agent-loop pipeline remote-validation <task-id> --run <github-actions-run-url>`
   attaches the run without `--by`.
3. `finish` reuses the attested pass for each covered command, in the owner
   checkout and under `finish --workspace` for the same candidate. The close
   gate is unchanged.

Without `--by`, the owner accepts the run only for `verify` of such a plan, and
only when all of these hold, checked before anything is written:

- the run belongs to the repository the `origin` remote names;
- its status is `completed`;
- its workflow path and event equal the frozen ones;
- the workspace holds the accepted candidate;
- the run's head commit descends from the base and holds exactly the candidate
  tree;
- the trusted workflow file is byte-identical in the base and that commit, so a
  candidate cannot change the CI that vouches for it;
- every covered job is in that run attempt (read with
  `gh api repos/<owner>/<repo>/actions/runs/<id>/attempts/<n>/jobs`), ran on
  the run's head commit and concluded `success`, and so did every named step.

It records an attestation with coverage `declared`, the observed jobs and
steps, the `.agent-loop/init.json` blob at the base the coverage came from, and
no `attested_by`, then accepts `verify` as a pass after the owner consistency
check. A run that is in progress, queued or cancelled, a covered job or step
that is missing or skipped, or `gh` failing (CI unavailable) writes nothing and
keeps the same next action. A trusted run of the exact candidate that completed
with a failed (or timed-out) covered job or step is recorded as a failed
`verify` that names the job and step, and stops at Attention like a failed
local `verify`: retry, one authorized repair, or retire. With `--by`, a named
human can still attest a run as before; without the opt-in `--by` stays
mandatory and `standing:` actors stay refused.

When CI is unavailable, `pipeline run <task-id> --local-verify` runs `verify`
locally as before.

## Review And Learning

Run `agent-loop workflow review <task-id>` to see the scoped changes against
the Contract base. For example, `Scoped lines: +2 -1 [++-]` means two lines
added and one removed. The bar scales to 24 marks. Counts cover text hunks
only, so binary changes and renames without edits contribute no lines.
Open the printed local file URL on the machine that ran the command to
inspect highlighted additions and deletions. In agent-ui, open the task's
review page. The summary and page grant no approval.

Blind-spot/process review remains separate from ordinary engineering correctness
review. Review artifacts are evidence, not approval merely because files exist.

### The review round of a standard Run

The two reviews of a new `standard` Run (`correctness-review` and
`blindspot-review`), and the reviews of a `surgical` or `standard` Run with two
or more selected reviewers, form one review round. Both review the same
validated candidate, each in its own fresh context, in any order; a host may
start them at the same time. `pipeline status` and `pipeline stage` list the
reviews that still take a result as `open_review_stages`, and
`pipeline stage <task-id> --stage <id>` and `pipeline submit <task-id> --stage <id>`
address one of them. The Run moves on only when every review of the round has
its result: to `verify` when all passed, otherwise to one rework at build, whose
prompt carries every `changes_required` submission of the round and the remarks
(observations, INFO and WARN findings) of a review that passed. The rework is
asked to fix a remark that this change causes and a small change in the approved
scope removes, and to name a reason for each one it leaves. A round with findings counts once toward the review budget. A Run whose plan was prepared
before the round existed reviews one after the other as before. The
[execution boundary](../execution-runner-boundary.md#the-review-round) has the
rules.

### What a review and a re-review are told

The prompt of a review stage names the candidate it reviews (base commit,
candidate tree, changed paths with added and removed lines), the command that
prints the complete raw diff, and the pre-review validation commands that
agent-loop ran itself and that passed on exactly this candidate. A re-review, which is
a review stage with a verdict on an earlier candidate, also gets that verdict, the
paths that changed since, and the command that prints that delta. It keeps them when
it asks a question and starts again after the answer. In the `surgical` and `standard`
profiles it reviews the delta when the earlier result is a verdict (`pass` or
`changes_required`) and the delta could be computed: each earlier finding first,
then what changed and what that can affect, and its outcome is still the verdict
on the whole candidate. In every other case, and in `hardened`, the review
instruction is unchanged. The
[execution boundary](../execution-runner-boundary.md#what-a-review-prompt-carries)
has the details.

When the exact current review is ready for acknowledgement, the ordinary front
door materializes/surfaces the deterministic developer-facing HTML workbench plus
the exact report SHA-256, verdict/findings and implementation identity through
`review_presentation`. Visibility is intentional even though the acknowledgement
itself is normally delegated after the exact task Contract has already been
approved. The returned `command_template` records the acting agent and exact
report identity. Hosts that explicitly require a second manual acknowledgement
may use the typed `WorkflowHumanDecisionService` as a stricter policy.

`review_presentation.summary` adds what that report does not hold: the result
each review stage of the Run recorded. The SHA-256 an acknowledgement binds is
the deterministic blind-spot audit's, so reviewer text is Run history outside
it. The summary carries:

- `acknowledgement`: `agent_work` (the returned `command_template` is the
  acknowledgement, the agent's step), `human_decision_pending` (the front door
  returned `decision_required`), `next_step_first` (another step comes before
  the acknowledgement), `recorded` (with `acknowledged_by`) or `not_recorded`.
- `audit_status`: the status of the deterministic blind-spot report.
- `review_stages`: every review stage of the execution plan with its latest
  accepted result (`attempt`, `outcome`, `summary`, and whether it judged the
  accepted candidate). A stage without a result has `outcome: null`, so a
  current Run with no history yet lists every planned stage that way. The list
  is empty when there is no execution state or the state on disk belongs to
  the Run of another Contract revision, and `null` when the execution plan and
  state do not match.
  `observations` holds those of every passing attempt of that stage, each with
  its attempt: a later review runs in a fresh context, so it does not clear an
  earlier observation.
- `validation`: how many commands the Contract declares, how many results were
  executed for this report rather than reused (`run`), how many passed, and how
  many of those passes reuse earlier evidence without executing again
  (`reused`; that evidence may come from `verify` in the same Run), and the
  `failed` and
  `not_run` commands by name. A command
  without a result for this Contract revision is `not_run`, never passed.
- `external_ci`: only when the Contract leaves declared checks to external CI,
  each with its command, its CI file and `verified_by_loop: false`. `validation`
  does not count them.
- `changed_files`: how many files changed against the Contract base, and which
  of them lie outside the Contract scope. A moved file counts under its old and
  its new name. A staged or committed change counts also when the working tree no
  longer shows it. Files outside the scope that were already changed when a
  `quick` task started, and are unchanged since, are not counted there: they are
  listed in `already_changed_before_task`, a key that is present only when there
  are such files. A file whose staged or committed content differs from the
  working tree stays outside the scope, and an isolated Run has no such key.
- `lines`: the same as a text block in `language`, at most `width` terminal
  columns per row; a command, a path or a word longer than a row is continued
  on the next one. Reviewer summaries and observations are model-written. The
  block labels them as stage output that agent-loop did not verify, cuts a
  summary after four rows and an observation after two, marked
  `… (+N characters)`, and lists at most five observations per stage. The data
  and the review page keep them whole. Below an audit with the status `warn` or
  `fail`, the block also names the reason of each warning or failure, at most
  five; the review page lists all findings.

`finish` in text mode prints the lines while the acknowledgement is pending and
once more when it closes the Run; while a human decision is pending they print
after the decision's brief and commands. The JSON of the closing `finish`
carries the same summary as `review_presentation.summary`, without the HTML
fields. The review page shows the same results under
"Reviewer results", before the audit findings, and says there that they are
outside the acknowledged digest. If the summary cannot be built, `summary` is
`null` and `summary_error` names the reason; text mode prints that reason in
place of the lines.

Under "Change overview" the review page draws the Run as one sequence diagram.
agent-loop derives it from the frozen execution plan and the Run's execution
history each time the page is rendered; nothing is stored for it.

- A column is a stage, in plan order.
- An arrow is one accepted stage result, in the order agent-loop accepted them.
  Its label is the outcome token. It points at the stage the plan routes that
  outcome to: the end of the plan for a final route, its own stage for an
  outcome the plan routes nowhere. A repair is an arrow back to an earlier
  column. A verdict of a [review round](#the-review-round-of-a-standard-run)
  points at the stage the Run moved to when it was accepted: the next open
  review of the round, or where the complete round led. When the review budget
  stops the Run on a round that ends with a pass, that pass points at the
  review whose finding the human decides on: the rework has not started.
- A note marks where the Run stands. While the Run waits for a human, the note
  names the Attention kind.

Reviewer summaries, observations, Attention messages and times are not in the
diagram. Like the reviewer results it is Run history outside the acknowledged
digest, and the page says so. The page shows the diagram's text version without
JavaScript and embeds the [diagram renderer](decision-explanations.md#diagram-subset)
with its license notices to draw it. A task without an accepted stage result
gets no diagram, and neither does a state the plan does not explain or a history
of more than 120 results. The rest of the page is the same then.

Learning decisions stay explicit, attributable and evidence-backed, but ordinary
post-approval disposition is likewise delegated to the acting agent. Recall
selection is not proof that guidance was useful; unused/irrelevant outcomes
remain truthful signals. Findings/proposals do not become durable project
guidance without the Learning/review boundary that owns that promotion.

Accepted risk is not ordinary closeout bookkeeping: it transfers risk ownership
and remains a genuine human decision. Material Contract supersession, changed
product intent/policy/acceptance, and destructive or irreversible choices likewise
re-enter a human authority boundary.

Hosts consume the canonical lifecycle request for review/Learning work rather
than deciding from a copied close checklist when those gates apply.

## Read-Only And Diagnostic Surfaces

These remain useful when additional inspection is needed:

```bash
vendor/bin/agent-loop workflow status <task-id> --format=json [--details]
vendor/bin/agent-loop workflow context <task-id> --format=json
vendor/bin/agent-loop workflow context <task-id> --explain --format=json
vendor/bin/agent-loop workflow scope <task-id> --format=json
vendor/bin/agent-loop workflow report <task-id> --format json
vendor/bin/agent-loop workflow report <task-id> --format card
vendor/bin/agent-loop verify --task-id=<task-id>
```

`workflow context --explain` says why the agent got its context: `guidance`,
`constraints` and `facts` are what Recall decided about, each with `reason` or
`why`, taken or not. `skipped` is what agent-loop could not read, `omitted` what
had no room. Only `recall: available` makes an empty list an answer; `outdated`
means that it was compiled for another revision of the Contract, `missing` that
nothing was compiled yet, `invalid` that it cannot be used.

`workflow scope` names in `outside` the files outside the Contract's scope that
can notice a change inside it, and per scope path what it found. The project map
is the source, so `map` says whether it is `current`, `stale`, `missing` or
`unreadable`, and `mapped` how many files it covers: a file it does not cover is
never named. `files: 0` means that the map does not know the path, for example
because the task still has to create it. `truncated` means that there can be
more. It is an observation, never a verdict on the Contract.

`--format card` is the short form of the report, to pick a task up again after a
break or in a new context: goal, Contract revision, last accepted state, latest
check and review results, and what a review that did not pass asks for. It is
derived from the report on every call; nothing stores it. `from an earlier round`
marks a result from before the latest build, a hardening that changed files, or a
recovery. A build counts also when it only disputed a finding and changed
nothing. A finding stays until
its reviewer gives a new verdict; the card never says that one is resolved.
When a person answered a question of the Run (`workflow attention --resolve`),
the result says who, and the answer stands below the question, cut when it is
long. A resolution without a text says so. The text report lists every answer of
the Run, also after its stage went on; the JSON has each in full as
`pipeline.results[].answer` (`resolved_by`, `resolved_at`, `route`, `response`).
The answer to a review round stands at the review that the Run stopped on and
names the other reviews that asked for changes in that round (`also_for`). A
damaged record is named (`pipeline.unreadable_answers`), not skipped. The card
replaces neither the stage prompt (`pipeline stage`) nor the approved
Contract. The working tree can be ahead of the last accepted state.

While a human decision is pending, `workflow status <task-id>` carries it as
`human_decision` (subject, card and brief, as `enter` and `finish` project it)
and its text view prints the brief; when the decision cannot be read,
`human_decision_error` names the reason. The command changes nothing.

They are not a second mandatory happy path beside `enter -> host work -> finish`.
Derived snapshots may provide drift/diagnostic evidence but cannot override fresh
owner authority.

### Workspace coordination view

```bash
vendor/bin/agent-loop workflow status --all [--details] [--format text|json]
```

`workflow status --all` (#1406) lists every task that an owner knows of: a
Contract, a Run, a readable Session or a card on any configured board. It puts each task in exactly one
group, from the same policy that `workflow status <task-id>` reports:

- `human_decision`: `next_action_kind` is `decision_required`; the entry carries
  the `type` and the `brief.question` of the decision. That is not enough to ask
  a human from: read the brief with `workflow status <task-id>` and explain it as
  `brief.rewrite` says. An app that shows the decisions of all tasks gets each
  whole `human_decision` (subject, card and brief) with `--details`.
- `runnable_or_repairable`: state `incomplete`, `experiment` or `ready_to_close`.
- `blocked`: state `blocked`.
- `completed`: state `complete` or `retired`.
- `unknown`: any other state, or a task that could not be projected; the entry
  carries `error`.

Each entry also shows a `title` (the card's, or the goal of the Contract when no
card is on a board; JSON only), the board card (lane, revision), its claim (actor, claimed
and expiry time, `expired`) and the task's Sessions. Claims and Sessions are
facts, not authority: the view never claims, takes over, retires or approves
anything, and a pending decision on one task does not hold back the others.
Whether an agent or host is running, and in which checkout, is not observable
from owner state, so `host_runtime` and `workspace_attribution` are `unknown`.
An owner source, board card or Session that cannot be read, or a Contract
directory whose name is not valid UTF-8, is listed in `unreadable_sources`
instead of hiding the remaining tasks; invalid bytes are shown as `\xNN`. A
task whose owner text (next action, blockers, decision) is not valid UTF-8 goes
to `unknown` with an escaped error that names `workflow status <task-id>`; the
other tasks keep their groups. Two boards that hold the same card id are
reported in `unreadable_sources`, and a task known only by a card file that
does not parse is listed as `unknown` with that failure. The command writes
nothing; apart from `observed_at` and each claim's `expired` flag, which
follows the clock, the same owner state gives the same output. It exits 0 when it produced a view
and 1 when it could not; `--expect` and `--format toon` are refused with
`--all`.

## Specialist And Recovery Surfaces

Direct `map`, `session`, `recall`, `learn`, `edit`, review and recovery commands
remain available for diagnostics, specialist work and explicit repair. Their
existence does not make them ordinary lifecycle phases.

The specialist/recovery rule is:

```text
diagnose the owner-backed failure
  -> perform one explicit repair/specialist action
  -> return to the ordinary lifecycle
```

Do not build a parallel recovery state machine beside the lifecycle kernel.
Phase F of the roadmap evaluates these specialist/recovery surfaces separately;
the ordinary-path ownership contract above is the Slice E boundary.

### Unreadable Session metadata

agent-session refuses every task-scoped Session lookup while any `session.json`
under the Sessions root is unreadable, because that Session might belong to the
task. Running the command again does not clear this, and the Session may belong
to another task whose manifest looks healthy. When `workflow plan`, `enter` or
`finish` (also `finish --finding`) fails this way, it reports
`next_action_kind: host_work` with a
`next_action` that names each unreadable metadata file (`session.unreadable`)
and the exact command to rerun. JSON output adds `unreadable_sessions` (`id`,
`path`, `metadata_path`, `reason`). Repair the file, or remove a Session only
when its work is no longer needed; Loop never repairs or deletes Session files
itself. Where `finish` reads the Run's own unreadable Session through the
manifest rather than failing, it keeps the manifest's `session.unreadable`
repair route. `finish` loads the Run-bound Session by id, so another task's
unreadable Session does not stop it before the close; building the human review
page, which lists every Session, still fails until the file is repaired. The
close verify gate also lists every Session: when it fails while Session
metadata is unreadable, `finish` names the same repair instead of
`agent-loop verify`, and its rerun is a plain `agent-loop finish <task>`, because
the acknowledgement and Learning decision it recorded stay recorded.

## Supersession And Resumability

Durable Contract and Run evidence outlive chat sessions. Session working memory
is pruneable. When durable intent changes, revise the Contract and obtain the
required authority for that revision; let `enter` reconcile old Run/Session/
Recall working state rather than manipulating those stores from host prose.

Resume from persisted lifecycle state, not from an agent's remembered phase.

### Continuing a Run under a carried approval

A revision that only carries the human approval of an open Run (a focused-test
scope extension, see [humans](humans.md)) continues that Run instead of
replacing it (#1263). `workflow plan` keeps the Run's Session open, and the next
`enter` reports `"run_transition": "continued"`: the Run keeps its id, its
Session and its execution plan, and the execution state keeps its stage,
attempt and history. `run.json` advances to the carried revision, records the
revision and source the execution plan stays bound to as `execution_anchor`,
and appends one `carried_revisions` entry naming the human approval it repeats,
the scope it added, the globs that admitted it and `new_human_approval: false`.
The plan, state, StageResults and Attention resolutions are never rewritten; a
stage bundle carries the plan's revision with the carried revision's scope and
validation. The Run directory keeps the Contract snapshot and Recall input of
the revision it left under `carried/rev-NNN/`. The manifest shows the step as
`references.run_continuation`.

The agent that carries a focused test can also pass
`--add-scope-covers <test>=<criterion number|sha256:digest>` to `workflow plan`
to say which acceptance criterion that test claims to cover. The carried
revision stores the claim in `scope_extension.coverage_claims`. A claim is the
agent's unverified assertion, not evidence or approval: the blind-spot and code
review prompts and the review stages of the execution plan quote it and ask the
reviewer to verify it. See [humans](humans.md) for what `workflow plan` refuses.

Evidence bound to the Contract revision or the implementation snapshot is
gathered again for the grown scope: the implementation snapshot, finish
validation and the review acknowledgement. A pre-review validation pass is
reused only for an identical candidate and environment identity.

`enter` refuses the carried revision, before it allocates a Session and without
changing `run.json`, when the Run was retired or closed, when the revision's
approval or carried-from revision is not the one the Run works under, when its
intent differs, when it adds a path no committed focused-test glob admits, when
an intermediate revision does not carry the same approval, or when the Run
already recorded its Learning decision. While the Run keeps its Session,
`enter` also refuses when the kept execution plan no longer fits the carried
revision: the plan is not bound to the Run, an execution profile other than the
plan's is selected for the carried revision, or a human resolution of its
pending Attention is recorded but not yet applied. `workflow plan` already runs the
same checks against the current Run, for example a recorded Learning decision
or an unapplied Attention resolution, and when one refuses it writes an ordinary
candidate that needs a human approval instead of a carried revision. `enter`
repeats the kept-plan checks under the Contract mutation lock while it
continues the Run; a refusal raised there can come after a pruned Session was
rehydrated with its own id or a done Session was reopened, leaving that Session
open without changing `run.json`, so a retry converges. A Session closed as done, for example by a host that finished or
switched, is reopened and the open Run continues in it, as a pruned Session is
rehydrated; the reopen refuses while another open Session exists for the task.
The kept-plan refusals apply to a done Session too: when the execution profile or reviewer
selection changed, `workflow plan` writes a candidate that needs `workflow approve`
instead of carrying the approval.
A revision that carries a newer human approval than the Run's, a revision with
its own approval, and a Run whose Session was dropped by an earlier `workflow
plan` are replaced as before; a replacement gets a new plan, so the kept-plan
refusals never stop it.

An Attention card reviewed before the carry pins the scope it showed: resolving
it after the continuation fails with `ATTENTION_RESOLUTION_STALE` until the card
is read again for the grown scope.

A fast-path scope baseline is re-bound to the carried revision without the paths
the carry added to the scope, so editing a carried test file is not reported as
an undeclared fast-path change.

## Core Invariants

- one semantic owner per decision;
- host guidance routes and presents, it does not re-derive lifecycle legality;
- `next_action` has one authority and `next_action_kind` states how to treat it;
- command placeholders are not human authority; `command_template` and
  `decision_required` stay distinct;
- commands advertised as canonical must advance the state they name or reach
  an explicit decision/host-work boundary (constraint
  `workflow.recovery.next-action-must-advance`);
- evidence is not authority;
- generated artifacts are not runtime-consumption proof;
- dependent unavailable capabilities do not multiply one missing prerequisite
  into several immediate blockers;
- the earliest actionable deterministic gap is surfaced before later judgment
  gaps;
- human Contract/risk/changed-intent authority is never fabricated;
- falsify a phase's completion claim before declaring it done.

The review stage uses the Recall reviewer briefing when advertised by the current compilation. So does a stage that
changes code after a build of the same Run was accepted, such as a repair or `hardening`: Recall is usually compiled before
that build, and the reviewer briefing leaves out the navigation facts, whose line numbers then no longer fit, and the full
text of the Learning precedents. The prompt names the file with the complete briefing. Older compilations use the full briefing. An invalid advertised briefing stops stage preparation.
