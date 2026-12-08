<?php

namespace Ryra\Core\Auth\Drivers;

use Ryra\Core\Auth\Contracts\Authenticatable;
use Ryra\Core\Auth\Contracts\TokenGuard;
use Ryra\Core\Support\Str;

/**
 * Authenticate using API token stored in the database.
 *
 * Tokens are obtained in the following order: "Authorization: Bearer" header, optional header
 * (default X-Api-Token), query string / body.
 */
class BearerDriver extends AbstractDriver implements TokenGuard
{
    protected function resolveUser(): ?Authenticatable
    {
        $token = $this->tokenForRequest();

        if (empty($token)) {
            return null;
        }

        return $this->provider->retrieveByCredentials([
            $this->storageKey() => $this->hashToken($token),
        ]);
    }

    /**
     * Authenticate login information and issue new API token.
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
     * Issue new API tokens to users and overwrite old tokens.
     */
    public function login(Authenticatable $user): string
    {
        $token = Str::random((int) $this->config('length', 60));

        $this->provider->updateAuthAttribute($user, $this->storageKey(), $this->hashToken($token));
        $this->setUser($user);

        return $token;
    }

    /**
     * Revoke tokens of current users.
     */
    public function logout(): void
    {
        if ($user = $this->user()) {
            $this->provider->updateAuthAttribute($user, $this->storageKey(), null);
        }

        $this->forgetUser();
    }

    public function token(): ?string
    {
        return $this->tokenForRequest();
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

        if ($header = $this->config('header', 'X-Api-Token')) {
            if ($token = $request->header($header)) {
                return (string) $token;
            }
        }

        if ($inputKey = $this->config('input_key')) {
            if ($token = $request->input($inputKey)) {
                return (string) $token;
            }
        }

        return null;
    }

    /**
     * Tokens are saved as hashes when the "hash" configuration is enabled.
     */
    protected function hashToken(string $token): string
    {
        return $this->config('hash', false) ? \hash('sha256', $token) : $token;
    }

    /**
     * The column contains the API token in the data table.
     */
    protected function storageKey(): string
    {
        return (string) $this->config('storage_key', 'api_token');
    }
}
