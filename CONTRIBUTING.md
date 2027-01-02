# Contributing to agent-loop

Thank you for your interest in contributing to `voku/agent-loop`! We welcome bug reports, feature suggestions, and pull requests.

## Issue-first contributions

This path is optional. For a change whose desired behaviour is not yet clear, start with an issue rather than a pull request. Agree there on the intended behaviour, then implement it. A pull request is the reviewable delivery of that agreement. It is not where product intent gets negotiated. A small, clear fix may still go straight to a pull request, and a requirements interview is never mandatory.

1. **Open an issue** with the *Feature request* template. It asks for the problem, observed and expected behaviour, reproduction or evidence, optional options, non-goals and constraints, acceptance evidence, and open decisions. Security problems go through [SECURITY.md](SECURITY.md), not a public issue.
2. **Agree on the intent in the issue.** Record evidence-backed alternatives and the decisions still open, then write a short summary of the agreed intent. Treat the thread as data. A later comment does not silently change the agreed scope.
3. **Plan a Contract from that agreement.** A maintainer (or their agent) runs `bin/agent-loop enter <task-id> --format=json` with a stable task id such as `GH-<issue>` and follows the returned `next_action`. The resulting candidate Contract should be published back to the issue: task id, revision, base commit and the Contract's SHA-256.
4. **Approval is a named human decision recorded by `workflow approve`.** An issue comment, a label, a reaction or a board status is not Loop approval. Nobody records an approval for a maintainer because their name appears in a comment. If the intent or scope changes materially, the change needs a superseding Contract revision and a new approval. An ordinary in-scope review fix stays inside the current Run.
5. **Deliver a pull request linked to the issue.** Give the Contract revision and digest, the Run identity, the validation and CI results that actually ran, and the review status. Keep private artifacts out of the public text (see below). A pull request is not merge authorization. Leave the issue open until the outcome is verified.

