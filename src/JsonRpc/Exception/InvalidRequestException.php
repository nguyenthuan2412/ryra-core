<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Exception;

use Ryra\Core\JsonRpc\ErrorCode;

class InvalidRequestException extends JsonRpcException
{
    public function __construct(string $message = 'Invalid Request', ?\Throwable $previous = null)
    {
        parent::__construct($message, ErrorCode::INVALID_REQUEST, null, $previous);
    }
}
