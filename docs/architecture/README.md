# Architecture model (`agent-stack.c4`)

`agent-stack.c4` is a small [LikeC4](https://likec4.dev) model of the first-party `agent-*` packages: who owns what, and which package depends on which. It exists so that an agent explaining a decision can reuse verified package boundaries instead of reconstructing them for every diagram.

It is optional. Nothing in `agent-loop` loads, validates or depends on it: there is no PHP integration, no Composer or npm dependency, no CI gate and no workflow stage. Without Node.js or LikeC4 the file is still plain text an agent can read directly.

## What it is not

- Not a source of code facts. Symbols, callers and files come from `agent-map`.
- Not workflow authority. Contract, Run and decision state come from `agent-loop`.
- Not a replacement for the prose in this directory. `first-party-capability-matrix.md` stays the ownership contract; the model only makes its package boundaries reusable.

When the model and the repositories disagree, the repositories are right: report the discrepancy and fix the model.

## Views

| View | Shows |
|---|---|
| `index` | Every package and actor, with dependency direction |
| `workflow` | `agent-loop` and the semantic owners it composes during a governed task |

Both views are projections of the same model. Add a view when a recurring question needs one; do not add a second copy of an element or relationship.

## Using it

LikeC4 1.61.1 was used to check the model. The commands below download it on demand and change no file in this repository.

```bash
# Check the model
npx likec4@1.61.1 validate docs/architecture

# Browse the views interactively
npx likec4@1.61.1 start docs/architecture

# Machine-readable elements, relationships and views, without layout
npx likec4@1.61.1 export json --skip-layout -o <output-dir>/architecture.json docs/architecture
```

Write generated output outside the repository, or below `build/evidence/<task-id>/`.

## Diagrams for decision explanations

`likec4 gen mermaid` output is **not** accepted by `MermaidSubsetValidator`, so it cannot be pasted into a `workflow explain` diagram block. Checked with LikeC4 1.61.1 against both views; the rejected constructs are:

- a YAML front-matter title block (`---`) before the diagram header;
- `@{ shape: ..., label: ... }` node syntax;
- markdown labels in backticks;
- `classDef`, `class` and `linkStyle` statements.

Do not weaken the validator for this. Write the diagram in the accepted subset instead (see `docs/workflow/decision-explanations.md`), taking node titles and relationships from the model or from its JSON export: a `flowchart` with `id[label]` nodes and `a -->|label| b` edges built from a view's `nodes` and `edges` passed the validator for both views.

## Keeping it true

- Every `package -> package` relationship corresponds to a dependency declared in the source package's `composer.json`. A relationship tagged `#optional` is a development-only or suggested dependency.
- `agent-loop-runner` is modelled from `AGENTS.md` and the `agent-ui` manifest; check its own manifest when changing those relationships.
- Change the model when package boundaries change. Do not edit it merely to explain one task: describe a proposed change separately from the current architecture.
