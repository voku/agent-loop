# 0002: Every uncommitted line of a file counts towards the limit of `quick`

Status: proposed. It is accepted when a maintainer merges it.

## Context

A fix with `quick` closes without a review, so it may change at most 60 lines. A file can already have uncommitted lines when the task starts. They count too. With 63 lines of unfinished work in the file, `finish` refused a one-line fix and told the agent to undo lines, which meant the work of the developer.

The obvious repair is to count only what changed since the start. We built and tried that before we decided against it:

| What we tried | What happened |
| --- | --- |
| Count from the content that the file had when the task started | An agent that edits first and runs `quick` afterwards has no limit any more. |
| The same, but also count lines that belong to another open task | A fix refused for 200 lines passed after its task was retired and `quick` ran again. |

agent-loop cannot tell who wrote an uncommitted line. Every way to leave lines out is therefore also a way around the limit.

## Decision

- All uncommitted lines of a file in the scope count, whoever wrote them. The one exception is a changelog, whose earlier entries are left out up to the number of lines it has changed now.
- `quick` says at the start how many lines are already there and how many of the 60 are left.
- `finish` never asks to undo lines that were there before. The way out is a commit by the developer and a new task.

## Why this is an ADR and not only a test

`QuickDefaultValidationTest` fails when earlier lines stop counting. It cannot say that this is on purpose, and the number looks like a mistake to anyone who meets it for the first time. Without the reason, the next repair is the one we already rejected, together with a changed test.

## Consequences

- A developer with much unfinished work in a file has to commit it before `quick` can fix something there.
- A change that leaves lines out needs proof of who wrote them, not only of when they appeared.

The rule is `ArchitectureRules::EveryUncommittedLineCounts` in `tools/Context/ArchitectureRules.php`. `#[Rule]` links it to the code that counts.
