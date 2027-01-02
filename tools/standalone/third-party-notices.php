<?php

declare(strict_types=1);

/*
 * Writes THIRD_PARTY_NOTICES.md for the standalone distribution.
 *
 * Usage: php tools/standalone/third-party-notices.php <package-root> <runtime-license-dir> <output.md>
 *
 * <package-root> is the production install (composer install --no-dev) the PHAR is built from;
 * every package in its vendor/composer/installed.json is listed with its licence text.
 * <runtime-license-dir> holds the licence files of PHP and the libraries linked into
 * runtime/php, as written by `spc dump-license`.
 */

if ($argc !== 4) {
    fwrite(STDERR, "Usage: php tools/standalone/third-party-notices.php <package-root> <runtime-license-dir> <output.md>\n");
    exit(2);
}

[, $root, $runtimeLicenses, $output] = $argv;
$installed = json_decode((string) file_get_contents($root . '/vendor/composer/installed.json'), true);
if (!is_array($installed) || !is_array($installed['packages'] ?? null) || ($installed['dev'] ?? true) !== false) {
    fwrite(STDERR, "Expected vendor/composer/installed.json of a composer install --no-dev below {$root}.\n");
    exit(2);
}
if (!is_dir($runtimeLicenses)) {
    fwrite(STDERR, "Runtime licence directory not found: {$runtimeLicenses}\n");
    exit(2);
}

// Every LICENSE*, LICENCE* and COPYING* file: some packages ship one file per licence of a
// dual licence (voku/portable-utf8: LICENSE-APACHE and LICENSE-GPL).
$licenceFiles = static function (string $directory): array {
    $files = [];
    foreach ((is_dir($directory) ? scandir($directory) : false) ?: [] as $name) {
        if (preg_match('/^(LICEN[CS]E|COPYING)/i', $name) === 1 && is_file($directory . '/' . $name)) {
            $files[] = $directory . '/' . $name;
        }
    }
    sort($files, SORT_STRING);

    return $files;
};

$packages = $installed['packages'];
usort($packages, static fn (array $a, array $b): int => strcmp((string) $a['name'], (string) $b['name']));

$lines = [
    '# Third-party notices',
    '',
    'The standalone agent-loop distribution bundles the software below. agent-loop itself is',
    'licensed under the terms in LICENSE.',
    '',
    '## PHP packages in agent-loop.phar',
    '',
];
$texts = [];
$missing = [];
foreach ($packages as $package) {
    $name = (string) $package['name'];
    $licences = implode(', ', array_map('strval', (array) ($package['license'] ?? ['unknown'])));
    $lines[] = sprintf('- %s %s (%s)', $name, (string) ($package['version'] ?? ''), $licences);
    // A metapackage installs no files, so nothing of it is bundled.
    if (($package['type'] ?? '') === 'metapackage' || ($package['install-path'] ?? null) === null) {
        continue;
    }
    $files = $licenceFiles($root . '/vendor/composer/' . (string) $package['install-path']);
    if ($files === []) {
        $missing[] = $name;

        continue;
    }
    foreach ($files as $file) {
        $texts[] = ['### ' . $name . (count($files) > 1 ? ' (' . basename($file) . ')' : ''), (string) file_get_contents($file)];
    }
}
if ($missing !== []) {
    fwrite(STDERR, 'No licence file for bundled packages: ' . implode(', ', $missing) . "\n");
    exit(1);
}

$lines[] = '';
$lines[] = '## PHP runtime (runtime/php) and linked libraries';
$lines[] = '';
$runtimeFiles = glob(rtrim($runtimeLicenses, '/') . '/*') ?: [];
sort($runtimeFiles, SORT_STRING);
if ($runtimeFiles === []) {
    fwrite(STDERR, "The runtime licence directory is empty.\n");
    exit(1);
}
foreach ($runtimeFiles as $file) {
    // spc writes a SUMMARY.json next to the licence files.
    if (!is_file($file) || str_ends_with($file, '.json')) {
        continue;
    }
    $component = basename($file);
    $lines[] = '- ' . $component;
    $texts[] = ['### ' . $component, (string) file_get_contents($file)];
}
$lines[] = '';
$lines[] = 'libiconv, and the libmbfl in PHP\'s mbstring, are under the LGPL. Their source, as it was built, is in';
$lines[] = '`agent-loop-<version>-runtime-sources.tar.gz` beside this archive: https://github.com/voku/agent-loop/releases';

$lines[] = '';
$lines[] = '## Licence texts';
foreach ($texts as [$heading, $text]) {
    $lines[] = '';
    $lines[] = $heading;
    $lines[] = '';
    // A fence longer than any backtick run in the text, so a licence cannot close it.
    $longest = 0;
    if (preg_match_all('/`+/', $text, $runs) > 0) {
        $longest = max(array_map('strlen', $runs[0]));
    }
    $fence = str_repeat('`', max(3, $longest + 1));
    $lines[] = $fence . 'text';
    $lines[] = rtrim($text);
    $lines[] = $fence;
}

file_put_contents($output, implode("\n", $lines) . "\n");
fwrite(STDERR, sprintf("Wrote %s: %d packages, %d runtime licence files.\n", $output, count($packages), count($runtimeFiles)));
