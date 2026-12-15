<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Message;

use Ryra\Core\JsonRpc\JsonRpc;

final class Response
{
    public function __construct(
        public readonly int|float|string|null $id,
        public readonly mixed $result = null,
        public readonly ?ErrorObject $error = null,
    ) {}

    public static function success(int|float|string|null $id, mixed $result = null): self
    {
        return new self($id, $result, null);
    }

    public static function error(int|float|string|null $id, ErrorObject $error): self
    {
        return new self($id, null, $error);
    }

    public function isError(): bool
    {
        return $this->error !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'jsonrpc' => JsonRpc::VERSION,
            'id' => $this->id,
        ];

        if ($this->error !== null) {
            $data['error'] = $this->error->toArray();
        } else {
            $data['result'] = $this->result;
        }

        return $data;
    }
}
