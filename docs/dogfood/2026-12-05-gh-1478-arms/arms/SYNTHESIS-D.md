# Synthesis candidate D — decision provenance (strategy: parallel generation + evidence-driven synthesis)
Base: current origin/main 7bec8d0 (unchanged since the arms started). D is built fresh; no arm commit is cherry-picked.
D has strictly more information than A/B/C (their code, tests, reviews), so it is a different strategy, not a fourth arm.

| # | Decision for D | Source / evidence |
|---|---|---|
| D1 | Gate lives in the Run manifest projection as blocking disagreements; RunPolicyEvaluator routes them to decision_required via the existing human-decision path | A, B, C converged independently; oracle 5/5 for all |
| D2 | Local facts only via agent-kanban typed API: exists / findArchived / archivedDisposition | A, B, C; AGENTS.md cross-owner rule |
| D3 | Dropped and missing both gate; completed / no-disposition / no board / non-card ids / closed Runs unchanged | Contract AC; oracle O2/O3/O5; all arms |
| D4 | Decision = human_authority card with subject.task_validity {code, card_id, reason, archive_disposition, board_selector} | A (has board_selector); C (same shape, lacked board) |
| D5 | restore_card command carries the board selector | A; C blindspot finding (second-board restore fails, #1408 class) |
| D6 | Give-up path executable as printed: full `workflow retire … --status abandoned --reason --by` only when a Run exists; reject-then-`retire --revision` when none; test proves printed commands parse | B review finding; A partial; WorkflowRetireCommand source |
| D7 | finish skips validation/review prep/ack/Learning/close while a task-validity code is present | A, B |
| D8 | Remote: provider host-injected only, no new Loop config key; consulted only at enter/finish, never in read-only/batch projections | B (injection); A (enter/finish only); C blindspot (batch projections hit the provider); agent-kanban lacks typed provider config -> owner follow-up |
| D9 | Provider failure fails closed AND is a task-validity code (finish does no close-out); message names the provider failure, not configuration | B, C (block) over A (warn), per AGENTS.md "fail closed on ambiguous owner state"; B review note (unavailable code not in validity set); C blindspot (misleading init.json message) |
| D10 | CHANGELOG states the behaviour change for card-shaped task ids with Contract/open Run but no card | B review, C blindspot compatibility observation |

Rejected: A's init.json `board.external_issues` and C's `board.external_issue_provider` (new Loop config surface for an agent-kanban concept);
A's warn-and-proceed on provider failure.
| D11 | Injected provider queried at most once per enter/finish command; result passed through, not re-queried per projector | C blindspot-2 probe: 6 queries/enter, mid-command disagreement |
| D12 | Raw provider exception text is not persisted (failure kind/class only) | C blindspot-2 (credentialed URL risk) |
| D13 | Injection point documents agent-kanban's card-id fallback matching | C blindspot-2; B review-2 observation |
