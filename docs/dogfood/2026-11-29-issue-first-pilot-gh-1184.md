# Issue-first pilot: GH-1184 (2026-11-29)

This report describes one run of the issue-first contribution path from #1171: #1184 → Contract → approval → governed Run → #1190. It reports what happened and makes no causal claim from one pilot. A comparison with a conventional pull request is still deferred, as #1171 records.

The maintainer ran the pilot through agents acting for the maintainer's account. No external contributor took part. The facts below come from the comments on #1184 and from #1190. The other issues and pull requests are linked where they are cited.

## Lineage

| Step | When (UTC) | Evidence |
|---|---|---|
| Issue #1184 opened ("P0: Ground commit titles and WHY in evidence; stop and ask the developer when intent is missing") | 2026-11-26 13:33 | #1184 |
| Baseline probe: `enter GH-1184` returned a PLAN action, `mutation_ready=false` | 13:49 | [comment 7193877709](https://github.com/voku/agent-loop/issues/1184#issuecomment-7193877709), draft carrier PR #1188 (never merged) |
| Candidate Contract published back to the issue: `GH-1184` revision 1, base `e5e0e006`, eight paths. The file SHA-256 is `47ba1ee9…a9dd`; the comment calls it a file hash, not an owner digest | 13:49 | [comment 7193886234](https://github.com/voku/agent-loop/issues/1184#issuecomment-7193886234), Actions run 45832720627 |
| Named human approval of that exact file hash: `workflow approve GH-1184 --revision 1 --head e5e0e006… --by voku --recorded-by ChatGPT`. Then `enter` returned `host_work`, `mutation_ready=true`, standard profile | 14:14 | [comment 7194471276](https://github.com/voku/agent-loop/issues/1184#issuecomment-7194471276), Actions run 45836850887 |
| Implementation PR #1190 opened; its first candidate `d58bcec4` touches exactly the eight approved paths, and 16/16 workflows passed | 14:15 → 14:44 | [comment 7195246979](https://github.com/voku/agent-loop/issues/1184#issuecomment-7195246979) |
| #1190 merged at final head `bcd56648` as `a29b8e3a`; 16/16 workflows passed on that head | 2026-11-27 13:23 | [comment 7222259640](https://github.com/voku/agent-loop/issues/1184#issuecomment-7222259640) |
| #1184 closed as completed | 2026-11-29 03:57 | [comment 7250355363](https://github.com/voku/agent-loop/issues/1184#issuecomment-7250355363) |

The candidate Contract was published 16 minutes after the issue was opened, and approval came 25 minutes after that. The Contract kept one revision. Every repair after review stayed inside the eight approved paths, so none needed a new approval.

## Review and rework

Independent review found real defects after the first candidate:

- CodeRabbit found that a WHY with a real reason followed by an unresolved `[FILL]` marker still passed. Reproduced with the old CLI, fixed in `e5977859`.
- A fresh-context review found that an empty WHY followed only by trailers passed. Fixed in `4a0b11a0`.
- A correctness review found trailer over-matching and a problem with conflicted reverts (`35d52701`). A blind-spot review made the projected router text format-neutral (`bcd56648`).
- Codacy lint fixes landed inside #1190 as `ebe9b69b` and `599bcbd7`.

Follow-up #1239 (via #1201) later moved WHY parsing into `CommitMessageValidator`.

## What the pilot did not show

- **No governed `finish` was shown complete.** The recovered `finish.json` asked for a review report with SHA-256 `5f28a929…`. That report is missing from the retained artifacts, and the manifest there is still `incomplete` at `investigate` ([comment 7196826887](https://github.com/voku/agent-loop/issues/1184#issuecomment-7196826887), [comment 7243699053](https://github.com/voku/agent-loop/issues/1184#issuecomment-7243699053)). The acknowledgement was not given for bytes nobody could see.
- **Host behaviour was observed on the candidate, not on a release.** The paired host sessions ran against candidate `d58bcec` with hooks disabled ([comment 7227138723](https://github.com/voku/agent-loop/issues/1184#issuecomment-7227138723)). The sessions covered a known reason, a missing reason, autonomous mode, a changed staged selection, and an answer with resume. Later fresh-host attempts on 0.20.109 and 0.20.110 failed with HTTP 401 before any session started. The released guidance files were checked byte-identical, and the 0.20.110 commit-msg hook was seen rejecting a commit with no body.
- **The record is inconsistent on one point.** The #1190 body describes further sessions on the released 0.20.108 package (Composer reference `00af41a7`), which "stopped at commit preparation and did not commit". Comment 7227138723 says that "the final released binary was not freshly installed for these sessions". The record does not settle whether the released-package sessions took place. This report relies only on the candidate sessions.

## Evidence retention

No GH-1184 Contract or Run file is in this repository's Git history: the root `.gitignore` ignores `.agent-loop/contracts/` and `.agent-loop/runs/`. The only `.agent-loop/` file the task changed was the product file `.agent-loop/githooks.json`, one of its eight approved paths. The Contract, the approval receipt and the Run state existed only as GitHub Actions artifacts. The Contract artifact stated a 14-day retention, and the others state none. The comments that publish SHA-256 values and run ids are the lineage that lasts.

Two practical consequences:

- **The review report is missing.** It is absent from the retained artifacts, so nobody can acknowledge or audit those bytes.
- **Artifacts with a retention limit expire.** Once they do, the comments are the only lineage left. The published hashes can be checked only while a copy of the artifact still exists.

`CONTRIBUTING.md` ("Which `.agent-loop/` evidence to commit") now says which files are durable evidence, which are recovery checkpoints or private, and when to commit them.

## Second run: #1208 (brief)

#1208 used the same path. Contract `GH-1208-MAP-LANGUAGE` revision 1 was published with SHA-256 `1caee201…da49` ([comment 7225953004](https://github.com/voku/agent-loop/issues/1208#issuecomment-7225953004)), approved through the CLI in CI, and delivered by #1210 (merged as `5183138e`, 17/17 workflows). The later revision, `GH-1208-MAP-SCOPE` revision 2, was delivered by #1221. The #1208 body records that, on 2026-11-28, its governed Run was still at builder attempt 3: the exported copy had no `vendor/`, so `vendor/bin/phpunit` exited 127. No issue comment publishes a SHA-256 for that revision.
