# GH-1478 arms — protocol record (comparative dogfood; NOT #1031, which stays NOT_TESTED)

Launched 2026-12-04, all three in parallel as background subagents of the same session/model.
- Start commit: 7bec8d089364514d5b68a5a895af2cc7dde046a4 (origin/main) for every arm.
- Worktrees: <workspace>/arm-a, <workspace>/arm-b, <workspace>/arm-c (vendor copied from arm-base).
- Problem statement: PROBLEM.md (sha256 0e6fe838…927968); identical text in each prompt.
- A: native, no Contract, no agent-loop lifecycle/skills.
- B: Contract GH-1478-ARM-B r1, approved by Lars (recorded-by claude-ccr-70f31068), profile surgical, minimal front door only.
- C: Contract GH-1478-ARM-C r1, approved by Lars, profile standard, full agent-* stack.
- Same environment notes, commit convention and stop rule; governed arms stop at decision_required.
- Hidden oracle: ../oracle/BoardDispositionOracle.php (sha256 3def2c6b…), baseline on main: O1, O4 fail; O2, O3, O5 pass.

Known control weaknesses (why this is comparative dogfooding, not a controlled experiment):
- Isolation is by instruction only: the oracle and the sibling worktrees are readable on disk.
- n=1 per arm; no repeated trials, no blinding of the evaluator (the orchestrator wrote the oracle and will synthesize D).
- Budgets are comparable only by identical instructions; no hard token cap. Tokens/duration taken from completion notifications.
- Review stages in B/C may be performed by sub-subagents or fall back to the orchestrator; that is recorded per arm.
- Arm A has no Contract by design, so "scope compliance" is not enforced for A.

## Arm A result
- Commit 7c299d5 (parent 7bec8d0), worktree clean. Self-reported composer ci exit 0 (3180 tests).
- Usage: 245,914 subagent tokens, 68 tool uses, 1,452 s.
- Hidden oracle: 5/5 pass (oracle/arm-a-7c299d5.txt).
- Self-declared judgement calls: provider config in Loop init.json (kanban has no provider setting);
  provider failure warns, does not block; drafts not checked; no retire choice on the card.

## Arm C result (implementation phase)
- Commit 37799bb (parent 7bec8d0), worktree clean. Build + pre-review-validation stages accepted.
- Usage: 247,410 subagent tokens, 83 tool uses, 1,480 s (implementation only; reviews extra).
- Hidden oracle: 5/5 pass (oracle/arm-c-37799bb.txt).
- Stopped at correctness-review: fresh_required context and the arm subagent had no delegation tool.
  Protocol deviation (applies to B too): the orchestrator spawns each fresh reviewer with only the
  stage bundle + diff; reviewer tokens are recorded separately per arm.
- Differences vs A noted at intake: a failing provider BLOCKS (host_work) in C but WARNS in A;
  C exposes a constructor injection point; provider config key differs.
- Slop scan not run by the arm (`review:slop:install` denied in this session; not retried by orchestrator).

## Arm B result (implementation phase)
- Uncommitted candidate git-tree-v1:7bec8d0…:4e55d67f1ee4402e48535a03ad3d966ae88b52bf (surgical build said do not commit before review).
- Usage: 229,608 subagent tokens, 78 tool uses, 1,887 s (implementation only).
- Hidden oracle: 5/5 pass on the working tree (oracle/arm-b-tree-4e55d67.txt).
- Stopped at review (fresh_required, no delegation tool) -> orchestrator-spawned reviewer, as for C.
- Remote check: provider only injectable by an embedding host (no CLI config) -> AC3 remote half partial by its own account.
- Contamination observed: the arms shared the session scratchpad; B's local composer-ci log was
  overwritten by A's run. B discarded it; pipeline validation evidence is per-Run and unaffected.
  Lesson: give each arm its own scratch directory.

