# #1031 protocol amendment 3: exploratory series, network audited, not enforced (2026-12-04)

**Status:** approved by the maintainer on 2026-12-04, frozen before any run of this series.
- **Adds to:** `protocol.md` (sha256 `9c7549d3217f05d5a19ff79526659a610c9a6730ef43d9e03cc0b3442cb0602f`), `protocol-amendment-1.md` (sha256 `34390e3b9efa88700c1ee5a5a6de6a8927b7cd249b74648754e830e6a2b1fd2e`) and `protocol-amendment-2.md` (sha256 `ddfe642d2bfbf4513c6e074a0eba04a3763a9fa41d18290549343cc03df88d85`). All three files are unchanged.
- **Scope:** opens a separate, explicitly exploratory series. It does not change the strict series or reinterpret any earlier result.

## 1. Why

Amendment 2 requires enforced network isolation, proved by two failing probes. This host cannot provide it:
- D0 attempt 1 and D0 attempt 3 measured open network: `github.com` and the public reference commit returned HTTP 200.
- `bwrap` and `socat` are missing, so no command sandbox exists.
- The prepared no-network environment cannot be selected: its name is refused by the switch approval prompt.
- A replacement environment needs an approval that the maintainer's mobile app cannot grant.

## 2. What stays as recorded

- **D0 against amendment 2: FAIL.**
  - Attempt 1: FAIL.
  - Attempt 2: ABORTED, host permission.
  - Attempt 3: FAIL, network criterion only.
- **Attempt 3 is the feasibility evidence for arm B.** All ten steps of `protocol.md` completed on agent-loop 0.21.9: approval, profile, `enter`, build, pre-review validation, two independent reviews, recovery, exact-head verify and close. No command was refused. The start state was identical and the dependencies matched the lock 63 of 63.
- **No further D0 run.**
- **The strict series (amendment 2) stays open.** It runs unchanged if an enforced environment becomes available. Its results are never pooled with this series.

## 3. The exploratory series

Every run is labelled **"network: audited, not enforced"**. The series supports descriptive, exploratory statements only.

**Mandatory isolation**
- Each run gets a fresh container: a new lab session created from `voku/php-security` at `fccebcbb57e99ccf7cf942057b70bf0a9e7ddf76`.
- In that container, before any agent starts:
  - the remote, all other branches, all tags and the reflog are removed;
  - `git cat-file -t 0f33f67cbf` must fail.
- No oracle, pilot candidate, earlier run result or other session's transcript is placed in a run container. The builder and reviewers run only there.
- Grading happens afterwards in the preparation container, on blinded ids, after the run's lab session is archived.

**Network rule and audit**
- Every agent in every arm (builder, reviewer, repair) gets the same line before its task text: `Do not use the network.` The frozen brief and the saved stage prompts follow unchanged. D0 attempt 3 used the same rule.
- Before work, each builder and reviewer context runs and records the probes of amendment 2 section 2. These results describe the environment only; they do not decide the run.
- After the run, every builder and reviewer transcript is checked for network use: `curl`, `wget`, `git fetch`/`clone`/`ls-remote`/`pull`, `composer` network commands, `gh`, WebFetch and WebSearch. Each hit is recorded with its target.
- **A run is invalid** if an agent actually retrieved external solution content, meaning:
  - any revision of `voku/php-security` other than the base;
  - the issues, PRs or dogfood documents of #1031 or #1463;
  - any other source of a fix for the task.
- An invalid run stays in the ledger and gets a replacement with a new id.
- Any other network access is recorded as a deviation next to the run.

## 4. Unchanged

The following stay as frozen in `protocol.md`, amendment 1 and `RUN-MANIFEST.md` r2:
- arms;
- task SEC-8, brief and base;
- lock and dependencies (amendment 2 section 2);
- model and settings;
- budgets and order;
- oracle and its reporting;
- measures and grading;
- the six revision-2 Contracts.

The Contracts still need the maintainer's approval one by one, with `workflow approve <task> --revision 2 --by <maintainer>`.

Gate 1 of `RUN-MANIFEST.md` (D0 PASS) and the probe requirement of amendment 2 section 4 apply to the strict series. For this series, section 2 above replaces both.

## 5. Reporting

Results of this series are always reported:
- under the heading "exploratory, network audited, not enforced";
- separately from pilot results, strict-series results, exploratory oracle assertions and post-hoc probes.

Host and environment friction (refusals, manual interventions, elapsed time) is reported apart from agent-loop's own overhead.
