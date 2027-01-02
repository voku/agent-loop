# Agent Loop (`voku/agent-loop`)

[![Build Status](https://github.com/voku/agent-loop/actions/workflows/ci.yml/badge.svg)](https://github.com/voku/agent-loop/actions)
[![Latest Stable Version](https://poser.pugx.org/voku/agent-loop/v/stable)](https://packagist.org/packages/voku/agent-loop)
[![Total Downloads](https://poser.pugx.org/voku/agent-loop/downloads)](https://packagist.org/packages/voku/agent-loop)
[![Monthly Downloads](https://poser.pugx.org/voku/agent-loop/d/monthly)](https://packagist.org/packages/voku/agent-loop)
[![License](https://poser.pugx.org/voku/agent-loop/license)](https://packagist.org/packages/voku/agent-loop)
[![PHP Version Require](https://poser.pugx.org/voku/agent-loop/require/php)](https://packagist.org/packages/voku/agent-loop)
[![GitHub Stars](https://img.shields.io/github/stars/voku/agent-loop?style=flat-square)](https://github.com/voku/agent-loop/stargazers)

**Agent Loop is an AI coding workflow for existing projects.** Keep the
agent and tools you already use. Give the agent an approved Contract, let it
follow one explicit next action, and require evidence before it says “done”.

The workflow is the same for every language: a Contract, a Run, a review, and
any command as a check. How much more Agent Loop knows depends on the language:

| | Errors of a checker, on their lines | Declarations in the map |
| --- | --- | --- |
| PHP | yes | yes, with callers when built with PHPStan |
| TypeScript, JavaScript | yes | yes, without callers |
| HTML, CSS | yes | no, connected files are named |
| Blood | yes | yes, without callers |
| Python, Go, Rust | yes | yes, without callers, with Universal Ctags |
| Java, Kotlin | yes, after you name the command | yes, without callers, with Universal Ctags |
| Any other | yes, after you name the command | yes, after you name its files |

[Analyzers](docs/reference/analyzers.md) lists the checkers, and
[Projects in other languages](docs/reference/non-php-projects.md#a-language-that-is-not-in-the-list)
says how to add a language. Planned refactorings
(`agent-loop edit`) are for PHP, and renames of functions also for Blood,
TypeScript and JavaScript. Start with the
[PHP task walkthrough](docs/quick-start.md#existing-composer-project-one-governed-task-end-to-end)
or with [Non-PHP projects](docs/reference/non-php-projects.md).

You get:

- **Two commands and one rule.** `enter` and `finish` each return exactly one
  `next_action_kind` (one of five values) and one `next_action`; the agent does
  what the last result says instead of inventing a phase order.
- **No edits before approval, no self-certified “done”.** `enter` does not
  authorize mutation until the exact Contract revision is approved: by a named
  human, or by the agent under its own name when the project committed
  `contract.approval: delegated`. Only `finish` reports completion: its close gates check validation, review
  and the Learning decision instead of taking the agent's word.
- **Local and provider-independent.** A PHP CLI around the agent you already use
  (Codex, Claude Code, OpenCode, Copilot, Gemini CLI, Antigravity, Cursor). It
  never calls an LLM itself, never auto-commits, pushes or merges, and never
  invents approval.

> The front door of the [Agent Loop toolchain](#part-of-the-agent-loop-toolchain): one local CLI that composes the narrower packages into one governed workflow. Overview and demo: [voku.github.io/agent_loop_demo](https://voku.github.io/agent_loop_demo/).

## Two commands

```bash
vendor/bin/agent-loop enter ABC-123 --format=json    # start or resume a task
# ... follow next_action_kind + next_action, do the work it authorizes ...
vendor/bin/agent-loop finish ABC-123 --format=json   # reconcile evidence, get the next step
# repeat until the result reports completion
```

| `next_action_kind` | What it means |
| --- | --- |
| `command` | Execute it as written. |
| `command_template` | Fill the model-owned placeholders from the request and repository evidence, then execute it. |
| `host_work` | Implementation or model work in your coding host; `next_action` describes it and is not a command. |
| `decision_required` | A genuine human-authority decision is needed first; show it to a human, never invent approval. |
| `none` | Nothing further is required. |

You do not memorize a phase order or rebuild a state machine in the prompt. See
the [lifecycle contract](docs/workflow/lifecycle.md) for the exact ownership model.

## One real run, one human decision

A real bug in `voku/email-check` (task `EMAIL-1`), taken from `composer require`
to a complete governed Run with Claude Code as the host. Abridged; exit codes and
returned steps are the observed ones:

| Step | Exit | `next_action_kind` | `next_action` |
| --- | --- | --- | --- |
| `enter` (no Contract) | 1 | `command_template` | `agent-loop workflow plan EMAIL-1 --by <actor> …` |
| `workflow plan` | 0 | `decision_required` | `agent-loop workflow approve EMAIL-1 --revision 1 --by <named-actor>` |
| `workflow approve` (**the one human decision**) | 0 | — | `vendor/bin/agent-loop enter EMAIL-1` |
| `enter` (approved) | 0 | `command` | `agent-loop pipeline status EMAIL-1 --format=json` |
| `pipeline` stages: investigate, build, validation, two reviews, verify | 0 | `host_work`, `command` or `command_template` | the next stage, then `agent-loop finish EMAIL-1` |
| `finish` | 1 | `command_template` | `… --reviewed-report-sha256 <sha256> --by <actor>` |
| `finish --learning findings_recorded …` (refused: no validated Finding) | 1 | `command_template` | the same Learning template |
| `finish --learning follow_up_required …` | 0 | `none` | `none` |

In that run `enter` exited 1 until the task was ready for mutation, and `finish`
exited 1 until the Run was complete; every non-zero exit came with the step that
moved the task forward. Since #1482, `enter` and `finish` exit 2 whenever the next
step is a human decision (`decision_required`), including the first Contract
approval, which exited 1 in that run; a retired task exits 0 with next action
`none`. Since #1868, `enter` names `pipeline stage` directly, and one `finish`
takes `--reviewed-report-sha256` and `--learning` together. Route on `next_action_kind`, not the exit code. The full table and
transcript are in [Your first governed task](docs/quick-start.md).

## Start a repository

Two ways are recommended. Both need a Git repository with a first commit, and both keep agent-loop out of the
dependencies of the project.

| Your project | Install |
| --- | --- |
| Production code, in any language | the [standalone distribution](docs/standalone.md): one directory with its own PHP, for all your projects. [agent-workspace](https://github.com/voku/agent-workspace) is a terminal app that brings it along |
| An open source project, or any project where you want to try out changes of agent-loop | [in a folder of its own](docs/quick-start.md#in-a-folder-of-its-own): `tools/agent-loop`, pinned by its own `composer.lock`. You can [change its PHP files in place](docs/quick-start.md#change-agent-loop-while-you-use-it) |

A project on PHP 8.3+ can also install it with its other packages, `composer require --dev "voku/agent-loop:^0.29"`.
Keep the version in the command: without it, Composer can choose a much older release when something in the project
does not fit. With it, Composer stops and names what is in the way. There is also a
[Docker setup](docs/docker.md).

The commands are the same each time, only the name of the program differs: `agent-loop` with the standalone distribution,
`tools/agent-loop/vendor/bin/agent-loop` in a folder of its own, and `vendor/bin/agent-loop` as in the examples here:

```bash
composer require --dev "voku/agent-loop:^0.29"
vendor/bin/agent-loop setup scaffold --prefix=SHOP   # the first part of your card ids, such as SHOP-1
```

Or create the tutorial board and task, then run the two commands against it:

```bash
vendor/bin/agent-loop setup scaffold --demo
vendor/bin/agent-loop board card show DEMO-1
vendor/bin/agent-loop enter DEMO-1 --format=json
```

Project the package-owned skills and roles into your coding host, then check
what the host still needs (`--dry-run` writes nothing):

```bash
vendor/bin/agent-loop setup install-assets --agent=all --dry-run
vendor/bin/agent-loop setup host-status --format=json
```

Then follow [Your first governed task](docs/quick-start.md): one real bug taken
from `composer require` to a complete governed Run, with every observed exit code
and returned step.

## Why deterministic?

| Without it | With Agent Loop |
| --- | --- |
| A new chat means reconstructing the task | Approved task intent and progress survive the conversation |
| The agent decides what to do next from prose and memory | The workflow exposes the current next step |
| “Looks good” can quietly become “done” | Tests, analysis and review remain explicit evidence |
| Instructions keep growing forever | Repeated objective lessons can become tests, static rules or other deterministic checks |

More in [Concepts](docs/concepts.md): how it works, the convenience front doors
(`quick`, `repair`, `pipeline`) and what Agent Loop deliberately does not do.

## CLI namespaces

Use `vendor/bin/agent-loop help` or `<namespace> help` for the executable
details; the [CLI overview](docs/cli.md) has examples.

```text
edit          governed edit preparation and execution
board         Git-native work items
session       temporary working memory and validation evidence
map           repository structure and code navigation
recall        bounded task context and outcome logging
learn         findings, proposals, constraints and learning history
verify        cross-package consistency checks
workflow      durable governed workflow orchestration
memory        MEMORY.md validation and review
review        deterministic review helpers
setup         repository setup and managed agent assets
```

Front-door commands sit beside those namespaces: `quick`, `enter`, `finish`,
`repair`, `pipeline`, `line-notes`, `analyzers`, `commands`, and `help`. Use `vendor/bin/agent-loop enter --help`
or `vendor/bin/agent-loop finish --help` for the executable details.

## Documentation

| I want to… | Read |
| --- | --- |
| Run my first governed task end to end | [Your first governed task](docs/quick-start.md) |
| Know which decisions need a human | [Human authority](docs/workflow/humans.md) |
| Brief my coding agent | [Coding-agent field guide](docs/workflow/ai.md) |
| Pick a workflow or recovery path (`quick`, `repair`, `pipeline`) | [Workflow index](docs/workflow/README.md) |
| Understand the lifecycle and who owns what | [Lifecycle contract](docs/workflow/lifecycle.md) and [Concepts](docs/concepts.md) |
| Set up Codex, Claude Code, Cursor or another host | [Agent assets and host integration](docs/reference/agent-assets.md) |
| See the commands, or record a human Finding | [CLI overview](docs/cli.md) |
| Understand the commit rules in Git hooks | [Git hooks](docs/reference/git-hooks.md) |
| Connect a checker or validate a mixed-language project | [Project commands](docs/reference/project-commands.md) |
| See what PHPStan, TypeScript, ESLint, Ruff, Cargo and others say, on its lines | [Analyzers](docs/reference/analyzers.md) |
| Use it in a TypeScript/JavaScript project | [Non-PHP projects](docs/reference/non-php-projects.md) |
| Run it without local PHP | [Standalone distribution](docs/standalone.md) or [Docker setup](docs/docker.md) |
| Know what becomes durable memory | [Learning and durable-memory boundary](docs/workflow/learning-boundary.md) |
| Check what stays compatible | [Compatibility and durable-state contract](docs/compatibility.md) |
| See how it is tested on real issues | [Real-issue acceptance](docs/dogfood/real-issue-acceptance.md) and [first-party dogfood](docs/dogfood/2026-08-07-first-party-discipline.md) |
| Check third-party sources and licences | [Third-party notices](docs/reference/third-party-notices.md) |
| Browse everything | [Documentation index](docs/README.md), [CHANGELOG](CHANGELOG.md), [AGENTS.md](AGENTS.md) |

## Part of the Agent Loop toolchain

Each package owns one concern and can be used on its own. [`voku/agent-loop`](https://github.com/voku/agent-loop) composes them into one governed workflow.

| Package | Owns |
| --- | --- |
| **[agent-loop](https://github.com/voku/agent-loop)** | Task Contracts, lifecycle, next actions, validation and review gates |
| [agent-kanban](https://github.com/voku/agent-kanban) | Git-native Markdown board and card semantics |
| [agent-session](https://github.com/voku/agent-session) | Per-task working memory, decisions and checkpoints |
| [agent-map](https://github.com/voku/agent-map) | Read-only repository symbol maps and typed edit plans |
| [agent-edit](https://github.com/voku/agent-edit) | Transactional, verified application of edit plans for PHP. Optional, needed by `agent-loop edit` |
| [agent-graph](https://github.com/voku/agent-graph) | Deterministic SQLite graph index and runtime |
| [agent-recall-compiler](https://github.com/voku/agent-recall-compiler) | Bounded task context (Recall) and prompt recipes |
| [agent-learning](https://github.com/voku/agent-learning) | Reviewable findings, proposals and durable guidance |
| [agent-skills](https://github.com/voku/agent-skills) | Portable engineering skills for coding agents |
| [agent-ui](https://github.com/voku/agent-ui) | Local server-rendered control plane for humans |
| [agent-decision](https://github.com/voku/agent-decision) | Experimental bounded, advisory-only decision helper |
| [agent-dotfiles](https://github.com/voku/agent-dotfiles) | Shell dotfiles for non-interactive agent shells |

You do not need to understand every package to use Agent Loop; each kind of
information has one clear owner instead of one framework quietly owning
everything. [`agent-loop-runner`](https://github.com/voku/agent-loop-runner) is a
separate, optional execution plane for isolated coding-host runs.

## Development

```bash
composer install
composer test
composer phpstan
composer ci
```

Never report a command as passed unless it actually ran and its exit code was
observed. To find where a change belongs, see
[Find the right file](docs/contributing/repository-layout.md#find-the-right-file);
repository rules for contributors and agents live in [AGENTS.md](AGENTS.md).

## License

MIT. See [LICENSE](LICENSE).
