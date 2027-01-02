# Real-issue acceptance

Proving that a capability exists is not proving that it helped somebody fix a
real problem. Self-shape and release-set dogfood keep lifecycle, packaging and
deterministic invariants honest, but a synthetic task tends to confirm exactly
the behavior it was written beside.

Real-issue acceptance answers the harsher question:

> Given a real issue *before the fix is known*, did the installed workflow find
> the useful project context, construct a project-specific execution contract,
> expose missing evidence, and reach a verified fix without inventing work?

This document defines the acceptance model. It does not define a second
lifecycle: every artifact below is written by the governed workflow that
already exists in `resources/skills/agent-loop-workflow/SKILL.md`.

## Three evidence planes

A run has three different kinds of evidence, and they must stay distinguishable.

| Plane | Question it answers | Tool | Installed as |
|---|---|---|---|
| Structure | what code exists, where it is, what calls it | `voku/agent-map` | runtime dependency of `agent-loop` |
| Intent | why the selected code is constrained: architecture rules, owners, refs, proof metadata | `voku/itp-context` | development dependency of `agent-loop`; optional in consumers |
| Candidate quality | whether the candidate introduced explainable low-quality patterns | `voku/slop-scan` | external tool |

The planes complement each other and none of them substitutes for another:

- `agent-map` reports structural facts. A structural fact is not an intent.
- `itp-context` reports declared architecture intent. **A rule is guidance
  evidence, not proof that current source complies with it.**
- `slop-scan` is a deterministic heuristic scanner over the candidate. It is
  deliberately downstream of implementation, and **a heuristic finding is not
  automatically a correctness failure.**

`itp-context` validates this repository's architecture rules. The rule enum
`ArchitectureRules` lives in `tools/Context/` and is loaded through
`autoload-dev`; source files may carry a small number of `#[Rule]` annotations
that point to those repository-owned definitions. A passing `context:validate`
establishes that the rule definitions are valid, **not** that an acting agent
received source-targeted intent before an edit. An installed consumer does not
receive this repository's dev enum and should use its own annotated source and
rule definitions when it needs per-symbol context. `voku/slop-scan` stays an
isolated external tool.

The project's `composer phpstan` command uses `voku/phpstan-agent-format` with
`agentFormat.itpContext: true`. Its notices are repair context for PHPStan
diagnostics in annotated files; a green PHPStan run emits none. For pre-edit
intent, use `itp-context-summarize` on the relevant symbol even when PHPStan is
green. These outputs are advisory context, not evidence that an implementation
is correct or that an agent followed a rule.

`itp-context` is designed for a small number of high-signal annotations. Coating
a repository in attributes to raise a coverage number produces noise, not
context.

## Installation boundary

Neither `itp-context` nor `slop-scan` is a production dependency of
`voku/agent-loop`. The former is in `require-dev` for this repository's
architecture validation; the latter is installed as an isolated tool. A consumer
dogfood run must not add either to the consumer's runtime dependencies merely to
obtain evidence.

Older slop-scan releases conflicted with agent-map's parser dependency. That
constraint conflict is resolved in current slop-scan releases, so isolation is
no longer a Composer workaround. It remains the intentional evidence boundary:

- do not raise the supported PHP version of the library under test — both tools
  require PHP 8.3+, and a package like `simple-mysqli` still advertises PHP 7;
- do not leak agent tooling into the dependency tree of the package's consumers;
- pin each tool independently, so a run's evidence names one tool version.

So the shape below stays, with one isolated tool project per tool in the
repository under test:

```text
tools/
├── itp-context/
│   ├── composer.json     # voku/itp-context
│   └── composer.lock     # pinned: which version produced this run's evidence
└── slop-scan/
    ├── composer.json     # voku/slop-scan alone, or a pinned slop-scan PHAR
    └── composer.lock
```

`init sync-tools` writes exactly that layout from package-owned templates in
`resources/tools/`:

```bash
vendor/bin/agent-loop init sync-tools
composer install --working-dir=tools/itp-context
composer install --working-dir=tools/slop-scan
vendor/bin/agent-loop init tools --refresh
```

It writes project files and never runs Composer: resolving dependencies reaches
the network and picks versions, which belongs to the operator who can see the
result. An unmanaged tool project already in the target is refused rather than
overwritten, with `--force` and `--adopt-existing` as the explicit ways through.

