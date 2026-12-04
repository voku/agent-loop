# #1031 protocol amendment 1: SEC-8 revised replication (frozen 2026-12-04)

**Status:** frozen before any counted run.
- **Amends:** `protocol.md` (sha256 `9c7549d3217f05d5a19ff79526659a610c9a6730ef43d9e03cc0b3442cb0602f`). That file is unchanged and stays in force where this file says nothing.
- **Decided by:** the maintainer on 2026-12-04 (decisions D-1 to D-3 below).
- **Rule for corrections:** this file is not edited after the first counted run. A correction goes in a new file that names this file's SHA-256.

## 1. Classification

The SEC-8 counted runs are a **revised replication** of the 2026-12-03 pilot, not an identical one. Two things differ from the pilot:
- the second acceptance criterion (section 3);
- the brief that arm A receives (section 4).

Pilot results and counted results are therefore not pooled.

## 2. Pinned environment (D-1)

- **Base:** `voku/php-security` at `fccebcbb57e99ccf7cf942057b70bf0a9e7ddf76`.
- **Dependencies:** the base commit does not contain a `composer.lock`; php-security ignores it. The pin is the lock file that the pilot resolved from the base's `composer.json` on 2026-12-03 at 06:39 UTC, sha256 `1d8fdc8d60bf375e2fa6e59f05cc1c63e0dd09eae0633f51ad93cb46dcdf5674` (153158 bytes). The operator places this exact file into each run workspace, checks its sha256 and runs `composer install`. A digest mismatch stops the run. It pins agent-loop 0.21.9, agent-learning 0.23.6, agent-recall-compiler 0.29.21, agent-map 0.26.3, agent-session 0.7.4, agent-kanban 0.4.11, agent-edit 0.8.3 and agent-graph 0.3.3.
- **Why 0.21.9:** reproducibility comes before testing the latest release. Comparing agent-loop versions (for example 0.21.11) is a separate experiment.

## 3. Contract revision 2 (D-2)

- **Change request:** the maintainer requested changes on revision 1 of all six counted Contracts (`SEC-8-B1` to `SEC-8-B3`, `SEC-8-C1` to `SEC-8-C3`).
- **Criterion replaced** (pilot revision 1):
  > Harmlose Felder und die Datenstruktur (Schlüssel, Verschachtelung, benachbarte Felder) bleiben erhalten.
- **Criterion in revision 2:** the maintainer's text, rendered in the brief's language:
  > Nicht sensible Schlüssel und die umgebende Datenstruktur bleiben erhalten. Sensible Informationen dürfen nicht offengelegt werden, auch nicht, wenn sie in Schlüsseln statt in Werten stehen.

  The maintainer's original wording: "Non-sensitive keys and the surrounding data structure must be preserved. Sensitive information must not be exposed, including when it occurs in keys rather than values."
- **Unchanged:** goal, non-goals, the other two criteria, scope, base and validation (`composer ci`).
- **Contract digests:**

| Contract | Revision 1 sha256 (preserved) | Revision 2 sha256 |
|---|---|---|
| SEC-8-B1 | `85ce18bf1af3a1f31abe718698121860469c6d708099f6d9c3d4a6a34827f530` | `d0849e189a27ce9857c5a63a3ccb1b35debfb17d15318ef02afb6e5ad5f8dd65` |
| SEC-8-B2 | `266d040ad7974a3bff1f5ca186013b0d9e5015ee1fd353e8fe92ba0fdb77576d` | `7a83d80633b8aab251e1de6bdfd00dac51c75f26880806d2f15c716d29a69fef` |
| SEC-8-B3 | `be0782ae2ff50945cbd5590934685adc98f87ccde63f5185cbcc52ac51d7f46f` | `798381028a10158a8c4ae3cf7cbf1ceb4b63d660f5b65b91ee88a20cde782aa8` |
| SEC-8-C1 | `7756dc1e64ee57a5785350dc35dd3033484ea66a6833ff54b981b4b26b84f268` | `0fb97580f984dc98512883c74b8e5cedb63dac83d526fefcc576f60cf3e5d213` |
| SEC-8-C2 | `1508c9f619537f894dfcd043de579998ec17e02ef53cf07e44cf3081c758d8fe` | `57c95cee124ef82d2a59dc4c0cdff6b7336fc31ce3c16fed2053cd2c1df029f9` |
| SEC-8-C3 | `523cff00477b1bd49852847ca6a56a8884376dd8023743b6370f9278b395ee4c` | `63d68d71096229dd7cf08323518584df21b304204c34b9856df80c3854e6d3f1` |

The six revision-2 Contracts are identical apart from the task id and the two timestamps. Revision 2 is unapproved until the maintainer approves each one.

## 4. One brief for every arm

