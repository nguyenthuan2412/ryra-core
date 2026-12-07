<?php

namespace Ryra\Core\Jwt\Tests;

use PHPUnit\Framework\TestCase;
use Ryra\Core\Jwt\Builder;
use Ryra\Core\Jwt\Config;
use Ryra\Core\Jwt\Encoder;
use Ryra\Core\Jwt\Exception\ExpiredException;
use Ryra\Core\Jwt\Exception\InvalidTokenException;
use Ryra\Core\Jwt\Exception\SignatureException;

class ConfigTest extends TestCase
{
    private function sign(array $claims = [], string $key = 'secret', string $alg = 'HS256'): string
    {
        return Builder::create()->withClaims($claims)->signedWith($key, $alg)->toString();
    }

    public function test_parses_a_valid_token(): void
    {
        $token = (new Config('secret', ['HS256']))->parse($this->sign(['sub' => 5, 'role' => 'admin']));

        $this->assertSame(5, $token->relatedTo());
        $this->assertSame('admin', $token->get('role'));
        $this->assertSame('HS256', $token->header('alg'));
    }

    public function test_rejects_invalid_segment_count(): void
    {
        $this->expectException(InvalidTokenException::class);
        $this->expectExceptionMessage('Invalid token format');

        (new Config('secret', ['HS256']))->parse('only.two');
    }

    public function test_rejects_disallowed_algorithm(): void
    {
        $this->expectException(InvalidTokenException::class);
        $this->expectExceptionMessage('Algorithm not allowed');

        (new Config('secret', ['HS512']))->parse($this->sign([], 'secret', 'HS256'));
    }

    public function test_rejects_tampered_payload(): void
    {
        $token = $this->sign(['sub' => 1]);
        [$header, , $signature] = explode('.', $token);

        $tampered = $header . '.' . Encoder::json(['sub' => 2]) . '.' . $signature;

        $this->expectException(SignatureException::class);

        (new Config('secret', ['HS256']))->parse($tampered);
    }

    public function test_rejects_wrong_key(): void
    {
        $this->expectException(SignatureException::class);

        (new Config('other-secret', ['HS256']))->parse($this->sign());
    }

    public function test_rejects_expired_token(): void
    {
        $this->expectException(ExpiredException::class);
        $this->expectExceptionMessage('Token expired');

        (new Config('secret', ['HS256']))->parse($this->sign(['exp' => time() - 10]));
    }

    public function test_leeway_allows_recently_expired_token(): void
    {
        $token = (new Config('secret', ['HS256'], null, null, 30))
            ->parse($this->sign(['exp' => time() - 10]));

        $this->assertLessThan(time(), $token->expiresAt());
    }

    public function test_rejects_token_not_active_yet(): void
    {
        $this->expectException(InvalidTokenException::class);
        $this->expectExceptionMessage('not active yet');

        (new Config('secret', ['HS256']))->parse($this->sign(['nbf' => time() + 60]));
    }

    public function test_validates_issuer(): void
    {
        $token = (new Config('secret', ['HS256'], 'ryra'))->parse($this->sign(['iss' => 'ryra']));

        $this->assertTrue($token->isIssuedBy('ryra'));

        $this->expectException(InvalidTokenException::class);
        $this->expectExceptionMessage('Invalid issuer');

        (new Config('secret', ['HS256'], 'ryra'))->parse($this->sign(['iss' => 'other']));
    }

    public function test_validates_audience_string_and_array(): void
    {
        $config = new Config('secret', ['HS256'], null, 'api');

        $this->assertTrue($config->parse($this->sign(['aud' => 'api']))->isPermittedFor('api'));
        $this->assertTrue($config->parse($this->sign(['aud' => ['admin', 'api']]))->isPermittedFor('api'));

        $this->expectException(InvalidTokenException::class);
        $this->expectExceptionMessage('Invalid audience');

        $config->parse($this->sign(['aud' => 'admin']));
    }

    public function test_accepts_array_of_required_audiences(): void
    {
        $config = new Config('secret', ['HS256'], null, ['admin', 'api']);

        $token = $config->parse($this->sign(['aud' => ['api']]));

        $this->assertTrue($token->isPermittedFor('api'));
    }

    public function test_rejects_unsupported_signer_algorithm(): void
    {
        $header = Encoder::json(['typ' => 'JWT', 'alg' => 'ES256']);
        $payload = Encoder::json(['sub' => 1]);
        $token = $header . '.' . $payload . '.signature';

        $this->expectException(InvalidTokenException::class);
        $this->expectExceptionMessage('Unsupported algorithm');

        (new Config('secret', ['ES256']))->parse($token);
    }
}
