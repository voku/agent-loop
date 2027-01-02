<?php

declare(strict_types=1);

namespace voku\AgentLoop;

/** What the PHP that runs agent-loop has to offer. */
final readonly class PhpRuntime
{
    /** Composer checks this too, but another PHP may have installed the project than the one that runs it. */
    public static function missingExtension(): ?string
    {
        return extension_loaded('pdo_sqlite')
            ? null
            : 'PHP ' . \PHP_VERSION . ' without the extension pdo_sqlite; the project map cannot be built. '
                . 'Install it for this PHP (Debian and Ubuntu: php-sqlite3)';
    }
}
