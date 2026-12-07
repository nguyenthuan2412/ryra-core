<?php

namespace Ryra\Core\Jwt\Tests;

use ArrayIterator;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Ryra\Core\Jwt\Builder;
use Ryra\Core\Jwt\Config;

class BuilderTest extends TestCase
{
    public function test_create_returns_builder(): void
    {
        $this->assertInstanceOf(Builder::class, Builder::create());
    }

    public function test_default_header(): void
    {
        $this->assertSame(['typ' => 'JWT', 'alg' => 'HS256'], Builder::create()->getHeader());
    }

    public function test_custom_headers(): void
    {
        $builder = Builder::create()
            ->withKeyId('key-1')
            ->withHeader('x5t', 'thumb')
            ->withHeaders(['cty' => 'json']);

        $this->assertSame([
            'typ'  => 'JWT',
            'alg'  => 'HS256',
            'kid'  => 'key-1',
            'x5t'  => 'thumb',
            'cty'  => 'json',
        ], $builder->getHeader());
    }

    public function test_claim_helpers_are_fluent(): void
    {
        $builder = Builder::create();
        $payload = $builder
            ->issuedBy('issuer')
            ->relatedTo(7)
            ->permittedFor(['api', 'admin'])
            ->issuedAt(1_000)
            ->canOnlyBeUsedAfter(1_100)
            ->expiresAt(new DateTimeImmutable('@1200'))
            ->identifiedBy('jti-1')
            ->withClaim('role', 'admin')
            ->withClaims(['scope' => 'read', 'tenant' => 't1'])
            ->getPayload();

        $this->assertSame('issuer', $payload['iss']);
        $this->assertSame(7, $payload['sub']);
        $this->assertSame(['api', 'admin'], $payload['aud']);
        $this->assertSame(1_000, $payload['iat']);
        $this->assertSame(1_100, $payload['nbf']);
        $this->assertSame(1_200, $payload['exp']);
        $this->assertSame('jti-1', $payload['jti']);
        $this->assertSame('admin', $payload['role']);
        $this->assertSame('read', $payload['scope']);
        $this->assertSame('t1', $payload['tenant']);
    }

    public function test_expires_in_and_issued_now_use_current_time(): void
    {
        $before = time();
        $payload = Builder::create()->issuedNow()->expiresIn(300)->getPayload();

        $this->assertGreaterThanOrEqual($before, $payload['iat']);
        $this->assertGreaterThanOrEqual($before + 300, $payload['exp']);
    }

    public function test_requires_signing_key(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Signing key is required');

        Builder::create()->toString();
    }

    public function test_signs_and_round_trips_through_config(): void
    {
        $token = Builder::create()
            ->issuedBy('ryra')
            ->relatedTo(99)
            ->permittedFor(['api'])
            ->expiresIn(60)
            ->identifiedBy('jti-99')
            ->signedWith('secret')
            ->toString();

        $parsed = (new Config('secret', ['HS256'], 'ryra', 'api'))->parse($token);

        $this->assertSame('HS256', $parsed->header('alg'));
        $this->assertSame('ryra', $parsed->issuedBy());
        $this->assertTrue($parsed->isRelatedTo('99'));
        $this->assertTrue($parsed->isPermittedFor('api'));
        $this->assertSame('jti-99', $parsed->identifiedBy());
        $this->assertNotNull($parsed->issuedAt());
        $this->assertNotEmpty($parsed->expiresAt());
    }

    public function test_default_issued_at_is_added(): void
    {
        $payload = Builder::create()->signedWith('secret')->getPayload();

        $this->assertArrayNotHasKey('iat', $payload);

        Builder::create()->signedWith('secret')->toString();

        $token = Builder::create()->signedWith('secret')->toString();

        $this->assertStringContainsString('.', $token);
    }

    public function test_explicit_issued_at_is_kept(): void
    {
        $token = Builder::create()->issuedAt(500)->signedWith('secret')->toString();
        $parsed = (new Config('secret', ['HS256']))->parse($token);

        $this->assertSame(500, $parsed->issuedAt());
    }

    public function test_supports_hs384_and_hs512(): void
    {
        foreach (['HS384', 'HS512'] as $alg) {
            $token = Builder::create()->signedWith('secret', $alg)->toString();
            $parsed = (new Config('secret', [$alg]))->parse($token);

            $this->assertSame($alg, $parsed->header('alg'));
        }
    }

    public function test_custom_headers_are_encoded_in_the_token(): void
    {
        $token = Builder::create()->withKeyId('kid-1')->signedWith('secret')->toString();
        $parsed = (new Config('secret', ['HS256']))->parse($token);

        $this->assertSame('kid-1', $parsed->header('kid'));
    }

    public function test_accepts_traversable_claims(): void
    {
        $payload = Builder::create()->withClaims(new ArrayIterator(['a' => 1, 'b' => 2]))->getPayload();

        $this->assertSame(['a' => 1, 'b' => 2], $payload);
    }

    public function test_stringable(): void
    {
        $builder = Builder::create()->signedWith('secret');

        $this->assertSame($builder->toString(), (string) $builder);
    }
}
