# Independent retrieval lab rerun, 13 December 2026

[Issue #1421](https://github.com/voku/agent-loop/issues/1421) asked for an independent run of the graph and latent semantic analysis (LSA) rows in the [2 December report](2026-12-02-learning-retrieval-lab.md). This addendum preserves the original measurements.

The four previously unrecorded cells for **scope first, then terms** under created-time availability are **0.67** recall at 10, **0.38** mean reciprocal rank, **0.28** recall within 1,000 tokens and **0.52** within 2,000 tokens. The paired comparison at five results still gives five wins and zero losses against exact scope across 21 measurable queries.

## Evidence and limits

Both views used 111 units including eight curated notes. The lab built 19 distinct historical PHP relation snapshots across the two runs. Both reported zero empty-graph queries and zero creation-time fallbacks. Every strategy below passed the lab's independent ranking recomputation.

- With availability on the Git ref, 11 of 19 queries had available relevant material, including eight in the holdout.
- With availability at creation, all 21 queries were measurable, including nine in the holdout. The extra queries and different availability mean these two rows of evidence cannot isolate a change in ranking quality.

Depth-two graph recall at five on the holdout was 0.06 in both views. LSA reached 0.625 and 0.50 respectively. These small historical samples measure ranking against past citations. They cannot establish whether presenting a result changed a developer decision or prevented a defect.

## Raw corpus results

All columns except holdout use all measurable queries. The last two columns use estimated token budgets. The lab divides each unit’s character count by four and stops before the first unit that would exceed the budget. It uses no model tokenizer. Values use Python fixed-point formatting with two decimal places.

| Availability | Strategy | R@5 | Holdout R@5 | R@10 | MRR | 1,000 tokens | 2,000 tokens |
|---|---|---:|---:|---:|---:|---:|---:|
| ref | `graph_d2` | 0.09 | 0.06 | 0.27 | 0.16 | 0.05 | 0.18 |
| ref | `terms_graph` | 0.52 | 0.58 | 0.62 | 0.33 | 0.33 | 0.45 |
| ref | `lsa` | 0.50 | 0.62 | 0.68 | 0.36 | 0.33 | 0.44 |
| ref | `scope_first_then_terms` | 0.09 | 0.06 | 0.35 | 0.20 | 0.09 | 0.18 |
| ref | `rrf_equal_lsa` | 0.38 | 0.46 | 0.62 | 0.28 | 0.24 | 0.41 |
| ref | `rrf_equal_lsa_recency` | 0.44 | 0.42 | 0.62 | 0.24 | 0.23 | 0.50 |
| ref | `rrf_lsa_mmr` | 0.12 | 0.10 | 0.50 | 0.24 | 0.09 | 0.20 |
| created | `graph_d2` | 0.27 | 0.06 | 0.39 | 0.22 | 0.16 | 0.32 |
| created | `terms_graph` | 0.54 | 0.46 | 0.80 | 0.48 | 0.48 | 0.56 |
| created | `lsa` | 0.58 | 0.50 | 0.75 | 0.51 | 0.44 | 0.60 |
| created | `scope_first_then_terms` | 0.47 | 0.11 | 0.67 | 0.38 | 0.28 | 0.52 |
| created | `rrf_equal_lsa` | 0.59 | 0.46 | 0.67 | 0.49 | 0.47 | 0.62 |
| created | `rrf_lsa_adaptive` | 0.59 | 0.46 | 0.67 | 0.49 | 0.47 | 0.62 |
| created | `rrf_lsa_mmr` | 0.45 | 0.19 | 0.64 | 0.49 | 0.39 | 0.47 |

Two displayed values differ from the original ref table. LSA holdout R@5 is exactly 0.625, printed here as 0.62 and previously as 0.63. Graph-neighbour terms recall at 2,000 tokens is 0.454545… here (0.45 versus 0.46). The original unrounded output is unavailable, so the cause of the second difference is unresolved. The created-view adaptive fusion returned 443 units across 21 queries versus 796 for equal-weight fusion, reproducing the rounded means of 21 and 38.

## Replay

Use the [lab](../../tools/learning-retrieval/README.md) at agent-loop `70b1cb5c` with its dependencies installed. The corpus ref stays fixed. This rerun used Python 3.12.14, NumPy 2.3.5, scikit-learn 1.8.0, PHP 8.5.13 and agent-map 0.26.8. The original report used NumPy 2.1.3 and scikit-learn 1.5.2. This is a separate execution of the same lab with different dependencies. No ranking or evaluation code changed.

```bash
export OPENBLAS_NUM_THREADS=1 OMP_NUM_THREADS=1
cache=$(mktemp -d)
for view in ref created; do
  python3 tools/learning-retrieval/lab.py --repo . \
    --ref 531a13d039c615e1635f4c8518b42dcfd58d688c \
    --availability "$view" --cache "$cache" --json > "$cache/$view.json"
done
```

Check `lsa` and `snapshots` are true. Under `corpora.raw`, read `all` and `holdout` by strategy ID. The metric keys are `r5`, `r10`, `mrr`, `r@1000tok` and `r@2000tok`. The pair counts are under `paired_vs_exact_scope`.

A second pass using the same snapshot cache and `PYTHONHASHSEED=123` reproduced both full JSON reports after excluding `ms_per_query`. This checks repeatability with a warm cache. Only the first pass rebuilt the historical graphs.
