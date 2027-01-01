#!/usr/bin/env bash

# Keeps the agent-map symbol index in step with the working tree after Git moved it.
#
# Rules this follows, in order of importance:
#   1. Never fail the Git operation. A navigation index is a convenience; a pull that aborts
#      because Docker is down is not. Every exit path is 0.
#   2. Never build. A missing index means nobody opted into the map, and a cold build costs
#      minutes - not something a hook may start behind someone's back.
#   3. Do nothing when neither PHP files, composer.lock, PHPStan config (*.neon, *.neon.dist or
#      the file map.phpstan_config names, whatever its extension, also when the commit deleted it,
#      and for a symlink also its target inside the checkout, even once that target is deleted)
#      nor .agent-loop/init.json moved, nor, where init.json declares `map.languages`, a file of
#      another language that agent-map knows.
#      `refresh` still has to hash every indexed file, so the no-op case is skipped by
#      diffing the two revisions first. A lockfile or PHPStan-config change may invalidate
#      PHPStan's semantic fingerprint even when all PHP sources are identical; agent-map
#      refresh detects that and decides whether the map can be refreshed.
#   4. Never change which PHPStan configuration the map is built with. A map built with an
#      explicit configuration is refreshed only with the file `map.phpstan_config` in
#      .agent-loop/init.json names (a plain project-relative path to an existing file; any
#      other value is ignored), passed as --phpstan-config. agent-map cannot prove an explicitly
#      selected configuration unchanged, so with it every refresh here is a full PHPStan rebuild
#      of the map, an opt-in exception to rule 2's cost concern. Without it agent-map refuses to
#      rebuild such a map and leaves it unchanged.
#   5. Show a failed refresh instead of hiding it. When agent-map exits non-zero (a refusal
#      such as the one above, with the command that selects the configuration, or any other
#      failure, including a search refresh that failed after the map was written), this hook
#      prints agent-map's stderr under a neutral warning and still exits 0. The exit status
#      does not say whether the map was written, so the warning claims nothing about it.
#   6. Never start a command that init.json names. A map with `map.readers` is left as it is:
#      the next `enter`, or a command that reads the map, renews it.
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
if [[ ! -f "$index_path" ]] || tr -d '[:space:]' 2>/dev/null <.agent-loop/init.json | grep -q '"readers":\[{'; then
    exit 0
fi

# The syntax both readers below accept for map.phpstan_config, defined once so they cannot drift
# apart (#1537): a non-empty plain project-relative path, without a backslash, a control character
# or a `..` segment. `$ok` holds the verdict.
declared_config_syntax='$c = json_decode((string) @file_get_contents(".agent-loop/init.json"));
$v = $c->map->phpstan_config ?? null;
$ok = is_string($v) && $v !== "" && $v[0] !== "/" && !str_contains($v, "\\") && !preg_match("/[\\x00-\\x1F\\x7F]/", $v)
    && !in_array("..", explode("/", $v), true);
'

# map.phpstan_config is read where agent-map runs (the host or the project container), and
# only a plain project-relative path to an existing file inside the checkout is accepted.
# The value reaches agent-map as a shell variable, never as shell source.
read_phpstan_config="$declared_config_syntax"'$r = $ok ? realpath($v) : false;
if ($ok && $r !== false && is_file($r) && str_starts_with($r, getcwd() . "/")) {
    echo $v;
}'
printf -v q_read_phpstan_config '%q' "$read_phpstan_config"

# Deciding whether to refresh needs less than the refresh itself (#1537): the declared path is
# checked for syntax only, so a configuration the commit deleted still counts as changed. A
# symlinked configuration also names every link of its chain, its symlinked parent directories and
# the file it resolves to inside the checkout, whose changes do not change the declared path itself.
# Each path is printed on its own marked line.
read_trigger_paths="$declared_config_syntax"'if (($argv[1] ?? "") === "host" && (!$ok || !is_file($v) || realpath($v) !== getcwd() . "/" . $v)) {
    exit(1);
}
if ($ok && !is_dir($v)) {
    $root = getcwd() . "/";
    $paths = [$v];
    // A path resolved lexically against the checkout root, or null when it leaves the checkout.
    $lexical = static function (string $path): ?string {
        $parts = [];
        foreach (explode("/", $path) as $p) {
            if ($p === "" || $p === ".") {
                continue;
            }
            if ($p === "..") {
                if ($parts === []) {
                    return null;
                }
                array_pop($parts);
                continue;
            }
            $parts[] = $p;
        }

        return $parts === [] ? null : implode("/", $parts);
    };
    // Each symlinked parent directory: retargeting or deleting it changes no file below it.
    $prefix = "";
    foreach (array_slice(explode("/", $v), 0, -1) as $p) {
        $prefix .= ($prefix === "" ? "" : "/") . $p;
        if ($p !== "" && $p !== "." && is_link($prefix)) {
            $paths[] = $prefix;
        }
    }
    // Every hop of a relative symlink chain, resolved lexically, so retargeting an intermediate link or
    // deleting the final target (a dangling link) counts too.
    $hop = $v;
    for ($i = 0; $i < 8 && is_link($hop); $i++) {
        $t = readlink($hop);
        if (!is_string($t) || $t === "" || $t[0] === "/") {
            break;
        }
        $next = $lexical((dirname($hop) === "." ? "" : dirname($hop) . "/") . $t);
        if ($next === null) {
            break;
        }
        $paths[] = $hop = $next;
    }
    // The file the path resolves to inside the checkout, whose edits change neither a link nor a linked directory.
    $r = realpath($v);
    if ($r !== false && is_file($r) && str_starts_with($r, $root)) {
        $paths[] = substr($r, strlen($root));
    }
    foreach (array_unique($paths) as $path) {
        echo "\nagent-loop-declared-config:", $path, "\n";
    }
}'
printf -v q_read_trigger_paths '%q' "$read_trigger_paths"

