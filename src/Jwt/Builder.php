<?php

namespace Ryra\Core\Jwt;

use Stringable;
use Ryra\Core\Jwt\Signer\SignerFactory;

class Builder implements Stringable
{
    private array $payload = [];

    private array $headers = [];

    private string $key    = '';

    private string $alg    = 'HS256';

    public static function create(): static
    {
        return new static();
    }

    /** Issuer: who issues the token */
    public function issuedBy(string $iss): static
    {
        $this->payload['iss'] = $iss;
        return $this;
    }

    /** Subject: representative token object (eg: user_id) */
    public function relatedTo(string|int $sub): static
    {
        $this->payload['sub'] = $sub;
        return $this;
    }

    /** Audience: who receives tokens */
    public function permittedFor(string|array $aud): static
    {
        $this->payload['aud'] = $aud;
        return $this;
    }

    /** Issued At: default is now if not set */
    public function issuedAt(int|\DateTimeInterface $iat): static
    {
        $this->payload['iat'] = $iat instanceof \DateTimeInterface ? $iat->getTimestamp() : $iat;
        return $this;
    }

    /** Not Before: token is not valid before this time */
    public function canOnlyBeUsedAfter(int|\DateTimeInterface $nbf): static
    {
        $this->payload['nbf'] = $nbf instanceof \DateTimeInterface ? $nbf->getTimestamp() : $nbf;
        return $this;
    }

    /** Expiration: expiration time (unix timestamp or DateTimeInterface) */
    public function expiresAt(int|\DateTimeInterface $exp): static
    {
        $this->payload['exp'] = $exp instanceof \DateTimeInterface ? $exp->getTimestamp() : $exp;
        return $this;
    }

    /** Expiration: expires N seconds from now */
    public function expiresIn(int $seconds): static
    {
        $this->payload['exp'] = \time() + $seconds;
        return $this;
    }

    /** JWT ID: unique identifier of the token */
    public function identifiedBy(string $jti): static
    {
        $this->payload['jti'] = $jti;
        return $this;
    }

    /** Issued At: set to the current time */
    public function issuedNow(): static
    {
        $this->payload['iat'] = \time();
        return $this;
    }

    /** Key ID: identifies the key used for signing (header kid) */
    public function withKeyId(string $kid): static
    {
        $this->headers['kid'] = $kid;
        return $this;
    }

    /** Add custom header claim (eg kid, x5t...) */
    public function withHeader(string $name, mixed $value): static
    {
        $this->headers[$name] = $value;
        return $this;
    }

    /** Add multiple custom header claims at the same time */
    public function withHeaders(array $headers): static
    {
        $this->headers = \array_merge($this->headers, $headers);
        return $this;
    }

    /**
     * "alg" is always the algorithm of signedWith(): another one would make the token unverifiable.
     */
    public function getHeader(): array
    {
        return \array_merge(['typ' => 'JWT', 'alg' => $this->alg], $this->headers, ['alg' => $this->alg]);
    }

    public function withClaim(string $name, mixed $value): static
    {
        $this->payload[$name] = $value;
        return $this;
    }

    public function withClaims(iterable $claims): static
    {
        foreach ($claims as $key => $value) {
            $this->payload[$key] = $value;
        }
        return $this;
    }

    public function signedWith(string $key, string $alg = 'HS256'): static
    {
        $this->key = $key;
        $this->alg = $alg;
        return $this;
    }

    public function toString(): string
    {
        if ($this->key === '') {
            throw new \RuntimeException('Signing key is required. Call signedWith() before toString().');
        }

        $this->payload['iat'] = $this->payload['iat'] ?? time();

        $encodedHeader  = Encoder::json($this->getHeader());
        $encodedPayload = Encoder::json($this->payload);

        $data      = "$encodedHeader.$encodedPayload";
        $signer    = SignerFactory::make($this->alg);
        $signature = $signer->sign($data, $this->key);

        return "$data." . Encoder::base64($signature);
    }

    public function getPayload(): array
    {
        return $this->payload;
    }

    public function __toString(): string
    {
        return $this->toString();
    }
}
