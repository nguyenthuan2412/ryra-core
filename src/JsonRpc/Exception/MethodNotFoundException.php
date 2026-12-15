<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc\Exception;

use Ryra\Core\JsonRpc\ErrorCode;

class MethodNotFoundException extends JsonRpcException
{
    public function __construct(string $method)
    {
        parent::__construct("Method not found: {$method}", ErrorCode::METHOD_NOT_FOUND);
    }
}
