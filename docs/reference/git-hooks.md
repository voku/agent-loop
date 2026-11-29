# Git hooks: where the commit rules live

The Git hooks in a repository that uses `voku/agent-loop` are thin wrappers. The
logic is in the package and the rules are data in one project file. Knowing that
saves a long search when a commit is rejected or a rule has to change.

```text
git commit
  -> core.hooksPath/commit-msg          generated wrapper, do not edit
     -> bin|vendor/bin/agent-loop githooks commit-msg <message-file>
        -> .agent-loop/githooks.json    the rules: edit this
```

| I want to ... | Change ... |
| --- | --- |
| Change the header format, forbid or require text in a message | `commit_msg` in `.agent-loop/githooks.json` |
| Change which checks run before a commit | `pre_commit.checks` in `.agent-loop/githooks.json` |
| Run a check after each commit (report only) | `post_commit.checks` in `.agent-loop/githooks.json` |
| Change how the hooks run (container, paths) | `.agent-loop/init.json`, then `init sync-githooks` |
| Fix a wrapper script in the hooks directory | Nothing by hand: `init sync-githooks` regenerates it |
| Change the logic that applies the rules | The package (`src/GitHooks/`), with a test |

A project skill or instruction file that is installed into an agent directory
(for example under a dot-directory that is git-ignored) is a generated copy.
Edit the tracked source and re-run the matching `init sync-*` command; see
[agent-assets.md](agent-assets.md).

Without `.agent-loop/githooks.json` the hooks do nothing.

## `post_commit` checks

`post_commit.checks` has the same entry shape as `pre_commit.checks` (`name`,
`type`/`command`, `optional`). The managed `post-commit` wrapper runs
`agent-loop githooks post-commit` after Git recorded the commit:

- each check runs once, from the repository root, with no file arguments; a
  per-file check (`php-lint`, `per_file: true`) is refused as a configuration
  error because there is no staged file list after a commit;
- a non-zero exit is reported as `[WARN] post-commit: <name> exited with <n>`,
  and the hook still exits 0, since it cannot undo the commit;
- like `pre_commit`, configured checks run only after the config bytes were
  reviewed and trusted (`agent-loop githooks trust`); trust is required only by
  the hook that runs them, so untrusted `post_commit` checks never block a commit;
- an invalid `post_commit` entry (for example a per-file check) is reported by
  the post-commit hook as `[WARN]`; it does not affect `pre-commit` or `commit-msg`;
- a project that already keeps its own unmanaged `.githooks/post-commit` keeps
  it: `init sync-githooks` warns and leaves it alone. Move its commands to
  `post_commit.checks` and delete the file, or use `--force`, to get the managed hook;
- a project without a `post_commit` key pays nothing: the wrapper exits before
  starting `agent-loop` or its container.

Example: catch loose objects that a nearly full disk wrote as 0-byte files.
`git cat-file -e` passes for such a file, so read the type instead:

```json
{
  "post_commit": {
    "checks": [
      {"name": "commit objects readable", "command": "git rev-list --objects -1 HEAD | cut -d' ' -f1 | xargs -n1 git cat-file -t >/dev/null"}
    ]
  }
}
```

## `commit_msg` keys

