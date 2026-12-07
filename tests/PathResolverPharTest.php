<?php

declare(strict_types=1);

namespace voku\AgentLoop\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLoop\PathResolver;

/**
 * The standalone distribution resolves its package resources below phar://.
 *
 * @internal
 */
final class PathResolverPharTest extends TestCase
{
    public function testPharPathIsAbsolute(): void
    {
        self::assertTrue(PathResolver::isAbsolute('phar:///opt/agent-loop/agent-loop.phar/resources/hooks/claude'));
    }

    public function testJoinKeepsAPharPathInsteadOfPrefixingTheProjectRoot(): void
    {
        $resource = 'phar:///opt/agent loop/agent-loop.phar/resources/hooks/claude';

        self::assertSame($resource, PathResolver::join('/srv/project', $resource));
        self::assertSame('/srv/project/phar', PathResolver::join('/srv/project', 'phar'));
    }
}