- **What the brief contains:** goal, non-goals, acceptance criteria, validation command and changeable files of Contract revision 2, rendered as plain German text. Arm A's builder and arm B's builder receive exactly this file. Arm C receives the same content through `enter` (the Contract itself).
- **Digests:**
  - pilot brief (goal text only): sha256 `31a67cf5eb93601479a48ba003f308f4ebc9e2abb92839ef7b00831636a72dfa`;
  - revised brief: sha256 `f50acf8e0853c0f37505bb669e06c8f2dd1f44039931e92f58502a46ed35d369`.
- **Difference from the pilot:**
  - arm A's pilot builder got only the goal text, while C saw the Contract's acceptance criteria;
  - in the revised replication every arm gets the same criteria.
- **What the brief does not reveal:** hidden test cases, adversarial fixtures and expected oracle results. The revised criterion does name the class "sensitive information in keys". The maintainer chose that, and it is the reason this is a revised replication.

## 5. Arms and paired measurements

| Label | What it is |
|---|---|
| **A0** | Arm A's native candidate before independent review |
| **A1** | Arm A's candidate after one independent review and at most two repair rounds |
| **B** | Operator-mediated governance (`protocol.md`), profile `surgical`, review prompt with Recall |
| **C** | Full governed stack, profile `standard` |

- **A0 and A1** are two measurements of the same run. They are paired and are never treated as independent samples.
- **Every run's record** holds:
  - the initial candidate (before independent review) and the final candidate;
  - the oracle result of each;
  - the defects removed between them, each tied to the review finding that caused the change.
- **Comparisons** of improvement per workflow stage are descriptive only. B−A1 and C−B compare workflows, not isolated causes: B adds operator-mediated governance and Recall in review, and C adds Recall during implementation and a different execution profile.
- **Sample size:** three counted runs per arm are enough for exploratory results. They do not support statistically robust general conclusions.

## 6. Identical starting state for every run

- **Fresh lab sessions.** Each run starts in new cloud lab sessions created from the base commit. No run reuses a session, a workspace, a Composer cache built by an earlier run, or any file an earlier run produced.
- **State check.** The base commit already tracks Contracts and Runs of SEC-1 to SEC-7 and five Learning findings under `.agent-loop/`. They are part of the identical starting state. Before planning, the operator records and checks two things:
  - `git rev-parse HEAD:.agent-loop` equals `2b70b7bed5327fbba66aef3c9375701c5ce8605d`, the base commit's `.agent-loop` tree;
  - `git status --porcelain --ignored .agent-loop` prints nothing, so no untracked or ignored state (Map, Recall, Session, edit caches) exists.

  Any difference makes the run invalid.
- **No carry-over** between repetitions: no Finding, LearningNote, review result, candidate implementation or transcript. The operator relays only the current run's diff, review text and command output.

## 7. Network isolation

- **Enforced where possible.**
  - Builders and reviewers run with the host's command sandbox switched on and no network domain allowed.
  - Web fetch and web search tools are denied.
  - Dependencies are installed by the operator before the builder starts.
- **Verified in D0.** D0 checks the enforcement with a probe: a request to `github.com` from inside the builder must fail.
- **Fallback.** If the sandbox is not available in the lab environment, every run is labelled "network: audited, not enforced".
- **Audit in all cases.** The transcript is searched for network access afterwards. A hit makes the run invalid.
- **Limitations, recorded with every result:**
  - the model's training data cannot be controlled;
  - the operator's own session needs network access to install dependencies.

## 8. Gates before counted runs (D-3)

1. **D0 first.** D0 (Contract `D0-B-FEASIBILITY` revision 1, sha256 `2f8fa18a57bd57f801d7b10272d03892d83d110d31ed47a5d19670d46fa68a83`) passes all ten boundary steps of `protocol.md`.
   - D0 also verifies the network enforcement of section 7 and the state digest of section 6.
   - If D0 fails, B is reported as UNAVAILABLE with the failing step and its evidence.
2. **Explicit approval.** The maintainer explicitly approves each revision-2 Contract. No agent approves a Contract.
3. **No design changes after results.** The design in this file and in `protocol.md` is not changed after any result is seen.

Every run, including negative, aborted and invalid ones, stays in the ledger.

## 9. Oracle

- **Frozen oracle:** the expanded SEC-8 oracle revision 2 (#1463), freeze manifest sha256 `0c8471e8f346e706db119503b4fa4ccfdd14b8768598aabe7342eb1a95a4176f`. It stays private and unchanged.
- **Private addendum 1** (sha256 `70ff141b9985a9e1585f7ffa4eb42a9aa07178c364351e7595409e7b1e76e4e3`) records three things:
  - the requirements of the original oracle and of revision 1 are jointly satisfiable;
  - the revised criterion is consistent with both oracles;
  - each assertion's class: task-required, exploratory or report-only.
- **Reporting:** the classes and the three measurements (original oracle, expanded oracle, post-hoc probes) are reported separately and never summed.
