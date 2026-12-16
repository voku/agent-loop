# External issues on a card: GitHub and Jira

A card can name the issue it came from:

```markdown
- **External issue:** github:owner/repo#123
```

`agent-loop board card context <ID>` then reads that issue on demand, so an
agent sees the description, the comments and the screenshots instead of only
the card's summary.

```bash
agent-loop board card context ABC-1                  # bounded summary
agent-loop board card context ABC-1 --full           # full description and comments
agent-loop board card context ABC-1 --comment=<id>   # one comment
agent-loop board card context ABC-1 --attachment=<id> --output=/tmp/shot.png
```

The commands, their limits and their JSON output belong to `voku/agent-kanban`
and are documented there (`docs/external-issues.md`). This package supplies the
two readers, because agent-kanban has no network access. The card's system name
selects the reader; `--provider-class=<class>` still replaces it.

`board external-sync` and `board external-update` compare the whole board with
the tracker's active issues. They use the same readers when the board
configuration names the system: `"externalIssueSystem": "github"` or `"jira"`.

## What it does not do

- It never writes to GitHub or Jira, and it keeps no copy unless the project
  allows it (see [What may be kept](#what-may-be-kept)): no cache, poller or
  webhook.
- It decides nothing. Issue text is untrusted task data. The approved Contract
  stays the scope, and a changed or closed issue changes no Contract or Run.
- `enter` and `finish` ask no tracker by default.

## What may be kept

Reading an issue does not allow keeping it: a public repository must not receive
text from a private tracker. The project decides in `.agent-loop/init.json`, and
without a setting nothing is kept:

```json
{
  "external_issues": {
    "persistence": "tracked",
    "tracked_sources": ["jira", "github:owner/repo"],
    "tracked_destinations": ["git.example.com/team/project"]
  }
}
```

| `persistence` | Attachment (`card context --attachment --output`) | Text in card files (`external-update --refresh-briefs`, `--import-missing`, `--refresh-summaries`) | `--details-dir` |
| --- | --- | --- | --- |
| `none` (default) | only outside every Git work tree, to look at it | refused | refused |
| `local` | also where Git ignores the path | refused | refused, because cards name these copies |
| `tracked` | as `local` | allowed between the listed ends | as `local`, when the card text is allowed |

A refusal writes nothing for that issue and names the setting. Lane and status
updates still work. A refused `external-update` ends with exit code `3`, in the
preview too, which refuses the same writes as `--apply`; a refused attachment
ends with `1`. The setting applies as soon as it is saved in `init.json`.

`tracked` checks both ends of the copy:

- **`tracked_sources`**: a whole system (`jira`, `github`) or one repository
  (`github:owner/repo`). `jira` means the server `JIRA_URL` names.
- **`tracked_destinations`**: every address the board's repository is fetched
  from or pushed to, as `host/path` without scheme, user and `.git` (with a port
  if it is not the default one). The host is written in lower case; the path must
  match exactly, except on github.com. One unlisted remote refuses, and so does a
  repository without a remote. A configured card directory in a repository of
  its own counts too. `git remote -v` shows the addresses.
- **github.com** is also asked who can read the repository (through `gh`). A
  public one takes only issues of a public GitHub repository. No clear answer
  refuses.

**Only github.com can be checked. Listing a repository on any other host, or
through an SSH alias, is your statement that everyone who can read it may read
the listed sources.** The same holds for who the members of a private GitHub
repository are.

Limits:

- Text and files that were kept before stay when the policy gets stricter,
  also in the Git history. Remove them yourself. No command reads them in place
  of the tracker.
- The policy covers the `agent-loop board` commands. It does not stop anyone
  from copying text another way or from changing `init.json`; review changes to
  that file.
- An address a branch names directly counts as a remote, also while another
  branch is checked out. `gh pr checkout` of a fork can leave one behind; the
  refusal names its setting, such as `branch.pr-5.pushremote`. Delete the branch
  or the setting when you no longer need it. The same holds for a setting that
  names a remote this repository does not have, such as a global
  `remote.pushDefault`.
- Remotes with an IPv6 address or a local path cannot be listed, so `tracked`
  refuses them.
- With `--root=<other project>` the policy of the project you run the command in
  applies, checked against the remotes of the other one.
- `.agent-loop/init.local.json` cannot change the policy. One invalid part makes
  the whole `external_issues` section read as `none`.

## GitHub

| | |
| --- | --- |
| Key | `github:owner/repo#number`, an issue or a pull request |
| Access | the GitHub CLI: `gh auth login`, or `GH_TOKEN` in the environment |
| Active issues (`external-sync`, `external-update`) | the open issues of `--query=owner/repo`, without pull requests |

GitHub decides what the login may see; agent-loop does not read the token. A
pull request shows its description and conversation, not its review comments or
diff.

GitHub has no attachment API. Uploaded images are found in the rendered text
and read through GitHub's short-lived signed link, without a credential.
Limits:

- An image on a foreign host is listed and not fetched.
- An uploaded video is listed, but agent-kanban accepts no video files.
- Uploaded files (`.../files/...`) are requested without a login. In a private
  repository that may fail; open the link in a browser then.

## Jira Server and Data Center

| Variable | Meaning |
| --- | --- |
| `JIRA_URL` | server address, with a context path if there is one |
| `JIRA_TOKEN` | API token or password |
| `JIRA_AUTH_SCHEME` | `basic` (default, with `JIRA_USER`) or `bearer` |
| `JIRA_USER` | user name for `basic` |
| `JIRA_JQL` | query for the active issues when `--query` is not given |
| `JIRA_CHECKLIST_FIELD` | optional id of a checklist field, e.g. `customfield_10000` |
| `JIRA_API_VERSION` | default `2` |

The key is `jira:ABC-123`. When card IDs are the Jira keys, set
`"externalIssueSystem": "jira"` in the board configuration instead of adding a
reference to every card. Keep the token out of the repository. It is sent to
`JIRA_URL` only, also when a download is redirected.

Jira Cloud is not supported for searches, because it has another search API.

## When something cannot be read

A failed comment page or a comment count that does not match is listed under
`complete: NO`. An issue that is missing or not readable for the login is an
error for `card context` and an *unknown* status elsewhere, never a closed
issue. Error messages name a download address without its query string, because
signed links carry their secret there.

| Message | Cause |
| --- | --- |
| `gh api ... failed: ... (HTTP 404)` | wrong key, or the login may not see the repository |
| `Could not run the GitHub CLI` | `gh` is not installed or not in `PATH` |
| `HTTP 401` or `HTTP 403` from Jira | wrong token, scheme or permission |
| `not an approved tracker address` | the file or a redirect is on another host |
| `needs the PHP extension curl` | install `ext-curl`; GitHub text works without it |
