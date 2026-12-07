<?php

namespace Ryra\Core\Jwt\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Jwt\Token;

class TokenTest extends TestCase
{
    private function token(array $payload = [], array $header = ['alg' => 'HS256', 'typ' => 'JWT']): Token
    {
        return new Token($header, $payload, 'header.payload.signature');
    }

    public function test_exposes_header_and_claims(): void
    {
        $token = $this->token(['sub' => 'user-1']);

        $this->assertSame(['alg' => 'HS256', 'typ' => 'JWT'], $token->headers());
        $this->assertSame('HS256', $token->header('alg'));
        $this->assertNull($token->header('kid'));
        $this->assertSame('user-1', $token->get('sub'));
        $this->assertNull($token->get('missing'));
        $this->assertSame(['sub' => 'user-1'], $token->claims());
    }

    public function test_claim_helpers(): void
    {
        $token = $this->token([
            'iss' => 'https://issuer.test',
            'sub' => 'user-1',
            'aud' => ['admin', 'api'],
            'iat' => 1_000,
            'nbf' => 1_100,
            'exp' => time() + 60,
            'jti' => 'token-id',
        ]);

        $this->assertSame('https://issuer.test', $token->issuedBy());
        $this->assertSame('user-1', $token->relatedTo());
        $this->assertSame(['admin', 'api'], $token->permittedFor());
        $this->assertSame(1_000, $token->issuedAt());
        $this->assertSame(1_100, $token->notBefore());
        $this->assertSame('token-id', $token->identifiedBy());
        $this->assertSame(time() + 60, $token->expiresAt());
    }

    public function test_permitted_for_wraps_single_audience(): void
    {
        $this->assertSame(['api'], $this->token(['aud' => 'api'])->permittedFor());
        $this->assertSame([], $this->token()->permittedFor());
    }

    public function test_matchers(): void
    {
        $token = $this->token(['iss' => 'issuer', 'sub' => 42, 'aud' => ['api']]);

        $this->assertTrue($token->isIssuedBy('issuer'));
        $this->assertFalse($token->isIssuedBy('other'));
        $this->assertTrue($token->isPermittedFor('api'));
        $this->assertFalse($token->isPermittedFor('admin'));
        $this->assertTrue($token->isRelatedTo('42'));
        $this->assertFalse($token->isRelatedTo('43'));
    }

    public function test_expiration_helpers(): void
    {
        $expired = $this->token(['exp' => time() - 10]);
        $valid = $this->token(['exp' => time() + 60]);

        $this->assertTrue($expired->isExpired());
        $this->assertFalse($valid->isExpired());
        $this->assertFalse($this->token()->isExpired());
    }

    public function test_is_valid_at_respects_not_before_and_leeway(): void
    {
        $token = $this->token(['nbf' => time() + 100, 'exp' => time() + 200]);

        $this->assertFalse($token->isValidAt(time()));
        $this->assertTrue($token->isValidAt(time(), 200));
        $this->assertFalse($this->token(['exp' => time() - 10])->isValidAt(time()));
    }

    public function test_stringable(): void
    {
        $token = $this->token();

        $this->assertSame('header.payload.signature', $token->toString());
        $this->assertSame('header.payload.signature', (string) $token);
    }
}
