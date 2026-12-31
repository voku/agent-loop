# Human authority

`agent-loop` keeps humans at authority boundaries without turning them into shell-command remote controls.

The executable lifecycle result is authoritative. This document describes the supervision boundary; it does not decide when a gate is satisfied or what action comes next.

## Human-owned decisions

When the lifecycle returns `next_action_kind=decision_required`, the agent must present the exact current decision subject and supporting evidence.

Typical human-owned subjects include:

- approval of the exact durable task intent;
- a material change to Goal, scope, acceptance criteria, or non-goals;
- acceptance of meaningful risk;
- destructive or irreversible choices;
- another authority-bearing decision explicitly surfaced by the lifecycle.

The examples are not a second gate list. The current lifecycle result decides whether human authority is required.

A project can opt in to one exception for scope: files matching the focused-test globs in `.agent-loop/init.json` `contract.focused_test_paths`, as committed at the Contract's base commit. A `workflow plan --supersede --add-scope` that adds only such files carries the current revision's approval forward, when the Run lifecycle allows it: the approved revision uses the `standard` execution profile with no task reviewer override (`workflow execution-profile --reviewers`), and its Run was not retired or closed. Otherwise the new revision has no `approval_carried_from_revision` and needs your approval like any other. `workflow plan` warns when owner state could not be read or the committed `focused_test_paths` config has a problem, and it names the reason when the current Run refuses the carry (for example a recorded Learning decision or a recorded but unapplied Attention resolution); it gives no reason for the other refusals. The new revision repeats the earlier `approved_by`/`approved_at` and records `approval_carried_from_revision` and `scope_extension` with the added paths, matching globs and the agent that added them. It is not a new human approval, and it is never used for any other path. While the Run is open and keeps its Session, `enter` continues it under the carried revision at its current execution stage instead of starting a new Run; `run.json` records the step with `new_human_approval: false`, and `enter` says that no new human approval was recorded (see [lifecycle](lifecycle.md#continuing-a-run-under-a-carried-approval)). A Run whose Session is done continues in that Session, which `enter` reopens; only a Run whose Session was dropped by an earlier `workflow plan` is replaced by a new Run with a new execution plan. Once the Run recorded its Learning decision, or, while the Run keeps its Session, a human resolution of its pending Attention is recorded but not yet applied, the extension needs your approval like any other change. The approval card lists these globs as committed at the Contract base commit under `subject.focused_test_paths`, or says that none are configured, so you see which files may join later before you approve. Run manifest, `workflow status`, `workflow report` and `workflow transparency` show a carried revision's source as `approval_carried_from_revision` and as "carried from revision N" next to the approval; `workflow report` and `workflow transparency` also name the kind of carry as `approval_carry_kind` (`focused_tests` or `base_refresh`) and as "for added focused tests" or "across a base refresh". See [quick-start](../quick-start.md) for the syntax.

The agent that adds a focused test can say which acceptance criterion it claims to cover: `workflow plan <task> --by <actor> --supersede --add-scope tests/FooTest.php --add-scope-covers tests/FooTest.php=2` names criterion 2 (1-based), and `--add-scope-covers <test>=sha256:<digest>` names one by the SHA-256 of its exact text. A carried revision stores each claim by digest in `scope_extension.coverage_claims`, and chained carries keep earlier claims. `workflow plan` refuses, without writing a revision, a claim for a path that is not a carried focused test, a criterion the Contract does not have, a criterion or test path the review prompt cannot quote (including a criterion over 1024 bytes, or with a control character or any whitespace other than a plain space), a malformed value, a repeated claim, and more than 256 claims in total. A claim is the agent's unverified assertion, never evidence or approval: the blind-spot review prompt (whether `finish` or `agent-loop review blindspots` writes it), the `agent-loop review code` prompt and every review stage of the execution plan list each claim with its test path, quoted criterion and digest, and ask the reviewer to verify it and to report criteria no claim names. When the extension needs your approval instead (for example a file no focused-test glob admits), the claims are not recorded and `workflow plan` warns. It also warns when such a revision, or a plain `--supersede`, leaves out claims that the current revision holds from an earlier carry: only a carried revision records claims.

The approval card also compares the Contract's validation with the project's `contract.validation` guidance committed at the base commit, under `subject.validation_guidance`. It flags a declared check the Contract omits, an ignored executable such as `vendor/bin/phpunit` with no declared preparation before it, and an entry that is not a runnable command, such as a prose sentence. These are advisory findings for your decision. They approve, refuse and run nothing.

### Developer interview before approval

Business rules often live in people's heads, not in the code. A project can make the agent ask about them before you approve a Contract by committing `"contract": {"interview": "required"}` in `.agent-loop/init.json`. It is read as committed at the Contract base commit, like `focused_test_paths`, and is `off` by default. An unknown value counts as `required`.

While it is required, the agent first reads the evidence pack from `agent-loop workflow interview <task> --format=json`:

- the Contract's gaps;
- passages of `MEMORY.md`, `AGENTS.md` and the ADRs under `docs/adr` and `docs/decisions` that mention the scope or the goal (`contract.interview_context` changes this list);
- the bounded Map/Search leads.

The agent records the questions this evidence leaves open, each naming the evidence it rests on. You then get one `contract_interview` card per open question. On each card you can:

- answer: `workflow interview <task> --answer <id> --text <answer> --by <you>`;
- waive the question with a reason: `--waive <id> --reason <reason>`;
- request changes;
- reject the Contract.

`--waive all` waives every open question, or the whole round when the agent asked none. When the evidence already settles every business rule, the agent records no filler question. Instead it shows you the rules it verified and asks whether you waive the round; that decision stays yours.

Answers you recorded earlier count as evidence: the agent does not ask them again. An interview record that exists but cannot be read blocks approval, whether or not the project requires the round.

Approval waits until every question is answered or waived; a change request and a rejection do not wait. The approval card then lists each question with your answer under `subject.developer_interview`. The answers also appear in `workflow context`. Only what the approved Contract states binds. An answer becomes binding when the agent plans a revised revision that states it, for example as an `--acceptance` criterion, and you approve that revision. An answer the Contract leaves out stays non-binding and does not reach the execution or review briefing, whether it was left out on purpose or not. The approval card says this under `unknown`, and the agent names the consequential answers the proposed Contract does not state; request changes to adopt one. The round only reports documentation gaps: it writes no Learning proposal and changes no document.

The round runs both ways. You can ask the agent too, whatever the policy, for example before you answer one of its questions:

- ask: `workflow interview <task> --ask-agent <question> [--why <why>] --by <you>`;
- the agent responds with `--respond <id> --text <response> --evidence <ref> --by <agent>`, repeating `--evidence` for each `path:line`, `gap:<code>` or scope path it read, or naming `unknown` when nothing it read settles the question;
- withdraw your question with `--waive <id> --reason <reason>`.

Approval waits until the agent has responded to each of your open questions. A response is evidence, not authority: the record marks it `"authority": "none"`, and it decides nothing for you. Your questions do not replace the agent's own: while the policy is required, the agent still asks its questions.

## Writing a Contract yourself

An agent proposes a Contract with `workflow plan`. You can write it too, or change what the agent proposed, in a user interface that shows a form:

- `workflow propose <task> --draft --format=json` prints what the form starts with: the current Contract, or the title of the card when there is none. `replaces` is the revision it shows. `rejected` is set when somebody rejected that revision, `ends_session` when an agent works on it. It writes nothing.
- `workflow propose <task> --replaces <revision>|none --by <you> --goal <text> --scope <path> --validation <command>` writes it, with `--non-goal` and `--acceptance` as often as needed. A form shows whole lists, so a list that is left out is empty. Tags, surfaces, behavior anchors, operating prompts, the base commit and the pre-review checks stay as they were; `warnings` names what could not stay.

It is refused when another revision was written since the form was opened, and after a rejection unless `--replan-rejected <revision>` states your decision to plan the task again. The new revision is a candidate: it ends the open Session of the old one and needs approval like any other.

## Delegated Contract approval

By default a named human approves every Contract revision. A project can commit `"contract": {"approval": "delegated"}` in `.agent-loop/init.json`. Then the acting agent may approve a task's first Contract revision under its own name:

```bash
agent-loop workflow approve <task> --revision <n> --delegated --by <agent>
```

`enter` and `workflow plan` return this command as a `command_template` only when the policy allows it. The record keeps `approved_by: <agent>` and adds `approval_policy: "delegated"`. `workflow status`, `report`, `transparency` and the next approval card say "delegated approval, not a human approval"; `history` shows the outcome `delegated`. `workflow process-review` does not count it as a recorded decision.

Loop reads the setting as committed at the Contract base commit and at HEAD. A working-tree edit, or a commit inside the candidate, enables nothing. Switching back to `human` at HEAD withdraws it from every unapproved revision and stops a delegated approval from being carried to a later revision.

A named human still approves when:

- the task already holds a recorded approval or rejection (only a task's first decision is delegated);
- an interview question is open, or the interview record cannot be read;
- the Contract carries the `fast_path` tag;
- the Contract scope covers `.agent-loop/init.json`, also under another name, such as a symbolic link or a linked directory;
- `.agent-loop/init.json` as committed at HEAD is not the one at the Contract base commit;
- the Contract history cannot be read.

The approval card then names the reason in `delegated_approval_reason`. A refused `--delegated` approval writes nothing and returns the human approve command as `decision_required`. Every other decision stays with a human: interview answers, Attention, repair authorization, accepted risk, a rejection and its re-plan, and retirement. A human may still approve a revision without `--delegated`; that record has no `approval_policy`. Approving an approved revision again never changes its label.

### The project config needs a human

`.agent-loop/init.json` decides who approves a Contract. So an approval that no human gave never reaches it. This holds for `--delegated` and for `agent-loop quick`, which approves its own small Contract:

- **At approval.** `quick` creates no Contract for the file, whatever name the path uses. Plan the change with `agent-loop workflow plan`; a named human approves it. `--delegated` also needs the file to be the same at the Contract base commit and at HEAD.
- **After the approval.** The approval records what the file holds, in the working tree and in Git. Once that changes, the Run does not close: `enter`, `finish` and `workflow status` return `decision_required`, and `workflow close` refuses. An edit, a commit, a link, a move and a deletion all count, also when a commit was put back in the working tree afterwards, and also when a merge brought the change in. `--accept-risk` does not replace the decision. The question to the human is whether to undo the change or to keep it, also when a review report still waits for its acknowledgement. For a commit and for the working tree the card names the command that shows the change there; when Git cannot compare, it says why. To keep it, let a named human approve a new revision; its approval card says that the file changed. What was edited before the approval stops nothing.
- **An isolated Run** answers for its own worktree, not for the checkout that owns it. A new revision starts in a new worktree; take the changes there. The approval and `enter` name the worktree that still holds them.
- **A Run that a human approved** goes on, except one with the `fast_path` tag, which closes without a review. `finish` lists the change as outside the Contract scope, like any other file, but asks nobody: look for `.agent-loop/init.json` in the change before you merge it.

`contract.approval` is a project workflow preference. Agent Loop governs its own workflow and evidence transitions: which step it returns, which approval it records and which gates it checks. It is not an operating-system sandbox. It cannot stop an agent that edits files, commits or pushes with native tools, and it does not authenticate who ran a command or who made a commit. Selecting `delegated` means the project trusts its configured process for a task's first Contract approval; the record then says so plainly.

Loop does not enforce:

- **Who committed the setting.** Loop reads committed configuration; it does not authenticate the author. An agent that may run `git commit` can commit `contract.approval: delegated` and plan a new task on that commit.
- **Who ran a command.** `--by` is attribution, not authentication. Under either policy an agent can type a person's name into a plain `workflow approve`.
- **The value in a configuration change.** A Contract with `.agent-loop/init.json` in scope gets a human approval of its scope and goal, not of the value written later.
- **A second task ID.** A new task over the same files gets its own first approval and a Run with fresh budgets; under `delegated` no human sees it.
- **Unrecorded questions.** Loop sees only recorded questions. For a human look at requirements, commit `contract.interview: required`.
- **Selection after approval.** After any approval, any actor may select the `manual` profile or a `--reviewers` override. `review.required_reviewers` is the floor that holds. A Contract whose whole scope matches the committed `review.documentation_paths` globs defaults to `manual` and is exempt from that floor; agent instruction files (`AGENTS.md`, `CLAUDE.md`, `GEMINI.md`, `SKILL.md`, `copilot-instructions.md`) never count as documentation (#1868, decision 9). Other prompt templates are recognized only by these globs, so keep folders that hold them out of the list: under `docs/**`, a `docs/prompts/review.md` would skip review, although decision 9 keeps prompt templates under full review.
- **Native actions.** File edits outside the Contract scope (except the project config, see above), a hand-edited `contract.json`, commits, pushes, merges, releases, deployments and host permission prompts are host matters.
- **Other checkouts.** The HEAD rule is per checkout; a stale branch still says what it says.

## Choices at Contract approval

The approval card offers these choices (#1851). Each is bound to the exact revision shown; a stale revision is refused.

| Choice | What it records |
| --- | --- |
| Approve | The approval of this revision. |
| Approve and continue autonomously | The same approval, plus `autonomous` as the interaction mode of the host session: `workflow approve <task> --revision <n> --by <human> --continue-autonomously <host-session-id>`. Offered only for a bound host session with a preference directory that does not already work autonomously. Its effect names what still asks a human and how later Contracts are approved under the committed `contract.approval`. The mode grants no authority. When the mode cannot be saved after the approval, the approval stands and the error says so. |
| Request changes | A change request; a revised candidate needs its own approval. |
| Pause | Nothing. `enter <task>` shows the same decision again. |
| Reject | A rejection; only a human may re-plan the task. |
| Abandon | The rejection and the retirement of the candidate in one command: `workflow retire <task> --revision <n> --status abandoned --reason <reason> --by <human>`. Offered while the task has no Run. The working tree, Git history, board card and host chat are not touched. |

At a Contract approval that offers *Approve and continue autonomously*, that choice answers the interaction question; `enter` still returns `session_question` for hosts that read it.

## Agent-owned work inside approved authority

Once current authority permits the work, the agent should normally handle model and implementation mechanics itself: repository navigation, filling model-owned command templates from current evidence, implementation choices inside scope, validation repair, and other delegated actions returned by the lifecycle.

Do not ask a human to approve a shell command merely because the agent can execute it, and do not fabricate approval merely because continuing would be convenient.

### Who decided and who recorded it

A decision record names the decision-maker in its existing actor field (`approved_by`, `rejected_by`, `acknowledged_by`). When someone else enters that decision, for example an agent recording a human's explicit approval from the chat, the recording command takes `--recorded-by <recorder>` (`workflow approve`, `workflow reject`, `workflow request-changes`, `quick`, and `finish --reviewed-report-sha256`). The record then also stores `recorded_by` and `authority_evidence: {"status": "self_asserted"}`.

Both fields are attribution, not authenticated identity: nothing verifies that the named human decided or that the recorder is who it says. `self_asserted` is the only status any command can write; `workflow status` shows it as "recorded by <recorder> (self-asserted, not verified)". A record without the fields only means that no separate recorder was declared, not that the decision-maker entered it. Records written without `--recorded-by` are byte-identical to earlier versions.

## Notes on lines of a change

Reading a change, you often want to say something about one line. `line-notes` keeps such a note until the agent has dealt with it. A user interface can write it for you, and any agent can read it:

```bash
vendor/bin/agent-loop line-notes add --file src/Cart.php --line 42 --text 'This breaks when the list is empty.' --by <you> --task TEAM-123
vendor/bin/agent-loop line-notes list --task TEAM-123
vendor/bin/agent-loop line-notes done <note-id> --by <agent> --answer 'An empty list returns 0 now.'
```

- A note follows its line while the file around it changes. When the line itself was changed or removed, `list` says so instead of pointing at other code.
- `enter` and `finish` tell the agent how many notes of the task are open. A note approves nothing and blocks nothing: a task can finish with open notes. To stop a change, use the decision that is open for it.
- `list` shows the open notes, `list --all` also the answered ones. `remove <note-id>` takes a note back. Notes are not committed.
- For a change in another worktree, for example that of an isolated Run, name it with `--workspace <directory>`. When that worktree is removed, the note goes on in the project itself.
- `list --format=json` gives `notes`, each with `id`, `status` (`open` or `done`), `task`, `workspace`, `file`, `side` (`old` for a line the change removed), `line`, `current_line`, `place`, `quote`, `text`, `by`, `at` and `answer`. `place` is `same`, `moved`, `changed`, `missing`, or `removed` for a line of the old side. `removed_workspace` names the worktree of the note when it no longer exists.

What the tools of the project say about single lines, in every language, is shown by [`agent-loop analyzers`](../reference/analyzers.md).

## What evidence should return to the human

For non-trivial work, report concrete evidence rather than confidence:

- what changed and why;
- the validation or other decisive evidence actually observed;
- any current blocker or human-owned decision;
- the current lifecycle outcome, including the next action when work is not complete.

Claims such as CI being green, a pull request being merged, or a release being shipped require current evidence.

## Presenting a human decision

A useful decision request makes the authority boundary visible without asking the human to reconstruct repository state or operate the agent's shell.

A decision request carries, in this order:

1. the exact decision subject surfaced by the current lifecycle result;
2. the smallest evidence that materially bears on that decision;
3. the consequences of the available choices when they are not obvious;
4. the decision the human actually owns.

Do not replace the subject with a generic question such as "continue?" or "approve?". Do not include routine agent-owned commands as choices merely because they happen next mechanically.

Every decision card leads with three owner facts: `question` (the decision in one line), `goal` (the Contract goal, `null` when the owner holds none) and `blocked` (what waits on your answer). The owner card never carries a recommendation, a benefit or a cost estimate.

While a decision is pending, the text the CLI prints (`enter`, `finish`, `workflow plan`, and `pipeline status` while a pipeline waits on Attention) is short: the command's header rows, the brief described below, then each choice's exact command once under `Commands:`. Warnings, hook results, disagreements and learning precedents still print. The full card (`Details:`), the Contract details, the session question and the context print only with `--details` on `enter`, `finish` and `workflow plan`, after the brief. With `--format=json`, `--details` adds the complete card (`human_decision.card`) and the brief's blocks.

When that text goes straight to a terminal, agent-loop lays the same brief out for it:

- The question is the first row, after `?`.
- From 72 columns on, each label stands in its own column with its value beside it. A label wider than 28 columns takes a row of its own. On a narrower terminal every label does, and its values are indented.
- Rows wrap at the terminal's width: `COLUMNS` when it is set, else what `stty size` reports, else 92. A path, a glob or a command that is a value of its own stays whole on one row. So does a command inside a sentence: one in backticks, an `agent-loop` command, and the command a warning names. A stage's own message is the exception: no part of it is kept whole. A command that does not fit the rest of its row starts the next row. One wider than a row takes a row of its own and runs past the terminal's edge instead of being split, so it still copies as one line.
- Each choice prints once with its command instead of the `Commands:` block. A command longer than the row continues near the left edge after ` \`, so pasting the rows runs the same command and a Contract digest fits an 80-column terminal. A row never ends inside a quoted argument. A choice without a command shows its effect. An effect the brief states for one choice prints with that choice.
- When the card has more rows than the terminal (`LINES`, else `stty size`, else 24), it ends with a short form below the choices and their commands: a rule, the question again, the first two rows of the goal, the task and revision, the labels of the choices without their commands, and the full-card command, which then prints there and not above the rule. A Contract approval adds how many files and acceptance criteria it covers, and a card with warnings adds how many. A row of the choice labels ends between two labels, not inside one, unless a label with the ` ·` after it is wider than the row.
- The decision is the last thing the command prints, so the end of the output says what is being decided. The rows that follow the decision in plain output come before it on a terminal: the status rows of `pipeline status`; the `[WAIT]`, `Attention ID:` and `Resolve:` rows of a pipeline command that stops on Attention; and everything else `enter`, `finish` and `workflow plan` print beside the decision (for example review results, Map evidence, warnings, hook results, disagreements, learning precedents and Learning maintenance notes). The note that the text needs translating stands above the card. With `--details` the order is the plain one: that note and the full card follow the brief, and the other rows follow them.
- Colour marks the question (bold), labels (dim), paths and commands (cyan) and warnings (yellow, after `⚠`). Set `NO_COLOR` to any non-empty value for the same layout without colour; a terminal that reports `TERM=dumb` gets none either.

Output that is not a terminal (a pipe, a file, a buffer a program reads the output into) gets the plain rows described below. To get them at a terminal, pipe the command, for example `agent-loop enter <task-id> | cat`. A program that runs the CLI on a pseudo-terminal is a terminal to agent-loop and gets this layout; a host reads the brief from `--format=json` instead.

agent-loop also writes the short form of each decision once, as `human_decision.brief`: the question first, then what your answer authorizes and the choices, wrapped for a terminal. A blank line separates its sections: the decision, the scope, what is proposed, the facts, the choices. The approval of a Contract revision after the first has one more, between what is proposed and the facts: what differs from the earlier revision. A Contract approval leaves out what every approval says alike (`Blocked:`, the standing note on what agent-loop does not know, each choice's effect) and names its choices on one line; the full card keeps them. One effect is stated: when `Approve and continue autonomously` is offered, its row says what it does and whether later Contracts still need a human approval, because that depends on the committed approval policy. Any other decision lists each choice with its whole effect. `width` (92) is the target row width in display columns, not a guarantee: a path, a command or a word longer than a row keeps a row of its own and is not broken. Left out are identifiers, default policy, exact repeats, the choice commands and what the agent checks before it asks (of the recorded interview, the questions a human answered print with their answers, the rest is counted). A Contract approval prints the Contract's attribution text under `Contract attribution text (self-asserted, not authenticated)`, the owner's `Clarify before approval:` note when that text may conflict with what was approved before (an earlier revision was approved), and the selected operating prompts with their arguments. Three values are cut where marked: a stage's own message after four rows (a clarification is shown whole), the goal of a decision that is not a Contract approval after two, and an entry a revised Contract added, in the list of its differences, after one. The last line names the command that prints the full card: `agent-loop enter <task-id> --details`. The same entries come twice more: `brief.markdown` is GitHub-flavored Markdown (bold labels, lists, code spans for paths and commands, the proof as a table, every other character escaped; `brief.render.allowed` names the constructs it uses), and `brief.blocks` holds them as typed sections for a host that renders its own layout. An agent does not send this text. It gets it as context together with `brief.rewrite`, the reply of a person who asks "What?", and explains the decision again with the `developer-communication` skill: what it is about, what happens today and why it needs an answer, what changes (as a small before/after table when that is known), what a yes allows, and every limit, warning, risk and open question that could change the answer, then the exact question, what each choice does and the full-card command. Tests, experiments, checks, file lists and identifiers stay out unless the answer depends on them. agent-loop does not check the agent's version; it says that these are the agent's words and that the answer applies to the full card. The brief itself comes when you ask for it, and agent-loop's text output always prints it. The agent writes in the language agent-loop resolved, or in the one `brief.translate_to` names when agent-loop has no catalog for it; the chat language does not change it. Below its version the agent adds one line that starts `My advice (not agent-loop's):` and names its evidence, or says `none`. While a decision stays open, the agent ends each message with the question of every open decision (its first brief line, joined with that line's indented rows).

The brief of a first Contract approval:

```text
Decision: Approve Contract DEMO-1 revision 1?
Goal: Add a bar() method to Foo.

May change: src/Foo.php
Out of scope: No other class changes.

Acceptance criteria: Foo::bar() returns the string bar.
Validation: php -l src/Foo.php

What approval authorizes: work only within the Contract scope. It does not approve the
  implementation, validation results, or Learning.

Choices: Approve · Request changes · Pause · Reject · Abandon
Full card: agent-loop enter DEMO-1 --details
```

The approval of a revision after the first reads without the earlier revision. Below the question, `Why now:` says in one entry which revision this one replaces or answers. The complete current Contract follows as above: goal, what may change, what is out of scope, acceptance criteria, validation. Only then comes what differs from the earlier revision, as one block named after it (`Changes since revision 1`), above `What approval authorizes`. In that block an added non-goal, acceptance criterion or validation command takes one row and ends with ` …` when it is longer, because the Contract above states it whole. The row ends at a word; an entry whose first word does not fit on the row is cut inside that word, so the row shows how the entry starts. An added scope path is shown whole, because a cut path names no file. The replaced goal, a removed entry and every other difference stay whole, because they stand nowhere else. A first revision has no such block.

`brief.markdown` and `brief.blocks` carry the same entries in the same order. The full card (`--details`) lists the differences once, in its last block `Changes since revision 1 (new revision 2):` below `Contract details:`, where each of those added entries except a scope path takes one row as well. The decision page of `agent-loop workflow explain <task-id> --card` shows `Why now`, the goal, the scope, what is excluded, the acceptance criteria and the planned checks before its `Changes since revision 1` block. In the card's JSON, `why_now.changes` keeps every difference whole; `why_now.previous_revision` names the earlier revision and `why_now.restated` the indexes of the entries a rendering may cut.

#### What a person reads before a Contract approval

`brief.human` is the same brief for the person who decides. The text output of agent-loop prints it, and an agent writes its version from it. `brief.lines`, `brief.markdown` and `brief.blocks` keep every entry, for agents and for hosts that read them today. In the JSON of `enter`, `finish`, `workflow plan` and `workflow status <task-id>`, `human.lines` and `human.blocks` come only with `--details`.

It differs from the full list in three ways:

1. Between the question and the Contract stands the agent's saved [decision explanation](decision-explanations.md): why the change is needed, what is built, why this way, what stays open, and [what changes as a table](decision-explanations.md#before-and-after). A row tells you how to [ask for a diagram](decision-explanations.md#ask-for-a-diagram), or that the page already shows one. agent-loop checks none of it, so every label names the agent, and in Markdown the whole part is a quote. One sentence then says that you approve only the Contract. When the project asks for an explanation and none is saved, a row says so.
2. These entries are left out, and only these:
   - test files, as `contract.focused_test_paths` names them at the Contract base commit, and those patterns. Both are shown when a pattern does not look like one for test files or agent-loop warns about one. When the change is only about tests, the files under `May change` are shown;
   - validation commands that the project declares itself (`contract.validation`). When the project's own checks run all its tests before each review (`phpunit`, `paratest` or `pest` without a path and only with options that agent-loop knows to leave no test out, so not with `--exclude-group`; or a Composer script called `test` or `ci`), also a command that only runs such test files with one of these tools. Each kind has its own count, so you can tell a Contract that runs a test of its own from one that does not;
   - the checks before each review, when they are the project's own;
   - the project's review policy and workspace;
   - added entries of these kinds among the differences from the earlier revision, unless there is no other difference;
   - who planned and approved a revision, when each is one word such as `agent`, with the note to compare that text with the criteria.

   When `.agent-loop/init.json` is not the one of the earlier revision, or cannot be compared with it, none of its settings is left out, and a sentence says so. Not every setting of that file is on a card: look at the file then.
3. The row `Not shown here` counts what is left out, by kind. Your approval covers it too.

Everything else is shown, also an entry that a later version adds: goal, files, what is out of scope, acceptance criteria, every other validation command, operating prompts, warnings, unknowns, every interview question with its answer or why it was waived, why a delegated approval does not apply, the checks left to external CI, the CI jobs that stand for a command, the differences from the earlier revision and what the approval authorizes.

What you give up: where the project names its test files in `contract.focused_test_paths`, this text usually lists none of them, and it does not tell you that somebody changed a project setting between two tasks, or between earlier drafts of a plan that was never approved: it then compares only with the draft directly before. It also does not know what `phpunit.xml` or a Composer script leaves out of the project's own test run. The full card shows the settings as they are now.

You never need to type a card's command. Answer the agent in chat, with a choice's label or in your own words: an agent shows you the choices without commands, runs the choice you made from the result it showed you and records you with `--by` and itself with `--recorded-by` where the command supports it. That also works from a phone or a remote session, where a command cannot run. Ask the agent when you want to see the exact command. When several decisions are open, name the task in your answer.

When the decision needs more than the card, an agent can write a decision explanation: verified facts, assumptions, unknowns, alternatives, diagrams and an optional advisory preference. `agent-loop workflow explain <task-id> --from <file>` shows it next to the authoritative card as offline HTML, terminal text or JSON, and marks it stale or unlinked when it no longer matches the pending decision. With `--save` it is kept for the task, so a host such as agent-ui can show it next to the decision card. See [decision-explanations.md](decision-explanations.md).

For Contract approval, `agent-loop enter` renders the exact candidate, the
scope of approval, and what the available responses do. It offers three
distinct responses:
approve the exact revision, request changes and keep it unapproved, or decline
and leave the task blocked. Each response has its own command on the card:
`workflow approve`, `workflow request-changes` and `workflow reject`, all bound
to the exact revision and taking the named human as `--by`. A change request and
a rejection both end that revision without approval; the Contract records which
one it was (`rejection_kind`), and the next revision's card names the kind, the
actor and the reason. Record a response only when that human gave it. A
recommendation is not approval and must never be recorded as the human's choice.

The two kinds continue differently. After a change request, an agent may prepare
the revised candidate: the next action is the `workflow plan --supersede`
template, and that candidate still needs its own approval. Until then `enter`,
`workflow status`, `workflow context` and `workflow report` name who asked for
changes on which revision, with the reason marked as the person's own words. A
text shows at most 1000 characters of the reason and then names
`workflow history`, which has all of it. The approval of the next revision says
that it follows the change request, not that it answers it: agent-loop does not
judge that. It also says so when no Contract field changed since then.

After a rejection (including older records that carry no `rejection_kind`), the
task stays blocked: the next action is `decision_required` with no invocation,
and the `contract_rejection` decision card names the rejected revision, who
rejected it and why. Only a human may decide to re-plan it, by passing that exact
revision:
`workflow plan <task-id> --supersede --replan-rejected <revision> --by <human> ...`.
The Contract store refuses any revision of a rejected Contract without that
revision (also for direct API callers), refuses a stale or mismatched one, and
writes nothing when it refuses. The new revision is an unapproved candidate.

The card also offers ending the task instead, with the exact command
`workflow retire <task-id> --revision <rejected-revision> --status abandoned --reason <reason> --by <human>`
(optionally `--recorded-by <actor>` when someone else enters it). It works with
or without a governed Run, so a rejected first revision no longer has to stay
blocked. The rejected `contract.json` keeps its rejection and gains
`retired_by`, `retired_at`, `retirement_reason` and, when given,
`retirement_recorded_by`; no Run is created. If a Run for an older revision is
still open (neither retired nor closed), the same call also records that Run's
ordinary retirement. `references.retirement` then carries `scope: contract` and
the retired `contract_revision`, and `workflow status`, `enter` and `finish`
report the task as `retired` with next action `none`
(`workflow status --expect retired` exits 0, and so do `enter` and `finish`;
`finish` writes nothing for a retired task and never reports it complete).
Retirement is final:
`workflow plan --supersede --replan-rejected` is refused afterwards. The owner
refuses, and writes nothing for, a change request (re-plan it with
`workflow plan --supersede` instead), a candidate or approved revision, a
`--revision` that is not the current one, a revision already retired,
`--status superseded`, and a `standing:` actor or recorder. `workflow retire`
without `--revision` still retires only the Run and changes no Contract; under
a newer rejected revision it leaves the task blocked, as before. `--by` remains
self-asserted attribution, not authentication.

Every Run retirement Loop renders, on a decision card or in a task-validity
reason, names the exact Run the human is shown:
`workflow retire <task-id> --run <run-id> --status abandoned --reason <reason> --by <human>`.
If another Run has replaced that one by the time the command runs, it fails with
`RUN_RETIREMENT_STALE`, names both Runs and writes nothing, so a decision about
one Run cannot retire its successor. `workflow retire` without `--run` retires
whatever Run is current; that manual form stays for scripts and is never
rendered. `--run` cannot be combined with `--revision`.
`WorkflowHumanDecisionService::retireRun()` takes the same expected Run id. A
host that executes a projected `retire_run` choice must pass the Run it showed
as `$expectedRunId`: `subject.task_validity.governed_run_id`, or the Attention's
`run_id`. The parameter is optional only for the manual form. A decision whose
subject reports an open Run without its id offers no retirement at all, never a
placeholder or an unbound command. The retirement store itself also re-reads
the task's current Run immediately before writing. It refuses with
`RUN_RETIREMENT_STALE`, and writes nothing, for a Run that a successor has
replaced in the meantime. The re-read and the write are not atomic and take no
lock, so a successor prepared concurrently in that short window is not
excluded.

When a governed pipeline stops for Attention (for example after its review
rounds), `enter`, `finish` and `pipeline status --format=json` all return
`decision_required` with the same `execution_attention` card. Resolving the
Attention records that you handled it and lets the pipeline continue at the
stage the card names, which may change code again within the approved scope.
The card also offers `retire_run`: the Run-bound
`workflow retire <task-id> --run <run-id> --status abandoned …` for the
Attention's Run, to end the Run instead of continuing it.

A failed final `verify` of a plan with a frozen validation policy always stops
for you (#1528): a failed validation establishes failure, not its cause. Its
card offers these ways on. `fix_then_resolve` retries validation: after you fix
the environment, `verify` runs again on the unchanged candidate, which keeps its
reviews. `retry_with_remote_ci` is for a host that cannot run the checks: it
records the same retry, and its effect names the step after it, attaching a
passed CI run of exactly the candidate with
`agent-loop pipeline remote-validation <task-id> --run <exact-candidate-ci-run-url> --by <named-human>`
(see "Validation the host cannot run" in `lifecycle.md`). That import is
refused while the Attention is pending, so the card never offers it as a
command; a failed `pre-review-validation` that stops with `runner_failed` offers
the same choice. `authorize_repair` adds `--repair` to the same command and records that
you authorize exactly one source-repair transition: the pipeline continues once
at `build` with the failing command output, and the repaired candidate passes
review again. `retire_run` ends the Run. Agent-loop refuses `--repair` before
recording anything unless this exact attempt's failed `verify` on the current
candidate is pending, and refuses a repair when the workspace no longer holds
that candidate (name the Run's worktree with `--workspace`; an isolated Run's bound
worktree is the default); the repair's first
`build` stage is handed out only while it still does. The recorded resolution
decides the route when an interrupted resolution is completed; a later call
cannot change it.

With `contract.validation.external_ci` (#1974), the card names each check the
project's external CI runs instead of Loop. Approving the Contract accepts that
the task finishes without its result; the merge and release rules still apply.

With remote acceptance (#1724, `contract.validation.remote_acceptance` in
`.agent-loop/init.json`), the Contract approval card shows, under
`remote_acceptance`, the trusted workflow, its events and the CI jobs and steps
that stand for each acceptance command, with or without a pre-review list. Approving the
Contract is what authorizes that coverage: `verify` then accepts a trusted run
of the exact candidate on it without your `--by`, and the suite is not run
again on the host. While the Run waits for that run, the agent may commit
exactly the candidate on the base and push it fast-forward to the branch it is
allowed to push (`commit_authority` `publish_candidate_only`), and nothing
else: no other commit, no pull request, merge, approval or repair. A run that
failed a covered job or step on the exact candidate stops `verify` for you like
a local failure, with the job and step named. If CI is unavailable, `pipeline
run <task-id> --local-verify` runs the suite locally.
When the card warns that the coverage names other commands than this Contract,
`verify` runs the Contract's complete list locally instead (#1974).

An embedding host such as agent-ui records the same decision through
`WorkflowHumanDecisionService::retireRejectedContract()`, which the CLI also
uses. While the current revision can be retired,
`WorkflowHumanDecisionService::availableActions()` projects
`retire_rejected_contract` (`WorkflowHumanDecisionProjection::RETIRE_REJECTED_CONTRACT`),
under the same conditions as `TaskContract::isRetirableRejection()`. Re-planning
has no service method yet; the decision card names its command.

Projects may set `interaction.decision_presentation` to `cli` (the default) or
`html` in `.agent-loop/init.json`. It prefers the existing agent-ui view for
Contract approval when the control plane is enabled, reports ready and renders
the decision in the language the CLI renders (see
[translations](../translations.md)). The `enter` text is then the header rows, the
`Next:` line and the link to the agent-ui view; the brief is not printed.
Otherwise `enter` shows the decision in the CLI (the brief and each choice's
command) and links the agent-ui view with its language. If the control plane is disabled,
missing, or unreachable, the CLI also shows the decision. `enter <task-id> --details`
prints the full card in the CLI in every case. This
preference changes only Contract approval presentation.
`interaction.control_plane` continues to configure the local agent-ui endpoint.

The examples below sketch what a decision request carries. agent-loop writes the facts as `human_decision.brief`; an agent explains them in its own words.

### Example: approve durable task intent

If the current decision is approval of a new or revised Contract, the request shows the proposed authority-bearing intent rather than a shell command:

```text
Decision required: approve Contract revision 3 for TASK-123.

Goal:
Expose the current owner-backed status in the UI.

Scope:
- src/Feature/Status/
- tests/Feature/Status/

Acceptance:
- status comes from the typed owner API;
- existing unsupported-owner state remains neutral.

Changed since the approved revision:
- scope adds tests/Feature/Status/ for regression coverage;
- Goal and acceptance are unchanged.

Human decision:
approve this revision, request changes, or decline while leaving it unapproved.
```

The agent may explain why the revision is proposed, but it must not approve the revision itself unless the lifecycle returns the `--delegated` approve command.

### Example: accept meaningful residual risk

If validation exposes a real residual risk and the lifecycle asks the human to accept or reject it, present the observed evidence and the bounded consequence:

```text
Decision required: accept the current compatibility risk for TASK-456.

Observed evidence:
- PHP 8.3 and 8.4 validation passed;
- the PHP 8.5 lane cannot run because the required external service is unavailable;
- no evidence proves PHP 8.5 behavior either way.

Consequence:
accepting the risk allows work to proceed without PHP 8.5 evidence; rejecting it keeps the task blocked until equivalent evidence exists.

Human decision:
accept or reject that residual risk.
```

Do not rewrite missing evidence into a success claim. The lifecycle remains responsible for whether risk acceptance is a legal current action.

### Counterexample: agent-owned mechanics are not a decision

If the current result is `host_work`, `command`, or a model-owned `command_template`, the agent should normally execute or perform that work itself inside existing authority:

```text
Current action: run the repository's declared validation command.
```

Do not turn that into:

```text
May I run the validation command?
```

A human decision is required only when the lifecycle says authority is required, not whenever the next mechanical step is visible.

## Ordinary task shape

Humans should be able to think in terms of:

```text
state the intended outcome
  -> agent enters the durable task
  -> agent works inside approved authority
  -> agent finishes through the lifecycle
  -> receive evidence or an explicit authority decision
```

The human does not need to memorize Map, Session, Recall, validation, review, Learning, or close-out ordering. That ordering belongs to the lifecycle kernel.

See [lifecycle.md](lifecycle.md) for ownership and structured lifecycle semantics, and [../quick-start.md](../quick-start.md) for the concrete first-task walkthrough.
