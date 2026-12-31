# Connect a project tool to Agent Loop

Start with the command that developers trust in a clean checkout. If the repository
already runs `composer ci`, `npm run check` or `make check`, inspect its definition
and use it directly. A project can use several languages. The [Map settings](non-php-projects.md)
choose files to index and have no say in which checks the Contract requires.
To see what a tool says on the lines it is about, use the [analyzers](analyzers.md).
They are no evidence for the Contract.

## Choose the evidence you need

| What must a reviewer be able to verify? | Contract arguments |
| --- | --- |
| The PHP file parses | `--validation 'php -l src/check.php'` |
| The TypeScript file type-checks | `--validation 'node_modules/.bin/tsc --noEmit src/count.ts'` |
| Separate outcomes for both tools | Supply both arguments above, in order |
| The project's complete check target passed | `--validation 'make check'` |

PHP lint checks syntax. Keep any existing PHPStan, test and build requirements.
For a real TypeScript project use its own script or tsconfig. The single-file
example below deliberately targets a standalone fixture.

### From project settings to an approved command

1. Inspect the scripts, lockfiles, CI jobs and working directory. Check what
   installs dependencies in a fresh workspace. A local `node_modules` directory
   may be absent from an isolated Run or a tracked-files export.
2. Run `vendor/bin/agent-loop setup wizard --interactive` or use the
   [wizard's JSON interface](setup-wizard.md). For example, answer
   `contract.validation` with `{"checks":["make check"]}`. For an agent the
   equivalent partial answers file is:

   ```json
   {
     "version": 12,
     "answers": {
       "contract.validation": {
         "action": "change",
         "value": {"checks": ["make check"]}
       }
     }
   }
   ```

   Use `vendor/bin/agent-loop setup wizard --answers=answers.json --format=json`.
   Inspect the proposed fragment before merging it into the tracked
   `.agent-loop/init.json`. A supplied list replaces the whole list. Preserve
   existing checks. Review and commit the settings before planning against them.
3. Include the actual commands in the [task plan](../quick-start.md) using
   `--validation`. Project `checks` guide planning and warn about omissions.
   Review the exact commands on the Contract before approval. Include necessary
   preparation such as a reviewed `npm ci` before dependent checks when the
   workspace needs it. Focused `pre_review` checks alone do not prove full acceptance.
4. Follow the returned action. Inspect the validation results for the current
   Contract revision and implementation snapshot. A nonzero `finish` exit can
   also mean human review is pending. Read `next_action` before retrying.

## Command contract

- **Inputs.** Run from the candidate workspace root. Use project-relative paths,
  pinned tools and explicit arguments. Declare required environment variables
  by name. Keep credentials out of commands, output and tracked configuration.
- **Execution.** Local validation uses a shell with closed standard input and
  removes inherited Git location variables. Other environment variables can
  reach the command. Inspect transitive scripts and install hooks. Never splice
  issue text, model output or untrusted paths into a shell command. Prefer a
  fixed entry point with validated arguments. Use a tool or job timeout suited
  to the project. The local shell runner supplies no per-command deadline.
- **Result.** Exit zero only when all required checks pass. Propagate failures
  through scripts and pipelines. Keep diagnostics short and useful, including
  the failed tool, file and reason where available. The runner combines stdout
  and stderr. A top-level result attests only the command Loop observed.
- **Environment.** If the Docker daemon is unavailable, dependencies are missing
  or a job runs out of memory, report the limitation and retain the failed
  evidence. Check the project's supported host, container or
  [exact-candidate CI route](../execution-runner-boundary.md) before proposing a
  retry. Never silently switch environments, waive a command or reuse another
  candidate's CI result.

PHP reference implementation:
[planning guidance](../../src/Workflow/ContractValidationGuidance.php),
[local shell](../../src/Workflow/DeclaredValidationShell.php) and
[validation evidence](../../src/Workflow/WorkflowValidationRunner.php).

## Compatibility check in a disposable checkout

Install Node.js, TypeScript, PHP and Make for this mixed example. Create
`src/check.php` containing `<?php echo "ready";` and `src/count.ts` containing
`export const count: number = 1;`. Commit this Makefile with tab-indented recipes:

```makefile
.PHONY: check
check:
	php -l src/check.php
	node_modules/.bin/tsc --noEmit src/count.ts
```

Use a demo task scoped to `src/count.ts` and the normal approval process.
In separate copies try each validation configuration below. First change the
value to the string `"two"`, then correct it to the number `2`. Observe each
candidate through `finish DEMO-1 --format=json` when the workflow calls for it.

| Observed command exits | Invalid string | Corrected number |
| --- | --- | --- |
| Make target | 2 | 0 |
| Separate PHP lint and TypeScript commands | 0, 1 | 0, 0 |
| TypeScript command alone, no PHP source or Makefile | 1 | 0 |

These are fixture results with agent-loop 0.21.41, PHP 8.5.13, Node 24.24.0
and TypeScript 7.0.2. The TypeScript-only case still used PHP to run Loop.
All three used the wizard fragment, preinstalled dependencies and a synthetic
test approval with the manual profile. Each failure blocked review. Each fix
produced fresh passing evidence and stopped at human review. Check command,
status, exit code, revision and snapshot in the Session's
`validation-evidence.jsonl`. No human review or closure was measured.

## When the tool supplies context

A successful query can return no applicable evidence. Check the owner's status,
source, freshness and capabilities before drawing conclusions.

| Need | Existing route | Limit |
| --- | --- | --- |
| Project rules across languages | Add reviewed paths to `contract.interview_context` and inspect `workflow interview TASK-ID --format=json` | Preserve file and line citations. Retrieval does not establish application. |
| Declarations and references | Inspect `references.target_evidence` from `enter TASK-ID --target 'web/price.ts#cents' --format=json` | A stale map can abstain. A resolved declaration with `not_indexed_for_language` provides no caller evidence. Even empty PHP structural references cannot prove safe deletion. |
| Source-linked PHP rules | When installed, use `vendor/bin/itp-context-source-hints --root=. --file=src/Example.php` | Optional development tooling. Exit zero with `abstained` and zero inspected files leaves the question open. |
| Linked architecture rules of a task | `quick`, `workflow context` and every pipeline stage name `vendor/bin/itp-context-summarize <file>` when a PHP file of the scope carries `#[Rule(...)]` and the command is installed | Run it before a change. agent-loop only looks for the attribute; it does not run the command or read the rules. A directory or a pattern in the scope is not searched. |

See the [mixed-language context probe](https://github.com/voku/agent-loop/issues/1762#issuecomment-7704700904).
Treat context as evidence only. Keep authority with the existing decision and
Contract owners.

## Prompt for a coding agent

> Integrate the project's existing checker for [language/tool]. Inspect the
> repository scripts, CI, lockfiles and current Agent Loop settings. Identify
> the precise evidence needed and reuse an existing command if possible.
> Explain any missing capability before proposing a small project-local adapter.
> Give its working directory, inputs, prerequisites, timeout, failure behavior
> and output. Show the minimal wizard fragment and exact Contract arguments,
> preserving all existing obligations. Flag execution or scope changes for
> approval. In an authorized disposable fixture, demonstrate one passing case
> and one deliberate failure. Check the recorded command, exit, revision and
> snapshot, and distinguish missing tools from source errors. For context tools
> show provenance, freshness and abstention. Report what remains unverified.
