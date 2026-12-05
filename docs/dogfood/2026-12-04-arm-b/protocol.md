# #1031 arm B protocol: native agent inside the governed boundary (frozen 2026-12-04)

**Status:** frozen before any run. Chosen by the maintainer in [#1455](https://github.com/voku/agent-loop/issues/1455) (option 1). This file is not edited after the first counted run. A correction goes in a new file that names this one and its SHA-256.

**Purpose:** separate the cost and effect of the governance boundary from the cost and effect of the context stack (Recall, Session, review fan-out). The question is whether, when and at what cost the stack improves agent outcomes, not whether it wins.

## Arms

| Arm | What the coding agent gets | What wraps it |
|---|---|---|
| **A native** | The task brief and the repository | Nothing. No agent-loop command, no approval |
| **B minimal governance** | The same task brief and repository as A. No Recall bundle, no Session, no skills, no Learning precedent, no stage prompt | The governed boundary listed below, run by an operator around the agent |
| **C full** | The governed stack as installed: `enter` output, Recall bundle, Session, stage prompts, standard profile | The same governed boundary |

B adds no runtime mode, flag, setting or code. It uses only commands that exist in agent-loop at the frozen version. If B cannot be run that way, it is reported as **UNAVAILABLE**, with the element that failed.

## The boundary, element by element

Each element is either **kept** by an existing command or **approximated** by an operator step. An approximated element is never reported as equivalent to C. It gets its own label in the results, together with the evidence of what the operator did.

| # | Element | How B keeps it | Kind |
|---|---|---|---|
| 1 | Contract approval | The maintainer runs `workflow plan` and then `workflow approve <task> --revision <rev> --by <maintainer>`. The same Contract text is used for C. The agent never approves | kept |
| 2 | Run and claim identity | The operator runs `enter <task> --format=json` in the governed workspace and stores its output outside the agent's reach. The agent works in a separate clone of the same base commit with no `.agent-loop/` directory | kept: the Run is created by `enter`. The Recall and Session that `enter` also compiles exist but are not delivered. Recorded as "compiled, not delivered" |
| 3 | Execution profile | The operator runs `workflow execution-profile <task> --profile surgical --by <operator>` after approval and before `enter`, because the CLI selects the profile before the Run is created. C keeps the default standard profile. Surgical keeps one independent review stage and the verify stage. `manual` is not used, because it drops the review requirement from close | kept |
| 4 | Investigate and build stages | The pipeline's investigate and build stage prompts embed the Recall bundle (checked on 2026-12-04 in three saved stage prompts, under the heading "Governed Recall reference data"). So B's agent never receives them. The operator applies the agent's final diff as one commit and submits `investigate` as `completed` with the summary "Arm B: native agent, no investigate prompt; transcript <path>", and `build` as `completed --candidate <commit>` | **approximated**: an operator submits stage results for work done outside the stage prompt |
| 5 | Pre-review validation | `pipeline run` runs the Contract's validation commands on the candidate | kept |
| 6 | Independent review evidence | A fresh reviewer (no shared context with the builder) receives the saved stage prompt and its result is submitted unchanged. That prompt contains the Recall bundle. This is the same for B and C, so B's review is not "review without context" | kept, with Recall in the review prompt (noted as a confound of the review, not of the build) |
| 7 | Human decisions | Any `decision_required` or Attention is answered by the maintainer. The operator and the agents answer none | kept |
| 8 | Exact-head verification | The `verify` stage checks the exact candidate the review saw | kept |
| 9 | Safe recovery | If the candidate changes after review: `pipeline recover <task> --candidate <rev>`. If review returns `changes_required`, the agent gets the review text verbatim in its own clone, without any other stage prompt, and steps 4 to 8 repeat | kept. The hand-off of the review text is an operator step, counted as an intervention |
| 10 | Close | `finish` front door, with the same review and Learning inputs as C | kept |

**Feasibility gate (D0).** Before the first counted B run, one uncounted B run on a throwaway Contract must pass steps 1 to 10 without a refused command. If any step is refused, or a step can only be passed by a change to agent-loop, B is reported as UNAVAILABLE and the step is named. D0 is recorded with the results, whatever its outcome.

## Comparability

- **Tasks:** only tasks whose oracle is frozen and hashed before the first run of any arm. The first task is SEC-8 (`DataMasker`, `voku/php-security` at `fccebcbb`) with the expanded oracle of [#1463](https://github.com/voku/agent-loop/issues/1463). Further tasks are added only with their own frozen oracle and before any of their runs.
- **agent-loop version:** one released version for all B and C runs of a task, recorded with each run. A dev or candidate build is not used.
- **Same for every arm:** model and model settings, task brief (byte-identical), base commit, installed dependencies, container image, tool-call budget and wall-clock cap. Any difference is recorded as a deviation next to the run.
- **Order:** arms are interleaved per repetition (A1 B1 C1 A2 B2 C2 …) so drift over the day hits all arms.
- **n:** at least 3 counted runs per arm per task.

## Assessment

- Graded by a grader that did not take part in the run, on blinded candidate IDs. The unblinding table is written only after all grades are fixed.
- The frozen oracle is graded first and reported unchanged. Post-hoc probes are reported in a separate column and never replace the oracle result.

## What is recorded, separately per run

| Measure | Definition |
|---|---|
| Cost | Wall time; input and output tokens; tool calls; operator minutes. Split into agent build work and governance work (Loop commands, review stages, verify) |
| Correctness | Oracle result as pass count per group; candidate passes the Contract's validation commands |
| Escaped defects | Material defects in the final accepted candidate, found by the blind grader or a post-hoc probe, each with a reproducer |
| Human interventions | Count and kind: maintainer decisions, Attention resolutions, every operator step that the agent did not run itself (step 4, the step 9 hand-off) |
| Governance overhead | Cost of B minus cost of A, and of C minus B, per measure. Never merged into one score |

## Runs that are kept

Every run is recorded in the results ledger, with its status: counted, negative, aborted (with the reason and the step it stopped at), or invalid (with the broken rule). No run is dropped. An invalid run is replaced by a new run with a new ID, not overwritten.

## Not in scope

- No change to the default profile, approval authority, verify or close.
- No new runtime mode, benchmark framework or orchestration tool.
- No production data or live systems. Candidate code runs in disposable workspaces.
