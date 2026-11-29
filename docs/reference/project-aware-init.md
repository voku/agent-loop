# Project-aware init recommendations (read-only)

The first slice of [#947](https://github.com/voku/agent-loop/issues/947) exposes deterministic project evidence to a human or an LLM-aware coding host:

For the **actual end-user onboarding flow**, see [PHP project onboarding with a coding agent](php-project-onboarding.md). To walk through the same evidence as fixed, versioned questions (with per-user language overrides), run the read-only [setup wizard](setup-wizard.md); `agent-loop setup` is the canonical name of these commands and `init` a compatible alias. The coding host's own LLM uses the evidence; Agent Loop needs no second model client.

```bash
vendor/bin/agent-loop init recommend --format=json
```

The JSON document reports:

- **sources**: detected PHPStan, PHP-CS-Fixer, Composer, slop-scan and agent-loop configuration files;
- **map**: a proposed `--paths` scope, source and copyable command, always marked `requires_confirmation`;
- **quality**: names of declared Composer check/test/analyse scripts only; script bodies, side effects and dependencies remain unverified and require approval before execution;
- **exclusions**: literal PHPStan `excludePaths` and existing slop-scan `ignores`, **not** automatically merged;
- **slop_policy**: read-only Slop Scan `scan.pathFilters`, configured rule IDs,
  override and `ignoreErrors` counts, with owner/source provenance and a
  confirmation boundary. Malformed fields emit warnings; scanner settings are
  never inferred from malformed input;
- **prompting**: the current `.agent-loop/init.json` language or the `en` default, without claiming a user preference;
- **review**: the existing three-`changes_required` human Attention cap. This is a safety invariant, **not** an adjustable reviewer count;
- **next_actions/questions**: safe preview commands and unresolved decisions for a human or an LLM. Commands use the Composer-installed `vendor/bin/agent-loop` executable, without requiring a globally installed CLI on `PATH`.

## Node projects (`package.json`)

When a `package.json` exists, the same document also reports Node evidence. A project without `package.json` gets no additional key.

- **sources**: `package_json` and `tsconfig` (the path, or `null`);
- **map.languages**: the proposed [`map.languages`](non-php-projects.md) value. `typescript` (agent-map's language for TypeScript and JavaScript) is proposed when a `tsconfig.json` exists or when `src`, `lib`, `app`, `test` or `tests` holds a file agent-map indexes as that language. `php` stays in the proposal only with PHP evidence: a PHPStan or Composer autoload scope, or PHP files in those directories. `map.languages_source` names the evidence (`tsconfig.json` or `directory-presence`);
- **map.typescript_paths**: the existing directories among `src`, `lib`, `app`, `test` and `tests` that hold such files, with `typescript_paths_source: directory-presence`. They are added to `map.paths`. Without PHP evidence they replace the guessed PHP directory scope;
- **map.command**: carries `--languages=...` next to `--paths=...`;
- **map.init_config**: the exact `.agent-loop/init.json` fragment to add after review, and `map.current_languages` with what the project declares today;
- **quality.package_scripts**: names of declared `package.json` scripts that look like validation: `typecheck`, `build`, `test`, `lint` and `verify`, also with a suffix such as `test:unit`. Like Composer script names they are declarations only. `init plan` lists each as a `package_script` candidate with `execution: not_authorized`.

The map keys other than `sources` and `quality` appear only when the proposal differs from the PHP default. `tsconfig.json` is detected, not parsed. `package.json` scripts are never run, and no package manager is invoked. The directory scan follows no symlinks, skips `node_modules`, `vendor`, `.git`, `dist` and `build`, and stops after 20,000 entries.

The exact-head Actions dogfood also runs the CLI against a Finder-only
project and an empty repository. Both must yield bounded read-only evidence
without inventing a PHP scope or executing a project-controlled PHP file;
the proof artifact records each fixture separately.

## Reviewable, read-only candidate plan

The next narrow slice of #947 exposes a typed proposal view without adding an unsafe
configuration writer:

```bash
vendor/bin/agent-loop init plan --format=json
vendor/bin/agent-loop init plan --format=json --language=de-DE  # only when explicitly requested
```

Its deterministic JSON includes a SHA-256 digest of the bounded `init recommend` evidence. With `--language=<BCP47>`, the digest also binds the **normalized requested language**, so a reviewed `fr-FR` proposal cannot authorize `ja`. With no requested language, the original evidence-only digest remains unchanged.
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
but there is no generic `init diff` or arbitrary-field writer. Only the accepted language change has a supported apply command.

## Accepted, evidence-guarded language change

The only writable follow-up currently supported by this proposal flow is
`prompting.language`. First inspect the exact `review_diffs` and copy the
`evidence_sha256` returned by `init plan --format=json --language=de-DE`.
A language is **never** inferred from a default or a repository prompt.

```bash
vendor/bin/agent-loop init apply --language=de-DE --evidence-sha256=<SHA256> --accept=prompting.language --dry-run
# Only after approving that exact field and reviewing the preview:
vendor/bin/agent-loop init apply --language=de-DE --evidence-sha256=<SHA256> --accept=prompting.language --yes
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

## Project publication policy

Projects default to denying direct `git push`, `gh pr create` and `gh pr merge`
for the supported Codex, Claude Code, OpenCode and Cursor project integrations.
Each operation can instead be declared `host_managed` in `.agent-loop/init.json`:

```json
{
  "host_policy": {
    "publication": {
      "git_push": "host_managed",
      "pr_create": "host_managed",
      "pr_merge": "deny"
    },
    "reason": "The host manages branch publication and pull request creation after review."
  }
}
```

Any omitted operation remains `deny`. A non-empty reason is required when one
or more operations are `host_managed`. This is a project-recorded decision, not
an authenticated permission: agents may publish directly under the host's own
rules. It does not change Loop approval, merge or exact-head CI gates.

`init host-status` reports each configured operation, the reason, and any
existing host rule that still denies a host-managed operation. `init
sync-policy` does not add rules for host-managed operations and never removes
existing project rules or hooks. A residual denial is a read-only migration
preview: JSON reports `proposed_action: remove_exact_rule` with the exact path
and rule, and text plus `next_action` show the same target. The setup route
returns `host_work`; after separate owner confirmation, edit only that rule
through the owning host configuration, then rerun `init host-status`.
`sync-policy --force` never applies the migration. Invalid policy
configuration emits a warning and is treated as the default deny policy; sync
stops before writing.

## Deliberate boundaries

This command **never writes**, runs Composer, executes PHP-CS-Fixer configs, calls a model, changes host policy, alters the review Attention safeguard, or installs tooling. It can safely inspect a Finder configuration's *presence*, not its effective execution-dependent scope.

The PHPStan path extractor intentionally recognizes only a simple literal `parameters.paths` list. It does **not** resolve NEON includes, parameters, dynamic values or arbitrary nesting. When no usable literal scope is found, it falls back to existing Composer PSR-4 directories, then existing `src`/`tests` directories. It avoids absolute/traversal/out-of-root paths and emits no map command when there is no usable scope.

PHPStan `excludePaths`, PHP-CS-Fixer Finder exclusions, slop-scan glob ignores and agent-map regular expressions have different meanings. In particular, excluding test fixtures from a coding-style fixer does **not** mean security/slop findings from those fixtures should be hidden. Interpret these as evidence and ask for confirmation before generating a config diff.

In an installed Composer consumer, `init sync-tools --dry-run` now finds bundled tool templates when the project has no `resources/tools` directory. An explicitly configured `paths.tools_root` or `--tools-root` remains authoritative and fails if it is missing. Preview first, then opt into installing the tool files and their dependencies:

```bash
vendor/bin/agent-loop init sync-tools --dry-run
vendor/bin/agent-loop init sync-tools
composer install --working-dir=tools/slop-scan --no-scripts --no-plugins
php tools/slop-scan/slop-scan.php scan . --config-file slop-scan.config.json --lint
```

`init recommend` never executes any of these mutation or network steps. The [exact-head dogfood workflow](../../.github/workflows/init-recommend-dogfood.yml) verifies both dry-run and actual tool-file projection in a disposable consumer, then installs and runs the real Slop Scan package. Its JSON proof is uploaded as a GitHub Actions artifact bound to the PR head.

## Next slices

An LLM can use this bounded JSON and the read-only candidate plan as context. It cannot treat a proposal as an approved configuration. [#947](https://github.com/voku/agent-loop/issues/947) tracks the typed proposal/diff/approval step, optional host-backed guidance, per-tool ignore translation with explicit confirmation, and installed-consumer CI.

No LLM-specific model or secret is required for the read-only command.
