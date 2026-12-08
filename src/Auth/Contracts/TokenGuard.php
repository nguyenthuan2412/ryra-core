<?php

namespace Ryra\Core\Auth\Contracts;

/**
 * Guard authenticates using tokens (jwt, bearer...), regardless of session.
 */
interface TokenGuard extends Guard
{
    /**
     * Validate credentials and issue tokens, null if failed.
     */
    public function attempt(array $credentials = []): ?string;

    /**
     * Issue tokens to an object.
     */
    public function login(Authenticatable $user): string;

    /**
     * The token is being sent in the current request.
     */
    public function token(): ?string;

    /**
     * Revoke the token of the current request.
     */
    public function logout(): void;
}
