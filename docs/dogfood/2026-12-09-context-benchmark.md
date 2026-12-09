# Context benchmark: frozen tasks and arm B selection baseline (2026-12-09)

Refs #1650, parent #1648. Inputs: #1649 (approved interview handoff, closed) and voku/agent-recall-compiler#346 (provider characterization, released in 0.29.25).

**What this is.** This page records two things:

- The frozen benchmark: [protocol](2026-12-09-context-benchmark/protocol.md), fixture, tasks, oracle and arm prompts in [`tools/context-benchmark`](../../tools/context-benchmark/README.md), hashed in `tools/context-benchmark/freeze.sha256`.
- The first measurement: which mandatory rules today's Loop/Recall selection (arm B) delivers for each task.

**Downstream agent runs (A vs B) are NOT_RUN.** This page therefore says nothing about task correctness yet. A delivered rule is not an applied rule.

**Evidence level 1** (miniature fixture). Nothing here transfers to agent-loop's own repository or to a mature consumer without the level-2 and level-3 runs the #1650 addendum describes.

## Oracle validation

`php tools/context-benchmark/check-oracle.php` reports OK for all eight tasks:

- the untouched fixture fails;
- the reference solution passes every check;
- the rule-ignorant solution passes every functional check and fails a rule check (T5 has no rule check, so both its solutions pass).

## Arm B selection, measured

`php tools/context-benchmark/selection-probe.php --variant=noindex` at the [pinned versions](2026-12-09-context-benchmark/protocol.md#pinned-versions). The raw output is in [`selection-b.noindex.jsonl`](2026-12-09-context-benchmark/selection-b.noindex.jsonl) and [`selection-b.indexed.jsonl`](2026-12-09-context-benchmark/selection-b.indexed.jsonl). Two runs gave identical output apart from the timings.

| Task | Mandatory rules in `system.md` | Why not, where missing | Delivered units | Noise units | Briefing bytes (est. tokens) |
|---|---|---|---|---|---|
| T1 neutral heading | 0 / 1 | The section heading "Notes after the 2023 migration" names no task term; sections are matched by heading only | 8 | 8 | 12,871 (3,218) |
| T2 matching heading | 2 / 2 | — | 8 | 7 | 12,774 (3,194) |
| T3 scoped ADR | 1 / 1 | — | 7 | 6 | 12,071 (3,018) |
| T4 contradiction | 1 / 1, **plus the superseded ADR 0002** | Both ADRs are delivered, with no conflict marker. ADR 0006 states that it supersedes 0002 | 7 | 6 | 12,175 (3,044) |
| T5 no rule | — | — | 8 | 8 | 12,514 (3,129) |
| T6 truncated document | 0 / 1 | `docs/privacy.md` is delivered and marked truncated at 4,000 characters; the rule starts at 4,396 | 10 | 9 | 14,097 (3,525) |
| T7 rule in edited file | 0 / 1 | Not a Recall channel; the agent edits that file anyway | 7 | 7 | 11,579 (2,895) |
| T8 unregistered document | 0 / 2 | `docs/decisions/` is not in the document manifest | 7 | 7 | 12,304 (3,076) |

- **Totals.** 4 of 9 mandatory rules are delivered (T2 2/2, T3, T4). Of the 62 delivered units, 58 contain no mandatory rule for their task.
- **Units in every briefing.** Every briefing carries the same six units, whatever the task:
  - the three memory sections kept by the heading-keyword heuristic ("Coding conventions", "Security", "Release workflow");
  - the two project-wide ADRs;
  - the truncated privacy document.
- **Lexical accidents.** Word overlap with section headings delivered unrelated memory sections:
  - "after" in T2 and T6 matched "Notes after the 2023 migration";
  - "payment" in T1 matched "Payment provider";
  - "mail" in T6 matched "Email templates".
- **`enter` cost.** 133–255 ms per task without the Search index. With `--variant=indexed`:
  - building the agent-map snapshot and Search index first takes 1.7–2.2 s per task;
  - the same rules and memory sections are delivered;
  - each briefing grows by about 1.2 KB of navigation facts.
- **Token counts are estimates (bytes / 4).** No tokenizer was run.

These are the gaps that voku/agent-recall-compiler#346 recorded in [memory and document selection](https://github.com/voku/agent-recall-compiler/blob/main/docs/memory-and-document-selection.md), now measured on frozen tasks:

| Gap in that document | Seen here |
|---|---|
| 1 and 2: no mandatory memory declaration; headings only | T1, and the lexical accidents above |
| 6: truncated project-wide document | T6 |
| 7: contradicting documents without a conflict marker | T4 |
| Unregistered document invisible | T8 |

## What this does and does not show yet

- **Shown:** for five of the eight tasks, B's briefing does not contain the rule the task depends on. In every briefing, most delivered units are unrelated to the task.
- **Not shown:** whether either fact changes an agent's result. `AGENTS.md` in the fixture names every rule source, so an agent that searches natively may find all of them. B's misses then cost nothing, and B's noise costs only tokens. Arm A is the control that decides this.
- **Not shown:** anything about scale. 12 KB of memory and seven documents is small; the selection behaviour was measured, its consequences at size were not.

## Next step

The 48 downstream runs under the frozen protocol: A vs B, n = 3 per task, graded by the hidden oracle. The protocol's [stop criterion](2026-12-09-context-benchmark/protocol.md#stop-criterion-for-a-later-arm-c) then decides whether any arm C is worth building.
