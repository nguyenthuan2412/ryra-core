<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Message;

use Ryra\Core\JsonRpc\Exception\InvalidRequestException;

final class ErrorObject
{
    public readonly mixed $data;

    public readonly bool $hasData;

    public function __construct(
        public readonly int $code,
        public readonly string $message,
        mixed $data = null,
        ?bool $hasData = null,
    ) {
        $this->data = $data;
        $this->hasData = $hasData ?? \func_num_args() >= 3;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        if (!\array_key_exists('code', $data) || !\is_int($data['code'])) {
            throw new InvalidRequestException('Invalid error object: "code" must be an integer.');
        }

        if (!\array_key_exists('message', $data) || !\is_string($data['message'])) {
            throw new InvalidRequestException('Invalid error object: "message" must be a string.');
        }

        return new self(
            $data['code'],
            $data['message'],
            $data['data'] ?? null,
            \array_key_exists('data', $data),
        );
    }

    /**
     * @return array{code: int, message: string, data?: mixed}
     */
    public function toArray(): array
    {
        $result = [
            'code' => $this->code,
            'message' => $this->message,
        ];

        if ($this->hasData) {
            $result['data'] = $this->data;
        }

        return $result;
    }
}
