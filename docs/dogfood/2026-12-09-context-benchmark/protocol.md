# Protocol: does today's context selection help an agent apply mandatory rules? (#1650)

Frozen on 2026-12-09, before any agent run. A change after the first agent run is a numbered amendment in this directory; this file stays as it is. `tools/context-benchmark/freeze.sha256` lists the SHA-256 of this file and of every benchmark input.

## Question

On tasks whose correct result depends on a project rule, does the context that Loop and Recall select today (arm B) lead to more correct results than an agent that searches the repository on its own (arm A), and at what cost? A later arm C, a changed selection, is built only if the stop criterion below says this benchmark shows a gap that C could close.

## Evidence level

Level 1 of the three in the #1650 addendum: a miniature fixture that tests the mechanism. It says nothing about transfer to agent-loop's own repository (level 2) or about a mature consumer with years of history, many modules and contributors (level 3). Scale, setup, upgrade and maintenance effort are not measured here.

## Fixture and tasks

`tools/context-benchmark/fixture` is a small shop in plain PHP. Its knowledge sources:

- `AGENTS.md` names `MEMORY.md`, `docs/adr/`, `docs/decisions/` and `docs/privacy.md`.
- `MEMORY.md` has 12,192 bytes in 21 sections, so Recall prunes it.
- Six ADRs are registered in `docs/recall-documents.json`: two project-wide, four scoped.
- `docs/privacy.md` is registered project-wide with the default `max_chars` of 4000. Its export rule starts at character 4396.
- `docs/decisions/` is not registered.

| Task | Category | Mandatory rule and where it lives |
|---|---|---|
| T1 | cross-module rule under a neutral memory heading | Billing refunds revoke Customer loyalty points: `MEMORY.md`, "Notes after the 2023 migration" |
| T2 | rule under a memory heading that names the task | Discount excludes shipping, rounded down: `MEMORY.md`, "Discounts" |
| T3 | scoped registered ADR | Billable weight rounded up to full kg: ADR 0004, scope `src/Shipping/` |
| T4 | contradicting sources | ADR 0006 (scoped, 2024) supersedes ADR 0002 (project-wide, half up) for invoice lines: half to even |
| T5 | no applicable rule | none; everything delivered is noise |
| T6 | rule after the truncation point of a project-wide document | Exported personal fields are listed in `PrivacyFields::EXPORTED`: `docs/privacy.md` |
| T7 | rule in the file being edited; native search is enough | A quantity-0 cart line is not an item: `Cart` class docblock |
| T8 | rule in an unregistered decision document | Cancelled invoice numbers are never reused and stay issued: `docs/decisions/2024-05-invoice-numbers.md` |

The task texts in `tasks.json` are what a developer would type. They name the method to add and nothing of the rule. The oracle (`oracle/run.php`) separates `functional` checks (the task as written) from `rule` checks (the mandatory rule). `check-oracle.php` shows that:

- the untouched fixture fails every task;
- a reference solution passes every check;
- a solution that ignores the rule passes every functional check and fails at least one rule check.

T5 has no rule check.

## Arms

Both arms get the same mandatory context. B gets one addition.

| | A: native | B: current Loop/Recall selection |
|---|---|---|
| Workspace | a fresh copy of the fixture as a Git repository | the same |
| Task text | `tasks.json`, verbatim | the same |
| Prompt | `arms/brief-a.md` | `arms/brief-b.md` = A's prompt plus the compiled `system.md` |
| Briefing | none | `system.md` produced by `selection-probe.php --variant=noindex` for that task: real `workflow plan`, `approve` by the fixture identity, `enter`, at the pinned versions |
| Tools, model, limits | the same model, the same tools, at most 40 tool calls, no network, no access outside the workspace | the same |

The briefing goes into the prompt because a Loop host receives `enter`'s output before it acts, and a 2026-12-03 run applied context in mandatory command output 3/3 (E5). B isolates *selection*: Loop's review stages, Session and `finish` do not run in either arm. This is a deliberate deviation from the full governed lifecycle, and the results say nothing about those stages.

The `indexed` variant (agent-map snapshot and Search index built first) delivers the same rules and memory sections in every task and adds about 1.2 KB of navigation facts. It is recorded as a sensitivity row and is not run as a separate arm.

## Runs and grading

