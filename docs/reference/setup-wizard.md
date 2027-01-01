# Setup wizard (rerunnable, deterministic)

`agent-loop setup` holds the repository setup commands. The former alias `agent-loop init` was removed; it fails and names the `setup` command to run.

```bash
vendor/bin/agent-loop setup wizard --interactive                                  # a person in a terminal
vendor/bin/agent-loop setup wizard --next --answers=partial.json --format=json   # a coding host, one step at a time
vendor/bin/agent-loop setup wizard --answers=setup-answers.json --format=json    # all answers at once
vendor/bin/agent-loop setup wizard --format=json                                  # just the questions
```

The wizard turns the existing [project-aware setup evidence](project-aware-init.md) into a versioned question contract. All four forms use the same questions, the same validation and the same result. It never writes a file (`setup apply --answers` does, after a preview; see [Applying the answers](#applying-the-answers)), never runs a project script and never calls a model, so it is safe to run again at any time. The same evidence, answers, project config and user preferences give byte-identical output.

## Question contract (`agent-loop.setup-wizard`, version 15)

Every run asks the core questions in this order. The two map questions, the three check questions and `agent_skills.optional` are asked only when their evidence exists; otherwise they appear under `skipped` with a reason and keep their position number.

| Order | ID | Applies to | Kind | Asked when |
| --- | --- | --- | --- | --- |
| 1 | `map.languages` | project | `multi_choice` (`php`, `typescript`, `blood`) | unless Git lists only languages agent-map does not read and nothing about the map is configured |
| 2 | `map.paths` | project | `path_list` | as `map.languages` |
| 3 | `checks.composer_scripts` | project | `multi_choice` | `composer.json` declares validation-like scripts |
| 4 | `checks.package_scripts` | project | `multi_choice` | `package.json` declares validation-like scripts |
| 5 | `checks.project_checks` | project | `multi_choice` | the project has another tool, another language or a manifest one directory down |
| 6 | `prompting.language` | project | `bcp47` | always |
| 7 | `personal.language` | personal (your default for every host session) | `bcp47` or `inherit` | always |
| 8 | `agent_skills.optional` | project | `multi_choice` | the installed `voku/agent-skills` package has skills beyond the default exports |
| 9 | `review.attention_every_changes_required` | project | `integer_range` (1 to 10) | always |
| 10 | `review.reviewers` | project | `reviewer_sequence` (ordered reviewer ids, or `preset`) | always |
| 11 | `review.required_reviewers` | project | `reviewer_set` (reviewer ids, `[]` for none) | always; optional unless the review section is invalid |
| 12 | `interaction.human_explanations` | project | `single_choice` (`ask`, `always`, `never`) | always; optional |
| 13 | `interaction.decision_presentation` | project | `single_choice` (`cli`, `html`) | always; optional |
| 14 | `git_actions.commit` | project | `single_choice` (`denied`, `ask`, `permitted`) | always; optional |
| 15 | `git_actions.push` | project | `single_choice` (`denied`, `ask`, `permitted`) | always; optional |
| 16 | `git_actions.pull_request` | project | `single_choice` (`denied`, `ask`, `permitted`) | always; optional |
| 17 | `git_actions.merge` | project | `single_choice` (`denied`, `ask`, `permitted`) | always; optional |
| 18 | `planning.prose_review_profile` | project | `single_choice` (`project_default`, `manual`, `surgical`, `standard`) | optional. The review profile the planner proposes for confirmed pure prose. `manual` is offered only when no reviewer is required. |
| 19 | `planning.blindspot_policy` | project | `single_choice` (`project_default`, `when_evidence`) | optional. `when_evidence`: propose the correctness review alone, and add the blind-spot reviewer when concrete evidence calls for it. |
| 20 | `prompting.blindspots.tone` | project | `single_choice` (`measured`, `direct`, `unflinching`) | optional, defaults to `measured`. Merge the reviewed tone into `prompting.blindspots` and preserve sibling settings. |
| 21 | `workflow.future_work.mode` | project | `single_choice` (`focus`, `discover`, `invest`) | optional. Stop, report opportunities or prepare candidates after completion. No execution grant. |
| 22 | `contract.interview` | project | `single_choice` (`off`, `required`) | optional. A committed requirement makes a human answer or waive interview questions before approval. |
| 23 | `contract.workspace` | project | `single_choice` (`shared`, `isolated`) | optional. Keep the current checkout or prepare a separate Git worktree per Run. |
| 24 | `contract.validation` | project | `validation_json` | optional. Enter one JSON object or skip to preserve all settings. |
| 25 | `workflow.future_work.max_follow_up_slices` | project | `integer_range` | optional. Only `invest` uses this limit (1–10, default 1). |
| 26 | `contract.interview_context` | project | `contract_paths` | optional. Markdown files or directories for interview evidence. |
| 27 | `contract.focused_test_paths` | project | `contract_paths` | optional. Test globs eligible for scope extensions. |
| 28 | `runtime.container` | project | `container_json` | optional. Select a Compose service or running image, absolute container workdir and user. |
| 29 | `project.advanced` | project | `advanced_json` | optional. Review paths, host aliases, package assets, extra skill roots, Recall manifests, PHPStan input, control plane, publication policy and validation reuse. |
| 30 | `contract.approval` | project | `single_choice` (`human`, `delegated`) | optional. Who approves a task's first Contract revision. The default and the recommendation are always `human`, whatever the working tree says; the question also shows the value committed at HEAD. |

Each question says in `consequence` what its setting does, for a host that shows all of them at once. It has `default` and `default_source` (the evidence the default comes from), plus `current` and `current_source` (what is in effect now and where it comes from). `allowed_actions` lists the answer actions the question accepts, in the order `keep`, `recommended`, `change`, `skip`: `keep` only with a current value, `recommended` unless the question is required and its default is empty, `change` always, and `skip` only for an optional question. Any other action is refused with the same message as before. The list says which actions exist, not whether a value or the resulting section is valid: a `change` value is still checked, and answers can still fail together (see [Review policy](#review-policy)). The `--next` step's `actions` are the same list with each action's value and effect.

An answer given as a value (or as `change`) is the developer's own choice and is proposed even when it equals the value in force, as long as only a default supplies that value (`current_source` is a default such as `agent-loop default`, `not_configured` or `host_policy.publication=projected`, not `.agent-loop/init.json`). This covers `map.languages`, `prompting.language`, the interaction questions and `git_actions.*`; `personal.language: inherit` is the absence of a personal default and proposes nothing, and the review questions keep their own rules below. Storing it keeps the choice when a later release changes the default. `keep` and `recommended` on such a default propose nothing and keep following it; their effect says so. A value already stored in `init.json` proposes nothing when given again. A pinned `prompting.language` comes as a `manual_review` fragment, because `setup apply` sees no difference from the default it would write. The interactive mode's `answers_document` records `keep` and `recommended` as actions, so it reproduces the run.
 Check questions offer only what the project's own files declare, and default to none. `checks.project_checks` offers whole commands: the scripts of a `composer.json` or `package.json` one directory down, the tests of PHP, Python, Go, Rust, Java, Kotlin and Blood, and the [analyzers](analyzers.md) no script calls; `option_details` names the language and the file each comes from. `agent_skills.optional` offers the skills of the installed `voku/agent-skills` package minus the ones `install-assets` always projects (`FirstPartyPackageCatalog::AGENT_SKILLS_EXPORTS`); a new skill in a newer package release appears without a Loop change. It defaults to none, because every projected skill lands in each host session's skill list. A declared script name is not proof that the script is safe to run. `evidence_sha256` is the `setup plan` evidence digest.

The future-work and interview questions recommend keeping valid working-tree values. Unset projects follow `focus` and `off`. An invalid interview value recommends `required` to preserve the fail-closed policy. Explicit choices produce manual review fragments. Merge only the named keys and preserve siblings. Editing the working tree does not change an existing Contract base.

### Run workspace and validation

The workspace question shows the working tree and the effective setting at HEAD when available. `shared` avoids a second checkout. `isolated` separates Run edits and needs dependencies prepared at the Contract base. Review the committed preparation commands before approval.

In the terminal, enter a single line such as `{"prepare":["npm ci"],"pre_review":["npm run test:focused"],"checks":["npm test"]}` only after inspecting those scripts. An answers document can use `"contract.validation": {"action":"change","value":{"checks":["npm test"]}}`. Each supplied key replaces that whole list or object. Omitted keys remain untouched. `{}` makes no change.

Focused pre-review commands catch mistakes early. Full acceptance still requires local verification or trusted CI on the exact candidate. For `remote_acceptance`, inspect the workflow before supplying its provider, workflow path, events and command-to-job-and-step coverage. The wizard checks the shape only. It applies to Contracts whose acceptance commands are exactly the covered ones; any other Contract verifies locally. To leave a check to CI without a task waiting for it, enter `{"external_ci":{"composer ci":".github/workflows/ci.yml"}}` ([External CI](project-aware-init.md#external-ci)). The question carries `external_ci`: the GitHub or GitLab CI `files` HEAD tracks and an `advice` sentence that names them, or says that none was found and recommends no handoff. It names no command. This field is additive, so the schema version is unchanged. The wizard cannot run commands, authorize CI or change a frozen plan.

Questions 25–27 keep valid working-tree values by default. Enter a JSON array in either interface for each path list. For example, `["AGENTS.md","docs/adr"]` replaces the interview sources and `["tests/*Test.php"]` proposes a focused test pattern. An explicit `[]` clears the corresponding list. Skip to leave the setting untouched. Review test globs carefully because matching files may join approved scope without another approval. The wizard only proposes fragments for manual review.

### Container runtime

For a project with a Compose service named `app`, enter `{"service":"app","workdir":"/app"}` in the terminal. In an answers document use `"runtime.container":{"action":"change","value":{"service":"app","workdir":"/app"}}`. Only supplied keys change. Skip or enter `{}` to leave the settings alone. The wizard shows the settings read from the project file. Review the fragment before editing and syncing hooks. [Generated hooks](agent-assets.md) also consider explicit flags and previously generated settings. They can run on the host if the configured container is unavailable.

For advanced settings, use dotted keys from the [coverage table](configuration-coverage.md). For example, enter `{"package_skills":true,"interaction.control_plane.port":8090}` or pass that object as the `value` of a `change` answer. An explicit default pins the value. Keep, skip and the recommended empty patch leave the file alone. The special key `agents` replaces the alias map, e.g. `{"agents":{"old":{"status":"legacy_alias","maps_to":"codex"}}}`. The question shows stored overrides and defaults separately. Review and merge only the named settings. Paths need a migration plan. Verify all new inputs and local endpoints. Only a human can authorize a publication waiver with a reason or declare checks independent of Git. The committed reuse list at HEAD is shown separately because a Run uses its approved base.

Adding, removing or reordering a question, or changing what one means, requires a new schema version. Version 2 changed `personal.language` from the current host session's language to your default language for every session. Version 3 adds a reviewed `map.paths` fragment for `.agent-loop/init.json` when the selected scope differs from the current setting. Version 4 adds `agent_skills.optional`. Version 5 appends the three review questions. Version 6 appends the two interaction questions. Version 7 appends the four git action questions. Version 8 includes the blind-spot tone and adds future work and Contract interviews. Version 9 adds workspace and validation. Version 10 adds the follow-up limit, interview context and focused test globs. Version 11 adds an optional container runtime question. Version 12 adds the optional advanced project settings. Version 13 appends `contract.approval`. Version 14 adds the two planning questions before the blind-spot tone. Version 15 adds `checks.project_checks`, the checks of every language. Versions 1–14 remain readable. Conditional questions depend only on recorded evidence.

## Human interaction

Choose when agents generate decision explanations (`ask`, `always`, or `never`) and the preferred presentation (`cli` or `html`). Defaults remain `ask` and `cli`. The wizard proposes only the changed leaf in `.agent-loop/init.json`, preserving sibling settings such as `interaction.control_plane`. Review and merge the fragment; the wizard itself writes nothing. See [decision explanations](../workflow/decision-explanations.md) and [prompting preferences](../prompting-preferences.md).

## Git actions

Choose, per action, whether agents may commit, push, open pull requests and merge in this project on their own: `denied` (do not), `ask` (ask the developer each time) or `permitted`. For `commit`, `permitted` is the project's standing permission to commit finished work without asking each time (#1868); for `push`, `pull_request` and `merge` it means only that the project does not object. Each question shows the effective value as `effective`, and as `current` when it is a choice you can keep, with its source in `current_source`:

| Effective value | Source | When |
| --- | --- | --- |
| the configured value | `.agent-loop/init.json` | `git_actions.<action>` is set to a valid value |
| `denied` | `invalid_config` | the value, the `git_actions` section or `init.json` is malformed; never read as `permitted` |
| `denied` | `host_policy.publication=projected` | push, pull_request and merge when not configured and agent-loop projects the publication deny rules (the default) |
| `unset` | `host_policy.publication=host_managed` | push, pull_request and merge when not configured and the project manages publication rules itself |
| `unset` | `agent-loop default` | commit when not configured |

`unset` means no project preference; host and repository rules decide, as before. It is not an answer you can give. An action without a current choice recommends `ask`; in the interactive flow Enter then skips the question instead of proposing it, because taking that recommendation would change the project. A value equal to the effective value proposes nothing when `init.json` already stores it; when only a projected default supplies it, the value is proposed so the choice is stored. `keep` and `recommended` propose nothing.

This is workflow guidance and not a security boundary; only `git_actions.commit: permitted` in `.agent-loop/init.json` is a permission, and only to commit finished work. `workflow context` (and the context of `enter`) always carries the effective values and this precedence in one protected `Git actions:` line that a context budget never omits; a budget too small for it fails closed instead. **Compatibility limitation:** at the smallest budget `workflow context`, `enter` and `quick` accept (`--max-lines=12 --max-bytes=512`) the context can now fail with `Context budget cannot preserve protected projections; increase --max-lines/--max-bytes.` where it used to render with omissions; raise the budget (for example to 768 bytes, which fits the line with every action permitted). `quick` refuses a budget below that floor before it creates or approves a Contract; within the floor, a context failure after approval leaves the approved Contract in place. The default budget is unaffected. A configured `permitted` push, pull request or merge is rendered as `not prohibited by project policy`, which the legend defines as no permission. Unless `init.json` permits commits, the line also states that project policy grants no execution authority; when it does, the line says instead that agents may commit finished work without asking and that project policy grants no other execution authority. For every action, an active pipeline's `commit_authority` denial (`pipeline status <task-id>`), Contract approval, CI and merge gates, and host, sandbox and user rules take precedence. The policy changes neither `host_policy.publication` nor the host rules it projects: a `permitted` push still meets those deny rules where the host enforces them, and the guidance line says so.

## Review policy

The review questions set the `review` section of `.agent-loop/init.json` described in [the execution runner boundary](../execution-runner-boundary.md): the review budget, the reviewer chain of surgical and standard plans, and the reviewers every surgical, standard and hardened plan must run on its final candidate.

- `review.attention_every_changes_required` recommends 3, the built-in default. On a project that sets no budget, accepting the recommendation leaves it unset. Entering 3 explicitly proposes pinning it for manual review.
- `review.reviewers` recommends `preset`, with `recommended_profile: standard`. `preset` means no `review.reviewers` key, so each profile keeps its own reviewers; `preset_review_stages` lists them (standard: `correctness-review`, `blindspot-review`). Any other answer is an ordered list from `options`, the reviewers agent-loop can execute.
- `review.required_reviewers` defaults to none (`[]`). While one is set, manual is refused and a `review.reviewers` list must include it.
- Both reviewer questions carry `option_details`: for each option id, in option order, the catalog `focus`, whether it is `requirable` (an advisory reviewer such as `simulated-user` is not) and its `skill` (`null` when none is named). The interactive form prints the first sentence of each focus. This is additive: option ids, answers and validation are unchanged, so it needs no new schema version.

Answers are checked by the rules plan preparation applies: the budget is an integer from 1 to 10; reviewers are known, executable and listed once; a reviewer list is not empty. The section the answers produce is checked as a whole, so a `review.reviewers` list that leaves out an answered or already configured required reviewer fails. To drop both, remove the requirement first or in the same answers.

Every output has a `review_policy` block with separate views:

| View | What it is |
| --- | --- |
| `working_tree` | What `.agent-loop/init.json` says now, with `source` (`.agent-loop/init.json`, `not_configured` or `invalid_config`) and `error`. The questions' `current` values come from here. |
| `committed` | The effective policy as committed at HEAD (`commit`), the same view as the approval card's `review_budget`. A Contract planned now would freeze this, not the working tree. `state` is `committed`, or `no_commit` when the project has no commit, and then the values are only the defaults. Each review question also shows its committed value as `committed` and `committed_source` while a commit exists. |
| `proposed` | With review answers: the complete `review` section they produce, or `null` when they leave none. Absent without review answers. |

Plans read the section only as committed at the Contract base commit. A change takes effect for Contracts planned on a commit that contains it; existing and recovered Runs keep their frozen execution plan. The wizard never writes the file and never touches a plan.

When the working-tree `review` section (or the whole file) is invalid, it stays invalid: each review question shows `current: null`, `current_source: invalid_config` and a `diagnostic`, `keep` is refused, and `review.required_reviewers` becomes required, because skipping it could silently drop a requirement the file may hold. Until all three are answered, the wizard proposes no review change and reports a `prerequisite_required` next action instead.

## One question at a time

`--interactive` asks each question in contract order. It shows the current value, a review question's committed value, and the recommendation when the question offers one, each with its source, the options, and what the answer touches. Then it reads one line:

| Input | Meaning |
| --- | --- |
| Enter | keep the current value; with nothing to keep, skip an optional question whose recommendation would propose a change, otherwise take the recommendation |
| `k` / `keep` | keep the current value |
| `r` / `recommended` | take the evidence-backed recommendation |
| `s` / `skip` | skip an optional question; nothing is proposed for it |
| `preset` | for `review.reviewers`: keep each profile's own reviewers |
| `none` | for `review.required_reviewers`: no required reviewer |
| anything else | change to this value (comma-separated for lists; a number for the budget) |

The words `k`, `keep`, `r`, `recommended`, `s` and `skip` are reserved, and so are `preset` and `none` for the review questions they apply to. To answer `map.paths` with a directory of one of those names, add a trailing slash (`s/`); the slash is dropped from the stored path.

The questions are shown in the resolved presentation language (host session, user default, then `prompting.language`; English without a catalog for it): each prompt and its effect, the labels and the answer hint. The language is resolved once, when the run starts. When an answer is refused, the reason printed before the question is asked again is in that language too; question IDs, options and details from the checks behind it stay as given. Answer words, values, sources, the `[FAIL]` messages of `--answers` and `--next`, and every JSON output stay English, so the words above work in every language and the `answers_document` is the same.

An invalid answer is explained and asked again. Prompts go to standard error. When the last question is answered, standard output gets the `--answers` result for the same answers, plus `progress`, `step: null` and an `answers_document` you can save and pass to `--answers` later. If input ends before the last question, the run exits 1 and changes nothing, so a pipe or CI job never waits.

For a coding host, `--next` is the same flow without a terminal. Pass the answers given so far. The output has `progress` and a `step`: the first question in contract order that has no answer yet, with its `actions` (`keep`, `recommended`, `change` and, for optional questions, `skip`, each with the value it resolves to and its effect) and its `consequence`. Once every asked question has an answer, `step` is `null` and the output is the full `--answers` result plus `progress`. The `recommended` effect is derived from what that answer would actually propose: it says `No change.` when the recommendation proposes no change, command or validation candidate, for example `php` for an unconfigured `map.languages`, which `map build` already indexes. Loop decides the order and the next question; the host relays the question, may explain it, and adds the person's answer. It never picks the next question or answers for the person. The same partial answers always give the same step.

Number the questions for the person as `progress.position` of `progress.total`. Both count only the questions that are asked. `step.order` is the question's place in the contract, which also counts skipped questions, so it can reach a number higher than `progress.total`. Keep calling `--next` until `step` is `null`. A run with `--answers` also works with partial answers; its `unanswered` list names every asked question those answers leave out, so a run that stopped one question early cannot pass as finished.

## Answers

```json
{
  "version": 12,
  "answers": {
    "map.languages": ["php", "typescript"],
    "map.paths": {"action": "recommended"},
    "checks.composer_scripts": {"action": "skip"},
    "prompting.language": {"action": "keep"},
    "personal.language": "en",
    "agent_skills.optional": ["linux-strace"],
    "review.attention_every_changes_required": 4,
    "review.reviewers": ["correctness", "security", "blindspot"],
    "review.required_reviewers": ["security"],
    "interaction.human_explanations": "always",
    "interaction.decision_presentation": "html"
  }
}
```

An answer is a value (meaning change to it) or an action: `{"action": "keep"}`, `{"action": "recommended"}`, `{"action": "skip"}` or `{"action": "change", "value": …}`. `keep` needs a current value, and `skip` only works on optional questions. Version 1 to 13 answer files are still read (they do not answer the questions added later); their `personal.language` now sets your default language, so a version 1 file that sets it gets a `[WARN] setup wizard:` entry in `warnings`. Write version 2 or later to confirm the new meaning. Language tags are case-insensitive and stored lower-cased (`de-DE` becomes `de-de`), as `prompting.language` always was.

The wizard validates the answers file. An unknown question ID, an answer to a skipped question, a value outside the offered options, a path that is not an existing project-relative directory, or an invalid language tag fails with `[FAIL] setup wizard: …` and exit code 1. The output then adds:

- `answers`: the normalized answers, in question order (always a JSON object, `{}` when empty). `keep` and `recommended` appear as the value they resolved to; a skipped question appears as `{"action": "skip"}`;
- `unanswered`: the IDs of asked questions the answers do not mention, in contract order. They propose nothing. A skipped question counts as answered. The list is empty once `--next` reaches `step: null`;
- `changes`: each persisted value that would differ from its current value, with `before`, `before_source`, `after`, `requires_confirmation: true` and an `apply` route. `map.paths` and `map.languages` use `manual_review` and include the exact `map` fragment; the wizard never writes init config. If every answer matches the current value, `changes` is empty. A route whose command is not yet runnable has `status: prerequisite_required`;
- `validation_candidates`: selected check scripts, always `execution: not_authorized`;
- `next_actions`: for `agent_skills.optional`, `prerequisite_required` (add the fragment first) with `setup install-assets --agent=<agent>` under `then`; for `map.paths`, the shell-quoted `map build` command, which still needs confirmation. It uses the explicitly answered `map.languages`, otherwise the effective configured languages (or the existing `php` fallback). The detected recommendation is not applied unless answered. If the declaration is invalid and no language is answered, the action reports `prerequisite_required` without a command. It passes `--languages` when an explicit answer differs from the effective setting or repairs an invalid declaration. Paths must resolve to existing project-relative directories inside the project; hidden directory names such as `.source` are allowed, while `.` and `..` path segments, traversal, and names beginning with `-` are refused (except the explicit whole-project path `.`). Agent Map's default-excluded `vendor`, `.git`, `node_modules` and `var/cache` subtrees are refused.

| Change | Apply route |
| --- | --- |
| `planning.prose_review_profile`, `planning.blindspot_policy` | `supported`: the wizard generates evidence-bound `setup apply --accept=planning` preview and apply commands. The digest binds the exact choice, working config and committed review policy; refresh the wizard if they change. |
| `prompting.language` | `supported`: the existing evidence-guarded `setup apply --language=… --evidence-sha256=… --accept=prompting.language` (with a `--dry-run` preview). The digest is bound to the requested language. Without `.agent-loop/`, the route is `prerequisite_required`: run `setup scaffold`, then rerun the wizard, because scaffolding changes the evidence the digest covers. The route is also `prerequisite_required` while `init.json` has validation warnings, which `setup apply` refuses. |
| `map.paths` and `map.languages` | `manual_review`: the exact `.agent-loop/init.json` fragment to add. |
| `agent_skills.optional` | `manual_review`: the `{"agent_skills": [...]}` fragment. `install-assets` then projects the selected skills with owner `voku/agent-skills`; `setup host-status` reports `skills: missing` until it ran. An entry that is installed by default or not in the installed package is ignored and reported as `[INFO] setup config:` by `install-assets`, and under the question's `ignored`; it never blocks a governed Run, because a later Loop or agent-skills release can cause it without an edit. A malformed `agent_skills` value is a `[WARN]` like any other shape error. |
| `review.*` | `manual_review` with `operation: replace_section` at `/review`: `fragment` is the complete new `review` section (unanswered keys keep their working-tree values), `remove` lists the pointers that must be deleted, and `instruction` says it in words. Merging the fragment is not enough when `remove` is not empty: after `preset`, the old `/review/reviewers` would otherwise stay in effect. When nothing is left, `fragment` is `null` and `remove` is `["/review"]`. Every changed review answer carries the same `apply`, plus `takes_effect`. |
| `interaction.*` | `manual_review`: per-key fragment (`{"interaction": {"human_explanations": ...}}` or `{"interaction": {"decision_presentation": ...}}`) that updates only that leaf and preserves sibling `interaction` settings such as `control_plane`. When `init.json` or `interaction` itself is malformed, `apply` reports `prerequisite_required` until repaired. |
| `git_actions.*` | `manual_review`: per-key fragment (`{"git_actions": {"push": "denied"}}`) at `/git_actions/<action>` that updates only that action and preserves every other setting. `before` is the effective value and `before_source` its source. When `init.json` or `git_actions` itself is malformed, `apply` reports `prerequisite_required` until repaired. |
| `personal.language` | `supported`: `workflow interaction --default-language=…`, stored with the shared default in your own user state directory ([interaction preference](../workflow/interaction-preference.md)). Without a shared default mode, the route is `prerequisite_required`: it names the mode command, and the language command is under `then`. Without a known user state directory, the route is also `prerequisite_required`. |

## Applying the answers

`setup apply` writes the project changes of one answers file in one step, so nobody has to merge fragments:

```bash
vendor/bin/agent-loop setup apply --answers=setup-answers.json                                                        # preview, writes nothing
vendor/bin/agent-loop setup apply --answers=setup-answers.json --evidence-sha256=<SHA256> --accept=answers --yes      # after the developer confirmed it
```

The preview prints `changes` (each with `pointer`, `before` and `after`) and `evidence_sha256`. That digest binds the exact file before and after. When the config, the answers or the result changed since, `--yes` refuses and the preview has to be read again. A `wizard --answers` result with project changes names the preview command in `apply_answers`.

It writes only what the wizard proposes for these answers, each at the setting it names, whether its route is `manual_review` or `supported`. Every other setting stays, and so does the indentation of a file indented with four spaces, two spaces or tabs. This is no general config writer: a setting without a question cannot be passed. It writes nothing at all when one project change is `prerequisite_required`, when the review answers are incomplete or conflict, or when the result would bring a new `[WARN] setup config` line. `personal.language` is not in the project: it is listed under `not_applied` with its own command.

The command commits nothing and runs nothing. Commit `.agent-loop/init.json` afterwards, because Contracts read the review, planning, workspace and approval settings as committed. `map build`, `install-assets` and hook updates stay separate steps.

## Editing the configuration by hand

The wizard is optional. It only proposes changes, so you can make the same changes without it and without an LLM:

- **Project settings** are the tracked file `.agent-loop/init.json`. Edit `map.languages`, `map.paths`, `prompting.language`, `review`, `interaction` and `git_actions` there directly, using the same keys and values the wizard's `map`, `review`, `interaction` and `git_actions` fragments and `setup apply` would write. Review and commit the file like any other change.
- **Your personal default language** is not in the repository. Set it with `vendor/bin/agent-loop workflow interaction --default-language=<BCP47>`, which stores it in your user state directory.
- **Validation checks** in `contract.validation.checks` guide planning. The wizard proposes a reviewed fragment. Each Contract declares its own [executable commands](project-commands.md) with `workflow plan --validation`.

[Project configuration coverage](configuration-coverage.md) lists every `init.json` setting, its wizard coverage and the consequences of changing it.

After a manual edit, run `vendor/bin/agent-loop setup status`. It loads `init.json` through the same loader as the other setup commands and prints any problem as a warning. To compare your edit with what the wizard would propose, run it with your answers (`setup wizard --answers=<answers.json> --format=json`, or `--interactive`); without answers it prints only the questions. An empty `changes` list means every answered project or personal setting is already stored as answered, or was answered with `keep` or `recommended`; skipped questions never produce a change. An explicit value that equals a default-supplied current value, such as `php` for an unconfigured `map.languages`, is proposed.

## Project defaults and personal languages

`prompting.language` is the project's shared default. It is tracked in `.agent-loop/init.json`; only `setup apply` changes it, and you may also edit it by hand (see above). `personal.language` is your own default language. It lives in your user state directory, follows you into every new host session and never touches tracked configuration, so two developers can work in German and English on the same repository. For decision cards the order is: a language set for the current session only (`workflow interaction <id> --language=…`), then your default language, then the project language (`WorkflowPresentationLanguage`). When the current session has its own language, the question shows it as `session_override`. When your own `.agent-loop/init.local.json` overrides `prompting.language` or `prompting.blindspots.tone` for this project, that question shows your value as `local_override`; the question still asks for the project value, and the wizard never changes the local file ([local overrides](configuration-coverage.md)). Machine-readable tokens, commands, paths and recorded decisions stay exact in every language. `--interactive` asks its questions in the resolved language (see below); the prompts in JSON output stay English.

### Project-aware planning choices

The wizard presents typed choices for the review profile proposed for confirmed pure prose and for an evidence-based blind-spot review. It shows a preview and, for these choices, a command to apply the reviewed value to `.agent-loop/init.json`; commit that file for future planning. The plan reads the committed values, not local overrides. Pure prose requires inspection of the actual change: an extension alone is insufficient, and templates, commands and agent instructions do not automatically qualify. Uncertainty preserves the existing path. The new no-review recommendation is unavailable when any required reviewer is configured; the existing documentation-only exception remains unchanged. Like any other `[WARN] setup config` line, a malformed `planning` section also stops the preparation of a governed Run until it is fixed.

Use the existing validation question to select real focused commands; the Contract remains authoritative. A blind-spot recommendation needs a candidate-specific reason, a question and the summary and reference of any relevant finding already found. `remote_acceptance` blocks a task until its proof exists; `external_ci` does not, and Loop then reports the check as not verified. Do not mark external CI as passed without evidence.
