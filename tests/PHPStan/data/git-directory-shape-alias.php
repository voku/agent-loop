<?php
declare(strict_types=1);
namespace voku\AgentLoop\Init\GitShapeProbe;
use voku\AgentLoop\GitWorkTree;
function direct(string $root): bool {
    return is_dir($root . '/.git'); // MUST_DETECT
}
function alias(string $root): bool {
    $metadata = $root . '/.git';
    return is_dir($metadata); // MUST_DETECT
}
function split(string $root): bool {
    return is_dir($root . '/' . '.git'); // MUST_DETECT
}
final class Example {
    public function alias(string $root): bool {
        $metadata = $root . '/.git';
        if (is_dir($metadata)) { // MUST_DETECT
            return true;
        }
        return false;
    }
}
function closure(string $root): \Closure {
    return static function () use ($root): bool {
        $metadata = $root . '/.git';
        return is_dir($metadata); // MUST_DETECT
    };
}
