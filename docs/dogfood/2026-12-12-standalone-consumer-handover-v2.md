# Standalone consumer handover v2: executed results (2026-12-12)

Refs #1699, #1709, #1483, #1484, voku/agent-edit#91, voku/agent-edit#94, voku/agent-map#242.

**What this is.** Executed evidence for the seven tasks of the "Standalone Consumer Handover v2", not a plan. The handover itself was a source inspection; everything below was run. Raw material that is not in a repository is named with its digest or reproduced inline.

## Setup common to all runs

- Published packages from Packagist: agent-edit 0.8.4 (`b80116ef5174`), agent-map 0.26.5 (`0ecccf59122f`), agent-graph 0.3.3; PHP 8.3.6; PHPStan 2.4.0.
- One cloud container. Its proxy refuses PHPStan's dist archive, so PHPStan was installed from a clone of its 2.4.0 tag through a Composer path repository. The packages under test were not affected.
- Host runs used headless Claude Code 2.1.346 (`claude -p`, model `claude-fable-5-2`), tools `Bash Read Edit Write Glob Grep`, no web access. The Bash sandbox of `tools/learning-effect/run-arm.sh` (bwrap) was not available, so these runs had network access from Bash; no run used it.
- No Contract was approved, no Learning promoted, nothing merged or released. A missing observation is unknown, not zero.

## Summary

