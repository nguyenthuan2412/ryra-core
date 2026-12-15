<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Transport\Framing;

interface FramingInterface
{
    /**
     * @param resource $stream
     */
    public function write($stream, string $payload): void;

    /**
     * @param resource $stream
     */
    public function read($stream): ?string;
}