This repository installs both that way, so the pattern is executed rather than
described. A repository that needs `agent-loop` itself as development tooling
adds `tools/agent-loop/` beside them, and `itp-context` may share that project
because their constraints do not conflict.

Commit the lock files and ignore the vendor directories: the lock is the
evidence of which tool version produced a finding.

Pin `config.platform.php` in each tool project to the **lowest** PHP the
repository under test supports. A lock is resolved on one machine and installed
on every other one: without the pin, Composer locks whatever the author's PHP
allows, and a lock generated on 8.4 here pulled `symfony/string` 8.1, which
requires PHP >= 8.4.1. CI on 8.3 then could not install the tool at all — the
tooling became unusable on the version the package itself supports.

Both tools require PHP 8.3+. Isolation is what keeps that requirement off a
library that still advertises PHP 7 support, and keeps agent tooling out of the
dependency tree of the package's own consumers. Keep the tool projects out of
release archives:

```gitattributes
/tools/agent-loop export-ignore
/tools/slop-scan export-ignore
```

See `docs/compact-layout.md` for the same boundary applied to workflow state.

Binaries therefore live in the tool project, not in the repository's own
`vendor/`. A repository that already depends on one of these packages directly
uses its own `vendor/bin/` instead. Ask `init tools` for the path that exists
rather than assuming one.

`voku/slop-scan` still has one Composer-install wrinkle: its published bin
resolves the autoloader as `__DIR__ . '/../vendor/autoload.php'`, which exists
in a standalone checkout but not below `vendor/voku/slop-scan/bin/`.
`tools/slop-scan/slop-scan.php` therefore remains the tiny local runner around
the installed library and should be deleted once the package bin honors
Composer's published autoload location.

The isolated project tracks released slop-scan versions normally. Keep its
committed lock current: the lock identifies the exact scanner that produced the
candidate-quality evidence.

## Candidate pre-screen

Before installing anything, record the answer to each hard condition:

```text
REAL_ISSUE
NO_EXISTING_IMPLEMENTATION
CURRENTLY_REPRODUCIBLE
ACTIONABLE_DELTA_REMAINS
```

When the run replays a historical issue to evaluate discovery, also record:

```text
FIX_NOT_ALREADY_FULLY_DISCLOSED
```

Any hard condition that fails stops the run there. A stopped pre-screen is a
valid result and costs nothing; a run that continues past a failed condition
produces evidence about a problem that was not the stated problem.

## Freeze

Persist before any production mutation:

- issue URL/number and the issue body or a faithful digest;
- base commit SHA;
- dependency and tool versions, including any optional evidence tools actually used;
- runtime versions;
- the project gates that are expected to pass;
- the baseline reproduction.

For an acceptance replay, check out the exact Git commit and inject that
checkout as a Composer `path` repository, then archive the generated
`composer.lock`. `dev-branch#SHA` is not immutable evidence: Composer resolves
metadata against moving branch state even when the source SHA is pinned.

## Tool capability discovery

`init tools` probes all three planes and caches the result:

```bash
vendor/bin/agent-loop init tools
```

It reports whether an `agent-map` index exists, and where `itp-context` and
`slop-scan` are installed — a project-local installation (`vendor/bin` or an
isolated `tools/` project) wins over an ambient PATH build, because a pinned
tool is the version the repository meant. Invoke each tool at the reported
path; do not assume one.

Availability is not the whole state. Record both:

| Tool | States | Answered by |
|---|---|---|
| `agent-map` | `AVAILABLE` / `DEGRADED` / `UNAVAILABLE` | `init tools` |
| `itp-context` | `AVAILABLE` / `UNAVAILABLE` | `init tools` |
| `itp-context` | `CONFIGURED` / `NOT_CONFIGURED` / `INVALID` | running `itp-context-validate` / `-export` |
| `slop-scan` | `AVAILABLE` / `DEGRADED` / `UNAVAILABLE` | `init tools` |

An installed binary says nothing about whether the repository declared anything
for it to read. Only running the tool answers that.

`NOT_CONFIGURED` is a legitimate result. A repository that has never declared
architecture rules has no `itp-context` evidence, and the run records exactly
that. Do not add annotations to a consumer repository so the report can claim
the tool was used. That measures the annotation, not the tool.

One tool being absent does not degrade another. An absent external tool is
reported as information, not as a warning about a broken setup.

## Where the planes attach

The run uses the existing governed phases. Nothing below adds a state.

