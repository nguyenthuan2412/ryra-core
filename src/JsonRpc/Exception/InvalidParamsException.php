<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Exception;

use Ryra\Core\JsonRpc\ErrorCode;

class InvalidParamsException extends JsonRpcException
{
    public function __construct(string $message = 'Invalid params', mixed $data = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, ErrorCode::INVALID_PARAMS, $data, $previous);
    }
}
