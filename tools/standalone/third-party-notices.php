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

$licenceFile = static function (string $directory): ?string {
    foreach (['LICENSE', 'LICENSE.md', 'LICENSE.txt', 'LICENCE', 'COPYING', 'license', 'License.txt'] as $name) {
        if (is_file($directory . '/' . $name)) {
            return $directory . '/' . $name;
        }
    }

    return null;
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
foreach ($packages as $package) {
    $name = (string) $package['name'];
    $licences = implode(', ', array_map('strval', (array) ($package['license'] ?? ['unknown'])));
    $lines[] = sprintf('- %s %s (%s)', $name, (string) ($package['version'] ?? ''), $licences);
    $directory = $root . '/vendor/composer/' . (string) ($package['install-path'] ?? ('../' . $name));
    $file = $licenceFile($directory);
    if ($file === null) {
        fwrite(STDERR, "No licence file for {$name}; listed by its declared licence only.\n");

        continue;
    }
    $texts[] = ['### ' . $name, (string) file_get_contents($file)];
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
$lines[] = '## Licence texts';
foreach ($texts as [$heading, $text]) {
    $lines[] = '';
    $lines[] = $heading;
    $lines[] = '';
    $lines[] = '```text';
    $lines[] = rtrim($text);
    $lines[] = '```';
}

file_put_contents($output, implode("\n", $lines) . "\n");
fwrite(STDERR, sprintf("Wrote %s: %d packages, %d runtime licence files.\n", $output, count($packages), count($runtimeFiles)));
