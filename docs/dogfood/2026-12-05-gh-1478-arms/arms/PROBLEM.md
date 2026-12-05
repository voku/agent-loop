# Problem statement (identical for arms A, B, C) — comparative dogfood for voku/agent-loop#1478

Start commit: 7bec8d089364514d5b68a5a895af2cc7dde046a4 (origin/main).

Today an approved Contract can be entered, resumed and finished although its linked board card
was dropped (archived with disposition `dropped`). Loop archives cards as COMPLETED on close but
never reads a dropped disposition, and an archived card is invisible to the lane synchronizer, so
work on a task nobody wants any more proceeds silently (issue #1478, "task validity").

Make Loop stop at a human decision instead of silently proceeding.

Acceptance criteria:
1. When the board card linked to the task (card id = task id) is archived with disposition
   `dropped`, `agent-loop enter` prepares no new Run and does not report mutation readiness; it
   routes to a human decision whose subject names the dropped disposition.
2. When the linked card is dropped after a Run was prepared, the next `enter` (resume) and `finish`
   do not report mutation readiness or completion and route to a human decision naming the dropped
   disposition.
3. A linked card id that is valid for the board but neither active nor archived (missing) routes
   to a human decision instead of silently proceeding. When the board has an external issue
   provider configured and it reports the linked issue as no longer active remotely, the same
   applies. Without a configured provider there is no network access and no change.
4. Active cards, tasks without a configured board, task ids that are not card ids, and cards
   archived as completed or without a disposition keep today's behaviour.
5. Card disposition and state are read only through agent-kanban's typed public API; Loop does not
   parse card Markdown or archive files. If agent-kanban lacks a needed typed API, stop and report
   instead of reconstructing it.
6. Regression tests cover each outcome; `composer ci` passes.

Non-goals: no mandatory GitHub/network dependency; no rule that upstream commits invalidate an
active Run; no change to agent-kanban; no change to #1031 or its protocol.
