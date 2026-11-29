<?php

declare(strict_types=1);

const AGENT_LOOP_CURSOR_MAX_INPUT_BYTES = 1_048_576;

$rawPayload = stream_get_contents(STDIN, AGENT_LOOP_CURSOR_MAX_INPUT_BYTES + 1);
if (!is_string($rawPayload)) {
    fwrite(STDERR, "Unable to read Cursor hook payload.\n");
    exit(1);
}
if ($rawPayload === '' || strlen($rawPayload) > AGENT_LOOP_CURSOR_MAX_INPUT_BYTES) {
    fwrite(STDERR, "Cursor hook payload is empty or exceeds 1 MiB.\n");
    exit(1);
}

try {
    $payload = json_decode($rawPayload, false, 64, JSON_THROW_ON_ERROR);
} catch (JsonException $exception) {
    fwrite(STDERR, 'Cursor hook payload is not valid JSON: ' . $exception->getMessage() . "\n");
    exit(1);
}

if (!$payload instanceof stdClass) {
    fwrite(STDERR, "Cursor hook payload must be a JSON object.\n");
    exit(1);
}

$command = $payload->command ?? null;
if (!is_string($command) || trim($command) === '') {
    fwrite(STDERR, "Cursor beforeShellExecution payload is missing a non-empty command.\n");
    exit(1);
}

$projectRoot = getcwd();
if (!is_string($projectRoot) || $projectRoot === '') {
    fwrite(STDERR, "Unable to resolve Cursor project directory.\n");
    exit(1);
}
$payloadRoot = $payload->cwd ?? null;
if (is_string($payloadRoot) && $payloadRoot !== '' && is_dir($payloadRoot)) {
    $projectRoot = realpath($payloadRoot) ?: $payloadRoot;
}
$searchRoot = $projectRoot;
while (true) {
    if (is_file($searchRoot . '/.agent-loop/init.json') || file_exists($searchRoot . '/.git')) {
        $projectRoot = $searchRoot;
        break;
    }

    $parent = dirname($searchRoot);
    if ($parent === $searchRoot) {
        break;
    }
    $searchRoot = $parent;
}

$publicationModes = ['git_push' => 'deny', 'pr_create' => 'deny', 'pr_merge' => 'deny'];
$configPath = rtrim($projectRoot, '/') . '/.agent-loop/init.json';
if (is_file($configPath)) {
    $configContent = file_get_contents($configPath);
    $configShape = is_string($configContent) ? json_decode($configContent, false) : null;
    if (!$configShape instanceof stdClass) {
        fwrite(STDERR, "Project init config is not a readable JSON object.\n");
        exit(1);
    }
    if (property_exists($configShape, 'host_policy')) {
        $hostPolicy = $configShape->host_policy;
        if (!$hostPolicy instanceof stdClass || !(($hostPolicy->publication ?? null) instanceof stdClass)) {
            fwrite(STDERR, "host_policy.publication must be an object.\n");
            exit(1);
        }
        foreach (array_keys(get_object_vars($hostPolicy)) as $key) {
            if (!in_array($key, ['publication', 'reason'], true)) {
                fwrite(STDERR, 'host_policy contains an unknown setting: ' . json_encode($key, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
                exit(1);
            }
        }
        foreach (array_keys(get_object_vars($hostPolicy->publication)) as $operation) {
            if (!in_array($operation, ['git_push', 'pr_create', 'pr_merge'], true)) {
                fwrite(STDERR, 'host_policy.publication contains an unknown operation: ' . json_encode($operation, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
                exit(1);
            }
        }
        foreach (['git_push', 'pr_create', 'pr_merge'] as $operation) {
            if (!property_exists($hostPolicy->publication, $operation)) {
                continue;
            }
            $mode = $hostPolicy->publication->{$operation};
            if (!is_string($mode) || !in_array($mode, ['deny', 'host_managed'], true)) {
                fwrite(STDERR, 'host_policy.publication.' . $operation . " must be deny or host_managed.\n");
                exit(1);
            }
            $publicationModes[$operation] = $mode;
        }
        if (property_exists($hostPolicy, 'reason')
            && (!is_string($hostPolicy->reason) || trim($hostPolicy->reason) === '')) {
            fwrite(STDERR, "host_policy.reason must be a non-empty string.\n");
            exit(1);
        }
        if (in_array('host_managed', $publicationModes, true)) {
            if (!isset($hostPolicy->reason) || !is_string($hostPolicy->reason) || trim($hostPolicy->reason) === '') {
                fwrite(STDERR, "host_policy.reason is required when a publication operation is host_managed.\n");
                exit(1);
            }
        }
    }
}

$blockedCommands = [
    'git_push' => ['~(?<![A-Za-z0-9_-])git(?![A-Za-z0-9_-])[\\s\\S]*?(?<![A-Za-z0-9_-])push(?![A-Za-z0-9_-])~i', 'git push'],
    'pr_create' => ['~(?<![A-Za-z0-9_-])gh(?![A-Za-z0-9_-])[\\s\\S]*?(?<![A-Za-z0-9_-])pr(?![A-Za-z0-9_-])[\\s\\S]*?(?<![A-Za-z0-9_-])create(?![A-Za-z0-9_-])~i', 'gh pr create'],
    'pr_merge' => ['~(?<![A-Za-z0-9_-])gh(?![A-Za-z0-9_-])[\\s\\S]*?(?<![A-Za-z0-9_-])pr(?![A-Za-z0-9_-])[\\s\\S]*?(?<![A-Za-z0-9_-])merge(?![A-Za-z0-9_-])~i', 'gh pr merge'],
];

$hostManagedMatch = null;
foreach ($blockedCommands as $operation => [$pattern, $label]) {
    $matched = preg_match($pattern, $command);
    if ($matched === false) {
        fwrite(STDERR, "Cursor authority policy regex failed.\n");
        exit(1);
    }
    if ($matched !== 1) {
        continue;
    }

    if ($publicationModes[$operation] === 'host_managed') {
        $hostManagedMatch ??= $label;
        continue;
    }

    echo json_encode([
        'permission' => 'deny',
        'user_message' => 'agent-loop blocks authority-bearing remote mutation: ' . $label . '.',
        'agent_message' => 'Remote mutation is denied by project publication policy.',
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

if ($hostManagedMatch !== null) {
    echo json_encode([
        'permission' => 'ask',
        'user_message' => 'Cursor must approve this host-managed publication command: ' . $hostManagedMatch . '.',
        'agent_message' => 'This publication operation is host-managed; follow Cursor permission controls.',
    ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

echo json_encode(
    ['permission' => 'allow'],
    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
) . "\n";
