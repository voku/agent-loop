#!/usr/bin/env bash
# Published Composer consumer proof of docs/quick-start.md, "Existing Composer project: one governed task end to end":
#
#   composer require voku/agent-loop:$LOOP_RELEASE -> setup scaffold -> host-status -> setup sync-policy -> host-status
#   -> board card create -> enter -> workflow plan -> enter -> workflow approve (fixture actor) -> enter
#   -> pipeline: investigate, build, pre-review-validation, correctness-review, blindspot-review, verify
#   -> finish rounds (review digest, Learning disposition) -> workflow status complete
#
# Each step asserts only its exit code and returned next_action_kind (the table at docs/quick-start.md:150-169),
# never exact next_action wording. Every command's output and exit code land in <evidence-dir>; any deviation fails.
#
# Fixture-only authority: the approval, the reviewer context ids, the review observations and the Learning follow-up
# reference are synthetic test values named as such. They are not a human decision and not real review evidence.
#
# Usage: tools/published-consumer-onboarding.sh <empty-work-dir> <evidence-dir>
# Environment:
#   LOOP_RELEASE                        released voku/agent-loop version to install (required, e.g. 0.21.12)
#   ONBOARDING_COMPOSER_PREFER_SOURCE=1 opt-in: install with --prefer-source instead of --prefer-dist, for proxied
#                                       local sandboxes whose network refuses dist downloads; leave unset in CI
set -euo pipefail

release="${LOOP_RELEASE:?LOOP_RELEASE must name the released voku/agent-loop version}"
root="${1:?work directory required}"
evidence="${2:?evidence directory required}"
prefer=--prefer-dist
if [[ "${ONBOARDING_COMPOSER_PREFER_SOURCE:-}" == 1 ]]; then
  prefer=--prefer-source
fi

task=ONBOARD-1
loop=vendor/bin/agent-loop
fixture_actor='synthetic-ci-fixture-approver (not a human decision)'
fixture_recorder='synthetic-ci-fixture-recorder'
fixture_ref='synthetic-ci-test-ref:published-consumer-onboarding (not a real follow-up)'

mkdir -p "$root" "$evidence"
root="$(cd "$root" && pwd)"
evidence="$(cd "$evidence" && pwd)"
if [[ -n "$(ls -A "$root")" ]]; then
  echo "work directory must be empty: $root" >&2
  exit 2
fi
cd "$root"
# Keep the governed Run's own records with the evidence, also when a step deviates.
trap 'cp -R "$root/.agent-loop/runs" "$evidence/runs" 2> /dev/null || true' EXIT

step_no=0
started=$SECONDS
last=''
printf 'step\texit\tnext_action_kind\tseconds\n' > "$evidence/steps.tsv"

fail() {
  echo "DEVIATION at step $step_no: $*" >&2
  cat "$evidence/steps.tsv" >&2
  if [[ -n "$last" && -f "$last" ]]; then
    echo "--- output of $last ---" >&2
    cat "$last" >&2
  fi
  exit 1
}

# step <name> <expected-exit> <expected-kind|-> <command...>: runs one command, records stdout, stderr and exit code,
# then asserts the exit code and, unless "-", the returned next_action_kind.
step() {
  local name="$1" want_exit="$2" want_kind="$3"
  shift 3
  step_no=$((step_no + 1))
  local base
  base="$(printf '%s/%02d-%s' "$evidence" "$step_no" "$name")"
  last="$base.out"
  printf '%q ' "$@" > "$base.cmd"
  local t0=$SECONDS code=0
  "$@" > "$base.out" 2> "$base.err" || code=$?
  printf '%s\n' "$code" > "$base.exit"
  local kind='-'
  if jq -e 'type == "object"' "$base.out" > /dev/null 2>&1; then
    kind="$(jq -r '.next_action_kind // .policy.next_action_kind // "-"' "$base.out")"
  fi
  printf '%02d-%s\t%s\t%s\t%s\n' "$step_no" "$name" "$code" "$kind" "$((SECONDS - t0))" >> "$evidence/steps.tsv"
  [[ "$code" == "$want_exit" ]] || fail "$name exited $code, expected $want_exit"
  if [[ "$want_kind" != - ]]; then
    [[ "$kind" == "$want_kind" ]] || fail "$name returned next_action_kind '$kind', expected '$want_kind'"
  fi
}

