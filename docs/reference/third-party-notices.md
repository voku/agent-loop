# Third-party inspiration

The first-party agent behavior shipped by `voku/agent-loop` was developed after
reviewing these MIT-licensed projects at fixed commits:

- **Caveman**, Julius Brussee:
  `ec83e5bace4c20484d704dea21e12fc4eb94e9aa`, rechecked against
  `14d4f2e21a16b573373ca24698cd6bd3db75bf52`;
- **Ponytail**, Dietrich Gebert:
  `16f29800fd2681bdf24f3eb4ccffe38be3baec6b`, rechecked against
  `2ed6c52c9d7e5e56942508591085fd45dea277d3`;
- **Attention Control**, aaddrick:
  `3c8a2a8a38f163aa85ad325812b5ce3ba330ad27`;
- **Everything Claude Code (ECC)**, Affaan Mustafa:
  `c9148d0bb239ed01a95724a5928b98cdf9c30658`;
- **Agent skills**, Matthieu Napoli:
  `f44250e55fff8e69447a1faa0093fb6298f070ae`.

A source review is not an adaptation claim. The reviewed repositories contain
more mechanisms than `agent-loop` should or currently does implement.

A bounded history recheck on 2026-10-19 additionally inspected current heads for
mechanisms that could change existing decisions: Caveman
`bad48a0e1df55e05e3f52249afa35ecc1909ee76`, Ponytail
`09c434ab73ca43761c5d8b0c5d341926c2fba710`, ECC
`76aaa77df6adc5b889e689007bf99b9a4f74af34`, and mnapoli Skills
`036f32c6ce2b4754c73f8c9b39cac5c46ef2f8b5`; Attention Control remained at
the reviewed pin. Those heads are evidence locations for the bounded recheck,
not replacement full-source audit pins. The recheck produced one new first-party
question, version/freshness-bound host runtime evidence (#805); the other observed
changes reinforce existing boundaries.

`UPSTREAM_CAPABILITY_MATRIX.md` is the explicit row-by-row inventory of what is
already represented, what this repository adapted, what is deferred behind a
missing typed contract, and what is deliberately rejected.

The target is not feature parity. `agent-loop` adapts useful mechanisms into its
existing PHP-oriented architecture: persisted workflow state, bounded context,
exact evidence, narrow roles, reviewed learning, and executable constraints only
where the condition is objectively observable.

## High-level adapted ideas

### From Caveman

- concise human-facing communication without changing exact technical strings;
- narrow locator, surgical-builder, and correctness-review roles;
- deterministic terminal outcomes for narrow role handoff;
- session/subagent reinforcement so global discipline survives delegation and
  host context resets;
- compact projections for human/context efficiency while raw source, diffs,
  tests, errors, and verification evidence remain unchanged.

### From Ponytail

- the minimal implementation ladder and root-cause/caller discipline;
- diff-only and repository-wide complexity review as separate passes;
- deliberate simplifications recorded with a known ceiling and observable
  revisit trigger;
- the smallest meaningful runnable proof for non-trivial changed logic;
- one canonical behavior source with thin host adapters;
- measurement honesty: no per-repository or counterfactual savings claim without
  owned telemetry and a valid baseline.

### From Attention Control

- lead progress with a useful result/fact and one concrete next action;
- perform tool-executable work instead of handing it back to the human;
- preserve workflow state across context loss with a bounded resume hint;
- preserve uncertainty as a fact rather than filling gaps with plausible
  versions, paths, line numbers, results, approvals, or intent;
- state errors and blockers with decisive evidence;
- let safety, irreversible actions, exact strings, and accuracy override brevity.

The generic `RESULT` / `STATE` / `NEXT` progress receipt and
`RESULT` / `EVIDENCE` / `OMITTED` completion receipt are `agent-loop` contracts,
not copies of Attention Control's reader-specific presentation model. Their
fields map to persisted workflow state and `agent-loop` evidence gates.

### From Everything Claude Code

- express read-only role intent in the canonical role source and project it to a
  host-native read-only sandbox where the host exposes that capability;
- keep the portable role semantics independent of the host-specific sandbox
  spelling;
- treat generated host configuration as projection evidence, not proof that a
  host actually launched or enforced the role at runtime.

The adapted mechanism is deliberately narrower than ECC's agent configuration:
`agent-loop` does not import its model selection, agent taxonomy, provider
routing, or workflow.

### From mnapoli/skills

- expose an end-to-end implementation request through one obvious interaction,
  while keeping the existing workflow owner rather than copying lifecycle policy
  into a second skill;
- ground a requirements interview in repository evidence, ask only consequential
  unresolved questions, and stop before implementation;
- treat review feedback as evidence to classify and repair rather than commands
  to obey, then revalidate before claiming a thread fixed.

The adaptations deliberately remove Linear-, GitHub-, Claude-, helper-script- and
webhook-specific mechanics. Prose rewriting and provider-specific Grok bot
messaging remain optional external capabilities, not first-party Loop workflow
requirements.

## Deliberately not ported

`agent-loop` does not download, execute, or depend on these upstream projects at
runtime. It deliberately excludes mechanisms whose scope or trade-offs do not
fit the workflow contract, including:

- remote installers and plugin marketplaces;
- Node.js runtimes as a dependency of the package-owned guidance path;
- hidden persona/intensity mode flags and status lines;
- transcript scanners and ungrounded token/code savings claims;
- file-overwriting model compression of durable memory/evidence;
- model/provider overrides owned by the host;
- client adapters already covered by `agent-loop setup` target rendering;
- reader-identity assumptions or fixed prose limits that are presentation
  preferences rather than coding-workflow invariants;
- convenience features such as a commit-message generator that do not belong to
  workflow governance.

Some useful ideas are intentionally **deferred**, not rejected. For example, a
cross-session simplification-debt ledger needs a typed `agent-session` decision
query before the umbrella package can provide it without scraping a focused
package's storage layout. These distinctions are maintained in
`UPSTREAM_CAPABILITY_MATRIX.md`.

## Recheck rule

Do not summarize a future upstream comparison as "nothing relevant changed"
merely because the pinned commit diff is small. A recheck must first compare the
current upstream mechanism set against the capability matrix, including `DEFER`
rows and previous rejection reasons. Reading a changed file is evidence of the
source review, not evidence that `agent-loop` already contains its essence.

These notices document provenance only. They are not installation instructions
and are never read or executed by `agent-loop setup install-assets`.

The runtime and setup path has no dependency on these projects. Their useful
workflow ideas are implemented by package-owned `agent-loop` assets and the
portable `agent-skills` catalog; host-local add-on installers, plugins, hooks,
and skill directories are not required or invoked.

The upstream projects remain copyright their respective authors and are
available under their own MIT license files:

- <https://github.com/JuliusBrussee/caveman/blob/14d4f2e21a16b573373ca24698cd6bd3db75bf52/LICENSE>
- <https://github.com/DietrichGebert/ponytail/blob/2ed6c52c9d7e5e56942508591085fd45dea277d3/LICENSE>
- <https://github.com/aaddrick/attention-control/blob/3c8a2a8a38f163aa85ad325812b5ce3ba330ad27/LICENSE>
- <https://github.com/affaan-m/ECC/blob/c9148d0bb239ed01a95724a5928b98cdf9c30658/LICENSE>
- <https://github.com/mnapoli/skills/blob/f44250e55fff8e69447a1faa0093fb6298f070ae/LICENSE>
