# Translations

agent-loop writes its human-facing decision text in English and translates it
through message catalogs. Decision cards and their brief
(`human_decision.brief`), their text rendering, the offline
card snapshot, decision explanation pages and the host front door's agent-ui
lines use them, and so do the line labels, headings and detail words of the
text output of `enter`, `finish`, `quick`, `workflow status <task-id>`,
`workflow status --all`, `workflow report <task-id>` and
`workflow history <task-id>`, and the human review page with its findings
counter. The confirmation sentence of `workflow approve`, `workflow reject` and
`workflow request-changes` and the execution-profile notes after an approval
are translated in text output, and so is the reason `setup wizard --interactive`
gives when it asks a question again after an invalid answer.
Commands, identifiers, recorded decisions and machine-readable tokens are never
translated; the values after those labels stay English, and so does the line
of `workflow status --all` that sends the agent to a task's decision brief.
The `[OK]`, `[NOTE]` and `[NEXT]` prefixes, the commands in a confirmation, the
JSON of the decision commands (its `notes` included), the setup wizard's
exception messages and its non-interactive output stay English.
The decision question that `workflow status --all` prints from the brief is in
the brief's language.

## Which language is rendered

`WorkflowPresentationLanguage::resolve($projectRoot)` gives the requested
language and where it came from: the host session's language, else the user's
default language, else the project's `prompting.language`
(see [prompting preferences](prompting-preferences.md)). `rendered()` is the
language the text is actually in: the requested one when a catalog exists for
it, else English. A decision card states both as `language` and
`requested_language`, and lists a translation gap under `unknown`.
`requested_language` is the requested tag, or the catalog's tag when a shipped
catalog serves it (`de` for `de-DE`); the two differ exactly when the text is
not in the requested language. The brief states the same gap as
`brief.translate_to`: the requested tag, or `null` when the text already is in
the requested language. An agent explains the decision in the language of
`translate_to` when it is set, else in the language of the brief.

## Catalogs

A catalog is `resources/i18n/<language>.php`. It returns an array from the
English source text, exactly as the code passes it (placeholders such as `%s`
and surrounding spaces included), to its translation:

```php
return [
    'Blocked: ' => 'Blockiert: ',
    'Revision %d replaces revision %d, which %s approved.' => 'Revision %d ersetzt Revision %d, freigegeben von %s.',
];
```

`MessageCatalog::forLanguage($tag)` loads the catalog for the exact tag
(`de-ch.php`), else for its primary subtag (`de.php`), else none: the text stays
English. A text missing from a catalog renders in English. When one English
text needs two translations, the code passes a context and the catalog key is
the context, `"\x04"` and the text, as in gettext:
`"card snapshot\x04Unknowns" => 'Offene Punkte'`. Placeholders may be
reordered with positional forms such as `%2$s`.

## Adding a language

1. Copy `resources/i18n/de.php` to `resources/i18n/<language>.php` and translate
   the values; keep the keys unchanged.
2. Set `prompting.language` (or a session or user language) to that language and
   check `agent-loop enter <task>` and `agent-loop workflow explain <task> --card`.
3. New decision text goes through the catalog: `$this->t('English')` in the card
   factory, `$catalog->text('English')` elsewhere. `MessageCatalogTest` fails when
   the German catalog lacks a text the decision path passes.

## Hosts

A host such as agent-ui may reuse `MessageCatalog::forLanguage($tag, $directory)`
with its own catalog directory for its own text, and should take the language
from `WorkflowPresentationLanguage::resolve()`, so the CLI and the host show the
same language.

For a Contract approval, `enter` offers agent-ui's decision overview only
when agent-ui renders it in the language the CLI renders: the CLI
catalog's `language` (`rendered()`). agent-ui states the language of its own
catalog as `language` in `agent-ui status --format=json`; an agent-ui that
states none renders English. Both sides compare the catalog languages, such as
`de` for a requested `de-DE`. Otherwise the CLI shows the overview and
links the agent-ui view with its language.
