<?php

namespace Ryra\Core\Auth\Contracts;

/**
 * Guard saves the login state between requests (sessions).
 */
interface StatefulGuard extends Guard
{
    /**
     * Sign in using your credentials.
     */
    public function attempt(array $credentials = []): bool;

    /**
     * Login for a single request, not saved to session.
     */
    public function once(array $credentials = []): bool;

    /**
     * Record logged in subjects.
     */
    public function login(Authenticatable $user): void;

    /**
     * Login by identifier.
     */
    public function loginUsingId(mixed $id): ?Authenticatable;

    /**
     * Sign out.
     */
    public function logout(): void;
}
