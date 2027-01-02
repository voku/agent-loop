<?php

declare(strict_types=1);

namespace voku\AgentLoop\Cli;

use php_user_filter;

/** Applies {@see PrintedCommands} to what is written to the error stream, where a refusal names the next command. */
final class PrintedCommandsFilter extends php_user_filter
{
    private const string NAME = 'agent-loop.printed-commands';

    public static function attach(PrintedCommands $printed): void
    {
        if (!defined('STDERR')) {
            return;
        }
        if (!in_array(self::NAME, stream_get_filters(), true)) {
            stream_filter_register(self::NAME, self::class);
        }
        stream_filter_append(\STDERR, self::NAME, STREAM_FILTER_WRITE, $printed);
    }

    /**
     * @param resource $in
     * @param resource $out
     * @param int $consumed
     */
    public function filter($in, $out, &$consumed, bool $closing): int
    {
        while (($bucket = stream_bucket_make_writeable($in)) !== null) {
            $consumed = $consumed + (int) $bucket->datalen;
            if ($this->params instanceof PrintedCommands) {
                $bucket->data = PrintedCommands::shown($this->params->inText($bucket->data));
            }
            stream_bucket_append($out, $bucket);
        }

        return PSFS_PASS_ON;
    }
}
