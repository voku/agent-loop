<?php
declare(strict_types=1);
namespace voku\AgentLoop\Init\GitShapeProbe;
use voku\AgentLoop\GitWorkTree;
function owner(string $root): bool {
    return GitWorkTree::detected($root);
}
function unrelated(string $root): bool {
    $metadata = $root . '/cache';
    return is_dir($metadata);
}
function overwritten(string $root): bool {
    $metadata = $root . '/.git';
    $metadata = $root . '/cache';
    return is_dir($metadata);
}
function branch(string $root, bool $change): bool {
    $metadata = $root . '/.git';
    if ($change) {
        $metadata = $root . '/cache';
        return is_dir($metadata);
    }
    return false;
}
function differentVariable(string $root): bool {
    $cache = $root . '/cache';
    $metadata = $root . '/.git';
    return is_dir($cache);
}
function parentList(string $root, bool $check): bool {
    if ($check) {
        $metadata = $root . '/.git';
    }
    return is_dir($root . '/cache') && isset($metadata);
}
function assignedInBlockCheckedInParent(string $root, bool $check): bool {
    $metadata = $root;
    if ($check) {
        $metadata = $root . '/.git';
    }
    return is_dir($metadata);
}
function siblingList(string $root, bool $check): bool {
    if ($check) {
        $metadata = $root . '/.git';
    } else {
        return is_dir($root . '/cache');
    }
    return false;
}
function nestedReassignment(string $root, bool $check): bool {
    if ($check) {
        $metadata = $root . '/.git';
        $metadata = $root . '/cache';
        if (!is_dir($metadata)) {
            return false;
        }
    }
    return true;
}
function nestedDifferentVariable(string $root, bool $check): bool {
    if ($check) {
        $metadata = $root . '/.git';
        if (!is_dir($root)) {
            return false;
        }
    }
    return true;
}
