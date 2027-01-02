# Standalone distribution

The standalone distribution runs agent-loop without a local PHP or Composer. It is the recommended way for production
code: one installation for all projects, and nothing of it in their dependencies. Each release publishes one archive per
platform:

| Platform | Archive |
| --- | --- |
| Linux x86_64 | `agent-loop-<version>-linux-x86_64.tar.gz` |
| Linux arm64 | `agent-loop-<version>-linux-aarch64.tar.gz` |
| macOS Apple silicon | `agent-loop-<version>-macos-aarch64.tar.gz` |

An archive unpacks to one directory:

```text
agent-loop/
  agent-loop              launcher (POSIX sh)
  agent-loop.phar         agent-loop and its Composer dependencies, uncompressed
  runtime/php             static PHP 8.4 CLI built with static-php-cli
  runtime/php.ini         settings for PHP child processes started without -n
  LICENSE
  THIRD_PARTY_NOTICES.md  licences of the bundled packages, PHP and its libraries
```

The PHAR holds the same files a `composer install --no-dev` installs. The launcher runs it with
`runtime/php -n`, so no host `php.ini` changes its behaviour, and PHP child processes that
agent-loop starts (lint, the PHPStan analysis behind `map build`) use the same bundled runtime.
PHPStan runs without `-n` and reads `runtime/php.ini`, which disables `pcntl_fork`: the static
runtime cannot load PHP extensions, so PHPStan must not restart itself to load its turbo extension.

## Install

```bash
version=X.Y.Z   # the release to install
platform=linux-x86_64
curl -fsSLO "https://github.com/voku/agent-loop/releases/download/$version/agent-loop-$version-$platform.tar.gz"
curl -fsSLO "https://github.com/voku/agent-loop/releases/download/$version/SHA256SUMS"
mkdir -p ~/.local/share ~/.local/bin
# macOS: shasum -a 256 --ignore-missing -c SHA256SUMS
sha256sum --ignore-missing -c SHA256SUMS \
  && tar -xzf "agent-loop-$version-$platform.tar.gz" -C ~/.local/share \
  && ln -sf ~/.local/share/agent-loop/agent-loop ~/.local/bin/agent-loop
export PATH="$HOME/.local/bin:$PATH"   # if ~/.local/bin is not on PATH yet
agent-loop help
```

`agent-loop` must be on PATH under that name, including the PATH of a login shell: the managed Git
hooks run `bash -lc`, and some systems' `/etc/profile` resets PATH. `~/.local/bin` (added by the
default `~/.profile` on Debian and Ubuntu) and `/usr/local/bin` work. On macOS, `bash -l` does not
add `~/.local/bin`, so the managed pre-commit hook fails with `agent-loop: command not found`: link
into `/usr/local/bin` instead (`sudo ln -sf ~/.local/share/agent-loop/agent-loop /usr/local/bin/agent-loop`),
or add `~/.local/bin` to PATH in `~/.bash_profile`. In a repository without its own
`vendor/bin/agent-loop`, the commands agent-loop prints and the Git hooks it installs call
`agent-loop`. Without that name on PATH, as in an application that brings the distribution, the printed
commands hold the path of the launcher; the tracked files keep `agent-loop`. Your agent and the Git hooks follow those
files, so `setup status` and `setup host-status` then name the command that links the launcher.

No file of the project pins the version of the standalone. Use the same one in a team: each version writes its own
skills and instructions into the project.

A project that installs agent-loop with Composer keeps its own install: the printed commands and the
tracked files (skills, subagents and the `AGENTS.md` router) name its path, `vendor/bin/agent-loop` or
`tools/<name>/vendor/bin/agent-loop`, also when the standalone runs before `composer install`. Use that
install there. When its `composer.lock` names another version, setup of the standalone writes nothing and
says so. In any other project the files name `agent-loop`, with `agent-loop learn` and `agent-loop recall`
for the commands of agent-learning and agent-recall-compiler.

The directory can live anywhere, including a path with spaces, and the launcher may be reached
through symlinks. To update, unpack the new archive over the old directory; to uninstall, delete
the directory and the symlink.

### Verify the build provenance

Release archives carry a GitHub build provenance attestation:

