<?php

declare(strict_types=1);

/*
 * Fails when a released CHANGELOG section differs from the tagged release.
 *
 * A branch opened before a release-prep commit adds its entry under
 * [Unreleased]; when it merges after the release, Git's text merge can place
 * that entry inside the newly released section instead. This compares
 * everything from the newest tagged version's heading to the end of the file
 * with the same span of CHANGELOG.md at that tag. A section without a local
 * tag is compared with origin/main, which can hold a release before its tag:
 * there only added lines fail, because a correction or a branch behind main
 * also differs and is no misplaced entry.
 *
 * Usage: php tools/verify-released-changelog.php [repository-root]
 * Exit codes: 0 match (or nothing to compare), 1 mismatch, 2 usage error.
 */

$root = $argv[1] ?? dirname(__DIR__);
$changelogPath = $root . '/CHANGELOG.md';
if (!is_file($changelogPath)) {
    fwrite(STDERR, "CHANGELOG.md not found under {$root}\n");
    exit(2);
}

$current = (string) file_get_contents($changelogPath);
if (preg_match_all('/^## \[(\d+\.\d+\.\d+)\] - \d{4}-\d{2}-\d{2}$/m', $current, $matches) < 1) {
    fwrite(STDOUT, "released-changelog: no dated release section, nothing to compare\n");
    exit(0);
}

$git = static function (string ...$args) use ($root): ?string {
    $command = ['git', '-C', $root, ...array_values($args)];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        return null;
    }
    $out = (string) stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return proc_close($process) === 0 ? $out : null;
};

$span = static function (string $text, string $version): ?string {
    $heading = '## [' . $version . '] - ';
    $offset = strpos($text, $heading);

    return $offset === false ? null : substr($text, $offset);
};

if ($git('rev-parse', '--git-dir') === null) {
    fwrite(STDOUT, "released-changelog: no Git repository, not checked\n");
    exit(0);
}

$compared = false;
foreach ($matches[1] as $version) {
    $tagged = $git('rev-parse', '--verify', '--quiet', 'refs/tags/' . $version) !== null;
    $source = $tagged ? 'tag ' . $version : 'origin/main';
    $released = $git('show', ($tagged ? 'refs/tags/' . $version : 'refs/remotes/origin/main') . ':CHANGELOG.md');
    if ($tagged && $released === null) {
        fwrite(STDERR, "released-changelog: cannot read CHANGELOG.md at tag {$version}\n");
        exit(1);
    }

    if (!$tagged && $compared) {
        // The newest section on main includes the older ones.
        continue;
    }

    $expected = $released === null ? null : $span($released, $version);
    if ($expected === null) {
        if ($tagged) {
            fwrite(STDERR, "released-changelog: tag {$version} has no \"## [{$version}]\" section\n");
            exit(1);
        }

        // On no main yet: a release-prep commit adds this section before its marker.
        continue;
    }
    $actual = (string) $span($current, $version);
    if ($actual !== $expected && ($tagged || array_diff(explode("\n", $expected), explode("\n", $actual)) === [])) {
        fwrite(STDERR, "released-changelog: the [{$version}] section or an older one differs from {$source}.\n"
            . "Merging main can put entries of this branch there without a conflict. Move them under [Unreleased]; released sections must stay byte-identical.\n");
        exit(1);
    }

    fwrite(STDOUT, "released-changelog: [{$version}] and older " . ($actual === $expected ? 'match ' : 'hold no added entry against ') . "{$source}\n");
    if ($tagged) {
        exit(0);
    }
    // Main is no proof for the tagged sections below: they still have to match their tag.
    $compared = true;
}

if (!$compared) {
    fwrite(STDOUT, "released-changelog: no dated release section has a local tag or is on origin/main, nothing to compare\n");
}
exit(0);
