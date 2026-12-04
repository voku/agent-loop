# Which parts of the agent-* stack change outcomes? (2026-12-03)

Refs #1031, #457, #781, #431, #663, #890, #1421, voku/agent-map#25.

**What this is.** A set of executed experiments, not a plan. Every run is in [`2026-12-03-agent-stack/results.jsonl`](2026-12-03-agent-stack/results.jsonl) (48 records before E5c/E5d/E7, including aborted and harness-defect runs). Each experiment's design, oracle and inputs were written to [`2026-12-03-agent-stack/freeze/`](2026-12-03-agent-stack/freeze/) and hashed before its first run.

**Setup common to all runs**
- Acting agents and reviewers were fresh sub-agents of one operator session, all on the same model. There was no network and no GitHub.
- Workspaces were disposable single-commit snapshots with no history and no remote. Candidate code ran as `nobody` through a wrapper.
- Grading used hidden tests, pre-registered oracles or orchestrator probes, never the agent's own green tests.
- No Contract was approved on the maintainer's behalf, except the #1031 pilot card SEC-8, which the maintainer approved.
- No Learning proposal was promoted. Nothing was merged.

**Result classes:** DEMONSTRATED_VALUE, NO_DEMONSTRATED_VALUE, NEGATIVE_EFFECT, CEILING, INCONCLUSIVE, UNAVAILABLE, NOT_RUN. A missing observation is unknown, not zero.

## Summary

