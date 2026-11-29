<?php

declare(strict_types=1);

namespace voku\AgentLoop\Execution;

use RuntimeException;

/**
 * agent-loop's definitive refusal of one submitted stage result: its authority checked that exact result and will
 * not accept it, so resubmitting the same bytes is refused again.
 *
 * Operational failures (I/O, an unreadable Contract or evidence file, an inspection that could not run, locks) and
 * execution-state conditions (an open Attention, a completed plan) are not refusals of the result and stay plain
 * RuntimeException. A consumer such as agent-loop-runner may therefore give up a persisted result only on this type.
 * The message and its code prefix are unchanged; it extends RuntimeException so existing handlers keep working.
 */
final class StageResultRejected extends RuntimeException
{
}
