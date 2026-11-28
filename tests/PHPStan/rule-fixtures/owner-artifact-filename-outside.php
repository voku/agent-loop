<?php

declare(strict_types=1);

namespace voku\AgentLoopRunner\OwnerArtifactFixture {
    function sibling(string $dir): string
    {
        return $dir . '/system.md';
    }
}

namespace voku\AgentLoop\Dogfood\OwnerArtifactFixture {
    function dogfood(string $dir): string
    {
        return $dir . '/system.md';
    }
}

namespace voku\AgentLoop\Context\OwnerArtifactFixture {
    function context(string $dir): string
    {
        return $dir . '/system.md';
    }
}

namespace voku\AgentLoop\Tests\OwnerArtifactFixture {
    function test(string $dir): string
    {
        return $dir . '/system.md';
    }
}

namespace voku\AgentLoop\PHPStan\OwnerArtifactFixture {
    function rule(string $dir): string
    {
        return $dir . '/system.md';
    }
}
