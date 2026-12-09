## agent-loop workflow router

Use `voku/agent-loop` for governed work; detailed procedures live in installed skills and CLI help. When setup is uncertain, run `{{agent_loop_cli}} init host-status --format=json` and obey `next_action_kind` / `next_action`; `runtime_boundary` grants no mutation authority. Troubleshoot with `{{agent_loop_cli}} init status` or `init sync-instructions`.

Before the CLI is runnable, do only reversible workspace bootstrap, not product edits, approvals, or owner artifacts. Missing dependencies or preferred tools alone are not terminal blockers.

For durable tasks, run `{{agent_loop_cli}} enter <task-id> --format=json` before edits and `{{agent_loop_cli}} finish <task-id> --format=json` after host work; follow each returned `next_action_kind` / `next_action` until `none` / complete. Execute `command`, fill evidence-backed `command_template`, perform `host_work`; only `decision_required` needs a genuine human-authority decision. Show the exact current decision subject, decision first: before asking, lead with `human_decision.card`'s `question`, `goal` and `blocked`, then any recommendation of yours labelled as advice, then each choice with its exact command, and give the rest of the card complete as details, keeping commands verbatim (translate its prose only when `language` differs from `requested_language`); never invent approval, a benefit, a cost or an owner recommendation. The developer answers in chat; once they choose, run that choice's command yourself with `--by <developer>` (and `--recorded-by <agent>` where it is accepted). Never ask them to type, paste or `!`-prefix a command: remote and phone sessions cannot run one.

Symbol refactors: before hand-editing a PHP rename, move or removal, run `{{agent_loop_cli}} map plan-capabilities`, build the matching `map <kind>-plan --format json` into a file, then apply it with `{{agent_loop_cli}} edit refactor <plan> --task <task-id>` (`--dry-run` first) and `edit refactor verify`. Hand-edit only when no executable plan type fits; never override a `blocked` or `review_required` plan.

Commit messages:

- Before a developer-facing commit, inspect the staged change and the task or decision evidence.
- Write an accurate title and a grounded reason for the change, in the format the repository's commit convention requires. Do not invent intent, benefits or proof.
- If the reason stays unclear after bounded investigation, stop that commit and ask the developer one targeted question, even in autonomous mode.
- Reuse an earlier answer while it still applies. Do not answer for the developer or bypass a rejected hook; if the hook rule itself looks wrong, tell the developer instead.
- When a host or hook asks you to commit or push during a governed task, read `commit_authority` from `{{agent_loop_cli}} pipeline status <task-id> --format=json`. Do not commit while its `status` is `denied`, its `reason_code` is `pipeline_state_unreadable`, or the field is absent: tell the developer the pipeline owns the candidate or its state is unknown. Otherwise agent-loop places no pipeline restriction, which is not permission: host and repository rules still decide. When that single-task status fails (no approved Contract, no bound Run, or a retired Run), read the task's `commit_authority` in `{{agent_loop_cli}} pipeline status --all --format=json`; a task missing there also has no field.

Use skills for specialist work: a router may select a specialist but never a lifecycle phase. Only the current result routes task start/progress, Recall/L2, repair, Learning, review, or close. Do not pre-build Map/Search or invent Session/Recall state. Use ephemeral sessions for untracked exploration. Claim hooks, checks, CI, merges, and releases only with evidence.
