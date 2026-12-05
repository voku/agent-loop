<?php

declare(strict_types=1);

namespace voku\AgentLoop\Presentation\Mermaid;

use voku\AgentLoop\Presentation\TerminalText;

/**
 * Optional Unicode drawing of an already-validated diagram through Node.js.
 *
 * Node.js is never required: every failure (no Node, an old Node without the
 * permission model, a timeout, too much output, a renderer error) returns a
 * reason and the caller shows its text outline instead. The process gets no
 * shell, no inherited NODE_OPTIONS, read access to the visual resources only,
 * no write, child-process or worker access, and a hard time limit.
 */
final readonly class NodeMermaidAsciiRenderer
{
    public const float TIMEOUT_SECONDS = 5.0;
    public const int MAX_OUTPUT_BYTES = 262144;

    public function __construct(
        private string $nodeBinary = 'node',
        private float $timeoutSeconds = self::TIMEOUT_SECONDS,
        private ?string $resourceRoot = null,
    ) {
    }

    /** @return array{text: ?string, reason: ?string} text on success, otherwise the reason for the fallback */
    public function render(MermaidDiagram $diagram): array
    {
        if (!$diagram->isValid()) {
            return ['text' => null, 'reason' => 'the diagram was rejected'];
        }
        if ($diagram->terminalCaveat !== null) {
            return ['text' => null, 'reason' => $diagram->terminalCaveat];
        }
        $bundle = MermaidRendererBundle::verified($this->resourceRoot);
        if ($bundle === null) {
            return ['text' => null, 'reason' => 'the bundled renderer is missing or does not match its checksum'];
        }

        $command = [
            $this->nodeBinary,
            '--permission',
            '--allow-fs-read=' . $bundle->root,
            '--max-old-space-size=128',
            $bundle->asciiBridgePath(),
        ];
        $path = getenv('PATH');
        $environment = ['PATH' => is_string($path) ? $path : '/usr/local/bin:/usr/bin:/bin'];
        $pipes = [];
        $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
        if (!is_resource($process)) {
            return ['text' => null, 'reason' => 'Node.js was not found or could not be started'];
        }

        fwrite($pipes[0], $diagram->source);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $this->timeoutSeconds;
        $timedOut = false;
        $tooLarge = false;
        while (true) {
            $read = [$pipes[1], $pipes[2]];
            $write = null;
            $except = null;
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                $timedOut = true;
                break;
            }
            if (@stream_select($read, $write, $except, 0, (int) min(200000, $remaining * 1000000)) === false) {
                // Without select the deadline cannot be watched: stop the process like a timeout.
                $timedOut = true;
                break;
            }
            foreach ($read as $stream) {
                $chunk = (string) fread($stream, 65536);
                if ($stream === $pipes[1]) {
                    $stdout .= $chunk;
                } elseif (strlen($stderr) < 16384) {
                    // A crash can print megabytes of minified source; only the start explains it.
                    $stderr .= substr($chunk, 0, 16384 - strlen($stderr));
                }
            }
            if (strlen($stdout) > self::MAX_OUTPUT_BYTES) {
                $tooLarge = true;
                break;
            }
            if (feof($pipes[1]) && feof($pipes[2])) {
                break;
            }
        }

        if ($timedOut || $tooLarge) {
            proc_terminate($process, 9);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        if ($timedOut) {
            return ['text' => null, 'reason' => 'Node.js rendering exceeded ' . $this->timeoutSeconds . ' s'];
        }
        if ($tooLarge) {
            return ['text' => null, 'reason' => 'the drawing exceeded ' . self::MAX_OUTPUT_BYTES . ' bytes'];
        }
        if ($exitCode === 127) {
            return ['text' => null, 'reason' => 'Node.js was not found'];
        }
        if ($exitCode !== 0) {
            return ['text' => null, 'reason' => match (true) {
                str_contains($stderr, 'bad option') => 'this Node.js has no --permission flag (Node.js 22.13 or newer is needed)',
                str_contains($stderr, 'out of memory'), str_contains($stderr, 'maximum size exceeded'), str_contains($stderr, 'Maximum call stack')
                    => 'the terminal renderer ran out of memory on this layout',
                default => 'Node.js rendering failed (exit ' . $exitCode . ')',
            }];
        }

        $text = rtrim(TerminalText::sanitize($stdout));
        if ($text === '') {
            return ['text' => null, 'reason' => 'Node.js returned no drawing'];
        }
        // Trailing padding inflates the measured width without carrying content.
        $text = implode("\n", array_map('rtrim', explode("\n", $text)));

        return ['text' => $text, 'reason' => null];
    }
}