```text
PLAN -> APPROVE -> CONTEXT -> CONTRACT -> IMPLEMENT -> VALIDATE -> REVIEW -> LEARN -> VERIFY -> CLOSE
                      |          |            |           |          |         |
                 agent-map   provenance   regression   project   slop-scan   tool
                itp-context   retained      first       gates      delta    ledger
```

### CONTEXT: structure before intent

Run `agent-map` from the problem statement only. Feeding it any knowledge of the
eventual fix invalidates the discovery result for this run.

Record:

- symbols found;
- candidate files and their source fingerprints;
- relevant tests;
- irrelevant hits;
- missing context.

Then use `itp-context` only when the repository already has production
annotations. These commands illustrate a consumer's isolated installation; use
the path reported by `init tools`, and replace the example enum/file with real
ones from the repository under test. Run from the consumer project root after
installing its Composer dependencies. `auto_prepend_file` loads the consumer's
autoloader **before** the isolated tool's autoloader, so the tool can resolve
the consumer's rule enums, owners, refs and proof metadata:

```bash
php -d auto_prepend_file=vendor/autoload.php tools/itp-context/vendor/bin/itp-context-validate 'Project\Context\ArchitectureRules'
php -d auto_prepend_file=vendor/autoload.php tools/itp-context/vendor/bin/itp-context-summarize src/Path/To/AnnotatedClass.php
php -d auto_prepend_file=vendor/autoload.php tools/itp-context/vendor/bin/itp-context-export var/itp-context src --exclude=vendor --exclude=tests
php -d auto_prepend_file=vendor/autoload.php tools/itp-context/vendor/bin/itp-context-query var/itp-context --text='<issue concepts>'
```

The exact-file summary, not a broad keyword query, is the candidate for a
pre-edit decision-impact experiment. Verify that the selected symbol actually
has `#[Rule]` metadata; a dev-only enum or an empty summary is not a treatment.

The package ships `itp-context-summarize`, `itp-context-validate`,
`itp-context-generate`, `itp-context-export` and `itp-context-query`. Export
writes one markdown file per annotated symbol with `rule_ids`, `owners`, `refs`
and `verified_by` frontmatter; query selects by rule id, owner, text and the
other exported fields.

Record separately from the structural evidence:

- selected rule IDs;
- annotated symbols, owners, refs, `verified_by`;
- rules that were useful;
- rules that were irrelevant;
- architecture context that was missing.

### Optional pre-edit intent dogfood (agent-loop#781)

