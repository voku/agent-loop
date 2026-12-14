# V2-07: native vs Map caller search on agent-loop (agent-map#242, D10)

## Decision

**Native search was at the ceiling; the Map did not improve correctness.**

- The native arm (Grep/Read/Glob only) found every call site in all 6 frozen cases: 100 % precision and 100 % recall, 0 extras. The largest case had 149 sites among 523 same-name `->find(` calls.
- The decision says not to repeat experiments at the demonstrated native ceiling, so every case ran once (n=1). Only 3 cases were also run on the Map arm.
- The Map arm also scored 100 %. Its cost moved both ways:
  - C2: 40 % cheaper.
  - C6: 9 % cheaper.
  - C5: 26 % more expensive.
- The Map arm took about 2× the wall time on the two large cases, and needs a map build first: 36 s cold / 11 s warm, about 0.8 GB RSS.

On this repository, caller lookup for a signature change gives no evidence that the Map earns its cost.

Actionable finding for agent-map (finding only, not implemented):

- `agent-map callers` truncates at 20 relations by default. C5 had 71 relations omitted and C6 had 129.
- The agent had to discover `--limit` through `--help`.
- It then re-checked the map output with grep. That accounts for most of the extra turns and tokens on C5/C6.

## Results

| Arm | Case | Expected | Hits | Extras | P / R | Tokens in | Tokens out | Cost USD | Turns | Wall s | agent-map calls |
|---|---|---:|---:|---:|---|---:|---:|---:|---:|---:|---:|
| native | C1 | 8 | 8 | 0 | 1.0 / 1.0 | 74,919 | 1,956 | 0.381 | 9 | 25.3 | – |
| native | C2 | 20 | 20 | 0 | 1.0 / 1.0 | 115,249 | 4,275 | 0.594 | 15 | 44.4 | – |
| native | C3 | 24 | 24 | 0 | 1.0 / 1.0 | 71,781 | 3,629 | 0.452 | 14 | 37.3 | – |
| native | C4 | 15 | 15 | 0 | 1.0 / 1.0 | 102,331 | 2,531 | 0.567 | 13 | 31.9 | – |
| native | C5 | 91 | 91 | 0 | 1.0 / 1.0 | 120,074 | 6,399 | 1.034 | 10 | 57.3 | – |
| native | C6 | 149 | 149 | 0 | 1.0 / 1.0 | 304,653 | 7,867 | 1.525 | 12 | 70.7 | – |
| map | C2 | 20 | 20 | 0 | 1.0 / 1.0 | 65,317 | 2,960 | 0.359 | 8 | 35.9 | 4 |
| map | C5 | 91 | 91 | 0 | 1.0 / 1.0 | 327,613 | 11,056 | 1.306 | 23 | 107.6 | 4 |
| map | C6 | 149 | 149 | 0 | 1.0 / 1.0 | 497,004 | 13,374 | 1.388 | 28 | 141.6 | 11 |

- "Tokens in" counts input + cache read + cache creation.
- The Map build cost comes on top of the Map-arm rows; see `build-costs.txt`.
- Total spend: **$7.61** (native $4.55, map $3.06).

## Method

**Consumer.** A fresh copy of agent-loop at `9a9c701`.

- Removed: all routing and instruction text (AGENTS/CLAUDE/GEMINI/MEMORY, `.agent-loop`, `.claude`, `.github`, docs, examples, `*.md`).
- Dependencies are the published Packagist releases: agent-map 0.26.6 and agent-edit 0.8.5, with phpstan 2.4.0.
- The native copy also has the `.agent-map` directory and the agent-map/agent-edit binaries removed.

**Frozen cases.** `frozen-cases.json`, sha256 `27a39429…4e268`.

- C1–C4 were frozen before any arm ran.
- C5/C6 were added after the native ceiling pass on C1–C4 and before any C5/C6 run. They harden the ambiguity: 764 `->load(` and 523 `->find(` same-name sites.
- C1 is the V2-02 interface case (`EditRunner::run` and its 4 implementations).
- Expected sites come from PHPStan-resolved relations, then an audit: every grep `->method(` site must lie inside a resolved relation or be explained. Three were explained and none of them is a target site:
  - one sprintf string;
  - two `RunLearningDecisionStore::find` calls in a rule fixture.

**Isolation.** Each run is a headless `claude -p` with:

- a fresh `HOME` and `CLAUDE_CONFIG_DIR`;
- auto memory disabled;
- `--setting-sources ""`, `--strict-mcp-config`, `--disable-slash-commands`, `--no-session-persistence`;
- additional-directory env vars unset;
- the same model pinned for both arms (recorded in the raw streams);
- `--max-turns 40`.

**Arms.**

- Native: tools `Read,Grep,Glob`.
- Map: tools `Read,Grep,Glob,Bash`, with Bash allowed only as `vendor/bin/agent-map:*`. The prompt adds one sentence naming `vendor/bin/agent-map callers '<FQN::method>' --format=json`.

**Scoring.** `score.py` parses the final `{"sites":[…]}` JSON.

- A hit is the same file with the reported line inside the relation's line span.
- Every other reported site is an extra.

**Reproduce.**

- Set `V207_DIR` (holding `base/`, `native/`, `frozen-cases.json`) and `MODEL`.
- Run `run.sh <native|map> <case> <rep>`.
- Run `score.py`. It writes `results.csv`; in the committed copy the model column is redacted.
- Raw stream-json transcripts were kept outside the repository and are not committed.

## Limits and threats to validity

- **The oracle shares its engine with the Map arm** (PHPStan). Native agreed with it on all 327 sites, which argues against a shared blind spot, but proves nothing about receivers neither side resolves.
- **n=1 per cell.** This was deliberate, under the "do not repeat at the native ceiling" rule, so cost and wall differences are single samples and not significant.
- **Runs were concurrent.** Arms ran in parallel batches beside other host work, so wall times and build times are noisy.
- **The Bash prefix permission still let the Map agent run compound commands** (grep, jq, `php -r`, redirects). The arm is therefore "Map plus shell", not Map alone. Native had the Grep tool either way.
- **The default `--limit` truncation hurt the Map arm.** With a larger default, the Map arm would likely beat native on C5/C6 tokens. That remains untested.
- **Scope:** one repository, one commit, one model. Method-caller lookup only; no renames, moves, property or constant references, and no dynamic calls.
