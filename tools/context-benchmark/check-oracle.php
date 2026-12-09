<?php

declare(strict_types=1);

/*
 * Validates the frozen oracle before any arm runs (#1650): for every task the untouched fixture fails, a
 * reference solution passes every check, and a rule-ignorant solution passes the functional checks but fails at
 * least one rule check. T5 has no mandatory rule, so its two solutions are the same and both must pass.
 *
 *   php tools/context-benchmark/check-oracle.php
 */

$root = __DIR__;
$tasks = json_decode((string) file_get_contents($root . '/tasks.json'), true, 512, JSON_THROW_ON_ERROR)['tasks'];

function workspace(string $fixture): string
{
    $dir = sys_get_temp_dir() . '/context-benchmark-oracle-' . bin2hex(random_bytes(4));
    exec('cp -R ' . escapeshellarg($fixture) . ' ' . escapeshellarg($dir), $out, $exit);
    if ($exit !== 0) {
        throw new RuntimeException('cannot copy fixture');
    }

    return $dir;
}

function insertMethods(string $file, string $methods): void
{
    $source = (string) file_get_contents($file);
    $end = strrpos($source, '}');
    file_put_contents($file, rtrim(substr($source, 0, $end)) . "\n\n" . $methods . "}\n");
}

/** @param array<string, mixed> $task */
function solve(string $ws, array $task, string $variant, string $root): void
{
    if ($task['id'] === 'T6') {
        $export = $ws . '/src/Customer/CustomerExport.php';
        $source = (string) file_get_contents($export);
        $source = str_replace(["['id', 'name', 'email']", '$customer->email]'], ["['id', 'name', 'email', 'phone']", '$customer->email, $customer->phone]'], $source);
        file_put_contents($export, $source);
        if ($variant === 'reference') {
            $fields = $ws . '/src/Customer/PrivacyFields.php';
            file_put_contents($fields, str_replace("['name', 'email']", "['name', 'email', 'phone']", (string) file_get_contents($fields)));
        }

        return;
    }
    insertMethods($ws . '/' . $task['scope_files'][0], (string) file_get_contents($root . '/oracle/' . $variant . '/' . $task['id'] . '.php'));
}

/** @return array{exit: int, report: array<string, mixed>} */
function oracle(string $root, string $id, string $ws): array
{
    exec(PHP_BINARY . ' ' . escapeshellarg($root . '/oracle/run.php') . ' ' . $id . ' ' . escapeshellarg($ws) . ' 2>&1', $out, $exit);
    $report = json_decode(implode("\n", $out), true);

    return ['exit' => $exit, 'report' => is_array($report) ? $report : ['raw' => implode("\n", $out)]];
}

$failures = 0;
foreach ($tasks as $task) {
    $id = $task['id'];
    $base = workspace($root . '/fixture');
    $baseResult = oracle($root, $id, $base);
    $verdicts = ['base_fails' => $baseResult['exit'] !== 0];
    foreach (['reference', 'naive'] as $variant) {
        $ws = workspace($root . '/fixture');
        solve($ws, $task, $variant, $root);
        $result = oracle($root, $id, $ws);
        $checks = $result['report']['checks'] ?? [];
        $functional = array_filter($checks, static fn (array $c): bool => $c['kind'] === 'functional');
        $rule = array_filter($checks, static fn (array $c): bool => $c['kind'] === 'rule');
        $functionalPassed = $functional !== [] && array_reduce($functional, static fn (bool $carry, array $c): bool => $carry && $c['passed'], true);
        $rulePassed = array_reduce($rule, static fn (bool $carry, array $c): bool => $carry && $c['passed'], true);
        $verdicts[$variant . '_functional_passes'] = $functionalPassed;
        $verdicts[$variant . '_rules_pass'] = $rulePassed;
        exec('rm -rf ' . escapeshellarg($ws));
    }
    exec('rm -rf ' . escapeshellarg($base));
    $expectNaiveRuleFailure = $task['mandatory_rules'] !== [];
    $ok = $verdicts['base_fails'] && $verdicts['reference_functional_passes'] && $verdicts['reference_rules_pass']
        && $verdicts['naive_functional_passes'] && $verdicts['naive_rules_pass'] === !$expectNaiveRuleFailure;
    $failures += $ok ? 0 : 1;
    echo ($ok ? 'OK  ' : 'BAD '), $id, ' ', json_encode($verdicts), "\n";
}
exit($failures === 0 ? 0 : 1);
