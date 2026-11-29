# Concepts: why and how Agent Loop works

This page holds the product explanation that used to live in the top-level
[README](../README.md). For the concrete walkthrough, read
[Your first governed task](quick-start.md); for exact lifecycle ownership, read the
[lifecycle contract](workflow/lifecycle.md).

Coding agents are already good at changing code. The harder part is everything
around the change: remembering what was agreed, staying inside the agreed scope,
giving the agent the context it needs, proving the result, and carrying useful
lessons into the next task. `voku/agent-loop` is a local PHP CLI that adds that
workflow around the coding agent you already use (Codex, Claude Code, OpenCode,
Copilot, Gemini CLI, Antigravity, Cursor).

The flagship of the [Agent Loop toolchain](../README.md#part-of-the-agent-loop-toolchain): it owns
Task Contracts, lifecycle, next actions, validation and review gates, and composes
the narrower packages into one governed workflow.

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
execution profile). See the [workflow index](workflow/README.md) for when to
use which.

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

You do not need to understand every package to use Agent Loop; each kind of
information has one clear owner instead of one framework quietly owning
everything. [`agent-loop-runner`](https://github.com/voku/agent-loop-runner) is a
separate, optional execution plane for isolated coding-host runs.
