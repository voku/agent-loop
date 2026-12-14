# Architecture model (`agent-stack.c4`)

`agent-stack.c4` is a small [LikeC4](https://likec4.dev) model of the first-party `agent-*` packages: who owns what, and which package depends on which. It exists so that an agent explaining a decision can reuse verified package boundaries instead of reconstructing them for every diagram.

It is optional. `agent-loop` does not load, validate or depend on the model: there is no PHP integration, no Composer or npm dependency, no CI gate and no workflow stage. Without Node.js or LikeC4 the file is still plain text an agent can read directly, and a decision explanation falls back to a hand-written Mermaid diagram.

## What it is not

- Not a source of code facts. Symbols, callers and files come from `agent-map`.
- Not workflow authority. Contract, Run and decision state come from `agent-loop`.
- Not a replacement for the prose in this directory. `first-party-capability-matrix.md` stays the ownership contract; the model only makes its package boundaries reusable.

When the model and the repositories disagree, the repositories are right: report the discrepancy and fix the model.

## Views

| View | Shows |
|---|---|
| `index` | Every `agent-*` package and the two actors, with dependency direction |
| `workflow` | `agent-loop` and the semantic owners it composes during a governed task |

Both views are projections of the same model. Add a view when a recurring question needs one; do not add a second copy of an element or relationship.

## Check and browse

LikeC4 1.61.1 was used to check the model. The commands download it on demand and change no file in this repository.

```bash
# Check the model (structured result; repeat --file once per edited file)
npx likec4@1.61.1 validate --json --no-layout --file docs/architecture/agent-stack.c4 docs/architecture

# Browse the views interactively
npx likec4@1.61.1 start docs/architecture
```

Write generated output outside the repository, or below `build/evidence/<task-id>/`.

## Diagrams for decision explanations

`workflow explain` accepts only the Mermaid subset that `MermaidSubsetValidator` allows (see [decision explanations](../workflow/decision-explanations.md#diagram-subset)). Do not use `likec4 gen mermaid` for it. Its output is refused for both views, on a front-matter title block, `@{ shape: ... }` nodes, backtick labels and `classDef` / `class` / `linkStyle` statements, and it flattens a dynamic view into an unordered flowchart.

`likec4 export json --skip-layout` keeps what the diagram needs: the view's elements, relationships and, for a dynamic view, its ordered steps and flow-control blocks. `tools/likec4-mermaid.php` turns one view of that export into accepted Mermaid and runs the real validator on it:

```bash
npx likec4@1.61.1 export json --skip-layout -o build/evidence/<task-id>/architecture.json docs/architecture
php tools/likec4-mermaid.php build/evidence/<task-id>/architecture.json workflow
```

An element view becomes a `flowchart TB`. A dynamic view becomes a `sequenceDiagram` with return arrows as `-->>`, and `par`, `alt`, `loop` and `opt` blocks as their sequence counterparts. A view it cannot draw faithfully is refused with the reason and no diagram: a `try` block, a nested element, a deployment view, or a result the validator rejects. Draw such a diagram by hand instead. Node and edge labels are reduced to plain text and capped at 80 characters.

To use the result, paste the printed source into a `diagram` block of the explanation document (`mermaid` field) and cite `docs/architecture/agent-stack.c4` in its `evidence`; `agent-loop workflow explain <task-id> --template` and `--from` are unchanged.

### A view for one decision

Create a focused view only when no existing view answers the question, and keep it out of the durable model. Put it in a scratch directory next to a copy of `agent-stack.c4` and export that directory instead:

```text
views {
  dynamic view recallExecution {
    title 'Task context construction'
    variant sequence

    agent -> loop 'Enter task'
    loop -> recall 'Request relevant context'
    recall -> loop 'Return task context'
    loop -> agent 'Provide execution guidance'
  }
}
```

Show a proposed change separately from the current architecture: one diagram of what exists, another of what the change would do. Never edit `agent-stack.c4` merely to explain one task.

## LikeC4 DSL skill (optional, per developer)

LikeC4 publishes an agent skill, `likec4-dsl`, with exact DSL and CLI syntax. It is the same skill that ships inside the `likec4` npm package, so it is not rewritten or copied into this repository.

```bash
# Skips prompts; installs into .agents/skills/ and links .claude/skills/likec4-dsl
npx skills add https://likec4.dev/ -y
```

- The archive published at `https://likec4.dev/.well-known/agent-skills/likec4-dsl.tar.gz` was `sha256:39e1555d101761b753e64cd76748a8d650cc7017c9308ed6e61b90e78b4c5baf` when this was written, and identical to the copy in `likec4@1.61.1`. The installer records the digest it saw in `skills-lock.json`.
- The install is local. `.agents/` and `.claude/` are ignored by Git, and `agent-loop`'s managed skill projection leaves the extra skill alone: `init host-status` stays ready.
- Do not commit `skills-lock.json` or the installed skill for this model. Behind a proxy that Node's `fetch` ignores, run the installer with `NODE_USE_ENV_PROXY=1`.
- The skill's own advice to create a LikeC4 project config does not apply here: the model validates without one.
- Its scope is syntax. The rules above (accepted Mermaid subset, current versus proposed architecture, repositories as evidence) come from this README and the `agent-loop-workflow` skill.

## Keeping it true

- Every `package -> package` relationship corresponds to a dependency declared in the source package's `composer.json`: `require` for a required one, `require-dev` or `suggest` for one tagged `#optional`. Checked against the checked-out repositories on 2026-12-14; nothing re-checks it afterwards, so recheck the manifests when you change a relationship.
- `#optional` on a package means agent-loop does not need it at runtime; on a relationship it means a development-only or suggested dependency.
- `agent-loop-runner` and its relationships are modelled from `AGENTS.md` and the `agent-ui` manifest; check the runner's own manifest when changing them.
- Change the model when package boundaries change, not to explain one task.
