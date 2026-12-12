# Project configuration coverage

This page lists every setting a reader accepts in `.agent-loop/init.json`, and whether the [setup wizard](setup-wizard.md) asks about it (#1632). `ProjectConfigurationCoverageTest` keeps it complete. A setting added to the defaults of `InitConfigLoader::load()`, to `InitWorkflowPaths::KEYS`, `InitConfigLoader::RUNTIME_CONTAINER_KEYS`, `GitActionPolicy::ACTIONS`, `InitReviewPolicySettings::REVIEW_KEYS` or `InitContractSettings::VALIDATION_KEYS`, or a new wizard question, fails that test until it is classified here and in the test.

The classes:

- `wizard`: a wizard question proposes it. The wizard writes nothing; `setup apply` applies a reviewed fragment after confirmation.
- `missing_useful`: not asked yet, but one enumerated choice with a safe default, like the questions the wizard already has. A candidate for a later question (see [follow-up slices](#follow-up-slices)), not a promise.
- `direct_edit`: deliberately left to a reviewed edit of `init.json`, for the reason given.

## Settings

| Setting | Read by | Default | Class | Reason |
| --- | --- | --- | --- | --- |
| `paths.skills_root` | `InitWorkflowPaths` | host default | `direct_edit` | Moves where assets are projected. Existing projections are not moved, so it needs a deliberate migration. |
| `paths.subagents_root` | `InitWorkflowPaths` | host default | `direct_edit` | Same as `paths.skills_root`. |
| `paths.codex_hooks_root` | `InitWorkflowPaths` | host default | `direct_edit` | Same as `paths.skills_root`. |
| `paths.claude_hooks_root` | `InitWorkflowPaths` | host default | `direct_edit` | Same as `paths.skills_root`. |
| `paths.tools_root` | `InitWorkflowPaths` | `setup sync-tools` default | `direct_edit` | Same as `paths.skills_root`. |
| `paths.state_root` | `InitWorkflowPaths` | `.agent-loop` | `direct_edit` | Moves workflow state. Existing Contracts, Runs and Sessions are not moved with it. |
| `paths.board_root` | `InitWorkflowPaths` | under `state_root` | `direct_edit` | Same as `paths.state_root`, for the board. |
| `paths.sessions_root` | `InitWorkflowPaths` | under `state_root` | `direct_edit` | Same as `paths.state_root`, for Sessions. |
| `paths.learning_root` | `InitWorkflowPaths` | under `state_root` | `direct_edit` | Same as `paths.state_root`, for Learning. |
| `paths.recall_root` | `InitWorkflowPaths` | under `state_root` | `direct_edit` | Same as `paths.state_root`, for Recall. |
| `paths.map_root` | `InitWorkflowPaths` | under `state_root` | `direct_edit` | Same as `paths.state_root`, for the map. |
| `agents.<agent>.status` | `InitConfigLoader`, `InitAgent` | none | `direct_edit` | Marks a host name as a legacy alias. Only needed by projects that still call a host by an old name. |
| `agents.<agent>.maps_to` | `InitConfigLoader`, `InitAgent` | none | `direct_edit` | Same as `agents.<agent>.status`: the canonical host the alias stands for. |
| `package_skills` | `InitConfigLoader` | `true` | `direct_edit` | Turning it off removes the shipped workflow skills the governed lifecycle relies on. |
| `package_subagents` | `InitConfigLoader` | `true` | `direct_edit` | Same as `package_skills`, for subagent definitions. |
| `extra_skills_roots` | `InitConfigLoader` | `[]` | `direct_edit` | Project-local directories; there is nothing to detect, and a duplicate skill source fails `install-assets`. |
| `agent_skills` | `InitConfigLoader` | `[]` | `wizard` | Question `agent_skills.optional`. |
| `recall.document_manifests` | `InitConfigLoader` | `[]` | `direct_edit` | Points Recall at project document manifests the project writes itself; there is no manifest to detect. |
| `map.languages` | `InitMapSettings` | detected | `wizard` | Question `map.languages`. |
| `map.paths` | `InitMapSettings` | detected | `wizard` | Question `map.paths`. |
| `map.phpstan_config` | `InitMapSettings` | none | `direct_edit` | A PHPStan configuration is executable project input (bootstrap files, extensions); agent-map never picks one, so a maintainer names it ([non-PHP projects](non-php-projects.md)). |
| `contract.focused_test_paths` | `InitContractSettings` | `[]` | `direct_edit` | Lets agents add matching test files to an approved Contract without a new approval, so only maintainers choose the globs ([project-aware init](project-aware-init.md)). |
| `contract.validation.prepare` | `InitContractSettings` | `[]` | `direct_edit` | Commands an agent runs. The wizard lists scripts only as candidates (`checks.*`), because a script must be inspected before it becomes validation. |
| `contract.validation.checks` | `InitContractSettings` | `[]` | `direct_edit` | Same as `contract.validation.prepare`. |
| `contract.validation.pre_review` | `InitContractSettings` | none | `direct_edit` | Commands that run before review; `init recommend` never proposes them either (#1518). |
| `contract.validation.remote_acceptance` | `InitContractSettings` | none | `direct_edit` | Which trusted CI workflow, events, jobs and steps run each acceptance command (#1724). It decides which evidence replaces local verify, so a maintainer writes it after reading the workflow; the Contract approval card shows it. |
| `contract.interview` | `InitContractSettings` | `off` | `missing_useful` | `off` or `required`, with a safe default; an unknown value fails closed to `required`. |
| `contract.interview_context` | `InitContractSettings` | `MEMORY.md`, `AGENTS.md`, `docs/adr`, `docs/decisions` | `direct_edit` | A path list only a project knows; the default covers the common places. |
| `contract.workspace` | `InitContractSettings` | `shared` | `missing_useful` | `shared` or `isolated` (#1724), with a safe default; an unknown value keeps the Run in the owner checkout and is shown on the approval card. The wizard question follows once isolated Runs are proven in use. |
| `prompting.language` | `InitConfigLoader` | `en` | `wizard` | Question `prompting.language`. |
| `prompting.blindspots.tone` | `InitConfigLoader` | `measured` | `missing_useful` | `measured`, `direct` or `unflinching`, with a safe default ([prompting preferences](../prompting-preferences.md)). |
| `interaction.human_explanations` | `InitConfigLoader` | `ask` | `wizard` | Question `interaction.human_explanations`. |
| `interaction.decision_presentation` | `InitConfigLoader` | `cli` | `wizard` | Question `interaction.decision_presentation`. |
| `interaction.control_plane.enabled` | `InitConfigLoader` | `false` | `direct_edit` | Needs `voku/agent-ui` installed and a chosen local port; the wizard cannot check that the endpoint is the project's own. |
| `interaction.control_plane.host` | `InitConfigLoader` | `127.0.0.1` | `direct_edit` | Only loopback hosts are accepted, so there is nothing to choose in practice. |
| `interaction.control_plane.port` | `InitConfigLoader` | `8088` | `direct_edit` | Same as `interaction.control_plane.enabled`. |
| `workflow.future_work.mode` | `InitConfigLoader` | `focus` | `missing_useful` | `focus`, `discover` or `invest`, with a safe default ([future-work policy](../future-work-policy.md)). |
| `workflow.future_work.max_follow_up_slices` | `InitConfigLoader` | `1` | `direct_edit` | Matters only outside `focus`; ask it only together with `workflow.future_work.mode`, if at all. |
| `runtime.container.service` | `InitConfigLoader` | none | `direct_edit` | Describes the project's own container setup; a wrong value makes every containerized command fail. |
| `runtime.container.image` | `InitConfigLoader` | none | `direct_edit` | Same as `runtime.container.service`. |
| `runtime.container.workdir` | `InitConfigLoader` | none | `direct_edit` | Same as `runtime.container.service`. |
| `runtime.container.user` | `InitConfigLoader` | none | `direct_edit` | Same as `runtime.container.service`. |
| `host_policy.publication` | `InitConfigLoader`, `HostPolicyProjector` | `projected` | `direct_edit` | `host_managed` waives the projected push, PR and merge deny rules. A waiver needs a written human reason, not a menu choice. |
| `host_policy.reason` | `InitConfigLoader` | none | `direct_edit` | Same as `host_policy.publication`. |
| `git_actions.commit` | `InitConfigLoader`, `GitActionPolicy` | derived | `wizard` | Question `git_actions.commit`. |
| `git_actions.push` | `InitConfigLoader`, `GitActionPolicy` | derived | `wizard` | Question `git_actions.push`. |
| `git_actions.pull_request` | `InitConfigLoader`, `GitActionPolicy` | derived | `wizard` | Question `git_actions.pull_request`. |
| `git_actions.merge` | `InitConfigLoader`, `GitActionPolicy` | derived | `wizard` | Question `git_actions.merge`. |
| `review.attention_every_changes_required` | `InitReviewPolicySettings` | `3` | `wizard` | Question `review.attention_every_changes_required`. |
| `review.reviewers` | `InitReviewPolicySettings` | profile preset | `wizard` | Question `review.reviewers`. |
| `review.required_reviewers` | `InitReviewPolicySettings` | none | `wizard` | Question `review.required_reviewers`. |
| `validation.reuse.git_independent_commands` | `InitValidationReuseSettings` | `[]` | `direct_edit` | Declares results reusable across commits; a wrong entry lets stale evidence pass. `init recommend` never proposes it. |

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
- An invalid `contract.validation.remote_acceptance`, including `covers` keys that differ from the Contract's acceptance list, refuses the plan (`REMOTE_ACCEPTANCE_CONFIG`). Without it, verify runs the acceptance list locally, as before.

The audit found no hard-coded default with a concrete, reported project need for a new setting. A candidate needs that evidence before it is added.

## Follow-up slices

These are proposals, each to be approved on its own:

1. **Keep an explicit value that equals the default.** A `git_actions` answer equal to the effective value proposes nothing ([setup wizard](setup-wizard.md)), so a project cannot pin today's default. An explicit setting and an inherited default differ once the default changes (raised in the #1656 review).
2. **Ask `contract.interview`.** One `single_choice` question (`off`, `required`), default `off`, in a new wizard schema version.
3. **Ask `contract.workspace`.** One `single_choice` question (`shared`, `isolated`), default `shared`, once isolated Runs are proven in real use.
4. **Ask `workflow.future_work.mode` and `prompting.blindspots.tone`.** Two `single_choice` questions with their current defaults. Lower priority: nothing reports that people miss them.
5. **Agent-driven wizard check.** Run the existing `--next --answers` protocol through a coding host from a natural-language "configure Agent Loop" request, one question at a time, and record what the host actually did.
6. **Model preference for delegated stages.** Research only. First re-check the `REJECT` in [the upstream capability matrix](../architecture/upstream-capability-matrix.md), then probe real hosts.
