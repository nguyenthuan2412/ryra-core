<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Transport\Framing;

use RuntimeException;

/**
 * Content-Length header framing (for inspector keep-alive/stdio protocols).
 */
class ContentLengthFraming implements FramingInterface
{
    public function write($stream, string $payload): void
    {
        $header = 'Content-Length: ' . \strlen($payload) . "\r\n\r\n";
        $this->writeAll($stream, $header . $payload);
    }

    public function read($stream): ?string
    {
        $headers = [];

        while (($line = @\fgets($stream)) !== false) {
            $trimmed = \rtrim($line, "\r\n");
            if ($trimmed === '') {
                break;
            }
            $headers[] = $trimmed;
        }

        if ($headers === []) {
            return null;
        }

        $length = null;
        foreach ($headers as $header) {
            if (\stripos($header, 'Content-Length:') === 0) {
                $value = \trim(\substr($header, \strlen('Content-Length:')));
                if (\ctype_digit($value)) {
                    $length = (int) $value;
                }
            }
        }

        if ($length === null) {
            throw new RuntimeException('Missing or invalid Content-Length header in JSON-RPC stream.');
        }

        $body = '';
        while (\strlen($body) < $length && !\feof($stream)) {
            $chunk = @\fread($stream, $length - \strlen($body));
            if ($chunk === false) {
                throw new RuntimeException('Unable to read JSON-RPC payload from stream.');
            }
            if ($chunk === '') {
                break;
            }
            $body .= $chunk;
        }

        if (\strlen($body) < $length) {
            return null;
        }

        return $body;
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
