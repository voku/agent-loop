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
function nestedIf(string $root, bool $check): bool {
    if ($check) {
        $metadata = $root . '/.git';
        return is_dir($metadata); // MUST_DETECT
    } elseif ($root === '') {
        $metadata = $root . '/.git';
        return is_dir($metadata); // MUST_DETECT
    } else {
        $metadata = $root . '/.git';
        return is_dir($metadata); // MUST_DETECT
    }
}
/** @param list<string> $roots */
function loops(array $roots): bool {
    foreach ($roots as $root) {
        $metadata = $root . '/.git';
        if (is_dir($metadata)) { // MUST_DETECT
            return true;
        }
    }
    while ($roots !== []) {
        $metadata = array_pop($roots) . '/.git';
        if (is_dir($metadata)) { // MUST_DETECT
            return true;
        }
    }
    return false;
}
function tried(string $root): bool {
    try {
        $metadata = $root . '/.git';
        return is_dir($metadata); // MUST_DETECT
    } catch (\RuntimeException) {
        $metadata = $root . '/.git';
        return is_dir($metadata); // MUST_DETECT
    }
}
function switched(string $root, int $mode): bool {
    switch ($mode) {
        case 1:
            $metadata = $root . '/.git';
            return is_dir($metadata); // MUST_DETECT
        default:
            return false;
    }
}
function negated(string $root): bool {
    $metadata = $root . '/.git';
    if (!is_dir($metadata)) { // MUST_DETECT
        return false;
    }
    return true;
}
function closureInBlock(string $root, bool $check): ?\Closure {
    if ($check) {
        return static function () use ($root): bool {
            $metadata = $root . '/.git';
            return is_dir($metadata); // MUST_DETECT
        };
    }
    return null;
}
function negatedReturn(string $root): bool {
    $metadata = $root . '/.git';
    return !is_dir($metadata); // MUST_DETECT
}
