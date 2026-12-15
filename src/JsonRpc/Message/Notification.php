<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Message;

use Ryra\Core\JsonRpc\Exception\InvalidRequestException;
use Ryra\Core\JsonRpc\JsonRpc;

final class Notification
{
    public function __construct(
        public readonly string $method,
        public readonly array $params = [],
    ) {
        if ($method === '') {
            throw new InvalidRequestException('Invalid Request: "method" must be a non-empty string.');
        }
    }

    public static function make(string $method, array $params = []): self
    {
        return new self($method, $params);
    }

    public function isNotification(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'jsonrpc' => JsonRpc::VERSION,
            'method' => $this->method,
        ];

        if ($this->params !== []) {
            $data['params'] = $this->params;
        }

        return $data;
    }
}