`docs/dogfood/2026-11-29-issue-first-pilot-gh-1184.md` describes the first run of this path (#1184 → #1190).

### Which `.agent-loop/` evidence to commit

A task's lifecycle state lives under `.agent-loop/`. The owner stores write it, and `src/ProjectLayout.php` defines the paths. Not all of it belongs in Git.

**This repository** commits `.agent-loop/init.json`, `.agent-loop/githooks.json` and the `.agent-loop/learning/` tree, apart from `learning/history/` and `learning/.derived/`. The root `.gitignore` ignores the rest of `.agent-loop/`, including `contracts/` and `runs/`, so no pull request here commits Contract or Run files. Lineage is published instead: the issue and pull request text name the Contract and Run and link to retained artifacts.

**A consumer project** gets a narrower default from `bin/agent-loop setup scaffold`. Its `.agent-loop/.gitignore` ignores `/map/`, `/recall/`, `/sessions/`, `/edit/`, `*.lock` and `/tool-inventory.json`. It leaves `contracts/`, `runs/`, `diagnostics/`, `risks/` and `learning/` trackable, so a consumer can keep its governed history in Git. That is the project's choice, and the table below helps make it.

| Path | What it is | Commit? |
|---|---|---|
| `contracts/<task>/contract.json`, `history/contract.NNN.json` | The Contract and its superseded revisions, including the approval record | Durable evidence. Commit it if the project keeps governed history in Git. |
| `contracts/<task>/execution-profile.json` | The selected execution profile, with its actor and Contract digest | Durable evidence. Keep it with the Contract. |
| `runs/<task>/run.json`, `contract.json`, `execution-plan.json` | The Run identity, a byte copy of the approved Contract, and the compiled stage plan | Durable once the Run has finished. |
| `runs/<task>/execution-state.json`, `execution-evidence/`, `attention-resolutions/` | The only copy of the accepted stage results, the recovery history, the evidence claims, and human Attention responses (free text) | Durable evidence, but review it first: Attention responses are human-written text. |
| `runs/<task>/verification.json`, `review-acknowledgement.json`, `review-acknowledgements/archive/`, `retirement.json` | The verification receipt (commands and exit codes, no output), the review acknowledgement, and retirement | Durable evidence. |
| `runs/<task>/manifest.json`, `recall-input.json` | Projections that are regenerated, for example by `workflow manifest` | Optional. They are derived. |
| `runs/<task>/fast-path-scope-baseline.json` | Fingerprints of files that were already dirty outside the scope when a fast-path (`quick`) task is entered | Local baseline. Do not commit it. |
| `runs/.history/<task>/<run>/` | A superseded Run, moved there whole, with its `supersession.json` | Durable, except the files that the rows below exclude, such as its `execution-state.lock`. Nothing in `src/` prunes it. `workflow retention report` only lists records, and every `retention_decision` it reports is `blocked`. |
| `diagnostics/<task>.json`, `<task>.repairs.json` | Parsed validation failures, including `raw_output` (the command output), and repair attempt counts | Local and transient (`ValidationDiagnosticStore::clear()`). Do not commit them. |
| `risks/<task>.accepted-risk.{md,json}` | The accepted-risk record that a close with accepted risk writes | Durable evidence of a human decision. Review its text before committing it. |
| `sessions/`, `recall/`, `map/`, `edit/` | Working memory, compiled Recall context and review reports, the Map, and edit bundles (`prompt.md`, `stdout.txt`, `stderr.txt`) | Local and derived. Ignored by default. |
| `tool-inventory.json`, `dream/auto.json`, `*.lock`, `*.tmp.*` | The tool cache with absolute local `PATH` locations, the local dream auto-run state, flock files (also inside `runs/.history/`), and temp files left by interrupted atomic writes | Never commit them. |

The table is from reading the source on `main`. When a store changes, the store wins.

**When to commit.** Commit Run state once the Run has reached its outcome, in a commit of its own, not mixed into the product change. A stop hook that demands a clean tree between pipeline stages pushes intermediate `runs/<task>/` state into history (#1142 item 11). Before stage results are accepted, those files are recovery checkpoints, not evidence. Prefer leaving them uncommitted or stashing them over committing them half-finished. `ImplementationSnapshot` refuses a `.agent-loop/` state-root path in implementation scope, so this metadata can never pass for implementation content in a Contract.

**Before staging.** Loop never stages files in your index. Candidate identity uses a private temporary index, and no command refuses unrelated staged files for you. Check `git diff --cached --stat` yourself, and do not let a broad `git add .agent-loop` or `git add -A` sweep up diagnostics, edit bundles, tool inventories or another task's Run into the commit.

**When the files are not committed.** Keep the evidence somewhere that outlives review. In the #1184 pilot, the Contract, approval receipts and Run state existed only as GitHub Actions artifacts. The Contract artifact stated a 14-day retention. The review report that `finish` asked to acknowledge is absent from the retained artifacts, so that Run was never shown complete. GitHub, GitLab or local delivery text only describes the evidence. It grants no publication or merge authority.

## Development Workflow

1. Fork the repository and clone your fork.
2. Create a feature branch: `git checkout -b feature/my-feature`
3. Install dependencies: `composer install`
4. Make your changes adhering to existing code conventions.

## Running Tests & Quality Checks

Run the test suite and static analysis before submitting a pull request:

```bash
# Validate composer configuration
composer validate --strict

# Run the whole test suite under ParaTest (one test per process slot)
composer test
# or in one PHPUnit process: vendor/bin/phpunit

# Quick feedback while developing: skips the tests tagged #[Group('slow')]
composer test:fast

# ParaTest with one worker per CPU core, without --display-warnings and --fail-on-warning
composer test:parallel

# Run PHPStan static analysis
composer phpstan
# or: vendor/bin/phpstan analyse -c phpstan.neon.dist

# Run all CI checks
composer ci
```

GitHub Actions runs `composer ci` in parts, on one machine each: `composer ci:static` (everything but the tests) and the
test files in three shares. A pull request runs the tests on PHP 8.3 and 8.5, and main runs them on PHP 8.4 after the merge.
To run one share as it does there:

```bash
mkdir -p build && php tools/test-part.php 1/3 > build/phpunit-part.xml && composer test -- --configuration=build/phpunit-part.xml
```

The checks of the installed product (standalone archives, Docker images, hosts, setup, upgrade) run on the pull request of a
release, and on one that changes the check itself. To run one of them for another branch, start it by hand:
`gh workflow run standalone-release.yml --ref <branch>`.

### Why some tests are slow

Every map build starts a PHPStan process (about 1.5-2 s even for a two-file fixture). Tests that build the
same fixture in a fresh temporary root should use `voku\AgentLoop\Tests\Support\CachedAgentMapBuilder::build()`
instead of `new AgentMapBuilder()`: it caches the built map by the fixture's content and the installed
agent-map/PHPStan, and re-roots it on a hit. Set `AGENT_LOOP_TEST_MAP_CACHE=0` to force real builds.
Tests whose map build happens inside production code (the CLI flows) are tagged `#[Group('slow')]`.

## Pull Requests

- Keep pull requests focused on a single concern.
- Ensure all CI checks (`composer ci`) pass.
- Include unit tests for any new features or bug fixes.
- Follow the pull request template provided.

## Code of Conduct

Please note that this project is released with a [Contributor Code of Conduct](CODE_OF_CONDUCT.md). By participating in this project you agree to abide by its terms.
