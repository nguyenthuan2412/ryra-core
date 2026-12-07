<?php

namespace Ryra\Core\Jwt\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Jwt\Exception\InvalidTokenException;
use Ryra\Core\Jwt\Signer\HmacSigner;
use Ryra\Core\Jwt\Signer\RsaSigner;
use Ryra\Core\Jwt\Signer\SignerFactory;

class SignerFactoryTest extends TestCase
{
    public function test_makes_hmac_signers(): void
    {
        foreach (['HS256', 'HS384', 'HS512'] as $alg) {
            $this->assertInstanceOf(HmacSigner::class, SignerFactory::make($alg));
        }
    }

    public function test_makes_rsa_signers(): void
    {
        if (!extension_loaded('openssl')) {
            $this->markTestSkipped('ext-openssl is not available');
        }

        foreach (['RS256', 'RS384', 'RS512'] as $alg) {
            $this->assertInstanceOf(RsaSigner::class, SignerFactory::make($alg));
        }
    }

    public function test_rejects_unknown_algorithm(): void
    {
        $this->expectException(InvalidTokenException::class);
        $this->expectExceptionMessage('Unsupported algorithm');

        SignerFactory::make('none');
    }
}
