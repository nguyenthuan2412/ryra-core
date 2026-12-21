<?php

namespace Ryra\Core\Jwt;

use Ryra\Core\Jwt\Exception\ExpiredException;
use Ryra\Core\Jwt\Exception\InvalidTokenException;
use Ryra\Core\Jwt\Exception\JWTException;
use Ryra\Core\Jwt\Exception\SignatureException;
use Ryra\Core\Jwt\Signer\SignerFactory;

class Config
{
    /**
     * @param string $key HMAC secret, or RSA key (the public one is enough to parse)
     * @param list<string> $algorithms Accepted algorithms, all of the same family (HS* or RS*)
     *
     * @throws JWTException When the key or the algorithms would let anyone sign tokens
     */
    public function __construct(
        private string $key,
        private array $algorithms,
        private ?string $issuer = null,
        private string|array|null $audience = null,
        private int $leeway = 0
    ) {
        if ($key === '') {
            throw new JWTException('The JWT key is empty: anyone could sign tokens.');
        }

        $families = [];

        foreach ($algorithms as $algorithm) {
            $families[SignerFactory::family($algorithm)] = true;
        }

        // With HS256 and RS256, a token signed with the public key as HMAC secret would be valid.
        if (\count($families) > 1) {
            throw new JWTException('HMAC (HS*) and RSA (RS*) algorithms cannot be accepted with the same key.');
        }

        if (isset($families['hmac']) && \str_contains($key, '-----BEGIN')) {
            throw new JWTException('A PEM key is not an HMAC secret: use RS* algorithms with it.');
        }
    }

    public function parse(string $token): Token
    {
        $parts = \explode('.', $token);
        if (\count($parts) !== 3) {
            throw new InvalidTokenException('Invalid token format');
        }

        [$h64, $p64, $s64] = $parts;

        $header  = $this->decodeJson($h64);
        $payload = $this->decodeJson($p64);
        $sig     = Encoder::base64DecodeStrict($s64);

        $algorithm = $header['alg'] ?? null;

        if (!\is_string($algorithm) || !\in_array($algorithm, $this->algorithms, true)) {
            throw new InvalidTokenException('Algorithm not allowed');
        }

        if (!SignerFactory::make($algorithm)->verify("$h64.$p64", $sig, $this->key)) {
            throw new SignatureException('Invalid signature');
        }

        foreach (['exp', 'nbf', 'iat'] as $claim) {
            if (isset($payload[$claim]) && !\is_int($payload[$claim]) && !\is_float($payload[$claim])) {
                throw new InvalidTokenException("The claim [$claim] must be a number");
            }
        }

        $now = \time();

        if (isset($payload['nbf']) && $payload['nbf'] > ($now + $this->leeway)) {
            throw new InvalidTokenException('Token not active yet');
        }

        if (isset($payload['exp']) && ($now - $this->leeway) >= $payload['exp']) {
            throw new ExpiredException('Token expired');
        }

        if ($this->issuer !== null && ($payload['iss'] ?? null) !== $this->issuer) {
            throw new InvalidTokenException('Invalid issuer');
        }

        if ($this->audience !== null) {
            $tokenAud = $payload['aud'] ?? [];
            $tokenAuds = \is_array($tokenAud) ? $tokenAud : [$tokenAud];
            $requiredAuds = \is_array($this->audience) ? $this->audience : [$this->audience];

            if (\array_intersect($requiredAuds, $tokenAuds) === []) {
                throw new InvalidTokenException('Invalid audience');
            }
        }

        return new Token($header, $payload, $token);
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeJson(string $part): array
    {
        $data = \json_decode(Encoder::base64DecodeStrict($part), true);

        // A JSON object; a list ([]) or a number is no header and no payload.
        if (!\is_array($data) || ($data !== [] && \array_is_list($data))) {
            throw new InvalidTokenException('Invalid token format');
        }

        return $data;
    }
}