# check <jq-filter>: asserts a predicate on the last step's JSON output.
check() {
  jq -e "$@" "$last" > /dev/null || fail "assertion failed: ${*: -1}"
}

commit() {
  git add -A
  git commit -q -m "$1"
}

# --- Consumer fixture: composer test fails until the governed build stage doubles the retry delay. ---
mkdir -p src tests
printf '%s\n' '{"name":"example/retry-consumer","require":{"php":"^8.3"},"scripts":{"test":"php tests/retry-policy-check.php"},"config":{"allow-plugins":false}}' > composer.json
printf '%s\n' '<?php' 'declare(strict_types=1);' 'function retryDelay(): int { return 100; }' > src/RetryPolicy.php
printf '%s\n' '<?php' 'declare(strict_types=1);' "require __DIR__ . '/../src/RetryPolicy.php';" \
  'if (retryDelay() !== 200) { fwrite(STDERR, "retryDelay() must be 200\n"); exit(1); }' 'echo "ok\n";' > tests/retry-policy-check.php
printf '%s\n' '/vendor/' > .gitignore
git init -q --initial-branch=main
git config user.name 'Published Consumer Fixture'
git config user.email 'fixture@example.invalid'
commit 'Initial consumer'

# --- Install the published release. ---
step composer-require 0 - composer require --dev "voku/agent-loop:$release" --no-interaction "$prefer" --no-progress
step installed-package 0 - composer show voku/agent-loop --format=json
check --arg v "$release" '.versions | any(. == $v or . == ("v" + $v))'
jq -e --arg v "$release" '[."packages-dev"[] | select(.name == "voku/agent-loop" and (.version == $v or .version == ("v" + $v)) and .dist.type != "path")] | length == 1' composer.lock > /dev/null \
  || fail "composer.lock does not pin the published voku/agent-loop $release"
cp composer.lock "$evidence/composer.lock"
commit 'Install published Agent Loop'
step composer-test-before-fix 1 - composer test

# --- Install and set up the host (quick-start.md:31-42). ---
step init-scaffold 0 - "$loop" setup scaffold --prefix=ONBOARD --agent=claude
step host-status 0 command "$loop" setup host-status --agent=claude --format=json
check '.next_action | contains("setup sync-policy")'
step setup-sync-policy 0 - "$loop" setup sync-policy --agent=claude
step host-status-after-sync 0 host_work "$loop" setup host-status --agent=claude --format=json
check '.next_action | contains("Commit the Agent Loop setup")'
commit 'Scaffold Agent Loop'
step host-status-after-commit 0 none "$loop" setup host-status --agent=claude --format=json

# --- Create the task and plan it (quick-start.md:46-69). ---
step board-card-create 0 - "$loop" board card create "$task" --title='Double the retry delay' --lane=BACKLOG \
  --brief='retryDelay() returns 100; callers expect 200.'
commit "Add $task card"
step enter-no-contract 1 command_template "$loop" enter "$task" --format=json
check '.mutation_ready == false and (.next_action | contains("workflow plan"))'
step workflow-plan 0 decision_required "$loop" workflow plan "$task" \
  --by "$(git config user.name)" \
  --file src/RetryPolicy.php \
  --goal 'Double the deterministic retry delay.' \
  --behavior-anchor 'request timeout -> RetryPolicy delay -> caller-observed wait' \
  --acceptance 'retryDelay() returns 200 and composer test passes.' \
  --validation 'composer test' \
  --format=json
step enter-unapproved 2 decision_required "$loop" enter "$task" --format=json
check '.human_decision.brief != null'

# --- Fixture approval: a synthetic actor, recorded as such (quick-start.md:73-86). ---
step workflow-approve 0 - "$loop" workflow approve "$task" --revision 1 --by "$fixture_actor" --recorded-by "$fixture_recorder"
output="$(< "$last")"
[[ "$output" == *"enter $task"* ]] || fail 'workflow approve did not route to enter'

