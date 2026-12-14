<?php

declare(strict_types=1);

/**
 * Prints a LikeC4 view as Mermaid that agent-loop's diagram validator accepts.
 *
 *   npx likec4@1.61.1 export json --skip-layout -o <dir>/architecture.json docs/architecture
 *   php tools/likec4-mermaid.php <dir>/architecture.json <view-id>
 *
 * Writes the diagram to stdout. A view that cannot be drawn faithfully, or
 * that fails the validator, exits 1 with the reason on stderr and no diagram.
 */

use voku\AgentLoop\Likec4\ViewMermaid;

require_once dirname(__DIR__) . '/vendor/autoload.php';

if ($argc !== 3 || in_array($argv[1], ['-h', '--help'], true)) {
    fwrite(STDERR, "Usage: php tools/likec4-mermaid.php <likec4-export.json> <view-id>\n");
    exit($argc === 2 && in_array($argv[1], ['-h', '--help'], true) ? 0 : 2);
}

$json = is_file($argv[1]) ? file_get_contents($argv[1]) : false;
if ($json === false) {
    fwrite(STDERR, sprintf("Cannot read %s.\n", $argv[1]));
    exit(2);
}

$export = json_decode($json, true);
if (!is_array($export)) {
    fwrite(STDERR, sprintf("%s is not a JSON object. Create it with `likec4 export json --skip-layout`.\n", $argv[1]));
    exit(2);
}

try {
    fwrite(STDOUT, (new ViewMermaid())->render($export, $argv[2]));
} catch (RuntimeException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}
