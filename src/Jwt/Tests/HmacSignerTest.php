<?php

namespace Ryra\Core\Jwt\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Jwt\Signer\HmacSigner;

class HmacSignerTest extends TestCase
{
    public function test_sign_returns_raw_hmac_bytes(): void
    {
        $signer = new HmacSigner('sha256');

        $this->assertSame(32, strlen($signer->sign('data', 'key')));
        $this->assertSame(48, strlen((new HmacSigner('sha384'))->sign('data', 'key')));
        $this->assertSame(64, strlen((new HmacSigner('sha512'))->sign('data', 'key')));
    }

    public function test_signature_matches_hash_hmac(): void
    {
        $signer = new HmacSigner('sha256');

        $this->assertSame(hash_hmac('sha256', 'data', 'key', true), $signer->sign('data', 'key'));
    }

    public function test_verify_accepts_valid_signature(): void
    {
        $signer = new HmacSigner('sha256');
        $signature = $signer->sign('data', 'key');

        $this->assertTrue($signer->verify('data', $signature, 'key'));
    }

    public function test_verify_rejects_tampered_data(): void
    {
        $signer = new HmacSigner('sha256');
        $signature = $signer->sign('data', 'key');

        $this->assertFalse($signer->verify('data-modified', $signature, 'key'));
    }

    public function test_verify_rejects_wrong_key(): void
    {
        $signer = new HmacSigner('sha256');
        $signature = $signer->sign('data', 'key');

        $this->assertFalse($signer->verify('data', $signature, 'other-key'));
    }
}
