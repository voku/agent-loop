---
name: agent-loop-code-review
description: Govern a read-only review of the complete raw diff using the guaranteed Loop/Recall first-draft contract, with at most one optional focused engineering-lens handoff while preserving exact evidence and deterministic terminal state.
metadata:
  author: Lars Moelleken <lars@moelleken.org>
---

# Agent Loop Code Review

Own the review workflow, not the engineering handbook.

## Contract

1. Review the complete raw diff and task/brief evidence. Never review a summary instead. In a governed re-review whose stage prompt asks for a delta re-review, follow that prompt; every other review reads the complete raw diff.
2. For a governed task, run `agent-loop review code <task-id>` first and use the generated task-artifact-backed prompt as the review framing. It carries the first-draft falsification lens and evidence boundaries from Recall; do not replace it with remembered prose. The one exception is a pipeline review stage: when you were handed its stage prompt (it starts `# Governed execution stage`, names a review stage and holds a `# Completion protocol` section), that prompt is the review basis. It carries the Contract, the candidate identity with its diff command, the validation that passed and the Recall briefing, so do not run `review code` for it.
3. If there is no governed task/artifact set and only a context-light adversarial pass is needed, use `agent-loop review first-draft` instead.
4. Treat that generated first-draft framing as the guaranteed default correctness-review capability. A normal review must remain executable when no optional `code-review-*` engineering lens is installed.
5. Use `agent-loop map changed --base=<ref>` and focused caller/context lookup when a claim depends on surrounding code. Verify against real source and make concrete falsification attempts against the task contract.
6. If one installed `code-review-*` engineering lens is clearly applicable to the most material concern, optionally deepen that concern with at most one `HANDOFF:`. Do not run a default review swarm and do not block merely because no optional lens is installed.
7. A `HANDOFF:` must name an installed lens plus evidence `path:line` and why that concern is dominant. Without such a lens, continue the default first-draft review instead of inventing a missing-capability failure.
8. Persist/report the review result without turning it into workflow approval. `review blindspots` remains a separate deterministic process/evidence check.
9. Read-only. Do not apply fixes during review.

Inside a pipeline review stage no prompt states the first-draft lens for you, so hold it yourself: treat the candidate as a first draft, try to prove concrete failures against the Contract's acceptance criteria, constraints and non-goals with real source and safe runtime evidence, and treat acceptance criteria, prior rationale and unexecuted commands as claims, not verification.

The first-draft lens is adversarial without creating a finding quota. `STATUS: clean` remains valid after concrete falsification attempts find no evidence-backed defect. Missing material evidence stays `UNKNOWN`/`blocked`; model confidence, prior rationale, prompt construction, or an unexecuted command are not verification.

## Optional Deterministic Observation

When `init tools` reports `slop-scan` as available, it can supply heuristic
findings alongside the default review. Ask it for the delta between the base and
the candidate — do not hand-roll one from two `scan` runs:

```bash
<reported-path> delta <base-checkout> . --json --ignore 'vendor/**'
```

Its `added` count includes findings whose only change is a line number, so
match `added` against `resolved` by rule, path and line content first.

- existing repository slop is not a finding against this diff; the change owns
  new findings, resolved findings and changed fingerprints;
- a heuristic hit is an observation, not a verdict: promote it to
  `STATUS: findings` only when you can state the defect and the concrete fix
  from the real source;
- no score threshold decides a review outcome.

The tool is an optional input. It does not replace the default first-draft review,
does not add a second mandatory lens, and its absence does not block a review.

## Triage Before Blocking

The same rule governs a governed review stage (`ReviewTriageGuidance`); keep these lines verbatim.

- A finding is not an implementation order. Triage each finding against the approved Contract before you decide whether it blocks.
- A finding blocks only when the candidate misses an approved goal or acceptance criterion, breaks a binding project or security rule, or when this diff introduces or worsens the defect. Name which one, with path:line evidence. A risk that existed before this diff still blocks when it breaks a binding requirement or security rule.
- Every other finding is a non-blocking observation: for example a pre-existing risk, one outside the approved goal, or one no change here can fully remove (a form already open in a browser, a change made outside the system). Say what is known about how often it occurs and its impact, whether a change here can remove it, and the simplest local alternative.
- Missing evidence is unknown, not a pass. When a fact that decides whether a finding blocks (how often it occurs, its business impact, the intended behaviour) is missing and the Contract does not settle it, ask the developer that one question instead of guessing.
- Your analysis may cross module boundaries; a change you ask for must fit the approved change scope.

Here a blocking finding is `STATUS: findings`, a non-blocking observation is an `OBSERVATION:` line under `STATUS: clean`, and a question for the developer is `STATUS: blocked` with that question as `UNKNOWN:`. In a governed pipeline the question is `needs_clarification`.

Review results are:

```text
STATUS: findings
<path>:<line>: <severity> <problem>. <concrete fix>.
HANDOFF: <code-review-* lens> <path>:<line> <why this concern is dominant>   # optional, at most one
```

```text
STATUS: clean
OBSERVATION: <path>:<line> <non-blocking finding>   # zero or more: known limit, nit, follow-up
```

```text
STATUS: blocked
UNKNOWN: <exact material evidence gap that prevents the default review>.
```

In a governed pipeline a finding with an id may also be submitted typed, in Recall's `BlindSpotFinding` shape: one `pipeline submit --finding '{"id":"F1","severity":"WARN","message":"<problem>. <fix>.","evidence":["<path>:<line>"]}'` per finding. `pass` takes only `INFO` or `WARN`; a `FAIL` finding is blocking and needs `changes_required`. agent-loop refuses a malformed or misplaced finding.

Write any prose around the result with `developer-communication` when it is installed. Where it meets this contract, this contract wins: the status block, every `OBSERVATION:`, `UNKNOWN:` and `HANDOFF:` line, `path:line` evidence and fixes stay complete and verbatim. Without the skill this contract is unchanged.

Correctness comes from the guaranteed first-draft falsification contract plus exact source evidence. An installed engineering capability may deepen one concern, but its absence is not a failure of the default path. `agent-loop` owns scope, routing, persistence, and workflow progression.
