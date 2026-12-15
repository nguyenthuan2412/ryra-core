<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Exception;

use Ryra\Core\JsonRpc\ErrorCode;
use Ryra\Core\JsonRpc\Message\ErrorObject;

class JsonRpcException extends \RuntimeException
{
    public readonly mixed $rpcData;

    public readonly bool $hasData;

    public function __construct(
        string $message = '',
        int $rpcCode = ErrorCode::INTERNAL_ERROR,
        mixed $rpcData = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $rpcCode, $previous);
        $this->rpcData = $rpcData;
        $this->hasData = $rpcData !== null;
    }

    public function getRpcCode(): int
    {
        return $this->getCode();
    }

    public function getRpcData(): mixed
    {
        return $this->rpcData;
    }

    public function toErrorObject(): ErrorObject
    {
        return new ErrorObject(
            $this->getCode(),
            $this->getMessage() !== '' ? $this->getMessage() : 'Server error',
            $this->rpcData,
            $this->hasData,
        );
    }
}
