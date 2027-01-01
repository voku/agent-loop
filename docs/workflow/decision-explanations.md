# Decision explanations

When a human decision is pending, an agent can explain it: what is known, what is assumed, what is still unknown, the options, a diagram, and optionally which option it would pick. `agent-loop workflow explain` checks that explanation against the decision that is pending now and presents it as an offline HTML page, terminal text, or JSON.

It is presentation only. It approves nothing, changes no workflow state, and adds no gate. The choices and their commands always come from agent-loop at the moment of rendering, never from the explanation.

## See the current card without writing an explanation

```bash
agent-loop setup doctor
agent-loop enter TASK-1 --visual
agent-loop workflow explain TASK-1 --card
agent-loop workflow explain TASK-1 --card --format text
agent-loop workflow explain TASK-1 --card --format json
```

Text decisions show the decision brief and each choice's command; `--details` adds the full card with its choice tree. Plain text entry creates no page. Add `--visual` to text entry to print a local HTML link when a decision is required. If a page cannot be generated, follow the normal CLI decision. Use `--card` directly to inspect a pending card without running entry again. It requires a pending card, and cannot be combined with `--template`, `--from` or `--save`.

The snapshot uses the current goal, scope, planned checks, evidence status and unknowns. It needs no model, server, Node or agent-ui. The page and content-addressed explanation stay under the local workflow state. For a stopped stage of an agent it also quotes the stage's message as plain text, a question whole, and after an exhausted review budget the blocking findings; agent-loop did not check that text. It preserves any saved agent explanation. Check the current decision before acting on an old page. File links are local to the machine that created them. Review sensitive task data before sharing. The doctor checks the effective presentation settings and offline assets without generating a file.

## Before and after

When it is known what will change, a small table says it faster than text:

| Situation | Before | After |
| --- | --- | --- |
| Answer given while another question is open | dropped without a word | "Not recorded" with the reason |
| The same answer again | accepted | accepted |
| A draft given after the Run closed | dropped without a word | dropped without a word (stays open) |

The Contract approval shows it as a table in Markdown. In a terminal the cells stand below each other, and cells that say the same are named once:

```text
According to the agent: What changes (3):
  Answer given while another question is open
    Before: dropped without a word
    After: "Not recorded" with the reason
  The same answer again
    Before = After: accepted
  A draft given after the Run closed
    Before: dropped without a word
    After: dropped without a word (stays open)
```

Name behavior, not files, in at most about five rows. Include what stays the same, what stays open and what gets weaker: a table with only improvements argues for a yes. When the question is which way to go, compare the ways instead. A Contract approval shows at most 3 columns and 8 rows, so give each way a row when there are more than two. agent-loop does not check the content.

## Ask for a diagram

A Contract approval that changes logic has a diagram of that code without asking. For any other decision, ask your agent in chat, at any decision and under every setting:

> Draw this change as a diagram, before and after.