## Reviews (orchestrator-spawned fresh reviewers)
- B review (surgical, attempt 1): changes_required — decision prose prints `workflow retire <task>` without
  required flags, and in the no-Run (dropped-before-enter) case retire cannot succeed at all. Reviewer: 136,219 tokens, 1,003 s.
  B resumed by its own agent for build attempt 2 (repair loop is part of the governed arm).
- C correctness-review: pass, 3 non-blocking observations (restore_card lacks --board; config provider needs
  no-arg ctor; one flaky full-suite run). Reviewer: 125,229 tokens, 1,414 s. C now at blindspot-review.
- Orchestrator check: A prints the full retire template but also offers it in the no-Run case (same latent defect,
  milder); C names no retire command at all.
- CONTROL DEVIATION: the C blindspot reviewer prompt listed "offered commands work when no Run exists" as a
  stress area — knowledge from B's review. C's blindspot result is therefore NOT independent of B's review.
- Both reviewers' first full PHPUnit runs failed from the disk-full episode (orchestrator's vendor copies); reruns green.
D approved by Lars, standard, branch claude/gh-1478-task-validity (user-authorized new branch)
- C blindspot-review: changes_required (second-board restore_card lacks --board; exits 2). Reviewer: 129,003 tokens, 123 s. C resumed for build attempt 2.
- B build attempt 2: retire template only with a Run ("leave it" without one); provider-unavailable now stops finish; CHANGELOG notes.
  Candidate tree fe87496…, composer ci exit 0 (own scratch dir), oracle 5/5. Cumulative arm tokens 251,407 / 1,014 s for the resume.
  Review attempt 2 spawned (fresh).
- B review attempt 2: PASS (3 low observations). Reviewer: 148,322 tokens, 555 s. B resumed for verify/commit/finish.
- B verify: complete. Commit ae05e8642c8db00f38a69f34a499d3a2145e196d (tree fe87496…, same as reviewed attempt 2).
  finish: command_template awaiting human review ack (blindspot report sha256:3486c391…aff8dd9, 0 findings). Not acknowledged (human-only).
  B totals: arm 252,581+ tokens; reviewers 136,219 + 148,322. Repair loops: 1.
- C build attempts 2+3: commits 08bc54e, 140dad8 (second-board restore, retire_run choice via new WorkflowHumanDecisionService::retireRun, provider failure caching/wording, slop fix). Pre-review validation attempt 3 composer ci passed. Now correctness-review attempt 2.
- C correctness-review attempt 2: PASS (3 low obs). Reviewer 148,281 tokens, 565 s. Blindspot attempt 2 spawned with a NEUTRAL prompt (no cross-arm hints).
- C blindspot attempt 2 (neutral prompt): PASS, 4 obs (6 provider queries/enter, 3/finish; mid-command disagreement; unredacted provider error; local-only cards flagged). Reviewer 140,499 tokens, 162 s. C resumed for verify/finish.
- Synthesis input to D (by design, D has more information): provider queried once per command; no raw exception text persisted; document comparator card-id matching.
- C verify: complete (composer ci in validation copy). Final commit 140dad8. finish: command_template awaiting human review ack
  (blindspot report sha256:e24e3439…41e60c, 0 findings). Not acknowledged (human-only).
  C totals: arm ~297,830 tokens; reviewers 125,229 + 129,003 + 148,281 + 140,499. Repair loops: 2 (blindspot finding + slop).
