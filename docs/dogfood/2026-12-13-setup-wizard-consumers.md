# Setup wizard v9 on two consumer trees

On 13 December 2026 a coding agent exercised the CLI at agent-loop `d47bf38a` with clean Git exports of two projects. The goal was to configure indexing and propose checks for an isolated Run without changing either project. This tests the host protocol for #1632 and #1699. The host used a scripted answer policy, so the results do not measure whether an unaided agent discovers the wizard or chooses good commands.

| Consumer | Default language | Selected scripts | Suggested preparation | Proposed checks |
| --- | --- | --- | --- | --- |
| agent-edit `28c4d50` | php | Composer test, phpstan | composer install | composer test, composer phpstan |
| agent_loop_demo `95eba46` | typescript | npm lint, build | npm ci | npm run lint, npm run build |

## Replay

1. Export each revision to an empty directory with `git archive`. Use a separate Loop checkout with dependencies installed. Record file paths and SHA-256 digests before starting.
2. From the consumer directory run `php /path/to/agent-loop/bin/agent-loop setup wizard --next --answers=../answers.json --format=json`. Start with `{"version":9,"answers":{}}`. Keep one answers file per consumer outside its tree.
3. Append only the returned step ID and its answer. Select the language and scripts above, index `src`, choose `isolated`, and answer `contract.validation` with a change object containing the prepare and checks lists above. Otherwise keep a current value, skip optional questions without a current value and accept remaining recommendations.
4. Repeat until `step` is null. Compare the tree to the initial snapshot and check that all proposals require confirmation. Do not execute generated actions.

## Findings

Both projects took 20 answers and one final read. Each retained one evidence digest throughout, no unanswered questions and identical file contents. The CLI proposed the matching package manager's scripts as candidates. It emitted a TypeScript map command only for the TypeScript tree. Neither tree had a Git history in the export, so this exercise did not verify committed policy, install dependencies, run project scripts or establish CI coverage.

On both trees the two map changes carried `requires_confirmation: true`, but workspace and validation omitted it. The terminal regression also exposed the omission for tone. The wizard marked changes before appending the later policies. Moving that step after all proposal sources fixes the missing field. The TypeScript question also omitted the setup recommendation's compiler trust warning. The wizard now shares it when TypeScript is detected or configured.

On replay with the fix, all four changes per project required confirmation. Both runs preserved the script candidates and file snapshots. Only the TypeScript tree received the compiler notice.