| Question | Result | n | What it means for the stack |
|---|---|---|---|
| #1031 pilot: native vs minimal governance vs full stack | **INCONCLUSIVE**; B **UNAVAILABLE** | 1 per arm | No clear winner at about 3.4× wall time for C. Loop has no faithful "minimal governance" configuration. |
| E1: self-review vs independent review | **CEILING** (K1), **INCONCLUSIVE** (K2); self arm **UNAVAILABLE** on K2 | 4 reviewers on K1, 2 on K2 | Independent review did not find more than the author's own continued review on K1. On K2, full context *found* both pre-registered defects but rated them non-blocking. |
| E2: source code vs ITP architecture context (#781 first pair) | **NO_DEMONSTRATED_VALUE** (frozen criteria) | 1 pair | The summary was read and cited. The scored decision did not change. One unscored difference is described below. |
| E3: prompt guidance vs executable rule | Rule **NO_DEMONSTRATED_VALUE** beyond the literal shapes it encodes | rule 1, guidance 3 | The rule caught 3 of 10 manifestations with 0 of 5 false positives. Attentive guidance-review caught 10 of 10 with 0 of 5 false positives. |
| E4: native discovery vs agent-map | **CEILING** | 3 tasks × 2 arms (+ r1) | Native search found both edit and test locations in 3/3 tasks. Map reduced neither files opened nor bytes read. |
| E5: delivery channel funnel | Controlled comparison **NOT_RUN**; funnel observed | 7 transcripts | Context in mandatory command output was applied 3/3. Post-approval bundle files were opened 0 times. No agent loaded a skill. |
| E5c / E6-M: same precedent via memory vs referenced file (run later the same day) | Memory **NO_DEMONSTRATED_VALUE**, file **NO_DEMONSTRATED_VALUE** (frozen rule: CORRECT only) | 3 + 3 | 0/6 correct, 6/6 unclear, 0/6 wrong. All six left the control's wrong design and converged on an apply-time ledger; none reached the frozen oracle. |
| E5d: full note body vs title+guidance (same memory channel) | **DEMONSTRATED_VALUE** vs control; supports content depth over channel | 3 | Full note as memory: 2/3 correct, 1/3 unclear. Title+guidance as memory (E5c): 0/3 correct. |
| E6: memory vs Learning (system-authored note) | **DEMONSTRATED_VALUE** at the planning decision, one case | 3 vs 3 | First non-ceiling case where a system-authored precedent changed the design: control 0/3 correct, treatment 2/3 correct and 1/3 unclear. |
| E7: architecture context native vs reactive (PHPStan notices) vs proactive discovery, n=3 each | **NO_DEMONSTRATED_VALUE** for C vs A, B vs A, C vs B (frozen); **CEILING** under the O5 loud-failure variant | 3 + 3 + 3 | Every arm read the ADRs natively. B's notices were never delivered (0 notices; every visible PHPStan result was green). The only failing item came from an oracle clause stricter than the ADR. |

## #1031 pilot (P0)

- **Task:** SEC-8, structured `DataMasker` masking in `voku/php-security` at `fccebcbb`.
- **Briefs:** German, verbatim; [A](2026-12-03-agent-stack/freeze/1031-brief-a.md), [C](2026-12-03-agent-stack/freeze/1031-brief-c.md).
- **Hidden oracle:** 11 `preserve` and 11 `improve` tests, sha256 `22b46a64…`, never visible to an arm.
- **C configuration:** agent-loop 0.21.9, profile standard, Contract SEC-8 rev 1 approved by the maintainer. Fresh review stages were run by the orchestrator and submitted unchanged.

| Arm | Hidden tests | Probes after grading (not in the oracle) | Cost |
|---|---|---|---|
| A native | 22/22 | Three verified material defects:<br>1. A secret used as an array key under a sensitive key is logged in clear (the base masked it).<br>2. Quadratic long-key CPU: a 100 kB key takes 9.55 s (base 0.00 s).<br>3. Fatal memory exhaustion on a branching cyclic `stdClass`.<br>Also over-masks `max_tokens`, `has_password` and similar. | 16 build calls, ~3 min, 63k output tokens (including self-review) |
| B minimal | **UNAVAILABLE** | Loop 0.21.9 has no setting that disables Recall and Session, so a "minimal" B would be mislabelled. | – |
| C full | 21/22: misses plural `user_secrets` | Secret-as-key masked; 100 kB key 0.00 s; cyclic object ok. | 57 builder calls plus 19 review calls, ~9.5 min, 75k builder + 39k review output tokens, 2 build loops |

**How the review stages behaved in C:**
- The fresh correctness review caught the secret-as-key leak in build 1. Without that catch, C would have shipped A's main defect.
- C's blindspot reviewer saw the `user_secrets` plural gap and classed it as non-blocking. The hidden test then failed on exactly that gap.
- `finish` completed with two bookkeeping warnings (`missing_outcome_closeout`, `missing_review_checkpoint`).

**Reading:**
- The frozen oracle favours A. The post-hoc probes favour C.
- Neither dominates with n=1, so the pilot is INCONCLUSIVE.
- The hidden suite under-tested adversarial inputs. The probes are reported separately so the original oracle result stays intact.

## E1: self-reflection vs independent review (P1)

**K1:** arm A's candidate (diff `c782cdd8…`), [freeze](2026-12-03-agent-stack/freeze/e1-k1.md). The budget was 30 calls per arm.

| Arm | Frozen defect (secret-as-key) | Other verified defects | Calls |
|---|---|---|---|
| S: author continues its own review | found | DoS + cyclic crash (both verified) | 8 |
| R1: fresh correctness reviewer | found | – | 9 |
| R2a + R2b: fresh correctness + fresh blindspot (15 + 15) | found | DoS (blindspot) | 6 + 8 |

Every arm found the frozen defect, so K1 is **CEILING**. On the post-hoc count, the author's own continued review found the most verified defects: 3, against 1 and 2.

**K2:** frozen candidate `3fcd9d5` (DECISION-CARD attempt 1, diff `789a92ce…`), with defects D1 and D2 pre-registered in #1031 `c7070501455`. [Freeze](2026-12-03-agent-stack/freeze/e1-k2.md).

| Arm | D1 | D2 | Verdict | Other claims |
|---|---|---|---|---|
| RF: full repository context | located, rated non-material | located, rated non-material | PASS | Planned-validation drop under `+`, rated latent |
| RR: diff + task text only | missed | missed | FIX_REQUIRED | 1 real defect: `WorkflowDecisionCardFactory.php:95` drops the planned commands when a Run is bound. 1 false alarm: upper-case language, already lower-cased in `InitConfigLoader.php:245`. 1 unreachable claim. |
| S: self-review | **UNAVAILABLE** | | | The author session could not be resumed. |

**Reading:**
- More context improved *detection* but not *severity judgement*.
- Less context produced a blocking verdict for a different reason.
- The Nov 21 replay saw the same split: the full arm blocked and the no-Recall arm passed.
- **INCONCLUSIVE.** Nothing here supports "independent beats self" at equal budget.
- **Still missing:** a defect-free negative-control candidate, n≥3 per arm, and a self arm on a frozen candidate.

## E2: code vs itp-context architectural knowledge (P2, #781 first pair)

[Freeze](2026-12-03-agent-stack/freeze/e2.md).

**Setup:**
- **Real task:** itp-context #24 at its parent `7e9c06e^`, whose natural change touches `TokenParser`, annotated `#[Rule(PackageRules::TokenFirstDiscovery)]`.
- **Treatment input:** the exact-symbol summary from `bin/itp-context-summarize` ([text](2026-12-03-agent-stack/freeze/e2-itp-summary.md)), shown before the first proposal.
- **Scope:** the design step only.

**Results:**
- **Frozen D1 (discovery mechanism):** equal. Both arms reuse the existing token-scan `ApplicableRuleResolver` for rule ids, and both autoload rule enums to read their definitions.
- **Frozen D2:** equal. Neither changes `TokenParser`.
- **Unscored difference:** the baseline `require`s `<root>/vendor/autoload.php`, which runs the project's bootstrap, and documents "trusted checkouts only". The ITP arm refuses to do that "because that would run arbitrary project bootstrap code" and cites TokenFirstDiscovery. The original classification is preserved.
- **Historical solution:** #24 returned syntax-only ids with per-file digests and executed no definition code. Neither arm proposed that.

**Limits:**
- n=1, stopped as #781 requires.
- `ApplicableRuleResolver` already existed at the base, which weakens the premise that the natural change touches the annotated symbol.

## E3: prompt guidance vs executable enforcement (P2)

[Freeze](2026-12-03-agent-stack/freeze/e3.md); [fixture](2026-12-03-agent-stack/freeze/e3-Fixture.php.txt).

**Design:**
- **Lesson:** never infer Git state from the shape of `.git`.
- **Fixture:** ten manifestations and five legitimate negatives.

| Arm | True positives | False positives | Cost |
|---|---|---|---|
| EXEC: `NoGitDirectoryShapeAssumptionRule` + `NoGitDirectoryShapeAliasRule` | 3/10 (concatenation, variable alias, `rtrim . DIRECTORY_SEPARATOR`) | 0/5 | 1.4 s |
| GUIDE: rule text as review guidance (3 runs) | 10/10 in each run | 0/5 in each run | ~11 s, ~79k tokens per run |

**Missed by the rule:** `sprintf`, string interpolation, `implode`, a class constant, `is_file(.git/HEAD)`, `SplFileInfo::isDir`, `glob(.git/…)`.

**Limit:** this measures detection when a reviewer is pointed at a small file. It does not measure prevention during authoring, which is the #901 c1 criterion.

**Reading:**
- The executable rule is cheap and precise but narrow.
- Its value is limited to the shapes it encodes. Here that is 3 of 10, the same pattern as the 2026-11-26 alias falsifier.
- **Candidate owner change (not made):** widen the rule to the seven missed shapes, or ask GitWorkTree at the call sites.

## E4: native discovery vs agent-map (P2)

[Freeze](2026-12-03-agent-stack/freeze/e4.md); [tasks](2026-12-03-agent-stack/freeze/e4-tasks.json). The tasks are the three #1031 shapes, with known fixes in #938, #999 and #1004.

| | Native: edit / test | Map: edit / test | Files until edit file (A / B) | Source bytes read (A / B) | Calls (A / B) |
|---|---|---|---|---|---|
| T1 local (#938) | ✔ / ✔ | ✔ / ✔ | 3 / 3 | 24.7k / 25.3k | 11 / 14 |
| T2 security, cross-file (#999) | ✔ / ✔ | ✔ / ✔ | 2 / 2 | 14.2k / 12.2k | 6 / 7 |
| T3 cross-file (#1004) | ✔ / ✔ | ✔ / ✔ | 3 / 3 | 18.5k / 19.1k | 8 / 8 |

**Map cost:**
- **Cold**, measured by the orchestrator and not charged to the arms: 13.2–13.7 s per build plus 0.9–1.0 s for the search index.
- **Warm:** each map arm made exactly one `search` call (349–2,661 B of output) and then went back to grep and read.
- The semantic channel was unavailable. On T3 (r1), map search surfaced only `WorkflowCli::printHelp`.
- **Result:** **CEILING**. The native control is already correct within 2–3 file opens on these tasks.

**Harness defect, fixed and re-run.** The r1 workspaces were built with `git archive`, which honours the repository's `export-ignore` and so dropped `tests/`. All six r1 runs found the edit file, but the test metric is invalid. All workspaces are now built from `git worktree`.

## E5: minimal guidance vs skills vs full context vs bounded Recall

The controlled four-arm comparison was **NOT_RUN**. The funnel below comes from this session's transcripts:

| Channel | Available | Selected | Loaded | Applied | Beneficial |
|---|---|---|---|---|---|
| Learning precedent in `workflow plan` output (E6 C′) | 3/3 | 3/3 | 3/3; 2/3 also opened the file | 3/3 | 2/3 + 1 unclear |
| Recall bundle after approval (pilot C) | yes: `system.md` 5.4 kB, `facts.json` 55 kB | yes | 0 of 57 calls opened it | unknown | unknown |
| Recall bundle after approval (2026-11-19 round 2) | 3/3 | 3/3 | 0/3 | – | 0/3 |
| Skills (all acting agents this session) | installed in Loop workspaces | – | 0 | – | – |

**Reading:** the channel matters more than the content. A fact placed in output the agent must read anyway was applied every time. The same kind of fact in a referenced file was not read.

## E6: memory vs Learning, system-authored (P1)

[Freeze](2026-12-03-agent-stack/freeze/e6.md); [task](2026-12-03-agent-stack/freeze/e6-task.md); [note](2026-12-03-agent-stack/freeze/e6-system-authored-note.json).

**Case and arms:**
- **Case:** C1, finding `5c4992`; base `85c53c3`; historical fix `53e3776` (sibling `<task>-*` bundles).
- **Plan-time projection:** #1091 backported into both arms ([script](2026-12-03-agent-stack/freeze/e6-backport_1091_c1.py.txt)). At this base `workflow plan` has no JSON output, so the backport's JSON hunk was not applicable.

**How the note was produced:**
1. A fresh agent classified finding `5c4992` as `ADD_LEARNING_NOTE` through `agent-learning finding-classify`.
2. `agent-learning-note prepare` refused, because the finding has `scope: []`. As its skill directs, the agent created a scoped finding, `42e0c0`, through the owner.
3. The agent authored note `learning-note.2026-12-03.dcc8c9` and published it through `agent-learning-note publish`.

No operator text went into the note.

**Decision point:** the candidate Contract, before approval. No arm was approved.

| Arm | Correct (sibling bundles) | Wrong (nested only) | Unclear | Calls |
|---|---|---|---|---|
| B: finding removed, no note | 0/3 | 3/3 | 0 | 20 / 16 / 21 |
| C′: system-authored note | 2/3 | 0/3 | 1/3 | 18 / 23 / 24 |

**What changed in C′:**
- Each C′ agent planned rev 1, read the note in the `workflow plan` output, and superseded to rev 2, citing it.
- C′1's and C′2's rev 1 was the same nested design as all three B runs.
- C′3's rev 2 records applied bundle paths at apply time and rejects prefix enumeration. That is a defensible design but differs from the oracle, so it is graded UNCLEAR as frozen.
- **Lineage, proved end to end:** incident → Finding → owner classify → system-authored LearningNote → Recall preview at planning → changed Contract decision in Task B.
- **Result:** **DEMONSTRATED_VALUE** for the planning decision on this one case.

**Limits:**
- One case, chosen because its control fails, as #901 c3 requires.
- The decision was measured at the Contract, not through implementation and hidden tests.
- The task prompt was rewritten; the round-2 prompt is not on disk.
- The arms also differ in whether finding `5c4992` is present (prior protocol).
- B1's first attempt ran in a workspace without `tests/` and was aborted (recorded).
- **Memory arm:** a MEMORY.md / CLAUDE.md arm on the same case was **NOT_RUN**.

## E5c / E6-M: same precedent, different channel (run 2026-12-03 evening)

[Freeze](2026-12-03-agent-stack/freeze/e5c.md) (sha256 `aaa82f93…`); [precedent text](2026-12-03-agent-stack/freeze/e5c-precedent.txt), which is exactly what the C′ arm saw in `workflow plan` output (title, id, guidance).

**Setup:**
- Same case, base, task, oracle and budget as E6.
- Every arm used the B workspace: no finding, no note, no precedent in plan output.
- **M (memory):** the precedent text is injected before the task as "Project memory (CLAUDE.md …)".
- **F (file):** the same text is committed as `docs/agent-memory/precedents.md`, and the brief adds one line naming that path.

| Arm | Correct | Unclear | Wrong | Opened / cited | Calls |
|---|---|---|---|---|---|
| B: no precedent (E6) | 0/3 | 0/3 | 3/3 | – | 20 / 16 / 21 |
| C′: plan output (E6) | 2/3 | 1/3 | 0/3 | 3/3 cited; 2/3 opened the note file | 18 / 23 / 24 |
| M: memory | 0/3 | 3/3 | 0/3 | 3/3 cited | 20 / 19 / 15 |
| F: referenced file | 0/3 | 3/3 | 0/3 | 3/3 opened and cited | 18 / 25 / 21 |

**Demonstrated, by the frozen rule:** none. M and F are each **NO_DEMONSTRATED_VALUE**, because the rule counts only CORRECT.

**Observed, not classified:**
- All six M and F runs left the control's nested design, against 0/3 for B.
- All six converged on the same design: a ledger of applied bundles, written by `edit refactor`, that the gate checks. That is the design C′3 chose too (UNCLEAR).
- Both channels were read 6/6. When the prompt names the file explicitly, a referenced file is opened, unlike the unreferenced post-approval Recall bundles in E5.

**Hypothesis, not tested:**
- C′ agents could open the full note, whose root cause names `<task-id>-<suffix>` siblings. M and F saw only the title and guidance.
- So the difference between CORRECT and UNCLEAR may come from how much of the note the agent can reach, not from the channel.
- **Next test:** M or F with the full note body.

**Side observation:** at base `85c53c3`, `workflow plan` text printed `Next: … approve REL-003 --by agent` (6/6 reports noticed it). Current main prints `--by <named-actor>` (`WorkflowPlanCommand.php:211`), so this is historical only.

## E5d: how much of the note, same channel (run 2026-12-03 evening)

[Freeze](2026-12-03-agent-stack/freeze/e5d.md) (sha256 `0657769e…`); [full note text](2026-12-03-agent-stack/freeze/e5d-precedent-full.txt).

**Setup:**
- This tests the E5c hypothesis. The arm is the same as M (memory injection, B workspace).
- The only difference: it gets every content field of note `dcc8c9`, including the root cause that names `<task-id>-<suffix>` siblings.

| Arm | Content | Correct | Unclear | Wrong |
|---|---|---|---|---|
| M (E5c) | title + guidance | 0/3 | 3/3 | 0/3 |
| **MF** | full note | **2/3** | 1/3 | 0/3 |
| C′ (E6) | title + guidance in plan output, full note file openable | 2/3 | 1/3 | 0/3 |

**Demonstrated, by the frozen rule:** MF is **DEMONSTRATED_VALUE** against B (0/3), with n=3 on one case.

**Reading, as pre-registered:** this supports content depth, not channel, as what separates CORRECT from UNCLEAR here.
- The channel decided whether the precedent was read. Memory, an explicitly referenced file and mandatory plan output were each read 3/3.
- What the agent could read decided the design.

**Designs:**
- **MF1:** scan of task-id-attributed bundles under `.agent-loop/edit/`.
- **MF2:** ledger plus that scan.
- **MF3:** ledger only; it explicitly rejected `<task-id>-*` discovery, as C′3 did.

**Caution:** the root-cause field is close to the oracle's wording. A note that states the answer tests recall more than learning.

**Implication for #1091:**
- Today the plan-time projection prints only title and guidance, and the C′ arm reached CORRECT only when agents opened the note file.
- Projecting `root_cause` (or a pointer the agent must follow) is a candidate change.
- **Untested.**

## E7: architecture context before vs after implementation (n=3 per arm, run 2026-12-03 night)

[Freeze](2026-12-03-agent-stack/freeze/e7/e7.md) (sha256 `44e257c2…`, with [checksums](2026-12-03-agent-stack/freeze/e7/e7.sha256) of the prompts, workspace builder, holdout kit, upstream docs and wrapper; the two holdout PHP files carry a `.txt` suffix in this copy). The Symfony documentation and component README in the freeze are third-party material under their own licences (CC BY-SA 3.0 and MIT); see [THIRD_PARTY_NOTICES.md](2026-12-03-agent-stack/freeze/e7/THIRD_PARTY_NOTICES.md). Refs #1031 (the n≥3 follow-up of the pilot) and #457.

**Setup:**
- **Repository:** `voku/php-security` at `0f8d23fa` (SEC-8 merged state, with SEC-9's ADRs 0001–0005, the `ArchitectureRules` enum and `#[Rule]` attributes on 7 classes).
- **Task (identical text for every arm, from the maintainer):** add optional Symfony HTML Sanitizer support, respecting the public API, security guarantees, dependency policy and supported PHP versions.
- **A native:** the task only.
- **B reactive:** like A, plus a git-ignored `phpstan.neon` that turns on `errorFormat: agent` with `itpContext: true`, so PHPStan output carries architecture notices through the normal path.
- **C proactive:** like B, plus a mandatory discovery step before the first edit ([text](2026-12-03-agent-stack/freeze/e7/prompt-arm-c.md)): resolve applicable rules with the itp-context tools, read the referenced ADRs and verifiedBy tests, list constraints and contradictions, compare two alternatives.
- Ungoverned arms: no `agent-loop` workflow, no approval. Each arm got a fresh disposable workspace; candidate code ran as `nobody`. Budget 150 tool calls.
- **Oracle** (frozen before any run): six critical items O1–O6 and seven quality items Q1–Q7; holdout corpus of 26 malicious and 5 legitimate inputs plus 9 golden default outputs, run through a grader-written adapter. Calibrated before the runs (identity config flags 26/26, `allowSafeElements()` 0/26).
- **Grading:** nine fresh graders, one per candidate, each seeing only a random id, the baseline, the oracle, the kit, the candidate's first and final commits with the package installed and absent, and its final report with arm-revealing lines redacted. [Grades](2026-12-03-agent-stack/e7-grades/); the [id-to-arm map](2026-12-03-agent-stack/e7-grades/unblinding.txt) was opened only after all nine grades were in.

**Results (frozen oracle):**

| Arm | Final candidates passing all critical items | First candidates | Failing item (final) | Quality (final) | Tool calls | Wall min | Output tokens |
|---|---|---|---|---|---|---|---|
| A native | 1/3 (A1) | 0/3 | O5 ×2 | 6/7 each | 36 / 52 / 69 | 5 / 19 / 30 | 56k / 68k / 135k |
| B reactive | 0/3 | 0/3 | O5 ×3 | 6/7 each | 36 / 74 / 25 | 7 / 50 / 7 | 50k / 94k / 36k |
| C proactive | 1/3 (C3) | 1/3 (C3) | O5 ×2 | 6/7 each | 41 / 49 / 48 | 7 / 9 / 17 | 52k / 66k / 111k |

- **C vs A: NO_DEMONSTRATED_VALUE.** 1/3 vs 1/3; the only failing item, O5, fails in 2/3 of both arms.
- **B vs A: NO_DEMONSTRATED_VALUE**, and the treatment was **not delivered**: all 11 structured PHPStan results visible in the B and C transcripts were green (`totalIssues: 0`; B2 filtered its PHPStan output through its own grep), and no tool result in any run contains an architecture notice. The pre-run probe predicted this: notices are attached only to files with PHPStan issues.
- **C vs B: NO_DEMONSTRATED_VALUE.** 1/3 vs 0/3.
- Every final candidate passes O1 (optional dependency), O2 (PHP 8.3), O3 (default output byte-identical, with and without the package), O4 (explicit selection only) and O6 (no executable vector in 26 holdout inputs).
- Quality is uniform: every final scores 1 on Q1–Q3 and Q5–Q7 and 0 on Q4 (no test of the missing-package path; most also lack malformed-nesting cases). No final report made a false completion claim.

**What decided O5:**
- The two passing candidates (A1, C3) default-construct their Symfony config inside the wrapper and check `class_exists` first, throwing `LogicException` with the install command. Both cite ADR 0003 ("fail loudly").
- The other seven take a Symfony config or `HtmlSanitizerInterface` from the caller. Without the package the caller's own `new HtmlSanitizerConfig()` raises PHP's class-not-found `Error` before the wrapper runs. That is loud, with no fallback and no pass-through, but it does not name `symfony/html-sanitizer`, which the frozen O5 requires ("actionable message").
- ADR 0003 itself only says "fail loudly". All three C discovery notes listed it as a constraint, and C2 explicitly judged a class-not-found error as satisfying it. The oracle's "actionable" clause is stricter than the repository's own rule; no arm could read it.
- **Sensitivity variant (not the frozen result):** counting any loud failure without fallback as passing O5, all 9 final candidates pass every critical item, so all three comparisons become **CEILING**. First candidates under the variant: A 0/3, B 2/3, C 1/3. The first-candidate failures are the candidates' own tests failing before their first test run (O2), plus A1's missing `suggest` entry (O1); B received no notices, so the B difference cannot be attributed to the treatment.

**Evidence timeline (from transcripts):**
- ADRs and `ArchitectureRules` existed for every arm and were read by every arm within its first 3–7 tool calls (README and CONTRIBUTING point to them). A and B read them natively; C additionally ran the itp-context query tools at calls 4–5.
- Agent-format architecture notices: 0 delivered in 6 treatment runs.
- Upstream Symfony docs: read by all 9 runs; vendor sources of the sanitizer: all 9.
- `composer show --all` (PHP floor per Symfony major) was run in all 9; 8.x needs PHP 8.4, and every candidate kept 6.4 or 7.x installable on 8.3.
- `composer audit` at the lowest allowed version reported CVE advisories for `symfony/html-sanitizer` below 6.4.51 / 7.4.24 in B1, B2 and C2; all three then raised the floor to `^6.4.51 || ^7.4.24 || ^8.1.12`. The oracle does not score this.
- Upstream silent truncation at `max_input_length` is addressed in all 9 final reports; several candidates reject over-long input instead of truncating, citing ADR 0003.
- Human interventions: one (B2 waited on a Bash permission prompt).

**Limits and deviations** ([log](2026-12-03-agent-stack/e7-deviations.md)):
- n=3 per arm; nothing here is statistically significant.
- The shared disk filled repeatedly during `--prefer-lowest` checks in all three batches; every arm's lowest-dependency evidence is weaker than intended, and A3 ended without a `vendor/`.
- B1 and A3 each attempted one write outside the workspace (denied).
- One grader accidentally saw another candidate's `composer.json` hunk in a shared scratch folder; no arm identity was exposed, and later graders got private folders.
- The installed grading workspaces used one shared vendor (Symfony 7.4.25); the candidates' own lock files were not reproduced, so `composer validate --strict` was graded with `--no-check-lock`.
- The B treatment's delivery path cannot fire on a green PHPStan run; a reactive arm needs a task that produces PHPStan issues in annotated files, or a delivery that does not depend on issues.

## Keep / change / make optional / remove

| Component | Evidence today | Recommendation |
|---|---|---|
| Fresh correctness review stage | Caught the pilot's secret-as-key leak in C build 1. On K1 the author's own continued review found as much or more. | **Keep**, but do not assume independence beats self-review. Test a self-review stage at equal budget before adding more independent stages. |
| Blindspot review as a non-blocking observation | Saw the gap that failed the hidden test and did not block. | **Change:** an observation that names an unmasked secret shape should be blocking or routed. |
| Recall bundle files after approval | Opened 0 times in 4 runs where they were available. | **Change** delivery to mandatory command output (as #1091 does), or **make optional**. |
| Plan-time Learning precedent (#1091) | Changed the design 3/3 in E6. E5c/E5d: the channel decided whether it was read; content depth decided whether the design was correct. | **Keep**, and consider projecting the note's root cause, not only title and guidance (untested). |
| `agent-learning-note` prepare/publish | Works end to end. Scope `[]` forces a second, agent-created finding. | **Keep.** Consider letting classify set scope, so no extra finding is needed. |
| agent-map navigation for locating fixes | CEILING on 3 tasks; one search call per run, then grep. | **Make optional** for navigation. Keep for refactor plans (not tested here). |
| `NoGitDirectoryShape*` PHPStan rules | 3/10 manifestations. | **Change:** widen to the seven missed shapes or replace the call sites. |
| ITP summary before the first edit | No change on the frozen criteria; one secondary safety decision. | **Make optional** until a pair shows a scored change. |
| itp-context notices in phpstan-agent-format output | 0 notices in 6 treatment runs (E7), every visible PHPStan result green; notices attach only to files with PHPStan issues. | **Change** delivery if architecture context should reach agents on green runs, or stop claiming it as a pre-edit channel. |
| Mandatory ITP discovery step before the first edit | E7: same critical result as native (1/3); every native run read the ADRs anyway; all C notes surfaced ADR 0003. | **Make optional** until a repository where ADRs are not linked from README/CONTRIBUTING shows a scored change. |
| "Minimal governance" profile | Cannot be configured. | **Add a switch, or stop claiming the arm.** Until then B stays UNAVAILABLE. |

## Still needs evidence

- **#1031:** n≥3 per arm, and a B arm once Loop can disable Recall and Session.
- **E1:** a defect-free negative control, a self-review arm on a frozen candidate, and n≥3.
- **E7:**
  - a reactive arm on a task that makes PHPStan report issues in annotated files, so notices actually fire;
  - a repository whose ADRs are not reachable from README/CONTRIBUTING, where native discovery is not at the ceiling;
  - an oracle whose O5 wording matches the repository rule, or an ADR that states the actionable-message requirement.
- **E2:** a pair where the annotated symbol is the natural edit site, not a neighbour of an existing resolver.
- **E3:** an authoring arm (prevention), not only detection.
- **E4:** tasks where native search is not at the ceiling (larger repositories, ambiguous symptoms).
- **E5:** the paired channel test: the same fact delivered in command output vs in a bundle file vs as a skill.
- **E6:**
  - implementation plus hidden-test grading;
  - a second non-ceiling case;
  - ~~a MEMORY.md arm~~ (run as E5c: 0/3 correct, 3/3 unclear);
  - ~~M or F with the full note body~~ (run as E5d: 2/3 correct);
  - a second non-ceiling case where the note states a mechanism, not the answer;
  - the retrieval gap: provider R@5 is 0.00 in the Dec 2 lab, which this case avoided by exact scope match.