```bash
gh attestation verify "agent-loop-$version-$platform.tar.gz" --repo voku/agent-loop
```

### macOS

The macOS runtime is built on a `macos-15` runner. The oldest macOS it runs on is its `LC_BUILD_VERSION minos`, which the release build prints in its summary; check it with `otool -l ~/.local/share/agent-loop/runtime/php | grep -A3 LC_BUILD_VERSION`.

`runtime/php` is ad-hoc signed by the linker, which Apple silicon requires to run it. It is not
signed with a Developer ID or notarized. Files downloaded with `curl` carry no quarantine flag and
run as is; after a browser download, Gatekeeper blocks the binary until the flag is removed:

```bash
xattr -dr com.apple.quarantine ~/.local/share/agent-loop
```

## What the host still needs

- `git`: agent-loop reads and writes Git state for Sessions, Runs and hooks.
- A shell: the launcher and the managed Git hooks are POSIX/bash scripts.
- PHP on the host only for host hooks: Claude Code and Codex hooks installed with
  `setup install-assets --with-hooks` run `php .claude/hooks/...` (or `.codex/hooks/...`).
  Without a host PHP, install assets without `--with-hooks`.
- Node.js and the project's own TypeScript for a map of TypeScript or JavaScript, as with a Composer
  install.
- The project's own tools for its validation commands (`composer ci`, `npm test`, ...).

PHPStan-backed maps use the analysed project's own `vendor/phpstan/phpstan`, run by the bundled
PHP 8.4. Lint during edits also uses PHP 8.4: it accepts PHP 8.4 syntax in a project whose
minimum is lower, so keep the project's own lint or PHPStan run in its validation commands.

## How releases are built

`.github/workflows/standalone-release.yml`:

1. builds `agent-loop.phar` once from `composer install --no-dev --classmap-authoritative` with
   `tools/standalone/build-phar.php` (no compaction, no scoping);
2. builds `runtime/php` per platform with static-php-cli, whose release archive is pinned by
   version and SHA-256, for a pinned PHP version and exactly the extensions agent-loop uses
   (ctype, fileinfo, filter, iconv, intl, mbstring, openssl, pcntl, pdo, pdo_sqlite, phar, posix,
   sqlite3, tokenizer, zlib); Linux binaries are static (musl), the macOS binary links only system
   libraries from `/usr/lib`;
3. builds a reference map of voku/agent-ui at a fixed commit with a Composer install of the same
   agent-loop commit;
4. packs each archive and runs `tools/standalone/acceptance.sh` on it in an environment without
   PHP or Composer (a `debian:bookworm-slim` container on Linux, a clean PATH on macOS);
5. on a release tag, uploads the archives, the [sources](#licences-and-sources) and `SHA256SUMS` to the GitHub release and attests
   their build provenance.

The acceptance script fails on a missing extension, unusable SQLite FTS5, lint that executes the
linted file, failed setup or Git hooks, a governed `quick` task that does not complete, an edit
that leaves invalid PHP behind or is not applied, a failed Map or Search build, on Linux also a
failed map, caller search or rename in TypeScript, a relocation or
space-in-path failure, or a PHPStan-backed map that is structural only or differs from the
Composer install's.

Tags created with the default `GITHUB_TOKEN` do not start other workflows, so the release-tag
workflow starts this build for each tag it creates. The archives are published some minutes after
the tag. To publish them for an older tag, use **Run workflow** on *Standalone distribution* and
enter the tag.

## Licences and sources

`THIRD_PARTY_NOTICES.md` in the archive has the licence of every part. Two parts of `runtime/php` are under the
LGPL: libiconv, and the libmbfl that comes with PHP's mbstring. Each release has their source, as the build used it,
in `agent-loop-<version>-runtime-sources.tar.gz`, with the recipe of the build. To run agent-loop with a PHP you
built yourself, replace `runtime/php`.

## Build locally

```bash
composer install --no-dev --classmap-authoritative
php -d phar.readonly=0 tools/standalone/build-phar.php "$PWD" build/agent-loop.phar
```

`runtime/php` must contain the extensions above with `-n`; a distribution PHP usually loads
`phar` and others as shared extensions, which `-n` disables. Build it with static-php-cli as the
workflow does.
