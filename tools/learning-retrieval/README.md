# Learning-retrieval lab

A dev-only tool (#457, GH-457-G) that measures how well different strategies find **past learnings that matter for a planned change**. It decides nothing, writes no learning artifact and is not part of any CI job or production autoload. Probabilistic similarity is reported as a ranking signal only, never as evidence or authority.

```bash
python3 tools/learning-retrieval/lab.py --repo . --ref origin/main            # text tables
python3 tools/learning-retrieval/lab.py --repo . --ref origin/main --json     # machine-readable
```

Requirements:
- `git` and `php` (it calls `bin/agent-loop map build` for snapshots).
- A repository whose learning corpus is committed under `.agent-loop/learning`.
- `numpy` and `scikit-learn` are optional. Without them the LSA strategy is skipped and the tool prints that.

There is no network access and no external model.

## Inputs, read at `--ref`

- **Learning units.** Every finding (except `candidate`) and every LearningNote, each in the version **first committed**, following renames (archive and consolidate moves). Later edits, such as archive reasons or redactions, are not visible to queries.
  - A unit is **available** from the author time of its first commit, or from its `created_at` if that is later (the author time can precede the merge into `--ref`; a review probe measured at most 0.395 days on this repository, which the tool itself does not report) (`--availability=ref`, the default; this is an agent working on the ref).
  - `--availability=created` uses `created_at`, which models a workspace that already holds the unit. A unit without `created_at` falls back to the author time of its first commit in both views; the output counts those units as `created_at_fallback_units`.
  - Proposals are read at `--ref`, only to build the ground truth. Rejected proposals are left out, because a rejected consolidation is no evidence that its findings share a lesson.
- **Git history.** Used for co-change, citations and the commit just before each query.
- **Code graph.** agent-map PHP relations, rebuilt **per query at the last commit before the query time**. The tool uses a temporary worktree, `bin/agent-loop map build --paths=src,tests` and caches the result in `build/learning-retrieval-cache`, keyed by commit and `--map-paths`. The snapshot worktree links today's `vendor/`, so each historical map is built with the current agent-map version. `--no-snapshots` uses the current map instead and is marked as leaking future code. A query older than every commit on `--ref`, or a citing commit at a shallow-clone boundary, gets an empty code graph; the output counts those queries as `empty_graph_queries`. A failing snapshot build ends with a message that names the commit, not a traceback.

## Ground truths (never produced by the tool)

**B1, pattern recurrence.** A proposal groups findings of different tasks under one `pattern_key`, a consolidation made by a person or a review.
- For each later task's finding, the earlier group members from other tasks are relevant, plus notes created from them before the query time.
- A finding in several groups is one query, and its relevant units are the union over those groups. Query ids are unique, and the tool asserts that.
- Input: that finding's `scope` only, which is the planned files of its task. Commits made during the task are not used.

**B2, explicit citation.** A commit on `--ref` cites a finding, note or proposal id that existed at least an hour before it. A proposal counts as its source findings.
- Input: the commit's code/doc files. These are known only after the fact, so B2 is reported separately.
- The commit's own tasks are the known task ids its message names. Units of those tasks are neither candidates nor relevant.
- The code graph is taken at the citing commit's first parent.
- The commit subject and body are **never** used as input, because the citing text repeats the cited learning (measured leakage: Recall@5 0.58 from the subject alone).

**B3, same-issue carry-over.** A B1 or B2 relevant unit whose task belongs to the same issue as the query's task, for example `GH-1403-B` for a `GH-1403-C` commit. That is a follow-up slice continuing the same work, usually hours later, not a lesson recurring in other work, so it is split off and reported on its own.
- A task's issue is the first group of `--issue-pattern` (default `GH-(\d+)`) matched at the start of its id. A task id without a match has no issue and is never same-issue.
- For B2, the commit's issues are those of its known tasks and every `--issue-pattern` match in its message. A message that names another issue in passing makes that issue's units same-issue too; at `75159a66` no B2 query is affected.
- A query whose relevant units are mixed is split: the other-issue units stay in B1 or B2, the same-issue units form the B3 query with the same inputs.
- B3 is never part of `all`, `dev`, `holdout`, the bootstrap interval, the paired comparison or the timings. Those measure cross-task recurrence only.

**Candidates.** Units created before the query time, from other tasks.

**Corpora.**
- `raw`: findings plus notes, everything that could be offered.
- `curated`: published active notes only, what Recall's note provider (`LearningNoteRecallProvider`) serves today. Production Recall also serves other channels, including `MEMORY.md` (`MemoryRecallProvider`), active guidance from applied proposals (`LearningRecallProvider`), `ScopedDocumentRecallProvider`, `TaskContextRecallProvider` and `KanbanContextRecallProvider`; none of them is modelled, so a lesson delivered through them counts as a miss.

## Strategies

| Name | Signal |
|---|---|
| `baseline_random`, `baseline_recent` | calibration |
| `baseline_learning_note_recall` | notes only; scope prefix or project-wide scope, as `LearningNoteRecallProvider::match` (tags are empty because tasks carry none here) |
| `exact_scope` | scope prefix over findings and notes |
| `graph_d1`, `graph_d2` | weighted code-graph neighbours of the planned files (extends/implements > instantiates > calls > type references > property access), from the per-query snapshot |
| `cochange` | files changed together with the planned files in earlier commits |
| `terms` | BM25 of the domain terms in the planned file names (camel case split) over the learning text, with statistics from the corpus available at query time |
| `terms_graph` | `terms` plus terms of the 15 strongest graph neighbours, at half weight |
| `lsa` | TF-IDF + SVD trained per query on the corpus available then (left out of the run, with a note, without numpy/scikit-learn) |
| `scope_first_then_terms` | exact scope first, then `terms` |
| `rrf_equal`, `rrf_equal_lsa`, `rrf_equal_lsa_recency` | reciprocal rank fusion with equal weights, no tuning |
| `rrf_lsa_mmr` | the fusion with maximal-marginal-relevance diversity |
| `rrf_lsa_adaptive` | the fusion cut where the score falls below 35% of the top score |

## Metrics

- Ranking: Recall@5 and @10, Precision@5, false positives in the top 5, MRR, nDCG@10.
- Cost: recall within a **constant token budget** (1,000 and 2,000 tokens, text length / 4), approximate tokens of the top 5, number of units returned.
- Uncertainty: bootstrap 95% confidence interval of Recall@5, and paired wins/losses against `exact_scope`.
- Determinism: every strategy runs a second time on independently recomputed signals, and the rankings are compared.
- Explainability: the share of top-5 results that carry a stated reason.
- Runtime per query, including all shared signals.

Cross-task queries (B1, B2) are split by time. The newest `--holdout` share (default 40%) is reported apart. No strategy is tuned on it, and the fusions use equal weights on purpose (a grid tuned on dev overfit in round 1).

Not measured: whether a retrieved learning changes a later agent's decision or result. That needs a treatment/control run on independent future tasks (#457 Stage B).

See the [independent graph and LSA rerun](../../docs/dogfood/2026-12-13-learning-retrieval-reproduction.md) for the two historical availability views and the missing scope-first measurements.
