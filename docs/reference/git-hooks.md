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
| Change how the hooks run (container, paths) | `.agent-loop/init.json`, then `setup sync-githooks` |
| Fix a wrapper script in the hooks directory | Nothing by hand: `setup sync-githooks` regenerates it |
| Change the logic that applies the rules | The package (`src/GitHooks/`), with a test |

A project skill or instruction file that is installed into an agent directory
(for example under a dot-directory that is git-ignored) is a generated copy.
Edit the tracked source and run `setup install-assets` again; see
[agent-assets.md](agent-assets.md).

Without `.agent-loop/githooks.json` the hooks do nothing.

Git does not copy hooks into a new clone, so a fresh checkout has the rules but
nothing that runs them. `quick` and `enter` then warn with
`quick.git_hooks_inactive` or `enter.git_hooks_inactive` and name the command
that activates them. Run it after `finish` and before you commit, because the
hook files it writes are outside the scope of the open task. Both stay silent as
soon as Git runs any `commit-msg` or `pre-commit` hook, because that hook may
apply the rules; `setup doctor` reports whether it is current.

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
  it: `setup sync-githooks` warns and leaves it alone. Move its commands to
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
| `examples` | `{pass: [...], fail: [...]}` | Messages the convention must accept (`pass`) and must reject (`fail`). `githooks verify` and `setup doctor` run them through the same validator, see [Prove the rules still work](#prove-the-rules-still-work). |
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
the way into JSON. `setup doctor` already checks that the hooks are active and current; it cannot know what the rules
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
`pass` message is rejected or a `fail` message is accepted. `setup doctor` and `setup status` show the same result as a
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
The refusal names the trusted and the current sha256 and, when the file still
has exactly the bytes of its HEAD version, the last commit that changed it.
Otherwise it says Git did not attribute the current bytes to a commit: they
differ from HEAD, the file is untracked, or Git could not answer. Review exactly
those bytes, for example with `git show <commit>:.agent-loop/githooks.json`
(the whole file as committed) or by reading the file itself. Then
`agent-loop githooks trust --config=.agent-loop/githooks.json --expect-sha256=<current>`
records trust only if the file still has those bytes. A mismatch, a malformed
digest, a bare, empty or repeated `--expect-sha256`, a bare, empty or repeated `--config`, and any other argument
(such as a misspelled option) are refused and record nothing. A commit is only a pointer for the
review: trust always binds to the file's bytes, never to a commit or branch.

Trust is also recorded per checkout: the trust store keys it by the canonical
root of the checkout the hook runs in (#1615). A linked worktree
(`git worktree add`) is a checkout of its own, so it needs its own
`githooks trust` even when its `.agent-loop/githooks.json` has exactly the bytes
already trusted in the main checkout. Trust is never inherited between
checkouts; review the bytes in the worktree and trust them there with the same
`--expect-sha256`.

## Limits

- The hook runs only where `core.hooksPath` points at the generated hooks
  directory. `git commit --no-verify` and plumbing commands skip it, so a rule
  that must hold needs the same check in CI. This repository runs it for each
  commit of a pull request (`commit-messages` in `.github/workflows/ci.yml`).
- It validates commits, not merge request or pull request text. Descriptions that
  GitLab or GitHub generate from the commit messages inherit what the commits
  contain.
- Patterns are PCRE and run on the cleaned message; test any new one against a
  passing and a failing message before relying on it.
