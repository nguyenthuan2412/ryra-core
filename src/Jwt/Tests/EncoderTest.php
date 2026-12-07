<?php

namespace Ryra\Core\Jwt\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Jwt\Encoder;

class EncoderTest extends TestCase
{
    public function test_base64_encodes_without_padding(): void
    {
        $this->assertSame('aGVsbG8', Encoder::base64('hello'));
        $this->assertSame('', Encoder::base64(''));
    }

    public function test_base64_uses_url_safe_alphabet(): void
    {
        for ($i = 0; $i < 50; $i++) {
            $encoded = Encoder::base64(random_bytes(32));

            $this->assertStringNotContainsString('+', $encoded);
            $this->assertStringNotContainsString('/', $encoded);
            $this->assertStringNotContainsString('=', $encoded);
        }
    }

    public function test_base64_decode_restores_binary_payload(): void
    {
        $bytes = random_bytes(64);

        $this->assertSame($bytes, Encoder::base64Decode(Encoder::base64($bytes)));
    }

    public function test_base64_decode_handles_missing_padding(): void
    {
        $this->assertSame('hello', Encoder::base64Decode('aGVsbG8'));
    }

    public function test_json_round_trip_keeps_unicode_and_slashes(): void
    {
        $data = ['sub' => 42, 'url' => 'https://example.com/a/b', 'name' => 'Nguyễn Văn A'];

        $decoded = json_decode(Encoder::base64Decode(Encoder::json($data)), true);

        $this->assertSame($data, $decoded);
    }
}