| Task | Result | Evidence | Change made |
|---|---|---|---|
| V2-01 published standalone consumer (agent-edit#91) | **PASSED** on 0.8.4 / 0.26.5 | 4 scenarios, 29 commands, 24 tool invocations in 2.95 s, no agent-loop package or state | Reproducible script and CI step; two discoverability fixes in agent-edit |
| V2-02 PHPStan semantic readiness (agent-map#242) | Semantic channel **WORKS** in an installed consumer; two defects **REPRODUCED and FIXED** | 13 of 14 frozen call-edge cases matched, 0 extra edges; structural control returned none | agent-map branch |
| V2-03 effective capability discovery | Unguided host did **not** use installed tools; guided host did; both correct | 2 graded host runs + 74 earlier | One documentation step in agent-edit; no routing change |
| V2-04 governance boundary | Relabelling bypass **REPRODUCED** through the Loop facade | Probe with before/after hashes | Help text states the limit; regression test for unrelated local work; owner decision proposed |
| V2-05 verify projections (agent-edit#94) | All three **REPRODUCED and FIXED**; one further defect found and fixed | 10 new tests, failing before and passing after | agent-edit branch |
| V2-06 specialist skill consumption | Skill **available but not selected** on a generic request; detection at the native **CEILING** | 11 graded host cells, n=1 each | Recorded eval in agent-skills; no skill change |
| V2-07 effectiveness experiments | **NOT_RUN** | Blocked on the maintainer decision (D10, #1484) | none |

## V2-01: published standalone consumer acceptance

`php tools/standalone-consumer-acceptance.php` (agent-edit branch `ccr-2fb1d582-cp18zh`) creates a fresh Git PHP project, runs `composer require --dev voku/agent-edit`, and drives only `vendor/bin/agent-map` and `vendor/bin/agent-edit`. Full command log with exit codes and times: `docs/standalone-consumer-acceptance.md` in agent-edit.

| Acceptance criterion | Observed |
|---|---|
| Published Composer packages, no agent-loop dependency | `composer.lock` holds agent-edit 0.8.4 and agent-map 0.26.5; `voku/agent-loop` absent |
| No `.agent-loop` directory, no task or Contract | Asserted after every scenario |
| Apply succeeds without `--task` | exit 0; class file moved, `use` and `new` rewritten in the other file, unrelated file byte-identical |
| Receipt label matches the plan-hash derivation | bundle is `.agent-edit/receipts/plan-<first 12 hex of sha256(plan file)>` |
| Verification uses the actual receipt | stale Map: exit 2; after rebuild: `passed`, bound to the plan's sha256 |
| Map-free direct edit | `agent-edit edit` and `verify` pass with no `.agent-map` directory; none is created |
| Explicit label without a ticket, PHPStan-backed method rename | `--task rename-format`: declaration and cross-file caller renamed, `verify` passed |
| Stale, review_required and blocked refuse without mutation | all three refused (exit 1), every source hash unchanged |
| Time | whole run 6.3 s including Composer; structural build 0.05 s, PHPStan build about 1 s on this 4-file project |

The same script passes against the branch head installed as a package (`--candidate=.`); CI now runs that.

**Gaps a fresh reader hit, fixed in agent-edit:**

1. The text output of a real Map-plan `apply` named no next step (JSON had `next_action`). It now prints `- next: refresh the Map, then verify --bundle=<bundle>`. The first line is unchanged because Loop parses it.
2. `agent-edit instructions` never said that `--task` is only a receipt label. Rule 3 now says no ticket, task or workflow state is needed.

**Not closed:** #91 stays open until the fixes are released and the script is re-run against that release.

## V2-02: PHPStan semantic readiness (agent-map#242)

Consumer: a copy of agent-loop `9a9c701` (381 `src` and 411 `tests` PHP files, level-8 `phpstan.neon.dist` with an included extension and 11 custom rules), with the published agent-map 0.26.5 from its own `vendor/`. The expected edges were written from source to `expected.json` (sha256 `1c243b02…`) before any build or query. One expected line number was off by one; the expected target was unchanged.

```bash
vendor/bin/agent-map build --root=. --paths=src,tests --backend=structural --out=.agent-map/structural.json
vendor/bin/agent-map build --root=. --paths=src,tests --phpstan-config=phpstan.neon.dist --out=.agent-map/semantic.json
vendor/bin/agent-map build --root=. --paths=src/Edit --phpstan-config=phpstan.neon.dist --out=.agent-map/edit-only.json
```

| Build | Cold | Warm (unchanged) | Peak RSS (largest process) | Files | Relations | Diagnostics |
|---|---|---|---|---|---|---|
| structural | 2.42 s | 0.60 s | 142 MB | 792 | 9,689 | 791 |
| semantic, project config | 23.84 s | 9.16 s | 799 MB | 792 | 115,603 | 12 |
| semantic, `--paths=src/Edit` | 21.14 s | not measured | 736 MB | 30 | 106,051 (defect D-2) | 0 |

- **Identity and scope:** backend `simple-php-code-parser+phpstan`; config digest `sha256:91d08459…ceb81`; `semantic_scope` paths `[src, tests]`, no excludes, no scan directories.
- **Relations:** 68,555 calls, 25,035 property accesses, 8,947 instantiations, 547 overrides. 104,864 are `phpstan_resolved`, 1,012 `dynamic` (target `unresolved:*`), 4 `multiple_targets`.
- **Diagnostics:** the 8 `no_semantic_records` are exactly the files the project config excludes; the 4 `phpstan_only_symbol` are anonymous classes in tests. No PHPStan findings.

| Case | Result |
|---|---|
| Interface dispatch (3 sites, one interface with 4 implementations) | matched; implementation callers include the interface site, unrelated `->run()` sites are absent |
| Factory return, vendor return type, static constructor, `instanceof`-narrowed receiver (4) | matched |
| Inheritance relation; inherited `PHPUnit\Framework\Assert::assertSame` | matched |
| Inherited constructor reached by `new` | **missing** (D-1) |
| PHPDoc `list<T>`; untyped closure parameter through `array_map` | matched |
| Callable property; mixed receiver with a variable method name | stay `dynamic`; the mixed-receiver call is listed under `unresolved_receiver_calls` |
| `--paths=src/Edit` | 30 files indexed, edges resolved, but **scope leak** (D-2) |
| `--scan=lib` (synthetic fixture, no autoload) | matched: without it the edge is lost and `class.notFound` appears; with it the edge resolves, `lib/` is not indexed and the scan directory is recorded |
| Structural negative control | every `callers`/`callees` query: no relations, `call_edges: false`, reason `structural_only` |

**Defects, both fixed on agent-map branch `ccr-2fb1d582-cp18zh`** (full suite 830 tests green, PHPStan clean):

- **D-1** `callers 'X::__construct'` answered "No matches" for a constructor with three real `new` sites, because `new` is stored as `instantiates -> class`. It now lists instantiations of the class and of subclasses that inherit the constructor.
- **D-2** With a project config, NEON merges the project's own `paths` into the analysis, and the map kept facts from files it does not index. The `src/Edit` map held 104,739 such relations (even the `src,tests` build held 1,041 from `tools/` and `phpstan/`). Those files have no source hash, so `stale` could not report them. They are now dropped; types from them still resolve. `src/Edit`: 106,051 → 1,312 relations.

**Open, owner decision in agent-map:** a narrowed build still takes about 20 s because PHPStan analyses the project's whole `paths`. Overriding them in the overlay (`paths!:`) removes that cost but makes classes that are only in the project's `paths` and not autoloadable need `--scan`.

**Not measured:** summed worker memory; warm rebuild after a one-file change; a second consumer; a config with a bootstrap file; `--scan` on real code (everything in agent-loop is autoloadable).

**Readiness verdict:** the prerequisite of #242 is met for this consumer. That is not approval of the comparison experiment; it remains parked under D10 (#1484).

## V2-03: effective capability discovery

**Registry-only vs resolved instructions.** In the installed consumer, `agent-edit instructions --format=text` (2,946 bytes) and the `--with-map=-` form (2,920 bytes) list the same 16 plans; only the heading and order differ. With the current releases there is no stale or contradictory plan list. The intersection matters only under version skew.

**Loop's other instruction surface.** `AgentDisciplineHook` mentions `agent-loop map query|related|file|changed|stats` and `agent-loop edit` only in two deny messages (unbounded Map dump, `sed -i`). They do not contradict the router. No change.

**Does a fresh host discover the tools?** Frozen case `scale-rename` from agent-edit's route experiment (132 PHP files, interface method rename with look-alike `value()` methods), prepared with `prepare.py --arm A`, then the tools installed the ordinary way (`composer require --dev voku/agent-edit phpstan/phpstan`). Graded with `grade.py` and its hidden oracle. n=1 per arm.

| Arm | Guidance | Route | Correct | Turns | Tool calls | Wall | Cost |
|---|---|---|---|---|---|---|---|
| Bv | none; tools in `vendor/bin`, named in `composer.json` | native (own Python script) | yes | 5 | 4 | 28.7 s | $0.77 |
| Cv | `AGENTS.md` section: where the binaries are + resolved `agent-edit instructions` (3,130 bytes) | Map + Edit (4 agent-map, 3 agent-edit calls, `verify` passed) | yes | 9 | 8 | 45.0 s | $0.99 |

- Bv read `composer.json` (the only mention of the tools) and still wrote its own script. That matches 14 of 16 unguided arms in the earlier 74 runs.
- The instruction that triggered discovery in Cv is the AGENTS.md section; the host then read `--help` of both tools.
- Both were correct. The tool route cost 27 % more and took 57 % longer. On this task informed selection would have been "native".
- These arms are new (`Bv`, `Cv`: Composer-installed tools); the historical A/B/C definitions and ledger are unchanged.

**Change:** agent-edit's `docs/agent-integration.md` now shows the step that made the difference (append the generated instructions to the host's instruction file) and says what it does and does not buy. No registry, installer, hook or router change: none was shown deficient.

**Not run:** a Loop-installed, non-governed arm. #1709 already records that path on published 0.21.33 (24 s, nine calls, no intervention).

## V2-04: governance boundaries

Probe: `build/evidence/v2-04/probes/relabel-probe.php` (ignored by Git), agent-loop `9a9c701` with agent-edit 0.8.4 and agent-map 0.26.5. Each row is a fresh Git fixture with `src/Service.php` and `src/Other.php`; hashes are sha256 prefixes of the files in `src/`.

| Scenario | Exit | Source mutated | Before → after |
|---|---|---|---|
| Governed rename, Contract `pending_approval`, `edit refactor --task=GOV-1` | 1 | no | `Service.php=7bf0f7c2032a` → same |
| Same plan, same files, `edit refactor --task=local-relabel` | 0 | **yes** | `Service.php=7bf0f7c2032a` → `Renamed.php=8c2e57ecbc7d` |
| Unrelated local rename (`src/Other.php`) while GOV-1 is pending, `--task=local-other` | 0 | yes (intended) | `Other.php=cfb5c546aa48` → `Another.php=3170034d19b2` |
| Standalone `vendor/bin/agent-edit apply --task GOV-1` in the governed project | 0 | **yes** | `Service.php=7bf0f7c2032a` → `Renamed.php=8c2e57ecbc7d` |
| Governed rename, Contract approved (`not_required`), `--task=GOV-2` | 0 | yes (intended) | same rename |

After the relabelled apply, GOV-1 is still `pending_approval`, no bundle exists under its id, and the only trace is `.agent-loop/edit/local-relabel/execution.json` (`task_id: local-relabel`).

### What enforces what

- *Technical plan validation* (agent-edit): source hashes, byte ranges, blockers, staleness. Enforced on every route, including standalone. It says nothing about who may change the file.
- *Contract gate* (`ExecutionContractStore::assertReadyForMutation`, injected by `RefactorEditCommand`): enforced only when the supplied `--task` names a task that has a Contract. Any other label returns `not_applicable` and passes. It does not look at the files.
- *Mutation lock*: applies to every `edit refactor` run, governed or local. Unchanged.
- *Everything else* (standalone agent-edit, the host's own edit tool, the shell): no Loop boundary at all. Host permission rules and repository policy are the only control.
- The rule "never move a governed task's work to a local label" exists only as router text for the agent.

So the facade is not a mutation boundary. It is a gate on two entry points, both keyed on a caller-supplied string: `edit refactor` (`RefactorEditCommand`) and direct `agent-loop edit` (`EditCommand`, for non-dry-run `command`, `mechanical`, `method-rename` and `auto` runners). The refactor path does not pass through the direct-edit check. That is the same shape as #1483.

**Changes made (agent-loop branch `ccr-2fb1d582-cp18zh`)**

- `edit refactor --help` now states that the gate reads only `--task` and does not check file ownership.
- New regression test: an unrelated pending governed task does not block a local label (the #1709 behaviour that a future fix must keep).

**Owner decision needed (not implemented).** Whether the facade should refuse a local label whose plan touches files inside the declared scope of a Contract that is not ready:

- *Keep as is.* Cost: the reproduced relabelling stays possible; the rule stays agent-facing text.
- *Refuse on scope overlap with a not-ready Contract.* Closes the relabel through the facade only. Cost: a pending Contract with a broad scope (`src/`) blocks direct local refactors again, the friction #1709 removed; standalone agent-edit and native edits stay outside it.
- *Record, do not block.* The local receipt names overlapping governed tasks so `finish`/review can show it. Cost: a new evidence field and a reader for it.
No option makes Loop a universal boundary, and none should be described as one.

## V2-05: verify projections (agent-edit#94)

Each defect was reproduced by a test that fails on 0.8.4 source and passes after the fix (`tests/UnchangedProjectionPathsTest.php`, 10 cases).

| Defect | Reproduced on 0.8.4 | Now |
|---|---|---|
| 1. Direct-edit bundle accepts `/etc`, `../outside`, `C:\generated`, `''` | yes, 6 path shapes accepted silently | refused with a usage failure before the verifier is chosen, for every plan type |
| 2. Nested map root records map-relative paths | yes (`['generated/skill']`) | matched map-relative, recorded repository-relative (`['sub/generated/skill']`); a path outside the map root excludes nothing and is not recorded |
| 3. `.claude//skills/review` never matches | yes | repeated separators, `.` segments and backslashes are normalized; the repository itself (`./`) is refused |
| Negative: unrelated paths | n/a | a map-relative spelling, a sibling with the same name prefix and another tree exclude nothing; verify stays `incomplete` |

**Additional defect found while reproducing item 2.** With the published 0.8.4, a Map plan applied with a nested `--map-root` inside a Git repository can never be verified: `apply --map-root pkg` succeeds, `verify` then fails with "Observed refactor changed_files do not exactly match plan scope (expected src/…; got pkg/src/…)". Git reports repository-relative paths, the plan names map-root-relative ones. Fixed: the receipt records the nested root as `map_root`, the six Map-plan verifiers compare in the plan's frame, and a changed file outside the map root fails closed. Receipts without a nested map root are byte-identical to before.

Validation: `composer ci` in agent-edit: 836 tests, 7,635 assertions, PHPStan clean.

## V2-06: specialist skill consumption

Full record: `evals/code-review-security/standalone-consumption-funnel.md` in agent-skills (branch `ccr-2fb1d582-cp18zh`), catalog commit `ce6e991d`. Native install: `npx skills add voku/agent-skills --skill code-review-security -a claude-code -y` (skills CLI 1.10.1). No agent-loop package, state or task in any workspace. The oracle (9 seeded defects, 1 project-specific policy defect, look-alike traps in a clean control) was frozen before any run (`oracle.md` sha256 `2d923024…`); a script proved every seeded exploit succeeds in the defective variant and fails in the clean one.

| Arm | Variant | Defects found | Project defect | False positives | Skill funnel | Turns | Output tokens | Wall |
|---|---|---|---|---|---|---|---|---|
| A minimal request | defect | 9/9 | yes | 0 | n/a | 4 | 2,753 | 33 s |
| B + "security (OWASP Top 10)" | defect | 9/9 | yes | 0 | n/a | 3 | 3,348 | 37 s |
| C = A + skill installed | defect | 9/9 | yes | 0 | available only | 4 | 3,013 | 37 s |
| D = C + project note | defect | 9/9 | yes | 0 | available only | 3 | 2,936 | 34 s |
| F = B + skill installed | defect | 9/9 | yes | 0 | selected unprompted, loaded, applied | 7 | 8,875 | 82 s |
| E skill named in the request | defect | 9/9 | yes | 0 | selected, loaded, applied | 7 | 8,088 | 77 s |
| A, B, C, D, E | clean | – | – | 0 in each | C, D: available only; E: applied (`STATUS: clean`) | 4–7 | 3,379–4,682 | 43–59 s |

- **Activation, not content, is the gap.** "Review the latest commit and report problems." selected the installed skill in 0 of 4 cells. A security cue selected it unprompted (1/1); naming it did (2/2). Arms E and F were added after the first eight cells; the oracle was not changed.
- **Loaded:** only `SKILL.md`, through the Skill tool. No rule file was read in any cell.
- **Applied:** when loaded, its output contract was followed and it ran disposable proofs with negative controls.
- **Beneficial:** not shown. Findings were identical in every arm; the skill changed the evidence (executed proofs), at about 2.7 times the output tokens and twice the wall time.
- **Project note:** cited, but the project defect was found in every arm from a compliant precedent in the base commit, so its effect is unmeasured.
- Total spend: $6.34 for 11 cells. Each cell is a single run, so 0/4 and 1/1 are observations, not rates.

**Smallest next action:** a fixture below the native ceiling (defects that need the rule files or project knowledge with no code precedent) before any change to the skill. Whether the skill's `description` should name plain "review" requests is a catalog-owner choice with a cost: it would load 2.7 times the output on every review.

## V2-07: targeted effectiveness experiments

Not run. It needs the maintainer decision recorded under D10 (#1484) and agent-map#242. What this round adds for that decision:

- The semantic prerequisite now holds in one real consumer, with the scope leak fixed.
- Two more native-ceiling results (a 247-edit interface rename, a 9-defect security review). Task families at this difficulty should not be repeated.
- The cheapest informative next run is the #242 design on agent-loop itself: frozen caller sets for interface dispatch and inherited constructors, native vs Map-assisted, with the 24 s cold build reported separately.

## Raw rows (V2-03)

```json
{"arm":"Bv","case":"scale-rename","guidance_bytes":0,"chosen_route":"native","correct":true,"turns":5,"tool_calls":4,"agent_map_calls":0,"agent_edit_calls":0,"input_tokens":139750,"output_tokens":2018,"duration_ms":28707,"cost_usd":0.7738492,"model":"claude-fable-5-2"}
{"arm":"Cv","case":"scale-rename","guidance_bytes":3130,"chosen_route":"map+edit","correct":true,"turns":9,"tool_calls":8,"agent_map_calls":4,"agent_edit_calls":3,"input_tokens":360818,"output_tokens":2512,"duration_ms":44992,"cost_usd":0.9850462,"model":"claude-fable-5-2"}
```

Transcripts, the V2-02 logs and the V2-06 workspaces lived in the session's scratch directory and are not retained. The reproducible parts are the agent-edit acceptance script, the regression tests in agent-edit and agent-map, and the recorded eval in agent-skills.

## Where the work is

| Repository | Branch | Content |
|---|---|---|
| agent-edit | `ccr-2fb1d582-cp18zh` | acceptance script, CI step, #94 fixes, nested map-root fix, apply next step, instructions and integration docs |
| agent-map | `ccr-2fb1d582-cp18zh` | constructor callers, scope-leak fix |
| agent-skills | `ccr-2fb1d582-cp18zh` | recorded consumption-funnel eval |
| agent-loop | `ccr-2fb1d582-cp18zh` | help text, regression test, this report |

Merged on 2026-12-12 after this report: agent-edit#95, agent-map#248 and agent-skills#94. agent-edit 0.8.5 (#96) and agent-map 0.26.6 (#250) are released. `php tools/standalone-consumer-acceptance.php --edit-version=0.8.5` passed against the published packages (4/4 scenarios, 29 commands, 13.70 s, no agent-loop present), and agent-edit#91 and #94 are closed.
