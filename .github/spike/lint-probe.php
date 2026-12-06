<?php
// Spike probe: what does PHP_BINARY -n -l do under this runtime/SAPI?
if (getenv('LINT_PROBE_CHILD') === '1') {
    // Reached only if the child re-ran this embedded script instead of linting (micro self-exec).
    fwrite(STDOUT, "CHILD_RAN_EMBEDDED_SCRIPT\n");
    exit(3);
}
[, $dir] = $argv;
$lint = static function (string $file): array {
    $p = proc_open([PHP_BINARY, '-n', '-l', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['LINT_PROBE_CHILD' => '1'] + getenv());
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    return ['exit' => proc_close($p), 'output' => trim($out)];
};
$marker = $dir . '/MARKER';
file_put_contents($dir . '/side_effect.php', "<?php\nfile_put_contents(" . var_export($marker, true) . ", 'executed');\n");
file_put_contents($dir . '/bad_syntax.php', "<?php\nfunction (\n");
$r = [
    'sapi' => PHP_SAPI,
    'binary' => PHP_BINARY,
    'version' => PHP_VERSION,
    'micro' => function_exists('micro_get_self_filename'),
    'side_effect_lint' => $lint($dir . '/side_effect.php'),
    'bad_syntax_lint' => $lint($dir . '/bad_syntax.php'),
];
$r['marker_created'] = is_file($marker);
echo json_encode($r, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
