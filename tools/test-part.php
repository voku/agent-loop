<?php

declare(strict_types=1);

/**
 * Prints the PHPUnit configuration for one share of the test files, so that CI can run them on several machines:
 * `php tools/test-part.php 1/3`.
 *
 * Deals out whole files in turn, sorted by name. ParaTest's own `--shard` deals out single tests in the order it finds
 * them, and a data provider that reads a directory has no fixed order: machines that disagree about it would both leave
 * out the same test, and every part would still pass.
 */

use SebastianBergmann\FileIterator\Facade;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

if (preg_match('~^([1-9][0-9]*)/([1-9][0-9]*)$~D', $argv[1] ?? '', $share) !== 1 || (int) $share[1] > (int) $share[2]) {
    fwrite(STDERR, "Usage: php tools/test-part.php <part>/<parts>, for example 1/3\n");
    exit(2);
}

$configuration = new DOMDocument();
$configuration->load($root . '/phpunit.xml');
$phpunit = $configuration->documentElement;
$suite = (new DOMXPath($configuration))->query('//testsuite[@name = //phpunit/@defaultTestSuite]')->item(0);
if (!$phpunit instanceof DOMElement || !$suite instanceof DOMElement) {
    fwrite(STDERR, "phpunit.xml has no default test suite.\n");
    exit(1);
}
$paths = static fn (string $name): array => array_map(
    static fn (DOMElement $element): string => $root . '/' . trim($element->textContent),
    iterator_to_array($suite->getElementsByTagName($name), false),
);
$files = (new Facade())->getFilesAsArray($paths('directory'), 'Test.php', '', $paths('exclude'));
sort($files);

$suite->textContent = '';
foreach ($files as $index => $file) {
    if ($index % (int) $share[2] === (int) $share[1] - 1) {
        $suite->appendChild($configuration->createElement('file'))->textContent = $file;
    }
}
$phpunit->setAttribute('bootstrap', $root . '/' . $phpunit->getAttribute('bootstrap'));
echo $configuration->saveXML();
