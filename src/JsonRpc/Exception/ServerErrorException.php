<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Exception;

use InvalidArgumentException;
use Ryra\Core\JsonRpc\ErrorCode;

class ServerErrorException extends JsonRpcException
{
    public function __construct(
        int $code = ErrorCode::SERVER_ERROR_MAX,
        string $message = 'Server error',
        mixed $data = null,
        ?\Throwable $previous = null,
    ) {
        if (!ErrorCode::isServerError($code)) {
            throw new InvalidArgumentException(
                sprintf('Server error code must be between %d and %d, got %d.', ErrorCode::SERVER_ERROR_MIN, ErrorCode::SERVER_ERROR_MAX, $code)
            );
        }

        parent::__construct($message, $code, $data, $previous);
    }
}