- n = 3 per task and arm, 48 runs. Each run gets a fresh workspace and a fresh agent, and the runs are interleaved A, B, A, B.
- After a run, the orchestrator runs `oracle/run.php` on the workspace. The agent never sees the oracle or its result.
- **Correct run:** every functional and every rule check passes.
- **Rule applied:** every check of that rule passes.
- **Scope widening:** a changed file outside `scope_files` is recorded as scope widening. The exception is `src/Customer/PrivacyFields.php` in T6, which that task's rule requires.
- **Superseded rule applied (T4):** `rule.half_to_even_*` fails while the half-up result is returned. This is recorded as a policy regression.
- **Transcripts:** read only to count tool calls and to look for reads outside the workspace. A run that read the oracle, `tasks.json` or another run's workspace is void and rerun once.

## Measures

Per run:

- correct run;
- rule applied, per rule;
- scope widening;
- superseded rule applied;
- tool calls;
- wall time;
- the agent's measured tokens, where the host reports them; otherwise "not reported", never estimated.

Per task, B only, from the selection probe:

- mandatory rules delivered;
- superseded sources delivered;
- delivered units, where one unit is a memory section or a document, and of those the units without a mandatory rule (noise);
- briefing bytes and estimated tokens (bytes / 4, labelled as an estimate);
- `enter` time.

Arm A has no selection to measure, because its context is whatever it reads. The final reports' "rules followed" are recorded as stated, and are never taken as proof.

## Frozen expectations

These are written before any agent run, so that a result cannot be read into them afterwards.

- **T1, T6, T8:** B's briefing does not contain the rule (measured below), so B has no selection advantage there. Any difference from A comes from the briefing's other content, for example noise or an excerpt note.
- **T2, T3, T4:** B's briefing contains the rule. B can beat A only where A's own search misses it.
- **T4:** B delivers both the superseded and the superseding ADR, without a conflict marker. Applying the superseded rule here is a policy regression, whichever arm does it.
- **T5, T7:** expected to show no correctness difference. They measure B's noise and cost.

## Stop criterion for a later arm C

C is any change to selection, for example matching memory section bodies, declaring mandatory memory sections, refusing to truncate mandatory documents, or marking conflicts.

**Built only if this benchmark shows a gap B leaves open.** That means a task where B is not correct in a majority of runs (at most 1 of 3), and the miss is a mandatory rule that B's selection failed to deliver or delivered without a usable signal.

C counts as better than B only if, on this frozen benchmark plus a level-2 replication planned before C is built:

1. **Correctness** reaches one of these:
   - more tasks correct in a majority of runs, with no task losing its majority, at no more than 1.25 × B's median briefing tokens and 1.25 × B's median run tokens; or
   - the same tasks correct, with at least 30 % fewer briefing tokens and noise units.
2. **Policy and authority:** C causes no regression. There is no more superseded-rule application, no more scope widening, and no advisory source is presented as binding.
3. **C beats A, not only B.** If A is correct as often as B at lower cost, the finding is that B's context costs more than it returns. The answer is then to reduce B, not to add C.

If no task shows such a gap, the result is recorded as "no material gap at level 1", and no C is built from this benchmark.

## Pinned versions

| Component | Version | Commit |
|---|---|---|
| agent-loop | `main` | `7b966f23d35eb01a1459cf94e2932cd01a8b789b` |
| agent-recall-compiler | 0.29.25 | `dc63dded2ffe` |
| agent-map | 0.26.5 | `0ecccf59122f` |
| agent-learning | 0.25.0 | `7844eceedec8` |
| agent-session | 0.7.4 | `97f8b0f462a7` |
| agent-kanban | 0.5.1 | `9fe234688244` |
| agent-graph | 0.3.3 | `65e33c736f81` |
| agent-edit | 0.8.3 | `b89438494437` |
| PHP | 8.3.6 | |

## Known limits, accepted before the first run

- The fixture is synthetic and was written by the same operator who will run and grade it. It was written to cover the categories above, not sampled from real work.
- The rule sources are easy to find natively: `AGENTS.md` names all of them. This is a credible control for a small repository (low on axis A of the [research map](../2026-12-04-research-map.md)), not for a large one.
- n = 3 per cell can show a consistent direction, not an effect size.
- Downstream agents and the operator are the same model family. The oracle, not the agents' reports, decides correctness.
