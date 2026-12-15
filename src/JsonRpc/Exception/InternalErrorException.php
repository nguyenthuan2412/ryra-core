<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Exception;

use Ryra\Core\JsonRpc\ErrorCode;

class InternalErrorException extends JsonRpcException
{
    public function __construct(string $message = 'Internal error', ?\Throwable $previous = null)
    {
        parent::__construct($message, ErrorCode::INTERNAL_ERROR, null, $previous);
    }
}
