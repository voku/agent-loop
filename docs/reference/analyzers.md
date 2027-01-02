# Analyzers: the tools that find problems in your code

A project often has several languages, and each one has its own tools: PHPStan for PHP, `tsc` and ESLint for TypeScript and JavaScript, Stylelint for CSS, and so on. `agent-loop analyzers` runs them all the same way and shows what each one said on the line it is about:

```bash
vendor/bin/agent-loop analyzers list                 # the analyzers, and what each one said last time
vendor/bin/agent-loop analyzers run                  # run all of them
vendor/bin/agent-loop analyzers run eslint web/tsc   # run only these
```

Every analyzer keeps its own result. The PHP of a project can be clean while its TypeScript is not.

These results help a developer or an agent to find the place and repair it. They are **no validation evidence**: `finish` still runs the commands of the Contract, see [Connect a project tool to Agent Loop](project-commands.md).

## Without a setting

agent-loop uses the tools whose own configuration it finds, in the project and in its directories one level down (`web/tsc` is TypeScript in `web/`). A tool that is set up for the whole project is not looked for in the directories. `vendor`, `node_modules`, `dist`, `build`, `target` and `var` are left out.

| Analyzer | Is used when there is | Command |
| --- | --- | --- |
| `phpstan` | a PHPStan configuration, `vendor/bin/phpstan` or a Composer script that calls it | the call of the Composer script, else `vendor/bin/phpstan analyse` |
| `tsc` | `tsconfig.json` | `tsc --noEmit` |
| `eslint` | an ESLint configuration file | `eslint .`; with an old `.eslintrc` file `--ext` is taken from the script in `package.json` |
| `stylelint` | a Stylelint configuration file | `stylelint` for `.css` and `.scss` files |
| `html-validate` | an html-validate configuration file | `html-validate .` |
| `ruff`, `mypy` | their configuration file, or their section in `pyproject.toml` | `ruff check --no-fix .`, `mypy .` |
| `go-vet` | `go.mod` | `go vet ./...` |
| `golangci-lint` | a `.golangci` configuration file | `golangci-lint run --fix=false` |
| `cargo` | `Cargo.toml` | `cargo check --all-targets` |
| `blood` | `workspace.blood` or `package.blood` | `blood check` |
| `slop-scan` | `slop-scan.config.ts`, `.js`, `.mjs` or `.cjs`, or `.json` when `package.json` requires `slop-scan` | `slop-scan scan . --lint` of the npm package, for JavaScript and TypeScript |
| `slop-scan-php` | `slop-scan.config.json`, and `tools/slop-scan/slop-scan.php` or `vendor/bin/slop-scan.php` | the same of `voku/slop-scan`, for PHP |

The tools of Node come from `node_modules/.bin`, the tools of Python from `.venv` or `venv` or the `PATH`. agent-loop installs nothing. For Java and Kotlin nothing is found by itself, because their tools need the build of the project: name them in the setting.

No analyzer that agent-loop finds changes your files. A Stylelint configuration with `fix` cannot be run that way, so the result says to name the command.

Running an analyzer runs code of the project, as its own `composer`, `npm` or `make` commands do.

## With a setting

`analyzers` in `.agent-loop/init.json` is a list with the same fields for every language. It replaces the tools that agent-loop finds, so name all you want:

```json
{
  "version": 1,
  "analyzers": [
    {"name": "phpstan", "command": ["vendor/bin/phpstan", "analyse", "--error-format=json", "--no-progress"], "format": "phpstan-json"},
    {"name": "types", "command": ["node_modules/.bin/tsc", "--noEmit", "--pretty", "false"], "directory": "web"},
    {"name": "css", "command": ["node_modules/.bin/stylelint", "**/*.css", "--formatter", "json"], "directory": "web", "format": "eslint-json"},
    {"name": "kotlin", "command": ["./gradlew", "--quiet", "--console=plain", "compileKotlin"], "directory": "api"},
    {"name": "java", "command": ["mvn", "--batch-mode", "--quiet", "compile"], "directory": "service"}
  ]
}
```

