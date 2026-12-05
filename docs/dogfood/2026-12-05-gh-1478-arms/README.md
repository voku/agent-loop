# GH-1478 task validity: A/B/C/D arms (comparative dogfood evidence)

**Status of this evidence: observational, not a controlled experiment.** It has n=1 per arm. Isolation was enforced by instruction only (sibling worktrees and the hidden oracle were readable on disk). The evaluator was not blinded: the orchestrator wrote the oracle and built synthesis D. One review result is marked potentially contaminated (see below). #1031 stays NOT_TESTED by this run.

- Issue: voku/agent-loop#1478. Follow-ups: #1479.
- Start commit for every arm: `7bec8d089364514d5b68a5a895af2cc7dde046a4`.
- Same model and session for every arm, orchestrator and reviewer.

## Contents
| Path | What |
|---|---|
| `arms/PROBLEM.md` | Problem statement given verbatim to every arm |
| `arms/PROTOCOL.md` | Running log: arms, reviews, tokens, deviations, human decisions (original, not rewritten) |
| `arms/SYNTHESIS-D.md` | D's design decisions D1–D13 with provenance (which arm or review each came from) |
| `oracle/BoardDispositionOracle.php` | Hidden acceptance oracle (O1–O5), sha256 in `oracle/SHA256SUMS` |
| `oracle/*.txt` | Oracle runs: main 3/5; every arm and every D candidate tree 5/5 |
| `crossrun/` | Each candidate's own tests run against the other candidates, plus D's tests on main (11/12 fail), and `CLASSIFICATION.md` |
| `patches/arm-{a,b,c}.diff` | Final candidate of each arm against the start commit |
| `patches/arm-d-r2-6d89c79.diff` | D revision 2, as committed locally (6d89c79) |
| `patches/arm-d-r3-worktree.diff` | D revision 3 working tree, captured during build attempt 7 (in progress, not reviewed) |
| `patches/arm-d-final-f834023.diff` | D final (revisions 2+3) as delivered in PR #1488 |

## Contamination and corrections (kept as recorded)
- **Reviewer prompt contamination:** arm C's first blindspot-review prompt named a stress area ("offered commands work when no Run exists") that came from B's review. That C blindspot result (attempt 1, changes_required) is therefore **potentially contaminated / not independent**. All later review prompts were neutral: stage bundle and diff only, no cross-arm or earlier-round findings.
- **Scratch-directory collision:** A and B shared one scratch directory, and A's `composer ci` log overwrote B's. B discarded the overwritten log; pipeline validation evidence lives per Run and was unaffected. From then on each agent got its own scratch directory.
- **Disk-full episode:** copying a full 7 GB `vendor/` per arm filled the disk, and two reviewers' first full-suite runs failed for that reason. Reruns were green. Fix: hardlinked copies (`cp -al`).

## Recovery
- D is pushed: branch `claude/gh-1478-task-validity`, PR #1488 (commits `6d89c79`, `f834023`). The diffs below remain for audit.
- To rebuild D, apply `patches/arm-d-r2-6d89c79.diff`, then `patches/arm-d-r3-worktree.diff`, both against the start commit.
- Governed Run state (`.agent-loop/` runtime) is not included, by design: it is container runtime state. A recovered D needs a new Contract revision and Run.
- Raw session transcripts are not included.
