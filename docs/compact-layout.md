# Repository workflow-state layout

`agent-loop` keeps repository-local workflow state below one `.agent-loop/`
directory.

The point is deliberately mundane: using several focused packages should not
spray several unrelated-looking state directories across the repository root.
The packages may have separate responsibilities; their local state still has
one obvious home.

## Canonical layout

For a new repository:

```bash
vendor/bin/agent-loop setup scaffold
```

This creates the workflow-state tree:

```text
.agent-loop/
  init.json
  todo/          # when the Kanban board is used
  tasks/         # when task files are used
  sessions/
  recall/
  learning/
    findings/     # empty root recognized by agent-learning before the first Finding
  map/
  runs/
  edit/
```

The directory is a **workflow-state root**, not the project root. PHP source,
Composer files, tests, templates, and every other project file remain where
they already are. In particular, `agent-map` still indexes the real repository
root; only its generated index/cache lives below `.agent-loop/map/`.

Direct umbrella commands resolve the same paths as governed workflow commands,
including `board`, `session`, `recall`, `learn`, `map`, `verify`, `review`, and
`edit`.

## External workflow-state roots

Workflow state roots and their `board_root`, `sessions_root`, `learning_root`,
`recall_root`, and `map_root` overrides must resolve inside the selected project
by default. A checkout can contain an absolute path, parent traversal, or symlink
that redirects those readers and writers into another project or a shared
directory, so external paths require an operator-owned exact-path allowlist.

Set `AGENT_LOOP_TRUSTED_EXTERNAL_STATE_PATHS` to a JSON list of canonical
absolute paths after reviewing `.agent-loop/init.json`:

```bash
export AGENT_LOOP_TRUSTED_EXTERNAL_STATE_PATHS='["/srv/agent-state","/srv/project-learning"]'
```

Each externally configured root must match an entry after realpath resolution;
paths derived beneath an approved `state_root` or `board_root` must remain
inside that root. The allowlist does not accept symlink aliases. Agent Loop
also rejects symbolic links beneath the board, session, Learning, Recall task
output, and map roots before those trees are read or written. The setting is
passed to explicitly trusted hook commands so nested Agent Loop commands can
use the same approved paths.

## Breaking change from the historical defaults

Older releases used several default paths such as `todo/`, `tasks/`,
`session_plan/`, `infra/doc/agent-learning/`, `recall/`, and `.agent-map/`.
Those locations are no longer auto-discovered or silently merged into the new
state tree.

The canonical mapping is:

```text
todo/                         -> .agent-loop/todo/
tasks/                        -> .agent-loop/tasks/
session_plan/                 -> .agent-loop/sessions/
infra/doc/agent-learning/     -> .agent-loop/learning/
recall/                       -> .agent-loop/recall/
.agent-map/                   -> .agent-loop/map/
```

### Embedded map artifacts stay inside the workflow root

Current `agent-loop` injects `.agent-loop/map/` as the artifact root for its
embedded `agent-map` commands. The symbol index, search database, and tool-owned
caches therefore stay below that injected root.

The `.agent-map/ -> .agent-loop/map/` entry above is historical migration
guidance for repositories that used older releases. A pre-existing
`.agent-map/` is not deleted automatically because it may contain historical
or user-owned state; migrate or remove it explicitly after verifying the
repository no longer depends on it.

After moving existing state, run `agent-loop verify` before removing the old
locations. Focused package CLI options can still select a genuinely custom path
explicitly.

`agent-loop` does not automatically copy, symlink, dual-write, or maintain a
legacy layout mode. Doing so would hide ambiguous ownership and leave two
sources of truth quietly diverging.

## Host projections stay explicit

Client-specific projections such as `.codex/`, `.claude/`, `.agents/`, or
`.github/agents/` are not workflow state. They are created only when their
corresponding `setup install-assets` / sync command is explicitly run.

Using `.agent-loop/` does not create host projections merely because the
repository uses `agent-loop`.

## Library/package repositories

A library can exclude the complete workflow state from Git archive / Composer
dist packages with one rule:

```gitattributes
/.agent-loop export-ignore
```

If the repository keeps a separate Composer project solely to install
`agent-loop` as development tooling, exclude that directory independently, for
example:

```gitattributes
/tools/agent-loop export-ignore
```

That leaves application/library source distribution independent from local
agent workflow machinery without maintaining an inventory of every focused
package's internal path.
