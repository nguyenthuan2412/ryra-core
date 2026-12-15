<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Transport;

interface TransportInterface
{
    /**
     * Send a single JSON-RPC payload (a JSON object or a batch array).
     */
    public function send(string $payload): void;

    /**
     * Receive the next JSON-RPC payload. Returns null on timeout or end of stream.
     */
    public function receive(?float $timeout = null): ?string;

    public function close(): void;
}
