<?php

declare(strict_types=1);

/*
 * Builds agent-loop.phar from a production install (composer install --no-dev).
 *
 * Usage: php -d phar.readonly=0 tools/standalone/build-phar.php <package-root> <output.phar>
 *
 * The PHAR holds the package files and its vendor directory unchanged: no compaction, no
 * scoping, no rewritten paths. bin/agent-loop runs exactly as in a Composer install.
 */

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php -d phar.readonly=0 tools/standalone/build-phar.php <package-root> <output.phar>\n");
    exit(2);
}
if ((bool) ini_get('phar.readonly')) {
    fwrite(STDERR, "phar.readonly is on; run with -d phar.readonly=0.\n");
    exit(2);
}

$root = realpath($argv[1]);
if ($root === false || !is_file($root . '/bin/agent-loop') || !is_file($root . '/vendor/autoload.php')) {
    fwrite(STDERR, "Not a package root with an installed vendor directory: {$argv[1]}\n");
    exit(2);
}
$installed = require $root . '/vendor/composer/installed.php';
if (($installed['root']['dev'] ?? true) !== false) {
    fwrite(STDERR, "vendor/ contains dev dependencies; run composer install --no-dev first.\n");
    exit(2);
}

// Development-only trees of the package itself. Vendor packages are kept whole.
$excluded = ['tests/', 'tools/', 'build/', 'node_modules/', '.git/', '.github/', '.agent-loop/', '.agent-map/', 'var/'];

$output = $argv[2];
@unlink($output);
$phar = new Phar($output, 0, 'agent-loop.phar');
$phar->startBuffering();

$files = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS | FilesystemIterator::CURRENT_AS_FILEINFO),
);
$paths = [];
foreach ($files as $file) {
    if (!$file instanceof SplFileInfo || !$file->isFile()) {
        continue;
    }
    $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
    foreach ($excluded as $prefix) {
        if (str_starts_with($relative, $prefix)) {
            continue 2;
        }
    }
    $paths[$relative] = $file->getPathname();
}
// A sorted file list keeps the archive's entry order independent of the filesystem.
ksort($paths, SORT_STRING);
foreach ($paths as $relative => $absolute) {
    $phar->addFile($absolute, $relative);
}

// bin/agent-loop starts with a shebang line that PHP would print when it is included.
$entry = (string) file_get_contents($root . '/bin/agent-loop');
$phar->addFromString('bin/agent-loop', (string) preg_replace('{^#![^\n]*\n}', '', $entry));

$phar->setStub(<<<'STUB'
    #!/usr/bin/env php
    <?php
    Phar::mapPhar('agent-loop.phar');
    require 'phar://agent-loop.phar/bin/agent-loop';
    __HALT_COMPILER();
    STUB);
$phar->stopBuffering();
chmod($output, 0o755);

fwrite(STDERR, sprintf("Wrote %s with %d files.\n", $output, count($paths)));
