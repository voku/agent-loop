# Project-aware setup recommendations (read-only)

The first slice of [#947](https://github.com/voku/agent-loop/issues/947) exposes deterministic project evidence to a human or an LLM-aware coding host:

For the **actual end-user onboarding flow**, see [PHP project onboarding with a coding agent](php-project-onboarding.md). To walk through the same evidence as fixed, versioned questions (with per-user language overrides), run the read-only [setup wizard](setup-wizard.md); `agent-loop setup` is the canonical name of these commands and `init` a compatible alias. The coding host's own LLM uses the evidence; Agent Loop needs no second model client.

```bash
vendor/bin/agent-loop setup recommend --format=json
```

The JSON document reports:

- **sources**: detected PHPStan, PHP-CS-Fixer, Composer, slop-scan and agent-loop configuration files;
- **map**: a proposed `--paths` scope, source and copyable command, current configured scope, and (when paths are detected) the exact `init.json` fragment to review; map commands always require confirmation;
- **quality**: names of declared Composer check/test/analyse scripts only; script bodies, side effects and dependencies remain unverified and require approval before execution;
- **exclusions**: literal PHPStan `excludePaths` and existing slop-scan `ignores`, **not** automatically merged;
- **slop_policy**: read-only Slop Scan `scan.pathFilters`, configured rule IDs,
  override and `ignoreErrors` counts, with owner/source provenance and a
  confirmation boundary. Malformed fields emit warnings; scanner settings are
  never inferred from malformed input;
- **prompting**: the current `.agent-loop/init.json` language or the `en` default, without claiming a user preference;
- **review**: the review budget, the number of `changes_required` results after which a Run stops for human Attention. `human_attention_every_changes_required` is the effective value (3 by default; `null` when the committed value is invalid), `source` is `default` or `committed_config`, `allowed` is the range 1-10, and `applies_to_profiles` lists the profiles with review stages (manual has none). The value comes from `review.attention_every_changes_required` in `.agent-loop/init.json` as committed (HEAD here, the Contract base commit for a Run); recommend reads it and changes nothing. It is not a reviewer count, and exhausting it always needs a human decision, never an automatic pass. `reviewers` is the ordered selection from `review.reviewers` (`null`: each profile keeps its own reviewers), with `reviewers_source`, `reviewers_apply_to_profiles` (surgical and standard; hardened keeps its fixed chain) and `available_reviewers`. An empty, unknown, duplicate or not yet executable reviewer is reported in `error`; `required_reviewers` is the list from `review.required_reviewers` (`null`: none mandatory), with `required_reviewers_key`, `required_reviewers_source` and `required_reviewers_apply_to_profiles` (surgical, standard and hardened). A required reviewer always reviews the final candidate: it is appended before verify where a profile lacks it, and while any is set the manual profile and a `review.reviewers` list or task `--reviewers` selection that omits one are refused.
- **next_actions/questions**: safe preview commands and unresolved decisions for a human or an LLM. Commands use the Composer-installed `vendor/bin/agent-loop` executable, without requiring a globally installed CLI on `PATH`.

## Languages and their checks

A project usually has several languages, each with its own tools, and often in a directory of its own.

- **languages**: which of PHP, TypeScript/JavaScript, HTML, CSS, Python, Go, Rust, Java, Kotlin and Blood the project has, with the directories in the root that hold them. It comes from the file list of Git, so ignored files do not count. Without Git the list is empty.
- **quality.project_checks**: commands to run from the root of the checkout, with the `source` file each comes from and its `languages`. The root and the directories right below it are read:
  - scripts of a `composer.json` or `package.json` in a directory, called with the package manager of its `packageManager` field or lock file, for example `cd web && pnpm run test`. A script that changes files or never ends, such as `lint:fix` or `test:watch`, is left out. The scripts of the root stay in `composer_scripts` and `package_scripts`;
  - tests that no script of the same directory calls: PHPUnit or Pest, pytest, `go test`, `cargo test`, Maven, Gradle and `blood test`, with the wrapper of the project where it has one. A Blood workspace names its packages, without those Git ignores;
  - the [analyzers](analyzers.md) that no script of the same directory calls. A command does not say where the tool is installed (`npx --no-install tsc`, `uv run ruff`), so it is the same in every checkout. Analyzers named in `.agent-loop/init.json` are listed as they are named there.
- A language without any check is named in `questions`. A script counts for the languages of the tools it calls.
- Directories that Git ignores are left out.

Nothing is executed. A file that names a tool does not say that the tool is installed or that the command passes.

## Node projects (`package.json`)

When a `package.json` exists, also in a directory right below the root, the same document also reports Node evidence. Such a directory is proposed for the map with its own `src`, `lib`, `app`, `test` and `tests`, or as a whole when it has none of them. When Git lists only languages agent-map does not read, no map is proposed. For Blood files the proposal is `blood` with the directories in the root that hold them as Git lists them, or `.` when they are all in the root itself. The current map scope is reported even for projects without `package.json`.

- **sources**: `package_json` and `tsconfig` (the path, or `null`);
- **map.languages**: the proposed [`map.languages`](non-php-projects.md) value. `typescript` (agent-map's language for TypeScript and JavaScript) is proposed when a `tsconfig.json` exists or when `src`, `lib`, `app`, `test` or `tests` holds a file agent-map indexes as that language. A language that agent-map reads itself or with Universal Ctags, and one that `map.readers` adds, is proposed with the directories in the root that hold its files. Next to PHP it needs a check of its own, such as a `go.mod`, or an entry in `map.readers`: without one the files are taken for a few scripts. `php` stays in the proposal only with PHP evidence: a PHPStan or Composer autoload scope, or PHP files. `map.languages_source` names the evidence (`tsconfig.json` or `directory-presence`);
- **map.typescript_paths**: the existing directories among `src`, `lib`, `app`, `test` and `tests` that hold such files, `resources/js` of a Laravel project with a `tsconfig.json`, and the folders that the `tsconfig.json` in the root names in `include`, with `typescript_paths_source: directory-presence`. They are added to `map.paths`. Without PHP evidence they replace the guessed PHP directory scope;
- **map.missing**: languages of the project that agent-map can read, with the program that is not installed here. They are not proposed;
- **map.command**: carries `--languages=...` next to `--paths=...`;
- **map.init_config**: the exact `.agent-loop/init.json` fragment to add after review (`map.paths` from detected scope, and `map.languages` when a non-default language proposal exists); `map.current_paths` and `map.current_languages` show the settings already declared;
- **quality.package_scripts**: names of declared `package.json` scripts that look like validation: `typecheck`, `build`, `test`, `lint` and `verify`, also with a suffix such as `test:unit`. Like Composer script names they are declarations only. `setup plan` lists each as a `package_script` candidate with `execution: not_authorized`.

Node-specific language and script keys appear only when the proposal differs from the PHP default. `map.current_paths` and `map.current_paths_source` are always present so a host can compare the detected recommendation with persisted scope. `tsconfig.json` is detected, not parsed. `package.json` scripts are never run, and no package manager is invoked. The directory scan follows no symlinks, skips `node_modules`, `vendor`, `.git`, `dist` and `build`, and stops after 20,000 entries.

The exact-head Actions dogfood also runs the CLI against a Finder-only
project and an empty repository. Both must yield bounded read-only evidence
without inventing a PHP scope or executing a project-controlled PHP file;
the proof artifact records each fixture separately.

## Reviewable, read-only candidate plan

The next narrow slice of #947 exposes a typed proposal view without adding an unsafe
configuration writer:

```bash
vendor/bin/agent-loop setup plan --format=json
vendor/bin/agent-loop setup plan --format=json --language=de-DE  # only when explicitly requested
```

Its deterministic JSON includes a SHA-256 digest of the bounded `setup recommend` evidence. With `--language=<BCP47>`, the digest also binds the **normalized requested language**, so a reviewed `fr-FR` proposal cannot authorize `ja`. With no requested language, the original evidence-only digest remains unchanged.
The response also contains proposals with owner, source, confidence and approval prerequisites, an explicit
`execution: not_authorized` marker, and `file_changes: []`. An explicitly
requested `--language=<BCP47>` additionally previews one semantic
`review_diffs` entry for `/prompting/language`; it never edits the config,
and refuses to propose changes against malformed existing init settings.

A project with no usable map scope or quality scripts produces no candidates.
Detected Composer script names are *not* validation authority: the host must inspect
their bodies before proposing execution. Literal PHPStan paths, Composer declarations
and directory-presence fallbacks have different provenance labels. When there
is no usable PHPStan or Composer production `autoload.psr-4` scope, the
read-only inspector also considers existing `autoload-dev.psr-4` directories.
It reports their provenance as `composer.json:autoload-dev`, never conflates
them with production paths, and still requires explicit approval before any
Agent Map build. PHPStan paths and production Composer declarations remain
higher priority; unrelated Composer scripts and PHP-CS-Fixer PHP files are
never executed by this discovery step.

This command **does not** modify `.agent-loop/init.json`, slop-scan configuration,
map state or the human Attention safeguard. The empty file diff is intentional:
no configuration mutation is proposed based solely on default values or tool-specific
excludes. The coding host may present separate minimal changes for explicit approval,
but there is no generic `setup diff` or arbitrary-field writer. The language change has a supported apply command; the setup wizard also supplies evidence-bound commands for its typed planning choices.

## Accepted, evidence-guarded language change

The writable follow-up supported by `setup plan` is `prompting.language`.
For typed planning choices, use the separate commands generated by the setup wizard. First inspect the exact `review_diffs` and copy the
`evidence_sha256` returned by `setup plan --format=json --language=de-DE`.
A language is **never** inferred from a default or a repository prompt.

```bash
vendor/bin/agent-loop setup apply --language=de-DE --evidence-sha256=<SHA256> --accept=prompting.language --dry-run
# Only after approving that exact field and reviewing the preview:
vendor/bin/agent-loop setup apply --language=de-DE --evidence-sha256=<SHA256> --accept=prompting.language --yes
```

The mutation requires an existing, non-symlinked `.agent-loop` directory.
With `--yes`, the command reacquires the current plan under a project-local
mutation lock and rejects stale or language-mismatched digests, malformed
or oversized JSON, symlink destinations, and target changes observed before
the final recheck. It atomically changes only the selected field, preserving
unknown JSON keys and existing file permissions. The lock coordinates callers
of this writer, **not arbitrary outside editors**: a change by an unrelated
writer after the final check and before the rename can still be overwritten.
Review diffs, use version control, and avoid concurrent uncoordinated edits.
The default or explicit `--dry-run` never writes. Repeat with a freshly
reviewed plan after unrelated project settings change; do not retry with an old
hash.

This is **not** a generic arbitrary-field JSON patch API, a way to execute
Composer scripts, or authority to change tool exclusions and approval limits.

## Project git action policy

`.agent-loop/init.json` may say, per action, whether agents should commit, push, open pull requests and merge on their own (#1656):

```json
{
  "git_actions": {"commit": "permitted", "push": "denied", "pull_request": "denied", "merge": "denied"}
}
```

Each of `commit`, `push`, `pull_request` and `merge` takes `denied`, `ask` or `permitted` and is independent of the others. A missing action keeps the earlier behavior: `commit` states no preference (`unset`); `push`, `pull_request` and `merge` read as `denied` while `host_policy.publication` is `projected` and as `unset` when it is `host_managed`. An invalid value, or a section that is not an object, is reported as `[WARN] setup config: git_actions…` and read as `denied`, never as `permitted`. An unknown action name is reported and ignored. A config that cannot be read at all (invalid JSON, or a directory or dangling symlink at `.agent-loop/init.json`, reported as `[WARN] setup config: the config path exists but is not a readable regular file`) reads every action as `denied`; only a genuinely absent file keeps the defaults. `GitActionPolicy` is the one owner of these effective values and their sources; the [setup wizard](setup-wizard.md#git-actions) exposes them and proposes per-key fragments.

The policy is rendered into `workflow context` and is not a security boundary. `"commit": "permitted"` in `.agent-loop/init.json` is the project's standing permission for agents to commit finished work without asking each time, and first-time setup asks for it once with the setup commit (#1868). For `push`, `pull_request` and `merge`, a configured `permitted` is rendered as `not prohibited by project policy` and is not permission. Because that line is protected, a context at the minimum budget of `workflow context`, `enter` and `quick` (`--max-lines=12 --max-bytes=512`) can now fail closed with `Context budget cannot preserve protected projections; increase --max-lines/--max-bytes.`; raise the budget. For every action, an active pipeline's `commit_authority` denial, Contract approval, CI and merge gates, and host, sandbox and user rules take precedence. It does not change `host_policy.publication`, the host deny rules that setting projects, `CommitAuthority` or the stage prompts, which still forbid commits, pushes and merges while the pipeline owns the candidate.

## External issue persistence

`external_issues` in `.agent-loop/init.json` decides whether `agent-loop board` may keep text and files it read from GitHub or Jira: `persistence` is `none` (default), `local` or `tracked`, and `tracked` needs the allowed `tracked_sources` and `tracked_destinations`. Unlike `git_actions`, this setting is enforced by the commands that write. An invalid or unknown part is reported as `[WARN] setup config: external_issues…` and the whole section reads as `none`. See [what may be kept](../external-issues.md#what-may-be-kept).

## Deliberate boundaries

This command **never writes**, runs Composer, executes PHP-CS-Fixer configs, calls a model, changes host policy, alters the review Attention safeguard, or installs tooling. It can safely inspect a Finder configuration's *presence*, not its effective execution-dependent scope.

The PHPStan path extractor intentionally recognizes only a simple literal `parameters.paths` list. It does **not** resolve NEON includes, parameters, dynamic values or arbitrary nesting. When no usable literal scope is found, it falls back to existing Composer PSR-4 directories, then existing `src`/`tests` directories. It avoids absolute/traversal/out-of-root paths and emits no map command when there is no usable scope.

PHPStan `excludePaths`, PHP-CS-Fixer Finder exclusions, slop-scan glob ignores and agent-map regular expressions have different meanings. In particular, excluding test fixtures from a coding-style fixer does **not** mean security/slop findings from those fixtures should be hidden. Interpret these as evidence and ask for confirmation before generating a config diff.

In an installed Composer consumer, `setup sync-tools --dry-run` now finds bundled tool templates when the project has no `resources/tools` directory. An explicitly configured `paths.tools_root` or `--tools-root` remains authoritative and fails if it is missing. Preview first, then opt into installing the tool files and their dependencies:

```bash
vendor/bin/agent-loop setup sync-tools --dry-run
vendor/bin/agent-loop setup sync-tools
composer install --working-dir=tools/slop-scan --no-scripts --no-plugins
php tools/slop-scan/slop-scan.php scan . --config-file slop-scan.config.json --lint
```

`setup recommend` never executes any of these mutation or network steps. The [exact-head dogfood workflow](../../.github/workflows/init-recommend-dogfood.yml) verifies both dry-run and actual tool-file projection in a disposable consumer, then installs and runs the real Slop Scan package. Its JSON proof is uploaded as a GitHub Actions artifact bound to the PR head.

`setup recommend` never proposes `contract.focused_test_paths`. Those globs let an agent add matching test files to an approved Contract without a new approval, so only the project's maintainers choose them; see [quick-start](../quick-start.md).

## Declaring Git-independent validation commands

`setup recommend` also never proposes `validation.reuse.git_independent_commands`. A maintainer may add it to `.agent-loop/init.json` by hand:

```json
{
  "validation": {
    "reuse": {
      "git_independent_commands": ["composer ci"]
    }
  }
}
```

Each entry is an exact declared validation command, compared after trimming, that reads no Git metadata: neither HEAD, the index nor the refs. For a listed command, `finish` may reuse the in-place candidate-validation pass of the reviewed candidate also after that candidate is committed, but only while HEAD's tree is the candidate tree, the index matches HEAD and the local Git configuration is unchanged. Without the declaration, `finish` reuses a pass only if no Git metadata changed since it. `verify` keeps the strict Git binding either way. The full conditions are in [Commands declared Git-metadata-independent](../execution-runner-boundary.md#commands-declared-git-metadata-independent).

- **Read at the Contract base only.** Loop reads the list from the file as committed at the approved Contract's base commit, never from the working tree, so a Run cannot declare its own commands. Commit the declaration before the Contract's base commit.
- **Fails closed.** The list is empty by default. A missing file, invalid JSON, any key under `validation` other than `reuse.git_independent_commands`, a value that is not a list, or an entry that is not a non-empty one-line string declares no command at all, so `finish` executes the command after a commit (`ExecutionGateway::finishReusableValidation()` names the reason). The config loader does not read this section, so an invalid declaration never blocks a Run.
- **Nothing is inferred.** Loop does not decide from a command's text whether it reads Git.
- **Accepted risk.** A wrong declaration lets `finish` reuse a command that does read Git metadata, for example a file enumeration based on `git ls-files`, a commit-message or `git log -1` lint, or a changelog check against a tag, after a commit changed what it would read. List only commands whose every step you know to be independent of HEAD, the index and the refs.

This is a separate top-level `validation` section. `contract.validation.prepare` and `contract.validation.checks` stay guidance only and never decide reuse.

## Declaring a project pre-review validation default

`setup recommend` never proposes `contract.validation.pre_review` either. A maintainer may add it by hand (#1518):

```json
{
  "contract": {
    "validation": {
      "checks": ["composer ci"],
      "pre_review": ["composer install --no-interaction --no-progress", "composer ci:pre-review-static", "vendor/bin/paratest --functional --exclude-group slow --fail-on-warning"]
    }
  }
}
```

- **Prepare dependencies in the list.** When the shared checkout holds files outside the approved scope, pre-review runs in an export of the tracked files without `vendor/`, so a list that needs installed dependencies starts with their preparation, as the acceptance list does.
- **Copied when a Contract is created.** `workflow plan` for a new task copies the list, as committed at the Contract base, into the candidate's `pre_review_validation` and prints a `[NOTE]` (JSON: `notes`). Nothing runs before a human approves that revision, and the approved execution plan freezes it like an explicit list. The acceptance list (`validation`) is unchanged: `verify` and `finish` still run it in full.
- **Explicit choices win.** `--pre-review-validation <command>` replaces the default (it is never merged with it). `--no-pre-review-validation` plans no list, so every pre-review stage runs the full validation list.
- **Revisions keep their list.** A revision or `--supersede` without either flag keeps the previous revision's list or opt-out, even when the project default changed or was added later. Approved Contracts and existing Runs never change.
- **Fails closed.** A declared value that is not a non-empty list of non-empty one-line commands, or a committed file that is not a JSON object, refuses planning of a new Contract instead of falling back; fix it, or pass one of the flags. A missing file, or a file not committed at the base, declares no default.
- **Card label.** The approval card's `subject.validation_policy_source` compares the Contract's list with the default at its base: `Matches project default at Contract base`, `Differs from project default at Contract base`, `No project default configured`, or `Full pre-review validation (no focused policy)`; `No usable project default at Contract base` when the committed default is invalid. It states a comparison, not where the list came from.

Without the key, nothing changes: no Contract gets a pre-review list unless it declares one.

## Remote acceptance

`setup recommend` never proposes `contract.validation.remote_acceptance`. A maintainer may add it by hand (#1724) so that `verify` takes a trusted CI run of the exact candidate instead of running the acceptance list on the host:

```json
{
  "contract": {
    "validation": {
      "checks": ["composer ci"],
      "remote_acceptance": {
        "provider": "github_actions",
        "workflow": ".github/workflows/ci.yml",
        "events": ["pull_request", "push"],
        "covers": {
          "composer ci": {"tests": ["Run composer ci"]}
        }
      }
    }
  }
}
```

- **The run must test the candidate itself.** Loop binds the run's head commit and the unchanged workflow file, not the tree the job checked out. On `pull_request`, `actions/checkout` checks out the merge with the target branch by default; let the covered jobs check out `github.event.pull_request.head.sha` (or assert `git rev-parse HEAD` against it), or list only `push`.
- **Exactly these keys.** `provider` is `github_actions`; `workflow` names a file `.github/workflows/<name>.yml` or `.yaml`; `events` lists the GitHub events whose runs count; `covers` maps acceptance commands to the CI jobs and the names of the steps in them that run each one. Use the names GitHub reports: a job with a matrix is `tests (8.3)`, not `tests`, so list one entry for each matrix value that counts, and a step without a `name` is `Run composer ci`.
- **It serves the Contracts it covers completely.** When the `covers` keys are not exactly a Contract's acceptance commands, `verify` runs that Contract's complete list locally, as without a declaration, and the approval card names both lists as `remote_acceptance_error`. It names none when the Contract leaves every covered command to [external CI](#external-ci). No single command is taken from CI.
- **`pull_request` needs an open pull request.** GitHub starts such a run only for one. The publication step allows the commit and the push, not opening a pull request: open one only where the project or the developer allows it, or list `push` for a workflow that runs on pushed branches.
- **Read at the Contract base only.** Loop reads the declaration from `.agent-loop/init.json` as committed at the Contract's base commit, never from the working tree. A missing file, a file not committed at the base, or no declaration means no remote acceptance: `verify` runs locally as before.
- **Independent of pre-review validation.** It applies to every Contract whose base declares it, with or without a pre-review list. The plan stores no copy: the base commit already fixes it, so a later edit of the file never changes an existing Run. The Contract approval card shows the coverage as `subject.remote_acceptance`; approving the Contract approves that coverage.
- **Fails closed.** A declaration that is not valid in itself (an unknown key, another provider, a workflow outside `.github/workflows/`, an empty event, job or step list) refuses `enter` with `REMOTE_ACCEPTANCE_CONFIG` before any execution plan is written, and the card shows the error as `remote_acceptance_error` in its subject. A committed `init.json` at the base that is not a JSON object (or whose `contract` or `contract.validation` is not one) is not taken for an unconfigured project: `verify` runs locally, and the card names the problem as `remote_acceptance_error`.
- **What it changes.** `pipeline run` and `pipeline submit --auto-verify` stop at `verify` with host work to publish the candidate and attach the run; `commit_authority` becomes `publish_candidate_only`. `pipeline remote-validation <task-id> --run <url>` then needs no `--by`. `pipeline run <task-id> --local-verify` runs the list locally instead. The evidence rule and the full flow are in [Remote acceptance](../workflow/lifecycle.md#remote-acceptance).

## External CI

`contract.validation.external_ci` leaves a check to the project's external CI, and the task does not wait for it (#1974). It maps the check to the CI file that runs it:

```json
{
  "contract": {
    "validation": {
      "checks": ["composer test:focused"],
      "external_ci": {"composer ci": ".github/workflows/ci.yml"}
    }
  }
}
```

- **The task finishes without it.** A Contract that does not list the check completes after its own validation and required reviews. Loop does not run the check, ask for a commit, push or pull request, contact the CI provider or wait. It needs no `gh`.
- **A listed check still blocks.** A command in the Contract's validation is an ordinary Loop check, also when it is declared here. Loop runs it, or takes the trusted CI run when [remote acceptance](#remote-acceptance) covers it. Give it a validation entry of its own: Loop compares whole entries, so in `composer install && composer ci` it does not recognize `composer ci`.
- **The result says what Loop did not verify.** The approval card, the `finish` result, `workflow report` and the review page name each such check with its CI file as left to external CI and not verified by agent-loop (JSON: `external_ci`, each entry with `verified_by_loop: false`). It is never counted among the declared, passed or reused commands.
- **Read at the Contract base only.** Loop reads the setting from `.agent-loop/init.json` as committed at the base commit. The CI file must be a tracked file there, relative to the project root; any CI provider works, because Loop does not read the file. An invalid value or a missing file is a warning, and that check does not count as left to external CI.
- **Merging and releasing stay your rules.** A later red CI run does not reopen the finished task: fixing it is new work. Keep CI required for merges and releases.

| | Loop runs the check | `remote_acceptance` | `external_ci` |
| --- | --- | --- | --- |
| Who runs it | the host | trusted GitHub Actions | any CI |
| The task waits for it | yes | yes | no |
| Loop verified it | yes | yes, on the exact candidate | no |

## Isolated Run workspace

`setup recommend` never proposes `contract.workspace`. A maintainer may set it to `isolated` (#1724) so that each Run works in its own worktree instead of the owner checkout:

```json
{
  "contract": {
    "workspace": "isolated",
    "validation": {
      "prepare": ["composer install --no-interaction --no-progress"]
    }
  }
}
```

- **One worktree per Run.** `enter` registers a linked worktree, detached at the Contract base, at `<parent>/<checkout>.agent-loop-runs/<task-id>-<run>`: next to the owner checkout, never inside it. It runs the `contract.validation.prepare` commands there once, so installed dependencies are ready before the build starts. `enter` prints the path (`workspace` in its JSON). Edits and the project's own commands belong in that worktree; agent-loop itself keeps running from the owner checkout, where its records are.
- **Used throughout the Run.** `pipeline stage`, `submit`, `run`, `status` and `recover`, `workflow attention --repair` and `finish` use the bound worktree when `--workspace` is omitted, and the pipeline commands and `finish` refuse any other `--workspace` (`WORKSPACE_BOUND`). Build, review, repair, candidate validation, verify and finish therefore all see the same content, validation runs there without an export, and the whole worktree is the candidate: an unrelated change in it is part of what review and validation see, and one in the owner checkout is never part of it.
- **Read at the Contract base, frozen in the plan.** Loop reads the value from `.agent-loop/init.json` as committed at the base commit. The execution plan freezes the worktree path and the prepare commands as `workspace`, and the Contract approval card shows them, so approving the Contract approves running those commands. `shared` or no key keeps today's behaviour, and those plans keep their bytes.
- **Resume, and failures.** A later `enter` reuses the worktree and leaves its edits alone; it creates a worktree removed with `git worktree remove` again at the base (after deleting its directory by hand, run `git worktree prune` first), and refuses a path that holds something else. A missing or foreign worktree stops the pipeline commands with `STALE_CANDIDATE`, and a worktree that no longer holds the accepted candidate takes the usual drift route. A failing prepare command fails `enter` with `WORKSPACE_PREPARE_FAILED`, its exit code and the end of its output; `enter` retries it in the same worktree. So does prepare output that Git does not ignore (`WORKSPACE_PREPARE_DIRTY`, naming the paths), because it would otherwise join the candidate: ignore or remove it, or fix the prepare command. A retired Run no longer claims its worktree: the pipeline commands report the retired Run, and `enter` neither names nor recreates the worktree.
- **No nested worktree.** When the project root is already a linked worktree, for example one a Runner or host created, the Run stays in it and no further worktree is created. An execution consumer that keeps its own Run worktree and passes it as `--workspace` from the owner checkout does not combine with `isolated`: the bound worktree wins and its `--workspace` is refused, so keep such a project `shared`.
- **What stays the same.** Every record stays in the owner checkout. `commit_authority` and exact-candidate validation are unchanged. agent-loop never commits or removes the worktree: once the Run is closed, `finish` names it as the place of the uncommitted result (`isolated_workspace.path` and `.host_work` in its JSON, a `Result:` line in text) while it exists, without knowing whether the host already integrated it, and integrating that change and then running `git worktree remove <path>` is host work. An unreadable value keeps the Run in the owner checkout and the approval card names it as `workspace_error`.

## Next slices

An LLM can use this bounded JSON and the read-only candidate plan as context. It cannot treat a proposal as an approved configuration. [#947](https://github.com/voku/agent-loop/issues/947) tracks the typed proposal/diff/approval step, optional host-backed guidance, per-tool ignore translation with explicit confirmation, and installed-consumer CI.

No LLM-specific model or secret is required for the read-only command.
