# Learning-retrieval lab, rounds 1 and 2 (2026-12-02, #457, GH-457-G)

**Question:** which strategy finds the past learnings that matter for a planned change, and how does today's Recall compare? The maintainer asked for graph-based learning discovery to be explored against alternatives, with temporal leakage removed and negative results recorded.

**Reproduce:**

```bash
python3 tools/learning-retrieval/lab.py --repo . --ref 531a13d039c615e1635f4c8518b42dcfd58d688c
```

- Round 2 below ran at `origin/main` = `531a13d0`, with numpy 2.1.3 and scikit-learn 1.5.2 for LSA.
- The first run builds one agent-map snapshot per query, about 10 s each; later runs read the cache and take about 20 s.
- `tools/learning-retrieval/README.md` defines the inputs, the ground truths and the metrics.

## Data

- **Learning units:** 111 (findings and notes, each in its first committed version).
- **Queries:** 28.
  - **B1, pattern recurrence (15):** findings of different tasks that a proposal groups under one `pattern_key`. Input is the later finding's scope only.
  - **B2, citation (13):** commits citing an existing learning id. Input is the commit's changed files.
- **Split by time:** dev 16, holdout 12.
- **Code graph:** per query, at the commit before the query time.
- **Production comparison:** 8 published notes, the corpus production Recall serves.

## Round 1 (issue comment 7336489632): leakage found

- **Citing subjects leak.** A citing commit's subject alone found the cited unit at Recall@5 0.58, because the subject repeats the learning. Subjects and bodies are no longer input.
- **The graph came from today's map.** Round 1 used the current map, which leaks future code into past queries. Round 2 rebuilds the graph per query.
- **B1 inputs included later commits.** Round 1 added commits made during the task. Round 2 uses the planned scope only.
- **Dev-tuned weights overfit.** A fusion grid-tuned on dev scored Recall@5 0.19 on holdout against 0.36 with equal weights. Round 2 uses no tuned weights.

## Round 2 results (raw corpus)

| Strategy | R@5 all (holdout) | R@10 all | MRR all | R within 1,000 tokens | R within 2,000 tokens | paired vs exact scope (wins/losses) |
|---|---|---|---|---|---|---|
| production Recall (notes only) | **0.00 (0.00)** | 0.00 | 0.00 | 0.00 | 0.00 | 0/13 |
| random | 0.15 (0.10) | 0.46 | 0.13 | 0.01 | 0.25 | 5/10 |
| most recent first | 0.31 (0.31) | 0.52 | 0.42 | 0.30 | 0.37 | 8/10 |
| exact scope prefix | 0.35 (0.19) | 0.39 | 0.31 | 0.26 | 0.38 | baseline |
| code graph, depth 2 | 0.36 (0.19) | 0.45 | 0.31 | 0.24 | 0.39 | 1/0 |
| co-change | 0.41 (0.28) | 0.54 | 0.32 | 0.24 | 0.45 | 4/0 |
| **domain terms of planned files (BM25)** | **0.62 (0.42)** | 0.72 | 0.52 | **0.52** | **0.64** | 12/2 |
| terms widened by graph neighbours | 0.58 (0.47) | 0.79 | 0.52 | 0.52 | 0.59 | 11/3 |
| local LSA | 0.59 (0.44) | **0.80** | 0.55 | 0.46 | 0.60 | 13/3 |
| exact scope first, then terms | 0.51 (0.19) | 0.67 | 0.42 | 0.33 | 0.54 | 5/0 |
| RRF, equal weights (scope, graph, co-change, terms) | 0.58 (0.40) | 0.67 | 0.49 | 0.35 | 0.59 | 9/0 |
| **RRF, equal weights + LSA** | **0.63 (0.49)** | 0.69 | **0.57** | 0.46 | 0.64 | **11/0** |
| RRF + LSA + recency | 0.60 (0.47) | 0.73 | 0.54 | 0.49 | 0.62 | 10/0 |
| RRF + LSA, MMR diversity | 0.50 (0.26) | 0.65 | 0.55 | 0.42 | 0.51 | 6/0 |
| RRF + LSA, adaptive cut | 0.63 (0.49) | 0.69 | 0.57 | 0.46 | 0.64 | 11/0, **half the units returned** (21 vs 40) |

- **Bootstrap 95% CI of R@5:**
  - exact scope: [0.20, 0.51]
  - terms: [0.46, 0.77]
  - RRF + LSA: [0.47, 0.77]
  - random: [0.04, 0.27]
- **Determinism:** every strategy gives identical rankings on a second run. LSA uses a fixed seed.
- **Runtime:** about 40 ms per query for all signals together, in Python, with a warm snapshot cache.

## What this means

1. **Production Recall delivered nothing relevant in all 28 cases.** It serves only published notes, and at each query time no note existed that was derived from the relevant findings. The knowledge was there, as findings, but never reached the agent. This is the largest gap, and it is about the curation path (findings → notes), not ranking.
2. **The path scope is a weak primary key.** Domain terms of the planned files nearly double recall at top 5, and also at a **constant token budget** (0.52 against 0.26 within 1,000 tokens), so the gain is not just more context.
3. **Giving exact scope precedence hurts.** "Scope first, then terms" falls back to the scope baseline on holdout (0.19). Scope should be one signal in an equal fusion, not a gate.
4. **The code graph adds almost nothing as a ranking signal once it is historically correct** (0.36 against 0.35). The small gain in round 1 came partly from future code. Graph-widened vocabulary helps R@10 and holdout R@5 a little; otherwise the graph is not worth a dependency for this purpose.
5. **Equal-weight fusion with local LSA is the most robust choice.** It never loses against exact scope (11/0) and has the best MRR. The adaptive cut keeps its recall with half the units, so it cuts context without losing relevant learnings.
6. **Negative results:**
   - MMR diversity reduces recall.
   - Recency helps citations (B2) and hurts pattern recurrence (B1), so it is roughly neutral overall.
   - Reverse dependencies alone, and exact class names in learning text, were useless (round 1).
   - Dev-tuned weights overfit (round 1).

## Limits

- **Small sample:** 28 queries from one repository; the confidence intervals overlap partly.
- **Bias towards text strategies:** B1 groups were formed by people or reviews reading the texts. B2 citations are independent of that and point the same way (terms 0.33 against scope 0.19 at R@5).
- **B2 inputs come after the fact:** they are the commit's own change set, not a planned scope.
- **No pretrained embeddings:** `huggingface.co` is refused by this environment's proxy. LSA trained on the local corpus is the stand-in.
- **No effect measured on later tasks:** whether a retrieved learning changes a later agent's decision or result needs #457 Stage B, a treatment/control run on independent tasks with the oracle written first.

## Connected-knowledge probes (round 1, same data)

- **Enforcement claims:** 44 of 45 "Enforced by `XTest::testY`" claims in archived findings resolve in the current code graph. The other one names a test in agent-learning. There are no stale enforcement claims today.
- **Recurring patterns without a check:** nine patterns recur across 2 or more tasks without a test-enforced finding, led by `evidence.exit.code.is.not.a.gate` (4 tasks). They are candidates for `agent-hard-constraint-author`, each to be checked for deterministic testability.
