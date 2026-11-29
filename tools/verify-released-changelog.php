<?php

declare(strict_types=1);

/*
 * Fails when a released CHANGELOG section differs from the tagged release.
 *
 * A branch opened before a release-prep commit adds its entry under
 * [Unreleased]; when it merges after the release, Git's text merge can place
 * that entry inside the newly released section instead. This compares
 * everything from the newest tagged version's heading to the end of the file
 * with the same span of CHANGELOG.md at that tag.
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

foreach ($matches[1] as $version) {
    if ($git('rev-parse', '--verify', '--quiet', 'refs/tags/' . $version) === null) {
        // Not tagged yet: a release-prep commit adds this section before its marker.
        continue;
    }

    $tagged = $git('show', $version . ':CHANGELOG.md');
    if ($tagged === null) {
        fwrite(STDERR, "released-changelog: cannot read CHANGELOG.md at tag {$version}\n");
        exit(1);
    }

    $expected = $span($tagged, $version);
    $actual = $span($current, $version);
    if ($expected === null) {
        fwrite(STDERR, "released-changelog: tag {$version} has no \"## [{$version}]\" section\n");
        exit(1);
    }
    if ($actual !== $expected) {
        fwrite(STDERR, "released-changelog: the [{$version}] section or an older one differs from tag {$version}.\n"
            . "Move new entries under [Unreleased]; released sections must stay byte-identical to their tag.\n");
        exit(1);
    }

    fwrite(STDOUT, "released-changelog: [{$version}] and older match tag {$version}\n");
    exit(0);
}

fwrite(STDOUT, "released-changelog: no dated release section has a local tag, nothing to compare\n");
exit(0);
