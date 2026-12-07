<?php

namespace Ryra\Core\Jwt\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Jwt\Signer\RsaSigner;

class RsaSignerTest extends TestCase
{
    private string $privateKey;

    private string $publicKey;

    protected function setUp(): void
    {
        if (!extension_loaded('openssl')) {
            $this->markTestSkipped('ext-openssl is not available');
        }

        $resource = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);

        if ($resource === false) {
            $this->markTestSkipped('unable to generate an RSA key');
        }

        openssl_pkey_export($resource, $privateKey);
        $details = openssl_pkey_get_details($resource);

        $this->privateKey = $privateKey;
        $this->publicKey = $details['key'];
    }

    public function test_sign_and_verify_round_trip(): void
    {
        $signer = new RsaSigner(OPENSSL_ALGO_SHA256);
        $signature = $signer->sign('payload', $this->privateKey);

        $this->assertNotSame('', $signature);
        $this->assertTrue($signer->verify('payload', $signature, $this->publicKey));
    }

    public function test_verify_rejects_tampered_payload(): void
    {
        $signer = new RsaSigner(OPENSSL_ALGO_SHA256);
        $signature = $signer->sign('payload', $this->privateKey);

        $this->assertFalse($signer->verify('payload-modified', $signature, $this->publicKey));
    }

    public function test_verify_rejects_other_key(): void
    {
        $signer = new RsaSigner(OPENSSL_ALGO_SHA256);
        $signature = $signer->sign('payload', $this->privateKey);

        $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $details = openssl_pkey_get_details($other);

        $this->assertFalse($signer->verify('payload', $signature, $details['key']));
    }
}
