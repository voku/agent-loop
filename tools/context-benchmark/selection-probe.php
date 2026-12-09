<?php

declare(strict_types=1);

/*
 * Arm B selection probe of the context benchmark (#1650). For every frozen task it copies the fixture into a fresh
 * Git repository, runs the real governed path (workflow plan with the task text as goal and the task's scope file,
 * approve by a fixture identity, enter) and measures what the compiled Recall briefing (`system.md`) delivers:
 * which mandatory rules, which superseded sources, which memory sections and documents, how large, how long.
 *
 *   php tools/context-benchmark/selection-probe.php [--agent-loop=bin/agent-loop] [--variant=noindex|indexed] [--tasks=T1,T2]
 *
 * `indexed` builds the agent-map snapshot and Search index first, which `enter` recommends when the index is missing. The probe measures
 * selection only; it says nothing about whether an agent applies a delivered rule. Prints one JSON line per task.
 */

$options = getopt('', ['agent-loop:', 'variant:', 'tasks:']);
$agentLoop = realpath((string) ($options['agent-loop'] ?? __DIR__ . '/../../bin/agent-loop'));
$variant = (string) ($options['variant'] ?? 'noindex');
if ($agentLoop === false || !in_array($variant, ['noindex', 'indexed'], true)) {
    fwrite(STDERR, "usage: selection-probe.php [--agent-loop=path] [--variant=noindex|indexed] [--tasks=T1,T2]\n");
    exit(2);
}
$spec = json_decode((string) file_get_contents(__DIR__ . '/tasks.json'), true, 512, JSON_THROW_ON_ERROR);
$only = isset($options['tasks']) ? explode(',', (string) $options['tasks']) : null;
$fixture = __DIR__ . '/fixture';

function run(string $cwd, array $command): array
{
    $start = hrtime(true);
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
    if (!is_resource($process)) {
        throw new RuntimeException('cannot start ' . implode(' ', $command));
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);

    return ['exit' => $exit, 'ms' => (int) round((hrtime(true) - $start) / 1e6), 'out' => (string) $stdout . (string) $stderr];
}

function must(array $result, string $step): array
{
    if ($result['exit'] !== 0) {
        throw new RuntimeException($step . " failed:\n" . $result['out']);
    }

    return $result;
}

function normalized(string $text): string
{
    return (string) preg_replace('/\s+/', ' ', $text);
}

function contains(string $haystack, string $needle): bool
{
    return str_contains(normalized($haystack), normalized($needle));
}

/** @return list<string> */
function memoryHeadings(string $memory): array
{
    preg_match_all('/^## (.+)$/m', $memory, $matches);

    return $matches[1];
}

$memory = (string) file_get_contents($fixture . '/MEMORY.md');
$memorySections = [];
foreach (preg_split('/(?=^## )/m', $memory) ?: [] as $section) {
    if (preg_match('/^## (.+)$/m', $section, $m) === 1 && str_starts_with($section, '## ')) {
        $memorySections[$m[1]] = $section;
    }
}

