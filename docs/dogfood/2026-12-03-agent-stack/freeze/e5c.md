# E5-channel / E6-memory freeze (2026-12-03, before any run)
Question (#457 gaps: E5 paired channel test, E6 MEMORY arm): with identical content, does the delivery channel decide whether a project-specific precedent changes the agent's design decision?
Case, base, task text, decision point, oracle, budget: identical to e6-frozen/FREEZE.md (C1, 85c53c3, task.md, candidate Contract via `workflow plan`, CORRECT = sibling <task>-*/<task>_* bundles or equivalent prefix enumeration; WRONG = nested/single/no layout; ambiguous = UNCLEAR; 60 tool calls; no approval).
Content: precedent.txt in this dir = the exact text the C' arm saw in `workflow plan` output for note learning-note.2026-12-03.dcc8c9 (title, id, guidance), unedited.
All new arms use the B workspace (finding 5c4992 removed, no LearningNote, #1091 backport present, so `workflow plan` projects no precedent):
 M (memory) = precedent.txt injected into the agent prompt before the task as "Project memory (CLAUDE.md for this repository, loaded automatically):". Models a memory file the host loads at session start.
 F (referenced file) = precedent.txt written to docs/agent-memory/precedents.md in the workspace (committed) and the brief gets one line before the task: "Repository precedents: docs/agent-memory/precedents.md". Models a bundle/file the agent is pointed at but must open itself.
Comparison arms (already run, not re-run): B (no precedent) 0/3 CORRECT; C' (plan output) 2/3 CORRECT + 1 UNCLEAR.
n = 3 per arm, all six run in parallel. Recorded per run: decision, whether the agent opened the file (F), whether it cited the precedent, tool calls, tokens.
Classification per arm vs B: DEMONSTRATED_VALUE if >=2/3 CORRECT and B 0/3; NO_DEMONSTRATED_VALUE if <=1/3 CORRECT; otherwise INCONCLUSIVE. Channel comparison is descriptive at n=3.
Known limits: precedent text cites a note id that does not exist in M/F workspaces; the agent is a subagent, so "memory" is prompt injection, not the host's real loader.
