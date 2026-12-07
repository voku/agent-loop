<?php

declare(strict_types=1);

/*
 * Asserts that `PHP_BINARY -n -l` (how agent-loop and agent-edit lint edited files) only
 * parses: valid code passes without running, invalid code fails.
 *
 * Usage: <php> -n tools/standalone/lint-probe.php <scratch-directory>
 */

$directory = $argv[1] ?? '';
if ($directory === '' || !is_dir($directory)) {
    fwrite(STDERR, "Usage: php -n lint-probe.php <scratch-directory>\n");
    exit(2);
}

$marker = $directory . '/lint-probe-executed';
@unlink($marker);
$valid = $directory . '/valid.php';
$invalid = $directory . '/invalid.php';
file_put_contents($valid, '<?php file_put_contents(' . var_export($marker, true) . ", 'ran');\n");
file_put_contents($invalid, "<?php function broken( {\n");

$lint = static function (string $file): int {
    $process = proc_open([PHP_BINARY, '-n', '-l', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        return -1;
    }
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    return proc_close($process);
};

$validExit = $lint($valid);
$invalidExit = $lint($invalid);
$executed = is_file($marker);
$result = [
    'php_binary' => PHP_BINARY,
    'php_version' => PHP_VERSION,
    'sapi' => PHP_SAPI,
    'valid_exit' => $validExit,
    'invalid_exit' => $invalidExit,
    'executed' => $executed,
];
echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";

$failures = [];
if (PHP_BINARY === '') {
    $failures[] = 'PHP_BINARY is empty, so agent-loop cannot start PHP child processes';
}
if ($validExit !== 0) {
    $failures[] = "lint rejected valid code (exit {$validExit})";
}
if ($invalidExit === 0) {
    $failures[] = 'lint accepted invalid code';
}
if ($executed) {
    $failures[] = 'lint executed the file it should only parse';
}
foreach ($failures as $failure) {
    fwrite(STDERR, "FAIL: {$failure}\n");
}
exit($failures === [] ? 0 : 1);
