# CLI overview

The CLI is the executable reference: `vendor/bin/agent-loop help` and
`vendor/bin/agent-loop <namespace> help` print the live command details. This page
collects the command overview that used to live in the top-level
[README](../README.md). The day-to-day workflow stays two commands, `enter` and
`finish`; see [Your first governed task](quick-start.md).

## Useful commands

```bash
vendor/bin/agent-loop help
vendor/bin/agent-loop --version
vendor/bin/agent-loop setup doctor
vendor/bin/agent-loop setup migrate --check
vendor/bin/agent-loop setup host-status --format=json
vendor/bin/agent-loop workflow status ABC-123 --format=json
vendor/bin/agent-loop map query SomeClass
vendor/bin/agent-loop verify --task-id=ABC-123
```

The CLI is the executable reference. Specialist commands remain available when
the current task needs them; their existence does not make them mandatory
workflow phases.

## CLI namespaces

The stable command families are kept intentionally concise; use
`vendor/bin/agent-loop help` or `<namespace> help` for the executable details.
The same list is in the README, where `CliSurfaceContractTest` keeps it in
lockstep with the executable help.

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
`repair`, `pipeline`, `line-notes`, `analyzers`, `commands`, and `help`. The day-to-day pair remains
`enter` and `finish`; `quick` is the bounded one-fix path. Use
`vendor/bin/agent-loop enter --help` or `vendor/bin/agent-loop finish --help`
for the executable details.

## Capture a human Finding

Developers, product owners, and testers can record a plain evidence-backed
observation without creating a Session or shaping Learning storage JSON:

```bash
vendor/bin/agent-loop learn capture \
  --task TEAM-123 \
  --by product-owner \
  --observation 'The expected approval step is not visible to a new contributor.' \
  --hypothesis 'Making that step explicit will prevent incomplete requests.' \
  --evidence 'Observed during a representative acceptance walkthrough.' \
  --scope src/Approval
```

`--scope` (repeatable) names the files or directories the lesson is about. Later
tasks get the Finding only when they change something there; without a scope no
task gets it. The command that a complete `finish` prints names the files of the
task, without the CHANGELOG; change them to where the lesson applies.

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
guidance automatically. See the
[Learning and durable-memory boundary](workflow/learning-boundary.md).
