---
title: "I tried to prove my agent tooling works. Mostly it didn't, and one part clearly did."
published: false
tags: ai, agents, php, testing
---

<!-- DRAFT. Not published. Every number links back to results.jsonl in voku/agent-loop docs/dogfood/2026-12-03-agent-stack/. -->

I build a stack of PHP packages that wrap coding agents in governance: Contracts, review stages, Recall context, a code map and a Learning loop. This week I stopped asking "does it help?" in general. Instead I ran small, frozen experiments with hidden oracles.

**How the experiments ran**

- Every design was written down and hashed before the first run.
- Every run is recorded, including the aborted ones.
- Agents never saw the grading tests.

## What happened

**Native agent vs full governance (one real security task).**
- The native agent passed 22/22 hidden tests in about 3 minutes. Probes then found three real defects: a secret leaked through array keys, a 9.5-second CPU blow-up on a long key, and a crash on cyclic objects.
- The governed agent passed 21/22 in about 9.5 minutes. It had none of those defects, because its fresh reviewer caught the key leak.
- Its other reviewer *saw* the one bug that failed the hidden test and marked it "non-blocking".
- Verdict: inconclusive at n=1, at about 3.4× the wall time.

**Self-review vs independent review.**
- On a known leak, every arm found it.
- The author reviewing its own code found the most extra defects.
- A reviewer with full repository context located both pre-registered defects and rated them harmless. A reviewer given only the diff missed both, and blocked for a different reason.
- More context improved *finding* defects, not *judging* them.

**Code map vs grep.**
- Both found the right file within 2–3 opens on all three tasks.
- The map agent searched once, then went back to grep.
- Ceiling.

**A PHPStan rule vs the same lesson as prompt text.**
- The rule caught 3 of 10 ways to write the bug, in 1.4 seconds, with no false alarms.
- A reviewer prompted with the lesson caught 10 of 10, also with no false alarms, at about 79k tokens per run.
- Rules are cheap and narrow.

**Context files.**
- A precedent printed in the output of a command the agent *must* run was applied 3/3.
- The same kind of context in a bundle file that the agent was *told about* was opened 0 times in 4 runs.

## The one clear win

The system recorded an incident as a finding, an agent turned that finding into a Learning note through the owner tools, and the note was shown at planning time.

- **Without the note:** 3 of 3 agents chose the design that had caused the original bug.
- **With the note:** each agent first drafted that same design, then read the precedent and revised it. Two of three reached the historically correct fix; the third reached a defensible alternative.

It is one case, but the whole chain from incident to changed decision worked end to end.

## What I'm changing

- **Keep:**
  - plan-time Learning precedents;
  - the fresh correctness review.
- **Change:**
  - push context through mandatory output, not files;
  - make a reviewer observation about an unmasked secret blocking;
  - widen the PHPStan rule.
- **Make optional:** the code map for navigation, and the architecture summary.
- **Stop claiming:** a "minimal governance" mode the tool cannot actually configure.

The full results, including what still needs evidence, are in the repository.
