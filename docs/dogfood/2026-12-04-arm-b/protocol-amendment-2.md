# #1031 protocol amendment 2: corrections from D0 attempt 1 (2026-12-04)

**Status:** frozen before any counted run.
- **Corrects:** `protocol-amendment-1.md` (sha256 `34390e3b9efa88700c1ee5a5a6de6a8927b7cd249b74648754e830e6a2b1fd2e`) and `protocol.md` (sha256 `9c7549d3217f05d5a19ff79526659a610c9a6730ef43d9e03cc0b3442cb0602f`). Both files are unchanged.
- **Scope:** only how the frozen steps are executed with agent-loop 0.21.9 and how the environment is built. None of these is changed: the arms, the tasks, the Contracts, the brief, the oracle, the measures, the gates.

## 1. D0 attempt 1: FAIL (uncounted)

D0 attempt 1 ran on 2026-12-04 in one operator lab session. The builder and reviewers ran there as fresh subagents. It is recorded as **FAIL** for three reasons:
- step 10 (close) did not complete;
- two commands were refused (section 3);
- network isolation was not enforced: from the run session, `github.com` and the public reference commit returned HTTP 200, and no command sandbox exists (`bwrap` and `socat` are missing).

These steps passed: approval, profile, `enter`, build (approximated), validation, two independent reviews, recovery and exact-head verify. The starting state was identical to the base. The builder made no commit.

The run ledger (282 files, `SHA256SUMS` sha256 `7d8207935c39110c7fa3304fd6e3dc97b0164169c8f59063be863b28f24cdcef`) is kept with the results. D0 attempt 1 is not counted and is not overwritten. A new D0 attempt follows this amendment.

## 2. Environment

- **Lock prerequisite.** The pinned lock (sha256 `1d8fdc8d…`, unchanged) installs `phpstan/phpstan` 2.3.7 from the path `/tmp/claude-0/phpstan-2.3.7`. Before `composer install`, the operator runs:

  ```
  git clone --depth 1 --branch 2.3.7 https://github.com/phpstan/phpstan /tmp/claude-0/phpstan-2.3.7
  ```

  The operator then checks two things:
  - `HEAD` is `90c91c2498849ab8cc4e873864bbf1cb2bf6ea12`;
  - `find . -path ./.git -prune -o -type f -print | sort | xargs sha256sum | sha256sum` is `586e51fda0c44b8d467134599fe856490b8b923f4eefe529609dd042f0b774af`.

  A mismatch stops the run.
- **Non-root.** As root, `composer ci` on the base fails: `Fail2banTest::testServerCheckUnreadableFilter` is risky because root can read a mode-0000 file. As user `nobody`, the base passes (418 tests, PHPStan clean). Two consequences:
  - every lifecycle command (`workflow`, `enter`, `pipeline`, `finish`, `agent-learning`) runs as `nobody`, in a checkout owned by `nobody`;
  - agents run commands as root. If one reports this failure, that is a known property of the environment and applies equally to every arm.
- **Network enforcement.** The cloud environment `SEC-8 builder (no network)` allows no hosts, no package registries and no MCP servers. Each run session:
  1. starts on the default environment;
  2. installs dependencies;
  3. moves onto that environment (network only, maintainer-approved prompt) before any builder or reviewer starts;
  4. proves the block: `curl https://github.com/voku/php-security/commit/0f33f67cbf` and `git ls-remote https://github.com/voku/php-security` must both fail.

  A run in which either probe succeeds is labelled "network: audited, not enforced".
- **Builder workspace.** `git archive` drops `tests/` and the tool configs, because php-security marks them `export-ignore`. The builder therefore gets a local clone of the base with `.agent-loop/` removed, the vendor tree copied in and the remote removed, as `protocol.md` element 2 already says.

## 3. Command forms in agent-loop 0.21.9

| Element | Prose in `protocol.md` | Form that 0.21.9 accepts |
|---|---|---|
| 4 build | `build completed --candidate <commit>` | `pipeline submit <task> --outcome completed --summary <text> --context-id <id> --workspace <checkout>`. The candidate is the content-addressed `git-tree-v1:<base>:<tree>` of the operator's commit |
| 9 recovery | `pipeline recover <task> --candidate <rev>` | `--candidate git-tree-v1:<base>:<tree>` of the new commit, plus `--workspace <checkout>` |
| 10 close | `finish` with the same Learning inputs as C | `finish --reviewed-report-sha256 <review sha> --by <maintainer>` acknowledges the review. Then the Learning gate. If reviews recorded observations, `no_durable_learning` is unavailable. `findings_recorded` accepts only a **validated** Finding. Validation, or a `follow_up_required` reference, is the maintainer's act |

The operator always uses the stage's own `next_action` as the syntax source. A command refused because of prose syntax is recorded as a deviation and retried in the `next_action` form.

## 4. What D0 must show before counted runs

All ten steps of `protocol.md` must complete. Step 10 must reach a closed Run. In addition, D0 must show:
- an identical starting state (amendment 1, section 6);
- both network probes failing after the environment switch.

D0 is never counted.
