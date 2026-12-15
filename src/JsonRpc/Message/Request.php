<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Message;

use Ryra\Core\JsonRpc\Exception\InvalidRequestException;
use Ryra\Core\JsonRpc\JsonRpc;

final class Request
{
    public function __construct(
        public readonly string $method,
        public readonly array $params = [],
        public readonly int|float|string|null $id = null,
    ) {
        if ($method === '') {
            throw new InvalidRequestException('Invalid Request: "method" must be a non-empty string.');
        }
    }

    public static function make(string $method, array $params = [], int|float|string|null $id = null): self
    {
        return new self($method, $params, $id);
    }

    public function isNotification(): bool
    {
        return false;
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

        $data['id'] = $this->id;

        return $data;
    }
}
