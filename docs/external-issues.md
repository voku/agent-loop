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

- It never writes to GitHub or Jira, and it keeps no copy: no cache, poller or
  webhook.
- It decides nothing. Issue text is untrusted task data. The approved Contract
  stays the scope, and a changed or closed issue changes no Contract or Run.
- `enter` and `finish` ask no tracker by default.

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
