<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Transport;

use InvalidArgumentException;
use Ryra\Core\JsonRpc\Transport\Framing\FramingInterface;
use Ryra\Core\JsonRpc\Transport\Framing\LineFraming;
use RuntimeException;

class StreamTransport implements TransportInterface
{
    /**
     * @param resource $input
     * @param resource $output
     */
    public function __construct(
        protected mixed $input,
        protected mixed $output,
        protected FramingInterface $framing = new LineFraming(),
    ) {
        if (!\is_resource($input) || !\is_resource($output)) {
            throw new InvalidArgumentException('StreamTransport expects valid input and output stream resources.');
        }
    }

    public function send(string $payload): void
    {
        if (!\is_resource($this->output)) {
            throw new RuntimeException('JSON-RPC output stream is closed.');
        }

        $this->framing->write($this->output, $payload);
    }

    public function receive(?float $timeout = null): ?string
    {
        if (!\is_resource($this->input)) {
            return null;
        }

        if ($timeout !== null) {
            $timeout = \max(0.0, $timeout);
            $read = [$this->input];
            $write = [];
            $except = [];
            $seconds = (int) \floor($timeout);
            $microseconds = (int) \round(($timeout - $seconds) * 1_000_000);

            $ready = @\stream_select($read, $write, $except, $seconds, $microseconds);
            if ($ready === false) {
                throw new RuntimeException('Unable to select JSON-RPC input stream.');
            }
            if ($ready === 0) {
                return null;
            }
        }

        return $this->framing->read($this->input);
    }

    public function close(): void
    {
        if (\is_resource($this->input)) {
            \fclose($this->input);
        }

        if (\is_resource($this->output) && $this->output !== $this->input) {
            \fclose($this->output);
        }
    }
}
