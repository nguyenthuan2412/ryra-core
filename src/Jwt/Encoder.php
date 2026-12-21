<?php

namespace Ryra\Core\Jwt;

use JsonException;
use Ryra\Core\Jwt\Exception\InvalidTokenException;
use Ryra\Core\Jwt\Exception\JWTException;

class Encoder
{
    /**
     * @throws JWTException When the data cannot be encoded (invalid UTF-8, resource...)
     */
    public static function json(array $data): string
    {
        try {
            return self::base64(\json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } catch (JsonException $e) {
            // json_encode() would give false, and a token without claims.
            throw new JWTException('The claims cannot be encoded as JSON: ' . $e->getMessage(), 0, $e);
        }
    }

    public static function base64(string $data): string
    {
        return \rtrim(\strtr(\base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * Lenient: invalid characters are ignored. Use base64DecodeStrict() for a token.
     */
    public static function base64Decode(string $data): string
    {
        $pad = \strlen($data) % 4;
        if ($pad !== 0) {
            $data .= \str_repeat('=', 4 - $pad);
        }

        return \base64_decode(\strtr($data, '-_', '+/'));
    }

    /**
     * Only the one spelling that base64() gives: a token cannot be changed and still be valid.
     *
     * @throws InvalidTokenException
     */
    public static function base64DecodeStrict(string $data): string
    {
        $decoded = \base64_decode(\strtr($data, '-_', '+/'), true);

        if ($decoded === false || self::base64($decoded) !== $data) {
            throw new InvalidTokenException('Invalid token encoding');
        }

        return $decoded;
    }
}
