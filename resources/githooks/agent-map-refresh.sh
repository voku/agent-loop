#!/usr/bin/env bash

# Keeps the agent-map symbol index in step with the working tree after Git moved it.
#
# Rules this follows, in order of importance:
#   1. Never fail the Git operation. A navigation index is a convenience; a pull that aborts
#      because Docker is down is not. Every exit path is 0.
#   2. Never build. A missing index means nobody opted into the map, and a cold build costs
#      minutes - not something a hook may start behind someone's back.
#   3. Do nothing when neither PHP files, composer.lock, nor PHPStan config moved.
#      `refresh` still has to hash every indexed file, so the no-op case is skipped by
#      diffing the two revisions first. A lockfile or PHPStan-config change may invalidate
#      PHPStan's semantic fingerprint even when all PHP sources are identical; agent-map
#      refresh already detects that and rebuilds as needed.
#
# Opt out with AGENT_LOOP_SKIP_MAP_REFRESH=1.
#
# Usage: agent-map-refresh.sh <old-rev> <new-rev>

set -uo pipefail

hooks_dir="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
# shellcheck source=lib/agent-loop-hooks.sh
. "$hooks_dir/lib/agent-loop-hooks.sh"

if [[ "${AGENT_LOOP_SKIP_MAP_REFRESH:-0}" == "1" ]]; then
    exit 0
fi

repo_root="$(agent_loop_hooks_repo_root)" || exit 0
cd "$repo_root" || exit 0

index_path="${AGENT_LOOP_MAP_INDEX:-.agent-loop/map/php-symbols.json}"
search_database="${AGENT_LOOP_MAP_SEARCH_DATABASE:-.agent-loop/map/search.sqlite}"
if [[ ! -f "$index_path" ]]; then
    exit 0
fi

old_rev="${1:-}"
new_rev="${2:-HEAD}"
if [[ -n "$old_rev" ]]; then
    if [[ "$old_rev" == "$new_rev" ]]; then
        exit 0
    fi
    if git rev-parse --quiet --verify "$old_rev" >/dev/null 2>&1; then
        changed="$(git diff --name-only "$old_rev" "$new_rev" -- '*.php' '*.phtml' 'composer.lock' '*.neon' '*.neon.dist' 2>/dev/null | head -n 1)"
        if [[ -z "$changed" ]]; then
            exit 0
        fi
    fi
fi

memory_limit="${AGENT_LOOP_MAP_MEMORY_LIMIT:-}"
phpstan_memory_limit="${AGENT_LOOP_MAP_PHPSTAN_MEMORY_LIMIT:-3G}"

printf -v q_index_path '%q' "$index_path"
printf -v q_search_database '%q' "$search_database"
printf -v q_phpstan_memory_limit '%q' "$phpstan_memory_limit"

php_prefix="php"
if [[ -n "$memory_limit" ]]; then
    printf -v q_memory_limit '%q' "$memory_limit"
    php_prefix="php -d memory_limit=$q_memory_limit"
fi

# Refresh map and derived search index (when present) in one agent-map call,
# preserving the index's recorded backend and skipping cleanly if absent.
refresh="if [ -f vendor/bin/agent-map ]; then $php_prefix vendor/bin/agent-map refresh --root=. --index=$q_index_path --database=$q_search_database --backend=existing --phpstan-memory-limit=$q_phpstan_memory_limit --if-exists --with-search; fi"

agent_loop_hooks_run "$refresh" || true

exit 0