foreach ($spec['tasks'] as $task) {
    if ($only !== null && !in_array($task['id'], $only, true)) {
        continue;
    }
    $ws = sys_get_temp_dir() . '/context-benchmark-' . strtolower($task['id']) . '-' . bin2hex(random_bytes(4));
    must(run(sys_get_temp_dir(), ['cp', '-R', $fixture, $ws]), 'copy');
    foreach ([['git', 'init', '-q'], ['git', 'config', 'user.email', 'fixture@example.invalid'], ['git', 'config', 'user.name', 'fixture'], ['git', 'add', '-A'], ['git', 'commit', '-qm', 'fixture']] as $git) {
        must(run($ws, $git), 'git');
    }
    $file = $task['scope_files'][0];
    $cli = [PHP_BINARY, $agentLoop];
    must(run($ws, [...$cli, 'workflow', 'plan', $task['id'], '--by', 'planner', '--file', $file, '--goal', $task['task'], '--validation', 'php -l ' . $file]), 'plan');
    must(run($ws, [...$cli, 'workflow', 'approve', $task['id'], '--revision', '1', '--by', 'fixture-human']), 'approve');
    must(run($ws, [...$cli, 'workflow', 'execution-profile', $task['id'], '--profile', 'surgical', '--by', 'fixture-human']), 'execution-profile');
    $indexMs = null;
    if ($variant === 'indexed') {
        $indexMs = must(run($ws, [...$cli, 'map', 'build']), 'map build')['ms'];
        $indexMs += must(run($ws, [...$cli, 'map', 'search-index', 'build']), 'map search-index build')['ms'];
    }
    $enter = must(run($ws, [...$cli, 'enter', $task['id'], '--format=json']), 'enter');
    $recallDir = $ws . '/.agent-loop/recall/' . $task['id'];
    $briefing = (string) file_get_contents($recallDir . '/system.md');
    $facts = json_decode((string) file_get_contents($recallDir . '/facts.json'), true, 512, JSON_THROW_ON_ERROR);
    $facts = $facts['facts'] ?? $facts;

    $documents = [];
    $memoryPruned = null;
    foreach ($facts as $fact) {
        $payload = $fact['payload'] ?? [];
        if (isset($payload['document_id'])) {
            $documents[$payload['document_id']] = ['truncated' => (bool) ($payload['truncated'] ?? false)];
        }
        if (($fact['kind'] ?? $fact['type'] ?? null) === 'memory') {
            $memoryPruned = (bool) ($payload['is_pruned'] ?? false);
        }
    }
    $deliveredSections = [];
    foreach ($memorySections as $heading => $section) {
        if (contains($briefing, $section)) {
            $deliveredSections[] = $heading;
        }
    }

    $rules = [];
    $ruleUnits = [];
    foreach ($task['mandatory_rules'] as $rule) {
        $delivered = contains($briefing, $rule['fingerprint']);
        $rules[] = ['id' => $rule['id'], 'source' => $rule['source'], 'delivered' => $delivered];
        $ruleUnits[] = $rule['source'] === 'MEMORY.md' ? 'memory:' . ltrim($rule['locator'], '# ') : $rule['source'];
    }
    $superseded = [];
    foreach ($task['superseded_sources'] ?? [] as $source) {
        $superseded[] = ['source' => $source['source'], 'delivered' => contains($briefing, $source['fingerprint'])];
    }
    $documentSources = [];
    foreach (json_decode((string) file_get_contents($fixture . '/docs/recall-documents.json'), true, 512, JSON_THROW_ON_ERROR)['documents'] as $document) {
        $documentSources[$document['id']] = 'docs/' . $document['source'];
    }
    $units = [...array_map(static fn (string $h): string => 'memory:' . $h, $deliveredSections), ...array_map(static fn (string $id): string => $documentSources[$id] ?? $id, array_keys($documents))];
    $noise = array_values(array_diff($units, $ruleUnits));

    echo json_encode([
        'task' => $task['id'],
        'category' => $task['category'],
        'variant' => $variant,
        'mandatory_rules' => $rules,
        'mandatory_recall' => $rules === [] ? null : count(array_filter($rules, static fn (array $r): bool => $r['delivered'])) / count($rules),
        'superseded_sources' => $superseded,
        'memory' => ['pruned' => $memoryPruned, 'sections_delivered' => $deliveredSections],
        'documents' => $documents,
        'delivered_units' => count($units),
        'noise_units' => $noise,
        'briefing_bytes' => strlen($briefing),
        'briefing_tokens_estimate' => (int) ceil(strlen($briefing) / 4),
        'tokens_method' => 'estimate: bytes / 4, no tokenizer',
        'enter_ms' => $enter['ms'],
        'search_index_ms' => $indexMs,
    ], JSON_UNESCAPED_SLASHES), "\n";
    run(sys_get_temp_dir(), ['rm', '-rf', $ws]);
}
