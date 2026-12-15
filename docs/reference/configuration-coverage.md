# Project configuration coverage

This page lists every setting a reader accepts in `.agent-loop/init.json`, and whether the [setup wizard](setup-wizard.md) asks about it (#1632). `ProjectConfigurationCoverageTest` keeps it complete. A setting added to the defaults of `InitConfigLoader::load()`, to `InitWorkflowPaths::KEYS`, `InitConfigLoader::RUNTIME_CONTAINER_KEYS`, `GitActionPolicy::ACTIONS`, `InitReviewPolicySettings::REVIEW_KEYS` or `InitContractSettings::VALIDATION_KEYS`, or a new wizard question, fails that test until it is classified here and in the test.

The classes:

- `wizard`: a wizard question proposes it. The wizard writes nothing; `setup apply` applies a reviewed fragment after confirmation.
The optional `project.advanced` question covers settings previously requiring direct edits. Its fragments still need manual review and merging into `init.json`.

## Settings

| Setting | Read by | Default | Class | Reason |
| --- | --- | --- | --- | --- |
| `paths.skills_root` | `InitWorkflowPaths` | host default | `wizard` | Moves where assets are projected. Existing projections are not moved, so it needs a deliberate migration. |
| `paths.subagents_root` | `InitWorkflowPaths` | host default | `wizard` | Same as `paths.skills_root`. |
| `paths.codex_hooks_root` | `InitWorkflowPaths` | host default | `wizard` | Same as `paths.skills_root`. |
| `paths.claude_hooks_root` | `InitWorkflowPaths` | host default | `wizard` | Same as `paths.skills_root`. |
| `paths.tools_root` | `InitWorkflowPaths` | `setup sync-tools` default | `wizard` | Same as `paths.skills_root`. |
| `paths.state_root` | `InitWorkflowPaths` | `.agent-loop` | `wizard` | Moves workflow state. Existing Contracts, Runs and Sessions are not moved with it. |
| `paths.board_root` | `InitWorkflowPaths` | under `state_root` | `wizard` | Same as `paths.state_root`, for the board. |
| `paths.sessions_root` | `InitWorkflowPaths` | under `state_root` | `wizard` | Same as `paths.state_root`, for Sessions. |
| `paths.learning_root` | `InitWorkflowPaths` | under `state_root` | `wizard` | Same as `paths.state_root`, for Learning. |
| `paths.recall_root` | `InitWorkflowPaths` | under `state_root` | `wizard` | Same as `paths.state_root`, for Recall. |
| `paths.map_root` | `InitWorkflowPaths` | under `state_root` | `wizard` | Same as `paths.state_root`, for the map. |
| `agents.<agent>.status` | `InitConfigLoader`, `InitAgent` | none | `wizard` | Marks a host name as a legacy alias. Only needed by projects that still call a host by an old name. |
| `agents.<agent>.maps_to` | `InitConfigLoader`, `InitAgent` | none | `wizard` | Same as `agents.<agent>.status`: the canonical host the alias stands for. |
| `package_skills` | `InitConfigLoader` | `true` | `wizard` | Turning it off removes the shipped workflow skills the governed lifecycle relies on. |
| `package_subagents` | `InitConfigLoader` | `true` | `wizard` | Same as `package_skills`, for subagent definitions. |
| `extra_skills_roots` | `InitConfigLoader` | `[]` | `wizard` | Project-local directories; there is nothing to detect, and a duplicate skill source fails `install-assets`. |
| `agent_skills` | `InitConfigLoader` | `[]` | `wizard` | Question `agent_skills.optional`. |
| `recall.document_manifests` | `InitConfigLoader` | `[]` | `wizard` | Points Recall at project document manifests the project writes itself; there is no manifest to detect. |
| `map.languages` | `InitMapSettings` | detected | `wizard` | Question `map.languages`. |
| `map.paths` | `InitMapSettings` | detected | `wizard` | Question `map.paths`. |
| `map.phpstan_config` | `InitMapSettings` | none | `wizard` | A PHPStan configuration is executable project input (bootstrap files, extensions); agent-map never picks one, so a maintainer names it ([non-PHP projects](non-php-projects.md)). |
| `contract.focused_test_paths` | `InitContractSettings` | `[]` | `wizard` | Lets agents add matching test files to an approved Contract without a new approval, so only maintainers choose the globs ([project-aware init](project-aware-init.md)). |
| `contract.validation.prepare` | `InitContractSettings` | `[]` | `wizard` | Review preparation commands in the optional validation question. Script candidates are never promoted automatically. |
| `contract.validation.checks` | `InitContractSettings` | `[]` | `wizard` | Same as `contract.validation.prepare`. |
| `contract.validation.pre_review` | `InitContractSettings` | none | `wizard` | Commands that run before review; `init recommend` never proposes them either (#1518). |
| `contract.validation.remote_acceptance` | `InitContractSettings` | none | `wizard` | Which trusted CI workflow, events, jobs and steps run each acceptance command (#1724). It decides which evidence replaces local verify, so a maintainer writes it after reading the workflow; the Contract approval card shows it. |
| `contract.interview` | `InitContractSettings` | `off` | `wizard` | `off` or `required`, with a safe default; an unknown value fails closed to `required`. |
| `contract.interview_context` | `InitContractSettings` | `MEMORY.md`, `AGENTS.md`, `docs/adr`, `docs/decisions` | `wizard` | The project chooses which Markdown sources to search during interviews. |
| `contract.workspace` | `InitContractSettings` | `shared` | `wizard` | `shared` or `isolated` (#1724), with a safe default; an unknown value keeps the Run in the owner checkout and is shown on the approval card. |
| `contract.approval` | `InitContractSettings` | `human` | `wizard` | `human` or `delegated`, read at the Contract base commit and at HEAD; under `delegated` the acting agent may approve a task's first Contract revision under its own name, recorded as `approval_policy: delegated`. |
| `prompting.language` | `InitConfigLoader` | `en` | `wizard` | Question `prompting.language`. |
| `prompting.blindspots.tone` | `InitConfigLoader` | `measured` | `wizard` | `measured`, `direct` or `unflinching`, with a safe default ([prompting preferences](../prompting-preferences.md)). |
| `interaction.human_explanations` | `InitConfigLoader` | `ask` | `wizard` | Question `interaction.human_explanations`. |
| `interaction.decision_presentation` | `InitConfigLoader` | `cli` | `wizard` | Question `interaction.decision_presentation`. |
| `interaction.control_plane.enabled` | `InitConfigLoader` | `false` | `wizard` | Needs `voku/agent-ui` installed and a chosen local port; the wizard cannot check that the endpoint is the project's own. |
| `interaction.control_plane.host` | `InitConfigLoader` | `127.0.0.1` | `wizard` | Only loopback hosts are accepted, so there is nothing to choose in practice. |
| `interaction.control_plane.port` | `InitConfigLoader` | `8088` | `wizard` | Same as `interaction.control_plane.enabled`. |
| `workflow.future_work.mode` | `InitConfigLoader` | `focus` | `wizard` | `focus`, `discover` or `invest`, with a safe default ([future-work policy](../future-work-policy.md)). |
| `workflow.future_work.max_follow_up_slices` | `InitConfigLoader` | `1` | `wizard` | Bounds candidate preparation in `invest` mode without granting execution authority. |
| `runtime.container.service` | `InitConfigLoader` | none | `wizard` | Optional runtime question. Generated hooks can fall back to host execution. |
| `runtime.container.image` | `InitConfigLoader` | none | `wizard` | Same as `runtime.container.service`. |
| `runtime.container.workdir` | `InitConfigLoader` | none | `wizard` | Same as `runtime.container.service`. |
| `runtime.container.user` | `InitConfigLoader` | none | `wizard` | Same as `runtime.container.service`. |
| `host_policy.publication` | `InitConfigLoader`, `HostPolicyProjector` | `projected` | `wizard` | `host_managed` waives the projected push, PR and merge deny rules. A waiver needs a written human reason, not a menu choice. |
| `host_policy.reason` | `InitConfigLoader` | none | `wizard` | Same as `host_policy.publication`. |
| `git_actions.commit` | `InitConfigLoader`, `GitActionPolicy` | derived | `wizard` | Question `git_actions.commit`. |
| `git_actions.push` | `InitConfigLoader`, `GitActionPolicy` | derived | `wizard` | Question `git_actions.push`. |
| `git_actions.pull_request` | `InitConfigLoader`, `GitActionPolicy` | derived | `wizard` | Question `git_actions.pull_request`. |
| `git_actions.merge` | `InitConfigLoader`, `GitActionPolicy` | derived | `wizard` | Question `git_actions.merge`. |
| `review.attention_every_changes_required` | `InitReviewPolicySettings` | `3` | `wizard` | Question `review.attention_every_changes_required`. |
| `review.reviewers` | `InitReviewPolicySettings` | profile preset | `wizard` | Question `review.reviewers`. |
| `review.required_reviewers` | `InitReviewPolicySettings` | none | `wizard` | Question `review.required_reviewers`. |
| `validation.reuse.git_independent_commands` | `InitValidationReuseSettings` | `[]` | `wizard` | Declares results reusable across commits; a wrong entry lets stale evidence pass. `init recommend` never proposes it. |

Three wizard questions propose no `init.json` setting:

- `checks.composer_scripts` and `checks.package_scripts` list scripts as validation candidates;
- `personal.language` changes your own default in your user state directory.

## Fixed behaviour

These limits stay as they are; they protect a workflow invariant rather than express a project preference:

- `interaction.control_plane.host` accepts only loopback hosts.
- `host_policy.publication: host_managed` needs a non-empty reason.
- `git_actions` grants no authority: pipeline `commit_authority`, approval, CI and merge gates, and host rules still win.
- An unreadable `contract.interview` makes the interview round required, and an unreadable `contract.validation.pre_review` refuses the plan; neither falls back to "none".
- An unknown key under `review` is refused, so a misspelled review policy is never silently ignored.
- An unreadable `contract.workspace` keeps the Run in the owner checkout (`workspace_error` on the approval card); it never creates a worktree nobody approved.
- An absent, uncommitted, unreadable or unknown `contract.approval` is `human`; only the exact string `delegated`, committed at the Contract base commit and at HEAD, lets the agent approve.
- An invalid `contract.validation.remote_acceptance`, including `covers` keys that differ from the Contract's acceptance list, refuses the plan (`REMOTE_ACCEPTANCE_CONFIG`). Without it, verify runs the acceptance list locally, as before.

The audit found no hard-coded default with a concrete, reported project need for a new setting. A candidate needs that evidence before it is added.

## Follow-up slices

The [two-consumer protocol check](../dogfood/2026-12-13-setup-wizard-consumers.md) used scripted choices. Unassisted host discovery remains open.

These are proposals, each to be approved on its own:

1. **Agent-driven wizard check.** Run the existing `--next --answers` protocol through a coding host from a natural-language "configure Agent Loop" request, one question at a time, and record what the host actually did.
2. **Model preference for delegated stages.** Research only. First re-check the `REJECT` in [the upstream capability matrix](../architecture/upstream-capability-matrix.md), then probe real hosts.
