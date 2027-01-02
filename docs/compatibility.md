# Compatibility and durable-state contract

This document defines the compatibility boundary that `voku/agent-loop` carries
into 1.0. It classifies contracts by semantic ownership and consumer use, not by
PHP visibility or filesystem location.

It is deliberately narrower than "every public class is stable" and stronger
than "0.x means nothing is supported".

## What 1.0 promises

A consumer may rely on these surfaces:

- the documented commands, their documented machine-readable JSON output and
  their exit codes, except the commands named below;
- the documented settings in `.agent-loop/init.json`;
- the durable state in the table below: a newer version reads it, migrates it or
  refuses it with an explicit error.

Breaking one of them requires an explicit release note and, where persisted
durable state is affected, an owner-controlled migration/read/refusal path.

From 1.0 on, an update within 1.x does not break the documented commands, their
documented JSON output, their exit codes or the documented settings. Such a
change waits for 2.0.

Not part of the promise: `board`, `learn`, `recall`, `session`, `map`, `review`
and `edit`. They may change in any 1.x release, with a release note. The first
six show the output of packages that are still 0.x, and `edit` is not frozen
yet.

Human CLI prose is never a sibling-package API. Private artifact filenames,
`ProjectLayout` paths below owner mount roots, repository tools, dogfood helpers
and orchestration internals are not part of the promise either.

## PHP classes are internal

No PHP class or method of `agent-loop` is part of the 1.0 promise, even when PHP
can autoload or call it. This covers services, value objects, CLI command
classes and stores alike.

Two first-party packages are known to use these internal classes:
`voku/agent-ui` and the optional `voku/agent-loop-runner`. They change together
with `agent-loop`:

- From 1.0 on, both require one minor version of `agent-loop`, for example
  `~1.0.0`, not `^1.0`.
- A change that breaks agent-ui's use of a class ships in a minor release, not
  in a patch release.
- The [downstream agent-ui workflow](architecture/supported-release-set.md#downstream-check-against-agent-ui)
  runs agent-ui's checks against the pull request of a release and warns about
  such a change before the tag.

Downstream packages keep their own application contracts. In particular,
`voku/agent-loop-runner` exposes `RunnerControlService`; Runner does not gain
authority over Loop merely because its control API is stable.

## State classes

| State | Owner | Compatibility class | Upgrade behavior |
| --- | --- | --- | --- |
| Contract revisions, approvals and supersession lineage | `agent-loop` | durable authority | remain readable/migratable or fail with an explicit unsupported-version error |
| Governed Run identity/binding | `agent-loop` | durable authority | preserve exact legal lineage; never replace silently with a fresh Run |
| Execution plan/stage acceptance, Attention and accepted submission identity | `agent-loop` | durable authority / exactly-once state | preserve or explicitly refuse; an upgrade must not cause an accepted stage to execute twice |
| Review/verification identity that participates in currentness decisions | semantic owner | durable evidence/authority binding | old implementation-bound evidence remains stale after upgrade |
| Session working state | `agent-session` | pruneable, resume-sensitive | may be pruned, but a still-bound Run must rehydrate/reopen the exact supported identity rather than inventing a replacement |
| Findings, Proposals, decisions, outcomes and LearningNotes | `agent-learning` | durable owner truth | Learning owns schema evolution, read compatibility, migration and refusal |
| Compiled Recall output, context explanation and `learning_precedent` facts | `agent-recall-compiler` | derived/regenerable | may be rebuilt from current owner truth; regeneration must be visible and must not become authority |
| Map indexes/search databases | `agent-map` | derived/regenerable | rebuild instead of migrating unless Map explicitly documents otherwise |
| Runner runtime journal needed for an in-flight attempt | `agent-loop-runner` | runner-private recovery state | preserve enough reconciliation identity to prevent duplicate execution/acceptance |
| Line notes in `line-notes/` | `agent-loop` | pruneable | a note this version cannot read is an explicit error, never an empty list |
| Analyzer results in `analyzers/` | `agent-loop` | derived/regenerable | run the analyzers again |
| Host/UI projections | projection owner | derived | regenerate from current owner state |

### LearningNote boundary

A `LearningNote` is durable `agent-learning` state. It has exact Finding lineage,
a versioned owner schema and owner-controlled currentness/retirement semantics.
It is not a Recall cache and Loop must never salvage it by reconstructing
`notes/**` paths.

A Recall `learning_precedent` is the opposite class: it is a derived,
non-authoritative compilation result whose provenance remains bound to the exact
Learning projection used by that compile.

## Unsupported versions

Unsupported durable state must fail closed and be machine-distinguishable from
"state absent". The semantic owner chooses one documented behavior:

1. read compatibility;
2. explicit migration;
3. explicit hard refusal.

A format that an owner no longer reads is migrated by that owner.
`agent-loop setup migrate` runs these migrations together, and
`enter`, `finish` and `quick` refuse to start while one is outstanding. Loop
migrates only its own files, the manifests of installed assets.

Silent reinterpretation, filename-based salvage in Loop, or dropping durable
state and creating replacement identities are not supported migration
strategies.

Derived state may be regenerated only when its owner classifies it as
regenerable. Rebuilding a Map or Recall artifact must never be presented as
preserving a durable authority record.

## Release and consumer proof

The compatibility contract is not proven by repository-local unit tests alone.
The final pre-1.0 line requires both:

1. a clean installed consumer that needs only the documented commands; and
2. the release-to-release continuation proof tracked by issue #328.

The upgrade proof must create meaningful persisted state with the previous
supported release, upgrade without sibling/path repositories or manual artifact
repair, and then either resume the same authoritative identities or observe an
explicit owner-controlled refusal.

At minimum that proof covers:

- a normal interrupted Run;
- a superseded Contract;
- a pruned Session;
- stale review/verification evidence;
- durable Learning history, including LearningNote state once it is part of the
  released supported set;
- Runner reconciliation once a tagged Runner participates in the supported
  release set.

## Internal surfaces remain removable

Cleanup may still delete or reshape internals. Before 1.0 that needs no
compatibility layer. When agent-ui or Runner uses the changed class, adapt that
package to the new release; do not keep the old class for it.

Do not add compatibility forwarding classes solely to preserve already-internal
implementation details.
