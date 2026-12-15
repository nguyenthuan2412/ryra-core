<?php

declare(strict_types=1);

namespace Ryra\Core\JsonRpc;

final class ErrorCode
{
    public const PARSE_ERROR = -32700;

    public const INVALID_REQUEST = -32600;

    public const METHOD_NOT_FOUND = -32601;

    public const INVALID_PARAMS = -32602;

    public const INTERNAL_ERROR = -32603;

    public const SERVER_ERROR_MIN = -32099;

    public const SERVER_ERROR_MAX = -32000;

    public static function isServerError(int $code): bool
    {
        return $code >= self::SERVER_ERROR_MIN && $code <= self::SERVER_ERROR_MAX;
    }
}
