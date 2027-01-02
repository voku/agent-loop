#!/usr/bin/env bash
# Acceptance test for an unpacked standalone agent-loop distribution.
#
# Usage: tools/standalone/acceptance.sh <dist-dir> [<phpstan-project> <reference-php-symbols.json>]
#
# <dist-dir> holds agent-loop (launcher), agent-loop.phar and runtime/php. The script copies it
# to a path with spaces, runs it through a symlink on PATH from another working directory and
# fails on the first broken expectation. With a PHPStan project and the php-symbols.json that a
# Composer install of the same agent-loop commit built for it, it also asserts semantic parity.
#
# Run it where neither PHP nor Composer is installed; set ACCEPTANCE_ALLOW_HOST_PHP=1 only for
# local debugging. Required host tools: bash, git, coreutils.
#
# Set ACCEPTANCE_TYPESCRIPT to a directory with node_modules/typescript to check TypeScript too. It needs node on PATH.
#
# Git hooks run in a login shell, which may reset PATH (Debian's /etc/profile does). Set
# ACCEPTANCE_PATH_DIR to a directory on the login PATH, e.g. /usr/local/bin, where that applies.
set -euo pipefail

if [[ $# -ne 1 && $# -ne 3 ]]; then
    echo "Usage: $0 <dist-dir> [<phpstan-project> <reference-php-symbols.json>]" >&2
    exit 2
fi

here=$(cd -- "$(dirname -- "$0")" && pwd -P)
dist=$(cd -- "$1" && pwd -P)
if [[ $# -eq 3 ]]; then
    # Resolve before the script changes directory.
    parity_source=$(cd -- "$2" && pwd -P)
    reference=$(cd -- "$(dirname -- "$3")" && pwd -P)/$(basename -- "$3")
fi
typescript=""
if [[ -n "${ACCEPTANCE_TYPESCRIPT:-}" ]]; then
    typescript=$(cd -- "$ACCEPTANCE_TYPESCRIPT/node_modules/typescript" && pwd -P)
fi
work=$(mktemp -d "${TMPDIR:-/tmp}/agent-loop acceptance.XXXXXX")
trap 'rm -rf "$work"' EXIT

step() { printf '\n== %s\n' "$*"; }
fail() { printf 'FAIL: %s\n' "$*" >&2; exit 1; }
contains() { [[ "$1" == *"$2"* ]]; }

step "Clean environment"
if [[ "${ACCEPTANCE_ALLOW_HOST_PHP:-0}" != 1 ]]; then
    ! command -v php >/dev/null 2>&1 || fail "php is on PATH ($(command -v php)); run without a host PHP"
    ! command -v composer >/dev/null 2>&1 || fail "composer is on PATH; run without Composer"
fi
command -v git >/dev/null 2>&1 || fail "git is required"
git config --global user.email >/dev/null 2>&1 || git config --global user.email acceptance@example.invalid
git config --global user.name >/dev/null 2>&1 || git config --global user.name acceptance

step "Relocate to a path with spaces and call through a PATH symlink"
install="$work/install dir/agent-loop"
path_dir="${ACCEPTANCE_PATH_DIR:-$work/bin dir}"
mkdir -p "$install" "$path_dir" "$work/other cwd"
cp -R "$dist/." "$install/"
ln -sf "$install/agent-loop" "$path_dir/agent-loop"
export PATH="$path_dir:$PATH"
php_bin="$install/runtime/php"
[[ -x "$php_bin" ]] || fail "runtime/php is missing or not executable"
cd "$work/other cwd"
help=$(agent-loop help 2>&1) || fail "agent-loop help failed: $help"
contains "$help" "agent-loop - unified CLI" || fail "unexpected help output"

step "Extensions (with -n, as agent-loop child processes run)"
modules=$("$php_bin" -n -m)
missing=""
for extension in Core ctype fileinfo filter iconv intl json mbstring openssl pcntl pcre PDO pdo_sqlite Phar posix SPL sqlite3 tokenizer zlib; do
    grep -qix "$extension" <<<"$modules" || missing="$missing $extension"
done
[[ -z "$missing" ]] || fail "missing extensions:$missing"
"$php_bin" -n -v

step "runtime/php.ini reaches PHPStan child processes"
# Child processes such as PHPStan run without -n and must load runtime/php.ini, which keeps
# PHPStan from restarting to load an extension the static runtime cannot load.
ini_state=$(cd "$work/other cwd" && "$php_bin" -r 'echo realpath((string) php_ini_loaded_file()), "|", function_exists("pcntl_fork") ? "fork" : "nofork";')
[[ "$ini_state" == "$(cd "$(dirname "$php_bin")" && pwd -P)/php.ini|nofork" ]] \
    || fail "runtime/php does not load runtime/php.ini: $ini_state"

step "The launcher drops a host PHPRC and PHP_INI_SCAN_DIR"
probe="$work/launcher probe"
mkdir -p "$probe/runtime"
cp "$install/agent-loop" "$probe/agent-loop"
printf '#!/bin/sh\necho "PHPRC=${PHPRC-unset} PHP_INI_SCAN_DIR=${PHP_INI_SCAN_DIR-unset}"\n' > "$probe/runtime/php"
chmod +x "$probe/runtime/php"
probe_env=$(PHPRC=/nonexistent PHP_INI_SCAN_DIR=/nonexistent "$probe/agent-loop")
[[ "$probe_env" == "PHPRC=unset PHP_INI_SCAN_DIR=unset" ]] || fail "the launcher passes host ini settings to runtime/php: $probe_env"

step "SQLite FTS5"
"$php_bin" -n -r '$pdo = new PDO("sqlite::memory:"); $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $pdo->exec("CREATE VIRTUAL TABLE t USING fts5(body)"); $pdo->exec("INSERT INTO t VALUES (\"agent loop\")"); exit((int) $pdo->query("SELECT count(*) FROM t WHERE t MATCH \"loop\"")->fetchColumn() === 1 ? 0 : 1);' \
    || fail "FTS5 is not usable"

step "Lint parses without executing (PHP_BINARY -n -l)"
mkdir -p "$work/lint"
"$php_bin" -n "$here/lint-probe.php" "$work/lint" || fail "lint probe failed"

step "Outside PATH, what is printed runs from a path with spaces"
# A desktop app starts the launcher by its path. Text is for a shell, `executable` starts without one.
without="$(tr ':' '\n' <<<"$PATH" | grep -Fxv -- "$path_dir" | paste -sd: -)"
mkdir -p "$work/called by path"
cd "$work/called by path"
git init -q
PATH="$without" "$install/agent-loop" enter DEMO-1 --format=json >"$work/by-path.json" || true
"$php_bin" -n -r '
    $answer = json_decode((string) file_get_contents($argv[1]), true);
    $command = (string) $answer["next_action"];
    [$word] = preg_split("~ (?=setup |workflow )~", $command);
    exec($word . " --version 2>&1", $text, $shell);
    $process = proc_open([$answer["next_action_invocation"]["executable"], "--version"], [1 => ["pipe", "w"]], $pipes);
    stream_get_contents($pipes[1]);
    $direct = proc_close($process);
    fwrite(STDERR, $command . "\n");
    exit($shell === 0 && $direct === 0 ? 0 : 1);
' "$work/by-path.json" || { cat "$work/by-path.json"; fail "the printed next action does not run outside PATH"; }

step "Setup in a fresh project"
project="$work/project dir"
mkdir -p "$project/src"
cd "$project"
git init -q
printf '%s\n' '{"name":"acme/demo","autoload":{"psr-4":{"Demo\\":"src/"}},"require":{"php":">=8.3"}}' >composer.json
printf '<?php\n\nnamespace Demo;\n\nfinal class A\n{\n    public function x(): int\n    {\n        return 1;\n    }\n}\n' >src/A.php
git add -A
git commit -qm "Initial fixture"

# The host runs the hooks as `php .claude/hooks/...`. Without that command each of them would fail, so nothing is written.
if [[ "${ACCEPTANCE_ALLOW_HOST_PHP:-0}" != 1 ]]; then
    agent-loop setup install-assets --agent=claude --with-hooks --skip-git-config >"$work/no-php.log" 2>&1 \
        && fail "setup install-assets installed PHP hooks for a host without php"
    contains "$(cat "$work/no-php.log")" "no php on PATH" || { cat "$work/no-php.log"; fail "the missing host php is not named"; }
    [[ ! -e .claude ]] || fail "the refused setup install-assets wrote files"
fi
mkdir -p "$work/host php"
ln -sf "$php_bin" "$work/host php/php"
PATH="$work/host php:$PATH" agent-loop setup install-assets --agent=claude --with-hooks --skip-git-config >"$work/install-assets.log" 2>&1 \
    || { cat "$work/install-assets.log"; fail "setup install-assets failed"; }
[[ -f .claude/skills/agent-loop-discipline/SKILL.md ]] || fail "skills were not installed"
[[ -f .claude/hooks/context.php ]] || fail "Claude hooks were not installed from the PHAR"
settings=$(cat .claude/settings.json)
contains "$settings" "context.php" || fail "Claude hook registration is missing"
skills=$(cat .claude/skills/*/SKILL.md)
contains "$skills" "./bin/agent-recall-compiler" && fail "standalone skills point the Recall compiler at ./bin"
contains "$skills" "./voku/agent-recall-compiler/" && fail "standalone skills point the Recall resources at ./voku"

# A project that requires agent-loop through Composer gets the path its install provides, even when the standalone
# binary projects before that install ran; a bare command would churn tracked assets on the next Composer sync.
consumer="$work/consumer dir"
mkdir -p "$consumer"
cd "$consumer"
git init -q
printf '%s\n' '{"name":"acme/consumer","require-dev":{"voku/agent-loop":"*"}}' >composer.json
git add -A
git commit -qm "Initial consumer fixture"
agent-loop setup install-assets --agent=claude --skip-git-config >"$work/consumer-assets.log" 2>&1 \
    || { cat "$work/consumer-assets.log"; fail "setup install-assets failed in the Composer project"; }
consumer_skill=$(cat .claude/skills/agent-loop-discipline/SKILL.md)
contains "$consumer_skill" "vendor/bin/agent-loop" \
    || fail "a Composer project's skills do not name vendor/bin/agent-loop before composer install"
cd "$project"

agent-loop setup scaffold --prefix=DEMO >"$work/scaffold.log" 2>&1 || { cat "$work/scaffold.log"; fail "setup scaffold failed"; }
agent-loop setup sync-githooks >"$work/githooks.log" 2>&1 || { cat "$work/githooks.log"; fail "setup sync-githooks failed"; }
hook_env=$(cat .githooks/lib/agent-loop-hooks.env)
contains "$hook_env" "AGENT_LOOP_BIN='agent-loop'" || fail "git hooks do not call the standalone command: $hook_env"
status=$(agent-loop setup status 2>&1) || true
contains "$status" "[OK] CLI: agent-loop" || fail "setup status does not report the standalone CLI"
contains "$status" "vendor/bin/agent-loop" && fail "setup status still projects vendor/bin/agent-loop"
# The files of the project call the plain name. Started only by its path, setup has to say that this name is missing.
status=$(PATH="$without" "$install/agent-loop" setup status 2>&1) || true
contains "$status" "[WARN] CLI: agent-loop is no command in this shell" || fail "setup status does not name the missing command: $status"
link=$(sed -n 's/^\[WARN\] CLI: .*for example: //p' <<<"$status")
(HOME="$work/linked home"; mkdir -p "$HOME"; eval "$link"; PATH="$HOME/.local/bin:$without" agent-loop --version >/dev/null) \
    || fail "the command that links the launcher does not work: $link"
# Without the link the setup still goes on to its last step, which names it.
agent-loop setup sync-policy --agent=claude >/dev/null || fail "setup sync-policy failed"
next=$(PATH="$without" "$install/agent-loop" setup host-status --agent=claude --format=json) || fail "host-status outside PATH failed"
contains "$next" "Before the commit, because Git hooks need it too" || fail "the commit step is missing or does not name the command: $next"
git add -A
git commit -qm "Install agent-loop assets" -m "WHY: the fixture needs managed assets before workflow work." \
    || fail "commit through the installed git hooks failed"

step "Governed quick task through finish"
quick=$(agent-loop quick "Return two from A::x" --file=src/A.php --verify="git diff --quiet HEAD -- composer.json" --format=json 2>"$work/quick.err") \
    || { cat "$work/quick.err"; fail "quick failed"; }
task=$("$php_bin" -n -r '$d = json_decode(stream_get_contents(STDIN), true); echo $d["mutation_ready"] === true ? $d["task_id"] : "";' <<<"$quick")
[[ -n "$task" ]] || fail "quick is not mutation ready: $quick"
sed 's/return 1;/return 2;/' src/A.php >"$work/A.php" && cp "$work/A.php" src/A.php
agent-loop finish "$task" --format=json >"$work/finish.json" 2>"$work/finish.err" || { cat "$work/finish.err"; fail "finish failed"; }
agent-loop workflow status "$task" --expect complete >/dev/null || fail "task $task did not complete"
git add -A
git commit -qm "Return two from A::x" -m "WHY: acceptance fixture for the governed quick flow." || fail "commit after finish failed"

step "Edit: invalid PHP is rejected and rolled back, valid PHP is applied"
cp src/A.php "$work/A.before"
if agent-loop edit 'Demo\A::x' --runner=mechanical --replace-old='return 2;' --replace-new='return 2 +;' -- "Break the syntax" >"$work/edit-bad.log" 2>&1; then
    fail "an edit producing invalid PHP was accepted"
fi
cmp -s src/A.php "$work/A.before" || fail "the rejected edit changed src/A.php"
rejection=$(cat .agent-loop/edit/*/evidence/runner/stderr.txt)
contains "$rejection" "reverted because PHP lint failed" || fail "the rejection was not a lint rollback: $rejection"
rm -rf .agent-loop/edit
agent-loop edit 'Demo\A::x' --runner=mechanical --replace-old='return 2;' --replace-new='return 3;' -- "Return three" >"$work/edit-good.log" 2>&1 \
    || { cat "$work/edit-good.log"; fail "a valid mechanical edit failed"; }
edited=$(cat src/A.php)
contains "$edited" "return 3;" || fail "the valid edit was not applied"

step "Map and Search"
agent-loop map build --format=json >"$work/map.json" 2>"$work/map.err" || { cat "$work/map.err"; fail "map build failed"; }
[[ -f .agent-loop/map/php-symbols.json ]] || fail "map build wrote no php-symbols.json"
agent-loop map search-index build >"$work/search.log" 2>&1 || { cat "$work/search.log"; fail "map search-index build failed"; }
[[ -f .agent-loop/map/search.sqlite ]] || fail "map search-index wrote no search.sqlite"

if [[ -n "$typescript" ]]; then
    step "TypeScript: map, callers and a rename (Node.js cannot read a file inside the PHAR)"
    command -v node >/dev/null 2>&1 || fail "ACCEPTANCE_TYPESCRIPT needs node on PATH"
    shop="$work/typescript project"
    mkdir -p "$shop/src" "$shop/node_modules"
    cp -R "$typescript" "$shop/node_modules/typescript"
    cd "$shop"
    printf '{"compilerOptions": {"types": []}, "include": ["src"]}\n' >tsconfig.json
    printf 'export function total(n: number): number {\n    return n + 1;\n}\n' >src/cart.ts
    printf 'import { total } from "./cart";\n\nexport const price = total(1);\n' >src/page.ts
    agent-loop map build --paths=src --languages=typescript >"$work/typescript.log" 2>&1 || { cat "$work/typescript.log"; fail "map build failed for TypeScript"; }
    callers=$(agent-loop map callers 'src/cart.ts#total' 2>&1) || fail "map callers failed for TypeScript: $callers"
    contains "$callers" "src/page.ts:3" || fail "map callers does not name src/page.ts:3: $callers"
    agent-loop map function-rename-plan 'src/cart.ts#total' sum --format=json >"$work/rename.json" 2>"$work/rename.err" \
        || { cat "$work/rename.err" "$work/rename.json"; fail "map function-rename-plan failed for TypeScript"; }
    agent-loop edit refactor "$work/rename.json" --task=rename >"$work/rename.log" 2>&1 || { cat "$work/rename.log"; fail "the TypeScript rename failed"; }
    renamed=$(cat src/cart.ts src/page.ts)
    contains "$renamed" "function sum(" || fail "the TypeScript rename did not change the declaration: $renamed"
    contains "$renamed" "price = sum(1)" || fail "the TypeScript rename did not change the use: $renamed"
fi

if [[ $# -eq 3 ]]; then
    step "PHPStan semantic parity with the Composer install"
    parity="$work/phpstan project"
    cp -R "$parity_source" "$parity"
    rm -rf "$parity/.agent-loop/map"
    cd "$parity"
    agent-loop map build --format=json >"$work/parity.json" 2>"$work/parity.err" || { cat "$work/parity.err"; fail "map build on the PHPStan project failed"; }
    "$php_bin" -n -- "$reference" "$parity/.agent-loop/map/php-symbols.json" <<'PHP' || fail "semantic map differs from the Composer install"
<?php
// Compares two php-symbols.json files with each project root replaced by ROOT.
$load = static function (string $file): array {
    $map = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    $json = str_replace(json_encode($map['root'], JSON_UNESCAPED_SLASHES), '"ROOT"', json_encode($map, JSON_UNESCAPED_SLASHES));
    $json = str_replace(trim(json_encode($map['root'] . '/', JSON_UNESCAPED_SLASHES), '"'), 'ROOT/', $json);

    return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
};
[$reference, $actual] = [$load($argv[1]), $load($argv[2])];
$statuses = array_count_values(array_map(static fn (array $file): string => (string) ($file['semantic_status'] ?? 'none'), $actual['files']));
printf("backend=%s phpstan=%s (%s) files=%d statuses=%s diagnostics=%d\n", $actual['backend'], $actual['fingerprint']['phpstan_version'] ?? 'none', $actual['fingerprint']['phpstan_reference'] ?? 'none', count($actual['files']), json_encode($statuses), count($actual['diagnostics']));
if (!str_contains((string) $actual['backend'], 'phpstan') || ($actual['fingerprint']['phpstan_version'] ?? null) === null) {
    fwrite(STDERR, "The standalone map is structural only.\n");
    exit(1);
}
$differing = array_filter(array_keys($reference + $actual), static fn (string $key): bool => ($reference[$key] ?? null) !== ($actual[$key] ?? null));
if ($differing !== []) {
    fwrite(STDERR, 'Differs from the Composer install in: ' . implode(', ', $differing) . "\n");
    foreach ($differing as $key) {
        fwrite(STDERR, "--- Composer install {$key}:\n" . substr((string) json_encode($reference[$key] ?? null, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), 0, 4000) . "\n");
        fwrite(STDERR, "--- standalone {$key}:\n" . substr((string) json_encode($actual[$key] ?? null, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), 0, 4000) . "\n");
    }
    exit(1);
}
echo "Identical to the Composer install.\n";
PHP
fi

printf '\nPASS: standalone distribution acceptance\n'
