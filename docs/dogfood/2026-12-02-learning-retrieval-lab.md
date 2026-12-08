# Learning-retrieval lab (2026-12-02, #457, GH-457-G)

**Question:** which strategy finds the past learnings that matter for a planned change, and how does today's Recall compare? The maintainer asked for graph-based learning discovery to be explored against alternatives, with temporal leakage removed and negative results recorded.

**Reproduce:**

```bash
python3 tools/learning-retrieval/lab.py --repo . --ref 531a13d039c615e1635f4c8518b42dcfd58d688c                         # availability=ref
python3 tools/learning-retrieval/lab.py --repo . --ref 531a13d039c615e1635f4c8518b42dcfd58d688c --availability created  # local workspace view
```

- Both ran at `origin/main` = `531a13d0`, with numpy 2.1.3 and scikit-learn 1.5.2 for LSA.
- The first run builds one agent-map snapshot per query (about 10 s each). With a warm cache a run takes about 20 s, plus the Git history walk.
- `tools/learning-retrieval/README.md` defines the inputs, the ground truths and the metrics.

## How the numbers changed while the lab was hardened

The changes below are recorded so that the first numbers in #457 are not reused.

| Round | Change | Effect |
|---|---|---|
| 1 (issue comment 7336489632) | **Leakage:** citing commit subjects were input; the subject alone finds the cited unit at R@5 0.58. | Subjects removed. |
| 1 | **Leakage:** the code graph was today's map. | Rebuilt per query at the commit before the query. |
| 1 | **Overfitting:** fusion weights tuned on dev scored R@5 0.19 on holdout, against 0.36 with equal weights. | Only untuned fusions are kept. |
| 2 (correctness review) | **Duplicate B1 queries:** a finding in several proposal groups became several queries, one of them in both dev and holdout. 28 queries were really 24. | One query per finding, ids asserted unique. |
| 2 | **Old unit versions:** units were read at their post-move version, 47 of 112 of them, with redacted text and a renamed task id. | First committed version, following renames. |
| 2 | **Same-task citations:** B2 citing commits could cite their own task's findings. | The commit's tasks are excluded. |
| 2 | **Hollow determinism check:** 13 of 16 strategies were not really rechecked. | Every strategy now reruns on independently recomputed signals. |
| 2 | **Rejected proposals** counted as ground truth. | Left out. |
| 3 | **Availability:** a finding counted as available from its `created_at`, but many findings reached `main` days to weeks later. | Default now: available once committed on the ref. |

## Results

`all` = all measurable queries. A query is measurable when at least one relevant unit was available at its time. Holdout is the newest 40%.

**Corpus `raw` (findings + notes), `--availability=ref`.** 19 queries (B1 10, B2 9), of which 11 are measurable (B1 2, B2 9); holdout 8.

| Strategy | R@5 all | R@5 holdout | R@10 all | MRR all | R within 1,000 tokens | R within 2,000 tokens |
|---|---|---|---|---|---|---|
| Recall note provider only (`LearningNoteRecallProvider`) | **0.00** | 0.00 | 0.00 | 0.00 | 0.00 | 0.00 |
| most recent first | 0.18 | 0.13 | 0.33 | 0.18 | 0.09 | 0.18 |
| exact scope prefix | 0.09 | 0.06 | 0.18 | 0.15 | 0.09 | 0.18 |
| code graph, depth 2 | 0.09 | 0.06 | 0.27 | 0.16 | 0.05 | 0.18 |
| co-change | 0.14 | 0.13 | 0.35 | 0.16 | 0.05 | 0.23 |
| domain terms of planned files (BM25) | 0.38 | 0.46 | 0.44 | 0.28 | 0.33 | 0.41 |
| terms + graph-neighbour terms | **0.52** | 0.58 | 0.62 | 0.33 | 0.33 | 0.46 |
| local LSA | 0.50 | **0.63** | **0.68** | **0.36** | 0.33 | 0.44 |
| exact scope first, then terms | 0.09 | 0.06 | 0.35 | 0.20 | 0.09 | 0.18 |
| RRF equal weights + LSA | 0.38 | 0.46 | 0.62 | 0.28 | 0.24 | 0.41 |
| RRF + LSA + recency | 0.44 | 0.42 | 0.62 | 0.24 | 0.23 | 0.50 |
| RRF + LSA, MMR diversity | 0.12 | 0.10 | 0.50 | 0.24 | 0.09 | 0.20 |

**Corpus `raw`, `--availability=created`.** 21 measurable queries (B1 10, B2 11); holdout 9.

