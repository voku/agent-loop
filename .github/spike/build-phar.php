<?php
// Minimal spike PHAR builder: no compaction, no scoping.
[$_, $src, $out] = $argv;
@unlink($out);
$phar = new Phar($out, 0, 'agent-loop.phar');
$phar->startBuffering();
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS));
$n = 0;
foreach ($it as $f) {
    $rel = substr($f->getPathname(), strlen($src) + 1);
    if (preg_match('#^(tests|build|\.git|node_modules)/#', $rel)) continue;
    $phar->addFile($f->getPathname(), $rel); $n++;
}
$bin = file_get_contents("$src/bin/agent-loop");
$bin = preg_replace('{^#!.*\n}', '', $bin);
$phar->addFromString('bin/agent-loop', $bin);
$phar->setStub("#!/usr/bin/env php\n<?php Phar::mapPhar('agent-loop.phar'); require 'phar://agent-loop.phar/bin/agent-loop'; __HALT_COMPILER();");
$phar->stopBuffering();
chmod($out, 0755);
fwrite(STDERR, "files=$n\n");
