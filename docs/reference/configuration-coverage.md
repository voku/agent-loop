# Project configuration coverage

This page lists every setting a reader accepts in `.agent-loop/init.json`, and whether the [setup wizard](setup-wizard.md) asks about it (#1632). `ProjectConfigurationCoverageTest` keeps it complete. A setting added to the defaults of `InitConfigLoader::load()`, to `InitWorkflowPaths::KEYS`, `InitConfigLoader::RUNTIME_CONTAINER_KEYS`, `GitActionPolicy::ACTIONS`, `InitReviewPolicySettings::REVIEW_KEYS` or `InitContractSettings::VALIDATION_KEYS`, or a new wizard question, fails that test until it is classified here and in the test.

The classes:

- `wizard`: a wizard question proposes it. The wizard writes nothing; `setup apply --answers` applies the reviewed changes after confirmation.

Every setting is in this class. The optional `project.advanced` question groups the settings that need migration, add trusted inputs or relax projected restrictions, so a run that skips it is not asked about each one. The Reason column says what to check before `setup apply --answers` writes such a change.

## Local overrides

A developer may keep their own presentation settings for one project in `.agent-loop/init.local.json`, next to `init.json`, as `phpstan.neon` sits next to `phpstan.neon.dist` (#1845). It is loaded after `init.json` and overrides single values, never the whole file. Locally overridable in `.agent-loop/init.local.json`: `prompting.language`, `prompting.blindspots.tone`. Any other setting in it is ignored with a warning, so a local file cannot change approval, validation, Git, review or path policy; an invalid value keeps the project's value and is reported. Contracts, approvals and validation record the committed `init.json`, never the local file. `setup status` lists every local value with the project value it overrides, and warns when Git does not ignore the file; `setup wizard` shows the local value next to the question it overrides. The response language is resolved from the most specific source: the host session's language, `init.local.json`, the user's default language (`workflow interaction --default-language`), `init.json`, then `en`.

## Settings

| Setting | Read by | Default | Class | Reason |
| --- | --- | --- | --- | --- |
| `paths.skills_root` | `InitWorkflowPaths` | host default | `wizard` | Question `project.advanced` (manual review). Moves where assets are projected. Existing projections are not moved, so it needs a deliberate migration. |
| `paths.subagents_root` | `InitWorkflowPaths` | host default | `wizard` | Question `project.advanced` (manual review). Same as `paths.skills_root`. |
| `paths.codex_hooks_root` | `InitWorkflowPaths` | host default | `wizard` | Question `project.advanced` (manual review). Same as `paths.skills_root`. |
| `paths.claude_hooks_root` | `InitWorkflowPaths` | host default | `wizard` | Question `project.advanced` (manual review). Same as `paths.skills_root`. |
| `paths.tools_root` | `InitWorkflowPaths` | `setup sync-tools` default | `wizard` | Question `project.advanced` (manual review). Same as `paths.skills_root`. |
| `paths.state_root` | `InitWorkflowPaths` | `.agent-loop` | `wizard` | Question `project.advanced` (manual review). Moves workflow state. Existing Contracts, Runs and Sessions are not moved with it. |
| `paths.board_root` | `InitWorkflowPaths` | under `state_root` | `wizard` | Question `project.advanced` (manual review). Same as `paths.state_root`, for the board. |
| `paths.sessions_root` | `InitWorkflowPaths` | under `state_root` | `wizard` | Question `project.advanced` (manual review). Same as `paths.state_root`, for Sessions. |
| `paths.learning_root` | `InitWorkflowPaths` | under `state_root` | `wizard` | Question `project.advanced` (manual review). Same as `paths.state_root`, for Learning. |
| `paths.recall_root` | `InitWorkflowPaths` | under `state_root` | `wizard` | Question `project.advanced` (manual review). Same as `paths.state_root`, for Recall. |
| `paths.map_root` | `InitWorkflowPaths` | under `state_root` | `wizard` | Question `project.advanced` (manual review). Same as `paths.state_root`, for the map. |
| `agents.<agent>.status` | `InitConfigLoader`, `InitAgent` | none | `wizard` | Question `project.advanced` (manual review). Marks a host name as a legacy alias; only projects that still call a host by an old name need it. The answer replaces the whole alias map. |
| `agents.<agent>.maps_to` | `InitConfigLoader`, `InitAgent` | none | `wizard` | Question `project.advanced` (manual review). Same as `agents.<agent>.status`: the canonical host the alias stands for. |
| `package_skills` | `InitConfigLoader` | `true` | `wizard` | Question `project.advanced` (manual review). Turning it off removes the shipped workflow skills the governed lifecycle relies on. |
| `package_subagents` | `InitConfigLoader` | `true` | `wizard` | Question `project.advanced` (manual review). Same as `package_skills`, for subagent definitions. |
| `extra_skills_roots` | `InitConfigLoader` | `[]` | `wizard` | Question `project.advanced` (manual review). Adds project-local skill directories as trusted input; there is nothing to detect, and a duplicate skill source fails `install-assets`. |
| `agent_skills` | `InitConfigLoader` | `[]` | `wizard` | Question `agent_skills.optional`. |
| `recall.document_manifests` | `InitConfigLoader` | `[]` | `wizard` | Question `project.advanced` (manual review). Adds project document manifests as trusted Recall input; there is no manifest to detect. |
| `map.languages` | `InitMapSettings` | detected | `wizard` | Question `map.languages`. |
| `map.readers` | `InitMapSettings` | `[]` | `wizard` | Question `project.advanced` (manual review). Names a language that agent-map does not know and who reads it. A `command` in it runs with every map build, and a `server` or `tool` when somebody asks for callers or a rename, so check them like a Composer script ([other languages](non-php-projects.md#a-language-that-is-not-in-the-list)). |
| `map.paths` | `InitMapSettings` | detected | `wizard` | Question `map.paths`. |
| `map.phpstan_config` | `InitMapSettings` | none | `wizard` | Question `project.advanced` (manual review). A PHPStan configuration is executable project input (bootstrap files, extensions); agent-map never picks one, so the wizard offers no default ([non-PHP projects](non-php-projects.md)). |
| `analyzers` | `InitAnalyzerSettings` | found by the project's own files | `wizard` | Question `project.advanced` (manual review). Each entry is a command that `agent-loop analyzers run` starts, so check it like a Composer script ([analyzers](analyzers.md)). |
| `contract.focused_test_paths` | `InitContractSettings` | `[]` | `wizard` | Question `contract.focused_test_paths`. Lets agents add matching test files to an approved Contract without a new approval, so the wizard recommends no globs while the setting is unset, and the stored list once it holds valid globs ([project-aware init](project-aware-init.md)). |
| `contract.validation.prepare` | `InitContractSettings` | `[]` | `wizard` | Question `contract.validation`. Script candidates from `checks.*` are never promoted automatically. |
| `contract.validation.checks` | `InitContractSettings` | `[]` | `wizard` | Same as `contract.validation.prepare`. |
| `contract.validation.pre_review` | `InitContractSettings` | none | `wizard` | Question `contract.validation`. Commands that run before review; `setup recommend` never proposes them (#1518). |
| `contract.validation.remote_acceptance` | `InitContractSettings` | none | `wizard` | Question `contract.validation`. Which trusted CI workflow, events, jobs and steps run each acceptance command (#1724). It decides which evidence replaces local verify, so write it after reading the workflow; the Contract approval card shows it. |
| `contract.validation.external_ci` | `InitContractSettings` | none | `wizard` | Question `contract.validation`. Which checks external CI runs without a task waiting for them, each with its CI file (#1974). Loop does not verify them, and the approval card and the finish result say so. |
| `contract.interview` | `InitContractSettings` | `off` | `wizard` | Question `contract.interview`. `off` or `required`; an unknown value fails closed to `required`. |
| `contract.interview_context` | `InitContractSettings` | `MEMORY.md`, `AGENTS.md`, `docs/adr`, `docs/decisions` | `wizard` | Question `contract.interview_context`. The Markdown sources searched during interviews. |
| `contract.workspace` | `InitContractSettings` | `shared` | `wizard` | Question `contract.workspace`. `shared` or `isolated` (#1724); an unknown value keeps the Run in the owner checkout and is shown on the approval card. |
| `contract.approval` | `InitContractSettings` | `human` | `wizard` | Question `contract.approval`. `human` or `delegated`, read at the Contract base commit and at HEAD; under `delegated` the acting agent may approve a task's first Contract revision under its own name, recorded as `approval_policy: delegated`. The wizard always recommends `human`. |
| `prompting.language` | `InitConfigLoader` | `en` | `wizard` | Question `prompting.language`. |
| `planning.prose_review_profile` | `InitReviewPolicySettings` | project default | `wizard` | Advisory profile for confirmed pure prose; no-review is unavailable when a reviewer is required. |
| `planning.blindspot_policy` | `InitReviewPolicySettings` | project default | `wizard` | Advisory use of an independent blind-spot reviewer when concrete evidence warrants it. |
| `prompting.blindspots.tone` | `InitConfigLoader` | `measured` | `wizard` | Question `prompting.blindspots.tone`. `measured`, `direct` or `unflinching` ([prompting preferences](../prompting-preferences.md)). |
| `interaction.human_explanations` | `InitConfigLoader` | `ask` | `wizard` | Question `interaction.human_explanations`. |
| `interaction.decision_presentation` | `InitConfigLoader` | `cli` | `wizard` | Question `interaction.decision_presentation`. |
| `interaction.control_plane.enabled` | `InitConfigLoader` | `false` | `wizard` | Question `project.advanced` (manual review). Needs `voku/agent-ui` installed and a chosen local port; the wizard cannot check that the endpoint is the project's own. |
| `interaction.control_plane.host` | `InitConfigLoader` | `127.0.0.1` | `wizard` | Question `project.advanced` (manual review). Only loopback hosts are accepted. |
| `interaction.control_plane.port` | `InitConfigLoader` | `8088` | `wizard` | Question `project.advanced` (manual review). Same as `interaction.control_plane.enabled`. |
| `workflow.future_work.mode` | `InitConfigLoader` | `focus` | `wizard` | Question `workflow.future_work.mode`. `focus`, `discover` or `invest` ([future-work policy](../future-work-policy.md)). |
| `workflow.future_work.max_follow_up_slices` | `InitConfigLoader` | `1` | `wizard` | Question `workflow.future_work.max_follow_up_slices`. Bounds candidate preparation in `invest` mode without granting execution authority. |
| `runtime.container.service` | `InitConfigLoader` | none | `wizard` | Question `runtime.container`. Generated hooks fall back to host execution without it. |
| `runtime.container.image` | `InitConfigLoader` | none | `wizard` | Same as `runtime.container.service`. |
| `runtime.container.workdir` | `InitConfigLoader` | none | `wizard` | Same as `runtime.container.service`. |
| `runtime.container.user` | `InitConfigLoader` | none | `wizard` | Same as `runtime.container.service`. |
| `host_policy.publication` | `InitConfigLoader`, `HostPolicyProjector` | `projected` | `wizard` | Question `project.advanced` (manual review). `host_managed`, with a non-empty `host_policy.reason`, stops projecting the push, PR and merge deny rules. Deny rules a host already has stay in place, also after `setup sync-policy`; remove them by hand. |
| `host_policy.reason` | `InitConfigLoader` | none | `wizard` | Question `project.advanced` (manual review). Same as `host_policy.publication`. |
| `git_actions.commit` | `InitConfigLoader`, `GitActionPolicy` | derived | `wizard` | Question `git_actions.commit`. |
| `git_actions.push` | `InitConfigLoader`, `GitActionPolicy` | derived | `wizard` | Question `git_actions.push`. |
| `git_actions.pull_request` | `InitConfigLoader`, `GitActionPolicy` | derived | `wizard` | Question `git_actions.pull_request`. |
| `git_actions.merge` | `InitConfigLoader`, `GitActionPolicy` | derived | `wizard` | Question `git_actions.merge`. |
| `review.attention_every_changes_required` | `InitReviewPolicySettings` | `3` | `wizard` | Question `review.attention_every_changes_required`. |
| `review.reviewers` | `InitReviewPolicySettings` | profile preset | `wizard` | Question `review.reviewers`. |
| `review.required_reviewers` | `InitReviewPolicySettings` | none | `wizard` | Question `review.required_reviewers`. |
| `review.documentation_paths` | `InitReviewPolicySettings` | none | `wizard` | Question `project.advanced` (manual review). A Contract whose whole scope matches these globs defaults to the manual profile and is exempt from `review.required_reviewers`, so a wrong entry removes review. Agent instruction files (`AGENTS.md`, `CLAUDE.md`, `GEMINI.md`, `SKILL.md`, `copilot-instructions.md`) never match. Other prompt templates match like any file, so keep their folders out of these globs. |
| `validation.reuse.git_independent_commands` | `InitValidationReuseSettings` | `[]` | `wizard` | Question `project.advanced` (manual review). Declares results reusable across commits; a wrong entry lets stale evidence pass. `setup recommend` never proposes it, and the question shows the list committed at HEAD next to the working tree. |
| `external_issues.persistence` | `InitConfigLoader`, `ProjectIssuePersistencePolicy` | `none` | `wizard` | Question `project.advanced` (manual review). `tracked` lets `agent-loop board` write issue text into card files, which are usually committed; see [external issues](../external-issues.md#what-may-be-kept). |
| `external_issues.tracked_sources` | `InitConfigLoader`, `ProjectIssuePersistencePolicy` | `[]` | `wizard` | Question `project.advanced` (manual review). Every reader of the destinations can then read these trackers' issues. |
| `external_issues.tracked_destinations` | `InitConfigLoader`, `ProjectIssuePersistencePolicy` | `[]` | `wizard` | Question `project.advanced` (manual review). Only the visibility of github.com repositories is checked; another host is the project's own statement. |

Four wizard questions propose no `init.json` setting:

- `checks.composer_scripts`, `checks.package_scripts` and `checks.project_checks` list checks as validation candidates;
- `personal.language` changes your own default in your user state directory.

## Fixed behaviour

These limits stay as they are; they protect a workflow invariant rather than express a project preference:

- `interaction.control_plane.host` accepts only loopback hosts.
- `host_policy.publication: host_managed` needs a non-empty reason.
- `git_actions` grants one permission only: `git_actions.commit: permitted` lets agents commit finished work without asking each time (#1868). A permitted push, pull request or merge is not permission, and for every action pipeline `commit_authority`, approval, CI and merge gates, and host rules still win.
- An unreadable `contract.interview` makes the interview round required, and an unreadable `contract.validation.pre_review` refuses the plan; neither falls back to "none".
- An unknown key under `review` is refused, so a misspelled review policy is never silently ignored.
- An unreadable `contract.workspace` keeps the Run in the owner checkout (`workspace_error` on the approval card); it never creates a worktree nobody approved.
- An absent, uncommitted, unreadable or unknown `contract.approval` is `human`; only the exact string `delegated`, committed at the Contract base commit and at HEAD, lets the agent approve.
- An invalid `contract.validation.remote_acceptance` refuses the plan (`REMOTE_ACCEPTANCE_CONFIG`). A valid one whose `covers` keys differ from the Contract's acceptance list is not used for that Contract: verify runs the complete list locally, as without a declaration, and the approval card says so (`remote_acceptance_error`).
- An invalid `contract.validation.external_ci`, or an entry whose CI file is not tracked at the Contract base, is a warning in `enter`, `workflow plan` and on the approval card. That check does not count as left to external CI.

The audit found no hard-coded default with a concrete, reported project need for a new setting. A candidate needs that evidence before it is added.

## Follow-up slices

The [two-consumer protocol check](../dogfood/2026-12-13-setup-wizard-consumers.md) used scripted choices. Unassisted host discovery remains open.

These are proposals, each to be approved on its own:

1. **Agent-driven wizard check.** Run the existing `--next --answers` protocol through a coding host from a natural-language "configure Agent Loop" request, one question at a time, and record what the host actually did.
2. **Model preference for delegated stages.** Research only. First re-check the `REJECT` in [the upstream capability matrix](../architecture/upstream-capability-matrix.md), then probe real hosts.