- `name`: lower case letters, digits and `. _ / -`.
- `command`: the program and its arguments, one word each. No shell reads it, so `|`, `&&` and `$VARIABLE` have no meaning. For more than one step, name a script of the project.
- `directory`: where it runs, below the project. Left out, it is the project itself. Paths that the tool prints are read from there.
- `format`: how its output reads. Left out, it is `lines`.

| `format` | Output | Tools |
| --- | --- | --- |
| `lines` | text that names file and line, such as `src/a.go:7:9: message` | `tsc`, Go, Rust, mypy, Pyright, Ruff, javac, Maven, Kotlin, Blood, ESLint and Stylelint in their default format, slop-scan with `--lint`, and most compilers |
| `phpstan-json` | `--error-format=json` | PHPStan |
| `eslint-json` | `--format json`, `--formatter json` | ESLint, Stylelint, html-validate |
| `checkstyle` | Checkstyle XML | Checkstyle, ktlint, detekt, PHP_CodeSniffer, golangci-lint |
| `sarif` | [SARIF 2.1.0](https://docs.oasis-open.org/sarif/sarif/v2.1.0/sarif-v2.1.0.html), the standard for such results | Semgrep, Gitleaks, Trivy, Ruff, Clippy and ESLint with their SARIF output, and many security scanners |

A security scanner prints its result to the output of the command, not into a file:

```json
{"name": "semgrep", "command": ["semgrep", "scan", "--config", "semgrep.yml", "--metrics=off", "--sarif", "."], "format": "sarif"},
{"name": "secrets", "command": ["gitleaks", "dir", ".", "--no-banner", "--redact", "--report-format", "sarif", "--report-path", "-"], "format": "sarif"}
```

What a SARIF log lists as passed, as suppressed or as gone since an older run is no problem and is left out.

An entry that cannot be read makes the whole setting invalid: nothing runs, and `setup status` shows the warning. So no tool is left out silently.

When a tool runs in a container, its problems have the paths of the container. agent-loop cannot place those on a line and lists them as text, unless the project has the same path inside and outside.

## What a result says

`analyzers list --format=json` and `analyzers run --format=json` print the same shape: `status`, `workspace`, and `analyzers`, each with `name`, `command`, `directory`, `format`, `source` (`configured` or `detected`), `problem` and `result`. `problem` says why a tool that was found cannot be run as found; name its command in the setting then. `result` is `null` when this command has not run in this checkout. Otherwise:

| Field | Meaning |
| --- | --- |
| `status` | `ok`: the tool gave a result, with or without problems. `failed`: it is not installed, was stopped, says itself that it did not look at everything, exited with an error without naming a problem, or its output has another format. What it found until then is still listed. A failed run is never a clean one; `message` says why. |
| `stale` | `true` when files were changed, added or removed since the run began, `null` without Git |
| `at`, `exit_code` | when it ran, and the exit code of the tool, `null` when it did not start |
| `total` | number of problems. At most 1000 are listed. |
| `problems` | `file`, `line`, `current_line`, `place`, `severity` (`error` or `warning`), `text`, `rule`, `tip` |
| `general` | what the tool said without a file of this checkout |

A problem stays on its line while the file changes: `current_line` is where the line stands now, and `place` is `same`, `moved`, `changed`, `missing` or `unknown`. `changed` means that the line itself is another one now, or that nobody can tell which one it is, so the problem may be gone. `unknown` means that the file was saved while the analyzer ran. Run the analyzer again to know.

`analyzers run` exits with 0 when every analyzer gave a result, also when it found problems, and with 1 when one failed. `--workspace <directory>` means another worktree of the repository, for example that of an isolated Run. The setting is always the one of the project. The last results stay in `.agent-loop/analyzers/`, which Git ignores. They hold what the tool said and a hash of the lines it is about, not their text.

## Add a tool

Most tools need no code: name the command and one of the formats. A tool with its own format can often print one of these, or a small script of the project can turn its output into `path:line: message` lines. In agent-loop itself, a format is one class that implements `AnalyzerOutput`, and a tool that is found by itself is one row in `ProjectAnalyzers`.
