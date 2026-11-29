# Agent Loop (`voku/agent-loop`)

[![Build Status](https://github.com/voku/agent-loop/actions/workflows/ci.yml/badge.svg)](https://github.com/voku/agent-loop/actions)
[![Latest Stable Version](https://poser.pugx.org/voku/agent-loop/v/stable)](https://packagist.org/packages/voku/agent-loop)
[![Total Downloads](https://poser.pugx.org/voku/agent-loop/downloads)](https://packagist.org/packages/voku/agent-loop)
[![Monthly Downloads](https://poser.pugx.org/voku/agent-loop/d/monthly)](https://packagist.org/packages/voku/agent-loop)
[![License](https://poser.pugx.org/voku/agent-loop/license)](https://packagist.org/packages/voku/agent-loop)
[![PHP Version Require](https://poser.pugx.org/voku/agent-loop/require/php)](https://packagist.org/packages/voku/agent-loop)
[![GitHub Stars](https://img.shields.io/github/stars/voku/agent-loop?style=flat-square)](https://github.com/voku/agent-loop/stargazers)

**Keep coding-agent work moving without losing the task, guessing what comes next, or calling something done without evidence.**

Coding agents are already good at changing code. The harder part is everything
around the change: remembering what was agreed, staying inside the agreed scope,
giving the agent the context it needs, proving the result, and carrying useful
lessons into the next task. `voku/agent-loop` is a local PHP CLI that adds that
workflow around the coding agent you already use (Codex, Claude Code, OpenCode,
Copilot, Gemini CLI, Antigravity, Cursor).

The flagship of the [Agent Loop toolchain](#part-of-the-agent-loop-toolchain): it owns
Task Contracts, lifecycle, next actions, validation and review gates, and composes
the narrower packages below into one governed workflow.

## Two commands

Day to day, the whole workflow is two commands and one rule: do what the last
result says.

```bash
vendor/bin/agent-loop enter ABC-123 --format=json    # start or resume a task
# ... follow next_action_kind + next_action, do the work it authorizes ...
vendor/bin/agent-loop finish ABC-123 --format=json   # reconcile evidence, get the next step
# repeat until the result reports completion
```

Every result names one `next_action_kind` and one `next_action`:

| `next_action_kind` | What it means |
| --- | --- |
| `command` | Execute it as written. |
| `command_template` | Fill the model-owned placeholders from the request and repository evidence, then execute it. |
| `host_work` | Implementation or model work in your coding host; `next_action` describes it and is not a command. |
| `decision_required` | A genuine human-authority decision is needed first; show it to a human, never invent approval. |
| `none` | Nothing further is required. |

You do not memorize a phase order or rebuild a state machine in the prompt. See
the [lifecycle contract](docs/workflow/lifecycle.md) for the exact ownership model.

## Contents

- [Why Agent Loop?](#why-agent-loop)
- [Install](#install)
- [Start a repository](#start-a-repository) (quickstart)
- [How it works](#how-it-works)
- [Coding-host integration](#coding-host-integration)
- [Useful commands](#useful-commands)
- [Capture a human Finding](#capture-a-human-finding)
- [CLI namespaces](#cli-namespaces)
- [Boundaries](#boundaries)
- [Documentation](#documentation)
- [Part of the Agent Loop toolchain](#part-of-the-agent-loop-toolchain)
- [Development](#development)

## Why Agent Loop?

| Without it | With Agent Loop |
| --- | --- |
| A new chat means reconstructing the task | Approved task intent and progress survive the conversation |
| The agent decides what to do next from prose and memory | The workflow exposes the current next step |
| Large repositories become giant prompts | Only relevant repository context is selected |
| “Looks good” can quietly become “done” | Tests, analysis and review remain explicit evidence |
| Useful lessons disappear after one task | Proven lessons can inform later work |
| Instructions keep growing forever | Repeated objective lessons can become tests, static rules or other deterministic checks |
| Your workflow becomes tied to one model vendor | The workflow stays local and provider-independent |

The chat can disappear; the task should not. The goal is not maximum automation.
The goal is **reliable agent work with less reconstruction, less hidden state, and
better evidence**.

## Install

```bash
composer require --dev voku/agent-loop
vendor/bin/agent-loop help
```

Requirements: PHP 8.3+ and Composer. If PHP or Composer is not installed on the
host, the [Docker setup](docs/docker.md) provides the `agent-loop` runtime and
mounts the project being worked on.

## Start a repository

Create the repository-local workflow scaffold:

```bash
vendor/bin/agent-loop init scaffold
```

Or create the tutorial board and task, then run the two commands against it:

```bash
vendor/bin/agent-loop init scaffold --demo
vendor/bin/agent-loop board card show DEMO-1
vendor/bin/agent-loop enter DEMO-1 --format=json
```

On a task with no Contract yet, `enter` does not let the agent start editing. It
returns a planning step instead. Abridged from the observed run (task `EMAIL-1`)
in the walkthrough:

| Step | Exit | `next_action_kind` | `next_action` |
| --- | --- | --- | --- |
| `enter` (no Contract) | 1 | `command_template` | `agent-loop workflow plan EMAIL-1 --by <actor> …` |
| `workflow plan` | 0 | `decision_required` | `agent-loop workflow approve EMAIL-1 --revision 1 --by <named-actor>` |
| `workflow approve` (human decision) | 0 | — | `vendor/bin/agent-loop enter EMAIL-1` |
| `enter` (approved) | 0 | `command` | `agent-loop pipeline status EMAIL-1 --format=json` |

Then follow [Your first governed task](docs/quick-start.md): one real bug taken
from `composer require` to a complete governed Run, with every observed exit code
and returned step.

## How it works

```text
You have work to do
        |
        v
+------------------+
|    Agent Loop    |
|                  |
| keeps the task,  |
| context and      |
| evidence coherent|
+--------+---------+
         |
         v
+------------------+
|   Coding agent   |
|                  |
| understands,     |
| changes, tests   |
+--------+---------+
         |
         v
+------------------+
|  Prove the work  |
|                  |
| tests · analysis |
| review · evidence|
+--------+---------+
         |
    +----+----+
    |         |
 not done    done
    |         |
    +-- retry |
              v
       keep useful lessons
              |
              v
       better future work
```

Agent Loop does not replace the coding agent or your normal engineering tools. It
keeps the work around them durable: what was requested, what is allowed, what
context matters, what has been tried, and what evidence is needed before the task
is done.

- **The task survives the chat.** Approved task intent and workflow state live
  outside the conversation. A later agent resumes from current repository
  evidence, not from a summary of what somebody remembers.
- **Less context, but better context.** `agent-map` locates the relevant PHP
  structure and `agent-recall-compiler` assembles task-specific context and prior
  knowledge, so the agent reads what it needs instead of the whole repository.
- **Evidence beats confidence.** Tests, static analysis, review artifacts, exact
  diffs and recorded owner state are the evidence. An agent sounding certain is
  not a validation strategy.
- **Experience can improve later work.** `agent-learning` records evidence-backed
  observations and precedent. Repeated objective lessons can become tests, PHPStan
  rules, fixers, typed APIs or other deterministic checks, and the obsolete prompt
  instruction can then disappear instead of accumulating forever.
- **Engineering judgment stays engineering judgment.** `agent-loop` governs
  workflow authority and evidence. It does not turn every task into “make the
  smallest diff”: a surgical fix stays surgical, and a broader feature or ownership
  correction can use the coherent solution the task requires.

Besides `enter` / `finish`, a few convenience front doors sit on the same
authority: `quick` (bounded surgical micro-task), `repair` (follow-up to a
recorded validation failure) and `pipeline` (drive an approved multi-stage
execution profile). See the [workflow index](docs/workflow/README.md) for when to
use which.

## Coding-host integration

Package-owned skills and roles can be projected from the installed Composer
package into supported coding hosts, without downloading remote agent code:

```bash
vendor/bin/agent-loop init install-assets --agent=all --dry-run
vendor/bin/agent-loop init install-assets --agent=all
vendor/bin/agent-loop init host-status --format=json
```

`install-assets --dry-run` shows the exact managed asset changes the current
project would receive without writing them. Portable assets are available for
Codex, Claude Code, OpenCode, Copilot, Gemini CLI, Antigravity, and Cursor.

Cursor projects the shared `AGENTS.md` router plus native `.cursor/skills` and
`.cursor/agents` assets. Its repository shell authority policy uses a native
`.cursor/hooks.json` `beforeShellExecution` guard with `failClosed: true`;
unrelated project hooks are preserved. Cursor CLI policy and MCP authority
coverage are separate and unclaimed. Cursor runtime auto-detection and live
hook/read-only enforcement remain unverified, so use explicit `--agent=cursor`
selection.

Host-specific capabilities and limitations stay explicit in
[Agent assets and host integration](docs/reference/agent-assets.md).

## Useful commands

```bash
vendor/bin/agent-loop help
vendor/bin/agent-loop init doctor
vendor/bin/agent-loop init host-status --format=json
vendor/bin/agent-loop workflow status ABC-123 --format=json
vendor/bin/agent-loop map query SomeClass
vendor/bin/agent-loop verify --task-id=ABC-123
```

The CLI is the executable reference. Specialist commands remain available when
the current task needs them; their existence does not make them mandatory
workflow phases.

## Capture a human Finding

Developers, product owners, and testers can record a plain evidence-backed
observation without creating a Session or shaping Learning storage JSON:

```bash
vendor/bin/agent-loop learn capture \
  --task TEAM-123 \
  --by product-owner \
  --observation 'The expected approval step is not visible to a new contributor.' \
  --hypothesis 'Making that step explicit will prevent incomplete requests.' \
  --evidence 'Observed during a representative acceptance walkthrough.'
```

The command returns an owner-created `candidate` Finding with
`validation_status=unverified`. It is not active guidance and cannot be
promoted directly. A named reviewer must first record a conclusion through the
Learning owner:

```bash
vendor/bin/agent-loop learn finding-transition finding.2026-09-19.abc123 validated \
  --by reviewer \
  --conclusion 'The observation is reproducible and ready for Learning triage.'
```

Only that explicit validation makes the Finding eligible for the existing
classification, Dream, and proposal review paths; none of those paths promote
guidance automatically.

## CLI namespaces

The stable command families are kept intentionally concise here; use
`vendor/bin/agent-loop help` or `<namespace> help` for the executable details.

```text
edit          governed edit preparation and execution
board         Git-native work items
session       temporary working memory and validation evidence
map           repository structure and code navigation
recall        bounded task context and outcome logging
learn         findings, proposals, constraints and learning history
verify        cross-package consistency checks
workflow      durable governed workflow orchestration
board:verify  board-only consistency checks
memory        MEMORY.md validation and review
review        deterministic review helpers
init          repository setup and managed agent assets
```

## Boundaries

`agent-loop` deliberately does **not**:

- call an LLM by itself;
- auto-commit, auto-push, or auto-merge;
- silently invent human approval or risk acceptance;
- replace tests, PHPStan, code review, or repository-native tools;
- treat generated Map output as source evidence;
- turn every observation into durable memory;
- make hooks a correctness or security boundary;
- require one particular coding-agent provider.

The workflow is local-first and auditable through files, Git, and executable
owner contracts.

## Documentation

Start here:

- [Your first governed task](docs/quick-start.md)
- [Human authority: what needs your decision](docs/workflow/humans.md)
- [Coding-agent field guide](docs/workflow/ai.md)
- [Workflow index](docs/workflow/README.md) and [documentation index](docs/README.md)
- [Cross-package lifecycle and ownership](docs/workflow/lifecycle.md)
- [Agent assets and host integration](docs/reference/agent-assets.md)
- [Git hooks: where the commit rules live](docs/reference/git-hooks.md)
- [TypeScript/JavaScript (non-PHP) projects](docs/reference/non-php-projects.md)
- [Docker setup](docs/docker.md)
- [Learning and durable-memory boundary](docs/workflow/learning-boundary.md)
- [Pre-1.0 compatibility and durable-state contract](docs/compatibility.md)

For contributors and deeper design evidence:

- [Real-issue acceptance model](docs/dogfood/real-issue-acceptance.md)
- [First-party discipline dogfood](docs/dogfood/2026-08-07-first-party-discipline.md)
- [Third-party mechanism mapping and notices](docs/reference/third-party-notices.md)

## Part of the Agent Loop toolchain

Each package owns one concern and can be used on its own. [`voku/agent-loop`](https://github.com/voku/agent-loop) composes them into one governed workflow.

| Package | Owns |
| --- | --- |
| **[agent-loop](https://github.com/voku/agent-loop)** | Task Contracts, lifecycle, next actions, validation and review gates |
| [agent-kanban](https://github.com/voku/agent-kanban) | Git-native Markdown board and card semantics |
| [agent-session](https://github.com/voku/agent-session) | Per-task working memory, decisions and checkpoints |
| [agent-map](https://github.com/voku/agent-map) | Read-only repository symbol maps and typed edit plans |
| [agent-edit](https://github.com/voku/agent-edit) | Transactional, verified application of edit plans |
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
observed.

### Find the right file

The workflow command is the public entry point; the implementation is divided by
ownership. Start at the narrowest relevant file or directory rather than
reconstructing lifecycle policy from package internals.

| When you need to... | Start here |
| --- | --- |
| Understand what `enter` and `finish` may request | [Lifecycle contract](docs/workflow/lifecycle.md) and [`src/Workflow/`](src/Workflow/) |
| Trace CLI dispatch and host-facing responses | [`src/Cli/`](src/Cli/) and [`src/Workflow/`](src/Workflow/) |
| Inspect execution/candidate evidence boundaries | [`src/Execution/`](src/Execution/) and [Runner boundary](docs/execution-runner-boundary.md) |
| Change host asset setup and projection | [`src/Init/`](src/Init/), [`resources/`](resources/) and [Agent assets](docs/reference/agent-assets.md) |
| Check what belongs to Recall, Session and Learning | [Learning boundary](docs/workflow/learning-boundary.md) and the [toolchain table](#part-of-the-agent-loop-toolchain) |
| Verify a proposed change | [`tests/`](tests/), [`composer.json`](composer.json) and the commands above |

The source files are implementation detail, not an alternative workflow API.
For a governed task, follow the current `next_action_kind` and `next_action`
returned by `enter` or `finish`; do not infer approval from a passing test.

Repository-specific rules for contributors and agents live in [AGENTS.md](AGENTS.md).

## License

MIT. See [LICENSE](LICENSE).
