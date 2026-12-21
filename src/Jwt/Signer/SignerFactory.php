<?php

namespace Ryra\Core\Jwt\Signer;

use Ryra\Core\Jwt\Exception\InvalidTokenException;

class SignerFactory
{
    private static array $map = [
        'HS256' => ['hmac', 'sha256'],
        'HS384' => ['hmac', 'sha384'],
        'HS512' => ['hmac', 'sha512'],
        'RS256' => ['rsa', OPENSSL_ALGO_SHA256],
        'RS384' => ['rsa', OPENSSL_ALGO_SHA384],
        'RS512' => ['rsa', OPENSSL_ALGO_SHA512],
    ];

    public static function make(string $alg): SignerInterface
    {
        [$type, $algo] = self::definition($alg);

        return $type === 'hmac' ? new HmacSigner($algo) : new RsaSigner($algo);
    }

    /**
     * "hmac" or "rsa": a key belongs to one of them only.
     */
    public static function family(string $alg): string
    {
        return self::definition($alg)[0];
    }

    private static function definition(string $alg): array
    {
        return self::$map[$alg] ?? throw new InvalidTokenException('Unsupported algorithm');
    }
}