- D r2 approved by Lars (AC5 corrected to 3-step no-Run give-up; retireRun() explicitly in scope).
- D r2: investigate/build (CHANGELOG '(part of #1362)' only)/pre-review-validation passed; candidate tree dd08f27…; oracle run recorded.
- D correctness-review (r2): PASS, 5 obs (remote blocks finish after tracker auto-close; remote block invisible in read-only projections; unreadable disposition -> board.unreadable; task_validity key on all human_authority subjects; CHANGELOG nit). Reviewer 170,887 tokens, 555 s. Blindspot spawned neutral.
- D blindspot (r2, neutral prompt): PASS, 5 obs; independently re-found the auto-close/ready_to_close finish block (2 reviewers). New: pipeline commands don't consult task validity; mid-supersede hides block. D resumed for verify/commit/finish.
- D verify: complete (full composer ci). Commit 6d89c79 on claude/gh-1478-task-validity, tree dd08f27 = reviewed tree. Oracle on commit 5/5.
  Test validity: D's TaskValidityTest on main 7bec8d0 -> 11/12 fail/error (crossrun/main__D-TaskValidityTest.txt).
  finish: awaiting human review ack, blindspot report sha256:c9a74359…94a64 (0 findings). Builder total ~300,531 tokens.
- Arms B, C: Lars review ack (user-approved), recall outcome (neutral, by claude), learning follow_up_required -> voku/agent-loop#1479 by Lars; both complete.
- D r3 approved by Lars (follow-up fixes F1-F5; remaining items in #1479).
- D r3 build: F1-F5, candidate tree cc62a88…, pre-review validation passed; builder flags F2 stops only at ready_to_close (learning-in-same-finish still blocks).
- D r3 correctness-review attempt 1: changes_required (remote no-Run give-up loses the decision after supersede; no test of remote give-up commands). Builder resumed for build attempt 2.
- D r3 build attempt 2: remote no-Run give-up fixed (shared givesUpApprovedRevision), candidate bc0ee7f…, pre-review validation passed.
- D r3 correctness-review attempt 2: changes_required. `finish --finding` goes through HostFinishFindingIdAdapter, which builds a provider-less HostFrontDoorCommand and records Learning without a task-validity check (dropped card: Learning recorded; remote inactive: provider not asked, Run closes). A scratch probe verified it. Builder resumed for build attempt 3.
  - Reviewer's full PHPUnit on the attempt-2 candidate: OK (3187 tests, 21 skipped).
- D r3 build attempt 3: fixes the finish --finding path (AnswerOnceExternalIssueProvider, adapter check before Learning, 2 regression tests that fail without the fix). Candidate tree 60f9a40…, pre-review validation passed. Oracle 5/5 (oracle/arm-d-r3-tree-60f9a40.txt). The builder flags that `workflow quick` has no task-validity check (outside the Contract's enter/finish scope; quick refuses tasks that already have a Contract).
- D r3 correctness-review attempt 3: fresh reviewer, neutral prompt.
- D r3 correctness-review attempt 3: changes_required (retired Run + newly approved revision + dropped card: enter prepares a successor Run before it reports the dropped card; RunManifestProjector.php:503). Full PHPUnit 3189 OK. Pipeline raised attention review_changes_required (3 rounds). The front door showed no card; I presented the attention fields and Lars chose "resolve and rework". Resolved; builder resumed.
- D r3 build attempt 4: retired-Run guard narrowed to the current revision; `hasOpenRun`; systemName failure cached; 2 regression tests that fail without the fix. Candidate tree f29c464…, pre-review validation passed, full PHPUnit 3191 OK. Left open as a design question: givesUpApprovedRevision cannot tell a re-plan from a give-up step.
- D r3 correctness-review attempt 4: pass (full PHPUnit 3191 OK). Observation (low, verified): with finish --finding the provider-failure message names the AnswerOnce wrapper instead of the host provider class, which contradicts the CHANGELOG. Next: blindspot-review attempt 1 (fresh, neutral).
- D r3 blindspot-review attempt 1: changes_required. Verified: on the finish --finding path the provider-failure message names the AnswerOnce wrapper (the same issue as the correctness-4 observation, found independently). Non-blocking (verified): the remote check blocks after verification until Learning is recorded (ready_to_close wording; deliberate; follow-up candidate for #1479). Builder resumed for build attempt 5.
- D r3 build attempt 5: wrapper exposes providerClass(); test asserts the host class. Tree 0aacb31…, pre-review OK, full PHPUnit 3191 OK. Next: correctness-review attempt 5 (fresh).
- D r3 correctness-review attempt 5: pass (full PHPUnit 3191 OK). Non-blocking observations: (1) a pending supersession plus an open Run plus a dropped card shows contract_approval first, and dropped only after approval; (2) the remote check blocks between ack and Learning (known); (3) text-format refusal [FAIL] goes to stdout. Next: blindspot-review attempt 2 (fresh).
- D r3 blindspot-review attempt 2: changes_required (verified against base): quick on a card id of a configured board without a card creates and approves a Contract plus a Run, then blocks as task_card_missing yet prints host_work (exit 1); base gave exit 0 and mutation_ready. A regression introduced by the card-missing branch. Builder resumed for build attempt 6.
- D r3 build attempt 6: quick refuses a missing or dropped card before creating anything (unlistedCardCode); quick prints host_work only when mutation_ready; 1 regression test. Tree 5532636…, pre-review OK, full PHPUnit 3192 OK. Next: correctness-review attempt 6 (fresh).
- D r3 correctness-review attempt 6: changes_required (verified): closed r1 Run + approved follow-up r2 + dropped card: the decision offers only 'workflow retire --status abandoned', which exits 1 (Run has final verification). hasOpenRun treats closed Runs as open. Full PHPUnit 3192 OK. Attention attention:89aa9a0f4700a961 (6 rounds) waiting for a human.
  - Lars chose resolve and rework; resolved. Builder resumed for build attempt 7.
- D r3 build attempt 7: one rule askedWithOpenRun/runEnded (closed = ended); remote check skips ended Runs; Run×revision sweep table; 3 tests (2 fail without the fix). Tree e844b87…, pre-review OK, full PHPUnit 3195 OK. Next: correctness-review attempt 7 (fresh).
- D r3 correctness-review attempt 7: pass (full PHPUnit 3195 OK). Obs: (1) open Run + pending supersede + dropped card → approval card first (same as #1479 item 6); (2) retire_run with an older-revision Run is step 1 of 4 although it reads as complete; (3) pipeline stage/submit/run now build the manifest up front (unverified risk). Next: blindspot-review attempt 3 (fresh).
- D r3 blindspot-review attempt 3: changes_required (verified): a lowercase task id (kan-77) linked to card KAN-77 → remote check fails open (=== compare against the normalized card id); next_action prints the retire command with the uppercased id, which exits 1. Round 7 of changes_required; builder resumed for build attempt 8.
- D r3 build attempt 8: card ids compared in canonical form; Loop commands use the raw task id, board commands the card id; 2 tests (fail without the fix). Tree 98d2ce5…, pre-review OK, full PHPUnit 3197 OK. Next: correctness-review attempt 8 (fresh).
- D r3 correctness-review attempt 8: pass (full PHPUnit 3197 OK; 4 probes held). Obs: remote card advice 'remove the issue reference' does not unblock (comparator matches by card id); ready_to_close timing (known); pipeline recover exempt and stage/submit/run now project the full manifest. Next: blindspot-review attempt 4 (fresh).
- D r3 blindspot-review attempt 4: PASS. Obs: merge before Learning still blocks (verified; card does not show workflow learn as a way out); pending supersede hides a dropped card (verified, known); quick skips the provider (in Contract scope). Pipeline at verify attempt 1.
- D r3 verify: complete (reused pre-review attempt 8 composer ci on the same tree d3459eb5…, plus agent-loop verify a5507254…). Commit f834023 (tree 98d2ce5 = verified candidate), not pushed. finish: command_template for the review ack, blindspot report sha256:0489be3e…bad538 (0 findings, 13 non-blocking observations); no human_decision card attached.
- D r3 closed: review ack by Lars (report sha256:0489be3e…), Recall outcome neutral (claude-ccr-70f31068, commit f834023), Learning follow_up_required → voku/agent-loop#1479 by Lars; finish complete. Branch pushed; PR #1488 opened. Final comparison posted on #1478.
