<?php

namespace Ryra\Core\Auth\Contracts;

/**
 * Source to get user data for guards (model, array, api...).
 */
interface UserProvider
{
    /**
     * Get object by identifier.
     */
    public function retrieveById(mixed $identifier): ?Authenticatable;

    /**
     * Get objects according to login information (not including password).
     */
    public function retrieveByCredentials(array $credentials): ?Authenticatable;

    /**
     * Check whether the subject's password matches the login information.
     */
    public function validateCredentials(Authenticatable $user, array $credentials): bool;

    /**
     * Re-hash the password if the hashing configuration has changed.
     */
    public function rehashPasswordIfRequired(Authenticatable $user, array $credentials, bool $force = false): void;

    /**
     * Update an attribute used for authentication (api_token, remember_token...).
     */
    public function updateAuthAttribute(Authenticatable $user, string $key, mixed $value): void;
}
