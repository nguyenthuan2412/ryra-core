<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Exception;

use Ryra\Core\JsonRpc\ErrorCode;

class ParseErrorException extends JsonRpcException
{
    public function __construct(string $message = 'Parse error', ?\Throwable $previous = null)
    {
        parent::__construct($message, ErrorCode::PARSE_ERROR, null, $previous);
    }
}
