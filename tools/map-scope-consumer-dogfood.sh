#!/usr/bin/env bash
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
evidence="${1:-$root/build/map-scope-consumer-dogfood}"
mkdir -p "$evidence"
evidence="$(cd "$evidence" && pwd)"
work="$(mktemp -d "${TMPDIR:-/tmp}/agent-loop-map-scope.XXXXXX")"
trap 'rm -rf "$work"' EXIT

for command in php composer node npm; do
  if ! command -v "$command" >/dev/null 2>&1; then
    echo "FAIL: map-scope consumer dogfood requires $command on PATH" >&2
    exit 1
  fi
done

source_files=(
  composer.json
  bin/agent-loop
  src/Init/InitMapSettings.php
  src/ProjectLayout.php
  src/Map/ProjectMapBuilder.php
  src/Dispatcher.php
)

write_consumer_composer_json() {
  local project="$1"
  local name="$2"

  php -r '
    $source = $argv[1];
    $name = $argv[2];
    $document = [
        "name" => $name,
        "type" => "project",
        "require" => ["php" => "^8.3", "voku/agent-loop" => "dev-main"],
        "repositories" => [[
            "type" => "path",
            "url" => $source,
            "options" => ["symlink" => false, "versions" => ["voku/agent-loop" => "dev-main"]],
        ]],
        "minimum-stability" => "dev",
        "prefer-stable" => true,
        "config" => ["allow-plugins" => false],
        "scripts" => [
            "post-install-cmd" => "touch PROJECT_SCRIPT_EXECUTED",
            "post-update-cmd" => "touch PROJECT_SCRIPT_EXECUTED",
        ],
    ];
    file_put_contents($argv[3], json_encode($document, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
  ' "$root" "$name" "$project/composer.json"
}

write_map_config() {
  local project="$1"
  local languages="$2"
  local paths="$3"

  php -r '
    $map = ["paths" => explode(",", $argv[3])];
    if ($argv[2] !== "") {
        $map["languages"] = explode(",", $argv[2]);
    }
    $document = ["version" => 1, "map" => $map];
    $directory = $argv[1] . "/.agent-loop";
    if (!is_dir($directory)) {
        mkdir($directory, 0775, true);
    }
    file_put_contents($argv[1] . "/.agent-loop/init.json", json_encode($document, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
  ' "$project" "$languages" "$paths"
}

assert_map_files() {
  local project="$1"
  shift

  php -r '
    $document = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
    $files = [];
    foreach ($document["files"] ?? [] as $file) {
        if (is_array($file) && is_string($file["path"] ?? null)) {
            $files[$file["path"]] = $file;
        }
    }
    foreach (array_slice($argv, 2) as $expectation) {
        [$kind, $value] = explode("=", $expectation, 2);
        if ($kind === "present") {
            $path = $value;
            if (!isset($files[$path])) {
                fwrite(STDERR, "FAIL: expected map file is missing: {$path}\n");
                exit(1);
            }
        } elseif ($kind === "backend") {
            if (($document["backend"] ?? null) !== $value) {
                fwrite(STDERR, "FAIL: map backend is " . ($document["backend"] ?? "<missing>") . ", expected {$value}\n");
                exit(1);
            }
        } elseif ($kind === "absent") {
            if (isset($files[$value])) {
                fwrite(STDERR, "FAIL: map unexpectedly contains out-of-scope file: {$value}\n");
                exit(1);
            }
        } else {
            fwrite(STDERR, "FAIL: invalid map expectation: {$expectation}\n");
            exit(1);
        }
    }
  ' "$project/.agent-loop/map/php-symbols.json" "$@"
}

install_consumer() {
  local project="$1"
  local name="$2"
  local log_name="${name//\//-}"
  mkdir -p "$project/.agent-loop"
  write_consumer_composer_json "$project" "$name"
  composer update --working-dir="$project" --no-interaction --prefer-dist --no-scripts --no-plugins --no-progress \
    > "$evidence/$log_name-composer.log" 2>&1

  local installed="$project/vendor/voku/agent-loop"
  if [[ ! -d "$installed" || -L "$installed" ]]; then
    echo "FAIL: $name did not install agent-loop as a copied Composer package" >&2
    exit 1
  fi
  for path in "${source_files[@]}"; do
    if ! cmp -s "$root/$path" "$installed/$path"; then
      echo "FAIL: installed $name source differs from checkout at $path" >&2
      exit 1
    fi
  done
  if [[ -e "$project/PROJECT_SCRIPT_EXECUTED" ]]; then
    echo "FAIL: Composer executed a project-owned script for $name" >&2
    exit 1
  fi
}

write_php_fixtures() {
  local project="$1"
  mkdir -p "$project/src" "$project/tests" "$project/outside"
  cat > "$project/src/Project.php" <<'PHP'
<?php
declare(strict_types=1);
namespace MapScopeFixture;
final class Project {}
PHP
  cat > "$project/tests/NotSelected.php" <<'PHP'
<?php
declare(strict_types=1);
namespace MapScopeFixture;
final class NotSelected {}
PHP
  cat > "$project/outside/Outside.php" <<'PHP'
<?php
declare(strict_types=1);
namespace MapScopeFixture;
final class Outside {}
PHP
}

php_project="$work/php-only"
mkdir -p "$php_project"
write_php_fixtures "$php_project"
write_map_config "$php_project" "" "src"
install_consumer "$php_project" "acme/php-only"
php_only_config_before="$(sha256sum "$php_project/.agent-loop/init.json" | cut -d' ' -f1)"
(
  cd "$php_project"
  php vendor/bin/agent-loop map build
) > "$evidence/php-only-build.log" 2>&1
assert_map_files "$php_project" \
  "present=src/Project.php" \
  "backend=simple-php-code-parser+structural-only" \
  "absent=tests/NotSelected.php" \
  "absent=outside/Outside.php"
if [[ "$(sha256sum "$php_project/.agent-loop/init.json" | cut -d' ' -f1)" != "$php_only_config_before" ]]; then
  echo "FAIL: PHP-only map build changed .agent-loop/init.json" >&2
  exit 1
fi

mkdir -p "$php_project/override"
cat > "$php_project/override/Explicit.php" <<'PHP'
<?php
declare(strict_types=1);
namespace MapScopeFixture;
final class Explicit {}
PHP
(
  cd "$php_project"
  php vendor/bin/agent-loop map build --paths=override
) > "$evidence/php-only-explicit-override.log" 2>&1
assert_map_files "$php_project" \
  "present=override/Explicit.php" \
  "backend=simple-php-code-parser+structural-only" \
  "absent=src/Project.php"

php_map_before="$(sha256sum "$php_project/.agent-loop/map/php-symbols.json" | cut -d' ' -f1)"
write_map_config "$php_project" "" "../outside"
if (cd "$php_project" && php vendor/bin/agent-loop map build) > "$evidence/traversal-rejection.log" 2>&1; then
  echo "FAIL: traversal in persisted map.paths was accepted" >&2
  exit 1
fi
grep -F 'map.paths' "$evidence/traversal-rejection.log" >/dev/null
if [[ "$(sha256sum "$php_project/.agent-loop/map/php-symbols.json" | cut -d' ' -f1)" != "$php_map_before" ]]; then
  echo "FAIL: rejected traversal changed the existing map" >&2
  exit 1
fi

external="$work/external"
mkdir -p "$external"
cat > "$external/Escaping.php" <<'PHP'
<?php
declare(strict_types=1);
namespace MapScopeFixture;
final class Escaping {}
PHP
ln -s "$external" "$php_project/escape"
write_map_config "$php_project" "" "escape"
if (cd "$php_project" && php vendor/bin/agent-loop map build) > "$evidence/escaping-symlink-rejection.log" 2>&1; then
  echo "FAIL: an escaping symlink in persisted map.paths was accepted" >&2
  exit 1
fi
grep -F 'map.paths' "$evidence/escaping-symlink-rejection.log" >/dev/null
if [[ "$(sha256sum "$php_project/.agent-loop/map/php-symbols.json" | cut -d' ' -f1)" != "$php_map_before" ]]; then
  echo "FAIL: rejected escaping symlink changed the existing map" >&2
  exit 1
fi

typescript_project="$work/typescript-only"
mkdir -p "$typescript_project/app" "$typescript_project/outside"
cat > "$typescript_project/app/Feature.ts" <<'TS'
export interface Feature {
  id: string;
}
TS
cat > "$typescript_project/outside/NotSelected.ts" <<'TS'
export const notSelected = true;
TS
cat > "$typescript_project/package.json" <<'JSON'
{"name":"acme-typescript-fixture","private":true,"type":"module"}
JSON
write_map_config "$typescript_project" "typescript" "app"
install_consumer "$typescript_project" "acme/typescript-only"
npm install --prefix "$typescript_project" --ignore-scripts --no-audit --no-fund --no-save --no-package-lock \
  typescript@5.8.3 > "$evidence/typescript-only-npm.log" 2>&1
(
  cd "$typescript_project"
  AGENT_MAP_TYPESCRIPT_PATH="$typescript_project/node_modules/typescript/lib/typescript.js" \
    php vendor/bin/agent-loop map build
) > "$evidence/typescript-only-build.log" 2>&1
assert_map_files "$typescript_project" \
  "present=app/Feature.ts" \
  "backend=typescript-compiler+structural-only" \
  "absent=outside/NotSelected.ts"
if [[ -e "$typescript_project/PROJECT_SCRIPT_EXECUTED" ]]; then
  echo "FAIL: a TypeScript consumer script was executed" >&2
  exit 1
fi

mixed_project="$work/mixed"
mkdir -p "$mixed_project/src" "$mixed_project/web" "$mixed_project/outside"
cat > "$mixed_project/src/Project.php" <<'PHP'
<?php
declare(strict_types=1);
namespace MapScopeFixture;
final class MixedProject {}
PHP
cat > "$mixed_project/web/Feature.ts" <<'TS'
export const mixedFeature: string = 'ready';
TS
cat > "$mixed_project/outside/NotSelected.ts" <<'TS'
export const notSelected = true;
TS
cat > "$mixed_project/package.json" <<'JSON'
{"name":"acme-mixed-fixture","private":true,"type":"module"}
JSON
write_map_config "$mixed_project" "php,typescript" "src,web"
install_consumer "$mixed_project" "acme/mixed"
npm install --prefix "$mixed_project" --ignore-scripts --no-audit --no-fund --no-save --no-package-lock \
  typescript@5.8.3 > "$evidence/mixed-npm.log" 2>&1
(
  cd "$mixed_project"
  AGENT_MAP_TYPESCRIPT_PATH="$mixed_project/node_modules/typescript/lib/typescript.js" \
    php vendor/bin/agent-loop map build
) > "$evidence/mixed-build.log" 2>&1
assert_map_files "$mixed_project" \
  "present=src/Project.php" \
  "present=web/Feature.ts" \
  "backend=simple-php-code-parser+typescript-compiler+structural-only" \
  "absent=outside/NotSelected.ts"
if [[ -e "$mixed_project/PROJECT_SCRIPT_EXECUTED" ]]; then
  echo "FAIL: a mixed-project consumer script was executed" >&2
  exit 1
fi

php -r '
    $root = $argv[1];
    $output = $argv[2];
    $files = ["composer.json", "bin/agent-loop", "src/Init/InitMapSettings.php", "src/ProjectLayout.php", "src/Map/ProjectMapBuilder.php", "src/Dispatcher.php"];
    $hashes = [];
    foreach ($files as $file) {
        $hashes[$file] = hash_file("sha256", $root . "/" . $file);
    }
    $proof = [
        "schema_version" => 1,
        "source_files_sha256" => $hashes,
        "installed_consumers" => ["php-only", "typescript-only", "mixed"],
        "source_install_mode" => "composer path repository with symlink=false; installed files compared byte-for-byte",
        "scenarios" => [
            "configured map.paths controls a PHP-only build",
            "configured map.paths controls a TypeScript-only build",
            "configured map.paths controls a mixed PHP and TypeScript build",
            "explicit CLI --paths overrides persisted map.paths",
            "traversal paths fail closed without replacing the current map",
            "escaping symlink paths fail closed without replacing the current map",
            "Composer scripts are disabled and no fixture script executes",
        ],
        "result" => "passed",
    ];
    file_put_contents($output, json_encode($proof, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
' "$root" "$evidence/proof.json"

echo "PASS: installed-consumer map-scope dogfood; evidence: $evidence/proof.json"
