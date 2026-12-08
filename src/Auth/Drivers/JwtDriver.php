<?php

namespace Ryra\Core\Auth\Drivers;

use Ryra\Core\Auth\Contracts\Authenticatable;
use Ryra\Core\Auth\Contracts\JwtSubject;
use Ryra\Core\Auth\Contracts\TokenGuard;
use Ryra\Core\Auth\Contracts\UserProvider;
use Ryra\Core\Auth\Exception\AuthenticationException;
use Ryra\Core\Auth\Exception\InvalidGuardException;
use Ryra\Core\Jwt\Blacklist\BlacklistInterface;
use Ryra\Core\Jwt\Config;
use Ryra\Core\Jwt\Exception\JWTException;
use Ryra\Core\Jwt\JWTManager;
use Ryra\Core\Jwt\Token;
use Ryra\Core\Support\Str;

/**
 * Authenticate using JSON Web Token.
 *
 * Tokens are obtained in the following order: header "Authorization: Bearer", query string,
 * finally cookies (if configured).
 */
class JwtDriver extends AbstractDriver implements TokenGuard
{
    protected ?Token $parsedToken = null;

    public function __construct(
        string $name,
        UserProvider $provider,
        array $config,
        protected JWTManager $jwt,
    ) {
        parent::__construct($name, $provider, $config);
    }

    protected function resolveUser(): ?Authenticatable
    {
        $token = $this->parseToken();

        if (\is_null($token)) {
            return null;
        }

        return $this->provider->retrieveById($token->relatedTo());
    }

    /**
     * Validate login information and issue new tokens.
     */
    public function attempt(array $credentials = []): ?string
    {
        $user = $this->retrieveByCredentials($credentials);

        if (\is_null($user)) {
            return null;
        }

        return $this->login($user);
    }

    /**
     * Issue a token to a user and record it as the current user.
     */
    public function login(Authenticatable $user): string
    {
        $this->setUser($user);

        return $this->issueToken($user);
    }

    /**
     * Issue tokens according to user identification.
     */
    public function loginUsingId(mixed $id): ?string
    {
        $user = $this->provider->retrieveById($id);

        return \is_null($user) ? null : $this->login($user);
    }

    /**
     * Revoke the token of the current request (only effective when blacklist is enabled).
     */
    public function logout(): void
    {
        if ($token = $this->parseToken()) {
            $this->blacklist()?->add($token);
        }

        $this->parsedToken = null;
        $this->forgetUser();
    }

    /**
     * Revoke existing tokens and issue new tokens to the same users.
     *
     * @throws AuthenticationException
     */
    public function refresh(): string
    {
        $user = $this->authenticate();

        if ($token = $this->parseToken()) {
            $this->blacklist()?->add($token);
        }

        $this->parsedToken = null;

        return $this->issueToken($user);
    }

    /**
     * The raw token is being sent in the current request.
     */
    public function token(): ?string
    {
        return $this->tokenForRequest();
    }

    /**
     * The token has been analyzed and validated.
     */
    public function payload(): ?Token
    {
        return $this->parseToken();
    }

    /**
     * Get the claim from the token of the current request.
     */
    public function claim(string $key, mixed $default = null): mixed
    {
        return $this->parseToken()?->get($key) ?? $default;
    }

    /**
     * Generate a JWT string for the user.
     */
    protected function issueToken(Authenticatable $user): string
    {
        $claims = \array_merge(
            $this->config('claims', []),
            $user instanceof JwtSubject ? $user->getJwtCustomClaims() : [],
        );

        $subject = $user instanceof JwtSubject
            ? $user->getJwtIdentifier()
            : $user->getAuthIdentifier();

        $builder = $this->jwt->builder()
            ->relatedTo((string) $subject)
            ->identifiedBy(Str::random(32))
            ->issuedNow()
            ->expiresIn((int) $this->config('ttl', 3600))
            ->withClaims(\array_filter($claims, fn($value) => !\is_null($value)))
            ->signedWith($this->key(), (string) $this->config('alg', 'HS256'));

        if ($issuer = $this->config('issuer')) {
            $builder->issuedBy($issuer);
        }

        if ($audience = $this->config('audience')) {
            $builder->permittedFor($audience);
        }

        return $builder->toString();
    }

    /**
     * Analyzes the token of the current request, null if not present or invalid.
     */
    protected function parseToken(): ?Token
    {
        if (!\is_null($this->parsedToken)) {
            return $this->parsedToken;
        }

        $token = $this->tokenForRequest();

        if (empty($token)) {
            return null;
        }

        // Use Jwt\Config directly to support array audiences.
        $config = new Config(
            $this->key(),
            (array) $this->config('alg', 'HS256'),
            $this->config('issuer'),
            $this->config('audience'),
            (int) $this->config('leeway', 0),
        );

        try {
            $parsed = $config->parse($token);
        } catch (JWTException | \TypeError | \ValueError) {
            // Junk token sent by client: considered not logged in.
            return null;
        }

        if ($this->blacklist()?->has($parsed)) {
            return null;
        }

        if (!$this->claimsMatched($parsed)) {
            return null;
        }

        return $this->parsedToken = $parsed;
    }

    /**
     * The token must contain all mandatory claims of the guard (eg: role = admin).
     */
    protected function claimsMatched(Token $token): bool
    {
        foreach ((array) $this->config('claims', []) as $claim => $value) {
            if (\is_null($value)) {
                continue;
            }

            if ($token->get($claim) !== $value) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get raw token from request.
     */
    protected function tokenForRequest(): ?string
    {
        $request = $this->request();

        if ($token = $request->bearerToken()) {
            return $token;
        }

        if ($inputKey = $this->config('input_key')) {
            if ($token = $request->input($inputKey)) {
                return (string) $token;
            }
        }

        if ($cookie = $this->config('cookie')) {
            if ($token = $request->cookie($cookie)) {
                return (string) $token;
            }
        }

        return null;
    }

    /**
     * List of revoked tokens, null if guard does not enable blacklist.
     */
    protected function blacklist(): ?BlacklistInterface
    {
        if (!$this->config('blacklist', false)) {
            return null;
        }

        return $this->jwt->blacklist($this->config('blacklist_driver'));
    }

    /**
     * Token signing key.
     */
    protected function key(): string
    {
        $key = (string) $this->config('key', '');

        if ($key === '') {
            throw new InvalidGuardException(
                "Guard [{$this->name}] is missing a JWT signing key. Please set JWT_SECRET."
            );
        }

        return $key;
    }
}