You can name what you want to see, such as "the calls between these classes" or "the states of an order". The agent adds a [diagram](#diagram-subset) to its explanation and gives you the page that shows it. On a phone or in a remote session the page's local path does not open: ask the agent to send you the file, or to describe the arrows as text. Asking for a diagram approves nothing.

To open the page yourself, run `agent-loop enter <task-id> --visual`. It shows the explanation that the agent saved for the current state, with its text, tables and diagrams, together with the card; without one it shows the card only.

## When to write one

The project setting `interaction.human_explanations` in `.agent-loop/init.json` decides:

| value | what the agent does |
| --- | --- |
| `ask` (default) | Write one with a before/after table for a Contract approval. For any other decision, offer one and write it only when the developer wants one. |
| `always` | Write one for each pending human decision; a Contract approval's includes the before/after table. |
| `never` | Do not write one unless the developer asks. |

`--template` prints the current value under `_policy`.

For `ask`, offer the explanation when a human decision other than a Contract approval is pending in an interactive session; an unattended session skips it. `always` requests one in both cases. `never` skips it unless the developer explicitly requests one. The JSON handoff below can supply the view directly. Authored analysis still requires an agent.

`interaction.decision_presentation` is a separate preference for the agent-ui Contract approval view. Setting it to `html` does not generate this standalone explanation. The standalone page requires neither agent-ui nor a server.

After upgrading an existing installation, run `agent-loop setup install-assets --agent=codex` (substitute your host for `codex`) to refresh the workflow skill and managed instructions. Check that the managed section of `AGENTS.md` directs the agent to `agent-loop-workflow` before presenting a decision. Start a fresh session so the host loads the updated instructions.

## Automatic views for Codex and Claude Code

To generate a view at each pending decision, merge the following into the existing project settings in `.agent-loop/init.json`.

```json
{"interaction": {"human_explanations": "always"}}
```

With this setting, the ordinary `enter TASK-1 --format=json` and `finish TASK-1 --format=json` responses include `decision_visual.path` when a card can be rendered. To request just one page under any policy use `enter TASK-1 --format=json --visual`. No browser opens automatically.

- `ready` provides the local path, source (`saved` or `card`), subject and explanation digests and archive status. The path is relative to the project root agent-loop ran in; a host resolves it against the developer's own checkout (on WSL, convert it with `wslpath -w` so it opens from Windows). When agent-ui is reachable (`control_plane_presentation.status` is `ready`) and the page was archived, `url` names the same page served by agent-ui (`/task/<id>/explanation.html?digest=<explanation_digest>`); it also opens from a container or from Windows. The host should link the URL, or else the path, alongside the question and use the choices from the same response. A matching saved explanation wins over an automatic snapshot. Identical page content reuses the same path.
- `not_generated` describes the interactive and unattended behavior and gives the explicit card command. With `ask` or `never` the host handoff alone writes no page, unless a current saved explanation exists: that one is reported as `ready` with source `saved` under every policy, so the host can link it without `--visual`.
- `unavailable` means the host explains the decision without a link. This includes a page whose bytes have changed on disk. A visual failure never authorizes or blocks work.

At a Contract approval, unless the project chose `never`, the view also names what the agent still has to write, until a current explanation is saved:

```json
"agent_explanation": {"status": "missing", "table": "before_after", "diagram": "before_after", "command": ["agent-loop", "workflow", "explain", "TASK-1", "--template"]}
```

It comes with `not_generated` as well as with `ready`. Asking writes no file and changes no choice command. The brief of the approval (`human_decision.brief`), which a terminal prints and an agent explains the decision from, says that the explanation is missing, and once it is saved opens with its title, summary, text, facts, assumptions, unknowns, alternatives and small tables, marked as the agent's own ([humans.md](humans.md#what-a-person-reads-before-a-contract-approval)). The explanation answers what happens today, why that needs a change, what is built, why this way and what stays open. It does not say what an approval covers: agent-loop states that from the Contract. The template for a Contract approval already holds a [before/after table](#before-and-after) and a diagram block with two groups, before and after. The agent fills in the table, draws the logic of the code that changes, its functions, conditions and calls today and after, and deletes the diagram only when no logic changes, saves the explanation with `--from <file> --save`, runs `enter` again, and explains the decision from that brief, with the link to its page. Once a current explanation is saved, `agent_explanation` is gone and the choice commands carry its digest. Table and diagram are the agent's reading of the change, not a recorded fact; they approve nothing.

No decision means no visual handoff. A page may contain commands and private project details. Keep it local, and explain the decision without a link when the developer cannot open the file. Refresh the installed skills for each host (`--agent=codex` or `--agent=claude`) before starting a new session.

## Steps

```bash
# 1. Print a document bound to the decision pending now
agent-loop workflow explain <task-id> --template > explanation.json

# 2. Fill in title, summary and blocks; delete blocks you do not need

# 3. Present it
agent-loop workflow explain <task-id> --from explanation.json                     # HTML (default)
agent-loop workflow explain <task-id> --from explanation.json --format text       # terminal
agent-loop workflow explain <task-id> --from explanation.json --format json       # machines

# 4. Optional: keep it for a host such as agent-ui (any format)
agent-loop workflow explain <task-id> --from explanation.json --save
```

HTML is written to `.agent-loop/explanations/<task-id>/<hash>.html`; the command prints the path and a `file://` URL. The page needs no network and no server.

The file URL names a file on the machine that ran the command. In a remote environment, use the host's supported file or preview mechanism to give the developer a usable link; if that is unavailable, state the path and present the terminal view and authoritative decision card. Do not claim a link works without checking the host's delivery mechanism.

- `--from -` reads the document from standard input.
- `--saved` instead of `--from` presents the saved explanation. It saves and archives nothing; only the HTML format writes its page. The choices name the archived version when there is one. With `--format json`, `explanation` is `null` when none is saved.
- `--save` keeps the document as the task's current explanation (see [Saved explanations](#saved-explanations-for-hosts)). It still presents the document in the chosen format; HTML and text print `[OK] workflow explain: saved <path> ...` first, JSON adds `"saved": "<path>"`.
- `--width N` (40 to 200) sets the terminal width; the default is `$COLUMNS`, else 80.
- `--diagrams text` skips terminal drawings and shows only the text version of each diagram.

An invalid document exits with code 2 and lists every reason at once (`--format json` returns them as `errors`).

## Binding: current, stale, unbound

`--template` fills `decision` with the task, the decision type and a `subject_digest`: a SHA-256 over what is being decided (type, task, action, subject), not over the localized card. On every render the digest is compared with the decision pending now:

| status | when | what the reader sees |
| --- | --- | --- |
| `current` | the same decision is still pending | the explanation and its preference |
| `stale` | the decision changed, became a different decision, or is no longer pending | a red warning before and after; HTML collapses the explanation; the preference is withheld |
| `unbound` | `decision` is `null` | a warning that it is background only; the preference is withheld |

JSON carries `binding.status`, a stable `binding.cause`, `binding.usable_for_decision`, `preference_withheld`, `authority: "none"`, and a `warning` whenever the status is not `current`. A withheld preference is removed from the JSON `explanation` too.

Changing the language of the card does not make an explanation stale. Any change to what is being decided does. Regenerate the template when that happens. The authoritative card follows the session or project language (`workflow interaction --language`), not the explanation's language.

## Saved explanations for hosts

`--save` validates the document exactly like a plain run, refuses one bound to another task, and then stores it byte for byte at `<state_root>/explanations/<task-id>/current.json` (`.agent-loop/` by default), next to the HTML pages, replacing the earlier one. An invalid document stores nothing and keeps the earlier one. Saving grants no approval and adds no lifecycle gate.

A host that runs the command reads it with `workflow explain <task-id> --saved --format json`. A PHP host reads it through `voku\AgentLoop\Workflow\Explanation\DecisionExplanationSurface`, not through the file:

```php
$surface = DecisionExplanationSurface::forTask($rootPath, $taskId); // null when nothing is saved
if ($surface !== null) {
    $surface->binding->status;       // current, stale or unbound against the decision pending now
    $surface->explanation->title;    // the parsed DecisionExplanation
    $html = $surface->html();        // the same self-contained page "workflow explain --format html" writes
}
```

`forTask()` throws a `RuntimeException` when the saved document cannot be read, is invalid or names another task; the host decides how much that matters. The binding is resolved when `forTask()` is called, so a host showing a previous card should pass the original digest as the third argument. Never substitute the newest document for a missing version. Serve `html()` as it is: it already marks a stale or unlinked explanation and withholds its preference. The decision itself still comes from `human_decision`, never from the explanation.

## Document

```json
{
    "schema": "agent-loop.decision-explanation/1",
    "language": "en",
    "title": "Who owns an asset root that two projects share?",
    "summary": "Optional short paragraph.",
    "decision": {"task_id": "GH-1440", "type": "contract_approval", "subject_digest": "sha256:..."},
    "blocks": []
}
```

`language` is a BCP 47 tag. German (`de`, `de-DE`, ...) gets German labels; every other language gets English labels. Unknown fields are refused, except fields starting with `_`. Strings may not contain control or bidirectional-override characters. Limits: 256 KiB per document, 40 blocks, 8 diagrams.

### Blocks

| kind | fields | notes |
| --- | --- | --- |
| `text` | `body`, optional `title` | Plain text; line breaks are kept. |
| `facts` | `items[]`: `statement`, `basis`, `evidence[]` (at least one) | `basis` is `reproduced`, `code`, `history` or `reported`. |
| `assumptions` | `items[]`: `statement`, optional `evidence[]` | What you believe but did not verify. |
| `unknowns` | `items[]`: `statement`, `blocking` | Mark an unknown `blocking` when it must be answered before deciding. |
| `diagram` | `title`, `mermaid`, optional `caption`, `evidence[]` | See the subset below. |
| `alternatives` | `items[]` (2 to 8): `id`, `label`, `summary`, optional `consequences[]`, `evidence[]` | At most one block. `id` is lower-case, such as `copy-per-project`. |
| `table` | `title`, `columns[]` (1 to 8), `rows[][]` (up to 50) | One cell per column. A Contract approval shows a table of up to 3 columns and 8 rows itself; a larger one stays on the page. |
| `preference` | `alternative`, `reason`, `evidence[]` (at least one) | At most one. It must name a declared alternative id. |

Evidence is a short reference a developer can check: `path/to/File.php:42`, `#1440`, a commit, a command.

### Preference

Add a preference only when the evidence supports it. It is shown as "Agent preference · advisory · not independently verified", only while the explanation is `current`. Never present it as the decision, and never record a choice on the developer's behalf.

## Diagram subset

Diagrams are drawn by a vendored copy of [beautiful-mermaid](https://github.com/lukilabs/beautiful-mermaid): SVG in the HTML page, Unicode in the terminal when Node.js 22.13 or newer is available. Only a subset that it draws faithfully is accepted. Anything else is not drawn; the reader sees the source and the reason, with line numbers.

Every accepted diagram also gets a text version, built in PHP, that says the same thing. HTML shows it without JavaScript; the terminal always prints it.

| header | accepted |
| --- | --- |
| `flowchart` / `graph` with `TD`, `TB`, `BT`, `LR` or `RL` | Nodes `a`, `a[label]`, `a(label)`, `a{label}`, `a([label])`, `a[(label)]`, `a((label))`; edges ` --> `, ` --- `, ` -.-> `, ` ==> ` with spaces and an optional `\|label\|` right after the arrow; `subgraph id [Title]` ... `end`; `direction` inside a subgraph. |
| `stateDiagram-v2` | `A --> B` and `A --> B: label`, `[*]`, `state "Label" as id`, `direction`. |
| `sequenceDiagram` | `participant` / `actor` with `as`, `->>`, `-->>`, `Note over/left of/right of`, `loop`, `alt`/`else`, `opt`, `par`/`and`, `end`. |
| `xychart-beta` | `title`, `x-axis [a, b]`, a required `y-axis "label" min --> max` that contains every value (bars need a minimum of 0 or less), up to 4 `bar` / `line` series. |

Refused because they run code, fetch, or are drawn wrongly: `%%{init}%%`, `click`, `style`, `classDef`, `class`, `linkStyle`, `:::`, `@{...}` shapes, HTML or markdown in labels, `;` statements, `autonumber`, `activate`, `rect`, `box`, `critical`, `break`, `-x` / `--x` messages, composite states, state notes, horizontal charts, and any other diagram type. Also refused: a group with no node of its own (a node belongs to the group where it is first used).

Limits per diagram: 4 KiB, 150 statements, 60 nodes, 120 edges, labels up to 80 characters. Put details in the text and keep labels short.

The terminal does not draw flowcharts with groups (its layout misplaces them) or drawings wider than the terminal; it shows the text version with the reason. Terminal drawing runs in a restricted Node.js process (read access to the renderer only, 128 MB heap, 5 s per diagram; no new drawing starts after 8 s in total, so at most 13 s per explanation); any failure falls back to the text version.

## Security

Every string in an explanation is untrusted. HTML output escapes it; terminal output strips control and escape sequences. The page has a Content-Security-Policy that blocks all network access and runs only its two hashed inline scripts. The drawn SVG is sanitized to an element allowlist before it is inserted. The renderer bundle is checked against its SHA-256 manifest before it is inlined or executed.

## Third-party code

`resources/visual/mermaid-renderer.js` bundles beautiful-mermaid 1.1.3 (MIT), elkjs 0.12.2 (EPL-2.0 OR GPL-3.0-or-later, distributed under EPL-2.0) and entities 9.0.0 (BSD-2-Clause). `resources/visual/THIRD_PARTY_NOTICES.md` holds the license texts and where the elkjs source code is available. Every HTML page that contains drawings embeds the same notices. `tools/visual-bundle` rebuilds the bundle reproducibly; it is not part of the distributed package.

## Examples

`examples/decision-explanations/` holds an English and a German explanation of the shared asset root decision (#1440), a minimal one, and one with diagrams the renderer refuses.

## Contract decision history

Rendering a current explanation or saving a document now also tries to keep a local, normalized snapshot under `<state_root>/explanations/<task-id>/history/`, keyed by the owner's SHA-256 digest. This includes text and JSON rendering without `--save`. Identical documents share one file. Files contain agent-written material and evidence references. Keep them private, apply local retention policy and review any output before sharing. The folder holds a `.gitignore` that keeps all of it out of Git, also in an existing project. Files that were committed before stay tracked until you run `git rm -r --cached .agent-loop/explanations`. To keep explanations in the repository on purpose, empty that `.gitignore`. There is no automatic upload or expiry. Removing an archived document makes that association unavailable.

The generated approval, rejection and change-request commands carry the displayed version in `--explanation`. Use the selected command from that presentation. Do not fetch a newer document when recording a reply. The store checks the exact task, subject and content before writing an optional digest into the existing Contract outcome. The association cannot establish delivery, reading, human motivation or agreement with an advisory option. A missing, damaged or stale reference never grants authority or blocks a valid decision. Older commands remain valid.

```sh
agent-loop workflow history TASK-1
agent-loop workflow history TASK-1 --format html > history.html
agent-loop workflow history TASK-1 --format json
agent-loop workflow history --file src/Example.php
agent-loop workflow history --symbol 'Example::run'
agent-loop workflow history --commit 0123456
agent-loop workflow history TASK-1 --format bundle > history.json
agent-loop workflow history --verify history.json
```

On resuming an approved Contract from revision 2 onward, the continuation prompt and `workflow context` compare it with the last named approval, skipping intermediate drafts and carried approvals. If no such approval exists, the latest prior draft serves as a labelled comparison. The hint names changed fields and counts list additions and removals. It also flags changes to operating prompts, their manifest and acceptance observations without repeating their contents. Check the current Contract before reusing earlier evidence. Incomplete history yields a warning. A tight context budget drops the entire hint first. Neither changes the next action or requires confirmation.

`workflow history` compares adjacent revisions for goal, scope, non-goals, acceptance criteria, validation and pre-review commands, behavior anchors, base commit, surfaces and tags. A missing predecessor prevents comparison. Each revision shows the retained evidence of its own Run: the stage outcomes, how often a review requested changes, and who resolved an Attention and when (`attention_resolutions` in JSON). A replaced Run is read from the archive. `unavailable` marks an archived Run, or its Attention records, that cannot be read. A revision without a recorded Run shows no execution, also when its archive was deleted. A Run that continued under a carried approval appears once, under the last revision it worked for. Recorded stage outcomes are historical observations. A Learning disposition does not demonstrate future effectiveness.

For a user interface, the JSON has two more parts:

- `events`: what is recorded about the task in one list, the newest first. Each event has `at`, `owner` (`agent-kanban`, `agent-loop` or `agent-learning`), `kind`, `title`, `by`, `detail` and the Contract `revision` it belongs to. The time is the one its owner recorded. `at` is null when none was recorded, as for the archiving of a card; such an event stands at the end, because its place in the order is not known.
- `flow`: the plan of the current Run as a graph, or null without one. `stages` have the status `done`, `current`, `waiting` or `pending`. `routes` are what the plan allows, a null `to` being its end, and `human_only` marks a route that only a human can take. `transitions` are the accepted results in order; `routes` in each names the routes the Run took because of it, as indexes into the list of routes.

`unreadable` names the parts that could not be read, for example `run of revision 1`, and what could be read is still there. An empty list means that nothing failed to be read. A record that was deleted, such as the archive of an old Run, cannot be named. A task with a card and no Contract has an empty list of `revisions`.

File and method searches identify related scopes, including proposals. Use an up-to-date agent-map index for methods. Commit lookup compares the Git tree with recorded candidate trees. Several commits can share a tree. None of these matches establishes the origin or purpose of a line of code.

The minimal bundle omits explanation contents, actors, reasons and prompts. It includes local task and Run identifiers and selected evidence references. Verification checks the payload checksum and basic structure up to 8 MiB. It does not authenticate the producer, verify external evidence, replay a Run or import authority. Keep a trusted reference separately.

Use `agent-loop workflow process-review TASK-1 [--format json]` to count recorded Contract decisions, scope additions, available explanation links and repeated validation stages for the same candidate. The decision count holds what a named human decided: approvals, rejections and change requests. The automatic approval of `quick`, delegated approvals and carried approvals are not in it. Missing execution history yields unknown counts. Repeated checks may be necessary. The command performs no validation, changes no state and invokes no model.

For the current Run it also reports where the time went, from the times at which the Run's results were accepted: the seconds from the first to the last accepted result and, per stage, the number of accepted results, their seconds and how many ended in `changes_required`. In JSON this is `current_run_cost` with `seconds_first_to_last_accepted_result`, `stages` (`stage`, `accepted_results`, `seconds`, `changes_required`) and `not_recorded`; it is `null` when no Run with accepted results is recorded. A result's seconds count from the previous accepted result, so they include the time the host waited, and the Run's first result has none. A time that cannot be read is reported as unknown (`null`), not as zero. `not_recorded` names what a Run does not hold, reviewer tokens and turns; nothing is estimated.

## Offline Run report

```bash
agent-loop workflow report TASK-1 --format html > run-report.html
```

The page starts with `Where the Run stands`: the last accepted state, the latest check and review results, what a review that did not pass asks for, and what a person answered to the latest question of a stage. It is the pipeline part of [`--format card`](lifecycle.md#read-only-and-diagnostic-surfaces), from the same report.

Open the file locally to compare Contract revisions, inspect explanation references, and review retained stage outcomes and validation evidence. Supply `--changed-file path` for each path to compare against scope. The report reads existing records and requires no model or network. It does not certify completion, run validation or replay decisions.

Durations belong to the latest validation records and may be absent or reused. Summing them would misstate total runtime. The report cannot infer token usage, financial cost, or whether a human read the explanation. Keep this local file private. It can include actor names, commands, paths and detailed explanations. Use the smaller history bundle for a limited export.
