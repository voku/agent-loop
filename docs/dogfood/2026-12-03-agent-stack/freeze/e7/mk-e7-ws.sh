#!/bin/sh
# Build one fresh E7 arm workspace from the frozen baseline commit.
# Usage: mk-e7-ws.sh <baseline-commit> <arm: a|b|c> <run-number>
set -eu
BASE="$1"; ARM="$2"; N="$3"
SRC=/home/user/php-security
WS=/tmp/pilot-np/e7/$ARM$N
[ -e "$WS" ] && { echo "exists: $WS" >&2; exit 1; }
# Full tracked baseline tree (git archive would drop export-ignored tests/, phpunit.xml, .gitignore),
# without history and without workflow state (identical for every arm).
git clone -q --no-checkout "$SRC" "$WS"
git -C "$WS" checkout -q "$BASE"
rm -rf "$WS/.git" "$WS/.agent-loop"
git -C "$WS" init -q -b main
git -C "$WS" -c user.name=baseline -c user.email=baseline@example.invalid add -A
git -C "$WS" -c user.name=baseline -c user.email=baseline@example.invalid commit -qm "baseline"
git -C "$WS" config user.name "experiment agent"
git -C "$WS" config user.email "agent@example.invalid"
# Frozen lock; vendor hardlinked read-only (files stay root-owned), with a private vendor/composer.
cp "$(dirname "$0")/baseline-composer.lock" "$WS/composer.lock"
cp -al "$SRC/vendor" "$WS/vendor"
rm -rf "$WS/vendor/composer" "$WS/vendor/bin" "$WS/vendor/autoload.php"
cp -r "$SRC/vendor/composer" "$WS/vendor/composer"
cp -a "$SRC/vendor/bin" "$WS/vendor/bin"
cp "$SRC/vendor/autoload.php" "$WS/vendor/autoload.php"
find "$WS" -path "$WS/vendor" -prune -o -exec chown -h nobody:nogroup {} +
find "$WS/vendor" -type d -exec chown nobody:nogroup {} +
chown -R -h nobody:nogroup "$WS/vendor/composer" "$WS/vendor/bin" "$WS/vendor/autoload.php"
# Arms B and C: structured PHPStan output with architecture notices through the normal path (phpstan.neon is git-ignored).
if [ "$ARM" = b ] || [ "$ARM" = c ]; then
    printf 'includes:\n    - phpstan.neon.dist\nparameters:\n    errorFormat: agent\n    agentFormat:\n        itpContext: true\n' > "$WS/phpstan.neon"
    chown nobody:nogroup "$WS/phpstan.neon"
fi
echo "$WS"
