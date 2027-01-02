# Projects in other languages than PHP

`agent-loop` is a PHP tool, but the governed lifecycle does not depend on the language of the project it governs. The repository map can also index the declarations of TypeScript, JavaScript, Blood, Go, Python, Rust, Java and Kotlin, and of [any other language](#a-language-that-is-not-in-the-list) that the project names. A project opts in.

## Declare the map languages

Add `map.languages` to `.agent-loop/init.json`:

```json
{
  "version": 1,
  "map": {
    "languages": ["typescript"]
  }
}
```

- The default is `["php"]`. A project that does not declare the setting behaves exactly as before.
- Use `["php", "typescript"]` for a mixed project.
- The allowed values are agent-map's languages, and the names in `map.readers`:

| Name | Files | Needs |
| --- | --- | --- |
| `php` | `.php` | |
| `typescript` | `.ts .tsx .mts .cts .js .jsx .mjs .cjs`, never `.d.ts` | Node.js and the `typescript` package, see [Requirements](#requirements) |
| `blood` | `.blood` | |
| `go`, `python`, `rust`, `java`, `kotlin` | `.go`, `.py .pyi`, `.rs`, `.java`, `.kt .kts` | [Universal Ctags](https://ctags.io/) on `PATH` as `ctags` |

- An unknown value, an empty list or a non-list is refused: `setup status` shows the warning, and `enter`, Run preparation and `map build` stop with the reason instead of indexing the default.

`agent-loop setup recommend --format=json` proposes the setting (`map.init_config`), the map paths and the checks it finds; a language whose program is not installed is named with what it needs and is not proposed. See [Project-aware setup recommendations](project-aware-init.md). It never writes the setting. Add it by hand after review.

## Persist the map scope

Add the project-relative directories that should be indexed to the same `map` object:

```json
{
  "version": 1,
  "map": {
    "languages": ["typescript"],
    "paths": ["src", "test"]
  }
}
```

`map.paths` must be a non-empty list of existing directories inside the checkout. Absolute paths, traversal, missing directories, symlinks that resolve outside the project, and scopes under Agent Map's default-excluded `vendor`, `.git`, `node_modules` and `var/cache` subtrees are refused. With no setting, map commands keep agent-map's existing default. A regular `agent-loop map build` uses the configured paths unless that invocation supplies `--paths` explicitly. The setup wizard and `setup recommend` expose a reviewable fragment; neither writes `.agent-loop/init.json`.

## Select the PHPStan configuration

A PHP map built with PHPStan records the configuration it was built with. agent-map never selects a configuration on its own, because a PHPStan configuration is executable project input: it can load bootstrap files and extensions. A map built with `--phpstan-config` is therefore refreshed or rebuilt only when that configuration is selected again. Declare it in the same `map` object:

```json
{
  "version": 1,
  "map": {
    "phpstan_config": "phpstan.neon.dist"
  }
}
```

- The value is a plain project-relative path to an existing file inside the checkout. An absolute path, a `..` segment, a backslash, a missing file or a symlink that resolves outside the project is a `[WARN] setup config: map.phpstan_config ...` warning, and map builds ignore the setting. Like every setup config warning, it stops governed Run preparation until it is fixed.
- On checkout or merge, the map hook can use local PHP to check whether a plain configuration path changed. This avoids a Docker call on unrelated changes. Paths through links and unavailable host PHP fall back to the configured runtime. The refresh itself always uses that runtime.
- With the setting, `enter`, `agent-loop edit` without `--phpstan-config` and the map Git hook pass it to agent-map as `--phpstan-config`. The map keeps the recorded configuration path and hash. agent-map cannot prove an explicitly selected configuration unchanged, so each of these refreshes rebuilds a PHPStan map. A structural build, including the one that creates a missing map, selects no configuration.
- Without the setting, a PHPStan map whose recorded configuration hash is not PHPStan's default is never rebuilt on the default configuration. `enter` and `edit` refuse, leave the map unchanged and name a recovery with `--phpstan-config=<recorded path>`, or `<original-phpstan-config>` when the map records no path or the file is gone. The map Git hook prints agent-map's refusal and recovery as a warning on stderr and still exits 0.
- Loop only names the recorded path in these messages. It never selects it.

## Requirements

Map reads a project with TypeScript up to version 6, or from 7.1 on. TypeScript
7.0 has no API for it. A project with 7.0 can still run it for
[validation](project-commands.md) and use a separate compiler for Map. With a
trusted installation of a version that Map can use, run the following in the
environment where Loop executes:

```sh
export AGENT_MAP_TYPESCRIPT_PATH=/absolute/path/to/node_modules/typescript
vendor/bin/agent-loop map build
```

Keep the variable set for subsequent Map operations. Point it at the package
directory, not the `tsc` executable. An invalid configured path prevents fallback
to the project's compiler.

The `typescript` map language needs Node.js on `PATH` and the `typescript` npm package. agent-map takes the compiler from `AGENT_MAP_TYPESCRIPT_PATH` when that is set, and otherwise from the project's own `node_modules/typescript` (run `npm ci` first). **Loading the project's copy executes code from the project.** Set `AGENT_MAP_TYPESCRIPT_PATH` to a compiler you trust when you do not trust the project's dependencies.

When TypeScript is declared and Node.js or the compiler is missing, the map cannot be built. `enter` then stops for a Contract whose scope holds TypeScript/JavaScript files, with agent-map's reason and a retry command. This is the same rule as for a PHP map that cannot be built: preparation blocks, it does not continue without map evidence. Work whose scope holds no file of a declared language (for example Markdown only) needs no map and is not affected. To work without TypeScript map evidence, remove `typescript` from `map.languages`.

## Go, Python, Rust, Java and Kotlin

```json
{"version": 1, "map": {"languages": ["go"], "paths": ["."]}}
```

Universal Ctags reads these. The package is `universal-ctags` on Debian, Ubuntu and with Homebrew, and `ctags` on Fedora and Arch. The `ctags` of macOS and of BSD is another program and does not work. Nothing of the project runs. What is in such a map, and how exact it is for each language, is in [agent-map's documentation](https://github.com/voku/agent-map/blob/main/docs/building-a-map.md).

## A language that is not in the list

`map.readers` says who reads it, and `map.languages` names it like any other:

```json
{
  "version": 1,
  "map": {
    "languages": ["php", "ruby", "rules"],
    "readers": [
      {"name": "ruby", "files": [".rb"], "server": ["ruby-lsp"]},
      {"name": "rules", "files": [".rule"], "command": ["tools/rule-declarations"]}
    ]
  }
}
```

- `name`: lower case letters, digits and `-`.
- `files`: how the names of its files end.
- `command`: the program and its arguments, for a language that ctags does not know or does not read well enough. Without it ctags reads the files.
- `server`: the [language server](https://microsoft.github.io/language-server-protocol/implementors/servers/) of the language and its arguments, such as an editor uses. With it, `map callers` names who uses a declaration, and `map function-rename-plan` plans a rename. Nothing else needs it. `go`, `python` and `rust` have theirs already: `gopls`, `pyright-langserver` and `rust-analyzer`, when they are on `PATH`.
- `tool`: instead of `server`, a program of the project for the same two commands. It gets one JSON object on its standard input and writes one, as [agent-map's documentation](https://github.com/voku/agent-map/blob/main/docs/building-a-map.md) describes. It changes no file, and when it does not know the whole answer it ends with an exit code other than 0. Then the callers are unknown and the rename is `blocked`.

A name of the list above can be used too, and then the reader of the project takes its place. Only `php` cannot be replaced.

The command gets the paths of the files on its standard input, one a line, and writes one JSON object a line for every declaration, as ctags does:

```json
{"_type": "tag", "name": "total", "path": "rules/order.rule", "line": 13, "kind": "function"}
```

The other fields, such as `end`, `scope` and `signature`, are in [agent-map's documentation](https://github.com/voku/agent-map/blob/main/docs/building-a-map.md). **The command runs in the project with every build of the map, so also when `enter` builds one or a command that reads the map renews it.** Check it as you would check a Composer script. It runs without a shell. When it fails, the map is not built and the reason is shown. The server and the tool run in the project too, but only for those two commands.

When the setting cannot be read, the whole declaration is invalid, as for an unknown language. `setup recommend` and the wizard then offer the language like the others.

## Blood

```json
{"version": 1, "map": {"languages": ["blood"], "paths": ["app"]}}
```

agent-map reads the top-level declarations of `.blood` files itself. No compiler is needed for the map, and nothing of the project runs. Name the directories with your own packages in `map.paths`: agent-map does not read `.gitignore`, so `.` would also index packages that were copied into the workspace. What this page says about a TypeScript map, such as how it is kept current and what does not work, holds for a Blood map too. `blood check` reports its problems on their lines through [Analyzers](analyzers.md).

## What works

- **`enter` / `finish`, Contracts, validation commands, review and Learning.** Validation commands are whatever the Contract names, for example `npm ci --ignore-scripts`, `npm run typecheck` and `npm test`.
- **Map-backed code facts for scoped files.** When an approved Contract's scope holds existing files of a declared language, `enter` builds or rebuilds the map so that it covers them, and Recall and `workflow context` receive their symbols (for example `src/recognition/matcher.ts#matchGesture`).
- **`agent-loop map build`** indexes the declared languages by default. `--languages=php,typescript` overrides the declaration for one build. `map query`, `map file`, `map scope`, `map symbols` and the search index read the symbols of every language like PHP symbols.
- **Problems on their lines, in every language of the project.** `agent-loop analyzers` runs `tsc`, ESLint, Stylelint, html-validate and the tools of other languages the same way as PHPStan; see [Analyzers](analyzers.md).
- **The place of a failure.** When a validation command fails, `finish`, `repair` and the pipeline name file, line and message: for compilers and linters whose output [Analyzers](analyzers.md) reads, for `node --test` and for `go test`. Of other TAP output they give the names of the failed tests, and of everything else the last lines.
- **Staleness.** A changed or deleted indexed file makes the map stale for every language. `enter` never treats a stale map as current.

## How the map is kept current

The map follows the files in every language:

- **`enter`** builds a missing map from the configured `map.paths` plus the existing Contract scope, and a stale one from the paths and excludes it recorded, plus both, so existing coverage is kept.
- **`agent-loop map refresh`** renews it by hand. When a file changed, came or went, it builds the map again with the languages and paths it has; otherwise it changes nothing.
- **Commands that read the map**, such as `map scope` and `map callers`, renew a stale map before they answer. `map symbols` and `map file-links` answer while somebody types and never do.
- **The package Git hook** refreshes it after `git pull` or a checkout that changed PHP files, `composer.lock`, PHPStan configuration (`*.neon`, `*.neon.dist` or the declared `map.phpstan_config`), `.agent-loop/init.json` or, in a project that declares `map.languages`, a file of a language in the list above. A project without Composer needs `agent-loop` on `PATH` for it, as the other hooks do. It never builds a missing map and never starts a command of `map.readers`: such a map waits for the next `enter` or read.

Each of them runs what a build runs: PHPStan, the TypeScript compiler of the project, ctags. When agent-map refuses a refresh, it leaves the map unchanged and the hook prints `agent-loop: agent-map refresh did not complete (exit N); the Git operation continues. agent-map reported:` with agent-map's refusal on stderr; it does not fail the Git operation. Any other failed refresh is shown with the same warning, which claims nothing about the map, because a search refresh can fail after the map was written.

## What does not work

- **Deterministic `agent-loop edit`.** It works on PHP methods only and needs the optional package `voku/agent-edit`. It refuses a target of another language (`src/file.ts#Class::method`) and refuses to use, refresh or rebuild a map that indexes one. Edit such files directly within the governed Contract scope. The one exception is the rename of a function, see the next point.
- **Call relations.** The map of another language holds declarations only, and for TypeScript `extends` and `implements`: no callers, callees or checker-resolved types. For Blood and for TypeScript and JavaScript (TypeScript up to version 6), `agent-loop map callers` asks the compiler who uses a declaration; for the other languages it says that the callers are unknown. Removal, move and scaffold plans stay PHP-only, and so does every rename except that of a function in Blood, TypeScript or JavaScript: `agent-loop map function-rename-plan 'src/cart.ts#total' sum --format=json > plan.json`, then `agent-loop edit refactor plan.json --task ID`. The compiler of the project finds the places, for TypeScript and JavaScript up to version 6 of TypeScript, and the plan says when a use is unclear. Run the compiler and the tests afterwards: nothing else checks the changed files.
- **Semantic backend.** PHPStan analyses PHP files only. A map without PHP is always structural.

The index file keeps its name, `.agent-loop/map/php-symbols.json`, also when it holds symbols of other languages.

## Architecture hints and test-scope discovery

The optional, **developer-side** `itp-context-source-hints` CLI (provided by `voku/itp-context`) can inspect exact PHP paths discovered by Map or named in a Contract:

```shell
vendor/bin/itp-context-source-hints --root=. --file=src/Ui/DashboardView.php
```

It returns bounded, syntax-only `#[Rule]` IDs and source digests without loading the project's enum definitions. The host must open the owning rule definition to verify `verifiedBy` tests, ADR `refs` and `changeGuidance`. This evidence is advisory and **never** promotes a file into approved scope. The CLI is optional: if it is not installed, do not interpret its absence as proof that no architecture rule applies. Loop's production PHP must not call ITP-Context, because it belongs to the isolated development-tool boundary.

TypeScript and JavaScript declarations in agent-map do **not** have an equivalent ITP rule annotation model. Before proposing scope, inspect existing browser, service-worker, test, import/build and deployment integration paths via bounded source search and available Map evidence. Native JavaScript/TypeScript architectural rule metadata is a separate owner decision; do not manufacture test/ADR references or silently widen a Contract.
