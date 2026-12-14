# Prompting presentation preferences

Projects can set response language and blind-spot review presentation in `.agent-loop/init.json`:

```json
{
  "prompting": {
    "language": "de",
    "blindspots": {
      "tone": "direct"
    }
  }
}
```

The same file can choose the default human decision view:

```json
{
  "interaction": {
    "decision_presentation": "cli"
  }
}
```

`interaction.decision_presentation` accepts `cli` (default) or `html`. For a
Contract approval, `html` prefers the existing agent-ui view when the local
control plane is enabled and reachable and agent-ui renders the decision in the
language the CLI renders (see [translations](translations.md)). Otherwise the
CLI shows the full overview and links the agent-ui view with its language. If
the control plane is unavailable, agent-loop also falls back to the full CLI
decision overview. This preference changes Contract approval presentation.

The optional local control plane remains opt-in. To make agent-ui discoverable
at the decision boundary, install `voku/agent-ui` as a development dependency and
configure the local loopback endpoint:

```json
{
  "interaction": {
    "decision_presentation": "html",
    "control_plane": {
      "enabled": true,
      "host": "127.0.0.1",
      "port": 8088
    }
  }
}
```

When the verified agent-ui endpoint is ready, `enter` and `finish` project the
current task link. If an installed agent-ui reports `unreachable`, they expose a
manual, argument-safe `start_command` in the JSON projection and a shell-escaped
start hint in text mode. Nothing auto-starts in a read-only projection. A wrong
project, wrong service or failed probe is not a safe reason to launch another
server or pretend a task URL is available. The CLI decision card remains the
fallback, and the human must still explicitly approve the exact Contract revision.

The HTML view is optional. The text output is the decision's brief (the
question first, then what the answer authorizes and each choice's effect) and
each choice's command; `--details` adds the full card. In the CLI presentation
it is always enough to decide; no HTML delivery is required. When the HTML
presentation is selected and agent-ui is ready in the same language, `enter`
prints the agent-ui link instead; `enter <task-id> --details` prints the brief
and the full card in the CLI.

Contract approval cards expose `proposed_outcomes` in JSON and the CLI before
file scope: declared behavior anchors and acceptance criteria, not observed
results. Empty lists mean nothing was declared. The lifecycle `why_now` is not
an independent change rationale; the card marks missing separately recorded
motivation and baseline observations as unknown rather than inferring them from
the goal. The original Contract text is preserved. This does not change the
approval choices or the proof required after implementation.

The CLI decision labels currently support English and German;
unknown configured languages use English labels while preserving exact
Contract text, commands, paths, and owner evidence. The host agent writes its own
lines in the language it relayed the brief in (its own translation when
`brief.translate_to` is set); the prefix `My advice (not agent-loop's):` stays as
written.
A developer may set their own default language for every host session with
`workflow interaction --default-language=<BCP47>`, and a host session may
override it for itself only with
`workflow interaction <host-session-id> --language=<BCP47>` (see
`docs/workflow/interaction-preference.md`). The order is session language, then
the developer's default language, then this project setting, which stays
unchanged. `setup wizard` asks for the project and the personal language
separately.

`language` accepts a BCP 47 language tag such as `en`, `de`, or `de-DE`. It defaults to `en`. The setting governs explanatory prose in the workflow prompt envelope and `workflow context` projection, the CLI decision labels when English or German is configured, and the explanatory prose an agent writes when presenting a workflow decision or execution-pipeline Attention to a developer. For a governed task, use the normalized `prompting` projection from `workflow context <task-id> --format=json`. Source text, technical names, paths, commands, citations, machine-readable tokens, and owner-provided evidence stay exact. The setting does not translate persisted Contract, audit, or Recall artifacts.

`blindspots.tone` is `measured` (default), `direct`, or `unflinching`. Direct asks reviewers to state evidenced flaws and consequences plainly. Unflinching asks for forceful, uncomfortable candor about verified failures. Neither mode permits invented evidence, attributed motives, or attacks on people. Add an optional one-line focus per review with `agent-loop review blindspots TASK-1 --focus 'rollback after timeout'`.

The `workflow context <task-id> --format=json` projection includes the normalized `prompting` settings for governed tasks. Generated workflow and review prompts carry the language preference. The installed `agent-loop-blindspot-review` skill and reviewer use the settings for semantic review. An untracked review may read the same settings directly from `.agent-loop/init.json`. Invalid values produce a warning and fall back to the defaults.

These preferences never change deterministic audit status, evidence requirements, lifecycle decisions, or human authority. A project-wide config should not store private fears or sensitive review details; supply a task focus in the request or governed task artifacts instead.
