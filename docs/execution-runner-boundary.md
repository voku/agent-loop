# Governed external execution boundary

`agent-loop` owns workflow truth. An optional external process host such as
`voku/agent-loop-runner` may execute already-authorized stages, but it never
becomes an authority for approval, validation, review, Learning, or close.

The dependency direction is deliberately one-way:

```text
agent-loop-runner
      |
      v
  agent-loop
```

`agent-loop` does not require or invoke the runner.

## Execution profiles

An approved Contract may select `manual`, `surgical`, `standard`, or `hardened`
before its governed Run exists. No selection means `standard`.

When the Run is prepared, `agent-loop` resolves the selected first-party profile
into a versioned `ExecutionPlan` bound to the exact Run id, Contract revision and
Contract source digest. The resolved plan is persisted with the Run and is never
regenerated from a later package version. A stale profile selection or plan
binding fails closed. When the Run continues under a Contract revision that only
carries its approval (a focused-test scope extension, #1263), the plan, state,
StageResults and Attention resolutions stay bound to the revision the plan was
prepared for, recorded as the Run's `execution_anchor`. Stage bundles then carry
that revision as `contract_revision` with the carried revision's scope, and
`ExecutionBinding::$currentContractRevision` names the revision the Run is bound
to.

The first-party profiles are intentionally small:

```text
manual
  no external stages

surgical
  investigate -> build -> pre-review-validation -> review -> verify

standard
  investigate -> build -> pre-review-validation -> correctness-review + blindspot-review -> verify

hardened
  investigate -> build -> pre-review-validation -> correctness-review -> architecture-review
              -> hardening -> pre-independent-validation -> independent-verification
              -> blindspot-review -> verify
```

New surgical and standard plans run the approved Contract commands on each accepted build candidate before review. Hardened plans do the same before correctness review and again after the mutating hardening stage before independent verification. Failure returns to the corresponding mutation stage with the command output; a revised candidate is validated again. The prompt of the mutation stage says so, and asks the agent to run the checks that cover its change and to leave long ones to this run; with a separate pre-review list it also says that this run does not cover the other acceptance commands. When the same declared command failed `MAX_VALIDATION_FAILURES` (3) times in a row, or the validation stage failed `MAX_CONSECUTIVE_VALIDATION_FAILURES` (6) times in a row for any cause, the failure instead creates `validation_conflict` Attention and stops for a human (see below). Final verify still runs the consistency check itself; it re-executes a declared command unless it can reuse this Run's pre-review pass of it (see [Reusing a pre-review pass in verify](#reusing-a-pre-review-pass-in-verify)). Persisted plans retain their original stage graph, and manual has no pipeline.

The new pre-review gates check candidate identity before validation and after
each declared command. Like the existing workspace checks, these are observations
between processes: they cannot detect a temporary change that one shell command
makes and restores before it exits. They do not provide an execution sandbox.
Final `verify` retains its existing post-sequence candidate check, including for
persisted plans; it does not inherit the new per-command gate. A failed pre-review
validation returns to its mutation stage with the command and bounded output in
the repair briefing, except at the repair cap: when the same declared command failed
`MAX_VALIDATION_FAILURES` (3) times in a row, or the stage failed
`MAX_CONSECUTIVE_VALIDATION_FAILURES` (6) times in a row for any cause, it stops
with `validation_conflict` Attention instead (see [Attention](#attention)). The human
response to that Attention reaches every later prompt of the mutation stage,
including after a clarification or a further failure, until that validation
stage passes; it never crosses into another Run or Contract revision (other
answers do, as data, see [below](#what-a-new-contract-revision-hands-on)). The
bounded command output is untrusted evidence, not instructions.
`pipeline stage --format=json` reports a `pipeline run`
command template for deterministic stages; use it with the workspace that holds
the accepted candidate. Given `--workspace <path>`, or for a Run bound to its
own worktree, it reports the complete command instead (`next_action_kind:
command`), except while a remote-acceptance publication is pending: then it
names that host work, as before. At a deterministic stage it does not check
the named workspace; `pipeline run` does.

For an agent stage `pipeline stage` also says how the stage's result is
recorded: a `Result:` line directly before `Next:` in the text, and
`result_recording` in the JSON. The stage's agent ends with the completion
marker line of the prompt, and the host records exactly that result with the
`Next` command: `outcome` as `--outcome`, `summary` as `--summary`, each
`artifact_references` entry as one `--artifact`, and on a review stage each
`observations` entry as one `--observation` and each `findings` entry as one
`--finding`. `validation_references` is not passed. A deterministic stage has
neither the line nor the key.

The repair briefing retains the latest failed validation for the same candidate
if the build stage asks for human clarification and then resumes. A newer
candidate replaces that diagnostic. A review's findings stay too, see
[What the stages of a Run hand on](#what-the-stages-of-a-run-hand-on). Long command strings are identified by
Contract command order, byte length, digest, and a bounded preview; the failure
output and exit code remain available in the repair briefing.

For a separate candidate worktree, retain `--workspace <path>` when running a
deferred deterministic stage. If a validation command or another process changes
that worktree, a Runner may refuse to acquire it for the repair build because it
no longer matches the accepted candidate. The host can inspect and repair the
worktree without discarding its contents, then use `pipeline stage` and `pipeline
submit --outcome completed --context-id <id> --workspace <path>` to record the
revised build candidate. The next deterministic stage validates it again before
review. This uses the ordinary Loop stage transition; it does not automatically
repair the Runner workspace.

The first `build` is `reuse_allowed`: the context that investigated has read the
files and may go on with it. When the investigation was submitted with
`--context-id`, its transition and `pipeline status` name that context in
`context_guidance`, and `pipeline stage --context-id <id>` with the same id does
not repeat the Recall content. In another context, without the option, or when the
Run took over a new Contract revision in between, the prompt is complete. A second
attempt and a repair get no such hint, and the reviews still need a context of
their own.

Review outcomes may route back to an explicit mutation stage. Reviewer roles are
read-only by default. Independent review stages additionally declare
`context_policy=fresh_required`: the host must execute them under an observable
context identity that differs from their direct agent predecessor(s). This keeps
"read-only" and "independent context" as separate invariants. The pipeline status explains that a fresh host context is required; the host may use native delegation or an available execution consumer, and Loop does not start one. After a mutating `pipeline submit` completes and a next stage remains, its CLI transition lists changed files in the accepted candidate when Git inspection succeeds; a failure emits a warning instead. Direct `ExecutionGateway::submitStageResult` calls do not return this list. Hosts can also inspect `pipeline stage --format=json` and its `expected_artifacts` field, noting that it may be empty when inspection is unavailable. In a shared checkout this includes all changes inside the approved scope, including pre-existing changes; the list does not establish ownership. Review that list before treating the candidate as the intended task.

The deterministic
final `verify` stage remains an `agent-loop` operation rather than an LLM
claim. It runs in the workspace that holds the governed candidate (the execution
consumer passes its Run worktree; the default is the project root). Loop first
recomputes that workspace's `git-tree-v1` identity and refuses it with
`CANDIDATE_MISMATCH` unless it is the accepted candidate (whole-tree identity in
a Run worktree; scoped to the approved Contract in the owner checkout, see
[Verify in a shared checkout](#verify-in-a-shared-checkout)). It then runs the
project/Run consistency check, which emits one owner-bound `consistency` receipt
in `consistency_references` and is never `VALIDATION` evidence, and executes the
approved Contract's validation commands in that workspace (or, in a shared
checkout, on an export of it; see below), recording one
`VALIDATION` evidence per executed command. PASS requires the consistency
receipt, every declared command to exit 0, and the candidate to be unchanged
afterwards (compared as described below in a shared checkout); a failing command opens Attention. A deterministic PASS without the
consistency receipt is rejected. `finish` remains the task-level validation gate
for the work the host adopts into the checkout.

### Reusing a pre-review pass in verify

Between a passing candidate validation and `verify` only read-only review stages
run, so `verify` would execute the same commands on the same tree again. It
reuses a declared command instead when **all** of these hold, and executes it as
before otherwise:

- the latest accepted candidate-validation result of this Run
  (`pre-review-validation`, or `pre-independent-validation` in hardened plans) is
  a pass on the same candidate, Contract revision and execution plan;
- both that run and `verify` execute in place in the owner checkout: no export
  (no files outside the approved scope) and no separate candidate worktree;
- the identity receipt that the pass recorded for this command (owner evidence of
  kind `validation_identity`) equals the identity observed now. It binds:
  - the command and the whole-tree observation of the checkout;
  - the canonical real path of the checkout or worktree the command runs in, so
    a receipt never stands for another directory with the same content (a
    `Makefile` or a script may depend on where it runs);
  - every tracked file under the state root except `runs/` (board cards,
    Learning records), which the whole-tree observation resets to the base;
  - `vendor/composer/installed.json` and `node_modules/.package-lock.json`, each
    by digest or as absent;
  - the Git metadata that the whole-tree observation does not depend on: HEAD,
    the index entries, the refs and the local configuration, so a commit, a
    `git add`, a fetch or a branch update between the stages executes commands
    such as `git diff --exit-code` again;
  - the `php` that a command resolves on `PATH` from the workspace with its
    version and loaded extensions, the `node` it resolves with its version, and
    the resolved `composer` and `npm` files by digest, each or its absence.

  The pass records the receipt only when this identity is the same before and
  after the command, so a change during the command, for example another task
  editing a tracked board card, records nothing and `verify` executes.

  A part that cannot be observed makes the identity unknown, and an unknown
  identity is never reused. Receipts written before the path was bound use an
  older identity schema, so they never match and the command executes;
- every earlier command of this `verify` run was reused too. Once one command
  executes, the rest execute.

A reused command is recorded as `reused_validation` evidence of the `verify`
stage that names its receipt, never as `validation`, and the stage summary prints
`[REUSED] <command> (<stage> attempt <n> passed it on this candidate; <receipt>)`.
A command that `verify` considered but executes prints
`[OK] <command> (executed; not reused: <reason>)`, for example a missing or
unreadable identity receipt.
Stage-result acceptance checks each such reference against its receipt again and
refuses a missing, stale or mismatched one. The consistency check always runs.
`finish` reuses in the same way, after the pipeline: once this Run's execution
pipeline is complete with a `verify` PASS, `finish` records a declared command
as passed without executing it when the owner checkout still holds that exact
candidate with nothing outside the approved scope and the pre-review
`validation_identity` receipt for the command still matches the identity
observed now. The Session validation evidence then says
`reused, not executed: <stage> attempt <n> passed it on the accepted candidate
and the identity is unchanged (<receipt>)`. A Run without a `verify` result
(for example the manual profile) is never reused, and once one command
executes, the rest execute. This holds across `finish` calls too: a current pass
that `finish` itself executed on the snapshot, for example before an
interrupted `finish`, disables reuse for the commands after it. When `finish` already recorded a result other than a
pass on the current snapshot, such as a failure before `finish --revalidate`,
nothing is reused in that run: the commands execute again and their real
results are recorded.

`verify` that runs in a registered candidate worktree without an export also
records `validation_identity` receipts for its commands, when the plan has a
frozen validation policy; they bind that worktree's path. `finish --workspace`
bound to the same worktree may then reuse a command, by the rules above, but
only from the accepted `verify` attempt's receipt: never from a pre-review pass
or the Git-independent declaration. A remote run that stood in for `verify`
(see [Remote acceptance](#remote-acceptance)) is bound to the candidate tree,
not to a path, so `finish` reuses it in the owner checkout and under
`--workspace` alike while that checkout holds exactly the candidate with no
changes outside the scope. Otherwise any difference executes
the command, including another worktree or the owner checkout with the same
content, changed dependencies or tracked state-root files, a Git change, a
missing or older receipt, or a plan without a validation policy. Pre-review in a
worktree records no receipts, and reuse between pipeline stages stays in place
only.

A reused `finish` pass is recorded with `recorded_by: agent-loop.finish.reused`
and no duration. `workflow report` (text and the `reused` field of each JSON
validation row), the human review page and the close-readiness `[OK]
validation` line show it as `reused, not executed`, and its time as the time
`finish` recorded it, never as an execution. The agent-ui audit trail does not
yet distinguish it.

#### Commands declared Git-metadata-independent

The `validation_identity` receipt binds HEAD, the index entries, the refs and
the local Git configuration, so without a declaration `finish` reuses a command
only if no Git metadata changed since the pre-review pass: once the candidate is
committed (or staged, or a ref moved), every command executes. A project may
declare exact validation commands that read no Git metadata in
`.agent-loop/init.json` (see
[project-aware init](reference/project-aware-init.md#declaring-git-independent-validation-commands)):

```json
{"validation": {"reuse": {"git_independent_commands": ["composer ci"]}}}
```

The list is read only from `.agent-loop/init.json` as committed at the Contract's
base commit, never from the working tree, so a Run cannot declare its own
commands. A command matches only when it equals a listed entry after trimming;
nothing is inferred from a command's text. A missing file, invalid JSON, any key
other than `validation.reuse.git_independent_commands`, or an entry that is not
a non-empty one-line string declares no command at all. The config loader does
not read this section, so it never becomes a configuration warning that blocks
a Run.

For a listed command, the in-place candidate-validation pass also records a
second `validation_identity` receipt whose source reference is
`git-independent:<command>`. Its identity binds the command, the whole-tree
observation, the tracked state-root files, the dependency manifests, the
resolved toolchain and the local Git configuration, but not HEAD, the index
entries or the refs. Like the ordinary receipt, it is recorded only when that
identity is the same before and after the command.

When the ordinary receipt does not match, `finish` uses the Git-independent one
for a listed command only when, in addition to every condition above:

- the command is listed at the Contract base commit;
- `git rev-parse HEAD^{tree}` is the reviewed candidate's tree, so the commit
  holds exactly the candidate. A commit that also holds another file, holds
  other content, or changes a tracked file under the state root (which the
  candidate resets to the base) does not qualify;
- the index matches HEAD (`git diff-index --cached --quiet HEAD`);
- the Git-independent receipt recomputes from the checkout now, which includes
  an unchanged local Git configuration.

Otherwise the command executes as before, and
`ExecutionGateway::finishReusableValidation()` names both reasons, for example
`no matching identity receipt (MISSING_EVIDENCE); the Git-independence
declaration does not apply: the index differs from HEAD`. A command reused this
way is recorded and reported exactly like any other `finish` reuse
(`agent-loop.finish.reused`, no duration); its note reads `reused, not executed:
<stage> attempt <n> passed it on the accepted candidate and the identity is
unchanged apart from HEAD, the index and the refs, because
validation.reuse.git_independent_commands in .agent-loop/init.json as committed
at the Contract base commit declares this command Git-metadata-independent
(<receipt>)`. `verify` never uses a Git-independent receipt: it keeps the strict
Git binding for every command, listed or not, and a `git-independent:` receipt
names no declared command.

Accepted risk of the declaration: it is a human statement that Loop does not
check. If a listed command does read HEAD, the index or the refs (for example
a file enumeration based on `git ls-files`, a commit-message or `git log -1`
lint, or a changelog check against a tag), `finish` may reuse its pass although
the commit changed what the command would read. A command such as
`git diff --exit-code` is not at risk: it fails at pre-review while the
candidate is still uncommitted, so there is no pass to reuse.

Accepted residual risk: `verify` and `finish` no longer run a passed command a
second time, so they no longer act as a flakiness detector for a pass followed
by `verify` or `finish`. With `finish` reuse, the pre-review pass can be the
only execution of a command in the whole Run, and nothing bounds the time
between `verify` and `finish`: what the identity leaves out (below) can drift
in that window.
Not part of the identity: ignored and untracked files other than the two
dependency manifests (tool caches, build output, `vendor/` changes that leave
`installed.json` unchanged such as a regenerated autoloader, other vendored tool
directories), untracked files under the state root, files outside the checkout
(global tool configuration such as `~/.composer` or `~/.npmrc`, caches,
symlinked path repositories), environment variables, `php.ini` beyond the
loaded extensions, other executables a command starts, system packages, network
services and time. A receipt is written when its command passes, before the
stage result is accepted; it always records a real pass on the same tree and
identity. `npm` and `composer` are bound by the file they resolve to, not by a
version probe.

### Verify in a shared checkout

When `verify` runs in the owner checkout (the project root, not a Run
worktree), the governed candidate is the base commit overlaid with only the
approved Contract scope. Scope entries are literal paths or directory prefixes:
no globs, and `.` means the whole tree. The scoped tree must match the accepted
candidate exactly, so uncommitted work of other tasks outside the scope no longer
causes `CANDIDATE_MISMATCH`.

- If the workspace differs from the candidate outside the scope, the declared
  validation commands run against an export of the accepted candidate tree (not a
  Git worktree). The export holds the files of the accepted candidate tree only:
  no ignored or generated files such as `vendor/`, `node_modules` or `.env`, and
  no `.git`, so commands that call `git` fail there. Nothing is symlinked or
  reused from the checkout. This is a working-directory boundary, not a sandbox:
  a declared command using an absolute path or an external process can still
  mutate the shared checkout. Contracts must use trusted validation commands.
  A Contract whose validation needs dependencies must
  declare their preparation as validation commands (for example
  `composer install` before `composer ci`); a bare `composer ci` fails there. A
  declared command failing is a recorded `FAILED` stage, not a retryable
  mismatch. A failure to create the export is an error and records no stage
  result; it is an environment problem to fix before running `verify` again.
  The project/Run consistency check always runs once against the project root,
  never inside the export. Its `consistency` receipt is still required for PASS,
  but it describes the checkout, not the exported tree; only the declared
  validation commands describe the exported candidate.
- In export mode, a pre-review validation command that changes any tracked
  export file or adds a non-ignored untracked file inside the approved scope
  fails with `CANDIDATE_MISMATCH`; the export is not copied back into the
  candidate. In in-place mode, used when the checkout has no changes outside
  the approved scope, the whole candidate tree must remain unchanged after each
  pre-review command or the gate fails with `CANDIDATE_MISMATCH`. Final `verify`
  keeps its existing post-sequence behavior. Both modes prove the accepted
  candidate again after validation.
- Edits outside the scope, whether the builder's own or another task's, are not
  part of the accepted candidate, and a PASS does not cover them. That is the
  point of the scope boundary, so review the scope when approving the Contract.
- Ignored foreign files are invisible to this detection. A PASS is a statement
  about the accepted candidate, not about the shared checkout with other tasks'
  files in it: an export PASS proves the candidate in a clean tree, and an
  ignored foreign file can still influence an in-place run. The
  task-level `finish` gate is where the adopted work is checked in the checkout.
- Recovery, explicit candidate worktrees and Runner flows keep the exact
  whole-tree identity.

### Remote acceptance

A project may opt in with `contract.validation.remote_acceptance` in
`.agent-loop/init.json` (#1724; shape in
[Remote acceptance](reference/project-aware-init.md#remote-acceptance)). Loop
reads it as committed at the plan's base commit whenever `verify` needs it, with
or without a pre-review list; the Contract approval card shows it. It applies to
a Contract whose acceptance commands are exactly the covered ones; any other
Contract verifies its complete list locally, as without the opt-in (#1974).
Plans written by 0.21.35 may still hold a copy in
`validation_policy.remote_acceptance`; it is kept for their digest and not
read. Without the opt-in nothing changes: `verify` runs
locally and an attested remote run (#1602) still needs `--by <named-human>`.

For an opted-in plan, `pipeline run` and `pipeline submit --auto-verify` do not
run the acceptance list on the host. They stop at `verify` with `host_work`:
commit exactly the candidate tree with the base as its only parent, push that
commit fast-forward without force, and wait for the trusted workflow.
`commit_authority` is then `publish_candidate_only` with reason
`remote_acceptance_publication`, the base and the candidate revision, in
`pipeline status`, `status --all` and the transition output alike. It allows
that one commit and push and nothing else, only while the Run is in progress,
the stage is `verify`, no Attention is open and the checkout still holds the
candidate; any drift returns the usual `denied`.

`pipeline remote-validation <task-id> --run <url>` without `--by` then accepts
the run only when all of these hold, and otherwise refuses and writes nothing:

- the run is completed, in the plan's repository, from the frozen workflow file
  and one of the frozen events;
- its head commit's tree is exactly the candidate tree on exactly the base, and
  the checkout still holds the candidate;
- the trusted workflow file is tracked at the base and unchanged between the
  base and the run's head, so a candidate cannot edit what judges it;
- Loop reads the jobs of that exact run attempt from GitHub, every covered job
  ran on the run's head commit, and every covered job and step concluded
  `success`. A missing, skipped or cancelled job or step is a coverage gap and
  is refused.

A covered job or step that concluded `failure` or `timed_out` on the exact
candidate stops `verify` like a local failure: Loop records a `BLOCKED` verify
result naming the job and step, and the Run stops at Attention, where a human
chooses retry, one source repair or retire. A pass records a
declared attestation (`coverage: declared`, `attested_by: null`) with the
observed jobs and the config blob at the base, and `remote_validation` evidence
per covered command; `finish` reuses it as described above. A named human can
still attest with `--by`. When CI is unavailable,
`pipeline run <task-id> --local-verify` runs the acceptance list on the host.

## Typed consumer API

External process hosts consume `voku\AgentLoop\Execution\ExecutionGateway`.
They do not read `.agent-loop/**` directly and do not parse human CLI output.

The host-neutral flow remains:

```text
projection(task)
    -> prepareStage(task, stage)
    -> execute candidate work outside agent-loop
    -> submitStageResult(result)
    -> accepted transition | Attention | rejection
```

When the final stage prompt genuinely benefits from current host/runtime facts,
the runner may use a bounded two-step flow instead:

```text
projection(task)
    -> prepareStage(task, stage)              # governed host-neutral bundle
    -> observe the selected current host
    -> prepareStageForEnvironment(task, stage, observation)
    -> execute the finalized current prompt
    -> submitStageResult(result)
```

`StageExecutionBundle` contains the exact Run/Contract/plan/stage binding,
mutation permission, allowed scope, required validation, candidate revision,
Contract and Recall evidence references, previous accepted handoff, legal
outcomes, and a bounded prompt prepared by `agent-loop`.

Recall remains derived context. Map remains navigation. Neither becomes approval
or validation authority merely because it appears in a bundle.

The prompt carries the Recall briefing as untrusted project data, inside a
Markdown fence that is longer than any run of backticks in it. A heading or a
completion marker line in the briefing therefore stays visibly part of it. The
fence only marks where the briefing starts and ends. It does not protect against
prompt injection: a model can still follow an instruction inside it. A task with
a ready execution contract gets that contract instead, as instructions and
without a fence.

## Bounded execution-environment observation

`ExecutionEnvironmentObservation` is optional runtime evidence, not a second
workflow contract. It is bound to the exact task, Run, Contract revision,
execution-plan digest, stage, attempt, and candidate revision. A stale binding is
rejected before a prompt is finalized.

The observation shape is deliberately narrow:

- one bounded host id;
- at most 16 typed tool availability records;
- an optional single-line bounded tool version only when that tool is available;
- optional network availability;
- optional remote-write availability.

It has no field for arbitrary environment variables, binary paths, credentials,
tokens, free-form host metadata, task scope, acceptance policy, or workflow
decisions. The observation is not persisted as durable task memory by this API.
Its digest may be exposed on the finalized `StageExecutionBundle` for lineage.

`prepareStage()` remains the normal host-neutral path and adds no environment
ceremony. `prepareStageForEnvironment()` is only for agent stages where a caller
has a current bounded observation. Deterministic stages remain host-independent
and reject an environment observation.

Current environment facts may inform execution wording, but they cannot widen
scope, approve a Contract, resolve Attention, change accepted outcomes, select a
workflow stage, or bypass validation. Missing facts remain unknown. The caller
must not invent capabilities or convert host configuration into task policy.

## Stage result, context lineage, and exact-once acceptance

A host returns a `StageResult` with a caller-stable `submission_id`, exact
Run/Contract/plan/stage/attempt binding, candidate revision, outcome and evidence
references. Agent stages participating in an independent-review boundary also
carry one bounded opaque `context_id`. It identifies the host execution context;
it is not a transcript, model identity, credential, or authority claim.

For `fresh_required` stages, agent-loop fails closed unless the current
`context_id` differs from each direct agent predecessor. A predecessor whose
result is needed to prove that comparison must therefore also report its context
id. The host/runner still owns *how* it creates a new session/subagent/process;
agent-loop owns only the stage invariant and its lineage check. Projected
subagent files are not evidence that this runtime separation happened.

`agent-loop` validates the result against current owner state before any
transition is accepted. An exit code or model statement is not a passed gate.

A review stage may also return typed `findings` in Recall's `BlindSpotFinding`
shape: `{"id","severity":"INFO|WARN|FAIL","message","evidence":["<path>:<line>"]}`,
as `pipeline submit --finding '<json>'` or the completion marker's `findings`
list. `StageResult` refuses a malformed finding (unknown keys, unknown severity,
duplicate id, unbounded text); the owner authority refuses one on a non-review
stage, on an outcome other than `pass` or `changes_required`, and a `FAIL`
finding on `pass`. INFO and WARN findings are non-blocking and count as review
observations for the Learning gate, also on `changes_required`: the rework
resolves the FAIL findings, and a re-review of the same stage gets the earlier
result back as data (see "What a review prompt carries" below). After
`changes_required` the repair stage, and a re-review of a disputed finding, get
the findings with the summary, the `FAIL` ones first, within a byte budget: the
first finding that does not fit is shortened and marked `truncated`, the rest are
counted as omitted. The repair stage also gets the observations and the INFO and
WARN findings of every review that passed the same candidate. The prompt asks
it to decide on each of these remarks: fix what this diff causes and a small
change inside the approved scope removes, and give a short reason for every
other one in its summary. A repair that only disputes the blocking findings
leaves the candidate unchanged, so it fixes no remark; if the finding is upheld,
the next repair gets the remarks of the reviews that passed once more, and an INFO
or WARN finding of the rejecting review only when its re-review records it again.
Plain `observations` strings stay
accepted with `pass` only; next to a blocking finding a remark is an INFO or WARN
finding. State written before typed findings existed reads as having none.

### The review round

In a new `standard` plan the two reviews form one review round (`+` above): both
review the same validated candidate, each in its own fresh context, and a host
may run them at the same time. The same holds for a `surgical` or `standard`
plan built from a `review.reviewers` selection of two or more reviewers. A plan
with one reviewer, `hardened`, and a review stage appended for a required
reviewer are not part of a round. A plan prepared before the round existed keeps
its stages, its digest and its one-after-the-other order: a round stage is
marked `review_round: true` in the stored plan, and only such a plan has a
round.

- **Which results belong to the round.** The `pass` and `changes_required`
  results of round stages accepted after the latest result of any other stage,
  which before a round is always the candidate validation. A verdict from before
  that validation does not count, also when a disputed rework kept the same
  candidate: every round stage is then open again.
- **Any order.** While the round is open, `pipeline stage --stage <id>` prepares
  and `pipeline submit --stage <id>` records any round stage that has no verdict
  in the round yet. Without `--stage` both address the current stage, which is
  the first open round stage in plan order. A second result for a stage that has
  its verdict, and a result for a stage outside the round, are refused. Results
  are accepted one at a time under the execution-state lock.
- **Where the round leads.** Only a complete round moves the Run: to the stage
  after the round when every verdict is `pass`, to one rework at build when at
  least one is `changes_required`. Build is never current while a round stage is
  open, so a host cannot start the rework on half of the findings.
- **What the rework receives.** Every `changes_required` submission of the
  round, each as its own `<review-finding-json>` block with its stage id, and the
  remarks of each review that passed the same candidate, each as its own
  `<review-remarks-json>` block. The rule against an unchanged rework applies when any `changes_required` of
  the round rejected the candidate, also when the round's last result was a
  pass.
- **Independence.** A round stage's result is refused when its context id is the
  one a sibling's verdict of the same round or a mutating stage was submitted
  with, and the close gate refuses a Run whose round verdicts share a context
  id.
- **Human decisions.** A `blocked`, `needs_clarification` or `failed` result of
  a round stage opens Attention as for any stage. While Attention is pending, no
  round result is accepted; resolving it resumes the first round stage without a
  verdict. A human answer goes to the stage that asked and stays with it until
  that stage returns its next result, also when another stage of the round asks
  in between or `pipeline recover` reopens build; later stages still get it as an
  answered stop (see below). The review budget counts a
  round once (see below).

`pipeline status` and `pipeline stage` name the round stages that still take a
result in `open_review_stages` and, while more than one is open, add one
`review_round_guidance` line. Neither key is present when no round is open. The
text format prints the same as an `Open reviews:` and a `Review round:` line
before `Next:`. The prompt of a round stage names each other review of the round
with its lens (`Review round: <stage-id> reviews this same candidate separately,
with the <reviewer> lens: …`) and asks the reviewer not to repeat that review's checks; a
blocking defect outside the own lens is still reported.

### What the stages of a Run hand on

The approved Contract, the validation commands and the Recall briefing (or the
execution contract that replaces it) are in the prompt of every agent stage. The
rest grows with the Run. The table is about one Run; a Run of a later Contract
revision also gets [what the earlier ones knew](#what-a-new-contract-revision-hands-on):

| Stage | Gets from earlier stages | Adds for later ones |
| --- | --- | --- |
| `investigate` | nothing | its summary |
| `build`, first time | the summary of the investigation | its summary |
| a review | the candidate, the passed pre-review checks, its own earlier result and answered stops, and a repair's summary only when that repair disputes its finding | its verdict, findings and remarks |
| `build` as a repair | the findings and remarks of the reviews or the failed command, the summaries of the investigation and of every build | its summary |
| `hardening` (only `hardened`) | the summaries of the investigation and of every build, and on a repair the findings or the failed command | its summary, which later builds get too |

A repair that ends with `needs_clarification`, `blocked` or `failed` is not over:
its next attempt gets the findings and remarks it was started for again, also
after several such stops in a row, next to the human answer. It gets none of them
once such a stop registered another candidate, or once `pipeline recover` reopened
`build` for a changed workspace.

Until a build completes, such a reopened `build` is told that it was reopened, with
the changed files, the `git diff` command for the change and what the reviews that
passed the earlier candidate remarked, marked as from before the change.
agent-loop does not know why the files changed and does not guess. No blocking
finding on the earlier candidate comes back.

When a repair completes and its validation fails, no review has judged the
findings again. The next attempt gets the failed command and, as
`<open-review-finding-json>`, the findings of that round with its remarks, also
after several failed tries. They are named as findings on the candidate that the
review rejected, with the command that shows what the tries since then changed.

After an exhausted review budget
the finding that the human answer is bound to has a block of its own,
`<ruled-review-finding-json>`; the other findings of its round and the remarks
stand beside it. That block and the remarks also stay when the repair disputes
the finding and the validation of the unchanged candidate then fails.

A `build` or `hardening` stage gets the summaries as untrusted data, oldest
first, each in its own `<stage-notes-json>` block with stage, attempt and whether
it belongs to the current candidate; in a `build` reopened by `pipeline recover`
that is the one that the workspace held then, until a stop registers another. One summary takes at most 4 KB of escaped
JSON and is cut at its end, which is marked; all together take at most 16 KB, and
the prompt says how many of the oldest are left out. Only `completed` results
count, and one submitted without a summary passes on nothing. agent-loop does not
check what a summary says, so the prompt asks the stage to check a statement
against the code before it relies on it. Apart from a dispute, a review does not
get these summaries: it judges the candidate, not the builder's explanation of it.

When a person answers a stop of the Run, the report of the stopped stage and the
answer go to every later `investigate`, `build` and `hardening` stage, each pair
in an `<answered-stop-json>` block, in the order in which they were answered. That
holds for a stage that ended with `needs_clarification`, `blocked` or `failed`,
for a failed validation and for an exhausted review budget; when several reviews
of that round rejected, the block lists all of them in the order of the question. A stop of an agent stage that
got no answer is passed on until that stage returns a result that is no stop. A
review gets only the stops it had a part in, and of them only its own report; when
the answer decided on several findings, the block says which one it was, for
example `2 of 2`.

An answer that is due now stands once in the prompt, in full: in the section
`Human response to execution Attention` or `Pending human response for ...`. Its
block then has `human_answer_above` with the heading of that section in place of
`human_answer` and `human_answer_truncated`; when several sections have the same
heading, it also says which one, counted from the top, for example `(2 of 2)`.
The recorded decision links the two, not the text, so the same answer to two
questions stays with both. Once the answer is no longer due, the block has its text.

Report and answer take at most 4 KB of escaped JSON each in a block and are marked
when cut; the blocks are kept to 16 KB in all. When that is not enough, first the
older stops without an answer are left out, then the reports are cut to 512 bytes,
then the oldest answers are left out; the prompt gives both numbers. The newest
stop and every stop whose answer is due now stay. An answer whose file
cannot be read is named in the prompt and stops the Run only while it is the one
that the next stage waits for.

### What a new Contract revision hands on

A revision that needs its own approval starts a new Run (one that
[continues the Run](workflow/lifecycle.md) under a carried approval does not), and
its state starts empty: no passed check and no passed review is carried over, and
every stage runs again. What the replaced Runs knew stays in the archive
(`runs/.history/`). Every agent stage of the new Run gets the part that concerns it
in one section, read from those records each time and stored nowhere else:

| Entry | Who gets it | Until |
| --- | --- | --- |
| `<earlier-finding-json>`: the last `changes_required` of a review | `investigate`, `build`, `hardening` and the review of the same name; the first review when this Run has none of that name | that review gives a verdict in this or another later Run |
| `<earlier-remarks-json>`: the findings and observations of a review that passed | `investigate`, `build`, `hardening` | the same |
| `<earlier-stop-json>`: a question or blocker of an agent stage, or a used-up review budget that a person answered, with the answer | `investigate`, `build`, `hardening`; a review only those of reviews, as for a finding | with an answer: the end of the Run; without one: that stage, or `build` when this Run does not have it, returns a result that is no stop |
| `<earlier-notes-json>`: the summary of every investigation, and the last one of each stage that changes code | `investigate`, `build`, `hardening` | the end of the Run |

Each entry names its Contract revision, Run, stage and attempt; an answer also
names who gave it and when. The others also name the candidate tree they are
about, so that `git diff <candidate_tree> -- <file>` shows what differs now, and
whether that Run changed the code afterwards. The section says which Contract
fields changed since. Summaries and findings are untrusted data. The stage is
asked to check each entry against the approved Contract and the current code
first, and to keep to an answer that still fits: the newest stands first and
replaces an older one, and an answer given in this Run replaces both. An answer to
a failed validation is not among them, because it speaks about that candidate
only. A Run without a pipeline, such as one of `quick`, leaves nothing here.

One text takes at most 4 KB of escaped JSON. The findings with the remarks, the
stops, and the notes are each kept to 16 KB; the oldest are left out first, and the
prompt says how many, and how many of them were findings or had an answer. A record that cannot be
read is named and does not stop the Run.

### What a review prompt carries

A review stage here is a read-only agent stage after the build. Its prompt
names the candidate: the base commit, the candidate tree, each changed path
with its added and removed lines, and the `git diff <base> <tree>` command for
the complete raw diff. When `pre-review-validation` or
`pre-independent-validation` passed on exactly this candidate and agent-loop ran
its commands itself, the prompt lists the commands that passed. In `surgical`
and `standard` it adds that the reviewer runs one of them again only to settle a
doubt it names. A pass imported from a remote run is not listed: agent-loop did
not observe which commands that run executed.

A re-review is a review stage whose last verdict (`pass` or `changes_required`) in
this Run and execution plan is on another candidate. A stop (`needs_clarification`,
`blocked` or `failed`) is no verdict: when a re-review asks a question, its next
attempt still gets the verdict from before, and the question with its answer as an
answered stop. Only a stage without any verdict has its latest accepted result in
that place. The prompt carries the result as untrusted data (attempt, outcome, candidate, summary, typed findings and
observations, each within a byte budget, with a cut marked or counted), the paths
that differ between the two candidates and the `git diff` command for that
delta. In `surgical` and `standard`, when that earlier result is a verdict and the
delta could be computed, the reviewer is asked to judge each earlier finding first, then the delta and what it can
affect; the outcome is still the verdict on the whole candidate. Without a
verdict, without a computable delta, and in `hardened`, the instruction to review the complete raw
diff is unchanged and the earlier result is still carried as data. A candidate
that cannot be inspected, and a delta that cannot be computed, are named as such
without a command.

A disputed finding and its rebuttal reach the review also when the repair asked a
question before it disputed, then with that question and the answer. The review
also gets its finding back when the repair tried another candidate, failed the
validation and went back to the rejected one; without a rebuttal and without
an answer of a person the prompt says that the finding is still open. What a person answered to the repair or to its
failed validation stands beside it. Both stay in the prompt while the review only
stops. They are left out once the review gives a verdict, and when a person
decided about the findings of that round (an exhausted review budget).

These lines are facts for the reviewer. The accepted outcomes, the context
separation and the rule that a `pass` cites every changed file are unchanged.

The `submission_id` is the idempotency key across the critical restart window:
if `agent-loop` accepted a result but the external runner crashed before updating
its own runtime record, submitting the exact same result again returns the
already-accepted projection. Reusing the id with different content is rejected.

## Handoffs

An accepted non-terminal transition produces a versioned `HandoffEnvelope`
bound to task, Run, Contract revision, execution-plan digest, source stage,
target stage, candidate revision, artifact references and validation references.

This is distinct from `workflow handoff`:

- `workflow handoff` compiles bounded candidate context for a later human/agent
  session and requires re-grounding;
- `HandoffEnvelope` records an accepted governed stage-to-stage transition.

## Attention

`BLOCKED` and `NEEDS_CLARIFICATION` results, and `FAILED` results without an
ordinary mutating recovery route, create typed pending Attention and leave the
current stage bound to its current candidate. A failed pre-review validation is
an ordinary transition back to its mutation stage and does not create Attention,
except that `validation_conflict` Attention is created when the same declared
command failed `MAX_VALIDATION_FAILURES` (3) times in a row, or the stage failed
`MAX_CONSECUTIVE_VALIDATION_FAILURES` (6) times in a row for any cause, so a
repair that does not converge stops for a human instead of looping. A pass ends the count.
The declared command a failure stopped at (its failure signature; empty for a
run that could not complete) is read once, when the failure is accepted, and
kept on that history entry as `failure_signature`. The same-command count
compares only these recorded signatures, so evidence that is damaged or removed
later cannot change it (#1586). A signature that is unknown, because the
evidence could not be read at acceptance or the entry was written before
signatures were recorded, matches no other: it ends the same-command count, and
only the bound for any cause still applies to it. Both bounds count every
failure of the streak, also across a resolved `validation_conflict`, and each
fires at its own multiple: after the same-command bound stopped at the third
failure, three further failures of changing commands reach the sixth failure
and stop again through the bound for any cause.
Resolving it resumes the mutation stage with the validation feedback and the
human response.
Resolving pending Attention starts a new attempt of its routed stage.

A review that requests changes once too often (every Nth `CHANGES_REQUIRED`
of the Run, where N is the plan's review budget) creates
`review_changes_required` Attention instead of returning to build on its own.
A [review round](#the-review-round) with one or more `CHANGES_REQUIRED` counts
once, and its Attention opens when the round's last result is accepted, bound to
the round's latest `CHANGES_REQUIRED`. When more than one review of the round
asked for changes, the Attention message names each of them as
`<stage-id>: <summary>` in plan order, one line each after its opening
sentence, and the decision brief starts every finding on a row of its own and
cuts each one separately, so a long finding hides no other. The message holds
only the summaries. The typed `FAIL` findings of every review that asked for
changes in that round are in `human_decision.subject.blocking_findings`
(`stage_id`, `id`, `severity`, `message`, `evidence`), untrusted like the
message. The brief and the decision page quote them below it, at most 8 per
review and cut like in `workflow report <task-id> --format card`, which the
choice `Inspect first` names here.
The budget defaults to `MAX_REVIEW_ROUNDS` (3). A project may set
`review.attention_every_changes_required` in `.agent-loop/init.json` to an
integer from 1 to 10; it is read from the config as committed at the Contract
base commit, shown on the approval card, and frozen in the execution plan as
`review_policy.attention_every_changes_required` when the plan is prepared, so
later config changes never alter an existing or recovered Run. A plan without
that field uses 3 and keeps its earlier bytes and digest. An invalid committed
value refuses plan preparation with `REVIEW_POLICY_INVALID`. No value disables
the stop: exhausting the budget always needs a human decision. Resolving it follows the review's own
changes-required route, normally build, with its next attempt, so a fix made
after the Attention becomes the next candidate. The capped review's findings
are that stage's prior handoff. The human response reaches the resumed mutation
stage and the next attempt of the review that raised Attention. If other reviews
sit between them, those reviewers do not receive the response, unless they
rejected in the same round (see above). Deterministic
validation and repair retries keep it bound until that review runs. If the
repair build asks a separate clarification, its new human response and the still
pending review response both appear on the resumed build and target review.
The accepted result from that target-review attempt consumes the routed
response, which then remains only as an answered stop (see above); any subsequent Attention has its own human decision.
Existing execution-state files without routed-response ids remain readable. If
such a Run's repair build opens another Attention, the owner restores the prior
review response only when the persisted review result, attempt, plan binding,
and changes-required route all match.

A project may also select and order the reviewers of surgical and standard
plans with `review.reviewers` in `.agent-loop/init.json`: an ordered,
non-empty list of `ReviewerCatalog` ids (`correctness`, `blindspot`,
`architecture`, `security`, `performance`, `error-handling`, `simplicity`,
`type-safety`, `independent-verification`, `simulated-user`). It is
read from the config committed at the Contract base commit and compiled into
the plan's stages: after pre-review validation, one read-only,
`fresh_required` review stage per reviewer in the listed order, each returning
to build on `CHANGES_REQUIRED`, the last passing to verify; two or more selected
reviewers form one [review round](#the-review-round). The plan freezes
the selection as `review_policy.reviewers` and is refused on load if it does not
name exactly its review stages in order. Absent keeps the profile's reviewers;
an empty list, unknown or duplicate reviewers refuse plan preparation with
`REVIEW_POLICY_INVALID`.
Hardened keeps its fixed chain; manual neither freezes nor is refused for an invalid budget or reviewer list, but reads the section's shape and `review.required_reviewers` (below). Every review
stage the reviewer catalog defines names its lens and the skill that carries it
in its stage prompt, with or without a reviewer selection; this covers the
standard and hardened chains' correctness, architecture and blindspot stages.
A stage outside the catalog gets no lens line.

`error-handling`, `simplicity` and `type-safety` use the shipped
`code-review-error-handling`, `code-review-simplicity` and
`code-review-type-safety` lenses. Their focus line only activates the
perspective; the skill carries the guidance. Each may be required, and each
submits `changes_required` only for a Contract defect, recording style or
preference points as non-blocking.

`simulated-user` runs only when `review.reviewers` names it; installing its
`simulated-user-testing` skill (a default voku/agent-skills export) does not
select it. It is advisory, so `review.required_reviewers` refuses it with
`REVIEW_POLICY_INVALID` and `setup wizard` does not offer it as required. Its stage is read-only like every
reviewer: the capabilities `inspect`, `review` and `verify` describe the lens and
grant no execution authority. The prompt asks for a goal-only brief pursued
through the software's public interfaces (CLI, API or browser) in an isolated
environment with synthetic data, without changing the candidate. A host that
cannot run or reach the software, or a simulation that stays inconclusive,
submits `blocked`, never `pass`: Runner's headless Claude adapter, for example,
gives read-only stages no command permissions. Its lens overrides the general read-only note that
being unable to run something is no reason to block. Only a Contract defect
submits `changes_required`; advisory usability notes are observations of a
`pass`. A `blocked` result opens Attention for a human; on a host that can never
run the software it blocks again on every retry, so select simulated-user only
where the host can exercise the software, or drop it with a Contract revision. Findings are LLM-simulated; they do not replace acceptance
validation or establish real human usability.

`review.required_reviewers` names reviewers that every surgical, standard or
hardened plan must run on its final candidate. One resolver,
`EffectiveReviewPolicy`, applies the precedence preset, then the committed
policy, then the authorized task override recorded with the profile selection
(`workflow execution-profile <task> --profile surgical|standard --reviewers
a,b --by <actor>`), and the plan freezes the result as
`review_policy.required_reviewers`. A required reviewer missing from the
compiled chain after its last mutating stage is appended before verify, as a
read-only `fresh_required` stage (hardened's pre-hardening `correctness-review`
does not count; a required correctness review runs again as
`correctness-review-final`). The close gate already binds every review stage
after the last mutation to the final candidate, so these stages reuse that
binding. While any required reviewer is set, manual is refused, a reviewer
list or task override that omits one is refused with `REVIEW_POLICY_REQUIRED`
naming it, and an unreadable section or an unknown or unavailable required
reviewer refuses every profile, manual included, with `REVIEW_POLICY_INVALID`.
A plan whose required reviewers do not all review its final candidate is
refused on load. A required reviewer's stage prompt names its lens and skill,
like every catalog review stage. A task reviewer override binds to its
Contract revision like the profile: it is not carried to a superseding
revision, and a carried revision whose compiled stages differ from the open
Run's plan is refused at continuation. `quick` checks the policy before it
creates its Contract. `workflow execution-profile` prints the review stages,
required reviewers and budget after a selection; its query form reports the
plan of a Run of the current revision once one exists, and exits 1 with the
diagnostic while the committed policy is invalid or the plan is refused on load,
and the pre-Run manifest's
`execution_plan` reports the same stages.

A candidate workspace may hold commits on top of the governed base: the
candidate is the workspace's files laid over the base, so committed and
uncommitted work are the same candidate. A HEAD that does not descend from the
base is refused with `STALE_CANDIDATE`.

An external runner may surface or request Attention, but it cannot resolve a
human-owned decision by guessing.

## State ownership

Only `ProjectLayout` spells repository-local state paths. The durable profile
selection lives with Contract-owned state; the resolved execution plan and
accepted execution state live under the current governed Run.

Runner-private process state, logs, worktrees and provider configuration do not
belong in `agent-loop` and must stay in the runner package/project namespace.
The one worktree Loop itself creates is the isolated Run's own worktree
(`contract.workspace: "isolated"`, #1724): `enter` registers it at the Contract
base next to the owner checkout and the execution plan binds its path. When Loop
runs in a linked worktree that a Runner or host already created, it creates no
nested or competing one.
Environment observations are transient dispatch evidence and do not move those
runner-owned details into Loop persistence.

## Non-goals

This boundary does not add process launching, provider/model selection, tmux,
parallel mutation, Git push/merge, a dashboard, another Session store, another
Kanban, transcript-derived workflow state, a general-purpose DAG engine, or an
environment snapshot store to `agent-loop`. The isolated Run worktree is no such
store: it is a plain registered worktree whose path the execution plan binds, and
removing it stays host work.

The guiding invariant is simple: an external runner may execute work and report
bounded current host facts, but only `agent-loop` can compile those facts into
its governed stage prompt and accept resulting work as a governed transition.
