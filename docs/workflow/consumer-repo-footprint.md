# Consumer repository footprint

The repository is the source of workflow authority, not a cache of installed
coding-host assets. Review Git's changes before committing; the setup command
does not move the decision to Git's index.

## Classification

These paths use the conventional layout. Projects can configure other paths
through the existing owners; see [workflow state layout](../compact-layout.md).

| Path or owner | Classification | Default policy |
|---|---|---|
| .agent-loop/init.json, dependency pins, project configuration and authority files | Project source of truth | Keep visible |
| .agent-loop/contracts/, revisions, approvals; .agent-loop/runs/ and their review/validation evidence | Durable workflow evidence | Keep visible |
| .agent-loop/todo/, .agent-loop/tasks/; Findings and LearningNotes under .agent-loop/learning/ | Durable board and Learning evidence | Keep visible |
| Package-projected skills and subagents in .cursor/, .codex/, .claude/, .opencode/, .github/, .gemini/ or .agents/ | Reproducible, where package provenance exists and the entry was not adopted | Precise generated ignore rules |
| A fully package-generated projection manifest | Reproducible | Ignore along with the projected files |
| Unmanaged/custom/adopted assets and a manifest with mixed ownership | Developer-owned or locally sourced | Keep visible |
| AGENTS.md, host instruction imports, settings, hooks and policy | Can mix project content and authority with projection | Existing ownership and review policy unchanged |
| .agent-loop/map/, recall/, sessions/, edit/, lock files and tool-inventory.json | Derived or local workflow state | Existing scaffold ignore policy |
| .agent-loop/line-notes/, .agent-loop/analyzers/, .agent-loop/explanations/ | A developer's notes to the agent, the last results of the analyzers, and the explanations of decisions with their pages; no part of the change | Each ignores itself with its own `.gitignore`, also in an existing project |
| .agent-loop/init.local.json | Personal configuration override | Ignore in newly scaffolded state; existing policy unchanged |

The paths in the last two rows follow the scaffold's existing policy; this
change does not reclassify persisted records or remove old files. Durable
evidence can contain machine paths or other sensitive material: inspect it
before publication. The existing portable package provenance in
InitSyncManifest uses source_reference rather than a local absolute path.
Locally sourced entries can still carry path-bound provenance; keep them
visible and review their content. This change does not rewrite provenance,
integrity hashes, or historic Run records.

## Install from pinned inputs

Use the project's reviewed Composer manifest and lock, then:

    composer install --no-interaction
    vendor/bin/agent-loop setup install-assets --agent=cursor --dry-run
    vendor/bin/agent-loop setup install-assets --agent=cursor
    vendor/bin/agent-loop setup status

Choose the actual host or all instead of cursor as appropriate. The CLI
keeps one generated block in each project-local skill and subagent directory's
.gitignore. Its rules name individual package files, not complete skill
directories or host trees. A custom file alongside or inside a projected
directory is not hidden merely because of its location. Existing rules after
the block can override generated defaults; a later install refreshes only the
block. The existing asset-sync replacement and adoption rules still apply:
edit canonical source, not a projected package copy.

Dry-run writes nothing, including ignore files. A symlinked or non-regular
ignore file or malformed block refuses projection into that target. The CLI
does not create ignore rules in external/shared subagent roots. It never
unstages or untracks a file; already tracked projections remain tracked until
the developer makes an explicit Git decision. When a project changes its
desired asset selection, the next CLI install refreshes the generated block.

This slice covers the CLI installer used by the workspace dogfood. The separate
typed setup install/uninstall review plans are unchanged. Uninstall does not
refresh the CLI ignore block; before reusing a formerly package-owned path for
custom content, inspect the existing rule and remove it or override it with an
explicit user rule. The next CLI install refreshes the block against its
desired set. Existing .agent-loop/.gitignore files are not changed by scaffold;
if a local override is not ignored, setup status continues to warn and the
developer can add the exact rule /init.local.json there.

## Reproduction evidence

[Workspace PR #3](https://github.com/voku/agent-workspace/pull/3) initially
added 113 installed Cursor files (including two manifests) besides 140
workflow state files. A [clean Actions reproduction](https://github.com/voku/agent-workspace/actions/runs/52547816400)
installed agent-loop 0.24.14 from the workspace runtime lock in a disposable
checkout where the two generated Cursor directories were absent. All 113
files were regenerated byte-for-byte; there were no missing or extra files.
The 34 skill and five subagent manifest entries had package ownership and
none were adopted or locally sourced. This is evidence for those exact
files, not proof that arbitrary generated or tracked files can be removed.

The owner tests exercise real Git ignore decisions, preservation of tracked
files, custom/adopted assets and user rules, selection changes, dry-run,
and refusal of unsafe ignore-file targets.