The ordinary workflow does **not** require an ITP summary or gate on it. To
measure whether showing declared intent changes an engineering decision, follow
[the bounded experiment](https://github.com/voku/agent-loop/issues/781):

1. Identify a **real independent engineering task** that naturally touches an
   already `#[Rule]`-annotated production symbol. Freeze its problem, base SHA,
   initial green PHPStan result, rule metadata, model/settings, tool access,
   allowed edits and decision rubric *before* observing either agent.
2. Run two independent fresh agent sessions on identical checkouts and budgets:
   a baseline with the normal `enter`/Contract workflow and no injected ITP
   summary, and a treatment with the exact-symbol `itp-context-summarize`
   output delivered **before** the first proposed source edit. Preserve normal
   repository access in both arms; do not fabricate rules or a task.
3. Retain host-visible receipts: first inspected source, proposed owner/scope,
   intended validation, concrete decisions, eventual outcome, false leads and
   available time/token costs. Record unavailable telemetry as `unknown`.
4. Compare **decisions**, not rule mentions, generated text, test counts or
   PHPStan success. Mark `VALUE` only for a defensible, source-linked decision
   difference; `NO VALUE` for equivalent decisions or extra noise; otherwise
   `INCONCLUSIVE / NOT RUN`. Stop after one valid pair.

Do not inject this treatment into default host guidance, add new lifecycle
state, or automate a presentation gate before the comparison demonstrates a
repeatable missed decision. The existing `itp-context` API owns rule data;
Loop/Recall or the host would own a later, evidence-backed presentation change.

### CONTRACT: keep provenance

Recall builds the execution contract from the issue, the structural evidence,
the architecture evidence when present, and project-native docs/config. Do not
flatten those into one undifferentiated context blob. The persisted L1 keeps the
existing five-part shape, and its `Context` section keeps the two sources apart:

```markdown
## Goal
## Context
  - repository facts
  - architecture constraints
## Constraints
## Verification
## Done When
```

Package presence still does not invent a command, and a `verified_by` reference
is a claim to check, not a passed check.

### IMPLEMENT: regression first

For a deterministic defect: reproduce, write the regression test, and prove it
fails on the frozen base. No failing test means no production fix.

Then make the smallest demonstrated change. An architecture rule may constrain
the implementation; a bugfix does not casually rewrite the rule that constrains
it.

### VALIDATE: project gates are the correctness authority

Run the repository's own gates first — tests, PHPStan at the configured level,
lint/style, Composer validation, package-specific checks. Everything after this
step is review evidence, not a replacement for it.

### REVIEW: the slop-scan delta

The tool compares two checkouts itself. Use `delta`, not two `scan` runs and a
hand-rolled diff — that mistake was made once already in this repository:

```bash
tools/slop-scan/slop-scan.php delta <frozen-base-checkout> . \
  --json --ignore 'vendor/**' --ignore 'tools/*/vendor/**'
```

`delta` also accepts `--base-report`/`--head-report` when the scans already
exist, and `--fail-on=<statuses>` when a project has decided to gate on the
comparison. That flag is the mechanism for the project-policy exception below;
it is not a default.

Report the comparison, not a single number:

- new findings;
- resolved findings;
- unchanged findings;
- changed fingerprints;
- findings inside the changed production region.

Finding identity still includes source location, but current slop-scan handles
the common line-shift case before reporting the delta. Since 0.1.6, an
unambiguous 1:1 pair with the same rule, message, path and evidence is treated
as a relocation rather than as one resolved plus one added finding. Ambiguous
duplicate candidates remain exact-match-only, and changed evidence still
produces normal added/resolved entries. A previous 0.1.4 consumer run in this
repository reproduced the older false delta, which is why the isolated tool
lock must stay current. `--fail-on=added` remains an explicit project-policy
decision rather than a universal correctness rule.

Two rules govern what that comparison may do:

> Existing repository slop is not a failure of the candidate. The agent owns the
> delta.

> A heuristic finding is not automatically a correctness failure.

This repository has since made that project-policy decision for itself:
`slop-scan.config.json` disables the two rules that fire as noise here,
`slop-baseline.json` records the findings that existed when the gate was
introduced, and CI fails on anything the candidate adds on top. Pre-existing
debt stays visible in the baseline rather than being deleted or silently
suppressed, which is the same rule stated from the other side.

`CLOSE` may be blocked by a `slop-scan` finding only when project policy makes
that rule a gate, or when review confirms the new finding is a real defect that
violates the Contract. There is no invented score threshold; `slop <= 4.7`
would be fake precision, not quality.

### REVIEW: two separate passes

Run them as two passes, because they fail differently:

1. **Correctness** — how could this change still be functionally wrong? Use the
   tests, the source, the Contract, and any architecture rules that apply.
2. **Simplification/slop** — what did the agent add that can be deleted? Did
   `slop-scan` identify a real regression? Did a small task grow an abstraction
   it does not need?

### LEARN: the tool usefulness ledger

Every run evaluates the tools, not only the fix:

```text
agent-map:    useful hits / misses / irrelevant hits
itp-context:  applicable rules / useful rules / missing expected intent / irrelevant context
slop-scan:    useful candidate findings / false or noisy findings / missed review concern
```

Presence is not usefulness. None of these inferences are allowed:

```text
itp-context was installed  -> useful
slop-scan returned zero    -> clean code
agent-map returned a file  -> good context
```

Only a repeatable observed failure becomes a Finding, through the normal
learning boundary in `docs/workflow/learning-boundary.md`. One good-looking run
promotes nothing.

### CLOSE

`CLOSE` keeps its existing authority: the approved Contract, project
verification, review, and the learning decision. The external tools contribute
evidence to those gates. They do not become new sources of lifecycle authority.

## Report success condition

A real-issue dogfood report is incomplete unless it states, per tool, whether it
materially helped, abstained, missed required context, or produced noise.

> Installing and invoking a tool is not evidence that it improved the run.

A miss is a finding even when every unit test for the tool is green, and the
benchmark is not repaired after seeing the oracle: when the pre-fix map result
missed the region the verified fix actually needed, that result is recorded, not
re-run with better keywords.

## Product boundary

"Should the workflow know about these tools" and "should this package depend on
them" are different questions, and they have different answers.

The current dependency boundary is intentionally narrower than the original
architecture-rule experiment:

| | `itp-context` | `slop-scan` |
|---|---|---|
| Discovery via `init tools` | yes | yes |
| Guidance in the skills | yes | yes |
| Composer dependency | **`require-dev`** | **no** |
| Runs in CI | `composer ci` → `context:validate` | `composer ci` → `review:slop`, from `tools/slop-scan` |

`ArchitectureRules` moved out of `src/` into the dev-only `tools/Context/`
namespace. `context:validate` remains a CI check, not production autoload or
proof of host consumption. `slop-scan` remains isolated, regardless of whether
its current Composer constraints could co-resolve with the runtime graph.

Either evidence plane may be `NOT_CONFIGURED` or unavailable for a consumer;
absence does not block the workflow. `tests/RealIssueEvidenceToolBoundaryTest.php`
asserts the actual package boundary. Changing that boundary or projecting ITP
intent into a default acting-host prompt requires separate consumer evidence.

## Recorded runs

### Consumer-repository pilot

Tracked in [agent-loop#66](https://github.com/voku/agent-loop/issues/66) against
`voku/Simple-PHP-Code-Parser`: a historical issue was replayed at its frozen
pre-fix commit, the production file that the later fix changed appeared in the
top structural results, and a real gap in Recall's Composer-dependency evidence
became a regression-first change in `voku/agent-recall-compiler` rather than a
note in a report. That run also produced the `dev-branch#SHA` provenance rule
recorded under [Freeze](#freeze).

### First self-run of the evidence planes

Both tools were installed and run against the change that introduced this
document. Per-tool result, in the ledger's terms:

**`slop-scan`: helped, after correction.** 366 findings on the base, 368 on the
candidate. Raw fingerprint comparison said 10 new and 8 resolved; content
matching reduced that to **two** genuinely new findings and zero resolved. Both
are `weak` `php.magic-numbers` in test code — `3600` in a cache fixture that
mirrors the command's own default, and `512`, the depth argument `json_decode`
requires before its flags. Neither is a defect, no project policy gates that
rule, and inventing a named constant to quiet a heuristic would have been the
wrong fix. The other eight pairs were identical lines that moved, including the
`php.clone-cluster` hit on `readOptionValue`, which is duplicated across nine
`Init` commands **on the base too**. That cluster is pre-existing repository
slop, so it belongs to a future task, not to this diff.

**`itp-context`: abstained, correctly — then was adopted.** The first run
reported `NOT_CONFIGURED`: zero exported documents, no query matches, and
summarizing a heavily documented class returned only its heading. That was the
honest state of a repository with no declared rules, and the run recorded it
instead of manufacturing one.

The repository later declared four rules after a real `ProjectLayout` state-path
violation exposed the missing intent. That history explains their existence;
it does not establish pre-edit host value. The rules now live in
`tools/Context/ArchitectureRules.php` and `itp-context` lives in `require-dev`.
None is a production `#[Rule]` target for the paired experiment.
Pre-edit decision experiment: **`INCONCLUSIVE / NOT RUN`**; no eligible independent
baseline/treatment pair has been executed.

The bar for adding a rule is deliberately high: every one of the four was
violated at least once by a change that passed review. A rule nobody has broken
is a comment.

**The run also produced two tool findings**, both recorded above rather than
worked around silently: the Composer-install autoload bug in `slop-scan`, and
the line-sensitivity of its occurrence fingerprints. Neither was visible from
reading the packages. Both appeared within minutes of actually running them,
which is the argument for the ledger.

**And one finding about the agent.** The comparison above was hand-rolled from
two `scan` runs, and `slop-scan` has shipped a `delta` command since 0.1.4.
Reading a tool's README is not the same as reading its command list. The
protocol now names `delta` directly.

**Re-checked against `slop-scan` 0.1.5.** Same conclusion: 371 findings on the
base and 373 on the candidate under the newer rule set, and `delta` returns the
same 10 added / 8 resolved, so the two weak magic-numbers remain the whole
delta. The re-check is in this record because "the tool was updated" is a
reason to re-run the comparison, not a reason to assume the result moved.

**And one harness finding.** The first comparison scanned the base with
`--ignore 'tools/**'` and the candidate without it, which manufactured 22 new
findings in dogfood runners that were sitting unchanged on the base. "Same
configuration" above is not a formality: a changed ignore set produces a delta
that looks exactly like a regression. Re-run the base whenever the scan
arguments change, and treat a suspiciously large delta as a harness bug before
treating it as a code problem.
