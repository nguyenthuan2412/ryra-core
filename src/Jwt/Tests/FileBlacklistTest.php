<?php

namespace Ryra\Core\Jwt\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Jwt\Blacklist\FileBlacklist;
use Ryra\Core\Jwt\Exception\JWTException;
use Ryra\Core\Jwt\Token;

class FileBlacklistTest extends TestCase
{
    private string $dir;

    private string $file;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/ryra-jwt-' . uniqid();
        mkdir($this->dir, 0777, true);
        $this->file = $this->dir . '/jwt_blacklist.json';
    }

    protected function tearDown(): void
    {
        if (is_file($this->file)) {
            @unlink($this->file);
        }
        @rmdir($this->dir);
    }

    private function token(?string $jti, ?int $exp): Token
    {
        $payload = [];

        if ($jti !== null) {
            $payload['jti'] = $jti;
        }

        if ($exp !== null) {
            $payload['exp'] = $exp;
        }

        return new Token(['alg' => 'HS256'], $payload, 'header.payload.signature');
    }

    private function blacklist(): FileBlacklist
    {
        return new FileBlacklist($this->dir);
    }

    public function test_add_and_has_round_trip(): void
    {
        $token = $this->token('jti-1', time() + 60);
        $blacklist = $this->blacklist();

        $this->assertFalse($blacklist->has($token));

        $blacklist->add($token);

        $this->assertTrue($blacklist->has($token));
        $this->assertFileExists($this->file);
    }

    public function test_entries_persist_across_instances(): void
    {
        $token = $this->token('jti-persist', time() + 60);

        $this->blacklist()->add($token);

        $this->assertTrue($this->blacklist()->has($token));
    }

    public function test_expired_tokens_are_not_added(): void
    {
        $token = $this->token('jti-expired', time() - 10);
        $blacklist = $this->blacklist();

        $blacklist->add($token);

        $this->assertFalse($blacklist->has($token));
        $this->assertSame([], $this->readFile());
    }

    public function test_add_requires_jti(): void
    {
        $this->expectException(JWTException::class);
        $this->expectExceptionMessage('JTI');

        $this->blacklist()->add($this->token(null, time() + 60));
    }

    public function test_add_requires_expiration(): void
    {
        $this->expectException(JWTException::class);
        $this->expectExceptionMessage('expiration');

        $this->blacklist()->add($this->token('jti', null));
    }

    public function test_has_without_jti_is_false(): void
    {
        $this->assertFalse($this->blacklist()->has($this->token(null, time() + 60)));
    }

    public function test_a_stale_entry_does_not_count_and_flush_removes_it(): void
    {
        file_put_contents($this->file, json_encode(['stale' => time() - 5]));

        $this->assertFalse($this->blacklist()->has($this->token('stale', time() + 60)));
        $this->blacklist()->flush();
        $this->assertSame([], $this->readFile());
    }

    public function test_flush_keeps_only_live_entries(): void
    {
        file_put_contents($this->file, json_encode([
            'stale' => time() - 5,
            'live'  => time() + 60,
        ]));

        $this->blacklist()->flush();

        $this->assertSame(['live' => time() + 60], $this->readFile());
    }

    private function readFile(): array
    {
        if (!is_file($this->file)) {
            return [];
        }

        return json_decode((string) file_get_contents($this->file), true) ?? [];
    }
}
