<?php

namespace Ryra\Core\Jwt\Signer;

use Ryra\Core\Jwt\Exception\JWTException;

class RsaSigner implements SignerInterface
{
    public function __construct(
        private int $algo
    ) {}

    /**
     * @throws JWTException When the key is no RSA private key
     */
    public function sign(string $data, string $privateKey): string
    {
        $key = @\openssl_pkey_get_private($privateKey);

        if ($key === false || !@\openssl_sign($data, $signature, $key, $this->algo)) {
            throw new JWTException('The RSA private key is invalid.');
        }

        return $signature;
    }

    /**
     * @throws JWTException When the key is no RSA key; a private key holds the public one
     */
    public function verify(string $data, string $signature, string $publicKey): bool
    {
        $key = @\openssl_pkey_get_public($publicKey);

        // openssl_verify() cannot use a private key itself: take its public part.
        if ($key === false && ($private = @\openssl_pkey_get_private($publicKey)) !== false) {
            $key = \openssl_pkey_get_public(\openssl_pkey_get_details($private)['key']);
        }

        if ($key === false) {
            throw new JWTException('The RSA public key is invalid.');
        }

        return \openssl_verify($data, $signature, $key, $this->algo) === 1;
    }
}