| Strategy | R@5 all | R@5 holdout | R@10 all | MRR all | R within 1,000 tokens | R within 2,000 tokens | paired vs exact scope |
|---|---|---|---|---|---|---|---|
| Recall note provider only | **0.00** | 0.00 | 0.00 | 0.00 | 0.00 | 0.00 | 0/7 |
| most recent first | 0.29 | 0.11 | 0.56 | 0.31 | 0.26 | 0.36 | 4/5 |
| exact scope prefix | 0.25 | 0.06 | 0.32 | 0.24 | 0.18 | 0.30 | baseline |
| code graph, depth 2 | 0.27 | 0.06 | 0.39 | 0.22 | 0.16 | 0.32 | 1/0 |
| co-change | 0.29 | 0.11 | 0.47 | 0.23 | 0.16 | 0.34 | 2/0 |
| **domain terms (BM25)** | **0.61** | 0.46 | 0.71 | 0.48 | **0.48** | **0.63** | 10/1 |
| terms + graph-neighbour terms | 0.54 | 0.46 | **0.80** | 0.48 | 0.48 | 0.56 | 9/2 |
| local LSA | 0.58 | **0.50** | 0.75 | **0.51** | 0.44 | 0.60 | 11/2 |
| exact scope first, then terms | 0.47 | 0.11 | not recorded | not recorded | not recorded | not recorded | 5/0 |
| **RRF equal weights + LSA** | 0.59 | 0.46 | 0.67 | 0.49 | 0.47 | 0.62 | **9/0** |
| RRF + LSA, adaptive cut | 0.59 | 0.46 | 0.67 | 0.49 | 0.47 | 0.62 | 9/0, **21 units instead of 38** |
| RRF + LSA, MMR diversity | 0.45 | 0.19 | 0.64 | 0.49 | 0.39 | 0.47 | 6/0 |

Further run facts:
- **Bootstrap 95% CI of R@5 (created):**
  - exact scope: [0.10, 0.44]
  - terms: [0.43, 0.79]
  - RRF + LSA: [0.39, 0.78]
  - random: [0.02, 0.28]
- **Determinism:** every strategy ranks identically when rerun on independently recomputed signals, and three full runs with different `PYTHONHASHSEED` values gave byte-identical JSON apart from the timings.
- **Runtime:** about 35–45 ms per query for all signals together, in Python, with a warm snapshot cache.

## What this means

1. **Recall's note provider delivered nothing relevant in any measurable case,** under both availability views: no note derived from the relevant findings existed at the query time. This is a statement about `LearningNoteRecallProvider` only. Production Recall also serves `MEMORY.md` (`MemoryRecallProvider`) and active guidance from applied proposals (`LearningRecallProvider`), and the lab models neither: memory rows and proposals are never candidates. At least one measured case got its lesson through such a channel: holdout query `B2:25cd95c3be` has `finding.2026-08-14.892b26` as relevant, and that finding's applied `proposal.2026-08-14.d7d793` put "Dogfood runners are orchestration only" into `MEMORY.md` on 2026-08-14 (`e05cf7d2`). How many other queries had their lesson in `MEMORY.md` or active guidance was not measured. So the 0.00 says the note path alone did not carry these findings; it does not say the knowledge never reached the agent, and it does not rank curation against ranking as the larger gap.
2. **Domain vocabulary beats paths.** Terms of the planned files, or local LSA, find two to five times more relevant learnings than the exact scope prefix. This also holds at a **constant token budget**: within 1,000 tokens, 0.48 against 0.18 (created view). The gain is not just more context.
3. **Giving exact scope precedence is the weakest term strategy on holdout.** "Scope first, then terms" stays at the scope baseline on holdout in the ref view (0.06) and barely above it in the created view (0.11 against 0.06). Over all queries it does better: 0.47 R@5 in the created view (0.78 on B1), above exact scope, recency, graph, co-change and random. Scope is one weak signal and should not be a gate.
4. **The historically correct code graph adds nothing as a ranking signal** (0.09 or 0.27, equal to scope). Graph-neighbour terms help R@10 and, in the ref view, R@5. The graph's value here is vocabulary widening, not ranking.
5. **Fusion is robust, not best.** Equal-weight RRF with LSA never loses against scope (9/0), but plain terms or LSA alone rank higher in the ref view. Fusion averages away the stronger signals when the weaker ones are noise. The adaptive cut halves the units at the same recall.
6. **Negative results:**
   - MMR diversity lowers recall in both views.
   - Recency helps citations and hurts pattern recurrence.
   - Dev-tuned weights overfit (round 1).
   - Exact class names and reverse dependencies alone were useless (round 1).

## Limits

- **Very small sample.** 11 or 21 measurable queries from one repository, with wide intervals; in the ref view only 2 B1 queries remain. This shows a consistent direction, not a size of effect.
- **Bias towards text strategies.** B1 groups were formed by people or reviews reading the texts. B2 citations are independent and point the same way.
- **B2 inputs come after the fact:** they are the commit's change set, not a planned scope.
- **B1 inputs assume the finding's scope was planned.** The scope is recorded with the finding.
- **No pretrained embeddings:** `huggingface.co` is refused by this environment's proxy. LSA trained per query on the local corpus is the stand-in, and its similarity stays advisory.
- **Only one Recall channel modelled.** The Recall baseline is the note provider; other channels, including `MEMORY.md`, applied-proposal guidance and agent-recall-compiler's scoped-document, task-context and Kanban-context providers, are not candidates, so lessons delivered there count as misses for every strategy.
- **No effect on later tasks measured.** Whether a retrieved learning changes a later agent's decision or result needs #457 Stage B: a treatment/control run on independent tasks with the oracle written first.

## Connected-knowledge probes (round 1, same data)

These counts come from ad hoc round 1 queries over the same corpus and code graph. `lab.py` does not compute them, so they are not reproducible with this tool.

- **Enforcement claims:** 44 of 45 "Enforced by `XTest::testY`" claims in archived findings resolve in the current code graph. The other one names a test in agent-learning. There are no stale enforcement claims today.
- **Recurring patterns without a check:** nine patterns recur across 2 or more tasks without a test-enforced finding, led by `evidence.exit.code.is.not.a.gate` (4 tasks). They are candidates for `agent-hard-constraint-author`, each to be checked for deterministic testability.