| Key | Type | Meaning |
| --- | --- | --- |
| `header_pattern` | PCRE string | The first line must match. Empty means no header rule. |
| `header_hint` | string | Shown after a header violation, for example `type(scope): subject`. |
| `trivial_header_pattern` | PCRE string | Headers that match are exempt from the required section. Forbidden patterns still apply. |
| `forbidden_patterns` | list of `{pattern, message}` | Every pattern is matched against the whole message Git will store. A match blocks the commit and prints `message`. |
| `examples` | `{pass: [...], fail: [...]}` | Messages the convention must accept (`pass`) and must reject (`fail`). `githooks verify` and `init doctor` run them through the same validator, see [Prove the rules still work](#prove-the-rules-still-work). |
| `required_section` | string | Name of a section (`WHY` matches `WHY:` at line start) that non-trivial commits must contain with real content. |
| `section_headers` | list of strings | The other headers of the commit template (default `["EVIDENCE"]`). One of them, spelled exactly (case-sensitive), ends the required section even with text on the same line; a bare all-caps `KEY:` line alone also ends it. Any other `Key: value` line, such as `CI: failed on main ...`, belongs to the section. |
| `vague_phrases` | list of strings | Phrases that make a short section count as vague. |
| `vague_word_threshold` | int | A section with this many words or more is never called vague (default 8). |

Evaluation order: header, then forbidden patterns, then required section, then
vagueness. The first group that fails is reported on its own, so fixing one
problem can reveal the next.

What is matched is the message **after** Git's cleanup: commentary lines that Git
removes under `commit.cleanup=strip` are not seen, lines Git keeps are. See
`GitCommitCleanup` for the exact rules, including `core.commentChar`.

## Examples

All patterns are JSON strings, so every backslash is doubled in the file. The
examples below show the decoded pattern; the file form is in the last block.

### A conventional-commit header with a required reason

```json
{
  "commit_msg": {
    "header_pattern": "/^(feat|fix|docs|refactor|test|chore)(\\([a-z0-9-]+\\))?!?: .+$/",
    "header_hint": "type(scope): subject",
    "trivial_header_pattern": "/^(docs|chore)/",
    "required_section": "WHY",
    "vague_phrases": ["cleanup", "minor fixes"]
  }
}
```

### Reject attribution trailers that AI tools add

Agent clients often append a co-author trailer, a session link or a "generated
with" line. A repository that does not want them says so once:

```json
{
  "commit_msg": {
    "forbidden_patterns": [
      {
        "pattern": "/^\\s*Co-Authored-By:.*(claude|copilot|gemini|codex|openai|anthropic)/im",
        "message": "Remove the AI co-author trailer; this repository records the reason in a WHY section instead."
      },
      {
        "pattern": "/^\\s*[A-Za-z-]*Session:\\s*https?:\\/\\//im",
        "message": "Remove the session link."
      },
      {
        "pattern": "/Generated with .{0,30}(Claude Code|Copilot|Codex)/i",
        "message": "Remove the generated-with line."
      }
    ]
  }
}
```

The first pattern is limited to tool names on purpose: a trailer naming a human
co-author still passes. Put the repository's reason in `message`, because the
agent reads it right when the commit is refused.

### Require a footer with a forbidden pattern

`forbidden_patterns` can only reject, but a negative lookahead turns "must
contain" into "must not lack":

```json
{
  "pattern": "/\\A(?!.*^Refs: [A-Z]+-\\d+)/ms",
  "message": "Add a footer line such as `Refs: PROJ-123`."
}
```

## Prove the rules still work

An installed, current hook can still enforce the wrong thing: a pattern that never matches, or a backslash lost on
the way into JSON. `init doctor` already checks that the hooks are active and current; it cannot know what the rules
are meant to do. Declare that next to the rules:

```json
{
  "commit_msg": {
    "required_section": "WHY",
    "forbidden_patterns": [
      {"pattern": "/^\\s*Co-Authored-By:.*assistant/im", "message": "Remove the assistant trailer."}
    ],
    "examples": {
      "pass": ["fix(parser): reject empty input\n\nWHY:\n- Empty input crashed the tokenizer.\n"],
      "fail": ["fix(parser): reject empty input\n\nWHY:\n- Empty input crashed the tokenizer.\n\nCo-Authored-By: Some Assistant <noreply@example.test>\n"]
    }
  }
}
```

```bash
vendor/bin/agent-loop githooks verify
```

`verify` prints `Commit message examples verified: 1 pass, 1 fail.` and exits 0. It exits 1 and names the example when a
`pass` message is rejected or a `fail` message is accepted. `init doctor` and `init status` show the same result as a
`Git hook rules:` line (`[OK]`, or `[WARN]` with the first mismatch); a project without `examples` gets no line. Keep
one `fail` example per `forbidden_patterns` entry so that a rule that stopped matching turns the check red.

## How the examples were checked

The cases below were run through `CommitMessageValidator` built from exactly
these settings (conventional header, `WHY` section, the three trailer patterns
and the footer pattern):

| Message | Result |
| --- | --- |
| valid header, `WHY` bullet, `Refs: PROJ-12` | passes |
| same without the `Refs:` footer | blocked by the footer pattern |
| same plus an AI co-author trailer | blocked |
| same plus a `Session:` link | blocked |
| same plus a "Generated with ... Claude Code" line | blocked |
| same plus a human `Co-Authored-By:` | passes |
| header `Fixed things` | blocked by `header_pattern` |
| `docs(readme): fix typo` without `WHY`, with `Refs:` | passes (trivial header) |
| `WHY:` with the single word `cleanup` | blocked as vague |

To test a rule before committing, write a message to a file and call the hook
directly; the exit code is 0 for a pass and non-zero for a block:

```bash
vendor/bin/agent-loop githooks commit-msg /path/to/message.txt
```

Put the file in a directory you own (for example one from `mktemp -d`); a fixed
name in a shared `/tmp` can belong to another user or session.

## Ground the title and WHY before committing

The Loop development repository requires a non-empty WHY, rejects exact generic
titles and an unresolved WHY placeholder, and declares executable pass/fail
examples. A WHY counts as empty when it holds only references: Git trailers
such as `Refs:`, `Co-Authored-By:` or `Signed-off-by:` (inline, bulleted,
indented or without a space, and with any key, for example `Bug: #1184`), bare
tickets (`#1184`, `GH-1184`, `owner/repo#12`, `Fixes #1184`, `issue 1184`, `PR 77`),
links, commit ids (`0123abcd`, `commit 0123abcd`), and any value after a
pointer or id key (`Refs:`, `References:`, `See-also:`, `Change-Id:`,
`Claude-Session:`) or an identity key (any `*-by` trailer; a bare `Name <mail>`). A bare ticket is not a reason; put the reason
before the trailer block. The validator checks this itself, so no
`forbidden_patterns` regex is needed. A line with words of its own, such as
`PHPStan: reported ...`, `CI: failed on main because ...` or
`Fixes: the tokenizer crash on empty input.`, is an ordinary reason. WHY ends at
`EVIDENCE` (or another `section_headers` entry) or a bare all-caps `KEY:` line,
and a later `WHY:` section adds to the first. `fixup!`, `squash!` and `amend!`
commits are exempt because autosquash folds them into a commit that carries a
WHY, and Git's own `Revert "..."` and `Reapply "..."` messages are exempt so a
conflicted `git revert --continue`, or reverting a revert, still completes.
Amending or re-committing an older commit that has no WHY (for example
`git commit --amend --no-edit` or a conflicted cherry-pick) needs a WHY added
to its message. These are structural checks: they cannot tell a true reason
from an invented one. Consumer repositories still choose their own rules.

For developer-facing changes, inspect the exact commit selection, including
partial staging, and the authorized task or decision evidence. Describe what
actually changed in the title and why it was wanted in the body. A reproduced
failure, an explicit developer request, a documented constraint or a confirmed
review finding can ground the reason. A plausible benefit inferred from a diff
is not the same as the developer's actual intent.

When the reason or intended outcome remains materially unclear after bounded
investigation, stop the affected commit and ask the developer a specific
question, even in autonomous mode. Preserve the work and reuse a recorded
answer where applicable. Do not invent a reason, self-answer, or bypass the
hook. This is agent guidance, not a guarantee that Git can detect deception:
a fabricated but well-formed WHY can still pass deterministic validation.
A successful examples check says nothing about the truth of a message.

For manual commits, use the same message convention; there is no required
model, task ID, or additional runtime interaction in the hook. The commit-msg
rules apply as soon as the configuration changes; only the pre-commit checks
need a re-trust. When the project hook configuration changes, review the new
bytes before re-trusting them with the existing `githooks trust` command.

## Rejection record for headless consumers

A headless consumer, such as agent-loop-runner, sees only that `git commit`
exited non-zero. So that it does not have to parse the hook output above,
`githooks commit-msg` leaves a typed record of each refusal:

- **Where.** At `git rev-parse --git-path agent-loop-commit-msg-rejection.json`,
  inside the Git directory. It is never committed, and each linked worktree has
  its own record, under `.git/worktrees/<name>/`.
- **When.** Each `commit-msg` run first removes any earlier record. Only a
  rejection by the validator writes a new one. An accepted message, a skipped
  merge commit or a hook error (a missing message file, an invalid config)
  therefore leaves no record. A commit that never reaches `commit-msg` leaves an
  older record in place. Examples are a commit stopped by a failing `pre-commit`
  check, `git commit --no-verify`, a non-editing cherry-pick or rebase, and
  plumbing such as `git commit-tree`. Compare `head` with the current HEAD
  before relying on a record.
- **Best effort.** The write is atomic (a temporary file, then a rename), and a
  failure is silent. It never changes the hook's exit code or output. A consumer
  that finds no record treats the refusal as unclassified.

The record is version 1 of the schema `agent-loop.commit-msg-rejection`:

```json
{
    "schema": "agent-loop.commit-msg-rejection",
    "schema_version": 1,
    "verdict": "reason_missing",
    "required_section": "WHY",
    "head": "<commit id, or null on an unborn branch>",
    "staged_tree": "<git write-tree of the index the hook was handed, or null>",
    "violations": ["WHY section holds only references or trailers (...)", "..."],
    "recorded_at": "2026-11-29T08:00:00+00:00"
}
```

`verdict` comes from `CommitMessageValidator::verdict()`, which applies the same
rules as `validate()` and returns its exact strings as `violations`:

| `verdict` | Rules |
| --- | --- |
| `reason_missing` | The required section: no body, no section, an empty section, a section that holds only references, or a brief and vague one. |
| `other_rejection` | The header (empty or not matching `header_pattern`) or a `forbidden_patterns` match. |

An accepted message is `accepted` and is never recorded. The kind is
structural: `reason_missing` means a human has to supply the reason. It never
says that a stated reason is true, and it authorizes nothing.

`staged_tree` is the exact selection being committed. Inside the hook, Git
points `GIT_INDEX_FILE` at that index. For `git commit -a` or `git commit
<path>`, this is a temporary index, so it can differ from the real one. The
generated `commit-msg` wrapper does not pass `GIT_INDEX_FILE` into a container.
A container hook therefore sees only the default index, which Git holds locked
during such a commit, and records `staged_tree: null` instead of a wrong tree. The
violation lines are evidence for a human only. Branch on `verdict`, never on
their wording.

Read the record through the typed API, not the file:

```php
use voku\AgentLoop\GitHooks\CommitMessageRejection;
use voku\AgentLoop\GitHooks\CommitMessageRejectionStore;
use voku\AgentLoop\GitWorkTree;

$latest = CommitMessageRejectionStore::latest($worktreeRoot);
if ($latest instanceof CommitMessageRejection && $latest->isReasonMissing()) {
    // Same parent and same staged selection as at the refusal.
    $unchanged = $latest->head === GitWorkTree::headCommit($worktreeRoot)
        && CommitMessageRejectionStore::stagedTreeMatches($worktreeRoot, $latest);
    // ...
}
```

- `latest()` returns `null` when there is no record, or outside a Git worktree.
- It returns `UnreadableCommitMessageRejection` for a record it cannot trust,
  and uses nothing from such a file. Its `reason` is one of:
  - `unreadable_file`;
  - `malformed_json`;
  - `unsupported_schema`, an unknown schema, or a `schema_version` other than
    the integer `1`;
  - `invalid_record`, a missing or malformed field.
- `stagedTreeMatches()` compares `git write-tree` of the caller's current index
  with `staged_tree`. It returns false when either side is unknown. It does not
  compare HEAD: the example above compares `head` too.
- `currentStagedTree()` returns the current value, or null when it is unknown:
  - with unmerged entries;
  - when `GIT_INDEX_FILE` is not set and `index.lock` exists, because another
    Git process is changing the index.

These calls inherit the caller's `GIT_*` environment. They run `git write-tree`
on a private copy of the index, so the real index is never locked or rewritten.
Like `git commit`, they add tree objects to the object database, and they
change no ref.

## Limits

- The hook runs only where `core.hooksPath` points at the generated hooks
  directory. `git commit --no-verify` and plumbing commands skip it, so a rule
  that must hold needs the same check in CI.
- It validates commits, not merge request or pull request text. Descriptions that
  GitLab or GitHub generate from the commit messages inherit what the commits
  contain.
- Patterns are PCRE and run on the cleaned message; test any new one against a
  passing and a failing message before relying on it.