# An unrelated checkout should not start Docker just to read a tracked path (#1537).
# Only use host PHP for ordinary files. Links, mount-specific paths and a missing
# or incompatible CLI need the original reader in the configured runtime.
trigger_paths() {
    if [[ -n "$AGENT_LOOP_CONTAINER_WORKDIR" ]] && command -v php >/dev/null 2>&1; then
        local host_output
        if host_output="$(php -n -r "$read_trigger_paths" -- host 2>/dev/null)" && [[ "$host_output" == *agent-loop-declared-config:?* ]]; then
            printf "%s\n" "$host_output"
            return
        fi
    fi
    agent_loop_hooks_run "php -r $q_read_trigger_paths 2>/dev/null" 2>/dev/null
}

old_rev="${1:-}"
new_rev="${2:-HEAD}"
if [[ -n "$old_rev" ]]; then
    if [[ "$old_rev" == "$new_rev" ]]; then
        exit 0
    fi
    if git rev-parse --quiet --verify "$old_rev" >/dev/null 2>&1; then
        watched=('*.php' '*.phtml' 'composer.lock' '*.neon' '*.neon.dist' '.agent-loop/init.json')
        if grep -qs '"languages"' .agent-loop/init.json; then
            # The files of every language agent-map knows; a test compares them with its list.
            watched+=('*.ts' '*.tsx' '*.mts' '*.cts' '*.js' '*.jsx' '*.mjs' '*.cjs' '*.blood' '*.go' '*.py' '*.pyi' '*.rs' '*.java' '*.kt' '*.kts')
        fi
        changed="$(git diff --name-only "$old_rev" "$new_rev" -- "${watched[@]}" 2>/dev/null | head -n 1)"
        # A declared configuration may have any file name, so it is matched by its own path and,
        # for a symlink, by its target's. PHP runs only when nothing above matched and init.json
        # names a configuration at all. The values are marked, because a login shell may print
        # its own lines to stdout.
        if [[ -z "$changed" ]] && grep -qs 'phpstan_config' .agent-loop/init.json; then
            declared_output="$(trigger_paths)"
            declared_paths=()
            while IFS= read -r line; do
                if [[ "$line" == agent-loop-declared-config:?* ]]; then
                    declared_paths+=(":(literal)${line#agent-loop-declared-config:}")
                fi
            done <<< "$declared_output"
            if [[ ${#declared_paths[@]} -gt 0 ]]; then
                changed="$(git diff --name-only "$old_rev" "$new_rev" -- "${declared_paths[@]}" 2>/dev/null | head -n 1)"
            fi
        fi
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
# preserving the index's recorded backend and skipping cleanly if absent. A project without
# Composer has the standalone agent-loop, which selects a declared PHPStan configuration itself.
refresh_options="--root=. --index=$q_index_path --database=$q_search_database --backend=existing --phpstan-memory-limit=$q_phpstan_memory_limit --if-exists --with-search"
agent_loop="${AGENT_LOOP_BIN:-agent-loop}"
refresh="if [ -f vendor/bin/agent-map ]; then phpstan_config=\"\$(php -r $q_read_phpstan_config 2>/dev/null)\"; $php_prefix vendor/bin/agent-map refresh $refresh_options \${phpstan_config:+\"--phpstan-config=\$phpstan_config\"}; else set -- $agent_loop; if command -v \"\$1\" >/dev/null 2>&1; then $agent_loop map refresh $refresh_options; fi; fi"

# stdout passes through as before; stderr is captured so a refusal is shown as a warning
# even though the hook itself never fails the Git operation.
{ refresh_errors="$(agent_loop_hooks_run "$refresh" 2>&1 1>&3 3>&-)"; refresh_status=$?; } 3>&1
if [[ "$refresh_status" -ne 0 ]]; then
    printf 'agent-loop: agent-map refresh did not complete (exit %d); the Git operation continues. agent-map reported:\n%s\n' "$refresh_status" "$refresh_errors" >&2
elif [[ -n "$refresh_errors" ]]; then
    printf '%s\n' "$refresh_errors" >&2
fi

exit 0
