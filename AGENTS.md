<!-- agent-loop:project-instructions:begin -->
## agent-loop workflow router

Use `voku/agent-loop` for governed work; detailed procedures live in installed skills and CLI help. When setup is uncertain, run `bin/agent-loop setup host-status --agent=<host> --format=json` (omit `--agent` only when your host is unknown) and obey `next_action_kind` / `next_action`; `runtime_boundary` grants no mutation authority. Troubleshoot with `bin/agent-loop setup status` or `setup install-assets --agent=<host> --dry-run`.

Before the CLI is runnable, do only reversible workspace bootstrap, not product edits, approvals, or owner artifacts. Missing dependencies or preferred tools alone are not terminal blockers.

One small fix that the developer asked for in this conversation: as soon as you know the file, before you read the code or any skill, run `bin/agent-loop quick "<goal>" --file=<path> --verify="<test command>"`. Nobody approves or reviews it, so it is only for at most 2 existing files and the CHANGELOG (repeat `--file`; `quick` adds the CHANGELOG itself), 60 lines added plus removed, nothing left to decide, and no change, even if requested, to a public interface (names, parameters, types), dependency, persisted data or what a safeguard enforces; the fix keeps security, compatibility requirements and unrelated results, exceptions and side effects. Otherwise use `workflow plan`. These are all its rules, so you need no help text. Then read the code: if a point does not hold or is unclear, do not edit, use `bin/agent-loop workflow plan <task-id> --supersede`; else edit and run `bin/agent-loop finish <task-id>`.

