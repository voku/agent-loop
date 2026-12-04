# Research map: where each agent-* mechanism can pay (2026-12-04)

This page connects the six research questions to the dogfood results and the open issues. It adds no new runs. Every number comes from a linked report. Where a reading goes beyond the report, it says so.

The main point: a dogfood result is not a yes or no about a mechanism. It holds at the point where it was measured. Most null results so far came from tasks where a native agent needs no help. Every positive result came from a task where the model's default was wrong.

## Four axes

| Axis | Low end: a native agent is enough | High end: a mechanism can pay |
|---|---|---|
| **A. Size and discoverability** | grep finds it; `AGENTS.md` or the README links it | The fact is not linked, spread over many files, hidden behind dynamic dispatch, or older than anyone's memory |
| **B. Model default vs required behaviour** | The model already does the right thing (ceiling) | The obvious design is wrong for project-specific reasons |
| **C. Timing** | The information arrives after the decision | The information arrives while the scope or design is chosen |
| **D. Risk** | Docs, tests, a local change | Security, lifecycle authority, cross-file contracts |

itp-context and agent-map/agent-graph are built for the high end of axis A. In a repository where grep and one `AGENTS.md` find everything, they cannot show value. They can only show cost.

## Where each experiment sat

| Question | Experiment | Position | Result | Reading |
|---|---|---|---|---|
| 4. Codegraph ([agent-map#25](https://github.com/voku/agent-map/issues/25), [#61](https://github.com/voku/agent-map/issues/61)) | [E4](2026-12-03-agent-stack-experiments.md#e4-native-discovery-vs-agent-map-p2): three historical tasks | A low; semantic channel unavailable | Both arms correct in all three tasks; 57.4 KB vs 56.6 KB read | Not needed at this size; not shown to be useless |
| 4. Codegraph | [T10](2026-11-21-recall-map-real-use.md) | A low, C late | Map provided nothing; Recall changed no decision | Same, and too late |
| 2. Architecture knowledge ([#781](https://github.com/voku/agent-loop/issues/781)) | [E2, E7](2026-12-03-agent-stack-experiments.md#e7-architecture-context-before-vs-after-implementation-n3-per-arm-run-2026-12-03-night): php-security | A low: ADRs linked from README and CONTRIBUTING | Native 1/3, reactive 0/3, proactive 1/3; 9/9 agents read the ADRs; 0 reactive notices | The knowledge was already easy to find, and the reactive channel never fired |
| 6. Learning ([#457](https://github.com/voku/agent-loop/issues/457)) | [Pipefail](2026-11-19-learning-effect-pipefail.md), [H1](2026-11-20-learning-effect-holdout-h1.md), [H2](2026-11-20-learning-effect-h2-screening.md) | B low | Ceiling: the control was already correct | The lesson had nothing to change |
| 6. Learning | [Round 2](2026-11-19-learning-effect-round2.md) ([#1091](https://github.com/voku/agent-loop/issues/1091)) | B high; C moved earlier | 0/6 wrong designs → 3/3 correct | First effect; it came from timing |
| 6. Learning | [E6](2026-12-03-agent-stack-experiments.md#e6-memory-vs-learning-system-authored-p1), [E5c](2026-12-03-agent-stack-experiments.md#e5c--e6-m-same-precedent-different-channel-run-2026-12-03-evening), [E5d](2026-12-03-agent-stack-experiments.md#e5d-how-much-of-the-note-same-channel-run-2026-12-03-evening) | B high, C early | System-authored note 0/3 → 2/3 correct; title + guidance 0/3, full note 2/3 | Timing decides whether a note is read; its content decides whether the design comes out right. It stopped at the Contract, and the note was close to the answer |
| 3. Rules ([#431](https://github.com/voku/agent-loop/issues/431)) | [E3](2026-12-03-agent-stack-experiments.md#e3-prompt-guidance-vs-executable-enforcement-p2) | Prepared fixture, detection only | PHPStan 3/10 manifestations, guided LLM review 10/10, no false positives in either | The rule encodes the observed syntax, not the invariant |
| 1. Review ([#1031](https://github.com/voku/agent-loop/issues/1031)) | [Review-stage yield](2026-11-21-review-stage-yield.md), [#1142](https://github.com/voku/agent-loop/issues/1142) | D mixed | Code tasks: 4 blocking defects in 3 tasks. Docs- and test-only deltas: nothing blocking | Review yield follows risk |
| 1. Review | [#1031 pilot](2026-12-03-agent-stack-experiments.md#1031-pilot-p0), [E1](2026-12-03-agent-stack-experiments.md#e1-self-reflection-vs-independent-review-p1) | D high | Native 22/22 on the hidden suite with 3 material defects; full 21/22 on a gap its reviewer had seen. K1: CEILING; K2: defects located but rated non-blocking | Detection works; classification and enforcement fail |
| 5. Context ([#663](https://github.com/voku/agent-loop/issues/663)) | [Token diet](2026-08-15-token-diet.md), [coding-simplicity pilot](2026-11-20-learning-effect-h2-screening.md#follow-up-coding-simplicity-pilot-on-h2b), [E5 funnel](2026-12-03-agent-stack-experiments.md#e5-minimal-guidance-vs-skills-vs-full-context-vs-bounded-recall) | A low | Kanban projection −79.3 %; skill arm 22–33 production lines vs 39–58 at equal tokens; 0 skill loads in December | Context has to earn its place; installed is not the same as used |
| Cost | [Risk-based validation trial](2026-11-21-risk-based-validation-trial.md), [#1445](https://github.com/voku/agent-loop/issues/1445) | All | The same `composer ci` ran twice on unchanged content (193.6 s each); the reuse probe reproduced false reuse for an environment variable and for ignored files | The overhead is real, but evidence reuse is not yet safe |

## One chain, not six questions

The stated goal is that the software learns from errors and prevents them deterministically. That goal is a pipeline, and each link has its own evidence:

| Link | Evidence | Open work |
|---|---|---|
| Error → Finding → LearningNote (coverage) | [Retrieval lab](2026-12-02-learning-retrieval-lab.md): the LearningNote provider retrieved 0 %, because the relevant Findings never became notes | [agent-learning#236](https://github.com/voku/agent-learning/issues/236) (note publish handoff) |
| Recall selection (retrieval) | Same lab: graph alone 9 %, BM25 38 %, BM25 + graph vocabulary 52 % (11 queries) | [#1421](https://github.com/voku/agent-loop/issues/1421). This is agent-graph's only measured value so far: vocabulary for retrieval, not navigation |
| Delivery before the decision (timing) | [#1091](https://github.com/voku/agent-loop/issues/1091), T10, E6: plan output is read; a bundle after approval is not | Shipped (plan-time precedent) |
| Content (root cause) | E5d: full note 2/3, title + guidance 0/3 | Shipped in 0.21.10 ([#457](https://github.com/voku/agent-loop/issues/457)) |
| Application and transfer | Not measured beyond the Contract; answer leakage possible | [#1461](https://github.com/voku/agent-loop/issues/1461) |
| Was it useful? | Recall outcome logging | [agent-recall-compiler#336](https://github.com/voku/agent-recall-compiler/issues/336) |
| Deterministic enforcement | E3: syntax rules cover the known shapes only | [#1464](https://github.com/voku/agent-loop/issues/1464), [agent-learning#235](https://github.com/voku/agent-learning/issues/235) (constraint activation handoff) |
| Semantic review: classification and block | DataMasker, K2: the defect is seen and passed | [#1462](https://github.com/voku/agent-loop/issues/1462), [#1463](https://github.com/voku/agent-loop/issues/1463) |
| Cost control | Duplicate validation; minimal arm unavailable in the pilot. Its protocol is now frozen: it keeps nine boundary elements with existing commands and labels one (operator-submitted investigate and build stages) as approximated | [#1445](https://github.com/voku/agent-loop/issues/1445), [#1455](https://github.com/voku/agent-loop/issues/1455) |

The reading, which goes beyond any single report:

- **The weakest link today is classification and enforcement, not detection.** Reviewers name the defect and still pass it.
- **The Learning funnel leaks before ranking.** A better ranking cannot select a note that was never published.
- **Deterministic prevention pays where the invariant is complete.** Elsewhere, guided review generalizes better than a syntax rule.

## Next experiments, each moving along one axis

| Mechanism | Experiment | Axis |
|---|---|---|
| itp-context | [#1460](https://github.com/voku/agent-loop/issues/1460): E7 without the README/CONTRIBUTING links, then a symbol-specific rule no entry document mentions | A: discoverability |
| agent-map / agent-graph | [agent-map#242](https://github.com/voku/agent-map/issues/242): a large legacy PHP repository with the semantic channel on (dynamic dispatch, caller sets, misleading names, indirect dependencies) | A: size |
| Learning | [#1461](https://github.com/voku/agent-loop/issues/1461): a mechanism-only note, a different later task, carried through implementation and grading | B: transfer |
| Review | [#1462](https://github.com/voku/agent-loop/issues/1462): detection, severity, enforcement and correction graded separately, equal budget, with defect-free controls | D: risk |
| Oracle quality | [#1463](https://github.com/voku/agent-loop/issues/1463): the expanded DataMasker oracle, frozen first, n≥3 per arm | D: risk |
| Rules | [#1464](https://github.com/voku/agent-loop/issues/1464): prevention during generation, semantic owner vs syntax rule | Invariant completeness |
| Skills | [#1465](https://github.com/voku/agent-loop/issues/1465): the funnel from installed to beneficial | A: context |
| Governance cost | [#1455](https://github.com/voku/agent-loop/issues/1455): arm B [protocol](2026-12-04-arm-b/protocol.md), frozen before any run; [#1445](https://github.com/voku/agent-loop/issues/1445) | Overhead vs risk |

## Current answer to each question

1. **Self-reflection vs independent review.** Review yield rises with risk. The bottleneck is classification and enforcement, not detection. Independent review has not yet beaten the author's own continued review at equal budget.
2. **Code vs architecture knowledge.** There is no effect while grep and linked ADRs are enough. The case where they are not has not been tested yet.
3. **Prompts vs deterministic rules.** A rule beats prose where it encodes the complete invariant. Elsewhere, guided review covers more shapes.
4. **Autonomous search vs codegraph.** No navigation gain at small size. The best measured use so far is vocabulary for retrieval.
5. **Much vs minimal context.** Less context cost nothing measurable, and a targeted skill helped. Whether skills are actually loaded is unmeasured.
6. **Memory vs Learning.** A note works when it arrives before the decision and carries the root cause. Transfer to a different manifestation is not yet shown.

## Evidence hygiene (2026-12-04)

- The committed freeze files match their recorded SHA-256 lists (`e5c.sha256`, `e5d.sha256`, `e7/e7.sha256`). Some files were renamed on copy (for example `.php` to `.txt`). Per-run briefs that are listed in a hash file but were not committed are named as not present, not as matching.
- The slop-scan exemption for `php.over-fragmentation` matches only `docs/dogfood/2026-12-03-agent-stack/freeze/**`. A copy of the same files in another directory was still flagged; without the exemption, `freeze/1031-brief-a.md` was flagged again.
- The Symfony documentation snapshots (CC BY-SA 3.0) and the component README (MIT) are third-party material. [THIRD_PARTY_NOTICES.md](2026-12-03-agent-stack/freeze/e7/THIRD_PARTY_NOTICES.md) gives their licence, source and hashes. The upstream symfony-docs commit was not recorded at freeze time.
- A scan of the published artifacts found no secrets. The ITP texts come from the public `voku/itp-context` and `voku/php-security` repositories.

The question for the next round is not whether the stack beats a native agent. It is from which size, risk or knowledge gap a mechanism starts to pay, and what it costs below that point.
