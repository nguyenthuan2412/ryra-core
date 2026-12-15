<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Transport\Framing;

use RuntimeException;

/**
 * Newline-delimited JSON framing, used by MCP stdio transport.
 */
class LineFraming implements FramingInterface
{
    public function write($stream, string $payload): void
    {
        if (\strpbrk($payload, "\r\n") !== false) {
            throw new RuntimeException('Line framing requires a single-line JSON-RPC payload.');
        }

        $this->writeAll($stream, $payload . "\n");
    }

    public function read($stream): ?string
    {
        while (($line = @\fgets($stream)) !== false) {
            $line = \rtrim($line, "\r\n");
            if ($line !== '') {
                return $line;
            }
        }

        return null;
    }

    /**
     * @param resource $stream
     */
    private function writeAll($stream, string $data): void
    {
        $length = \strlen($data);
        $written = 0;

        while ($written < $length) {
            $chunk = @\fwrite($stream, \substr($data, $written));
            if ($chunk === false || $chunk === 0) {
                throw new RuntimeException('Unable to write to JSON-RPC stream.');
            }
            $written += $chunk;
        }

        @\fflush($stream);
    }
}
