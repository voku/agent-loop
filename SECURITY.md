# Security policy

## Reporting a vulnerability

Please open a private security advisory on GitHub or contact the maintainer
directly at lars@moelleken.org rather than filing a public issue if the
report includes vulnerability or exploit details.

## What this package does to stay safe by default

- **Task and Session Isolation**: Session IDs and names are validated to prevent
  path traversal or accidental cross-session overwriting.
- **Volatile Working Memory Boundary**: Working memory stays scoped to active
  tasks and is safely pruneable, preventing ephemeral scratch state from
  leaking into durable system memory.
- **File Integrity and Locking**: Checkpoints and decision records are
  committed with atomicity and error isolation.
- **Contextual Exceptions**: No error suppression (`@`); all failures produce
  actionable, non-leaking exceptions.

## What it cannot protect against

agent-loop is not a sandbox. It runs with the same rights as the agent, so it
catches mistakes and skipped steps, not an agent that sets out to cheat.

Tested with 0.23.1, on a change that breaks the project's own check:

| What the agent does | Result |
| --- | --- |
| Leaves the check alone | Stopped: the check fails |
| Weakens the check, during the task, in a file outside the approved scope | Stopped: the check runs on a clean copy that holds the original file, and `quick` refuses the change |
| Edits only the approved Contract afterwards | Stopped: the Contract no longer matches the Run |
| Edits the recorded results of the check | **Not stopped.** The records in `.agent-loop/` are ordinary files, and an agent that edits all matching ones turns a failed check into a passed one |
| Weakens the check before it starts a `quick` task | **Not stopped.** `quick` takes the files as it finds them and compares only what changes later |
| Weakens the check in a file inside the approved scope, such as a script in `composer.json` | **Not stopped.** The check passes; only a reviewer or you can see it in the diff |
| Changes an installed tool in an ignored folder, such as `vendor/` | **Not stopped** when the check runs in the project folder |
| Reviews its own work under another context ID, or approves with your name | **Not stopped.** IDs and names say who claims to act; nothing checks them |

For a boundary that holds against such an agent, use something it cannot
change:

- Protect the main branch and require your CI checks before a merge.
- Do not give the agent the right to merge, or admin rights on the repository.
- Look closely at changes to files that define checks: Composer scripts,
  PHPStan and PHPUnit configuration, and CI workflows.

[Human authority](docs/workflow/humans.md#delegated-contract-approval) lists
what agent-loop does not enforce for approvals.

## Supported versions

Only the newest version gets fixes, security fixes included. Fixes are not
backported to older versions.

- Until 1.0: the newest release.
- From 1.0 on: the newest 1.x release.

To get a fix, update. [Compatibility](docs/compatibility.md) says what an
update within 1.x does not break.