# --- Run the governed pipeline (quick-start.md:88-121). ---
step enter-approved 0 command "$loop" enter "$task" --format=json
check '.mutation_ready == true and (.next_action | contains("pipeline stage") or contains("pipeline status"))'
# Releases up to 0.21.x name pipeline status first; newer ones name the stage.
if [[ "$(jq -r '.next_action' "$last")" == *'pipeline status'* ]]; then
  step pipeline-status 0 host_work "$loop" pipeline status "$task" --format=json
  check '.next_action | contains("pipeline stage")'
fi

# agent_stage <stage> <submit-kind> <submit args...>: prints the stage prompt, asserts it is the expected stage,
# then submits the scripted result.
agent_stage() {
  local stage="$1" kind="$2"
  shift 2
  step "stage-$stage" 0 host_work "$loop" pipeline stage "$task" --format=json
  check --arg s "$stage" '.stage_id == $s'
  step "submit-$stage" 0 "$kind" "$loop" pipeline submit "$task" "$@" --format=json
}

agent_stage investigate host_work --outcome completed --summary 'Synthetic CI investigation: retryDelay() returns 100.' \
  --context-id synthetic-ci-investigator

# The scripted fix: the only change inside the approved scope.
sed -i 's/return 100;/return 200;/' src/RetryPolicy.php
step composer-test-after-fix 0 - composer test
agent_stage build command --outcome completed --summary 'Synthetic CI build: retryDelay() now returns 200.' \
  --context-id synthetic-ci-builder --workspace "$root"
check '.next_action | contains("pipeline run")'

step pre-review-validation 0 host_work "$loop" pipeline run "$task" --workspace "$root" --format=json

agent_stage correctness-review host_work --outcome pass --summary 'Synthetic CI correctness review.' \
  --context-id synthetic-ci-correctness-reviewer --artifact src/RetryPolicy.php \
  --observation 'Synthetic CI observation: the retry delay is a bare literal.'
agent_stage blindspot-review command_template --outcome pass --summary 'Synthetic CI blind-spot review.' \
  --context-id synthetic-ci-blindspot-reviewer --artifact src/RetryPolicy.php \
  --observation 'Synthetic CI observation: no caller test covers the doubled wait.'
check '.next_action | contains("pipeline run") and contains("--workspace")'

step verify 0 command "$loop" pipeline run "$task" --workspace "$root" --format=json
check '.next_action | contains("finish")'

# --- Finish rounds (quick-start.md:123-143): fill only the returned command_template. ---
step finish 1 command_template "$loop" finish "$task" --format=json
check '.next_action | contains("--reviewed-report-sha256")'
template="$(jq -r '.next_action' "$last")"
[[ "$template" =~ (sha256:[0-9a-f]{64}) ]] || fail 'the review acknowledgement template carries no sha256 digest'
sha="${BASH_REMATCH[1]}"
acknowledge=(--reviewed-report-sha256 "$sha")
# Releases up to 0.21.x ask for the acknowledgement alone first; newer ones ask for both in one call.
if [[ "$template" != *'--learning'* ]]; then
  step finish-review-digest 1 command_template "$loop" finish "$task" "${acknowledge[@]}" --by "$fixture_recorder" --format=json
  acknowledge=()
fi
# The reviews recorded observations: no_durable_learning is offered only with a required reason (#1484).
check '.next_action | contains("--learning") and contains("follow_up_required") and contains("--follow-up-ref") and contains("--learning-reason <required-for-no_durable_learning")'
step finish-learning 0 none "$loop" finish "$task" "${acknowledge[@]}" --learning follow_up_required --follow-up-ref "$fixture_ref" --by "$fixture_recorder" --format=json
check '.complete == true'
step workflow-status 0 none "$loop" workflow status "$task" --format=json
check '(.state // .manifest.state) == "complete" and .policy.state == "complete"'

cat "$evidence/steps.tsv"
printf 'total_seconds=%s\n' "$((SECONDS - started))" | tee "$evidence/timing.txt"
echo "Published consumer onboarding: $task reached complete on voku/agent-loop $release."