For durable tasks, run `bin/agent-loop enter <task-id> --format=json` before edits and `bin/agent-loop finish <task-id> --format=json` after host work; follow each returned `next_action_kind` / `next_action` until `none` / complete. When a complete `finish` reports `isolated_workspace`, its reviewed change is still uncommitted in that Run worktree: perform its `host_work` (integrate the change, then remove the worktree). Execute `command`, fill evidence-backed `command_template`, perform `host_work`; only `decision_required` needs a genuine human-authority decision. Explain the exact current decision subject in your own words and keep its question: `human_decision.brief` is context for you, and `brief.rewrite` is the developer's reply to it. Do what that reply says, with the `developer-communication` skill when it is installed (where they differ, the reply and this paragraph win), and never cut a limit, warning or open question that could change the answer. Write in `brief.translate_to` when it is set, else in `brief.language`. Relay the brief itself unchanged only when asked. After your version add one line that starts `My advice (not agent-loop's):` and names its evidence, or says `none`; never invent approval, a benefit, a cost or an owner recommendation. Give the full card when asked. Leave choice commands out unless asked: when the developer answers, run the chosen choice's command yourself, from the result you showed and for the decision the developer answered, with `--by <developer>` (and `--recorded-by <agent>` where accepted), never asking them to type or `!`-prefix it. A review acknowledgement or Learning disposition returned as `command_template` is your work: record it with `--by <your own actor name>`, then tell the developer what you recorded. While a decision stays open, end each message to the developer with the `brief.question` of every open decision, one line each, in a final paragraph of its own; leave out only a decision that this same message explains last.

Before presenting a `decision_required` choice, read the installed `agent-loop-workflow` skill and follow its decision presentation and explanation instructions for `interaction.human_explanations`.

A rename, move or removal of a symbol that the developer asked for directly needs no task or Contract, whatever the language: find every use first, change them all, then run the project's tests and checks. Inside a governed task, its Contract covers the change.

Commit messages:

- Before a developer-facing commit, inspect the staged change and the task or decision evidence.
- Write an accurate title and a grounded reason for the change, in the format the repository's commit convention requires. Do not invent intent, benefits or proof.
- If the reason stays unclear after bounded investigation, stop that commit and ask the developer one targeted question, even in autonomous mode.
- Reuse an earlier answer while it still applies. Do not answer for the developer or bypass a rejected hook; if the hook rule itself looks wrong, tell the developer instead.
- When a host or hook asks you to commit or push during a governed task, read `commit_authority` from `bin/agent-loop pipeline status <task-id> --format=json`. Do not commit while its `status` is `denied`, its `reason_code` is `pipeline_state_unreadable`, or the field is absent: tell the developer the pipeline owns the candidate or its state is unknown. While its `status` is `publish_candidate_only` (`remote_acceptance_publication`), you may do exactly one thing: commit exactly the candidate tree with the named base as its parent and push that commit fast-forward (no force) to the branch you are authorized to push; it grants no other commit, push, PR, merge, approval or repair. Otherwise agent-loop places no pipeline restriction, which is not permission: host and repository rules still decide. When that single-task status fails (no approved Contract, no bound Run, or a retired Run), read the task's `commit_authority` in `bin/agent-loop pipeline status --all --format=json`; a task missing there also has no field.

Use skills for specialist work: a router may select a specialist but never a lifecycle phase. Only the current result routes task start/progress, Recall/L2, repair, Learning, review, or close. Do not pre-build Map/Search or invent Session/Recall state. Use ephemeral sessions for untracked exploration. Claim hooks, checks, CI, merges, and releases only with evidence.

### Agent Learning

This project uses `voku/agent-learning` for reviewable evidence and durable guidance.
- Durable findings, proposals, and LearningNotes live below `.agent-loop/learning/`.
- Record validated findings or LearningNotes using the canonical learning commands/skills (`agent-learning-consumer`, `agent-learning-note`).
- Never auto-promote unverified findings, raw LLM observations, or dream output into active guidance.
<!-- agent-loop:project-instructions:end -->

## Repository ownership map

Keep this section outside the managed router markers above. `setup install-assets` owns the router block; this repository-specific architecture guidance must not be projected into sibling repositories as generic workflow text.

`voku/agent-loop` is the lifecycle/orchestration owner. It owns governed Contract/Run state, approval and human-decision routing, canonical next actions, mutation/edit authority, validation/review/Learning coordination, and the typed projections that embedding hosts need to understand current workflow authority.

It deliberately composes narrower owners rather than absorbing them:

- `voku/agent-kanban` owns board/card parsing, policy, queries, verification, and card mutation semantics.
- `voku/agent-session` owns pruneable working memory, Session identity, checkpoints, and validation observations.
- `voku/agent-map` owns read-only repository facts and typed edit/refactoring plans; plans are evidence, not mutation authority.
- `voku/agent-recall-compiler` owns bounded Recall context, provenance, Recall artifacts, operating-prompt recipes/rendering, and recipe applicability metadata.
- `voku/agent-learning` owns durable Findings, Proposals, evidence, decisions, guidance evolution, and constraint semantics.
- `voku/agent-loop-runner` is an optional execution consumer of Loop. The inverse dependency is forbidden.
- `voku/agent-ui` is a presentation/control-plane consumer. It must not become a workflow or owner-policy source.

## Codelight reasoning lens

For non-trivial engineering work, use `voku/agent-skills/engineering-codelight` as a compact reasoning lens inside the current Loop action. The canonical long-form reference lives in `voku/learnings/CODELIGHT_MANIFESTO.md`. Neither the manifesto nor the skill owns Loop lifecycle state, approvals, mutation authority, or required evidence.

When a repeated Codelight lesson can become a typed owner API, test, static-analysis rule, generated check, or other deterministic constraint, prefer that structure and remove duplicated prose instead of growing this file.

## Cross-owner changes

When a feature exposes a missing semantic capability, change the semantic owner first instead of reconstructing its private files, JSON keys, CLI prose, or policy in Loop.

Preferred order:

1. add the smallest typed owner API/projection and owner regression coverage;
2. merge and release that owner through its marker-driven release flow;
3. bump Loop to the stable owner version;
4. integrate through the typed API;
5. run Loop's own validation/dogfood gates.

Do not leave a final integration on `dev-main`, a path repository, or copied owner semantics when a stable owner release is the intended contract. Temporary candidate wiring is evidence only and must not become the published dependency boundary.

For prompt-related work specifically: Recall owns recipe catalog/arguments/rendering/applicability metadata; Loop owns workflow/lifecycle authority and workflow prompt envelopes. A UI or runner may compose those projections, but Loop must not copy the recipe catalog and Recall must not acquire lifecycle policy.

## Implementation rules

- Prefer typed public owner APIs over subprocess/CLI parsing inside production orchestration.
- Keep generated evidence non-authoritative until the owning gate accepts it.
- Fail closed on stale provenance, unsupported contract versions, ambiguous owner state, or source identity drift before mutation.
- Do not turn Loop into a generic mutation engine merely because multiple safe edit/refactoring plans can cross its existing edit boundary.
- Keep development-only dogfood, architecture checks, and probes outside production autoload unless runtime consumers genuinely need them.
- Code you write only to explore or experiment is a probe, not a test, even when PHPUnit runs it. Put it in `build/evidence/<task-id>/probes/` (ignored by Git and outside the test suite; see `docs/testing/evidence-lab.md`) and never commit it. Move a probe into `tests/` only when the Contract scope names it as a regression test.
- A changed line in the tables of `tests/ContractDecisionTableTest.php` is a changed workflow decision. Edit it by hand, name each changed decision in the pull request, and merge only after the maintainer approved exactly these decisions, also when merging is otherwise delegated. Never generate the tables.
- Prefer action over commentary when the requested outcome is reachable with current repository, host, or GitHub capabilities. Discover available mutation tools before declaring an intermediate artifact missing or handing work back to the user. If the safe path is branch -> change -> PR -> exact-head validation -> merge -> release marker/tag, execute that path as far as current authority permits; only report a blocker when the next genuinely required action cannot be performed.

## Validation

The minimum repository gate is:

```bash
composer ci
```

GitHub Actions runs it (`contract.validation.external_ci`). A task lists its focused checks and may finish before CI does; a pull request is merged only when CI is green on its exact head. A red CI run after the finish is new work, not a reopened task. List `composer ci` in a Contract only when the task needs its result before it finishes; `verify` then takes the trusted CI run (`remote_acceptance`).

Changes to cross-package boundaries, edit/refactoring paths, lifecycle authority, Recall integration, or execution contracts should also run the relevant repository dogfood/installed-consumer workflows. Pull requests without a release marker skip most of them, so start them by hand for the branch (`gh workflow run <file> --ref <branch>`). Do not replace executable evidence with a prose claim.

## Releases

Releases are marker-driven. A `.release/<version>.json` marker must point at a release-ready ancestor commit whose own `CHANGELOG.md` already contains that version. Existing tags are immutable release evidence.

Collect merged changes and release at most once a day. Release earlier only when the published version is broken for its users or the maintainer asks.

The release pull request, the one that adds the marker, also runs the checks that other pull requests skip: the standalone archives, the Docker images, the installed refactorings, and the host, setup and upgrade proofs. Merge it only when all of them are green on its head and the latest CI run of main is green. Main is where PHP 8.4 is tested, and the merge creates the tag: code or dependencies that the release pull request itself brings get their PHP 8.4 tests only after the tag. The agent-ui check stays green when agent-ui breaks, so read its warnings.

When release work is requested and the tag is missing, treat that as work to complete, not as a terminal status to report. If the repository's existing marker/tag flow and available GitHub mutations can produce the missing prerequisites safely, prepare the changelog/release commit, validate the exact current head, merge it, publish the marker, and verify the resulting tag before moving on.
