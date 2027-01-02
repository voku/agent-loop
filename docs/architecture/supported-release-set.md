# Supported `agent-*` release set

Status: current clean-consumer compatibility evidence  
Recorded: 2026-08-06  
Updated: 2026-12-13 (the current declared boundary links to `composer.json` instead of copying it, #1764)

## Purpose

Composer constraints describe which versions may resolve. They do not prove that
a concrete installed package set works together through the complete lifecycle.

This document records exercised release sets. The machine-readable
clean-consumer gate is authoritative for each run; this page is its human
projection. The current declared boundary is `composer.json` itself, which this
page links to instead of copying.

## Portable engineering skills consumer

`voku/agent-loop` now requires `voku/agent-skills` and projects the skills its
guidance references by default (`FirstPartyPackageCatalog::AGENT_SKILLS_EXPORTS`,
#1423). The rest of the catalog is opt-in through the setup wizard (`init.json`
`agent_skills`). The clean consumer requests the exact stable skills version in
[Loop's lockfile](../../composer.lock) from Packagist. The gate checks the
independently resolved commit against that lock and rejects path packages.
Other consumer dependencies still resolve through Composer. The evidence
below predates required skills.

The installed release-set dogfood now resolves optional `voku/agent-skills`
through Packagist as a real stable package. The consumer configures
`vendor/voku/agent-skills/skills` through the existing `extra_skills_roots`
setting and projects it with the normal `setup install-assets --agent=all`
command. The exercised package is `v0.1.0`, source reference
`4c27d9c12737c603db7ec600bcf2b2fac9711271`. The run records the resolved
Composer lock and projected skill artifact. This proves package resolution and
asset projection for that consumer; it does not prove host discovery, skill
consumption, behavioral compliance, or engineering benefit.

## Current declared boundary

The `voku/agent-*` constraints that `dev-main` declares are the `require` entries
of [`composer.json`](../../composer.json), and its branch alias is
`extra.branch-alias.dev-main` there. They are not copied into this page, so a
dependency bump does not change it.

Constraints describe which versions may resolve, not a tested set. The
exercised release sets below are historical evidence: do not rewrite them
because the development constraint moved.

## 0.19.0 exercised release set

Composer resolved these released first-party dependencies through normal package resolution:

| Package | Exercised release | Declared constraint | Status |
| --- | ---: | --- | --- |
| `voku/agent-kanban` | `0.4.0` | `^0.4.0` | supported |
| `voku/agent-learning` | `0.16.0` | `^0.16.0` | supported |
| `voku/agent-map` | `0.10.0` | `^0.10.0` | supported |
| `voku/agent-recall-compiler` | `0.15.0` | `^0.15.0` | supported |
| `voku/agent-session` | `0.7.0` | `^0.7.0` | supported |
| `voku/agent-loop-runner` | `0.1.0` | `^0.1.0` | supported |

The release-set report used schema `2.0` and recorded `result=passed`. The only
candidate package was `agent-loop` itself from the PR checkout; the dependencies
above were released packages, not sibling/path candidates. The same candidate
also passed PHP 8.3/8.4/8.5 CI, diagnostics, governed execution-contract and
self-shape dogfood, prompt-primitives dogfood, and the installed rename/removal
lifecycles.

Release evidence:

- PR #273 source candidate: `83cf35a6041f5bbd7567a3c2c789ca15a55d7577`;
- merged owner commit: `fefe858055059251f4ceb891d50096af41958eda`;
- release content target: `c4f9d28cc1518310e80cd87be5cfae2a5c9f0cf6`;
- release marker commit: `5c3d34f2bdeef6f95f1efabd8c481d92a430a4b9`;
- release tag: `0.17.1`;
- CI workflow run: `32663193607`;
- release-set artifact: `9499313173`.

Compatible dependency patches may appear later. They do not silently replace
this pinned evidence; project documentation moves only when a replacement run is
recorded explicitly.

## Installation modes

### Released baseline

Install the supported released versions through normal Composer resolution. This
is the public compatibility proof.

### Candidate package under test

For an integration-affecting change, replace only the candidate package with an
explicit path/VCS candidate while keeping the remaining packages on released
versions. Record the exact candidate commit and every resolved dependency.

The fixture must prevent a candidate checkout's nested `vendor/` from winning
over the consumer project's autoloader.

### Coordinated candidate set

Use only when a contract change intentionally requires coordinated updates in
more than one package. Record every candidate source and commit SHA. This mode
must not become the default escape hatch when independently released versions
fail.

## Capability ownership

| Capability category | Owning package | Required boundary |
| --- | --- | --- |
| board typed API/reference schema | `agent-kanban` | joined board/card status without parsing Markdown |
| Session/approval/validation evidence | `agent-session` | bind working memory to the authoritative Run/Contract identity |
| semantic map and refactoring/removal plans | `agent-map` | read-only typed evidence; mutation remains outside Map |
| Recall compilation and verification-plan evidence | `agent-recall-compiler` | bounded selected guidance with deterministic provenance |
| Learning events/findings/proposals | `agent-learning` | durable evidence-backed learning owned outside Session |
| deterministic plan validation, transactional apply and receipt verification | `agent-edit` | executes already-produced Map plans through a public engine; it never authorizes mutation and does not know Loop. Loop does not require it: a project that uses `agent-loop edit` installs it, and the standalone archive holds it |
| governed lifecycle and mutation authority | `agent-loop` | only Loop accepts governed transitions; `edit refactor` is a governance facade (execution-contract gate, task/bundle paths, workflow evidence) over `agent-edit` |
| optional external process execution | `agent-loop-runner` | downstream consumer of released typed `agent-loop` execution APIs only |

`agent-loop-runner` is released at `0.1.0` and consumed as a stable dependency
by downstream applications such as `voku/agent-ui` (`^0.1.0`), closing the
ecosystem release graph without requiring VCS fallback or `dev-main` pins.

## Required clean-consumer environment

The compatibility gate must use:

- PHP 8.3 or newer;
- Composer 2;
- a deterministic Git fixture;
- no sibling `agent-*` checkout on the dependency autoload path, except an
  explicitly declared candidate package under test;
- no nested package `vendor/` winning over the consumer autoloader;
- local-only lifecycle execution with no required external model/API;
- exact resolved package identities recorded in the report.

Optional retrieval capabilities such as sqlite-vec must be reported explicitly
and must not silently become correctness prerequisites.

## Supported versus untested

Use these terms precisely:

- **supported**: package constraints allow the set and the clean-consumer
  release-set gate passed for that concrete set;
- **compatible by contract**: capability/schema ranges indicate compatibility,
  but the exact set has not been exercised;
- **untested**: neither an executed gate nor a declared compatible capability
  range proves the set.

“Composer installed it” does not itself mean “the lifecycle works.” Dependency
solvers remain tragically uninterested in epistemology.

## Downstream check against agent-ui

The release-set gate installs assets into a clean consumer, so it cannot see a
consumer that commits the managed projections and tests them for drift.
`voku/agent-ui` does both. Its `ManagedSkillProjectionTest` failed on a fresh
resolution after 0.21.11, because that release changed `agent-loop-task-start`
and added the default `voku/agent-skills` exports (agent-ui#236). The gate had
passed, and the 0.21.11 changelog only recorded that agent-ui can install the
release.

The report-only workflow `.github/workflows/downstream-agent-ui-projection.yml`
covers that gap. It runs on the pull request of a release, and on one that
changes the workflow. It installs the candidate into agent-ui `main` and runs that
test. When the test fails, the workflow writes a warning and the planned asset
changes to the job summary. The release then needs an agent-ui follow-up that
raises its agent-loop floor and runs `setup install-assets`.

agent-ui also calls internal PHP classes of agent-loop (see
[PHP classes are internal](../compatibility.md#php-classes-are-internal)). The
same workflow therefore runs agent-ui's PHPStan and the rest of its PHPUnit suite
against the candidate. When one of them fails, it writes a warning and the output
to the job summary. The change then ships in a minor release, and agent-ui
follows.

The workflow cannot block: agent-ui can only adapt to a released version.

## Historical evidence

The 2026-08-06 0.12-era baseline established the first clean-consumer proof. The
0.17.0 release candidate then proved the external execution protocol and the
expanded fixed-contract refactor/removal consumers. Those runs remain historical
evidence, while the pinned run above remains the last recorded released-set
projection until a replacement run is accepted.

## Update rule

Update this page when:

- an owning package changes an integration artifact or capability schema;
- the release-set gate establishes replacement pinned evidence worth projecting;
- a previously supported combination fails for a non-fixture reason;
- a new first-party package, such as `agent-loop-runner`, graduates into the
  released clean-consumer set.

Every claimed supported set must remain traceable to machine-readable gate
evidence and exact Git/release identities.
